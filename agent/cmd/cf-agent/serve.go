package main

import (
	"bytes"
	"context"
	"crypto/tls"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"golang.org/x/sys/unix"

	"github.com/itbm/cloudfactory/agent/internal/actions"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/config"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/gvisor"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/hostupdate"
	"github.com/itbm/cloudfactory/agent/internal/images"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/logship"
	"github.com/itbm/cloudfactory/agent/internal/panel"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/safefs"
	"github.com/itbm/cloudfactory/agent/internal/selfupdate"
	"github.com/itbm/cloudfactory/agent/internal/server"
	"github.com/itbm/cloudfactory/agent/internal/signature"
	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/status"
	"github.com/itbm/cloudfactory/agent/internal/visitorstats"
)

// Second audit, the privilege boundary: the two processes of the agent service.
//
// systemd starts "cf-agent serve" as root. That process is the root helper. It does not
// connect to the panel, and it accepts no connection from the network. It starts the worker
// ("cf-agent work") as the user cf-agent, and does only the commands and the operations of
// its lists for the worker (packages gate and actions).
//
// The worker has the agent port, the connection to the panel, the jobs and the state. A
// fault in that code gives an attacker the rights of cf-agent, not the rights of root.
//
// The service has one unit, as before. When the worker stops, the root helper stops with
// the same result, and systemd starts the two again. Thus an update of the agent, a restart
// and "cf-agent rollback" operate as before.

// oneProcessEnv makes the agent operate as one root process, as before this release. It is
// for an administrator who must go around a fault of the two processes: add
// "Environment=CF_AGENT_ONE_PROCESS=1" to cf-agent.service.
const oneProcessEnv = "CF_AGENT_ONE_PROCESS"

// serve is the root helper of the agent service. It prepares the server, starts the worker
// and does the root work for it.
func serve(ctx context.Context) error {
	if os.Geteuid() != 0 {
		return errors.New(`"cf-agent serve" must start as root`)
	}
	cfg, err := config.Load(config.DefaultPath)
	if err != nil {
		return err
	}
	run := execx.Host{Env: []string{"DEBIAN_FRONTEND=noninteractive", "NEEDRESTART_MODE=a"}}
	updateGvisor(ctx, &cfg)
	root, err := newDeps(cfg, run)
	if err != nil {
		return err
	}
	root.SavePlatform = func(platform string) error {
		return changeConfig(func(c *config.Config) { c.GVisorPlatform = platform })
	}
	root.SavePanelCA = func(fingerprint string) error {
		return changeConfig(func(c *config.Config) { c.PanelCASHA256 = fingerprint })
	}
	// The disk limit of a website is a user quota on the file system of the websites. The
	// disk limit of a database server is a user quota also, when its file system has them.
	// With no user quotas, the limit is the size of a disk image.
	root.QuotaMount = root.Host.QuotaMount(ctx, cfg.SitesDir)
	root.FindDatabaseQuotas(ctx)
	srv := &gate.Server{Run: run, Allow: root.Allow, Ops: root.RootOps(), Dial: root.RootDial}
	// The tunnels to other servers operate after a restart with no connection to the panel.
	if err := root.RestoreMesh(ctx); err != nil {
		slog.Error("start the tunnels of the mesh", "err", err)
	}

	if os.Getenv(oneProcessEnv) == "1" {
		slog.Warn("the agent operates as one root process, because " + oneProcessEnv + " is set")
		return work(ctx, cfg, srv.Local())
	}
	uid, gid, err := workerUser(ctx, run)
	if err == nil {
		err = prepareWorker(cfg, uid, gid)
	}
	var l net.Listener
	if err == nil {
		l, err = listenGate(gate.DefaultSocket, gid)
	}
	if err != nil {
		// The websites of the server are more important than the boundary: the agent
		// operates, and the log and this error tell the administrator.
		slog.Error("the agent cannot start its worker as the user "+host.AgentUser+"; it operates as one root process", "err", err)
		return work(ctx, cfg, srv.Local())
	}
	defer l.Close()
	srv.UIDs = []uint32{uint32(uid)}
	// The worker makes the sockets of the SSH relay in the directories of the root helper.
	root.SSHDirOwner = uid
	go func() {
		if err := srv.Serve(l); err != nil && ctx.Err() == nil {
			slog.Error("the root helper stopped", "err", err)
		}
	}()
	go func() {
		// The window starts at the first start of this binary and does not start again at
		// each start of the service. A worker that stops before the end of the window thus
		// cannot keep the old binary (adversarial review, finding G1-04).
		select {
		case <-ctx.Done():
			return
		case <-time.After(rollbackWindowLeft(root.Updater.Previous(), time.Now())):
		}
		if removed, err := dropOldPrevious(root.Updater.Previous()); err != nil {
			slog.Warn("examine the previous agent binary", "err", err)
		} else if removed {
			slog.Info("removed the previous agent binary: its release has no root helper, so \"cf-agent rollback\" must not put it back")
		}
	}()
	return superviseWorker(ctx, uid, gid)
}

// helperMark is a text in the binary of each agent release that has a root helper.
const helperMark = "cloudfactory-agent:has-root-helper"

// rollbackWindow is the time in which a new agent can go back to the binary of a release
// with no root helper.
const rollbackWindow = 10 * time.Minute

// rollbackWindowLeft gives the rest of rollbackWindow for the previous binary. The first
// start with a previous binary writes the time in the file "<previous>.since".
func rollbackWindowLeft(previous string, now time.Time) time.Duration {
	fi, err := os.Stat(previous)
	if err != nil {
		return 0
	}
	stamp := previous + ".since"
	since, err := os.Stat(stamp)
	// A stamp that is older than the previous binary is from an earlier update.
	if err != nil || since.ModTime().Before(fi.ModTime()) {
		if err := os.WriteFile(stamp, nil, 0o600); err != nil {
			return rollbackWindow
		}
		if err := os.Chtimes(stamp, now, now); err != nil {
			return rollbackWindow
		}
		return rollbackWindow
	}
	return max(rollbackWindow-now.Sub(since.ModTime()), 0)
}

// dropOldPrevious removes the binary that "cf-agent rollback" puts back, when that binary
// is from a release with no root helper.
//
// The service goes back to the previous binary when the agent stops five times in five
// minutes (cf-agent-rollback.service). That protects the update from an earlier release: a
// new agent that does not start does not stay. But a person who can stop the worker again
// and again can also start the rollback, and the binary of an earlier release is one root
// process. Thus the root helper removes that binary when the worker has operated for
// rollbackWindow. After that, the rollback has no binary, and the service stays stopped until
// an administrator repairs it.
func dropOldPrevious(path string) (removed bool, err error) {
	b, err := os.ReadFile(path)
	if errors.Is(err, os.ErrNotExist) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	if bytes.Contains(b, []byte(helperMark)) {
		return false, nil
	}
	return true, os.Remove(path)
}

// configMu makes the changes of the settings file run one after the other. The root helper
// runs each operation in its own goroutine.
var configMu sync.Mutex

// changeConfig changes the settings file of the agent.
func changeConfig(change func(c *config.Config)) error {
	configMu.Lock()
	defer configMu.Unlock()
	c, err := config.Load(config.DefaultPath)
	if err != nil {
		return err
	}
	change(&c)
	return config.Save(config.DefaultPath, c)
}

// updateGvisor installs the gVisor version of this agent version, when it is newer than the
// version of the server. Containers that start after the switch use it. Containers that
// operate keep the old version until they restart.
func updateGvisor(ctx context.Context, cfg *config.Config) {
	if !gvisor.Newer(gvisor.Version, cfg.GVisorVersion) {
		return
	}
	arch, err := gvisor.Arch(runtime.GOARCH)
	if err != nil {
		return
	}
	gv := gvisor.Installer{BaseURL: gvisor.ReleaseURL, Root: gvisorRoot, BinDir: gvisorBin}
	if err := gv.Install(ctx, gvisor.Version, arch); err != nil {
		slog.Error("update gVisor", "version", gvisor.Version, "err", err)
		return
	}
	cfg.GVisorVersion = gvisor.Version
	if err := changeConfig(func(c *config.Config) { c.GVisorVersion = gvisor.Version }); err != nil {
		slog.Error("save the gVisor version", "err", err)
	}
}

// newDeps gives the settings of the actions. The worker and the root helper make them in
// the same way: the helper makes each path and each image name from its own copy, and does
// not use a value of the worker for them.
func newDeps(cfg config.Config, run execx.Runner) (*actions.Deps, error) {
	keyPEM, err := os.ReadFile(signingKey)
	if err != nil {
		return nil, fmt.Errorf("read the signing key: %w", err)
	}
	key, err := signature.ParsePublicKey(keyPEM)
	if err != nil {
		return nil, err
	}
	gv := gvisor.Installer{Root: gvisorRoot, BinDir: gvisorBin}
	h := host.New(run, cfg.SitesDir)
	// All website users share one read-only copy of each runtime image.
	h.StorageConfig = images.DefaultConfig
	d := &actions.Deps{
		Host: h, Run: run, Apt: hostupdate.New(run), Images: images.New(run, host.SitesGroup),
		Updater:            &selfupdate.Updater{ReleaseURL: cfg.ReleaseURL, Binary: binaryPath, Key: key, Current: version},
		DowngradeFile:      filepath.Join(filepath.Dir(config.DefaultPath), "allow-agent-downgrade"),
		Gvisor:             quadlet.Runtime{RunscPath: gv.Link(), Platform: cfg.GVisorPlatform},
		State:              actions.NewState(cfg.DataDir),
		Arch:               runtime.GOARCH,
		ResticPasswordFile: resticKey,
		ValkeyBackups:      cfg.ValkeyBackups,
		ManageTrial:        cfg.ManageTrial,
		DataDir:            cfg.DataDir,
		// The images of the services have the version of the agent. The release signs them.
		ServiceImage: func(name string) string { return cfg.Registry + "/" + name + ":" + version },
		EdgeImage:    cfg.Registry + "/edge:" + version,
		Registry:     cfg.Registry,
		AgentBinary:  binaryPath,
		SftpImage:    cfg.Registry + "/sftp:" + version,
		MailImage:    cfg.Registry + "/mail:" + version,
		// The database node of a mail cluster uses the MariaDB service image.
		MailDBImage:   cfg.Registry + "/mariadb:" + version,
		MailKeepImage: cfg.Registry + "/mail-keep:" + version,
		WebmailImage:  cfg.Registry + "/webmail:" + version,
		DnsImage:      cfg.Registry + "/dns:" + version,
		ScanImage:     cfg.Registry + "/scan:" + version,
		VulnScanImage: cfg.Registry + "/vulnscan:" + version,
		BuilderImage:  cfg.Registry + "/builder:" + version,
		SftpPort:      cfg.SftpPort,
		// The panel uses these addresses for the DNS records of the websites on this server.
		PublicAddresses: cfg.PublicAddresses,
	}
	// G05: the recovery key of the panel backups, on the panel server only.
	d.PanelRecoveryKeyFile, d.AgentConfigFile = panelRecoveryKey, config.DefaultPath
	// The runtimes of the packs of the server (docs/packs.md). A pack that is not valid does
	// not stop the agent: the agent writes it in its log, and the other packs load.
	if err := d.LoadPacks(); err != nil {
		slog.Error("read the packs of the server; only the built-in runtimes are available", "err", err)
	}
	// CF-13: the admin API of the edge proxy is a Unix socket.
	if path, ok := strings.CutPrefix(cfg.CaddyAdmin, "unix://"); ok {
		d.EdgeSocket = path
	}
	return d, nil
}

// workerUser gives the UID and the GID of the user of the worker. A server from an earlier
// release does not have the user: the agent makes it, as the installer of this release does.
func workerUser(ctx context.Context, run execx.Runner) (uid, gid int, err error) {
	u, err := user.Lookup(host.AgentUser)
	var unknown user.UnknownUserError
	if errors.As(err, &unknown) {
		// The user has no home directory and no shell. It is in no other group.
		if _, err := run.Run(ctx, "useradd", "--system", "--user-group", "--no-create-home", "--home-dir", "/nonexistent", "--shell", "/usr/sbin/nologin", host.AgentUser); err != nil {
			return 0, 0, err
		}
		slog.Info("made the user of the worker of the agent", "user", host.AgentUser)
		u, err = user.Lookup(host.AgentUser)
	}
	if err != nil {
		return 0, 0, err
	}
	if uid, err = strconv.Atoi(u.Uid); err != nil {
		return 0, 0, err
	}
	if gid, err = strconv.Atoi(u.Gid); err != nil {
		return 0, 0, err
	}
	// The worker is never root, and never a website: the firewall and the root helper give
	// the UID range of the websites the rights of a website.
	if uid == 0 || gid == 0 || (uid >= host.WebsiteIDMin && uid <= host.WebsiteIDMax) {
		return 0, 0, fmt.Errorf("the user %s has the UID %d and the GID %d, which the worker cannot use", host.AgentUser, uid, gid)
	}
	return uid, gid, nil
}

// prepareWorker gives the worker the files that it needs, and no more. The worker reads the
// settings of the agent and the private key of the agent port, and it owns the records of
// the jobs. Root keeps all other files of the agent, for example the state and the backups.
//
// The paths do not change, so that the binary of an earlier release finds the files after
// "cf-agent rollback".
func prepareWorker(cfg config.Config, uid, gid int) error {
	// The group of the worker can read the settings and the key. Only root can write them,
	// and the worker cannot change their directories.
	for _, f := range []struct {
		path string
		mode os.FileMode
	}{
		{config.DefaultPath, 0o640},
		{filepath.Dir(cfg.KeyFile()), 0o750},
		{cfg.KeyFile(), 0o640},
		{cfg.CertFile(), 0o644},
	} {
		if fi, err := os.Lstat(f.path); err != nil {
			return err
		} else if fi.Mode()&os.ModeSymlink != 0 {
			return fmt.Errorf("%s is a symbolic link", f.path)
		}
		if err := os.Lchown(f.path, 0, gid); err != nil {
			return err
		}
		if err := os.Chmod(f.path, f.mode); err != nil {
			return err
		}
	}
	return ownWorkerDirs(cfg.DataDir, uid, gid)
}

// ownWorkerDirs gives the worker the directories of the data directory that it writes.
func ownWorkerDirs(dataDir string, uid, gid int) error {
	if err := ownJobs(dataDir, uid, gid); err != nil {
		return err
	}
	if err := ownLogs(dataDir, uid, gid); err != nil {
		return err
	}
	if err := ownWorkerDir(dataDir, edgeHooksDir, uid, gid); err != nil {
		return err
	}
	if err := ownWorkerDir(dataDir, logshipDir, uid, gid); err != nil {
		return err
	}
	if err := ownWorkerDir(dataDir, statsDir, uid, gid); err != nil {
		return err
	}
	if err := ownWorkerDir(dataDir, geoipDir, uid, gid); err != nil {
		return err
	}
	if err := ownDumps(dataDir, uid, gid); err != nil {
		return err
	}
	if err := ownImports(dataDir, uid, gid); err != nil {
		return err
	}
	return ownApps(dataDir, uid, gid)
}

// logsDir is the directory of the access logs of the websites in the data directory. Only the
// worker can open it (sitelogs.Store).
const logsDir = "logs"

// logshipDir is the directory of the log forwarders of the websites in the data directory. The
// files have credentials, so only the worker can open it (logship.Manager).
const logshipDir = "logship"

// statsDir is the directory of the visitor statistics of the websites in the data directory,
// and geoipDir is the directory of the country database. Only the worker can open them
// (visitorstats.Aggregator and visitorstats.Geo).
const (
	statsDir = "stats"
	geoipDir = "geoip"
)

// ownLogs gives the directory of the access logs to the worker.
func ownLogs(dataDir string, uid, gid int) error {
	return ownWorkerDir(dataDir, logsDir, uid, gid)
}

// ownDumps gives the directory of the dump files of the database imports to the worker
// (actions.DumpsDir). The worker downloads the files and reads them as streams.
func ownDumps(dataDir string, uid, gid int) error {
	return ownWorkerDir(dataDir, "database-dumps", uid, gid)
}

// ownImports gives the directory of the import archives to the worker (actions.ImportsDir).
// The worker reads the archives as streams: root never opens them.
func ownImports(dataDir string, uid, gid int) error {
	return ownWorkerDir(dataDir, "imports", uid, gid)
}

// ownApps gives the directory of the installs of apps to the worker (actions.AppsDir): the
// downloaded archives and the progress of each install.
func ownApps(dataDir string, uid, gid int) error {
	return ownWorkerDir(dataDir, actions.AppsDir, uid, gid)
}

// ownWorkerDir makes the directory name in the data directory for the worker, or gives it to
// the worker when root owns it.
func ownWorkerDir(dataDir, name string, uid, gid int) error {
	data, err := safefs.Open(dataDir)
	if err != nil {
		return err
	}
	defer data.Close()
	fi, err := data.Lstat(name)
	if errors.Is(err, os.ErrNotExist) {
		return data.Mkdir(name, 0o700, uid, gid)
	}
	if err != nil {
		return err
	}
	if !fi.IsDir() {
		return fmt.Errorf("%s is not a directory", filepath.Join(dataDir, name))
	}
	if st, ok := fi.Sys().(*syscall.Stat_t); ok && int(st.Uid) != uid {
		// Root made the directory, for example while the agent operated as one process.
		if err := data.ChownTree(name, uid, gid); err != nil {
			return err
		}
		return data.SetDir(name, 0o700, uid, gid)
	}
	return nil
}

// ownJobs gives the records of the jobs to the worker.
//
// After the first start, the worker can write in the directory. Thus root does not change
// the owner of all that is in it again: it changes only a file that root made, for example
// while the binary of an earlier release operated, and never the target of a link.
func ownJobs(dataDir string, uid, gid int) error {
	data, err := safefs.Open(dataDir)
	if err != nil {
		return err
	}
	defer data.Close()
	const jobsDir = "jobs"
	fi, err := data.Lstat(jobsDir)
	if errors.Is(err, os.ErrNotExist) {
		return data.Mkdir(jobsDir, 0o700, uid, gid)
	}
	if err != nil {
		return err
	}
	if !fi.IsDir() {
		return fmt.Errorf("%s is not a directory", filepath.Join(dataDir, jobsDir))
	}
	if st, ok := fi.Sys().(*syscall.Stat_t); ok && int(st.Uid) != uid {
		// The first start with a worker: root made all the files.
		if err := data.ChownTree(jobsDir, uid, gid); err != nil {
			return err
		}
		return data.SetDir(jobsDir, 0o700, uid, gid)
	}
	records, err := safefs.Open(filepath.Join(dataDir, jobsDir))
	if err != nil {
		return err
	}
	defer records.Close()
	entries, err := records.ReadDir(".")
	if err != nil {
		return err
	}
	for _, e := range entries {
		fi, err := records.Lstat(e.Name())
		if err != nil {
			continue
		}
		st, ok := fi.Sys().(*syscall.Stat_t)
		// A file with more than one name can be a file of root at a different path.
		if !ok || !fi.Mode().IsRegular() || st.Nlink != 1 || int(st.Uid) != 0 {
			continue
		}
		if err := records.Chown(e.Name(), uid, gid); err != nil {
			return err
		}
	}
	return nil
}

// listenGate opens the socket of the root helper. Only root and the group of the worker can
// connect, and the helper checks the user of each connection again.
func listenGate(path string, gid int) (net.Listener, error) {
	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o750); err != nil {
		return nil, err
	}
	// Only root can make a directory in /run, so root is its owner.
	if err := os.Chown(dir, -1, gid); err != nil {
		return nil, err
	}
	if err := os.Chmod(dir, 0o750); err != nil {
		return nil, err
	}
	// A socket from an agent process that stopped.
	if err := os.Remove(path); err != nil && !os.IsNotExist(err) {
		return nil, err
	}
	l, err := net.Listen("unix", path)
	if err != nil {
		return nil, err
	}
	if err := errors.Join(os.Chown(path, -1, gid), os.Chmod(path, 0o660)); err != nil {
		l.Close()
		return nil, err
	}
	return l, nil
}

// superviseWorker starts the worker as its user and waits until it stops. The result of the
// worker is the result of the service: systemd starts the two processes again.
func superviseWorker(ctx context.Context, uid, gid int) error {
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	cmd := exec.Command(exe, "work")
	cmd.Dir = execx.Dir
	cmd.Stdout, cmd.Stderr = os.Stdout, os.Stderr
	// The worker has only its own group: Groups replaces the groups of root.
	cmd.SysProcAttr = &syscall.SysProcAttr{Credential: &syscall.Credential{Uid: uint32(uid), Gid: uint32(gid), Groups: []uint32{uint32(gid)}}}
	if err := cmd.Start(); err != nil {
		return fmt.Errorf("start the worker: %w", err)
	}
	slog.Info("the root helper started the worker", "user", host.AgentUser, "pid", cmd.Process.Pid)
	done := make(chan error, 1)
	go func() { done <- cmd.Wait() }()
	select {
	case err = <-done:
	case <-ctx.Done():
		// The stop signal of systemd goes to the two processes. A signal for only this
		// process, for example from an administrator, goes to the worker here. The helper
		// waits: the jobs of the worker need it until they stop.
		_ = cmd.Process.Signal(syscall.SIGTERM)
		err = <-done
	}
	if err != nil {
		return fmt.Errorf("the worker stopped: %w", err)
	}
	return nil
}

// sealedArg shows that the worker process cannot get new rights (seal).
const sealedArg = "--sealed"

// seal takes from the worker the possibility to get more rights from a program, for example
// a setuid program such as su. The kernel keeps the setting for the process and for each
// program that it starts, and nothing can remove it (PR_SET_NO_NEW_PRIVS).
//
// The setting is for one thread, and a Go program has many threads. Thus the worker sets it
// on one thread and then starts its own program again in that thread: the new program has
// the setting in all its threads.
func seal() error {
	runtime.LockOSThread()
	if err := unix.Prctl(unix.PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0); err != nil {
		return fmt.Errorf("the worker cannot give up new rights: %w", err)
	}
	// The link of the kernel always gives the program of this process, also when an update
	// replaced the file on the disk a moment ago.
	return syscall.Exec("/proc/self/exe", []string{os.Args[0], "work", sealedArg}, os.Environ())
}

// workCmd is the worker of the agent service, as its own process.
func workCmd(ctx context.Context) error {
	if os.Geteuid() == 0 {
		return errors.New(`"cf-agent work" is a part of "cf-agent serve"; it does not start as root`)
	}
	if len(os.Args) < 3 || os.Args[2] != sealedArg {
		return seal()
	}
	if on, err := unix.PrctlRetInt(unix.PR_GET_NO_NEW_PRIVS, 0, 0, 0, 0); err != nil || on != 1 {
		return fmt.Errorf("the worker can get new rights (%d, %v)", on, err)
	}
	cfg, err := config.Load(config.DefaultPath)
	if err != nil {
		return err
	}
	return work(ctx, cfg, &gate.Client{Path: gate.DefaultSocket})
}

// work is the worker of the agent: the agent port, the reports to the panel and the jobs. g
// is its connection to the root helper.
func work(ctx context.Context, cfg config.Config, g gate.Gate) error {
	cert, err := tls.LoadX509KeyPair(cfg.CertFile(), cfg.KeyFile())
	if err != nil {
		return err
	}
	deps, err := newDeps(cfg, g)
	if err != nil {
		return err
	}
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	deps.Health = deps.HTTPHealth
	deps.DNSPointsHere = actions.LocalDNS(cfg.PublicAddresses...)
	deps.Reboot = func(ctx context.Context) error {
		_, err := g.Run(ctx, "systemctl", "reboot")
		return err
	}
	// systemd starts the agent again (Restart=always in cf-agent.service).
	deps.Restart = cancel
	// The stop signal of systemd, for example at a shutdown, closes this channel.
	deps.Stopping = ctx.Done()
	deps.MaxWatch = 5 * time.Minute
	deps.Edge = edgeClient(cfg, deps)
	deps.UseGate(g)
	// As root, this process is the root helper also: the agent has no worker.
	deps.OneProcess = os.Geteuid() == 0

	apt := deps.Apt
	if err := apt.Hold(ctx); err != nil {
		slog.Warn("hold container packages", "err", err)
	}
	gv := gvisor.Installer{Root: gvisorRoot, BinDir: gvisorBin}
	reporter := panel.New(cfg.PanelURL, cfg.AgentToken, &cert, cfg.PanelServerCertificateSHA256, cfg.PanelCASHA256)
	dialLocal(reporter, deps)
	// The parts of an account export and the database exports go to the panel on the
	// connection of the reports.
	deps.Dumps = reporter
	deps.Exports = reporter
	deps.TerminalPanel = reporter
	deps.SSHPanel = reporter
	deps.PanelDownload = reporter.Download
	// G20: the update of the panel checks that the new panel API answers.
	deps.PanelEvent = func(ctx context.Context, jobID string, step int) error {
		return reporter.JobEvent(ctx, jobID, panel.Event{State: "running", Step: step})
	}

	h := deps.Host
	// FR-202: the disk I/O limits of a website with a directory need the disk of the websites.
	// A website with a disk image has them on the loop device of the image. The disk limit is
	// a user quota on the file system of the websites, or the size of a disk image.
	if dev, err := h.BlockDevice(ctx, cfg.SitesDir); err == nil {
		deps.BlockDevice = dev
	} else {
		slog.Warn("no disk I/O limits for the websites with a directory", "err", err)
	}
	if deps.QuotaMount = h.QuotaMount(ctx, cfg.SitesDir); deps.QuotaMount == "" {
		if deps.SiteDiskLimits() {
			slog.Info("user quotas are off on the file system of the websites; a new website with a disk limit gets a disk image", "dir", cfg.SitesDir)
		} else {
			slog.Warn("no disk limits: user quotas are off on the file system of the websites, and the server has no loop devices", "dir", cfg.SitesDir)
		}
	} else if err := deps.ApplyDiskQuotas(ctx); err != nil {
		// The websites that were there before the quotas were on get their limits now.
		slog.Error("set the disk limits of the websites", "err", err)
	}
	// The websites with a directory get their disk I/O limits on the disk that the agent found
	// now, also when the disk is different from the disk at the last start.
	if err := deps.ApplyIOLimits(ctx); err != nil {
		slog.Error("set the disk I/O limits of the websites", "err", err)
	}
	// The status report tells the panel when the server does not apply the disk limit of a
	// database server.
	if deps.DBQuotaMount = deps.DatabaseQuotaMount(ctx); deps.DBQuotaMount == "" {
		slog.Info("user quotas are off on the file system of the database servers; a new database server with a disk limit gets a disk image", "dir", deps.DatabaseDir())
	}
	// The access log of the edge proxy. The receiver listens before the edge proxy starts, so
	// that Caddy can send the first entries.
	deps.AccessLogs = &sitelogs.Store{Dir: filepath.Join(cfg.DataDir, logsDir)}
	// The log forwarding of the websites gets each entry of the access log, and the new lines
	// of the log of the containers (docs/log-forwarding.md).
	deps.LogShip = &logship.Manager{Dir: filepath.Join(cfg.DataDir, logshipDir), Follow: deps.FollowContainerLog}
	go deps.LogShip.Run(ctx)
	// The visitor statistics of the websites count each entry of the access log, and the
	// country database gives the country of each visitor (docs/visitor-statistics.md). The
	// agent downloads the database only while a website has statistics on.
	deps.Geo = &visitorstats.Geo{Dir: filepath.Join(cfg.DataDir, geoipDir), Source: cfg.GeoIP}
	deps.VisitorStats = &visitorstats.Aggregator{Dir: filepath.Join(cfg.DataDir, statsDir), Country: deps.Geo.Country, OnEnable: deps.Geo.Wake}
	statsDone := make(chan struct{})
	go func() {
		deps.VisitorStats.Run(ctx)
		close(statsDone)
	}()
	go deps.Geo.Run(ctx, func() bool { return deps.VisitorStats.Enabled() > 0 })
	receiver := &sitelogs.Receiver{Addr: net.JoinHostPort(quadlet.ServiceAddress, strconv.Itoa(quadlet.EdgeLogPort)), Store: deps.AccessLogs,
		Taps: []func(string, sitelogs.Access){deps.LogShip.Access, deps.VisitorStats.Access}}
	go receiver.Run(ctx)
	// The calls of the edge proxy: a purge of the page cache from a website.
	startEdgeHooks(ctx, cfg, deps)
	// The edge proxy operates in gVisor like all other containers. Its image is signed (FR-1101).
	if err := deps.EnsureEdge(ctx, deps.EdgeImage, cfg.DataDir); err != nil {
		slog.Error("start edge proxy", "err", err)
	}
	if err := deps.RestoreLocalNames(ctx); err != nil {
		slog.Error("set the certificates of the local names", "err", err)
	}
	if err := deps.ShareImages(ctx); err != nil {
		slog.Error("start the shared image store", "err", err)
	}
	// The database containers get the images of this agent version. A server can have the
	// containers of many customers, so the agent does not wait for them: a job that needs a
	// container waits for that container only.
	go func() {
		if err := deps.RefreshDatabaseServices(ctx); err != nil {
			slog.Error("start database containers", "err", err)
		}
	}()
	// The SFTP container of the websites. On a server from release 0.1, this also moves SFTP
	// from the SSH service of the host to the container.
	if err := deps.EnsureSftp(ctx); err != nil {
		slog.Error("start the SFTP container", "err", err)
	}
	// The sockets of the SSH relay of the website users with the SSH shell.
	deps.ServeSSH(ctx)
	// The DNS server, on a server that has DNS zones.
	if err := deps.EnsureDns(ctx); err != nil {
		slog.Error("start the DNS server", "err", err)
	}
	// The mail server, on a server that has one. The agent does not wait for it.
	go func() {
		if err := deps.RefreshMail(ctx); err != nil {
			slog.Error("start the mail server", "err", err)
		}
	}()
	// The storage instances, on a storage server. The agent does not wait for them.
	go func() {
		if err := deps.RefreshStorage(ctx); err != nil {
			slog.Error("start the storage instances", "err", err)
		}
	}()
	runner := &jobs.Runner{Dir: filepath.Join(cfg.DataDir, "jobs"), Reporter: reporter,
		Timeout: time.Duration(cfg.JobTimeoutMinutes) * time.Minute, LongTimeout: time.Duration(cfg.LongJobTimeoutMinutes) * time.Minute}
	deps.OtherJobs = runner.RunningExcept
	if job, ok := deps.ResumeReboot(); ok {
		runner.Resume(job)
	}
	// G20: an update of the panel that stopped with the agent continues, or goes back.
	if job, ok := deps.ResumePanelUpdate(runner.Finished); ok {
		runner.Resume(job)
	}
	collector := status.Collector{Run: g, Apt: apt, AgentVersion: version, GVisorVersion: gv.Current, Services: []string{"cf-agent", "ssh", "cf-sftp"}, UserServices: []string{host.EdgeUser + ":cf-edge.service"}, DiskPath: cfg.SitesDir, Net: &status.NetCounter{}, Extra: deps.FillReport}

	go reportLoop(ctx, reporter, collector, time.Duration(cfg.ReportSeconds)*time.Second, cfg.PanelServerCertificateSHA256 == "", deps.SavePanelCAPin)
	// The cron jobs of the websites.
	go deps.RunCron(ctx)
	go func() {
		for range time.Tick(24 * time.Hour) {
			runner.Prune(time.Now().Add(-30 * 24 * time.Hour))
			deps.PruneImages()
			// The edge proxy renews the certificate of the mail host name.
			deps.RenewMailCertificate(ctx)
		}
	}()
	// The signatures of the virus scan of incoming mail. ClamAV publishes new signatures more
	// than one time each day.
	go func() {
		for range time.Tick(3 * time.Hour) {
			deps.UpdateMailSignatures(ctx)
		}
	}()

	slog.Info("cf-agent started", "version", version, "listen", cfg.Listen, "uid", os.Geteuid())
	err = server.Serve(ctx, cfg.Listen, server.Handler(&server.Service{Deps: deps, Runner: runner, Status: collector}), server.TLSConfig(cert, cfg.PanelCertificateSHA256))
	runner.Wait()
	// The sessions of the web terminal and of the SSH shell end when ctx ends. They report
	// their end to the panel.
	deps.WaitSessions(10 * time.Second)
	// The visitor statistics write the current day of each website.
	cancel()
	select {
	case <-statsDone:
	case <-time.After(10 * time.Second):
	}
	return err
}

// edgeClient gives the client of the admin API of the edge proxy. Only the edge user and
// root can open the directory of the admin socket (CF-13), so the worker connects through
// the root helper.
func edgeClient(cfg config.Config, deps *actions.Deps) *caddy.Client {
	edge := caddy.New(cfg.CaddyAdmin)
	if deps.EdgeSocket != "" {
		edge.HTTP.Transport = &http.Transport{DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
			return deps.DialEdge(ctx)
		}}
	}
	return edge
}

// dialLocal makes the client of the panel connect through the root helper when the panel is
// on this server. The agent on the panel server reports to a port of the private service
// address, and the firewall lets only root and the edge proxy connect to that address.
func dialLocal(c *panel.Client, deps *actions.Deps) {
	tr, ok := c.HTTP.Transport.(*http.Transport)
	if !ok {
		return
	}
	direct := tr.DialContext
	if direct == nil {
		direct = (&net.Dialer{}).DialContext
	}
	tr.DialContext = func(ctx context.Context, network, address string) (net.Conn, error) {
		if h, _, err := net.SplitHostPort(address); err == nil && h == quadlet.ServiceAddress {
			return deps.DialLocal(ctx, address)
		}
		return direct(ctx, network, address)
	}
}
