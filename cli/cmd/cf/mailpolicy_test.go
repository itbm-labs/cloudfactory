package main

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// mailPolicyPanel answers like the panel API for the catch-all address and the sender rules of
// a mail domain. It records each change as "METHOD path body".
func mailPolicyPanel(t *testing.T) (*httptest.Server, *[]string) {
	t.Helper()
	var calls []string
	const domains = `{"data":[{"id":"MD1","name":"acme.example.com","status":"active","catchAll":"info"},{"id":"MD2","name":"shop.example.com","status":"active","catchAll":null}]}`
	const rules = `{"data":[` +
		`{"id":"R1","mailDomainId":"MD1","mailboxId":null,"address":"@acme.example.com","sender":"@spam.example","action":"block","createdAt":"2026-11-29T10:00:00+00:00"},` +
		`{"id":"R2","mailDomainId":"MD1","mailboxId":null,"address":"@acme.example.com","sender":"@partner.example.net","action":"allow","createdAt":"2026-11-29T10:00:00+00:00"},` +
		`{"id":"R3","mailDomainId":"MD1","mailboxId":"MB1","address":"info@acme.example.com","sender":"news@shop.example","action":"block","createdAt":"2026-11-29T10:00:00+00:00"}]}`
	job := func(id, title string) string {
		return `{"id":"` + id + `","title":"` + title + `","state":"queued"}`
	}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		if r.Method != http.MethodGet {
			calls = append(calls, strings.TrimSpace(r.Method+" "+r.URL.Path+" "+string(body)))
		}
		var in map[string]any
		json.Unmarshal(body, &in)
		switch {
		case r.URL.Path == "/api/v1/mail/domains":
			w.Write([]byte(domains))
		case r.URL.Path == "/api/v1/mail/mailboxes":
			if r.URL.Query().Get("domainId") != "MD1" {
				w.Write([]byte(`{"data":[]}`))
				return
			}
			w.Write([]byte(`{"data":[{"id":"MB1","address":"info@acme.example.com","status":"active"},{"id":"MB2","address":"jo@acme.example.com","status":"active"}]}`))
		case r.URL.Path == "/api/v1/mail/domains/MD1/catch-all" && in["localPart"] == "nobody":
			w.WriteHeader(http.StatusUnprocessableEntity)
			w.Write([]byte(`{"message":"Choose a mailbox or an alias of this domain.","errors":{"localPart":["Choose a mailbox or an alias of this domain."]}}`))
		case r.URL.Path == "/api/v1/mail/domains/MD1/catch-all" && in["localPart"] == "info":
			// The same value as now: the panel starts no job.
			w.Write([]byte(`{"mailDomain":{"id":"MD1","catchAll":"info"},"job":null}`))
		case r.URL.Path == "/api/v1/mail/domains/MD1/catch-all":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"mailDomain":{"id":"MD1"},"job":` + job("J1", "Change catch-all address of acme.example.com") + `}`))
		case r.URL.Path == "/api/v1/mail/domains/MD1/sender-rules" && r.Method == http.MethodGet:
			w.Write([]byte(rules))
		case r.URL.Path == "/api/v1/mail/domains/MD2/sender-rules" && r.Method == http.MethodGet:
			w.Write([]byte(`{"data":[]}`))
		case r.URL.Path == "/api/v1/mail/domains/MD1/sender-rules" && in["mailboxId"] == "MB1":
			w.WriteHeader(http.StatusUnprocessableEntity)
			w.Write([]byte(`{"message":"There is a rule for news@shop.example already. Remove it first.","errors":{"senders.1":["There is a rule for news@shop.example already. Remove it first."]}}`))
		case r.URL.Path == "/api/v1/mail/domains/MD1/sender-rules":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"senderRules":[{"id":"R4"}],"job":` + job("J2", "Add sender rules of acme.example.com") + `}`))
		case r.URL.Path == "/api/v1/mail/sender-rules/R1":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"job":` + job("J3", "Remove sender rule of acme.example.com") + `}`))
		case strings.HasPrefix(r.URL.Path, "/api/v1/jobs/"):
			id := strings.TrimPrefix(r.URL.Path, "/api/v1/jobs/")
			w.Write([]byte(`{"data":{"id":"` + id + `","title":"Job ` + id + `","state":"succeeded","steps":["Set catch-all address","Set sender rules"],"step":2,"error":null}}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestTheCatchAllAddress(t *testing.T) {
	srv, calls := mailPolicyPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"mail", "catch-all", "ACME.example.com"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Catch-all address: info@acme.example.com\n") {
		t.Errorf("output:\n%s", out)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"mail", "catch-all", "shop.example.com"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Catch-all address: none\n") {
		t.Errorf("output:\n%s", out)
	}
	if len(*calls) != 0 {
		t.Errorf("a read changed something: %v", *calls)
	}
	// A full address of the domain gives its local part. The same value as now starts no job.
	out.Reset()
	for _, args := range [][]string{
		{"mail", "catch-all", "acme.example.com", "Sales@Acme.Example.com"},
		{"mail", "catch-all", "acme.example.com", "info"},
		{"mail", "catch-all", "MD1", "--off"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	for _, want := range []string{"Job J1: complete.\n", "Done.\n"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("output does not have %q:\n%s", want, out)
		}
	}
	// The panel refuses an address that is not a mailbox or an alias of the domain.
	err := a.dispatch(ctx, []string{"mail", "catch-all", "acme.example.com", "nobody"})
	if err == nil || err.Error() != "localPart: Choose a mailbox or an alias of this domain." {
		t.Errorf("err = %v", err)
	}
	for _, args := range [][]string{
		{"mail", "catch-all"},
		{"mail", "catch-all", "acme.example.com", "info", "--off"},
		{"mail", "catch-all", "acme.example.com", "info", "sales"},
		{"mail", "catch-all", "acme.example.com", "info@shop.example.com"},
		{"mail", "catch-all", "acme.example.com", "@acme.example.com"},
		{"mail", "catch-all", "other.example.com", "info"},
	} {
		if err := a.dispatch(ctx, args); err == nil {
			t.Errorf("%v must be an error", args)
		}
	}
	want := []string{
		`PUT /api/v1/mail/domains/MD1/catch-all {"localPart":"sales"}`,
		`PUT /api/v1/mail/domains/MD1/catch-all {"localPart":"info"}`,
		`PUT /api/v1/mail/domains/MD1/catch-all {"localPart":null}`,
		`PUT /api/v1/mail/domains/MD1/catch-all {"localPart":"nobody"}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}

	// With --json, cf shows the mail domain.
	j, jsonOut := testApp(srv)
	if err := j.dispatch(ctx, []string{"--json", "mail", "catch-all", "acme.example.com"}); err != nil {
		t.Fatal(err)
	}
	var d map[string]any
	if err := json.Unmarshal(jsonOut.Bytes(), &d); err != nil || d["catchAll"] != "info" {
		t.Errorf("output: %v\n%s", err, jsonOut)
	}
}

func TestTheSenderRulesOfAMailDomain(t *testing.T) {
	srv, calls := mailPolicyPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"mail", "sender-rules", "acme.example.com"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	want := []string{
		"ID ADDRESS SENDER ACTION",
		"R1 @acme.example.com @spam.example block",
		"R2 @acme.example.com @partner.example.net allow",
		"R3 info@acme.example.com news@shop.example block",
	}
	for i := range lines {
		lines[i] = row(lines[i])
	}
	if strings.Join(lines, "\n") != strings.Join(want, "\n") {
		t.Errorf("output:\n%s", out)
	}
	// For a mailbox, cf shows only its rules, and says that the rules of the domain apply too.
	out.Reset()
	if err := a.dispatch(ctx, []string{"mail", "sender-rules", "list", "acme.example.com", "--mailbox", "info"}); err != nil {
		t.Fatal(err)
	}
	lines = strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 3 || row(lines[1]) != "R3 info@acme.example.com news@shop.example block" ||
		lines[2] != "2 rules of the domain apply to the mailbox too. A rule of the mailbox comes first. See: cf mail sender-rules acme.example.com" {
		t.Errorf("output:\n%s", out)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"mail", "sender-rules", "acme.example.com", "--mailbox", "jo@acme.example.com"}); err != nil {
		t.Fatal(err)
	}
	if lines = strings.Split(strings.TrimSpace(out.String()), "\n"); len(lines) != 2 || row(lines[0]) != "ID ADDRESS SENDER ACTION" {
		t.Errorf("output:\n%s", out)
	}
	if len(*calls) != 0 {
		t.Errorf("a list changed something: %v", *calls)
	}

	// The options can come before, between or after the senders. cf sends each sender one time,
	// in lower case.
	out.Reset()
	for _, args := range [][]string{
		{"mail", "sender-rules", "add", "acme.example.com", "News@Shop.example", "@spam.example", "news@shop.example", "--block"},
		{"mail", "sender-rules", "add", "--allow", "acme.example.com", "--mailbox", "jo", "@partner.example.net"},
		{"mail", "sender-rules", "remove", "R1"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	for _, want := range []string{"Job J2: complete.\n", "Job J3: complete.\n", allowWarning + "\n"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("output does not have %q:\n%s", want, out)
		}
	}
	// An error of the panel names the sender, not its position in the list.
	err := a.dispatch(ctx, []string{"mail", "sender-rules", "add", "acme.example.com", "@other.example", "news@shop.example", "--mailbox", "info@acme.example.com", "--block"})
	if err == nil || err.Error() != "news@shop.example: There is a rule for news@shop.example already. Remove it first." {
		t.Errorf("err = %v", err)
	}
	for _, args := range [][]string{
		{"mail", "sender-rules", "list"},
		{"mail", "sender-rules", "acme.example.com", "extra"},
		{"mail", "sender-rules", "acme.example.com", "--mailbox", "nobody"},
		{"mail", "sender-rules", "acme.example.com", "--mailbox", "info@shop.example.com"},
		{"mail", "sender-rules", "other.example.com"},
		{"mail", "sender-rules", "add", "acme.example.com", "@spam.example"},
		{"mail", "sender-rules", "add", "acme.example.com", "@spam.example", "--block", "--allow"},
		{"mail", "sender-rules", "add", "acme.example.com", "--block"},
		{"mail", "sender-rules", "add", "acme.example.com", " ", "--block"},
		{"mail", "sender-rules", "add", "--block"},
		{"mail", "sender-rules", "add", "acme.example.com", "@spam.example", "--block", "--mailbox", "nobody"},
		{"mail", "sender-rules", "remove"},
		{"mail", "sender-rules", "remove", "R1", "R2"},
		{"mail", "sender-rules", "remove", "NONE"},
	} {
		if err := a.dispatch(ctx, args); err == nil {
			t.Errorf("%v must be an error", args)
		}
	}
	want = []string{
		`POST /api/v1/mail/domains/MD1/sender-rules {"action":"block","mailboxId":null,"senders":["news@shop.example","@spam.example"]}`,
		`POST /api/v1/mail/domains/MD1/sender-rules {"action":"allow","mailboxId":"MB2","senders":["@partner.example.net"]}`,
		"DELETE /api/v1/mail/sender-rules/R1",
		`POST /api/v1/mail/domains/MD1/sender-rules {"action":"block","mailboxId":"MB1","senders":["@other.example","news@shop.example"]}`,
		"DELETE /api/v1/mail/sender-rules/NONE",
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}

	// With --json, the list of a domain with no rules is an empty list. --no-wait shows the job.
	j, jsonOut := testApp(srv)
	if err := j.dispatch(ctx, []string{"--json", "mail", "sender-rules", "shop.example.com"}); err != nil {
		t.Fatal(err)
	}
	if strings.TrimSpace(jsonOut.String()) != "[]" {
		t.Errorf("output:\n%s", jsonOut)
	}
	n, noWaitOut := testApp(srv)
	if err := n.dispatch(ctx, []string{"--no-wait", "mail", "sender-rules", "remove", "R1"}); err != nil {
		t.Fatal(err)
	}
	if noWaitOut.String() != "Job J3 is in the queue: Remove sender rule of acme.example.com\n" {
		t.Errorf("output:\n%s", noWaitOut)
	}
}
