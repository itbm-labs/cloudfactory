package actions

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/netip"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"
	"unicode/utf8"

	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/panel"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/sshwire"
	"github.com/itbm/cloudfactory/agent/internal/termlog"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The SSH shell (docs/security.md#the-ssh-shell). sshd in the SFTP container locks a website
// user of the group cf-shell in the chroot /srv/cf-shell, and starts the relay /cf-ssh
// (cmd/cf-ssh). The relay connects to the socket of its UID, sends the facts of the session
// (sshwire.HelloMsg) and relays the bytes. The worker decides what runs, asks the panel, and
// runs the session in the container of the website (sitesession.go).
//
// The root helper makes the directory SSHSocketDir/<uid> for each website user with the shell
// (syncSSHDirs). The worker owns the directory, its group is the group of the website user, and
// only the two can open it. The worker makes the socket in it (syncSSH). A connection on the
// socket of a UID is a session of the website of that UID: the worker takes the website from
// the listener, never from the relay. The worker also checks the user and the group of the
// relay (SO_PEERCRED), and the panel approves each session.

const (
	// sshSiteSlots is the number of SSH sessions of one website that are open at the same
	// time. The terminals of the panel have their own slots.
	sshSiteSlots = 4
	// sshServerSlots is the number of SSH sessions of the server that are open at the same time.
	sshServerSlots = 32
	// sshOpensPerMinute and sshOpensBurst limit the SSH sessions that one website opens: a
	// website can open sshOpensBurst sessions at once, and then sshOpensPerMinute each minute.
	// The panel accepts 150 sessions each minute from one website, and 1200 from the server
	// (AppServiceProvider::forSshSessions). So the agent refuses a website before the panel does.
	sshOpensPerMinute = 120
	sshOpensBurst     = 30
	// sshHandshakesPerUser and sshHandshakes are the numbers of SSH connections of one website
	// user, and of the server, that did not start a session yet.
	sshHandshakesPerUser = 4
	sshHandshakes        = 64
	// sshHelloWait is the longest time that the agent waits for the hello of the relay.
	sshHelloWait = 10 * time.Second
	// sshOpenWait is the longest time that the agent waits for the answer of the panel.
	sshOpenWait = 15 * time.Second
	// sshMax is the longest time of an SSH session.
	sshMax = 12 * time.Hour
)

// sshIdle and sshIdleNoPTY close an SSH session with a pseudo-terminal after this time with no
// input, and an SSH session with no pseudo-terminal after this time with no data. Tests change
// them.
var sshIdle, sshIdleNoPTY = 30 * time.Minute, 60 * time.Minute

// sshCloseWait is the longest time that the relay can take to read the reason when the agent
// closes a session. Tests change it.
var sshCloseWait = 5 * time.Second

// The texts for the SSH client and the panel.
const (
	sshStopped  = "The agent of the server stopped. Connect again."
	sshChanged  = "The SSH access of this website changed."
	sshNoPanel  = "The panel did not answer. Try again later."
	sshRefused  = "The panel refused the session."
	sshBadHello = "The SSH relay sent a request that is not valid."
	sshTooMany  = "Too many SSH sessions opened for this website. Wait a minute."
	// sshNoLogLine is the log line of a shell with no pseudo-terminal. Its commands come
	// from its input, which the log does not have.
	sshNoLogLine = "(shell with no terminal: its input is not in the log)"
)

// SSHPanel is the part of the client of the panel for the SSH shell (panel.Client).
type SSHPanel interface {
	SessionLog
	// OpenSSHSession asks the panel for a session and gives its ID. A refusal is a
	// *panel.StatusError with the reason.
	OpenSSHSession(ctx context.Context, s panel.SSHSession) (string, error)
}

// sshListener is the socket of the SSH relay of one website user.
type sshListener struct {
	uid, gid     int
	siteID, user string
	l            *net.UnixListener
	// dev and ino identify the socket file of the listener.
	dev, ino uint64
	// pending counts the connections that did not start a session yet.
	pending atomic.Int32
	// revoked is true when the website user lost the SSH shell. A session that started at the
	// same time then closes too.
	revoked atomic.Bool
}

func (d *Deps) sshSocketDir() string {
	if d.SSHSocketDir != "" {
		return d.SSHSocketDir
	}
	return quadlet.SSHSocketDir
}

// sshSocket gives the socket of the SSH relay of a UID.
func (d *Deps) sshSocket(uid int) string {
	return filepath.Join(d.sshSocketDir(), strconv.Itoa(uid), sshwire.SocketName)
}

// ServeSSH makes the sockets of the SSH relay, and closes them when ctx ends. It does nothing
// in an agent with no root helper or no panel.
func (d *Deps) ServeSSH(ctx context.Context) {
	if d.Gate == nil || d.SSHPanel == nil {
		return
	}
	d.syncSSH()
	context.AfterFunc(ctx, d.closeSSH)
}

// closeSSH closes the sockets of the SSH relay. The open sessions end when Stopping closes.
func (d *Deps) closeSSH() {
	d.sshMu.Lock()
	defer d.sshMu.Unlock()
	d.sshClosed = true
	for uid, sl := range d.sshListeners {
		sl.l.Close()
		delete(d.sshListeners, uid)
	}
}

// syncSSH makes a socket in the directory of each website user that the root helper made, and
// closes the socket and the SSH sessions of a user whose directory or website is gone. The
// worker cannot list the directory of the sockets, so it examines the UID of each website.
func (d *Deps) syncSSH() {
	if d.Gate == nil || d.SSHPanel == nil {
		return
	}
	d.sshMu.Lock()
	defer d.sshMu.Unlock()
	if d.sshClosed {
		return
	}
	sites, err := d.State.All()
	if err != nil {
		slog.Warn("SSH: read the websites", "err", err)
		return
	}
	type shellUser struct {
		site *Site
		gid  int
	}
	want := map[int]shellUser{}
	for _, site := range sites {
		uid, err := d.Host.LookupUID(site.UnixUser)
		if err != nil {
			continue
		}
		gid, err := d.Host.GID(site.UnixUser)
		if err != nil || uid < minWebsiteID || gid < minWebsiteID {
			continue
		}
		if fi, err := os.Stat(filepath.Dir(d.sshSocket(uid))); err != nil || !fi.IsDir() {
			continue
		}
		want[uid] = shellUser{site: site, gid: gid}
	}
	for uid, sl := range d.sshListeners {
		w, ok := want[uid]
		if ok && w.site.ID == sl.siteID && w.site.UnixUser == sl.user && w.gid == sl.gid {
			if dev, ino, ok := socketID(d.sshSocket(uid)); ok && dev == sl.dev && ino == sl.ino {
				delete(want, uid)
				continue
			}
			// The root helper made the directory again, or the socket is gone. The listener
			// closes before the new socket exists, and it does not remove the path (finding 3).
			// The open sessions continue.
			sl.l.Close()
			delete(d.sshListeners, uid)
			continue
		}
		sl.revoked.Store(true)
		sl.l.Close()
		delete(d.sshListeners, uid)
		n := d.closeSiteSessions(sshSessionsOfUser(sl.user), sshChanged)
		slog.Info("SSH: closed the socket of a website user", "user", sl.user, "sessions", n)
	}
	if d.sshListeners == nil {
		d.sshListeners = map[int]*sshListener{}
	}
	for uid, w := range want {
		sl, err := d.listenSSH(uid, w.gid, w.site)
		if err != nil {
			slog.Warn("SSH: make the socket of a website user", "user", w.site.UnixUser, "err", err)
			continue
		}
		d.sshListeners[uid] = sl
		go d.acceptSSH(sl)
	}
}

// listenSSH makes the socket of a website user. The caller holds sshMu.
func (d *Deps) listenSSH(uid, gid int, site *Site) (*sshListener, error) {
	path := d.sshSocket(uid)
	if err := os.Remove(path); err != nil && !os.IsNotExist(err) {
		return nil, err
	}
	l, err := net.ListenUnix("unix", &net.UnixAddr{Name: path, Net: "unix"})
	if err != nil {
		return nil, err
	}
	// A close must not remove the path: a new socket can have it then (finding 3).
	l.SetUnlinkOnClose(false)
	// The directory lets in only the website user and the worker.
	if err := os.Chmod(path, 0o666); err != nil {
		l.Close()
		return nil, err
	}
	dev, ino, ok := socketID(path)
	if !ok {
		l.Close()
		return nil, fmt.Errorf("the socket %s is not there", path)
	}
	return &sshListener{uid: uid, gid: gid, siteID: site.ID, user: site.UnixUser, l: l, dev: dev, ino: ino}, nil
}

// socketID gives the device and the inode of a socket file.
func socketID(path string) (dev, ino uint64, ok bool) {
	fi, err := os.Lstat(path)
	if err != nil || fi.Mode().Type() != os.ModeSocket {
		return 0, 0, false
	}
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return 0, 0, false
	}
	return uint64(st.Dev), st.Ino, true
}

// takeSlot adds one to n when n is less than max.
func takeSlot(n *atomic.Int32, max int32) bool {
	for {
		v := n.Load()
		if v >= max {
			return false
		}
		if n.CompareAndSwap(v, v+1) {
			return true
		}
	}
}

// siteRate is a token bucket for each website.
type siteRate struct {
	mu      sync.Mutex
	buckets map[string]*rateBucket
}

// rateBucket has the tokens of one website at the time at.
type rateBucket struct {
	tokens float64
	at     time.Time
}

// take takes one token of the website, and gives false when the website has no token. The
// bucket of a website holds burst tokens, and gets perMinute tokens each minute.
func (r *siteRate) take(websiteID string, now time.Time, perMinute, burst int) bool {
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.buckets == nil {
		r.buckets = map[string]*rateBucket{}
	}
	b, ok := r.buckets[websiteID]
	if !ok {
		b = &rateBucket{tokens: float64(burst), at: now}
		r.buckets[websiteID] = b
	}
	if now.After(b.at) {
		b.tokens = min(float64(burst), b.tokens+now.Sub(b.at).Minutes()*float64(perMinute))
		b.at = now
	}
	if b.tokens < 1 {
		return false
	}
	b.tokens--
	return true
}

// acceptSSH accepts the connections of the relay on the socket of a website user, until the
// socket closes.
func (d *Deps) acceptSSH(sl *sshListener) {
	peerCred := d.sshPeerCred
	if peerCred == nil {
		peerCred = gate.PeerCred
	}
	for {
		conn, err := sl.l.AcceptUnix()
		if errors.Is(err, net.ErrClosed) {
			return
		}
		if err != nil {
			slog.Warn("SSH: accept a connection", "user", sl.user, "err", err)
			time.Sleep(100 * time.Millisecond)
			continue
		}
		// The directory lets in only the website user. The kernel tells the user and the group
		// of the relay too. With uid 0, gVisor did not give the credentials of the session.
		uid, gid, err := peerCred(conn)
		if err != nil || uid != uint32(sl.uid) || gid != uint32(sl.gid) {
			if err == nil && uid == 0 {
				slog.Warn("SSH: refused a connection: gVisor did not pass the credentials of the session (host-uds)", "user", sl.user)
			}
			slog.Warn("SSH: refused a connection", "uid", uid, "gid", gid, "want", fmt.Sprintf("%d:%d", sl.uid, sl.gid), "err", err)
			conn.Close()
			continue
		}
		if !takeSlot(&sl.pending, sshHandshakesPerUser) {
			refuseSSH(conn, "Too many SSH connections of this website are opening now. Try again later.")
			continue
		}
		if !takeSlot(&d.sshHandshaking, sshHandshakes) {
			sl.pending.Add(-1)
			refuseSSH(conn, "Too many SSH connections are opening now. Try again later.")
			continue
		}
		go d.serveSSHConn(sl, conn)
	}
}

// refuseSSH sends the reason to the relay and closes the connection.
func refuseSSH(conn net.Conn, reason string) {
	(&sshPeer{conn: conn}).Finish(reason, nil)
}

// serveSSHConn reads the hello of the relay, asks the panel, and starts the session. Each refusal
// before the start sends the reason to the relay.
func (d *Deps) serveSSHConn(sl *sshListener, conn *net.UnixConn) {
	handshake := true
	endHandshake := func() {
		if handshake {
			handshake = false
			sl.pending.Add(-1)
			d.sshHandshaking.Add(-1)
		}
	}
	defer endHandshake()
	conn.SetReadDeadline(time.Now().Add(sshHelloWait))
	kind, p, err := sshwire.Read(conn, sshwire.MaxHello)
	if err == nil && kind != sshwire.Hello {
		err = sshwire.ErrFrame
	}
	var hello sshwire.HelloMsg
	if err == nil {
		hello, err = sshwire.DecodeHello(p)
	}
	if err != nil {
		slog.Warn("SSH: the relay sent no valid hello", "user", sl.user, "err", err)
		refuseSSH(conn, sshBadHello)
		return
	}
	conn.SetReadDeadline(time.Time{})
	req, err := sshMode(hello)
	if err != nil {
		refuseSSH(conn, err.Error())
		return
	}
	site, err := d.State.Get(sl.siteID)
	if err != nil || site == nil || site.UnixUser != sl.user || sl.revoked.Load() {
		refuseSSH(conn, "The SSH shell of this website is not available now.")
		return
	}
	if site.Stopped {
		refuseSSH(conn, "The website is stopped. Start it in the panel.")
		return
	}
	if !d.sshSlots.start(site.ID, sshSiteSlots) {
		refuseSSH(conn, fmt.Sprintf("%d SSH sessions of this website are open now. Close one first.", sshSiteSlots))
		return
	}
	if !takeSlot(&d.sshOpen, sshServerSlots) {
		d.sshSlots.end(site.ID)
		refuseSSH(conn, "Too many SSH sessions are open on this server now. Try again later.")
		return
	}
	release := sync.OnceFunc(func() {
		d.sshSlots.end(site.ID)
		d.sshOpen.Add(-1)
	})
	// A session that the slots refuse does not count. A session that the panel refuses counts.
	if !d.sshOpens.take(site.ID, time.Now(), sshOpensPerMinute, sshOpensBurst) {
		release()
		refuseSSH(conn, sshTooMany)
		return
	}

	// The panel approves the session, and records the command before it runs.
	open := panel.SSHSession{WebsiteID: site.ID, UnixUser: site.UnixUser, Mode: req.mode.String(), Command: req.logLine, ClientAddress: req.client}
	if req.pty {
		open.Term, open.Cols, open.Rows = req.term, int(req.size.Cols), int(req.size.Rows)
	}
	ctx, cancel := context.WithTimeout(context.Background(), sshOpenWait)
	id, err := d.SSHPanel.OpenSSHSession(ctx, open)
	cancel()
	if err == nil && validate.ID(id) != nil {
		err = errors.New("the panel sent a session ID that is not valid")
	}
	if err != nil {
		release()
		var refused *panel.StatusError
		if errors.As(err, &refused) {
			reason := refused.Message
			if reason == "" {
				reason = sshRefused
			}
			slog.Info("SSH: the panel refused a session", "website", site.ID, "status", refused.Status, "reason", reason)
			refuseSSH(conn, reason)
			return
		}
		slog.Warn("SSH: ask the panel for a session", "website", site.ID, "err", err)
		refuseSSH(conn, sshNoPanel)
		return
	}

	idle, both := sshIdle, false
	if !req.pty {
		idle, both = sshIdleNoPTY, true
	}
	peer := &sshPeer{conn: conn, tty: hello.TTY, resultWait: idle}
	s, err := d.startSession(context.Background(), sessionSpec{ID: id, Site: site, Kind: "ssh", Mode: req.mode, Command: req.cmd,
		PTY: req.pty, Size: req.size, Term: req.term, Log: d.SSHPanel, Release: release, StoppedText: sshStopped,
		Idle: idle, IdleBothWays: both, Max: sshMax}, peer)
	if err != nil {
		release()
		reason := "The session did not start: " + err.Error()
		now := time.Now().UTC()
		ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
		if err := d.SSHPanel.TerminalEnd(ctx, id, panel.TerminalEnd{Reason: reason, StartedAt: now, EndedAt: now}); err != nil {
			slog.Error("SSH: report the end of a session", "session", id, "err", err)
		}
		cancel()
		refuseSSH(conn, reason)
		return
	}
	endHandshake()
	// syncSSH closes the sessions of a user that lost the shell. It can do that while this
	// session starts: the session is in the list of the sessions now, or the flag is set.
	if sl.revoked.Load() {
		s.end(sshChanged, nil)
	}
	go peer.read(s)
	go s.run()
}

// sshRequest is what an SSH session runs, from the hello of the relay.
type sshRequest struct {
	mode sessionMode
	// cmd is the command, or "" for a shell.
	cmd string
	// logLine is the first line of the command log, or "".
	logLine string
	pty     bool
	term    string
	size    execx.TerminalSize
	// client is the IP address of the SSH client, or "".
	client string
}

// sshMode gives what an SSH session runs. The relay is not trusted, so sshMode checks each
// fact. The client chooses the command, and the website user can run each command in the
// container, so the command needs only to be valid text that fits in the log.
func sshMode(h sshwire.HelloMsg) (sshRequest, error) {
	cmd := ""
	if h.Command != nil {
		cmd = *h.Command
	}
	if !utf8.ValidString(cmd) || strings.ContainsRune(cmd, 0) {
		return sshRequest{}, errors.New("The command is not valid text.")
	}
	r := sshRequest{pty: h.TTY}
	// The panel accepts an address with no zone.
	if addr, err := netip.ParseAddr(h.Client); err == nil {
		r.client = addr.WithZone("").String()
	}
	fields := strings.Fields(cmd)
	switch {
	case len(fields) == 0 && h.TTY:
		r.mode = modeShell
	case len(fields) == 0:
		r.mode, r.logLine = modeExec, sshNoLogLine
	case fields[0] == "internal-sftp":
		// The SFTP subsystem of sshd. The panel has the session, with no line in the log.
		r.mode, r.pty = modeSFTP, false
	default:
		line, cut := termlog.OneLine(cmd, validate.MaxSshCommandChars)
		if cut {
			return sshRequest{}, fmt.Errorf("The command is longer than %d characters. Copy a script to the website and run it.", validate.MaxSshCommandChars)
		}
		r.mode, r.cmd, r.logLine = modeExec, cmd, line
		if h.TTY {
			r.mode = modeCommand
		}
	}
	if r.pty {
		r.term = "xterm-256color"
		if validate.TerminalType(h.Term) == nil {
			r.term = h.Term
		}
		cols, rows := h.Cols, h.Rows
		if cols <= 0 {
			cols = 80
		}
		if rows <= 0 {
			rows = 24
		}
		r.size = clampSize(cols, rows)
	}
	return r, nil
}

// clampSize gives the nearest size that the sessions accept.
func clampSize(cols, rows int) execx.TerminalSize {
	return execx.TerminalSize{Cols: uint16(min(max(cols, 10), 1000)), Rows: uint16(min(max(rows, 2), 500))}
}

// sshPeer is the relay of an SSH session.
type sshPeer struct {
	conn net.Conn
	// tty is true when the session of sshd has a terminal.
	tty bool
	// resultWait is the longest time that the relay can take to read the exit code of a
	// command that ended by itself: the idle time of the session.
	resultWait time.Duration
	wmu        sync.Mutex
}

func (p *sshPeer) Output(b []byte) error {
	p.wmu.Lock()
	defer p.wmu.Unlock()
	return sshwire.Write(p.conn, sshwire.Output, b)
}

func (p *sshPeer) ErrOutput(b []byte) error {
	p.wmu.Lock()
	defer p.wmu.Unlock()
	return sshwire.Write(p.conn, sshwire.ErrOutput, b)
}

// Finish sends the exit code, or the reason, and closes the connection. When the agent closes
// the session, a relay that does not read stops an output that waits, and Finish, after
// sshCloseWait. When the command ended by itself, the last output can still wait in the
// connection for a slow SSH client, before the exit code: Finish then waits for the relay for
// the idle time of the session. The end report does not wait for Finish.
func (p *sshPeer) Finish(reason string, exit *int) {
	wait := sshCloseWait
	if exit != nil {
		wait = max(wait, p.resultWait)
	}
	p.conn.SetWriteDeadline(time.Now().Add(wait))
	p.wmu.Lock()
	m := sshwire.ResultMsg{Exit: exit}
	if exit == nil {
		m.Reason = reason
	}
	sshwire.WriteResult(p.conn, m)
	p.wmu.Unlock()
	p.conn.Close()
}

// read copies the input of the relay to the session. A frame that is not valid, or that is in
// the wrong order, ends the session.
func (p *sshPeer) read(s *siteSession) {
	inputEnded := false
	for {
		kind, b, err := sshwire.Read(p.conn, sshwire.MaxData)
		if err != nil && !errors.Is(err, sshwire.ErrFrame) {
			// The relay stops when the SSH client goes away.
			s.end("The SSH client closed the session.", nil)
			return
		}
		valid := err == nil
		switch {
		case !valid:
		case kind == sshwire.Input && !inputEnded:
			if err := s.input(b); err != nil {
				return
			}
			continue
		case kind == sshwire.InputEnd && !p.tty && !inputEnded:
			inputEnded = true
			s.closeInput()
			continue
		case kind == sshwire.Resize && p.tty:
			size, err := sshwire.DecodeSize(b)
			if err != nil {
				break
			}
			// A size of 0 has no meaning. The SFTP mode has no pseudo-terminal, and ignores it.
			if size.Cols > 0 && size.Rows > 0 {
				s.resize(clampSize(int(size.Cols), int(size.Rows)))
			}
			continue
		}
		slog.Warn("SSH: the relay sent a frame that is not valid", "session", s.spec.ID, "type", string(rune(kind)), "err", err)
		s.end("The SSH relay sent data that is not valid.", nil)
		return
	}
}

// syncSSHDirs makes the directory of the socket of each website user with the SSH shell, and
// removes the directories of the other users. shell has the GID of each UID. Only the root
// helper calls it (SyncSftpUsers).
func (d *Deps) syncSSHDirs(shell map[int]int) error {
	dir := d.sshSocketDir()
	// Each user can pass through the directory, but no user can list it.
	if err := os.MkdirAll(dir, 0o711); err != nil {
		return err
	}
	if err := os.Chmod(dir, 0o711); err != nil {
		return err
	}
	for uid, gid := range shell {
		path := filepath.Join(dir, strconv.Itoa(uid))
		if err := os.Mkdir(path, 0o750); err != nil && !os.IsExist(err) {
			return err
		}
		fi, err := os.Lstat(path)
		if err != nil {
			return err
		}
		if !fi.IsDir() {
			return fmt.Errorf("SSH: %s is not a directory", path)
		}
		// The worker owns the directory, and the group of the website user can open it. Only
		// root can give a directory to a different user. A test is not root.
		if os.Geteuid() == 0 {
			if err := os.Lchown(path, d.SSHDirOwner, gid); err != nil {
				return err
			}
		}
		if err := os.Chmod(path, 0o750); err != nil {
			return err
		}
	}
	entries, err := os.ReadDir(dir)
	if err != nil {
		return err
	}
	for _, e := range entries {
		uid, err := strconv.Atoi(e.Name())
		if err != nil || strconv.Itoa(uid) != e.Name() {
			continue
		}
		if _, ok := shell[uid]; ok {
			continue
		}
		path := filepath.Join(dir, e.Name())
		if fi, err := os.Lstat(path); err != nil || !fi.IsDir() {
			continue
		}
		if err := os.RemoveAll(path); err != nil {
			return err
		}
	}
	return nil
}
