package main

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
)

// panelOnlyPanel answers like the panel API for the panel-only mode of one website.
func panelOnlyPanel(t *testing.T) (*httptest.Server, *[]siteCall) {
	t.Helper()
	var calls []siteCall
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		call := siteCall{Method: r.Method, Path: strings.TrimPrefix(r.URL.Path, "/api/v1"), Query: r.URL.RawQuery}
		if b, _ := io.ReadAll(r.Body); len(b) > 0 {
			json.Unmarshal(b, &call.Body)
		}
		calls = append(calls, call)
		w.Header().Set("Content-Type", "application/json")
		switch key := r.Method + " " + call.Path; key {
		case "GET /websites":
			w.Write([]byte(`{"data":[{"id":"W1","name":"intranet.example","status":"running","domains":[{"name":"intranet.example","kind":"primary"}]}]}`))
		case "GET /websites/W1/access":
			w.Write([]byte(`{"access":{"panelOnly":true}}`))
		case "PATCH /websites/W1/access":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"access":{"panelOnly":true},"job":null}`))
		case "POST /websites/W1/access/sign-out":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"job":{"id":"J1","title":"Sign out all users of the website","state":"queued"}}`))
		case "GET /jobs/J1":
			w.Write([]byte(`{"data":{"id":"J1","title":"Sign out all users of the website","state":"succeeded","steps":["Set edge proxy settings"],"step":1}}`))
		case "POST /websites/W1/access/ticket":
			w.Write([]byte(`{"url":"https://intranet.example/.cloudfactory/sign-in?t=1.2.3.4&to=%2Fdocs%2F"}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestPanelOnly(t *testing.T) {
	srv, calls := panelOnlyPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"panel-only", "show", "intranet.example"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Panel users only: on") {
		t.Errorf("show: %s", out)
	}

	cases := []struct {
		args   []string
		method string
		path   string
		body   map[string]any
	}{
		{[]string{"on", "intranet.example"}, http.MethodPatch, "/websites/W1/access", map[string]any{"panelOnly": true}},
		{[]string{"off", "intranet.example"}, http.MethodPatch, "/websites/W1/access", map[string]any{"panelOnly": false}},
		{[]string{"sign-out", "intranet.example"}, http.MethodPost, "/websites/W1/access/sign-out", nil},
		{[]string{"open", "intranet.example"}, http.MethodPost, "/websites/W1/access/ticket", map[string]any{"to": nil}},
		{[]string{"open", "intranet.example", "docs/"}, http.MethodPost, "/websites/W1/access/ticket", map[string]any{"to": "https://intranet.example/docs/"}},
	}
	for _, c := range cases {
		if err := a.dispatch(ctx, append([]string{"panel-only"}, c.args...)); err != nil {
			t.Fatalf("%v: %v", c.args, err)
		}
		// The last change. A command with a job reads the job after it.
		var last siteCall
		for _, call := range *calls {
			if call.Method != http.MethodGet {
				last = call
			}
		}
		if last.Method != c.method || last.Path != c.path || !reflect.DeepEqual(last.Body, c.body) {
			t.Errorf("%v: sent %s %s %v, want %s %s %v", c.args, last.Method, last.Path, last.Body, c.method, c.path, c.body)
		}
	}
	// The address of the ticket is on a line of its own, so a script can read it.
	if !strings.Contains(out.String(), "\nhttps://intranet.example/.cloudfactory/sign-in?t=1.2.3.4&to=%2Fdocs%2F\n") {
		t.Errorf("open: %q", out)
	}
	if err := a.dispatch(ctx, []string{"panel-only", "lock", "intranet.example"}); err == nil {
		t.Error("an unknown command has no error")
	}
}
