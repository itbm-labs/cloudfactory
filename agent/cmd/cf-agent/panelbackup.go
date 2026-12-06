package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"os"
	"strconv"
	"strings"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/actions"
	"github.com/itbm/cloudfactory/agent/internal/config"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/host"
)

// G05: the backups of the panel (internal/actions/panelbackup.go).

// panelRecoveryKey is the password of the repository of the panel backups. Only root can read it.
const panelRecoveryKey = "/etc/cloudfactory/panel-recovery.key"

// noJob is the job ID of a command of an administrator. It is not a job of the panel.
const noJob = "00000000000000000000000000"

// panelBackupDeps gives the settings of the panel backup commands. Root runs them, with no
// root helper.
func panelBackupDeps() *actions.Deps {
	cfg := config.Defaults()
	if saved, err := config.Load(config.DefaultPath); err == nil {
		cfg = saved
	}
	run := execx.Host{}
	return &actions.Deps{Host: host.New(run, cfg.SitesDir), Run: run, DataDir: cfg.DataDir, AgentBinary: binaryPath,
		ResticPasswordFile: resticKey, PanelRecoveryKeyFile: panelRecoveryKey, AgentConfigFile: config.DefaultPath}
}

// panelBackupCmd runs cf-agent panel backup, recovery-key and restore.
func panelBackupCmd(ctx context.Context, command string, args []string) error {
	switch command {
	case "backup":
		return panelBackup(ctx, args)
	case "recovery-key":
		if len(args) != 0 {
			return errors.New(panelUsage)
		}
		key, made, err := panelBackupDeps().PanelRecoveryKey()
		if err != nil {
			return err
		}
		if made {
			fmt.Println("Made a new recovery key for the panel backups.")
		}
		fmt.Printf("Recovery key of the panel backups: %s\n", key)
		fmt.Println("Keep a copy in a safe place, away from this server. Without the key, nobody can restore the panel backups.")
		return nil
	case "restore":
		return panelRestore(ctx, args)
	}
	return errors.New(panelUsage)
}

// panelBackupConfig is the answer of "php artisan cloudfactory:panel-backup config".
type panelBackupConfig struct {
	Target      *string           `json:"target"`
	Credentials map[string]string `json:"credentials"`
	Retention   *struct {
		Last int32 `json:"last"`
	} `json:"retention"`
}

// panelBackup makes a backup of the panel now, for example before an update. It gets the
// backup storage from the panel, and tells the panel about the new backup.
func panelBackup(ctx context.Context, args []string) error {
	fs := flag.NewFlagSet("panel backup", flag.ContinueOnError)
	kind := fs.String("kind", "manual", `"manual" or "update"`)
	if err := fs.Parse(args); err != nil {
		return err
	}
	if fs.NArg() != 0 || (*kind != "manual" && *kind != "update") {
		return errors.New(panelUsage)
	}
	d := panelBackupDeps()
	out, err := d.PanelCommand(ctx, "cloudfactory:panel-backup", nil, "config")
	if err != nil {
		return fmt.Errorf("read the backup storage from the panel: %w", err)
	}
	var c panelBackupConfig
	if err := json.Unmarshal([]byte(strings.TrimSpace(out)), &c); err != nil {
		return fmt.Errorf("read the backup storage from the panel: %w", err)
	}
	if c.Target == nil {
		fmt.Println("The panel has no backup storage, so it has no backup. Set the backup storage in Backups.")
		return nil
	}
	req := &agentv1.BackupPanelRequest{JobId: noJob, Kind: *kind, Target: *c.Target, Credentials: c.Credentials}
	if c.Retention != nil && c.Retention.Last > 0 {
		req.Retention = &agentv1.Retention{Last: c.Retention.Last}
	}
	job, err := d.BackupPanel(req)
	if err != nil {
		return err
	}
	for _, step := range job.Steps {
		fmt.Println(step.Name + "...")
		if err := step.Do(ctx); err != nil {
			if job.OnFailure != nil {
				job.OnFailure(ctx)
			}
			return err
		}
	}
	result := job.Result()
	id, _ := result["snapshotId"].(string)
	size, _ := result["sizeBytes"].(int64)
	forgotten, _ := result["forgotten"].([]string)
	options := []string{"--kind=" + *kind, "--snapshot=" + id, "--size=" + strconv.FormatInt(size, 10)}
	for _, f := range forgotten {
		options = append(options, "--forgotten="+f)
	}
	if _, err := d.PanelCommand(ctx, "cloudfactory:panel-backup", options, "record"); err != nil {
		fmt.Fprintf(os.Stderr, "The panel does not show the backup: %v\n", err)
	}
	fmt.Printf("The panel backup %s is in %s.\n", id, *c.Target)
	return nil
}

// panelRestore puts back a backup of the panel. The credentials of the backup storage come
// from the environment, as for restic, and the SSH files of an SFTP server from files.
func panelRestore(ctx context.Context, args []string) error {
	fs := flag.NewFlagSet("panel restore", flag.ContinueOnError)
	target := fs.String("target", "", "the restic repository of the panel backups, for example s3:s3.amazonaws.com/bucket/panel")
	keyFile := fs.String("recovery-key-file", "", "a file with the recovery key of the panel backups")
	snapshot := fs.String("snapshot", "", "the ID of the backup; the default is the newest backup")
	sshKey := fs.String("ssh-key", "", "for an SFTP server: the file of the private SSH key")
	knownHosts := fs.String("known-hosts", "", "for an SFTP server: the file of the host keys of the server")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if fs.NArg() != 0 || *target == "" || *keyFile == "" {
		return errors.New(panelUsage)
	}
	key, err := os.ReadFile(*keyFile)
	if err != nil {
		return fmt.Errorf("read the recovery key: %w", err)
	}
	creds := map[string]string{}
	for _, name := range actions.BackupCredentialNames() {
		if v := os.Getenv(name); v != "" {
			creds[name] = v
		}
	}
	for name, file := range map[string]string{"SFTP_PRIVATE_KEY": *sshKey, "SFTP_KNOWN_HOSTS": *knownHosts} {
		if file == "" {
			continue
		}
		b, err := os.ReadFile(file)
		if err != nil {
			return err
		}
		creds[name] = string(b)
	}
	d := panelBackupDeps()
	err = d.RestorePanel(ctx, actions.PanelRestore{Target: *target, Credentials: creds, RecoveryKey: string(key), Snapshot: *snapshot,
		Log: func(line string) { fmt.Println(line + "...") }})
	if err != nil {
		return err
	}
	// The agent of this server gets its settings from the backup.
	if _, err := d.Run.Run(ctx, "systemctl", "restart", "cf-agent.service"); err != nil {
		return fmt.Errorf("restart the agent: %w", err)
	}
	fmt.Println("The panel is back. When the panel is on a new server, point the DNS of the panel domain to this server.")
	return nil
}
