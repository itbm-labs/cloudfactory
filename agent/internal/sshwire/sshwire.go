// Package sshwire is the protocol between the SSH relay /cf-ssh in the SFTP container and the
// agent (docs/security.md#the-ssh-shell). sshd starts the relay for a website user who has the
// SSH shell. The relay connects to the socket of that user, sends the facts of the session in
// one hello, and then relays the bytes of the session. The agent decides what runs, and runs
// it in the container of the website.
//
// Each frame is one type byte, the length of the content as 4 bytes (big-endian), and the
// content. This is the layout of the messages of the gate.
//
// The relay sends Hello first and only once. Then it sends Input, Resize (only with a
// terminal) and InputEnd (only with no terminal, at most once). The agent sends Output,
// ErrOutput (only with no terminal) and, at the end, one Result. Then it closes the
// connection. A different frame, or a frame in a different order, is a protocol error, and
// the receiver closes the connection.
//
// The relay must stay small and static, so this package uses only the standard library.
package sshwire

import (
	"bytes"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math"
	"unicode/utf8"
)

// Version is the version of the protocol in the hello.
const Version = 1

// The paths in the chroot of the shell users in the SFTP container. The relay of the user
// with the UID 20001 connects to /sock/20001/ssh.sock.
const (
	ChrootSocketDir = "/sock"
	SocketName      = "ssh.sock"
)

// The limits of the content of one frame, in bytes.
const (
	// MaxData is the largest frame of the kinds Input, Output and ErrOutput. Write divides
	// larger data into more frames.
	MaxData = 32 << 10
	// MaxHello is the largest hello. The relay refuses a command of more than 32 KiB, and the
	// hello has the command and some small fields.
	MaxHello = 40 << 10
	// MaxMessage is the largest frame of the kinds InputEnd, Resize and Result.
	MaxMessage = 1024
)

// The types of a frame.
const (
	// Hello is the first frame of the relay: JSON HelloMsg.
	Hello = 'Q'
	// Input is the standard input or the keys of the session.
	Input = 'I'
	// InputEnd is the end of the standard input of a session with no terminal. It has no
	// content.
	InputEnd = 'E'
	// Resize is a new size of the terminal: JSON SizeMsg.
	Resize = 'Z'
	// Output is the standard output of the session, or what the terminal shows.
	Output = 'O'
	// ErrOutput is the standard error of a session with no terminal.
	ErrOutput = 'S'
	// Result is the last frame of the agent: JSON ResultMsg.
	Result = 'R'
)

// HelloMsg has the facts that the relay collects. The agent checks each fact, because the
// relay runs in the SFTP container, which is not trusted.
type HelloMsg struct {
	V int `json:"v"`
	// Command is SSH_ORIGINAL_COMMAND. It is nil when the client did not send a command.
	Command *string `json:"command,omitempty"`
	// TTY is true when sshd gave the session a terminal.
	TTY bool `json:"tty"`
	// Term is TERM of a session with a terminal.
	Term string `json:"term,omitempty"`
	// Cols and Rows are the first size of the terminal.
	Cols int `json:"cols,omitempty"`
	Rows int `json:"rows,omitempty"`
	// Client is the address of the client: the first field of SSH_CONNECTION.
	Client string `json:"client,omitempty"`
}

// SizeMsg is the content of a Resize frame. It has the JSON form of execx.TerminalSize, which
// is the form of the gate.
type SizeMsg struct {
	Cols uint16 `json:"cols"`
	Rows uint16 `json:"rows"`
}

// ResultMsg is the end of a session. Exit is the exit code of the command. When Exit is nil,
// the agent ended the session or did not start it, and Reason tells the user why.
type ResultMsg struct {
	Exit   *int   `json:"exit,omitempty"`
	Reason string `json:"reason,omitempty"`
}

// ErrFrame is the error of a frame that is not valid.
var ErrFrame = errors.New("sshwire: the frame is not valid")

// limit gives the largest content of a frame of the kind, or -1 for an unknown kind.
func limit(kind byte) int {
	switch kind {
	case Hello:
		return MaxHello
	case Input, Output, ErrOutput:
		return MaxData
	case InputEnd, Resize, Result:
		return MaxMessage
	}
	return -1
}

// Write writes one frame. It divides the content of an Input, Output or ErrOutput frame into
// frames of MaxData bytes at most, and writes no frame for empty data. Each frame is one
// write, so a lock around Write keeps the frames of two goroutines apart.
func Write(w io.Writer, kind byte, p []byte) error {
	n := limit(kind)
	if n < 0 {
		return fmt.Errorf("%w: the type %q is not known", ErrFrame, kind)
	}
	if n == MaxData {
		for len(p) > 0 {
			part := p[:min(len(p), MaxData)]
			if err := writeFrame(w, kind, part); err != nil {
				return err
			}
			p = p[len(part):]
		}
		return nil
	}
	if len(p) > n {
		return fmt.Errorf("%w: a frame %q of %d bytes is too large", ErrFrame, kind, len(p))
	}
	return writeFrame(w, kind, p)
}

func writeFrame(w io.Writer, kind byte, p []byte) error {
	frame := make([]byte, 5, 5+len(p))
	frame[0] = kind
	binary.BigEndian.PutUint32(frame[1:], uint32(len(p)))
	_, err := w.Write(append(frame, p...))
	return err
}

// Read reads one frame. It refuses a frame of an unknown type, and a frame that is larger than
// max or than the limit of its type. The error is io.EOF only when the connection ended
// before the first byte of the frame.
func Read(r io.Reader, max int) (byte, []byte, error) {
	var head [5]byte
	if _, err := io.ReadFull(r, head[:]); err != nil {
		return 0, nil, err
	}
	kind := head[0]
	n := limit(kind)
	if n < 0 {
		return 0, nil, fmt.Errorf("%w: the type %q is not known", ErrFrame, kind)
	}
	size := binary.BigEndian.Uint32(head[1:])
	if int64(size) > int64(n) || int64(size) > int64(max) {
		return 0, nil, fmt.Errorf("%w: a frame %q of %d bytes is too large", ErrFrame, kind, size)
	}
	p := make([]byte, size)
	if _, err := io.ReadFull(r, p); err != nil {
		if err == io.EOF {
			err = io.ErrUnexpectedEOF
		}
		return 0, nil, err
	}
	return kind, p, nil
}

// decodeJSON decodes exactly one JSON object with no unknown fields.
func decodeJSON(p []byte, v any) error {
	dec := json.NewDecoder(bytes.NewReader(p))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return fmt.Errorf("%w: %w", ErrFrame, err)
	}
	if _, err := dec.Token(); err != io.EOF {
		return fmt.Errorf("%w: more data after the JSON value", ErrFrame)
	}
	return nil
}

// DecodeHello decodes the content of a Hello frame. It refuses an unknown field and a
// different version. It does not check the facts: the agent does that.
func DecodeHello(p []byte) (HelloMsg, error) {
	var h HelloMsg
	if err := decodeJSON(p, &h); err != nil {
		return HelloMsg{}, err
	}
	if h.V != Version {
		return HelloMsg{}, fmt.Errorf("%w: the version %d is not %d", ErrFrame, h.V, Version)
	}
	return h, nil
}

// DecodeSize decodes the content of a Resize frame. It does not check the limits of the size.
func DecodeSize(p []byte) (SizeMsg, error) {
	var s SizeMsg
	err := decodeJSON(p, &s)
	return s, err
}

// DecodeResult decodes the content of a Result frame.
func DecodeResult(p []byte) (ResultMsg, error) {
	var m ResultMsg
	err := decodeJSON(p, &m)
	return m, err
}

// WriteResult writes the Result frame of m. A reason that does not fit in MaxMessage is cut
// at the end of a character, and ends with "…".
func WriteResult(w io.Writer, m ResultMsg) error {
	b, err := json.Marshal(m)
	if err != nil {
		return err
	}
	if len(b) > MaxMessage {
		// Find the longest start of the reason that fits. Each byte of the reason is at least
		// one byte of JSON, so the start has MaxMessage bytes at most.
		reason := m.Reason
		lo, hi := 0, min(len(reason), MaxMessage)
		for lo < hi {
			mid := (lo + hi + 1) / 2
			if m.Reason = cutText(reason, mid); jsonSize(m) <= MaxMessage {
				lo = mid
			} else {
				hi = mid - 1
			}
		}
		m.Reason = cutText(reason, lo)
		if b, err = json.Marshal(m); err != nil {
			return err
		}
	}
	return Write(w, Result, b)
}

// cutText gives the first n bytes of s, to the start of a character, and "…". It gives ""
// when no character fits.
func cutText(s string, n int) string {
	for n > 0 && n < len(s) && !utf8.RuneStart(s[n]) {
		n--
	}
	if n <= 0 {
		return ""
	}
	return s[:n] + "…"
}

func jsonSize(v any) int {
	b, err := json.Marshal(v)
	if err != nil {
		return math.MaxInt
	}
	return len(b)
}
