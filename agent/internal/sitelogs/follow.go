package sitelogs

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"io/fs"
	"os"
	"syscall"
	"time"
)

// FollowCommand is the command "cf-agent log-follow <file>". The worker of the agent starts it
// as the Unix user of a website for the log forwarding (logship), because only that user can
// read the log file of the containers of the website.
const FollowCommand = "log-follow"

// Followed is a new line of the log of the containers. Follow writes each one as a line of JSON.
type Followed struct {
	At     time.Time `json:"at"`
	Source string    `json:"source"`
	Text   string    `json:"text"`
}

// The limits of Follow.
const (
	// followPoll is the time between two reads of the file.
	followPoll = 500 * time.Millisecond
	// followRead is the largest part of the file that Follow reads at one time.
	followRead = 1 << 20
	// followLine is the largest line of the file that Follow reads. It drops a longer line.
	// Podman cuts a long line of a container into parts ("P") of 16 KiB.
	followLine = 64 << 10
)

// follower follows one log file. Podman starts a new file when the file gets to its size
// limit. Thus follower keeps the inode and the offset of its file, and opens the file again
// when the inode changes or when the file is shorter than the offset.
type follower struct {
	path    string
	out     *json.Encoder
	f       *os.File
	inode   uint64
	offset  int64
	pending []byte
	// skip is true while follower drops a line that is longer than followLine.
	skip bool
	// parts has the parts ("P") of a long line of a container for each source, up to
	// MaxLineBytes. The lines of the output and of the errors can come between each other.
	parts map[string][]byte
	buf   []byte
}

func inodeOf(fi fs.FileInfo) uint64 {
	if st, ok := fi.Sys().(*syscall.Stat_t); ok {
		return st.Ino
	}
	return 0
}

// Follow writes each new line of the log file of the containers of a website to out, as a line
// of JSON (Followed), until ctx ends. It starts at the end of the file: the lines that were in
// the file before the start are not new. A file that comes after the start, for example after
// Podman starts a new file, is new from its first line. poll 0 means 500 ms.
func Follow(ctx context.Context, path string, poll time.Duration, out io.Writer) error {
	if poll <= 0 {
		poll = followPoll
	}
	enc := json.NewEncoder(out)
	enc.SetEscapeHTML(false)
	fl := &follower{path: path, out: enc, buf: make([]byte, 64<<10), parts: map[string][]byte{}}
	defer fl.close()
	if err := fl.open(true); err != nil {
		return err
	}
	t := time.NewTicker(poll)
	defer t.Stop()
	for {
		if err := fl.step(); err != nil {
			return err
		}
		select {
		case <-ctx.Done():
			return nil
		case <-t.C:
		}
	}
}

// open opens the file. atEnd starts at the end of the file. A file that is not there yet is
// not an error: the website did not start yet.
func (fl *follower) open(atEnd bool) error {
	f, err := os.Open(fl.path)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	fi, err := f.Stat()
	if err != nil {
		f.Close()
		return err
	}
	if !fi.Mode().IsRegular() {
		f.Close()
		return errors.New("the log file is not a regular file")
	}
	fl.f, fl.inode, fl.offset = f, inodeOf(fi), 0
	fl.pending, fl.skip, fl.parts = fl.pending[:0], false, map[string][]byte{}
	if atEnd {
		fl.offset = fi.Size()
	}
	return nil
}

func (fl *follower) close() {
	if fl.f != nil {
		fl.f.Close()
		fl.f = nil
	}
}

// step reads the new lines of the file, and follows a new file at the same path.
func (fl *follower) step() error {
	if fl.f == nil {
		return fl.open(false)
	}
	fi, err := fl.f.Stat()
	if err != nil {
		return err
	}
	if fi.Size() < fl.offset {
		// Podman truncated the file: the new lines start at its start.
		fl.offset, fl.pending, fl.skip, fl.parts = 0, fl.pending[:0], false, map[string][]byte{}
	}
	eof, err := fl.read()
	if err != nil {
		return err
	}
	// Only switch to a rotated file once the old file has been drained to EOF.
	if !eof {
		return nil
	}
	// A new file at the path: read the end of the old file (done above), then follow the new one.
	if pfi, err := os.Stat(fl.path); err == nil && inodeOf(pfi) != fl.inode {
		fl.close()
		return fl.open(false)
	} else if errors.Is(err, fs.ErrNotExist) {
		fl.close()
	}
	return nil
}

// read reads up to followRead bytes after the offset, and reports whether EOF was reached.
func (fl *follower) read() (bool, error) {
	for total := 0; total < followRead; {
		n, err := fl.f.ReadAt(fl.buf, fl.offset)
		if n > 0 {
			fl.offset += int64(n)
			total += n
			if werr := fl.lines(fl.buf[:n]); werr != nil {
				return false, werr
			}
		}
		if errors.Is(err, io.EOF) || n == 0 {
			return true, nil
		}
		if err != nil {
			return false, err
		}
	}
	return false, nil
}

// lines gives each complete line of b, with the incomplete line of the last read.
func (fl *follower) lines(b []byte) error {
	for len(b) > 0 {
		i := bytes.IndexByte(b, '\n')
		if i < 0 {
			if !fl.skip {
				fl.pending = append(fl.pending, b...)
				if len(fl.pending) > followLine {
					fl.pending, fl.skip = fl.pending[:0], true
				}
			}
			return nil
		}
		line := b[:i]
		b = b[i+1:]
		if fl.skip {
			fl.skip = false
			continue
		}
		if len(fl.pending) > 0 {
			line = append(fl.pending, line...)
			fl.pending = fl.pending[:0]
		}
		if len(line) > followLine {
			continue
		}
		if err := fl.emit(line); err != nil {
			return err
		}
	}
	return nil
}

// emit writes one line of the file as JSON. A part ("P") of a long line waits for the last
// part ("F").
func (fl *follower) emit(raw []byte) error {
	at, source, text, ok := containerLine(raw)
	if !ok {
		return nil
	}
	part := fl.parts[source]
	if fields := bytes.SplitN(raw, []byte(" "), 4); len(fields) >= 3 && string(fields[2]) == "P" {
		part = append(part, text...)
		if len(part) < MaxLineBytes {
			fl.parts[source] = part
			return nil
		}
		text = part
	} else if len(part) > 0 {
		text = append(part, text...)
	}
	fl.parts[source] = part[:0]
	return fl.out.Encode(Followed{At: at, Source: source, Text: cut(Clean(string(text)), MaxLineBytes)})
}
