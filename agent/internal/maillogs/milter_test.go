package maillogs

import (
	"slices"
	"strings"
	"testing"
	"time"
)

// virusScanEntries are the entries of testdata/stalwart-1.1.1-virus-scan.log, the log of a real
// Stalwart 1.1.1 with the milter of clamav-milter at DATA. The sender sent each message from
// the internet. The log has, in sequence: a message with malware, a clean message, a message
// that the milter discarded, a temporary failure of the scanner, a refusal of the milter with no
// reply text, a milter that does not listen, and a milter that did not answer in 60 seconds.
var virusScanEntries = []string{
	"refused milter.action-reply-code sender@probe.example.net → av@cf-av.example.com (127.0.0.1): " + virusFound,
	"accepted queue.message-queued sender@probe.example.net → av@cf-av.example.com (127.0.0.1): Queued message for delivery",
	"delivered message-ingest.ham sender@probe.example.net → av@cf-av.example.com: Message ingested",
	"refused milter.action-discard sender@probe.example.net → av@cf-av.example.com (127.0.0.1): Milter action: Discard",
	"deferred milter.action-temp-fail sender@probe.example.net → av@cf-av.example.com (127.0.0.1): " + virusScanFailed,
	"refused milter.action-reject sender@probe.example.net → av@cf-av.example.com (127.0.0.1): Milter action: Reject",
	"deferred milter.io-error sender@probe.example.net → av@cf-av.example.com (127.0.0.1): " + virusScanFailed,
	"deferred milter.timeout sender@probe.example.net → av@cf-av.example.com (127.0.0.1): " + virusScanFailed,
}

func TestTheBuilderGivesTheEntriesOfTheVirusScan(t *testing.T) {
	var b Builder
	var got, queueIDs []string
	for i, l := range readLog(t, "testdata/stalwart-1.1.1-virus-scan.log") {
		e, ok := Parse(l.Text)
		if !ok {
			t.Fatalf("line %d does not parse: %q", i+1, l.Text)
		}
		if entry, ok := one(t, b.Add(time.UnixMicro(l.At), e)); ok {
			got = append(got, show(entry))
			queueIDs = append(queueIDs, entry.QueueID)
			if !entry.known || !slices.Equal(entry.addressed, []string{"av@cf-av.example.com"}) {
				t.Errorf("line %d: addressed %v, known %v", i+1, entry.addressed, entry.known)
			}
		}
	}
	if !slices.Equal(got, virusScanEntries) {
		t.Fatalf("entries:\n%s\nwant:\n%s", strings.Join(got, "\n"), strings.Join(virusScanEntries, "\n"))
	}
	// An error of the milter has no queue ID. The queue ID of a refusal is of a message that
	// the mail server did not queue.
	want := []string{"344485472843618304", "344485493242616832", "344485493242616832", "344485611607975424", "344485676766489088", "344485721450507776", "", ""}
	if !slices.Equal(queueIDs, want) {
		t.Errorf("queue IDs %v", queueIDs)
	}
}

func TestEachErrorOfTheMilterIsADeferredMessage(t *testing.T) {
	// The lines are the real lines of milter.io-error and milter.action-reply-code, with the
	// name of a different event.
	const (
		failure = `2026-12-06T07:53:18Z WARN Milter I/O error (%s) listenerId = "smtp", localPort = 2025, remoteIp = 127.0.0.1, remotePort = 41410, name = "MtaMilter with id jr19woz7bdaa", details = "Connection refused (os error 111)", elapsed = 0ms`
		action  = `2026-12-06T07:51:13Z INFO Milter action: Reply code (%s) listenerId = "smtp", localPort = 2025, remoteIp = 127.0.0.1, remotePort = 41410, queueId = 344485472843618304, name = "MtaMilter with id jr19woz7bdaa", elapsed = 46ms`
		mail    = `2026-12-06T07:53:18Z INFO SMTP MAIL FROM command (smtp.mail-from) listenerId = "smtp", localPort = 2025, remoteIp = 127.0.0.1, remotePort = 41410, from = "sender@probe.example.net"`
		rcpt    = `2026-12-06T07:53:18Z INFO SMTP RCPT TO command (smtp.rcpt-to) listenerId = "smtp", localPort = 2025, remoteIp = 127.0.0.1, remotePort = 41410, to = "av@cf-av.example.com"`
	)
	parse := func(line string) Event {
		t.Helper()
		e, ok := Parse(line)
		if !ok {
			t.Fatalf("no event: %s", line)
		}
		return e
	}
	for _, c := range []struct {
		line, name, want string
	}{
		{failure, "milter.disconnected", "deferred milter.disconnected sender@probe.example.net → av@cf-av.example.com (127.0.0.1): " + virusScanFailed},
		{failure, "milter.frame-invalid", "deferred milter.frame-invalid sender@probe.example.net → av@cf-av.example.com (127.0.0.1): " + virusScanFailed},
		{failure, "milter.frame-too-large", "deferred milter.frame-too-large sender@probe.example.net → av@cf-av.example.com (127.0.0.1): " + virusScanFailed},
		{failure, "milter.tls-invalid-name", "deferred milter.tls-invalid-name sender@probe.example.net → av@cf-av.example.com (127.0.0.1): " + virusScanFailed},
		{failure, "milter.unexpected-response", "deferred milter.unexpected-response sender@probe.example.net → av@cf-av.example.com (127.0.0.1): " + virusScanFailed},
		{action, "milter.action-connection-failure", "deferred milter.action-connection-failure sender@probe.example.net → av@cf-av.example.com (127.0.0.1): Milter action: Reply code"},
		{action, "milter.action-shutdown", "deferred milter.action-shutdown sender@probe.example.net → av@cf-av.example.com (127.0.0.1): Milter action: Reply code"},
		// The mail server ignores a parameter of the milter that it cannot read, and accepts the
		// message.
		{failure, "milter.parse-error", ""},
		{action, "milter.action-accept", ""},
	} {
		var b Builder
		at := time.Date(2026, 12, 6, 7, 53, 18, 0, time.UTC)
		b.Add(at, parse(mail))
		b.Add(at, parse(rcpt))
		got := ""
		if e, ok := one(t, b.Add(at, parse(strings.Replace(c.line, "%s", c.name, 1)))); ok {
			got = show(e)
		}
		if got != c.want {
			t.Errorf("%s:\n got %q\nwant %q", c.name, got, c.want)
		}
		// An entry ends the message. An event with no entry does not.
		ended := c.want != ""
		if e, _ := one(t, b.Add(at, parse(strings.Replace(failure, "%s", "milter.io-error", 1)))); (e.Sender == "") != ended {
			t.Errorf("%s: the next event has the sender %q", c.name, e.Sender)
		}
	}
}
