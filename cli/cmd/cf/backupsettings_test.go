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

// G18: the paths that the backups of a website leave out, and its scheduled backups on or off.
func TestTheBackupSettingsOfAWebsite(t *testing.T) {
	var bodies []string
	settings := map[string]any{"enabled": true, "excludes": []string{}, "backupsPerDay": 4, "times": []string{"03:00", "09:00", "15:00", "21:00"}}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case r.URL.Path == "/api/v1/websites":
			_, _ = w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","status":"running"}]}`))
		case r.URL.Path == "/api/v1/websites/W1/backup-settings" && r.Method == http.MethodGet:
			_ = json.NewEncoder(w).Encode(settings)
		case r.URL.Path == "/api/v1/websites/W1/backup-settings" && r.Method == http.MethodPut:
			b, _ := io.ReadAll(r.Body)
			bodies = append(bodies, string(b))
			var change map[string]any
			_ = json.Unmarshal(b, &change)
			for k, v := range change {
				settings[k] = v
			}
			_ = json.NewEncoder(w).Encode(settings)
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"backups", "settings", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	if got := out.String(); got != "Scheduled backups: 4 each day, at 03:00, 09:00, 15:00, 21:00 UTC\nExcluded:          none\n" {
		t.Errorf("output:\n%s", got)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"backups", "settings", "shop.example", "--exclude", "/public/wp-content/cache", "--exclude", "/storage/logs", "--off"}); err != nil {
		t.Fatal(err)
	}
	if len(bodies) != 1 || bodies[0] != `{"enabled":false,"excludes":["/public/wp-content/cache","/storage/logs"]}` {
		t.Errorf("bodies = %q", bodies)
	}
	if got := out.String(); got != "Scheduled backups: off\nExcluded:          /public/wp-content/cache\n                   /storage/logs\n" {
		t.Errorf("output:\n%s", got)
	}
	if err := a.dispatch(ctx, []string{"backups", "settings", "shop.example", "--no-excludes"}); err != nil {
		t.Fatal(err)
	}
	if bodies[1] != `{"excludes":[]}` {
		t.Errorf("body = %q", bodies[1])
	}
	for _, args := range [][]string{{"--on", "--off"}, {"--no-excludes", "--exclude", "/a"}} {
		if err := a.dispatch(ctx, append([]string{"backups", "settings", "shop.example"}, args...)); err == nil || !strings.Contains(err.Error(), "not both") {
			t.Errorf("%v: err = %v", args, err)
		}
	}
	if len(bodies) != 2 {
		t.Errorf("bodies = %q", bodies)
	}
}
