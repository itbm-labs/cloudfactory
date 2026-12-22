package actions

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
)

const vulnScanImage = "ghcr.io/itbm-labs/vulnscan:0.2.0"

// grypeOutput is the output of Grype 0.104.1 with the template of the scanner image, for an
// Alpine 3.14 image with log4j-core 2.14.1 in a JAR file.
func grypeOutput(t *testing.T) string {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("testdata", "grype-scan.txt"))
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

// imageScanDeps gives a worker with a website that runs an image of the customer, and the
// vulnerability scanner. The update of the database makes the database file.
func imageScanDeps(t *testing.T) (*Deps, *execx.Fake, *recordImages) {
	t.Helper()
	d, f, _ := deps(t)
	store := &recordImages{}
	home := filepath.Join(t.TempDir(), "cf-vulnscan")
	if err := os.MkdirAll(home, 0o700); err != nil {
		t.Fatal(err)
	}
	both(d, func(d *Deps) {
		d.VulnScanImage = vulnScanImage
		d.VulnScanHome = home
	})
	rootOf(d).Images = store
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: containerWebsite(&agentv1.ContainerImage{})})); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(d.Host.Home("acme_x7k2"), 0o700); err != nil {
		t.Fatal(err)
	}
	f.Calls = nil
	f.Rules = append(f.Rules, imageScanSpaceRules("104857600", "1073741824")...)
	return d, f, store
}

// grypeDatabase is the rule of the fake runner for the update of the database.
func grypeDatabase(d *Deps) execx.Rule {
	return execx.Rule{Prefix: "systemctl --user --machine=cf-vulnscan@ start cf-vulnscan-update.service", Do: func() error {
		return writeVulnDatabase(d)
	}}
}

func writeVulnDatabase(d *Deps) error {
	dir := filepath.Join(d.vulnDatabaseDir(), "6")
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return err
	}
	return os.WriteFile(filepath.Join(dir, "vulnerability.db"), []byte("database"), 0o644)
}

// grypeCommand is the start of the scan command of the website of the tests.
const grypeCommand = "runuser -u acme_x7k2 -- env XDG_RUNTIME_DIR=/run/user/20001 systemd-run --user "

// savePodman is the start of the command that writes the image to the archive. Podman copies
// the image to the directory of the scan first.
func savePodman(d *Deps) string {
	return "runuser -u acme_x7k2 -- env XDG_RUNTIME_DIR=/run/user/20001 TMPDIR=" + filepath.Join(d.Host.Home("acme_x7k2"), ".cf-vulnscan", "tmp") + " podman "
}

// imageScanSpaceRules gives the rules of the fake runner for the size of the image and the free
// disk space.
func imageScanSpaceRules(size, free string) []execx.Rule {
	return []execx.Rule{
		{Prefix: userPodman + "image inspect --format {{.Size}} ", Output: size + "\n"},
		{Prefix: "runuser -u acme_x7k2 -- df --output=avail -B1 -- ", Output: "    Avail\n" + free + "\n"},
	}
}

func imageScanRequest() *agentv1.ScanImageRequest {
	return &agentv1.ScanImageRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Image: "ghcr.io/acme/shop:1.4", ImageDigest: sharedDigest}
}

// A scan updates the database as cf-vulnscan. Then the website user writes the image to an
// archive in its home directory, and Grype scans the archive in a container with no network,
// with the database read-only.
func TestScanImageRunsGrypeWithTheRightsOfTheWebsite(t *testing.T) {
	d, f, store := imageScanDeps(t)
	f.Rules = append(f.Rules, grypeDatabase(d), execx.Rule{Prefix: grypeCommand, Output: grypeOutput(t)})
	job, err := d.ScanImageForVulnerabilities(imageScanRequest())
	if err != nil {
		t.Fatal(err)
	}
	if job.Key != imageScanJobKey || !job.Long {
		t.Errorf("the scans of a server do not run one at a time: key %q, long %v", job.Key, job.Long)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	result := job.Result()
	counts := result["counts"].(map[string]any)
	if counts["critical"] != 4 || counts["high"] != 2 || counts["medium"] != 2 || counts["low"] != 2 || counts["negligible"] != 0 || counts["unknown"] != 0 {
		t.Errorf("counts = %v", counts)
	}
	if result["total"] != 10 || result["fixable"] != 2 || result["exploited"] != 2 || result["truncated"] != false {
		t.Errorf("result = %v", result)
	}
	if result["distro"] != "alpine 3.14.10" || result["scanner"] != "grype 0.104.1" || result["databaseBuilt"] != "2026-12-06T06:20:04Z" || result["image"] != "ghcr.io/acme/shop:1.4@"+sharedDigest {
		t.Errorf("result = %v", result)
	}
	findings := result["findings"].([]any)
	first := findings[0].(map[string]any)
	if len(findings) != 10 || first["id"] != "CVE-2021-44228" || first["package"] != "log4j-core" || first["fixedIn"] != "2.15.0" || first["exploited"] != true ||
		first["path"] != "/srv/app/lib/log4j-core-2.14.1.jar" || first["url"] != "https://github.com/advisories/GHSA-jfh8-c2jp-5v3q" {
		t.Errorf("first finding = %v", first)
	}
	// The website users start the scanner from the shared store, with no pull.
	if !slices.Equal(store.services, []string{vulnScanImage}) {
		t.Errorf("shared images = %v", store.services)
	}
	root := rootOf(d)
	for _, dir := range []struct {
		path string
		mode os.FileMode
	}{{root.vulnScanHome(), 0o711}, {root.vulnDatabaseDir(), 0o755}} {
		if fi, err := os.Stat(dir.path); err != nil || fi.Mode().Perm() != dir.mode {
			t.Errorf("%s: %v %v, want %v", dir.path, fi.Mode(), err, dir.mode)
		}
	}
	unitDir, _ := root.Host.UnitDir(host.VulnScanUser)
	unit, _ := os.ReadFile(filepath.Join(unitDir, vulnScanUnit))
	for _, want := range []string{"Image=" + vulnScanImage, "Exec=cf-vulnscan-update", "Volume=" + root.vulnDatabaseDir() + ":/var/lib/grype:z", "ReadOnly=true", "Type=oneshot", "Network=pasta"} {
		if !strings.Contains(string(unit), want) {
			t.Errorf("the unit does not have %q:\n%s", want, unit)
		}
	}
	if strings.Contains(string(unit), "[Install]") {
		t.Errorf("the update starts at boot:\n%s", unit)
	}
	// The website user writes the image from its own storage to the archive.
	files := filepath.Join(d.Host.Home("acme_x7k2"), ".cf-vulnscan")
	save := savePodman(d) + "save --quiet --format oci-archive --output " + filepath.Join(files, "image.tar") + " ghcr.io/acme/shop:1.4@" + sharedDigest
	if !f.Called(userPodman+"image exists ghcr.io/acme/shop:1.4@"+sharedDigest) || !f.Called(save) {
		t.Errorf("calls = %v", f.Calls)
	}
	var scan string
	for _, c := range f.Calls {
		if strings.HasPrefix(c, grypeCommand) {
			scan = c
		}
	}
	for _, want := range []string{"MemoryMax=2147483648", "RuntimeMaxSec=1800", "--expand-environment=no", "--network=none", "--read-only", "--cap-drop=all", "--userns=keep-id",
		"--security-opt=no-new-privileges", "--volume=" + files + ":/scan:Z", "--volume=" + root.vulnDatabaseDir() + ":/var/lib/grype:ro ", "--env=TMPDIR=/scan/tmp",
		"--env=GRYPE_DB_AUTO_UPDATE=false", "--env=GRYPE_CHECK_FOR_APP_UPDATE=false",
		vulnScanImage + " grype oci-archive:/scan/image.tar --output template --template /etc/cf-vulnscan/result.tmpl --quiet --by-cve", "/usr/local/bin/runsc"} {
		if !strings.Contains(scan, want) {
			t.Errorf("the scan does not have %q: %s", want, scan)
		}
	}
	// The archive goes after the scan.
	if last := f.Calls[len(f.Calls)-1]; last != "runuser -u acme_x7k2 -- rm -rf -- "+files {
		t.Errorf("last call = %q", last)
	}
	if !f.Called("systemctl --user --machine=cf-vulnscan@ daemon-reload") {
		t.Errorf("calls = %v", f.Calls)
	}

	// A second scan soon after uses the same database.
	f.Calls = nil
	if err := run(t)(d.ScanImageForVulnerabilities(imageScanRequest())); err != nil {
		t.Fatal(err)
	}
	if f.Called("systemctl --user --machine=cf-vulnscan@ start cf-vulnscan-update.service") || f.Called("systemctl --user --machine=cf-vulnscan@ daemon-reload") {
		t.Errorf("the second scan updated the database again: %v", f.Calls)
	}
}

// With a shared image store, the website user writes the image from its own storage only: a
// custom image is never in the shared store.
func TestScanImageOfABuiltImageReadsTheStorageOfTheUser(t *testing.T) {
	d, f := buildDeps(t)
	home := filepath.Join(t.TempDir(), "cf-vulnscan")
	both(d, func(d *Deps) {
		d.VulnScanImage = testBuilder
		d.VulnScanHome = home
	})
	if err := writeVulnDatabase(rootOf(d)); err != nil {
		t.Fatal(err)
	}
	// The rule of the scan comes before the rule of the build, which has the same start.
	f.Rules = append(append([]execx.Rule{{Prefix: grypeCommand, Output: grypeOutput(t)}}, imageScanSpaceRules("104857600", "1073741824")...), f.Rules...)
	req := imageScanRequest()
	req.Image, req.ImageDigest = builtImageRef(releaseID), ""
	job, err := d.ScanImageForVulnerabilities(req)
	if err := runSteps(t, job, err); err != nil {
		t.Fatal(err)
	}
	files := filepath.Join(d.Host.Home("acme_x7k2"), ".cf-vulnscan")
	if !f.Called(savePodman(d) + ownStorageOpt + "save --quiet --format oci-archive --output " + filepath.Join(files, "image.tar") + " " + builtImageRef(releaseID)) {
		t.Errorf("calls = %v", f.Calls)
	}
	if got := job.Result()["image"]; got != builtImageRef(releaseID) {
		t.Errorf("image = %v", got)
	}
}

// When the server cannot get a new database, the scan uses the database that it has. With no
// database, the scan fails.
func TestScanImageNeedsADatabase(t *testing.T) {
	d, f, _ := imageScanDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: "systemctl --user --machine=cf-vulnscan@ start cf-vulnscan-update.service", Err: errors.New("exit status 1")})
	err := run(t)(d.ScanImageForVulnerabilities(imageScanRequest()))
	if err == nil || !strings.Contains(err.Error(), "grype.anchore.io") {
		t.Fatalf("err = %v", err)
	}
	if f.Called(grypeCommand) {
		t.Error("the scan ran with no database")
	}
	if err := writeVulnDatabase(rootOf(d)); err != nil {
		t.Fatal(err)
	}
	f.Rules = append(f.Rules, execx.Rule{Prefix: grypeCommand, Output: grypeOutput(t)})
	f.Calls = nil
	if err := run(t)(d.ScanImageForVulnerabilities(imageScanRequest())); err != nil {
		t.Fatal(err)
	}
	if !f.Called(grypeCommand) {
		t.Errorf("calls = %v", f.Calls)
	}
	// The update failed a short time ago: the scan uses the database of the server, and does
	// not try the update again.
	if f.Called("systemctl --user --machine=cf-vulnscan@ start cf-vulnscan-update.service") {
		t.Errorf("the scan tried the update again soon after a failed update: %v", f.Calls)
	}
}

// A scan must not fill the disk of the website: it needs three times the size of the image free.
func TestScanImageNeedsFreeDiskSpace(t *testing.T) {
	d, f, _ := imageScanDeps(t)
	f.Rules = append(append([]execx.Rule{grypeDatabase(d)}, imageScanSpaceRules("1073741824", "2147483648")...), f.Rules...)
	err := run(t)(d.ScanImageForVulnerabilities(imageScanRequest()))
	if err == nil || !strings.Contains(err.Error(), "needs 3072 MiB of free disk space") || !strings.Contains(err.Error(), "only 2048 MiB are free") {
		t.Fatalf("err = %v", err)
	}
	if f.Called(savePodman(d)) || f.Called(grypeCommand) {
		t.Errorf("the scan ran with no free disk space: %v", f.Calls)
	}
	files := filepath.Join(d.Host.Home("acme_x7k2"), ".cf-vulnscan")
	if last := f.Calls[len(f.Calls)-1]; last != "runuser -u acme_x7k2 -- rm -rf -- "+files {
		t.Errorf("last call = %q", last)
	}
}

// The website user must have the image. The agent never pulls an image for a scan.
func TestScanImageFailsWhenTheUserDoesNotHaveTheImage(t *testing.T) {
	d, f, _ := imageScanDeps(t)
	f.Rules = append(f.Rules, grypeDatabase(d), execx.Rule{Prefix: userPodman + "image exists", Err: errors.New("exit status 1")})
	err := run(t)(d.ScanImageForVulnerabilities(imageScanRequest()))
	if err == nil || !strings.Contains(err.Error(), "does not have the image") {
		t.Fatalf("err = %v", err)
	}
	if f.Called(savePodman(d)) || f.Called(userPodman+"pull") || f.Called(grypeCommand) {
		t.Errorf("calls = %v", f.Calls)
	}
}

// A scan that stops, for example at the memory limit, fails. The archive still goes.
func TestAFailedImageScanRemovesTheArchive(t *testing.T) {
	d, f, _ := imageScanDeps(t)
	f.Rules = append(f.Rules, grypeDatabase(d), execx.Rule{Prefix: grypeCommand, Err: errors.New("signal: killed")})
	err := run(t)(d.ScanImageForVulnerabilities(imageScanRequest()))
	if err == nil || !strings.Contains(err.Error(), "the scan failed") || strings.Contains(err.Error(), "systemd-run") {
		t.Fatalf("err = %v", err)
	}
	files := filepath.Join(d.Host.Home("acme_x7k2"), ".cf-vulnscan")
	if last := f.Calls[len(f.Calls)-1]; last != "runuser -u acme_x7k2 -- rm -rf -- "+files {
		t.Errorf("last call = %q", last)
	}
}

func TestScanImageRefusesABadRequest(t *testing.T) {
	d, _, _ := imageScanDeps(t)
	good := imageScanRequest()
	for _, change := range []func(r *agentv1.ScanImageRequest){
		func(r *agentv1.ScanImageRequest) { r.UnixUser = "bolt_k3m9" },
		func(r *agentv1.ScanImageRequest) { r.UnixUser = "root" },
		func(r *agentv1.ScanImageRequest) { r.WebsiteId = "../x" },
		// An image of a registry must have its digest.
		func(r *agentv1.ScanImageRequest) { r.ImageDigest = "" },
		func(r *agentv1.ScanImageRequest) { r.ImageDigest = "sha256:abc" },
		func(r *agentv1.ScanImageRequest) { r.Image = "shop:1.4" },
		func(r *agentv1.ScanImageRequest) { r.Image = "ghcr.io/acme/shop:1.4 --privileged" },
		// A built image has no digest, and the ID of a release.
		func(r *agentv1.ScanImageRequest) { r.Image = builtImageRef(releaseID) },
		func(r *agentv1.ScanImageRequest) { r.Image, r.ImageDigest = BuiltImageRepository+":../x", "" },
	} {
		req := &agentv1.ScanImageRequest{JobId: good.JobId, WebsiteId: good.WebsiteId, UnixUser: good.UnixUser, Image: good.Image, ImageDigest: good.ImageDigest}
		change(req)
		if _, err := d.ScanImageForVulnerabilities(req); err == nil {
			t.Errorf("%v: no error", req)
		}
	}
	both(d, func(d *Deps) { d.VulnScanImage = "" })
	if _, err := d.ScanImageForVulnerabilities(good); err == nil {
		t.Error("an agent with no scanner accepted the scan")
	}
}

// The root helper does not follow a link that cf-vulnscan put in place of the database
// directory.
func TestPrepareVulnScanRefusesALinkAsTheDatabaseDirectory(t *testing.T) {
	d, _, _ := imageScanDeps(t)
	root := rootOf(d)
	target := t.TempDir()
	if err := os.Chmod(target, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(root.vulnScanHome(), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(target, root.vulnDatabaseDir()); err != nil {
		t.Fatal(err)
	}
	if _, err := d.prepareVulnScan(context.Background()); err == nil {
		t.Fatal("no error")
	}
	if fi, _ := os.Stat(target); fi.Mode().Perm() != 0o700 {
		t.Error("the root helper changed the mode of the target of the link")
	}
}

func TestParseGrype(t *testing.T) {
	out := grypeOutput(t)
	r, err := parseGrype(out, false)
	if err != nil {
		t.Fatal(err)
	}
	if r.Total != 10 || r.Counts["critical"] != 4 || r.Fixable != 2 || r.Exploited != 2 || r.Truncated {
		t.Errorf("result = %+v", r)
	}
	// The most severe first: the known exploited ones, then the others.
	var order []string
	for _, f := range r.Findings {
		order = append(order, f.Severity+" "+f.ID+" "+f.Package)
	}
	want := []string{
		"critical CVE-2021-44228 log4j-core", "critical CVE-2021-45046 log4j-core", "critical CVE-2024-5535 libcrypto1.1", "critical CVE-2024-5535 libssl1.1",
		"high CVE-2024-9143 libcrypto1.1", "high CVE-2024-9143 libssl1.1", "medium CVE-2023-2650 libcrypto1.1", "medium CVE-2023-2650 libssl1.1",
		"low CVE-2026-54872 libcrypto1.1", "low CVE-2026-54872 libssl1.1",
	}
	if !slices.Equal(order, want) {
		t.Errorf("order = %q", order)
	}
	// A title has no line breaks. A package with no fix has no fixed version.
	medium := r.Findings[6]
	if strings.ContainsAny(medium.Title, "\n\r") || medium.FixedIn != "" || medium.Path != "/lib/apk/db/installed" || medium.Type != "apk" {
		t.Errorf("finding = %+v", medium)
	}

	header := strings.SplitN(out, "\n", 2)[0] + "\n"
	line := func(fields string) string {
		return `{"id":"CVE-2026-0001","severity":"High","package":"pkg","version":"1.0","type":"npm","fixedIn":["1.1"],"fixState":"fixed","path":"/app/package-lock.json","exploited":false,"url":"https://example.com/a","title":"A"` + fields + "}\n"
	}
	// The same vulnerability of the same package two times is one finding. An unknown
	// severity is "unknown". Only an HTTPS address stays. Control characters go.
	r, err = parseGrype(header+line("")+line("")+line(`,"id":"CVE-2026-0004","severity":"Bad"`)+line(`,"id":"CVE-2026-0002","url":"http://example.com/b","package":"a\u001b[2Jb"`)+line(`,"id":"CVE-2026-0003","fixState":"not-fixed"`), false)
	if err != nil {
		t.Fatal(err)
	}
	if r.Total != 4 || r.Counts["high"] != 3 || r.Counts["unknown"] != 1 || r.Fixable != 3 {
		t.Errorf("result = %+v", r)
	}
	for _, f := range r.Findings {
		if f.ID == "CVE-2026-0002" && (f.URL != "" || strings.ContainsRune(f.Package, '\x1b')) {
			t.Errorf("finding = %+v", f)
		}
		if f.ID == "CVE-2026-0003" && f.FixedIn != "" {
			t.Errorf("a vulnerability with no fix has a fixed version: %+v", f)
		}
	}
	// A line that is not complete, for example at the output limit, makes the result truncated.
	r, err = parseGrype(header+line("")+`{"id":"CVE-2026-0005","sev`, false)
	if err != nil || r.Total != 1 || !r.Truncated {
		t.Errorf("result = %+v, %v", r, err)
	}
	r, _ = parseGrype(header+line(""), true)
	if !r.Truncated {
		t.Error("a cut output is not truncated")
	}
	// A large number of vulnerabilities.
	var many strings.Builder
	many.WriteString(header)
	for i := range maxImageScanFindings + 5 {
		many.WriteString(line(fmt.Sprintf(`,"id":"CVE-2026-%04d"`, i+10)))
	}
	r, _ = parseGrype(many.String(), false)
	if len(r.Findings) != maxImageScanFindings || r.Total != maxImageScanFindings+5 || !r.Truncated {
		t.Errorf("findings %d, total %d, truncated %v", len(r.Findings), r.Total, r.Truncated)
	}
	// An image with no operating system.
	r, err = parseGrype(`{"built":"2026-12-06T06:20:04Z","distro":" ","scanner":"grype 0.104.1"}`+"\n", false)
	if err != nil || r.Distro != "" || r.Total != 0 || len(r.Findings) != 0 {
		t.Errorf("result = %+v, %v", r, err)
	}
	for _, bad := range []string{"", "failed to catalog\n", line("")} {
		if _, err := parseGrype(bad, false); err == nil {
			t.Errorf("%q: no error", bad)
		}
	}
}

func TestTheVulnScanUnitHasNoInstallSection(t *testing.T) {
	unit := quadlet.VulnScanUnit(quadlet.VulnScan{Image: vulnScanImage, DatabaseDir: "/var/lib/cf-vulnscan/db"})
	if strings.Contains(unit, "[Install]") || !strings.Contains(unit, "Network="+quadlet.PastaNetwork) {
		t.Errorf("unit:\n%s", unit)
	}
}
