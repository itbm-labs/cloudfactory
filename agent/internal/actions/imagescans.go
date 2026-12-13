package actions

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/safefs"
	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The vulnerability scans of the images of the websites (docs/image-scans.md).
//
// The Unix user cf-vulnscan updates the vulnerability database of Grype, in a container of the
// scanner image (quadlet.VulnScanUnit). The website users can read the database, but cannot
// change it. A scan runs as the Unix user of a website that runs the image: that user writes the
// image from its own storage to an OCI archive in its home directory, and Grype scans the
// archive in a gVisor container with no network, with the database read-only. Thus the scanner
// reads only an image that the website user can read, and a hostile image that attacks Grype
// gets only the rights of its own website.

const (
	opVulnScanPrepare = "vulnscan.prepare"

	vulnScanUnit    = "cf-vulnscan-update.container"
	vulnScanService = "cf-vulnscan-update.service"

	// imageScanJobKey makes the image scans of a server run one at a time.
	imageScanJobKey = "image-scan"
	// imageScanMemory is the memory limit of a scan. Grype keeps the list of the packages of
	// the image in memory.
	imageScanMemory = 2 << 30
	// imageScanTimeLimit is the longest time of one scan.
	imageScanTimeLimit = 30 * time.Minute
	// maxImageScanFindings is the largest number of vulnerabilities in the result of a scan.
	maxImageScanFindings = 500
	// vulnDatabaseUpdateGap is the shortest time between two updates of the database. Anchore
	// builds a new database each day.
	vulnDatabaseUpdateGap = 12 * time.Hour
	// vulnDatabaseRetryGap is the shortest time between a failed update and the next update,
	// when the server has a database.
	vulnDatabaseRetryGap = time.Hour
	// imageScanMount is the directory of the archive in the scan container.
	imageScanMount = "/scan"
	// imageScanArchive is the OCI archive of the image, in imageScanFiles.
	imageScanArchive = "image.tar"
	// imageScanSpace is the free disk space that a scan needs, for each byte of the image.
	// Podman copies the image to its temporary directory, then writes the archive. Grype
	// unpacks the archive to its temporary directory. All are in imageScanFiles.
	imageScanSpace = 3
	// vulnScanTemplate is the output template of Grype in the scanner image: one JSON object
	// on each line (images/vulnscan/result.tmpl).
	vulnScanTemplate = "/etc/cf-vulnscan/result.tmpl"
)

// vulnDatabaseUpdates has the earliest time of the next update of each database directory.
var vulnDatabaseUpdates = struct {
	sync.Mutex
	next map[string]time.Time
}{next: map[string]time.Time{}}

func (d *Deps) vulnScanHome() string {
	if d.VulnScanHome != "" {
		return d.VulnScanHome
	}
	return "/var/lib/cf-vulnscan"
}

// vulnDatabaseDir holds the database. cf-vulnscan owns it, and all users can read it.
func (d *Deps) vulnDatabaseDir() string { return filepath.Join(d.vulnScanHome(), "db") }

func (d *Deps) imageScanRootOps() map[string]gate.Handler {
	return map[string]gate.Handler{
		opVulnScanPrepare: gate.Op(func(ctx context.Context, _ gate.None) (bool, error) {
			return d.prepareVulnScan(ctx)
		}),
	}
}

// prepareVulnScan makes the Unix user of the database, the directory of the database and the
// unit of the update. It puts the image of the scanner in the shared image store, so that each
// website user can start it with no pull. It gives true when the unit changed.
func (d *Deps) prepareVulnScan(ctx context.Context) (changed bool, err error) {
	if d.Gate != nil {
		err = d.Gate.Call(ctx, opVulnScanPrepare, gate.None{}, &changed)
		return changed, err
	}
	if d.VulnScanImage == "" {
		return false, errors.New("the root helper has no image of the vulnerability scanner")
	}
	if d.Images == nil {
		return false, errors.New("this server has no shared image store")
	}
	home := d.vulnScanHome()
	if err := d.Host.EnsureServiceUser(ctx, host.VulnScanUser, home); err != nil {
		return false, err
	}
	// The website users go through the home directory to the database. They cannot list the
	// home directory.
	if err := os.Chmod(home, 0o711); err != nil {
		return false, err
	}
	uid, gid, err := d.Host.FileOwner(host.VulnScanUser)
	if err != nil {
		return false, err
	}
	// cf-vulnscan owns the home directory. Root does not follow a link that cf-vulnscan made:
	// safefs opens each part of the path with no link, and changes the open directory.
	base, err := safefs.Open(home)
	if err != nil {
		return false, err
	}
	defer base.Close()
	name := filepath.Base(d.vulnDatabaseDir())
	if err := base.MkdirAll(name, 0o755, uid, gid); err != nil {
		return false, err
	}
	if err := base.SetDir(name, 0o755, uid, gid); err != nil {
		return false, err
	}
	dir := d.vulnDatabaseDir()
	if err := d.Images.EnsureService(ctx, d.VulnScanImage); err != nil {
		return false, err
	}
	unit := quadlet.VulnScanUnit(quadlet.VulnScan{Image: d.VulnScanImage, Gvisor: d.runtime(), DatabaseDir: dir})
	return d.Host.WriteUnit(host.VulnScanUser, vulnScanUnit, unit)
}

// haveVulnDatabase reports whether the server has a vulnerability database: a file
// "<schema>/vulnerability.db" in the database directory.
func (d *Deps) haveVulnDatabase() bool {
	files, _ := filepath.Glob(filepath.Join(d.vulnDatabaseDir(), "*", "vulnerability.db"))
	for _, f := range files {
		if info, err := os.Stat(f); err == nil && info.Mode().IsRegular() && info.Size() > 0 {
			return true
		}
	}
	return false
}

// updateVulnDatabase prepares the scanner and updates the database, at most one time in
// vulnDatabaseUpdateGap. When the update fails and the server has a database, the scan uses it,
// and the next update is after vulnDatabaseRetryGap.
func (d *Deps) updateVulnDatabase(ctx context.Context) error {
	changed, err := d.prepareVulnScan(ctx)
	if err != nil {
		return err
	}
	if _, err := d.Host.Podman(ctx, host.VulnScanUser, "image", "exists", d.VulnScanImage); err != nil {
		if _, err := d.Host.Podman(ctx, host.VulnScanUser, "pull", "--quiet", d.VulnScanImage); err != nil {
			return err
		}
	}
	if changed {
		if _, err := d.Host.Systemctl(ctx, host.VulnScanUser, "daemon-reload"); err != nil {
			return err
		}
	}
	dir := d.vulnDatabaseDir()
	vulnDatabaseUpdates.Lock()
	next := vulnDatabaseUpdates.next[dir]
	vulnDatabaseUpdates.Unlock()
	if time.Now().Before(next) && d.haveVulnDatabase() {
		return nil
	}
	// The unit is of the type oneshot: "start" ends when the update ends. Grype downloads the
	// database only when Anchore has a newer one.
	_, err = d.Host.Systemctl(ctx, host.VulnScanUser, "start", vulnScanService)
	gap := vulnDatabaseUpdateGap
	if err != nil {
		gap = vulnDatabaseRetryGap
	}
	vulnDatabaseUpdates.Lock()
	vulnDatabaseUpdates.next[dir] = time.Now().Add(gap)
	vulnDatabaseUpdates.Unlock()
	if err != nil && d.haveVulnDatabase() {
		slog.Warn("the update of the vulnerability database failed; the scan uses the database of the server", "err", err)
		return nil
	}
	if err != nil {
		return fmt.Errorf("the server cannot get the vulnerability database from grype.anchore.io: %w", err)
	}
	if !d.haveVulnDatabase() {
		return errors.New("the update ended, but the server has no vulnerability database")
	}
	return nil
}

// imageScanFiles is the directory of the archive of a scan. It is in the home directory of the
// website user, so the website and SFTP cannot change it.
func (d *Deps) imageScanFiles(unixUser string) string {
	return filepath.Join(d.Host.Home(unixUser), ".cf-vulnscan")
}

// ImageScanFinding is a vulnerability of a package of the image.
type ImageScanFinding struct {
	ID       string `json:"id"`
	Severity string `json:"severity"`
	Package  string `json:"package"`
	Version  string `json:"version"`
	Type     string `json:"type"`
	// FixedIn is the list of the versions of the package that fix the vulnerability.
	FixedIn string `json:"fixedIn"`
	// Path is the file in the image that has the package, for example the database of the
	// packages of the operating system, or a JAR file.
	Path string `json:"path"`
	// Exploited is true when the vulnerability is in the catalogue of known exploited
	// vulnerabilities of CISA.
	Exploited bool   `json:"exploited"`
	URL       string `json:"url"`
	Title     string `json:"title"`
}

// ImageScanResult is the result of a scan.
type ImageScanResult struct {
	Distro        string
	Scanner       string
	DatabaseBuilt string
	// Counts has the number of vulnerabilities of each severity in imageScanSeverities.
	Counts    map[string]int
	Total     int
	Fixable   int
	Exploited int
	Findings  []ImageScanFinding
	// Truncated is true when the scan found more vulnerabilities than the result has.
	Truncated bool
}

// imageScanSeverities are the severities of Grype, from the most severe.
var imageScanSeverities = []string{"critical", "high", "medium", "low", "negligible", "unknown"}

// vulnerabilityID is the ID of a vulnerability, for example "CVE-2021-44228" or
// "GHSA-jfh8-c2jp-5v3q".
var vulnerabilityID = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$`)

// grypeHeader is the first line of the output of the template.
type grypeHeader struct {
	Distro  string `json:"distro"`
	Scanner string `json:"scanner"`
	Built   string `json:"built"`
}

// grypeMatch is a line of the output of the template for each vulnerability of a package.
type grypeMatch struct {
	ID        string   `json:"id"`
	Severity  string   `json:"severity"`
	Package   string   `json:"package"`
	Version   string   `json:"version"`
	Type      string   `json:"type"`
	FixedIn   []string `json:"fixedIn"`
	FixState  string   `json:"fixState"`
	Path      string   `json:"path"`
	Exploited bool     `json:"exploited"`
	URL       string   `json:"url"`
	Title     string   `json:"title"`
}

// cleanText removes the control characters and the line breaks of a value from the image or
// from the database, and limits its length.
func cleanText(s string, limit int) string {
	s = strings.Join(strings.Fields(sitelogs.Clean(strings.ToValidUTF8(s, ""))), " ")
	if len(s) > limit {
		s = strings.ToValidUTF8(s[:limit], "")
	}
	return s
}

// parseGrype reads the output of Grype with the template of the scanner image: the header line,
// then one line for each match. Output with no header is an error. With cut true, the agent
// removed a part of a large output (execx.ErrOutputLimit): the result is truncated.
//
// The names and the versions of the packages come from the image, so the owner of the image
// controls them. The template writes each value with toJson, so a value cannot make a new
// line or a new field.
func parseGrype(out string, cut bool) (ImageScanResult, error) {
	r := ImageScanResult{Counts: map[string]int{}, Findings: []ImageScanFinding{}}
	for _, s := range imageScanSeverities {
		r.Counts[s] = 0
	}
	lines := strings.Split(out, "\n")
	var header grypeHeader
	if len(lines) == 0 || json.Unmarshal([]byte(lines[0]), &header) != nil || header.Scanner == "" {
		return r, errors.New("Grype gave no result")
	}
	r.Distro = cleanText(header.Distro, 100)
	r.Scanner = cleanText(header.Scanner, 60)
	if t, err := time.Parse(time.RFC3339, header.Built); err == nil {
		r.DatabaseBuilt = t.UTC().Format(time.RFC3339)
	}
	seen := map[string]bool{}
	var all []ImageScanFinding
	for _, line := range lines[1:] {
		if strings.TrimSpace(line) == "" {
			continue
		}
		var m grypeMatch
		if err := json.Unmarshal([]byte(line), &m); err != nil || !vulnerabilityID.MatchString(m.ID) {
			// A line that the output limit cut.
			r.Truncated = true
			continue
		}
		f := ImageScanFinding{
			ID: m.ID, Severity: strings.ToLower(m.Severity), Package: cleanText(m.Package, 200), Version: cleanText(m.Version, 100),
			Type: cleanText(m.Type, 40), Path: cleanText(m.Path, 1024), Exploited: m.Exploited, Title: cleanText(m.Title, 200),
		}
		if !slices.Contains(imageScanSeverities, f.Severity) {
			f.Severity = "unknown"
		}
		if m.FixState == "fixed" {
			var versions []string
			for _, v := range m.FixedIn {
				if v = cleanText(v, 100); v != "" {
					versions = append(versions, v)
				}
			}
			f.FixedIn = cleanText(strings.Join(versions, ", "), 200)
		}
		if strings.HasPrefix(m.URL, "https://") && len(m.URL) <= 500 && !strings.ContainsAny(m.URL, " \t\r\n\"<>") {
			f.URL = m.URL
		}
		key := f.ID + "\x00" + f.Package + "\x00" + f.Version + "\x00" + f.Path
		if seen[key] {
			continue
		}
		seen[key] = true
		all = append(all, f)
		r.Counts[f.Severity]++
		if f.FixedIn != "" {
			r.Fixable++
		}
		if f.Exploited {
			r.Exploited++
		}
	}
	r.Total = len(all)
	// The most severe first. In each severity, the known exploited vulnerabilities, then the
	// vulnerabilities with a fix.
	rank := func(s string) int { return slices.Index(imageScanSeverities, s) }
	slices.SortStableFunc(all, func(a, b ImageScanFinding) int {
		return cmp.Or(cmp.Compare(rank(a.Severity), rank(b.Severity)), boolFirst(a.Exploited, b.Exploited), boolFirst(a.FixedIn != "", b.FixedIn != ""),
			cmp.Compare(a.ID, b.ID), cmp.Compare(a.Package, b.Package))
	})
	if len(all) > maxImageScanFindings {
		all = all[:maxImageScanFindings]
	}
	r.Findings = all
	r.Truncated = r.Truncated || cut || r.Total > len(r.Findings)
	return r, nil
}

// boolFirst orders true before false.
func boolFirst(a, b bool) int {
	switch {
	case a == b:
		return 0
	case a:
		return -1
	}
	return 1
}

// scanImageArgv gives the command that runs Grype as the website user, in a gVisor container with
// no network. The archive is in the directory of the scan, and the database is read-only.
func (d *Deps) scanImageArgv(w *agentv1.Website, uid int, dir string) []string {
	u := d.unit(w, 0, "")
	// systemd stops the unit, and thus the container, at the time limit. The limits are the
	// limits of the scan, not of the website.
	argv := []string{"env", "XDG_RUNTIME_DIR=/run/user/" + strconv.Itoa(uid), "systemd-run", "--user", "--wait", "--collect", "--pipe", "--quiet", "--expand-environment=no",
		"-p", "RuntimeMaxSec=" + strconv.Itoa(int(imageScanTimeLimit.Seconds())), "-p", "KillMode=control-group", "-p", "TimeoutStopSec=15",
		"-p", "MemoryMax=" + strconv.Itoa(imageScanMemory), "-p", "CPUQuota=100%", "--", "podman"}
	argv = append(argv, strings.Fields(u.Gvisor.GlobalArgs())...)
	// Grype unpacks the archive to its temporary directory. That directory is in the directory
	// of the scan, on the disk, and not in the memory of /tmp.
	return append(argv, "run", "--rm", "--pull=never", "--network=none", "--userns=keep-id", "--cap-drop=all",
		"--security-opt=no-new-privileges", "--read-only", "--tmpfs=/tmp", "--env=HOME=/tmp", "--env=TMPDIR="+imageScanMount+"/tmp",
		"--env=GRYPE_DB_CACHE_DIR="+quadlet.VulnScanDatabase, "--env=GRYPE_DB_AUTO_UPDATE=false", "--env=GRYPE_DB_VALIDATE_AGE=false",
		"--env=GRYPE_CHECK_FOR_APP_UPDATE=false",
		"--volume="+dir+":"+imageScanMount+":Z", "--volume="+d.vulnDatabaseDir()+":"+quadlet.VulnScanDatabase+":ro",
		d.VulnScanImage, "grype", "oci-archive:"+imageScanMount+"/"+imageScanArchive, "--output", "template", "--template", vulnScanTemplate,
		"--quiet", "--by-cve")
}

// scanImage writes an image of the website user to an OCI archive and scans it with Grype. The
// archive goes when the scan ends.
func (d *Deps) scanImage(ctx context.Context, w *agentv1.Website, ref string) (ImageScanResult, error) {
	user := w.GetUnixUser()
	uid, err := d.Host.LookupUID(user)
	if err != nil {
		return ImageScanResult{}, err
	}
	if _, err := d.Host.Podman(ctx, user, "image", "exists", ref); err != nil {
		return ImageScanResult{}, fmt.Errorf("the server does not have the image %s for this website", ref)
	}
	dir := d.imageScanFiles(user)
	if _, err := d.asUser(ctx, user, "", "rm", "-rf", "--", dir); err != nil {
		return ImageScanResult{}, err
	}
	if _, err := d.asUser(ctx, user, "", "mkdir", "-p", "-m", "0700", "--", dir, filepath.Join(dir, "tmp")); err != nil {
		return ImageScanResult{}, err
	}
	defer func() {
		if _, err := d.asUser(context.WithoutCancel(ctx), user, "", "rm", "-rf", "--", dir); err != nil {
			slog.Warn("remove the files of an image scan", "website", w.GetId(), "err", err)
		}
	}()
	if err := d.checkImageScanSpace(ctx, user, ref, dir); err != nil {
		return ImageScanResult{}, err
	}
	// The image is in the storage of the user only (ownStorage), as each custom image. Podman
	// copies the image to TMPDIR before it writes the archive. The default is /var/tmp, which
	// is not on the disk image of a website.
	save := []string{"env", "XDG_RUNTIME_DIR=/run/user/" + strconv.Itoa(uid), "TMPDIR=" + filepath.Join(dir, "tmp"), "podman"}
	save = append(save, ownStorage(d.Images != nil, "save", "--quiet", "--format", "oci-archive", "--output", filepath.Join(dir, imageScanArchive), ref)...)
	if _, err := d.asUser(ctx, user, "", save...); err != nil {
		return ImageScanResult{}, fmt.Errorf("write the image to an archive: %w", err)
	}
	ctx, cancel := context.WithTimeout(ctx, imageScanTimeLimit+time.Minute)
	defer cancel()
	out, err := d.asUser(ctx, user, "", d.scanImageArgv(w, uid, dir)...)
	cut := errors.Is(err, execx.ErrOutputLimit)
	if err != nil && !cut {
		return ImageScanResult{}, commandError("the scan failed", err)
	}
	return parseGrype(out, cut)
}

// checkImageScanSpace checks that the disk of the directory of the scan has imageScanSpace times
// the size of the image free. A scan must not fill the disk of a website.
func (d *Deps) checkImageScanSpace(ctx context.Context, user, ref, dir string) error {
	out, err := d.Host.Podman(ctx, user, "image", "inspect", "--format", "{{.Size}}", ref)
	if err != nil {
		return fmt.Errorf("read the size of the image: %w", err)
	}
	size, err := strconv.ParseInt(strings.TrimSpace(out), 10, 64)
	if err != nil || size <= 0 {
		return errors.New("the server cannot read the size of the image")
	}
	out, err = d.asUser(ctx, user, "", "df", "--output=avail", "-B1", "--", dir)
	if err != nil {
		return fmt.Errorf("read the free disk space: %w", err)
	}
	fields := strings.Fields(out)
	if len(fields) == 0 {
		return errors.New("the server cannot read the free disk space")
	}
	free, err := strconv.ParseInt(fields[len(fields)-1], 10, 64)
	if err != nil {
		return errors.New("the server cannot read the free disk space")
	}
	if need := size * imageScanSpace; free < need {
		return fmt.Errorf("the scan needs %d MiB of free disk space in the home directory of the website, and only %d MiB are free", need>>20, free>>20)
	}
	return nil
}

// checkScanImage checks the image of a scan: an image with its tag and a digest, or a built
// image of a release with no digest.
func checkScanImage(image, digest string) error {
	if isBuiltImage(image) {
		if validate.ID(builtRelease(image)) != nil || digest != "" {
			return errors.New("a built image must be " + BuiltImageRepository + ":<release ID>, with no digest")
		}
		return nil
	}
	if digest == "" {
		return errors.New("the image of a scan must have a digest")
	}
	return errors.Join(validate.Image(image), validate.Digest(digest))
}

// ScanImageForVulnerabilities updates the vulnerability database and scans an image that the
// website runs (the RPC ScanImage; Deps.ScanImage is the image of the malware scanner).
func (d *Deps) ScanImageForVulnerabilities(req *agentv1.ScanImageRequest) (jobs.Job, error) {
	if err := errors.Join(validate.ID(req.GetWebsiteId()), validate.UnixUser(req.GetUnixUser()), checkScanImage(req.GetImage(), req.GetImageDigest())); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), req.GetUnixUser()); err != nil {
		return jobs.Job{}, err
	}
	if d.VulnScanImage == "" {
		return jobs.Job{}, errors.New("this agent has no vulnerability scanner")
	}
	ref := req.GetImage()
	if req.GetImageDigest() != "" {
		ref += "@" + req.GetImageDigest()
	}
	var result ImageScanResult
	return jobs.Job{ID: req.GetJobId(), Key: imageScanJobKey, Long: true, Steps: []jobs.Step{
		{Name: "Update the vulnerability database", Do: d.updateVulnDatabase},
		{Name: "Scan the image", Do: func(ctx context.Context) error {
			site, err := d.knownSite(req.GetWebsiteId())
			if err != nil {
				return err
			}
			result, err = d.scanImage(ctx, site.Website, ref)
			return err
		}},
	}, Result: func() map[string]any {
		findings := make([]any, len(result.Findings))
		for i, f := range result.Findings {
			findings[i] = map[string]any{
				"id": f.ID, "severity": f.Severity, "package": f.Package, "version": f.Version, "type": f.Type, "fixedIn": f.FixedIn,
				"path": f.Path, "exploited": f.Exploited, "url": f.URL, "title": f.Title,
			}
		}
		counts := map[string]any{}
		for _, s := range imageScanSeverities {
			counts[s] = result.Counts[s]
		}
		return map[string]any{
			"image": ref, "distro": result.Distro, "scanner": result.Scanner, "databaseBuilt": result.DatabaseBuilt, "counts": counts,
			"total": result.Total, "fixable": result.Fixable, "exploited": result.Exploited, "findings": findings, "truncated": result.Truncated,
		}
	}}, nil
}
