package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"runtime"
	"slices"
	"strings"
	"testing"
)

// serverGroupPanel answers like the panel API for two server groups and one server. It records
// each change as "METHOD path body".
func serverGroupPanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	groups := `{"data":[` +
		`{"id":"G1","name":"Europe","description":"The servers in the EU","placement":"fewest-websites","reserved":false,"servers":3,"plans":1},` +
		`{"id":"G2","name":"United States","description":null,"placement":"least-load","reserved":true,"servers":0,"plans":0}]}`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		if r.Method != http.MethodGet {
			calls = append(calls, strings.TrimSpace(r.Method+" "+r.URL.Path+" "+string(body)))
		}
		switch {
		case r.URL.Path == "/api/v1/server-groups" && r.Method == http.MethodGet:
			w.Write([]byte(groups))
		case r.URL.Path == "/api/v1/server-groups" && r.Method == http.MethodPost:
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(`{"id":"G3","name":"Asia","description":null,"placement":"random","reserved":true,"servers":0,"plans":0}`))
		case r.URL.Path == "/api/v1/server-groups/placement" && r.Method == http.MethodGet:
			w.Write([]byte(`{"policy":"fewest-websites"}`))
		case r.URL.Path == "/api/v1/server-groups/placement" && r.Method == http.MethodPut:
			w.Write([]byte(`{"policy":"least-load"}`))
		case r.URL.Path == "/api/v1/server-groups/G2" && r.Method == http.MethodPatch:
			w.Write([]byte(`{"id":"G2","name":"United States","description":null,"placement":"random","reserved":false,"servers":0,"plans":0}`))
		case r.URL.Path == "/api/v1/server-groups/G2" && r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusNoContent)
		case r.URL.Path == "/api/v1/server-groups/G1" && r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusUnprocessableEntity)
			w.Write([]byte(`{"message":"invalid","errors":{"group":["The server group Europe has 3 servers. Move the servers to a different group, or remove them from the group, first."]}}`))
		case r.URL.Path == "/api/v1/servers" && r.Method == http.MethodGet:
			w.Write([]byte(`{"data":[{"id":"S1","name":"web-1","state":"healthy","roles":["web"],"serverGroupId":"G1","acceptsWebsites":true}],"meta":{"current_page":1,"last_page":1,"total":1}}`))
		case r.URL.Path == "/api/v1/servers/S1" && r.Method == http.MethodPatch:
			w.Write([]byte(`{"id":"S1","name":"web-1","job":null}`))
		case r.URL.Path == "/api/v1/servers/join-tokens" && r.Method == http.MethodPost:
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(`{"token":"cfj_x","expiresAt":"2026-11-30T10:00:00+00:00","command":"curl -fsSL https://example.com/install.sh | sh -s -- --join cfj_x"}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	return srv, &calls
}

func TestServerGroupsList(t *testing.T) {
	srv, _ := serverGroupPanel(t)
	defer srv.Close()
	a, out := testApp(srv)

	if err := a.dispatch(context.Background(), []string{"server-groups", "list"}); err != nil {
		t.Fatal(err)
	}
	var lines []string
	for _, l := range strings.Split(strings.TrimSpace(out.String()), "\n") {
		lines = append(lines, row(l))
	}
	want := []string{
		"NAME PLACEMENT RESERVED SERVERS PLANS ID",
		"Europe fewest-websites no 3 1 G1",
		"United States least-load yes 0 0 G2",
		"",
		"The plans with no group use the policy fewest-websites.",
	}
	if !slices.Equal(lines, want) {
		t.Errorf("output:\n%s", out)
	}
}

// A program cf-server-groups on the PATH does not replace the command, and does not get the token.
func TestServerGroupsIsABuiltInCommand(t *testing.T) {
	for _, name := range []string{"server-groups", "server-group"} {
		if !builtin[name] {
			t.Errorf("%s is not in the built-in commands", name)
		}
	}
	if runtime.GOOS == "windows" {
		t.Skip("uses a shell script")
	}
	dir := t.TempDir()
	os.WriteFile(filepath.Join(dir, "cf-server-groups"), []byte("#!/bin/sh\necho replaced\n"), 0o755)
	t.Setenv("PATH", dir+string(os.PathListSeparator)+os.Getenv("PATH"))
	srv, _ := serverGroupPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"server-groups", "list"}); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(out.String(), "replaced") || !strings.Contains(out.String(), "Europe") {
		t.Errorf("a plugin replaced cf server-groups:\n%s", out)
	}
}

func TestServerGroupsChanges(t *testing.T) {
	srv, calls := serverGroupPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	for _, args := range [][]string{
		{"server-groups", "create", "Asia", "--placement", "random", "--reserved"},
		{"server-groups", "set", "United States", "--placement", "random", "--reserved=false", "--no-description"},
		{"server-groups", "placement", "least-load"},
		{"server-groups", "delete", "G2"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	want := []string{
		`POST /api/v1/server-groups {"name":"Asia","placement":"random","reserved":true}`,
		`PATCH /api/v1/server-groups/G2 {"description":null,"placement":"random","reserved":false}`,
		`PUT /api/v1/server-groups/placement {"policy":"least-load"}`,
		`DELETE /api/v1/server-groups/G2`,
	}
	if !slices.Equal(*calls, want) {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}
	for _, text := range []string{
		"Server group Asia is ready (random, reserved).",
		"Server group United States is changed (random).",
		"The plans with no group use the policy least-load.",
		"Server group United States is removed.",
	} {
		if !strings.Contains(out.String(), text) {
			t.Errorf("no %q in the output:\n%s", text, out)
		}
	}
}

func TestServerGroupsErrors(t *testing.T) {
	srv, calls := serverGroupPanel(t)
	defer srv.Close()
	a, _ := testApp(srv)
	ctx := context.Background()

	for args, want := range map[string]string{
		"server-groups create Fast --placement fastest": "give one of the policies fewest-websites, least-load, random",
		"server-groups set Mars --name Venus":           "there is no server group Mars",
		"server-groups set Europe":                      "give --name",
		"server-groups placement busiest":               "give one of the policies",
		"server-groups delete Europe":                   "The server group Europe has 3 servers.",
		"server-groups move Europe":                     "unknown command server-groups move",
		"servers set web-1 --group Europe --no-group":   "give --group or --no-group, not both",
	} {
		err := a.dispatch(ctx, strings.Fields(args))
		if err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("%s: error %v, want %q", args, err, want)
		}
	}
	if len(*calls) != 1 {
		t.Errorf("calls: %v", *calls)
	}
}

func TestServersSetGroupAndNewWebsites(t *testing.T) {
	srv, calls := serverGroupPanel(t)
	defer srv.Close()
	a, _ := testApp(srv)
	ctx := context.Background()

	for _, args := range [][]string{
		{"servers", "set", "web-1", "--group", "United States", "--accept-websites=false"},
		{"servers", "set", "web-1", "--no-group"},
		{"servers", "set", "web-1", "--accept-websites"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	want := []string{
		`PATCH /api/v1/servers/S1 {"acceptsWebsites":false,"serverGroupId":"G2"}`,
		`PATCH /api/v1/servers/S1 {"serverGroupId":null}`,
		`PATCH /api/v1/servers/S1 {"acceptsWebsites":true}`,
	}
	if !slices.Equal(*calls, want) {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}
}

func TestJoinTokenWithGroupAndLocation(t *testing.T) {
	srv, calls := serverGroupPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"servers", "join-token", "--group", "Europe", "--location", "Frankfurt"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(ctx, []string{"servers", "join-token"}); err != nil {
		t.Fatal(err)
	}
	want := []string{
		`POST /api/v1/servers/join-tokens {"location":"Frankfurt","serverGroupId":"G1"}`,
		`POST /api/v1/servers/join-tokens`,
	}
	if !slices.Equal(*calls, want) {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}
	if !strings.Contains(out.String(), "--join cfj_x") {
		t.Errorf("output:\n%s", out)
	}
}
