package maillogs

import (
	"context"
	"fmt"
	"slices"
	"strings"
	"testing"
	"time"
)

// sendLimitThrottles are the descriptions of the throttles of
// testdata/stalwart-1.1.1-send-limits.log.
var sendLimitThrottles = map[string]string{
	"jq9ieyy2abab": "Sender IP throttle",
	"jr3n3g7ycyaa": "cf-send-mailbox-2",
	"jr3oh3jsc7qa": "cf-send-domain-3",
	"jr3uqsuqdpqa": "cf-send-mailbox-2",
	"jr3uqsvcdqaa": "cf-send-domain-5",
}

func sendLimitThrottle(id string) string { return sendLimitThrottles[id] }

// sendLimitEntries are the entries of testdata/stalwart-1.1.1-send-limits.log, the log of a real
// Stalwart 1.1.1 with throttles like those of the sending limits: the throttle of each mailbox
// of shop.example.com (2 recipients each hour) before the throttle of the domain (5 recipients
// each hour). It has, in sequence:
//
//   - a refusal at MAIL FROM of a mailbox, and of a message from the webmail (JMAP);
//   - three refusals at the start of a connection by the default throttle of each IP address;
//   - a message of ann@shop.example.com with two accepted recipients and one recipient that
//     the mailbox limit refused;
//   - a message of bob@shop.example.com to the mailing list team@shop.example.com;
//   - a message of bob@shop.example.com with one recipient that the mailbox limit refused;
//   - a message from a different mail server;
//   - two messages of carl@shop.example.com from the webmail: one to the mailing list with a
//     recipient that the domain limit refused, and one with its only recipient refused by the
//     mailbox limit.
var sendLimitEntries = []string{
	"refused smtp.rate-limit-exceeded ann@shop.example.com →  [ann@shop.example.com] (127.0.0.1): Sending limit of the mailbox: 2 emails each hour",
	"refused smtp.rate-limit-exceeded ann@shop.example.com → : Sending limit of the domain: 3 emails each hour",
	"refused smtp.rate-limit-exceeded  →  (127.0.0.1): Rate limit: 5 each second",
	"refused smtp.rate-limit-exceeded  →  (127.0.0.1): Rate limit: 5 each second",
	"refused smtp.rate-limit-exceeded  →  (127.0.0.1): Rate limit: 5 each second",
	"refused smtp.rate-limit-exceeded ann@shop.example.com → r3@remote.example.net [ann@shop.example.com] (127.0.0.1): Sending limit of the mailbox: 2 emails each hour",
	"accepted queue.authenticated-message-queued ann@shop.example.com → r1@remote.example.net,r2@remote.example.net [ann@shop.example.com] (127.0.0.1): Queued message submission for delivery",
	"bounced delivery.dsn-perm-fail ann@shop.example.com → r1@remote.example.net (remote.example.net): DNS lookup failed: no MX record found.",
	"bounced delivery.dsn-perm-fail ann@shop.example.com → r2@remote.example.net (remote.example.net): DNS lookup failed: no MX record found.",
	"delivered message-ingest.ham  → ann@shop.example.com: Message ingested",
	"accepted queue.authenticated-message-queued bob@shop.example.com → team@shop.example.com [bob@shop.example.com] (127.0.0.1): Queued message submission for delivery",
	"delivered message-ingest.ham bob@shop.example.com → ann@shop.example.com,carl@shop.example.com: Message ingested",
	"delivered message-ingest.ham bob@shop.example.com → ann@shop.example.com,carl@shop.example.com: Message ingested",
	"refused smtp.rate-limit-exceeded bob@shop.example.com → r8@remote.example.net [bob@shop.example.com] (127.0.0.1): Sending limit of the mailbox: 2 emails each hour",
	"accepted queue.authenticated-message-queued bob@shop.example.com → r7@remote.example.net [bob@shop.example.com] (127.0.0.1): Queued message submission for delivery",
	"bounced delivery.dsn-perm-fail bob@shop.example.com → r7@remote.example.net (remote.example.net): DNS lookup failed: no MX record found.",
	"delivered message-ingest.ham  → bob@shop.example.com: Message ingested",
	"accepted queue.message-queued news@sender.example.org → ann@shop.example.com (127.0.0.1): Queued message for delivery",
	"junk message-ingest.spam news@sender.example.org → ann@shop.example.com: Possible spam message ingested",
	"refused smtp.rate-limit-exceeded carl@shop.example.com → r4@remote.example.net: Sending limit of the domain: 5 emails each hour",
	"accepted queue.authenticated-message-queued carl@shop.example.com → team@shop.example.com: Queued message submission for delivery",
	"delivered message-ingest.ham carl@shop.example.com → ann@shop.example.com,carl@shop.example.com: Message ingested",
	"delivered message-ingest.ham carl@shop.example.com → ann@shop.example.com,carl@shop.example.com: Message ingested",
	"refused smtp.rate-limit-exceeded carl@shop.example.com → r5@remote.example.net: Sending limit of the mailbox: 2 emails each hour",
}

// build gives the entries of the lines of a log, and the entries of Flush at the end.
func build(t *testing.T, b *Builder, lines []Line) []Entry {
	t.Helper()
	var out []Entry
	for i, l := range lines {
		e, ok := Parse(l.Text)
		if !ok {
			t.Fatalf("line %d does not parse: %q", i+1, l.Text)
		}
		out = append(out, b.Add(time.UnixMicro(l.At), e)...)
	}
	return append(out, b.Flush()...)
}

func showAll(entries []Entry) []string {
	var out []string
	for _, e := range entries {
		out = append(out, show(e))
	}
	return out
}

func TestTheBuilderGivesOneEntryForEachRefusalOfAThrottle(t *testing.T) {
	b := Builder{Throttle: sendLimitThrottle}
	entries := build(t, &b, readLog(t, "testdata/stalwart-1.1.1-send-limits.log"))
	if got := showAll(entries); !slices.Equal(got, sendLimitEntries) {
		t.Fatalf("entries:\n%s\nwant:\n%s", strings.Join(got, "\n"), strings.Join(sendLimitEntries, "\n"))
	}
	// The entry of a refusal has the time of its second line. The client sent only the refused
	// recipient for it.
	refused := entries[5]
	if want := time.Date(2026, 12, 6, 11, 28, 15, 0, time.UTC).UnixMicro() + 21; refused.At.UnixMicro() != want {
		t.Errorf("at = %v, want the time of line 21", refused.At)
	}
	if !refused.known || !slices.Equal(refused.addressed, []string{"r3@remote.example.net"}) || !refused.client {
		t.Errorf("refused recipient: %+v", refused)
	}

	// With no description of the throttles, each refusal has the numbers of its throttle.
	entries = build(t, &Builder{}, readLog(t, "testdata/stalwart-1.1.1-send-limits.log"))
	var details []string
	for _, e := range entries {
		if e.Event == "smtp.rate-limit-exceeded" {
			details = append(details, e.Detail)
		}
	}
	want := []string{"Rate limit: 2 each hour", "Rate limit: 3 each hour", "Rate limit: 5 each second", "Rate limit: 5 each second", "Rate limit: 5 each second", "Rate limit: 2 each hour", "Rate limit: 2 each hour", "Rate limit: 5 each hour", "Rate limit: 2 each hour"}
	if !slices.Equal(details, want) {
		t.Errorf("details with no descriptions:\n%q\nwant\n%q", details, want)
	}
}

func TestEachThrottleOfTheSendingLimitsHasItsText(t *testing.T) {
	line := `2026-12-06T11:28:15Z INFO Rate limit exceeded (smtp.rate-limit-exceeded) listenerId = "submission", localPort = 2587, remoteIp = 127.0.0.1, remotePort = 51508, name = "MtaInboundThrottle with id %s", limit = 200, period = %s`
	for _, c := range []struct {
		id, period, want string
	}{
		{"m", "3600000ms", "Sending limit of the mailbox: 200 emails each hour"},
		{"d", "3600000ms", "Sending limit of the domain: 200 emails each hour"},
		{"s", "3600000ms", "Sending limit of the server: 200 emails each hour"},
		{"x", "3600000ms", "Rate limit: 200 each hour"},
		{"unknown", "3600000ms", "Rate limit: 200 each hour"},
		{"m", "60000ms", "Sending limit of the mailbox: 200 emails each minute"},
		{"x", "7200000ms", "Rate limit: 200 each 2 hours"},
		{"x", "86400000ms", "Rate limit: 200 each day"},
		{"x", "1500ms", "Rate limit: 200 each 1.5s"},
		{"x", "soon", "Rate limit: 200"},
	} {
		e, ok := Parse(fmt.Sprintf(line, c.id, c.period))
		if !ok {
			t.Fatal("no event")
		}
		names := map[string]string{"m": SendMailboxThrottle + "200", "d": SendDomainThrottle + "200", "s": SendServerThrottle, "x": "cf-other"}
		if got := limitDetail(e, func(id string) string { return names[id] }); got != c.want {
			t.Errorf("%s, %s: %q, want %q", c.id, c.period, got, c.want)
		}
	}
	// An outbound throttle delays the message in the queue.
	e, _ := Parse(`2026-12-06T10:34:53Z INFO Rate limit exceeded (queue.rate-limit-exceeded) queueId = 344506065450257920, queueName = "local", from = "ann@shop.example.com", to = ["bob@shop.example.com"], size = 218, total = 1, name = "MtaOutboundThrottle with id jr3omscoc9qa", limit = 1, period = 3600000ms`)
	if got, _ := one(t, (&Builder{}).Add(e.At, e)); show(got) != "deferred queue.rate-limit-exceeded ann@shop.example.com → bob@shop.example.com: Rate limit: 1 each hour" {
		t.Errorf("outbound throttle: %q", show(got))
	}
}

func TestAFirstLineWithNoSecondLineGivesItsOwnEntry(t *testing.T) {
	at := time.Date(2026, 12, 6, 11, 0, 0, 0, time.UTC)
	event := func(name string, port int, keys string) Event {
		line := fmt.Sprintf(`2026-12-06T11:00:00Z INFO Text (%s) listenerId = "submission", remoteIp = 192.0.2.7, remotePort = %d`, name, port)
		if port == 0 {
			// A step of a message from the webmail has no connection.
			line = fmt.Sprintf(`2026-12-06T11:00:00Z INFO Text (%s) %s`, name, keys)
		} else if keys != "" {
			line += ", " + keys
		}
		e, ok := Parse(line)
		if !ok {
			t.Fatalf("no event: %s", line)
		}
		return e
	}
	const first = `name = "MtaInboundThrottle with id m", limit = 2, period = 3600000ms`
	const other = `name = "MtaInboundThrottle with id x", limit = 9, period = 1000ms`
	b := Builder{Throttle: func(id string) string { return map[string]string{"m": "cf-send-mailbox-2"}[id] }}
	steps := []struct {
		e    Event
		want []string
	}{
		{e: event("auth.success", 1000, `accountName = "ann@shop.example.com"`)},
		{e: event("smtp.mail-from", 1000, `from = "ann@shop.example.com"`)},
		{e: event("smtp.rcpt-to", 1000, `to = "r1@remote.example.net"`)},
		{e: event("smtp.rate-limit-exceeded", 1000, first)},
		// A line of a different connection does not end the refusal.
		{e: event("smtp.ehlo", 2000, `domain = "mx.example"`)},
		{e: event("smtp.rate-limit-exceeded", 1000, `to = "r2@remote.example.net"`), want: []string{"refused smtp.rate-limit-exceeded ann@shop.example.com → r2@remote.example.net [ann@shop.example.com] (192.0.2.7): Sending limit of the mailbox: 2 emails each hour"}},
		// A first line that a different event follows.
		{e: event("smtp.rate-limit-exceeded", 1000, first)},
		{e: event("smtp.rset", 1000, ``), want: []string{"refused smtp.rate-limit-exceeded ann@shop.example.com →  [ann@shop.example.com] (192.0.2.7): Sending limit of the mailbox: 2 emails each hour"}},
		{e: event("smtp.rate-limit-exceeded", 1000, first)},
		{e: event("smtp.rate-limit-exceeded", 1000, other), want: []string{"refused smtp.rate-limit-exceeded  →  [ann@shop.example.com] (192.0.2.7): Sending limit of the mailbox: 2 emails each hour"}},
		{e: event("smtp.rate-limit-exceeded", 1000, `from = "Ann@Shop.example.com"`), want: []string{"refused smtp.rate-limit-exceeded ann@shop.example.com →  [ann@shop.example.com] (192.0.2.7): Rate limit: 9 each second"}},
		// A second line with no first line.
		{e: event("smtp.rate-limit-exceeded", 1000, `to = "r3@remote.example.net"`), want: []string{"refused smtp.rate-limit-exceeded  → r3@remote.example.net [ann@shop.example.com] (192.0.2.7): Text"}},
		// The start of a connection: there is no second line.
		{e: event("smtp.rate-limit-exceeded", 3000, other), want: []string{"refused smtp.rate-limit-exceeded  →  (192.0.2.7): Rate limit: 9 each second"}},
		// The webmail: the refusal at RCPT TO has the sender of the last MAIL FROM, and a
		// different SMTP event ends a first line.
		{e: event("smtp.mail-from", 0, `from = "carl@shop.example.com"`)},
		{e: event("smtp.rate-limit-exceeded", 0, first)},
		{e: event("smtp.rate-limit-exceeded", 4000, other), want: []string{"refused smtp.rate-limit-exceeded  →  (192.0.2.7): Rate limit: 9 each second"}},
		{e: event("smtp.rate-limit-exceeded", 0, `to = "r4@remote.example.net"`), want: []string{"refused smtp.rate-limit-exceeded carl@shop.example.com → r4@remote.example.net: Sending limit of the mailbox: 2 emails each hour"}},
		{e: event("smtp.rate-limit-exceeded", 0, first)},
		{e: event("smtp.dkim-fail", 0, `strict = false`), want: []string{"refused smtp.rate-limit-exceeded carl@shop.example.com → : Sending limit of the mailbox: 2 emails each hour"}},
		// A delivery from the queue is not a step of the webmail.
		{e: event("smtp.rate-limit-exceeded", 0, first)},
		{e: event("delivery.completed", 0, `queueId = 1, from = "carl@shop.example.com", to = ["r4@remote.example.net"]`)},
		{e: event("smtp.rate-limit-exceeded", 1000, first)},
	}
	// The input starts a minute before the steps, so no message from the webmail is open at
	// the steps (overlap).
	if got := b.Add(at.Add(-time.Minute), event("smtp.ehlo", 9000, `domain = "mx.example"`)); len(got) != 0 {
		t.Fatalf("entries of EHLO: %v", got)
	}
	for i, s := range steps {
		if got := showAll(b.Add(at, s.e)); !slices.Equal(got, s.want) {
			t.Errorf("step %d (%s): got %q, want %q", i, s.e.Name, got, s.want)
		}
	}
	// At the end of the input, Flush gives the first lines that wait, the oldest first.
	got := showAll(b.Flush())
	want := []string{
		"refused smtp.rate-limit-exceeded carl@shop.example.com → : Sending limit of the mailbox: 2 emails each hour",
		"refused smtp.rate-limit-exceeded  →  [ann@shop.example.com] (192.0.2.7): Sending limit of the mailbox: 2 emails each hour",
	}
	slices.Sort(got)
	slices.Sort(want)
	if !slices.Equal(got, want) || len(b.Flush()) != 0 {
		t.Errorf("flush: %q, want %q", got, want)
	}
}

func TestSearchGivesEachRefusalOfAThrottleOnce(t *testing.T) {
	j := &journal{lines: readLog(t, "testdata/stalwart-1.1.1-send-limits.log")}
	ctx := context.Background()
	// Pages of each size: a page can end between the two lines of a refusal.
	for limit := 1; limit <= 4; limit++ {
		q := all()
		q.Limit, q.Throttle = limit, sendLimitThrottle
		var got []Found
		var c Cursor
		for pages := 0; ; pages++ {
			if pages > len(sendLimitEntries) {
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
		if !slices.Equal(shows(got), reversed(sendLimitEntries)) {
			t.Errorf("limit %d:\n%s", limit, strings.Join(shows(got), "\n"))
		}
	}
	// The owner of the domain sees the refusals of its mailboxes, also from the webmail.
	q := &Query{Domains: []string{"shop.example.com"}, Statuses: []string{Refused}, Limit: 100, Throttle: sendLimitThrottle}
	res, err := Search(ctx, j.read, q, Cursor{})
	if err != nil {
		t.Fatal(err)
	}
	want := []string{
		"refused smtp.rate-limit-exceeded carl@shop.example.com → r5@remote.example.net: Sending limit of the mailbox: 2 emails each hour",
		"refused smtp.rate-limit-exceeded carl@shop.example.com → r4@remote.example.net: Sending limit of the domain: 5 emails each hour",
		"refused smtp.rate-limit-exceeded bob@shop.example.com → r8@remote.example.net [bob@shop.example.com] (127.0.0.1): Sending limit of the mailbox: 2 emails each hour",
		"refused smtp.rate-limit-exceeded ann@shop.example.com → r3@remote.example.net [ann@shop.example.com] (127.0.0.1): Sending limit of the mailbox: 2 emails each hour",
		"refused smtp.rate-limit-exceeded ann@shop.example.com → : Sending limit of the domain: 3 emails each hour",
		"refused smtp.rate-limit-exceeded ann@shop.example.com →  [ann@shop.example.com] (127.0.0.1): Sending limit of the mailbox: 2 emails each hour",
	}
	if got := shows(res.Entries); !slices.Equal(got, want) {
		t.Errorf("entries of the owner:\n%s", strings.Join(got, "\n"))
	}
}

func TestSearchKeepsTheEntriesOfOneLineOnOnePage(t *testing.T) {
	// The first line of a refusal has no second line. The line of the queue of the same
	// connection gives two entries: the refusal, and the message.
	session := `listenerId = "submission", localPort = 2587, remoteIp = 127.0.0.1, remotePort = 51508`
	lines := linesOf(t, []string{
		`2026-12-06T11:28:14Z INFO Queued message for delivery (queue.message-queued) listenerId = "smtp", localPort = 2025, remoteIp = 127.0.0.1, remotePort = 40730, queueId = 1, from = "news@sender.example.org", to = ["ann@shop.example.com"], size = 1517`,
		`2026-12-06T11:28:15Z INFO Authentication successful (auth.success) ` + session + `, accountName = "ann@shop.example.com", accountId = 133`,
		`2026-12-06T11:28:15Z INFO SMTP MAIL FROM command (smtp.mail-from) ` + session + `, from = "ann@shop.example.com"`,
		`2026-12-06T11:28:15Z INFO SMTP RCPT TO command (smtp.rcpt-to) ` + session + `, to = "r1@remote.example.net"`,
		`2026-12-06T11:28:15Z INFO Rate limit exceeded (smtp.rate-limit-exceeded) ` + session + `, name = "MtaInboundThrottle with id jr3uqsuqdpqa", limit = 2, period = 3600000ms`,
		`2026-12-06T11:28:16Z INFO Queued message submission for delivery (queue.authenticated-message-queued) ` + session + `, queueId = 2, from = "ann@shop.example.com", to = ["r1@remote.example.net"], size = 157`,
	})
	want := []string{
		"accepted queue.authenticated-message-queued ann@shop.example.com → r1@remote.example.net [ann@shop.example.com] (127.0.0.1): Queued message submission for delivery",
		"refused smtp.rate-limit-exceeded ann@shop.example.com →  [ann@shop.example.com] (127.0.0.1): Sending limit of the mailbox: 2 emails each hour",
		"accepted queue.message-queued news@sender.example.org → ann@shop.example.com (127.0.0.1): Queued message for delivery",
	}
	j := &journal{lines: lines}
	for limit := 1; limit <= 3; limit++ {
		q := all()
		q.Limit, q.Throttle = limit, sendLimitThrottle
		var got []Found
		var c Cursor
		for pages := 0; ; pages++ {
			if pages > len(want) {
				t.Fatal("the pages do not stop")
			}
			res, err := Search(context.Background(), j.read, q, c)
			if err != nil {
				t.Fatal(err)
			}
			if pages == 0 && limit == 1 {
				// The page has the two entries of the last line, and the next page starts
				// before that line.
				if len(res.Entries) != 2 || res.Next != res.Entries[1].Cursor || res.Entries[0].Cursor != res.Entries[1].Cursor {
					t.Errorf("first page: %+v", res)
				}
				if !res.ReadBackTo.Equal(time.UnixMicro(lines[5].At)) {
					t.Errorf("readBackTo = %v, want the time of the last line", res.ReadBackTo)
				}
			}
			got = append(got, res.Entries...)
			if res.Next == "" {
				break
			}
			c, _ = DecodeCursor(res.Next)
		}
		if !slices.Equal(shows(got), want) {
			t.Errorf("limit %d:\n%s", limit, strings.Join(shows(got), "\n"))
		}
	}
}
