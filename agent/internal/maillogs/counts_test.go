package maillogs

import (
	"fmt"
	"slices"
	"testing"
	"time"
)

// countAll gives the counts of the lines of a log at the time now.
func countAll(t *testing.T, c *Counter, lines []Line, now time.Time) []SenderCount {
	t.Helper()
	for i, l := range lines {
		e, ok := Parse(l.Text)
		if !ok {
			t.Fatalf("line %d does not parse: %q", i+1, l.Text)
		}
		c.Add(time.UnixMicro(l.At), e)
	}
	return c.Counts(now)
}

func hour(h int) time.Time { return time.Date(2026, 12, 6, h, 0, 0, 0, time.UTC) }

func TestTheCounterCountsTheMailOfEachSender(t *testing.T) {
	lines := readLog(t, "testdata/stalwart-1.1.1-send-limits.log")
	c := &Counter{Throttle: sendLimitThrottle}
	got := countAll(t, c, lines, hour(11).Add(30*time.Minute))
	// Each accepted recipient counts once, also the mailing list team@shop.example.com with
	// two members. Each recipient that a sending limit refused counts once, for the limit of
	// the mailbox or of the domain: the refusals at the start of a connection have no sender.
	// The webmail (carl@shop.example.com) counts by the sender of the message. The message
	// from a different mail server does not count.
	want := []SenderCount{
		{Address: "ann@shop.example.com", Hour: hour(10), Count: Count{RefusedMailbox: 1, RefusedDomain: 1}},
		{Address: "ann@shop.example.com", Hour: hour(11), Count: Count{Sent: 2, RefusedMailbox: 1}},
		{Address: "bob@shop.example.com", Hour: hour(11), Count: Count{Sent: 2, RefusedMailbox: 1}},
		{Address: "carl@shop.example.com", Hour: hour(11), Count: Count{Sent: 1, RefusedMailbox: 1, RefusedDomain: 1}},
	}
	if !slices.Equal(got, want) {
		t.Fatalf("counts:\n%+v\nwant:\n%+v", got, want)
	}
	// The mail server writes no smtp.rcpt-to line for a recipient that a limit refused.
	refused := map[string]bool{}
	var accepted []string
	for _, l := range lines {
		e, _ := Parse(l.Text)
		switch {
		case e.Name == "smtp.rate-limit-exceeded":
			for _, a := range addresses(e.Keys["to"]) {
				refused[a] = true
			}
		case e.Name == "smtp.rcpt-to":
			accepted = append(accepted, addresses(e.Keys["to"])...)
		}
	}
	if len(refused) != 4 || slices.ContainsFunc(accepted, func(a string) bool { return refused[a] }) {
		t.Errorf("refused %v, accepted %v", refused, accepted)
	}
	// Counts gives the current and the previous hour only.
	if got := c.Counts(hour(12).Add(time.Second)); !slices.Equal(got, want[1:]) {
		t.Errorf("counts at 12:00: %+v", got)
	}
	if got := c.Counts(hour(13)); len(got) != 0 {
		t.Errorf("counts at 13:00: %+v", got)
	}

	// Only a refusal of the sending limit of a mailbox or of a domain counts. The sending limit
	// of the server, the default throttles of the mail server, and a throttle that the Counter
	// does not know, do not count.
	for _, throttle := range []func(string) string{
		nil,
		func(string) string { return "Sender address to recipient throttle" },
		func(string) string { return SendServerThrottle },
	} {
		got = countAll(t, &Counter{Throttle: throttle}, lines, hour(11))
		want := []SenderCount{
			{Address: "ann@shop.example.com", Hour: hour(11), Count: Count{Sent: 2}},
			{Address: "bob@shop.example.com", Hour: hour(11), Count: Count{Sent: 2}},
			{Address: "carl@shop.example.com", Hour: hour(11), Count: Count{Sent: 1}},
		}
		if !slices.Equal(got, want) {
			t.Errorf("counts with no throttle of the sending limits: %+v", got)
		}
	}
}

// signedIn gives the lines of a signed-in connection that sends a message to two recipients:
// before gives the lines before the message is in the queue, and queued the line of the queue.
// The line of the queue has three recipients: the destinations of an alias.
func signedIn(port int, account string) (before []string, queued string) {
	session := fmt.Sprintf(`listenerId = "submission", localPort = 587, remoteIp = 198.51.100.4, remotePort = %d`, port)
	before = []string{
		`2026-12-06T11:00:00Z INFO SMTP EHLO command (smtp.ehlo) ` + session + `, domain = "client.example.com"`,
		`2026-12-06T11:00:00Z INFO Authentication successful (auth.success) ` + session + `, accountName = "` + account + `", accountId = 7`,
		`2026-12-06T11:00:00Z INFO SMTP MAIL FROM command (smtp.mail-from) ` + session + `, from = "` + account + `"`,
		`2026-12-06T11:00:00Z INFO SMTP RCPT TO command (smtp.rcpt-to) ` + session + `, to = "team@shop.example.com"`,
		`2026-12-06T11:00:00Z INFO SMTP RCPT TO command (smtp.rcpt-to) ` + session + `, to = "x@remote.example.net"`,
	}
	queued = `2026-12-06T11:00:00Z INFO Queued message submission for delivery (queue.authenticated-message-queued) ` + session + `, queueId = 1, from = "` + account + `", to = ["a@shop.example.com", "b@shop.example.com", "x@remote.example.net"], size = 200`
	return before, queued
}

func TestTheCounterKeepsTheSignedInConnectionsUnderLoad(t *testing.T) {
	before, queued := signedIn(40000, "Ann@Shop.example.com")
	var texts []string
	texts = append(texts, before...)
	// More connections to port 25 than a Builder keeps, before the message is in the queue.
	for i := range maxSessions + 100 {
		texts = append(texts, fmt.Sprintf(`2026-12-06T11:00:00Z INFO SMTP EHLO command (smtp.ehlo) listenerId = "smtp", localPort = 25, remoteIp = 192.0.2.1, remotePort = %d, domain = "mx.example"`, 1000+i))
		texts = append(texts, fmt.Sprintf(`2026-12-06T11:00:00Z INFO SMTP RCPT TO command (smtp.rcpt-to) listenerId = "smtp", localPort = 25, remoteIp = 192.0.2.1, remotePort = %d, to = "r%d@shop.example.com"`, 1000+i, i))
	}
	texts = append(texts, queued)
	base := hour(11).UnixMicro()
	var lines []Line
	for i, text := range texts {
		lines = append(lines, Line{At: base + int64(i), Text: text})
	}
	got := countAll(t, &Counter{}, lines, hour(11))
	// The two recipients of RCPT TO, not the three destinations of the line of the queue.
	want := []SenderCount{{Address: "ann@shop.example.com", Hour: hour(11), Count: Count{Sent: 2}}}
	if !slices.Equal(got, want) {
		t.Errorf("counts: %+v", got)
	}
}

func TestTheCounterForgetsOldConnections(t *testing.T) {
	c := &Counter{}
	add := func(at time.Time, text string) {
		e, ok := Parse(text)
		if !ok {
			t.Fatalf("no event: %s", text)
		}
		c.Add(at, e)
	}
	before, queued := signedIn(40000, "ann@shop.example.com")
	for _, text := range before {
		add(hour(11), text)
	}
	// After sessionAge with no line, the Counter does not know the connection. The line of the
	// queue then counts by its sender and its recipients.
	add(hour(11).Add(sessionAge+time.Second), queued)
	if got := c.Counts(hour(11)); len(got) != 1 || got[0].Sent != 3 || len(c.signedIn) != 0 {
		t.Errorf("counts after sessionAge: %+v, connections %d", got, len(c.signedIn))
	}

	// The Counter keeps at most maxSignedIn connections, the newest.
	c = &Counter{}
	for i := range maxSignedIn + 10 {
		before, _ := signedIn(i, fmt.Sprintf("m%d@shop.example.com", i))
		add(hour(11).Add(time.Duration(i)*time.Millisecond), before[1])
	}
	if n := len(c.signedIn); n > maxSignedIn || n < maxSignedIn/2 {
		t.Errorf("connections = %d", n)
	}
	before, queued = signedIn(maxSignedIn+9, "")
	add(hour(11).Add(time.Minute), before[3])
	add(hour(11).Add(time.Minute), queued)
	if got := c.Counts(hour(11)); len(got) != 1 || got[0] != (SenderCount{Address: fmt.Sprintf("m%d@shop.example.com", maxSignedIn+9), Hour: hour(11), Count: Count{Sent: 1}}) {
		t.Errorf("counts of the newest connection: %+v", got)
	}
}

func TestTheCounterKeepsTwoHours(t *testing.T) {
	c := &Counter{}
	_, queued := signedIn(40000, "ann@shop.example.com")
	e, _ := Parse(queued)
	for _, at := range []time.Time{hour(9), hour(10), hour(11), hour(9), hour(11).Add(time.Minute)} {
		c.Add(at, e)
	}
	if len(c.hours) != 2 {
		t.Errorf("hours = %v", c.hours)
	}
	got := c.Counts(hour(11))
	want := []SenderCount{
		{Address: "ann@shop.example.com", Hour: hour(10), Count: Count{Sent: 3}},
		{Address: "ann@shop.example.com", Hour: hour(11), Count: Count{Sent: 6}},
	}
	if !slices.Equal(got, want) {
		t.Errorf("counts: %+v", got)
	}
}
