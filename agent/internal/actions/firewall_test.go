package actions

import (
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"sync"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

// installerFirewallContent runs the checks of the installer in a fake system. It gives the
// firewall file that the installer writes (firewall_rules in install/install.sh).
var installerFirewallContent = sync.OnceValues(func() (string, error) {
	script, err := os.ReadFile("../../../install/install.sh")
	if err != nil {
		return "", err
	}
	root, err := os.MkdirTemp("", "cf-installer-")
	if err != nil {
		return "", err
	}
	defer os.RemoveAll(root)
	for name, content := range map[string]string{
		// A release has these values. The checks refuse a script with no values.
		"install.sh": strings.NewReplacer(
			"__CF_VERSION__", "0.1.0",
			"__GVISOR_VERSION__", "20261019.0",
			"__CF_REGISTRY__", "ghcr.io/itbm-labs",
			"__GVISOR_SHA512_X86_64__", strings.Repeat("1", 128),
			"__GVISOR_SHA512_AARCH64__", strings.Repeat("2", 128),
			"__COSIGN_PUBLIC_KEY__", "-----BEGIN PUBLIC KEY-----",
		).Replace(string(script)),
		"etc/os-release":                   "ID=debian\nVERSION_ID=\"13\"\n",
		"proc/meminfo":                     "MemTotal:        4000000 kB\n",
		"sys/fs/cgroup/cgroup.controllers": "",
		"run/systemd/system/unit":          "",
		"bin/curl":                         "#!/bin/sh\nexit 0\n",
		"bin/hostname":                     "#!/bin/sh\necho localhost\n",
		"bin/id":                           "#!/bin/sh\necho 0\n",
		"bin/uname":                        "#!/bin/sh\necho x86_64\n",
	} {
		path := filepath.Join(root, name)
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			return "", err
		}
		if err := os.WriteFile(path, []byte(content), 0o755); err != nil {
			return "", err
		}
	}
	cmd := exec.Command("sh", filepath.Join(root, "install.sh"), "--check", "--domain", "panel.example.com", "--email", "admin@example.com")
	cmd.Env = append(os.Environ(), "CF_TEST_ROOT="+root, "CF_TEST_PRINT=firewall", "PATH="+filepath.Join(root, "bin")+":"+os.Getenv("PATH"))
	out, err := cmd.Output()
	if err != nil {
		return "", err
	}
	_, rules, _ := strings.Cut(string(out), "All checks passed.\n")
	return rules, nil
})

// installerRules gives the firewall file of the installer for a server that has the files of
// the agent in dir.
func installerRules(t *testing.T, dir string) string {
	t.Helper()
	rules, err := installerFirewallContent()
	if err != nil {
		t.Fatal(err)
	}
	const include = `include "/etc/cloudfactory/firewall/*.nft"`
	if !strings.Contains(rules, include) {
		t.Fatalf("no line %q in the firewall file of the installer:\n%s", include, rules)
	}
	return strings.Replace(rules, include, `include "`+dir+`/*.nft"`, 1)
}

// newFirewall writes the firewall file of the installer, so that the agent loads its elements.
func newFirewall(t *testing.T, d *Deps) {
	t.Helper()
	if err := os.WriteFile(d.firewallFile(), []byte(installerRules(t, d.firewallDir())), 0o644); err != nil {
		t.Fatal(err)
	}
}

// The installer makes each set that the agent fills, and nftables accepts the file with the
// elements of the agent.
func TestInstallerFirewall(t *testing.T) {
	d, _, _ := deps(t)
	if managed, err := d.installerFirewall(); managed || err != nil {
		t.Errorf("a server with no firewall file: %v, %v", managed, err)
	}
	newFirewall(t, d)
	if managed, err := d.installerFirewall(); !managed || err != nil {
		t.Errorf("the file of the installer: %v, %v", managed, err)
	}
	rules := installerRules(t, d.firewallDir())
	for name, content := range map[string]string{
		"a file of an administrator":         "table inet filter {\n}\n",
		"no set of the database access":      strings.Replace(rules, "set database_access {", "set other {", 1),
		"no map of the network members":      strings.Replace(rules, "map mesh_members {", "map other {", 1),
		"no line for the files of the agent": strings.Replace(rules, "include ", "# ", 1),
	} {
		os.WriteFile(d.firewallFile(), []byte(content), 0o644)
		if _, err := d.installerFirewall(); err == nil || !strings.Contains(err.Error(), "run the installer again") {
			t.Errorf("%s: err = %v", name, err)
		}
	}
	// nftables checks the rules, when the test runs as root on a system with nft.
	if _, err := exec.LookPath("nft"); err != nil || exec.Command("nft", "-c", "add table inet cloudfactory_test").Run() != nil {
		t.Log("nft cannot run here, so nftables did not check the rules")
		return
	}
	newFirewall(t, d)
	os.WriteFile(filepath.Join(d.firewallDir(), databaseAccessFile), []byte("flush set inet cloudfactory database_access\nadd element inet cloudfactory database_access { 20001 . 169.254.80.2 . 3306, 20001 . 169.254.80.2 . 3307 }\n"), 0o644)
	if out, err := exec.Command("nft", "-c", "-f", d.firewallFile()).CombinedOutput(); err != nil {
		t.Errorf("nft refuses the rules: %v\n%s", err, out)
	}
}

// A firewall file that is not from the installer stops the job: the firewall would not close
// the database servers. The agent does not change the file.
func TestAForeignFirewallFileStopsTheJob(t *testing.T) {
	d, f, _ := deps(t)
	users(d)
	const foreign = "table inet filter {\n}\n"
	os.WriteFile(d.firewallFile(), []byte(foreign), 0o644)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: customerWebsite()})); err == nil || !strings.Contains(err.Error(), "run the installer again") {
		t.Errorf("err = %v", err)
	}
	if b, _ := os.ReadFile(d.firewallFile()); string(b) != foreign || f.Called("nft") {
		t.Errorf("the agent changed the firewall: %q, %v", b, f.Calls)
	}
	if err := d.syncDatabaseAccess(context.Background()); err == nil {
		t.Error("the sync of the database access gives no error")
	}
}
