package main

import (
	"bytes"
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

func TestMCPServesTheToolsOnStdinAndStdout(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		switch r.URL.Path {
		case "/api/v1/me":
			w.Write([]byte(`{"role":"owner","scopes":["websites:read"]}`))
		case "/api/v1/websites":
			// A name with a control character: the JSON on stdout must stay valid.
			w.Write([]byte(`{"data":[{"id":"W1","name":"acme\u001b.example\u0085"}]}`))
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer srv.Close()
	var stdout, stderr bytes.Buffer
	a := &app{out: &stdout, err: &stderr, api: client.New(srv.URL, "cft_test"), poll: time.Millisecond}
	a.in = strings.NewReader(strings.Join([]string{
		`{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}`,
		`{"jsonrpc":"2.0","method":"notifications/initialized"}`,
		`{"jsonrpc":"2.0","id":2,"method":"tools/list"}`,
		`{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_websites","arguments":{}}}`,
	}, "\n"))
	if err := a.dispatch(context.Background(), []string{"mcp"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(stdout.String()), "\n")
	if len(lines) != 3 {
		t.Fatalf("stdout:\n%s", stdout.String())
	}
	for _, line := range lines {
		if !json.Valid([]byte(line)) {
			t.Errorf("not JSON: %q", line)
		}
	}
	if !strings.Contains(lines[1], `"name":"list_websites"`) || strings.Contains(lines[1], "set_website_power") {
		t.Errorf("tools/list = %s", lines[1])
	}
	if !strings.Contains(lines[2], `acme\\u001b.example`) || strings.Contains(stdout.String(), `\x1b`) {
		t.Errorf("tools/call = %s", lines[2])
	}
	if !strings.Contains(stderr.String(), "cf mcp: list_websites: GET /websites") {
		t.Errorf("stderr = %s", stderr.String())
	}
}

func TestMCPFlags(t *testing.T) {
	var out bytes.Buffer
	a := &app{out: &out, err: &out}
	// The help needs no sign-in.
	for _, args := range [][]string{{"mcp", "--help"}, {"mcp", "help"}} {
		out.Reset()
		if err := a.dispatch(context.Background(), args); err != nil || !strings.Contains(out.String(), "claude mcp add cloudfactory") || !strings.Contains(out.String(), "claude_desktop_config.json") {
			t.Errorf("%v: err = %v, out = %s", args, err, out.String())
		}
	}
	a.api = client.New("http://127.0.0.1:1", "cft_test")
	if err := a.dispatch(context.Background(), []string{"mcp", "--tools", "list_websites,drop_database"}); err == nil || !strings.Contains(err.Error(), "drop_database") {
		t.Errorf("--tools: %v", err)
	}
	if err := a.dispatch(context.Background(), []string{"mcp", "serve"}); err == nil {
		t.Error("an argument was accepted")
	}
	if !builtin["mcp"] {
		t.Error("a plugin can replace cf mcp")
	}
	if !strings.Contains(usage, "cf mcp [--allow-writes]") {
		t.Error("cf help does not list cf mcp")
	}
}
