package execx

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"strings"
	"sync"
	"syscall"
	"time"
)

// ExecRunner runs a command with separate pipes, for a session with no terminal, for example
// rsync or git over SSH. These programs need the standard output and the standard error
// apart, the end of the standard input and the exit code.
type ExecRunner interface {
	// Exec runs the command. stdin is its standard input, and its end closes the standard
	// input of the command. stdout and stderr receive the outputs of the command. Exec gives
	// the exit code when the command ends. When the context ends, Exec stops the command.
	Exec(ctx context.Context, stdin io.Reader, stdout, stderr io.Writer, name string, args ...string) (int, error)
}

// Exec runs the command with separate pipes. The command is the leader of a new session. When
// the context ends, the session gets SIGHUP, as from the end of a terminal, and after
// stopDelay SIGKILL. The exit code is that of the command, or 128 and the number of the signal
// that stopped it.
//
// Exec copies the outputs itself, and gives the exit code after their end, as sshd does: a
// slow reader of an output slows the copy, and no output is lost. A program that left the
// session can keep an output open, so only the end of the context stops the wait. When Exec
// cannot write an output, it gives an error.
func (h Host) Exec(ctx context.Context, stdin io.Reader, stdout, stderr io.Writer, name string, args ...string) (int, error) {
	cmd := exec.CommandContext(ctx, name, args...)
	cmd.Dir = Dir
	cmd.Env = append(serviceEnviron(cmd.Environ()), h.Env...)
	cmd.SysProcAttr = &syscall.SysProcAttr{Setsid: true}
	var killMu sync.Mutex
	var reaped bool
	var killTimer *time.Timer
	defer func() {
		killMu.Lock()
		reaped = true
		if killTimer != nil {
			killTimer.Stop()
		}
		killMu.Unlock()
	}()
	cmd.Cancel = func() error {
		pid := cmd.Process.Pid
		err := syscall.Kill(-pid, syscall.SIGHUP)
		if errors.Is(err, syscall.ESRCH) {
			return os.ErrProcessDone
		}
		killMu.Lock()
		if !reaped {
			killTimer = time.AfterFunc(stopDelay, func() {
				killMu.Lock()
				done := reaped
				killMu.Unlock()
				if !done {
					_ = syscall.Kill(-pid, syscall.SIGKILL)
				}
			})
		}
		killMu.Unlock()
		return err
	}
	// One pipe for each output. When the two outputs have the same writer, they share a pipe,
	// so that one goroutine writes to it.
	var copies []*outputCopy
	// ends are the ends of the pipes of the command. The parent closes them after the start.
	var ends []*os.File
	defer func() {
		for _, f := range ends {
			_ = f.Close()
		}
	}()
	for _, o := range []struct {
		w   io.Writer
		set *io.Writer
	}{{stdout, &cmd.Stdout}, {stderr, &cmd.Stderr}} {
		switch {
		case o.w == nil:
			continue
		case len(copies) == 1 && sameWriter(o.w, copies[0].w):
			*o.set = ends[0]
			continue
		}
		r, w, err := os.Pipe()
		if err != nil {
			closeOutputs(copies)
			return -1, err
		}
		*o.set = w
		ends = append(ends, w)
		copies = append(copies, &outputCopy{r: r, w: o.w, done: make(chan struct{})})
	}
	// The agent copies the input itself. Go waits for the end of its own copy, and the input of
	// a session can stay open after the end of the command, for example "ssh host ls".
	var in io.WriteCloser
	if stdin != nil {
		var err error
		if in, err = cmd.StdinPipe(); err != nil {
			closeOutputs(copies)
			return -1, err
		}
	}
	if err := cmd.Start(); err != nil {
		closeOutputs(copies)
		return -1, err
	}
	for _, f := range ends {
		_ = f.Close()
	}
	ends = nil
	for _, c := range copies {
		go c.run()
	}
	if in != nil {
		go func() {
			// A read error also closes the input. The end of the context stops the command.
			_, _ = io.Copy(in, stdin)
			_ = in.Close()
			// The command does not read any more. The rest of the input goes, so that the
			// sender of the input does not wait.
			_, _ = io.Copy(io.Discard, stdin)
		}()
	}
	err := cmd.Wait()
	lost := waitOutputs(ctx, copies)
	if ctx.Err() != nil {
		return exitCode(cmd.ProcessState), ctx.Err()
	}
	var ee *exec.ExitError
	if err != nil && !errors.As(err, &ee) {
		return -1, err
	}
	if lost != nil {
		return exitCode(cmd.ProcessState), fmt.Errorf("execx: the output of the command is not complete: %w", lost)
	}
	return exitCode(cmd.ProcessState), nil
}

// outputCopy copies an output of a command from the pipe r to the writer w.
type outputCopy struct {
	r    *os.File
	w    io.Writer
	done chan struct{}
	// err is the first error of a read or of a write. It is set when done closes.
	err error
}

// sameWriter reports whether two writers are the same. A writer of a type that cannot be
// compared is different.
func sameWriter(a, b io.Writer) (same bool) {
	defer func() {
		if recover() != nil {
			same = false
		}
	}()
	return a == b
}

// closeOutputs closes the pipes of the copies.
func closeOutputs(copies []*outputCopy) {
	for _, c := range copies {
		_ = c.r.Close()
	}
}

// run copies the output until its end. After a write error, run continues to read, so that
// the command does not wait for a full pipe.
func (c *outputCopy) run() {
	defer close(c.done)
	buf := make([]byte, 32<<10)
	for {
		n, err := c.r.Read(buf)
		if n > 0 && c.err == nil {
			if _, werr := c.w.Write(buf[:n]); werr != nil {
				c.err = werr
			}
		}
		if err != nil {
			if !errors.Is(err, io.EOF) && c.err == nil {
				c.err = err
			}
			return
		}
	}
}

// waitOutputs waits for the end of each output, and gives the first error of a copy. After
// the end of the context, the programs of the session stop. A program that left the session
// can keep an output open, so waitOutputs then waits 2*stopDelay at most, and closes the pipes.
func waitOutputs(ctx context.Context, copies []*outputCopy) error {
	all := make(chan struct{})
	go func() {
		defer close(all)
		for _, c := range copies {
			<-c.done
		}
	}()
	select {
	case <-all:
	case <-ctx.Done():
		select {
		case <-all:
		case <-time.After(2 * stopDelay):
			// A read then gives an error. A write continues until its writer fails.
			closeOutputs(copies)
			<-all
		}
	}
	closeOutputs(copies)
	for _, c := range copies {
		if c.err != nil {
			return c.err
		}
	}
	return nil
}

// Exec records the command when it starts, and its input when the input ends. When the input
// ends, Exec writes the output of the rule to stdout and the text of its error to stderr, and
// gives the exit code of the rule. When the context ends first, the exit code is 129, as from
// SIGHUP.
func (f *Fake) Exec(ctx context.Context, stdin io.Reader, stdout, stderr io.Writer, name string, args ...string) (int, error) {
	line := strings.TrimSpace(name + " " + strings.Join(args, " "))
	f.mu.Lock()
	f.Calls = append(f.Calls, line)
	f.Inputs = append(f.Inputs, "")
	f.Envs = append(f.Envs, nil)
	call := len(f.Calls) - 1
	f.mu.Unlock()

	read := make(chan string, 1)
	go func() {
		var b strings.Builder
		if stdin != nil {
			_, _ = io.Copy(&b, stdin)
		}
		read <- b.String()
	}()
	var input string
	select {
	case input = <-read:
	case <-ctx.Done():
		return 129, ctx.Err()
	}

	f.mu.Lock()
	f.Inputs[call] = input
	var rule *Rule
	for i := range f.Rules {
		if strings.HasPrefix(line, f.Rules[i].Prefix) && strings.Contains(input, f.Rules[i].Input) {
			rule = &f.Rules[i]
			break
		}
	}
	f.mu.Unlock()
	if rule == nil {
		return 0, nil
	}
	err := rule.Err
	if rule.Do != nil {
		err = rule.Do()
	}
	if rule.Output != "" && stdout != nil {
		if _, werr := io.WriteString(stdout, rule.Output); werr != nil {
			return -1, werr
		}
	}
	if err != nil && stderr != nil {
		if _, werr := io.WriteString(stderr, err.Error()); werr != nil {
			return -1, werr
		}
	}
	switch {
	case rule.Exit != 0:
		return rule.Exit, nil
	case err != nil:
		return 1, nil
	}
	return 0, nil
}
