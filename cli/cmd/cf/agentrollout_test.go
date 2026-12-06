package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// testAgentRollout gives an update of the agents to 0.1.9. The step has the state of the
// update, the index of the stage, and the state of each server (web-1, web-2 and so on), for
// example "running 0 updating pending".
func testAgentRollout(step string) map[string]any {
	f := strings.Fields(step)
	state := f[0]
	stage, _ := strconv.Atoi(f[1])
	names, targets := []string{"Canary", "10%", "50%", "Everyone"}, []int{1, 1, 1, 2}
	var stages []map[string]any
	for i, name := range names {
		s := "waiting"
		switch {
		case i < stage || state == "done":
			s = "done"
		case i == stage:
			s = "in_progress"
		}
		stages = append(stages, map[string]any{"name": name, "servers": targets[i], "state": s})
	}
	var servers []map[string]any
	updated, failed := 0, 0
	for i, s := range f[2:] {
		server := map[string]any{"id": fmt.Sprintf("S%d", i+1), "name": fmt.Sprintf("web-%d", i+1), "fromVersion": "0.1.8", "state": s, "jobId": nil, "error": nil}
		if s != "pending" {
			server["jobId"] = fmt.Sprintf("J%d", i+1)
		}
		switch s {
		case "done":
			updated++
		case "failed":
			failed++
			server["error"] = "The agent did not start with version 0.1.9 in 10 minutes. systemd can have put back the previous agent."
		}
		servers = append(servers, server)
	}
	var finished any
	if state == "done" || state == "stopped" {
		finished = "2026-12-06T10:30:00+00:00"
	}
	return map[string]any{"id": "R1", "toVersion": "0.1.9", "state": state, "stages": stages, "servers": servers,
		"updated": updated, "failed": failed, "startedAt": "2026-12-06T10:00:00+00:00", "finishedAt": finished}
}

// agentRolloutAPI is a fake panel for the update of the agents of web-1 and web-2. Each GET
// gives the next answer of steps: a status code (for example 502), or a step of
// testAgentRollout. A step that ends with "*" is the answer to all the next GETs.
func agentRolloutAPI(t *testing.T, steps []string) (*httptest.Server, *[]string) {
	t.Helper()
	var calls []string
	rollout := map[string]any(nil)
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls = append(calls, r.Method+" "+r.URL.Path)
		switch {
		case r.Method == http.MethodPost && r.URL.Path == "/api/v1/agent-rollout":
			rollout = testAgentRollout("running 0 updating pending")
			w.WriteHeader(http.StatusAccepted)
			_ = json.NewEncoder(w).Encode(map[string]any{"rollout": rollout})
		case r.Method == http.MethodGet && r.URL.Path == "/api/v1/agent-rollout":
			if len(steps) > 0 {
				step := steps[0]
				if !strings.HasSuffix(step, "*") {
					steps = steps[1:]
				}
				step = strings.TrimSuffix(step, "*")
				if code, err := strconv.Atoi(step); err == nil {
					w.WriteHeader(code)
					return
				}
				rollout = testAgentRollout(step)
			}
			_ = json.NewEncoder(w).Encode(map[string]any{"version": "0.1.9", "outdated": []any{}, "rollout": rollout, "blocked": nil})
		default:
			http.NotFound(w, r)
		}
	}))
	return srv, &calls
}

func TestAgentUpdateFollowsTheStagesUntilItIsComplete(t *testing.T) {
	srv, calls := agentRolloutAPI(t, []string{
		"running 0 updating pending",
		"running 0 waiting pending",
		"502",
		"running 3 done updating",
		"running 3 done waiting",
		"done 3 done done",
	})
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"servers", "update-agents"}); err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
	if (*calls)[0] != "POST /api/v1/agent-rollout" || len(*calls) != 7 {
		t.Errorf("calls: %v", *calls)
	}
	want := `The update of the agents of 2 servers to version 0.1.9 started.
Stage 1 of 4 (Canary, 1 server): in progress
web-1: updating the agent
web-1: waiting for the report of the new agent
The panel does not answer. The update of the agents continues in the panel. cf tries again.
web-1: updated
Stage 1 of 4 (Canary, 1 server): done
Stage 2 of 4 (10%, 1 server): done
Stage 3 of 4 (50%, 1 server): done
Stage 4 of 4 (Everyone, 2 servers): in progress
web-2: updating the agent
web-2: waiting for the report of the new agent
web-2: updated
Stage 4 of 4 (Everyone, 2 servers): done
The update of the agents is complete: 2 servers have agent version 0.1.9 now.
`
	if out.String() != want {
		t.Errorf("output:\n%s", out)
	}
}

func TestAgentUpdateStopsWhenItDoesNotRun(t *testing.T) {
	for _, c := range []struct {
		name, step, err, line string
	}{
		{
			"a failure pauses it",
			"paused 0 failed pending",
			`the update of the agents is paused: the update failed on web-1. Run "cf servers agent-rollout resume" to try the failed servers again, or "cf servers agent-rollout stop" to stop the update`,
			"web-1: failed: The agent did not start with version 0.1.9 in 10 minutes. systemd can have put back the previous agent.\n",
		},
		{
			"an administrator pauses it",
			"paused 0 waiting pending",
			`the update of the agents is paused. Run "cf servers agent-rollout resume" to continue the update`,
			"web-1: waiting for the report of the new agent\n",
		},
		{
			"an administrator stops it",
			"stopped 1 done pending",
			"the update of the agents is stopped: 1 of 2 servers updated",
			"web-1: updated\nStage 1 of 4 (Canary, 1 server): done\nStage 2 of 4 (10%, 1 server): stopped\n",
		},
	} {
		t.Run(c.name, func(t *testing.T) {
			srv, _ := agentRolloutAPI(t, []string{c.step})
			defer srv.Close()
			a, out := testApp(srv)
			err := a.dispatch(context.Background(), []string{"servers", "update-agents"})
			if err == nil || err.Error() != c.err {
				t.Errorf("error: %v", err)
			}
			if !strings.Contains(out.String(), c.line) {
				t.Errorf("output:\n%s", out)
			}
		})
	}
}

func TestAgentUpdateStopsWhenThePanelDoesNotAnswer(t *testing.T) {
	limit := agentRolloutDownLimit
	agentRolloutDownLimit = 20 * time.Millisecond
	t.Cleanup(func() { agentRolloutDownLimit = limit })
	srv, _ := agentRolloutAPI(t, []string{"503*"})
	defer srv.Close()
	a, out := testApp(srv)
	err := a.dispatch(context.Background(), []string{"servers", "update-agents"})
	want := `the panel did not answer for 20ms. Run "cf servers agent-rollout" to see the state of the update of the agents`
	if err == nil || err.Error() != want {
		t.Fatalf("error: %v\n%s", err, out)
	}
	if strings.Count(out.String(), "The panel does not answer.") != 1 {
		t.Errorf("output:\n%s", out)
	}
}

func TestAgentUpdateThatYouInterrupt(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodGet {
			// Ctrl+C while cf reads the update. The read stops before the panel answers.
			cancel()
			<-r.Context().Done()
			return
		}
		w.WriteHeader(http.StatusAccepted)
		_ = json.NewEncoder(w).Encode(map[string]any{"rollout": testAgentRollout("running 0 updating pending")})
	}))
	defer srv.Close()
	a, out := testApp(srv)
	err := a.dispatch(ctx, []string{"servers", "update-agents"})
	want := `context canceled. The update of the agents continues in the panel. Run "cf servers agent-rollout" to see its state, or "cf servers agent-rollout stop" to stop it`
	if err == nil || err.Error() != want || !errors.Is(err, context.Canceled) {
		t.Errorf("error: %v", err)
	}
	if strings.Contains(out.String(), "The panel does not answer.") {
		t.Errorf("output:\n%s", out)
	}
}

func TestAgentUpdateWithJSON(t *testing.T) {
	for _, c := range []struct {
		name, state string
		args        []string
		steps       []string
	}{
		{"complete", "done", []string{"--json", "servers", "update-agents"}, []string{"running 0 waiting pending", "502", "running 3 done updating", "done 3 done done"}},
		{"paused", "paused", []string{"servers", "update-agents", "--json"}, []string{"paused 0 failed pending"}},
		{"no wait", "running", []string{"--json", "--no-wait", "servers", "update-agents"}, nil},
	} {
		t.Run(c.name, func(t *testing.T) {
			srv, calls := agentRolloutAPI(t, c.steps)
			defer srv.Close()
			var out, errOut bytes.Buffer
			a := &app{out: &out, err: &errOut, api: client.New(srv.URL, "cft_test"), poll: time.Millisecond}
			err := a.dispatch(context.Background(), c.args)
			if (err != nil) != (c.state == "paused") || (err != nil && !strings.Contains(err.Error(), "web-1")) {
				t.Errorf("error: %v", err)
			}
			// The standard output has only the JSON of the update. The progress is on the error output.
			var answer agentRolloutAnswer
			if err := json.Unmarshal(out.Bytes(), &answer); err != nil || answer.Rollout.State != c.state || len(answer.Rollout.Servers) != 2 {
				t.Errorf("standard output: %v\n%s", err, out.String())
			}
			if c.state == "running" {
				if errOut.Len() != 0 || len(*calls) != 1 {
					t.Errorf("error output: %s\ncalls: %v", errOut.String(), *calls)
				}
				return
			}
			if !strings.HasPrefix(errOut.String(), "The update of the agents of 2 servers to version 0.1.9 started.\n") || !strings.Contains(errOut.String(), "web-1: ") {
				t.Errorf("error output:\n%s", errOut.String())
			}
		})
	}
}

func TestAgentUpdateWithNoWait(t *testing.T) {
	srv, calls := agentRolloutAPI(t, nil)
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"servers", "update-agents", "--no-wait"}); err != nil {
		t.Fatal(err)
	}
	want := "The update of the agents of 2 servers to version 0.1.9 started.\nRun \"cf servers agent-rollout\" to see the state of the update.\n"
	if out.String() != want || strings.Join(*calls, "\n") != "POST /api/v1/agent-rollout" {
		t.Errorf("output:\n%s\ncalls: %v", out, *calls)
	}
}

func TestAgentUpdateThatThePanelRefuses(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusUnprocessableEntity)
		_, _ = w.Write([]byte(`{"message":"Each server has agent version 0.1.9 or later.","errors":{"rollout":["Each server has agent version 0.1.9 or later."]}}`))
	}))
	defer srv.Close()
	a, out := testApp(srv)
	err := a.dispatch(context.Background(), []string{"servers", "update-agents"})
	if err == nil || err.Error() != "rollout: Each server has agent version 0.1.9 or later." || out.Len() != 0 {
		t.Errorf("error: %v\n%s", err, out)
	}
	if err := a.dispatch(context.Background(), []string{"servers", "update-agents", "web-1"}); err == nil || !strings.Contains(err.Error(), "updates all servers") {
		t.Errorf("error: %v", err)
	}
}

func TestTheAgentRolloutOverview(t *testing.T) {
	answer := map[string]any{
		"version": "0.1.9",
		"outdated": []map[string]any{
			{"id": "S1", "name": "web-1", "agentVersion": "0.1.8", "state": "healthy", "inRollout": true},
			{"id": "S2", "name": "web-2", "agentVersion": "0.1.8", "state": "degraded", "inRollout": true},
			{"id": "S3", "name": "db-10", "agentVersion": "0.1.7", "state": "offline", "inRollout": false},
		},
		"rollout": testAgentRollout("paused 0 failed pending"),
		"blocked": "An update of the agents is in progress. Wait until it is complete, or stop it.",
	}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet || r.URL.Path != "/api/v1/agent-rollout" {
			http.NotFound(w, r)
			return
		}
		_ = json.NewEncoder(w).Encode(answer)
	}))
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"servers", "agent-rollout"}); err != nil {
		t.Fatal(err)
	}
	want := `Agent version of the panel: 0.1.9
Servers with an older agent:
  web-1  0.1.8
  web-2  0.1.8
  db-10  0.1.7  not in the update (the server is offline)
The update cannot start now: An update of the agents is in progress. Wait until it is complete, or stop it.

The update of the agents to 0.1.9 is paused: 0 of 2 servers updated, 1 failed.
Started:  2026-12-06T10:00:00+00:00
Stages:
  1  Canary    in progress  1 server
  2  10%       waiting      1 server
  3  50%       waiting      1 server
  4  Everyone  waiting      2 servers
Servers:
  web-1  from 0.1.8  failed: The agent did not start with version 0.1.9 in 10 minutes. systemd can have put back the previous agent.
  web-2  from 0.1.8  waiting for its stage
Run "cf servers agent-rollout resume" to try the failed servers again, or "cf servers agent-rollout stop" to stop the update.
`
	if out.String() != want {
		t.Errorf("output:\n%s", out)
	}

	answer["outdated"], answer["blocked"] = []any{}, "Each server has agent version 0.1.9 or later."
	answer["rollout"] = testAgentRollout("done 3 done done")
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"servers", "agent-rollout"}); err != nil {
		t.Fatal(err)
	}
	want = `Agent version of the panel: 0.1.9
Servers with an older agent: none.

The update of the agents to 0.1.9 is complete: 2 of 2 servers updated.
Started:  2026-12-06T10:00:00+00:00
Finished: 2026-12-06T10:30:00+00:00
`
	if !strings.HasPrefix(out.String(), want) || strings.Contains(out.String(), "Run ") {
		t.Errorf("output:\n%s", out)
	}

	// A stopped update does not continue: the panel does not change its servers after the stop.
	answer["rollout"] = testAgentRollout("stopped 1 done updating pending")
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"servers", "agent-rollout"}); err != nil {
		t.Fatal(err)
	}
	want = `
The update of the agents to 0.1.9 is stopped: 1 of 3 servers updated.
Started:  2026-12-06T10:00:00+00:00
Finished: 2026-12-06T10:30:00+00:00
Stages:
  1  Canary    done         1 server
  2  10%       stopped      1 server
  3  50%       not started  1 server
  4  Everyone  not started  2 servers
Servers:
  web-1  from 0.1.8  updated
  web-2  from 0.1.8  not complete when the update stopped
  web-3  from 0.1.8  not updated
`
	if !strings.HasSuffix(out.String(), want) {
		t.Errorf("output:\n%s", out)
	}

	answer["outdated"] = []map[string]any{{"id": "S3", "name": "web-3", "agentVersion": "0.1.8", "state": "healthy", "inRollout": true}}
	answer["rollout"], answer["blocked"] = nil, nil
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"servers", "agent-rollout"}); err != nil {
		t.Fatal(err)
	}
	want = "Agent version of the panel: 0.1.9\nServers with an older agent:\n  web-3  0.1.8\nRun \"cf servers update-agents\" to update their agents.\n"
	if out.String() != want {
		t.Errorf("output:\n%s", out)
	}

	out.Reset()
	if err := a.dispatch(context.Background(), []string{"--json", "servers", "agent-rollout"}); err != nil {
		t.Fatal(err)
	}
	var s agentRolloutOverview
	if err := json.Unmarshal(out.Bytes(), &s); err != nil || s.Version != "0.1.9" || len(s.Outdated) != 1 || s.Rollout != nil {
		t.Errorf("JSON: %v\n%s", err, out)
	}
}

func TestAgentRolloutPauseResumeAndStop(t *testing.T) {
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls = append(calls, r.Method+" "+r.URL.Path)
		step := map[string]string{
			"/api/v1/agent-rollout/pause":  "paused 0 waiting pending",
			"/api/v1/agent-rollout/resume": "running 3 done updating",
			"/api/v1/agent-rollout/stop":   "stopped 3 done failed",
		}[r.URL.Path]
		if r.Method != http.MethodPost || step == "" {
			http.NotFound(w, r)
			return
		}
		_ = json.NewEncoder(w).Encode(map[string]any{"rollout": testAgentRollout(step)})
	}))
	defer srv.Close()
	a, out := testApp(srv)
	for _, c := range []struct{ action, want string }{
		{"pause", "The update of the agents to 0.1.9 is paused: 0 of 2 servers updated.\n"},
		{"resume", "The update of the agents to 0.1.9 is in progress: 1 of 2 servers updated.\n"},
		{"stop", "The update of the agents to 0.1.9 is stopped: 1 of 2 servers updated, 1 failed.\n"},
	} {
		out.Reset()
		if err := a.dispatch(context.Background(), []string{"servers", "agent-rollout", c.action}); err != nil {
			t.Fatal(err)
		}
		if out.String() != c.want {
			t.Errorf("%s: output:\n%s", c.action, out)
		}
	}
	if strings.Join(calls, "\n") != "POST /api/v1/agent-rollout/pause\nPOST /api/v1/agent-rollout/resume\nPOST /api/v1/agent-rollout/stop" {
		t.Errorf("calls: %v", calls)
	}

	out.Reset()
	if err := a.dispatch(context.Background(), []string{"--json", "servers", "agent-rollout", "stop"}); err != nil {
		t.Fatal(err)
	}
	var answer agentRolloutAnswer
	if err := json.Unmarshal(out.Bytes(), &answer); err != nil || answer.Rollout.State != "stopped" || answer.Rollout.Failed != 1 {
		t.Errorf("JSON: %v\n%s", err, out)
	}

	if err := a.dispatch(context.Background(), []string{"servers", "agent-rollout", "roll-back"}); err == nil || err.Error() != "unknown command servers agent-rollout roll-back; use pause, resume or stop" {
		t.Errorf("error: %v", err)
	}
}

func TestAgentRolloutActionThatThePanelRefuses(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusConflict)
		_, _ = w.Write([]byte(`{"message":"The update of the agents is paused already."}`))
	}))
	defer srv.Close()
	a, out := testApp(srv)
	err := a.dispatch(context.Background(), []string{"servers", "agent-rollout", "pause"})
	if err == nil || err.Error() != "The update of the agents is paused already." || out.Len() != 0 {
		t.Errorf("error: %v\n%s", err, out)
	}
}

func TestAgentRolloutCommandsAreInTheUsage(t *testing.T) {
	for _, line := range []string{
		"\n  cf servers update-agent SERVER [--version VERSION] [--allow-downgrade]\n  cf servers update-agents ",
		"\n  cf servers agent-rollout  ",
		"\n  cf servers agent-rollout pause|resume|stop\n",
	} {
		if !strings.Contains(usage, line) {
			t.Errorf("the usage has no line %q", line)
		}
	}
}

func TestAgentRolloutServerThatIsSkipped(t *testing.T) {
	reason := "The server is lost."
	got := agentServerText(agentRollout{State: "running"}, agentRolloutServer{Name: "web-3", State: "skipped", Error: &reason})
	if got != "skipped: The server is lost." {
		t.Errorf("text = %q", got)
	}
	var out strings.Builder
	printAgentRolloutChanges(&out, agentRollout{State: "running", Servers: []agentRolloutServer{{ID: "a", Name: "web-3", State: "skipped", Error: &reason}}}, map[int]string{}, map[string]string{})
	if out.String() != "web-3: skipped: The server is lost.\n" {
		t.Errorf("progress = %q", out.String())
	}
}
