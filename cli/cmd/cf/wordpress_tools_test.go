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

// wordpressToolsPanel answers like the panel API for the WordPress tools of one website.
func wordpressToolsPanel(t *testing.T) (*httptest.Server, *[]siteCall) {
	t.Helper()
	var calls []siteCall
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		call := siteCall{Method: r.Method, Path: strings.TrimPrefix(r.URL.Path, "/api/v1"), Query: r.URL.RawQuery}
		if b, _ := io.ReadAll(r.Body); len(b) > 0 {
			json.Unmarshal(b, &call.Body)
		}
		calls = append(calls, call)
		w.Header().Set("Content-Type", "application/json")
		job := `"job":{"id":"J1","title":"Change WordPress","state":"queued"}`
		switch key := r.Method + " " + call.Path; {
		case key == "GET /websites":
			w.Write([]byte(`{"data":[{"id":"W1","name":"acme.example","status":"running"}]}`))
		case key == "GET /jobs/J1":
			w.Write([]byte(`{"data":{"id":"J1","title":"Change WordPress","state":"succeeded","steps":["One"],"step":1,"error":null}}`))
		case key == "GET /websites/W1/wordpress/users":
			w.Write([]byte(`{"data":[{"id":1,"login":"olu","email":"olu@acme.example","displayName":"Olu","roles":["administrator"]},{"id":3,"login":"max","email":"max@acme.example","displayName":"Max","roles":["editor","author"]}],"checkedAt":"2026-11-29T10:00:00+00:00"}`))
		case key == "POST /websites/W1/wordpress/users/3/password":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"password":"N3w-password-once",` + job + `}`))
		case key == "POST /websites/W1/wordpress/sign-in":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"url":"https://acme.example/wp-login.php?cloudfactory-sign-in=tok","expiresInSeconds":300,"user":{"id":1,"login":"olu"},` + job + `}`))
		case key == "GET /websites/W1/security":
			w.Write([]byte(`{"security":{"wordpressAdmin":{"allow":["203.0.113.0/24"]}}}`))
		case key == "PATCH /websites/W1/security", key == "PATCH /websites/W1/wordpress",
			strings.HasPrefix(key, "POST /websites/W1/wordpress/"), strings.HasPrefix(key, "PATCH /websites/W1/wordpress/"), strings.HasPrefix(key, "DELETE /websites/W1/wordpress/"):
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{` + job + `}`))
		default:
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestWordPressPluginsAndThemes(t *testing.T) {
	srv, calls := wordpressToolsPanel(t)
	a, _ := testApp(srv)
	ctx := context.Background()
	for _, c := range []struct {
		args   []string
		method string
		path   string
		body   map[string]any
	}{
		{[]string{"plugin-install", "acme.example", "contact-form-7", "--activate"}, "POST", "/websites/W1/wordpress/plugins", map[string]any{"source": "contact-form-7", "activate": true}},
		{[]string{"plugin-install", "acme.example", "https://downloads.example.com/a.zip"}, "POST", "/websites/W1/wordpress/plugins", map[string]any{"source": "https://downloads.example.com/a.zip", "activate": false}},
		{[]string{"plugin-activate", "acme.example", "hello"}, "PATCH", "/websites/W1/wordpress/plugins/hello", map[string]any{"active": true}},
		{[]string{"plugin-deactivate", "acme.example", "akismet"}, "PATCH", "/websites/W1/wordpress/plugins/akismet", map[string]any{"active": false}},
		{[]string{"plugin-delete", "acme.example", "hello"}, "DELETE", "/websites/W1/wordpress/plugins/hello", nil},
		{[]string{"theme-install", "acme.example", "astra"}, "POST", "/websites/W1/wordpress/themes", map[string]any{"source": "astra", "activate": false}},
		{[]string{"theme-activate", "acme.example", "astra"}, "PATCH", "/websites/W1/wordpress/themes/astra", map[string]any{"active": true}},
		{[]string{"theme-delete", "acme.example", "astra"}, "DELETE", "/websites/W1/wordpress/themes/astra", nil},
		{[]string{"debug", "acme.example", "on"}, "PATCH", "/websites/W1/wordpress", map[string]any{"debug": true}},
		{[]string{"object-cache", "acme.example", "off"}, "PATCH", "/websites/W1/wordpress", map[string]any{"objectCache": false}},
	} {
		if err := a.dispatch(ctx, append([]string{"wordpress"}, c.args...)); err != nil {
			t.Fatalf("%v: %v", c.args, err)
		}
		if got := lastSite(calls); got.Method != c.method || got.Path != c.path || !reflect.DeepEqual(got.Body, c.body) {
			t.Errorf("%v = %+v", c.args, got)
		}
	}
	for _, bad := range [][]string{{"theme-deactivate", "acme.example", "astra"}, {"plugin-install", "acme.example"}, {"debug", "acme.example", "yes"}, {"object-cache", "acme.example"}, {"plugin-upgrade", "acme.example", "x"}} {
		if err := a.dispatch(ctx, append([]string{"wordpress"}, bad...)); err == nil {
			t.Errorf("%v gave no error", bad)
		}
	}
}

func TestWordPressUsersPasswordsAndSignInLinks(t *testing.T) {
	srv, calls := wordpressToolsPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"wordpress", "users", "acme.example"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"olu@acme.example", "editor,author"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("users has no %q:\n%s", want, out)
		}
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"wordpress", "password", "acme.example", "3"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Password: N3w-password-once") {
		t.Errorf("password output = %s", out)
	}
	if err := a.dispatch(ctx, []string{"wordpress", "password", "acme.example", "max"}); err == nil {
		t.Error("a user name in place of an ID gave no error")
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"wordpress", "sign-in", "acme.example", "--user", "1"}); err != nil {
		t.Fatal(err)
	}
	if c := lastSite(calls); c.Path != "/websites/W1/wordpress/sign-in" || !reflect.DeepEqual(c.Body, map[string]any{"userId": float64(1)}) {
		t.Errorf("sign-in = %+v", c)
	}
	if !strings.Contains(out.String(), "https://acme.example/wp-login.php?cloudfactory-sign-in=tok") || !strings.Contains(out.String(), "It works one time, for 5 minutes") {
		t.Errorf("sign-in output = %s", out)
	}
	for _, bad := range [][]string{{"sign-in", "acme.example", "1"}, {"sign-in", "acme.example", "--user", "0"}, {"sign-in", "acme.example", "--user", "-2"}} {
		if err := a.dispatch(ctx, append([]string{"wordpress"}, bad...)); err == nil {
			t.Errorf("%v gave no error", bad)
		}
	}
}

func TestWordPressAdminAccess(t *testing.T) {
	srv, calls := wordpressToolsPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"wordpress", "admin-access", "acme.example"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "203.0.113.0/24") {
		t.Errorf("admin-access = %s", out)
	}
	if err := a.dispatch(ctx, []string{"wordpress", "admin-access", "acme.example", "192.0.2.10", "2001:db8::/32"}); err != nil {
		t.Fatal(err)
	}
	if c := lastSite(calls); c.Method != "PATCH" || c.Path != "/websites/W1/security" || !reflect.DeepEqual(c.Body, map[string]any{"wordpressAdmin": map[string]any{"allow": []any{"192.0.2.10", "2001:db8::/32"}}}) {
		t.Errorf("admin-access = %+v", c)
	}
	if err := a.dispatch(ctx, []string{"wordpress", "admin-access", "acme.example", "--all"}); err != nil {
		t.Fatal(err)
	}
	if c := lastSite(calls); !reflect.DeepEqual(c.Body, map[string]any{"wordpressAdmin": map[string]any{"allow": []any{}}}) {
		t.Errorf("admin-access --all = %+v", c)
	}
	if err := a.dispatch(ctx, []string{"wordpress", "admin-access", "acme.example", "--all", "192.0.2.10"}); err == nil {
		t.Error("--all with addresses gave no error")
	}
}
