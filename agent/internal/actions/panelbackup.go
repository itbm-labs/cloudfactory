package actions

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
)

// G05: the backups of the panel.
//
// The agent of the panel server makes an encrypted backup of the panel each night, before an
// update, and when an administrator asks for one. A backup has:
//
//   - a dump of the panel database (pg_dump in the database container),
//   - the settings of the panel (panel.env, with the APP_KEY that encrypts the secrets in the
//     database),
//   - the certificates of the panel (panel/pki), which the agents pin,
//   - the CA of the panel in the edge proxy, when it exists, which the agents can pin too,
//   - the settings and the certificate of the agent of the panel server.
//
// The repository has its own password: the recovery key, in a file that only root on the panel
// server can read (PanelRecoveryKeyFile). The panel does not have the key. Thus a person who
// gets the storage credentials or a copy of the panel database cannot read the panel backups.
// cf-agent panel restore puts a backup back (panelrestore.go).

// The names of the operations of the root helper for the dump of the panel database.
const (
	opPanelDump       = "panel.dump"
	opPanelDumpRemove = "panel.dumpRemove"
)

// panelBackupTag is the tag of each snapshot of the panel.
const panelBackupTag = "panel"

// panelBackupKinds are the kinds of panel backups. "update" is the backup before an update of
// the panel.
var panelBackupKinds = []string{"manual", "scheduled", "update"}

// panelBackupDir holds the dump of the panel database during a backup. Only root can read it.
func (d *Deps) panelBackupDir() string { return filepath.Join(d.DataDir, "panel-backup") }

// panelDumpFile is the dump of the panel database, in the custom format of pg_dump.
func (d *Deps) panelDumpFile() string { return filepath.Join(d.panelBackupDir(), "panel.dump") }

// panelPKIDir holds the certificate of the panel and the certificates of the agents.
func (d *Deps) panelPKIDir() string { return filepath.Join(d.DataDir, "panel", "pki") }

// panelCADir holds the root certificate and the key of the CA of the panel in the edge proxy.
func (d *Deps) panelCADir() string {
	return filepath.Join(d.DataDir, "caddy", "caddy", "pki", "authorities", caddy.PanelCA)
}

// agentPKIDir holds the certificate and the key of the agent.
func (d *Deps) agentPKIDir() string { return filepath.Join(d.DataDir, "pki") }

// panelBackupPaths are the paths of a panel backup, in a fixed order. withCA adds the CA of
// the panel.
func (d *Deps) panelBackupPaths(withCA bool) []string {
	paths := []string{d.panelBackupDir(), PanelEnvFile(d.DataDir), d.panelPKIDir(), d.AgentConfigFile, d.agentPKIDir()}
	if withCA {
		paths = append(paths, d.panelCADir())
	}
	return paths
}

// BackupPanel makes a backup of the panel (G05).
func (d *Deps) BackupPanel(req *agentv1.BackupPanelRequest) (jobs.Job, error) {
	kind := req.GetKind()
	if !slices.Contains(panelBackupKinds, kind) {
		return jobs.Job{}, fmt.Errorf("the backup kind %q is not valid", kind)
	}
	if k := req.GetRetention(); k.GetLast() < 0 || k.GetDaily() < 0 || k.GetWeekly() < 0 || k.GetMonthly() < 0 {
		return jobs.Job{}, errors.New("a retention value must not be negative")
	}
	// The recovery key is the password. The panel does not know it.
	if _, ok := req.GetCredentials()["RESTIC_PASSWORD"]; ok {
		return jobs.Job{}, errors.New("a backup of the panel uses the recovery key of the panel server, not a password from the panel")
	}
	if d.PanelRecoveryKeyFile == "" || d.AgentConfigFile == "" {
		return jobs.Job{}, errors.New("this agent cannot make a backup of the panel")
	}
	r, err := newRepo(req.GetTarget(), req.GetCredentials())
	if err != nil {
		return jobs.Job{}, err
	}
	r.passwordFile = d.PanelRecoveryKeyFile
	var dump panelDumpOut
	var snapshotID string
	var size float64
	forgotten := []string{}
	removeDump := func(ctx context.Context) { _ = d.removePanelDump(context.WithoutCancel(ctx)) }
	return jobs.Job{ID: req.GetJobId(), Key: "panel-backup", Long: true, Steps: []jobs.Step{
		{Name: "Dump the panel database", Do: func(ctx context.Context) error {
			dump, err = d.dumpPanel(ctx)
			return err
		}},
		{Name: "Upload to backup storage", Do: func(ctx context.Context) error {
			defer removeDump(ctx)
			if err := d.ensureRepo(ctx, r); err != nil {
				return err
			}
			args := append(append([]string{"backup"}, d.panelBackupPaths(dump.CA)...), "--tag", panelBackupTag, "--tag", "kind="+kind)
			out, err := d.restic(ctx, r, args...)
			if err != nil {
				return err
			}
			snapshotID, size = parseResticSummary(out)
			if snapshotID == "" {
				return errors.New("restic did not give a snapshot ID")
			}
			return nil
		}},
		{Name: "Apply retention", Do: func(ctx context.Context) error {
			if req.GetRetention() == nil {
				return nil
			}
			ids, err := d.forget(ctx, r, panelBackupTag+",kind="+kind, req.GetRetention())
			forgotten = ids
			return err
		}},
	}, OnFailure: removeDump, Result: func() map[string]any {
		return map[string]any{"snapshotId": snapshotID, "sizeBytes": int64(size), "forgotten": forgotten}
	}}, nil
}

// panelDumpOut is the result of a dump of the panel database. CA is true when the edge proxy
// has the CA of the panel.
type panelDumpOut struct {
	CA bool
}

// dumpPanel writes a dump of the panel database to panelDumpFile. The root helper makes the
// path and the command itself: the worker gives no value.
func (d *Deps) dumpPanel(ctx context.Context) (panelDumpOut, error) {
	if d.Gate != nil {
		var out panelDumpOut
		err := d.Gate.Call(ctx, opPanelDump, nil, &out)
		return out, err
	}
	if _, err := os.Lstat(PanelEnvFile(d.DataDir)); err != nil {
		return panelDumpOut{}, fmt.Errorf("this server has no panel: %w", err)
	}
	if err := checkRecoveryKey(d.PanelRecoveryKeyFile); err != nil {
		return panelDumpOut{}, err
	}
	dir := d.panelBackupDir()
	if err := os.RemoveAll(dir); err != nil {
		return panelDumpOut{}, err
	}
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return panelDumpOut{}, err
	}
	// An update of the panel can stop the database (panelupdate.go).
	d.panelMu.Lock()
	defer d.panelMu.Unlock()
	if err := d.dumpPanelDatabase(ctx, d.panelDumpFile()); err != nil {
		return panelDumpOut{}, err
	}
	ca, err := os.Lstat(d.panelCADir())
	return panelDumpOut{CA: err == nil && ca.IsDir()}, nil
}

// dumpPanelDatabase writes a dump of the panel database to a new file that only root can read.
func (d *Deps) dumpPanelDatabase(ctx context.Context, path string) error {
	args, err := d.panelDatabaseExec("pg_dump", "--format=custom", "--username="+quadlet.PanelDatabaseName, "--dbname="+quadlet.PanelDatabaseName)
	if err != nil {
		return err
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	err = d.Run.Stream(ctx, nil, f, "runuser", args...)
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return fmt.Errorf("dump the panel database: %w", err)
	}
	return nil
}

// removePanelDump removes the dump of the panel database.
func (d *Deps) removePanelDump(ctx context.Context) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opPanelDumpRemove, nil, nil)
	}
	return os.RemoveAll(d.panelBackupDir())
}

// panelRootOps are the operations of the root helper for the panel backups (RootOps).
func (d *Deps) panelRootOps() map[string]gate.Handler {
	return map[string]gate.Handler{
		opPanelDump: gate.Op(func(ctx context.Context, _ gate.None) (panelDumpOut, error) { return d.dumpPanel(ctx) }),
		opPanelDumpRemove: none(func(ctx context.Context, _ gate.None) error {
			return d.removePanelDump(ctx)
		}),
	}
}

// panelResticArgs checks a restic command with the recovery key of the panel (resticArgs).
// restic can then only make the backup of the panel paths, list the panel backups, and remove
// panel backups.
func (d *Deps) panelResticArgs(command string, args []string, c *resticCommand) error {
	switch command {
	case "init":
		if len(args) == 0 {
			return nil
		}
	case "cat":
		if slices.Equal(args, []string{"config"}) {
			return nil
		}
	case "snapshots":
		if slices.Equal(args, []string{"--tag", panelBackupTag}) {
			return nil
		}
	case "forget":
		if len(args) >= 4 && args[0] == "--tag" && slices.Contains(panelKindTags(), args[1]) && args[2] == "--group-by" && args[3] == "" {
			return allowRetention(args[4:])
		}
	case "backup":
		for _, withCA := range []bool{false, true} {
			paths := d.panelBackupPaths(withCA)
			n := len(paths)
			if len(args) == n+4 && slices.Equal(args[:n], paths) && args[n] == "--tag" && args[n+1] == panelBackupTag && args[n+2] == "--tag" && slices.Contains(panelKindTags(), panelBackupTag+","+args[n+3]) {
				c.paths = paths
				return nil
			}
		}
		return errors.New("restic can make a backup only of the panel paths with the recovery key of the panel")
	}
	return errors.New("the policy of the root helper does not have this restic command for the panel backups")
}

// panelKindTags are the tags of the panel snapshots of each kind, for example "panel,kind=manual".
func panelKindTags() []string {
	tags := make([]string, 0, len(panelBackupKinds))
	for _, k := range panelBackupKinds {
		tags = append(tags, panelBackupTag+",kind="+k)
	}
	return tags
}

// checkRecoveryKey checks the file of the recovery key: a regular file that only root can
// read, with one key of 64 hexadecimal characters.
func checkRecoveryKey(path string) error {
	info, err := os.Lstat(path)
	if err != nil {
		return fmt.Errorf("this server has no recovery key of the panel backups; run cf-agent panel recovery-key: %w", err)
	}
	if !info.Mode().IsRegular() || info.Mode().Perm()&0o077 != 0 {
		return fmt.Errorf("%s must be a regular file that only root can read (mode 0600)", path)
	}
	b, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	if !validRecoveryKey(strings.TrimSpace(string(b))) {
		return fmt.Errorf("%s does not have a recovery key of 64 hexadecimal characters", path)
	}
	return nil
}

// validRecoveryKey is true for a recovery key: 64 lower-case hexadecimal characters.
func validRecoveryKey(key string) bool {
	if len(key) != 64 {
		return false
	}
	return !strings.ContainsFunc(key, func(r rune) bool { return !(r >= '0' && r <= '9' || r >= 'a' && r <= 'f') })
}

// PanelRecoveryKey gives the recovery key of the panel backups. When the file does not exist,
// it makes a new key. Only root runs it: cf-agent panel recovery-key, and the installer.
func (d *Deps) PanelRecoveryKey() (key string, made bool, err error) {
	path := d.PanelRecoveryKeyFile
	if _, err := os.Lstat(path); errors.Is(err, os.ErrNotExist) {
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			return "", false, err
		}
		f, err := os.OpenFile(path, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o600)
		if err != nil {
			return "", false, err
		}
		key = randomHex(64)
		_, err = f.WriteString(key + "\n")
		if cerr := f.Close(); err == nil {
			err = cerr
		}
		if err != nil {
			_ = os.Remove(path)
			return "", false, err
		}
		return key, true, nil
	}
	if err := checkRecoveryKey(path); err != nil {
		return "", false, err
	}
	b, err := os.ReadFile(path)
	return strings.TrimSpace(string(b)), false, err
}
