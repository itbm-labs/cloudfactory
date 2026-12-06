package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"net/http"
	"time"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// G20: the version of the panel and the update to a new release (PanelUpdateController). The
// agent of the panel server checks the release, makes a backup of the panel and installs its
// new agent. The new agent then installs its own panel, and the API stops for a short time.

// panelUpdateState is the answer of GET /panel/update.
type panelUpdateState struct {
	CurrentVersion string `json:"currentVersion"`
	Release        struct {
		Version   *string `json:"version"`
		CheckedAt *string `json:"checkedAt"`
		Error     *string `json:"error"`
	} `json:"release"`
	Update            *panelUpdate `json:"update"`
	BackupUnavailable *string      `json:"backupUnavailable"`
	Blocked           *string      `json:"blocked"`
}

type panelUpdate struct {
	FromVersion string  `json:"fromVersion"`
	ToVersion   string  `json:"toVersion"`
	State       string  `json:"state"`
	Stage       string  `json:"stage"`
	Error       *string `json:"error"`
	StartedAt   string  `json:"startedAt"`
	FinishedAt  *string `json:"finishedAt"`
}

// panelDownLimit is the longest run of failed reads during an update. After it, cf stops the
// wait: the panel does not come back. A test can make it short.
var panelDownLimit = 45 * time.Minute

// panelStages has the text of each stage of an update, as the web panel shows it.
var panelStages = map[string]string{
	"check":      "Checking the release",
	"backup":     "Backing up the panel",
	"agent":      "Updating the agent of the panel server",
	"wait_agent": "Waiting for the new agent",
	"panel":      "Updating the panel",
}

// panel runs "cf panel version" and "cf panel update".
func (a *app) panel(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "version":
		s, err := a.panelState(ctx)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(s)
		}
		a.printPanelState(s)
		return nil
	case "update":
		return a.updatePanel(ctx, args)
	}
	return fmt.Errorf("unknown command panel %q; use version or update", sub)
}

func (a *app) panelState(ctx context.Context) (panelUpdateState, error) {
	var s panelUpdateState
	err := a.api.Do(ctx, http.MethodGet, "/panel/update", nil, nil, &s)
	return s, err
}

func (a *app) printPanelState(s panelUpdateState) {
	fmt.Fprintf(a.out, "Panel version:  %s\n", s.CurrentVersion)
	switch {
	case s.Release.Version != nil:
		fmt.Fprintf(a.out, "Latest release: %s. Run \"cf panel update\" to update the panel.\n", *s.Release.Version)
	case s.Release.Error == nil && s.Release.CheckedAt != nil:
		fmt.Fprintf(a.out, "Latest release: %s. The panel has the newest release.\n", s.CurrentVersion)
	default:
		// The last check failed, or there was no check: the panel does not know the newest release.
		fmt.Fprintln(a.out, "Latest release: unknown.")
	}
	checked := "never"
	if s.Release.CheckedAt != nil {
		checked = *s.Release.CheckedAt
	}
	fmt.Fprintf(a.out, "Last check:     %s\n", checked)
	if s.Release.Error != nil {
		fmt.Fprintf(a.out, "Check error:    %s\n", oneLine(*s.Release.Error))
	}
	if u := s.Update; u != nil {
		line := fmt.Sprintf("%s to %s, %s", u.FromVersion, u.ToVersion, u.State)
		switch {
		case u.State == "running":
			line += ": " + panelStages[u.Stage]
		case u.FinishedAt != nil:
			line += " at " + *u.FinishedAt
		}
		fmt.Fprintf(a.out, "Last update:    %s\n", line)
		if u.State == "failed" && u.Error != nil {
			fmt.Fprintf(a.out, "Update error:   %s\n", oneLine(*u.Error))
		}
	}
	if s.Release.Version != nil && s.Blocked != nil {
		fmt.Fprintf(a.out, "The update cannot start now: %s\n", *s.Blocked)
	}
	if s.Release.Version != nil && s.BackupUnavailable != nil {
		fmt.Fprintf(a.out, "The panel cannot make a backup before the update: %s Add --no-backup to update with no backup.\n", *s.BackupUnavailable)
	}
}

// updatePanel starts the update to the release that the panel found, and waits until the
// update is complete.
func (a *app) updatePanel(ctx context.Context, args []string) error {
	fs := flag.NewFlagSet("panel update", flag.ContinueOnError)
	noBackup := fs.Bool("no-backup", false, "make no backup of the panel before the update (for example when the panel cannot make a backup)")
	if err := fs.Parse(args); err != nil {
		return err
	}
	s, err := a.panelState(ctx)
	if err != nil {
		return err
	}
	if s.Release.Version == nil {
		return noPanelRelease(s)
	}
	var out struct {
		Update panelUpdate `json:"update"`
		Job    client.Job  `json:"job"`
	}
	body := map[string]any{"version": *s.Release.Version, "skipBackup": *noBackup}
	if err := a.api.Do(ctx, http.MethodPost, "/panel/update", nil, body, &out); err != nil {
		return err
	}
	if a.json && a.noWait {
		return a.printJSON(out)
	}
	fmt.Fprintf(a.progress(), "The update of the panel from %s to %s started.\n", out.Update.FromVersion, out.Update.ToVersion)
	if a.noWait {
		fmt.Fprintln(a.out, `Run "cf panel version" to see the state of the update.`)
		return nil
	}
	return a.waitPanelUpdate(ctx, out.Update)
}

// noPanelRelease tells why there is no release to update to. Only a check with no error
// shows that the panel has the newest release.
func noPanelRelease(s panelUpdateState) error {
	switch {
	case s.Release.Error != nil:
		return fmt.Errorf("no new release is known: the last check failed: %s", oneLine(*s.Release.Error))
	case s.Release.CheckedAt == nil:
		return errors.New("the panel did not check for a new release yet")
	}
	return fmt.Errorf("the panel has the newest release (%s)", s.CurrentVersion)
}

// progress is the output for the progress of an update. With --json, the standard output
// has only the JSON, so the progress goes to the error output.
func (a *app) progress() io.Writer {
	if a.json {
		return a.err
	}
	return a.out
}

// waitPanelUpdate reads the update until it is complete. The API stops for a short time
// while the agent changes the panel, so an error of the network or of the edge proxy does
// not stop the wait. After panelDownLimit of errors with no answer between them, cf stops.
func (a *app) waitPanelUpdate(ctx context.Context, u panelUpdate) error {
	progress := a.progress()
	stage := ""
	// downSince is the time of the first error in a run of errors. It is zero after an answer.
	var downSince time.Time
	for {
		if u.State != "running" {
			break
		}
		if u.Stage != stage {
			stage = u.Stage
			fmt.Fprintln(progress, panelStages[stage])
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(max(5*a.poll, time.Millisecond)):
		}
		s, err := a.panelState(ctx)
		var e *client.Error
		if err != nil && errors.As(err, &e) && e.Status < 500 {
			return err
		}
		if err != nil {
			if downSince.IsZero() {
				fmt.Fprintln(progress, "The panel does not answer. It can restart during the update. cf waits until it is back.")
				downSince = time.Now()
			} else if time.Since(downSince) >= panelDownLimit {
				return fmt.Errorf("the panel did not answer for %s; the update can have failed. Examine the panel server (refer to \"Update to a new release\" in the installation guide)", durationText(panelDownLimit))
			}
			continue
		}
		downSince = time.Time{}
		if s.Update == nil {
			return errors.New("the panel has no update")
		}
		u = *s.Update
	}
	if a.json {
		if err := a.printJSON(u); err != nil {
			return err
		}
	}
	if u.State == "failed" {
		text := "no error text"
		if u.Error != nil {
			text = *u.Error
		}
		return fmt.Errorf("the update of the panel failed: %s", text)
	}
	if !a.json {
		fmt.Fprintf(a.out, "The panel has version %s now.\n", u.ToVersion)
	}
	return nil
}

// durationText gives a duration of whole minutes in minutes, for example "45 minutes".
func durationText(d time.Duration) string {
	if d%time.Minute != 0 {
		return d.String()
	}
	return fmt.Sprintf("%d minutes", d/time.Minute)
}
