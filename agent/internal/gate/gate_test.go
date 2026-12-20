package gate

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"testing/iotest"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/execx"
)

var errKnown = errors.New("a known error")

type sum struct {
	A, B int
}

// start gives a client that is connected to a helper with a small policy. The helper runs
// the commands on this computer, and accepts the user of the test.
func start(t *testing.T) (*Client, *Server) {
	t.Helper()
	return startFor(t, []uint32{uint32(os.Getuid())})
}

// startFor is start for a helper that accepts only the users uids. The list is complete
// before the helper starts: a helper reads it for each connection.
func startFor(t *testing.T, uids []uint32) (*Client, *Server) {
	t.Helper()
	RegisterError("test-known", errKnown)
	dir := t.TempDir()
	echo, err := net.Listen("unix", filepath.Join(dir, "echo.sock"))
	if err != nil {
		t.Fatal(err)
	}
	go func() {
		for {
			conn, err := echo.Accept()
			if err != nil {
				return
			}
			go func() { defer conn.Close(); io.Copy(conn, conn) }()
		}
	}()
	s := &Server{
		Run: execx.Host{},
		Allow: func(c Command) error {
			switch c.Argv[0] {
			case "echo", "cat", "sleep", "tr", "sh", "env":
				return nil
			}
			return errors.New("not in the test list")
		},
		Ops: map[string]Handler{
			"add":  Op(func(_ context.Context, in sum) (int, error) { return in.A + in.B, nil }),
			"none": Op(func(context.Context, None) (None, error) { return None{}, nil }),
			"gone": Op(func(context.Context, None) (None, error) {
				return None{}, &fs.PathError{Op: "open", Path: "/x", Err: fs.ErrNotExist}
			}),
			"known": Op(func(context.Context, None) (None, error) { return None{}, errors.Join(errors.New("first"), errKnown) }),
		},
		Dial: func(ctx context.Context, name string) (net.Conn, error) {
			if name != "echo" {
				return nil, errors.New("not in the list")
			}
			return (&net.Dialer{}).DialContext(ctx, "unix", echo.Addr().String())
		},
		UIDs: uids,
	}
	path := filepath.Join(dir, "gate.sock")
	l, err := net.Listen("unix", path)
	if err != nil {
		t.Fatal(err)
	}
	go s.Serve(l)
	t.Cleanup(func() { l.Close(); echo.Close() })
	return &Client{Path: path}, s
}

// gates gives the two forms of the gate: a connection, and the same server in this process.
func gates(t *testing.T) map[string]Gate {
	c, s := start(t)
	return map[string]Gate{"socket": c, "local": s.Local()}
}

func TestRunOnlyAllowedCommands(t *testing.T) {
	for name, g := range gates(t) {
		t.Run(name, func(t *testing.T) {
			ctx := context.Background()
			out, err := g.Run(ctx, "echo", "one", "two")
			if err != nil || out != "one two\n" {
				t.Fatalf("echo = %q, %v", out, err)
			}
			out, err = g.RunInput(ctx, "from stdin", "cat")
			if err != nil || out != "from stdin" {
				t.Fatalf("cat = %q, %v", out, err)
			}
			out, err = g.RunEnv(ctx, []string{"CF_TEST_VALUE=secret"}, "", "sh", "-c", `printf %s "$CF_TEST_VALUE"`)
			if err != nil || out != "secret" {
				t.Fatalf("env = %q, %v", out, err)
			}
			_, err = g.Run(ctx, "id")
			if err == nil || !strings.Contains(err.Error(), "not in the list") {
				t.Fatalf("a command that is not in the list was not refused: %v", err)
			}
			// The text of an error is the same on both sides.
			_, err = g.Run(ctx, "sh", "-c", "echo problem >&2; exit 7")
			if err == nil || !strings.Contains(err.Error(), "exit status 7") || !strings.Contains(err.Error(), "problem") {
				t.Fatalf("error = %v", err)
			}
		})
	}
}

// TestOutputLimitThroughTheGate checks that a command with too much output gives the part
// of the output and ErrOutputLimit on the side of the worker.
func TestOutputLimitThroughTheGate(t *testing.T) {
	for name, g := range gates(t) {
		t.Run(name, func(t *testing.T) {
			script := fmt.Sprintf("head -c %d /dev/zero | tr '\\0' x", 2*execx.MaxOutput)
			out, err := g.Run(context.Background(), "sh", "-c", script)
			if !errors.Is(err, execx.ErrOutputLimit) {
				t.Fatalf("error = %v, want ErrOutputLimit", err)
			}
			if !strings.HasPrefix(out, "xxxx") {
				t.Fatalf("the output is not kept: %d bytes", len(out))
			}
		})
	}
}

func TestPipeAndStream(t *testing.T) {
	for name, g := range gates(t) {
		t.Run(name, func(t *testing.T) {
			ctx := context.Background()
			if err := g.Pipe(ctx, []string{"echo", "x"}, []string{"cat"}); err != nil {
				t.Fatal(err)
			}
			if err := g.Pipe(ctx, []string{"echo", "x"}, []string{"id"}); err == nil {
				t.Fatal("a pipe to a command that is not in the list was not refused")
			}
			// 3 MB go through the command and come back.
			in := bytes.Repeat([]byte("abcdefgh"), 3<<17)
			var out bytes.Buffer
			if err := g.Stream(ctx, bytes.NewReader(in), &out, "tr", "a-h", "A-H"); err != nil {
				t.Fatal(err)
			}
			if out.Len() != len(in) || !bytes.HasPrefix(out.Bytes(), []byte("ABCDEFGH")) {
				t.Fatalf("stream gave %d bytes, want %d", out.Len(), len(in))
			}
			out.Reset()
			if err := g.Stream(ctx, nil, &out, "echo", "only output"); err != nil || out.String() != "only output\n" {
				t.Fatalf("stream with no input = %q, %v", out.String(), err)
			}
			// A command that does not read its input.
			if err := g.Stream(ctx, bytes.NewReader(in), nil, "echo", "ignore"); err != nil {
				t.Fatal(err)
			}
			if err := g.Stream(ctx, nil, &out, "sh", "-c", "exit 3"); err == nil || !strings.Contains(err.Error(), "exit status 3") {
				t.Fatalf("stream error = %v", err)
			}
			// The environment of a stream, for example the credentials of restic.
			out.Reset()
			script := `cat >/dev/null; printf "complete %s" "$CF_TEST_VALUE"`
			if err := g.StreamEnv(ctx, []string{"CF_TEST_VALUE=secret"}, bytes.NewReader(in), &out, "sh", "-c", script); err != nil || out.String() != "complete secret" {
				t.Fatalf("stream with environment = %q, %v", out.String(), err)
			}
			// An input that fails stops the command before the end of its input.
			out.Reset()
			failing := io.MultiReader(bytes.NewReader(in), iotestErr{})
			if err := g.StreamEnv(ctx, nil, failing, &out, "sh", "-c", script); err == nil || strings.Contains(out.String(), "complete") {
				t.Fatalf("stream with an input that failed = %q, %v", out.String(), err)
			}
		})
	}
}

// iotestErr is an input that fails.
type iotestErr struct{}

func (iotestErr) Read([]byte) (int, error) { return 0, errKnown }

// An error of the gate can go through the gate again, for example the error of a command
// whose output is the input of a second command. A runner can give the error of the input as
// the error of the command, as execx.Fake does.
func TestAnErrorOfTheGateGoesThroughTheGateAgain(t *testing.T) {
	c, _ := start(t)
	first := c.Call(context.Background(), "known", nil, nil)
	s := &Server{Run: &execx.Fake{}, Allow: func(Command) error { return nil }}
	done := make(chan error, 1)
	go func() {
		done <- s.Local().Stream(context.Background(), iotest.ErrReader(first), io.Discard, "cat")
	}()
	select {
	case err := <-done:
		if !errors.Is(err, errKnown) {
			t.Fatalf("stream with an input that failed: %v", err)
		}
	case <-time.After(10 * time.Second):
		t.Fatal("the gate did not answer")
	}
}

func TestCallOperations(t *testing.T) {
	for name, g := range gates(t) {
		t.Run(name, func(t *testing.T) {
			ctx := context.Background()
			var got int
			if err := g.Call(ctx, "add", sum{A: 2, B: 3}, &got); err != nil || got != 5 {
				t.Fatalf("add = %d, %v", got, err)
			}
			if err := g.Call(ctx, "none", nil, nil); err != nil {
				t.Fatal(err)
			}
			if err := g.Call(ctx, "remove-all", nil, nil); err == nil || !strings.Contains(err.Error(), "not in the list") {
				t.Fatalf("an operation that is not in the list was not refused: %v", err)
			}
			if err := g.Call(ctx, "add", map[string]any{"A": 1, "path": "/etc"}, &got); err == nil {
				t.Fatal("a value that the operation does not have was not refused")
			}
			err := g.Call(ctx, "gone", nil, nil)
			if !errors.Is(err, fs.ErrNotExist) || errors.Is(err, errKnown) {
				t.Fatalf("the error is not fs.ErrNotExist only: %v", err)
			}
			err = g.Call(ctx, "known", nil, nil)
			if !errors.Is(err, errKnown) || !strings.Contains(err.Error(), "first") {
				t.Fatalf("the known error did not go through the gate: %v", err)
			}
		})
	}
}

func TestDialOnlyListedSockets(t *testing.T) {
	for name, g := range gates(t) {
		t.Run(name, func(t *testing.T) {
			ctx := context.Background()
			conn, err := g.Dial(ctx, "echo")
			if err != nil {
				t.Fatal(err)
			}
			defer conn.Close()
			if _, err := conn.Write([]byte("hello")); err != nil {
				t.Fatal(err)
			}
			buf := make([]byte, 5)
			conn.SetReadDeadline(time.Now().Add(5 * time.Second))
			if _, err := io.ReadFull(conn, buf); err != nil || string(buf) != "hello" {
				t.Fatalf("echo = %q, %v", buf, err)
			}
			if _, err := g.Dial(ctx, "docker"); err == nil {
				t.Fatal("a socket that is not in the list was not refused")
			}
		})
	}
}

// A target of the list that does not listen is not a refusal. The log of the root helper shows
// a refusal only for a name that is not in the list.
func TestAFailedConnectionIsNotARefusal(t *testing.T) {
	_, err := (&net.Dialer{}).DialContext(context.Background(), "unix", filepath.Join(t.TempDir(), "no.sock"))
	if err == nil || !dialFailed(err) {
		t.Fatalf("a socket that does not exist: dialFailed(%v) is not true", err)
	}
	if !dialFailed(errors.Join(errKnown, err)) {
		t.Fatal("a network error in a different error: dialFailed is not true")
	}
	if dialFailed(errors.New("the name is not in the list")) {
		t.Fatal("a name that is not in the list: dialFailed is true")
	}
}

// The time limit of a job stops the command in the helper.
func TestTheEndOfTheRequestStopsTheCommand(t *testing.T) {
	c, _ := start(t)
	ctx, cancel := context.WithTimeout(context.Background(), 200*time.Millisecond)
	defer cancel()
	begin := time.Now()
	_, err := c.Run(ctx, "sleep", "30")
	if !errors.Is(err, context.DeadlineExceeded) {
		t.Fatalf("error = %v", err)
	}
	if time.Since(begin) > 5*time.Second {
		t.Fatal("the request did not stop at its time limit")
	}
}

func TestOnlyTheWorkerUserCanConnect(t *testing.T) {
	if os.Getuid() == 0 {
		t.Skip("root can always connect")
	}
	c, _ := startFor(t, nil)
	if _, err := c.Run(context.Background(), "echo", "x"); err == nil {
		t.Fatal("a user that is not in the list could connect")
	}
}

// lockedBuffer is a buffer for the output of a terminal and the test at the same time.
type lockedBuffer struct {
	mu  sync.Mutex
	buf bytes.Buffer
}

func (b *lockedBuffer) Write(p []byte) (int, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buf.Write(p)
}

func (b *lockedBuffer) String() string {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buf.String()
}

func eventually(t *testing.T, cond func() bool) {
	t.Helper()
	for deadline := time.Now().Add(10 * time.Second); !cond(); time.Sleep(20 * time.Millisecond) {
		if time.Now().After(deadline) {
			t.Fatal("the condition did not become true")
		}
	}
}

func TestATerminalOfTheHelperSendsKeysSizesAndTheExitCode(t *testing.T) {
	if _, err := os.Stat("/dev/ptmx"); err != nil {
		t.Skip("no pseudo-terminals on this computer")
	}
	c, s := start(t)
	for name, g := range map[string]Gate{"socket": c, "local": s.Local()} {
		t.Run(name, func(t *testing.T) {
			out := &lockedBuffer{}
			term, err := g.Terminal(context.Background(), execx.TerminalSize{Cols: 90, Rows: 20}, out,
				"sh", "-c", `stty size; read a; stty size; echo "got $a"; exit 7`)
			if err != nil {
				t.Fatal(err)
			}
			eventually(t, func() bool { return strings.Contains(out.String(), "20 90") })
			if err := term.Resize(execx.TerminalSize{Cols: 132, Rows: 43}); err != nil {
				t.Fatal(err)
			}
			time.Sleep(200 * time.Millisecond)
			if _, err := term.Write([]byte("keys\r")); err != nil {
				t.Fatal(err)
			}
			code, err := term.Wait()
			if err != nil || code != 7 {
				t.Fatalf("code %d, err %v", code, err)
			}
			for _, want := range []string{"43 132", "got keys"} {
				if !strings.Contains(out.String(), want) {
					t.Fatalf("the output %q does not have %q", out.String(), want)
				}
			}
		})
	}
}

func TestTheHelperRefusesATerminalThatIsNotInItsPolicy(t *testing.T) {
	c, s := start(t)
	for _, g := range []Gate{c, s.Local()} {
		term, err := g.Terminal(context.Background(), execx.TerminalSize{Cols: 80, Rows: 24}, io.Discard, "bash")
		if err != nil {
			t.Fatal(err)
		}
		if _, err := term.Wait(); err == nil || !strings.Contains(err.Error(), "not in the list") {
			t.Fatalf("got %v", err)
		}
		term, _ = g.Terminal(context.Background(), execx.TerminalSize{Cols: 2, Rows: 24}, io.Discard, "sh")
		if _, err := term.Wait(); err == nil || !strings.Contains(err.Error(), "size") {
			t.Fatalf("got %v", err)
		}
	}
}

func TestClosingATerminalStopsTheCommand(t *testing.T) {
	if _, err := os.Stat("/dev/ptmx"); err != nil {
		t.Skip("no pseudo-terminals on this computer")
	}
	c, s := start(t)
	for _, g := range []Gate{c, s.Local()} {
		out := &lockedBuffer{}
		term, err := g.Terminal(context.Background(), execx.TerminalSize{Cols: 80, Rows: 24}, out, "sh", "-c", "echo ready; sleep 60")
		if err != nil {
			t.Fatal(err)
		}
		eventually(t, func() bool { return strings.Contains(out.String(), "ready") })
		term.Close()
		done := make(chan struct{})
		go func() { term.Wait(); close(done) }()
		select {
		case <-done:
		case <-time.After(10 * time.Second):
			t.Fatal("the command did not stop")
		}
	}
}

func TestAnExecOfTheHelperSendsInputEndErrorsAndTheExitCode(t *testing.T) {
	c, s := start(t)
	for name, g := range map[string]Gate{"socket": c, "local": s.Local()} {
		t.Run(name, func(t *testing.T) {
			stdout, stderr := &lockedBuffer{}, &lockedBuffer{}
			p, err := g.Exec(context.Background(), stdout, stderr, "sh", "-c", `echo started; cat; echo problem >&2; exit 7`)
			if err != nil {
				t.Fatal(err)
			}
			eventually(t, func() bool { return strings.Contains(stdout.String(), "started") })
			// Binary data with the bytes of a detach key and of the end of a terminal.
			data := []byte("data\x00\x10\x11\x04\xff\n")
			if _, err := p.Write(data); err != nil {
				t.Fatal(err)
			}
			if err := p.CloseInput(); err != nil {
				t.Fatal(err)
			}
			code, err := p.Wait()
			if err != nil || code != 7 {
				t.Fatalf("code %d, err %v", code, err)
			}
			if stdout.String() != "started\n"+string(data) || stderr.String() != "problem\n" {
				t.Fatalf("stdout %q, stderr %q", stdout.String(), stderr.String())
			}
			// An exit code of 0, and a command that does not read its input.
			p, err = g.Exec(context.Background(), io.Discard, nil, "sh", "-c", "echo ignored >&2")
			if err != nil {
				t.Fatal(err)
			}
			if code, err := p.Wait(); err != nil || code != 0 {
				t.Fatalf("code %d, err %v", code, err)
			}
		})
	}
}

func TestTheHelperRefusesAnExecThatIsNotInItsPolicy(t *testing.T) {
	c, s := start(t)
	for _, g := range []Gate{c, s.Local()} {
		p, err := g.Exec(context.Background(), io.Discard, io.Discard, "bash", "-c", "id")
		if err != nil {
			t.Fatal(err)
		}
		if _, err := p.Wait(); err == nil || !strings.Contains(err.Error(), "not in the list") {
			t.Fatalf("got %v", err)
		}
	}
	// A helper with no exec.
	s = &Server{Run: runOnly{execx.Host{}}, Allow: func(Command) error { return nil }, UIDs: []uint32{uint32(os.Getuid())}}
	path := filepath.Join(t.TempDir(), "gate.sock")
	l, err := net.Listen("unix", path)
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	go s.Serve(l)
	for _, g := range []Gate{&Client{Path: path}, s.Local()} {
		p, err := g.Exec(context.Background(), io.Discard, io.Discard, "sh", "-c", "true")
		if err != nil {
			t.Fatal(err)
		}
		if _, err := p.Wait(); err == nil || !strings.Contains(err.Error(), "no exec") {
			t.Fatalf("got %v", err)
		}
	}
}

// runOnly is a runner with no terminals and no exec.
type runOnly struct{ execx.Runner }

func TestClosingAnExecStopsTheCommand(t *testing.T) {
	c, s := start(t)
	for name, g := range map[string]Gate{"socket": c, "local": s.Local()} {
		t.Run(name, func(t *testing.T) {
			out := &lockedBuffer{}
			p, err := g.Exec(context.Background(), out, io.Discard, "sh", "-c", "echo ready; sleep 60")
			if err != nil {
				t.Fatal(err)
			}
			eventually(t, func() bool { return strings.Contains(out.String(), "ready") })
			p.Close()
			done := make(chan struct{})
			go func() { p.Wait(); close(done) }()
			select {
			case <-done:
			case <-time.After(10 * time.Second):
				t.Fatal("the command did not stop")
			}
		})
	}
}

// A program that left the session keeps the output open after the end of the command. The
// exit code comes after its output, and the input of the worker does not wait in that time.
func TestAnExecWaitsForTheOutputButNotForTheInput(t *testing.T) {
	c, s := start(t)
	for name, g := range map[string]Gate{"socket": c, "local": s.Local()} {
		t.Run(name, func(t *testing.T) {
			out := &lockedBuffer{}
			p, err := g.Exec(context.Background(), out, io.Discard, "sh", "-c", "(sleep 2; echo late) & echo started")
			if err != nil {
				t.Fatal(err)
			}
			eventually(t, func() bool { return strings.Contains(out.String(), "started") })
			time.Sleep(200 * time.Millisecond)
			written := make(chan error, 1)
			go func() {
				var err error
				for range 3 {
					if _, err = p.Write([]byte("keys\n")); err != nil {
						break
					}
				}
				written <- err
			}()
			select {
			case err := <-written:
				if err != nil {
					t.Fatalf("input after the end of the command: %v", err)
				}
			case <-time.After(time.Second):
				t.Fatal("the input waited for the end of the output")
			}
			if code, err := p.Wait(); err != nil || code != 0 || out.String() != "started\nlate\n" {
				t.Fatalf("code %d, err %v, output %q", code, err, out.String())
			}
		})
	}
}

// Only an exec has a standard error. The worker refuses such a message for a different
// request.
func TestAnErrorOutputOutsideAnExecIsNotValid(t *testing.T) {
	path := filepath.Join(t.TempDir(), "gate.sock")
	l, err := net.Listen("unix", path)
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	go func() {
		conn, err := l.Accept()
		if err != nil {
			return
		}
		defer conn.Close()
		readMessage(conn)
		writeMessage(conn, msgErrOutput, []byte("x"))
		writeMessage(conn, msgResponse, []byte(`{"out":"y"}`))
	}()
	if _, err := (&Client{Path: path}).Run(context.Background(), "echo", "y"); err == nil || !strings.Contains(err.Error(), "not valid") {
		t.Fatalf("got %v", err)
	}
}

func TestPeerCredGivesTheUIDAndTheGID(t *testing.T) {
	path := filepath.Join(t.TempDir(), "peer.sock")
	l, err := net.Listen("unix", path)
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	accepted := make(chan net.Conn, 1)
	go func() {
		conn, err := l.Accept()
		if err != nil {
			close(accepted)
			return
		}
		accepted <- conn
	}()
	client, err := net.Dial("unix", path)
	if err != nil {
		t.Fatal(err)
	}
	defer client.Close()
	conn, ok := <-accepted
	if !ok {
		t.Fatal("no connection")
	}
	defer conn.Close()
	uid, gid, err := PeerCred(conn)
	if err != nil || uid != uint32(os.Getuid()) || gid != uint32(os.Getgid()) {
		t.Fatalf("uid %d, gid %d, err %v; want %d and %d", uid, gid, err, os.Getuid(), os.Getgid())
	}
	if _, _, err := PeerCred(&net.TCPConn{}); err == nil {
		t.Fatal("a connection that is not a Unix socket gave no error")
	}
}
