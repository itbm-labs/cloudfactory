package actions

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"slices"
	"strconv"
	"strings"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/maillogs"
	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The delivery log of the mail server (SearchMailLogs). The mail server writes its log to its
// standard output, and the journal of the host keeps the lines. The worker of the agent cannot
// read the journal: it asks the root helper for the lines of the mail server
// (opMailJournal), and it makes the entries itself.

const opMailJournal = "mail.journal"

const (
	// mailLogTimeout is the longest time of one search of the delivery log.
	mailLogTimeout = 30 * time.Second
	// mailLogLineBytes is the largest line of the mail server that the helper gives. journald
	// cuts a line at 48 KiB (LineMax=).
	mailLogLineBytes = 64 << 10
	// mailJournalBytes is the largest size of the lines of one read of the journal. With more,
	// the helper removes the oldest lines.
	mailJournalBytes = 16 << 20
	// mailJournalRecord is the largest record of journalctl that the helper reads. A text with
	// control characters is a list of numbers, up to 4 bytes for each byte of the line.
	mailJournalRecord = 4*mailLogLineBytes + 4096
	// maxMicros is the time 9999-12-31T23:59:59Z in microseconds.
	maxMicros = 253402300799 * 1_000_000
)

// mailJournalIn is one read of the journal (maillogs.Reader).
type mailJournalIn struct {
	Since int64 `json:"since,omitempty"`
	Until int64 `json:"until,omitempty"`
	Lines int   `json:"lines"`
}

// mailLogRootOps are the operations of the root helper for the delivery log (RootOps).
func (d *Deps) mailLogRootOps() map[string]gate.Handler {
	return map[string]gate.Handler{
		opMailJournal: gate.Op(func(ctx context.Context, in mailJournalIn) (maillogs.Batch, error) {
			return d.mailJournal(ctx, in)
		}),
	}
}

// SearchMailLogs searches the delivery log of the mail server of this server.
func (d *Deps) SearchMailLogs(ctx context.Context, req *agentv1.SearchMailLogsRequest) (*agentv1.MailLogSearchResult, error) {
	q, cursor, err := mailLogQuery(req)
	if err != nil {
		return nil, &InvalidError{err}
	}
	ctx, cancel := context.WithTimeout(ctx, mailLogTimeout)
	defer cancel()
	info, err := d.mailInfo(ctx)
	if err != nil {
		return nil, err
	}
	if info.Hostname == "" {
		return nil, ErrNoMail
	}
	client := d.mailClientFor(info.Password)
	if !q.All {
		destinations, err := client.Destinations(ctx)
		if err != nil {
			return nil, fmt.Errorf("the agent cannot read the aliases and forwarders of the mail server: %w", err)
		}
		q.Forwarded = mailForwarded(destinations, q.Domains)
		q.CatchAll = mailCatchAll(destinations, q.Domains)
	}
	// The detail of a refusal of a throttle tells which sending limit refused (mailcounts.go).
	q.Throttle = d.obs.mail.throttles.lookup(ctx, client)
	read := func(ctx context.Context, since, until int64, n int) (maillogs.Batch, error) {
		return d.mailJournal(ctx, mailJournalIn{Since: since, Until: until, Lines: n})
	}
	res, err := maillogs.Search(ctx, read, &q, cursor)
	if err != nil {
		return nil, fmt.Errorf("the agent cannot read the log of the mail server: %w", err)
	}
	out := &agentv1.MailLogSearchResult{Next: res.Next}
	if !res.ReadBackTo.IsZero() {
		out.ReadBackTo = res.ReadBackTo.Format(mailLogTime)
	}
	for _, f := range res.Entries {
		out.Entries = append(out.Entries, &agentv1.MailLogEntry{
			At: f.At.Format(mailLogTime), Status: f.Status, Event: f.Event, QueueId: f.QueueID,
			Sender: f.Sender, Recipients: f.Recipients, Account: f.Account, Remote: f.Remote,
			Code: int32(f.Code), Detail: f.Detail, Size: f.Size, Cursor: f.Cursor,
		})
	}
	return out, nil
}

// mailForwarded gives the destinations of the aliases, the forwarders and the catch-all
// addresses of the domains that are not in domains (maillogs.Query.Forwarded).
func mailForwarded(destinations map[string][]string, domains []string) map[string]bool {
	out := map[string]bool{}
	for address, list := range destinations {
		if at := strings.LastIndexByte(address, '@'); at >= 0 && slices.Contains(domains, address[at+1:]) {
			continue
		}
		for _, d := range list {
			out[d] = true
		}
	}
	return out
}

// mailCatchAll gives the catch-all addresses of the domains that are not in domains
// (maillogs.Query.CatchAll). The catch-all address of a domain is the destination of "@" and
// the domain.
func mailCatchAll(destinations map[string][]string, domains []string) map[string]bool {
	out := map[string]bool{}
	for address, list := range destinations {
		if domain, ok := strings.CutPrefix(address, "@"); !ok || slices.Contains(domains, domain) {
			continue
		}
		for _, d := range list {
			out[d] = true
		}
	}
	return out
}

// mailLogTime is the format of the times of the delivery log: RFC 3339 with microseconds.
const mailLogTime = "2006-01-02T15:04:05.000000Z07:00"

// mailLogQuery checks a search of the delivery log.
func mailLogQuery(req *agentv1.SearchMailLogsRequest) (maillogs.Query, maillogs.Cursor, error) {
	q := maillogs.Query{All: req.GetAllDomains(), Limit: int(req.GetLimit())}
	var errs []error
	switch domains := req.GetDomains(); {
	case q.All && len(domains) > 0:
		errs = append(errs, errors.New("a search of the delivery log has the mail domains or all domains, not the two"))
	case !q.All && len(domains) == 0:
		errs = append(errs, errors.New("a search of the delivery log needs the mail domains"))
	case len(domains) > validate.MaxMailLogDomains:
		errs = append(errs, fmt.Errorf("a search of the delivery log has at most %d mail domains", validate.MaxMailLogDomains))
	default:
		for _, domain := range domains {
			if err := validate.Domain(domain); err != nil {
				errs = append(errs, err)
			} else if !slices.Contains(q.Domains, domain) {
				q.Domains = append(q.Domains, domain)
			}
		}
	}
	if a := req.GetAddress(); a != "" {
		errs = append(errs, validate.MailAddress(a))
		q.Address = a
	}
	if len(req.GetStatuses()) > len(maillogs.Statuses) {
		errs = append(errs, fmt.Errorf("a search of the delivery log has at most %d states", len(maillogs.Statuses)))
	} else {
		for _, s := range req.GetStatuses() {
			if err := validate.MailLogStatus(s); err != nil {
				errs = append(errs, err)
			} else if !slices.Contains(q.Statuses, s) {
				q.Statuses = append(q.Statuses, s)
			}
		}
	}
	if text := req.GetText(); text != "" {
		if err := validate.LogSearch(text); err != nil {
			errs = append(errs, err)
		} else {
			q.Include, q.Exclude = sitelogs.ParseTerms(text)
		}
	}
	var err error
	if q.From, err = mailLogTimeOf(req.GetFrom()); err != nil {
		errs = append(errs, fmt.Errorf("from: %w", err))
	}
	if q.To, err = mailLogTimeOf(req.GetTo()); err != nil {
		errs = append(errs, fmt.Errorf("to: %w", err))
	}
	if !q.From.IsZero() && !q.To.IsZero() && !q.To.After(q.From) {
		errs = append(errs, errors.New("the time to must be after the time from"))
	}
	if q.Limit < 0 || q.Limit > validate.MaxLogEntries {
		errs = append(errs, fmt.Errorf("the limit must be from 1 to %d", validate.MaxLogEntries))
	}
	if q.Limit == 0 {
		q.Limit = sitelogs.DefaultLimit
	}
	var c maillogs.Cursor
	if s := req.GetCursor(); s != "" {
		if err := validate.LogCursor(s); err != nil {
			errs = append(errs, err)
		} else if c, err = maillogs.DecodeCursor(s); err != nil {
			errs = append(errs, err)
		}
	}
	return q, c, errors.Join(errs...)
}

// mailLogTimeOf reads a time of a search. The journal keeps times from 1970 to 9999.
func mailLogTimeOf(s string) (time.Time, error) {
	if s == "" {
		return time.Time{}, nil
	}
	t, err := time.Parse(time.RFC3339Nano, s)
	if err != nil || t.Year() < 1970 || t.Year() > 9999 {
		return time.Time{}, fmt.Errorf("%q is not a time in RFC 3339", s)
	}
	return t.UTC(), nil
}

// mailJournal reads the lines of the mail server from the journal as root. The matches select
// the lines of the mail container: the user of the mail server, and its unit in the user
// manager of that user. The mail server can write any text to these lines, but it cannot
// write lines with a different user or unit.
func (d *Deps) mailJournal(ctx context.Context, in mailJournalIn) (maillogs.Batch, error) {
	if d.Gate != nil {
		var out maillogs.Batch
		err := d.Gate.Call(ctx, opMailJournal, in, &out)
		return out, err
	}
	if in.Lines < 1 || in.Lines > maillogs.MaxLines || in.Since < 0 || in.Until < 0 || in.Since > maxMicros || in.Until > maxMicros || in.Until != 0 && in.Since > in.Until {
		return maillogs.Batch{}, errors.New("the read of the journal is not valid")
	}
	uid, err := d.Host.LookupUID(host.MailUser)
	if err != nil {
		return maillogs.Batch{}, err
	}
	args := []string{"--no-pager", "--quiet", "--all", "--output=json", "--output-fields=MESSAGE,CONTAINER_PARTIAL_MESSAGE", "--lines=" + strconv.Itoa(in.Lines)}
	if in.Since != 0 {
		args = append(args, "--since="+journalTime(in.Since))
	}
	if in.Until != 0 {
		args = append(args, "--until="+journalTime(in.Until))
	}
	args = append(args, "_UID="+strconv.Itoa(uid), "_SYSTEMD_USER_UNIT="+mailService)
	r := &journalReader{in: in}
	if err := d.Run.Stream(ctx, nil, r, "journalctl", args...); err != nil {
		return maillogs.Batch{}, err
	}
	r.flush()
	return r.batch(), nil
}

// journalTime gives a time in microseconds as a time of journalctl, "@seconds.microseconds".
func journalTime(us int64) string {
	return fmt.Sprintf("@%d.%06d", us/1_000_000, us%1_000_000)
}

// journalReader reads the output of journalctl: one JSON record on each line.
//
// Podman writes a line of the container of 8 KiB or more as more than one record: each record
// before the last has CONTAINER_PARTIAL_MESSAGE=true. The reader joins the parts, and the line
// has the time of the last part.
type journalReader struct {
	in      mailJournalIn
	partial []byte
	// long is true while the reader skips a record that is too long.
	long    bool
	records int
	lines   []maillogs.Line
	bytes   int
	removed bool
	// parts is the text of the parts of a line before its last part. bad is true when a part
	// is not valid or the line is too long: the line gives no text.
	parts []byte
	bad   bool
}

func (r *journalReader) Write(p []byte) (int, error) {
	n := len(p)
	for len(p) > 0 {
		i := bytes.IndexByte(p, '\n')
		part := p
		if i >= 0 {
			part, p = p[:i], p[i+1:]
		} else {
			p = nil
		}
		if !r.long {
			r.partial = append(r.partial, part...)
			if len(r.partial) > mailJournalRecord {
				r.partial, r.long = r.partial[:0], true
			}
		}
		if i < 0 {
			break
		}
		if r.long {
			// The record is too long: it counts as a line, but it gives no text.
			r.long = false
			r.records++
			r.parts, r.bad = nil, false
		} else {
			r.record(r.partial)
		}
		r.partial = r.partial[:0]
	}
	return n, nil
}

// flush reads the last record when the output does not end with a line end. The parts of a
// line with no last part give no line: the last part is after the time "until".
func (r *journalReader) flush() {
	if len(bytes.TrimSpace(r.partial)) > 0 && !r.long {
		r.record(r.partial)
	}
	r.partial, r.parts, r.bad = nil, nil, false
}

func (r *journalReader) record(b []byte) {
	if len(bytes.TrimSpace(b)) == 0 {
		return
	}
	r.records++
	var rec struct {
		Realtime string          `json:"__REALTIME_TIMESTAMP"`
		Message  json.RawMessage `json:"MESSAGE"`
		Partial  string          `json:"CONTAINER_PARTIAL_MESSAGE"`
	}
	if json.Unmarshal(b, &rec) != nil {
		r.parts, r.bad = nil, false
		return
	}
	text, ok := journalText(rec.Message)
	if rec.Partial == "true" {
		if !ok || len(r.parts)+len(text) > mailLogLineBytes {
			r.parts, r.bad = nil, true
		} else if !r.bad {
			r.parts = append(r.parts, text...)
		}
		return
	}
	if r.bad {
		ok = false
	}
	if len(r.parts) > 0 {
		text = string(r.parts) + text
	}
	r.parts, r.bad = nil, false
	at, err := strconv.ParseInt(rec.Realtime, 10, 64)
	if err != nil || at < r.in.Since || r.in.Until != 0 && at > r.in.Until {
		// journalctl gives the oldest lines after the time "until" when the journal has no
		// line before it.
		return
	}
	if !ok || len(text) > mailLogLineBytes {
		return
	}
	r.lines = append(r.lines, maillogs.Line{At: at, Text: text})
	r.bytes += len(text)
	for r.bytes > mailJournalBytes {
		r.bytes -= len(r.lines[0].Text)
		r.lines[0] = maillogs.Line{}
		r.lines = r.lines[1:]
		r.removed = true
	}
}

// journalText reads the field MESSAGE: a text, or a list of bytes for a text that is not valid
// UTF-8 or that has control characters. A field that is too long is null.
func journalText(raw json.RawMessage) (string, bool) {
	var s string
	if json.Unmarshal(raw, &s) == nil {
		return strings.TrimRight(s, "\n"), raw[0] == '"'
	}
	var list []int
	if json.Unmarshal(raw, &list) != nil || len(list) > mailLogLineBytes {
		return "", false
	}
	b := make([]byte, len(list))
	for i, c := range list {
		if c < 0 || c > 255 {
			return "", false
		}
		b[i] = byte(c)
	}
	return strings.TrimRight(string(b), "\n"), true
}

func (r *journalReader) batch() maillogs.Batch {
	return maillogs.Batch{Lines: r.lines, Start: r.records < r.in.Lines && !r.removed}
}
