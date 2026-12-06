package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// G18: "cf backups download" prepares the archive of a snapshot, waits, and downloads it.
func TestTheDownloadOfABackup(t *testing.T) {
	var calls []string
	reads := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		calls = append(calls, strings.TrimSpace(r.Method+" "+r.URL.Path+" "+string(body)))
		running := `{"id":"D1","state":"running","backup":{"snapshotId":"S1"},"parts":{"complete":1,"total":2},"receivedBytes":2048,"sizeBytes":null,"error":null}`
		switch path := strings.TrimPrefix(r.URL.Path, "/api/v1"); {
		case path == "/websites":
			_, _ = w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","status":"running"}]}`))
		case path == "/websites/W1/snapshots/S1/download" && r.Method == http.MethodPost:
			w.WriteHeader(http.StatusAccepted)
			_, _ = w.Write([]byte(running))
		case path == "/exports/D1":
			if reads++; reads < 2 {
				_, _ = w.Write([]byte(running))
				return
			}
			_, _ = w.Write([]byte(`{"id":"D1","state":"ready","parts":{"complete":2,"total":2},"receivedBytes":3,"sizeBytes":3,"error":null}`))
		case path == "/exports/D1/download-link":
			_, _ = w.Write([]byte(`{"url":"/api/v1/export-downloads/D1?expires=1&signature=abc","fileName":"shop-example-backup-20261129-0300.tar","sizeBytes":3}`))
		case path == "/export-downloads/D1":
			_, _ = w.Write([]byte("tar"))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer srv.Close()
	a, out := testApp(srv)
	file := filepath.Join(t.TempDir(), "backup.tar")
	if err := a.dispatch(context.Background(), []string{"backups", "download", "shop.example", "S1", "--output", file}); err != nil {
		t.Fatal(err)
	}
	if got, err := os.ReadFile(file); err != nil || string(got) != "tar" {
		t.Fatalf("the file: %q, %v", got, err)
	}
	if !strings.Contains(out.String(), "1 of 2 parts complete") || !strings.Contains(out.String(), "Saved "+file+" (3 bytes).") {
		t.Errorf("output:\n%s", out)
	}
	if !strings.Contains(strings.Join(calls, "\n"), "POST /api/v1/websites/W1/snapshots/S1/download") {
		t.Errorf("calls: %v", calls)
	}

	// With --no-wait, the command only starts the download.
	out.Reset()
	a.noWait = true
	if err := a.dispatch(context.Background(), []string{"backups", "download", "shop.example", "S1"}); err != nil {
		t.Fatal(err)
	}
	if got := out.String(); got != "The panel prepares the download D1. Run: cf exports get D1, then cf exports download D1\n" {
		t.Errorf("output:\n%s", got)
	}
	if err := a.dispatch(context.Background(), []string{"backups", "download", "shop.example"}); err == nil {
		t.Error("a download with no snapshot was accepted")
	}
}
