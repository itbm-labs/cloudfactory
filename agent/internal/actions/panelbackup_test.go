package actions

import (
	"context"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// G05: the backups of the panel.

const (
	testRecoveryKey = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
	panelTarget     = "s3:s3.amazonaws.com/cloudfactory-backups/panel"
	panelDBExec     = "runuser -u cf-panel -- env XDG_RUNTIME_DIR=/run/user/988 podman exec -i cf-panel-db "
	panelSnapshotA  = "aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11"
	panelSnapshotB  = "bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22bb22"
)

var panelCredentials = map[string]string{"AWS_ACCESS_KEY_ID": "AKIAPANEL", "AWS_SECRET_ACCESS_KEY": "secret"}

// panelBackupServer gives the worker of the agent of a panel server: the settings of the panel, the
// recovery key and the settings of the agent. withCA adds the CA of the panel in the edge proxy.
func panelBackupServer(t *testing.T, withCA bool) (*Deps, *execx.Fake) {
	t.Helper()
	d, f := boundary(t)
	root := rootOf(d)
	etc := filepath.Join(filepath.Dir(root.DataDir), "etc")
	both(d, func(d *Deps) {
		d.PanelRecoveryKeyFile = filepath.Join(etc, "panel-recovery.key")
		d.AgentConfigFile = filepath.Join(etc, "agent.json")
	})
	writePanelFiles(t, root, "0.3.0")
	if withCA {
		if err := os.MkdirAll(root.panelCADir(), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	return d, f
}

// writePanelFiles writes the settings of a panel of the domain panel.example.com, the recovery
// key and the settings of the agent.
func writePanelFiles(t *testing.T, d *Deps, agentVersion string) {
	t.Helper()
	for path, content := range map[string]string{
		PanelEnvFile(d.DataDir): "APP_URL=https://panel.example.com\nAPP_KEY=base64:server\nCF_AGENT_LATEST=" + agentVersion + "\n",
		d.PanelRecoveryKeyFile:  testRecoveryKey + "\n",
		d.AgentConfigFile:       "{}\n",
	} {
		if err := writeFile(path, []byte(content)); err != nil {
			t.Fatal(err)
		}
	}
}

func TestAPanelBackupHasTheDatabaseAndTheFilesOfThePanel(t *testing.T) {
	for _, withCA := range []bool{false, true} {
		d, f := panelBackupServer(t, withCA)
		root := rootOf(d)
		key := root.PanelRecoveryKeyFile
		head := "restic --repo " + panelTarget + " --password-file " + key + " --json --retry-lock 30m "
		dumped := ""
		f.Rules = []execx.Rule{
			{Prefix: panelDBExec + "pg_dump ", Output: "PGDMP"},
			{Prefix: root.agentBinary() + " jail ", Output: `{"message_type":"summary","snapshot_id":"` + panelSnapshotA + `","total_bytes_processed":4096}`, Do: func() error {
				b, err := os.ReadFile(root.panelDumpFile())
				dumped = string(b)
				return err
			}},
			{Prefix: head + "forget ", Output: `[{"remove":[{"id":"` + panelSnapshotB + `"}]}]`},
		}
		job, err := d.BackupPanel(&agentv1.BackupPanelRequest{JobId: jobID, Kind: "scheduled", Target: panelTarget, Credentials: panelCredentials, Retention: &agentv1.Retention{Last: 7}})
		if err := run(t)(job, err); err != nil {
			t.Fatal(err)
		}
		if dumped != "PGDMP" {
			t.Errorf("restic does not read the dump of the panel database: %q", dumped)
		}
		if !slices.Contains(f.Calls, panelDBExec+"pg_dump --format=custom --username=cloudfactory --dbname=cloudfactory") {
			t.Errorf("no dump of the panel database: %q", f.Calls)
		}
		paths := []string{root.panelBackupDir(), PanelEnvFile(root.DataDir), root.panelPKIDir(), root.AgentConfigFile, root.agentPKIDir()}
		if withCA {
			paths = append(paths, root.panelCADir())
		}
		jail := []string{root.agentBinary(), "jail"}
		for _, p := range append(slices.Clone(paths), key) {
			jail = append(jail, "--ro", p)
		}
		jail = append(jail, "--tmp", root.resticTmp(), "--")
		backup := strings.Join(jail, " ") + " " + head + "backup " + strings.Join(paths, " ") + " --tag panel --tag kind=scheduled"
		i := slices.Index(f.Calls, backup)
		if i < 0 {
			t.Fatalf("CA %v: no backup of the panel files:\nwant %s\ncalls %q", withCA, backup, f.Calls)
		}
		if !slices.Equal(f.Envs[i], []string{"AWS_ACCESS_KEY_ID=AKIAPANEL", "AWS_SECRET_ACCESS_KEY=secret"}) {
			t.Errorf("restic gets the environment %q", f.Envs[i])
		}
		if !slices.Contains(f.Calls, head+"forget --tag panel,kind=scheduled --group-by  --keep-last 7") {
			t.Errorf("the retention is not for the scheduled panel backups: %q", f.Calls)
		}
		res := job.Result()
		if res["snapshotId"] != panelSnapshotA || res["sizeBytes"] != int64(4096) || !slices.Equal(res["forgotten"].([]string), []string{panelSnapshotB}) {
			t.Errorf("result = %v", res)
		}
		if _, err := os.Lstat(root.panelBackupDir()); !os.IsNotExist(err) {
			t.Errorf("the dump stays after the backup: %v", err)
		}
	}
}

func TestAPanelBackupNeedsTheRecoveryKeyOfTheServer(t *testing.T) {
	for name, tc := range map[string]struct {
		req    *agentv1.BackupPanelRequest
		change func(root *Deps) error
	}{
		"a kind that is not valid":  {req: &agentv1.BackupPanelRequest{Kind: "hourly"}},
		"a password from the panel": {req: &agentv1.BackupPanelRequest{Kind: "manual", Credentials: map[string]string{"RESTIC_PASSWORD": "x"}}},
		"a negative retention":      {req: &agentv1.BackupPanelRequest{Kind: "manual", Retention: &agentv1.Retention{Last: -1}}},
		"no recovery key":           {change: func(root *Deps) error { return os.Remove(root.PanelRecoveryKeyFile) }},
		"a key that others can read": {change: func(root *Deps) error {
			return os.Chmod(root.PanelRecoveryKeyFile, 0o644)
		}},
		"a key that is too short": {change: func(root *Deps) error {
			return os.WriteFile(root.PanelRecoveryKeyFile, []byte("abc\n"), 0o600)
		}},
		"a link as the key": {change: func(root *Deps) error {
			other := root.PanelRecoveryKeyFile + ".real"
			if err := os.Rename(root.PanelRecoveryKeyFile, other); err != nil {
				return err
			}
			return os.Symlink(other, root.PanelRecoveryKeyFile)
		}},
		"no panel": {change: func(root *Deps) error { return os.Remove(PanelEnvFile(root.DataDir)) }},
	} {
		d, f := panelBackupServer(t, false)
		if tc.change != nil {
			if err := tc.change(rootOf(d)); err != nil {
				t.Fatal(err)
			}
		}
		req := tc.req
		if req == nil {
			req = &agentv1.BackupPanelRequest{Kind: "manual"}
		}
		req.JobId, req.Target = jobID, panelTarget
		job, err := d.BackupPanel(req)
		if err == nil {
			err = runSteps(t, job, nil)
		}
		if err == nil {
			t.Errorf("%s: the backup runs", name)
		}
		if slices.ContainsFunc(f.Calls, func(c string) bool { return strings.Contains(c, "restic") }) {
			t.Errorf("%s: restic runs: %q", name, f.Calls)
		}
	}
}

// The recovery key opens only the panel backups: with it, restic can make a backup of the
// panel paths, list and remove the panel backups, and nothing more. The worker cannot read
// the key or the panel files.
func TestTheRootHelperAndTheRecoveryKey(t *testing.T) {
	d, f := panelBackupServer(t, true)
	root := rootOf(d)
	key := root.PanelRecoveryKeyFile
	head := "restic --repo " + panelTarget + " --password-file " + key + " --json --retry-lock 30m "
	jail := func(key string, paths ...string) string {
		s := root.agentBinary() + " jail"
		for _, p := range paths {
			s += " --ro " + p
		}
		return s + " --ro " + key + " --tmp " + root.resticTmp() + " --"
	}
	paths := root.panelBackupPaths(false)
	withCA := root.panelBackupPaths(true)
	backup := func(paths []string, tags string) string {
		return jail(key, paths...) + " " + head + "backup " + strings.Join(paths, " ") + " " + tags
	}
	for _, command := range []string{
		head + "init",
		head + "cat config",
		head + "snapshots --tag panel",
		backup(paths, "--tag panel --tag kind=manual"),
		backup(withCA, "--tag panel --tag kind=update"),
	} {
		if _, err := d.Run.Run(context.Background(), words(command)[0], words(command)[1:]...); err != nil {
			t.Errorf("%s: %v", command, err)
		}
	}
	forget := append(words(head+"forget --tag panel,kind=update --group-by"), "", "--keep-last", "3")
	if _, err := d.Run.Run(context.Background(), forget[0], forget[1:]...); err != nil {
		t.Errorf("forget: %v", err)
	}
	f.Calls = nil
	app := root.Host.AppDir("acme_x7k2")
	agentHead := "restic --repo " + panelTarget + " --password-file /etc/cloudfactory/restic.key --json --retry-lock 30m "
	for _, command := range []string{
		head + "snapshots",
		head + "snapshots --tag website=" + websiteID,
		head + "snapshots " + panelSnapshotA,
		head + "forget " + panelSnapshotA,
		head + "restore " + panelSnapshotA + " --target " + root.stageDir(jobID) + " --include " + app,
		head + "dump " + panelSnapshotA + " /" + mailboxBackupFile,
		head + "prune",
		head + "backup --stdin --stdin-filename " + mailboxBackupFile + " --tag mailbox=x --tag kind=manual",
		// Other paths, other tags, and the panel paths in a different order.
		backup([]string{app, root.dumpDir("acme_x7k2")}, "--tag website="+websiteID+" --tag kind=manual"),
		backup(paths, "--tag panel --tag kind=hourly"),
		backup(paths, "--tag website="+websiteID+" --tag kind=manual"),
		backup(append(slices.Clone(paths), "/etc/shadow"), "--tag panel --tag kind=manual"),
		backup([]string{paths[1], paths[0], paths[2], paths[3], paths[4]}, "--tag panel --tag kind=manual"),
		// The panel paths with the key file of the agent.
		jail("/etc/cloudfactory/restic.key", paths...) + " " + agentHead + "backup " + strings.Join(paths, " ") + " --tag panel --tag kind=manual",
		// A jail that does not show the key, or that shows more.
		root.agentBinary() + " jail --ro " + strings.Join(paths, " --ro ") + " --tmp " + root.resticTmp() + " -- " + head + "backup " + strings.Join(paths, " ") + " --tag panel --tag kind=manual",
		jail(key, append(slices.Clone(paths), "/root")...) + " " + head + "backup " + strings.Join(paths, " ") + " --tag panel --tag kind=manual",
		// Restic with no jail.
		head + "backup " + strings.Join(paths, " ") + " --tag panel --tag kind=manual",
		// The worker cannot run a command in the panel database.
		panelDBExec + "pg_dump --format=custom --username=cloudfactory --dbname=cloudfactory",
		panelDBExec + "psql --username=cloudfactory",
		"cat " + key,
	} {
		if _, err := d.Run.Run(context.Background(), words(command)[0], words(command)[1:]...); err == nil {
			t.Errorf("the root helper runs %s", command)
		}
	}
	if len(f.Calls) != 0 {
		t.Errorf("the root helper ran: %q", f.Calls)
	}
}

func TestTheRecoveryKeyIsMadeOnce(t *testing.T) {
	d, _, _ := direct(t)
	d.PanelRecoveryKeyFile = filepath.Join(t.TempDir(), "etc", "panel-recovery.key")
	key, made, err := d.PanelRecoveryKey()
	if err != nil || !made || !validRecoveryKey(key) {
		t.Fatalf("key = %q, made %v, %v", key, made, err)
	}
	if fi, err := os.Stat(d.PanelRecoveryKeyFile); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("the key file: %v, %v", fi, err)
	}
	again, made, err := d.PanelRecoveryKey()
	if err != nil || made || again != key {
		t.Errorf("the second call: key %q, made %v, %v", again, made, err)
	}
	if err := os.Chmod(d.PanelRecoveryKeyFile, 0o644); err != nil {
		t.Fatal(err)
	}
	if _, _, err := d.PanelRecoveryKey(); err == nil {
		t.Error("a key that others can read is accepted")
	}
}

// restoreServer gives the Deps of "cf-agent panel restore" on a panel server and the files of a
// backup that restic restores.
func restoreServer(t *testing.T, withCA bool) (*Deps, *execx.Fake, func(stage string) error) {
	t.Helper()
	d, f, _ := direct(t)
	etc := filepath.Join(t.TempDir(), "etc")
	d.PanelRecoveryKeyFile = filepath.Join(etc, "panel-recovery.key")
	d.AgentConfigFile = filepath.Join(etc, "agent.json")
	writePanelFiles(t, d, "0.4.0")
	if err := os.Remove(d.PanelRecoveryKeyFile); err != nil {
		t.Fatal(err)
	}
	files := map[string]string{
		d.panelDumpFile():                           "PGDMP-backup",
		PanelEnvFile(d.DataDir):                     "APP_URL=https://panel.example.com\nAPP_KEY=base64:backup\nCF_AGENT_LATEST=0.2.0\n",
		filepath.Join(d.panelPKIDir(), "panel.crt"): "panel certificate",
		d.AgentConfigFile:                           `{"panel":"backup"}`,
		filepath.Join(d.agentPKIDir(), "agent.crt"): "agent certificate",
		filepath.Join(d.panelCADir(), "root.crt"):   "panel CA",
	}
	if !withCA {
		delete(files, filepath.Join(d.panelCADir(), "root.crt"))
	}
	write := func(stage string) error {
		for path, content := range files {
			if err := writeFile(filepath.Join(stage, path), []byte(content)); err != nil {
				return err
			}
		}
		return nil
	}
	return d, f, write
}

func TestARestoreOfThePanelPutsBackTheFilesAndTheDatabase(t *testing.T) {
	d, f, write := restoreServer(t, true)
	stage := d.panelRestoreDir()
	list := `[{"id":"` + panelSnapshotA + `","time":"2026-11-01T02:00:00Z"},{"id":"` + panelSnapshotB + `","time":"2026-11-02T02:00:00Z"}]`
	var keyFile string
	f.Rules = []execx.Rule{
		{Prefix: "restic --repo " + panelTarget + " --password-file ", Output: list, Do: func() error {
			// The fake restic writes the files of the backup. The first command lists the
			// backups, before the restore makes the directory again.
			last := f.Calls[len(f.Calls)-1]
			keyFile = strings.Fields(last)[4]
			if b, err := os.ReadFile(keyFile); err != nil || string(b) != testRecoveryKey+"\n" {
				t.Errorf("restic reads the key file %q, %v", b, err)
			}
			return write(stage)
		}},
		{Prefix: "runuser -u cf-panel -- env XDG_RUNTIME_DIR=/run/user/20001 podman exec -i cf-panel-db pg_restore ", Output: "SQL-backup"},
		// The fake cp copies panel.env, so that the restore can keep the agent version.
		{Prefix: "cp -a --no-target-directory -- " + filepath.Join(stage, PanelEnvFile(d.DataDir)), Do: func() error {
			b, err := os.ReadFile(filepath.Join(stage, PanelEnvFile(d.DataDir)))
			if err != nil {
				return err
			}
			return os.WriteFile(PanelEnvFile(d.DataDir), b, 0o600)
		}},
	}
	var logs []string
	err := d.RestorePanel(context.Background(), PanelRestore{Target: panelTarget, Credentials: panelCredentials, RecoveryKey: " " + testRecoveryKey + "\n", Log: func(s string) { logs = append(logs, s) }})
	if err != nil {
		t.Fatal(err)
	}
	if !slices.Contains(logs, "Download the backup "+panelSnapshotB) {
		t.Errorf("the restore does not use the newest backup: %q", logs)
	}
	panelUnits := "systemctl --user --machine=cf-panel@ "
	edgeUnits := "systemctl --user --machine=cf-edge@ "
	putBack := func(path, owner string) []string {
		return []string{"rm -rf -- " + path, "cp -a --no-target-directory -- " + filepath.Join(stage, path) + " " + path, "chown -R --no-dereference " + owner + ":" + owner + " -- " + path}
	}
	db := "runuser -u cf-panel -- env XDG_RUNTIME_DIR=/run/user/20001 podman exec -i cf-panel-db "
	want := slices.Concat(
		[]string{
			"restic --repo " + panelTarget + " --password-file " + keyFile + " --json --retry-lock 30m snapshots --tag panel",
			"restic --repo " + panelTarget + " --password-file " + keyFile + " --json --retry-lock 30m restore " + panelSnapshotB + " --target " + stage,
			panelUnits + "stop cf-panel-web.service",
			panelUnits + "stop cf-panel-terminal.service",
			panelUnits + "stop cf-panel-scheduler.service",
			panelUnits + "stop cf-panel-queue.service",
			panelUnits + "stop cf-panel-api.service",
			edgeUnits + "stop cf-edge.service",
		},
		putBack(PanelEnvFile(d.DataDir), "cf-panel"),
		putBack(d.panelPKIDir(), "cf-panel"),
		putBack(d.AgentConfigFile, "root"),
		putBack(d.agentPKIDir(), "root"),
		putBack(d.panelCADir(), "cf-edge"),
		[]string{
			"chown --no-dereference cf-panel:cf-panel " + PanelEnvFile(d.DataDir),
			panelUnits + "start cf-panel-db.service",
			db + "pg_isready --quiet --host=127.0.0.1 --username=cloudfactory --dbname=cloudfactory",
			db + "pg_restore --no-owner --no-privileges --file=-",
			db + "psql --username=cloudfactory --dbname=cloudfactory --no-psqlrc --single-transaction --set=ON_ERROR_STOP=1 --quiet",
			panelUnits + "start cf-panel-api.service",
			panelUnits + "start cf-panel-queue.service",
			panelUnits + "start cf-panel-scheduler.service",
			panelUnits + "start cf-panel-terminal.service",
			panelUnits + "start cf-panel-web.service",
			edgeUnits + "start cf-edge.service",
		},
	)
	if !slices.Equal(f.Calls, want) {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(f.Calls, "\n"), strings.Join(want, "\n"))
	}
	if i := slices.Index(f.Calls, want[len(want)-8]); i < 0 || f.Inputs[i] != "PGDMP-backup" {
		t.Errorf("pg_restore does not get the dump of the backup")
	}
	// The tables of a newer release are not in the backup: psql removes all tables first, and
	// runs the SQL of the backup in the same transaction. An update of the panel in the
	// backup stops (G20).
	if i := slices.Index(f.Calls, want[len(want)-7]); i < 0 || f.Inputs[i] != panelEmptySchema+"SQL-backup"+panelStopUpdateSQL {
		t.Errorf("psql does not put back the backup into an empty schema")
	}
	// The SQL of pg_restore sets an empty search_path, so the table name needs its schema.
	if !strings.Contains(panelStopUpdateSQL, "UPDATE public.settings ") {
		t.Errorf("the SQL that stops an update does not name the schema of its table")
	}
	if b, _ := os.ReadFile(PanelEnvFile(d.DataDir)); string(b) != "APP_URL=https://panel.example.com\nAPP_KEY=base64:backup\nCF_AGENT_LATEST=0.4.0\n" {
		t.Errorf("panel.env = %q; want the APP_KEY of the backup and the agent version of the server", b)
	}
	if b, _ := os.ReadFile(d.PanelRecoveryKeyFile); string(b) != testRecoveryKey+"\n" {
		t.Errorf("the server does not keep the recovery key of the backup: %q", b)
	}
	if fi, err := os.Stat(d.PanelRecoveryKeyFile); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("the recovery key file: %v, %v", fi, err)
	}
	for _, path := range []string{keyFile, stage} {
		if _, err := os.Lstat(path); !os.IsNotExist(err) {
			t.Errorf("%s stays after the restore: %v", path, err)
		}
	}
}

func TestARestoreOfThePanelCanUseAnEarlierBackup(t *testing.T) {
	d, f, write := restoreServer(t, false)
	list := `[{"id":"` + panelSnapshotA + `","time":"2026-11-01T02:00:00Z"},{"id":"` + panelSnapshotB + `","time":"2026-11-02T02:00:00Z"}]`
	f.Rules = []execx.Rule{{Prefix: "restic ", Output: list, Do: func() error { return write(d.panelRestoreDir()) }}}
	if err := d.RestorePanel(context.Background(), PanelRestore{Target: panelTarget, RecoveryKey: testRecoveryKey, Snapshot: panelSnapshotA[:8]}); err != nil {
		t.Fatal(err)
	}
	if !slices.ContainsFunc(f.Calls, func(c string) bool {
		return strings.HasSuffix(c, " restore "+panelSnapshotA+" --target "+d.panelRestoreDir())
	}) {
		t.Errorf("the restore does not use the selected backup: %q", f.Calls)
	}
	// With no CA in the backup, the edge proxy keeps its CA and runs.
	if slices.ContainsFunc(f.Calls, func(c string) bool { return strings.Contains(c, "cf-edge") }) {
		t.Errorf("the restore changes the edge proxy: %q", f.Calls)
	}
}

func TestARestoreOfThePanelChangesNothingWhenTheBackupIsWrong(t *testing.T) {
	list := `[{"id":"` + panelSnapshotA + `","time":"2026-11-01T02:00:00Z"}]`
	for name, tc := range map[string]struct {
		in     PanelRestore
		list   string
		change func(d *Deps, stage string) error
	}{
		"a short key":                     {in: PanelRestore{RecoveryKey: "abc"}},
		"a key in upper case":             {in: PanelRestore{RecoveryKey: strings.ToUpper(testRecoveryKey)}},
		"a password from the user":        {in: PanelRestore{RecoveryKey: testRecoveryKey, Credentials: map[string]string{"RESTIC_PASSWORD": "x"}}},
		"a snapshot ID that is not valid": {in: PanelRestore{RecoveryKey: testRecoveryKey, Snapshot: "--target=/"}},
		"no panel backup":                 {in: PanelRestore{RecoveryKey: testRecoveryKey}, list: "[]"},
		"an unknown snapshot":             {in: PanelRestore{RecoveryKey: testRecoveryKey, Snapshot: "cc33cc33"}},
		"no dump in the backup": {in: PanelRestore{RecoveryKey: testRecoveryKey}, change: func(d *Deps, stage string) error {
			return os.Remove(filepath.Join(stage, d.panelDumpFile()))
		}},
		"a backup of a different panel": {in: PanelRestore{RecoveryKey: testRecoveryKey}, change: func(d *Deps, stage string) error {
			return os.WriteFile(filepath.Join(stage, PanelEnvFile(d.DataDir)), []byte("APP_URL=https://other.example.com\n"), 0o600)
		}},
	} {
		d, f, write := restoreServer(t, true)
		stage := d.panelRestoreDir()
		if tc.list == "" {
			tc.list = list
		}
		f.Rules = []execx.Rule{{Prefix: "restic ", Output: tc.list, Do: func() error {
			if err := write(stage); err != nil {
				return err
			}
			if tc.change != nil {
				return tc.change(d, stage)
			}
			return nil
		}}}
		tc.in.Target = panelTarget
		if err := d.RestorePanel(context.Background(), tc.in); err == nil {
			t.Errorf("%s: the restore runs", name)
		}
		if slices.ContainsFunc(f.Calls, func(c string) bool { return !strings.HasPrefix(c, "restic ") }) {
			t.Errorf("%s: the restore changes the server: %q", name, f.Calls)
		}
		if _, err := os.Lstat(d.PanelRecoveryKeyFile); !os.IsNotExist(err) {
			t.Errorf("%s: the server gets the recovery key: %v", name, err)
		}
		if b, _ := os.ReadFile(PanelEnvFile(d.DataDir)); !strings.Contains(string(b), "APP_KEY=base64:server") {
			t.Errorf("%s: panel.env = %q", name, b)
		}
	}
}

func TestOnlyRootRestoresThePanel(t *testing.T) {
	d, f := panelBackupServer(t, false)
	if err := d.RestorePanel(context.Background(), PanelRestore{Target: panelTarget, RecoveryKey: testRecoveryKey}); err == nil {
		t.Error("the worker restores the panel")
	}
	if len(f.Calls) != 0 {
		t.Errorf("calls = %q", f.Calls)
	}
}
