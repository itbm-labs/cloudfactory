package actions

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
)

// G05: the restore of a panel backup (cf-agent panel restore). Root runs it on the panel
// server: the server of the backup, or a new server with a new panel of the same domain.

// PanelRestore are the values of a restore of the panel.
type PanelRestore struct {
	// Target is the restic repository of the panel backups, for example
	// "s3:s3.amazonaws.com/bucket/panel".
	Target string
	// Credentials are the credentials of the backup storage.
	Credentials map[string]string
	// RecoveryKey is the recovery key of the panel backups.
	RecoveryKey string
	// Snapshot is the ID of the snapshot. Empty means the newest panel backup.
	Snapshot string
	// Log gets one line for each step.
	Log func(string)
}

// panelRestoreDir is the directory of the files of a restore of the panel. Only root can read it.
func (d *Deps) panelRestoreDir() string { return filepath.Join(d.DataDir, "panel-restore") }

// RestorePanel puts back a backup of the panel: the settings, the certificates, the CA of the
// panel, the identity of the agent, and the database. The panel services stop during the
// restore. After the restore, the server has the recovery key of the backup, so the next
// backups go to the same repository.
func (d *Deps) RestorePanel(ctx context.Context, in PanelRestore) error {
	log := in.Log
	if log == nil {
		log = func(string) {}
	}
	if d.Gate != nil {
		return errors.New("only root can restore the panel")
	}
	if _, err := os.Lstat(PanelEnvFile(d.DataDir)); err != nil {
		return fmt.Errorf("this server has no panel; install a panel with the same domain first: %w", err)
	}
	key := strings.TrimSpace(in.RecoveryKey)
	if !validRecoveryKey(key) {
		return errors.New("the recovery key must have 64 hexadecimal characters")
	}
	if _, ok := in.Credentials["RESTIC_PASSWORD"]; ok {
		return errors.New("the recovery key is the password of the panel backups; do not set RESTIC_PASSWORD")
	}
	if in.Snapshot != "" && !snapshotID.MatchString(in.Snapshot) {
		return errors.New("the snapshot ID is not valid")
	}
	r, err := newRepo(in.Target, in.Credentials)
	if err != nil {
		return err
	}
	// restic reads the key from a file that only root can read, not from the arguments.
	keyFile, err := d.writeRestoreKey(key)
	if err != nil {
		return err
	}
	defer os.Remove(keyFile)
	r.passwordFile = keyFile

	log("Find the backup")
	id, err := d.panelSnapshot(ctx, r, in.Snapshot)
	if err != nil {
		return err
	}
	log("Download the backup " + id)
	stage := d.panelRestoreDir()
	if err := os.RemoveAll(stage); err != nil {
		return err
	}
	if err := os.MkdirAll(stage, 0o700); err != nil {
		return err
	}
	defer os.RemoveAll(stage)
	if _, err := d.restic(ctx, r, "restore", id, "--target", stage); err != nil {
		return err
	}
	staged := func(path string) string { return filepath.Join(stage, path) }
	for _, path := range []string{d.panelDumpFile(), PanelEnvFile(d.DataDir), d.panelPKIDir()} {
		if _, err := os.Lstat(staged(path)); err != nil {
			return fmt.Errorf("the backup does not have %s: %w", path, err)
		}
	}

	// The agents know the panel by its domain. A backup of a different domain is a different
	// panel.
	domain, err := PanelDomain(PanelEnvFile(d.DataDir))
	if err != nil {
		return err
	}
	if backupDomain, err := PanelDomain(staged(PanelEnvFile(d.DataDir))); err != nil {
		return err
	} else if backupDomain != domain {
		return fmt.Errorf("the backup is of the panel %s, but this server has the panel %s", backupDomain, domain)
	}
	// panel.env of the backup has the agent version of the panel of that time. The panel of
	// this server can be newer, so the restore keeps the version of this server.
	current, err := readNoFollow(PanelEnvFile(d.DataDir))
	if err != nil {
		return err
	}
	latest := strings.TrimPrefix(string(panelLatestRE.Find(current)), "CF_AGENT_LATEST=")

	log("Stop the panel")
	services := slices.Clone(panelServices)
	slices.Reverse(services)
	for _, service := range services {
		if _, err := d.Host.Systemctl(ctx, PanelUser, "stop", service); err != nil {
			return err
		}
	}
	// The containers of the panel and of the edge proxy can write their directories. They
	// stop before root changes the files there.
	_, hasCA := os.Lstat(staged(d.panelCADir()))
	if hasCA == nil {
		if _, err := d.Host.Systemctl(ctx, host.EdgeUser, "stop", "cf-edge.service"); err != nil {
			return err
		}
	}

	log("Put back the settings and the certificates")
	files := []struct {
		path, owner string
	}{
		{PanelEnvFile(d.DataDir), PanelUser},
		{d.panelPKIDir(), PanelUser},
		{d.AgentConfigFile, "root"},
		{d.agentPKIDir(), "root"},
	}
	if hasCA == nil {
		files = append(files, struct{ path, owner string }{d.panelCADir(), host.EdgeUser})
	}
	for _, f := range files {
		if _, err := os.Lstat(staged(f.path)); err != nil {
			continue
		}
		if err := d.putBack(ctx, staged(f.path), f.path, f.owner); err != nil {
			return err
		}
	}
	if latest != "" {
		if err := d.setPanelVersion(ctx, PanelEnvFile(d.DataDir), latest); err != nil {
			return err
		}
	}
	// The next backups use the recovery key of this backup.
	if err := os.WriteFile(d.PanelRecoveryKeyFile, []byte(key+"\n"), 0o600); err != nil {
		return err
	}

	log("Put back the database")
	if _, err := d.Host.Systemctl(ctx, PanelUser, "start", quadlet.PanelDatabaseContainer+".service"); err != nil {
		return err
	}
	if err := d.waitPanelDatabase(ctx); err != nil {
		return err
	}
	if err := d.restorePanelDatabase(ctx, staged(d.panelDumpFile()), filepath.Join(stage, "panel.sql"), panelStopUpdateSQL); err != nil {
		return err
	}

	log("Start the panel")
	for _, service := range panelServices {
		if _, err := d.Host.Systemctl(ctx, PanelUser, "start", service); err != nil {
			return err
		}
	}
	if hasCA == nil {
		if _, err := d.Host.Systemctl(ctx, host.EdgeUser, "start", "cf-edge.service"); err != nil {
			return err
		}
	}
	return nil
}

// writeRestoreKey writes the recovery key of a restore to a new file that only root can read.
func (d *Deps) writeRestoreKey(key string) (string, error) {
	if err := os.MkdirAll(d.DataDir, 0o700); err != nil {
		return "", err
	}
	f, err := os.CreateTemp(d.DataDir, "panel-restore-*.key")
	if err != nil {
		return "", err
	}
	defer f.Close()
	if err := f.Chmod(0o600); err != nil {
		os.Remove(f.Name())
		return "", err
	}
	if _, err := f.WriteString(key + "\n"); err != nil {
		os.Remove(f.Name())
		return "", err
	}
	return f.Name(), nil
}

// panelSnapshot gives the ID of a panel snapshot: the given ID when it is a panel backup, or
// the newest panel backup.
func (d *Deps) panelSnapshot(ctx context.Context, r repo, want string) (string, error) {
	out, err := d.restic(ctx, r, "snapshots", "--tag", panelBackupTag)
	if err != nil {
		return "", err
	}
	var list []struct {
		ID   string    `json:"id"`
		Time time.Time `json:"time"`
	}
	if err := json.Unmarshal([]byte(lastJSONLine(out)), &list); err != nil {
		return "", fmt.Errorf("read the list of panel backups: %w", err)
	}
	if len(list) == 0 {
		return "", errors.New("the repository has no panel backup")
	}
	if want != "" {
		for _, s := range list {
			if s.ID == want || strings.HasPrefix(s.ID, want) {
				return s.ID, nil
			}
		}
		return "", fmt.Errorf("the repository has no panel backup %s", want)
	}
	newest := slices.MaxFunc(list, func(a, b struct {
		ID   string    `json:"id"`
		Time time.Time `json:"time"`
	}) int {
		return a.Time.Compare(b.Time)
	})
	return newest.ID, nil
}

// putBack replaces path with the restored copy src. A Unix user of the new server can have a
// different ID, so the files get the owner again. Any newly created intermediate parent
// directories are also chowned to owner so non-root services (e.g. cf-edge) can traverse them.
func (d *Deps) putBack(ctx context.Context, src, path, owner string) error {
	if _, err := d.Run.Run(ctx, "rm", "-rf", "--", path); err != nil {
		return err
	}
	var created []string
	for cur := filepath.Dir(path); cur != "/" && cur != "."; cur = filepath.Dir(cur) {
		if _, err := os.Lstat(cur); err == nil {
			break
		}
		created = append(created, cur)
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	if len(created) > 0 && owner != "" && owner != "root" {
		if uid, gid, err := d.Host.FileOwner(owner); err == nil {
			for _, dir := range created {
				_ = os.Chown(dir, uid, gid)
			}
		}
	}
	if _, err := d.Run.Run(ctx, "cp", "-a", "--no-target-directory", "--", src, path); err != nil {
		return err
	}
	_, err := d.Run.Run(ctx, "chown", "-R", "--no-dereference", owner+":"+owner, "--", path)
	return err
}

// BackupCredentialNames are the names of the credentials of the backup storage that restic
// reads from its environment. The recovery key is the password of the panel backups, so the
// list does not have RESTIC_PASSWORD.
func BackupCredentialNames() []string {
	names := []string{}
	for name := range resticEnv {
		if name != "RESTIC_PASSWORD" {
			names = append(names, name)
		}
	}
	slices.Sort(names)
	return names
}
