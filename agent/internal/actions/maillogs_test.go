package actions

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/maillogs"
)

// journalOutput gives the output of journalctl --output=json for the lines of a log of the
// mail server. Line n gets the time of its text and n microseconds.
func journalOutput(t *testing.T, path string) string {
	t.Helper()
	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	var b strings.Builder
	for n, line := range strings.Split(strings.TrimSpace(string(data)), "\n") {
		stamp, _, _ := strings.Cut(line, " ")
		at, err := time.Parse(time.RFC3339, stamp)
		if err != nil {
			t.Fatal(err)
		}
		rec, _ := json.Marshal(map[string]any{
			"__CURSOR": "s=1;i=" + fmt.Sprint(n), "__REALTIME_TIMESTAMP": fmt.Sprint(at.UnixMicro() + int64(n+1)),
			"__MONOTONIC_TIMESTAMP": "1", "_BOOT_ID": "0123", "MESSAGE": line,
		})
		b.Write(rec)
		b.WriteByte('\n')
	}
	return b.String()
}

// fakeLists is a mail server with the forwarder team@acme.example.com and the catch-all address
// info@acme.example.com.
type fakeLists struct {
	mu    sync.Mutex
	calls int
}

func (f *fakeLists) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	var req struct {
		MethodCalls [][]json.RawMessage `json:"methodCalls"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		http.Error(w, err.Error(), http.StatusBadRequest)
		return
	}
	var method string
	_ = json.Unmarshal(req.MethodCalls[0][0], &method)
	f.mu.Lock()
	f.calls++
	f.mu.Unlock()
	var result map[string]any
	switch method {
	case "x:Domain/query":
		result = map[string]any{"ids": []string{"d1", "d2"}}
	case "x:Domain/get":
		result = map[string]any{"list": []any{map[string]any{"id": "d1", "name": "acme.example.com", "catchAllAddress": "info@acme.example.com"}, map[string]any{"id": "d2", "name": "elsewhere.example.net", "catchAllAddress": nil}}}
	case "x:MailingList/query":
		result = map[string]any{"ids": []string{"l1"}}
	case "x:MailingList/get":
		result = map[string]any{"list": []any{map[string]any{"id": "l1", "emailAddress": "team@acme.example.com", "recipients": map[string]any{"info@acme.example.com": true, "ann@elsewhere.example.net": true}}}}
	default:
		result = map[string]any{"type": "unknownMethod"}
		method = "error"
	}
	_ = json.NewEncoder(w).Encode(map[string]any{"methodResponses": []any{[]any{method, result, "0"}}})
}

func TestTheDeliveryLogSearchReadsTheJournalOfTheMailServer(t *testing.T) {
	d := mailDeps(t)
	f := rootOf(d).Run.(*execx.Fake)
	ctx := context.Background()
	req := &agentv1.SearchMailLogsRequest{Domains: []string{"elsewhere.example.net"}}
	if _, err := d.SearchMailLogs(ctx, req); !errors.Is(err, ErrNoMail) {
		t.Fatalf("a server with no mail server: %v", err)
	}
	if _, err := d.prepareMail(ctx, mailHost); err != nil {
		t.Fatal(err)
	}
	lists := &fakeLists{}
	srv := httptest.NewServer(lists)
	defer srv.Close()
	both(d, func(d *Deps) { d.MailURL = srv.URL })
	f.Calls = nil
	log := journalOutput(t, "../maillogs/testdata/stalwart-1.1.1.log")
	f.Rules = []execx.Rule{{Prefix: "journalctl ", Output: log}}
	res, err := d.SearchMailLogs(ctx, req)
	if err != nil {
		t.Fatal(err)
	}
	want := []string{
		`at:"2026-11-29T09:57:49.000046Z" status:"bounced" event:"delivery.dsn-perm-fail" queue_id:"343233043615449088" sender:"bob@sender.example.org" recipients:"ann@elsewhere.example.net" remote:"elsewhere.example.net" detail:"DNS lookup failed: no MX record found." size:1624 cursor:"1795946269000046-1"`,
	}
	if len(res.GetEntries()) != len(want) || res.GetNext() != "" || res.GetReadBackTo() != "" {
		t.Fatalf("result = %v", res)
	}
	for i, e := range res.GetEntries() {
		if got := strings.Join(strings.Fields(e.String()), " "); got != want[i] {
			t.Errorf("entry %d:\n got %s\nwant %s", i, got, want[i])
		}
	}
	call := "journalctl --no-pager --quiet --all --output=json --output-fields=MESSAGE,CONTAINER_PARTIAL_MESSAGE --lines=2500 _UID=988 _SYSTEMD_USER_UNIT=cf-mail.service"
	if len(f.Calls) != 1 || f.Calls[0] != call || lists.calls != 4 {
		t.Fatalf("calls = %q, calls of the mail server %d", f.Calls, lists.calls)
	}

	// The sender does not see the destinations of the forwarder of a different customer, also
	// when the journal does not have the start of the message.
	sender := &agentv1.SearchMailLogsRequest{Domains: []string{"sender.example.org"}, Statuses: []string{"bounced"}}
	lines := strings.Split(strings.TrimSpace(log), "\n")
	for _, start := range []int{0, 45} {
		f.Rules = []execx.Rule{{Prefix: "journalctl ", Output: strings.Join(lines[start:], "\n")}}
		res, err = d.SearchMailLogs(ctx, sender)
		if err != nil {
			t.Fatal(err)
		}
		for _, e := range res.GetEntries() {
			if slices.Contains(e.GetRecipients(), "ann@elsewhere.example.net") {
				t.Errorf("lines from %d: the sender sees %v", start, e)
			}
		}
		if len(res.GetEntries()) != 2 {
			t.Errorf("lines from %d: entries = %v", start, res.GetEntries())
		}
	}
	// With all domains, the agent does not read the forwarders.
	lists.calls = 0
	if res, err = d.SearchMailLogs(ctx, &agentv1.SearchMailLogsRequest{AllDomains: true, Address: "ann@elsewhere.example.net"}); err != nil || len(res.GetEntries()) != 1 || lists.calls != 0 {
		t.Fatalf("all domains: %v, %v, calls of the mail server %d", res, err, lists.calls)
	}
	// An error of the mail server is the error of the search.
	srv.Close()
	if _, err := d.SearchMailLogs(ctx, req); err == nil || !strings.Contains(err.Error(), "forwarders") {
		t.Fatalf("err = %v", err)
	}
	again := httptest.NewServer(lists)
	defer again.Close()
	both(d, func(d *Deps) { d.MailURL = again.URL })
	f.Rules = []execx.Rule{{Prefix: "journalctl ", Output: log}}

	// The time "to" goes to the read of the journal, and it is not in the range. The read does
	// not stop at the time "from": the lines before it give the state of the connections.
	f.Calls = nil
	res, err = d.SearchMailLogs(ctx, &agentv1.SearchMailLogsRequest{
		AllDomains: true, Address: "info@acme.example.com", Statuses: []string{"deferred", "bounced", "deferred"}, Text: `"try again" -perm`,
		From: "2026-11-29T09:59:00Z", To: "2026-11-29T10:06:29Z", Limit: 1,
	})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.GetEntries()) != 1 || res.GetEntries()[0].GetAt() != "2026-11-29T10:01:29.000140Z" || res.GetNext() != "1795946489000140-1" || res.GetReadBackTo() != "2026-11-29T10:01:29.000140Z" {
		t.Fatalf("result = %v", res)
	}
	call = "journalctl --no-pager --quiet --all --output=json --output-fields=MESSAGE,CONTAINER_PARTIAL_MESSAGE --lines=2500 --until=@1795946788.999999 _UID=988 _SYSTEMD_USER_UNIT=cf-mail.service"
	if len(f.Calls) != 1 || f.Calls[0] != call {
		t.Fatalf("calls = %q", f.Calls)
	}
	f.Calls = nil
	res, err = d.SearchMailLogs(ctx, &agentv1.SearchMailLogsRequest{AllDomains: true, Statuses: []string{"deferred"}, Text: "again", Cursor: res.GetNext(), From: "2026-11-29T09:59:00Z"})
	if err != nil || len(res.GetEntries()) != 1 || res.GetEntries()[0].GetAt() != "2026-11-29T09:59:29.000103Z" {
		t.Fatalf("the next page = %v, %v", res, err)
	}
	if want := "--lines=2501 --until=@1795946489.000140 "; len(f.Calls) != 1 || !strings.Contains(f.Calls[0], want) {
		t.Fatalf("calls = %q", f.Calls)
	}

	// An error of journalctl is the error of the search.
	f.Rules = []execx.Rule{{Prefix: "journalctl ", Err: errors.New("no journal")}}
	if _, err := d.SearchMailLogs(ctx, req); err == nil || !strings.Contains(err.Error(), "no journal") {
		t.Fatalf("err = %v", err)
	}
}

func TestTheDeliveryLogHidesTheCatchAllAddressOfADifferentCustomer(t *testing.T) {
	destinations := map[string][]string{"@acme.example.com": {"info@acme.example.com"}, "team@acme.example.com": {"ann@elsewhere.example.net"}}
	if got := mailForwarded(destinations, []string{"sender.example.org"}); len(got) != 2 || !got["info@acme.example.com"] || !got["ann@elsewhere.example.net"] {
		t.Fatalf("a different customer: %v", got)
	}
	if got := mailForwarded(destinations, []string{"acme.example.com"}); len(got) != 0 {
		t.Fatalf("the owner of the domain: %v", got)
	}
	if got := mailCatchAll(destinations, []string{"sender.example.org"}); len(got) != 1 || !got["info@acme.example.com"] {
		t.Fatalf("the catch-all addresses for a different customer: %v", got)
	}
	if got := mailCatchAll(destinations, []string{"acme.example.com"}); len(got) != 0 {
		t.Fatalf("the catch-all addresses for the owner of the domain: %v", got)
	}
}

func TestTheDeliveryLogSearchRefusesValuesThatAreNotValid(t *testing.T) {
	d := mailDeps(t)
	f := rootOf(d).Run.(*execx.Fake)
	if _, err := d.prepareMail(context.Background(), mailHost); err != nil {
		t.Fatal(err)
	}
	f.Calls = nil
	many := make([]string, 101)
	for i := range many {
		many[i] = fmt.Sprintf("d%d.example.com", i)
	}
	domains := []string{"acme.example.com"}
	for name, req := range map[string]*agentv1.SearchMailLogsRequest{
		"no domains":                {},
		"domains and all domains":   {Domains: domains, AllDomains: true},
		"too many domains":          {Domains: many},
		"a domain in upper case":    {Domains: []string{"Acme.example.com"}},
		"a domain with a path":      {Domains: []string{"../etc"}},
		"an address in upper case":  {Domains: domains, Address: "Info@acme.example.com"},
		"an address with no domain": {Domains: domains, Address: "info"},
		"a state that is not there": {Domains: domains, Statuses: []string{"lost"}},
		"too many states":           {Domains: domains, Statuses: []string{"junk", "junk", "junk", "junk", "junk", "junk", "junk"}},
		"a text with a line end":    {Domains: domains, Text: "a\nb"},
		"a time that is not a time": {Domains: domains, From: "yesterday"},
		"a time before 1970":        {Domains: domains, From: "1969-12-31T23:59:59Z"},
		"to before from":            {Domains: domains, From: "2026-11-29T10:00:00Z", To: "2026-11-29T09:00:00Z"},
		"to at from":                {Domains: domains, From: "2026-11-29T10:00:00Z", To: "2026-11-29T10:00:00Z"},
		"a limit less than 0":       {Domains: domains, Limit: -1},
		"a limit that is too large": {Domains: domains, Limit: 1001},
		"a cursor of the site logs": {Domains: domains, Cursor: "eyJ0IjoxfQ"},
		"a cursor with a character": {Domains: domains, Cursor: "1795946489000148.1"},
	} {
		var invalid *InvalidError
		if _, err := d.SearchMailLogs(context.Background(), req); !errors.As(err, &invalid) {
			t.Errorf("%s: err = %v, want an InvalidError", name, err)
		}
	}
	if len(f.Calls) != 0 {
		t.Errorf("the agent ran: %q", f.Calls)
	}
}

func TestTheJournalReaderKeepsTheNewestLines(t *testing.T) {
	record := func(at int64, message any) string {
		b, _ := json.Marshal(map[string]any{"__REALTIME_TIMESTAMP": fmt.Sprint(at), "MESSAGE": message})
		return string(b) + "\n"
	}
	r := &journalReader{in: mailJournalIn{Since: 10, Until: 100, Lines: 8}}
	out := record(5, "before since") +
		record(20, "text") +
		record(21, []int{'b', 0xff, 'y', 't', 'e', 's', '\n'}) +
		record(22, nil) +
		record(23, []int{300}) +
		`{"__REALTIME_TIMESTAMP":"24","MESSAGE":"` + strings.Repeat("x", mailJournalRecord) + `"}` + "\n" +
		"not JSON\n" +
		record(200, "after until")
	// journalctl writes the output in parts of any size.
	for i := 0; i < len(out); i += 7 {
		if _, err := r.Write([]byte(out[i:min(i+7, len(out))])); err != nil {
			t.Fatal(err)
		}
	}
	r.flush()
	b := r.batch()
	if len(b.Lines) != 2 || b.Lines[0] != (maillogs.Line{At: 20, Text: "text"}) || b.Lines[1] != (maillogs.Line{At: 21, Text: "b\xffytes"}) {
		t.Fatalf("lines = %+v", b.Lines)
	}
	if b.Start {
		t.Fatalf("%d records of 8 lines: want no start", r.records)
	}
	if r.records != 8 {
		t.Fatalf("records = %d", r.records)
	}

	// With more than mailJournalBytes, the oldest lines go.
	r = &journalReader{in: mailJournalIn{Lines: 1000}}
	big := strings.Repeat("y", mailLogLineBytes)
	for at := range 300 {
		r.Write([]byte(record(int64(at+1), big)))
	}
	r.Write([]byte(record(301, "last")[:20]))
	r.Write([]byte(record(301, "last")[20:]))
	r.flush()
	b = r.batch()
	if b.Start || r.bytes > mailJournalBytes || b.Lines[len(b.Lines)-1].Text != "last" || b.Lines[0].At != int64(301-len(b.Lines)+1) {
		t.Fatalf("start %v, bytes %d, lines %d", b.Start, r.bytes, len(b.Lines))
	}
}

func TestTheJournalReaderJoinsThePartsOfALongLine(t *testing.T) {
	part := func(at int64, message any, partial bool) string {
		rec := map[string]any{"__REALTIME_TIMESTAMP": fmt.Sprint(at), "MESSAGE": message}
		if partial {
			rec["CONTAINER_PARTIAL_MESSAGE"] = "true"
		}
		b, _ := json.Marshal(rec)
		return string(b) + "\n"
	}
	big := strings.Repeat("z", mailLogLineBytes/2+1)
	r := &journalReader{in: mailJournalIn{Until: 100, Lines: 20}}
	r.Write([]byte(part(1, "tail of a line before the read", false) +
		part(2, "a", true) + part(3, []int{0xc3}, true) + part(4, []int{0xa9, 'b'}, false) +
		part(5, big, true) + part(6, big, true) + part(7, "too long", false) +
		part(8, "x", true) + "not JSON\n" + part(9, "y", false) +
		part(10, "one part", false) +
		part(11, "after", true) + part(12, "until", true)))
	r.flush()
	b := r.batch()
	want := []maillogs.Line{{At: 1, Text: "tail of a line before the read"}, {At: 4, Text: "aéb"}, {At: 9, Text: "y"}, {At: 10, Text: "one part"}}
	if !slices.Equal(b.Lines, want) {
		t.Fatalf("lines = %+v", b.Lines)
	}
	if r.records != 13 || !b.Start {
		t.Fatalf("records = %d, start %v", r.records, b.Start)
	}
}

func TestTheJournalTimes(t *testing.T) {
	for us, want := range map[int64]string{1: "@0.000001", 1795946489000148: "@1795946489.000148", 1795946489000000: "@1795946489.000000"} {
		if got := journalTime(us); got != want {
			t.Errorf("journalTime(%d) = %q, want %q", us, got, want)
		}
	}
}
