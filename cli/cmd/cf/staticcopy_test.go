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

// staticCopyPanel answers like the panel API for the static copy of one website.
func staticCopyPanel(t *testing.T) (*httptest.Server, *[]siteCall) {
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
			w.Write([]byte(`{"data":[{"id":"W1","name":"blog.example","status":"running","domains":[{"name":"blog.example","kind":"primary"}]}]}`))
		case "GET /websites/W1/static-copy":
			w.Write([]byte(`{"staticCopy":{"serving":true,"publishedAt":"2026-11-29T10:00:00+00:00","files":214,"destinationUrl":"https://blog.example/"},"wordpress":true,"panelOnly":false}`))
		case "PATCH /websites/W1/static-copy":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"staticCopy":{"serving":true},"job":null}`))
		case "POST /websites/W1/static-copy/publish":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"job":{"id":"J1","title":"Publish static copy","state":"queued"}}`))
		case "GET /jobs/J1":
			w.Write([]byte(`{"data":{"id":"J1","title":"Publish static copy","state":"succeeded","steps":["Install Staatic","Publish static copy","Purge page cache"],"step":3}}`))
		case "POST /websites/W1/access/ticket":
			w.Write([]byte(`{"url":"https://blog.example/.cloudfactory/sign-in?t=1.2.3.4&to=%2Fwp-admin%2F"}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestStaticCopy(t *testing.T) {
	srv, calls := staticCopyPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"static-copy", "show", "blog.example"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "214 files, for https://blog.example/") || !strings.Contains(out.String(), "Visitors: they get the static copy") {
		t.Errorf("show: %s", out)
	}
	cases := []struct {
		args   []string
		method string
		path   string
		body   map[string]any
	}{
		{[]string{"publish", "blog.example"}, http.MethodPost, "/websites/W1/static-copy/publish", nil},
		{[]string{"on", "blog.example"}, http.MethodPatch, "/websites/W1/static-copy", map[string]any{"serving": true}},
		{[]string{"off", "blog.example"}, http.MethodPatch, "/websites/W1/static-copy", map[string]any{"serving": false}},
		{[]string{"open", "blog.example"}, http.MethodPost, "/websites/W1/access/ticket", map[string]any{"to": "https://blog.example/wp-admin/"}},
		{[]string{"open", "blog.example", "about/"}, http.MethodPost, "/websites/W1/access/ticket", map[string]any{"to": "https://blog.example/about/"}},
	}
	for _, c := range cases {
		if err := a.dispatch(ctx, append([]string{"static-copy"}, c.args...)); err != nil {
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
	if !strings.Contains(out.String(), "\nhttps://blog.example/.cloudfactory/sign-in?t=1.2.3.4&to=%2Fwp-admin%2F\n") {
		t.Errorf("open: %q", out)
	}
	if err := a.dispatch(ctx, []string{"static-copy", "delete", "blog.example"}); err == nil {
		t.Error("an unknown command has no error")
	}
}
