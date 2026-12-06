package maillogs

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"os"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"
)

func TestParseReadsTheTextFormatOfTheMailServer(t *testing.T) {
	line := `2026-11-29T09:57:49Z INFO Discarding message after double bounce (delivery.double-bounce) queueId = 343233044632568320, queueName = "dsn", from = "<>", size = 3867, total = 1, to = ["<bob@sender.example.org> (failed to lookup 'sender.example.org': no MX record found.)\r\n"]`
	e, ok := Parse(line)
	if !ok {
		t.Fatal("the line does not parse")
	}
	if e.Level != "INFO" || e.Text != "Discarding message after double bounce" || e.Name != "delivery.double-bounce" {
		t.Fatalf("event = %+v", e)
	}
	if !e.At.Equal(time.Date(2026, 11, 29, 9, 57, 49, 0, time.UTC)) {
		t.Fatalf("at = %v", e.At)
	}
	want := map[string]any{
		"queueId":   int64(343233044632568320),
		"queueName": "dsn",
		"from":      "<>",
		"size":      int64(3867),
		"total":     int64(1),
		"to":        []any{"<bob@sender.example.org> (failed to lookup 'sender.example.org': no MX record found.)\r\n"},
	}
	if !reflect.DeepEqual(e.Keys, want) {
		t.Fatalf("keys = %#v", e.Keys)
	}

	nested := `2026-11-29T09:57:44Z INFO SPF From check failed (smtp.spf-from-fail) listenerId = "smtp", remoteIp = 127.0.0.1, from = "bob@sender.example.org", result = No SPF record (spf.none), causedBy = DNS error (resource.dns-error) { details = "Timeout, \"retry\"", code = 2 }, nextRetry = 2026-11-29T09:57:49Z, expires = (null), score = 1.5, strict = false, result2 = [], elapsed = 0ms`
	e, ok = Parse(nested)
	if !ok {
		t.Fatal("the line with nested events does not parse")
	}
	want = map[string]any{
		"listenerId": "smtp",
		"remoteIp":   "127.0.0.1",
		"from":       "bob@sender.example.org",
		"result":     &Event{Text: "No SPF record", Name: "spf.none", Keys: map[string]any{}},
		"causedBy": &Event{Text: "DNS error", Name: "resource.dns-error", Keys: map[string]any{
			"details": `Timeout, "retry"`, "code": int64(2),
		}},
		"nextRetry": "2026-11-29T09:57:49Z",
		"expires":   nil,
		"score":     1.5,
		"strict":    false,
		"result2":   []any{},
		"elapsed":   "0ms",
	}
	if !reflect.DeepEqual(e.Keys, want) {
		t.Fatalf("keys = %#v", e.Keys)
	}

	if e, ok := Parse(`2026-11-29T09:54:33Z INFO MTA queue started (queue.started) `); !ok || e.Name != "queue.started" || len(e.Keys) != 0 {
		t.Fatalf("an event with no keys: %+v, %v", e, ok)
	}
	if e, ok := Parse(`2026-11-29T09:54:33Z WARN Text with (brackets) and (Not.a-name) inside (registry.build-warning) reason = "a, b = c"`); !ok || e.Text != "Text with (brackets) and (Not.a-name) inside" || e.Keys["reason"] != "a, b = c" {
		t.Fatalf("brackets in the text: %+v, %v", e, ok)
	}
}

func TestParseRefusesLinesOfOtherPrograms(t *testing.T) {
	for _, line := range []string{
		"",
		"Error: short-name resolution enforced but cannot prompt without a TTY",
		"2026-11-29T09:54:33Z",
		"2026-11-29T09:54:33Z INFO",
		"2026-11-29T09:54:33Z NOTICE Server started (server.startup)",
		"2026-11-29T09:54:33Z INFO Server started",
		"2026-11-29T09:54:33Z INFO Server started (Server.Startup)",
		"yesterday INFO Server started (server.startup)",
		`2026-11-29T09:54:33Z INFO Server started (server.startup) version = "1.1.1`,
		`2026-11-29T09:54:33Z INFO Server started (server.startup) version "1.1.1"`,
		`2026-11-29T09:54:33Z INFO Server started (server.startup) to = ["a", "b"`,
		`2026-11-29T09:54:33Z INFO Server started (server.startup) text = "\xZZ"`,
		`2026-11-29T09:54:33Z INFO Server started (server.startup) result = Nested (spf.none) { a = 1`,
	} {
		if e, ok := Parse(line); ok {
			t.Errorf("Parse(%q) = %+v, want no event", line, e)
		}
	}
}

// readLog reads a log of the mail server. Each line gets the time of its text and its line
// number in microseconds, as the journal gives each line its own time.
func readLog(t *testing.T, path string) []Line {
	t.Helper()
	f, err := os.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()
	var lines []Line
	s := bufio.NewScanner(f)
	for n := 1; s.Scan(); n++ {
		stamp, _, _ := strings.Cut(s.Text(), " ")
		at, err := time.Parse(time.RFC3339, stamp)
		if err != nil {
			t.Fatalf("line %d: %v", n, err)
		}
		lines = append(lines, Line{At: at.UnixMicro() + int64(n), Text: s.Text()})
	}
	if err := s.Err(); err != nil {
		t.Fatal(err)
	}
	return lines
}

// one gives the entry of an event that gives at most one entry.
func one(t *testing.T, entries []Entry) (Entry, bool) {
	t.Helper()
	switch len(entries) {
	case 0:
		return Entry{}, false
	case 1:
		return entries[0], true
	}
	t.Fatalf("%d entries for one event: %v", len(entries), entries)
	return Entry{}, false
}

func show(e Entry) string {
	s := fmt.Sprintf("%s %s %s → %s", e.Status, e.Event, e.Sender, strings.Join(e.Recipients, ","))
	if e.Account != "" {
		s += " [" + e.Account + "]"
	}
	if e.Remote != "" {
		s += " (" + e.Remote + ")"
	}
	if e.Code != 0 {
		s += fmt.Sprintf(" %d", e.Code)
	}
	return s + ": " + e.Detail
}

// realEntries are the entries of testdata/stalwart-1.1.1.log, the log of a real Stalwart
// 1.1.1. It has a message from a different mail server with a refused recipient and the
// forwarder team@acme.example.com (to info@acme.example.com and ann@elsewhere.example.net, with
// no MX record), two messages of a mailbox, a failed sign-in, and a message that the spam
// filter refused. The entry of the queue has the addresses of RCPT TO, not the destinations of
// the forwarder.
var realEntries = []string{
	"refused smtp.mailbox-does-not-exist bob@sender.example.org → nobody@acme.example.com (127.0.0.1): Mailbox does not exist",
	"accepted queue.message-queued bob@sender.example.org → info@acme.example.com,team@acme.example.com (127.0.0.1): Queued message for delivery",
	"junk message-ingest.spam bob@sender.example.org → info@acme.example.com: Possible spam message ingested",
	"bounced delivery.dsn-perm-fail bob@sender.example.org → ann@elsewhere.example.net (elsewhere.example.net): DNS lookup failed: no MX record found.",
	"bounced delivery.dsn-perm-fail  → bob@sender.example.org (sender.example.org): DNS lookup failed: no MX record found.",
	"bounced delivery.double-bounce  → bob@sender.example.org: Discarding message after double bounce",
	"accepted queue.authenticated-message-queued info@acme.example.com → sales@acme.example.com,carol@external.example.net [info@acme.example.com] (127.0.0.1): Queued message submission for delivery",
	"delivered message-ingest.ham info@acme.example.com → sales@acme.example.com: Message ingested",
	"bounced delivery.dsn-perm-fail info@acme.example.com → carol@external.example.net (external.example.net): DNS lookup failed: no MX record found.",
	"delivered message-ingest.ham  → info@acme.example.com: Message ingested",
	"accepted queue.authenticated-message-queued info@acme.example.com → ok@remote.example.net,temp@remote.example.net,perm@remote.example.net [info@acme.example.com] (127.0.0.1): Queued message submission for delivery",
	"deferred delivery.rcpt-to-rejected info@acme.example.com → temp@remote.example.net (127.0.0.1) 451: Try again later",
	"delivered delivery.delivered info@acme.example.com → ok@remote.example.net (127.0.0.1) 250: Ok: queued as FAKE123",
	"bounced delivery.dsn-perm-fail info@acme.example.com → perm@remote.example.net (127.0.0.1): Unexpected response for RCPT TO:<perm@remote.example.net>: Code: 550, Enhanced code: 5.1.1, Message: User unknown",
	"delivered message-ingest.ham  → info@acme.example.com: Message ingested",
	"refused smtp.mailbox-does-not-exist bob@sender.example.org → nobody@acme.example.com (127.0.0.1): Mailbox does not exist",
	"refused spam.classify bob@sender.example.org → info@acme.example.com,team@acme.example.com (127.0.0.1): Message rejected due to excessive spam score.",
	"deferred delivery.rcpt-to-rejected info@acme.example.com → temp@remote.example.net (127.0.0.1) 451: Try again later",
	"deferred delivery.rcpt-to-rejected info@acme.example.com → temp@remote.example.net (127.0.0.1) 451: Try again later",
	"deferred delivery.rcpt-to-rejected info@acme.example.com → temp@remote.example.net (127.0.0.1) 451: Try again later",
}

func TestTheBuilderGivesTheEntriesOfARealLog(t *testing.T) {
	lines := readLog(t, "testdata/stalwart-1.1.1.log")
	var b Builder
	var got []string
	for i, l := range lines {
		e, ok := Parse(l.Text)
		if !ok {
			t.Fatalf("line %d does not parse: %q", i+1, l.Text)
		}
		if entry, ok := one(t, b.Add(time.UnixMicro(l.At), e)); ok {
			got = append(got, show(entry))
			if entry.At.Location() != time.UTC || entry.At.UnixMicro() != l.At {
				t.Errorf("line %d: at = %v, want the time of the journal", i+1, entry.At)
			}
		}
	}
	if !slices.Equal(got, realEntries) {
		t.Fatalf("entries:\n%s\nwant:\n%s", strings.Join(got, "\n"), strings.Join(realEntries, "\n"))
	}
}

func TestTheBuilderKeepsTheStateOfEachConnection(t *testing.T) {
	at := time.Date(2026, 11, 29, 10, 0, 0, 0, time.UTC)
	event := func(name string, port int, keys string) Event {
		line := fmt.Sprintf(`2026-11-29T10:00:00Z INFO Text (%s) listenerId = "smtp", remoteIp = 192.0.2.7, remotePort = %d`, name, port)
		if keys != "" {
			line += ", " + keys
		}
		e, ok := Parse(line)
		if !ok {
			t.Fatalf("no event: %s", line)
		}
		return e
	}
	var b Builder
	steps := []struct {
		e    Event
		want string
	}{
		{e: event("smtp.ehlo", 1000, `domain = "mx.a.example"`)},
		{e: event("smtp.ehlo", 2000, `domain = "mx.b.example"`)},
		{e: event("smtp.mail-from", 1000, `from = "Ann@A.example"`)},
		{e: event("smtp.mail-from", 2000, `from = "bob@b.example"`)},
		{e: event("smtp.rcpt-to", 1000, `to = "x@acme.example.com"`)},
		{e: event("smtp.rcpt-to", 2000, `to = "y@acme.example.com"`)},
		{e: event("smtp.rcpt-to", 1000, `to = "z@acme.example.com"`)},
		{e: event("spam.classify", 1000, `result = "ham"`)},
		{e: event("spam.classify", 2000, `result = "discard", reason = "Bad"`), want: "refused spam.classify bob@b.example → y@acme.example.com (192.0.2.7): Bad"},
		{e: event("spam.classify", 1000, `result = "reject", reason = "Spam"`), want: "refused spam.classify ann@a.example → x@acme.example.com,z@acme.example.com (192.0.2.7): Spam"},
		{e: event("queue.message-queued", 1000, `from = "ann@a.example", to = ["x@acme.example.com"]`), want: "accepted queue.message-queued ann@a.example → x@acme.example.com (192.0.2.7): Text"},
		// The next message of the connection starts with a new MAIL FROM.
		{e: event("smtp.relay-not-allowed", 1000, `to = "q@other.example"`), want: "refused smtp.relay-not-allowed  → q@other.example (192.0.2.7): Text"},
		{e: event("smtp.mail-from", 1000, `from = "<>"`)},
		{e: event("smtp.message-too-large", 1000, `size = 99999`), want: "refused smtp.message-too-large  →  (192.0.2.7): Text"},
		// A refusal of a throttle writes two lines (ratelimit_test.go).
		{e: event("smtp.rate-limit-exceeded", 1000, `name = "MtaInboundThrottle with id t1", limit = 25, period = 3600000ms`)},
		{e: event("smtp.rate-limit-exceeded", 1000, `to = "Q@other.example"`), want: "refused smtp.rate-limit-exceeded  → q@other.example (192.0.2.7): Rate limit: 25 each hour"},
		{e: event("smtp.ehlo", 2000, `domain = "mx.b.example"`)},
		{e: event("smtp.too-many-recipients", 2000, ``), want: "refused smtp.too-many-recipients  →  (192.0.2.7): Text"},
		{e: event("smtp.mail-from-unauthorized", 2000, `from = "Boss@Acme.example.com"`), want: "refused smtp.mail-from-unauthorized boss@acme.example.com →  (192.0.2.7): Text"},
		// A refusal of the message ends it.
		{e: event("smtp.mail-from", 4000, `from = "ann@a.example"`)},
		{e: event("smtp.rcpt-to", 4000, `to = "x@acme.example.com"`)},
		{e: event("spam.classify", 4000, `result = "reject", reason = "Spam"`), want: "refused spam.classify ann@a.example → x@acme.example.com (192.0.2.7): Spam"},
		{e: event("smtp.too-many-recipients", 4000, ``), want: "refused smtp.too-many-recipients  →  (192.0.2.7): Text"},
		{e: event("smtp.mail-from", 4000, `from = "bob@b.example"`)},
		{e: event("smtp.rcpt-to", 4000, `to = "y@acme.example.com"`)},
		{e: event("smtp.rset", 4000, ``)},
		{e: event("milter.action-reject", 4000, `queueId = (null), name = "MtaMilter with id jr17zc7ibbqa", elapsed = 0ms`), want: "refused milter.action-reject  →  (192.0.2.7): Text"},
		// An event of MAIL FROM does not take the recipients of the message before it.
		{e: event("smtp.mail-from", 4000, `from = "carl@c.example"`)},
		{e: event("smtp.rcpt-to", 4000, `to = "z@acme.example.com"`)},
		{e: event("smtp.mail-from-unauthorized", 4000, `from = "dan@acme.example.com"`), want: "refused smtp.mail-from-unauthorized dan@acme.example.com →  (192.0.2.7): Text"},
		// A sender rule refuses one recipient: the answer has its address. A different trusted
		// script gives no entry.
		{e: event("smtp.mail-from", 5000, `from = "ann@a.example"`)},
		{e: event("smtp.rcpt-to", 5000, `to = "x@acme.example.com"`)},
		{e: event("sieve.action-reject", 5000, `script = "cf-block", details = "550 5.7.1 <Info@acme.example.com> does not accept mail from this sender"`), want: "refused sieve.action-reject ann@a.example → info@acme.example.com (192.0.2.7): 550 5.7.1 <Info@acme.example.com> does not accept mail from this sender"},
		{e: event("sieve.action-reject", 5000, `script = "other", details = "550 5.7.1 <y@acme.example.com> does not accept mail from this sender"`)},
		{e: event("sieve.action-reject", 5000, `script = "cf-block", details = "550 No"`)},
		{e: event("sieve.action-reject", 5000, `details = "550 5.7.1 <y@acme.example.com> does not accept mail from this sender"`)},
		{e: event("queue.message-queued", 5000, `from = "ann@a.example", to = ["x@acme.example.com"]`), want: "accepted queue.message-queued ann@a.example → x@acme.example.com (192.0.2.7): Text"},
	}
	for i, s := range steps {
		e, ok := one(t, b.Add(at, s.e))
		got := ""
		if ok {
			got = show(e)
		}
		if got != s.want {
			t.Errorf("step %d (%s): got %q, want %q", i, s.e.Name, got, s.want)
		}
	}

	// A connection with no line for sessionAge starts again with no state.
	b.Add(at, event("smtp.mail-from", 3000, `from = "old@a.example"`))
	e, _ := one(t, b.Add(at.Add(sessionAge+time.Second), event("milter.action-reject", 3000, `queueId = (null), name = "MtaMilter with id jr17zc7ibbqa", elapsed = 0ms`)))
	if e.Sender != "" {
		t.Errorf("sender after sessionAge = %q, want none", e.Sender)
	}

	// The builder keeps at most maxSessions connections.
	b = Builder{}
	for port := range maxSessions + 10 {
		b.Add(at, event("smtp.ehlo", 10000+port, ""))
	}
	if len(b.sessions) > maxSessions {
		t.Errorf("sessions = %d, want at most %d", len(b.sessions), maxSessions)
	}
}

func TestTheBuilderGivesNoEntryForAPermanentErrorThatABounceFollows(t *testing.T) {
	var b Builder
	for _, c := range []struct {
		line, want string
	}{
		{`2026-11-29T10:00:00Z INFO SMTP RCPT TO rejected (delivery.rcpt-to-rejected) queueId = 1, from = "a@acme.example.com", hostname = "mx.remote.example", to = "x@remote.example", code = 550, details = "User unknown"`, ""},
		{`2026-11-29T10:00:00Z INFO SMTP RCPT TO rejected (delivery.rcpt-to-rejected) queueId = 1, from = "a@acme.example.com", hostname = "mx.remote.example", to = "x@remote.example", code = 421, details = "Busy"`, "deferred delivery.rcpt-to-rejected a@acme.example.com → x@remote.example (mx.remote.example) 421: Busy"},
		{`2026-11-29T10:00:00Z INFO IP address lookup failed (delivery.ip-lookup-failed) queueId = 1, from = "a@acme.example.com", to = ["x@remote.example"], hostname = "remote.example", details = "Permanent Failure for remote.example: DNS lookup failed: no MX record found."`, ""},
		{`2026-11-29T10:00:00Z INFO IP address lookup failed (delivery.ip-lookup-failed) queueId = 1, from = "a@acme.example.com", to = ["x@remote.example"], hostname = "remote.example", details = "Temporary Failure for remote.example: DNS lookup failed: timeout"`, "deferred delivery.ip-lookup-failed a@acme.example.com → x@remote.example (remote.example): Temporary Failure for remote.example: DNS lookup failed: timeout"},
		{`2026-11-29T10:00:00Z INFO MX record lookup failed (delivery.mx-lookup-failed) queueId = 1, from = "a@acme.example.com", to = ["x@remote.example"], domain = "remote.example", details = "No MX records were found, attempting implicit MX."`, ""},
		{`2026-11-29T10:00:00Z INFO MX record lookup failed (delivery.mx-lookup-failed) queueId = 1, from = "a@acme.example.com", to = ["x@remote.example"], domain = "remote.example", causedBy = DNS error (resource.dns-error) { details = "Timeout" }`, "deferred delivery.mx-lookup-failed a@acme.example.com → x@remote.example: DNS error: Timeout"},
		{`2026-11-29T10:00:00Z INFO Connection error (delivery.connect-error) queueId = 1, from = "a@acme.example.com", to = ["x@remote.example"], hostname = "mx.remote.example", details = ["Connection refused", "", "port 25"]`, "deferred delivery.connect-error a@acme.example.com → x@remote.example (mx.remote.example): Connection refused; port 25"},
		{`2026-11-29T10:00:00Z INFO Delivery completed (delivery.completed) queueId = 1, from = "a@acme.example.com", to = ["x@remote.example"]`, ""},
	} {
		e, ok := Parse(c.line)
		if !ok {
			t.Fatalf("no event: %s", c.line)
		}
		got := ""
		if entry, ok := one(t, b.Add(e.At, e)); ok {
			got = show(entry)
		}
		if got != c.want {
			t.Errorf("%s:\n got %q\nwant %q", e.Name, got, c.want)
		}
	}
}

func TestCleanRemovesControlCharactersAndCutsLongTexts(t *testing.T) {
	if got := clean("a\x1b[31mb\tc\r\nd\u2028e\u0085\xff"); got != "a�[31mb c  d�e��" {
		t.Errorf("clean = %q", got)
	}
	long := strings.Repeat("é", maxDetail)
	got := clean(long)
	if len(got) > maxDetail+len("…") || !strings.HasSuffix(got, "…") || !strings.HasPrefix(long, strings.TrimSuffix(got, "…")) {
		t.Errorf("clean of a long text = %d bytes", len(got))
	}
	if got := address(strings.Repeat("a", 330) + "@example.com"); got != "" {
		t.Errorf("a long address = %q", got)
	}
	for in, want := range map[string]string{
		"<Ann@A.example>":                   "ann@a.example",
		"<ann@a.example> (Mailbox is full)": "ann@a.example",
		"<ann@a.example>x":                  "<ann@a.example>x",
		"<ann@a.example> bob@b.example":     "<ann@a.example> bob@b.example",
		"<>":                                "<>",
	} {
		if got := address(in); got != want {
			t.Errorf("address(%q) = %q, want %q", in, got, want)
		}
	}
}

// journal is a Reader with the semantics of the root operation: the newest n lines from
// since to until, oldest first, and Start when the range has fewer lines.
type journal struct {
	lines []Line
	reads int
}

func (j *journal) read(_ context.Context, since, until int64, n int) (Batch, error) {
	j.reads++
	if n > MaxLines {
		return Batch{}, fmt.Errorf("a read of %d lines", n)
	}
	var in []Line
	for _, l := range j.lines {
		if l.At >= since && (until == 0 || l.At <= until) {
			in = append(in, l)
		}
	}
	if len(in) < n {
		return Batch{Lines: in, Start: true}, nil
	}
	return Batch{Lines: in[len(in)-n:]}, nil
}

func all() *Query { return &Query{All: true, Limit: 1000} }

func shows(found []Found) []string {
	var out []string
	for _, f := range found {
		out = append(out, show(f.Entry))
	}
	return out
}

func reversed(s []string) []string {
	s = slices.Clone(s)
	slices.Reverse(s)
	return s
}

func TestSearchGivesTheNewestEntryFirstAndPages(t *testing.T) {
	j := &journal{lines: readLog(t, "testdata/stalwart-1.1.1.log")}
	ctx := context.Background()
	res, err := Search(ctx, j.read, all(), Cursor{})
	if err != nil {
		t.Fatal(err)
	}
	if !slices.Equal(shows(res.Entries), reversed(realEntries)) || res.Next != "" || !res.ReadBackTo.IsZero() {
		t.Fatalf("result:\n%s\nnext %q", strings.Join(shows(res.Entries), "\n"), res.Next)
	}

	// Pages of 3 give the same entries.
	var got []string
	var c Cursor
	for pages := 0; ; pages++ {
		if pages > 10 {
			t.Fatal("the pages do not stop")
		}
		q := all()
		q.Limit = 3
		res, err := Search(ctx, j.read, q, c)
		if err != nil {
			t.Fatal(err)
		}
		if len(res.Entries) > 3 {
			t.Fatalf("a page has %d entries", len(res.Entries))
		}
		got = append(got, shows(res.Entries)...)
		if res.Next == "" {
			break
		}
		if !res.ReadBackTo.Equal(res.Entries[len(res.Entries)-1].At) {
			t.Errorf("readBackTo = %v, want the time of the last entry", res.ReadBackTo)
		}
		if c, err = DecodeCursor(res.Next); err != nil {
			t.Fatal(err)
		}
	}
	if !slices.Equal(got, reversed(realEntries)) {
		t.Fatalf("pages:\n%s", strings.Join(got, "\n"))
	}

	// The cursor of an entry gives the entries that are older.
	res, _ = Search(ctx, j.read, all(), Cursor{})
	c, err = DecodeCursor(res.Entries[4].Cursor)
	if err != nil {
		t.Fatal(err)
	}
	older, _ := Search(ctx, j.read, all(), c)
	if !slices.Equal(shows(older.Entries), reversed(realEntries)[5:]) {
		t.Fatalf("older than entry 4:\n%s", strings.Join(shows(older.Entries), "\n"))
	}
}

func TestSearchAppliesTheFilters(t *testing.T) {
	j := &journal{lines: readLog(t, "testdata/stalwart-1.1.1.log")}
	at := func(s string) time.Time {
		t, _ := time.Parse(time.RFC3339, s)
		return t
	}
	for _, c := range []struct {
		name string
		q    Query
		want []string
	}{
		{"statuses", Query{All: true, Statuses: []string{Junk, Refused}}, []string{
			"refused spam.classify bob@sender.example.org → info@acme.example.com,team@acme.example.com (127.0.0.1): Message rejected due to excessive spam score.",
			"refused smtp.mailbox-does-not-exist bob@sender.example.org → nobody@acme.example.com (127.0.0.1): Mailbox does not exist",
			"junk message-ingest.spam bob@sender.example.org → info@acme.example.com: Possible spam message ingested",
			"refused smtp.mailbox-does-not-exist bob@sender.example.org → nobody@acme.example.com (127.0.0.1): Mailbox does not exist",
		}},
		{"address", Query{All: true, Address: "carol@external.example.net"}, []string{
			"bounced delivery.dsn-perm-fail info@acme.example.com → carol@external.example.net (external.example.net): DNS lookup failed: no MX record found.",
			"accepted queue.authenticated-message-queued info@acme.example.com → sales@acme.example.com,carol@external.example.net [info@acme.example.com] (127.0.0.1): Queued message submission for delivery",
		}},
		{"words", Query{All: true, Include: []string{"fake123"}}, []string{
			"delivered delivery.delivered info@acme.example.com → ok@remote.example.net (127.0.0.1) 250: Ok: queued as FAKE123",
		}},
		{"words and not", Query{All: true, Include: []string{"remote.example.net"}, Exclude: []string{"451", "submission", "perm@"}}, []string{
			"delivered delivery.delivered info@acme.example.com → ok@remote.example.net (127.0.0.1) 250: Ok: queued as FAKE123",
		}},
		{"times", Query{All: true, From: at("2026-11-29T09:59:29Z"), To: at("2026-11-29T10:01:29Z"), Statuses: []string{Deferred, Refused}}, []string{
			"refused spam.classify bob@sender.example.org → info@acme.example.com,team@acme.example.com (127.0.0.1): Message rejected due to excessive spam score.",
			"refused smtp.mailbox-does-not-exist bob@sender.example.org → nobody@acme.example.com (127.0.0.1): Mailbox does not exist",
			"deferred delivery.rcpt-to-rejected info@acme.example.com → temp@remote.example.net (127.0.0.1) 451: Try again later",
		}},
		{"the domain of a destination of a forwarder", Query{Domains: []string{"elsewhere.example.net"}}, []string{
			"bounced delivery.dsn-perm-fail bob@sender.example.org → ann@elsewhere.example.net (elsewhere.example.net): DNS lookup failed: no MX record found.",
		}},
		{"the domain of the sender does not see the destinations of a forwarder", Query{Domains: []string{"sender.example.org"}}, []string{
			"refused spam.classify bob@sender.example.org → info@acme.example.com,team@acme.example.com (127.0.0.1): Message rejected due to excessive spam score.",
			"refused smtp.mailbox-does-not-exist bob@sender.example.org → nobody@acme.example.com (127.0.0.1): Mailbox does not exist",
			"bounced delivery.double-bounce  → bob@sender.example.org: Discarding message after double bounce",
			"bounced delivery.dsn-perm-fail  → bob@sender.example.org (sender.example.org): DNS lookup failed: no MX record found.",
			"junk message-ingest.spam bob@sender.example.org → info@acme.example.com: Possible spam message ingested",
			"accepted queue.message-queued bob@sender.example.org → info@acme.example.com,team@acme.example.com (127.0.0.1): Queued message for delivery",
			"refused smtp.mailbox-does-not-exist bob@sender.example.org → nobody@acme.example.com (127.0.0.1): Mailbox does not exist",
		}},
		{"recipient domain hides the mailbox", Query{Domains: []string{"external.example.net"}}, []string{
			"bounced delivery.dsn-perm-fail info@acme.example.com → carol@external.example.net (external.example.net): DNS lookup failed: no MX record found.",
			"accepted queue.authenticated-message-queued info@acme.example.com → carol@external.example.net: Queued message submission for delivery",
		}},
		{"no domain", Query{Domains: []string{"example.com"}}, nil},
	} {
		t.Run(c.name, func(t *testing.T) {
			res, err := Search(context.Background(), j.read, &c.q, Cursor{})
			if err != nil {
				t.Fatal(err)
			}
			if got := shows(res.Entries); !slices.Equal(got, c.want) {
				t.Fatalf("entries:\n%s", strings.Join(got, "\n"))
			}
		})
	}

	// All domains of the log see all entries.
	res, _ := Search(context.Background(), j.read, &Query{Domains: []string{"acme.example.com", "elsewhere.example.net", "external.example.net", "remote.example.net", "sender.example.org"}}, Cursor{})
	if len(res.Entries) != len(realEntries) {
		t.Fatalf("entries = %d, want %d", len(res.Entries), len(realEntries))
	}
}

func TestVisibleHidesTheMailOfOtherCustomers(t *testing.T) {
	q := &Query{Domains: []string{"acme.example.com"}}
	e := Entry{Sender: "x@other.example", Account: "x@other.example", Remote: "198.51.100.9", Recipients: []string{"a@acme.example.com", "b@sub.acme.example.com", "c@other.example"}}
	got, ok := q.Visible(e)
	if !ok || !slices.Equal(got.Recipients, []string{"a@acme.example.com"}) || got.Account != "" || got.Remote != "" || got.Sender != "x@other.example" {
		t.Fatalf("visible = %+v, %v", got, ok)
	}
	e.Account = ""
	if got, _ := q.Visible(e); got.Remote != "198.51.100.9" {
		t.Fatalf("the remote of a message from a different mail server = %q", got.Remote)
	}
	e.client = true
	if got, _ := q.Visible(e); got.Remote != "" {
		t.Fatalf("the remote of the client of a different customer = %q", got.Remote)
	}
	e = Entry{Sender: "", Account: "a@acme.example.com", Recipients: []string{"c@other.example"}}
	if got, ok := q.Visible(e); !ok || !slices.Equal(got.Recipients, e.Recipients) {
		t.Fatalf("the mailbox of the domain = %+v, %v", got, ok)
	}
	if _, ok := q.Visible(Entry{Sender: "a@acme.example.com.evil.example", Recipients: []string{"acme.example.com"}}); ok {
		t.Fatal("an entry of a different domain is visible")
	}

	// The sender sees the recipients of RCPT TO, not the destinations of a forwarder of a
	// different customer.
	e = Entry{Sender: "a@acme.example.com", Recipients: []string{"b@acme.example.com", "x@other.example", "y@other.example"}, addressed: []string{"x@other.example", "team@other.example"}, known: true}
	if got, ok := q.Visible(e); !ok || !slices.Equal(got.Recipients, []string{"b@acme.example.com", "x@other.example"}) {
		t.Fatalf("the recipients of RCPT TO = %+v, %v", got, ok)
	}
	e.Recipients = []string{"y@other.example"}
	if _, ok := q.Visible(e); ok {
		t.Fatal("the delivery to a destination of a forwarder is visible")
	}
	// With no start of the message, Forwarded has the destinations.
	e.known, e.addressed = false, nil
	if _, ok := q.Visible(e); !ok {
		t.Fatal("the delivery to an address that is not a destination is not visible")
	}
	q.Forwarded = map[string]bool{"y@other.example": true}
	if _, ok := q.Visible(e); ok {
		t.Fatal("the delivery to a destination of a forwarder is visible")
	}
	// A message of a Sieve script has no recipient of the sender.
	e.known = true
	e.Recipients = []string{"z@other.example"}
	if _, ok := q.Visible(e); ok {
		t.Fatal("the delivery of a redirect is visible to the sender")
	}
	// An entry with no recipients stays visible to the sender.
	if _, ok := q.Visible(Entry{Sender: "a@acme.example.com"}); !ok {
		t.Fatal("an entry with no recipients is not visible")
	}
	// The mailbox of a different customer that sent with an address of the domain.
	e = Entry{Sender: "a@acme.example.com", Account: "x@other.example", Remote: "198.51.100.9", client: true, Recipients: []string{"b@acme.example.com"}}
	if got, ok := q.Visible(e); !ok || got.Account != "" || got.Remote != "" {
		t.Fatalf("the mailbox of a different customer = %+v, %v", got, ok)
	}
	if got, _ := (&Query{All: true}).Visible(e); got.Account != e.Account || got.Remote != e.Remote {
		t.Fatalf("all domains = %+v", got)
	}
}

func TestTheBuilderKeepsTheAddressesOfEachMessage(t *testing.T) {
	var b Builder
	var got []Entry
	for _, line := range []string{
		`2026-11-29T10:00:00Z INFO SMTP MAIL FROM command (smtp.mail-from) listenerId = "submission", remoteIp = 192.0.2.7, remotePort = 1000, from = "a@acme.example.com"`,
		`2026-11-29T10:00:00Z INFO SMTP RCPT TO command (smtp.rcpt-to) listenerId = "submission", remoteIp = 192.0.2.7, remotePort = 1000, to = "team@other.example"`,
		`2026-11-29T10:00:00Z INFO Queued message submission for delivery (queue.authenticated-message-queued) listenerId = "submission", remoteIp = 192.0.2.7, remotePort = 1000, queueId = 7, from = "a@acme.example.com", to = ["x@other.example", "y@gmail.example"]`,
		`2026-11-29T10:00:01Z INFO Message delivered (delivery.delivered) queueId = 7, from = "a@acme.example.com", hostname = "mx.gmail.example", to = "y@gmail.example", code = 250`,
		`2026-11-29T10:00:01Z INFO Message delivered (delivery.delivered) queueId = 8, from = "a@acme.example.com", hostname = "mx.gmail.example", to = "y@gmail.example", code = 250`,
		`2026-11-29T10:00:02Z INFO Queued message (queue.autogenerated-queued) queueId = 9, from = "a@acme.example.com", to = ["z@gmail.example"]`,
		`2026-11-29T10:00:03Z INFO Message delivered (delivery.delivered) queueId = 9, from = "a@acme.example.com", hostname = "mx.gmail.example", to = "z@gmail.example", code = 250`,
	} {
		e, ok := Parse(line)
		if !ok {
			t.Fatalf("no event: %s", line)
		}
		if entry, ok := one(t, b.Add(e.At, e)); ok {
			got = append(got, entry)
		}
	}
	if len(got) != 5 {
		t.Fatalf("entries = %d", len(got))
	}
	if q := got[0]; !slices.Equal(q.Recipients, []string{"team@other.example"}) || !q.known || !q.client || q.Remote != "192.0.2.7" {
		t.Fatalf("the entry of the queue = %+v", q)
	}
	if d := got[1]; !d.known || !slices.Equal(d.addressed, []string{"team@other.example"}) {
		t.Fatalf("the delivery = %+v", d)
	}
	if d := got[2]; d.known {
		t.Fatalf("the delivery of a message with no start = %+v", d)
	}
	if a, d := got[3], got[4]; !a.known || len(a.addressed) != 0 || !d.known || d.addressed == nil || len(d.addressed) != 0 {
		t.Fatalf("the message of a Sieve script = %+v, %+v", a, d)
	}
	q := &Query{Domains: []string{"acme.example.com"}}
	for i, want := range []bool{true, false, true, false, false} {
		if _, ok := q.Visible(got[i]); ok != want {
			t.Errorf("entry %d (%s %s): visible %v, want %v", i, got[i].Event, got[i].QueueID, ok, want)
		}
	}

	// The Builder keeps at most maxQueued messages.
	b = Builder{}
	for id := range maxQueued + 1 {
		b.queue(fmt.Sprint(id), nil)
	}
	if len(b.queued) > maxQueued {
		t.Fatalf("queued = %d", len(b.queued))
	}
}

func TestTheSenderSeesOnlyTheDomainOfTheCatchAllAddressOfADifferentCustomer(t *testing.T) {
	// The mailbox ann@x.example sends to nobody@acme.example.com. The mail server changes the
	// recipient to the catch-all address info@acme.example.com before it logs RCPT TO.
	lines := []string{
		`2026-11-29T10:00:00Z INFO Authentication successful (auth.success) listenerId = "submission", remoteIp = 192.0.2.7, remotePort = 1000, accountName = "ann@x.example"`,
		`2026-11-29T10:00:00Z INFO SMTP MAIL FROM command (smtp.mail-from) listenerId = "submission", remoteIp = 192.0.2.7, remotePort = 1000, from = "ann@x.example"`,
		`2026-11-29T10:00:00Z INFO SMTP RCPT TO command (smtp.rcpt-to) listenerId = "submission", remoteIp = 192.0.2.7, remotePort = 1000, to = "info@acme.example.com"`,
		`2026-11-29T10:00:00Z INFO SMTP RCPT TO command (smtp.rcpt-to) listenerId = "submission", remoteIp = 192.0.2.7, remotePort = 1000, to = "bob@x.example"`,
		`2026-11-29T10:00:00Z INFO Queued message submission for delivery (queue.authenticated-message-queued) listenerId = "submission", remoteIp = 192.0.2.7, remotePort = 1000, queueId = 7, from = "ann@x.example", to = ["info@acme.example.com", "bob@x.example"]`,
		`2026-11-29T10:00:01Z INFO Message ingested (message-ingest.ham) queueId = 7, queueName = "local", from = "ann@x.example", to = ["info@acme.example.com"]`,
	}
	build := func(lines []string) []Entry {
		var b Builder
		var got []Entry
		for _, line := range lines {
			e, ok := Parse(line)
			if !ok {
				t.Fatalf("no event: %s", line)
			}
			if entry, ok := one(t, b.Add(e.At, e)); ok {
				got = append(got, entry)
			}
		}
		return got
	}
	got := build(lines)
	if len(got) != 2 || got[0].Account != "ann@x.example" || !got[1].known {
		t.Fatalf("entries = %+v", got)
	}
	sender := &Query{Domains: []string{"x.example"}, Forwarded: map[string]bool{"info@acme.example.com": true}, CatchAll: map[string]bool{"info@acme.example.com": true}}
	owner := &Query{Domains: []string{"acme.example.com"}}
	for i, want := range [][]string{{"@acme.example.com", "bob@x.example"}, {"@acme.example.com"}} {
		if e, ok := sender.Visible(got[i]); !ok || !slices.Equal(e.Recipients, want) || e.Account != got[i].Account {
			t.Errorf("entry %d (%s) for the sender: %+v, %v", i, got[i].Event, e, ok)
		}
		if e, ok := owner.Visible(got[i]); !ok || !slices.Equal(e.Recipients, []string{"info@acme.example.com"}) || e.Account != "" {
			t.Errorf("entry %d (%s) for the owner of the domain: %+v, %v", i, got[i].Event, e, ok)
		}
	}
	// With no start of the message, the sender also sees the domain.
	got = build(lines[5:])
	if len(got) != 1 || got[0].known {
		t.Fatalf("entries with no start = %+v", got)
	}
	if e, ok := sender.Visible(got[0]); !ok || !slices.Equal(e.Recipients, []string{"@acme.example.com"}) {
		t.Errorf("the delivery with no start: %+v, %v", e, ok)
	}
	// Two catch-all addresses of one domain give the domain once.
	sender.CatchAll["sales@acme.example.com"] = true
	e := Entry{Sender: "ann@x.example", Recipients: []string{"info@acme.example.com", "sales@acme.example.com", "bob@x.example"}, known: true, addressed: []string{"info@acme.example.com", "sales@acme.example.com", "bob@x.example"}}
	if got, ok := sender.Visible(e); !ok || !slices.Equal(got.Recipients, []string{"@acme.example.com", "bob@x.example"}) {
		t.Errorf("two catch-all addresses: %+v, %v", got, ok)
	}
}

// synthetic gives n lines: each message has an EHLO, a MAIL FROM, a RCPT TO and a refusal of
// the spam filter on its own connection. At gives the time of line i.
func synthetic(n int, at func(i int) int64) []Line {
	var lines []Line
	for i := 0; len(lines) < n; i++ {
		port := 1000 + i%50000
		for _, text := range []string{
			fmt.Sprintf(`2026-11-29T10:00:00Z INFO SMTP EHLO command (smtp.ehlo) listenerId = "smtp", remoteIp = 192.0.2.1, remotePort = %d, domain = "mx.example"`, port),
			fmt.Sprintf(`2026-11-29T10:00:00Z INFO SMTP MAIL FROM command (smtp.mail-from) listenerId = "smtp", remoteIp = 192.0.2.1, remotePort = %d, from = "s%d@sender.example"`, port, i),
			fmt.Sprintf(`2026-11-29T10:00:00Z INFO SMTP RCPT TO command (smtp.rcpt-to) listenerId = "smtp", remoteIp = 192.0.2.1, remotePort = %d, to = "r%d@acme.example.com"`, port, i),
			fmt.Sprintf(`2026-11-29T10:00:00Z INFO Classifying message for spam (spam.classify) listenerId = "smtp", remoteIp = 192.0.2.1, remotePort = %d, result = "reject", reason = "Spam %d"`, port, i),
		} {
			lines = append(lines, Line{At: at(len(lines)), Text: text})
		}
	}
	return lines[:n]
}

func TestSearchReadsInChunksWithTheStateOfTheConnections(t *testing.T) {
	base := time.Date(2026, 11, 29, 10, 0, 0, 0, time.UTC).UnixMicro()
	j := &journal{lines: synthetic(4*3001, func(i int) int64 { return base + int64(i) })}
	ctx := context.Background()
	q := &Query{Domains: []string{"acme.example.com"}, Limit: 1000}
	var got []Found
	var c Cursor
	for pages := 0; ; pages++ {
		if pages > 10 {
			t.Fatal("the pages do not stop")
		}
		res, err := Search(ctx, j.read, q, c)
		if err != nil {
			t.Fatal(err)
		}
		got = append(got, res.Entries...)
		if res.Next == "" {
			break
		}
		c, _ = DecodeCursor(res.Next)
	}
	if len(got) != 3001 {
		t.Fatalf("entries = %d, want 3001", len(got))
	}
	for k, f := range got {
		i := 3000 - k
		want := fmt.Sprintf("refused spam.classify s%d@sender.example → r%d@acme.example.com (192.0.2.1): Spam %d", i, i, i)
		if show(f.Entry) != want {
			t.Fatalf("entry %d = %q, want %q", k, show(f.Entry), want)
		}
	}
}

func TestSearchReadsTheLinesBeforeTheTimeFrom(t *testing.T) {
	base := time.Date(2026, 11, 29, 10, 0, 0, 0, time.UTC).UnixMicro()
	// The connection starts one second before "from", and the spam filter refuses the message
	// after "from".
	j := &journal{lines: synthetic(4, func(i int) int64 { return base + int64(i)*1_000_000 })}
	q := &Query{All: true, From: time.UnixMicro(base + 2_500_000)}
	res, err := Search(context.Background(), j.read, q, Cursor{})
	if err != nil || len(res.Entries) != 1 || res.Next != "" {
		t.Fatalf("result %+v, %v", res, err)
	}
	if got := show(res.Entries[0].Entry); got != "refused spam.classify s0@sender.example → r0@acme.example.com (192.0.2.1): Spam 0" {
		t.Fatalf("entry = %q", got)
	}
}

func TestSearchCountsTheLinesWithTheSameTime(t *testing.T) {
	base := time.Date(2026, 11, 29, 10, 0, 0, 0, time.UTC).UnixMicro()
	// Groups of 16 lines (4 messages) have the same time.
	j := &journal{lines: synthetic(4*700, func(i int) int64 { return base + int64(i/16) })}
	ctx := context.Background()
	q := &Query{All: true, Limit: 7}
	seen := map[string]bool{}
	var c Cursor
	for pages := 0; ; pages++ {
		if pages > 200 {
			t.Fatal("the pages do not stop")
		}
		res, err := Search(ctx, j.read, q, c)
		if err != nil {
			t.Fatal(err)
		}
		for _, f := range res.Entries {
			if seen[f.Detail] {
				t.Fatalf("page %d gives %q again", pages, f.Detail)
			}
			seen[f.Detail] = true
		}
		if res.Next == "" {
			break
		}
		c, _ = DecodeCursor(res.Next)
	}
	if len(seen) != 700 {
		t.Fatalf("entries = %d, want 700", len(seen))
	}
}

func TestSearchStopsAfterMaxChunks(t *testing.T) {
	base := time.Date(2026, 11, 29, 10, 0, 0, 0, time.UTC).UnixMicro()
	lines := make([]Line, (maxChunks+1)*ChunkLines)
	for i := range lines {
		lines[i] = Line{At: base + int64(i), Text: `2026-11-29T10:00:00Z INFO Metrics (telemetry.metrics-collected) `}
	}
	j := &journal{lines: lines}
	res, err := Search(context.Background(), j.read, &Query{All: true}, Cursor{})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Entries) != 0 || res.Next == "" || j.reads != maxChunks {
		t.Fatalf("entries %d, next %q, reads %d", len(res.Entries), res.Next, j.reads)
	}
	c, _ := DecodeCursor(res.Next)
	if want := lines[ChunkLines].At; c.At != want || !res.ReadBackTo.Equal(time.UnixMicro(want)) {
		t.Fatalf("cursor %+v, readBackTo %v, want %d", c, res.ReadBackTo, want)
	}
	res, _ = Search(context.Background(), j.read, &Query{All: true}, c)
	if res.Next != "" {
		t.Fatalf("the second search does not reach the start: %q", res.Next)
	}

	// An error of the reader is the error of the search.
	failed := errors.New("journal")
	if _, err := Search(context.Background(), func(context.Context, int64, int64, int) (Batch, error) { return Batch{}, failed }, &Query{All: true}, Cursor{}); !errors.Is(err, failed) {
		t.Fatalf("err = %v", err)
	}
}

func TestCursorRoundTrip(t *testing.T) {
	for _, c := range []Cursor{{At: 1795946489000139, Same: 2}, {At: 1795946489000139}} {
		got, err := DecodeCursor(c.Encode())
		if err != nil || got != c {
			t.Fatalf("decode of %q = %+v, %v", c.Encode(), got, err)
		}
	}
	if s := (Cursor{At: 1795946489000139, Same: 2}).Encode(); s != "1795946489000139-2" {
		t.Errorf("encode = %q", s)
	}
	for _, s := range []string{"", "-", "0", "-1", "x", "1-", "1-0", "1--1", "01", "1-02", "1-2001", "1-2-3", "+1", "1 ", "99999999999999999999"} {
		if _, err := DecodeCursor(s); err == nil {
			t.Errorf("DecodeCursor(%q) has no error", s)
		}
	}
}
