package main

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestTheBackupsOfThePanel(t *testing.T) {
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case r.URL.Path == "/api/v1/panel-backups" && r.Method == http.MethodGet:
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": []map[string]any{
					{"id": "PB2", "kind": "update", "resticId": "bb22", "sizeBytes": 2097152, "target": "s3:h/b/panel", "createdAt": "2026-11-28T14:20:00+00:00"},
					{"id": "PB1", "kind": "scheduled", "resticId": "aa11", "sizeBytes": 1048576, "target": "s3:h/b/panel", "createdAt": "2026-11-28T03:01:00+00:00"},
				},
				"repository": "s3:h/b/panel", "unavailable": nil, "running": true,
			})
		case r.URL.Path == "/api/v1/panel-backups" && r.Method == http.MethodPost:
			calls = append(calls, r.Method+" "+r.URL.Path)
			w.WriteHeader(http.StatusAccepted)
			_, _ = w.Write([]byte(`{"job":{"id":"J1","title":"Back up the panel","state":"queued","steps":[],"step":0}}`))
		case r.URL.Path == "/api/v1/jobs/J1":
			_, _ = w.Write([]byte(`{"data":{"id":"J1","title":"Back up the panel","state":"succeeded","steps":[],"step":0}}`))
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"backups", "panel"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 6 || lines[0] != "Repository: s3:h/b/panel" || lines[1] != "A backup of the panel is in progress." ||
		row(lines[3]) != "2026-11-28T14:20:00+00:00 update 2097152 bb22" || row(lines[4]) != "2026-11-28T03:01:00+00:00 scheduled 1048576 aa11" ||
		!strings.Contains(lines[5], "sudo cf-agent panel restore") {
		t.Errorf("output:\n%s", out)
	}
	if len(calls) != 0 {
		t.Errorf("a list changed something: %v", calls)
	}
	if err := a.dispatch(ctx, []string{"backups", "panel", "create"}); err != nil {
		t.Fatal(err)
	}
	if strings.Join(calls, "\n") != "POST /api/v1/panel-backups" {
		t.Errorf("calls: %v", calls)
	}
	if err := a.dispatch(ctx, []string{"backups", "panel", "restore"}); err == nil {
		t.Error("the panel restores a panel backup")
	}
}
