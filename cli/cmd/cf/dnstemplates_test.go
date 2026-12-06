package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// templatePanel answers like the panel API for the DNS templates and for a new zone. It records
// each request that is not a read of /me as "METHOD path body".
func templatePanel(t *testing.T, role string) (*httptest.Server, *[]string) {
	var calls []string
	const template = `{"records":[{"name":"@","type":"MX","ttl":3600,"value":"{mailHost}","priority":10,"proxied":null},` +
		`{"name":"www","type":"CNAME","ttl":3600,"value":"{domain}","priority":null,"proxied":true}],` +
		`"variables":{"domain":null,"ipv4":null,"ipv6":null,"mailHost":"mail.northwind.example.com"},"fallbackRecords":4,"updatedAt":"2026-11-14T10:00:00+00:00"}`
	const zone = `{"id":"Z1","name":"example.com","customerId":"C1","status":"pending","serial":1,"recordCount":3,"nameServers":["ns1.panel.example"],` +
		`"delegation":{"state":"unknown","nameServers":[],"checkedAt":null},"dnssec":{"enabled":false,"ds":null,"dnskey":null},"servers":[]}`
	const result = `{"added":[{"line":1,"name":"@","type":"MX","value":"mail.northwind.example.com","ttl":3600,"priority":10,"proxied":null}],` +
		`"skipped":[{"line":2,"text":"www 3600 CNAME example.com","code":"website","reason":"The panel made the address records of this name for a website on this panel. The website keeps them."}]}`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		path := strings.TrimPrefix(r.URL.Path, "/api/v1")
		if path != "/me" {
			calls = append(calls, strings.TrimSpace(r.Method+" "+path+" "+string(body)))
		}
		switch {
		case path == "/me":
			w.Write([]byte(`{"id":"U1","role":"` + role + `"}`))
		case path == "/brand/dns-template" && role != "reseller":
			w.WriteHeader(http.StatusForbidden)
			w.Write([]byte(`{"message":"Only a reseller has a DNS template of its own."}`))
		case (path == "/brand/dns-template" || path == "/brand/default/dns-template") && r.Method == http.MethodGet:
			w.Write([]byte(template))
		case path == "/brand/dns-template" || path == "/brand/default/dns-template":
			w.Write([]byte(`{"records":[],"variables":{"mailHost":null},"fallbackRecords":null,"updatedAt":null}`))
		case path == "/dns-zones" && r.Method == http.MethodPost:
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"zone":` + zone + `,"template":` + result + `,"jobs":[]}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"not found"}`))
		}
	}))
	return srv, &calls
}

func TestDnsTemplate(t *testing.T) {
	srv, calls := templatePanel(t, "reseller")
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"dns", "template"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 4 || row(lines[0]) != "NAME TYPE VALUE PRIORITY TTL PROXIED" || row(lines[1]) != "@ MX {mailHost} 10 3600 -" ||
		row(lines[2]) != "www CNAME {domain} - 3600 yes" || lines[3] != "Variables: {domain}, {ipv4}, {ipv6} and {mailHost} (now mail.northwind.example.com)." {
		t.Errorf("output:\n%s", out)
	}
	if len(*calls) != 1 || (*calls)[0] != "GET /brand/dns-template" {
		t.Errorf("calls: %v", *calls)
	}

	// The file can be the output of "cf dns template --json", or a list of records.
	dir := t.TempDir()
	object := filepath.Join(dir, "template.json")
	list := filepath.Join(dir, "list.json")
	os.WriteFile(object, []byte(`{"records":[{"name":"@","type":"TXT","value":"v=spf1 mx -all"}],"variables":{}}`), 0o600)
	os.WriteFile(list, []byte(`[]`), 0o600)
	for _, tc := range []struct {
		args []string
		want string
	}{
		{[]string{"dns", "template", "--file", object}, `PUT /brand/dns-template {"records":[{"name":"@","type":"TXT","value":"v=spf1 mx -all"}]}`},
		{[]string{"dns", "template", "--file", list}, `PUT /brand/dns-template {"records":[]}`},
		{[]string{"dns", "template", "--default"}, `GET /brand/default/dns-template`},
	} {
		*calls = nil
		out.Reset()
		if err := a.dispatch(ctx, tc.args); err != nil {
			t.Errorf("%v: %v", tc.args, err)
		}
		if len(*calls) != 1 || (*calls)[0] != tc.want {
			t.Errorf("%v: calls %v", tc.args, *calls)
		}
	}
	if !strings.Contains(out.String(), "Variables:") {
		t.Errorf("output:\n%s", out)
	}

	bad := filepath.Join(dir, "bad.json")
	os.WriteFile(bad, []byte(`{"name":"@"}`), 0o600)
	for _, args := range [][]string{{"dns", "template", "--file", bad}, {"dns", "template", "--file", filepath.Join(dir, "none.json")}, {"dns", "template", "extra"}} {
		*calls = nil
		if err := a.dispatch(ctx, args); err == nil {
			t.Errorf("%v: no error", args)
		}
		if len(*calls) != 0 {
			t.Errorf("%v: calls %v", args, *calls)
		}
	}
}

// An administrator has the default template, with or without --default.
func TestDnsTemplateOfAnAdministrator(t *testing.T) {
	srv, calls := templatePanel(t, "administrator")
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"dns", "template"}); err != nil {
		t.Fatal(err)
	}
	if len(*calls) != 1 || (*calls)[0] != "GET /brand/default/dns-template" {
		t.Errorf("calls: %v", *calls)
	}
	if lines := strings.Split(out.String(), "\n"); len(lines) < 3 || row(lines[2]) != "www CNAME {domain} - 3600 yes" {
		t.Errorf("output:\n%s", out)
	}
}

func TestDnsCreateWithTheTemplate(t *testing.T) {
	srv, calls := templatePanel(t, "owner")
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"dns", "create", "example.com"}); err != nil {
		t.Fatal(err)
	}
	if len(*calls) != 1 || (*calls)[0] != `POST /dns-zones {"name":"example.com"}` {
		t.Errorf("calls: %v", *calls)
	}
	want := "The zone got 1 record of the DNS template. The panel did not add 1 record.\n" +
		"Record 2: The panel made the address records of this name for a website on this panel. The website keeps them.\n" +
		"  www 3600 CNAME example.com\n"
	if !strings.Contains(out.String(), want) {
		t.Errorf("output:\n%s", out)
	}

	*calls = nil
	if err := a.dispatch(ctx, []string{"dns", "create", "example.com", "--no-template"}); err != nil {
		t.Fatal(err)
	}
	if len(*calls) != 1 || (*calls)[0] != `POST /dns-zones {"applyTemplate":false,"name":"example.com"}` {
		t.Errorf("calls: %v", *calls)
	}
}
