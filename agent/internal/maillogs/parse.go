// Package maillogs reads the log of the mail server and gives the delivery log.
//
// The mail server (Stalwart 1.1) writes one line for each event on its standard output, and
// the journal of the host keeps the lines (stalwart.Client.Configure). A line has this form:
//
//	2026-11-29T09:59:29Z INFO Message delivered (delivery.delivered) queueId = 343233253429217280, from = "info@acme.example.com", to = "ok@remote.example.net", code = 250, details = "Ok", elapsed = 0ms
//
// Parse reads one line. A Builder reads the lines in the sequence of their times and gives an
// Entry for each step of the delivery of a message. Search reads the journal from the newest
// line to the oldest line and gives the entries that agree with a query. A Counter reads the
// lines in the sequence of their times and counts the mail of each signed-in sender in each
// UTC hour, for the sending limits.
//
// The format of the lines is the text format of the tracer of Stalwart
// (crates/trc/src/serializers/text.rs). A new release of Stalwart can change the names of the
// events: the tests use lines of Stalwart 1.1.1, the release of images/mail.
package maillogs

import (
	"strconv"
	"strings"
	"time"
)

// Event is one line of the log of the mail server.
type Event struct {
	// At is the time that the mail server wrote, to the second.
	At time.Time
	// Level is "ERROR", "WARN", "INFO", "DEBUG" or "TRACE". A nested event has no level.
	Level string
	// Text is the description of the event, for example "Message delivered".
	Text string
	// Name is the name of the event, for example "delivery.delivered".
	Name string
	// Keys are the values of the event. A value is a string, an int64, a float64, a bool, nil
	// for "(null)", a []any or an *Event (a nested event).
	Keys map[string]any
}

var levels = map[string]bool{"ERROR": true, "WARN": true, "INFO": true, "DEBUG": true, "TRACE": true}

// Parse reads one line of the log. It reports false for a line that does not have the format
// of the mail server, for example a line of Podman.
func Parse(line string) (Event, bool) {
	stamp, rest, ok := strings.Cut(line, " ")
	if !ok {
		return Event{}, false
	}
	at, err := time.Parse(time.RFC3339, stamp)
	if err != nil {
		return Event{}, false
	}
	level, rest, ok := strings.Cut(rest, " ")
	if !ok || !levels[level] {
		return Event{}, false
	}
	text, name, rest, ok := header(rest)
	if !ok {
		return Event{}, false
	}
	p := &parser{s: rest}
	keys, ok := p.keys(0)
	if !ok {
		return Event{}, false
	}
	return Event{At: at, Level: level, Text: text, Name: name, Keys: keys}, true
}

// header reads "Description (name)" at the start of s, and gives the rest after it.
func header(s string) (text, name, rest string, ok bool) {
	for from := 0; ; {
		i := strings.Index(s[from:], " (")
		if i < 0 {
			return "", "", "", false
		}
		i += from
		j := strings.IndexByte(s[i+2:], ')')
		if j < 0 {
			return "", "", "", false
		}
		j += i + 2
		if eventName(s[i+2:j]) && (j+1 == len(s) || s[j+1] == ' ') {
			return s[:i], s[i+2 : j], s[min(j+1, len(s)):], true
		}
		from = i + 2
	}
}

// eventName reports whether s is the name of an event: two words with lower-case letters,
// digits and "-", with a "." between them, for example "delivery.dsn-perm-fail".
func eventName(s string) bool {
	group, word, ok := strings.Cut(s, ".")
	return ok && nameWord(group) && nameWord(word)
}

func nameWord(s string) bool {
	if s == "" || s[0] == '-' || s[len(s)-1] == '-' {
		return false
	}
	for i := 0; i < len(s); i++ {
		c := s[i]
		if !(c >= 'a' && c <= 'z' || c >= '0' && c <= '9' || c == '-') {
			return false
		}
	}
	return true
}

type parser struct {
	s string
	i int
}

func (p *parser) eof() bool { return p.i >= len(p.s) }

func (p *parser) at(prefix string) bool { return strings.HasPrefix(p.s[p.i:], prefix) }

func (p *parser) spaces() {
	for !p.eof() && p.s[p.i] == ' ' {
		p.i++
	}
}

// keys reads "key = value, key = value" to the end of the text, or to close: '}' in a nested
// event.
func (p *parser) keys(close byte) (map[string]any, bool) {
	out := map[string]any{}
	for {
		p.spaces()
		if p.eof() {
			return out, close == 0
		}
		if close != 0 && p.s[p.i] == close {
			p.i++
			return out, true
		}
		key := p.ident()
		if key == "" || !p.at(" = ") {
			return nil, false
		}
		p.i += len(" = ")
		v, ok := p.value(close, false)
		if !ok {
			return nil, false
		}
		out[key] = v
		if p.at(", ") {
			p.i += 2
		}
	}
}

// ident reads a name of a key, for example "queueId".
func (p *parser) ident() string {
	start := p.i
	for !p.eof() {
		c := p.s[p.i]
		if c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z' || p.i > start && c >= '0' && c <= '9' {
			p.i++
			continue
		}
		break
	}
	return p.s[start:p.i]
}

// value reads one value. close ends the keys of a nested event, and inList is true in a list.
func (p *parser) value(close byte, inList bool) (any, bool) {
	if p.eof() {
		return nil, false
	}
	switch p.s[p.i] {
	case '"':
		return p.quoted()
	case '[':
		return p.list()
	}
	return p.bare(close, inList)
}

// quoted reads a text in double quotation marks. The mail server escapes '"', '\\', the line
// ends, the tab and the other control characters (\xHH).
func (p *parser) quoted() (any, bool) {
	p.i++
	var b strings.Builder
	for !p.eof() {
		c := p.s[p.i]
		switch c {
		case '"':
			p.i++
			return b.String(), true
		case '\\':
			if p.i+1 >= len(p.s) {
				return nil, false
			}
			p.i++
			switch e := p.s[p.i]; e {
			case 'n':
				b.WriteByte('\n')
			case 'r':
				b.WriteByte('\r')
			case 't':
				b.WriteByte('\t')
			case 'x':
				if p.i+2 >= len(p.s) {
					return nil, false
				}
				n, err := strconv.ParseUint(p.s[p.i+1:p.i+3], 16, 8)
				if err != nil {
					return nil, false
				}
				b.WriteByte(byte(n))
				p.i += 2
			default:
				b.WriteByte(e)
			}
			p.i++
		default:
			b.WriteByte(c)
			p.i++
		}
	}
	return nil, false
}

// list reads "[value, value]".
func (p *parser) list() (any, bool) {
	p.i++
	out := []any{}
	if p.at("]") {
		p.i++
		return out, true
	}
	for {
		v, ok := p.value(0, true)
		if !ok {
			return nil, false
		}
		out = append(out, v)
		switch {
		case p.at(", "):
			p.i += 2
		case p.at("]"):
			p.i++
			return out, true
		default:
			return nil, false
		}
	}
}

// bare reads a value with no quotation marks: a number, an IP address, a time, a duration,
// "(null)", or a nested event such as `No SPF record (spf.none)` with its keys in braces.
func (p *parser) bare(close byte, inList bool) (any, bool) {
	start, depth := p.i, 0
	for !p.eof() {
		c := p.s[p.i]
		if depth == 0 && (inList && (c == ']' || p.at(", ")) || !inList && p.endOfValue(close)) {
			break
		}
		switch c {
		case '"':
			if _, ok := p.quoted(); !ok {
				return nil, false
			}
			continue
		case '[', '{':
			depth++
		case ']', '}':
			depth--
			if depth < 0 {
				return nil, false
			}
		}
		p.i++
	}
	if depth != 0 {
		return nil, false
	}
	return token(strings.TrimSpace(p.s[start:p.i]))
}

// endOfValue reports whether a value ends at the position: at ", key = ", at " }" in a nested
// event, or at the end of the line.
func (p *parser) endOfValue(close byte) bool {
	if close != 0 && (p.at(" "+string(close)) || p.s[p.i] == close) {
		return true
	}
	if !p.at(", ") {
		return false
	}
	q := &parser{s: p.s, i: p.i + 2}
	return q.ident() != "" && q.at(" = ")
}

// token gives the value of a bare text.
func token(s string) (any, bool) {
	switch s {
	case "":
		return nil, false
	case "(null)":
		return nil, true
	case "true":
		return true, true
	case "false":
		return false, true
	}
	if n, err := strconv.ParseInt(s, 10, 64); err == nil {
		return n, true
	}
	if strings.ContainsAny(s, ".eE") && !strings.ContainsAny(s, " :") {
		if f, err := strconv.ParseFloat(s, 64); err == nil {
			return f, true
		}
	}
	if text, name, rest, ok := header(s); ok {
		e := &Event{Text: text, Name: name, Keys: map[string]any{}}
		rest = strings.TrimSpace(rest)
		if rest == "" {
			return e, true
		}
		if !strings.HasPrefix(rest, "{ ") {
			return nil, false
		}
		p := &parser{s: rest[2:]}
		keys, ok := p.keys('}')
		if !ok || !p.eof() {
			return nil, false
		}
		e.Keys = keys
		return e, true
	}
	return s, true
}
