package maillogs

import (
	"context"
	"errors"
	"slices"
	"strconv"
	"strings"
	"time"
)

// Line is one line of the journal of the mail server.
type Line struct {
	// At is the time of the journal, in microseconds since 1970.
	At   int64  `json:"t"`
	Text string `json:"m"`
}

// Batch is the answer of a Reader.
type Batch struct {
	// Lines are the oldest line first.
	Lines []Line `json:"lines,omitempty"`
	// Start is true when the journal has no older lines in the range.
	Start bool `json:"start,omitempty"`
}

// Reader reads the newest n lines of the journal from the time since to the time until, the
// two included, in microseconds since 1970. since 0 is the start of the journal, and until 0
// is its end.
type Reader func(ctx context.Context, since, until int64, n int) (Batch, error)

// The size of a read of the journal. Search reads ChunkLines lines and, before them,
// contextLines lines that only give the state of the SMTP connections. A search reads at most
// maxChunks chunks.
const (
	ChunkLines   = 2000
	contextLines = 500
	maxChunks    = 20
	// MaxSame is the largest number of lines with the same time that a cursor skips.
	MaxSame = 2000
	// MaxLines is the largest number of lines of one read.
	MaxLines = ChunkLines + contextLines + MaxSame
)

// Query is a search of the delivery log that the agent checked.
type Query struct {
	// Domains are the mail domains in lower case. An entry is visible only when its sender,
	// its mailbox or a recipient is in one of these domains. All is true for all entries.
	Domains []string
	All     bool
	// Address is a mail address in lower case, or "".
	Address  string
	Statuses []string
	// Include and Exclude are the words of the text, in lower case.
	Include, Exclude []string
	// From and To are the range of the times. A zero time has no limit.
	From, To time.Time
	Limit    int
	// Forwarded are the destinations of the aliases, the forwarders and the catch-all addresses
	// of the domains that are not in Domains (Entry.sent).
	Forwarded map[string]bool
	// CatchAll are the catch-all addresses of the domains that are not in Domains. At RCPT TO,
	// the mail server changes an address that does not exist to the catch-all address, and
	// the log has only the catch-all address. The sender sees "@" and the domain in its place.
	CatchAll map[string]bool
	// Throttle gives the description of an inbound throttle from its ID (Builder.Throttle).
	Throttle func(id string) string
}

// Cursor is a place in the journal: the next search gives the lines before it.
type Cursor struct {
	// At is the time of a line, in microseconds since 1970.
	At int64 `json:"t"`
	// Same is the number of lines with the time At that the search gave. The next search
	// skips them.
	Same int `json:"n,omitempty"`
}

// Encode gives the cursor as a text for the panel: "At" or "At-Same". The panel puts the
// cursors of all members of a mail cluster in one cursor, so the text is short.
func (c Cursor) Encode() string {
	if c.Same == 0 {
		return strconv.FormatInt(c.At, 10)
	}
	return strconv.FormatInt(c.At, 10) + "-" + strconv.Itoa(c.Same)
}

// DecodeCursor reads a cursor of Encode.
func DecodeCursor(s string) (Cursor, error) {
	at, same, _ := strings.Cut(s, "-")
	var c Cursor
	var err error
	if c.At, err = strconv.ParseInt(at, 10, 64); err == nil && same != "" {
		c.Same, err = strconv.Atoi(same)
	}
	if err != nil || c.At <= 0 || c.Same < 0 || c.Same > MaxSame || c.Encode() != s {
		return Cursor{}, errors.New("the cursor is not a cursor of the delivery log")
	}
	return c, nil
}

// Found is an entry of a search with its cursor.
type Found struct {
	Entry
	// Cursor gives the entries that are older than this entry.
	Cursor string
}

// Result is the answer of a search.
type Result struct {
	// Entries are the newest entry first.
	Entries []Found
	// Next is the cursor for the older entries, or "" when there are no more.
	Next string
	// ReadBackTo is the time of Next. It is zero when there are no more entries.
	ReadBackTo time.Time
}

// Search reads the journal from the newest line to the oldest line, and gives the entries
// that agree with the query. One line can give two entries (Builder.Add). They have the same
// cursor, and the next page does not have that line. A page thus has both entries or neither:
// when the limit is between them, the page has one entry more than the limit.
func Search(ctx context.Context, read Reader, q *Query, c Cursor) (Result, error) {
	limit := q.Limit
	if limit <= 0 {
		limit = 100
	}
	var since int64
	if !q.From.IsZero() {
		since = max(q.From.UnixMicro(), 1)
	}
	pos := c
	if !q.To.IsZero() {
		// To is not in the range.
		end := q.To.UnixMicro() - 1
		if pos.At == 0 || end < pos.At {
			pos = Cursor{At: max(end, 1)}
		}
	}
	var out Result
	for range maxChunks {
		if since != 0 && pos.At != 0 && pos.At < since {
			return out, nil
		}
		// The read does not stop at the time "from": the lines before it give the state of
		// the SMTP connections.
		batch, err := read(ctx, 0, pos.At, ChunkLines+contextLines+pos.Same)
		if err != nil {
			return Result{}, err
		}
		lines := skip(batch.Lines, pos)
		first := 0
		if !batch.Start {
			first = max(len(lines)-ChunkLines, 0)
		}
		found, next := chunk(lines, first, pos, q)
		for i := len(found) - 1; i >= 0; i-- {
			if n := len(out.Entries); n >= limit && found[i].Cursor != out.Entries[n-1].Cursor {
				last, _ := DecodeCursor(out.Entries[n-1].Cursor)
				out.Next = out.Entries[n-1].Cursor
				out.ReadBackTo = time.UnixMicro(last.At).UTC()
				return out, nil
			}
			out.Entries = append(out.Entries, found[i])
		}
		if batch.Start || len(lines) == 0 {
			return out, nil
		}
		pos = next
		if len(out.Entries) >= limit {
			break
		}
	}
	if since != 0 && pos.At < since {
		return out, nil
	}
	out.Next = pos.Encode()
	out.ReadBackTo = time.UnixMicro(pos.At).UTC()
	return out, nil
}

// skip removes the newest lines with the time of the cursor that an earlier search gave.
func skip(lines []Line, pos Cursor) []Line {
	n := pos.Same
	for n > 0 && len(lines) > 0 && lines[len(lines)-1].At == pos.At {
		lines = lines[:len(lines)-1]
		n--
	}
	// A line after the cursor is not in the range: the journal can give it at its start.
	for len(lines) > 0 && pos.At != 0 && lines[len(lines)-1].At > pos.At {
		lines = lines[:len(lines)-1]
	}
	return lines
}

// chunk gives the entries of lines[first:] that agree with the query, the oldest first, and
// the cursor of lines[first]. The lines before first only give the state of the SMTP
// connections.
func chunk(lines []Line, first int, pos Cursor, q *Query) ([]Found, Cursor) {
	b := Builder{Throttle: q.Throttle}
	var found []Found
	for i, l := range lines {
		e, ok := Parse(l.Text)
		if !ok {
			continue
		}
		entries := b.Add(time.UnixMicro(l.At), e)
		if i < first {
			continue
		}
		for _, entry := range entries {
			if entry, ok = q.match(entry); ok {
				found = append(found, Found{Entry: entry, Cursor: cursorAt(lines, i, pos).Encode()})
			}
		}
	}
	if first >= len(lines) {
		return found, pos
	}
	return found, cursorAt(lines, first, pos)
}

// cursorAt gives the cursor for the lines before lines[i].
func cursorAt(lines []Line, i int, pos Cursor) Cursor {
	at := lines[i].At
	same := 0
	for j := i; j < len(lines); j++ {
		if lines[j].At == at {
			same++
		}
	}
	if at == pos.At {
		same += pos.Same
	}
	if same > MaxSame {
		// Too many lines have the same time: the next search starts before that time.
		return Cursor{At: max(at-1, 1)}
	}
	return Cursor{At: at, Same: same}
}

// match gives the visible part of an entry, and reports whether it agrees with the query.
func (q *Query) match(e Entry) (Entry, bool) {
	e, ok := q.Visible(e)
	if !ok {
		return Entry{}, false
	}
	if !q.From.IsZero() && e.At.Before(q.From) || !q.To.IsZero() && !e.At.Before(q.To) {
		return Entry{}, false
	}
	if q.Address != "" && e.Sender != q.Address && e.Account != q.Address && !slices.Contains(e.Recipients, q.Address) {
		return Entry{}, false
	}
	if len(q.Statuses) > 0 && !slices.Contains(q.Statuses, e.Status) {
		return Entry{}, false
	}
	if len(q.Include) == 0 && len(q.Exclude) == 0 {
		return e, true
	}
	text := e.haystack()
	for _, w := range q.Include {
		if !strings.Contains(text, w) {
			return Entry{}, false
		}
	}
	for _, w := range q.Exclude {
		if strings.Contains(text, w) {
			return Entry{}, false
		}
	}
	return e, true
}

// Visible gives the part of an entry that the owner of the domains of the query can see. One
// mail server has the mail of many customers:
//
//   - When the sender or the mailbox is in the domains, the entry has the recipients in the
//     domains and the recipients that the client sent in RCPT TO. The destinations of an alias
//     or a forwarder of a different customer are of that customer, so the entry does not have
//     them. The catch-all address of a different customer is also of that customer, so the
//     entry has "@" and the domain of that address in its place.
//   - Else the entry has only the recipients in the domains. The mailbox and the address of
//     its client are of a different customer, so the entry does not have them.
//   - With no recipient left, the entry is not visible.
func (q *Query) Visible(e Entry) (Entry, bool) {
	if q.All {
		return e, true
	}
	own := q.has(e.Sender) || q.has(e.Account)
	var rcpts []string
	for _, r := range e.Recipients {
		switch {
		case q.has(r):
			rcpts = append(rcpts, r)
		case own && q.CatchAll[r]:
			if domain := "@" + r[strings.LastIndexByte(r, '@')+1:]; !slices.Contains(rcpts, domain) {
				rcpts = append(rcpts, domain)
			}
		case own && e.sent(r, q.Forwarded):
			rcpts = append(rcpts, r)
		}
	}
	if len(rcpts) == 0 && (!own || len(e.Recipients) > 0) {
		return Entry{}, false
	}
	e.Recipients = rcpts
	if e.Account != "" && !q.has(e.Account) || !own && e.client {
		e.Account, e.Remote = "", ""
	}
	return e, true
}

// has reports whether the domain of an address is in the domains of the query.
func (q *Query) has(address string) bool {
	at := strings.LastIndexByte(address, '@')
	return at >= 0 && slices.Contains(q.Domains, address[at+1:])
}

// haystack gives the text of an entry for the words of a search, in lower case.
func (e *Entry) haystack() string {
	parts := []string{e.Status, e.Event, e.QueueID, e.Sender, strings.Join(e.Recipients, " "), e.Account, e.Remote, e.Detail}
	if e.Code != 0 {
		parts = append(parts, strconv.Itoa(e.Code))
	}
	return strings.ToLower(strings.Join(parts, "\n"))
}
