// Command cf-ssh is the relay of the SSH shell (docs/security.md#the-ssh-shell). The SFTP
// container has it at /srv/cf-shell/cf-ssh. sshd starts it in the chroot /srv/cf-shell, as the
// login shell and the forced command of a website user in the group cf-shell.
//
// The relay connects to the socket of the agent for its UID (/sock/<uid>/ssh.sock), sends the
// facts of the session in one hello, and then relays the bytes of the session (sshwire). It
// decides nothing: the agent checks the facts, asks the panel, and runs the session in the
// container of the website.
//
// The relay is a static program. It uses only sshwire and golang.org/x/sys/unix, so that the
// build stage of images/sftp/Containerfile stays small.
package main

import (
	"encoding/json"
	"errors"
	"io"
	"net"
	"os"
	"os/signal"
	"path"
	"strconv"
	"strings"
	"sync"
	"time"
	"unicode"
	"unicode/utf8"

	"golang.org/x/sys/unix"

	"github.com/itbm/cloudfactory/agent/internal/sshwire"
)

const (
	// minUID and maxUID are the limits of the UID of a website user (host.WebsiteIDMin and
	// host.WebsiteIDMax).
	minUID = 20000
	maxUID = 59999
	// maxCommand is the longest command that the relay sends. The agent then refuses a command
	// that does not fit in the command log.
	maxCommand = 32 << 10
	// maxTerm and maxClient are the longest TERM and client address that the relay sends.
	maxTerm   = 64
	maxClient = 64
	// dialWait is the longest time that the relay waits for the socket of the agent.
	dialWait = 10 * time.Second
	// sizeEvery is the time between two checks of the size of the terminal. A terminal can
	// change its size with no SIGWINCH.
	sizeEvery = 2 * time.Second
	// hangUpEvery is the time between two checks of the output of a session with no terminal.
	hangUpEvery = time.Second
)

// The texts of the relay for the SSH client. Each starts with "cloudfactory: ".
const (
	textNoShell      = "this account cannot open a shell."
	textNotAvailable = "the SSH shell is not available now. Try again later."
	textClosed       = "the connection to the server closed."
	textNotValid     = "the server sent data that is not valid."
	textNoReason     = "the server closed the session."
	textNotText      = "the command is not valid UTF-8 text."
	textTooLong      = "the command is longer than 32 KiB. Copy a script to the website and run it."
)

// getuid gives the UID of the relay. Tests change it.
var getuid = unix.Getuid

func main() {
	// sshd starts the relay as "/cf-ssh -c /cf-ssh". The relay ignores its arguments.
	os.Exit(run(os.LookupEnv, os.Stdin, os.Stdout, os.Stderr, dial))
}

func dial(socket string) (net.Conn, error) {
	return net.DialTimeout("unix", socket, dialWait)
}

// run relays one session and gives the exit code of the relay: the exit code of the command,
// 1 for an account with no shell, or 255 when the session did not start or did not end
// normally.
func run(env func(string) (string, bool), stdin, stdout, stderr *os.File, dial func(string) (net.Conn, error)) int {
	uid := getuid()
	if uid < minUID || uid > maxUID {
		say(stderr, false, textNoShell)
		return 1
	}
	hello, err := facts(env, stdin)
	if err != nil {
		say(stderr, false, err.Error())
		return 255
	}
	signals := make(chan os.Signal, 1)
	signal.Notify(signals, unix.SIGHUP, unix.SIGTERM, unix.SIGINT)
	defer signal.Stop(signals)
	conn, err := dial(path.Join(sshwire.ChrootSocketDir, strconv.Itoa(uid), sshwire.SocketName))
	if err != nil {
		say(stderr, false, textNotAvailable)
		return 255
	}
	defer conn.Close()
	r := &relay{conn: conn}
	b, err := json.Marshal(hello)
	if err == nil {
		err = r.send(sshwire.Hello, b)
	}
	if err != nil {
		say(stderr, false, textNotAvailable)
		return 255
	}
	if hello.TTY {
		// The terminal of the container gets each key. The terminal of sshd only passes the
		// bytes, in both directions.
		if restore, err := makeRaw(stdin); err == nil {
			defer restore()
		}
	}
	// ended receives the exit code of the first goroutine that ends the session.
	ended := make(chan int, 3)
	stop := make(chan struct{})
	defer close(stop)
	go r.input(stdin, hello.TTY, ended)
	if hello.TTY {
		go r.watchSize(stdin, sshwire.SizeMsg{Cols: uint16(hello.Cols), Rows: uint16(hello.Rows)}, stop)
	} else {
		go watchHangUp(stdout, ended, stop)
	}
	go func() { ended <- r.output(stdout, stderr, hello.TTY) }()
	select {
	case code := <-ended:
		return code
	case <-signals:
		return 255
	}
}

// facts collects the facts of the session for the hello. The agent checks each fact again.
func facts(env func(string) (string, bool), stdin *os.File) (sshwire.HelloMsg, error) {
	h := sshwire.HelloMsg{V: sshwire.Version}
	// A blank command is a shell, as with no command.
	if command, ok := env("SSH_ORIGINAL_COMMAND"); ok && strings.TrimSpace(command) != "" {
		if !utf8.ValidString(command) {
			return h, errors.New(textNotText)
		}
		if len(command) > maxCommand {
			return h, errors.New(textTooLong)
		}
		h.Command = &command
	}
	if connection, ok := env("SSH_CONNECTION"); ok {
		if f := strings.Fields(connection); len(f) > 0 {
			h.Client = cut(f[0], maxClient)
		}
	}
	if isTerminal(stdin) {
		h.TTY = true
		if term, ok := env("TERM"); ok {
			h.Term = cut(term, maxTerm)
		}
		if size, ok := windowSize(stdin); ok {
			h.Cols, h.Rows = int(size.Cols), int(size.Rows)
		}
	}
	return h, nil
}

// cut gives the first n bytes of s.
func cut(s string, n int) string {
	if len(s) > n {
		return s[:n]
	}
	return s
}

// relay is the connection to the agent.
type relay struct {
	conn net.Conn
	// mu keeps the frames of the goroutines apart.
	mu sync.Mutex
}

func (r *relay) send(kind byte, p []byte) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	return sshwire.Write(r.conn, kind, p)
}

// input sends the standard input to the agent. With a terminal, the end of the input means
// that the client is gone, and the relay ends. With no terminal, the relay sends the end of
// the input, and the command continues.
func (r *relay) input(stdin *os.File, tty bool, ended chan<- int) {
	buf := make([]byte, sshwire.MaxData)
	for {
		n, err := stdin.Read(buf)
		if n > 0 {
			if r.send(sshwire.Input, buf[:n]) != nil {
				// The connection closed. output gives the exit code.
				return
			}
		}
		if err != nil {
			if tty {
				ended <- 255
				return
			}
			r.send(sshwire.InputEnd, nil)
			return
		}
	}
}

// watchSize sends the size of the terminal to the agent when it changes.
func (r *relay) watchSize(tty *os.File, last sshwire.SizeMsg, stop <-chan struct{}) {
	winch := make(chan os.Signal, 1)
	signal.Notify(winch, unix.SIGWINCH)
	defer signal.Stop(winch)
	tick := time.NewTicker(sizeEvery)
	defer tick.Stop()
	for {
		select {
		case <-stop:
			return
		case <-winch:
		case <-tick.C:
		}
		size, ok := windowSize(tty)
		if !ok || size == last || size.Cols == 0 || size.Rows == 0 {
			continue
		}
		last = size
		b, err := json.Marshal(size)
		if err != nil || r.send(sshwire.Resize, b) != nil {
			return
		}
	}
}

// watchHangUp ends the relay when the client of a session with no terminal is gone. sshd does
// not stop such a session when the client goes away, so a command with no output would keep
// the relay and the command open. The standard output of sshd then has an error or a hang-up.
func watchHangUp(stdout *os.File, ended chan<- int, stop <-chan struct{}) {
	for {
		select {
		case <-stop:
			return
		default:
		}
		var revents int16
		err := control(stdout, func(fd int) error {
			// With no events, poll gives only an error, a hang-up or a descriptor that is not
			// valid.
			fds := []unix.PollFd{{Fd: int32(fd)}}
			_, err := unix.Poll(fds, int(hangUpEvery/time.Millisecond))
			revents = fds[0].Revents
			return err
		})
		if errors.Is(err, unix.EINTR) {
			continue
		}
		if err != nil {
			return
		}
		if revents&(unix.POLLERR|unix.POLLHUP|unix.POLLNVAL) != 0 {
			ended <- 255
			return
		}
	}
}

// output writes the frames of the agent to the outputs until the result, and gives the exit
// code.
func (r *relay) output(stdout, stderr *os.File, tty bool) int {
	for {
		kind, p, err := sshwire.Read(r.conn, sshwire.MaxData)
		if errors.Is(err, sshwire.ErrFrame) {
			say(stderr, tty, textNotValid)
			return 255
		}
		if err != nil {
			say(stderr, tty, textClosed)
			return 255
		}
		switch kind {
		case sshwire.Output:
			if _, err := stdout.Write(p); err != nil {
				return 255
			}
		case sshwire.ErrOutput:
			if _, err := stderr.Write(p); err != nil {
				return 255
			}
		case sshwire.Result:
			m, err := sshwire.DecodeResult(p)
			if err != nil {
				say(stderr, tty, textNotValid)
				return 255
			}
			if m.Exit != nil {
				if *m.Exit < 0 || *m.Exit > 255 {
					return 255
				}
				return *m.Exit
			}
			reason := clean(m.Reason)
			if reason == "" {
				reason = textNoReason
			}
			say(stderr, tty, reason)
			return 255
		default:
			say(stderr, tty, textNotValid)
			return 255
		}
	}
}

// say writes a text of the relay to the standard error. A terminal in raw mode needs "\r\n" at
// the end of a line.
func say(w io.Writer, tty bool, text string) {
	end := "\n"
	if tty {
		end = "\r\n"
	}
	io.WriteString(w, "cloudfactory: "+text+end)
}

// clean removes the control characters from a reason of the agent, so that the reason cannot
// change the terminal of the client.
func clean(s string) string {
	return strings.Map(func(r rune) rune {
		if unicode.IsControl(r) || unicode.Is(unicode.Bidi_Control, r) || r == utf8.RuneError {
			return -1
		}
		return r
	}, s)
}

// control runs fn with the descriptor of the file. It does not change the file to blocking
// mode, as File.Fd does.
func control(f *os.File, fn func(fd int) error) error {
	raw, err := f.SyscallConn()
	if err != nil {
		return err
	}
	var ferr error
	if err := raw.Control(func(fd uintptr) { ferr = fn(int(fd)) }); err != nil {
		return err
	}
	return ferr
}

// isTerminal reports whether the file is a terminal.
func isTerminal(f *os.File) bool {
	return control(f, func(fd int) error {
		_, err := unix.IoctlGetTermios(fd, unix.TCGETS)
		return err
	}) == nil
}

// windowSize gives the size of a terminal.
func windowSize(f *os.File) (sshwire.SizeMsg, bool) {
	var size sshwire.SizeMsg
	err := control(f, func(fd int) error {
		ws, err := unix.IoctlGetWinsize(fd, unix.TIOCGWINSZ)
		if err == nil {
			size = sshwire.SizeMsg{Cols: ws.Col, Rows: ws.Row}
		}
		return err
	})
	return size, err == nil
}

// makeRaw puts a terminal in raw mode, as cfmakeraw does, and gives the function that sets the
// old mode again.
func makeRaw(f *os.File) (func(), error) {
	var old unix.Termios
	err := control(f, func(fd int) error {
		t, err := unix.IoctlGetTermios(fd, unix.TCGETS)
		if err != nil {
			return err
		}
		old = *t
		t.Iflag &^= unix.IGNBRK | unix.BRKINT | unix.PARMRK | unix.ISTRIP | unix.INLCR | unix.IGNCR | unix.ICRNL | unix.IXON
		t.Oflag &^= unix.OPOST
		t.Lflag &^= unix.ECHO | unix.ECHONL | unix.ICANON | unix.ISIG | unix.IEXTEN
		t.Cflag &^= unix.CSIZE | unix.PARENB
		t.Cflag |= unix.CS8
		t.Cc[unix.VMIN] = 1
		t.Cc[unix.VTIME] = 0
		return unix.IoctlSetTermios(fd, unix.TCSETS, t)
	})
	if err != nil {
		return nil, err
	}
	return func() {
		control(f, func(fd int) error { return unix.IoctlSetTermios(fd, unix.TCSETS, &old) })
	}, nil
}
