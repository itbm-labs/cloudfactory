package actions

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"net"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/panel"
	"github.com/itbm/cloudfactory/agent/internal/sshwire"
)

// The tests of the SSH shell (ssh.go). The test is the SSH relay of the SFTP container: it
// connects to the socket of the website user and sends the frames of the relay.

const (
	// sshExecStart is the start of each SSH session with no terminal.
	sshExecStart = asSite + "env XDG_RUNTIME_DIR=/run/user/20001 podman exec -i --detach-keys= --workdir /app -e HOME=/tmp cf-acme_x7k2 sh -c "
	// sshShellStart is the start of each SSH session with the terminal type xterm.
	sshShellStart = asSite + "env XDG_RUNTIME_DIR=/run/user/20001 podman exec -it --detach-keys= --workdir /app -e TERM=xterm -e HOME=/tmp cf-acme_x7k2 sh -c "
)

// sshPanel is the panel of an SSH test.
type sshPanel struct {
	mu    sync.Mutex
	opens []panel.SSHSession
	// open answers OpenSSHSession. Nil gives a new session.
	open     func(panel.SSHSession) (string, error)
	commands []string
	err      error
	ends     []panel.TerminalEnd
	ended    chan panel.TerminalEnd
}

func (p *sshPanel) OpenSSHSession(_ context.Context, s panel.SSHSession) (string, error) {
	p.mu.Lock()
	p.opens = append(p.opens, s)
	open := p.open
	p.mu.Unlock()
	if open != nil {
		return open(s)
	}
	return sessionID, nil
}

func (p *sshPanel) TerminalCommands(_ context.Context, _ string, commands []panel.TerminalCommand) error {
	p.mu.Lock()
	defer p.mu.Unlock()
	if err := panelRefusesCommands(commands); err != nil {
		return err
	}
	if p.err != nil {
		return p.err
	}
	for _, c := range commands {
		p.commands = append(p.commands, c.Command)
	}
	return nil
}

func (p *sshPanel) TerminalEnd(_ context.Context, _ string, e panel.TerminalEnd) error {
	if err := panelRefusesEnd(e); err != nil {
		return err
	}
	p.mu.Lock()
	for _, c := range e.Commands {
		p.commands = append(p.commands, c.Command)
	}
	p.ends = append(p.ends, e)
	p.mu.Unlock()
	p.ended <- e
	return nil
}

func (p *sshPanel) answer(open func(panel.SSHSession) (string, error)) {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.open = open
}

func (p *sshPanel) setErr(err error) {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.err = err
}

// sessions gives the requests for a session that the panel got.
func (p *sshPanel) sessions() []panel.SSHSession {
	p.mu.Lock()
	defer p.mu.Unlock()
	return slices.Clone(p.opens)
}

func (p *sshPanel) waitEnd(t *testing.T) panel.TerminalEnd {
	t.Helper()
	select {
	case e := <-p.ended:
		return e
	case <-time.After(10 * time.Second):
		t.Fatal("the session did not end")
	}
	return panel.TerminalEnd{}
}

// peerCred is the user and the group of the relay for the kernel in a test.
type peerCred struct{ uid, gid atomic.Uint32 }

func (c *peerCred) set(uid, gid uint32) {
	c.uid.Store(uid)
	c.gid.Store(gid)
}

// sshDeps gives a worker with the test website, whose user has the SSH shell. The worker
// serves the socket of the relay.
func sshDeps(t *testing.T) (*Deps, *execx.Fake, *sshPanel, *peerCred) {
	t.Helper()
	cred := &peerCred{}
	cred.set(20001, 20001)
	d, f, p := sshDepsWith(t, func(net.Conn) (uint32, uint32, error) { return cred.uid.Load(), cred.gid.Load(), nil })
	return d, f, p, cred
}

// sshDepsWith is sshDeps with the hook for the user and the group of the relay. With no hook,
// the kernel gives them.
func sshDepsWith(t *testing.T, peerCred func(net.Conn) (uint32, uint32, error)) (*Deps, *execx.Fake, *sshPanel) {
	t.Helper()
	d, f, _ := withSite(t)
	p := &sshPanel{ended: make(chan panel.TerminalEnd, 16)}
	d.SSHPanel = p
	d.sshPeerCred = peerCred
	ctx, cancel := context.WithCancel(context.Background())
	t.Cleanup(func() {
		cancel()
		d.closeSiteSessions(func(*siteSession) bool { return true }, "The test ended.")
		d.WaitSessions(10 * time.Second)
	})
	d.ServeSSH(ctx)
	setShell(t, d, true)
	f.Calls, f.Inputs = nil, nil
	return d, f, p
}

// setShell turns the SSH shell of the test website on or off. SFTP stays on.
func setShell(t *testing.T, d *Deps, on bool) {
	t.Helper()
	if err := run(t)(d.SetSftp(&agentv1.SetSftpRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Enabled: true, Shell: on, AuthorizedKeys: []string{sshKey}})); err != nil {
		t.Fatal(err)
	}
}

// sshClient is the SSH relay of a test.
type sshClient struct {
	t    *testing.T
	conn net.Conn
	// out and errOut are the outputs that the client got.
	out, errOut strings.Builder
}

// connectSSH connects to the socket of the test website user.
func connectSSH(t *testing.T, d *Deps) *sshClient {
	t.Helper()
	conn, err := net.Dial("unix", d.sshSocket(20001))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { conn.Close() })
	return &sshClient{t: t, conn: conn}
}

// dialSSH connects and sends the hello.
func dialSSH(t *testing.T, d *Deps, h sshwire.HelloMsg) *sshClient {
	t.Helper()
	c := connectSSH(t, d)
	h.V = sshwire.Version
	b, err := json.Marshal(h)
	if err != nil {
		t.Fatal(err)
	}
	c.send(sshwire.Hello, b)
	return c
}

func (c *sshClient) send(kind byte, p []byte) {
	c.t.Helper()
	if err := sshwire.Write(c.conn, kind, p); err != nil {
		c.t.Fatal(err)
	}
}

// next reads one frame and keeps the outputs. The end of the connection gives kind 0.
func (c *sshClient) next() (byte, []byte) {
	c.t.Helper()
	c.conn.SetReadDeadline(time.Now().Add(10 * time.Second))
	kind, p, err := sshwire.Read(c.conn, sshwire.MaxData)
	if errors.Is(err, io.EOF) {
		return 0, nil
	}
	if err != nil {
		c.t.Fatal(err)
	}
	switch kind {
	case sshwire.Output:
		c.out.Write(p)
	case sshwire.ErrOutput:
		c.errOut.Write(p)
	case sshwire.Result:
	default:
		c.t.Fatalf("the agent sent the frame %q", kind)
	}
	return kind, p
}

// readUntil reads output until it has text.
func (c *sshClient) readUntil(text string) {
	c.t.Helper()
	for !strings.Contains(c.out.String(), text) {
		if kind, _ := c.next(); kind == 0 || kind == sshwire.Result {
			c.t.Fatalf("the session ended before %q: %q", text, c.out.String())
		}
	}
}

// result reads the frames until the result.
func (c *sshClient) result() sshwire.ResultMsg {
	c.t.Helper()
	for {
		kind, p := c.next()
		if kind == 0 {
			c.t.Fatal("the connection closed with no result")
		}
		if kind != sshwire.Result {
			continue
		}
		m, err := sshwire.DecodeResult(p)
		if err != nil {
			c.t.Fatal(err)
		}
		if kind, _ := c.next(); kind != 0 {
			c.t.Errorf("a frame after the result: %q", kind)
		}
		return m
	}
}

// refused reads the result of a session that did not start, and gives its reason.
func (c *sshClient) refused() string {
	c.t.Helper()
	m := c.result()
	if m.Exit != nil {
		c.t.Errorf("exit code %d", *m.Exit)
	}
	return m.Reason
}

// sshShell opens an SSH shell and waits for the prompt.
func sshShell(t *testing.T, d *Deps) *sshClient {
	t.Helper()
	c := dialSSH(t, d, sshwire.HelloMsg{TTY: true, Term: "xterm", Cols: 80, Rows: 24})
	c.readUntil("app$ ")
	return c
}

func sshWait(t *testing.T, what string, ok func() bool) {
	t.Helper()
	for deadline := time.Now().Add(10 * time.Second); !ok(); time.Sleep(10 * time.Millisecond) {
		if time.Now().After(deadline) {
			t.Fatalf("%s: no", what)
		}
	}
}

// sshSlotsFree reports whether the SSH sessions gave back their slots.
func sshSlotsFree(d *Deps) bool {
	if d.sshOpen.Load() != 0 || d.sshHandshaking.Load() != 0 {
		return false
	}
	taken := 0
	for taken < sshSiteSlots && d.sshSlots.start(websiteID, sshSiteSlots) {
		taken++
	}
	for range taken {
		d.sshSlots.end(websiteID)
	}
	return taken == sshSiteSlots
}

func strPtr(s string) *string { return &s }

func TestTheSSHShellRunsInTheContainerOfTheWebsite(t *testing.T) {
	d, f, p, _ := sshDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshShellStart, Output: "app$ "})
	c := dialSSH(t, d, sshwire.HelloMsg{TTY: true, Term: "xterm", Cols: 100, Rows: 30, Client: "203.0.113.5"})
	c.readUntil("app$ ")
	c.send(sshwire.Input, []byte("ls\r"))
	c.readUntil("ls\r\napp$ ")
	c.send(sshwire.Resize, []byte(`{"cols":120,"rows":40}`))
	// A size of 0 has no effect.
	c.send(sshwire.Resize, []byte(`{"cols":0,"rows":40}`))
	c.send(sshwire.Input, []byte("wp plugin list\r"))
	c.readUntil("wp plugin list\r\napp$ ")
	c.send(sshwire.Input, []byte("exit\r"))
	if m := c.result(); m.Exit == nil || *m.Exit != 0 || m.Reason != "" {
		t.Errorf("result %+v", m)
	}

	end := p.waitEnd(t)
	if end.Reason != "The shell ended." || end.ExitCode == nil || *end.ExitCode != 0 {
		t.Errorf("end %+v", end)
	}
	head := strings.SplitN(end.Recording, "\n", 2)[0]
	if !strings.Contains(head, `"height":30,`) || !strings.Contains(head, `"TERM":"xterm"`) || !strings.Contains(end.Recording, `"r","120x40"]`) {
		t.Errorf("recording %q", end.Recording)
	}
	if got := p.sessions(); len(got) != 1 || got[0] != (panel.SSHSession{WebsiteID: websiteID, UnixUser: "acme_x7k2", Mode: "shell", Term: "xterm", Cols: 100, Rows: 30, ClientAddress: "203.0.113.5"}) {
		t.Errorf("sessions %+v", got)
	}
	p.mu.Lock()
	if want := []string{"ls", "wp plugin list"}; !slices.Equal(p.commands, want) {
		t.Errorf("commands %q, want %q", p.commands, want)
	}
	p.mu.Unlock()
	// The shell runs as the website user, with podman exec in the container of the website.
	if call, _ := called(f, sshShellStart); call != sshShellStart+terminalShell+" sh "+sessionID+" 1800" {
		t.Errorf("call %q", call)
	}
	if sizes, want := f.TerminalSizes(), []execx.TerminalSize{{Cols: 100, Rows: 30}, {Cols: 120, Rows: 40}}; !slices.Equal(sizes, want) {
		t.Errorf("sizes %v, want %v", sizes, want)
	}
	// The shell ended by itself, so the agent does not stop it.
	if c, _ := called(f, terminalStop); c != "" {
		t.Errorf("call %q", c)
	}
	d.WaitSessions(10 * time.Second)
	sshWait(t, "the slots are free", func() bool { return sshSlotsFree(d) })
}

func TestAnSSHCommandIsInTheLogBeforeItRuns(t *testing.T) {
	d, f, p, _ := sshDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshExecStart, Output: "sent 1.2K bytes"})
	command := "rsync --server -logDtpre.iLsfxCIvu . public/"
	var ranBefore atomic.Bool
	p.answer(func(panel.SSHSession) (string, error) {
		ranBefore.Store(f.Called(sshExecStart))
		return sessionID, nil
	})
	c := dialSSH(t, d, sshwire.HelloMsg{Command: &command, Client: "2001:db8::5"})
	c.send(sshwire.InputEnd, nil)
	if m := c.result(); m.Exit == nil || *m.Exit != 0 || c.out.String() != "sent 1.2K bytes" {
		t.Errorf("result %+v, output %q", m, c.out.String())
	}
	if got := p.sessions(); len(got) != 1 || got[0] != (panel.SSHSession{WebsiteID: websiteID, UnixUser: "acme_x7k2", Mode: "exec", Command: command, ClientAddress: "2001:db8::5"}) {
		t.Errorf("sessions %+v", got)
	}
	if ranBefore.Load() {
		t.Error("the command ran before the panel had it")
	}
	if call, _ := called(f, sshExecStart); call != sshExecStart+sessionCommand+" sh "+sessionID+" "+command {
		t.Errorf("call %q", call)
	}
	// With no terminal, the session has no recording, and the log has only the command line.
	if end := p.waitEnd(t); end.Reason != "The command ended." || end.ExitCode == nil || *end.ExitCode != 0 || end.Recording != "" || len(end.Commands) != 0 {
		t.Errorf("end %+v", end)
	}

	// The panel refuses the session: nothing runs, and the client gets the reason.
	d.WaitSessions(10 * time.Second)
	f.Rules = nil
	for _, tc := range []struct {
		err    error
		id     string
		reason string
	}{
		{err: &panel.StatusError{Status: 409, Message: "The SSH shell of this website is off. Turn it on in the panel."}, reason: "The SSH shell of this website is off. Turn it on in the panel."},
		{err: &panel.StatusError{Status: 422, Message: "The command field must not be greater than 8000 characters."}, reason: "The command field must not be greater than 8000 characters."},
		{err: &panel.StatusError{Status: 404}, reason: "The panel refused the session."},
		{err: context.DeadlineExceeded, reason: "The panel did not answer. Try again later."},
		{id: "../x", reason: "The panel did not answer. Try again later."},
	} {
		p.answer(func(panel.SSHSession) (string, error) { return tc.id, tc.err })
		c := dialSSH(t, d, sshwire.HelloMsg{Command: &command})
		if reason := c.refused(); reason != tc.reason {
			t.Errorf("reason %q, want %q", reason, tc.reason)
		}
	}
	if n := strings.Count(strings.Join(f.Calls, "\n"), sshExecStart); n != 1 {
		t.Errorf("%d commands ran", n)
	}
	sshWait(t, "the slots are free", func() bool { return sshSlotsFree(d) })
}

func TestAnSSHExecGetsTheEndOfItsInputAndKeepsStderrApart(t *testing.T) {
	d, f, p, _ := sshDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshExecStart, Output: "ok refs/heads/main\n", Err: errors.New("remote: deployed"), Exit: 3})
	command := "git-receive-pack '/app/repo.git'"
	c := dialSSH(t, d, sshwire.HelloMsg{Command: &command})
	pack := []byte("PACK\x00\x10\x11\x04\xff")
	c.send(sshwire.Input, pack)
	c.send(sshwire.Input, []byte("0000"))
	c.send(sshwire.InputEnd, nil)
	if m := c.result(); m.Exit == nil || *m.Exit != 3 {
		t.Errorf("result %+v", m)
	}
	if c.out.String() != "ok refs/heads/main\n" || c.errOut.String() != "remote: deployed" {
		t.Errorf("stdout %q, stderr %q", c.out.String(), c.errOut.String())
	}
	if _, input := called(f, sshExecStart); input != string(pack)+"0000" {
		t.Errorf("input %q", input)
	}
	if end := p.waitEnd(t); end.Reason != "The command ended." || end.ExitCode == nil || *end.ExitCode != 3 {
		t.Errorf("end %+v", end)
	}
	// The agent stops no command that ended by itself.
	if c, _ := called(f, terminalStop); c != "" {
		t.Errorf("call %q", c)
	}
}

// A shell with no terminal, for example "ssh -T host < script": the log has a fixed line,
// because the commands come from the input.
func TestAnSSHShellWithNoTerminal(t *testing.T) {
	d, f, p, _ := sshDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshExecStart, Output: "done\n"})
	c := dialSSH(t, d, sshwire.HelloMsg{})
	c.send(sshwire.Input, []byte("cd public && ls\n"))
	c.send(sshwire.InputEnd, nil)
	if m := c.result(); m.Exit == nil || *m.Exit != 0 {
		t.Errorf("result %+v", m)
	}
	if got := p.sessions(); len(got) != 1 || got[0].Mode != "exec" || got[0].Command != "(shell with no terminal: its input is not in the log)" {
		t.Errorf("sessions %+v", got)
	}
	if call, input := called(f, sshExecStart); call != sshExecStart+terminalShell+" sh "+sessionID+" 0" || input != "cd public && ls\n" {
		t.Errorf("call %q, input %q", call, input)
	}
	if end := p.waitEnd(t); end.Reason != "The shell ended." {
		t.Errorf("end %+v", end)
	}
}

func TestTheSFTPOfAShellUserRunsInTheContainer(t *testing.T) {
	d, f, p, _ := sshDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshExecStart, Output: "\x00\x00\x00\x05\x02\x00\x00\x00\x03"})
	// The SFTP subsystem of sshd: "Subsystem sftp internal-sftp".
	command := "internal-sftp"
	c := dialSSH(t, d, sshwire.HelloMsg{Command: &command, Client: "203.0.113.5"})
	c.send(sshwire.Input, []byte("\x00\x00\x00\x05\x01\x00\x00\x00\x03"))
	c.send(sshwire.InputEnd, nil)
	if m := c.result(); m.Exit == nil || *m.Exit != 0 || c.out.String() != "\x00\x00\x00\x05\x02\x00\x00\x00\x03" {
		t.Errorf("result %+v, output %q", m, c.out.String())
	}
	// The panel has the session, with no command line.
	if got := p.sessions(); len(got) != 1 || got[0] != (panel.SSHSession{WebsiteID: websiteID, UnixUser: "acme_x7k2", Mode: "sftp", ClientAddress: "203.0.113.5"}) {
		t.Errorf("sessions %+v", got)
	}
	if call, _ := called(f, sshExecStart); call != sshExecStart+sessionCommand+" sh "+sessionID+" "+sftpServer {
		t.Errorf("call %q", call)
	}
	if end := p.waitEnd(t); end.Reason != "The SFTP session ended." || len(end.Commands) != 0 || end.Recording != "" {
		t.Errorf("end %+v", end)
	}
	p.mu.Lock()
	defer p.mu.Unlock()
	if len(p.commands) != 0 {
		t.Errorf("commands %q", p.commands)
	}
}

func TestTheAgentRefusesAPeerOfADifferentUserOrGroup(t *testing.T) {
	d, f, p, cred := sshDeps(t)
	for _, ids := range [][2]uint32{{20002, 20001}, {20001, 20002}, {20002, 20002}, {0, 0}, {0, 20001}} {
		cred.set(ids[0], ids[1])
		if !closedWithNoFrame(t, d) {
			t.Errorf("%v: the agent sent a frame", ids)
		}
	}
	if len(p.sessions()) != 0 || len(f.Calls) != 0 {
		t.Errorf("sessions %+v, calls %q", p.sessions(), f.Calls)
	}
	sshWait(t, "the slots are free", func() bool { return sshSlotsFree(d) })
}

// With no test hook, the kernel gives the user and the group of the relay. The test runs as a
// different user than the website user.
func TestTheAgentAsksTheKernelForTheUserOfTheRelay(t *testing.T) {
	if os.Getuid() == 20001 {
		t.Skip("the test runs as the website user")
	}
	d, _, p := sshDepsWith(t, nil)
	if !closedWithNoFrame(t, d) || len(p.sessions()) != 0 {
		t.Error("the agent sent a frame")
	}
}

// closedWithNoFrame connects, sends a hello and reports whether the agent closed the
// connection with no frame.
func closedWithNoFrame(t *testing.T, d *Deps) bool {
	t.Helper()
	c := connectSSH(t, d)
	// The agent can close the connection before the hello arrives.
	sshwire.Write(c.conn, sshwire.Hello, []byte(`{"v":1,"tty":true}`))
	c.conn.SetReadDeadline(time.Now().Add(10 * time.Second))
	_, _, err := sshwire.Read(c.conn, sshwire.MaxData)
	var timeout net.Error
	return err != nil && !errors.Is(err, sshwire.ErrFrame) && !(errors.As(err, &timeout) && timeout.Timeout())
}

func TestTheModeOfAnSSHSession(t *testing.T) {
	long := strings.Repeat("a", 8000)
	for name, tc := range map[string]struct {
		hello sshwire.HelloMsg
		want  sshRequest
		err   string
	}{
		"shell": {
			hello: sshwire.HelloMsg{TTY: true, Term: "screen-256color", Cols: 100, Rows: 30, Client: "203.0.113.5"},
			want:  sshRequest{mode: modeShell, pty: true, term: "screen-256color", size: execx.TerminalSize{Cols: 100, Rows: 30}, client: "203.0.113.5"},
		},
		"a blank command is a shell": {
			hello: sshwire.HelloMsg{Command: strPtr(" \t "), TTY: true, Term: "xterm"},
			want:  sshRequest{mode: modeShell, pty: true, term: "xterm", size: execx.TerminalSize{Cols: 80, Rows: 24}},
		},
		"a shell with no terminal": {
			hello: sshwire.HelloMsg{Term: "xterm", Cols: 100, Rows: 30},
			want:  sshRequest{mode: modeExec, logLine: sshNoLogLine},
		},
		"sftp": {
			hello: sshwire.HelloMsg{Command: strPtr("internal-sftp")},
			want:  sshRequest{mode: modeSFTP},
		},
		"sftp with a terminal": {
			hello: sshwire.HelloMsg{Command: strPtr("internal-sftp -u 0027"), TTY: true, Term: "xterm", Cols: 100, Rows: 30},
			want:  sshRequest{mode: modeSFTP},
		},
		"a command": {
			hello: sshwire.HelloMsg{Command: strPtr("rsync --server -logDtpre.iLsfxCIvu . public/")},
			want:  sshRequest{mode: modeExec, cmd: "rsync --server -logDtpre.iLsfxCIvu . public/", logLine: "rsync --server -logDtpre.iLsfxCIvu . public/"},
		},
		"a command with a terminal": {
			hello: sshwire.HelloMsg{Command: strPtr("top"), TTY: true, Term: "xterm-kitty", Cols: 5000, Rows: 1},
			want:  sshRequest{mode: modeCommand, cmd: "top", logLine: "top", pty: true, term: "xterm-kitty", size: execx.TerminalSize{Cols: 1000, Rows: 2}},
		},
		"a script on one line of the log": {
			hello: sshwire.HelloMsg{Command: strPtr("  cd public\nrm -rf cache\t\u202e  ")},
			want:  sshRequest{mode: modeExec, cmd: "  cd public\nrm -rf cache\t\u202e  ", logLine: `cd public\nrm -rf cache\t\u202e`},
		},
		"8000 characters": {
			hello: sshwire.HelloMsg{Command: strPtr(long)},
			want:  sshRequest{mode: modeExec, cmd: long, logLine: long},
		},
		"a terminal type that is not valid": {
			hello: sshwire.HelloMsg{TTY: true, Term: "xterm;rm -rf /", Cols: 5, Rows: 700},
			want:  sshRequest{mode: modeShell, pty: true, term: "xterm-256color", size: execx.TerminalSize{Cols: 10, Rows: 500}},
		},
		"no terminal type and no size": {
			hello: sshwire.HelloMsg{TTY: true, Cols: -3, Rows: 40},
			want:  sshRequest{mode: modeShell, pty: true, term: "xterm-256color", size: execx.TerminalSize{Cols: 80, Rows: 40}},
		},
		"an address with a zone": {
			hello: sshwire.HelloMsg{Client: "fe80::1%eth0"},
			want:  sshRequest{mode: modeExec, logLine: sshNoLogLine, client: "fe80::1"},
		},
		"an address that is not valid": {
			hello: sshwire.HelloMsg{Client: "203.0.113.5; DROP TABLE"},
			want:  sshRequest{mode: modeExec, logLine: sshNoLogLine},
		},
		"a NUL":                   {hello: sshwire.HelloMsg{Command: strPtr("ls\x00-la")}, err: "The command is not valid text."},
		"text that is not valid":  {hello: sshwire.HelloMsg{Command: strPtr("ls \xff")}, err: "The command is not valid text."},
		"8001 characters":         {hello: sshwire.HelloMsg{Command: strPtr(long + "a")}, err: "The command is longer than 8000 characters. Copy a script to the website and run it."},
		"escapes that do not fit": {hello: sshwire.HelloMsg{Command: strPtr(strings.Repeat("\x1b", 2001))}, err: "The command is longer than 8000 characters. Copy a script to the website and run it."},
	} {
		got, err := sshMode(tc.hello)
		if tc.err != "" {
			if err == nil || err.Error() != tc.err {
				t.Errorf("%s: err %v, want %q", name, err, tc.err)
			}
			continue
		}
		if err != nil || got != tc.want {
			t.Errorf("%s:\n got %+v, %v\nwant %+v", name, got, err, tc.want)
		}
	}
}

func TestSSHRefusesBadHellos(t *testing.T) {
	d, f, p, _ := sshDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshShellStart, Output: "app$ "})
	for name, tc := range map[string]struct {
		kind  byte
		hello string
		want  string
	}{
		"an unknown field":    {sshwire.Hello, `{"v":1,"tty":true,"user":"root"}`, sshBadHello},
		"a different version": {sshwire.Hello, `{"v":2,"tty":true}`, sshBadHello},
		"no JSON":             {sshwire.Hello, `v=1`, sshBadHello},
		"input first":         {sshwire.Input, `ls`, sshBadHello},
		"a NUL":               {sshwire.Hello, `{"v":1,"command":"ls\u0000"}`, "The command is not valid text."},
		"a long command":      {sshwire.Hello, `{"v":1,"command":"` + strings.Repeat("a", 8001) + `"}`, "The command is longer than 8000 characters. Copy a script to the website and run it."},
	} {
		c := connectSSH(t, d)
		c.send(tc.kind, []byte(tc.hello))
		if reason := c.refused(); reason != tc.want {
			t.Errorf("%s: reason %q, want %q", name, reason, tc.want)
		}
	}
	if len(p.sessions()) != 0 || len(f.Calls) != 0 {
		t.Errorf("sessions %+v, calls %q", p.sessions(), f.Calls)
	}

	// A frame in the wrong order ends a session: the end of the input of a terminal.
	c := sshShell(t, d)
	c.send(sshwire.InputEnd, nil)
	if reason := c.refused(); reason != "The SSH relay sent data that is not valid." {
		t.Errorf("reason %q", reason)
	}
	if end := p.waitEnd(t); end.Reason != "The SSH relay sent data that is not valid." {
		t.Errorf("end %+v", end)
	}
	if call, _ := called(f, terminalStop); !strings.HasSuffix(call, " sh "+sessionID) {
		t.Errorf("call %q", call)
	}
	sshWait(t, "the slots are free", func() bool { return sshSlotsFree(d) })
}

func TestTheSSHSessionsHaveLimits(t *testing.T) {
	d, f, p, _ := sshDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshShellStart, Output: "app$ "})
	var open []*sshClient
	for range sshSiteSlots {
		open = append(open, sshShell(t, d))
	}
	// The 5th session of the website.
	c := dialSSH(t, d, sshwire.HelloMsg{TTY: true, Term: "xterm"})
	if reason := c.refused(); reason != "4 SSH sessions of this website are open now. Close one first." {
		t.Errorf("reason %q", reason)
	}
	if n := len(p.sessions()); n != sshSiteSlots {
		t.Errorf("%d sessions", n)
	}
	// A session that ends gives back its slot.
	open[0].send(sshwire.Input, []byte("exit\r"))
	open[0].result()
	sshWait(t, "a slot is free", func() bool { return d.sshOpen.Load() == sshSiteSlots-1 })
	// The sessions of the server.
	d.sshOpen.Store(sshServerSlots)
	c = dialSSH(t, d, sshwire.HelloMsg{TTY: true, Term: "xterm"})
	if reason := c.refused(); reason != "Too many SSH sessions are open on this server now. Try again later." {
		t.Errorf("reason %q", reason)
	}
	d.sshOpen.Store(sshSiteSlots - 1)
	sshShell(t, d)

	// The connections that did not send a hello yet.
	var waiting []*sshClient
	for range sshHandshakesPerUser {
		waiting = append(waiting, connectSSH(t, d))
	}
	sshWait(t, "the handshakes", func() bool { return d.sshHandshaking.Load() == sshHandshakesPerUser })
	c = connectSSH(t, d)
	if reason := c.refused(); reason != "Too many SSH connections of this website are opening now. Try again later." {
		t.Errorf("reason %q", reason)
	}
	for _, w := range waiting {
		w.conn.Close()
	}
	sshWait(t, "no handshakes", func() bool { return d.sshHandshaking.Load() == 0 })
	d.sshHandshaking.Store(sshHandshakes)
	c = connectSSH(t, d)
	if reason := c.refused(); reason != "Too many SSH connections are opening now. Try again later." {
		t.Errorf("reason %q", reason)
	}
	d.sshHandshaking.Store(0)
}

// One website cannot use all the sessions that the panel accepts from the server.
func TestAWebsiteOpensALimitedNumberOfSSHSessionsEachMinute(t *testing.T) {
	d, _, p, _ := sshDeps(t)
	// The panel refuses each session, so the slots come back at once.
	p.answer(func(panel.SSHSession) (string, error) {
		return "", &panel.StatusError{Status: 409, Message: "The SSH shell of this website is off."}
	})
	// The bucket of the website gets no token while the test runs.
	d.sshOpens.mu.Lock()
	d.sshOpens.buckets = map[string]*rateBucket{websiteID: {tokens: sshOpensBurst, at: time.Now().Add(time.Hour)}}
	d.sshOpens.mu.Unlock()
	command := "true"
	for i := range sshOpensBurst {
		if reason := dialSSH(t, d, sshwire.HelloMsg{Command: &command}).refused(); reason != "The SSH shell of this website is off." {
			t.Fatalf("session %d: reason %q", i+1, reason)
		}
	}
	if reason := dialSSH(t, d, sshwire.HelloMsg{Command: &command}).refused(); reason != "Too many SSH sessions opened for this website. Wait a minute." {
		t.Errorf("reason %q", reason)
	}
	// The panel did not get the request, and the session gave back its slots.
	if n := len(p.sessions()); n != sshOpensBurst {
		t.Errorf("%d requests to the panel", n)
	}
	sshWait(t, "the slots are free", func() bool { return sshSlotsFree(d) })
	// One second later, the website can open 2 sessions.
	d.sshOpens.mu.Lock()
	d.sshOpens.buckets[websiteID].at = time.Now().Add(-time.Second)
	d.sshOpens.mu.Unlock()
	p.answer(nil)
	c := dialSSH(t, d, sshwire.HelloMsg{Command: &command})
	c.send(sshwire.InputEnd, nil)
	if m := c.result(); m.Exit == nil || *m.Exit != 0 {
		t.Errorf("result %+v", m)
	}
}

func TestTheTokenBucketOfEachWebsite(t *testing.T) {
	var r siteRate
	now := time.Now()
	for i := range 3 {
		if !r.take("a", now, 60, 3) {
			t.Fatalf("token %d", i+1)
		}
	}
	if r.take("a", now, 60, 3) {
		t.Fatal("a 4th token at once")
	}
	// The other websites have their own tokens.
	if !r.take("b", now, 60, 3) {
		t.Fatal("no token for a different website")
	}
	// 60 tokens each minute: one each second.
	if r.take("a", now.Add(500*time.Millisecond), 60, 3) || !r.take("a", now.Add(time.Second), 60, 3) || r.take("a", now.Add(time.Second), 60, 3) {
		t.Fatal("the tokens of one second")
	}
	// The bucket holds 3 tokens at most.
	later := now.Add(time.Hour)
	for i := range 3 {
		if !r.take("a", later, 60, 3) {
			t.Fatalf("token %d after an hour", i+1)
		}
	}
	if r.take("a", later, 60, 3) {
		t.Fatal("more tokens than the bucket holds")
	}
	// A time that goes back gives no token.
	if r.take("a", now, 60, 3) {
		t.Fatal("a token from an earlier time")
	}
}

// A slow SSH client still gets the exit code of a command that ended by itself, after all its
// output. When the agent closes a session, Finish does not wait long for a relay that does not
// read.
func TestASlowRelayGetsTheExitCode(t *testing.T) {
	old := sshCloseWait
	sshCloseWait = 50 * time.Millisecond
	t.Cleanup(func() { sshCloseWait = old })
	agent, relay := net.Pipe()
	defer relay.Close()
	peer := &sshPeer{conn: agent, resultWait: time.Minute}
	done := make(chan struct{})
	go func() {
		defer close(done)
		code := 3
		peer.Finish("The command ended.", &code)
	}()
	// The relay reads nothing for longer than sshCloseWait.
	time.Sleep(300 * time.Millisecond)
	relay.SetReadDeadline(time.Now().Add(5 * time.Second))
	kind, b, err := sshwire.Read(relay, sshwire.MaxData)
	if err != nil || kind != sshwire.Result {
		t.Fatalf("frame %q, err %v", kind, err)
	}
	if m, err := sshwire.DecodeResult(b); err != nil || m.Exit == nil || *m.Exit != 3 || m.Reason != "" {
		t.Fatalf("result %+v, err %v", m, err)
	}
	<-done

	agent, relay = net.Pipe()
	defer relay.Close()
	peer = &sshPeer{conn: agent, resultWait: time.Minute}
	start := time.Now()
	peer.Finish("The agent of the server stopped. Connect again.", nil)
	if took := time.Since(start); took > 2*time.Second {
		t.Errorf("Finish waited %s for a relay that does not read", took)
	}

	// An SSH session waits for the relay for its idle time.
	d, _, p, _ := sshDeps(t)
	command := "cat"
	c := dialSSH(t, d, sshwire.HelloMsg{Command: &command})
	sshWait(t, "the session", func() bool { return len(p.sessions()) == 1 })
	d.sessionsMu.Lock()
	for s := range d.sessions {
		if wait := s.peer.(*sshPeer).resultWait; wait != sshIdleNoPTY {
			t.Errorf("the session waits %s for the relay, want %s", wait, sshIdleNoPTY)
		}
	}
	d.sessionsMu.Unlock()
	c.send(sshwire.InputEnd, nil)
	if m := c.result(); m.Exit == nil || *m.Exit != 0 {
		t.Errorf("result %+v", m)
	}
}

// The end report does not wait for an SSH client that does not read the exit code. The slots
// of the session stay taken until the relay has the exit code.
func TestTheEndReportDoesNotWaitForTheRelay(t *testing.T) {
	d, _, _ := withSite(t)
	site, err := d.State.Get(websiteID)
	if err != nil || site == nil {
		t.Fatal(site, err)
	}
	// Each write to a pipe waits for the read of the relay.
	agent, relay := net.Pipe()
	log := &fakeSessionLog{ended: make(chan struct{})}
	released := make(chan struct{})
	s, err := d.startSession(context.Background(), sessionSpec{ID: sessionID, Site: site, Kind: "ssh", Mode: modeExec, Command: "true",
		Log: log, Release: func() { close(released) }, StoppedText: sshStopped, Max: sshMax}, &sshPeer{conn: agent, resultWait: time.Minute})
	if err != nil {
		t.Fatal(err)
	}
	go s.run()
	t.Cleanup(func() {
		relay.Close()
		d.WaitSessions(10 * time.Second)
	})
	// The fake command ends by itself when its input ends.
	s.closeInput()
	select {
	case <-log.ended:
	case <-time.After(5 * time.Second):
		t.Fatal("the end report waits for the relay")
	}
	log.mu.Lock()
	end := log.ends[0]
	log.mu.Unlock()
	if end.ExitCode == nil || *end.ExitCode != 0 || end.Reason != "The command ended." {
		t.Errorf("end %+v", end)
	}
	select {
	case <-released:
		t.Fatal("the slots went back before the relay had the exit code")
	case <-time.After(100 * time.Millisecond):
	}
	relay.SetReadDeadline(time.Now().Add(5 * time.Second))
	kind, b, err := sshwire.Read(relay, sshwire.MaxData)
	if err != nil || kind != sshwire.Result {
		t.Fatalf("frame %q, err %v", kind, err)
	}
	if m, err := sshwire.DecodeResult(b); err != nil || m.Exit == nil || *m.Exit != 0 {
		t.Fatalf("result %+v, err %v", m, err)
	}
	select {
	case <-released:
	case <-time.After(5 * time.Second):
		t.Fatal("the slots did not go back")
	}
}

func TestTurningOffTheShellClosesTheSSHSessions(t *testing.T) {
	d, f, p, _ := sshDeps(t)
	root := rootOf(d)
	dir := filepath.Join(root.sshSocketDir(), "20001")
	if fi, err := os.Stat(dir); err != nil || fi.Mode().Perm() != 0o750 {
		t.Fatalf("the directory of the socket: %v, %v", fi, err)
	}
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshShellStart, Output: "app$ "})
	c := sshShell(t, d)

	setShell(t, d, false)
	if reason := c.refused(); reason != "The SSH access of this website changed." {
		t.Errorf("reason %q", reason)
	}
	if end := p.waitEnd(t); end.Reason != "The SSH access of this website changed." || end.ExitCode != nil {
		t.Errorf("end %+v", end)
	}
	// The agent stops the shell in the container, and the sessions of the user in the SFTP
	// container.
	if call, _ := called(f, terminalStop); !strings.HasSuffix(call, " sh "+sessionID) {
		t.Errorf("call %q", call)
	}
	if !f.Called("podman exec cf-sftp pkill --signal KILL --euid 20001") {
		t.Errorf("calls %q", f.Calls)
	}
	// The user has SFTP only again.
	keys, _ := os.ReadFile(filepath.Join(root.sftpKeysDir(), "acme_x7k2.keys"))
	passwd, _ := os.ReadFile(filepath.Join(root.sftpUsersDir(), "passwd"))
	group, _ := os.ReadFile(filepath.Join(root.sftpUsersDir(), "group"))
	if !strings.Contains(string(keys), "\nrestrict "+sshKey+"\n") || !strings.Contains(string(passwd), ":/app:/usr/sbin/nologin\n") || strings.Contains(string(group), "cf-shell") {
		t.Errorf("keys:\n%s\npasswd:\n%s\ngroup:\n%s", keys, passwd, group)
	}
	if _, err := os.Stat(dir); !os.IsNotExist(err) {
		t.Errorf("the directory of the socket is still there: %v", err)
	}
	if _, err := net.Dial("unix", d.sshSocket(20001)); err == nil {
		t.Error("the socket is still there")
	}
	d.sshMu.Lock()
	if len(d.sshListeners) != 0 {
		t.Errorf("listeners %v", d.sshListeners)
	}
	d.sshMu.Unlock()

	// The shell on again.
	setShell(t, d, true)
	sshShell(t, d)
}

func TestStoppingTheWebsiteClosesItsSessions(t *testing.T) {
	d, f, p, _ := sshDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshShellStart, Output: "app$ "})
	c := sshShell(t, d)
	if err := run(t)(d.SetWebsitePower(&agentv1.SetWebsitePowerRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Power: "stop"})); err != nil {
		t.Fatal(err)
	}
	if reason := c.refused(); reason != "The website stopped." {
		t.Errorf("reason %q", reason)
	}
	if end := p.waitEnd(t); end.Reason != "The website stopped." {
		t.Errorf("end %+v", end)
	}
	if call, _ := called(f, terminalStop); !strings.HasSuffix(call, " sh "+sessionID) {
		t.Errorf("call %q", call)
	}
	// A stopped website has no session.
	c = dialSSH(t, d, sshwire.HelloMsg{TTY: true, Term: "xterm"})
	if reason := c.refused(); reason != "The website is stopped. Start it in the panel." {
		t.Errorf("reason %q", reason)
	}
	if n := len(p.sessions()); n != 1 {
		t.Errorf("%d sessions", n)
	}
}

func TestTheSSHSessionsEndWhenTheAgentStops(t *testing.T) {
	d, f, p, _ := sshDeps(t)
	stopping := make(chan struct{})
	d.Stopping = stopping
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshShellStart, Output: "app$ "})
	c := sshShell(t, d)
	close(stopping)
	if reason := c.refused(); reason != "The agent of the server stopped. Connect again." {
		t.Errorf("reason %q", reason)
	}
	if end := p.waitEnd(t); end.Reason != "The agent of the server stopped. Connect again." {
		t.Errorf("end %+v", end)
	}
}

func TestThePanelClosesAnSSHSessionInTheHeartbeat(t *testing.T) {
	setSessionTimes(t, 10*time.Millisecond, 20*time.Millisecond, time.Minute)
	d, f, p, _ := sshDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshShellStart, Output: "app$ "})
	c := sshShell(t, d)
	p.setErr(&panel.StatusError{Status: 409, Message: "This customer is suspended."})
	if reason := c.refused(); reason != "This customer is suspended." {
		t.Errorf("reason %q", reason)
	}
	if end := p.waitEnd(t); end.Reason != "This customer is suspended." {
		t.Errorf("end %+v", end)
	}
	if call, _ := called(f, terminalStop); !strings.HasSuffix(call, " sh "+sessionID) {
		t.Errorf("call %q", call)
	}
}

func TestAnSSHSessionWithNoDataCloses(t *testing.T) {
	setSessionTimes(t, 10*time.Millisecond, time.Minute, time.Minute)
	old := sshIdleNoPTY
	sshIdleNoPTY = 100 * time.Millisecond
	t.Cleanup(func() { sshIdleNoPTY = old })
	d, _, _, _ := sshDeps(t)
	// The command waits for its input, and sends no output.
	command := "cat"
	c := dialSSH(t, d, sshwire.HelloMsg{Command: &command})
	if reason := c.refused(); !strings.HasPrefix(reason, "The session closed after ") || !strings.HasSuffix(reason, " minutes with no data.") {
		t.Errorf("reason %q", reason)
	}
}

// The root helper can make the directory of a user again, for example after the shell went
// off and on. The worker then makes a new socket in it (finding 3).
func TestSyncSSHBindsAgainWhenTheDirectoryIsNew(t *testing.T) {
	d, f, _, _ := sshDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: sshShellStart, Output: "app$ "})
	c := sshShell(t, d)
	d.sshMu.Lock()
	first := d.sshListeners[20001]
	d.sshMu.Unlock()
	// Nothing changed: the listener stays.
	d.syncSSH()
	d.sshMu.Lock()
	if d.sshListeners[20001] != first {
		t.Error("a new listener with no change")
	}
	d.sshMu.Unlock()

	dir := filepath.Dir(d.sshSocket(20001))
	if err := os.RemoveAll(dir); err != nil {
		t.Fatal(err)
	}
	if err := os.Mkdir(dir, 0o750); err != nil {
		t.Fatal(err)
	}
	d.syncSSH()
	d.sshMu.Lock()
	second := d.sshListeners[20001]
	d.sshMu.Unlock()
	if second == nil || second == first {
		t.Fatal("no new listener")
	}
	// The close of the first listener did not remove the new socket.
	if _, _, ok := socketID(d.sshSocket(20001)); !ok {
		t.Fatal("no socket")
	}
	sshShell(t, d)
	// The open session continues.
	c.send(sshwire.Input, []byte("ls\r"))
	c.readUntil("ls\r\napp$ ")

	// The socket went.
	if err := os.Remove(d.sshSocket(20001)); err != nil {
		t.Fatal(err)
	}
	d.syncSSH()
	sshShell(t, d)
	// A socket of a user with no website: the worker makes no socket.
	other := filepath.Join(filepath.Dir(dir), "20002")
	if err := os.Mkdir(other, 0o750); err != nil {
		t.Fatal(err)
	}
	d.syncSSH()
	if _, err := os.Lstat(filepath.Join(other, sshwire.SocketName)); !os.IsNotExist(err) {
		t.Errorf("a socket for a user with no website: %v", err)
	}
	// The worker closes the sockets when the agent stops.
	d.closeSSH()
	if _, err := net.Dial("unix", d.sshSocket(20001)); !errors.Is(err, syscall.ECONNREFUSED) {
		t.Errorf("dial: %v", err)
	}
}
