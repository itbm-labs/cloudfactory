package execx

import (
	"bytes"
	"context"
	"io"
	"os"
	"strings"
	"sync"
	"testing"
	"time"
)

// syncBuffer is a buffer that the output goroutine and the test can use at the same time.
type syncBuffer struct {
	mu  sync.Mutex
	buf bytes.Buffer
}

func (b *syncBuffer) Write(p []byte) (int, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buf.Write(p)
}

func (b *syncBuffer) String() string {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buf.String()
}

// waitFor waits until the output has the text.
func waitFor(t *testing.T, out *syncBuffer, text string) {
	t.Helper()
	deadline := time.Now().Add(10 * time.Second)
	for !strings.Contains(out.String(), text) {
		if time.Now().After(deadline) {
			t.Fatalf("the output %q does not have %q", out.String(), text)
		}
		time.Sleep(20 * time.Millisecond)
	}
}

func TestHostRunsACommandInAPseudoTerminal(t *testing.T) {
	if _, err := os.Stat("/dev/ptmx"); err != nil {
		t.Skip("no pseudo-terminals on this computer")
	}
	in, keys := io.Pipe()
	out := &syncBuffer{}
	resize := make(chan TerminalSize, 1)
	done := make(chan struct{})
	var code int
	var err error
	go func() {
		defer close(done)
		code, err = Host{}.Terminal(context.Background(), TerminalSize{Cols: 100, Rows: 30}, in, out, resize,
			"sh", "-c", `stty size; [ -t 0 ] && echo tty; read line; stty size; echo "got $line"; exit 3`)
	}()
	waitFor(t, out, "30 100")
	waitFor(t, out, "tty")
	resize <- TerminalSize{Cols: 120, Rows: 40}
	time.Sleep(200 * time.Millisecond)
	keys.Write([]byte("hello\r"))
	<-done
	if err != nil || code != 3 {
		t.Fatalf("code %d, err %v", code, err)
	}
	// The terminal shows the keys (echo) and the output of the command.
	for _, want := range []string{"hello", "40 120", "got hello"} {
		if !strings.Contains(out.String(), want) {
			t.Fatalf("the output %q does not have %q", out.String(), want)
		}
	}
}

func TestTheEndOfTheContextStopsTheTerminal(t *testing.T) {
	if _, err := os.Stat("/dev/ptmx"); err != nil {
		t.Skip("no pseudo-terminals on this computer")
	}
	ctx, cancel := context.WithCancel(context.Background())
	out := &syncBuffer{}
	done := make(chan error)
	go func() {
		_, err := Host{}.Terminal(ctx, TerminalSize{Cols: 80, Rows: 24}, nil, out, nil, "sh", "-c", "echo ready; sleep 60")
		done <- err
	}()
	waitFor(t, out, "ready")
	cancel()
	select {
	case err := <-done:
		if err == nil {
			t.Fatal("want the error of the context")
		}
	case <-time.After(10 * time.Second):
		t.Fatal("the command did not stop")
	}
	if _, err := (Host{}).Terminal(context.Background(), TerminalSize{Cols: 5, Rows: 24}, nil, io.Discard, nil, "true"); err == nil {
		t.Fatal("a terminal of 5 columns is not valid")
	}
}

// heldWriter is the output of an SSH client that stops reading: its first write waits until
// release closes.
type heldWriter struct {
	syncBuffer
	once    sync.Once
	held    chan struct{}
	release chan struct{}
}

func newHeldWriter() *heldWriter {
	return &heldWriter{held: make(chan struct{}), release: make(chan struct{})}
}

func (w *heldWriter) Write(p []byte) (int, error) {
	first := false
	w.once.Do(func() { first = true })
	if first {
		close(w.held)
		<-w.release
	}
	return w.syncBuffer.Write(p)
}

// waitForFile waits until the file is there.
func waitForFile(t *testing.T, path string) {
	t.Helper()
	for deadline := time.Now().Add(10 * time.Second); ; time.Sleep(20 * time.Millisecond) {
		if _, err := os.Stat(path); err == nil {
			return
		}
		if time.Now().After(deadline) {
			t.Fatalf("%s is not there", path)
		}
	}
}

// startHeldTerminal starts a command that writes 6144 characters and "END" to a terminal, and
// ends while the first write of the output waits. The rest of the output then waits in the
// terminal. A Linux terminal holds about 4 KiB plus a buffer of 8 KiB, and the first read can
// take only 2 KiB, so more output can block the command.
func startHeldTerminal(t *testing.T, ctx context.Context) (*heldWriter, <-chan error, *int) {
	t.Helper()
	if _, err := os.Stat("/dev/ptmx"); err != nil {
		t.Skip("no pseudo-terminals on this computer")
	}
	out := newHeldWriter()
	t.Cleanup(func() {
		select {
		case <-out.release:
		default:
			close(out.release)
		}
	})
	mark := t.TempDir() + "/ended"
	done := make(chan error, 1)
	code := new(int)
	go func() {
		var err error
		*code, err = Host{}.Terminal(ctx, TerminalSize{Cols: 80, Rows: 24}, nil, out, nil,
			"sh", "-c", `head -c 6144 /dev/zero | tr '\0' x; printf END; touch "$0"`, mark)
		done <- err
	}()
	select {
	case <-out.held:
	case <-time.After(10 * time.Second):
		t.Fatal("no output")
	}
	waitForFile(t, mark)
	return out, done, code
}

// "ssh -t host cat big-file" with a slow SSH client: the client gets all the output, also when
// it reads nothing for longer than terminalQuiet after the end of the command.
func TestTheTerminalGivesAllTheOutputToASlowReader(t *testing.T) {
	t.Parallel()
	out, done, code := startHeldTerminal(t, context.Background())
	select {
	case err := <-done:
		t.Fatalf("Terminal did not wait for the output: err %v, %d bytes", err, len(out.String()))
	case <-time.After(terminalQuiet + time.Second):
	}
	close(out.release)
	select {
	case err := <-done:
		if err != nil || *code != 0 {
			t.Fatalf("code %d, err %v", *code, err)
		}
	case <-time.After(10 * time.Second):
		t.Fatal("Terminal did not end")
	}
	if got := out.String(); strings.Count(got, "x") != 6144 || !strings.HasSuffix(got, "END") {
		t.Fatalf("%d characters x, and the end %q", strings.Count(got, "x"), got[max(len(got)-10, 0):])
	}
}

// The end of the context stops the wait for a reader that does not read.
func TestTheEndOfTheContextStopsTheWaitForTheOutput(t *testing.T) {
	t.Parallel()
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	_, done, _ := startHeldTerminal(t, ctx)
	cancel()
	select {
	case err := <-done:
		if err == nil {
			t.Fatal("want the error of the context")
		}
	case <-time.After(terminalQuiet):
		t.Fatal("Terminal did not stop")
	}
}

// A program that left the session can keep the terminal open. Terminal waits while it writes,
// and stops terminalQuiet after its last output.
func TestTheTerminalStopsAfterTheLastOutput(t *testing.T) {
	t.Parallel()
	if _, err := os.Stat("/dev/ptmx"); err != nil {
		t.Skip("no pseudo-terminals on this computer")
	}
	// The program writes for longer than terminalQuiet after the end of the shell.
	out := &syncBuffer{}
	code, err := Host{}.Terminal(context.Background(), TerminalSize{Cols: 80, Rows: 24}, nil, out, nil,
		"sh", "-c", `trap "" HUP; (for i in 1 2 3 4 5 6 7 8; do sleep 0.4; printf "t$i "; done) & printf start`)
	if err != nil || code != 0 || !strings.Contains(out.String(), "start") || !strings.Contains(out.String(), "t8 ") {
		t.Fatalf("code %d, err %v, output %q", code, err, out.String())
	}
	// The program writes nothing.
	began := time.Now()
	code, err = Host{}.Terminal(context.Background(), TerminalSize{Cols: 80, Rows: 24}, nil, out, nil,
		"sh", "-c", `trap "" HUP; sleep 8 & printf start`)
	if took := time.Since(began); err != nil || code != 0 || took > terminalQuiet+3*time.Second {
		t.Fatalf("code %d, err %v, after %s", code, err, took)
	}
}
