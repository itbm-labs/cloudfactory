package main

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
)

// forwardersPanel answers like the panel API for the log forwarders of one website.
func forwardersPanel(t *testing.T) (*httptest.Server, *[]siteCall, *int) {
	t.Helper()
	var calls []siteCall
	limit := 3
	forwarder := `{"id":"F1","kind":"loki","name":"Grafana Cloud","url":"https://logs-prod-012.grafana.net/loki/api/v1/push","sources":["access","error"],"enabled":true,"hasCredentials":true,"createdAt":"2026-11-20T10:00:00+00:00","state":{"sent":18240,"dropped":12,"lastError":"status 503","lastSentAt":"2026-11-29T09:59:58Z"}}`
	job := `{"id":"J1","title":"Add a log forwarder","state":"succeeded","steps":["Save the log forwarders"],"step":1}`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		call := siteCall{Method: r.Method, Path: strings.TrimPrefix(r.URL.Path, "/api/v1"), Query: r.URL.RawQuery}
		if b, _ := io.ReadAll(r.Body); len(b) > 0 {
			json.Unmarshal(b, &call.Body)
		}
		calls = append(calls, call)
		w.Header().Set("Content-Type", "application/json")
		switch key := r.Method + " " + call.Path; key {
		case "GET /websites":
			w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","status":"running","domains":[]}]}`))
		case "GET /websites/W1/log-forwarders":
			fmt.Fprintf(w, `{"data":[%s],"limit":%d}`, forwarder, limit)
		case "POST /websites/W1/log-forwarders":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"logForwarder":` + forwarder + `,"job":` + job + `}`))
		case "PATCH /websites/W1/log-forwarders/F1":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"logForwarder":` + forwarder + `,"job":` + job + `}`))
		case "DELETE /websites/W1/log-forwarders/F1":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"job":` + job + `}`))
		case "POST /websites/W1/log-forwarders/F1/test":
			w.Write([]byte(`{"ok":true}`))
		case "POST /websites/W1/log-forwarders/F2/test":
			w.WriteHeader(http.StatusUnprocessableEntity)
			w.Write([]byte(`{"message":"The destination did not accept the test entry: status 401","errors":{"url":["The destination did not accept the test entry: status 401"]}}`))
		case "GET /jobs/J1":
			w.Write([]byte(`{"data":` + job + `}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls, &limit
}

func TestLogForwarders(t *testing.T) {
	srv, calls, limit := forwardersPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"logs", "forwarders", "list", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	for _, s := range []string{"F1", "loki", "Grafana Cloud", "access,error", "18240", "12", "status 503", "permits 3 log forwarders."} {
		if !strings.Contains(out.String(), s) {
			t.Errorf("list does not show %q:\n%s", s, out)
		}
	}
	for n, want := range map[int]string{1: "The plan of the website permits 1 log forwarder.\n", 0: "The plan of the website does not include log forwarding.\n"} {
		*limit = n
		out.Reset()
		if err := a.dispatch(ctx, []string{"logs", "forwarders", "list", "shop.example"}); err != nil {
			t.Fatal(err)
		}
		if !strings.HasSuffix(out.String(), want) {
			t.Errorf("limit %d:\n%s", n, out)
		}
	}

	// The password comes from the standard input, not from an argument.
	out.Reset()
	a.in = strings.NewReader("glc_secret\n")
	if err := a.dispatch(ctx, []string{"logs", "forwarders", "add", "shop.example", "--kind", "loki", "--name", "Grafana Cloud",
		"--url", "https://logs-prod-012.grafana.net/loki/api/v1/push", "--source", "access, error", "--user", "123456", "--tenant", "team-a"}); err != nil {
		t.Fatal(err)
	}
	want := map[string]any{
		"kind": "loki", "name": "Grafana Cloud", "url": "https://logs-prod-012.grafana.net/loki/api/v1/push", "sources": []any{"access", "error"}, "enabled": true,
		"credentials": map[string]any{"username": "123456", "password": "glc_secret", "tenant": "team-a"},
	}
	if c := lastSite(calls); c.Method != http.MethodPost || c.Path != "/websites/W1/log-forwarders" || !reflect.DeepEqual(c.Body, want) {
		t.Errorf("add = %+v", c)
	}
	if !strings.Contains(out.String(), "complete") {
		t.Errorf("add does not wait for the job:\n%s", out)
	}

	// An HTTP forwarder with a header. The value of the header comes from CF_LOG_SECRET.
	t.Setenv("CF_LOG_SECRET", "Bearer xaat-1")
	if err := a.dispatch(ctx, []string{"logs", "forwarders", "add", "shop.example", "--kind", "http", "--name", "Axiom",
		"--url", "https://api.axiom.co/v1/datasets/web/ingest", "--header", "Authorization", "--off"}); err != nil {
		t.Fatal(err)
	}
	if c := lastSite(calls); !reflect.DeepEqual(c.Body["credentials"], map[string]any{"headerName": "Authorization", "headerValue": "Bearer xaat-1"}) || c.Body["enabled"] != false ||
		!reflect.DeepEqual(c.Body["sources"], []any{"access", "output", "error"}) {
		t.Errorf("add http = %+v", c.Body)
	}
	// A Loki server of your own can have a tenant and no authentication.
	if err := a.dispatch(ctx, []string{"logs", "forwarders", "add", "shop.example", "--kind", "loki", "--name", "Loki",
		"--url", "https://loki.acme.example/loki/api/v1/push", "--tenant", "team-a"}); err != nil {
		t.Fatal(err)
	}
	if c := lastSite(calls); !reflect.DeepEqual(c.Body["credentials"], map[string]any{"tenant": "team-a"}) {
		t.Errorf("add loki with a tenant = %+v", c.Body)
	}
	// A syslog forwarder has no credentials.
	if err := a.dispatch(ctx, []string{"logs", "forwarders", "add", "shop.example", "--kind", "syslog", "--name", "Papertrail", "--url", "syslog+tls://logs5.papertrailapp.com:21234"}); err != nil {
		t.Fatal(err)
	}
	if c := lastSite(calls); c.Body["credentials"] != nil {
		t.Errorf("add syslog = %+v", c.Body)
	}

	n := len(*calls)
	for _, args := range [][]string{
		{"--kind", "loki", "--name", "x"},
		{"--kind", "syslog", "--name", "x", "--url", "syslog+tls://a.example:6514", "--user", "u"},
		{"--kind", "loki", "--name", "x", "--url", "https://a.example/loki/api/v1/push", "--header", "X-Key"},
		{"--kind", "loki", "--name", "x", "--url", "https://a.example/loki/api/v1/push", "--user", "u", "--token"},
		{"--kind", "http", "--name", "x", "--url", "https://a.example/ingest", "--tenant", "t"},
	} {
		if err := a.dispatch(ctx, append([]string{"logs", "forwarders", "add", "shop.example"}, args...)); err == nil {
			t.Errorf("%v: accepted", args)
		}
	}
	for _, c := range (*calls)[n:] {
		if c.Method != http.MethodGet {
			t.Errorf("a refused command sent %+v", c)
		}
	}

	// On and off.
	for _, on := range []bool{false, true} {
		flag := map[bool]string{true: "--on", false: "--off"}[on]
		if err := a.dispatch(ctx, []string{"logs", "forwarders", "set", "shop.example", "F1", flag}); err != nil {
			t.Fatal(err)
		}
		if c := lastSite(calls); c.Method != http.MethodPatch || c.Path != "/websites/W1/log-forwarders/F1" || !reflect.DeepEqual(c.Body, map[string]any{"enabled": on}) {
			t.Errorf("set %s = %+v", flag, c)
		}
	}
	n = len(*calls)
	for _, args := range [][]string{{"F1"}, {"F1", "--on", "--off"}, {}} {
		if err := a.dispatch(ctx, append([]string{"logs", "forwarders", "set", "shop.example"}, args...)); err == nil {
			t.Errorf("set %v: accepted", args)
		}
	}
	for _, c := range (*calls)[n:] {
		if c.Method != http.MethodGet {
			t.Errorf("a refused command sent %+v", c)
		}
	}

	out.Reset()
	if err := a.dispatch(ctx, []string{"logs", "forwarders", "test", "shop.example", "F1"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "accepted the test entry") {
		t.Errorf("test:\n%s", out)
	}
	if err := a.dispatch(ctx, []string{"logs", "forwarders", "test", "shop.example", "F2"}); err == nil || !strings.Contains(err.Error(), "status 401") {
		t.Errorf("a failed test: %v", err)
	}

	if err := a.dispatch(ctx, []string{"logs", "forwarders", "remove", "shop.example", "F1"}); err != nil {
		t.Fatal(err)
	}
	if c := lastSite(calls); c.Method != http.MethodDelete || c.Path != "/websites/W1/log-forwarders/F1" {
		t.Errorf("remove = %+v", c)
	}
	if err := a.dispatch(ctx, []string{"logs", "forwarders", "remove", "shop.example"}); err == nil {
		t.Error("remove with no ID is accepted")
	}
	if err := a.dispatch(ctx, []string{"logs", "forwarders", "start", "shop.example"}); err == nil {
		t.Error("an unknown command is accepted")
	}

	if err := a.dispatch(ctx, []string{"logs", "forwarders"}); err == nil || !strings.Contains(err.Error(), "list, add, set, remove or test") {
		t.Errorf("no command: %v", err)
	}
}
