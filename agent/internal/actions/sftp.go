package actions

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// SFTP access (spec section 10). One container on each server, cf-sftp, serves SFTP for all
// websites on the SFTP port (2200 by default). It runs OpenSSH in gVisor (images/sftp). The
// SSH service of the host is only for the administrators.
//
// The agent gives the container two things, as read-only directories:
//   - the SSH keys of each website user, in SftpKeysDir/<user>.keys;
//   - the website users that have a key, in SftpUsersDir/passwd and SftpUsersDir/group.
//
// sshd reads both at each sign-in, so a change has effect with no restart of the container.
// After the sign-in, the session runs as the Unix user of the website (with the same UID and
// GID as on the host), locked in the directory of the website. Thus a new file has the correct
// owner on the host and in the website container.
//
// A website user with the SSH shell is in the group cf-shell of the container. sshd locks such
// a user in a different chroot, and starts the SSH relay there (ssh.go). Each session of that
// user, SFTP too, then runs in the container of the website.

// hostSftpHeader is the first line of the SSH configuration that release 0.1 added to the host.
const hostSftpHeader = "# Managed by the Cloudfactory installer."

// sftpRuleMarker marks the firewall rule of the SFTP port in the file of the installer.
const sftpRuleMarker = "# cloudfactory-sftp"

// sftpServiceName is the systemd service that Quadlet makes from quadlet.SftpUnitName.
const sftpServiceName = "cf-sftp.service"

// sftpContainer is the name of the SFTP container (quadlet.SftpUnit).
const sftpContainer = "cf-sftp"

// minWebsiteID is the lowest UID and GID of a website user. The agent never gives a lower ID,
// for example root, to the SFTP container.
const minWebsiteID = host.WebsiteIDMin

// sftpShellGroup is the group of the website users with the SSH shell in the SFTP container
// (images/sftp/sshd_config). Its GID is outside the ranges of the host, and has a meaning
// only in the container.
const (
	sftpShellGroup = "cf-shell"
	sftpShellGID   = host.WebsiteIDMax + 1
)

// The options of each key in the keys file. "restrict" turns off forwarding and terminals for
// each key. "pty" then turns on the terminal again, only for a user with the SSH shell.
const (
	sftpKeyPrefix  = "restrict "
	shellKeyPrefix = "restrict,pty "
)

// sftpKeysDir holds the authorized keys of each website user. Root owns the files, so that
// the website cannot change them.
func (d *Deps) sftpKeysDir() string {
	if d.SftpKeysDir != "" {
		return d.SftpKeysDir
	}
	return "/etc/cloudfactory/sftp"
}

func (d *Deps) sftpUsersDir() string {
	if d.SftpUsersDir != "" {
		return d.SftpUsersDir
	}
	return "/etc/cloudfactory/sftp-users"
}

func (d *Deps) sftpHostKeysDir() string {
	return filepath.Join(d.DataDir, "sftp-host-keys")
}

func (d *Deps) systemUnitDir() string {
	if d.SystemUnitDir != "" {
		return d.SystemUnitDir
	}
	return "/etc/containers/systemd"
}

func (d *Deps) firewallFile() string {
	if d.FirewallFile != "" {
		return d.FirewallFile
	}
	return "/etc/nftables.d-cloudfactory.nft"
}

func (d *Deps) hostSftpConfig() string {
	if d.HostSftpConfig != "" {
		return d.HostSftpConfig
	}
	return "/etc/ssh/sshd_config.d/50-cloudfactory-sftp.conf"
}

func (d *Deps) sftpPort() int {
	if d.SftpPort > 0 {
		return d.SftpPort
	}
	return quadlet.DefaultSftpPort
}

// SftpPortInUse is the port that the website owners use now. It is 22 while the SSH service
// of the host still has the SFTP configuration of release 0.1, because the move to the
// container is not complete.
func (d *Deps) SftpPortInUse() int {
	if b, err := os.ReadFile(d.hostSftpConfig()); err == nil && strings.HasPrefix(string(b), hostSftpHeader) {
		return 22
	}
	return d.sftpPort()
}

// SetSftp sets the SFTP access of a website: on or off, the SSH shell, and the SSH keys.
func (d *Deps) SetSftp(req *agentv1.SetSftpRequest) (jobs.Job, error) {
	user := req.GetUnixUser()
	errs := []error{validate.ID(req.GetWebsiteId()), validate.UnixUser(user)}
	for _, k := range req.GetAuthorizedKeys() {
		errs = append(errs, validate.SSHKey(k))
	}
	if err := errors.Join(errs...); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), user); err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Set SFTP access", Do: func(ctx context.Context) error {
			return d.setSftpKeys(ctx, user, req.GetEnabled(), req.GetShell(), req.GetAuthorizedKeys())
		}},
	}}, nil
}

// setSftpKeys writes the SSH keys of a website user, and the user list of the SFTP container.
// shell gives the user the SSH shell, when enabled is true. With no key, or with no shell
// after the shell, it stops the open sessions of the user.
func (d *Deps) setSftpKeys(ctx context.Context, user string, enabled, shell bool, authorized []string) error {
	if d.Gate != nil {
		err := d.Gate.Call(ctx, opSftpSet, sftpIn{User: user, Enabled: enabled, Shell: shell, Keys: authorized}, nil)
		// The socket of the SSH relay follows the directory that the root helper made or
		// removed, also after an error.
		d.syncSSH()
		return err
	}
	prefix := sftpKeyPrefix
	if enabled && shell {
		prefix = shellKeyPrefix
	}
	var keys strings.Builder
	keys.WriteString("# Managed by the Cloudfactory agent. Change the keys in the panel.\n")
	if enabled {
		for _, k := range authorized {
			keys.WriteString(prefix + k + "\n")
		}
	}
	// sshd reads the file as the user, so the user can read it but not change it.
	keysFile := filepath.Join(d.sftpKeysDir(), user+".keys")
	// A key that goes away: sshd checks the keys only at the sign-in, so a session of that
	// key continued (adversarial review, finding G5-12). The sessions of the SSH shell stop
	// when the shell goes, so that the user gets the SFTP of the container again.
	lostKey, wasShell := false, false
	if old, err := os.ReadFile(keysFile); err == nil {
		for _, line := range strings.Split(string(old), "\n") {
			k, ok := keyOf(line)
			if ok && !(enabled && slices.Contains(authorized, k)) {
				lostKey = true
			}
			wasShell = wasShell || strings.HasPrefix(line, shellKeyPrefix)
		}
	}
	if _, err := host.WriteFile(keysFile, keys.String(), 0o644); err != nil {
		return err
	}
	// "!" locks the password, also a password from an earlier version, so that the
	// website user cannot sign in to the SSH service of the host with a password.
	if _, err := d.Run.Run(ctx, "usermod", "--password", "!", user); err != nil {
		return err
	}
	// Only a user with a key is in the user list of the SFTP container.
	if err := d.SyncSftpUsers(); err != nil {
		return err
	}
	if !enabled || len(authorized) == 0 || lostKey || (wasShell && !(enabled && shell)) {
		d.closeSftpSessions(ctx, user)
	}
	return nil
}

// keyOf gives the key of a line of a keys file.
func keyOf(line string) (string, bool) {
	if k, ok := strings.CutPrefix(line, shellKeyPrefix); ok {
		return k, true
	}
	return strings.CutPrefix(line, sftpKeyPrefix)
}

// removeSftpKeys removes the SSH keys of a website user that the agent removes.
func (d *Deps) removeSftpKeys(ctx context.Context, user string) error {
	if d.Gate != nil {
		err := d.Gate.Call(ctx, opSftpRemove, userIn{User: user}, nil)
		d.syncSSH()
		return err
	}
	if err := os.Remove(filepath.Join(d.sftpKeysDir(), user+".keys")); err != nil && !os.IsNotExist(err) {
		return err
	}
	return d.SyncSftpUsers()
}

// closeSftpSessions stops the open SFTP sessions of a website user. sshd checks the keys only
// at the sign-in, so an open session continues after the keys are gone. Audit finding F05: the
// panel turns SFTP off when it suspends a customer, and the customer must not keep a session.
// An error is only in the log, because no new session can start. An SFTP image from an earlier
// version has no pkill command.
func (d *Deps) closeSftpSessions(ctx context.Context, user string) {
	uid, err := d.Host.LookupUID(user)
	if err != nil || uid < minWebsiteID {
		return
	}
	_, err = d.Run.Run(ctx, "podman", "exec", sftpContainer, "pkill", "--signal", "KILL", "--euid", strconv.Itoa(uid))
	// pkill gives status 1 when the user has no session. That is the usual result.
	var exit *exec.ExitError
	if err != nil && !(errors.As(err, &exit) && exit.ExitCode() == 1) {
		slog.Warn("SFTP: the open sessions of the website user did not stop", "user", user, "err", err)
	}
}

// SyncSftpUsers writes the user list of the SFTP container: each website user that has at
// least one SSH key in SftpKeysDir. A user with no key does not exist in the container, so it
// cannot sign in. A user whose keys have the option "pty" has the SSH shell: the list puts the
// user in the group cf-shell, and the user gets the directory of the socket of the SSH relay.
//
// Only the root helper makes the list, from the user database of the host. The SFTP container
// gives a session the UID and the GID of the list, so a list from the worker could give a
// session the rights of root on the files of all websites.
func (d *Deps) SyncSftpUsers() error {
	if d.Gate != nil {
		return d.Gate.Call(context.Background(), opSftpSync, nil, nil)
	}
	d.sftpMu.Lock()
	defer d.sftpMu.Unlock()
	entries, err := os.ReadDir(d.sftpKeysDir())
	if err != nil && !os.IsNotExist(err) {
		return err
	}
	var users []string
	shellUsers := map[string]bool{}
	for _, e := range entries {
		user, ok := strings.CutSuffix(e.Name(), ".keys")
		if !ok || !e.Type().IsRegular() || validate.UnixUser(user) != nil {
			continue
		}
		if key, shell := firstKey(filepath.Join(d.sftpKeysDir(), e.Name())); key {
			users = append(users, user)
			shellUsers[user] = shell
		}
	}
	slices.Sort(users)
	var shellNames []string
	shellIDs := map[int]int{}
	var passwd, group strings.Builder
	passwd.WriteString("# Managed by the Cloudfactory agent: the website users of the SFTP service.\n")
	group.WriteString("# Managed by the Cloudfactory agent: the website users of the SFTP service.\n")
	for _, user := range users {
		uid, err := d.Host.LookupUID(user)
		if err != nil {
			slog.Warn("SFTP: the website user does not exist", "user", user, "err", err)
			continue
		}
		gid, err := d.Host.GID(user)
		if err != nil {
			slog.Warn("SFTP: the website user does not exist", "user", user, "err", err)
			continue
		}
		if uid < minWebsiteID || gid < minWebsiteID {
			slog.Warn("SFTP: the website user has a system ID", "user", user, "uid", uid, "gid", gid)
			continue
		}
		// The home directory is in the chroot of the session (ChrootDirectory). The login
		// shell of a user with the SSH shell is the relay, which sshd starts in its chroot.
		if shellUsers[user] {
			fmt.Fprintf(&passwd, "%s:x:%d:%d:Cloudfactory website:/:/cf-ssh\n", user, uid, gid)
			shellNames = append(shellNames, user)
			shellIDs[uid] = gid
		} else {
			fmt.Fprintf(&passwd, "%s:x:%d:%d:Cloudfactory website:/app:/usr/sbin/nologin\n", user, uid, gid)
		}
		fmt.Fprintf(&group, "%s:x:%d:\n", user, gid)
	}
	if len(shellNames) > 0 {
		fmt.Fprintf(&group, "%s:x:%d:%s\n", sftpShellGroup, sftpShellGID, strings.Join(shellNames, ","))
	}
	if err := os.MkdirAll(d.sftpUsersDir(), 0o755); err != nil {
		return err
	}
	// The group file first: sshd reads the groups of a user after it finds the user.
	if _, err := host.WriteFile(filepath.Join(d.sftpUsersDir(), "group"), group.String(), 0o644); err != nil {
		return err
	}
	if _, err := host.WriteFile(filepath.Join(d.sftpUsersDir(), "passwd"), passwd.String(), 0o644); err != nil {
		return err
	}
	return d.syncSSHDirs(shellIDs)
}

// firstKey reports whether a keys file has at least one key, and whether the first key has
// the SSH shell.
func firstKey(path string) (key, shell bool) {
	f, err := os.Open(path)
	if err != nil {
		return false, false
	}
	defer f.Close()
	s := bufio.NewScanner(f)
	for s.Scan() {
		line := strings.TrimSpace(s.Text())
		if line != "" && !strings.HasPrefix(line, "#") {
			return true, strings.HasPrefix(line, shellKeyPrefix)
		}
	}
	return false, false
}

// EnsureSftp starts the SFTP container, opens its port in the firewall, and then removes the
// SFTP configuration of release 0.1 from the SSH service of the host. Each step is idempotent,
// so the agent does this at each start. If the container does not answer, the agent keeps the
// configuration of release 0.1, so that SFTP continues to operate on port 22.
func (d *Deps) EnsureSftp(ctx context.Context) error {
	if d.SftpImage == "" {
		return errors.New("SFTP: no image")
	}
	port := d.sftpPort()
	if err := validate.SftpPort(port); err != nil {
		return err
	}
	if err := d.startSftp(ctx); err != nil {
		return err
	}
	ready := d.SftpReady
	if ready == nil {
		ready = d.sshBanner
	}
	if err := d.waitSftp(ctx, ready, port); err != nil {
		return fmt.Errorf("SFTP: the container does not answer on port %d, so SFTP stays on the SSH service of the host: %w", port, err)
	}
	return d.retireHostSftp(ctx)
}

// startSftp makes the directories and the unit of the SFTP container, starts the container,
// and opens its port in the firewall. Root runs the container, so the root helper does all
// of this with its own settings: the worker gives no image and no port.
func (d *Deps) startSftp(ctx context.Context) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opSftpStart, nil, nil)
	}
	if d.SftpImage == "" {
		return errors.New("SFTP: no image")
	}
	port := d.sftpPort()
	if err := validate.SftpPort(port); err != nil {
		return err
	}
	for _, dir := range []struct {
		path string
		mode os.FileMode
	}{{d.sftpKeysDir(), 0o755}, {d.sftpUsersDir(), 0o755}, {d.sftpHostKeysDir(), 0o700}, {d.sshSocketDir(), 0o711}} {
		if err := os.MkdirAll(dir.path, dir.mode); err != nil {
			return err
		}
		if err := os.Chmod(dir.path, dir.mode); err != nil {
			return err
		}
	}
	if err := d.SyncSftpUsers(); err != nil {
		return err
	}
	// Root pulls the image into its own storage. The signature policy checks it (FR-1101).
	if _, err := d.Run.Run(ctx, "podman", "image", "exists", d.SftpImage); err != nil {
		if _, err := d.Run.Run(ctx, "podman", "pull", "--quiet", d.SftpImage); err != nil {
			return err
		}
	}
	unit := quadlet.SftpUnit(quadlet.Sftp{
		Image: d.SftpImage, Port: port, SitesDir: d.Host.SitesDir, KeysDir: d.sftpKeysDir(),
		UsersDir: d.sftpUsersDir(), HostKeysDir: d.sftpHostKeysDir(), SSHSocketDir: d.sshSocketDir(), Gvisor: d.runtime(),
	})
	changed, err := host.WriteFile(filepath.Join(d.systemUnitDir(), quadlet.SftpUnitName), unit, 0o644)
	if err != nil {
		return err
	}
	if changed {
		if _, err := d.Run.Run(ctx, "systemctl", "daemon-reload"); err != nil {
			return err
		}
		// A new image or a new port. The open sessions stop.
		if _, err := d.Run.Run(ctx, "systemctl", "restart", sftpServiceName); err != nil {
			return err
		}
	} else if _, err := d.Run.Run(ctx, "systemctl", "start", sftpServiceName); err != nil {
		return err
	}
	return d.openSftpPort(ctx, port)
}

func (d *Deps) waitSftp(ctx context.Context, ready func(context.Context, int) error, port int) error {
	timeout := d.ReadyTimeout
	if timeout == 0 {
		timeout = time.Minute
	}
	deadline := time.Now().Add(timeout)
	for {
		err := ready(ctx, port)
		if err == nil || time.Now().After(deadline) {
			return err
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(time.Second):
		}
	}
}

// sshBanner connects to the SFTP port and reads the SSH version line of the server. The agent
// uses ServiceAddress, not 127.0.0.1: pasta sends a connection from the host loopback address
// to the loopback address in the container, where gVisor does not listen (quadlet.ServiceAddress).
func (d *Deps) sshBanner(ctx context.Context, port int) error {
	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	conn, err := d.DialLocal(ctx, net.JoinHostPort(quadlet.ServiceAddress, strconv.Itoa(port)))
	if err != nil {
		return err
	}
	defer conn.Close()
	_ = conn.SetDeadline(time.Now().Add(5 * time.Second))
	line, err := bufio.NewReader(conn).ReadString('\n')
	if err != nil {
		return err
	}
	if !strings.HasPrefix(line, "SSH-2.0-") {
		return fmt.Errorf("not an SSH server: %q", strings.TrimSpace(line))
	}
	return nil
}

// openSftpPort opens the SFTP port in the firewall of the installer. A file from release 0.1
// has no rule for it: the agent adds the rule after the rule of port 22. If the port changes,
// the agent changes the rule. With no file, the administrator manages the firewall.
func (d *Deps) openSftpPort(ctx context.Context, port int) error {
	d.firewallMu.Lock()
	defer d.firewallMu.Unlock()
	path := d.firewallFile()
	b, err := os.ReadFile(path)
	if os.IsNotExist(err) {
		slog.Warn("SFTP: no Cloudfactory firewall file; open the SFTP port in your firewall", "file", path, "port", port)
		return nil
	}
	if err != nil {
		return err
	}
	next, err := setSftpRule(string(b), port)
	if err != nil {
		return fmt.Errorf("SFTP: %s: %w", path, err)
	}
	if next == string(b) {
		return nil
	}
	return d.replaceFirewall(ctx, path, next)
}

// replaceFirewall gives the firewall file of the installer a new content and loads it.
// nftables checks the new rules before they replace the file: a file with an error would
// stop the firewall at the next start of the server. The caller holds firewallMu.
func (d *Deps) replaceFirewall(ctx context.Context, path, next string) error {
	check := path + ".new"
	if _, err := host.WriteFile(check, next, 0o644); err != nil {
		return err
	}
	defer os.Remove(check)
	if _, err := d.Run.Run(ctx, "nft", "-c", "-f", check); err != nil {
		return fmt.Errorf("nftables refuses the new rules for %s: %w", path, err)
	}
	if _, err := host.WriteFile(path, next, 0o644); err != nil {
		return err
	}
	_, err := d.Run.Run(ctx, "nft", "-f", path)
	return err
}

// setSftpRule gives the firewall file with one accept rule for the SFTP port.
func setSftpRule(content string, port int) (string, error) {
	rule := fmt.Sprintf("tcp dport %d accept %s", port, sftpRuleMarker)
	lines := strings.Split(content, "\n")
	for i, l := range lines {
		if strings.Contains(l, sftpRuleMarker) {
			lines[i] = indent(l) + rule
			return strings.Join(lines, "\n"), nil
		}
	}
	for i, l := range lines {
		if strings.TrimSpace(l) == "tcp dport 22 accept" {
			lines = slices.Insert(lines, i+1, indent(l)+rule)
			return strings.Join(lines, "\n"), nil
		}
	}
	return "", errors.New("the file has no rule for port 22, so the agent cannot add the SFTP port")
}

func indent(line string) string {
	return line[:len(line)-len(strings.TrimLeft(line, " \t"))]
}

// retireHostSftp removes the SFTP configuration of release 0.1 from the SSH service of the
// host. The agent removes only the file of the installer. If an administrator changed the
// file (the first line is different), the agent keeps it.
func (d *Deps) retireHostSftp(ctx context.Context) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opSftpRetire, nil, nil)
	}
	path := d.hostSftpConfig()
	b, err := os.ReadFile(path)
	if os.IsNotExist(err) {
		return nil
	}
	if err != nil {
		return err
	}
	if !strings.HasPrefix(string(b), hostSftpHeader) {
		slog.Warn("SFTP: the SSH configuration of release 0.1 was changed; remove it yourself", "file", path)
		return nil
	}
	if err := os.Remove(path); err != nil {
		return err
	}
	// If ssh.service does not operate (for example ssh.socket on Ubuntu), it reads the new
	// configuration when it starts. A reload does not stop the open SSH sessions.
	if _, err := d.Run.Run(ctx, "systemctl", "try-reload-or-restart", "ssh.service"); err != nil {
		return fmt.Errorf("SFTP: removed %s, but the SSH service did not reload: %w", path, err)
	}
	slog.Info("SFTP: moved from the SSH service of the host to the SFTP container", "port", d.sftpPort())
	return nil
}
