package actions

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/selfupdate"
)

// G20: the update of the panel from the panel.

const (
	panelPodman    = "runuser -u cf-panel -- env XDG_RUNTIME_DIR=/run/user/988 podman "
	panelSystemctl = "systemctl --user --machine=cf-panel@ "
	panelDB988     = panelPodman + "exec -i cf-panel-db "
	panelRegistry  = "ghcr.io/itbm-labs"
)

// panelUpdateServer gives the worker of the agent 0.5.0 on a panel server with the panel 0.4.0.
// The two releases have the same migrations and the same PostgreSQL.
func panelUpdateServer(t *testing.T) (*Deps, *execx.Fake, *fakeEdge) {
	t.Helper()
	d, f := boundary(t)
	root := rootOf(d)
	binary := filepath.Join(t.TempDir(), "cf-agent")
	both(d, func(d *Deps) {
		d.Registry = panelRegistry
		d.Updater = &selfupdate.Updater{Current: "0.5.0", Binary: binary}
		d.PanelUpdatePoll = time.Millisecond
	})
	for path, content := range map[string]string{binary: "agent 0.5.0", binary + ".previous": "agent 0.4.0"} {
		if err := os.WriteFile(path, []byte(content), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	writePanelUnits(t, root, "0.4.0")
	if err := writeFile(PanelEnvFile(root.DataDir), []byte("APP_URL=https://panel.example.com\nAPP_KEY=base64:server\nCF_AGENT_LATEST=0.4.0\n")); err != nil {
		t.Fatal(err)
	}
	if err := writeFile(filepath.Join(root.DataDir, "panel", "db.env"), []byte("DB_PASSWORD="+strings.Repeat("ab", 24)+"\n")); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Join(root.DataDir, "panel", "db"), 0o700); err != nil {
		t.Fatal(err)
	}
	migrations := map[string]string{"2026_01_01_000000_create_users.php": "<?php // users"}
	next := map[string]string{"2026_01_01_000000_create_users.php": "<?php // users", "2026_02_01_000000_add_jobs.php": "<?php // jobs"}
	f.Rules = []execx.Rule{
		{Prefix: panelPodman + "cp cf-panel-check-0.4.0-", Output: string(migrationsTar(t, migrations))},
		{Prefix: panelPodman + "cp cf-panel-check-0.5.0-", Output: string(migrationsTar(t, next))},
		{Prefix: panelPodman + "image inspect ", Output: `["PATH=/usr/bin","PG_MAJOR=18"]` + "\n"},
		{Prefix: panelSystemctl + "show ", Output: "ActiveState=active\nNRestarts=2\n"},
		{Prefix: panelDB988 + "pg_dump ", Output: "PGDMP-0.4.0"},
		{Prefix: panelDB988 + "pg_restore ", Output: "SQL-0.4.0"},
	}
	return d, f, d.Edge.(*fakeEdge)
}

// noResult is the runner with no final record of a job (ResumePanelUpdate).
func noResult(string) string { return "" }

// writePanelUnits writes the units of the panel of a version, as InstallPanel does.
func writePanelUnits(t *testing.T, root *Deps, version string) {
	t.Helper()
	p, err := root.panelSpec(version)
	if err != nil {
		// The units of the first test panel: panel.env is not there yet.
		p = quadlet.Panel{Registry: panelRegistry, Version: version, Domain: "panel.example.com", DataDir: filepath.Join(root.DataDir, "panel"), Gvisor: root.Gvisor,
			APIPort: quadlet.PanelAPIPort, WebPort: quadlet.PanelWebPort, AgentPort: quadlet.PanelAgentPort, DatabasePort: quadlet.PanelDatabasePort, TerminalPort: quadlet.PanelTerminalPort}
	}
	for name, content := range quadlet.PanelUnits(p) {
		if _, err := root.Host.WriteUnit(PanelUser, name, content); err != nil {
			t.Fatal(err)
		}
	}
}

// panelUnits reads the units of the panel.
func panelUnits(t *testing.T, root *Deps) map[string]string {
	t.Helper()
	dir, err := root.Host.UnitDir(PanelUser)
	if err != nil {
		t.Fatal(err)
	}
	entries, err := os.ReadDir(dir)
	if err != nil {
		t.Fatal(err)
	}
	units := map[string]string{}
	for _, e := range entries {
		b, err := os.ReadFile(filepath.Join(dir, e.Name()))
		if err != nil {
			t.Fatal(err)
		}
		units[e.Name()] = string(b)
	}
	return units
}

// runJob runs a job as the runner does: from StartAt, with OnFailure after a failed step.
func runJob(job jobs.Job) error {
	for i, s := range job.Steps {
		if i < job.StartAt {
			continue
		}
		if err := s.Do(context.Background()); err != nil {
			if job.OnFailure != nil {
				job.OnFailure(context.Background())
			}
			if job.AfterFailure != nil {
				job.AfterFailure()
			}
			return err
		}
	}
	return nil
}

// assertOrder checks that each command ran, in this order.
func assertOrder(t *testing.T, calls []string, want ...string) {
	t.Helper()
	last := -1
	for _, w := range want {
		i := slices.IndexFunc(calls[last+1:], func(c string) bool { return strings.HasPrefix(c, w) })
		if i < 0 {
			t.Fatalf("no call %q after call %d:\n%s", w, last, strings.Join(calls, "\n"))
		}
		last += i + 1
	}
}

func TestCheckPanelUpdatePullsTheImagesAndComparesTheMigrations(t *testing.T) {
	d, f, _ := panelUpdateServer(t)
	job, err := d.CheckPanelUpdate(&agentv1.CheckPanelUpdateRequest{JobId: jobID, Version: "v0.5.0"})
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	assertOrder(t, f.Calls,
		panelPodman+"pull --quiet ghcr.io/itbm-labs/postgresql:0.5.0",
		panelPodman+"pull --quiet ghcr.io/itbm-labs/panel-api:0.5.0",
		panelPodman+"pull --quiet ghcr.io/itbm-labs/panel-web:0.5.0",
		panelPodman+"create --pull=never --name cf-panel-check-0.4.0-",
		panelPodman+"cp cf-panel-check-0.4.0-",
		panelPodman+"rm --force --volumes cf-panel-check-0.4.0-",
		panelPodman+"create --pull=never --name cf-panel-check-0.5.0-",
		panelPodman+"image inspect --format {{json .Config.Env}} ghcr.io/itbm-labs/postgresql:0.4.0",
		panelPodman+"image inspect --format {{json .Config.Env}} ghcr.io/itbm-labs/postgresql:0.5.0",
	)
	if job.Result()["from"] != "0.4.0" {
		t.Errorf("result = %v", job.Result())
	}
	// The check does not run a program of the image, and does not change the panel.
	for _, c := range f.Calls {
		if strings.Contains(c, " run ") || strings.Contains(c, " start ") || strings.Contains(c, " stop ") || strings.HasPrefix(c, panelSystemctl) {
			t.Errorf("the check changes the panel: %s", c)
		}
	}
}

func TestCheckPanelUpdateRefusesAReleaseThatTheUpdateCannotKeep(t *testing.T) {
	for name, tc := range map[string]struct {
		version string
		rules   func(t *testing.T) []execx.Rule
		want    string
	}{
		"a changed migration": {version: "0.5.0", rules: func(t *testing.T) []execx.Rule {
			return []execx.Rule{{Prefix: panelPodman + "cp cf-panel-check-0.5.0-", Output: string(migrationsTar(t, map[string]string{"2026_01_01_000000_create_users.php": "<?php // changed"}))}}
		}, want: "release 0.5.0 changes 1 migrations of release 0.4.0"},
		"a new major version of PostgreSQL": {version: "0.5.0", rules: func(*testing.T) []execx.Rule {
			return []execx.Rule{{Prefix: panelPodman + "image inspect --format {{json .Config.Env}} ghcr.io/itbm-labs/postgresql:0.5.0", Output: `["PG_MAJOR=19"]`}}
		}, want: "major version of PostgreSQL of the panel database (18 to 19)"},
		"an older release": {version: "0.3.0", want: "cannot go back to the older version 0.3.0"},
		"an image with no signature": {version: "0.5.0", rules: func(*testing.T) []execx.Rule {
			return []execx.Rule{{Prefix: panelPodman + "pull --quiet ghcr.io/itbm-labs/panel-api:0.5.0", Err: errors.New("Source image rejected: A signature was required, but no signature exists")}}
		}, want: "no signature exists"},
	} {
		d, f, _ := panelUpdateServer(t)
		if tc.rules != nil {
			f.Rules = append(tc.rules(t), f.Rules...)
		}
		job, err := d.CheckPanelUpdate(&agentv1.CheckPanelUpdateRequest{JobId: jobID, Version: tc.version})
		if err := run(t)(job, err); err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%s: error = %v, want %q", name, err, tc.want)
		}
		// The root helper checks the release again before it stops the panel: the worker
		// can skip the check. The pull of a release with no signature leaves no image.
		if tc.version == "0.5.0" && name != "an image with no signature" {
			if err := rootOf(d).copyPanel(context.Background(), jobID, false); err == nil || !strings.Contains(err.Error(), tc.want) {
				t.Errorf("%s: copy error = %v, want %q", name, err, tc.want)
			}
			if f.Called(panelDB988+"pg_dump") || f.Called(panelSystemctl+"stop ") {
				t.Errorf("%s: the root helper stops the panel for a release that it refuses", name)
			}
		}
	}
	d, _, _ := panelUpdateServer(t)
	if _, err := d.CheckPanelUpdate(&agentv1.CheckPanelUpdateRequest{JobId: jobID, Version: "latest"}); err == nil {
		t.Error("a version that is not valid must fail")
	}
}

func TestUpdatePanelCopiesTheDatabaseAndStartsTheNewRelease(t *testing.T) {
	d, f, edge := panelUpdateServer(t)
	root := rootOf(d)
	var events []int
	d.PanelEvent = func(_ context.Context, id string, step int) error {
		if id != jobID {
			t.Errorf("event of the job %s", id)
		}
		events = append(events, step)
		return nil
	}
	restarted := false
	d.Restart = func() { restarted = true }
	job, err := d.UpdatePanel(&agentv1.UpdatePanelRequest{JobId: jobID, Version: "0.5.0", RollbackAgent: true})
	if err != nil {
		t.Fatal(err)
	}
	f.Rules = append([]execx.Rule{{Prefix: panelDB988 + "pg_dump ", Output: "PGDMP-0.4.0", Do: func() error {
		// The panel API is stopped when the copy starts.
		if !slices.Contains(f.Calls, panelSystemctl+"stop cf-panel-api.service") {
			t.Error("the copy starts before the panel stops")
		}
		return nil
	}}}, f.Rules...)
	if err := runJob(job); err != nil {
		t.Fatal(err)
	}
	if names := stepNames(job); !slices.Equal(names, []string{"Check migrations", "Stop the panel and copy the database", "Update the panel containers", "Update the panel route", "Check the panel"}) {
		t.Errorf("steps = %q; the panel shows these names (AgentAction::UpdatePanel)", names)
	}
	assertOrder(t, f.Calls,
		panelPodman+"create --pull=never --name cf-panel-check-0.4.0-",
		panelSystemctl+"stop cf-panel-web.service",
		panelSystemctl+"stop cf-panel-api.service",
		panelDB988+"pg_dump --format=custom",
		// The images are on the server after the check: the update does not pull them again.
		panelPodman+"image exists ghcr.io/itbm-labs/panel-api:0.5.0",
		panelSystemctl+"daemon-reload",
		panelSystemctl+"restart cf-panel-db.service",
		panelSystemctl+"restart cf-panel-api.service",
		panelSystemctl+"restart cf-panel-web.service",
		panelSystemctl+"show --property=ActiveState,NRestarts cf-panel-db.service",
	)
	if slices.ContainsFunc(f.Calls, func(c string) bool { return strings.HasPrefix(c, panelPodman+"pull ") }) {
		t.Errorf("the update pulls an image: %q", f.Calls)
	}
	if !strings.Contains(panelUnits(t, root)["cf-panel-api.container"], "Image=ghcr.io/itbm-labs/panel-api:0.5.0\n") {
		t.Error("the units do not have the new release")
	}
	if b, _ := os.ReadFile(PanelEnvFile(root.DataDir)); !strings.Contains(string(b), "CF_AGENT_LATEST=0.5.0\n") {
		t.Errorf("panel.env = %q", b)
	}
	if !slices.Equal(edge.panelRoutes, []string{"panel.example.com internal"}) {
		t.Errorf("panel routes = %q", edge.panelRoutes)
	}
	if !slices.Equal(events, []int{panelStepVerify}) {
		t.Errorf("events = %v; the check waits for the new panel API", events)
	}
	if _, err := os.Lstat(root.panelUpdateDir()); !os.IsNotExist(err) {
		t.Errorf("the copy stays after a good update: %v", err)
	}
	if b, _ := os.ReadFile(root.Updater.Binary); string(b) != "agent 0.5.0" || restarted {
		t.Errorf("a good update changes the agent: %q, restarted %v", b, restarted)
	}
	if job.Result()["version"] != "0.5.0" {
		t.Errorf("result = %v", job.Result())
	}
}

func stepNames(job jobs.Job) []string {
	names := []string{}
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	return names
}

func TestUpdatePanelPutsBackThePanelAndTheAgentWhenTheNewPanelFails(t *testing.T) {
	for name, fail := range map[string]func(d *Deps, f *execx.Fake){
		"a service that stops": func(_ *Deps, f *execx.Fake) {
			f.Rules = append([]execx.Rule{{Prefix: panelSystemctl + "show --property=ActiveState,NRestarts cf-panel-queue.service", Output: "ActiveState=activating\nNRestarts=7\n"}}, f.Rules...)
		},
		"an API that does not answer": func(d *Deps, _ *execx.Fake) {
			root := rootOf(d)
			d.PanelEvent = func(context.Context, string, int) error {
				// The previous panel answers after the rollback.
				if _, err := os.Lstat(root.panelUpdateDir()); err == nil {
					return errors.New("connection refused")
				}
				return nil
			}
		},
		"a route that the edge proxy refuses": func(d *Deps, _ *execx.Fake) {
			d.Edge.(*fakeEdge).failPanelRoute = errors.New("the edge proxy refuses the route")
		},
	} {
		d, f, _ := panelUpdateServer(t)
		root := rootOf(d)
		before := panelUnits(t, root)
		beforeEnv, _ := os.ReadFile(PanelEnvFile(root.DataDir))
		restart := make(chan struct{}, 1)
		d.Restart = func() { restart <- struct{}{} }
		fail(d, f)
		job, err := d.UpdatePanel(&agentv1.UpdatePanelRequest{JobId: jobID, Version: "0.5.0", RollbackAgent: true})
		if err != nil {
			t.Fatal(err)
		}
		err = runJob(job)
		if err == nil || !strings.Contains(err.Error(), "The agent put back the previous panel.") || !strings.Contains(err.Error(), "The agent puts back its previous version") {
			t.Fatalf("%s: error = %v", name, err)
		}
		if after := panelUnits(t, root); !mapsEqual(after, before) {
			t.Errorf("%s: the units are not the units of the previous release", name)
		}
		if b, _ := os.ReadFile(PanelEnvFile(root.DataDir)); string(b) != string(beforeEnv) {
			t.Errorf("%s: panel.env = %q, want %q", name, b, beforeEnv)
		}
		// The database of the previous release, with the copy in an empty schema.
		assertOrder(t, f.Calls,
			panelDB988+"pg_dump --format=custom",
			panelSystemctl+"restart cf-panel-api.service",
			panelSystemctl+"stop cf-panel-web.service",
			panelSystemctl+"stop cf-panel-api.service",
			panelSystemctl+"daemon-reload",
			panelSystemctl+"restart cf-panel-db.service",
			panelDB988+"pg_isready ",
			panelDB988+"pg_restore --no-owner --no-privileges --file=-",
			panelDB988+"psql --username=cloudfactory --dbname=cloudfactory --no-psqlrc --single-transaction --set=ON_ERROR_STOP=1 --quiet",
			panelSystemctl+"start cf-panel-api.service",
			panelSystemctl+"start cf-panel-web.service",
		)
		i := slices.IndexFunc(f.Calls, func(c string) bool { return strings.HasPrefix(c, panelDB988+"pg_restore ") })
		if f.Inputs[i] != "PGDMP-0.4.0" || f.Inputs[i+1] != panelEmptySchema+"SQL-0.4.0" {
			t.Errorf("%s: the restore inputs are %q and %q", name, f.Inputs[i], f.Inputs[i+1])
		}
		if _, err := os.Lstat(root.panelUpdateDir()); !os.IsNotExist(err) {
			t.Errorf("%s: the copy stays after a good rollback: %v", name, err)
		}
		// A newer agent does not operate with an older panel.
		if b, _ := os.ReadFile(root.Updater.Binary); string(b) != "agent 0.4.0" {
			t.Errorf("%s: agent binary %q", name, b)
		}
		select {
		case <-restart:
		case <-time.After(5 * time.Second):
			t.Errorf("%s: the agent does not start again", name)
		}
	}
}

func mapsEqual(a, b map[string]string) bool {
	if len(a) != len(b) {
		return false
	}
	for k, v := range a {
		if b[k] != v {
			return false
		}
	}
	return true
}

func TestUpdatePanelNeedsTheVersionOfTheAgent(t *testing.T) {
	for _, rollbackAgent := range []bool{false, true} {
		d, f, _ := panelUpdateServer(t)
		root := rootOf(d)
		job, err := d.UpdatePanel(&agentv1.UpdatePanelRequest{JobId: jobID, Version: "0.6.0", RollbackAgent: rollbackAgent})
		if err != nil {
			t.Fatal(err)
		}
		if err := runJob(job); err == nil || !strings.Contains(err.Error(), "the agent has version 0.5.0, not 0.6.0") {
			t.Fatalf("error = %v", err)
		}
		if slices.ContainsFunc(f.Calls, func(c string) bool { return strings.HasPrefix(c, panelSystemctl) }) {
			t.Errorf("the job changes the panel: %q", f.Calls)
		}
		// The panel has version 0.4.0: the agent goes back to it only when this update
		// changed the agent.
		want := map[bool]string{false: "agent 0.5.0", true: "agent 0.4.0"}[rollbackAgent]
		if b, _ := os.ReadFile(root.Updater.Binary); string(b) != want {
			t.Errorf("rollbackAgent %v: agent binary %q, want %q", rollbackAgent, b, want)
		}
	}
}

func TestUpdatePanelToTheSameVersionOnlyChecksThePanel(t *testing.T) {
	d, f, edge := panelUpdateServer(t)
	writePanelUnits(t, rootOf(d), "0.5.0")
	job, err := d.UpdatePanel(&agentv1.UpdatePanelRequest{JobId: jobID, Version: "0.5.0", RollbackAgent: true})
	if err != nil {
		t.Fatal(err)
	}
	if err := runJob(job); err != nil {
		t.Fatal(err)
	}
	for _, c := range f.Calls {
		if strings.HasPrefix(c, panelSystemctl) && !strings.HasPrefix(c, panelSystemctl+"show ") || strings.Contains(c, "pg_dump") {
			t.Errorf("the job changes the panel: %s", c)
		}
	}
	if len(edge.panelRoutes) != 1 {
		t.Errorf("panel routes = %q", edge.panelRoutes)
	}
}

func TestTheAgentContinuesAnUpdateOfThePanelAfterARestart(t *testing.T) {
	for phase, want := range map[string]int{panelCopying: panelStepCopy, panelCopied: panelStepInstall, panelInstalling: panelStepInstall, panelInstalled: panelStepRoute} {
		d, f, _ := panelUpdateServer(t)
		root := rootOf(d)
		if err := os.MkdirAll(root.panelUpdateDir(), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := root.keepPanelFiles(); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(root.panelUpdateDump(), []byte("PGDMP-0.4.0"), 0o600); err != nil {
			t.Fatal(err)
		}
		if err := root.writePanelMark(panelUpdateMark{Job: jobID, From: "0.4.0", To: "0.5.0", At: time.Now(), Phase: phase, RollbackAgent: true}); err != nil {
			t.Fatal(err)
		}
		job, ok := d.ResumePanelUpdate(noResult)
		if !ok || job.ID != jobID || job.StartAt != want || job.Key != "agent" {
			t.Fatalf("%s: resume = %v %v, start at %d, want %d", phase, job.ID, ok, job.StartAt, want)
		}
		if err := runJob(job); err != nil {
			t.Fatalf("%s: %v", phase, err)
		}
		if phase != panelInstalled && !strings.Contains(panelUnits(t, root)["cf-panel-api.container"], "panel-api:0.5.0") {
			t.Errorf("%s: the units do not have the new release", phase)
		}
		if _, err := os.Lstat(root.panelUpdateDir()); !os.IsNotExist(err) {
			t.Errorf("%s: the copy stays: %v", phase, err)
		}
		if phase == panelInstalling && f.Called(panelDB988+"pg_dump") {
			t.Errorf("%s: the agent copies the database of the new release", phase)
		}
	}
}

func TestTheAgentPutsBackAnOldUpdateOfThePanelAfterARestart(t *testing.T) {
	for _, phase := range []string{panelCopied, panelInstalling, panelRollingBack} {
		d, f, _ := panelUpdateServer(t)
		root := rootOf(d)
		if err := os.MkdirAll(root.panelUpdateDir(), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := root.keepPanelFiles(); err != nil {
			t.Fatal(err)
		}
		before := panelUnits(t, root)
		if phase != panelCopied {
			// The new units are in place.
			writePanelUnits(t, root, "0.5.0")
		}
		if err := os.WriteFile(root.panelUpdateDump(), []byte("PGDMP-0.4.0"), 0o600); err != nil {
			t.Fatal(err)
		}
		// Older than the limit of the install, but not older than the limit of a restore. A
		// rollback that started a short time ago continues, whatever the age of the copy.
		m := panelUpdateMark{Job: jobID, From: "0.4.0", To: "0.5.0", At: time.Now().Add(-160 * time.Minute), Phase: phase}
		if phase == panelRollingBack {
			m.At, m.RollbackAt = time.Now().Add(-5*time.Hour), time.Now().Add(-10*time.Minute)
		}
		if err := root.writePanelMark(m); err != nil {
			t.Fatal(err)
		}
		job, ok := d.ResumePanelUpdate(noResult)
		if !ok {
			t.Fatalf("%s: no resume", phase)
		}
		if err := runJob(job); err == nil || !strings.Contains(err.Error(), "The agent put back the previous panel.") {
			t.Fatalf("%s: error = %v", phase, err)
		}
		if !mapsEqual(panelUnits(t, root), before) {
			t.Errorf("%s: the units are not the units of the previous release", phase)
		}
		// Only the copy of a panel that got the new release goes back into the database.
		if restored := f.Called(panelDB988 + "psql "); restored != (phase != panelCopied) {
			t.Errorf("%s: restore of the database %v", phase, restored)
		}
	}
}

func TestAFailedRollbackOfThePanelKeepsTheCopy(t *testing.T) {
	d, f, _ := panelUpdateServer(t)
	root := rootOf(d)
	f.Rules = append([]execx.Rule{
		{Prefix: panelSystemctl + "show --property=ActiveState,NRestarts cf-panel-api.service", Output: "ActiveState=failed\nNRestarts=0\n"},
		{Prefix: panelDB988 + "psql ", Err: errors.New("ERROR: relation \"users\" already exists")},
	}, f.Rules...)
	job, err := d.UpdatePanel(&agentv1.UpdatePanelRequest{JobId: jobID, Version: "0.5.0", RollbackAgent: true})
	if err != nil {
		t.Fatal(err)
	}
	err = runJob(job)
	if err == nil || !strings.Contains(err.Error(), "The agent could not put back the previous panel") || !strings.Contains(err.Error(), root.panelUpdateDir()) {
		t.Fatalf("error = %v", err)
	}
	m, ok, err := root.readPanelMark()
	if err != nil || !ok || m.Phase != panelRollbackFailed {
		t.Errorf("mark = %+v %v %v", m, ok, err)
	}
	if b, _ := os.ReadFile(root.panelUpdateDump()); string(b) != "PGDMP-0.4.0" {
		t.Errorf("the copy of the database is gone: %q", b)
	}
	// The agent does not continue the update, and a new update does not remove the copy.
	if _, ok := d.ResumePanelUpdate(noResult); ok {
		t.Error("the agent continues after a failed rollback")
	}
	if b, _ := os.ReadFile(root.Updater.Binary); string(b) != "agent 0.5.0" {
		t.Errorf("the agent goes back after a failed rollback: %q", b)
	}
	other, err := d.UpdatePanel(&agentv1.UpdatePanelRequest{JobId: "01jbq3z5k8n6t4w2x9y7r5p3aa", Version: "0.5.0"})
	if err != nil {
		t.Fatal(err)
	}
	writePanelUnits(t, root, "0.4.0")
	if err := runJob(other); err == nil || !strings.Contains(err.Error(), "is not complete (rollback_failed)") {
		t.Errorf("error = %v", err)
	}
	if b, _ := os.ReadFile(root.panelUpdateDump()); string(b) != "PGDMP-0.4.0" {
		t.Errorf("a new update removes the copy: %q", b)
	}
}

func TestTheRootHelperChecksTheUpdateOfThePanel(t *testing.T) {
	d, _, _ := panelUpdateServer(t)
	ctx := context.Background()
	for name, call := range map[string]func() error{
		"a job ID that is not valid": func() error { return d.copyPanel(ctx, "../x", false) },
		"an install with no copy":    func() error { return d.installPanelUpdate(ctx, jobID) },
		"a version that is not valid": func() error {
			_, err := d.checkPanel(ctx, "0.5.0 --tls-verify=false")
			return err
		},
		"a pull with no registry": func() error {
			rootOf(d).Registry = ""
			defer func() { rootOf(d).Registry = panelRegistry }()
			return d.pullPanel(ctx, "0.5.0")
		},
	} {
		if err := call(); err == nil {
			t.Errorf("%s: the root helper accepts it", name)
		}
	}
}

func TestTheAgentPutsBackNoCopyThatIsOlderThanThreeHours(t *testing.T) {
	d, f, _ := panelUpdateServer(t)
	root := rootOf(d)
	if err := os.MkdirAll(root.panelUpdateDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := root.keepPanelFiles(); err != nil {
		t.Fatal(err)
	}
	writePanelUnits(t, root, "0.5.0")
	if err := os.WriteFile(root.panelUpdateDump(), []byte("PGDMP-0.4.0"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := root.writePanelMark(panelUpdateMark{Job: jobID, From: "0.4.0", To: "0.5.0", At: time.Now().Add(-4 * time.Hour), Phase: panelInstalling}); err != nil {
		t.Fatal(err)
	}
	job, ok := d.ResumePanelUpdate(noResult)
	if !ok {
		t.Fatal("no resume")
	}
	err := runJob(job)
	if err == nil || !strings.Contains(err.Error(), "4h0m0s old. The agent does not put it back") || !strings.Contains(err.Error(), root.panelUpdateDir()) {
		t.Fatalf("error = %v", err)
	}
	if f.Called(panelDB988+"psql ") || f.Called(panelSystemctl+"stop ") {
		t.Error("the agent puts back an old copy")
	}
	if m, ok, _ := root.readPanelMark(); !ok || m.Phase != panelRollbackFailed {
		t.Errorf("mark = %+v", m)
	}
}

func TestTheAgentDoesNotRunAFinishedUpdateOfThePanelAgain(t *testing.T) {
	for state, keep := range map[string]bool{"succeeded": false, "failed": true} {
		d, f, _ := panelUpdateServer(t)
		root := rootOf(d)
		if err := os.MkdirAll(root.panelUpdateDir(), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := root.writePanelMark(panelUpdateMark{Job: jobID, From: "0.4.0", To: "0.5.0", At: time.Now(), Phase: panelInstalled}); err != nil {
			t.Fatal(err)
		}
		if _, ok := d.ResumePanelUpdate(func(id string) string { return map[string]string{jobID: state}[id] }); ok {
			t.Errorf("%s: the agent runs the job again", state)
		}
		if _, err := os.Lstat(root.panelUpdateDir()); (err == nil) != keep {
			t.Errorf("%s: the copy stays %v", state, err == nil)
		}
		if len(f.Calls) > 0 {
			t.Errorf("%s: calls %q", state, f.Calls)
		}
	}
}

func TestAPanelThatDidNotChangeStartsAgainWithNoCopy(t *testing.T) {
	d, f, _ := panelUpdateServer(t)
	root := rootOf(d)
	f.Rules = append([]execx.Rule{{Prefix: panelSystemctl + "start cf-panel-web.service", Err: errors.New("start failed")}}, f.Rules...)
	if err := root.copyPanel(context.Background(), jobID, true); err != nil {
		t.Fatal(err)
	}
	// The worker gets the result through the root helper. The panel has the previous
	// release, so the agent also goes back.
	out, err := d.rollbackPanel(context.Background(), jobID, true)
	if err != nil || out.Panel || !strings.Contains(out.PanelError, "start failed") || !out.Agent {
		t.Fatalf("rollback = %+v, %v", out, err)
	}
	// The update does not continue after the agent starts again.
	if _, err := os.Lstat(root.panelUpdateDir()); !os.IsNotExist(err) {
		t.Errorf("the copy stays: %v", err)
	}
	if _, ok := d.ResumePanelUpdate(noResult); ok {
		t.Error("the agent continues the update")
	}
}

func TestACopyOfACompleteUpdateDoesNotStopTheNextUpdate(t *testing.T) {
	for _, phase := range []string{panelDone, panelRolledBack} {
		d, _, _ := panelUpdateServer(t)
		root := rootOf(d)
		if err := os.MkdirAll(root.panelUpdateDir(), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := root.writePanelMark(panelUpdateMark{Job: "01jbq3z5k8n6t4w2x9y7r5p3aa", From: "0.3.0", To: "0.4.0", At: time.Now().Add(-48 * time.Hour), Phase: phase}); err != nil {
			t.Fatal(err)
		}
		if _, ok := d.ResumePanelUpdate(noResult); ok {
			t.Errorf("%s: the agent continues a complete update", phase)
		}
		if err := root.copyPanel(context.Background(), jobID, false); err != nil {
			t.Fatalf("%s: %v", phase, err)
		}
		if m, ok, _ := root.readPanelMark(); !ok || m.Job != jobID || m.Phase != panelCopied {
			t.Errorf("%s: mark = %+v", phase, m)
		}
	}
}

func TestAnAgentThatCannotGoBackStillReportsThePanel(t *testing.T) {
	d, f, _ := panelUpdateServer(t)
	root := rootOf(d)
	restarted := false
	d.Restart = func() { restarted = true }
	// The agent cannot write its temporary binary.
	if err := os.Mkdir(root.Updater.Binary+".rollback", 0o700); err != nil {
		t.Fatal(err)
	}
	f.Rules = append([]execx.Rule{{Prefix: panelSystemctl + "show --property=ActiveState,NRestarts cf-panel-api.service", Output: "ActiveState=failed\nNRestarts=0\n"}}, f.Rules...)
	job, err := d.UpdatePanel(&agentv1.UpdatePanelRequest{JobId: jobID, Version: "0.5.0", RollbackAgent: true})
	if err != nil {
		t.Fatal(err)
	}
	err = runJob(job)
	if err == nil || !strings.Contains(err.Error(), "The agent put back the previous panel.") || !strings.Contains(err.Error(), "The agent could not put back its previous version") {
		t.Fatalf("error = %v", err)
	}
	if restarted {
		t.Error("the agent starts again with no previous version")
	}
}

func TestAnUpdateOfThePanelNeedsItsDatabaseDirectory(t *testing.T) {
	d, _, _ := panelUpdateServer(t)
	root := rootOf(d)
	if err := os.Remove(filepath.Join(root.DataDir, "panel", "db")); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(t.TempDir(), filepath.Join(root.DataDir, "panel", "db")); err != nil {
		t.Fatal(err)
	}
	job, err := d.UpdatePanel(&agentv1.UpdatePanelRequest{JobId: jobID, Version: "0.5.0"})
	if err != nil {
		t.Fatal(err)
	}
	if err := runJob(job); err == nil || !strings.Contains(err.Error(), "is not a directory") || !strings.Contains(err.Error(), "The agent put back the previous panel.") {
		t.Errorf("error = %v", err)
	}
}

func TestTheAgentDoesNotContinueARollbackThatStoppedLongAgo(t *testing.T) {
	d, f, _ := panelUpdateServer(t)
	root := rootOf(d)
	if err := os.MkdirAll(root.panelUpdateDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := root.keepPanelFiles(); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(root.panelUpdateDump(), []byte("PGDMP-0.4.0"), 0o600); err != nil {
		t.Fatal(err)
	}
	// For example, a worker stopped the rollback on purpose, and asks for it again later.
	m := panelUpdateMark{Job: jobID, From: "0.4.0", To: "0.5.0", At: time.Now().Add(-2 * time.Hour), Phase: panelRollingBack, RollbackAt: time.Now().Add(-90 * time.Minute)}
	if err := root.writePanelMark(m); err != nil {
		t.Fatal(err)
	}
	_, err := d.rollbackPanel(context.Background(), jobID, false)
	if err == nil || !strings.Contains(err.Error(), "The agent does not continue it") || !strings.Contains(err.Error(), root.panelUpdateDir()) {
		t.Fatalf("error = %v", err)
	}
	if f.Called(panelDB988+"psql ") || f.Called(panelSystemctl+"stop ") {
		t.Error("the agent continues an old rollback")
	}
	if m, ok, _ := root.readPanelMark(); !ok || m.Phase != panelRollbackFailed {
		t.Errorf("mark = %+v", m)
	}
}

func TestTheRestartAfterARollbackWaitsOutsideTheJob(t *testing.T) {
	d, f, _ := panelUpdateServer(t)
	// A website backup runs. A job with the key "agent" waits for the lock of the job.
	var others atomic.Int32
	others.Store(1)
	d.OtherJobs = func(id string) int {
		if id != jobID {
			t.Errorf("OtherJobs(%q)", id)
		}
		return int(others.Load())
	}
	restart := make(chan struct{}, 1)
	d.Restart = func() { restart <- struct{}{} }
	f.Rules = append([]execx.Rule{{Prefix: panelSystemctl + "show --property=ActiveState,NRestarts cf-panel-api.service", Output: "ActiveState=failed\nNRestarts=0\n"}}, f.Rules...)
	job, err := d.UpdatePanel(&agentv1.UpdatePanelRequest{JobId: jobID, Version: "0.5.0", RollbackAgent: true})
	if err != nil {
		t.Fatal(err)
	}
	done := make(chan error, 1)
	go func() { done <- runJob(job) }()
	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Fatal("the job does not end while other jobs run")
	}
	select {
	case <-restart:
		t.Fatal("the agent starts again while other jobs run")
	case <-time.After(50 * time.Millisecond):
	}
	// The jobs with the key "agent" do not start until the agent starts again: they ran with
	// this agent, and the agent then started with the previous binary.
	check, err := d.CheckPanelUpdate(&agentv1.CheckPanelUpdateRequest{JobId: "01jbq3z5k8n6t4w2x9y7r5p3aa", Version: "0.5.0"})
	if err := run(t)(check, err); err == nil || !strings.Contains(err.Error(), "starts again with its previous version") {
		t.Errorf("check error = %v", err)
	}
	again, err := d.UpdatePanel(&agentv1.UpdatePanelRequest{JobId: "01jbq3z5k8n6t4w2x9y7r5p3ab", Version: "0.5.0"})
	if err != nil {
		t.Fatal(err)
	}
	if err := runJob(again); err == nil || !strings.Contains(err.Error(), "starts again with its previous version") || strings.Contains(err.Error(), "put back") {
		t.Errorf("update error = %v", err)
	}
	if f.Called(panelPodman + "pull ") {
		t.Error("a job changes the panel while the agent waits to start again")
	}
	others.Store(0)
	select {
	case <-restart:
	case <-time.After(5 * time.Second):
		t.Fatal("the agent does not start again after the other jobs")
	}
}

func TestAnUpdateOfTheAgentWaitsForTheRestartAfterARollback(t *testing.T) {
	d, _, _ := panelUpdateServer(t)
	d.agentRestarting.Store(true)
	job, err := d.UpdateAgent(&agentv1.UpdateAgentRequest{JobId: jobID, Version: "0.6.0"})
	if err != nil {
		t.Fatal(err)
	}
	if err := job.Steps[0].Do(context.Background()); !errors.Is(err, errAgentRestarting) {
		t.Errorf("error = %v", err)
	}
}
