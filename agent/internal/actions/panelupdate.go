package actions

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/selfupdate"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// G20: the update of the panel from the panel.
//
// The panel sends four jobs to the agent of its own server, one after the other
// (App\Services\PanelUpdates): CheckPanelUpdate, a backup of the panel (BackupPanel), an
// update of the agent to the new release (UpdateAgent) when the agent is older, and
// UpdatePanel. UpdatePanel changes the panel to the version of this agent:
//
//  1. It checks the images of the release again (panel.check).
//  2. It stops the panel, and keeps a copy of the units, of panel.env and of the database in
//     DataDir/panel-update (panel.copy).
//  3. It writes the units of the new release and starts the panel (panel.install). The API
//     runs the new migrations when it starts.
//  4. It sets the route of the panel in the edge proxy.
//  5. It checks that the new API answers and that the services of the panel stay up.
//
// When a step fails, the root helper puts back the copy (panel.rollback). When the panel sent
// UpdateAgent for this update, the root helper also puts back the previous agent binary, and
// the agent starts again with it: a newer agent does not operate with an older panel.
//
// The mark file DataDir/panel-update/update.json has the phase of the update. After a restart
// of the agent, the agent continues the update or puts back the previous panel
// (ResumePanelUpdate). The root helper removes the copy only after a good update or a good
// rollback.

// The names of the operations of the root helper for the update of the panel.
const (
	opPanelCheck    = "panel.check"
	opPanelCopy     = "panel.copy"
	opPanelFinish   = "panel.finish"
	opPanelInstall  = "panel.install"
	opPanelPull     = "panel.pull"
	opPanelResume   = "panel.resume"
	opPanelRollback = "panel.rollback"
	opPanelServices = "panel.services"
)

// The phases of an update of the panel in the mark file.
const (
	// panelCopying: the panel can be stopped, and the copy is not complete.
	panelCopying = "copying"
	// panelCopied: the panel is stopped, and the copy is complete.
	panelCopied = "copied"
	// panelInstalling: the units and panel.env can have the new release.
	panelInstalling = "installing"
	// panelInstalled: the panel operates with the new release.
	panelInstalled = "installed"
	// panelRollingBack: the root helper puts back the copy.
	panelRollingBack = "rolling_back"
	// panelRollbackFailed: the copy is not back. The agent does not continue the update, and
	// it keeps the copy for the administrator.
	panelRollbackFailed = "rollback_failed"
	// panelDone and panelRolledBack: the update or the rollback is complete. The copy can go.
	// The root helper writes the phase before it removes the copy, so that a copy that it
	// cannot remove does not come back at the next start of the agent.
	panelDone       = "done"
	panelRolledBack = "rolled_back"
)

// panelUpdateLimit is the maximum age of the copy of the panel database when the agent starts
// the new release. The panel fails a job after 3 hours. After this time, the agent puts back
// the previous panel.
const panelUpdateLimit = 150 * time.Minute

// panelRestoreLimit is the maximum age of a copy that the root helper puts back. An older
// copy can be older than the data of a panel that operates. The root helper then keeps it for
// the administrator. The panel fails a job after 3 hours.
const panelRestoreLimit = 3 * time.Hour

// panelRollbackResumeLimit is the maximum time after the start of a rollback in which the
// root helper continues it, for example after the agent stopped. After it, the root helper
// keeps the copy for the administrator.
const panelRollbackResumeLimit = time.Hour

// panelUpdateTimeout is the time limit of the operations of the root helper that change the
// panel. They continue when the worker stops.
const panelUpdateTimeout = 30 * time.Minute

// panelImageNames are the images of the panel (quadlet.PanelUnits).
var panelImageNames = []string{"postgresql", "panel-api", "panel-web"}

// panelUnitName is the name of a unit of the panel.
var panelUnitName = regexp.MustCompile(`^cf-panel(-[a-z]+)*\.container$`)

// panelAPIImage finds the image of the API in its unit, for example
// "Image=ghcr.io/itbm-labs/panel-api:0.4.0".
var panelAPIImage = regexp.MustCompile(`(?m)^Image=(\S+)/panel-api:(\S+)$`)

// The steps of UpdatePanel. The panel shows their names (App\Enums\AgentAction).
const (
	panelStepCheck = iota
	panelStepCopy
	panelStepInstall
	panelStepRoute
	panelStepVerify
)

// panelUpdateMark is the content of the mark file of an update of the panel.
type panelUpdateMark struct {
	Job           string    `json:"job"`
	From          string    `json:"from"`
	To            string    `json:"to"`
	At            time.Time `json:"at"`
	Phase         string    `json:"phase"`
	RollbackAgent bool      `json:"rollbackAgent"`
	// RollbackAt is the start of the rollback (the phase rolling_back).
	RollbackAt time.Time `json:"rollbackAt,omitzero"`
}

type (
	panelVersionIn struct {
		Version string
	}
	panelCheckOut struct {
		From string
	}
	panelJobIn struct {
		Job           string
		RollbackAgent bool
	}
	panelRollbackOut struct {
		// Panel is true when the root helper put back the previous panel, or started the
		// stopped panel again. PanelError is the error when the panel did not change and
		// did not start again. It is not an error of the call, so that the agent part of the
		// rollback still runs and the worker gets its result.
		Panel      bool
		PanelError string
		// Agent is true when the root helper put back the previous agent binary. AgentError
		// is the error when it could not.
		Agent      bool
		AgentError string
	}
	panelServiceState struct {
		Name     string
		Active   string
		Restarts int
	}
)

func (d *Deps) panelUpdateDir() string   { return filepath.Join(d.DataDir, "panel-update") }
func (d *Deps) panelUpdateMark() string  { return filepath.Join(d.panelUpdateDir(), "update.json") }
func (d *Deps) panelUpdateDump() string  { return filepath.Join(d.panelUpdateDir(), "panel.dump") }
func (d *Deps) panelUpdateUnits() string { return filepath.Join(d.panelUpdateDir(), "units") }
func (d *Deps) panelUpdateEnv() string   { return filepath.Join(d.panelUpdateDir(), "panel.env") }

// agentVersion is the version of this agent with no "v", for example "0.5.0".
func (d *Deps) agentVersion() string {
	if d.Updater == nil {
		return ""
	}
	return strings.TrimPrefix(d.Updater.Current, "v")
}

// panelImageRefs gives the images of the panel of a version.
func panelImageRefs(registry, version string) []string {
	refs := make([]string, 0, len(panelImageNames))
	for _, name := range panelImageNames {
		refs = append(refs, registry+"/"+name+":"+version)
	}
	return refs
}

// panelRelease checks the version of a release, and gives it with no "v".
func panelRelease(version string) (string, error) {
	version = strings.TrimPrefix(version, "v")
	if err := validate.Version(version); err != nil {
		return "", err
	}
	return version, nil
}

// CheckPanelUpdate pulls the images of a release of the panel and checks them before an update
// (G20). It does not change the panel.
func (d *Deps) CheckPanelUpdate(req *agentv1.CheckPanelUpdateRequest) (jobs.Job, error) {
	version, err := panelRelease(req.GetVersion())
	if err != nil {
		return jobs.Job{}, err
	}
	var from string
	return jobs.Job{ID: req.GetJobId(), Key: "agent", Long: true, Steps: []jobs.Step{
		{Name: "Pull panel images", Do: func(ctx context.Context) error {
			if err := d.refuseWhileRestarting(); err != nil {
				return err
			}
			return d.pullPanel(ctx, version)
		}},
		{Name: "Check migrations", Do: func(ctx context.Context) error {
			out, err := d.checkPanel(ctx, version)
			from = out.From
			return err
		}},
	}, Result: func() map[string]any { return map[string]any{"from": from} }}, nil
}

// UpdatePanel changes the panel to the version of this agent (G20). The panel sends it after
// the update of the agent. The version of the request must be the version of this agent.
func (d *Deps) UpdatePanel(req *agentv1.UpdatePanelRequest) (jobs.Job, error) {
	version, err := panelRelease(req.GetVersion())
	if err != nil {
		return jobs.Job{}, err
	}
	return d.updatePanelJob(req.GetJobId(), version, req.GetRollbackAgent(), 0), nil
}

// ResumePanelUpdate gives the update of the panel that stopped when the agent stopped. The
// job continues after the last complete phase. A copy that is too old goes back. finished
// gives the result of a job that the runner has on disk ("succeeded" or "failed"). A job with
// a result does not run again: the agent only removes the copy of a job that succeeded.
func (d *Deps) ResumePanelUpdate(finished func(id string) string) (jobs.Job, bool) {
	ctx := context.Background()
	m, err := d.resumePanelMark(ctx)
	if err != nil {
		slog.Error("read the mark of the update of the panel", "err", err)
		return jobs.Job{}, false
	}
	if m.Job == "" {
		return jobs.Job{}, false
	}
	switch finished(m.Job) {
	case "succeeded":
		if err := d.finishPanelUpdate(ctx, m.Job); err != nil {
			slog.Warn("remove the copy of the panel", "job", m.Job, "err", err)
		}
		return jobs.Job{}, false
	case "failed":
		slog.Error("the update of the panel failed, but its copy is in place", "job", m.Job, "phase", m.Phase, "dir", d.panelUpdateDir())
		return jobs.Job{}, false
	}
	start := panelStepInstall
	switch m.Phase {
	case panelCopying:
		start = panelStepCopy
	case panelInstalled:
		start = panelStepRoute
	}
	// The step "Update the panel containers" refuses an old copy, a copy of a different
	// version, and a rollback that did not complete. The agent then puts back the panel. A
	// panel with the new release continues to the check, also after a long stop: the agent
	// does not put back an old copy over a panel that operated.
	if m.Phase == panelRollingBack || m.Phase != panelInstalled && time.Since(m.At) > panelUpdateLimit {
		start = panelStepInstall
	}
	slog.Info("continue the update of the panel", "job", m.Job, "phase", m.Phase, "to", m.To)
	return d.updatePanelJob(m.Job, m.To, m.RollbackAgent, start), true
}

// errAgentRestarting is the error of a job that changes the agent or the panel while the agent
// waits to start again with its previous binary.
var errAgentRestarting = errors.New("the agent starts again with its previous version when the other jobs are complete. Try again when the agent reports its previous version")

// refuseWhileRestarting refuses a job that changes the agent or the panel while the agent
// waits to start again with its previous binary (agentRestarting).
func (d *Deps) refuseWhileRestarting() error {
	if d.agentRestarting.Load() {
		return errAgentRestarting
	}
	return nil
}

// updatePanelJob gives the job UpdatePanel. startAt is the first step.
func (d *Deps) updatePanelJob(id, version string, rollbackAgent bool, startAt int) jobs.Job {
	own := d.agentVersion()
	// same is true when the panel has the version of this agent already. The job then only
	// checks the route and the panel.
	same := false
	rolledBack := false
	agentBack := false
	// rollback puts back the previous panel once. The steps call it, so that the error of the
	// job tells the panel what the agent did.
	rollback := func(ctx context.Context, step int) string {
		if rolledBack {
			return ""
		}
		rolledBack = true
		out, err := d.rollbackPanel(ctx, id, rollbackAgent)
		agentBack = out.Agent
		var note []string
		switch {
		case err != nil:
			slog.Error("put back the previous panel", "job", id, "err", err)
			note = append(note, "The agent could not put back the previous panel: "+err.Error())
		case out.PanelError != "":
			// The database and the units did not change.
			note = append(note, "The agent could not start the previous panel again: "+out.PanelError)
		case out.Panel:
			note = append(note, "The agent put back the previous panel.")
			// The report of the failure goes to the previous panel. Wait until it answers.
			if err := d.waitPanelAPI(ctx, id, step, 36*d.panelPoll()); err != nil {
				slog.Warn("the previous panel does not answer after the rollback", "job", id, "err", err)
			}
		}
		if agentBack {
			note = append(note, "The agent puts back its previous version and starts again.")
		}
		if out.AgentError != "" {
			note = append(note, "The agent could not put back its previous version: "+out.AgentError)
		}
		return strings.Join(note, " ")
	}
	guard := func(step int, do func(ctx context.Context) error) func(ctx context.Context) error {
		return func(ctx context.Context) error {
			err := do(ctx)
			if err == nil || errors.Is(err, jobs.ErrInterrupted) {
				return err
			}
			if note := rollback(context.WithoutCancel(ctx), step); note != "" {
				return fmt.Errorf("%w. %s", err, note)
			}
			return err
		}
	}
	check := guard(panelStepCheck, func(ctx context.Context) error {
		if version != own {
			return fmt.Errorf("the agent has version %s, not %s. Update the agent of the panel server first", own, version)
		}
		out, err := d.checkPanel(ctx, version)
		same = err == nil && out.From == own
		return err
	})
	steps := []jobs.Step{
		// The refusal comes before the guard: this job did not change the panel.
		panelStepCheck: {Name: "Check migrations", Do: func(ctx context.Context) error {
			if err := d.refuseWhileRestarting(); err != nil {
				return err
			}
			return check(ctx)
		}},
		panelStepCopy: {Name: "Stop the panel and copy the database", Do: guard(panelStepCopy, func(ctx context.Context) error {
			if same {
				return nil
			}
			return d.copyPanel(ctx, id, rollbackAgent)
		})},
		panelStepInstall: {Name: "Update the panel containers", Do: guard(panelStepInstall, func(ctx context.Context) error {
			if same {
				return nil
			}
			return d.installPanelUpdate(ctx, id)
		})},
		panelStepRoute: {Name: "Update the panel route", Do: guard(panelStepRoute, d.updatePanelRoute)},
		panelStepVerify: {Name: "Check the panel", Do: guard(panelStepVerify, func(ctx context.Context) error {
			if err := d.waitPanelAPI(ctx, id, panelStepVerify, 60*d.panelPoll()); err != nil {
				return err
			}
			if err := d.checkPanelServices(ctx); err != nil {
				return err
			}
			// The copy is not necessary now. The panel operates with the new release, so an
			// error here does not fail the job. At the next start, the agent removes a copy
			// of a job that succeeded (ResumePanelUpdate).
			if err := d.finishPanelUpdate(context.WithoutCancel(ctx), id); err != nil {
				slog.Warn("remove the copy of the panel", "job", id, "err", err)
			}
			return nil
		})},
	}
	return jobs.Job{ID: id, Key: "agent", Long: true, Steps: steps, StartAt: startAt,
		// A panic in a step: the steps did not put back the panel.
		OnFailure: func(ctx context.Context) { rollback(ctx, panelStepCheck) },
		// The previous agent binary is in place: the agent starts again with it. A restart
		// closes the agent port until all jobs end, so it waits for the other jobs first
		// (adversarial review, finding G1-06). The runner calls AfterFailure while the job
		// holds the lock of its key, so the wait is in a goroutine: a job with the same key
		// waits for that lock, and the restart did not come until the time limit.
		AfterFailure: func() {
			if !agentBack || d.Restart == nil {
				return
			}
			// The job still holds the lock of its key here, so each later job with the key
			// "agent" sees the mark.
			d.agentRestarting.Store(true)
			go func() {
				for deadline := time.Now().Add(170 * time.Minute); d.OtherJobs != nil && d.OtherJobs(id) > 0 && time.Now().Before(deadline); {
					time.Sleep(d.panelPoll())
				}
				d.Restart()
			}()
		},
		Result: func() map[string]any { return map[string]any{"version": own} },
	}
}

// updatePanelRoute sets the route of the panel in the edge proxy again, with its certificate
// method. The edge proxy of the new agent version can need a different route.
func (d *Deps) updatePanelRoute(ctx context.Context) error {
	domain, err := d.panelDomain(ctx)
	if err != nil {
		return fmt.Errorf("this server has no panel: %w", err)
	}
	method, err := d.Edge.PanelCertificate(ctx, domain)
	if err != nil {
		return err
	}
	return d.Edge.ApplyPanel(ctx, domain, cmp.Or(method, caddy.PanelInternal), quadlet.PanelAPIPort, quadlet.PanelWebPort, quadlet.PanelTerminalPort)
}

// panelPoll is the time between two checks of the panel. The agent waits 5 minutes (60 checks)
// for the new panel API, 3 minutes for the previous panel API after a rollback, and 20 seconds
// (4 checks) between two checks of the services.
func (d *Deps) panelPoll() time.Duration {
	return cmp.Or(d.PanelUpdatePoll, 5*time.Second)
}

// waitPanelAPI sends a "running" event of the job to the panel until the panel API answers.
// The API answers only after it ran its migrations.
func (d *Deps) waitPanelAPI(ctx context.Context, job string, step int, limit time.Duration) error {
	if d.PanelEvent == nil {
		return nil
	}
	deadline := time.Now().Add(limit)
	for {
		try, cancel := context.WithTimeout(ctx, 30*time.Second)
		err := d.PanelEvent(try, job, step)
		cancel()
		if err == nil {
			return nil
		}
		if time.Now().After(deadline) {
			return fmt.Errorf("the panel API did not answer in %s: %w", limit, err)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(d.panelPoll()):
		}
	}
}

// checkPanelServices checks that each service of the panel is active, and that no service
// starts again and again.
func (d *Deps) checkPanelServices(ctx context.Context) error {
	first, err := d.panelServiceStates(ctx)
	if err != nil {
		return err
	}
	if err := activePanelServices(first); err != nil {
		return err
	}
	wait := 4 * d.panelPoll()
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-time.After(wait):
	}
	second, err := d.panelServiceStates(ctx)
	if err != nil {
		return err
	}
	if err := activePanelServices(second); err != nil {
		return err
	}
	for i, s := range second {
		if i < len(first) && s.Restarts > first[i].Restarts {
			return fmt.Errorf("the service %s of the panel started again %d times in %s", s.Name, s.Restarts-first[i].Restarts, wait)
		}
	}
	return nil
}

func activePanelServices(states []panelServiceState) error {
	for _, s := range states {
		if s.Active != "active" {
			return fmt.Errorf("the service %s of the panel is not active (%s)", s.Name, cmp.Or(s.Active, "unknown"))
		}
	}
	return nil
}

// pullPanel pulls the images of a release of the panel. The signature policy of Podman refuses
// an image with no good signature of the release key (FR-1101).
func (d *Deps) pullPanel(ctx context.Context, version string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opPanelPull, panelVersionIn{Version: version}, nil)
	}
	version, err := panelRelease(version)
	if err != nil {
		return err
	}
	if d.Registry == "" {
		return errors.New("this agent does not know the registry of the panel images")
	}
	if _, _, err := d.runningPanel(); err != nil {
		return err
	}
	for _, image := range panelImageRefs(d.Registry, version) {
		if _, err := d.Host.Podman(ctx, PanelUser, "pull", "--quiet", image); err != nil {
			return err
		}
	}
	return nil
}

// runningPanel gives the registry and the version of the panel in the units: the image of the
// API. Only root can change the units.
func (d *Deps) runningPanel() (registry, version string, err error) {
	dir, err := d.Host.UnitDir(PanelUser)
	if err != nil {
		return "", "", fmt.Errorf("this server has no panel: %w", err)
	}
	b, err := readNoFollow(filepath.Join(dir, panelAPIContainer+".container"))
	if err != nil {
		return "", "", fmt.Errorf("this server has no panel: %w", err)
	}
	m := panelAPIImage.FindSubmatch(b)
	if m == nil {
		return "", "", errors.New("the unit of the panel API has no image of the panel")
	}
	if err := validate.Version(string(m[2])); err != nil {
		return "", "", fmt.Errorf("the image of the panel API: %w", err)
	}
	return string(m[1]), string(m[2]), nil
}

// ensurePanelImages pulls each image of the panel that is not on the server.
func (d *Deps) ensurePanelImages(ctx context.Context, registry, version string) error {
	for _, image := range panelImageRefs(registry, version) {
		if _, err := d.Host.Podman(ctx, PanelUser, "image", "exists", image); err == nil {
			continue
		}
		if _, err := d.Host.Podman(ctx, PanelUser, "pull", "--quiet", image); err != nil {
			return err
		}
	}
	return nil
}

// checkPanel compares the images of the panel that operates with the images of a release. It
// refuses a release that changes or removes a migration of the current release, or that has a
// different major version of PostgreSQL. It gives the version of the panel that operates.
func (d *Deps) checkPanel(ctx context.Context, version string) (out panelCheckOut, err error) {
	if d.Gate != nil {
		err = d.Gate.Call(ctx, opPanelCheck, panelVersionIn{Version: version}, &out)
		return out, err
	}
	version, err = panelRelease(version)
	if err != nil {
		return out, err
	}
	if d.Registry == "" {
		return out, errors.New("this agent does not know the registry of the panel images")
	}
	registry, from, err := d.runningPanel()
	if err != nil {
		return out, err
	}
	out.From = from
	if from == version {
		return out, nil
	}
	if selfupdate.Older(version, from) {
		return out, fmt.Errorf("the panel has version %s. It cannot go back to the older version %s", from, version)
	}
	if err := d.ensurePanelImages(ctx, registry, from); err != nil {
		return out, err
	}
	if err := d.ensurePanelImages(ctx, d.Registry, version); err != nil {
		return out, err
	}
	current, err := d.imageMigrations(ctx, registry, from)
	if err != nil {
		return out, err
	}
	next, err := d.imageMigrations(ctx, d.Registry, version)
	if err != nil {
		return out, err
	}
	if changed := changedMigrations(current, next); len(changed) > 0 {
		return out, migrationsError(from, version, changed)
	}
	a, err := d.imagePostgresMajor(ctx, registry+"/postgresql:"+from)
	if err != nil {
		return out, err
	}
	b, err := d.imagePostgresMajor(ctx, d.Registry+"/postgresql:"+version)
	if err != nil {
		return out, err
	}
	if a != b {
		return out, fmt.Errorf("release %s changes the major version of PostgreSQL of the panel database (%s to %s). An update in place cannot keep the data of the panel. Refer to \"Update to a new release\" in the installation guide",
			version, cmp.Or(a, "unknown"), cmp.Or(b, "unknown"))
	}
	return out, nil
}

// imageMigrations reads the migrations of the image of the panel API of a version. Podman
// copies them from a container that it makes and does not start, so no program of the image
// runs.
func (d *Deps) imageMigrations(ctx context.Context, registry, version string) (map[string]string, error) {
	image := registry + "/panel-api:" + version
	name := "cf-panel-check-" + version + "-" + randomHex(16)
	if _, err := d.Host.Podman(ctx, PanelUser, "create", "--pull=never", "--name", name, image); err != nil {
		return nil, err
	}
	defer func() {
		if _, err := d.Host.Podman(context.WithoutCancel(ctx), PanelUser, "rm", "--force", "--volumes", name); err != nil {
			slog.Warn("remove the container of the check of the panel", "name", name, "err", err)
		}
	}()
	archive, err := d.Host.Podman(ctx, PanelUser, "cp", name+":"+panelMigrationsDir, "-")
	if err != nil {
		return nil, fmt.Errorf("read the migrations of %s: %w", image, err)
	}
	hashes, err := migrationHashes(strings.NewReader(archive))
	if err != nil {
		return nil, fmt.Errorf("%s: %w", image, err)
	}
	return hashes, nil
}

// imagePostgresMajor gives the major version of PostgreSQL of the database image of the panel
// (PG_MAJOR in the environment of the image), or "" when the image does not tell it.
func (d *Deps) imagePostgresMajor(ctx context.Context, image string) (string, error) {
	out, err := d.Host.Podman(ctx, PanelUser, "image", "inspect", "--format", "{{json .Config.Env}}", image)
	if err != nil {
		return "", err
	}
	var env []string
	if err := json.Unmarshal([]byte(strings.TrimSpace(out)), &env); err != nil {
		return "", fmt.Errorf("read the environment of %s: %w", image, err)
	}
	for _, kv := range env {
		if v, ok := strings.CutPrefix(kv, "PG_MAJOR="); ok {
			return v, nil
		}
	}
	return "", nil
}

// readPanelMark reads the mark file of the update of the panel. ok is false with no mark.
func (d *Deps) readPanelMark() (m panelUpdateMark, ok bool, err error) {
	b, err := os.ReadFile(d.panelUpdateMark())
	if errors.Is(err, os.ErrNotExist) {
		return m, false, nil
	}
	if err != nil {
		return m, false, err
	}
	if err := json.Unmarshal(b, &m); err != nil {
		return m, false, fmt.Errorf("read %s: %w", d.panelUpdateMark(), err)
	}
	return m, true, nil
}

// writePanelMark writes the mark file in one step.
func (d *Deps) writePanelMark(m panelUpdateMark) error {
	b, err := json.Marshal(m)
	if err != nil {
		return err
	}
	path := d.panelUpdateMark()
	f, err := os.OpenFile(path+".tmp", os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	if _, err := f.Write(b); err != nil {
		f.Close()
		return err
	}
	if err := f.Sync(); err != nil {
		f.Close()
		return err
	}
	if err := f.Close(); err != nil {
		return err
	}
	if err := os.Rename(path+".tmp", path); err != nil {
		return err
	}
	return syncFile(d.panelUpdateDir())
}

// copyPanel stops the panel, and keeps a copy of its units, of panel.env and of its database.
// The database stays on. It is safe to run it again for the same job before the new release
// starts.
func (d *Deps) copyPanel(ctx context.Context, job string, rollbackAgent bool) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opPanelCopy, panelJobIn{Job: job, RollbackAgent: rollbackAgent}, nil)
	}
	if err := validate.ID(job); err != nil {
		return err
	}
	d.panelMu.Lock()
	defer d.panelMu.Unlock()
	own := d.agentVersion()
	if own == "" {
		return errors.New("this agent does not know its version")
	}
	_, from, err := d.runningPanel()
	if err != nil {
		return err
	}
	m, ok, err := d.readPanelMark()
	if err != nil {
		return err
	}
	// The copy of a complete update or rollback is not necessary. The root helper could not
	// remove it before.
	stale := ok && (m.Phase == panelDone || m.Phase == panelRolledBack)
	switch {
	case stale:
	case ok && m.Job != job:
		return fmt.Errorf("the update %s of the panel is not complete (%s). Its copy of the panel is in %s", m.Job, m.Phase, d.panelUpdateDir())
	case ok && m.Phase == panelCopied:
		return nil
	case ok && m.Phase != panelCopying:
		return fmt.Errorf("the update of the panel is in the phase %q. The agent does not copy the database again", m.Phase)
	}
	if from == own {
		return fmt.Errorf("the panel has version %s already", own)
	}
	// The root helper checks the release itself: the worker can skip the step "Check
	// migrations".
	if _, err := d.checkPanel(ctx, own); err != nil {
		return err
	}
	// A directory with no mark is from an update that did not start.
	if !ok || stale {
		if err := os.RemoveAll(d.panelUpdateDir()); err != nil {
			return err
		}
	}
	if err := os.MkdirAll(d.panelUpdateDir(), 0o700); err != nil {
		return err
	}
	m = panelUpdateMark{Job: job, From: from, To: own, At: time.Now().UTC(), Phase: panelCopying, RollbackAgent: rollbackAgent}
	if err := d.writePanelMark(m); err != nil {
		return err
	}
	if err := d.keepPanelFiles(); err != nil {
		return err
	}
	// The panel does not change its database after the copy.
	if err := d.stopPanelApps(ctx, false); err != nil {
		return err
	}
	if err := os.Remove(d.panelUpdateDump()); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	if err := d.dumpPanelDatabase(ctx, d.panelUpdateDump()); err != nil {
		return err
	}
	// The copy must be on the disk before the new release changes the database.
	if err := syncFile(d.panelUpdateDump()); err != nil {
		return err
	}
	m.Phase = panelCopied
	return d.writePanelMark(m)
}

// keepPanelFiles copies the units of the panel and panel.env to the directory of the update.
func (d *Deps) keepPanelFiles() error {
	dir, err := d.Host.UnitDir(PanelUser)
	if err != nil {
		return err
	}
	entries, err := os.ReadDir(dir)
	if err != nil {
		return err
	}
	units := d.panelUpdateUnits()
	if err := os.RemoveAll(units); err != nil {
		return err
	}
	if err := os.MkdirAll(units, 0o700); err != nil {
		return err
	}
	for _, e := range entries {
		if !panelUnitName.MatchString(e.Name()) {
			continue
		}
		b, err := readNoFollow(filepath.Join(dir, e.Name()))
		if err != nil {
			return err
		}
		if err := writeSynced(filepath.Join(units, e.Name()), b); err != nil {
			return err
		}
	}
	if err := syncFile(units); err != nil {
		return err
	}
	b, err := readNoFollow(PanelEnvFile(d.DataDir))
	if err != nil {
		return err
	}
	if len(b) == 0 {
		return fmt.Errorf("%s is empty", PanelEnvFile(d.DataDir))
	}
	return writeSynced(d.panelUpdateEnv(), b)
}

// writeSynced writes a file of the copy of the panel and puts it on the disk.
func writeSynced(path string, b []byte) error {
	f, err := os.OpenFile(path, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	if _, err := f.Write(b); err != nil {
		f.Close()
		return err
	}
	if err := f.Sync(); err != nil {
		f.Close()
		return err
	}
	return f.Close()
}

// syncFile puts a file or the entries of a directory on the disk.
func syncFile(path string) error {
	f, err := os.Open(path)
	if err != nil {
		return err
	}
	defer f.Close()
	return f.Sync()
}

// panelApps gives the services of the panel apart from the database, from the units of the
// panel: a release can add or remove a service. The services of panelServices come first, in
// their order, and the other services follow in alphabetical order.
func (d *Deps) panelApps() ([]string, error) {
	dir, err := d.Host.UnitDir(PanelUser)
	if err != nil {
		return nil, err
	}
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, err
	}
	units := map[string]bool{}
	for _, e := range entries {
		if panelUnitName.MatchString(e.Name()) && e.Name() != quadlet.PanelDatabaseContainer+".container" {
			units[strings.TrimSuffix(e.Name(), ".container")+".service"] = true
		}
	}
	var services, other []string
	for _, service := range panelServices {
		if units[service] {
			services = append(services, service)
			delete(units, service)
		}
	}
	for service := range units {
		other = append(other, service)
	}
	slices.Sort(other)
	return append(services, other...), nil
}

// stopPanelApps stops the services of the panel that use the database, in the reverse order
// of their start. With bestEffort, a service that does not stop does not stop the others.
func (d *Deps) stopPanelApps(ctx context.Context, bestEffort bool) error {
	services, err := d.panelApps()
	if err != nil {
		return err
	}
	slices.Reverse(services)
	for _, service := range services {
		if _, err := d.Host.Systemctl(ctx, PanelUser, "stop", service); err != nil {
			if !bestEffort {
				return err
			}
			slog.Warn("stop a service of the panel", "service", service, "err", err)
		}
	}
	return nil
}

// startPanelApps starts the services of the panel that use the database.
func (d *Deps) startPanelApps(ctx context.Context) error {
	services, err := d.panelApps()
	if err != nil {
		return err
	}
	for _, service := range services {
		if _, err := d.Host.Systemctl(ctx, PanelUser, "start", service); err != nil {
			return err
		}
	}
	return nil
}

// panelSpec gives the panel of a version with the settings of this server.
func (d *Deps) panelSpec(version string) (quadlet.Panel, error) {
	if d.Registry == "" {
		return quadlet.Panel{}, errors.New("this agent does not know the registry of the panel images")
	}
	domain, err := PanelDomain(PanelEnvFile(d.DataDir))
	if err != nil {
		return quadlet.Panel{}, err
	}
	return quadlet.Panel{Registry: d.Registry, Version: version, Domain: domain, DataDir: filepath.Join(d.DataDir, "panel"), Gvisor: d.runtime(),
		APIPort: quadlet.PanelAPIPort, WebPort: quadlet.PanelWebPort, AgentPort: quadlet.PanelAgentPort, DatabasePort: quadlet.PanelDatabasePort, TerminalPort: quadlet.PanelTerminalPort}, nil
}

// installPanelUpdate writes the units of the version of this agent and starts the panel. It
// needs the copy of this job.
func (d *Deps) installPanelUpdate(ctx context.Context, job string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opPanelInstall, jobIn{Job: job}, nil)
	}
	if err := validate.ID(job); err != nil {
		return err
	}
	d.panelMu.Lock()
	defer d.panelMu.Unlock()
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), panelUpdateTimeout)
	defer cancel()
	m, ok, err := d.readPanelMark()
	if err != nil {
		return err
	}
	if !ok || m.Job != job {
		return errors.New("this update has no copy of the panel")
	}
	if !slices.Contains([]string{panelCopied, panelInstalling, panelInstalled}, m.Phase) {
		return fmt.Errorf("the update of the panel is in the phase %q", m.Phase)
	}
	if own := d.agentVersion(); m.To != own {
		return fmt.Errorf("the agent has version %s, but the update is to version %s", own, m.To)
	}
	if m.To == m.From || selfupdate.Older(m.To, m.From) {
		return fmt.Errorf("the copy is of version %s. The panel does not go to version %s", m.From, m.To)
	}
	if age := time.Since(m.At); age > panelUpdateLimit {
		return fmt.Errorf("the copy of the panel is %s old", age.Round(time.Minute))
	}
	p, err := d.panelSpec(m.To)
	if err != nil {
		return err
	}
	m.Phase = panelInstalling
	if err := d.writePanelMark(m); err != nil {
		return err
	}
	if err := d.installPanel(ctx, p, false); err != nil {
		return err
	}
	m.Phase = panelInstalled
	return d.writePanelMark(m)
}

// panelServiceStates gives the state of the database and of each service of the panel.
func (d *Deps) panelServiceStates(ctx context.Context) (out []panelServiceState, err error) {
	if d.Gate != nil {
		err = d.Gate.Call(ctx, opPanelServices, nil, &out)
		return out, err
	}
	for _, service := range append([]string{quadlet.PanelDatabaseContainer + ".service"}, panelServices...) {
		text, err := d.Host.Systemctl(ctx, PanelUser, "show", "--property=ActiveState,NRestarts", service)
		if err != nil {
			return nil, err
		}
		s := panelServiceState{Name: service}
		for line := range strings.Lines(text) {
			key, value, _ := strings.Cut(strings.TrimSpace(line), "=")
			switch key {
			case "ActiveState":
				s.Active = value
			case "NRestarts":
				s.Restarts, _ = strconv.Atoi(value)
			}
		}
		out = append(out, s)
	}
	return out, nil
}

// rollbackPanel puts back the panel of the copy of the job. When the panel did not get the new
// release, it only starts the panel again. With rollbackAgent, it also puts back the previous
// agent binary when the panel does not have the version of this agent. The caller then
// restarts the agent.
func (d *Deps) rollbackPanel(ctx context.Context, job string, rollbackAgent bool) (out panelRollbackOut, err error) {
	if d.Gate != nil {
		err = d.Gate.Call(ctx, opPanelRollback, panelJobIn{Job: job, RollbackAgent: rollbackAgent}, &out)
		return out, err
	}
	if err := validate.ID(job); err != nil {
		return out, err
	}
	d.panelMu.Lock()
	defer d.panelMu.Unlock()
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), panelUpdateTimeout)
	defer cancel()
	m, ok, err := d.readPanelMark()
	if err != nil {
		return out, err
	}
	if ok && m.Job == job {
		rollbackAgent = rollbackAgent || m.RollbackAgent
		switch m.Phase {
		case panelDone, panelRolledBack, panelRollbackFailed:
			return out, fmt.Errorf("the update of the panel is in the phase %q", m.Phase)
		case panelCopying, panelCopied:
			// The units and the database did not change, so the copy is not necessary. The
			// mark goes also when the panel does not start: the update does not continue.
			startErr := d.startPanelApps(ctx)
			d.removePanelCopy(m, panelRolledBack)
			if startErr != nil {
				slog.Error("start the panel again", "job", job, "err", startErr)
				out.PanelError = startErr.Error()
			} else {
				out.Panel = true
			}
		default:
			var err error
			// A copy that is too old can be older than the data of a panel that operated. A
			// rollback that started continues only soon after its start: else a worker could
			// stop a rollback and continue it much later.
			if age := time.Since(m.At); m.Phase != panelRollingBack && age > panelRestoreLimit {
				err = fmt.Errorf("the copy of the panel is %s old. The agent does not put it back", age.Round(time.Minute))
			} else if age := time.Since(m.RollbackAt); m.Phase == panelRollingBack && age > panelRollbackResumeLimit {
				err = fmt.Errorf("the rollback of the panel started %s ago. The agent does not continue it", age.Round(time.Minute))
			} else {
				err = d.restorePanelCopy(ctx, m)
			}
			if err != nil {
				m.Phase = panelRollbackFailed
				if werr := d.writePanelMark(m); werr != nil {
					slog.Error("write the mark of the update of the panel", "err", werr)
				}
				return out, fmt.Errorf("%w. The copy of the panel from before the update is in %s", err, d.panelUpdateDir())
			}
			d.removePanelCopy(m, panelRolledBack)
			out.Panel = true
		}
	}
	if rollbackAgent && d.Updater != nil {
		// The agent goes back only when the panel has a different version: a newer agent
		// does not operate with an older panel.
		if _, running, err := d.runningPanel(); err == nil && running != d.agentVersion() {
			if _, err := os.Stat(d.Updater.Previous()); err == nil {
				// The panel is back already, so this error does not fail the rollback.
				if err := d.Updater.Rollback(); err != nil {
					slog.Error("put back the previous agent", "job", job, "err", err)
					out.AgentError = err.Error()
				} else {
					out.Agent = true
				}
			}
		}
	}
	return out, nil
}

// removePanelCopy writes the last phase of the update and removes the copy. The phase stays
// when the root helper cannot remove the copy, so that the update does not continue.
func (d *Deps) removePanelCopy(m panelUpdateMark, phase string) {
	m.Phase = phase
	if err := d.writePanelMark(m); err != nil {
		slog.Error("write the mark of the update of the panel", "err", err)
	}
	if err := os.RemoveAll(d.panelUpdateDir()); err != nil {
		slog.Warn("remove the copy of the panel", "err", err)
	}
}

// restorePanelCopy puts back the units, panel.env and the database of the copy, and starts the
// panel. The database of the new release can have tables that the copy does not have, so the
// copy goes into an empty schema.
func (d *Deps) restorePanelCopy(ctx context.Context, m panelUpdateMark) error {
	saved, err := os.ReadDir(d.panelUpdateUnits())
	if err != nil {
		return err
	}
	keep := map[string]string{}
	for _, e := range saved {
		if !panelUnitName.MatchString(e.Name()) {
			continue
		}
		b, err := os.ReadFile(filepath.Join(d.panelUpdateUnits(), e.Name()))
		if err != nil {
			return err
		}
		keep[e.Name()] = string(b)
	}
	if keep[panelAPIContainer+".container"] == "" {
		return errors.New("the copy has no units of the panel")
	}
	env, err := os.ReadFile(d.panelUpdateEnv())
	if err != nil {
		return err
	}
	if len(env) == 0 {
		return errors.New("the copy of panel.env is empty")
	}
	if info, err := os.Stat(d.panelUpdateDump()); err != nil || info.Size() == 0 {
		return errors.Join(err, errors.New("the copy has no dump of the panel database"))
	}
	if m.Phase != panelRollingBack {
		m.Phase = panelRollingBack
		m.RollbackAt = time.Now().UTC()
		if err := d.writePanelMark(m); err != nil {
			return err
		}
	}
	if err := d.stopPanelApps(ctx, true); err != nil {
		return err
	}
	dir, err := d.Host.UnitDir(PanelUser)
	if err != nil {
		return err
	}
	// The units of the new release that the previous release does not have.
	current, err := os.ReadDir(dir)
	if err != nil {
		return err
	}
	for _, e := range current {
		if _, ok := keep[e.Name()]; ok || !panelUnitName.MatchString(e.Name()) {
			continue
		}
		if _, err := d.Host.Systemctl(ctx, PanelUser, "stop", strings.TrimSuffix(e.Name(), ".container")+".service"); err != nil {
			slog.Warn("stop a service of the panel", "unit", e.Name(), "err", err)
		}
		if err := d.Host.RemoveUnit(PanelUser, e.Name()); err != nil {
			return err
		}
	}
	for name, content := range keep {
		if _, err := d.Host.WriteUnit(PanelUser, name, content); err != nil {
			return err
		}
	}
	envFile := PanelEnvFile(d.DataDir)
	if _, err := host.WriteFile(envFile, string(env), 0o600); err != nil {
		return err
	}
	if _, err := d.Run.Run(ctx, "chown", "--no-dereference", PanelUser+":"+PanelUser, envFile); err != nil {
		return err
	}
	if _, err := d.Host.Systemctl(ctx, PanelUser, "daemon-reload"); err != nil {
		return err
	}
	// The database of the previous release.
	if _, err := d.Host.Systemctl(ctx, PanelUser, "restart", quadlet.PanelDatabaseContainer+".service"); err != nil {
		return err
	}
	if err := d.waitPanelDatabase(ctx); err != nil {
		return err
	}
	// The update stays in the state "running" in the copy: the job reports the failure.
	if err := d.restorePanelDatabase(ctx, d.panelUpdateDump(), filepath.Join(d.panelUpdateDir(), "panel.sql"), ""); err != nil {
		return err
	}
	return d.startPanelApps(ctx)
}

// panelEmptySchema removes all tables of the panel database before a restore. The tables of a
// newer release are not in the dump, so pg_restore --clean does not remove them.
const panelEmptySchema = "DROP SCHEMA public CASCADE;\nCREATE SCHEMA public;\n"

// panelStopUpdateSQL stops an update of the panel in the database of a backup. A backup from
// before an update has the update in the state "running". Without this, the restored panel
// continued that update. The SQL of pg_restore sets an empty search_path, so each table name
// has its schema.
const panelStopUpdateSQL = `
DO $$
BEGIN
  IF to_regclass('public.settings') IS NOT NULL THEN
    UPDATE public.settings SET value = (value::jsonb || jsonb_build_object(
        'state', 'failed',
        'error', 'The update stopped because an administrator restored the panel from a backup. Start the update again.',
        'finishedAt', to_char(now() AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"+00:00"')))::json,
      updated_at = now()
    WHERE key = 'panel_update' AND value->>'state' = 'running';
  END IF;
END $$;
`

// restorePanelDatabase puts back a dump of the panel database (the custom format of pg_dump).
// pg_restore writes the SQL of the dump to sqlFile. psql then removes all tables, runs the SQL
// and then the SQL of after, in one transaction: an error leaves the database as it was.
func (d *Deps) restorePanelDatabase(ctx context.Context, dumpFile, sqlFile, after string) error {
	args, err := d.panelDatabaseExec("pg_restore", "--no-owner", "--no-privileges", "--file=-")
	if err != nil {
		return err
	}
	dump, err := os.Open(dumpFile)
	if err != nil {
		return err
	}
	defer dump.Close()
	if err := os.Remove(sqlFile); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	sql, err := os.OpenFile(sqlFile, os.O_CREATE|os.O_EXCL|os.O_RDWR, 0o600)
	if err != nil {
		return err
	}
	defer os.Remove(sqlFile)
	defer sql.Close()
	if err := d.Run.Stream(ctx, dump, sql, "runuser", args...); err != nil {
		return fmt.Errorf("read the dump of the panel database: %w", err)
	}
	if _, err := sql.Seek(0, io.SeekStart); err != nil {
		return err
	}
	args, err = d.panelDatabaseExec("psql", "--username="+quadlet.PanelDatabaseName, "--dbname="+quadlet.PanelDatabaseName,
		"--no-psqlrc", "--single-transaction", "--set=ON_ERROR_STOP=1", "--quiet")
	if err != nil {
		return err
	}
	if err := d.Run.Stream(ctx, io.MultiReader(strings.NewReader(panelEmptySchema), sql, strings.NewReader(after)), io.Discard, "runuser", args...); err != nil {
		return fmt.Errorf("put back the panel database: %w", err)
	}
	return nil
}

// finishPanelUpdate removes the copy of a complete update.
func (d *Deps) finishPanelUpdate(ctx context.Context, job string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opPanelFinish, jobIn{Job: job}, nil)
	}
	if err := validate.ID(job); err != nil {
		return err
	}
	d.panelMu.Lock()
	defer d.panelMu.Unlock()
	m, ok, err := d.readPanelMark()
	if err != nil || !ok {
		return err
	}
	if m.Job != job {
		return fmt.Errorf("the copy of the panel is of the update %s", m.Job)
	}
	if m.Phase != panelInstalled && m.Phase != panelDone {
		return fmt.Errorf("the update of the panel is in the phase %q", m.Phase)
	}
	m.Phase = panelDone
	if err := d.writePanelMark(m); err != nil {
		return err
	}
	return os.RemoveAll(d.panelUpdateDir())
}

// resumePanelMark gives the mark of an update that the agent must continue. The job is empty
// with no such update. The agent does not continue after a failed rollback.
func (d *Deps) resumePanelMark(ctx context.Context) (m panelUpdateMark, err error) {
	if d.Gate != nil {
		err = d.Gate.Call(ctx, opPanelResume, nil, &m)
		return m, err
	}
	d.panelMu.Lock()
	defer d.panelMu.Unlock()
	m, ok, err := d.readPanelMark()
	if err != nil || !ok {
		return panelUpdateMark{}, err
	}
	if !slices.Contains([]string{panelCopying, panelCopied, panelInstalling, panelInstalled, panelRollingBack}, m.Phase) {
		return panelUpdateMark{}, nil
	}
	if validate.ID(m.Job) != nil || validate.Version(m.To) != nil {
		return panelUpdateMark{}, fmt.Errorf("the mark %s is not valid", d.panelUpdateMark())
	}
	return m, nil
}

// panelUpdateRootOps are the operations of the root helper for the update of the panel
// (RootOps). The worker gives only a version or a job ID. The root helper makes each path,
// each image and each unit from its own settings.
func (d *Deps) panelUpdateRootOps() map[string]gate.Handler {
	return map[string]gate.Handler{
		opPanelCheck: gate.Op(func(ctx context.Context, in panelVersionIn) (panelCheckOut, error) {
			return d.checkPanel(ctx, in.Version)
		}),
		opPanelCopy: none(func(ctx context.Context, in panelJobIn) error {
			return d.copyPanel(ctx, in.Job, in.RollbackAgent)
		}),
		opPanelFinish:  none(func(ctx context.Context, in jobIn) error { return d.finishPanelUpdate(ctx, in.Job) }),
		opPanelInstall: none(func(ctx context.Context, in jobIn) error { return d.installPanelUpdate(ctx, in.Job) }),
		opPanelPull:    none(func(ctx context.Context, in panelVersionIn) error { return d.pullPanel(ctx, in.Version) }),
		opPanelResume:  gate.Op(func(ctx context.Context, _ gate.None) (panelUpdateMark, error) { return d.resumePanelMark(ctx) }),
		opPanelRollback: gate.Op(func(ctx context.Context, in panelJobIn) (panelRollbackOut, error) {
			return d.rollbackPanel(ctx, in.Job, in.RollbackAgent)
		}),
		opPanelServices: gate.Op(func(ctx context.Context, _ gate.None) ([]panelServiceState, error) { return d.panelServiceStates(ctx) }),
	}
}
