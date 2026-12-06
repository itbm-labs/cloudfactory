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

// cachePanel answers like the panel API for the page cache of one website.
func cachePanel(t *testing.T) (*httptest.Server, *[]siteCall) {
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
			w.Write([]byte(`{"data":[{"id":"W1","name":"acme.example","status":"running","domains":[{"name":"acme.example","kind":"primary"}]}]}`))
		case "GET /websites/W1/cache":
			w.Write([]byte(`{"cache":{"enabled":true,"ttlSeconds":600,"exclude":["/members/"]},"planAllows":true}`))
		case "PATCH /websites/W1/cache":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"cache":{"enabled":true,"ttlSeconds":600,"exclude":[]},"planAllows":true,"job":null}`))
		case "POST /websites/W1/cache/purge":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"job":{"id":"J1","title":"Purge the page cache","state":"queued"}}`))
		case "GET /jobs/J1":
			w.Write([]byte(`{"data":{"id":"J1","title":"Purge the page cache","state":"succeeded","steps":["Purge the page cache"],"step":1}}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestCache(t *testing.T) {
	srv, calls := cachePanel(t)
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"cache", "show", "acme.example"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"Page cache: on", "Time in the cache: 10m0s", "Excluded paths: /members/"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("show: no %q in\n%s", want, out)
		}
	}

	// Each command sends only the parts that it changes. An added path keeps the others.
	cases := []struct {
		args   []string
		method string
		body   map[string]any
	}{
		{[]string{"on", "acme.example", "--ttl", "1h"}, http.MethodPatch, map[string]any{"enabled": true, "ttlSeconds": float64(3600)}},
		{[]string{"on", "acme.example"}, http.MethodPatch, map[string]any{"enabled": true}},
		{[]string{"off", "acme.example"}, http.MethodPatch, map[string]any{"enabled": false}},
		{[]string{"ttl", "acme.example", "120"}, http.MethodPatch, map[string]any{"ttlSeconds": float64(120)}},
		{[]string{"exclude", "acme.example", "--add", "/shop/", "--remove", "/members/"}, http.MethodPatch, map[string]any{"exclude": []any{"/shop/"}}},
		{[]string{"exclude", "acme.example", "--none"}, http.MethodPatch, map[string]any{"exclude": []any{}}},
		{[]string{"purge", "acme.example"}, http.MethodPost, nil},
	}
	for _, c := range cases {
		if err := a.dispatch(ctx, append([]string{"cache"}, c.args...)); err != nil {
			t.Fatalf("%v: %v", c.args, err)
		}
		// The last change. A command with a job reads the job after it.
		var last siteCall
		for _, call := range *calls {
			if call.Method != http.MethodGet {
				last = call
			}
		}
		if last.Method != c.method || !reflect.DeepEqual(last.Body, c.body) {
			t.Errorf("%v: sent %s %v, want %s %v", c.args, last.Method, last.Body, c.method, c.body)
		}
	}

	for _, bad := range [][]string{{"exclude", "acme.example"}, {"ttl", "acme.example"}, {"ttl", "acme.example", "1.5s"}, {"on", "acme.example", "--ttl", "soon"}, {"clear", "acme.example"}} {
		if err := a.dispatch(ctx, append([]string{"cache"}, bad...)); err == nil {
			t.Errorf("%v: no error", bad)
		}
	}
}
