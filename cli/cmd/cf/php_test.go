package main

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestRuntimeIniSettingsListsTheSettings(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/api/v1/php-ini-settings" {
			http.NotFound(w, r)
			return
		}
		w.Header().Set("Content-Type", "application/json")
		w.Write([]byte(`{"data":[` +
			`{"key":"display_errors","type":"bool","description":"PHP shows the errors.","example":"Off","min":null,"max":null,"unit":null,"values":["On","Off"],"memoryBound":false},` +
			`{"key":"max_execution_time","type":"int","description":"The longest time.","example":"60","min":1,"max":3600,"unit":"seconds","values":null,"memoryBound":false},` +
			`{"key":"memory_limit","type":"size","description":"The memory.","example":"256M","min":16777216,"max":1099511627776,"unit":null,"values":null,"memoryBound":true}]}`))
	}))
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"runtime", "ini-settings"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"On, Off", "1 to 3600 seconds", "16M to 1024G, at most the memory limit of the website", "256M"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("the output does not have %q:\n%s", want, out)
		}
	}
}

func TestRuntimeSetPHPWorkers(t *testing.T) {
	srv, calls := envPanel(t)
	defer srv.Close()
	a, _ := testApp(srv)
	for _, args := range [][]string{
		{"runtime", "set", "app.example", "--php-workers", "4"},
		{"runtime", "set", "app.example", "--php-workers", "plan"},
	} {
		if err := a.dispatch(context.Background(), args); err != nil {
			t.Fatal(err)
		}
	}
	if (*calls)[0] != `PUT /api/v1/websites/W1/runtime {"phpWorkers":4}` || (*calls)[1] != `PUT /api/v1/websites/W1/runtime {"phpWorkers":null}` {
		t.Errorf("calls: %q", *calls)
	}
	if err := a.dispatch(context.Background(), []string{"runtime", "set", "app.example", "--php-workers", "0"}); err == nil {
		t.Error("accepted 0 workers")
	}
}
