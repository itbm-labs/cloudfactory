package actions

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"strconv"
	"sync"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/panel"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/termlog"
)

// The sessions of a website: the web terminal (terminal.go) and the SSH shell (ssh.go). Each
// session runs in the container of the website, as the Unix user of the website, in the gVisor
// sandbox, with the limits of the website. The root helper starts "podman exec" in a
// pseudo-terminal (gate.Gate.Terminal) or with separate pipes (gate.Gate.Exec). The worker
// copies the data between the peer of the session (the browser or the SSH relay) and the
// command.
//
// The panel approves each session, and keeps the command log. With a pseudo-terminal, the
// worker finds each command line in the output (termlog.Tracker) and records the output
// (asciicast v2). A command with no pseudo-terminal is in the log before it starts (ssh.go).
// The commands must be in the log: when the panel does not get them for terminalLogWait, or
// refuses them, the agent closes the session. Each sessionHeartbeat, the agent also asks the
// panel whether the session can continue. The panel can then close it, for example after a
// change of the plan. The calls to the panel run apart from the loop of the session, so that a
// slow panel does not delay the end of the session. The end report does not wait for a peer
// that is slow to read the end.

const (
	// sessionRecordingMax is the maximum size of the recording of a session.
	sessionRecordingMax = 1 << 20
	// sessionEndWait is the longest time that the end report waits for the end of the command
	// after the agent stopped it.
	sessionEndWait = 5 * time.Second
	// sessionCommandsMax is the largest number of commands in one report. The panel refuses a
	// report with more (TerminalController::COMMANDS_MAX).
	sessionCommandsMax = 1000
	// sessionReportBytes is the largest size of the JSON of one report of the commands. The end
	// report can have the recording in addition. The panel refuses a body of more than 8 MB
	// (post_max_size of PHP) with 413, and JSON writes a character such as "<" in 6 bytes.
	sessionReportBytes = 2 << 20
)

// The times of the sessions. A session reads them when it starts. Tests change them.
var (
	// sessionFlush is the time between two reports of the commands, and between two checks of
	// the idle time.
	sessionFlush = 2 * time.Second
	// sessionHeartbeat is the longest time between two calls to the panel. With no new
	// command, the call has no command, and the panel answers whether the session continues.
	sessionHeartbeat = 30 * time.Second
	// sessionApprovalWait is the longest time with no answer of the panel.
	sessionApprovalWait = 5 * time.Minute
	// terminalLogWait is the longest time that a command can wait for the panel.
	terminalLogWait = 2 * time.Minute
)

// SessionLog is the part of the client of the panel for the command log of a session
// (panel.Client).
type SessionLog interface {
	TerminalCommands(ctx context.Context, sessionID string, commands []panel.TerminalCommand) error
	TerminalEnd(ctx context.Context, sessionID string, e panel.TerminalEnd) error
}

// sessionMode is what a session runs.
type sessionMode uint8

const (
	// modeWeb is a shell of the web terminal.
	modeWeb sessionMode = iota
	// modeShell is an SSH shell with a pseudo-terminal.
	modeShell
	// modeCommand is an SSH command with a pseudo-terminal.
	modeCommand
	// modeExec is an SSH command, or a shell, with separate pipes.
	modeExec
	// modeSFTP is the SFTP server of the image, for an SSH client of a shell user.
	modeSFTP
)

// String gives the mode of an SSH session for the panel.
func (m sessionMode) String() string {
	switch m {
	case modeShell:
		return "shell"
	case modeCommand:
		return "command"
	case modeExec:
		return "exec"
	case modeSFTP:
		return "sftp"
	}
	return "web"
}

// sessionSpec is a session to start.
type sessionSpec struct {
	// ID is the ID of the session in the panel.
	ID   string
	Site *Site
	// Kind is "web" or "ssh".
	Kind string
	Mode sessionMode
	// Command is the command to run, or "" for a shell.
	Command string
	// PTY is true for a session in a pseudo-terminal of the size Size, with the terminal type
	// Term.
	PTY  bool
	Size execx.TerminalSize
	Term string
	// Log receives the command log and the end report.
	Log SessionLog
	// Release gives back the slots of the session when it ends. It can be nil.
	Release func()
	// StoppedText is the reason when the agent stops.
	StoppedText string
	// Idle closes the session after this time with no input, or with no data in either
	// direction when IdleBothWays is true. 0 means no limit.
	Idle         time.Duration
	IdleBothWays bool
	// Max is the longest time of the session.
	Max time.Duration
}

// sessionPeer is the other side of a session: the browser or the SSH relay.
type sessionPeer interface {
	// Output sends the output of the pseudo-terminal, or the standard output. A write that
	// blocks also stops the output of the command.
	Output(p []byte) error
	// ErrOutput sends the standard error of a session with no pseudo-terminal.
	ErrOutput(p []byte) error
	// Finish sends the end of the session and closes the connection. exit is the exit code of
	// the command, or nil when the agent closed the session.
	Finish(reason string, exit *int)
}

// siteSession is an open session of a website.
type siteSession struct {
	d       *Deps
	spec    sessionSpec
	peer    sessionPeer
	proc    gate.Process
	term    gate.Terminal
	started time.Time
	// cancel stops the command in the root helper.
	cancel context.CancelFunc
	// The times of the session (the variables above).
	flushEvery, heartbeat, approvalWait, logWait time.Duration
	// lastCall and lastConfirmed are the times of the last call to the panel and of the last
	// answer. Only the goroutine of run uses them.
	lastCall, lastConfirmed time.Time

	// mu protects the fields below.
	mu      sync.Mutex
	tracker *termlog.Tracker
	rec     *termlog.Recorder
	// pending are the commands that the panel did not get yet.
	pending []panel.TerminalCommand
	// lastInput and lastData are the times of the last input, and of the last data in either
	// direction.
	lastInput, lastData time.Time

	once      sync.Once
	ending    chan struct{}
	reason    string
	exit      *int
	shellDone chan struct{}
}

// sessionOutput is an output of the command of a session.
type sessionOutput struct {
	s      *siteSession
	stderr bool
}

func (o sessionOutput) Write(p []byte) (int, error) {
	o.s.output(p, o.stderr)
	return len(p), nil
}

// startSession starts the command of a session in the container of the website. The caller
// then starts the reader of the peer and run. When startSession fails, the caller gives back
// the slots of the session.
func (d *Deps) startSession(ctx context.Context, spec sessionSpec, peer sessionPeer) (*siteSession, error) {
	if err := ctx.Err(); err != nil {
		return nil, err
	}
	uid, err := d.Host.LookupUID(spec.Site.UnixUser)
	if err != nil {
		return nil, errors.New("the website has no Unix user")
	}
	start := time.Now()
	s := &siteSession{d: d, spec: spec, peer: peer, started: start, lastCall: start, lastConfirmed: start,
		flushEvery: sessionFlush, heartbeat: sessionHeartbeat, approvalWait: sessionApprovalWait, logWait: terminalLogWait,
		lastInput: start, lastData: start, ending: make(chan struct{}), shellDone: make(chan struct{})}
	if spec.PTY {
		s.rec = termlog.NewRecorder(start, spec.Term, int(spec.Size.Cols), int(spec.Size.Rows), sessionRecordingMax)
		s.tracker = termlog.NewTracker(int(spec.Size.Cols), func(command string) {
			// The tracker calls this with s.mu held.
			s.pending = append(s.pending, panel.TerminalCommand{Command: command, At: time.Now().UTC()})
		})
	}
	argv := sessionArgv(spec.Site, uid, spec)
	// The command continues after the job or the request that started it.
	runCtx, cancel := context.WithCancel(context.Background())
	if spec.PTY {
		s.term, err = d.Gate.Terminal(runCtx, spec.Size, sessionOutput{s: s}, argv[0], argv[1:]...)
		s.proc = s.term
	} else {
		s.proc, err = d.Gate.Exec(runCtx, sessionOutput{s: s}, sessionOutput{s: s, stderr: true}, argv[0], argv[1:]...)
	}
	if err != nil {
		cancel()
		return nil, err
	}
	s.cancel = cancel
	d.sessionsMu.Lock()
	if d.sessions == nil {
		d.sessions = map[*siteSession]struct{}{}
	}
	d.sessions[s] = struct{}{}
	d.sessionRuns.Add(1)
	d.sessionsMu.Unlock()
	return s, nil
}

// output receives an output of the command and sends it to the peer. A failed write ends the
// session in the reader of the peer.
func (s *siteSession) output(p []byte, stderr bool) {
	s.mu.Lock()
	if s.tracker != nil {
		s.tracker.Output(p)
		s.rec.Output(time.Now(), p)
	}
	s.lastData = time.Now()
	s.mu.Unlock()
	if stderr {
		s.peer.ErrOutput(p)
	} else {
		s.peer.Output(p)
	}
}

// input sends keys or input of the peer to the command. An error means that the command does
// not get input any more.
func (s *siteSession) input(p []byte) error {
	s.mu.Lock()
	if s.tracker != nil {
		s.tracker.Input(p)
	}
	s.lastInput = time.Now()
	s.lastData = s.lastInput
	s.mu.Unlock()
	_, err := s.proc.Write(p)
	return err
}

// closeInput ends the input of a command with no pseudo-terminal.
func (s *siteSession) closeInput() {
	if !s.spec.PTY {
		s.proc.CloseInput()
	}
}

// resize changes the size of the pseudo-terminal. A size that is not valid has no effect.
func (s *siteSession) resize(size execx.TerminalSize) {
	if !s.spec.PTY || !size.Valid() {
		return
	}
	s.mu.Lock()
	s.tracker.Resize(int(size.Cols))
	s.rec.Resize(time.Now(), int(size.Cols), int(size.Rows))
	s.mu.Unlock()
	s.term.Resize(size)
}

// end starts the end of the session, one time. exit is the exit code of the command, or nil.
func (s *siteSession) end(reason string, exit *int) {
	s.once.Do(func() {
		s.reason, s.exit = reason, exit
		close(s.ending)
	})
}

// noun is the name of the session in the texts for the user.
func (s *siteSession) noun() string {
	if s.spec.Kind == "web" {
		return "terminal"
	}
	return "session"
}

// endedText is the reason when the command ends by itself.
func (s *siteSession) endedText() string {
	switch s.spec.Mode {
	case modeCommand, modeExec:
		if s.spec.Command != "" {
			return "The command ended."
		}
	case modeSFTP:
		return "The SFTP session ended."
	}
	return terminalShellEnded
}

// run operates the session until it ends, and then reports the end to the panel.
func (s *siteSession) run() {
	defer s.d.sessionRuns.Done()
	defer s.forget()
	if s.spec.Release != nil {
		defer s.spec.Release()
	}
	slog.Info("session: opened", "kind", s.spec.Kind, "mode", s.spec.Mode.String(), "website", s.spec.Site.ID, "session", s.spec.ID)
	go func() {
		defer close(s.shellDone)
		code, err := s.proc.Wait()
		if err != nil {
			s.end("The "+s.noun()+" of the server stopped.", nil)
			return
		}
		s.end(s.endedText(), &code)
	}()
	limit := time.NewTimer(s.spec.Max)
	defer limit.Stop()
	tick := time.NewTicker(s.flushEvery)
	defer tick.Stop()
	// One report of the commands runs at a time, in its own goroutine.
	type answer struct {
		batch []panel.TerminalCommand
		full  bool
		err   error
	}
	answers := make(chan answer, 1)
	reporting := false
	send := func() {
		batch, full, ok := s.nextFlush()
		if !ok {
			return
		}
		reporting = true
		go func() { answers <- answer{batch, full, s.sendCommands(batch)} }()
	}
loop:
	for {
		select {
		case <-s.ending:
			break loop
		case <-tick.C:
			if !reporting {
				send()
			}
			s.checkIdle()
		case a := <-answers:
			reporting = false
			s.flushed(a.batch, a.err)
			// After a full report, the next commands go at once.
			if a.err == nil && a.full {
				send()
			}
		case <-limit.C:
			s.end(fmt.Sprintf("The %s closed after %d hours.", s.noun(), int(s.spec.Max.Hours())), nil)
		case <-s.d.Stopping:
			s.end(s.spec.StoppedText, nil)
		}
	}
	// The peer can take a long time to read the end (sshPeer.Finish), so the end goes to the
	// peer apart from the end report. The slots of the session stay taken until the peer has the
	// end.
	finished := make(chan struct{})
	go func() {
		defer close(finished)
		s.peer.Finish(s.reason, s.exit)
	}()
	defer func() { <-finished }()
	s.cancel()
	if s.exit == nil {
		s.hangUp()
	}
	select {
	case <-s.shellDone:
	case <-time.After(sessionEndWait):
	}
	// The end report must not send again the commands of a report that has no answer yet.
	if reporting {
		a := <-answers
		s.flushed(a.batch, a.err)
	}
	s.report()
	slog.Info("session: closed", "kind", s.spec.Kind, "website", s.spec.Site.ID, "session", s.spec.ID, "reason", s.reason)
}

// forget removes the session from the sessions of the agent.
func (s *siteSession) forget() {
	s.d.sessionsMu.Lock()
	delete(s.d.sessions, s)
	s.d.sessionsMu.Unlock()
}

// checkIdle closes a session that had no input, or no data, for the idle time.
func (s *siteSession) checkIdle() {
	if s.spec.Idle <= 0 {
		return
	}
	s.mu.Lock()
	last := s.lastInput
	if s.spec.IdleBothWays {
		last = s.lastData
	}
	s.mu.Unlock()
	if time.Since(last) <= s.spec.Idle {
		return
	}
	if s.spec.IdleBothWays {
		s.end(fmt.Sprintf("The %s closed after %d minutes with no data.", s.noun(), int(s.spec.Idle.Minutes())), nil)
		return
	}
	s.end(fmt.Sprintf("The %s closed after %d minutes with no input.", s.noun(), int(s.spec.Idle.Minutes())), nil)
}

// hangUp stops the command in the container, with its process group.
func (s *siteSession) hangUp() {
	ctx, cancel := context.WithTimeout(context.Background(), 15*time.Second)
	defer cancel()
	site := s.spec.Site
	uid, err := s.d.Host.LookupUID(site.UnixUser)
	if err != nil {
		return
	}
	container := quadlet.Website{UnixUser: site.UnixUser, Suffix: site.Suffix}.ContainerName()
	if _, err := s.d.Run.Run(ctx, "runuser", "-u", site.UnixUser, "--", "env", "XDG_RUNTIME_DIR=/run/user/"+strconv.Itoa(uid),
		"podman", "exec", container, "sh", "-c", sessionHangUp, "sh", s.spec.ID); err != nil {
		slog.Warn("session: stop the command in the container", "session", s.spec.ID, "err", err)
	}
}

// nextFlush gives the next report of the commands to the panel: the oldest new commands that
// fit in one report (fitCommands), or no command when sessionHeartbeat passed. full is true
// when more commands wait. ok is false when no report is necessary now. The list is not nil,
// because the panel refuses null.
func (s *siteSession) nextFlush() (batch []panel.TerminalCommand, full, ok bool) {
	s.mu.Lock()
	batch = make([]panel.TerminalCommand, min(len(s.pending), sessionCommandsMax))
	copy(batch, s.pending)
	waiting := len(s.pending)
	s.mu.Unlock()
	batch = batch[:fitCommands(batch, sessionReportBytes-len(`{"commands":[]}`))]
	if len(batch) == 0 && time.Since(s.lastCall) < s.heartbeat {
		return nil, false, false
	}
	s.lastCall = time.Now()
	return batch, len(batch) < waiting, true
}

// fitCommands gives the number of the first commands that go in one report, when the JSON of
// the commands can have room bytes: at most sessionCommandsMax. The first command always goes,
// because termlog keeps a command short.
func fitCommands(commands []panel.TerminalCommand, room int) int {
	for i, c := range commands {
		if i == sessionCommandsMax {
			return i
		}
		b, _ := json.Marshal(c)
		// The comma before the next command.
		room -= len(b) + 1
		if room < 0 && i > 0 {
			return i
		}
	}
	return len(commands)
}

// sendCommands sends a report of the commands to the panel. It can run apart from run.
func (s *siteSession) sendCommands(batch []panel.TerminalCommand) error {
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
	defer cancel()
	return s.spec.Log.TerminalCommands(ctx, s.spec.ID, batch)
}

// flushed records the answer of the panel to a report of the commands (nextFlush). The panel
// can close the session in its answer. The panel refuses the same report again, so a refusal
// also closes the session. When the panel refuses the commands of the report (refusesCommands),
// the end report goes without them. When a command waits too long, or the panel does not
// answer for sessionApprovalWait, flushed closes the session: each command must be in the log.
func (s *siteSession) flushed(batch []panel.TerminalCommand, err error) {
	if err == nil {
		s.lastConfirmed = time.Now()
		s.drop(len(batch))
		return
	}
	var refused *panel.StatusError
	if errors.As(err, &refused) && (refused.Status == 404 || refused.Status == 409) {
		reason := refused.Message
		if reason == "" {
			reason = "The panel closed the " + s.noun() + "."
		}
		s.end(reason, nil)
		return
	}
	if refused != nil && refused.Status >= 400 {
		slog.Error("session: the panel refused the commands", "session", s.spec.ID, "commands", len(batch), "err", err)
		if refusesCommands(err) {
			s.lose(len(batch))
		}
		s.end(fmt.Sprintf("The %s closed, because the panel refused the command log (status %d).", s.noun(), refused.Status), nil)
		return
	}
	slog.Warn("session: send the commands", "session", s.spec.ID, "err", err)
	switch {
	case len(batch) > 0 && time.Since(batch[0].At) > s.logWait:
		s.end(s.noLogText(), nil)
	case time.Since(s.lastConfirmed) > s.approvalWait:
		s.end(fmt.Sprintf("The %s closed, because the panel did not answer for %d minutes.", s.noun(), int(s.approvalWait.Minutes())), nil)
	}
}

// refusesCommands reports whether the panel refused the content of a report: a command that is
// not valid (422), or a body that is too large (413). The panel refuses the same commands again.
func refusesCommands(err error) bool {
	var refused *panel.StatusError
	return errors.As(err, &refused) && (refused.Status == 422 || refused.Status == 413)
}

// drop removes the n oldest commands, which the panel has.
func (s *siteSession) drop(n int) {
	s.mu.Lock()
	s.pending = s.pending[n:]
	s.mu.Unlock()
}

// lose removes the n oldest commands, which the panel refused, so that the end report and the
// recording do not fail with them.
func (s *siteSession) lose(n int) {
	if n == 0 {
		return
	}
	s.drop(n)
	slog.Error("session: the panel refused commands, which are not in the log", "session", s.spec.ID, "lost", n)
}

// noLogText is the reason when the panel did not get the command log.
func (s *siteSession) noLogText() string {
	if s.spec.Kind == "web" {
		return terminalNoLog
	}
	return "The session closed, because the panel did not get the command log."
}

// report sends the end of the session, the last commands and the recording to the panel. The
// end report has the recording, and the commands that fit in one report (fitCommands) with
// the other fields. So the older commands go first in reports of the commands. When the panel
// does not get these, the end report has the oldest commands and the recording. When the panel
// refuses the commands of the end report (refusesCommands), the end report goes again with no
// command, so that the panel gets the end and the recording.
func (s *siteSession) report() {
	end := panel.TerminalEnd{Reason: s.reason, ExitCode: s.exit, Commands: []panel.TerminalCommand{}, StartedAt: s.started.UTC(), EndedAt: time.Now().UTC()}
	// The room for the commands in the end report.
	base, _ := json.Marshal(end)
	room := sessionReportBytes - len(base)
	for {
		s.mu.Lock()
		more := fitCommands(s.pending, room) < len(s.pending)
		s.mu.Unlock()
		if !more {
			break
		}
		batch, _, _ := s.nextFlush()
		err := s.sendCommands(batch)
		if err == nil {
			s.drop(len(batch))
			continue
		}
		slog.Error("session: send the commands before the end report", "session", s.spec.ID, "err", err)
		if !refusesCommands(err) {
			break
		}
		s.lose(len(batch))
	}
	s.mu.Lock()
	n := fitCommands(s.pending, room)
	end.Commands = append(end.Commands, s.pending[:n]...)
	lost := len(s.pending) - n
	if s.rec != nil {
		recording, cut := s.rec.Recording()
		end.Recording, end.RecordingCut = string(recording), cut
	}
	s.mu.Unlock()
	if lost > 0 {
		slog.Error("session: the panel did not get all the commands", "session", s.spec.ID, "lost", lost)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Minute)
	defer cancel()
	err := s.spec.Log.TerminalEnd(ctx, s.spec.ID, end)
	if err != nil && len(end.Commands) > 0 && refusesCommands(err) {
		slog.Error("session: the panel refused the commands of the end report, which are not in the log", "session", s.spec.ID, "lost", len(end.Commands), "err", err)
		end.Commands = []panel.TerminalCommand{}
		err = s.spec.Log.TerminalEnd(ctx, s.spec.ID, end)
	}
	if err != nil {
		slog.Error("session: report the end of the session", "session", s.spec.ID, "err", err)
	}
}

// closeSiteSessions ends the open sessions that match, and gives their number. The sessions then
// stop their commands and report their end.
func (d *Deps) closeSiteSessions(match func(*siteSession) bool, reason string) int {
	d.sessionsMu.Lock()
	var found []*siteSession
	for s := range d.sessions {
		if match(s) {
			found = append(found, s)
		}
	}
	d.sessionsMu.Unlock()
	for _, s := range found {
		s.end(reason, nil)
	}
	return len(found)
}

// sessionsOfSite matches the sessions of a website.
func sessionsOfSite(websiteID string) func(*siteSession) bool {
	return func(s *siteSession) bool { return s.spec.Site.ID == websiteID }
}

// sessionsOfUser matches the sessions of a website user.
func sessionsOfUser(user string) func(*siteSession) bool {
	return func(s *siteSession) bool { return s.spec.Site.UnixUser == user }
}

// sshSessionsOfUser matches the SSH sessions of a website user.
func sshSessionsOfUser(user string) func(*siteSession) bool {
	return func(s *siteSession) bool { return s.spec.Kind == "ssh" && s.spec.Site.UnixUser == user }
}

// WaitSessions waits for the end reports of the sessions, and for the peers to get the end, at
// most for the time limit. The sessions end when Stopping closes.
func (d *Deps) WaitSessions(limit time.Duration) {
	done := make(chan struct{})
	go func() {
		d.sessionRuns.Wait()
		close(done)
	}()
	select {
	case <-done:
	case <-time.After(limit):
	}
}

// The scripts of a session in the container. Each session keeps the process ID of its command
// in a file, so that the agent can stop the command when the session ends (sessionHangUp): the
// processes of an exec session continue in the container when the "podman exec" client stops
// (finding G5-13). The first argument is the session. sessionPID first removes the files of
// the sessions whose command ended.
const sessionPID = `for f in /tmp/.cf-terminal-*; do p=$(cat "$f" 2>/dev/null) && [ -n "$p" ] && ! kill -0 "$p" 2>/dev/null && rm -f "$f"; done; echo "$$" > "/tmp/.cf-terminal-$1" 2>/dev/null; `

// terminalShell starts a login shell. The second argument is the idle time in seconds (TMOUT
// of bash), or 0 for no limit.
const terminalShell = sessionPID + `export TMOUT="$2"; if command -v bash >/dev/null 2>&1; then exec bash -l; fi; exec sh -l`

// sessionCommand runs the command in the second argument.
const sessionCommand = sessionPID + `if command -v bash >/dev/null 2>&1; then exec bash -c "$2"; fi; exec sh -c "$2"`

// sftpServer is the command of an SFTP session of a shell user: the SFTP server of OpenSSH in
// the image, in the directory of the website.
const sftpServer = `for p in /usr/lib/openssh/sftp-server /usr/libexec/openssh/sftp-server /usr/lib/ssh/sftp-server; do [ -x "$p" ] && exec "$p" -d /app -u 0027; done; echo "The image of this website has no SFTP server." >&2; exit 127`

// sessionHangUp stops the command of a session, as a closed terminal does: SIGHUP to its
// process group, and SIGKILL after 5 seconds. The website user can write the file of the
// process ID, so the script refuses a value that is not a process ID: "kill -- -1" would
// stop each process of the user. A value that starts with 0, for example "01", can be 1 for
// kill.
const sessionHangUp = `p=$(cat "/tmp/.cf-terminal-$1" 2>/dev/null); rm -f "/tmp/.cf-terminal-$1"; case "$p" in ''|*[!0-9]*|0*|1) exit 0;; esac; kill -s HUP -- "-$p" 2>/dev/null || kill -HUP "$p" 2>/dev/null; i=0; while [ "$i" -lt 5 ] && kill -0 "$p" 2>/dev/null; do sleep 1; i=$((i+1)); done; kill -s KILL -- "-$p" 2>/dev/null || kill -KILL "$p" 2>/dev/null; exit 0`

// sessionArgv gives the command of a session: "podman exec" in the container of the website,
// as the website user. "--detach-keys=" turns off the detach keys of Podman, so that binary
// data (rsync, Git, SFTP) cannot detach the session.
func sessionArgv(site *Site, uid int, spec sessionSpec) []string {
	argv := []string{"runuser", "-u", site.UnixUser, "--", "env", "XDG_RUNTIME_DIR=/run/user/" + strconv.Itoa(uid), "podman", "exec"}
	if spec.PTY {
		argv = append(argv, "-it")
	} else {
		argv = append(argv, "-i")
	}
	argv = append(argv, "--detach-keys=", "--workdir", "/app")
	if spec.PTY {
		argv = append(argv, "-e", "TERM="+spec.Term)
	}
	argv = append(argv, "-e", "HOME=/tmp", quadlet.Website{UnixUser: site.UnixUser, Suffix: site.Suffix}.ContainerName(), "sh", "-c")
	switch {
	case spec.Mode == modeSFTP:
		return append(argv, sessionCommand, "sh", spec.ID, sftpServer)
	case spec.Command != "":
		return append(argv, sessionCommand, "sh", spec.ID, spec.Command)
	case spec.PTY:
		return append(argv, terminalShell, "sh", spec.ID, strconv.Itoa(int(terminalIdle.Seconds())))
	}
	return append(argv, terminalShell, "sh", spec.ID, "0")
}
