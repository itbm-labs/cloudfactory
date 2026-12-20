package maillogs

import (
	"slices"
	"strings"
	"testing"
	"time"
)

// mixedWebmail are two messages from the webmail at the same time: one of carl@shop.example.com,
// and one of dora@other.example.org, a mailbox of a different customer. The lines of carl are
// the real lines of the webmail of testdata/stalwart-1.1.1-send-limits.log (line 43 and lines 77
// to 89). The test adds the lines of the message of dora between them, and two lines at the end.
// Carl sends to the mailing list team@shop.example.com, and the limit of the domain refuses
// r4@remote.example.net. Dora sends to secret@remote.example.net, and her message is in the
// queue first. After the two lines of the queue, carl sends again, alone: the limit of the
// mailbox refuses r5@remote.example.net. In the real log that message had no other recipient;
// the test adds an accepted recipient and its line of the queue.
var mixedWebmail = []string{
	`2026-12-06T11:28:17Z INFO Authentication successful (auth.success) listenerId = "http", localPort = 8080, remoteIp = 127.0.0.1, remotePort = 53032, accountName = "carl@shop.example.com", accountId = 135`,
	`2026-12-06T11:28:54Z INFO SMTP MAIL FROM command (smtp.mail-from) from = "carl@shop.example.com"`,
	`2026-12-06T11:28:54Z INFO SMTP MAIL FROM command (smtp.mail-from) from = "dora@other.example.org"`,
	`2026-12-06T11:28:54Z INFO SMTP RCPT TO command (smtp.rcpt-to) to = "team@shop.example.com"`,
	`2026-12-06T11:28:54Z INFO SMTP RCPT TO command (smtp.rcpt-to) to = "secret@remote.example.net"`,
	`2026-12-06T11:28:54Z INFO Rate limit exceeded (smtp.rate-limit-exceeded) name = "MtaInboundThrottle with id jr3uqsvcdqaa", limit = 5, period = 3600000ms`,
	`2026-12-06T11:28:54Z INFO Rate limit exceeded (smtp.rate-limit-exceeded) to = "r4@remote.example.net"`,
	`2026-12-06T11:28:54Z INFO DKIM verification failed (smtp.dkim-fail) strict = false, result = [], elapsed = 0ms`,
	`2026-12-06T11:28:54Z INFO Queued message submission for delivery (queue.authenticated-message-queued) queueId = 344512863527859200, from = "dora@other.example.org", to = ["secret@remote.example.net"], size = 342, nextRetry = 2026-12-06T11:28:54Z, nextDsn = 2026-12-07T11:28:54Z, expires = 2026-12-09T11:28:54Z`,
	`2026-12-06T11:28:54Z INFO DKIM verification failed (smtp.dkim-fail) strict = false, result = [], elapsed = 0ms`,
	`2026-12-06T11:28:54Z INFO Queued message submission for delivery (queue.authenticated-message-queued) queueId = 344512863525762048, from = "carl@shop.example.com", to = ["ann@shop.example.com", "carl@shop.example.com"], size = 375, nextRetry = 2026-12-06T11:28:54Z, nextDsn = 2026-12-07T11:28:54Z, expires = 2026-12-09T11:28:54Z`,
	`2026-12-06T11:28:54Z INFO Message ingested (message-ingest.ham) queueId = 344512863525762048, queueName = "local", from = "carl@shop.example.com", to = ["ann@shop.example.com", "carl@shop.example.com"], total = 2, accountId = 133, documentId = 4, mailboxId = [0], changeId = 4, size = 375, elapsed = 0ms`,
	`2026-12-06T11:28:54Z INFO Message delivered (delivery.delivered) queueId = 344512863527859200, queueName = "remote", from = "dora@other.example.org", size = 342, total = 1, hostname = "mx.remote.example.net", to = "secret@remote.example.net", code = 250, details = "Ok: queued as FAKE123", elapsed = 0ms`,
	`2026-12-06T11:28:55Z INFO SMTP MAIL FROM command (smtp.mail-from) from = "carl@shop.example.com"`,
	`2026-12-06T11:28:55Z INFO SMTP RCPT TO command (smtp.rcpt-to) to = "team@shop.example.com"`,
	`2026-12-06T11:28:55Z INFO Rate limit exceeded (smtp.rate-limit-exceeded) name = "MtaInboundThrottle with id jr3uqsuqdpqa", limit = 2, period = 3600000ms`,
	`2026-12-06T11:28:55Z INFO Rate limit exceeded (smtp.rate-limit-exceeded) to = "r5@remote.example.net"`,
	`2026-12-06T11:28:55Z INFO DKIM verification failed (smtp.dkim-fail) strict = false, result = [], elapsed = 0ms`,
	`2026-12-06T11:28:55Z INFO Queued message submission for delivery (queue.authenticated-message-queued) queueId = 344512867720069120, from = "carl@shop.example.com", to = ["ann@shop.example.com", "carl@shop.example.com"], size = 375, nextRetry = 2026-12-06T11:28:55Z, nextDsn = 2026-12-07T11:28:55Z, expires = 2026-12-09T11:28:55Z`,
}

// linesOf gives the lines of texts. Line n gets the time of its text and n microseconds.
func linesOf(t *testing.T, texts []string) []Line {
	t.Helper()
	var lines []Line
	for n, text := range texts {
		stamp, _, _ := strings.Cut(text, " ")
		at, err := time.Parse(time.RFC3339, stamp)
		if err != nil {
			t.Fatal(err)
		}
		lines = append(lines, Line{At: at.UnixMicro() + int64(n+1), Text: text})
	}
	return lines
}

func TestTheWebmailLinesOfTwoMessagesAtTheSameTimeDoNotMix(t *testing.T) {
	b := Builder{Throttle: sendLimitThrottle}
	entries := build(t, &b, linesOf(t, mixedWebmail))
	// While the lines mix, the entry of the queue has the recipients of its own line, and the
	// refusal at RCPT TO has no sender. When the two messages are in the queue, the lines do
	// not mix again.
	want := []string{
		"refused smtp.rate-limit-exceeded  → r4@remote.example.net: Sending limit of the domain: 5 emails each hour",
		"accepted queue.authenticated-message-queued dora@other.example.org → secret@remote.example.net: Queued message submission for delivery",
		"accepted queue.authenticated-message-queued carl@shop.example.com → ann@shop.example.com,carl@shop.example.com: Queued message submission for delivery",
		"delivered message-ingest.ham carl@shop.example.com → ann@shop.example.com,carl@shop.example.com: Message ingested",
		"delivered delivery.delivered dora@other.example.org → secret@remote.example.net (mx.remote.example.net) 250: Ok: queued as FAKE123",
		"refused smtp.rate-limit-exceeded carl@shop.example.com → r5@remote.example.net: Sending limit of the mailbox: 2 emails each hour",
		"accepted queue.authenticated-message-queued carl@shop.example.com → team@shop.example.com: Queued message submission for delivery",
	}
	if got := showAll(entries); !slices.Equal(got, want) {
		t.Fatalf("entries:\n%s\nwant:\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
	// The Builder keeps no addresses of RCPT TO for the two messages that mixed.
	for _, i := range []int{1, 2, 3, 4} {
		if entries[i].known {
			t.Errorf("entry %d has the addresses of RCPT TO: %+v", i, entries[i])
		}
	}
	if _, ok := b.queued["344512863527859200"]; ok || !entries[6].known {
		t.Errorf("queued %v, last entry %+v", b.queued, entries[6])
	}

	// Each customer sees only the mail of its own mailbox.
	for _, c := range []struct {
		domain string
		want   []string
	}{
		{"shop.example.com", []string{
			"accepted queue.authenticated-message-queued carl@shop.example.com → ann@shop.example.com,carl@shop.example.com: Queued message submission for delivery",
			"delivered message-ingest.ham carl@shop.example.com → ann@shop.example.com,carl@shop.example.com: Message ingested",
			"refused smtp.rate-limit-exceeded carl@shop.example.com → r5@remote.example.net: Sending limit of the mailbox: 2 emails each hour",
			"accepted queue.authenticated-message-queued carl@shop.example.com → team@shop.example.com: Queued message submission for delivery",
		}},
		{"other.example.org", []string{
			"accepted queue.authenticated-message-queued dora@other.example.org → secret@remote.example.net: Queued message submission for delivery",
			"delivered delivery.delivered dora@other.example.org → secret@remote.example.net (mx.remote.example.net) 250: Ok: queued as FAKE123",
		}},
	} {
		q := &Query{Domains: []string{c.domain}}
		var got []string
		for _, e := range entries {
			if e, ok := q.Visible(e); ok {
				got = append(got, show(e))
			}
		}
		if !slices.Equal(got, c.want) {
			t.Errorf("entries of %s:\n%s", c.domain, strings.Join(got, "\n"))
		}
	}

	// The Counter counts the recipients of the lines of the queue of the two messages, and the
	// refusal at RCPT TO counts for no sender.
	got := countAll(t, &Counter{Throttle: sendLimitThrottle}, linesOf(t, mixedWebmail), hour(11))
	wantCounts := []SenderCount{
		{Address: "carl@shop.example.com", Hour: hour(11), Count: Count{Sent: 3, RefusedMailbox: 1}},
		{Address: "dora@other.example.org", Hour: hour(11), Count: Count{Sent: 1}},
	}
	if !slices.Equal(got, wantCounts) {
		t.Errorf("counts:\n%+v\nwant:\n%+v", got, wantCounts)
	}
}

func TestAMessageFromTheWebmailIsOpenForAtMostWebmailAge(t *testing.T) {
	at := time.Date(2026, 12, 6, 11, 0, 0, 0, time.UTC)
	var o overlap
	// A message can be open at the first line of the input.
	o.see(at)
	o.mailFrom(at)
	if !o.mixed {
		t.Fatal("a MAIL FROM line at the start of the input does not mix")
	}
	// A refused message has no line of the queue: it ends after webmailAge.
	o.see(at.Add(webmailAge))
	if o.mixed || len(o.open) != 0 {
		t.Fatalf("after webmailAge: %+v", o)
	}
	o.see(at.Add(webmailAge))
	o.mailFrom(at.Add(webmailAge))
	if o.mixed {
		t.Fatal("one open message mixes")
	}
	o.see(at.Add(webmailAge + time.Second))
	o.mailFrom(at.Add(webmailAge + time.Second))
	if !o.mixed {
		t.Fatal("two open messages do not mix")
	}
	// The lines mix until the last open message ends.
	o.see(at.Add(webmailAge + 2*time.Second))
	o.queued()
	if !o.mixed {
		t.Fatal("the lines do not mix while a message is open")
	}
	o.see(at.Add(webmailAge + 3*time.Second))
	o.queued()
	if o.mixed || len(o.open) != 0 {
		t.Fatalf("after the two lines of the queue: %+v", o)
	}
	// A line of the queue with no open message does nothing.
	o.queued()
	if o.mixed || len(o.open) != 0 {
		t.Fatalf("a line of the queue with no open message: %+v", o)
	}
	// The overlap keeps at most maxOpen open messages.
	for range maxOpen + 10 {
		o.mailFrom(at.Add(time.Minute))
	}
	if len(o.open) != maxOpen || !o.mixed {
		t.Errorf("open = %d, mixed %v", len(o.open), o.mixed)
	}

	// A message from the webmail that the mail server sends for longer than webmailAge: its
	// line of the queue has a different sender than the last MAIL FROM line, and the entry has
	// the recipients of its own line.
	b := Builder{}
	entries := build(t, &b, linesOf(t, []string{
		`2026-12-06T11:00:00Z INFO SMTP MAIL FROM command (smtp.mail-from) from = "dora@other.example.org"`,
		`2026-12-06T11:01:00Z INFO SMTP MAIL FROM command (smtp.mail-from) from = "carl@shop.example.com"`,
		`2026-12-06T11:01:00Z INFO SMTP RCPT TO command (smtp.rcpt-to) to = "team@shop.example.com"`,
		`2026-12-06T11:01:00Z INFO Queued message submission for delivery (queue.authenticated-message-queued) queueId = 1, from = "dora@other.example.org", to = ["secret@remote.example.net"], size = 342`,
	}))
	if len(entries) != 1 || entries[0].known || !slices.Equal(entries[0].Recipients, []string{"secret@remote.example.net"}) {
		t.Errorf("entries: %+v", entries)
	}
}
