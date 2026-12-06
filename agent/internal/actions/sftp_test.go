package actions

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
)

// firewall01 is the input chain of the firewall file of release 0.1.
const firewall01 = `table inet cloudfactory {
  chain input {
    type filter hook input priority filter; policy drop;
    ct state established,related accept
    iif lo accept
    tcp dport 22 accept
    tcp dport { 80, 443, 8080, 8443 } accept
  }
}
`

const hostSftp01 = "# Managed by the Cloudfactory installer.\nMatch Group cf-sites\n\tChrootDirectory /srv/cloudfactory/sites/%u\n"

func sftpDeps(t *testing.T) (*Deps, *execx.Fake) {
	d, f, _ := deps(t)
	dir := t.TempDir()
	both(d, func(d *Deps) {
		d.SftpKeysDir = filepath.Join(dir, "sftp")
		d.SftpUsersDir = filepath.Join(dir, "sftp-users")
		d.SystemUnitDir = filepath.Join(dir, "systemd")
		d.FirewallFile = filepath.Join(dir, "firewall.nft")
		d.HostSftpConfig = filepath.Join(dir, "50-cloudfactory-sftp.conf")
		d.SftpImage = "ghcr.io/cloudfactory/sftp:0.2.0"
		d.Host.LookupGID = func(string) (int, error) { return 20001, nil }
	})
	d.SftpReady = func(context.Context, int) error { return nil }
	d.ReadyTimeout = time.Millisecond
	return d, f
}

// A server from release 0.1: the agent starts the container, opens port 2200 after port 22,
// and then removes the SFTP configuration from the SSH service of the host.
func TestEnsureSftpMovesSftpFromTheHost(t *testing.T) {
	d, f := sftpDeps(t)
	os.WriteFile(d.FirewallFile, []byte(firewall01), 0o644)
	os.WriteFile(d.HostSftpConfig, []byte(hostSftp01), 0o644)
	os.MkdirAll(d.SftpKeysDir, 0o755)
	os.WriteFile(filepath.Join(d.SftpKeysDir, "acme_x7k2.keys"), []byte("# Managed\nrestrict ssh-ed25519 AAAA owner\n"), 0o644)
	os.WriteFile(filepath.Join(d.SftpKeysDir, "other_ab12.keys"), []byte("# Managed\n"), 0o644)
	if got := d.SftpPortInUse(); got != 22 {
		t.Errorf("before the move, the port is %d, not 22", got)
	}
	f.Rules = []execx.Rule{{Prefix: "podman image exists", Err: errors.New("no image")}}
	if err := d.EnsureSftp(context.Background()); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		"podman pull --quiet ghcr.io/cloudfactory/sftp:0.2.0",
		"systemctl daemon-reload",
		"systemctl restart cf-sftp.service",
		"nft -f " + d.FirewallFile,
		"systemctl try-reload-or-restart ssh.service",
	} {
		if !f.Called(want) {
			t.Errorf("no call %q: %v", want, f.Calls)
		}
	}
	unit, _ := os.ReadFile(filepath.Join(d.SystemUnitDir, quadlet.SftpUnitName))
	if !strings.Contains(string(unit), "PublishPort=2200:2200\n") {
		t.Errorf("unit:\n%s", unit)
	}
	// The sockets of the SSH relay, read-only in the container.
	if fi, err := os.Stat(d.sshSocketDir()); err != nil || fi.Mode().Perm() != 0o711 || !strings.Contains(string(unit), "Volume="+d.sshSocketDir()+":/srv/cf-shell/sock:ro\n") {
		t.Errorf("the directory of the SSH sockets: %v, %v\n%s", fi, err, unit)
	}
	fw, _ := os.ReadFile(d.FirewallFile)
	if !strings.Contains(string(fw), "    tcp dport 22 accept\n    tcp dport 2200 accept # cloudfactory-sftp\n") {
		t.Errorf("firewall:\n%s", fw)
	}
	if _, err := os.Stat(d.HostSftpConfig); !os.IsNotExist(err) {
		t.Error("the SFTP configuration of the host is still there")
	}
	passwd, _ := os.ReadFile(filepath.Join(d.SftpUsersDir, "passwd"))
	if !strings.Contains(string(passwd), "acme_x7k2:x:20001:20001:") || strings.Contains(string(passwd), "other_ab12") {
		t.Errorf("only the users with a key can sign in:\n%s", passwd)
	}
	if got := d.SftpPortInUse(); got != 2200 {
		t.Errorf("after the move, the port is %d, not 2200", got)
	}

	// The second start changes nothing.
	f.Calls = nil
	if err := d.EnsureSftp(context.Background()); err != nil {
		t.Fatal(err)
	}
	if f.Called("systemctl restart") || f.Called("nft") || f.Called("systemctl try-reload-or-restart") || !f.Called("systemctl start cf-sftp.service") {
		t.Errorf("calls: %v", f.Calls)
	}

	// A new port changes the unit and the firewall rule.
	f.Calls = nil
	both(d, func(d *Deps) { d.SftpPort = 2222 })
	if err := d.EnsureSftp(context.Background()); err != nil {
		t.Fatal(err)
	}
	fw, _ = os.ReadFile(d.FirewallFile)
	if !strings.Contains(string(fw), "    tcp dport 2222 accept # cloudfactory-sftp\n") || strings.Contains(string(fw), "2200") {
		t.Errorf("firewall:\n%s", fw)
	}
	if !f.Called("systemctl restart cf-sftp.service") || !f.Called("nft -f") {
		t.Errorf("calls: %v", f.Calls)
	}
}

// If the container does not answer, SFTP stays on the SSH service of the host.
func TestEnsureSftpKeepsTheHostWhenTheContainerFails(t *testing.T) {
	d, f := sftpDeps(t)
	os.WriteFile(d.FirewallFile, []byte(firewall01), 0o644)
	os.WriteFile(d.HostSftpConfig, []byte(hostSftp01), 0o644)
	d.SftpReady = func(context.Context, int) error { return errors.New("connection refused") }
	if err := d.EnsureSftp(context.Background()); err == nil || !strings.Contains(err.Error(), "SFTP stays on the SSH service of the host") {
		t.Fatalf("err = %v", err)
	}
	if _, err := os.Stat(d.HostSftpConfig); err != nil || f.Called("systemctl try-reload-or-restart") {
		t.Errorf("the agent removed the SFTP configuration of the host: %v", f.Calls)
	}
	if d.SftpPortInUse() != 22 {
		t.Error("the panel must show port 22 while the host serves SFTP")
	}
}

// The agent keeps a file that an administrator changed, and does not touch a firewall that it
// does not know.
func TestEnsureSftpKeepsFilesOfTheAdministrator(t *testing.T) {
	d, f := sftpDeps(t)
	os.WriteFile(d.HostSftpConfig, []byte("# My own SFTP settings\n"), 0o644)
	if err := d.EnsureSftp(context.Background()); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(d.HostSftpConfig); err != nil || f.Called("nft") || f.Called("systemctl try-reload-or-restart") {
		t.Errorf("calls: %v", f.Calls)
	}
	os.WriteFile(d.FirewallFile, []byte("table inet filter {\n}\n"), 0o644)
	if err := d.EnsureSftp(context.Background()); err == nil {
		t.Error("a firewall file with no SSH rule must give an error")
	}
}

// The agent never gives a system user, for example root, to the SFTP container.
func TestSyncSftpUsersSkipsSystemUsers(t *testing.T) {
	d, _ := sftpDeps(t)
	os.MkdirAll(d.SftpKeysDir, 0o755)
	for _, u := range []string{"acme_x7k2", "other_ab12"} {
		os.WriteFile(filepath.Join(d.SftpKeysDir, u+".keys"), []byte("restrict ssh-ed25519 AAAA\n"), 0o644)
	}
	os.WriteFile(filepath.Join(d.SftpKeysDir, "root.keys"), []byte("restrict ssh-ed25519 AAAA\n"), 0o644)
	both(d, func(d *Deps) {
		d.Host.LookupUID = func(name string) (int, error) {
			if name == "other_ab12" {
				return 0, nil
			}
			return 20001, nil
		}
	})
	if err := d.SyncSftpUsers(); err != nil {
		t.Fatal(err)
	}
	passwd, _ := os.ReadFile(filepath.Join(d.SftpUsersDir, "passwd"))
	if !strings.Contains(string(passwd), "acme_x7k2:") || strings.Contains(string(passwd), "other_ab12") || strings.Contains(string(passwd), "root") {
		t.Errorf("passwd:\n%s", passwd)
	}
}

// The SSH shell (ssh.go): the keys allow a terminal, the user is in the group cf-shell of the
// SFTP container, the login shell is the relay, and the worker gets a directory for the socket
// of the relay.
func TestSetSftpGivesTheSSHShell(t *testing.T) {
	d, f := sftpDeps(t)
	ids := map[string]int{"acme_x7k2": 20001, "bolt_k3m9": 20003}
	both(d, func(d *Deps) {
		d.SSHDirOwner = 989
		d.Host.LookupUID = func(name string) (int, error) { return ids[name], nil }
		d.Host.LookupGID = func(name string) (int, error) { return ids[name] + 1, nil }
	})
	root := rootOf(d)
	const key2 = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGb9ECWmMtLzH8r1Fd1bAQJ5gN1nT3eb0v0f5c0pZzYp"
	set := func(user string, enabled, shell bool, keys ...string) {
		t.Helper()
		if err := run(t)(d.SetSftp(&agentv1.SetSftpRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: user, Enabled: enabled, Shell: shell, AuthorizedKeys: keys})); err != nil {
			t.Fatal(err)
		}
	}
	read := func(path string) string {
		b, _ := os.ReadFile(path)
		return string(b)
	}
	kills := func(uid string) int {
		return strings.Count(strings.Join(f.Calls, "\n"), "podman exec cf-sftp pkill --signal KILL --euid "+uid)
	}
	socketDir := func(uid string) (os.FileInfo, error) { return os.Lstat(filepath.Join(root.sshSocketDir(), uid)) }

	set("acme_x7k2", true, true, sshKey, key2)
	keys, passwd, group := read(filepath.Join(d.SftpKeysDir, "acme_x7k2.keys")), read(filepath.Join(d.SftpUsersDir, "passwd")), read(filepath.Join(d.SftpUsersDir, "group"))
	if !strings.HasSuffix(keys, "\nrestrict,pty "+sshKey+"\nrestrict,pty "+key2+"\n") {
		t.Errorf("keys:\n%s", keys)
	}
	if !strings.Contains(passwd, "\nacme_x7k2:x:20001:20002:Cloudfactory website:/:/cf-ssh\n") || !strings.Contains(group, "\nacme_x7k2:x:20002:\n") || !strings.HasSuffix(group, "\ncf-shell:x:60000:acme_x7k2\n") {
		t.Errorf("passwd:\n%s\ngroup:\n%s", passwd, group)
	}
	// Only the worker and the group of the website user can open the directory. Each user can
	// pass through the directory above it, but no user can list it.
	fi, err := socketDir("20001")
	if err != nil || !fi.IsDir() || fi.Mode().Perm() != 0o750 {
		t.Fatalf("the directory of the socket: %v, %v", fi, err)
	}
	if st := fi.Sys().(*syscall.Stat_t); os.Geteuid() == 0 && (st.Uid != 989 || st.Gid != 20002) {
		t.Errorf("the owner of the directory is %d:%d", st.Uid, st.Gid)
	}
	if fi, err := os.Stat(root.sshSocketDir()); err != nil || fi.Mode().Perm() != 0o711 {
		t.Errorf("the directory of the sockets: %v, %v", fi, err)
	}
	if kills("20001") != 0 {
		t.Errorf("the shell stopped the sessions: %q", f.Calls)
	}

	// The members of cf-shell are in order.
	set("bolt_k3m9", true, true, key2)
	if group := read(filepath.Join(d.SftpUsersDir, "group")); !strings.HasSuffix(group, "\ncf-shell:x:60000:acme_x7k2,bolt_k3m9\n") {
		t.Errorf("group:\n%s", group)
	}
	// The same keys: the sessions continue.
	set("acme_x7k2", true, true, sshKey, key2)
	if kills("20001") != 0 {
		t.Errorf("the same keys stopped the sessions: %q", f.Calls)
	}
	// A key goes: the sessions of the user stop, also with the prefix of the shell (G5-12).
	set("acme_x7k2", true, true, sshKey)
	if kills("20001") != 1 {
		t.Errorf("a key went, and the sessions did not stop: %q", f.Calls)
	}
	// The shell goes: the sessions of the relay stop, and the user has only SFTP again.
	set("acme_x7k2", true, false, sshKey)
	keys, passwd, group = read(filepath.Join(d.SftpKeysDir, "acme_x7k2.keys")), read(filepath.Join(d.SftpUsersDir, "passwd")), read(filepath.Join(d.SftpUsersDir, "group"))
	if kills("20001") != 2 || !strings.HasSuffix(keys, "\nrestrict "+sshKey+"\n") {
		t.Errorf("keys:\n%s\ncalls: %q", keys, f.Calls)
	}
	if !strings.Contains(passwd, "\nacme_x7k2:x:20001:20002:Cloudfactory website:/app:/usr/sbin/nologin\n") || !strings.HasSuffix(group, "\ncf-shell:x:60000:bolt_k3m9\n") {
		t.Errorf("passwd:\n%s\ngroup:\n%s", passwd, group)
	}
	if _, err := socketDir("20001"); !os.IsNotExist(err) {
		t.Errorf("the directory of the socket is still there: %v", err)
	}
	if _, err := socketDir("20003"); err != nil {
		t.Errorf("the directory of the other user: %v", err)
	}
	// A key of a user with only SFTP goes.
	set("acme_x7k2", true, false, key2)
	if kills("20001") != 3 {
		t.Errorf("a key went, and the sessions did not stop: %q", f.Calls)
	}
	// The shell has no effect with SFTP off.
	set("bolt_k3m9", false, true, key2)
	keys, group = read(filepath.Join(d.SftpKeysDir, "bolt_k3m9.keys")), read(filepath.Join(d.SftpUsersDir, "group"))
	if strings.Contains(keys, "ssh-ed25519") || strings.Contains(group, "cf-shell") || kills("20003") != 1 {
		t.Errorf("keys:\n%s\ngroup:\n%s\ncalls: %q", keys, group, f.Calls)
	}
	if _, err := socketDir("20003"); !os.IsNotExist(err) {
		t.Errorf("the directory of the socket is still there: %v", err)
	}
}

// The root helper removes only the directories of the users that lost the shell.
func TestSyncSSHDirsRemovesOnlyTheDirectoriesOfUsers(t *testing.T) {
	d, _, _ := direct(t)
	dir := d.sshSocketDir()
	for _, sub := range []string{"20001", "20002", "notes", "020005"} {
		if err := os.MkdirAll(filepath.Join(dir, sub), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	os.WriteFile(filepath.Join(dir, "20001", "ssh.sock"), nil, 0o644)
	os.WriteFile(filepath.Join(dir, "20004"), nil, 0o644)
	// A link with the name of a UID: the helper does not follow it.
	target := t.TempDir()
	os.WriteFile(filepath.Join(target, "keep"), nil, 0o644)
	os.Symlink(target, filepath.Join(dir, "20006"))
	os.Chmod(dir, 0o755)
	if err := d.syncSSHDirs(map[int]int{20001: 20001, 20003: 20003}); err != nil {
		t.Fatal(err)
	}
	for path, want := range map[string]bool{"20001/ssh.sock": true, "20002": false, "20003": true, "20004": true, "20006": true, "notes": true, "020005": true} {
		if _, err := os.Lstat(filepath.Join(dir, path)); (err == nil) != want {
			t.Errorf("%s: %v", path, err)
		}
	}
	for _, uid := range []string{"20001", "20003"} {
		if fi, err := os.Lstat(filepath.Join(dir, uid)); err != nil || !fi.IsDir() || fi.Mode().Perm() != 0o750 {
			t.Errorf("%s: %v, %v", uid, fi, err)
		}
	}
	if _, err := os.Stat(filepath.Join(target, "keep")); err != nil {
		t.Errorf("the target of the link: %v", err)
	}
	if fi, err := os.Stat(dir); err != nil || fi.Mode().Perm() != 0o711 {
		t.Errorf("the directory of the sockets: %v, %v", fi, err)
	}
	// A file in the place of the directory of a user is an error.
	if err := d.syncSSHDirs(map[int]int{20004: 20004}); err == nil {
		t.Error("no error for a file")
	}
}

func TestSetSftpRule(t *testing.T) {
	got, err := setSftpRule(firewall01, 2200)
	if err != nil || !strings.Contains(got, "\n    tcp dport 2200 accept # cloudfactory-sftp\n    tcp dport { 80") {
		t.Fatalf("%v\n%s", err, got)
	}
	again, _ := setSftpRule(got, 2200)
	if again != got {
		t.Errorf("the second change is different:\n%s", again)
	}
	if _, err := setSftpRule("table inet x {}\n", 2200); err == nil {
		t.Error("no error for a file with no SSH rule")
	}
}
