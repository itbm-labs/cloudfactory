package main

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// mailLogPanel answers like the panel API for the delivery log of a mail domain and of a mail
// server. It records the path and the query of each search.
func mailLogPanel(t *testing.T) (*httptest.Server, *[]string) {
	t.Helper()
	var searches []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		switch r.URL.Path {
		case "/api/v1/mail/domains":
			w.Write([]byte(`{"data":[{"id":"MD1","name":"acme.example.com"}],"meta":{"last_page":1,"total":1}}`))
		case "/api/v1/servers":
			w.Write([]byte(`{"data":[{"id":"S1","name":"mail-1"}],"meta":{"last_page":1,"total":1}}`))
		case "/api/v1/mail/domains/MD1/logs":
			searches = append(searches, r.URL.Path+"?"+r.URL.RawQuery)
			// Two pages, the newest entry first. A member of the cluster did not answer for
			// the second page.
			if r.URL.Query().Get("cursor") == "c2" && r.URL.Query().Get("q") == "fail" {
				w.WriteHeader(http.StatusServiceUnavailable)
				w.Write([]byte(`{"message":"The panel cannot connect to the mail server. Try again later."}`))
				return
			}
			if r.URL.Query().Get("cursor") == "c2" {
				w.Write([]byte(`{"entries":[` +
					`{"at":"2026-11-14T09:00:00.000000Z","status":"bounced","event":"delivery.dsn-perm-fail","queueId":"343233253429217281","sender":"","recipients":["info@acme.example.com"],"account":null,"remote":null,"code":null,"detail":"Message rejected due to excessive spam score.\nSecond line","size":null}` +
					`],"next":null,"readBackTo":null,"partial":true}`))
				return
			}
			w.Write([]byte(`{"entries":[` +
				`{"at":"2026-11-14T09:59:29.000123Z","status":"delivered","event":"delivery.delivered","queueId":"343233253429217280","sender":"info@acme.example.com","recipients":["ok@partner.example.net"],"account":"info@acme.example.com","remote":"mx.partner.example.net","code":250,"detail":"250 2.0.0 Ok: queued as 4F2A1","size":231},` +
				`{"at":"2026-11-14T09:58:00.000000Z","status":"refused","event":"smtp.rcpt-to","queueId":null,"sender":"spam@bad.example.net","recipients":["nobody@acme.example.com","x@acme.example.com"],"account":null,"remote":"203.0.113.9","code":550,"detail":"Mailbox does not exist","size":null}` +
				`],"next":"c2","readBackTo":"2026-11-13T10:00:00.000000Z","partial":false}`))
		case "/api/v1/servers/S1/mail/logs":
			searches = append(searches, r.URL.Path+"?"+r.URL.RawQuery)
			w.Write([]byte(`{"entries":[{"at":"2026-11-14T10:00:00.000000Z","status":"junk","event":"delivery.delivered","queueId":null,"sender":"news@shop.example.net","recipients":["info@acme.example.com"],"account":null,"remote":null,"code":null,"detail":"","size":4096}],"next":null,"readBackTo":null,"partial":false}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &searches
}

func TestMailLogs(t *testing.T) {
	srv, searches := mailLogPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	args := []string{"mail", "logs", "Acme.Example.com", "--address", "Info@Acme.Example.com", "--status", "Bounced, refused,bounced", "--search", "invoice -spam",
		"--since", "2026-11-14T09:00:00+01:00", "--until", "2026-11-14T10:30:00Z", "--limit", "3"}
	if err := a.dispatch(ctx, args); err != nil {
		t.Fatal(err)
	}
	first := "/api/v1/mail/domains/MD1/logs?address=info%40acme.example.com&from=2026-11-14T08%3A00%3A00Z&limit=3&q=invoice+-spam&status=bounced%2Crefused&to=2026-11-14T10%3A30%3A00Z"
	second := "/api/v1/mail/domains/MD1/logs?address=info%40acme.example.com&cursor=c2&from=2026-11-14T08%3A00%3A00Z&limit=1&q=invoice+-spam&status=bounced%2Crefused&to=2026-11-14T10%3A30%3A00Z"
	if len(*searches) != 2 || (*searches)[0] != first || (*searches)[1] != second {
		t.Fatalf("searches = %q", *searches)
	}
	// The oldest entry comes first. A bounce message has the sender "<>".
	want := []string{
		"2026-11-14T09:00:00.000000Z bounced   <> → info@acme.example.com Message rejected due to excessive spam score. Second line\n",
		"2026-11-14T09:58:00.000000Z refused   spam@bad.example.net → nobody@acme.example.com,x@acme.example.com Mailbox does not exist\n",
		"2026-11-14T09:59:29.000123Z delivered info@acme.example.com → ok@partner.example.net 250 2.0.0 Ok: queued as 4F2A1\n",
		"Some mail servers of the cluster did not answer. The list can be incomplete.\n",
	}
	text := out.String()
	last := -1
	for _, w := range want {
		i := strings.Index(text, w)
		if i <= last {
			t.Fatalf("the output does not have %q after the earlier lines:\n%s", w, text)
		}
		last = i
	}
	if strings.Contains(text, "There are older entries") {
		t.Errorf("the search has no older entries:\n%s", text)
	}

	// With a smaller limit, the command reads one page and says that there are older entries.
	// No filter gives only the limit.
	out.Reset()
	*searches = nil
	if err := a.dispatch(ctx, []string{"mail", "logs", "MD1", "--limit", "2"}); err != nil {
		t.Fatal(err)
	}
	text = out.String()
	if len(*searches) != 1 || (*searches)[0] != "/api/v1/mail/domains/MD1/logs?limit=2" {
		t.Errorf("searches = %q", *searches)
	}
	if !strings.Contains(text, "There are older entries. Use --limit with a number larger than 2, or --until 2026-11-14T09:58:00.000000Z.") || strings.Contains(text, "did not answer") {
		t.Errorf("out = %s", text)
	}

	// --json gives the entries of all the pages, and says that the list can be incomplete.
	out.Reset()
	if err := a.dispatch(ctx, []string{"mail", "logs", "acme.example.com", "--json"}); err != nil {
		t.Fatal(err)
	}
	a.json = false
	var result struct {
		Entries []map[string]any `json:"entries"`
		Next    *string          `json:"next"`
		Partial bool             `json:"partial"`
	}
	if err := json.Unmarshal(out.Bytes(), &result); err != nil {
		t.Fatalf("%v: %s", err, out)
	}
	if len(result.Entries) != 3 || result.Next != nil || !result.Partial || result.Entries[0]["queueId"] != "343233253429217280" || result.Entries[2]["sender"] != "" {
		t.Errorf("json = %+v", result)
	}

	// When a later page fails, the command shows the entries before it, and then the error.
	out.Reset()
	err := a.dispatch(ctx, []string{"mail", "logs", "acme.example.com", "--search", "fail"})
	if err == nil || !strings.Contains(err.Error(), "the panel gave 2 entries, and then the next page failed") || !strings.Contains(err.Error(), "cannot connect to the mail server") {
		t.Errorf("err = %v", err)
	}
	if text := out.String(); !strings.Contains(text, "ok@partner.example.net") || strings.Contains(text, "There are older entries") {
		t.Errorf("out = %s", text)
	}

	for _, bad := range [][]string{
		{"--limit", "0"}, {"--limit", "10001"}, {"--status", "sent"}, {"--status", "bounced,"}, {"--since", "yesterday"},
		{"--until", "0d"}, {"--domain", "acme.example.com"}, {"invoice"},
	} {
		*searches = nil
		if err := a.dispatch(ctx, append([]string{"mail", "logs", "acme.example.com"}, bad...)); err == nil || len(*searches) > 0 {
			t.Errorf("%v gave no error, or searched: %v, %q", bad, err, *searches)
		}
	}
	if err := a.dispatch(ctx, []string{"mail", "logs", "other.example.com"}); err == nil || !strings.Contains(err.Error(), "there is no mail domain other.example.com") {
		t.Errorf("another domain = %v", err)
	}
	if err := a.dispatch(ctx, []string{"mail", "logs"}); err == nil {
		t.Error("no domain gave no error")
	}
}

func TestServerMailLogs(t *testing.T) {
	srv, searches := mailLogPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"servers", "mail-logs", "mail-1", "--domain", "Acme.Example.com", "--status", "junk"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(ctx, []string{"servers", "mail-logs", "S1"}); err != nil {
		t.Fatal(err)
	}
	want := []string{"/api/v1/servers/S1/mail/logs?domain=acme.example.com&limit=100&status=junk", "/api/v1/servers/S1/mail/logs?limit=100"}
	if len(*searches) != 2 || (*searches)[0] != want[0] || (*searches)[1] != want[1] {
		t.Errorf("searches = %q", *searches)
	}
	if line := "2026-11-14T10:00:00.000000Z junk      news@shop.example.net → info@acme.example.com\n"; !strings.HasPrefix(out.String(), line) {
		t.Errorf("out = %q", out)
	}
	if err := a.dispatch(ctx, []string{"servers", "mail-logs", "mail-1", "--status", "lost"}); err == nil || !strings.Contains(err.Error(), "use accepted, delivered, junk, deferred, bounced or refused") {
		t.Errorf("--status lost = %v", err)
	}
}
