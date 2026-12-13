package execx

import (
	"bytes"
	"context"
	"errors"
	"io"
	"os"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"
)

func TestHostExecKeepsTheOutputsApartAndGivesTheExitCode(t *testing.T) {
	var stdout, stderr bytes.Buffer
	code, err := Host{}.Exec(context.Background(), strings.NewReader("from stdin"), &stdout, &stderr,
		"sh", "-c", "cat; echo e >&2; exit 3")
	if err != nil || code != 3 {
		t.Fatalf("code %d, err %v", code, err)
	}
	if stdout.String() != "from stdin" || stderr.String() != "e\n" {
		t.Fatalf("stdout %q, stderr %q", stdout.String(), stderr.String())
	}
	// A signal gives 128 and its number, as in a shell.
	code, err = Host{}.Exec(context.Background(), nil, io.Discard, io.Discard, "sh", "-c", "kill -TERM $$")
	if err != nil || code != 143 {
		t.Fatalf("a command that SIGTERM stopped: code %d, err %v", code, err)
	}
	// With no input, the command reads the end of its input at once.
	stdout.Reset()
	code, err = Host{}.Exec(context.Background(), nil, &stdout, nil, "sh", "-c", "cat; echo end")
	if err != nil || code != 0 || stdout.String() != "end\n" {
		t.Fatalf("no input: code %d, err %v, stdout %q", code, err, stdout.String())
	}
	if _, err := (Host{}).Exec(context.Background(), nil, nil, nil, "/no/such/program"); err == nil {
		t.Fatal("a program that does not exist gave no error")
	}
}

// "ssh host ls" keeps its input open after the end of ls.
func TestHostExecDoesNotWaitForTheEndOfTheInput(t *testing.T) {
	input, keys := io.Pipe()
	defer keys.Close()
	var stdout bytes.Buffer
	start := time.Now()
	code, err := Host{}.Exec(context.Background(), input, &stdout, io.Discard, "sh", "-c", "echo done")
	if err != nil || code != 0 || stdout.String() != "done\n" {
		t.Fatalf("code %d, err %v, stdout %q", code, err, stdout.String())
	}
	if took := time.Since(start); took > 2*time.Second {
		t.Fatalf("the agent waited %s for the input", took)
	}
	// The end of the input reaches the command.
	input, keys = io.Pipe()
	go func() {
		keys.Write([]byte("line\n"))
		keys.Close()
	}()
	stdout.Reset()
	code, err = Host{}.Exec(context.Background(), input, &stdout, io.Discard, "sh", "-c", "wc -l")
	if err != nil || code != 0 || strings.TrimSpace(stdout.String()) != "1" {
		t.Fatalf("code %d, err %v, stdout %q", code, err, stdout.String())
	}
}

// slowWriter is the output of an SSH client that stops reading: its first write waits.
type slowWriter struct {
	wait time.Duration
	once sync.Once
	syncBuffer
}

func (w *slowWriter) Write(p []byte) (int, error) {
	w.once.Do(func() { time.Sleep(w.wait) })
	return w.syncBuffer.Write(p)
}

// failWriter is an output that the agent cannot write any more.
type failWriter struct{}

func (failWriter) Write([]byte) (int, error) { return 0, errors.New("the connection closed") }

// A slow reader of the output gets all the output and then the exit code, also when it reads
// nothing for longer than the end of the command takes (adversarial review of the SSH shell,
// finding 5).
func TestHostExecGivesAllTheOutputToASlowReader(t *testing.T) {
	t.Parallel()
	// The command ends while the first write waits: the rest of the output is in the pipe.
	out := &slowWriter{wait: 2*stopDelay + time.Second}
	code, err := Host{}.Exec(context.Background(), nil, out, io.Discard, "head", "-c", "81920", "/dev/zero")
	if err != nil || code != 0 || len(out.String()) != 81920 {
		t.Fatalf("code %d, err %v, %d bytes of 81920", code, err, len(out.String()))
	}
}

// An output that the agent cannot write gives an error, not the exit code 0 of the command.
func TestHostExecGivesAnErrorWhenTheOutputIsLost(t *testing.T) {
	var stderr bytes.Buffer
	code, err := Host{}.Exec(context.Background(), nil, failWriter{}, &stderr, "sh", "-c", "head -c 262144 /dev/zero; echo e >&2")
	if err == nil {
		t.Fatalf("code %d with no error", code)
	}
	// The command does not wait for the full pipe of the output that is lost.
	if stderr.String() != "e\n" {
		t.Fatalf("stderr %q", stderr.String())
	}
}

// A program that left the session keeps the output open. Exec waits for the end of the
// output, as sshd does, and the output of the program is not lost.
func TestHostExecWaitsForTheEndOfTheOutput(t *testing.T) {
	var stdout bytes.Buffer
	code, err := Host{}.Exec(context.Background(), nil, &stdout, io.Discard, "sh", "-c", "(sleep 1; echo late) & echo early")
	if err != nil || code != 0 || stdout.String() != "early\nlate\n" {
		t.Fatalf("code %d, err %v, stdout %q", code, err, stdout.String())
	}
	// With one writer for the two outputs, the outputs share one pipe.
	stdout.Reset()
	code, err = Host{}.Exec(context.Background(), nil, &stdout, &stdout, "sh", "-c", "echo out; echo err >&2; echo out")
	if err != nil || code != 0 || stdout.String() != "out\nerr\nout\n" {
		t.Fatalf("one writer: code %d, err %v, stdout %q", code, err, stdout.String())
	}
}

func TestTheEndOfTheContextStopsAnExec(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	mark := t.TempDir() + "/pid"
	out := &syncBuffer{}
	input, keys := io.Pipe()
	defer keys.Close()
	type result struct {
		code int
		err  error
	}
	done := make(chan result, 1)
	go func() {
		code, err := Host{}.Exec(ctx, input, out, io.Discard, "sh", "-c", "sleep 60 & echo $! >"+mark+"; echo ready; wait")
		done <- result{code, err}
	}()
	waitFor(t, out, "ready")
	cancel()
	select {
	case r := <-done:
		if !errors.Is(r.err, context.Canceled) || r.code != 129 {
			t.Fatalf("code %d, err %v; want 129 (SIGHUP) and the error of the context", r.code, r.err)
		}
	case <-time.After(10 * time.Second):
		t.Fatal("the command did not stop")
	}
	raw, err := os.ReadFile(mark)
	if err != nil {
		t.Fatal(err)
	}
	pid, _ := strconv.Atoi(strings.TrimSpace(string(raw)))
	for range 40 {
		if syscall.Kill(pid, 0) != nil {
			return
		}
		time.Sleep(50 * time.Millisecond)
	}
	t.Fatalf("the program %d of the session still runs", pid)
}

func TestFakeExec(t *testing.T) {
	f := &Fake{Rules: []Rule{
		{Prefix: "rsync", Input: "bad", Output: "partial", Err: errors.New("rsync error: protocol"), Exit: 12},
		{Prefix: "rsync", Output: "files"},
		{Prefix: "false", Err: errors.New("failed")},
	}}
	input, keys := io.Pipe()
	type result struct {
		code int
		err  error
	}
	done := make(chan result, 1)
	var stdout, stderr bytes.Buffer
	go func() {
		code, err := f.Exec(context.Background(), input, &stdout, &stderr, "rsync", "--server", ".")
		done <- result{code, err}
	}()
	// The call is in the list while the command waits for its input.
	for deadline := time.Now().Add(5 * time.Second); !f.Called("rsync --server ."); time.Sleep(10 * time.Millisecond) {
		if time.Now().After(deadline) {
			t.Fatal("the call is not in the list")
		}
	}
	keys.Write([]byte("bad "))
	keys.Write([]byte("data"))
	keys.Close()
	if r := <-done; r.err != nil || r.code != 12 {
		t.Fatalf("code %d, err %v", r.code, r.err)
	}
	if stdout.String() != "partial" || stderr.String() != "rsync error: protocol" || f.Inputs[0] != "bad data" {
		t.Fatalf("stdout %q, stderr %q, input %q", stdout.String(), stderr.String(), f.Inputs[0])
	}
	stdout.Reset()
	stderr.Reset()
	if code, err := f.Exec(context.Background(), strings.NewReader("good"), &stdout, &stderr, "rsync"); err != nil || code != 0 || stdout.String() != "files" || stderr.Len() != 0 {
		t.Fatalf("code %d, err %v, stdout %q, stderr %q", code, err, stdout.String(), stderr.String())
	}
	if code, err := f.Exec(context.Background(), nil, nil, io.Discard, "false"); err != nil || code != 1 {
		t.Fatalf("a rule with an error: code %d, err %v", code, err)
	}
	// The end of the context ends a command that waits for its input.
	ctx, cancel := context.WithCancel(context.Background())
	open, w := io.Pipe()
	defer w.Close()
	go func() {
		time.Sleep(50 * time.Millisecond)
		cancel()
	}()
	if code, err := f.Exec(ctx, open, io.Discard, io.Discard, "sh"); !errors.Is(err, context.Canceled) || code != 129 {
		t.Fatalf("code %d, err %v", code, err)
	}
	if len(f.Calls) != 4 || len(f.Inputs) != 4 || len(f.Envs) != 4 {
		t.Fatalf("calls %q, inputs %q", f.Calls, f.Inputs)
	}
}
