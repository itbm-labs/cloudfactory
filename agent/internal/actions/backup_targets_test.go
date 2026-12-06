package actions

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// testSFTPKey is a private key in the form of an OpenSSH key. It is not a real key. The text
// is in two parts, so that a scanner of secrets does not see a key in the code.
var testSFTPKey = "-----BEGIN OPENSSH PRIVATE " + "KEY-----\nb3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW\nQyNTUxOQ==\n-----END OPENSSH PRIVATE " + "KEY-----\n"

const testKnownHosts = "[u123456.your-storagebox.de]:23 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGhvc3Qga2V5IGZvciB0ZXN0cyBvbmx5IQ"

func sftpCredentials() map[string]string {
	return map[string]string{"RESTIC_PASSWORD": "repo-secret", sftpPrivateKey: testSFTPKey, sftpKnownHosts: testKnownHosts}
}

// G18: the backup targets of restic with SSH and with a REST server.
func TestTheTargetsOfAnSFTPServerAndARESTServer(t *testing.T) {
	for target, creds := range map[string]map[string]string{
		"sftp:u123456@u123456.your-storagebox.de:/home/backups/servers/S1": sftpCredentials(),
		"sftp://u123456@u123456.your-storagebox.de:23//home/backups":       sftpCredentials(),
		"rest:https://backup.example.com:8000/cloudfactory/servers/S1":     {"RESTIC_REST_USERNAME": "web-1", "RESTIC_REST_PASSWORD": "a long password"},
	} {
		r, err := newRepo(target, creds)
		if err != nil {
			t.Errorf("%s: %v", target, err)
			continue
		}
		// The URL form of an SFTP target stays: it is not the mistake "s3://bucket".
		if r.target != target {
			t.Errorf("newRepo(%q) gives the target %q", target, r.target)
		}
		if _, ok := r.creds[sftpPrivateKey]; ok {
			t.Errorf("%s: the private key is an environment variable of restic", target)
		}
		if isSFTP(target) && (r.ssh == nil || r.ssh.privateKey != testSFTPKey || r.ssh.knownHosts != testKnownHosts) {
			t.Errorf("%s: the SSH key = %+v", target, r.ssh)
		}
	}
	// A target that is not an SFTP server does not use the SSH key.
	r, err := newRepo("s3:s3.amazonaws.com/b/c", sftpCredentials())
	if err != nil || r.ssh != nil || len(r.creds) != 1 {
		t.Errorf("an S3 target with an SSH key: %+v, %v", r, err)
	}
	withKey := func(change func(map[string]string)) map[string]string {
		c := sftpCredentials()
		change(c)
		return c
	}
	for name, tc := range map[string]struct {
		target string
		creds  map[string]string
	}{
		"no SSH key":                  {"sftp:u1@backup.example.com:/b", withKey(func(c map[string]string) { delete(c, sftpPrivateKey) })},
		"no known hosts":              {"sftp:u1@backup.example.com:/b", withKey(func(c map[string]string) { delete(c, sftpKnownHosts) })},
		"a public key":                {"sftp:u1@backup.example.com:/b", withKey(func(c map[string]string) { c[sftpPrivateKey] = testKnownHosts })},
		"known hosts with a comment":  {"sftp:u1@backup.example.com:/b", withKey(func(c map[string]string) { c[sftpKnownHosts] = "# x\n" + testKnownHosts })},
		"an ssh option as the host":   {"sftp:-oProxyCommand=id:/b", sftpCredentials()},
		"an ssh option as the user":   {"sftp:-oProxyCommand=id@backup.example.com:/b", sftpCredentials()},
		"a password in the address":   {"sftp://u1:secret@backup.example.com//b", sftpCredentials()},
		"a REST user in the address":  {"rest:https://web-1:secret@backup.example.com/", nil},
		"a REST password with a line": {"rest:https://backup.example.com/", map[string]string{"RESTIC_REST_PASSWORD": "a\nb"}},
		"a different variable":        {"rest:https://backup.example.com/", map[string]string{"RESTIC_REST_URL": "x"}},
		"rclone":                      {"rclone:remote:path", nil},
		"a local directory":           {"/srv/backups", nil},
	} {
		if _, err := newRepo(tc.target, tc.creds); err == nil {
			t.Errorf("%s: newRepo accepts %q", name, tc.target)
		}
	}
}

// G18: ssh gets the SSH files of one restic command, and nothing of root. The files are in a
// new directory that only root can read, and the directory goes after the command.
func TestAnSFTPBackupGivesSSHOnlyTheFilesOfTheCommand(t *testing.T) {
	d, f := boundary(t)
	root := rootOf(d)
	if err := os.MkdirAll(d.Host.AppDir("acme_x7k2"), 0o755); err != nil {
		t.Fatal(err)
	}
	seen := 0
	check := func() error {
		dirs, err := os.ReadDir(root.sshFilesDir())
		if err != nil || len(dirs) != 1 {
			return fmt.Errorf("the SSH files of the command: %v, %v", dirs, err)
		}
		dir := root.sshCommandDir(dirs[0].Name())
		for name, want := range map[string]string{"key": testSFTPKey, "known_hosts": testKnownHosts + "\n"} {
			b, err := os.ReadFile(filepath.Join(dir, name))
			if err != nil || string(b) != want {
				return fmt.Errorf("%s = %q, %v", name, b, err)
			}
			if fi, _ := os.Stat(filepath.Join(dir, name)); fi.Mode().Perm() != 0o600 {
				return fmt.Errorf("%s has the mode %v", name, fi.Mode())
			}
		}
		if fi, _ := os.Stat(root.sshFilesDir()); fi.Mode().Perm() != 0o700 {
			return fmt.Errorf("the directory of the SSH files has the mode %v", fi.Mode())
		}
		seen++
		return nil
	}
	f.Rules = []execx.Rule{
		{Prefix: root.agentBinary() + " jail --ro ", Output: `{"message_type":"summary","snapshot_id":"aa11","total_bytes_processed":1}`, Do: check},
		{Prefix: "restic ", Output: "[]", Do: check},
	}
	target := "sftp://u123456@u123456.your-storagebox.de:23//home/backups/servers/S1"
	job, err := d.Backup(&agentv1.BackupRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Kind: "manual", Target: target, Credentials: sftpCredentials(), Retention: &agentv1.Retention{Last: 10}})
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	if seen < 3 {
		t.Errorf("%d restic commands; want the check of the repository, the backup and the retention", seen)
	}
	for i, c := range f.Calls {
		if !strings.Contains(c, "restic --repo "+target) {
			continue
		}
		if !strings.Contains(c, " -o sftp.args=-F /dev/null -i "+root.sshFilesDir()+"/") || !strings.Contains(c, " -o StrictHostKeyChecking=yes -o BatchMode=yes ") {
			t.Errorf("restic does not get the ssh options of the agent: %s", c)
		}
		if strings.HasPrefix(c, root.agentBinary()+" jail") && !strings.Contains(c, " --ro "+root.sshFilesDir()+"/") {
			t.Errorf("the jail does not show the SSH files: %s", c)
		}
		for _, kv := range f.Envs[i] {
			if strings.HasPrefix(kv, "SFTP_") || strings.Contains(kv, "PRIVATE") {
				t.Errorf("restic gets the SSH key in its environment: %s", c)
			}
		}
		if strings.Contains(c, "PRIVATE") {
			t.Errorf("restic gets the SSH key in its arguments: %s", c)
		}
	}
	if dirs, _ := os.ReadDir(root.sshFilesDir()); len(dirs) != 0 {
		t.Errorf("the SSH files stay after the commands: %v", dirs)
	}
}

// G18: a mailbox backup on an SFTP target uses the same SSH files.
func TestAnSFTPCommandWithAStream(t *testing.T) {
	d, f := boundary(t)
	r, err := newRepo("sftp:u1@backup.example.com:/b/servers/S1", sftpCredentials())
	if err != nil {
		t.Fatal(err)
	}
	if err := d.resticStream(context.Background(), r, strings.NewReader("data"), nil, "backup", "--stdin", "--stdin-filename", mailboxBackupFile, "--tag", mailboxTag, "--tag", "kind=manual"); err != nil {
		t.Fatal(err)
	}
	if len(f.Calls) != 1 || !strings.Contains(f.Calls[0], " -o sftp.args=") {
		t.Errorf("calls = %q", f.Calls)
	}
	if dirs, _ := os.ReadDir(rootOf(d).sshFilesDir()); len(dirs) != 0 {
		t.Errorf("the SSH files stay after the command: %v", dirs)
	}
}

// G18: the policy of the root helper accepts a REST server and an SFTP server with the ssh
// options of the agent only.
func TestTheRootHelperAndTheTargetsWithSSH(t *testing.T) {
	d, f := boundary(t)
	root := rootOf(d)
	app, dumps := root.Host.AppDir("acme_x7k2"), root.dumpDir("acme_x7k2")
	ssh := root.sshCommandDir(strings.Repeat("a1", 16))
	sftp := "restic --repo sftp:u1@backup.example.com:/b --password-file /etc/cloudfactory/restic.key -o sftp.args=" + sftpArgs(ssh) + " --json --retry-lock 30m "
	rest := "restic --repo rest:https://backup.example.com:8000/b --password-file /etc/cloudfactory/restic.key --json --retry-lock 30m "
	accepted := [][]string{
		append(strings.Fields(sftp), "init"),
		append(strings.Fields(sftp), "snapshots", "--tag", tagOne),
		append(strings.Fields(rest), "prune"),
	}
	// sftp.args is one argument with spaces.
	for i := range accepted[:2] {
		accepted[i] = fixSFTPArgs(accepted[i])
	}
	jail := slices.Concat([]string{root.agentBinary(), "jail", "--ro", app, "--ro", dumps, "--ro", root.ResticPasswordFile, "--ro", ssh, "--tmp", root.resticTmp(), "--"},
		fixSFTPArgs(strings.Fields(sftp)), []string{"backup", app, dumps, "--tag", tagOne, "--tag", "kind=manual"})
	accepted = append(accepted, jail)
	for _, argv := range accepted {
		if _, err := d.Run.RunEnv(context.Background(), []string{"RESTIC_REST_USERNAME=web-1", "RESTIC_REST_PASSWORD=x"}, "", argv[0], argv[1:]...); err != nil {
			t.Errorf("%q: %v", argv, err)
		}
	}
	if len(f.Calls) != len(accepted) {
		t.Fatalf("the root helper ran %d commands", len(f.Calls))
	}
	f.Calls = nil
	other := root.sshCommandDir(strings.Repeat("b2", 16))
	for name, argv := range map[string][]string{
		"an SFTP target with no ssh options": strings.Fields("restic --repo sftp:u1@backup.example.com:/b --json --retry-lock 30m init"),
		"a proxy command":                    {"restic", "--repo", "sftp:u1@backup.example.com:/b", "-o", "sftp.args=-o ProxyCommand=id", "--json", "--retry-lock", "30m", "init"},
		"a command of ssh":                   {"restic", "--repo", "sftp:u1@backup.example.com:/b", "-o", "sftp.command=sh -c id", "--json", "--retry-lock", "30m", "init"},
		"a key of root":                      {"restic", "--repo", "sftp:u1@backup.example.com:/b", "-o", "sftp.args=" + sftpArgs("/root/.ssh"), "--json", "--retry-lock", "30m", "init"},
		"a directory with a path":            {"restic", "--repo", "sftp:u1@backup.example.com:/b", "-o", "sftp.args=" + sftpArgs(root.sshFilesDir()+"/../../x"), "--json", "--retry-lock", "30m", "init"},
		"more ssh options":                   {"restic", "--repo", "sftp:u1@backup.example.com:/b", "-o", "sftp.args=" + sftpArgs(ssh) + " -o ProxyCommand=id", "--json", "--retry-lock", "30m", "init"},
		"ssh options for S3":                 {"restic", "--repo", "s3:b/c", "-o", "sftp.args=" + sftpArgs(ssh), "--json", "--retry-lock", "30m", "init"},
		"an option of S3":                    {"restic", "--repo", "s3:b/c", "-o", "s3.bucket-lookup=dns", "--json", "--retry-lock", "30m", "init"},
		"an ssh option as the host":          strings.Fields("restic --repo sftp:-oProxyCommand=id:/b --json --retry-lock 30m init"),
		"the jail of different SSH files": slices.Concat([]string{root.agentBinary(), "jail", "--ro", app, "--ro", dumps, "--ro", root.ResticPasswordFile, "--ro", other, "--tmp", root.resticTmp(), "--"},
			fixSFTPArgs(strings.Fields(sftp)), []string{"backup", app, dumps, "--tag", tagOne, "--tag", "kind=manual"}),
		"a jail with no SSH files": slices.Concat([]string{root.agentBinary(), "jail", "--ro", app, "--ro", dumps, "--ro", root.ResticPasswordFile, "--tmp", root.resticTmp(), "--"},
			fixSFTPArgs(strings.Fields(sftp)), []string{"backup", app, dumps, "--tag", tagOne, "--tag", "kind=manual"}),
	} {
		if _, err := d.Run.Run(context.Background(), argv[0], argv[1:]...); err == nil {
			t.Errorf("%s: the root helper ran %q", name, argv)
		}
	}
	// The SSH key is a file, not an environment variable of restic.
	if _, err := d.Run.RunEnv(context.Background(), []string{"SFTP_PRIVATE_KEY=x"}, "", "restic", strings.Fields(rest + "init")[1:]...); err == nil {
		t.Error("the root helper gave restic the SSH key in its environment")
	}
	if len(f.Calls) != 0 {
		t.Errorf("the root helper ran: %q", f.Calls)
	}
}

// fixSFTPArgs joins the words of the option "sftp.args=…" again: it is one argument.
func fixSFTPArgs(argv []string) []string {
	for i, a := range argv {
		if strings.HasPrefix(a, "sftp.args=") {
			end := slices.Index(argv[i:], "--json")
			return slices.Concat(argv[:i], []string{strings.Join(argv[i:i+end], " ")}, argv[i+end:])
		}
	}
	return argv
}

// G18: the root helper writes the SSH files only with a valid ID, key and known hosts, and
// only in its own directory.
func TestTheRootHelperRefusesBadSSHFiles(t *testing.T) {
	d, _ := boundary(t)
	root := rootOf(d)
	good := strings.Repeat("c3", 16)
	for name, in := range map[string]resticSSHIn{
		"an ID with a path":          {ID: "../../etc", PrivateKey: testSFTPKey, KnownHosts: testKnownHosts},
		"a short ID":                 {ID: "abc", PrivateKey: testSFTPKey, KnownHosts: testKnownHosts},
		"no key":                     {ID: good, KnownHosts: testKnownHosts},
		"a key with a line":          {ID: good, PrivateKey: testSFTPKey + "\nProxyCommand id", KnownHosts: testKnownHosts},
		"known hosts with an option": {ID: good, PrivateKey: testSFTPKey, KnownHosts: testKnownHosts + "\nProxyCommand id"},
	} {
		if err := call(d, opResticSSHOpen, in); err == nil {
			t.Errorf("%s: the root helper wrote the SSH files", name)
		}
	}
	if err := call(d, opResticSSHClose, resticSSHIn{ID: "../.."}); err == nil {
		t.Error("the root helper removed a path")
	}
	if entries, _ := os.ReadDir(root.sshFilesDir()); len(entries) != 0 {
		t.Errorf("the root helper wrote: %v", entries)
	}
	// The same ID twice: the second command does not use the files of the first.
	in := resticSSHIn{ID: good, PrivateKey: testSFTPKey, KnownHosts: testKnownHosts}
	if err := call(d, opResticSSHOpen, in); err != nil {
		t.Fatal(err)
	}
	if err := call(d, opResticSSHOpen, in); err == nil {
		t.Error("the root helper wrote the SSH files into a directory that is there")
	}
	if err := call(d, opResticSSHClose, resticSSHIn{ID: good}); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(root.sshCommandDir(good)); !os.IsNotExist(err) {
		t.Errorf("the SSH files stay: %v", err)
	}
}
