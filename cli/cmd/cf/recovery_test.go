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

// recoveryPanel answers the requests of the recovery of the lost server web-1. The recovery
// shows two steps, then it is complete. With fail, the second step fails.
func recoveryPanel(t *testing.T, fail bool) (*httptest.Server, *[]string) {
	var calls []string
	reads := 0
	started := false
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		if r.Method != http.MethodGet {
			body, _ := io.ReadAll(r.Body)
			calls = append(calls, strings.TrimSpace(r.Method+" "+r.URL.Path+" "+string(body)))
		}
		switch r.URL.Path {
		case "/api/v1/servers":
			w.Write([]byte(`{"data":[{"id":"S1","name":"web-1","state":"offline"},{"id":"S2","name":"web-2","state":"healthy"},{"id":"S3","name":"mail-1","state":"healthy"}]}`))
		case "/api/v1/servers/S1/recovery":
			if r.Method == http.MethodPost {
				started = true
				w.WriteHeader(http.StatusAccepted)
				w.Write([]byte(`{"recovery":{"id":"R1","state":"running","step":"databaseServers"},"mailboxPasswords":[{"address":"info@acme.example","password":"Kp7vX2qLm9wRt4zA8bCd"}]}`))
				return
			}
			if !started {
				w.Write([]byte(`{"plan":{"websites":[{"name":"acme.example","backupAt":"2026-11-29T03:00:00+00:00"}],"databaseServers":[{"name":"mariadb-1"}],"mailDomains":[{"name":"acme.example"}],"mailCluster":false,"storageInstances":[{"customerName":"Acme","buckets":3},{"customerName":"Globex","buckets":1}],"storageServers":[{"name":"s3-2"}]},"recovery":null}`))
				return
			}
			reads++
			switch {
			case reads == 1:
				w.Write([]byte(`{"recovery":{"id":"R1","state":"running","step":"databaseServers","notes":[],"error":null}}`))
			case fail:
				w.Write([]byte(`{"recovery":{"id":"R1","state":"failed","step":"websites","notes":[],"error":"Recover website acme.example: the image is not on the server."}}`))
			default:
				w.Write([]byte(`{"recovery":{"id":"R1","state":"complete","step":"messages","notes":["The lost server has no backup of the mailbox press@acme.example. The mailbox is empty."],"error":null}}`))
			}
		case "/api/v1/servers/S1/recovery/retry":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"recovery":{"id":"R1","state":"running","step":"websites"}}`))
		default:
			t.Errorf("unexpected %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestALostServerComesBackOnOtherServers(t *testing.T) {
	srv, calls := recoveryPanel(t, false)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"servers", "recovery", "web-1"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"website acme.example (newest backup: 2026-11-29T03:00:00+00:00)", "database server mariadb-1", "mail domain acme.example",
		"storage instance of Acme (3 buckets, with no objects)", "storage instance of Globex (1 bucket, with no objects)",
		"Storage servers that can get the storage instances: s3-2.", "Run cf servers recover web-1 --to SERVER --mail-to SERVER --storage-to SERVER --yes to start it."} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("output does not have %q:\n%s", want, out)
		}
	}

	// The recovery cannot be undone: the command needs --yes.
	if err := a.dispatch(ctx, []string{"servers", "recover", "web-1", "--to", "web-2"}); err == nil || !strings.Contains(err.Error(), "--yes") {
		t.Errorf("err = %v", err)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"servers", "recover", "web-1", "--to", "web-2", "--mail-to", "mail-1", "--storage-to", "web-2", "--yes"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"info@acme.example  Kp7vX2qLm9wRt4zA8bCd", "Step: the database servers\nStep: the messages\n", "Note: The lost server has no backup of the mailbox press@acme.example.", "The recovery of web-1 is complete."} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("output does not have %q:\n%s", want, out)
		}
	}
	if len(*calls) != 1 || !strings.HasPrefix((*calls)[0], "POST /api/v1/servers/S1/recovery ") {
		t.Fatalf("calls: %v", *calls)
	}
	var body map[string]any
	if err := json.Unmarshal([]byte(strings.SplitN((*calls)[0], " ", 3)[2]), &body); err != nil || body["serverId"] != "S2" || body["mailServerId"] != "S3" || body["storageServerId"] != "S2" {
		t.Errorf("body: %v (%v)", body, err)
	}
}

func TestARecoveryThatFailsTellsHowToTryAgain(t *testing.T) {
	srv, calls := recoveryPanel(t, true)
	a, _ := testApp(srv)
	ctx := context.Background()
	err := a.dispatch(ctx, []string{"servers", "recover", "S1", "--to", "web-2", "--yes"})
	if err == nil || !strings.Contains(err.Error(), "the image is not on the server") || !strings.Contains(err.Error(), "cf servers recover-again web-1 to try again") {
		t.Errorf("err = %v", err)
	}
	if err := a.dispatch(ctx, []string{"servers", "recover-again", "web-1"}); err == nil {
		t.Error("the fake recovery fails again")
	}
	if (*calls)[len(*calls)-1] != "POST /api/v1/servers/S1/recovery/retry" {
		t.Errorf("calls: %v", *calls)
	}
}

// A server with no parts needs no server: the panel names a server that is missing.
func TestARecoveryWithNoServersSendsNone(t *testing.T) {
	srv, calls := recoveryPanel(t, false)
	a, _ := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"servers", "recover", "web-1", "--yes"}); err != nil {
		t.Fatal(err)
	}
	if len(*calls) != 1 || (*calls)[0] != "POST /api/v1/servers/S1/recovery {}" {
		t.Errorf("calls: %v", *calls)
	}
}
