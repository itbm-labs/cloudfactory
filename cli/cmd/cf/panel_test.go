package main

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// panelUpdateAPI is a fake panel for the update of the panel. Each GET after the start gives
// the next answer of steps: a status code (for example 502 while the panel restarts), or a
// stage, or "done" or "failed". A step that ends with "*" is the answer to all the next GETs.
func panelUpdateAPI(t *testing.T, release any, steps []string) (*httptest.Server, *[]string) {
	t.Helper()
	var calls []string
	started := false
	update := func(state, stage string) map[string]any {
		u := map[string]any{"id": "U1", "fromVersion": "0.4.0", "toVersion": "0.5.0", "state": state, "stage": stage, "jobId": "J1",
			"skipBackup": false, "agentReplaced": true, "error": nil, "startedAt": "2026-12-01T10:00:00+00:00", "finishedAt": nil}
		if state == "failed" {
			u["error"] = "The update of the panel failed. The agent put back the previous panel: the panel did not start"
		}
		if state != "running" {
			u["finishedAt"] = "2026-12-01T10:09:00+00:00"
		}
		return u
	}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/api/v1/panel/update" && r.Method == http.MethodPost {
			b, _ := io.ReadAll(r.Body)
			calls = append(calls, "POST "+string(b))
			started = true
			w.WriteHeader(http.StatusAccepted)
			_ = json.NewEncoder(w).Encode(map[string]any{"update": update("running", "check"), "job": map[string]any{"id": "J1", "title": "Check the update of the panel to 0.5.0", "state": "queued", "steps": []string{}, "step": 0}})
			return
		}
		if r.URL.Path != "/api/v1/panel/update" || r.Method != http.MethodGet {
			http.NotFound(w, r)
			return
		}
		state := map[string]any{
			"currentVersion": "0.4.0",
			"release":        map[string]any{"version": release, "checkedAt": "2026-12-01T03:00:00+00:00", "error": nil},
			"update":         nil, "backupUnavailable": nil, "blocked": nil,
		}
		if started {
			step := "done"
			if len(steps) > 0 {
				step = steps[0]
				if !strings.HasSuffix(step, "*") {
					steps = steps[1:]
				}
				step = strings.TrimSuffix(step, "*")
			}
			switch step {
			case "502":
				w.WriteHeader(http.StatusBadGateway)
				return
			case "done", "failed":
				state["update"] = update(step, "panel")
			default:
				state["update"] = update("running", step)
			}
		}
		_ = json.NewEncoder(w).Encode(state)
	}))
	return srv, &calls
}

func TestThePanelVersion(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"currentVersion":"0.4.0","release":{"version":"0.5.0","checkedAt":"2026-12-01T03:00:00+00:00","error":null},
			"update":{"id":"U1","fromVersion":"0.3.0","toVersion":"0.4.0","state":"failed","stage":"agent","jobId":"J1","skipBackup":false,"agentReplaced":true,
			"error":"The update of the agent failed: the signature is not valid","startedAt":"2026-11-20T10:00:00+00:00","finishedAt":"2026-11-20T10:04:00+00:00"},
			"backupUnavailable":"No backup target is set.","blocked":"The panel server web-1 is offline. Wait until it is healthy."}`))
	}))
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"panel", "version"}); err != nil {
		t.Fatal(err)
	}
	want := `Panel version:  0.4.0
Latest release: 0.5.0. Run "cf panel update" to update the panel.
Last check:     2026-12-01T03:00:00+00:00
Last update:    0.3.0 to 0.4.0, failed at 2026-11-20T10:04:00+00:00
Update error:   The update of the agent failed: the signature is not valid
The update cannot start now: The panel server web-1 is offline. Wait until it is healthy.
The panel cannot make a backup before the update: No backup target is set. Add --no-backup to update with no backup.
`
	if out.String() != want {
		t.Errorf("output:\n%s", out)
	}
}

func TestThePanelUpdateWaitsWhileThePanelRestarts(t *testing.T) {
	srv, calls := panelUpdateAPI(t, "0.5.0", []string{"check", "backup", "agent", "wait_agent", "panel", "502", "502", "done"})
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"panel", "update"}); err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
	if strings.Join(*calls, "\n") != `POST {"skipBackup":false,"version":"0.5.0"}` {
		t.Errorf("calls: %v", *calls)
	}
	want := `The update of the panel from 0.4.0 to 0.5.0 started.
Checking the release
Backing up the panel
Updating the agent of the panel server
Waiting for the new agent
Updating the panel
The panel does not answer. It can restart during the update. cf waits until it is back.
The panel has version 0.5.0 now.
`
	if out.String() != want {
		t.Errorf("output:\n%s", out)
	}
}

func TestThePanelUpdateStopsWhenThePanelDoesNotComeBack(t *testing.T) {
	limit := panelDownLimit
	panelDownLimit = 20 * time.Millisecond
	t.Cleanup(func() { panelDownLimit = limit })
	srv, _ := panelUpdateAPI(t, "0.5.0", []string{"panel", "502*"})
	defer srv.Close()
	a, out := testApp(srv)
	err := a.dispatch(context.Background(), []string{"panel", "update"})
	want := `the panel did not answer for 20ms; the update can have failed. Examine the panel server (refer to "Update to a new release" in the installation guide)`
	if err == nil || err.Error() != want {
		t.Fatalf("error: %v\n%s", err, out)
	}
	if strings.Count(out.String(), "The panel does not answer.") != 1 {
		t.Errorf("output:\n%s", out)
	}
}

func TestThePanelUpdateWithJSON(t *testing.T) {
	for _, c := range []struct {
		name, state string
		steps       []string
	}{
		{"done", "done", []string{"check", "502", "panel", "done"}},
		{"failed", "failed", []string{"panel", "failed"}},
	} {
		t.Run(c.name, func(t *testing.T) {
			srv, _ := panelUpdateAPI(t, "0.5.0", c.steps)
			defer srv.Close()
			var out, errOut bytes.Buffer
			a := &app{out: &out, err: &errOut, api: client.New(srv.URL, "cft_test"), poll: time.Millisecond}
			err := a.dispatch(context.Background(), []string{"--json", "panel", "update"})
			if (err != nil) != (c.state == "failed") {
				t.Errorf("error: %v", err)
			}
			// The standard output has only the JSON of the update. The progress is on the error output.
			var u panelUpdate
			if err := json.Unmarshal(out.Bytes(), &u); err != nil || u.State != c.state {
				t.Errorf("standard output: %v\n%s", err, out.String())
			}
			if !strings.Contains(errOut.String(), "The update of the panel from 0.4.0 to 0.5.0 started.\n") || !strings.Contains(errOut.String(), "Updating the panel\n") {
				t.Errorf("error output:\n%s", errOut.String())
			}
		})
	}
}

func TestAPanelUpdateWithNoBackupAndNoWait(t *testing.T) {
	srv, calls := panelUpdateAPI(t, "0.5.0", nil)
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"panel", "update", "--no-backup", "--no-wait"}); err != nil {
		t.Fatal(err)
	}
	if strings.Join(*calls, "\n") != `POST {"skipBackup":true,"version":"0.5.0"}` {
		t.Errorf("calls: %v", *calls)
	}
	if !strings.Contains(out.String(), `Run "cf panel version"`) || strings.Contains(out.String(), "now.") {
		t.Errorf("output:\n%s", out)
	}
}

func TestAFailedPanelUpdate(t *testing.T) {
	srv, _ := panelUpdateAPI(t, "0.5.0", []string{"panel", "failed"})
	defer srv.Close()
	a, out := testApp(srv)
	err := a.dispatch(context.Background(), []string{"panel", "update"})
	if err == nil || err.Error() != "the update of the panel failed: The update of the panel failed. The agent put back the previous panel: the panel did not start" {
		t.Errorf("error: %v\n%s", err, out)
	}
}

func TestNoPanelUpdateWithoutARelease(t *testing.T) {
	srv, calls := panelUpdateAPI(t, nil, nil)
	defer srv.Close()
	a, out := testApp(srv)
	err := a.dispatch(context.Background(), []string{"panel", "update"})
	if err == nil || !strings.Contains(err.Error(), "the panel has the newest release (0.4.0)") || len(*calls) != 0 {
		t.Errorf("error: %v, calls: %v", err, *calls)
	}
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"panel", "version"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Latest release: 0.4.0. The panel has the newest release.") {
		t.Errorf("output:\n%s", out)
	}
}

func TestNoPanelUpdateWhenTheNewestReleaseIsUnknown(t *testing.T) {
	for _, c := range []struct {
		name, release, err, version string
	}{
		{
			"the check failed",
			`{"version":null,"checkedAt":"2026-12-01T03:00:00+00:00","error":"The registry gave status 503."}`,
			"no new release is known: the last check failed: The registry gave status 503.",
			"Latest release: unknown.\nLast check:     2026-12-01T03:00:00+00:00\nCheck error:    The registry gave status 503.\n",
		},
		{
			"no check",
			`{"version":null,"checkedAt":null,"error":null}`,
			"the panel did not check for a new release yet",
			"Latest release: unknown.\nLast check:     never\n",
		},
	} {
		t.Run(c.name, func(t *testing.T) {
			var changes []string
			srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				if r.Method != http.MethodGet {
					changes = append(changes, r.Method+" "+r.URL.Path)
				}
				_, _ = w.Write([]byte(`{"currentVersion":"0.4.0","release":` + c.release + `,"update":null,"backupUnavailable":null,"blocked":null}`))
			}))
			defer srv.Close()
			a, out := testApp(srv)
			if err := a.dispatch(context.Background(), []string{"panel", "update"}); err == nil || err.Error() != c.err || len(changes) != 0 {
				t.Errorf("error: %v, changes: %v", err, changes)
			}
			out.Reset()
			if err := a.dispatch(context.Background(), []string{"panel", "version"}); err != nil {
				t.Fatal(err)
			}
			if out.String() != "Panel version:  0.4.0\n"+c.version {
				t.Errorf("output:\n%s", out)
			}
		})
	}
}
