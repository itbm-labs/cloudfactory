package actions

import (
	"context"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"google.golang.org/protobuf/proto"
)

// The tests of the publish of a staging copy to its live site (FR-205, FR-206).

const (
	// copyID is the staging copy of the live site websiteID.
	copyID = "01JBQ3Z5K8N6T4W2X9Y7R5P3M8"
	// wpCopyCmd is the start of a WP-CLI command in the staging copy.
	wpCopyCmd = asCopy + "env XDG_RUNTIME_DIR=/run/user/20001 timeout -k 10 930 podman exec " +
		"--workdir /app/public --env HOME=/tmp cf-staging_ab12 timeout -k 10 900 wp --path=/app/public "
)

// withStagingCopy gives a live WordPress site and its staging copy, two websites of one
// customer.
func withStagingCopy(t *testing.T) (*Deps, *execx.Fake) {
	t.Helper()
	return withCopyOf(t, customerID)
}

// withCopyOf gives a live WordPress site and a copy of the customer with the ID customer.
func withCopyOf(t *testing.T, customer string) (*Deps, *execx.Fake) {
	t.Helper()
	d, f := withWordPress(t)
	customerServers(t, d, "mariadb")
	w := website(siteImage)
	w.Id, w.UnixUser = copyID, "staging_ab12"
	w.Domains = []*agentv1.Domain{{Name: "staging.acme.example", Kind: "primary"}}
	w.DatabaseInstance = customer
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: w})); err != nil {
		t.Fatal(err)
	}
	f.Calls, f.Inputs = nil, nil
	f.Rules = append([]execx.Rule{
		{Prefix: wpCmd + "option get home", Output: "https://acme.example\n"},
		{Prefix: wpCmd + "option get blog_public", Output: "1\n"},
		{Prefix: wpCopyCmd + "option get home", Output: "https://staging.acme.example\n"},
		{Prefix: wpCopyCmd + "option get siteurl", Output: "https://staging.acme.example/wp\n"},
	}, f.Rules...)
	return d, f
}

// callIndexAfter gives the index of the first call after the index from that starts with prefix.
func callIndexAfter(calls []string, prefix string, from int) int {
	if from < 0 {
		return -1
	}
	if i := callIndex(calls[from+1:], prefix); i >= 0 {
		return from + 1 + i
	}
	return -1
}

func publishRequest() *agentv1.PublishStagingCopyRequest {
	return &agentv1.PublishStagingCopyRequest{JobId: jobID2, WebsiteId: websiteID, CopyId: copyID, Files: true, Uploads: true,
		Database:     &agentv1.DatabaseRef{Engine: "mariadb", Name: "acme_x7k2_wp", DatabaseServer: mariaServerID},
		CopyDatabase: &agentv1.DatabaseRef{Engine: "mariadb", Name: "staging_ab12_wp", DatabaseServer: mariaServerID},
		Url:          "https://acme.example", FromUrls: []string{"https://staging.acme.example", "https://acme-ab12.cf-sites.example"},
		HealthCheck: &agentv1.HealthCheck{}}
}

func TestPublishStagingCopyReplacesTheLiveSite(t *testing.T) {
	d, f := withStagingCopy(t)
	job, err := d.PublishStagingCopy(publishRequest())
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	if got := strings.Join(names, "|"); got != "Check the sites|Save a restore point|Prepare the copy|Publish the copy|Health check" {
		t.Errorf("steps = %s", got)
	}
	if !job.Long || job.Key != websiteID {
		t.Errorf("long = %v, key = %q", job.Long, job.Key)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	home, dir := d.Host.Home("acme_x7k2"), d.Host.Home("acme_x7k2")+"/"+wpPublishDir
	write := " | " + asSite + `sh -c umask 077 && cat > "$1" sh ` + dir
	restore := callIndex(f.Calls, asSite+"sh -c set -e\numask 077")
	files := callIndex(f.Calls, asCopy+"tar -C "+d.Host.AppDir("staging_ab12")+"/public --anchored --exclude=./wp-config.php --exclude=./.maintenance --exclude=./wp-content/uploads ")
	dump := callIndex(f.Calls, podmanOf(mariaServerKey)+"exec cf-mariadb-"+mariaServerKey+" mariadb-dump --user=root --single-transaction --routines --events staging_ab12_wp"+write+"/database.sql")
	mark := callIndex(f.Calls, asSite+`sh -c umask 077 && cat > "$1" sh `+dir+"/started")
	replace := callIndex(f.Calls, asSite+"sh -c "+replaceFilesScript+" sh "+dir+" "+d.Host.AppDir("acme_x7k2")+"/public /wp-config.php uploads cache ")
	uploads := callIndex(f.Calls, asCopy+"tar -C "+d.Host.AppDir("staging_ab12")+"/public/wp-content/uploads -cf - . | "+asSite+"tar -C "+d.Host.AppDir("acme_x7k2")+"/public/wp-content/uploads -xf -")
	load := callIndex(f.Calls, asSite+"cat -- "+dir+"/database.sql")
	address := callIndex(f.Calls, wpReplaceCmd+"search-replace")
	public := callIndex(f.Calls, wpCmd+"option update blog_public 1"+wpFlags)
	signIn := callIndex(f.Calls, wpCmd+"option delete cloudfactory_sign_in"+wpFlags)
	health := callIndex(f.Calls, wpCmd+"eval")
	removed := callIndex(f.Calls, asSite+"rm -rf -- "+dir)
	if restore < 0 || files < restore || dump < files || mark < dump || replace < mark || uploads < replace || load < uploads ||
		address < load || public < address || signIn < public || health < signIn || removed < health {
		t.Errorf("order: restore %d, files %d, dump %d, mark %d, replace %d, uploads %d, load %d, address %d, public %d, sign-in %d, health %d, removed %d\n%s",
			restore, files, dump, mark, replace, uploads, load, address, public, signIn, health, removed, strings.Join(f.Calls, "\n"))
	}
	// The object cache has the options from before the publish: a flush runs between the
	// replace and the update of blog_public, so that the update sees the value of the copy.
	if flush := callIndexAfter(f.Calls, wpCmd+"cache flush"+wpFlags, address); flush < 0 || flush > public {
		t.Errorf("flush %d, address %d, public %d", flush, address, public)
	}
	if !strings.Contains(f.Calls[files], write+"/files.tar.gz") {
		t.Errorf("files call = %q", f.Calls[files])
	}
	if _, in := called(f, asSite+`sh -c umask 077 && cat > "$1" sh `+dir+"/started"); in != jobID2+"\n" {
		t.Errorf("mark = %q", in)
	}
	// The plain replace gives back the addresses that the staging copy changed. The longest
	// host goes first, and the host of the live site is not a host to replace.
	opts := " --all-tables-with-prefix --skip-columns=guid --report-changed-only" + wpFlags
	want := []string{
		"//acme-ab12.cf-sites.example //acme.example" + opts, `\/\/acme-ab12.cf-sites.example \/\/acme.example` + opts,
		"//staging.acme.example //acme.example" + opts, `\/\/staging.acme.example \/\/acme.example` + opts,
	}
	if got := replaces(f.Calls); strings.Join(got, "\n") != strings.Join(want, "\n") {
		t.Errorf("search-replace:\n%s\nwant:\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
	if strings.Contains(strings.Join(f.Calls, "\n"), home+"/.cf-wordpress/database.sql") {
		t.Error("the agent put back the restore point after a publish that succeeded")
	}
	r := job.Result()
	if r["before"].(map[string]any)["version"] != "6.8.1" || r["wordpress"].(map[string]any)["version"] != "6.8.1" {
		t.Errorf("result = %v", r)
	}
}

// The live site keeps its address, also when the panel knows a different one.
func TestPublishStagingCopyKeepsTheAddressOfTheLiveSite(t *testing.T) {
	d, f := withStagingCopy(t)
	f.Rules = append([]execx.Rule{
		{Prefix: wpCmd + "option get home", Output: "https://www.acme.example\n"},
		{Prefix: wpCmd + "option get blog_public", Output: "0\n"},
	}, f.Rules...)
	req := publishRequest()
	req.FromUrls = nil
	if err := run(t)(d.PublishStagingCopy(req)); err != nil {
		t.Fatal(err)
	}
	opts := " --all-tables-with-prefix --skip-columns=guid --report-changed-only" + wpFlags
	if got := replaces(f.Calls); len(got) != 2 || got[0] != "//staging.acme.example //www.acme.example"+opts {
		t.Errorf("search-replace: %v", got)
	}
	if !f.Called(wpCmd + "option update blog_public 0" + wpFlags) {
		t.Error("the live site did not keep its value of blog_public")
	}
}

func TestPublishStagingCopyWithOnlyTheFiles(t *testing.T) {
	d, f := withStagingCopy(t)
	req := publishRequest()
	req.Uploads, req.CopyDatabase = false, nil
	if err := run(t)(d.PublishStagingCopy(req)); err != nil {
		t.Fatal(err)
	}
	for _, c := range []string{podmanOf(mariaServerKey) + "exec cf-mariadb-" + mariaServerKey + " mariadb-dump --user=root --single-transaction --routines --events staging_ab12_wp",
		asCopy + "tar -C " + d.Host.AppDir("staging_ab12") + "/public/wp-content/uploads", wpReplaceCmd + "search-replace", wpCmd + "option update blog_public",
		wpCopyCmd + "option get"} {
		if f.Called(c) {
			t.Errorf("a publish of the files ran %q", c)
		}
	}
	if !f.Called(asSite + "sh -c " + replaceFilesScript) {
		t.Error("the agent did not publish the files")
	}
	// The restore point has the database of the live site.
	if !f.Called(podmanOf(mariaServerKey) + "exec cf-mariadb-" + mariaServerKey + " mariadb-dump --user=root --single-transaction --routines --events acme_x7k2_wp") {
		t.Error("the restore point has no database")
	}
}

func TestPublishStagingCopyWithOnlyTheDatabase(t *testing.T) {
	d, f := withStagingCopy(t)
	req := publishRequest()
	req.Files, req.Uploads = false, false
	if err := run(t)(d.PublishStagingCopy(req)); err != nil {
		t.Fatal(err)
	}
	if f.Called(asCopy+"tar ") || f.Called(asSite+"sh -c "+replaceFilesScript) {
		t.Errorf("a publish of the database changed the files: %v", f.Calls)
	}
	if !f.Called(asSite+"cat -- "+d.Host.Home("acme_x7k2")+"/"+wpPublishDir+"/database.sql") || len(replaces(f.Calls)) == 0 {
		t.Error("the agent did not publish the database")
	}
}

func TestPublishStagingCopyPutsBackTheRestorePointWhenTheSiteFails(t *testing.T) {
	d, f := withStagingCopy(t)
	f.Rules = append([]execx.Rule{{Prefix: asSite + "sh -c [ -f \"$1/files.tar.gz\" ]", Output: "files\ndatabase\n"}}, f.Rules...)
	d.Health = func(context.Context, int, string) (int, error) { return 500, nil }
	req := publishRequest()
	req.HealthCheck = &agentv1.HealthCheck{Seconds: 1}
	err := run(t)(d.PublishStagingCopy(req))
	if err == nil || !strings.Contains(err.Error(), "the health check failed after the publish: 1 of 1 checks failed, last error: status 500") ||
		!strings.Contains(err.Error(), "the agent put back the restore point") {
		t.Fatalf("err = %v", err)
	}
	home := d.Host.Home("acme_x7k2")
	put := callIndex(f.Calls, asSite+"sh -c "+replaceFilesScript+" sh "+home+"/.cf-wordpress ")
	load := callIndex(f.Calls, asSite+"cat -- "+home+"/.cf-wordpress/database.sql")
	removed := callIndex(f.Calls, asSite+"rm -rf -- "+home+"/"+wpPublishDir)
	if put < 0 || load < put || removed < load {
		t.Errorf("put back %d, load %d, removed %d\n%s", put, load, removed, strings.Join(f.Calls, "\n"))
	}
}

func TestPublishStagingCopyPutsBackTheRestorePointWhenTheDatabaseFails(t *testing.T) {
	d, f := withStagingCopy(t)
	home := d.Host.Home("acme_x7k2")
	f.Rules = append([]execx.Rule{
		{Prefix: asSite + "sh -c [ -f \"$1/files.tar.gz\" ]", Output: "files\ndatabase\n"},
		{Prefix: asSite + "cat -- " + home + "/" + wpPublishDir + "/database.sql", Err: errors.New("exit status 1")},
	}, f.Rules...)
	err := run(t)(d.PublishStagingCopy(publishRequest()))
	if err == nil || !strings.Contains(err.Error(), "the agent put back the restore point") {
		t.Fatalf("err = %v", err)
	}
	if !f.Called(asSite + "cat -- " + home + "/.cf-wordpress/database.sql") {
		t.Error("the agent did not put back the database of the restore point")
	}
	if f.Called(wpCmd + "eval") {
		t.Error("the health check ran after a failed publish")
	}
}

// A failure before the publish changes the live site does not put back the restore point.
func TestPublishStagingCopyKeepsTheLiveSiteWhenTheCopyFails(t *testing.T) {
	d, f := withStagingCopy(t)
	f.Rules = append([]execx.Rule{{Prefix: asCopy + "tar -C ", Err: errors.New("exit status 2")}}, f.Rules...)
	err := run(t)(d.PublishStagingCopy(publishRequest()))
	if err == nil || !strings.Contains(err.Error(), "copy the files of the staging copy: exit status 2") {
		t.Fatalf("err = %v", err)
	}
	if f.Called(asSite+"sh -c "+replaceFilesScript) || f.Called(asSite+`sh -c umask 077 && cat > "$1" sh `+d.Host.Home("acme_x7k2")+"/"+wpPublishDir+"/started") {
		t.Errorf("the agent changed the live site: %v", f.Calls)
	}
	if !f.Called(asSite + "rm -rf -- " + d.Host.Home("acme_x7k2") + "/" + wpPublishDir) {
		t.Error("the files of the failed publish stay")
	}
}

// When the agent stopped during the publish, the job runs again. The agent puts back the
// restore point of the first try before it saves a new one.
func TestPublishStagingCopyRunsAgainFromTheFirstRestorePoint(t *testing.T) {
	// withMark gives a live site with the mark of the job mark and a restore point.
	withMark := func(mark string, rules ...execx.Rule) (*Deps, *execx.Fake, string) {
		d, f := withStagingCopy(t)
		home := d.Host.Home("acme_x7k2")
		f.Rules = append(append([]execx.Rule{
			{Prefix: asSite + `sh -c cat -- "$1" 2>/dev/null; exit 0 sh ` + home + "/" + wpPublishDir + "/started", Output: mark + "\n"},
			{Prefix: asSite + "sh -c [ -f \"$1/files.tar.gz\" ]", Output: "files\ndatabase\n"},
		}, rules...), f.Rules...)
		return d, f, asSite + "sh -c " + replaceFilesScript + " sh " + home + "/.cf-wordpress "
	}
	d, f, putBack := withMark(jobID2)
	if err := run(t)(d.PublishStagingCopy(publishRequest())); err != nil {
		t.Fatal(err)
	}
	put := callIndex(f.Calls, putBack)
	home := callIndex(f.Calls, wpCmd+"option get home")
	save := callIndex(f.Calls, asSite+"sh -c set -e\numask 077")
	if put < 0 || home < put || save < home {
		t.Errorf("put back %d, read the address %d, save %d\n%s", put, home, save, strings.Join(f.Calls, "\n"))
	}

	// A copy that is stopped now does not stop the put-back of the restore point.
	d, f, putBack = withMark(jobID2)
	cp, _ := d.State.Get(copyID)
	cp.Stopped = true
	if err := d.State.Put(cp); err != nil {
		t.Fatal(err)
	}
	// The panel reads from the error that the live site changed.
	if err := run(t)(d.PublishStagingCopy(publishRequest())); err == nil || !strings.Contains(err.Error(), "start it first; an earlier try of the publish changed the live site, and the agent put back the restore point") {
		t.Errorf("err = %v", err)
	}
	if !f.Called(putBack) {
		t.Errorf("the agent did not put back the restore point\n%s", strings.Join(f.Calls, "\n"))
	}

	// The panel reads the error of a put-back that failed.
	d, _, _ = withMark(jobID2, execx.Rule{Prefix: asSite + "sh -c " + replaceFilesScript, Err: errors.New("exit status 2")})
	err := run(t)(d.PublishStagingCopy(publishRequest()))
	if err == nil || !strings.Contains(err.Error(), "an earlier try of the publish changed the live site") {
		t.Errorf("err = %v", err)
	}

	// The mark of a different job is not a try of this job.
	d, f, putBack = withMark("01JBQ3Z5K8N6T4W2X9Y7R5P3M7")
	if err := run(t)(d.PublishStagingCopy(publishRequest())); err != nil {
		t.Fatal(err)
	}
	if f.Called(putBack) {
		t.Error("the agent put back the restore point for the mark of a different job")
	}
}

func TestPublishStagingCopyNeedsTwoWebsitesOfOneCustomer(t *testing.T) {
	d, _ := withStagingCopy(t)
	for name, change := range map[string]func(r *agentv1.PublishStagingCopyRequest){
		"an unknown copy":             func(r *agentv1.PublishStagingCopyRequest) { r.CopyId = "01JBQ3Z5K8N6T4W2X9Y7R5P3M7" },
		"a database of the live site": func(r *agentv1.PublishStagingCopyRequest) { r.CopyDatabase.Name = "acme_x7k2_shop" },
		"a database of the copy":      func(r *agentv1.PublishStagingCopyRequest) { r.Database.Name = "staging_ab12_wp" },
		"a PostgreSQL database":       func(r *agentv1.PublishStagingCopyRequest) { r.CopyDatabase.Engine = "postgresql" },
	} {
		req := proto.Clone(publishRequest()).(*agentv1.PublishStagingCopyRequest)
		change(req)
		if err := run(t)(d.PublishStagingCopy(req)); err == nil {
			t.Errorf("%s was accepted", name)
		}
	}

	// A copy of a different customer.
	d, f := withCopyOf(t, "01JBQ3Z5K8N6T4W2X9Y7R5P3C2")
	req := publishRequest()
	req.CopyDatabase = nil
	err := run(t)(d.PublishStagingCopy(req))
	if err == nil || !strings.Contains(err.Error(), "not websites of one customer") {
		t.Fatalf("err = %v", err)
	}
	if f.Called(asSite + "sh -c set -e\numask 077") {
		t.Error("the agent saved a restore point")
	}
}

func TestPublishStagingCopyRefusesBadInput(t *testing.T) {
	d, _ := withStagingCopy(t)
	for name, change := range map[string]func(r *agentv1.PublishStagingCopyRequest){
		"one website":           func(r *agentv1.PublishStagingCopyRequest) { r.CopyId = websiteID },
		"nothing":               func(r *agentv1.PublishStagingCopyRequest) { r.Files, r.Uploads, r.CopyDatabase = false, false, nil },
		"uploads with no files": func(r *agentv1.PublishStagingCopyRequest) { r.Files = false },
		"no live database":      func(r *agentv1.PublishStagingCopyRequest) { r.Database = nil },
		"http":                  func(r *agentv1.PublishStagingCopyRequest) { r.Url = "http://acme.example" },
		"a port":                func(r *agentv1.PublishStagingCopyRequest) { r.Url = "https://acme.example:8443" },
		"a bad copy address":    func(r *agentv1.PublishStagingCopyRequest) { r.FromUrls = []string{"javascript:alert(1)"} },
		"11 addresses":          func(r *agentv1.PublishStagingCopyRequest) { r.FromUrls = make([]string, 11) },
		"a bad copy ID":         func(r *agentv1.PublishStagingCopyRequest) { r.CopyId = "../x" },
	} {
		req := proto.Clone(publishRequest()).(*agentv1.PublishStagingCopyRequest)
		change(req)
		if _, err := d.PublishStagingCopy(req); err == nil {
			t.Errorf("%s was accepted", name)
		}
	}
}

// replaceFilesScript keeps wp-config.php of the live site and the uploads, and removes the
// other files before it extracts the files of the copy. The test runs the script with the real
// shell and tar.
func TestReplaceFilesScriptKeepsTheNamesToKeep(t *testing.T) {
	if _, err := exec.LookPath("tar"); err != nil {
		t.Skip("no tar")
	}
	tmp := t.TempDir()
	write := func(root string, files map[string]string) {
		for name, text := range files {
			p := filepath.Join(root, name)
			if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
				t.Fatal(err)
			}
			if err := os.WriteFile(p, []byte(text), 0o644); err != nil {
				t.Fatal(err)
			}
		}
	}
	copyRoot, root, dir := filepath.Join(tmp, "copy"), filepath.Join(tmp, "live"), filepath.Join(tmp, "publish")
	write(copyRoot, map[string]string{"index.php": "copy", "wp-content/plugins/new/new.php": "copy"})
	write(root, map[string]string{"index.php": "live", "wp-config.php": "live", ".htaccess": "live",
		"wp-content/plugins/old/old.php": "live", "wp-content/uploads/a.jpg": "live", "wp-content/object-cache.php": "live"})
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	if out, err := exec.Command("tar", "-C", copyRoot, "-czf", filepath.Join(dir, "files.tar.gz"), ".").CombinedOutput(); err != nil {
		t.Fatalf("%v: %s", err, out)
	}
	args := append([]string{"-c", replaceFilesScript, "sh", dir, root}, "/"+wpPublishKeep[0])
	if out, err := exec.Command("sh", append(args, wpKeep...)...).CombinedOutput(); err != nil {
		t.Fatalf("%v: %s", err, out)
	}
	for name, want := range map[string]string{"index.php": "copy", "wp-config.php": "live", "wp-content/plugins/new/new.php": "copy", "wp-content/uploads/a.jpg": "live"} {
		if b, err := os.ReadFile(filepath.Join(root, name)); err != nil || string(b) != want {
			t.Errorf("%s = %q, %v; want %q", name, b, err, want)
		}
	}
	for _, name := range []string{".htaccess", "wp-content/plugins/old", "wp-content/object-cache.php"} {
		if _, err := os.Stat(filepath.Join(root, name)); err == nil {
			t.Errorf("%s stays", name)
		}
	}
}
