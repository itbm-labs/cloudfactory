package actions

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"maps"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"sync/atomic"
	"time"

	"golang.org/x/sys/unix"
	"google.golang.org/protobuf/proto"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/appunpack"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/packs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The install of an app from an app pack (docs/packs.md#the-app-contract-cf-app1).
//
// The panel makes the website with a runtime of the app, and the database and the database
// user of the app. Then it sends InstallApp. The job has the SHA-256 hash of the manifest and
// the values of the variables. The agent takes the archives and the commands from the pack
// that it checked, never from the panel.
//
// The agent keeps the progress of the install in a file in DataDir. When the agent starts
// again during the install, the job runs again from its first step, and each step continues
// after the work that the file records. The agent never downloads an archive again and never
// runs a build command or a setup command again. When the agent stopped during a command, the
// install fails: the command possibly did a part of its work.
//
// The archives come from the publisher of the pack. The worker downloads them to a directory
// that the website user cannot write and checks their hashes. The Unix user of the website
// unpacks them ("cf-agent app-unpack", package appunpack). The commands run only in a container
// of the website. Root never opens a file of an archive.

const (
	// appInstallLimit is the longest time of an install from its start, also after a restart
	// of the agent.
	appInstallLimit = validate.MaxAppInstallMinutes * time.Minute
	// appCommandLimit is the longest time of one build command or setup command, and of the
	// unpack of one archive.
	appCommandLimit = validate.MaxAppCommandSeconds * time.Second
	// appOutputMax is the size of the end of the output of a command that failed, in the
	// error of the job.
	appOutputMax = 2000
	// appSlowBytes is the smallest number of bytes of a download in each appSlowWindow.
	appSlowBytes = 64 << 10
	// appHealthBody is the size of the start of the answer that the health check reads.
	appHealthBody = 64 << 10
	// appMaxRedirects is the largest number of redirects of a download.
	appMaxRedirects = 5
	// appFilesDir holds the short-lived files of an install in the home directory of the
	// website user: the files of the variables and the temporary files of the unpack. The
	// website and SFTP cannot read it: they have only the directory of the website.
	appFilesDir = ".cf-app"
	// appHidden replaces each secret in the output of a command.
	appHidden = "[hidden]"
)

var (
	// appSlowWindow is the time in which a download gets at least appSlowBytes. Tests make it
	// shorter.
	appSlowWindow = 60 * time.Second
	// appHealthEvery is the time between two requests of the health check. Tests make it
	// shorter.
	appHealthEvery = 2 * time.Second
)

var (
	errAppTime      = fmt.Errorf("the install of the app took more than %d minutes", validate.MaxAppInstallMinutes)
	errAppSlow      = errors.New("less than 64 KiB arrived in 60 seconds")
	errAppRedirects = fmt.Errorf("the server sent more than %d redirects", appMaxRedirects)
	errAppRedirect  = errors.New("a redirect goes to an address that is not a valid HTTPS address of an archive")
	errAppTooLarge  = fmt.Errorf("the archives of the app have more than %d GiB", validate.MaxAppArchiveBytes>>30)
	errAppDisk      = errors.New("the server has too little free disk space for the archive")
)

// appHex is a secret of an install: 64 hexadecimal digits in lower case.
var appHex = regexp.MustCompile(`^[0-9a-f]{64}$`)

// appPassword is the password of the first administrator: 24 letters and digits.
var appPassword = regexp.MustCompile(`^[A-Za-z0-9]{24}$`)

// exitStatus finds the exit status in the text of the error of a command.
var exitStatus = regexp.MustCompile(`exit status (\d+)`)

// exitStatusOf gives the exit status of a command that failed, or "" when the command did not
// end. The text of the error has the command line, which can have the same words, so the
// agent reads the status from the error of the process first.
func exitStatusOf(err error) string {
	var exit *exec.ExitError
	if errors.As(err, &exit) && exit.ExitCode() >= 0 {
		return strconv.Itoa(exit.ExitCode())
	}
	if m := exitStatus.FindAllStringSubmatch(err.Error(), -1); m != nil {
		return m[len(m)-1][1]
	}
	return ""
}

// appFields are the values that the panel can ask for, in the order of the checks.
var appFields = []string{"title", "adminUser", "adminEmail", "locale", "timezone"}

// appProgress is the progress of an install. The agent keeps it in a file of DataDir.
type appProgress struct {
	JobID   string    `json:"jobId"`
	Started time.Time `json:"started"`
	// Downloaded is the number of archives that the agent downloaded and checked, and
	// DownloadedBytes is their size.
	Downloaded      int   `json:"downloaded"`
	DownloadedBytes int64 `json:"downloadedBytes"`
	// Unpacked is the number of archives that the agent unpacked.
	Unpacked int `json:"unpacked"`
	// Running is the work that runs now, for example "unpack 1" or "build 2". It stays in
	// the file when the agent stops during the work.
	Running string `json:"running,omitempty"`
	// Done records the work that ended with no error: the check of the empty directory
	// ("empty"), the commands, for example "build 1" and "setup 1", and the start ("start").
	Done []string `json:"done"`
	// Entries and Bytes are the files, directories and links, and the bytes, that the
	// unpacked archives wrote.
	Entries int   `json:"entries"`
	Bytes   int64 `json:"bytes"`
}

// AppsDir is the directory in DataDir of the downloaded archives and the progress of each
// install. The worker owns it.
const AppsDir = "apps"

func (d *Deps) appsDir() string { return filepath.Join(d.DataDir, AppsDir) }

// appProgressFile is the file of the progress of the install of a website.
func (d *Deps) appProgressFile(websiteID string) string {
	return filepath.Join(d.appsDir(), websiteID+".json")
}

// appArchives is the directory of the downloaded archives of the install of a website.
func (d *Deps) appArchives(websiteID string) string { return filepath.Join(d.appsDir(), websiteID) }

// appFiles is the directory of the short-lived files of an install of the website user.
func (d *Deps) appFiles(unixUser string) string {
	return filepath.Join(d.Host.Home(unixUser), appFilesDir)
}

// loadAppProgress reads the progress of an install. A different job starts with no progress.
func (d *Deps) loadAppProgress(websiteID, jobID string) (*appProgress, error) {
	var p appProgress
	b, err := os.ReadFile(d.appProgressFile(websiteID))
	switch {
	case err == nil:
		if json.Unmarshal(b, &p) != nil {
			return nil, errors.New("the progress file of the install is not valid")
		}
	case !errors.Is(err, fs.ErrNotExist):
		return nil, err
	}
	if p.JobID == jobID {
		return &p, nil
	}
	p = appProgress{JobID: jobID, Started: time.Now().UTC()}
	return &p, d.saveAppProgress(websiteID, &p)
}

// saveAppProgress writes the progress of an install in one step.
func (d *Deps) saveAppProgress(websiteID string, p *appProgress) error {
	if err := os.MkdirAll(d.appsDir(), 0o700); err != nil {
		return err
	}
	b, err := json.Marshal(p)
	if err != nil {
		return err
	}
	_, err = host.WriteFile(d.appProgressFile(websiteID), string(b), 0o600)
	return err
}

// appPack gives the app of a pack of this server. The hash of the exact bytes of the manifest
// must be the hash that the panel sends.
func (d *Deps) appPack(slug, sum string) (*packs.App, error) {
	d.packsMu.Lock()
	defer d.packsMu.Unlock()
	for _, p := range d.packs {
		if p.Manifest.Slug != slug {
			continue
		}
		if !p.Manifest.IsApp() {
			return nil, fmt.Errorf("the pack %s is not an app pack", slug)
		}
		h := sha256.Sum256(p.Raw)
		if hex.EncodeToString(h[:]) != sum {
			return nil, fmt.Errorf("the pack %s of this server is a different version; send the packs again", slug)
		}
		app := *p.Manifest.App
		return &app, nil
	}
	return nil, fmt.Errorf("this server does not have the pack %s; send the packs again", slug)
}

// adminField reports whether the app asks for the first administrator.
func adminField(app *packs.App) bool {
	return slices.Contains(app.Fields, "adminUser") || slices.Contains(app.Fields, "adminEmail")
}

// checkAppValues checks the values of an install: the values of the fields of the app, the
// password of the administrator, the secrets and the database.
func checkAppValues(app *packs.App, engine, unixUser string, v *agentv1.AppValues) error {
	if v == nil {
		return errors.New("the request has no values")
	}
	var errs []error
	values := map[string]string{"title": v.GetTitle(), "adminUser": v.GetAdminUser(), "adminEmail": v.GetAdminEmail(), "locale": v.GetLocale(), "timezone": v.GetTimezone()}
	for _, field := range appFields {
		value := values[field]
		asked := slices.Contains(app.Fields, field)
		switch {
		case asked && value == "":
			errs = append(errs, fmt.Errorf("the value of the field %s is missing", field))
			continue
		case !asked && value != "":
			errs = append(errs, fmt.Errorf("the app does not ask for the field %s", field))
			continue
		case !asked:
			continue
		}
		switch field {
		case "title":
			errs = append(errs, validate.AppTitle(value), validate.AppTitleUnicode(value))
		case "adminUser":
			errs = append(errs, validate.AppAdminUser(value))
		case "adminEmail":
			errs = append(errs, validate.MailAddress(value))
			if value != strings.ToLower(value) {
				errs = append(errs, errors.New("the mail address of the administrator must be in lower case"))
			}
		case "locale":
			errs = append(errs, validate.AppLocale(value))
		case "timezone":
			errs = append(errs, validate.AppTimezone(value))
		}
	}
	pw := v.GetAdminPassword()
	switch {
	case adminField(app) && !strongAppPassword(pw):
		errs = append(errs, errors.New("the password of the administrator must have 24 letters and digits, with a capital letter, a small letter and a digit"))
	case !adminField(app) && pw != "":
		errs = append(errs, errors.New("the app has no administrator, so the password must be empty"))
	}
	if !appHex.MatchString(v.GetSecret()) {
		errs = append(errs, errors.New("the secret must have 64 hexadecimal digits in lower case"))
	}
	if len(v.GetSecrets()) != len(app.Secrets) {
		errs = append(errs, fmt.Errorf("the request has %d named secrets; the app has %d", len(v.GetSecrets()), len(app.Secrets)))
	}
	for _, name := range app.Secrets {
		if !appHex.MatchString(v.GetSecrets()[name]) {
			errs = append(errs, fmt.Errorf("the secret %s must have 64 hexadecimal digits in lower case", name))
		}
	}
	if !slices.ContainsFunc(app.Databases, func(db packs.AppDatabase) bool { return db.Engine == engine }) {
		errs = append(errs, fmt.Errorf("the app cannot use the database engine %q", engine))
	}
	if engine == packs.EngineNone {
		if v.GetDatabaseHost() != "" || v.GetDatabasePort() != 0 || v.GetDatabaseName() != "" || v.GetDatabaseUser() != "" || v.GetDatabasePassword() != "" {
			errs = append(errs, errors.New("an app with no database has no database values"))
		}
		return errors.Join(errs...)
	}
	if err := validate.Domain(v.GetDatabaseHost()); err != nil {
		errs = append(errs, errors.New("the host name of the database server is not valid"))
	}
	if p := v.GetDatabasePort(); p < 1 || p > 65535 {
		errs = append(errs, fmt.Errorf("the port %d of the database server is not valid", p))
	}
	errs = append(errs, validate.TenantDatabaseName(unixUser, v.GetDatabaseName()), validate.TenantDatabaseName(unixUser, v.GetDatabaseUser()))
	if validate.DatabasePassword(v.GetDatabasePassword()) != nil {
		errs = append(errs, errors.New("the password of the database user must have 16 to 64 letters and digits"))
	}
	return errors.Join(errs...)
}

// strongAppPassword reports whether a password of an administrator has 24 letters and
// digits, with a capital letter, a small letter and a digit.
func strongAppPassword(pw string) bool {
	return appPassword.MatchString(pw) && strings.ContainsAny(pw, "ABCDEFGHIJKLMNOPQRSTUVWXYZ") &&
		strings.ContainsAny(pw, "abcdefghijklmnopqrstuvwxyz") && strings.ContainsAny(pw, "0123456789")
}

// appSite gives the record of a website that runs.
func (d *Deps) appSite(websiteID string) (*Site, error) {
	site, err := d.State.Get(websiteID)
	if err != nil {
		return nil, err
	}
	if site == nil || site.Website == nil {
		return nil, ErrUnknownWebsite
	}
	if site.Stopped {
		return nil, errors.New("the website is stopped; start it first")
	}
	return site, nil
}

// InstallApp installs the app of an app pack in a new website: it downloads and unpacks the
// archives, runs the build commands, starts the app, runs the setup commands and checks the
// app. The result has the version of the app.
func (d *Deps) InstallApp(req *agentv1.InstallAppRequest) (jobs.Job, error) {
	id, jobID := req.GetWebsiteId(), req.GetJobId()
	if err := errors.Join(validate.ID(jobID), validate.ID(id), validate.PackName(req.GetPack()), validate.SHA256(req.GetManifestSha256()), validate.Domain(req.GetDomain())); err != nil {
		return jobs.Job{}, err
	}
	site, err := d.State.Get(id)
	if err != nil {
		return jobs.Job{}, err
	}
	if site == nil || site.Website == nil {
		return jobs.Job{}, ErrUnknownWebsite
	}
	app, err := d.appPack(req.GetPack(), req.GetManifestSha256())
	if err != nil {
		return jobs.Job{}, err
	}
	runtime := site.Website.GetRuntime()
	if !slices.ContainsFunc(app.Runtimes, func(rt packs.AppRuntime) bool { return rt.Runtime == runtime }) {
		return jobs.Job{}, fmt.Errorf("the app of the pack %s cannot use the runtime %s of the website", req.GetPack(), runtime)
	}
	if err := checkAppValues(app, req.GetEngine(), site.UnixUser, req.GetValues()); err != nil {
		return jobs.Job{}, err
	}
	user := site.UnixUser
	values := req.GetValues()
	secrets := []string{values.GetAdminPassword(), values.GetDatabasePassword(), values.GetSecret()}
	for _, name := range app.Secrets {
		secrets = append(secrets, values.GetSecrets()[name])
	}
	in := &appInstall{d: d, websiteID: id, jobID: jobID, domain: req.GetDomain(), app: app, engine: req.GetEngine(), values: values, secrets: secrets}
	steps := []jobs.Step{
		{Name: "Check the website", Do: func(ctx context.Context) error {
			if _, err := d.appSite(id); err != nil {
				return err
			}
			var err error
			in.p, err = d.loadAppProgress(id, jobID)
			return err
		}},
		in.step("Download the archives", in.download),
		in.step("Unpack the archives", in.unpack),
		in.step("Build the app", in.build),
		in.step("Start the app", in.start),
		in.step("Check the app", in.checkStart),
		in.step("Set up the app", in.setup),
		in.step("Check the app", in.check),
		in.step("Clean up", func(ctx context.Context) error { return d.appCleanUp(ctx, user, id) }),
	}
	return jobs.Job{ID: jobID, Key: id, Long: true, Steps: steps, OnFailure: func(ctx context.Context) {
		if err := d.stopFailedApp(ctx, id); err != nil {
			slog.Error("stop the website after the failed install of an app", "website", id, "err", err)
		}
		if err := d.appCleanUp(ctx, user, id); err != nil {
			slog.Warn("remove the files of the failed install of an app", "website", id, "err", err)
		}
	}, Result: func() map[string]any {
		return map[string]any{"app": map[string]any{"version": app.Version}}
	}}, nil
}

// appInstall is the work of one InstallApp job.
type appInstall struct {
	d         *Deps
	websiteID string
	jobID     string
	// domain is the name of the website. The agent does not have a domain that is not
	// verified yet in its records (CF-03), so the panel gives the name in the job.
	domain string
	app    *packs.App
	engine string
	values *agentv1.AppValues
	// secrets are the values that the agent removes from the output of a command.
	secrets []string
	// p is the progress. The first step reads it.
	p *appProgress
}

// step gives a step of the install that ends at the time limit of the install. The time
// starts at the start in the progress file, so a restart of the agent does not give more time.
func (in *appInstall) step(name string, do func(ctx context.Context) error) jobs.Step {
	return jobs.Step{Name: name, Do: func(ctx context.Context) error {
		if in.p == nil {
			var err error
			if in.p, err = in.d.loadAppProgress(in.websiteID, in.jobID); err != nil {
				return err
			}
		}
		deadline := in.p.Started.Add(appInstallLimit)
		if !time.Now().Before(deadline) {
			return errAppTime
		}
		ctx, cancel := context.WithDeadline(ctx, deadline)
		defer cancel()
		err := do(ctx)
		if err != nil && !time.Now().Before(deadline) {
			return errAppTime
		}
		return err
	}}
}

func (in *appInstall) save() error { return in.d.saveAppProgress(in.websiteID, in.p) }

// download downloads each archive that the progress does not have.
func (in *appInstall) download(ctx context.Context) error {
	dir := in.d.appArchives(in.websiteID)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	for i := in.p.Downloaded; i < len(in.app.Archives); i++ {
		n, err := in.d.downloadAppArchive(ctx, dir, i+1, in.app.Archives[i], validate.MaxAppArchiveBytes-in.p.DownloadedBytes)
		if err != nil {
			return err
		}
		in.p.Downloaded, in.p.DownloadedBytes = i+1, in.p.DownloadedBytes+n
		if err := in.save(); err != nil {
			return err
		}
	}
	return nil
}

// appClient gives the HTTP client of the downloads. It follows at most 5 redirects, each to
// an address that obeys the rule appArchiveUrl. The client of publicHTTP connects only to
// public addresses, also after a redirect, and uses no proxy.
func (d *Deps) appClient() *http.Client {
	c := http.Client{Transport: publicHTTP().Transport}
	if d.AppHTTP != nil {
		c = *d.AppHTTP
	}
	c.CheckRedirect = func(req *http.Request, via []*http.Request) error {
		if len(via) > appMaxRedirects {
			return errAppRedirects
		}
		if validate.AppArchiveURL(req.URL.String()) != nil {
			return errAppRedirect
		}
		return nil
	}
	return &c
}

// downloadAppArchive downloads archive n to dir, checks its hash, and gives its size. The
// file has the name n only when its hash is correct.
func (d *Deps) downloadAppArchive(ctx context.Context, dir string, n int, ar packs.Archive, maxBytes int64) (int64, error) {
	part := filepath.Join(dir, strconv.Itoa(n)+".part")
	f, err := os.OpenFile(part, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return 0, err
	}
	// After the rename, no file has this name.
	defer os.Remove(part)
	defer f.Close()
	h := sha256.New()
	w := &appArchiveWriter{w: io.MultiWriter(f, h), max: maxBytes, dir: dir}
	ctx, cancel := context.WithCancelCause(ctx)
	defer cancel(nil)
	stop := w.watch(cancel)
	err = d.fetchAppArchive(ctx, ar.URL, w)
	stop()
	if cause := context.Cause(ctx); err != nil && cause != nil && !errors.Is(cause, context.Canceled) {
		err = cause
	}
	if err != nil {
		slog.Warn("download an archive of an app", "archive", n, "err", err)
		return 0, appDownloadError(n, err)
	}
	if err := f.Sync(); err != nil {
		return 0, err
	}
	if err := f.Close(); err != nil {
		return 0, err
	}
	if hex.EncodeToString(h.Sum(nil)) != ar.SHA256 {
		return 0, fmt.Errorf("the archive %d has a different SHA-256 hash", n)
	}
	if err := os.Rename(part, filepath.Join(dir, strconv.Itoa(n))); err != nil {
		return 0, err
	}
	return w.n.Load(), nil
}

// appStatusError is the answer of a server with a status that is not 200.
type appStatusError struct{ status int }

func (e appStatusError) Error() string {
	return fmt.Sprintf("the server answered with the status %d", e.status)
}

// fetchAppArchive writes the content of an HTTPS address to w.
func (d *Deps) fetchAppArchive(ctx context.Context, raw string, w io.Writer) error {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, raw, nil)
	if err != nil {
		return err
	}
	resp, err := d.appClient().Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return appStatusError{resp.StatusCode}
	}
	_, err = io.Copy(w, resp.Body)
	return err
}

// appDownloadErrors are the errors of a download that the panel shows as they are.
var appDownloadErrors = []error{errAppSlow, errAppRedirects, errAppRedirect, errAppTooLarge, errAppDisk}

// appDownloadError gives the error of a download for the panel. It has no address and no
// answer of the server: a redirect can go to an address that the customer must not see.
func appDownloadError(n int, err error) error {
	reason := "the connection failed"
	var status appStatusError
	switch known := slices.IndexFunc(appDownloadErrors, func(e error) bool { return errors.Is(err, e) }); {
	case errors.As(err, &status):
		reason = status.Error()
	case known >= 0:
		reason = appDownloadErrors[known].Error()
	case errors.Is(err, context.DeadlineExceeded):
		reason = "the time limit ended"
	case strings.Contains(err.Error(), "is not a public address"):
		reason = "the server is not at a public address"
	}
	return fmt.Errorf("could not download the archive %d: %s", n, reason)
}

// appArchiveWriter writes a download. It stops at the size limit and when the disk is almost
// full.
type appArchiveWriter struct {
	w       io.Writer
	n       atomic.Int64
	max     int64
	dir     string
	checked int64
}

func (w *appArchiveWriter) Write(p []byte) (int, error) {
	n := w.n.Load()
	if n+int64(len(p)) > w.max {
		return 0, errAppTooLarge
	}
	if n-w.checked >= 64<<20 || w.checked == 0 {
		w.checked = max(n, 1)
		var st unix.Statfs_t
		if err := unix.Statfs(w.dir, &st); err == nil && int64(st.Bavail)*int64(st.Bsize) < importReserve {
			return 0, errAppDisk
		}
	}
	written, err := w.w.Write(p)
	w.n.Add(int64(written))
	return written, err
}

// watch stops the download with errAppSlow when less than appSlowBytes arrive in an
// appSlowWindow. The time includes the connection and the headers of the answer.
func (w *appArchiveWriter) watch(cancel context.CancelCauseFunc) (stop func()) {
	done := make(chan struct{})
	go func() {
		t := time.NewTicker(appSlowWindow)
		defer t.Stop()
		var last int64
		for {
			select {
			case <-done:
				return
			case <-t.C:
				now := w.n.Load()
				if now-last < appSlowBytes {
					cancel(errAppSlow)
					return
				}
				last = now
			}
		}
	}()
	return func() { close(done) }
}

// appEmptyScript writes "empty" when the directory of the website ($1) is empty, and "used"
// when it has files. A new website has the directory "public", maybe with the default page
// of a PHP website ($2 is in the page): the script removes them first.
const appEmptyScript = `cd "$1" || exit 1
if [ "$(ls -A)" = public ] && [ -d public ] && [ ! -L public ]; then
	if [ "$(ls -A public)" = index.php ] && [ -f public/index.php ] && [ ! -L public/index.php ] && grep -qF "$2" public/index.php; then
		rm -f public/index.php
	fi
	rmdir public 2>/dev/null
fi
if [ -z "$(ls -A)" ]; then echo empty; else echo used; fi`

// appEmpty is the record of the check of the empty directory of the website in the progress.
const appEmpty = "empty"

// unpack unpacks each downloaded archive that the progress does not have. The directory of
// the website is empty before the first archive, also for an app with no archives.
func (in *appInstall) unpack(ctx context.Context) error {
	site, err := in.d.appSite(in.websiteID)
	if err != nil {
		return err
	}
	// The progress records the check. After a restart, for example during the first unpack,
	// the directory has the files of the install, and the check does not run again.
	if !slices.Contains(in.p.Done, appEmpty) {
		out, err := in.d.asUser(ctx, site.UnixUser, "", "sh", "-c", appEmptyScript, "sh", in.d.Host.AppDir(site.UnixUser), wpDefaultPage)
		if err != nil {
			return commandError("read the directory of the website", err)
		}
		if strings.TrimSpace(out) != "empty" {
			return errors.New("the directory of the website has files; the agent installs an app only in a new website")
		}
		in.p.Done = append(in.p.Done, appEmpty)
		if err := in.save(); err != nil {
			return err
		}
	}
	for i := in.p.Unpacked; i < len(in.app.Archives); i++ {
		label := fmt.Sprintf("unpack %d", i+1)
		in.p.Running = label
		if err := in.save(); err != nil {
			return err
		}
		sum, err := in.d.unpackAppArchive(ctx, site, i+1, in.app.Archives[i], in.p)
		if err != nil {
			return err
		}
		in.p.Unpacked, in.p.Running = i+1, ""
		in.p.Entries += sum.Entries
		in.p.Bytes += sum.Bytes
		if err := in.save(); err != nil {
			return err
		}
	}
	return nil
}

// unpackAppArchive streams archive n to "cf-agent app-unpack" as the website user, in a unit
// with the limits of the website, and gives the summary of the unpack. The archives can
// write what the earlier archives left of the limits.
func (d *Deps) unpackAppArchive(ctx context.Context, site *Site, n int, ar packs.Archive, p *appProgress) (appunpack.Summary, error) {
	var sum appunpack.Summary
	strip, err := strconv.Atoi(ar.Strip)
	if err != nil {
		return sum, fmt.Errorf("the strip %q of the archive %d is not a number", ar.Strip, n)
	}
	user := site.UnixUser
	uid, err := d.Host.LookupUID(user)
	if err != nil {
		return sum, err
	}
	// The archives give no more than the disk of the plan. The website is new and empty, so
	// its disk limit is its free space.
	maxBytes := int64(validate.MaxAppUnpackedBytes)
	if disk := site.Website.GetLimits().GetDiskBytes(); disk > 0 {
		maxBytes = min(maxBytes, disk)
	}
	o := appunpack.Options{AppDir: d.Host.AppDir(user), Path: ar.Path, Strip: strip,
		MaxBytes: max(maxBytes-p.Bytes, 0), MaxEntries: validate.MaxAppArchiveEntries - p.Entries,
		TempDir: filepath.Join(d.appFiles(user), "unpack")}
	if _, err := appunpack.Args(o.Args()); err != nil {
		return sum, err
	}
	f, err := os.Open(filepath.Join(d.appArchives(site.ID), strconv.Itoa(n)))
	if err != nil {
		return sum, fmt.Errorf("this server does not have the archive %d: %w", n, err)
	}
	defer f.Close()
	// As in buildFor, systemd does not change the arguments.
	argv := []string{"-u", user, "--", "env", "XDG_RUNTIME_DIR=/run/user/" + strconv.Itoa(uid), "systemd-run", "--user", "--wait", "--collect", "--pipe", "--quiet", "--expand-environment=no",
		"-p", "RuntimeMaxSec=" + strconv.Itoa(validate.MaxAppCommandSeconds), "-p", "KillMode=control-group", "-p", "TimeoutStopSec=15"}
	for _, prop := range quadlet.LimitProperties(d.unit(site.Website, 0, "").Limits) {
		argv = append(argv, "-p", prop)
	}
	argv = append(argv, "--", d.agentBinary(), appunpack.Command)
	argv = append(argv, o.Args()...)
	ctx, cancel := context.WithTimeout(ctx, appCommandLimit+30*time.Second)
	defer cancel()
	var out bytes.Buffer
	if err := d.Run.Stream(ctx, f, &out, "runuser", argv...); err != nil {
		slog.Warn("unpack an archive of an app", "website", site.ID, "archive", n, "err", err)
		return sum, fmt.Errorf("could not unpack the archive %d: %s", n, programError(err))
	}
	if err := json.Unmarshal(out.Bytes(), &sum); err != nil {
		return sum, fmt.Errorf("could not unpack the archive %d: the unpack gave no summary", n)
	}
	return sum, nil
}

// hostError gives the standard error of a program that failed, after its exit status, or "".
func hostError(err error) string {
	text := err.Error()
	i := strings.LastIndex(text, "exit status ")
	if i < 0 {
		return ""
	}
	_, message, _ := strings.Cut(text[i:], ": ")
	return strings.TrimSpace(message)
}

// programError gives the message of a program that failed: its standard error, with no
// command line.
func programError(err error) string {
	text := err.Error()
	i := strings.LastIndex(text, "exit status ")
	if i < 0 {
		if errors.Is(err, context.DeadlineExceeded) || strings.Contains(text, "signal: killed") {
			return "the time limit ended"
		}
		return "the program did not start"
	}
	status, message, _ := strings.Cut(text[i:], ": ")
	if message = strings.TrimSpace(message); message == "" {
		return status
	}
	return lastLines(sitelogs.Clean(message), 600)
}

// appEnv gives the variables of the build commands, or with setup of the setup commands
// (docs/packs.md#the-commands). A build container gets the variables of the website in the
// same file. The container of the website has them already.
func (in *appInstall) appEnv(w *agentv1.Website, setup bool) map[string]string {
	v := in.values
	env := map[string]string{}
	if !setup {
		maps.Copy(env, w.GetEnvironment())
	}
	// The name of the website comes first, then the other names that the website has now.
	domain := in.domain
	names := []string{domain}
	for _, dom := range w.GetDomains() {
		if !slices.Contains(names, dom.GetName()) {
			names = append(names, dom.GetName())
		}
	}
	port := ""
	if v.GetDatabasePort() != 0 {
		port = strconv.Itoa(int(v.GetDatabasePort()))
	}
	maps.Copy(env, map[string]string{
		"CF_APP_DIR":      "/app",
		"CF_APP_URL":      "https://" + domain,
		"CF_APP_DOMAIN":   domain,
		"CF_APP_DOMAINS":  strings.Join(names, " "),
		"CF_APP_SECRET":   v.GetSecret(),
		"CF_APP_TITLE":    v.GetTitle(),
		"CF_APP_LOCALE":   v.GetLocale(),
		"CF_APP_TIMEZONE": v.GetTimezone(),
		"CF_ADMIN_USER":   v.GetAdminUser(),
		"CF_ADMIN_EMAIL":  v.GetAdminEmail(),
		"CF_DB_ENGINE":    in.engine,
		"CF_DB_HOST":      v.GetDatabaseHost(),
		"CF_DB_PORT":      port,
		"CF_DB_NAME":      v.GetDatabaseName(),
		"CF_DB_USER":      v.GetDatabaseUser(),
		"CF_DB_PASSWORD":  v.GetDatabasePassword(),
	})
	for _, name := range in.app.Secrets {
		env["CF_APP_SECRET_"+strings.ToUpper(name)] = v.GetSecrets()[name]
	}
	if setup {
		env["CF_ADMIN_PASSWORD"] = v.GetAdminPassword()
		env["HOME"] = "/tmp"
	}
	return env
}

// hide replaces each secret of the install in a text.
func (in *appInstall) hide(s string) string {
	for _, secret := range in.secrets {
		if secret != "" {
			s = strings.ReplaceAll(s, secret, appHidden)
		}
	}
	return s
}

// commandFailed gives the error of a command that failed: the exit status and the end of its
// output, with no secret of the install.
func (in *appInstall) commandFailed(kind string, n int, status, output string) error {
	text := lastLines(sitelogs.Clean(in.hide(output)), appOutputMax)
	if text == "" {
		return fmt.Errorf("the %s command %d failed with the exit status %s", kind, n, status)
	}
	return fmt.Errorf("the %s command %d failed with the exit status %s: %s", kind, n, status, text)
}

// runCommands runs each command that the progress does not have. A command that started and
// did not end stops the install.
func (in *appInstall) runCommands(kind string, commands []string, run func(n int, command string) error) error {
	for i, command := range commands {
		label := fmt.Sprintf("%s %d", kind, i+1)
		if slices.Contains(in.p.Done, label) {
			continue
		}
		if in.p.Running == label {
			return fmt.Errorf("the agent stopped during the %s command %d; remove the website and install the app again", kind, i+1)
		}
		in.p.Running = label
		if err := in.save(); err != nil {
			return err
		}
		if err := run(i+1, command); err != nil {
			return err
		}
		in.p.Running = ""
		in.p.Done = append(in.p.Done, label)
		if err := in.save(); err != nil {
			return err
		}
	}
	return nil
}

// build runs the build commands in a build container of the website.
func (in *appInstall) build(ctx context.Context) error {
	if len(in.app.Build) == 0 {
		return nil
	}
	site, err := in.d.appSite(in.websiteID)
	if err != nil {
		return err
	}
	w := site.Website
	file, err := in.d.writeUserFile(ctx, site.UnixUser, in.d.appFiles(site.UnixUser), "build.env", envFile(in.appEnv(w, false)))
	if err != nil {
		return commandError("write the variables of the build", err)
	}
	if err := in.d.pullImage(ctx, w); err != nil {
		return err
	}
	return in.runCommands("build", in.app.Build, func(n int, command string) error {
		// The output of the command goes to the standard output, so that the agent has all of
		// it in order.
		out, err := in.d.buildFor(ctx, appCommandLimit, w, "/app", []string{"--env-file=" + file}, "set -e\nexec 2>&1\n"+command)
		if err == nil {
			return nil
		}
		// The script sends the output of the command to the standard output ("exec 2>&1"), so
		// a text on the standard error comes from systemd-run, podman or the entrypoint on the
		// host. With no output on the standard output, the command did not start, or it
		// gave no output. podman gives the status 125 when it fails itself.
		status := exitStatusOf(err)
		if status == "" || strings.TrimSpace(out) == "" && (status == podmanFailed || hostError(err) != "") {
			return errors.New(in.hide(commandError(fmt.Sprintf("the build command %d", n), err).Error()))
		}
		return in.commandFailed("build", n, status, out)
	})
}

// podmanFailed is the exit status of podman run and podman exec when podman itself fails, and
// not the command in the container.
const podmanFailed = "125"

// appStarted is the record of the start of the app in the progress.
const appStarted = "start"

// start sets the start command of a Node.js or Python app, and starts the website again with
// no stop, as SetRuntime does. A PHP website has no start command.
//
// The website always starts again, also when its command is already the start command of the
// app: the container started before the unpack, so it serves the welcome page of the image. The
// progress records the start, so a run again after a restart of the agent does not start the
// website again.
func (in *appInstall) start(ctx context.Context) error {
	if in.app.PHP() || slices.Contains(in.p.Done, appStarted) {
		return nil
	}
	site, err := in.d.appSite(in.websiteID)
	if err != nil {
		return err
	}
	w := proto.Clone(site.Website).(*agentv1.Website)
	w.Command = []string{"sh", "-c", in.app.Start}
	// The step "Check the app" checks the health path of the app for startTimeout seconds
	// after the start, so the start does not wait for an answer on "/" (appReady).
	inner, err := in.d.runtimeChange(&agentv1.WebsiteRequest{JobId: in.jobID, Website: w}, nil, appReady)
	if err != nil {
		return err
	}
	for _, s := range inner.Steps {
		if err := s.Do(ctx); err != nil {
			if inner.OnFailure != nil {
				inner.OnFailure(context.WithoutCancel(ctx))
			}
			return fmt.Errorf("%s: %w", s.Name, err)
		}
	}
	in.p.Done = append(in.p.Done, appStarted)
	return in.save()
}

// appReady is the readiness check of the new container of an app in the start. It does not
// wait: the app check (check) follows the start.
func appReady(context.Context, int) error { return nil }

// checkStart checks a Node.js or Python app after its start. A PHP app gets no check before its
// setup, because a setup command can make the document root.
func (in *appInstall) checkStart(ctx context.Context) error {
	if in.app.PHP() {
		return nil
	}
	return in.check(ctx)
}

// check waits until the health path of the app gives a status from 200 to 399 and, with
// healthContains, the start of the answer has the text. It waits for at most startTimeout
// seconds. The request goes to the port of the container with the name of the website, so the
// maintenance page of the edge proxy does not change the check.
func (in *appInstall) check(ctx context.Context) error {
	site, err := in.d.appSite(in.websiteID)
	if err != nil {
		return err
	}
	seconds, err := strconv.Atoi(in.app.StartTimeout)
	if err != nil {
		return fmt.Errorf("the start timeout %q of the app is not a number", in.app.StartTimeout)
	}
	health := in.d.AppHealth
	if health == nil {
		health = in.d.httpAppHealth
	}
	end := time.Now().Add(time.Duration(seconds) * time.Second)
	for {
		status, body, err := health(ctx, site.Port, in.domain, in.app.Health)
		var last string
		switch {
		case err != nil:
			last = "the app did not answer"
		case status < 200 || status > 399:
			last = fmt.Sprintf("the status was %d", status)
		case in.app.HealthContains != "" && !bytes.Contains(body, []byte(in.app.HealthContains)):
			last = fmt.Sprintf("the answer did not contain %q", in.app.HealthContains)
		default:
			return nil
		}
		if !time.Now().Add(appHealthEvery).Before(end) {
			if err != nil {
				slog.Warn("the health check of an app", "website", in.websiteID, "err", err)
			}
			return fmt.Errorf("the app did not pass the health check of %s in %d seconds: %s", in.app.Health, seconds, last)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(appHealthEvery):
		}
	}
}

// httpAppHealth requests a path of a website on its port on quadlet.ServiceAddress, as
// HTTPHealth does, and gives the status and the first 64 KiB of the answer.
func (d *Deps) httpAppHealth(ctx context.Context, port int, hostname, path string) (int, []byte, error) {
	ctx, cancel := context.WithTimeout(ctx, 10*time.Second)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "http://"+net.JoinHostPort(quadlet.ServiceAddress, strconv.Itoa(port))+path, nil)
	if err != nil {
		return 0, nil, err
	}
	req.Host = hostname
	req.Header.Set("User-Agent", "cloudfactory-agent/health")
	// The edge proxy terminates TLS. Without this header, many applications redirect to https.
	req.Header.Set("X-Forwarded-Proto", "https")
	client := &http.Client{
		// Only root can connect to the port of a website (DialLocal).
		Transport: &http.Transport{DisableKeepAlives: true, DialContext: func(ctx context.Context, _, address string) (net.Conn, error) {
			return d.DialLocal(ctx, address)
		}},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
	resp, err := client.Do(req)
	if err != nil {
		return 0, nil, err
	}
	defer resp.Body.Close()
	body, err := io.ReadAll(io.LimitReader(resp.Body, appHealthBody))
	if err != nil {
		return 0, nil, err
	}
	return resp.StatusCode, body, nil
}

// appSetupScript is containerScript with the file of the variables of the install ($5). With
// a sixth argument, the command runs through that program: the start script of the image.
const appSetupScript = `{ timeout -k 10 "$(($1 + 30))" podman exec --env-file "$5" --workdir /app "$2" ${6:+"$6"} sh -c 'if command -v timeout >/dev/null 2>&1; then exec timeout -k 10 "$0" sh -c "$1"; fi; exec sh -c "$1"' "$1" "$4" 2>&1; echo "cf-exit:$?"; } | tail -c "$3"`

// appEntrypoint is the start script of the Node.js and Python images (images/node/cf-app,
// images/python/cf-app). It goes to CF_APP_DIR and puts the programs of the dependencies in
// the PATH. The setup commands run through it, so they have the PATH of the start command. It
// serves the welcome page only for CF_WELCOME or for the default start command, never for a
// setup command.
const appEntrypoint = "/usr/local/bin/cf-app"

// setup runs the setup commands in the container of the website. Only they get the password
// of the administrator.
func (in *appInstall) setup(ctx context.Context) error {
	if len(in.app.Setup) == 0 {
		return nil
	}
	site, err := in.d.appSite(in.websiteID)
	if err != nil {
		return err
	}
	user := site.UnixUser
	file, err := in.d.writeUserFile(ctx, user, in.d.appFiles(user), "setup.env", envFile(in.appEnv(site.Website, true)))
	if err != nil {
		return commandError("write the variables of the setup", err)
	}
	uid, err := in.d.Host.LookupUID(user)
	if err != nil {
		return err
	}
	container := quadlet.Website{UnixUser: user, Suffix: site.Suffix}.ContainerName()
	return in.runCommands("setup", in.app.Setup, func(n int, command string) error {
		ctx, cancel := context.WithTimeout(ctx, appCommandLimit+time.Minute)
		defer cancel()
		// "tail" reads 4 times the size that the agent keeps, as in runInContainer.
		argv := []string{"-u", user, "--", "env", "XDG_RUNTIME_DIR=/run/user/" + strconv.Itoa(uid),
			"sh", "-c", appSetupScript, "sh", strconv.Itoa(validate.MaxAppCommandSeconds), container, strconv.Itoa(4 * appOutputMax), command, file}
		if quadlet.IsApp(site.Website.GetRuntime()) {
			argv = append(argv, appEntrypoint)
		}
		out, err := in.d.Run.Run(ctx, "runuser", argv...)
		m := containerExit.FindStringSubmatch(out)
		switch {
		case m == nil && err != nil:
			return errors.New(in.hide(commandError(fmt.Sprintf("the setup command %d", n), err).Error()))
		case m == nil:
			return fmt.Errorf("the setup command %d gave no exit status", n)
		case m[2] == "0":
			return nil
		case m[2] == "124":
			return fmt.Errorf("the setup command %d did not end in %d minutes; the agent stopped it", n, validate.MaxAppCommandSeconds/60)
		case m[2] == podmanFailed && strings.HasPrefix(m[1], "Error: "):
			// podman exec failed, not the command. Its output comes from the host.
			return fmt.Errorf("the setup command %d did not start in the container of the website: %s", n, lastLines(sitelogs.Clean(in.hide(m[1])), 600))
		}
		output := m[1]
		if len(out) >= 4*appOutputMax {
			// "tail" cut the output, maybe in a secret. The agent removes the first line, so
			// that no part of a secret stays.
			_, output, _ = strings.Cut(output, "\n")
		}
		return in.commandFailed("setup", n, m[2], output)
	})
}

// appCleanUp removes the files of the variables, the archives and the progress of an install.
func (d *Deps) appCleanUp(ctx context.Context, unixUser, websiteID string) error {
	var errs []error
	if _, err := d.asUser(ctx, unixUser, "", "rm", "-rf", "--", d.appFiles(unixUser)); err != nil {
		errs = append(errs, commandError("remove the files of the variables", err))
	}
	return errors.Join(append(errs, d.removeAppData(websiteID))...)
}

// removeAppData removes the archives and the progress of an install of a website from
// DataDir. DeleteWebsite uses it too: an install that nothing continues, for example after
// the panel failed its job, leaves these files.
func (d *Deps) removeAppData(websiteID string) error {
	err := os.RemoveAll(d.appArchives(websiteID))
	if rerr := os.Remove(d.appProgressFile(websiteID)); rerr != nil && !errors.Is(rerr, fs.ErrNotExist) {
		err = errors.Join(err, rerr)
	}
	return err
}

// stopFailedApp stops the container of a website after a failed install, as SetWebsitePower
// does, and records the stop in the state. It does not change the edge route: the edge proxy
// keeps the maintenance page of the install (docs/packs.md#when-the-install-fails).
func (d *Deps) stopFailedApp(ctx context.Context, websiteID string) error {
	site, err := d.State.Get(websiteID)
	if err != nil || site == nil || site.Website == nil || site.Stopped {
		return err
	}
	site.Stopped = true
	u := d.unit(site.Website, site.Port, site.Suffix)
	u.Stopped = true
	if _, err := d.Host.WriteUnit(site.UnixUser, u.UnitName(), quadlet.ContainerUnit(u)); err != nil {
		return err
	}
	if _, err := d.Host.Systemctl(ctx, site.UnixUser, "daemon-reload"); err != nil {
		return err
	}
	if _, err := d.Host.Systemctl(ctx, site.UnixUser, "stop", u.ServiceName()); err != nil {
		return err
	}
	return d.State.Put(site)
}
