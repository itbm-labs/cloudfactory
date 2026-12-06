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

// sftpPanel answers for three websites, with the SFTP access as the panel API gives it, and keeps
// the bodies of the changes.
func sftpPanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		w.Header().Set("Content-Type", "application/json")
		if r.Method == http.MethodGet && r.URL.Path == "/api/v1/websites" {
			w.Write([]byte(`{"data":[` +
				`{"id":"W1","name":"acme.example","status":"running","sftp":{"enabled":true,"shell":true,"host":"web-1.panel.example","port":2222,"username":"acmeexam_322a","authorizedKeys":["ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIA olu@laptop"]}},` +
				`{"id":"W2","name":"shop.example","status":"running","sftp":{"enabled":true,"shell":false,"host":"web-1.panel.example","port":2222,"username":"shopexam_1c16","authorizedKeys":["ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIA olu@laptop"]}},` +
				`{"id":"W3","name":"old.example","status":"stopped","sftp":{"enabled":false,"shell":true,"host":"web-2.panel.example","port":22,"username":"oldacme_ab58","authorizedKeys":[]}}` +
				`]}`))
			return
		}
		calls = append(calls, r.Method+" "+r.URL.Path+" "+strings.TrimSpace(string(body)))
		w.WriteHeader(http.StatusAccepted)
		w.Write([]byte(`{"job":null}`))
	}))
	return srv, &calls
}

func TestSftpGetShowsTheShellAndTheSSHCommand(t *testing.T) {
	srv, _ := sftpPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"sftp", "get", "acme.example"}); err != nil {
		t.Fatal(err)
	}
	want := "SFTP:     on\nShell:    on\nAddress:  sftp://acmeexam_322a@web-1.panel.example:2222\nSSH:      ssh -p 2222 acmeexam_322a@web-1.panel.example\nSSH keys: 1 (SFTP accepts keys only)\n  ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIA olu@laptop\n"
	if out.String() != want {
		t.Errorf("output:\n%s\nwant:\n%s", out, want)
	}

	// With no shell, there is no SSH command.
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"sftp", "get", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Shell:    off\n") || strings.Contains(out.String(), "SSH:") {
		t.Errorf("output:\n%s", out)
	}

	// A shell with SFTP off has no effect, and there is no SSH command.
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"sftp", "get", "old.example"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Shell:    on (it has no effect while SFTP is off)\n") || strings.Contains(out.String(), "SSH:") {
		t.Errorf("output:\n%s", out)
	}
}

func TestSftpGetJSONHasTheShell(t *testing.T) {
	srv, _ := sftpPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	a.json = true
	if err := a.dispatch(context.Background(), []string{"sftp", "get", "acme.example"}); err != nil {
		t.Fatal(err)
	}
	var got map[string]any
	if err := json.Unmarshal(out.Bytes(), &got); err != nil {
		t.Fatalf("%v: %s", err, out)
	}
	if got["enabled"] != true || got["shell"] != true || got["port"] != 2222.0 || got["username"] != "acmeexam_322a" {
		t.Errorf("JSON: %s", out)
	}
}

func TestSshCommandLeavesOutPort22(t *testing.T) {
	if got := sshCommand("acme_x7k2", "web-01.example.com", 22); got != "ssh acme_x7k2@web-01.example.com" {
		t.Errorf("port 22: %q", got)
	}
	if got := sshCommand("acme_x7k2", "web-01.example.com", 2200); got != "ssh -p 2200 acme_x7k2@web-01.example.com" {
		t.Errorf("port 2200: %q", got)
	}
}

func TestSftpSetSendsTheShellOnlyWhenAFlagGivesIt(t *testing.T) {
	srv, calls := sftpPanel(t)
	defer srv.Close()
	a, _ := testApp(srv)
	for _, c := range []struct {
		args []string
		want map[string]any
	}{
		{[]string{"shop.example", "--shell"}, map[string]any{"enabled": true, "shell": true}},
		{[]string{"acme.example", "--no-shell"}, map[string]any{"enabled": true, "shell": false}},
		{[]string{"old.example", "--on", "--no-shell"}, map[string]any{"enabled": true, "shell": false}},
		// With no flag for the shell, the website keeps its SSH shell.
		{[]string{"acme.example", "--off"}, map[string]any{"enabled": false}},
		{[]string{"shop.example", "--no-keys"}, map[string]any{"enabled": true, "authorizedKeys": []any{}}},
	} {
		n := len(*calls)
		if err := a.dispatch(context.Background(), append([]string{"sftp", "set"}, c.args...)); err != nil {
			t.Fatalf("%v: %v", c.args, err)
		}
		if len(*calls) != n+1 {
			t.Fatalf("%v: calls = %v", c.args, *calls)
		}
		call := (*calls)[n]
		path, body, _ := strings.Cut(call, " {")
		var got map[string]any
		if err := json.Unmarshal([]byte("{"+body), &got); err != nil {
			t.Fatalf("%v: %v: %s", c.args, err, call)
		}
		if !strings.HasPrefix(path, "PUT /api/v1/websites/W") || !strings.HasSuffix(path, "/sftp") {
			t.Errorf("%v: request %s", c.args, path)
		}
		if len(got) != len(c.want) {
			t.Errorf("%v: body %v, want %v", c.args, got, c.want)
		}
		for k, v := range c.want {
			if gotJSON, _ := json.Marshal(got[k]); string(gotJSON) != mustJSON(v) {
				t.Errorf("%v: %s = %s, want %s", c.args, k, gotJSON, mustJSON(v))
			}
		}
	}
}

func TestSftpSetRefusesShellAndNoShellTogether(t *testing.T) {
	srv, calls := sftpPanel(t)
	defer srv.Close()
	a, _ := testApp(srv)
	err := a.dispatch(context.Background(), []string{"sftp", "set", "acme.example", "--shell", "--no-shell"})
	if err == nil || err.Error() != "give --shell or --no-shell, not both" {
		t.Errorf("error: %v", err)
	}
	if len(*calls) != 0 {
		t.Errorf("the CLI sent a change: %v", *calls)
	}
}

func TestTheUsageNamesTheShellFlags(t *testing.T) {
	if !strings.Contains(usage, "cf sftp set WEBSITE [--on|--off] [--shell|--no-shell] [--key-file FILE]... [--no-keys]\n") {
		t.Error("the usage does not name --shell and --no-shell")
	}
}

func mustJSON(v any) string {
	b, _ := json.Marshal(v)
	return string(b)
}
