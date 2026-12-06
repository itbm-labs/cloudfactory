package main

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"strings"
	"testing"
	"time"

	"golang.org/x/sys/unix"

	"github.com/itbm/cloudfactory/agent/internal/sshwire"
)

// The tests of the relay. A socket pair is the connection to a fake agent. The test is the
// fake agent: it reads the frames of the relay and sends the frames of a session.

// asWebsiteUser gives the relay the UID of a website user for the test.
func asWebsiteUser(t *testing.T, uid int) {
	t.Helper()
	old := getuid
	getuid = func() int { return uid }
	t.Cleanup(func() { getuid = old })
}

func environment(vars map[string]string) func(string) (string, bool) {
	return func(name string) (string, bool) {
		v, ok := vars[name]
		return v, ok
	}
}

// agent is the fake agent of a test.
type agent struct {
	t    *testing.T
	conn net.Conn
	// socket receives the path that the relay dialled.
	socket chan string
}

// newAgent gives a fake agent and the dial function of the relay.
func newAgent(t *testing.T) (*agent, func(string) (net.Conn, error)) {
	t.Helper()
	fds, err := unix.Socketpair(unix.AF_UNIX, unix.SOCK_STREAM|unix.SOCK_CLOEXEC, 0)
	if err != nil {
		t.Fatal(err)
	}
	conns := make([]net.Conn, 2)
	for i, fd := range fds {
		f := os.NewFile(uintptr(fd), "socket")
		c, err := net.FileConn(f)
		f.Close()
		if err != nil {
			t.Fatal(err)
		}
		t.Cleanup(func() { c.Close() })
		conns[i] = c
	}
	a := &agent{t: t, conn: conns[1], socket: make(chan string, 1)}
	return a, func(socket string) (net.Conn, error) {
		a.socket <- socket
		return conns[0], nil
	}
}

// read reads one frame of the relay. A connection that ends gives kind 0.
func (a *agent) read() (byte, []byte) {
	a.t.Helper()
	a.conn.SetReadDeadline(time.Now().Add(10 * time.Second))
	kind, p, err := sshwire.Read(a.conn, sshwire.MaxHello)
	if errors.Is(err, io.EOF) {
		return 0, nil
	}
	if err != nil {
		a.t.Fatal(err)
	}
	return kind, p
}

func (a *agent) hello() sshwire.HelloMsg {
	a.t.Helper()
	kind, p := a.read()
	if kind != sshwire.Hello {
		a.t.Fatalf("the first frame is %q", kind)
	}
	h, err := sshwire.DecodeHello(p)
	if err != nil {
		a.t.Fatal(err)
	}
	if socket := <-a.socket; socket != "/sock/20001/ssh.sock" {
		a.t.Errorf("the relay dialled %q", socket)
	}
	return h
}

func (a *agent) send(kind byte, p []byte) {
	a.t.Helper()
	if err := sshwire.Write(a.conn, kind, p); err != nil {
		a.t.Fatal(err)
	}
}

func (a *agent) result(m sshwire.ResultMsg) {
	a.t.Helper()
	if err := sshwire.WriteResult(a.conn, m); err != nil {
		a.t.Fatal(err)
	}
}

// start runs the relay in a goroutine and gives its exit code.
func start(env map[string]string, stdin, stdout, stderr *os.File, dial func(string) (net.Conn, error)) <-chan int {
	code := make(chan int, 1)
	go func() { code <- run(environment(env), stdin, stdout, stderr, dial) }()
	return code
}

func wait(t *testing.T, code <-chan int) int {
	t.Helper()
	select {
	case c := <-code:
		return c
	case <-time.After(10 * time.Second):
		t.Fatal("the relay did not end")
	}
	return 0
}

// pipe gives the two ends of a pipe. The test closes both at its end.
func pipe(t *testing.T) (r, w *os.File) {
	t.Helper()
	r, w, err := os.Pipe()
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { r.Close(); w.Close() })
	return r, w
}

// tempFile gives a file for an output of the relay.
func tempFile(t *testing.T) *os.File {
	t.Helper()
	f, err := os.CreateTemp(t.TempDir(), "out")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { f.Close() })
	return f
}

func contents(t *testing.T, f *os.File) string {
	t.Helper()
	b, err := os.ReadFile(f.Name())
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func TestTheRelaySendsTheFactsOfTheSession(t *testing.T) {
	asWebsiteUser(t, 20001)
	for name, tc := range map[string]struct {
		env  map[string]string
		want sshwire.HelloMsg
	}{
		"command": {
			// TERM has a meaning only with a terminal.
			env:  map[string]string{"SSH_ORIGINAL_COMMAND": "rsync --server -logDtpre.iLsfxCIvu . public/", "SSH_CONNECTION": "203.0.113.5 50122 10.0.0.2 2200", "TERM": "xterm"},
			want: sshwire.HelloMsg{V: 1, Command: ptr("rsync --server -logDtpre.iLsfxCIvu . public/"), Client: "203.0.113.5"},
		},
		"blank command": {
			env:  map[string]string{"SSH_ORIGINAL_COMMAND": " \t ", "SSH_CONNECTION": "2001:db8::5 50122 2001:db8::1 2200"},
			want: sshwire.HelloMsg{V: 1, Client: "2001:db8::5"},
		},
		"nothing": {
			want: sshwire.HelloMsg{V: 1},
		},
	} {
		t.Run(name, func(t *testing.T) {
			a, dial := newAgent(t)
			stdin, _ := pipe(t)
			_, stdout := pipe(t)
			code := start(tc.env, stdin, stdout, tempFile(t), dial)
			got := a.hello()
			gotJSON, _ := json.Marshal(got)
			wantJSON, _ := json.Marshal(tc.want)
			if !bytes.Equal(gotJSON, wantJSON) {
				t.Errorf("hello %s, want %s", gotJSON, wantJSON)
			}
			a.result(sshwire.ResultMsg{Exit: ptr(0)})
			if c := wait(t, code); c != 0 {
				t.Errorf("exit code %d", c)
			}
		})
	}
}

func ptr[T any](v T) *T { return &v }

func TestTheRelayRefusesWhatItCannotSend(t *testing.T) {
	for name, tc := range map[string]struct {
		uid  int
		env  map[string]string
		dial error
		code int
		text string
	}{
		"root":              {uid: 0, code: 1, text: "cloudfactory: this account cannot open a shell.\n"},
		"an administrator":  {uid: 1000, code: 1, text: "cloudfactory: this account cannot open a shell.\n"},
		"a UID above":       {uid: 60000, code: 1, text: "cloudfactory: this account cannot open a shell.\n"},
		"a command":         {uid: 20001, env: map[string]string{"SSH_ORIGINAL_COMMAND": "ls \xff\xfe"}, code: 255, text: "cloudfactory: the command is not valid UTF-8 text.\n"},
		"a long command":    {uid: 20001, env: map[string]string{"SSH_ORIGINAL_COMMAND": strings.Repeat("a", 32<<10+1)}, code: 255, text: "cloudfactory: the command is longer than 32 KiB. Copy a script to the website and run it.\n"},
		"no socket":         {uid: 20001, dial: errors.New("connection refused"), code: 255, text: "cloudfactory: the SSH shell is not available now. Try again later.\n"},
		"no socket for you": {uid: 20002, dial: os.ErrPermission, code: 255, text: "cloudfactory: the SSH shell is not available now. Try again later.\n"},
	} {
		t.Run(name, func(t *testing.T) {
			asWebsiteUser(t, tc.uid)
			stdin, _ := pipe(t)
			stdout, stderr := tempFile(t), tempFile(t)
			dialled := false
			dial := func(string) (net.Conn, error) {
				dialled = true
				if tc.dial != nil {
					return nil, tc.dial
				}
				return nil, errors.New("the test does not connect")
			}
			if code := run(environment(tc.env), stdin, stdout, stderr, dial); code != tc.code {
				t.Errorf("exit code %d, want %d", code, tc.code)
			}
			if got := contents(t, stderr); got != tc.text {
				t.Errorf("stderr %q, want %q", got, tc.text)
			}
			if dialled != (tc.dial != nil) {
				t.Errorf("dialled: %v", dialled)
			}
			if got := contents(t, stdout); got != "" {
				t.Errorf("stdout %q", got)
			}
		})
	}
	// A command of 32 KiB is not too long for the relay.
	asWebsiteUser(t, 20001)
	a, dial := newAgent(t)
	stdin, _ := pipe(t)
	_, stdout := pipe(t)
	code := start(map[string]string{"SSH_ORIGINAL_COMMAND": strings.Repeat("a", 32<<10)}, stdin, stdout, tempFile(t), dial)
	if h := a.hello(); h.Command == nil || len(*h.Command) != 32<<10 {
		t.Errorf("hello %+v", h)
	}
	a.result(sshwire.ResultMsg{Exit: ptr(0)})
	wait(t, code)
}

// With no terminal, the relay sends the end of the input, and the command continues. The
// outputs stay apart, and the exit code of the command is the exit code of the relay.
func TestTheRelaySendsTheEndOfTheInputWithNoTerminal(t *testing.T) {
	asWebsiteUser(t, 20001)
	a, dial := newAgent(t)
	stdin, input := pipe(t)
	stdout, stderr := tempFile(t), tempFile(t)
	code := start(map[string]string{"SSH_ORIGINAL_COMMAND": "git-receive-pack '/app/repo.git'"}, stdin, stdout, stderr, dial)
	if h := a.hello(); h.TTY || h.Term != "" || h.Cols != 0 {
		t.Errorf("hello %+v", h)
	}
	data := []byte("PACK\x00\x10\x11\x04\xff")
	input.Write(data)
	input.Close()
	var got []byte
	for {
		kind, p := a.read()
		if kind == sshwire.InputEnd {
			break
		}
		if kind != sshwire.Input {
			t.Fatalf("frame %q", kind)
		}
		got = append(got, p...)
	}
	if !bytes.Equal(got, data) {
		t.Errorf("input %q", got)
	}
	a.send(sshwire.Output, []byte("ok refs/heads/main\n"))
	a.send(sshwire.ErrOutput, []byte("remote: deployed\n"))
	a.result(sshwire.ResultMsg{Exit: ptr(3)})
	if c := wait(t, code); c != 3 {
		t.Errorf("exit code %d", c)
	}
	if out, errOut := contents(t, stdout), contents(t, stderr); out != "ok refs/heads/main\n" || errOut != "remote: deployed\n" {
		t.Errorf("stdout %q, stderr %q", out, errOut)
	}
}

func TestTheExitCodeOfTheRelay(t *testing.T) {
	asWebsiteUser(t, 20001)
	for name, tc := range map[string]struct {
		end  func(a *agent)
		code int
		text string
	}{
		"0":         {end: func(a *agent) { a.result(sshwire.ResultMsg{Exit: ptr(0)}) }, code: 0},
		"255":       {end: func(a *agent) { a.result(sshwire.ResultMsg{Exit: ptr(255)}) }, code: 255},
		"too large": {end: func(a *agent) { a.result(sshwire.ResultMsg{Exit: ptr(256)}) }, code: 255},
		"less than": {end: func(a *agent) { a.result(sshwire.ResultMsg{Exit: ptr(-1)}) }, code: 255},
		// The agent closed the session, or did not start it. The reason cannot change the
		// terminal of the client.
		"a reason": {
			end: func(a *agent) {
				a.result(sshwire.ResultMsg{Reason: "The website is stopped.\x1b[2J\r\n Start it in the panel.‮\x07"})
			},
			code: 255, text: "cloudfactory: The website is stopped.[2J Start it in the panel.\n",
		},
		"no reason":                  {end: func(a *agent) { a.result(sshwire.ResultMsg{}) }, code: 255, text: "cloudfactory: the server closed the session.\n"},
		"no result":                  {end: func(a *agent) { a.conn.Close() }, code: 255, text: "cloudfactory: the connection to the server closed.\n"},
		"a hello":                    {end: func(a *agent) { a.send(sshwire.Hello, []byte(`{"v":1}`)) }, code: 255, text: "cloudfactory: the server sent data that is not valid.\n"},
		"a result that is not valid": {end: func(a *agent) { a.send(sshwire.Result, []byte(`{"exit":"0"}`)) }, code: 255, text: "cloudfactory: the server sent data that is not valid.\n"},
		"a frame that is not known":  {end: func(a *agent) { a.conn.Write([]byte("X\x00\x00\x00\x00")) }, code: 255, text: "cloudfactory: the server sent data that is not valid.\n"},
	} {
		t.Run(name, func(t *testing.T) {
			a, dial := newAgent(t)
			stdin, _ := pipe(t)
			_, stdout := pipe(t)
			stderr := tempFile(t)
			code := start(nil, stdin, stdout, stderr, dial)
			a.hello()
			tc.end(a)
			if c := wait(t, code); c != tc.code {
				t.Errorf("exit code %d, want %d", c, tc.code)
			}
			if got := contents(t, stderr); got != tc.text {
				t.Errorf("stderr %q, want %q", got, tc.text)
			}
		})
	}
}

// sshd does not stop a session with no terminal when the client goes away (finding 2). The
// relay sees the end of its standard output and ends, so the agent stops the command.
func TestTheRelayEndsWhenTheClientIsGone(t *testing.T) {
	asWebsiteUser(t, 20001)
	a, dial := newAgent(t)
	// The input stays open, and the command sends no output.
	stdin, _ := pipe(t)
	client, stdout := pipe(t)
	code := start(map[string]string{"SSH_ORIGINAL_COMMAND": "sleep 600"}, stdin, stdout, tempFile(t), dial)
	a.hello()
	client.Close()
	if c := wait(t, code); c != 255 {
		t.Errorf("exit code %d", c)
	}
	// The relay sent no end of the input, and closed the connection.
	if kind, _ := a.read(); kind != 0 {
		t.Errorf("frame %q", kind)
	}
}

// openPTY gives the two sides of a new pseudo-terminal: the client side for the test, and the
// side of the relay.
func openPTY(t *testing.T) (client, tty *os.File) {
	t.Helper()
	if _, err := os.Stat("/dev/ptmx"); err != nil {
		t.Skip("no pseudo-terminals")
	}
	client, err := os.OpenFile("/dev/ptmx", os.O_RDWR|unix.O_NOCTTY|unix.O_CLOEXEC, 0)
	if err != nil {
		t.Skip(err)
	}
	var n int
	err = control(client, func(fd int) error {
		if err := unix.IoctlSetPointerInt(fd, unix.TIOCSPTLCK, 0); err != nil {
			return err
		}
		var err error
		n, err = unix.IoctlGetInt(fd, unix.TIOCGPTN)
		return err
	})
	if err != nil {
		client.Close()
		t.Skip(err)
	}
	tty, err = os.OpenFile(fmt.Sprintf("/dev/pts/%d", n), os.O_RDWR|unix.O_NOCTTY|unix.O_CLOEXEC, 0)
	if err != nil {
		client.Close()
		t.Skip(err)
	}
	t.Cleanup(func() { client.Close(); tty.Close() })
	return client, tty
}

func setSize(t *testing.T, f *os.File, cols, rows uint16) {
	t.Helper()
	if err := control(f, func(fd int) error {
		return unix.IoctlSetWinsize(fd, unix.TIOCSWINSZ, &unix.Winsize{Col: cols, Row: rows})
	}); err != nil {
		t.Fatal(err)
	}
}

func termios(t *testing.T, f *os.File) unix.Termios {
	t.Helper()
	var got unix.Termios
	if err := control(f, func(fd int) error {
		tio, err := unix.IoctlGetTermios(fd, unix.TCGETS)
		if err == nil {
			got = *tio
		}
		return err
	}); err != nil {
		t.Fatal(err)
	}
	return got
}

// readFrame reads the next frame that is not input, for example a new size.
func (a *agent) readFrame() (byte, []byte) {
	a.t.Helper()
	for {
		kind, p := a.read()
		if kind != sshwire.Input {
			return kind, p
		}
	}
}

// readClient reads what the terminal of the client shows, until it has the length of want.
func readClient(t *testing.T, client *os.File, want string) {
	t.Helper()
	client.SetReadDeadline(time.Now().Add(5 * time.Second))
	got := make([]byte, 0, len(want))
	buf := make([]byte, 256)
	for len(got) < len(want) {
		n, err := client.Read(buf)
		got = append(got, buf[:n]...)
		if err != nil {
			t.Fatalf("the client got %q, %v", got, err)
		}
	}
	if string(got) != want {
		t.Errorf("the client got %q, want %q", got, want)
	}
}

func TestTheRelayWithATerminal(t *testing.T) {
	asWebsiteUser(t, 20001)
	client, tty := openPTY(t)
	setSize(t, client, 100, 30)
	before := termios(t, tty)
	a, dial := newAgent(t)
	code := start(map[string]string{"TERM": strings.Repeat("x", 100), "SSH_CONNECTION": "203.0.113.5 50122 10.0.0.2 2200"}, tty, tty, tty, dial)
	h := a.hello()
	if !h.TTY || h.Term != strings.Repeat("x", 64) || h.Cols != 100 || h.Rows != 30 || h.Command != nil || h.Client != "203.0.113.5" {
		t.Errorf("hello %+v", h)
	}
	// The terminal of sshd is in raw mode: the keys go to the agent as they are.
	for deadline := time.Now().Add(5 * time.Second); ; time.Sleep(10 * time.Millisecond) {
		raw := termios(t, tty)
		if raw.Lflag&(unix.ICANON|unix.ECHO|unix.ISIG) == 0 && raw.Oflag&unix.OPOST == 0 && raw.Iflag&unix.ICRNL == 0 {
			break
		}
		if time.Now().After(deadline) {
			t.Fatalf("the terminal is not in raw mode: %+v", raw)
		}
	}
	client.Write([]byte("ls\r\x03"))
	var keys []byte
	for len(keys) < 4 {
		kind, p := a.read()
		if kind != sshwire.Input {
			t.Fatalf("frame %q", kind)
		}
		keys = append(keys, p...)
	}
	if string(keys) != "ls\r\x03" {
		t.Errorf("keys %q", keys)
	}
	// A new size, with SIGWINCH.
	setSize(t, client, 120, 40)
	unix.Kill(os.Getpid(), unix.SIGWINCH)
	if kind, p := a.readFrame(); kind != sshwire.Resize || string(p) != `{"cols":120,"rows":40}` {
		t.Errorf("frame %q %s", kind, p)
	}
	a.send(sshwire.Output, []byte("app$ "))
	readClient(t, client, "app$ ")
	a.result(sshwire.ResultMsg{Reason: "The session closed after 30 minutes with no input."})
	if c := wait(t, code); c != 255 {
		t.Errorf("exit code %d", c)
	}
	readClient(t, client, "cloudfactory: The session closed after 30 minutes with no input.\r\n")
	// The relay sets the mode of the terminal again.
	if after := termios(t, tty); after != before {
		t.Errorf("mode %+v, want %+v", after, before)
	}
}

// With a terminal, the end of the input means that the client is gone. The relay then ends,
// and sends no end of the input.
func TestTheRelayWithATerminalEndsWithTheClient(t *testing.T) {
	asWebsiteUser(t, 20001)
	client, tty := openPTY(t)
	a, dial := newAgent(t)
	code := start(nil, tty, tty, tty, dial)
	if h := a.hello(); !h.TTY || h.Cols != 0 {
		t.Errorf("hello %+v", h)
	}
	client.Close()
	if c := wait(t, code); c != 255 {
		t.Errorf("exit code %d", c)
	}
	if kind, _ := a.readFrame(); kind != 0 {
		t.Errorf("frame %q", kind)
	}
}
