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

// maintenancePanel answers like the panel API for the maintenance mode of one website.
func maintenancePanel(t *testing.T) (*httptest.Server, *[]siteCall) {
	t.Helper()
	var calls []siteCall
	state := `{"maintenance":{"enabled":true,"allow":["192.0.2.10"],"message":null,"since":"2026-11-29T09:00:00Z"},"yourAddress":"203.0.113.7"}`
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
		case "GET /websites/W1/maintenance":
			w.Write([]byte(state))
		case "PATCH /websites/W1/maintenance":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"maintenance":{"enabled":true,"allow":[],"message":null,"since":null},"job":null}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestMaintenance(t *testing.T) {
	srv, calls := maintenancePanel(t)
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"maintenance", "show", "acme.example"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"Maintenance mode: on since 2026-11-29T09:00:00Z", "Allowed addresses: 192.0.2.10", "Message: the message of the brand"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("show: no %q in\n%s", want, out)
		}
	}

	// Each command sends only the parts that it changes. An added address keeps the others.
	cases := []struct {
		args []string
		body map[string]any
	}{
		{[]string{"on", "acme.example", "--allow", "198.51.100.0/24", "--allow-me", "--message", "Back at 14:00."}, map[string]any{"enabled": true, "allow": []any{"192.0.2.10", "198.51.100.0/24", "203.0.113.7"}, "message": "Back at 14:00."}},
		{[]string{"on", "acme.example"}, map[string]any{"enabled": true}},
		{[]string{"off", "acme.example"}, map[string]any{"enabled": false}},
		{[]string{"allow", "acme.example", "--remove", "192.0.2.10", "--add", "203.0.113.0/24"}, map[string]any{"allow": []any{"203.0.113.0/24"}}},
		{[]string{"allow", "acme.example", "--none"}, map[string]any{"allow": []any{}}},
		{[]string{"message", "acme.example", "Back", "soon."}, map[string]any{"message": "Back soon."}},
		{[]string{"message", "acme.example", "--brand"}, map[string]any{"message": nil}},
	}
	for _, c := range cases {
		if err := a.dispatch(ctx, append([]string{"maintenance"}, c.args...)); err != nil {
			t.Fatalf("%v: %v", c.args, err)
		}
		last := (*calls)[len(*calls)-1]
		if last.Method != http.MethodPatch || !reflect.DeepEqual(last.Body, c.body) {
			t.Errorf("%v: sent %s %v, want %v", c.args, last.Method, last.Body, c.body)
		}
	}

	for _, bad := range [][]string{{"allow", "acme.example"}, {"message", "acme.example"}, {"message", "acme.example", "--brand", "text"}, {"pause", "acme.example"}} {
		if err := a.dispatch(ctx, append([]string{"maintenance"}, bad...)); err == nil {
			t.Errorf("%v: no error", bad)
		}
	}
}
