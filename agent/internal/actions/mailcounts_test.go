package actions

import (
	"bufio"
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"slices"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/maillogs"
	"github.com/itbm/cloudfactory/agent/internal/panel"
)

// fakeJournal is journalctl for the lines of the mail server. Like journalctl, it gives the
// newest --lines lines from --since to --until, the two included, the oldest first. The other
// commands go to the Fake.
type fakeJournal struct {
	*execx.Fake
	mu    sync.Mutex
	lines []maillogs.Line
	reads []mailJournalIn
	// full is the number of reads with more lines in their range than --lines.
	full int
}

func (f *fakeJournal) add(lines ...maillogs.Line) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.lines = append(f.lines, lines...)
}

func (f *fakeJournal) Stream(ctx context.Context, stdin io.Reader, stdout io.Writer, name string, args ...string) error {
	if name != "journalctl" {
		return f.Fake.Stream(ctx, stdin, stdout, name, args...)
	}
	var in mailJournalIn
	for _, a := range args {
		if v, ok := strings.CutPrefix(a, "--lines="); ok {
			in.Lines, _ = strconv.Atoi(v)
		} else if v, ok := strings.CutPrefix(a, "--since="); ok {
			in.Since = fakeJournalTime(v)
		} else if v, ok := strings.CutPrefix(a, "--until="); ok {
			in.Until = fakeJournalTime(v)
		}
	}
	for _, l := range f.match(in) {
		rec, _ := json.Marshal(map[string]string{"__REALTIME_TIMESTAMP": strconv.FormatInt(l.At, 10), "MESSAGE": l.Text})
		if _, err := fmt.Fprintf(stdout, "%s\n", rec); err != nil {
			return err
		}
	}
	return nil
}

// match gives the newest lines of a read.
func (f *fakeJournal) match(in mailJournalIn) []maillogs.Line {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.reads = append(f.reads, in)
	var match []maillogs.Line
	for _, l := range f.lines {
		if l.At >= in.Since && (in.Until == 0 || l.At <= in.Until) {
			match = append(match, l)
		}
	}
	if len(match) > in.Lines {
		match = match[len(match)-in.Lines:]
		f.full++
	}
	return match
}

// read is the root operation of the journal with no root helper: a read with all the lines of
// its range has fewer lines than n (journalReader).
func (f *fakeJournal) read(_ context.Context, since, until int64, n int) (maillogs.Batch, error) {
	lines := f.match(mailJournalIn{Since: since, Until: until, Lines: n})
	return maillogs.Batch{Lines: lines, Start: len(lines) < n}, nil
}

// fakeJournalTime reads a time of journalctl, "@seconds.microseconds".
func fakeJournalTime(s string) int64 {
	sec, us, _ := strings.Cut(strings.TrimPrefix(s, "@"), ".")
	a, _ := strconv.ParseInt(sec, 10, 64)
	b, _ := strconv.ParseInt(us, 10, 64)
	return a*1_000_000 + b
}

// fakeThrottles is a mail server with throttles.
type fakeThrottles struct {
	mu    sync.Mutex
	names map[string]string
	err   error
	calls int
}

func (f *fakeThrottles) Throttles(context.Context) (map[string]string, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.calls++
	return f.names, f.err
}

// sendLimitThrottles are the throttles of the log ../maillogs/testdata/stalwart-1.1.1-send-limits.log.
func sendLimitThrottles() *fakeThrottles {
	return &fakeThrottles{names: map[string]string{
		"jq9ieyy2abab": "Sender IP throttle",
		"jq9ieyy2abqb": "Sender address to recipient throttle",
		"jr3n3g7ycyaa": "cf-send-mailbox-2",
		"jr3oh3jsc7qa": "cf-send-domain-3",
		"jr3uqsuqdpqa": "cf-send-mailbox-2",
		"jr3uqsvcdqaa": "cf-send-domain-5",
	}}
}

// mailCountLines gives the lines of the log with throttles like those of the sending limits
// (maillogs.TestTheCounterCountsTheMailOfEachSender), and between them filler lines of
// connections to port 25: more lines than one read, often with the same time. Line n of the log
// gets the time of its text and n microseconds.
func mailCountLines(t *testing.T) []maillogs.Line {
	t.Helper()
	f, err := os.Open("../maillogs/testdata/stalwart-1.1.1-send-limits.log")
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()
	var lines []maillogs.Line
	s := bufio.NewScanner(f)
	s.Buffer(nil, 1<<20)
	for n := 1; s.Scan(); n++ {
		stamp, _, _ := strings.Cut(s.Text(), " ")
		at, err := time.Parse(time.RFC3339, stamp)
		if err != nil {
			t.Fatal(err)
		}
		lines = append(lines, maillogs.Line{At: at.UnixMicro() + int64(n), Text: s.Text()})
	}
	start := time.Date(2026, 12, 6, 10, 0, 0, 0, time.UTC).UnixMicro()
	for i := range 3 * maillogs.MaxLines {
		// Three lines with each time, in the 89 minutes from 10:00.
		at := start + int64(i/3)*(89*60_000_000/maillogs.MaxLines) + 1000
		text := fmt.Sprintf(`2026-12-06T10:00:00Z INFO SMTP RCPT TO command (smtp.rcpt-to) listenerId = "smtp", localPort = 25, remoteIp = 192.0.2.1, remotePort = %d, to = "r%d@shop.example.com"`, 1000+i%50000, i)
		lines = append(lines, maillogs.Line{At: at, Text: text})
	}
	slices.SortStableFunc(lines, func(a, b maillogs.Line) int { return cmp.Compare(a.At, b.At) })
	return lines
}

// countDeps gives a Deps whose root helper reads the lines of a fakeJournal.
func countDeps(t *testing.T, lines []maillogs.Line) (*Deps, *fakeJournal) {
	t.Helper()
	d := mailDeps(t)
	j := &fakeJournal{Fake: rootOf(d).Run.(*execx.Fake), lines: lines}
	rootOf(d).Run = j
	return d, j
}

func utcAt(h, m, s int) time.Time { return time.Date(2026, 12, 6, h, m, s, 0, time.UTC) }

var wantCounts = []panel.MailSenderCount{
	{Address: "ann@shop.example.com", Hour: utcAt(10, 0, 0), RefusedMailbox: 1, RefusedDomain: 1},
	{Address: "ann@shop.example.com", Hour: utcAt(11, 0, 0), Sent: 2, RefusedMailbox: 1},
	{Address: "bob@shop.example.com", Hour: utcAt(11, 0, 0), Sent: 2, RefusedMailbox: 1},
	{Address: "carl@shop.example.com", Hour: utcAt(11, 0, 0), Sent: 1, RefusedMailbox: 1, RefusedDomain: 1},
}

// webmailQueued is the line of the queue of a message from the webmail to one recipient.
func webmailQueued(t time.Time, sender string) maillogs.Line {
	return maillogs.Line{At: t.UnixMicro(), Text: t.Format(time.RFC3339) + ` INFO Queued message submission for delivery (queue.authenticated-message-queued) queueId = 1, from = "` + sender + `", to = ["x@remote.example.net"], size = 300`}
}

func TestTheCountsOfTheMailReadTheJournalForward(t *testing.T) {
	lines := mailCountLines(t)
	// The last line has the same time as the line before it.
	last := utcAt(11, 29, 0)
	lines = append(lines, webmailQueued(last, "erin@shop.example.com"), webmailQueued(last, "erin@shop.example.com"))
	d, j := countDeps(t, lines)
	m := &d.obs.mail
	throttles := sendLimitThrottles()
	ctx := context.Background()
	read := func(ctx context.Context, since, until int64, n int) (maillogs.Batch, error) {
		return d.mailJournal(ctx, mailJournalIn{Since: since, Until: until, Lines: n})
	}

	got := m.senders(ctx, read, throttles, utcAt(11, 30, 0))
	want := append(slices.Clone(wantCounts), panel.MailSenderCount{Address: "erin@shop.example.com", Hour: utcAt(11, 0, 0), Sent: 2})
	if !slices.Equal(got, want) {
		t.Fatalf("counts:\n%+v\nwant:\n%+v", got, want)
	}
	// The first read starts at the start of the previous UTC hour. A range with more lines than
	// one read is read again in halves.
	if j.reads[0].Since != utcAt(10, 0, 0).UnixMicro() || j.reads[0].Until != utcAt(11, 30, 0).UnixMicro() || j.full == 0 {
		t.Errorf("reads %v, full %d", j.reads, j.full)
	}
	for _, r := range j.reads {
		if r.Lines < 1 || r.Lines > maillogs.MaxLines || r.Since <= 0 || r.Since > r.Until {
			t.Errorf("a read that is not valid: %+v", r)
		}
	}
	if throttles.calls != 1 {
		t.Errorf("reads of the throttles = %d, want 1", throttles.calls)
	}

	// A new line with the time of the last line that the counter read. The next read starts at
	// that time, and the lines that the counter has do not count again.
	j.add(webmailQueued(last, "dora@shop.example.com"), webmailQueued(utcAt(11, 35, 0), "dora@shop.example.com"))
	reads := len(j.reads)
	got = m.senders(ctx, read, throttles, utcAt(11, 40, 0))
	want = append(slices.Clone(wantCounts),
		panel.MailSenderCount{Address: "dora@shop.example.com", Hour: utcAt(11, 0, 0), Sent: 2},
		panel.MailSenderCount{Address: "erin@shop.example.com", Hour: utcAt(11, 0, 0), Sent: 2})
	if !slices.Equal(got, want) {
		t.Fatalf("counts of the second report:\n%+v\nwant:\n%+v", got, want)
	}
	if j.reads[reads].Since != last.UnixMicro() {
		t.Errorf("reads of the second report: %v", j.reads[reads:])
	}

	// In the next hour, the counts are of 11:00 and 12:00.
	j.add(webmailQueued(utcAt(12, 1, 0), "dora@shop.example.com"))
	got = m.senders(ctx, read, throttles, utcAt(12, 2, 0))
	want = append(slices.Clone(want[1:4]),
		panel.MailSenderCount{Address: "dora@shop.example.com", Hour: utcAt(11, 0, 0), Sent: 2},
		panel.MailSenderCount{Address: "erin@shop.example.com", Hour: utcAt(11, 0, 0), Sent: 2},
		panel.MailSenderCount{Address: "dora@shop.example.com", Hour: utcAt(12, 0, 0), Sent: 1})
	if !slices.Equal(got, want) {
		t.Fatalf("counts of the next hour:\n%+v\nwant:\n%+v", got, want)
	}
}

func TestTheCountsAreSentOnlyAfterAFullRead(t *testing.T) {
	d, j := countDeps(t, mailCountLines(t))
	m := &d.obs.mail
	ctx := context.Background()
	// The time limit of the report stops the first report after some reads.
	fail := 3
	read := func(ctx context.Context, since, until int64, n int) (maillogs.Batch, error) {
		if fail == 0 {
			return maillogs.Batch{}, context.DeadlineExceeded
		}
		fail--
		return d.mailJournal(ctx, mailJournalIn{Since: since, Until: until, Lines: n})
	}
	if got := m.senders(ctx, read, sendLimitThrottles(), utcAt(11, 30, 0)); got != nil {
		t.Fatalf("counts before a full read: %+v", got)
	}
	pos := m.pos
	if pos.At <= utcAt(10, 0, 0).UnixMicro() {
		t.Errorf("the first report did not move the place in the journal: %+v", pos)
	}
	// The next report reads the rest from that place, and each line counts once.
	fail = -1
	reads := len(j.reads)
	if got := m.senders(ctx, read, sendLimitThrottles(), utcAt(11, 30, 0)); !slices.Equal(got, wantCounts) {
		t.Fatalf("counts after a full read:\n%+v\nwant:\n%+v", got, wantCounts)
	}
	if j.reads[reads].Since != pos.At {
		t.Errorf("the second report starts at %d, want %d", j.reads[reads].Since, pos.At)
	}
	// A later report that stops early still sends the counts: they are the totals that the
	// agent has.
	fail = 0
	if got := m.senders(ctx, read, sendLimitThrottles(), utcAt(11, 31, 0)); !slices.Equal(got, wantCounts) {
		t.Errorf("counts of a report that stops early: %+v", got)
	}
	// With no counts, the report has an empty list, and JSON has no "senders".
	m2 := &mailCounts{}
	empty := func(context.Context, int64, int64, int) (maillogs.Batch, error) {
		return maillogs.Batch{Start: true}, nil
	}
	if got := m2.senders(ctx, empty, sendLimitThrottles(), utcAt(11, 30, 0)); got == nil || len(got) != 0 {
		t.Errorf("counts with no lines: %#v", got)
	}
}

func TestTheReadOfTheJournalStopsWithManyLinesWithOneTime(t *testing.T) {
	// More lines with one time than one read: the counter reads the newest of them, and goes on
	// after that time.
	one := utcAt(10, 30, 0)
	var lines []maillogs.Line
	for range maillogs.MaxLines + 10 {
		lines = append(lines, webmailQueued(one, "ann@shop.example.com"))
	}
	lines = append(lines, webmailQueued(utcAt(10, 31, 0), "bob@shop.example.com"))
	j := &fakeJournal{lines: lines}
	var m mailCounts
	got := m.senders(context.Background(), j.read, sendLimitThrottles(), utcAt(10, 40, 0))
	want := []panel.MailSenderCount{
		{Address: "ann@shop.example.com", Hour: utcAt(10, 0, 0), Sent: maillogs.MaxLines},
		{Address: "bob@shop.example.com", Hour: utcAt(10, 0, 0), Sent: 1},
	}
	if !slices.Equal(got, want) {
		t.Errorf("counts: %+v", got)
	}
}

func TestTheAgentKeepsTheDescriptionsOfTheThrottles(t *testing.T) {
	var names throttleNames
	f := &fakeThrottles{names: map[string]string{"a": "cf-send-mailbox-2", "b": "Sender IP throttle"}}
	lookup := names.lookup(context.Background(), f)
	for _, c := range []struct {
		id, want string
		calls    int
	}{
		{"a", "cf-send-mailbox-2", 1},
		{"b", "Sender IP throttle", 1},
		// An ID that the agent does not know: at most one read each minute.
		{"c", "", 1},
		{"c", "", 1},
	} {
		if got := lookup(c.id); got != c.want || f.calls != c.calls {
			t.Errorf("%s: %q with %d reads, want %q with %d", c.id, got, f.calls, c.want, c.calls)
		}
	}
	// The mail server removed a and made c. The agent keeps the description of a: the journal
	// still has its lines.
	f.names = map[string]string{"b": "Sender IP throttle", "c": "cf-send-domain-5"}
	names.read = names.read.Add(-throttleEvery)
	if got := lookup("c"); got != "cf-send-domain-5" || f.calls != 2 {
		t.Errorf("c after a minute: %q, %d reads", got, f.calls)
	}
	if got := lookup("a"); got != "cf-send-mailbox-2" || f.calls != 2 {
		t.Errorf("a after it was removed: %q, %d reads", got, f.calls)
	}
	// An error of the mail server gives no description.
	f.err = errors.New("down")
	names.read = names.read.Add(-throttleEvery)
	if got := lookup("d"); got != "" || f.calls != 3 {
		t.Errorf("d with an error: %q, %d reads", got, f.calls)
	}
}

// fakeMailReport is a mail server with one mailbox and the throttles of the sending limits.
func fakeMailReport(w http.ResponseWriter, r *http.Request) {
	var req struct {
		MethodCalls [][]json.RawMessage `json:"methodCalls"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		http.Error(w, err.Error(), http.StatusBadRequest)
		return
	}
	var method string
	_ = json.Unmarshal(req.MethodCalls[0][0], &method)
	var result map[string]any
	switch method {
	case "x:Account/query":
		result = map[string]any{"ids": []string{"a1"}}
	case "x:Account/get":
		result = map[string]any{"list": []any{map[string]any{"id": "a1", "emailAddress": "ann@shop.example.com", "usedDiskQuota": 2048}}}
	case "x:MtaInboundThrottle/get":
		var list []any
		for id, description := range sendLimitThrottles().names {
			list = append(list, map[string]any{"id": id, "description": description})
		}
		result = map[string]any{"list": list}
	default:
		result = map[string]any{"type": "unknownMethod"}
		method = "error"
	}
	_ = json.NewEncoder(w).Encode(map[string]any{"methodResponses": []any{[]any{method, result, "0"}}})
}

func TestTheMailReportHasTheCountsOfEachSender(t *testing.T) {
	now := time.Now().UTC()
	// The log of a message of a mailbox, with a refusal by its sending limit, now.
	session := `listenerId = "submission", localPort = 587, remoteIp = 198.51.100.4, remotePort = 40000`
	var lines []maillogs.Line
	t0 := now.Add(-time.Second)
	for i, text := range []string{
		`INFO Authentication successful (auth.success) ` + session + `, accountName = "ann@shop.example.com", accountId = 7`,
		`INFO SMTP MAIL FROM command (smtp.mail-from) ` + session + `, from = "ann@shop.example.com"`,
		`INFO SMTP RCPT TO command (smtp.rcpt-to) ` + session + `, to = "x@remote.example.net"`,
		`INFO Rate limit exceeded (smtp.rate-limit-exceeded) ` + session + `, name = "MtaInboundThrottle with id jr3uqsuqdpqa", limit = 1, period = 3600000ms`,
		`INFO Rate limit exceeded (smtp.rate-limit-exceeded) ` + session + `, to = "y@remote.example.net"`,
		`INFO Queued message submission for delivery (queue.authenticated-message-queued) ` + session + `, queueId = 1, from = "ann@shop.example.com", to = ["x@remote.example.net"], size = 200`,
	} {
		lines = append(lines, maillogs.Line{At: t0.UnixMicro() + int64(i), Text: t0.Format(time.RFC3339) + " " + text})
	}
	d, j := countDeps(t, lines)
	ctx := context.Background()
	if _, err := d.prepareMail(ctx, mailHost); err != nil {
		t.Fatal(err)
	}
	srv := httptest.NewServer(http.HandlerFunc(fakeMailReport))
	defer srv.Close()
	both(d, func(d *Deps) { d.MailURL = srv.URL })
	j.Rules = append(j.Rules, execx.Rule{Prefix: "systemctl --user --machine=" + host.MailUser + "@ is-active " + mailService, Output: "active\n"})
	r := d.mailReport(ctx)
	want := []panel.MailSenderCount{{Address: "ann@shop.example.com", Hour: t0.Truncate(time.Hour), Sent: 1, RefusedMailbox: 1}}
	if r == nil || r.State != "running" || !slices.Equal(r.Senders, want) {
		t.Fatalf("report = %+v, want the counts %+v", r, want)
	}
	if !slices.Equal(r.Mailboxes, []panel.MailboxUse{{Address: "ann@shop.example.com", UsedBytes: 2048}}) {
		t.Errorf("mailboxes = %+v", r.Mailboxes)
	}
}

func TestTheDeliveryLogTellsWhichSendingLimitRefused(t *testing.T) {
	d := mailDeps(t)
	f := rootOf(d).Run.(*execx.Fake)
	ctx := context.Background()
	if _, err := d.prepareMail(ctx, mailHost); err != nil {
		t.Fatal(err)
	}
	srv := httptest.NewServer(http.HandlerFunc(fakeMailReport))
	defer srv.Close()
	both(d, func(d *Deps) { d.MailURL = srv.URL })
	f.Rules = []execx.Rule{{Prefix: "journalctl ", Output: journalOutput(t, "../maillogs/testdata/stalwart-1.1.1-send-limits.log")}}
	res, err := d.SearchMailLogs(ctx, &agentv1.SearchMailLogsRequest{AllDomains: true, Statuses: []string{maillogs.Refused}})
	if err != nil {
		t.Fatal(err)
	}
	var got []string
	for _, e := range res.GetEntries() {
		got = append(got, e.GetDetail())
	}
	want := []string{
		"Sending limit of the mailbox: 2 emails each hour",
		"Sending limit of the domain: 5 emails each hour",
		"Sending limit of the mailbox: 2 emails each hour",
		"Sending limit of the mailbox: 2 emails each hour",
		"Rate limit: 5 each second",
		"Rate limit: 5 each second",
		"Rate limit: 5 each second",
		"Sending limit of the domain: 3 emails each hour",
		"Sending limit of the mailbox: 2 emails each hour",
	}
	if !slices.Equal(got, want) {
		t.Errorf("details:\n%q\nwant\n%q", got, want)
	}
}
