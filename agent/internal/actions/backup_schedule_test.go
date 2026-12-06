package actions

import (
	"context"
	"fmt"
	"os"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// G18: the excluded paths of a website backup, and the retention of the backups that run more
// than once each day.

func TestABackupLeavesOutTheExcludedPaths(t *testing.T) {
	d, f, _ := deps(t)
	app := d.Host.AppDir("acme_x7k2")
	os.MkdirAll(app, 0o755)
	f.Rules = []execx.Rule{
		{Prefix: "/usr/local/bin/cf-agent jail --ro ", Output: `{"message_type":"summary","snapshot_id":"aa11","total_bytes_processed":1}`},
		{Prefix: "restic --repo s3:b/c --password-file  --json --retry-lock 30m forget", Output: `[{"remove":[{"id":"0011"}]}]`},
	}
	job, err := d.Backup(&agentv1.BackupRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Kind: "scheduled", Target: "s3:b/c",
		Excludes:  []string{"/wp-content/cache", "/a[1]*"},
		Retention: &agentv1.Retention{Daily: 7, Weekly: 4, Monthly: 6, Hourly: 24}})
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	var backup string
	for _, c := range f.Calls {
		if strings.HasPrefix(c, "/usr/local/bin/cf-agent jail ") {
			backup = c
		}
	}
	// restic reads each excluded path as a literal path, not as a pattern.
	if want := " --tag kind=scheduled --exclude " + app + "/wp-content/cache --exclude " + app + `/a\[1]\*`; !strings.HasSuffix(backup, want) {
		t.Errorf("backup = %q, want the end %q", backup, want)
	}
	// The hourly backups of the last 24 hours stay, and the policy of each day after them.
	if !f.Called("restic --repo s3:b/c --password-file  --json --retry-lock 30m forget --tag website=" + websiteID + ",kind=scheduled --group-by  --keep-daily 7 --keep-weekly 4 --keep-monthly 6 --keep-within-hourly 24h") {
		t.Errorf("no restic forget with the hourly backups: %v", f.Calls)
	}
}

func TestABackupRefusesExcludedPathsThatAreNotValid(t *testing.T) {
	d, f, _ := deps(t)
	os.MkdirAll(d.Host.AppDir("acme_x7k2"), 0o755)
	many := make([]string, maxBackupExcludes+1)
	for i := range many {
		many[i] = fmt.Sprintf("/cache-%d", i)
	}
	for _, excludes := range [][]string{
		{"wp-content/cache"},
		{"/"},
		{"/../etc"},
		{"/a/./b"},
		{"/a/"},
		{"/a\nb"},
		many,
	} {
		if _, err := d.Backup(&agentv1.BackupRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Kind: "manual", Target: "s3:b/c", Excludes: excludes}); err == nil {
			t.Errorf("the excluded paths %q were accepted", excludes)
		}
	}
	// A backup of the databases only has no files to leave out.
	if _, err := d.Backup(&agentv1.BackupRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Kind: "manual", Target: "s3:b/c", DatabasesOnly: true, Customer: "c1", Excludes: []string{"/cache"}}); err == nil {
		t.Error("a backup of the databases only with excluded paths was accepted")
	}
	if _, err := d.Backup(&agentv1.BackupRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Kind: "scheduled", Target: "s3:b/c", Retention: &agentv1.Retention{Hourly: -1}}); err == nil {
		t.Error("a negative number of hours was accepted")
	}
	if len(f.Calls) != 0 {
		t.Errorf("the agent ran: %q", f.Calls)
	}
}

func TestTheRootHelperAndTheExcludedPaths(t *testing.T) {
	d, f := boundary(t)
	root := rootOf(d)
	app, dumps := root.Host.AppDir("acme_x7k2"), root.dumpDir("acme_x7k2")
	backup := jailOf(root, app, dumps) + resticHead + "backup " + app + " " + dumps + " --tag " + tagOne + " --tag kind=scheduled"
	many := ""
	for i := 0; i < maxBackupExcludes; i++ {
		many += fmt.Sprintf(" --exclude %s/cache-%d", app, i)
	}
	for _, command := range []string{
		backup + " --exclude " + app + "/wp-content/cache",
		backup + " --exclude-larger-than 1073741824 --exclude " + app + "/wp-content/cache --exclude " + app + `/a\[1]`,
		backup + many,
		resticHead + "forget --tag " + tagOne + ",kind=scheduled --group-by  --keep-daily 7 --keep-weekly 4 --keep-monthly 6 --keep-within-hourly 24h",
		resticHead + "forget --tag " + tagOne + ",kind=scheduled --group-by  --keep-within-hourly 168h",
	} {
		if _, err := d.Run.Run(context.Background(), words(command)[0], words(command)[1:]...); err != nil {
			t.Errorf("%s: %v", command, err)
		}
	}
	if len(f.Calls) == 0 {
		t.Error("the fake runner got no command")
	}
	f.Calls = nil
	other := root.Host.AppDir("bolt_k3m9")
	for _, command := range []string{
		// Only paths in the directory of the website, and only --exclude.
		backup + " --exclude /etc/shadow",
		backup + " --exclude " + app,
		backup + " --exclude " + other + "/cache",
		backup + " --exclude",
		backup + " --exclude-file /etc/shadow",
		backup + " --iexclude " + app + "/cache",
		backup + " --files-from /etc/shadow",
		backup + " --exclude " + app + "/cache --exclude-larger-than 1073741824",
		backup + " --exclude-larger-than 1073741824 --exclude-larger-than 1073741824",
		backup + many + " --exclude " + app + "/one-more",
		// The number of hours of --keep-within-hourly.
		resticHead + "forget --tag " + tagOne + ",kind=scheduled --group-by  --keep-within-hourly 0h",
		resticHead + "forget --tag " + tagOne + ",kind=scheduled --group-by  --keep-within-hourly 24",
		resticHead + "forget --tag " + tagOne + ",kind=scheduled --group-by  --keep-within-hourly 7d",
		resticHead + "forget --tag " + tagOne + ",kind=scheduled --group-by  --keep-within 1y",
	} {
		if _, err := d.Run.Run(context.Background(), words(command)[0], words(command)[1:]...); err == nil {
			t.Errorf("the root helper ran %s", command)
		}
	}
	// A control character in a path.
	argv := append(words(backup), "--exclude", app+"/a\nb")
	if _, err := d.Run.Run(context.Background(), argv[0], argv[1:]...); err == nil {
		t.Error("the root helper ran a backup with a control character in an excluded path")
	}
	if len(f.Calls) != 0 {
		t.Errorf("the root helper ran: %q", f.Calls)
	}
}
