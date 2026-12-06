package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strings"
	"text/tabwriter"
	"time"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// G20: the update of the agents of all servers to the agent version of the panel, in stages
// (AgentRolloutController). A server is complete when its new agent reports the new version.
// A failure pauses the update. The panel server is not in the update, because the update of
// the panel installs its agent.

// agentRolloutOverview is the answer of GET /agent-rollout.
type agentRolloutOverview struct {
	Version  string                 `json:"version"`
	Outdated []agentRolloutOutdated `json:"outdated"`
	Rollout  *agentRollout          `json:"rollout"`
	Blocked  *string                `json:"blocked"`
}

// agentRolloutOutdated is a server with an older agent. A server that is not healthy or
// degraded is not in the update.
type agentRolloutOutdated struct {
	ID           string `json:"id"`
	Name         string `json:"name"`
	AgentVersion string `json:"agentVersion"`
	State        string `json:"state"`
	InRollout    bool   `json:"inRollout"`
}

type agentRollout struct {
	ID         string               `json:"id"`
	ToVersion  string               `json:"toVersion"`
	State      string               `json:"state"`
	Stages     []agentRolloutStage  `json:"stages"`
	Servers    []agentRolloutServer `json:"servers"`
	Updated    int                  `json:"updated"`
	Failed     int                  `json:"failed"`
	StartedAt  string               `json:"startedAt"`
	FinishedAt *string              `json:"finishedAt"`
}

type agentRolloutStage struct {
	Name    string `json:"name"`
	Servers int    `json:"servers"`
	State   string `json:"state"`
}

type agentRolloutServer struct {
	ID          string  `json:"id"`
	Name        string  `json:"name"`
	FromVersion string  `json:"fromVersion"`
	State       string  `json:"state"`
	JobID       *string `json:"jobId"`
	Error       *string `json:"error"`
}

// agentRolloutAnswer is the answer of the start, the pause, the resume and the stop.
type agentRolloutAnswer struct {
	Rollout agentRollout `json:"rollout"`
}

// agentRolloutDownLimit is the longest run of failed reads while cf follows an update of the
// agents. The update continues in the panel. A test can make it short.
var agentRolloutDownLimit = 15 * time.Minute

var agentRolloutStates = map[string]string{
	"running": "is in progress",
	"paused":  "is paused",
	"done":    "is complete",
	"stopped": "is stopped",
}

var agentStageStates = map[string]string{
	"done":        "done",
	"in_progress": "in progress",
	"waiting":     "waiting",
}

var agentServerStates = map[string]string{
	"pending":  "waiting for its stage",
	"updating": "updating the agent",
	"waiting":  "waiting for the report of the new agent",
	"done":     "updated",
	"failed":   "failed",
	"skipped":  "skipped",
}

// agentStoppedStageStates and agentStoppedServerStates replace the texts of the stages and the
// servers that are not complete in a stopped update. A stopped update does not continue, and
// the panel does not change the state of its servers after the stop.
var agentStoppedStageStates = map[string]string{
	"in_progress": "stopped",
	"waiting":     "not started",
}

var agentStoppedServerStates = map[string]string{
	"pending":  "not updated",
	"updating": "not complete when the update stopped",
	"waiting":  "not complete when the update stopped",
}

// agentRollouts runs "cf servers update-agents" and "cf servers agent-rollout [pause|resume|stop]".
func (a *app) agentRollouts(ctx context.Context, sub string, args []string) error {
	if sub == "update-agents" {
		if len(args) > 0 {
			return fmt.Errorf("unexpected argument %q: cf servers update-agents updates all servers", args[0])
		}
		return a.updateAgents(ctx)
	}
	if len(args) == 0 {
		s, err := a.agentRolloutOverview(ctx)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(s)
		}
		a.printAgentRolloutOverview(s)
		return nil
	}
	switch args[0] {
	case "pause", "resume", "stop":
		if len(args) > 1 {
			return fmt.Errorf("unexpected argument %q", args[1])
		}
		var out agentRolloutAnswer
		if err := a.api.Do(ctx, http.MethodPost, "/agent-rollout/"+args[0], nil, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintln(a.out, agentRolloutSummary(out.Rollout))
		return nil
	}
	return fmt.Errorf("unknown command servers agent-rollout %s; use pause, resume or stop", args[0])
}

func (a *app) agentRolloutOverview(ctx context.Context) (agentRolloutOverview, error) {
	var s agentRolloutOverview
	err := a.api.Do(ctx, http.MethodGet, "/agent-rollout", nil, nil, &s)
	return s, err
}

func (a *app) printAgentRolloutOverview(s agentRolloutOverview) {
	fmt.Fprintf(a.out, "Agent version of the panel: %s\n", s.Version)
	if len(s.Outdated) == 0 {
		fmt.Fprintln(a.out, "Servers with an older agent: none.")
	} else {
		fmt.Fprintln(a.out, "Servers with an older agent:")
		rows := make([][]string, 0, len(s.Outdated))
		for _, o := range s.Outdated {
			note := ""
			if !o.InRollout {
				note = fmt.Sprintf("not in the update (the server is %s)", o.State)
			}
			rows = append(rows, []string{o.Name, o.AgentVersion, note})
		}
		printAgentRolloutColumns(a.out, rows)
		if s.Blocked != nil {
			fmt.Fprintf(a.out, "The update cannot start now: %s\n", *s.Blocked)
		} else {
			fmt.Fprintln(a.out, `Run "cf servers update-agents" to update their agents.`)
		}
	}
	r := s.Rollout
	if r == nil {
		return
	}
	fmt.Fprintf(a.out, "\n%s\n", agentRolloutSummary(*r))
	fmt.Fprintf(a.out, "Started:  %s\n", r.StartedAt)
	if r.FinishedAt != nil {
		fmt.Fprintf(a.out, "Finished: %s\n", *r.FinishedAt)
	}
	fmt.Fprintln(a.out, "Stages:")
	rows := make([][]string, 0, len(r.Stages))
	for i, st := range r.Stages {
		rows = append(rows, []string{fmt.Sprint(i + 1), st.Name, agentStageText(*r, st), plural(st.Servers, "server", "servers")})
	}
	printAgentRolloutColumns(a.out, rows)
	fmt.Fprintln(a.out, "Servers:")
	rows = make([][]string, 0, len(r.Servers))
	for _, srv := range r.Servers {
		rows = append(rows, []string{srv.Name, "from " + srv.FromVersion, agentServerText(*r, srv)})
	}
	printAgentRolloutColumns(a.out, rows)
	if r.State == "paused" {
		fmt.Fprintln(a.out, agentRolloutNext(*r)+".")
	}
}

// updateAgents starts the update of the agents, and follows it until it is complete or paused.
func (a *app) updateAgents(ctx context.Context) error {
	var out agentRolloutAnswer
	if err := a.api.Do(ctx, http.MethodPost, "/agent-rollout", nil, nil, &out); err != nil {
		return err
	}
	if a.json && a.noWait {
		return a.printJSON(out)
	}
	r := out.Rollout
	fmt.Fprintf(a.progress(), "The update of the agents of %s to version %s started.\n", plural(len(r.Servers), "server", "servers"), r.ToVersion)
	if a.noWait {
		fmt.Fprintln(a.out, `Run "cf servers agent-rollout" to see the state of the update.`)
		return nil
	}
	return a.waitAgentRollout(ctx, r)
}

// waitAgentRollout reads the update of the agents until it is not running. It prints a line
// for each change of a stage and of a server. An error of the network or of the edge proxy
// does not stop the wait. After agentRolloutDownLimit of errors with no answer between them,
// cf stops.
func (a *app) waitAgentRollout(ctx context.Context, r agentRollout) error {
	progress := a.progress()
	// stages has the last state that cf printed for each stage. servers has the last state of
	// each server, by ID.
	stages := map[int]string{}
	servers := map[string]string{}
	// downSince is the time of the first error in a run of errors. It is zero after an answer.
	var downSince time.Time
	for {
		printAgentRolloutChanges(progress, r, stages, servers)
		if r.State != "running" {
			break
		}
		select {
		case <-ctx.Done():
			return agentRolloutWaitStopped(ctx.Err())
		case <-time.After(max(5*a.poll, time.Millisecond)):
		}
		s, err := a.agentRolloutOverview(ctx)
		// An interrupt (Ctrl+C) stops the read. It is not an error of the panel.
		if err != nil && ctx.Err() != nil {
			return agentRolloutWaitStopped(ctx.Err())
		}
		var e *client.Error
		if err != nil && errors.As(err, &e) && e.Status < 500 {
			return err
		}
		if err != nil {
			if downSince.IsZero() {
				fmt.Fprintln(progress, "The panel does not answer. The update of the agents continues in the panel. cf tries again.")
				downSince = time.Now()
			} else if time.Since(downSince) >= agentRolloutDownLimit {
				return fmt.Errorf(`the panel did not answer for %s. Run "cf servers agent-rollout" to see the state of the update of the agents`, durationText(agentRolloutDownLimit))
			}
			continue
		}
		downSince = time.Time{}
		if s.Rollout == nil || s.Rollout.ID != r.ID {
			return errors.New("the panel does not show the update of the agents now")
		}
		r = *s.Rollout
	}
	if a.json {
		if err := a.printJSON(agentRolloutAnswer{Rollout: r}); err != nil {
			return err
		}
	}
	switch r.State {
	case "done":
		if !a.json {
			fmt.Fprintf(a.out, "The update of the agents is complete: %s agent version %s now.\n", plural(r.Updated, "server has", "servers have"), r.ToVersion)
		}
		return nil
	case "paused":
		return errors.New("the update of the agents is paused" + agentRolloutFailures(r) + ". " + agentRolloutNext(r))
	}
	return fmt.Errorf("the update of the agents %s: %d of %s updated", agentRolloutText(agentRolloutStates, r.State), r.Updated, plural(len(r.Servers), "server", "servers"))
}

// agentRolloutWaitStopped tells that the update of the agents continues in the panel when cf
// stops the wait, for example after Ctrl+C.
func agentRolloutWaitStopped(err error) error {
	return fmt.Errorf(`%w. The update of the agents continues in the panel. Run "cf servers agent-rollout" to see its state, or "cf servers agent-rollout stop" to stop it`, err)
}

// printAgentRolloutChanges prints a line for each stage and each server whose state changed.
// At the start, cf knows no stage and each server is pending, so the first call prints the
// stage that runs and the servers that have a job. A server that is complete or failed comes
// before the stages, and a server that starts comes after them.
func printAgentRolloutChanges(w io.Writer, r agentRollout, stages map[int]string, servers map[string]string) {
	changed := func(s agentRolloutServer) bool {
		last, ok := servers[s.ID]
		return s.State != last && (ok || s.State != "pending")
	}
	printServer := func(s agentRolloutServer) {
		servers[s.ID] = s.State
		fmt.Fprintf(w, "%s: %s\n", s.Name, agentServerText(r, s))
	}
	for _, s := range r.Servers {
		if (s.State == "done" || s.State == "failed" || s.State == "skipped") && changed(s) {
			printServer(s)
		}
	}
	for i, st := range r.Stages {
		last, ok := stages[i]
		if st.State == last || (!ok && st.State == "waiting") {
			continue
		}
		stages[i] = st.State
		fmt.Fprintf(w, "Stage %d of %d (%s, %s): %s\n", i+1, len(r.Stages), st.Name, plural(st.Servers, "server", "servers"), agentStageText(r, st))
	}
	for _, s := range r.Servers {
		if changed(s) {
			printServer(s)
		}
	}
}

// agentRolloutSummary gives the state of an update of the agents in one sentence.
func agentRolloutSummary(r agentRollout) string {
	line := fmt.Sprintf("The update of the agents to %s %s: %d of %s updated", r.ToVersion, agentRolloutText(agentRolloutStates, r.State), r.Updated, plural(len(r.Servers), "server", "servers"))
	if r.Failed > 0 {
		line += fmt.Sprintf(", %d failed", r.Failed)
	}
	return line + "."
}

// agentRolloutFailures names the servers whose update failed, or gives "" when no update failed.
func agentRolloutFailures(r agentRollout) string {
	var failed []string
	for _, s := range r.Servers {
		if s.State == "failed" {
			failed = append(failed, s.Name)
		}
	}
	if len(failed) == 0 {
		return ""
	}
	return ": the update failed on " + strings.Join(failed, ", ")
}

// agentRolloutNext tells what an administrator can do with a paused update.
func agentRolloutNext(r agentRollout) string {
	if r.Failed > 0 {
		return `Run "cf servers agent-rollout resume" to try the failed servers again, or "cf servers agent-rollout stop" to stop the update`
	}
	return `Run "cf servers agent-rollout resume" to continue the update`
}

// agentStageText gives the state of a stage of an update of the agents.
func agentStageText(r agentRollout, st agentRolloutStage) string {
	if t, ok := agentStoppedStageStates[st.State]; ok && r.State == "stopped" {
		return t
	}
	return agentRolloutText(agentStageStates, st.State)
}

// agentServerText gives the state of a server in an update of the agents, with the error of a
// failed server.
func agentServerText(r agentRollout, s agentRolloutServer) string {
	if t, ok := agentStoppedServerStates[s.State]; ok && r.State == "stopped" {
		return t
	}
	text := agentRolloutText(agentServerStates, s.State)
	if (s.State == "failed" || s.State == "skipped") && s.Error != nil {
		text += ": " + oneLine(*s.Error)
	}
	return text
}

// agentRolloutText gives the text of a state, or the state itself when it has no text.
func agentRolloutText(texts map[string]string, state string) string {
	if t, ok := texts[state]; ok {
		return t
	}
	return state
}

// printAgentRolloutColumns prints rows in aligned columns with an indent. A line has no spaces
// at its end, also when its last cell is empty.
func printAgentRolloutColumns(w io.Writer, rows [][]string) {
	if len(rows) == 0 {
		return
	}
	var b strings.Builder
	tw := tabwriter.NewWriter(&b, 0, 4, 2, ' ', 0)
	for _, r := range rows {
		fmt.Fprintln(tw, strings.Join(r, "\t"))
	}
	tw.Flush()
	for _, line := range strings.Split(strings.TrimSuffix(b.String(), "\n"), "\n") {
		fmt.Fprintln(w, "  "+strings.TrimRight(line, " "))
	}
}
