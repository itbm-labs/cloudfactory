package actions

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"os"
	"path"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"google.golang.org/protobuf/proto"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/images"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// CheckWebsite checks each value of a website before the agent uses it.
func CheckWebsite(w *agentv1.Website) error {
	if w == nil {
		return errors.New("the request has no website")
	}
	errs := []error{validate.ID(w.GetId()), validate.UnixUser(w.GetUnixUser()), validate.Image(w.GetImage()), validate.Digest(w.GetImageDigest()),
		validate.DocumentRoot(w.GetDocumentRoot()), validate.Command(w.GetCommand()), validate.Port(w.GetContainerPort())}
	if spec, ok := quadlet.RuntimeOf(w.GetRuntime()); !ok {
		errs = append(errs, fmt.Errorf("the runtime %q is not valid", w.GetRuntime()))
	} else if spec.App() && len(w.GetCommand()) == 0 {
		// An application runtime runs the start command of the customer.
		errs = append(errs, fmt.Errorf("a %s website needs a start command", w.GetRuntime()))
	}
	for _, e := range w.GetExtensions() {
		errs = append(errs, validate.Extension(e))
	}
	for k, v := range w.GetPhpIni() {
		errs = append(errs, validate.PHPIni(k, v))
	}
	if w.GetPhpWorkers() > validate.MaxPhpWorkers {
		errs = append(errs, fmt.Errorf("a website can have %d PHP workers", validate.MaxPhpWorkers))
	}
	if len(w.GetEnvironment()) > validate.MaxEnvironmentVariables {
		errs = append(errs, fmt.Errorf("a website can have %d environment variables", validate.MaxEnvironmentVariables))
	}
	for k, v := range w.GetEnvironment() {
		errs = append(errs, envNameOf(w.GetRuntime(), k), validate.EnvValue(v))
	}
	primary := 0
	for _, d := range w.GetDomains() {
		errs = append(errs, validate.Domain(d.GetName()))
		switch d.GetKind() {
		case "primary":
			primary++
		case "redirect", "alias":
		default:
			errs = append(errs, fmt.Errorf("the domain kind %q is not valid", d.GetKind()))
		}
	}
	// CF-03: the panel sends only verified domains, so a new website can have no domain yet.
	if primary > 1 {
		errs = append(errs, errors.New("a website must have one primary domain"))
	}
	if primary == 0 && len(w.GetDomains()) > 0 {
		errs = append(errs, errors.New("a website with domains must have a primary domain"))
	}
	// A worker has no public address.
	if w.GetWorker() && len(w.GetDomains()) > 0 {
		errs = append(errs, errors.New("a worker cannot have domains"))
	}
	// A route with a path prefix shares its domain with other websites. A redirect domain
	// would send all paths of the domain to one of them.
	if w.GetRoutePath() != "" {
		errs = append(errs, validate.RoutePath(w.GetRoutePath()))
		for _, d := range w.GetDomains() {
			if d.GetKind() == "redirect" {
				errs = append(errs, errors.New("a website with a route path cannot have a redirect domain"))
			}
		}
	}
	errs = append(errs, checkLimits(w.GetLimits()), checkSecurity(w.GetSecurity()), checkEdge(w.GetEdge()), checkContainerImage(w))
	_, err := instanceKey(w.GetDatabaseInstance())
	return errors.Join(append(errs, err)...)
}

// The largest limits that the agent accepts. They are far above each real server.
const (
	maxVCPUs       = 1024
	maxMemoryBytes = 1 << 50
	maxProcesses   = 1 << 22
)

// checkLimits makes sure that a website has limits. A website with no CPU, memory or process
// limit could use the full server (adversarial review, finding G2-04).
func checkLimits(l *agentv1.Limits) error {
	v := l.GetVcpus()
	if !(v > 0 && v <= maxVCPUs) || l.GetMemoryBytes() <= 0 || l.GetMemoryBytes() > maxMemoryBytes || l.GetProcesses() <= 0 || l.GetProcesses() > maxProcesses {
		return errors.New("the limits of CPU, memory and processes must be more than zero")
	}
	if l.GetDiskBytes() < 0 || l.GetDiskIoBytesPerSecond() < 0 || l.GetDiskIops() < 0 || l.GetInodes() < 0 {
		return errors.New("the limits of the disk must not be negative")
	}
	return nil
}

// checkOwner makes sure that a request for a website has the Unix user that the agent recorded
// for the website, and that no other website has this Unix user (adversarial review, finding
// G2-05). The panel sends the two values, and the agent does not trust that they agree.
func (d *Deps) checkOwner(websiteID, unixUser string) error {
	sites, err := d.State.All()
	if err != nil {
		return err
	}
	for _, site := range sites {
		if site.ID == websiteID && site.UnixUser != "" && site.UnixUser != unixUser {
			return errors.New("the Unix user of the request is not the Unix user of this website")
		}
		if site.ID != websiteID && site.UnixUser == unixUser {
			return errors.New("a different website has this Unix user")
		}
	}
	return nil
}

func imageRef(w *agentv1.Website) string {
	if w.GetImageDigest() != "" {
		return w.GetImage() + "@" + w.GetImageDigest()
	}
	return w.GetImage()
}

// shared reports whether the website uses the shared image store. A custom image stays in the
// storage of the website user, so that other customers never see it.
func (d *Deps) shared(w *agentv1.Website) bool {
	return d.Images != nil && !quadlet.IsCustom(w.GetRuntime()) && images.Shareable(imageRef(w))
}

// pullImage pulls the image of a website. The signature policy of Podman
// (/etc/containers/policy.json) refuses an image with no valid signature (FR-1101). A runtime
// image goes in the shared store once for all websites. A new website with an image that the
// server has already starts with no pull (NFR-03).
func (d *Deps) pullImage(ctx context.Context, w *agentv1.Website) error {
	if isBuiltImage(w.GetImage()) {
		return d.ensureBuiltImage(ctx, w)
	}
	if w.GetContainerImage() != nil {
		return d.pullContainerImage(ctx, w)
	}
	if d.shared(w) {
		return d.Images.Ensure(ctx, imageRef(w))
	}
	_, err := d.Host.Podman(ctx, w.GetUnixUser(), userPull(d.Images != nil, imageRef(w))...)
	return err
}

// userPull gives the Podman arguments for a pull by a website user: a custom image, or an
// image with no digest.
func userPull(sharedStore bool, ref string) []string {
	return ownStorage(sharedStore, "pull", "--quiet", ref)
}

// ownStorage gives the Podman arguments of a website user that puts a full copy of an image in
// the storage of the user: a pull, or a load of an OCI archive (imagebuilds.go).
//
// With a shared image store, the storage settings of a website user have the shared stores.
// Podman finds a layer of the new image there, for example the empty layer that most images
// have, and copies it. The copy fails, because the user cannot read all files of a layer that
// root pulled ("tar-split.gz: permission denied"). A storage option on the command line
// replaces all storage options of the settings file. Thus the command does not use the shared
// stores, and the user gets a full copy of the image. The option is the mount program of the
// settings file (images.Store).
func ownStorage(sharedStore bool, args ...string) []string {
	if !sharedStore {
		return args
	}
	return append([]string{"--storage-opt", "overlay.mount_program=" + images.FuseOverlayfs}, args...)
}

// removeOldImage removes the previous image of a website from the storage of the website user,
// after a runtime change. That is a custom image, or a copy from before the shared store. The
// shared store keeps its images, and the user cannot remove them. An error does not stop the
// job: the old image only uses disk space.
func (d *Deps) removeOldImage(ctx context.Context, unixUser, oldRef, newRef string) {
	// The image of a release stays while the release stays (imagebuilds.go).
	if oldRef == "" || oldRef == newRef || isBuiltImage(oldRef) {
		return
	}
	id, err := d.Host.Podman(ctx, unixUser, "image", "inspect", "--format", "{{.Id}}", oldRef)
	if err != nil {
		return // The user does not have the image.
	}
	// Podman cannot remove an image of the shared store, and gives an error. So remove the
	// image only when the user has its own copy.
	own, err := d.Host.Podman(ctx, unixUser, "images", "--noheading", "--no-trunc", "--filter", "readonly=false", "--format", "{{.ID}}")
	if err != nil {
		slog.Warn("find the old image of a website", "user", unixUser, "image", oldRef, "err", err)
		return
	}
	id = strings.TrimPrefix(strings.TrimSpace(id), "sha256:")
	for _, f := range strings.Fields(own) {
		if strings.TrimPrefix(f, "sha256:") != id {
			continue
		}
		if _, err := d.Host.Podman(ctx, unixUser, "rmi", "--ignore", id); err != nil {
			slog.Warn("remove the old image of a website", "user", unixUser, "image", oldRef, "err", err)
		}
	}
}

// PruneImages removes the shared images that no website and no database server on the server
// uses. An error does not stop a job: it only keeps an image for longer.
func (d *Deps) PruneImages() {
	if d.Images == nil {
		return
	}
	sites, err := d.State.All()
	if err != nil {
		slog.Warn("remove unused images", "err", err)
		return
	}
	var refs []string
	for _, s := range sites {
		if s.Website != nil && !quadlet.IsCustom(s.Website.GetRuntime()) {
			refs = append(refs, imageRef(s.Website))
		}
	}
	if err := d.Images.Prune(append(refs, d.unitImages()...)); err != nil {
		slog.Warn("remove unused images", "err", err)
	}
}

// unitImages gives the image of each Quadlet unit of the Unix users of this server: the
// websites and the database servers. The shared image store keeps these images.
//
// A database server uses the image of an agent version. After an update of the agent, a
// database server keeps the image of the earlier version until the agent writes its unit
// again and starts it again. Its container must not lose the files of that image before.
func (d *Deps) unitImages() []string {
	files, err := filepath.Glob(filepath.Join(d.Host.UnitRoot, "*", "*.container"))
	if err != nil {
		return nil
	}
	var out []string
	for _, file := range files {
		b, err := os.ReadFile(file)
		if err != nil {
			continue
		}
		for _, line := range strings.Split(string(b), "\n") {
			if image, ok := strings.CutPrefix(line, "Image="); ok && image != "" {
				out = append(out, image)
			}
		}
	}
	return out
}

// ShareImages starts the shared image store when the agent starts. It links the storage
// configuration of each website user, also of the websites from before the shared store. Such
// a website keeps its own copy of its image until its next runtime change, which uses the
// shared store and removes the copy.
func (d *Deps) ShareImages(ctx context.Context) error {
	if d.Images == nil {
		return nil
	}
	if err := d.Images.Init(ctx); err != nil {
		return err
	}
	sites, err := d.State.All()
	if err != nil {
		return err
	}
	var errs []error
	for _, s := range sites {
		errs = append(errs, d.Host.LinkStorageConfig(ctx, s.UnixUser))
	}
	d.PruneImages()
	return errors.Join(errs...)
}

func primaryDomain(w *agentv1.Website) string {
	for _, d := range w.GetDomains() {
		if d.GetKind() == "primary" {
			return d.GetName()
		}
	}
	return ""
}

// documentRoot gives the directory in the container that the web server serves.
func documentRoot(w *agentv1.Website) string {
	if w.GetDocumentRoot() == "" {
		return "/app/public"
	}
	return path.Join("/app", w.GetDocumentRoot())
}

// isPHP reports whether the runtime of a website is a PHP runtime, with a php.ini file.
func isPHP(w *agentv1.Website) bool {
	return quadlet.IsPHP(w.GetRuntime())
}

// envPath is the environment file of a container of a website (envFile).
func (d *Deps) envPath(unixUser, suffix string) string {
	return filepath.Join(d.Host.ConfigDir(unixUser), "env"+suffix)
}

// envFile gives the environment file of a website for Podman: one line "NAME=value" for each
// variable, in the order of the names. Podman takes the rest of the line after "=" as the
// value, with no quotes. The input rules refuse a line feed in a value.
func envFile(env map[string]string) string {
	names := make([]string, 0, len(env))
	for k := range env {
		names = append(names, k)
	}
	slices.Sort(names)
	var b strings.Builder
	for _, k := range names {
		b.WriteString(k + "=" + env[k] + "\n")
	}
	return b.String()
}

// writeSiteFiles writes the files of a container of a website before the agent writes its
// unit: the php.ini of a PHP runtime and the environment file.
func (d *Deps) writeSiteFiles(ctx context.Context, w *agentv1.Website, suffix string) error {
	if isPHP(w) {
		if err := d.writeIni(ctx, w.GetUnixUser(), suffix, quadlet.PHPIni(w.GetPhpVersion(), w.GetExtensions(), w.GetPhpIni(), w.GetLimits().GetMemoryBytes())); err != nil {
			return err
		}
	}
	if len(w.GetEnvironment()) > 0 {
		return d.writeEnv(ctx, w.GetUnixUser(), suffix, envFile(w.GetEnvironment()))
	}
	// A website that had variables keeps no file with their old values (adversarial review,
	// finding G2-11).
	if _, err := os.Lstat(d.envPath(w.GetUnixUser(), suffix)); err == nil {
		return d.writeEnv(ctx, w.GetUnixUser(), suffix, "")
	}
	return nil
}

func (d *Deps) iniPath(unixUser, suffix string) string {
	return filepath.Join(d.Host.ConfigDir(unixUser), "php"+suffix+".ini")
}

func (d *Deps) unit(w *agentv1.Website, port int, suffix string) quadlet.Website {
	l := w.GetLimits()
	return quadlet.Website{
		ID: w.GetId(), Name: primaryDomain(w), UnixUser: w.GetUnixUser(), Image: imageRef(w), Port: port,
		SiteDir: d.Host.AppDir(w.GetUnixUser()), IniFile: d.iniPath(w.GetUnixUser(), suffix),
		Runtime: w.GetRuntime(), WorkerMode: w.GetWorkerMode(), PHPWorkers: int(w.GetPhpWorkers()), Gvisor: d.runtime(), Suffix: suffix,
		DocumentRoot: documentRoot(w), ContainerPort: int(w.GetContainerPort()), Command: w.GetCommand(), Worker: w.GetWorker(),
		EnvFile: envFileOf(d, w, suffix),
		// The database host names of the container point to the database containers of the
		// customer of the website.
		DatabaseAddress: d.databaseAddress(w.GetId()),
		HostsFile:       d.hostsFileOf(w.GetUnixUser()),
		LogFile:         d.logFile(w.GetUnixUser()),
		Limits:          quadlet.Limits{VCPUs: l.GetVcpus(), MemoryBytes: l.GetMemoryBytes(), Processes: l.GetProcesses(), DiskIOBytesPerSecond: l.GetDiskIoBytesPerSecond(), DiskIOPS: l.GetDiskIops(), Device: d.ioDevice(w.GetUnixUser())},
	}
}

// envFileOf gives the environment file of the unit, or "" for a website with no variables.
func envFileOf(d *Deps, w *agentv1.Website, suffix string) string {
	if len(w.GetEnvironment()) == 0 {
		return ""
	}
	return d.envPath(w.GetUnixUser(), suffix)
}

func (d *Deps) site(w *agentv1.Website, port int) caddy.Site {
	s := caddy.Site{WebsiteID: w.GetId(), Port: port, Primary: primaryDomain(w), Path: w.GetRoutePath(), Security: edgeSecurity(w.GetSecurity())}
	for _, dom := range w.GetDomains() {
		if dom.GetKind() == "redirect" {
			s.Redirects = append(s.Redirects, dom.GetName())
		} else {
			s.Hosts = append(s.Hosts, dom.GetName())
		}
	}
	applyEdge(&s, w.GetEdge())
	return s
}

// startContainer writes the php.ini and the unit, and starts the container.
func (d *Deps) startContainer(ctx context.Context, w *agentv1.Website, port int, suffix string) error {
	u := d.unit(w, port, suffix)
	if err := d.writeSiteFiles(ctx, w, suffix); err != nil {
		return err
	}
	if _, err := d.Host.WriteUnit(w.GetUnixUser(), u.UnitName(), quadlet.ContainerUnit(u)); err != nil {
		return err
	}
	if _, err := d.Host.Systemctl(ctx, w.GetUnixUser(), "daemon-reload"); err != nil {
		return err
	}
	_, err := d.Host.Systemctl(ctx, w.GetUnixUser(), "restart", u.ServiceName())
	return err
}

func (d *Deps) stopContainer(ctx context.Context, unixUser, suffix string) error {
	u := quadlet.Website{UnixUser: unixUser, Suffix: suffix}
	if _, err := d.Host.Systemctl(ctx, unixUser, "stop", u.ServiceName()); err != nil {
		return err
	}
	if err := d.Host.RemoveUnit(unixUser, u.UnitName()); err != nil {
		return err
	}
	_, err := d.Host.Systemctl(ctx, unixUser, "daemon-reload")
	return err
}

// ready reports whether a website answers. Any status below 500 means that the container
// operates. The application can still need setup, for example a new WordPress.
func (d *Deps) ready(ctx context.Context, port int, hostname string) error {
	status, err := d.Health(ctx, port, hostname)
	if err != nil {
		return err
	}
	if status >= 500 {
		return fmt.Errorf("status %d", status)
	}
	return nil
}

// waitReady waits until the website answers on its port.
func (d *Deps) waitReady(ctx context.Context, port int, hostname string) error {
	timeout := d.ReadyTimeout
	if timeout == 0 {
		timeout = 90 * time.Second
	}
	deadline := time.Now().Add(timeout)
	var err error
	for {
		if err = d.ready(ctx, port, hostname); err == nil {
			return nil
		}
		if time.Now().After(deadline) {
			return fmt.Errorf("the website did not answer in %s: %w", timeout, err)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(time.Second):
		}
	}
}

// workerSettle is the time that the container of a worker must operate before the agent
// reports that it started. A command that stops immediately, for example a command with a
// wrong name, fails the job in this time.
const workerSettle = 5 * time.Second

// waitSite waits until the container of a website operates. A website must answer on its
// port. A worker serves no HTTP: its service must be active, and stay active for a short time.
func (d *Deps) waitSite(ctx context.Context, w *agentv1.Website, port int, suffix string) error {
	if !w.GetWorker() {
		return d.waitReady(ctx, port, primaryDomain(w))
	}
	settle := workerSettle
	if d.ReadyTimeout > 0 && d.ReadyTimeout < settle {
		settle = d.ReadyTimeout
	}
	service := quadlet.Website{UnixUser: w.GetUnixUser(), Suffix: suffix}.ServiceName()
	for end := time.Now().Add(settle); ; {
		// systemd starts a container again after it stops (Restart=always). Between two
		// starts, the service is not active.
		if _, err := d.Host.Systemctl(ctx, w.GetUnixUser(), "is-active", service); err != nil {
			return fmt.Errorf("the container of the worker does not operate. Examine the start command and the logs: %w", err)
		}
		if !time.Now().Before(end) {
			return nil
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(min(time.Second, settle)):
		}
	}
}

// healthFailed starts the error of a failed watch. The panel shows the error to the owner of
// the website (DeployController::errorFor).
const healthFailed = "the health check failed after the switch"

// watch checks the website for some time after a change. A check passes when the website
// gives the expected status, for example 200. The watch fails when the share of failed checks
// is more than maxErrorRate (FR-1104, FR-1105).
func (d *Deps) watch(ctx context.Context, port int, hostname string, hc *agentv1.HealthCheck) error {
	seconds := time.Duration(hc.GetSeconds()) * time.Second
	if d.MaxWatch > 0 && seconds > d.MaxWatch {
		seconds = d.MaxWatch
	}
	if seconds <= 0 {
		return nil
	}
	// Batch 1, finding 6: about 30 checks, so that one slow answer does not fail the watch.
	interval := max(seconds/30, time.Second)
	var checks, failed int
	var last error
	for end := time.Now().Add(seconds); time.Now().Before(end); {
		checks++
		status, err := d.Health(ctx, port, hostname)
		switch {
		case err != nil:
		case hc.GetStatus() != 0 && status != int(hc.GetStatus()):
			err = fmt.Errorf("status %d, not %d", status, hc.GetStatus())
		case hc.GetStatus() == 0 && status >= 500:
			// With no expected status, a redirect or a login page passes. A server error fails.
			err = fmt.Errorf("status %d", status)
		}
		if err != nil {
			failed++
			last = err
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(interval):
		}
	}
	if checks > 0 && float64(failed)/float64(checks) > hc.GetMaxErrorRate() {
		return fmt.Errorf("%s: %d of %d checks failed, last error: %v", healthFailed, failed, checks, last)
	}
	return nil
}

// CreateWebsite makes the user, the network and the container, and adds the edge route.
func (d *Deps) CreateWebsite(req *agentv1.WebsiteRequest) (jobs.Job, error) {
	w := req.GetWebsite()
	if err := CheckWebsite(w); err != nil {
		return jobs.Job{}, err
	}
	if req.GetCopyFrom() != "" {
		if err := errors.Join(validate.ID(req.GetCopyFrom()), validate.UnixUser(req.GetCopyFromUnixUser())); err != nil {
			return jobs.Job{}, err
		}
		src, err := d.State.Get(req.GetCopyFrom())
		if err != nil {
			return jobs.Job{}, err
		}
		if src == nil || src.UnixUser != req.GetCopyFromUnixUser() {
			return jobs.Job{}, errors.New("the source website of the copy does not match this server's state")
		}
		srcInst, err := instanceKey(src.Website.GetDatabaseInstance())
		dstInst, err2 := instanceKey(w.GetDatabaseInstance())
		if err != nil || err2 != nil || srcInst != dstInst {
			return jobs.Job{}, errors.New("the source website of the copy belongs to a different customer")
		}
	}
	if err := errors.Join(checkCopies(req), checkDefaultPage(req.GetDefaultPage())); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(w.GetId(), w.GetUnixUser()); err != nil {
		return jobs.Job{}, err
	}
	user := w.GetUnixUser()
	// The customer of the website. The value was checked in CheckWebsite.
	instance, _ := instanceKey(w.GetDatabaseInstance())
	var port int
	var dnsHere bool
	valkeyNumbers := map[string]any{}
	return jobs.Job{ID: req.GetJobId(), Key: w.GetId(), Long: req.GetCopyFrom() != "", Steps: []jobs.Step{
		{Name: "Create Unix user", Do: func(ctx context.Context) error {
			// The website can use the database servers of its customer from its first step.
			if err := d.useDatabases(instance, w.GetId()); err != nil {
				return err
			}
			// On a server with no user quotas, the new user gets a disk image with the size
			// of the disk limit (sitedisk.go).
			if err := d.ensureWebsiteUser(ctx, user, max(w.GetLimits().GetDiskBytes(), 0), max(w.GetLimits().GetInodes(), 0)); err != nil {
				return err
			}
			if err := d.applyDiskQuota(ctx, user, w.GetLimits()); err != nil {
				return err
			}
			if req.GetCopyFrom() == "" {
				d.writeDefaultPage(ctx, w, req.GetDefaultPage())
				return nil
			}
			// A staging copy (FR-205) or a clone starts with the files of the source website.
			// CF-05: the source user reads and the new user writes, so root never follows a link
			// that a tenant made.
			from := d.Host.AppDir(req.GetCopyFromUnixUser())
			to := d.Host.AppDir(user)
			if err := d.Run.Pipe(ctx,
				[]string{"runuser", "-u", req.GetCopyFromUnixUser(), "--", "tar", "--create", "--file=-", "--directory=" + from, "--", "."},
				[]string{"runuser", "-u", user, "--", "tar", "--extract", "--file=-", "--directory=" + to, "--no-same-owner", "--preserve-permissions"},
			); err != nil {
				return err
			}
			// The copy also gets the image that the source built from its Dockerfile.
			return d.copyBuiltImage(ctx, req.GetCopyFrom(), req.GetCopyFromUnixUser(), w)
		}},
		{Name: "Copy databases", Do: func(ctx context.Context) error {
			if err := d.copyDatabases(ctx, req, valkeyNumbers); err != nil {
				return err
			}
			// A WordPress copy connects to its database copy (wordpress_staging.go).
			return d.connectWordPressCopy(ctx, req, valkeyNumbers)
		}},
		{Name: "Pull and check image signature", Do: func(ctx context.Context) error {
			return d.pullImage(ctx, w)
		}},
		{Name: "Start container in gVisor", Do: func(ctx context.Context) error {
			// One step: a new website gets a free port, and the state records it.
			var err error
			if port, err = d.State.Reserve(&Site{ID: w.GetId(), UnixUser: user, Website: w}); err != nil {
				return err
			}
			// The firewall lets the new website connect to the database servers of its
			// customer, and to no other database servers.
			if err := d.syncDatabaseAccess(ctx); err != nil {
				return err
			}
			if err := d.startContainer(ctx, w, port, ""); err != nil {
				return err
			}
			return d.waitSite(ctx, w, port, "")
		}},
		{Name: "Configure edge proxy", Do: func(ctx context.Context) error {
			if err := d.Edge.EnsureBase(ctx); err != nil {
				return err
			}
			if err := d.ensureAccessLog(w.GetId()); err != nil {
				return err
			}
			return d.Edge.Apply(ctx, d.site(w, port))
		}},
		{Name: "Get TLS certificate", Do: func(ctx context.Context) error {
			// Caddy gets the certificate when the DNS of the domain points to this server.
			dnsHere = d.DNSPointsHere(ctx, primaryDomain(w))
			return nil
		}},
	}, Result: func() map[string]any {
		result := map[string]any{"port": port, "dnsPointsHere": dnsHere}
		if len(valkeyNumbers) > 0 {
			// The database number of each new Valkey database of a staging copy.
			result["valkey"] = valkeyNumbers
		}
		return result
	}}, nil
}

// defaultPage is the first page of a new PHP website. The images have the same page in
// /app/public (images/frankenphp/index.php), but the directory of the website covers it, so
// a new website gave only an empty 404 answer.
const defaultPage = `<?php
// The default page of a new website. Upload your files to replace it.
header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="en-GB">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Website is ready</title>
<body style="font-family: system-ui, sans-serif; max-width: 40rem; margin: 4rem auto; padding: 0 1rem">
<h1>This website is ready</h1>
<p>Cloudfactory made this page. Upload your files with SFTP to replace it.</p>
<p>PHP <?= htmlspecialchars(PHP_VERSION) ?></p>
</body>
</html>
`

// writeDefaultPage puts the default page in the document root of a new PHP website, when the
// directory is empty: the page from the panel (defaultPageFile), or the built-in page. The
// website user writes the file: root does not write in a directory
// that a tenant controls (CF-05). A website can operate with no page, so an error is only in
// the log.
func (d *Deps) writeDefaultPage(ctx context.Context, w *agentv1.Website, page string) {
	if !isPHP(w) || (w.GetDocumentRoot() != "" && w.GetDocumentRoot() != "public") {
		return
	}
	dir := filepath.Join(d.Host.AppDir(w.GetUnixUser()), "public")
	if _, err := d.Run.RunInput(ctx, defaultPageFile(page), "runuser", "-u", w.GetUnixUser(), "--", "sh", "-c",
		`[ -n "$(ls -A "$1" 2>/dev/null)" ] || cat >"$1/index.php"`, "sh", dir); err != nil {
		slog.Warn("no default page for the new website", "website", w.GetId(), "err", err)
	}
}

// checkCopies checks the databases and the users of a staging copy. Each source database
// belongs to the source website, and each new name starts with the Unix user of the copy.
func checkCopies(req *agentv1.WebsiteRequest) error {
	if (len(req.GetCopyDatabases()) > 0 || len(req.GetCopyUsers()) > 0 || len(req.GetDatabaseServers()) > 0) && req.GetCopyFrom() == "" {
		return errors.New("only a staging copy copies databases")
	}
	var errs []error
	user := req.GetWebsite().GetUnixUser()
	for _, s := range req.GetDatabaseServers() {
		errs = append(errs, checkDatabaseServer(s))
		if s.GetId() == "" || s.GetCustomer() != req.GetWebsite().GetDatabaseInstance() {
			errs = append(errs, errors.New("each database server of a staging copy is a database server of the customer of the copy"))
		}
	}
	for _, c := range req.GetCopyDatabases() {
		_, from := serverKey(c.GetFromServer())
		_, to := serverKey(c.GetToServer())
		errs = append(errs, sqlEngine(c.GetEngine()), from, to)
		errs = append(errs, validate.TenantDatabaseName(req.GetCopyFromUnixUser(), c.GetFrom()), validate.TenantDatabaseName(user, c.GetTo()))
	}
	for _, u := range req.GetCopyUsers() {
		// A user of the engine Valkey is a new, empty Valkey database with the name of the user.
		if err := checkEngine(u.GetEngine()); err != nil {
			errs = append(errs, err)
		}
		_, err := serverKey(u.GetDatabaseServer())
		errs = append(errs, err, validate.TenantDatabaseName(user, u.GetName()))
		if validate.DatabasePassword(u.GetPassword()) != nil {
			errs = append(errs, errors.New("the database password must have 16 to 64 letters and digits"))
		}
	}
	return errors.Join(append(errs, checkWordPressCopy(req))...)
}

// copyDatabase makes the database toName in the database server to, when it is not there, and
// loads a dump of the database fromName of the database server from into it. The two database
// servers can be different. The dump goes from the dump client to the restore client, not
// through the agent, and it loads as a temporary user with access to the new database only
// (CF-06).
func (d *Deps) copyDatabase(ctx context.Context, from dbServer, fromName string, to dbServer, toName string) error {
	if isManaged(to.Engine) {
		if err := d.copyPackDatabase(ctx, from, fromName, to, toName); err != nil {
			return fmt.Errorf("copy %s to %s: %w", fromName, toName, err)
		}
		return nil
	}
	drv, err := sqlOf(to.Engine)
	if err != nil {
		return err
	}
	// A job that runs again after a restart finds the database of its first run.
	if err := drv.ensureDatabase(ctx, d, to, toName); err != nil {
		return err
	}
	// The extensions that the dump does not have (docs/databases.md).
	extensions, err := d.dumpExtensions(ctx, from, fromName)
	if err != nil {
		return fmt.Errorf("copy %s to %s: %w", fromName, toName, err)
	}
	err = d.restoreDump(ctx, to, toName, extensions, func(ctx context.Context, client []string) error {
		dump, err := d.dumpCommand(ctx, from, fromName)
		if err != nil {
			return err
		}
		// The dump goes through the filter, as a stream. For MariaDB it is withoutDefiners:
		// the user of the restore cannot make an object for the definer of the source
		// (finding G3-02).
		return d.pipeFiltered(ctx, dump, client, drv.dumpFilter())
	})
	if err != nil {
		return fmt.Errorf("copy %s to %s: %w", fromName, toName, err)
	}
	return nil
}

// copyDatabases copies each database of the source website into a new database of the staging
// copy (FR-205), and makes the users of the copy. The copy never uses the databases of the
// source. The new databases are in database servers of the customer of the copy.
//
// Valkey has no copy of the data: the data of a cache is for one website. A copy user of the
// engine Valkey makes a new, empty Valkey database with the name of the user. valkeyNumbers
// gets the database number of each one.
func (d *Deps) copyDatabases(ctx context.Context, req *agentv1.WebsiteRequest, valkeyNumbers map[string]any) error {
	id := req.GetWebsite().GetId()
	for _, s := range req.GetDatabaseServers() {
		if _, err := d.ensureServer(ctx, s, false); err != nil {
			return err
		}
	}
	for _, c := range req.GetCopyDatabases() {
		from, err := d.server(req.GetCopyFrom(), c.GetFromServer(), c.GetEngine())
		if err != nil {
			return err
		}
		to, err := d.server(id, c.GetToServer(), c.GetEngine())
		if err != nil {
			return err
		}
		if err := d.copyDatabase(ctx, from, c.GetFrom(), to, c.GetTo()); err != nil {
			return err
		}
	}
	for _, u := range req.GetCopyUsers() {
		srv, err := d.server(id, u.GetDatabaseServer(), u.GetEngine())
		if err != nil {
			return err
		}
		engine := u.GetEngine()
		if isNumbered(engine) {
			number, err := d.valkeyCreate(ctx, srv, u.GetName(), req.GetWebsite().GetUnixUser()+"_", u.GetPassword())
			if err != nil {
				return err
			}
			valkeyNumbers[u.GetName()] = number
			continue
		}
		if isManaged(engine) {
			databases := []packAccess{}
			for _, c := range req.GetCopyDatabases() {
				if c.GetEngine() == engine && strings.EqualFold(c.GetToServer(), u.GetDatabaseServer()) {
					databases = append(databases, packAccess{Name: c.GetTo(), Access: "readwrite"})
				}
			}
			// A job that runs again after a restart finds the user of its first run, and sets
			// it again.
			if err := (packDriver{}).setUser(ctx, d, srv, u.GetName(), u.GetPassword(), databases); err != nil {
				return err
			}
			continue
		}
		host, err := mariaHost("website")
		if err != nil {
			return err
		}
		if err := d.dropUser(ctx, srv, u.GetName()); err != nil {
			return err
		}
		if err := d.createUser(ctx, srv, u.GetName(), u.GetPassword(), host, "website"); err != nil {
			return err
		}
		var b strings.Builder
		for _, c := range req.GetCopyDatabases() {
			if c.GetEngine() == engine && strings.EqualFold(c.GetToServer(), u.GetDatabaseServer()) {
				b.WriteString(grantSQL(engine, u.GetName(), host, c.GetTo(), "readwrite"))
			}
		}
		if b.Len() > 0 {
			if _, err := d.sql(ctx, srv, b.String()); err != nil {
				return err
			}
		}
	}
	return nil
}

// SetRuntime changes the image or the PHP settings with no stop (FR-1108). The agent starts
// a second container, checks it, sends traffic to it, and only then stops the old container.
// If a check fails, the old container continues to serve the website (FR-1105).
func (d *Deps) SetRuntime(req *agentv1.WebsiteRequest) (jobs.Job, error) {
	return d.runtimeChange(req, nil, nil)
}

// runtimeChange gives the job of SetRuntime. When keep is not nil, a health check that fails
// after the switch does not fail the job: the website keeps the new container, and keep gets
// the error. A deploy with a database migration uses it (FR-1009).
//
// When ready is not nil, the step "Health check" uses it in place of waitSite to wait for the
// new container on its port. The install of an app uses it: the app has its own health path
// and time limit.
func (d *Deps) runtimeChange(req *agentv1.WebsiteRequest, keep func(error), ready func(ctx context.Context, port int) error) (jobs.Job, error) {
	w := req.GetWebsite()
	if err := CheckWebsite(w); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(w.GetId(), w.GetUnixUser()); err != nil {
		return jobs.Job{}, err
	}
	user := w.GetUnixUser()
	// The customer of the website. The value was checked in CheckWebsite.
	instance, _ := instanceKey(w.GetDatabaseInstance())
	hostname := primaryDomain(w)
	var old *Site
	var newPort int
	var newSuffix string
	var movedFrom string
	switched := false
	// committed is true when the state has the new container as the container of the website.
	committed := false
	return jobs.Job{ID: req.GetJobId(), Key: w.GetId(), Steps: []jobs.Step{
		{Name: "Check image signature", Do: func(ctx context.Context) error {
			var err error
			if old, err = d.State.Get(w.GetId()); err != nil {
				return err
			}
			if old == nil {
				return errors.New("the agent does not know this website; create it first")
			}
			// A transfer: the website goes to a different customer. The firewall and the hosts
			// file give it the database servers of the new customer, and the new container gets
			// the address of that customer.
			if known, _, err := d.State.WebsiteDatabases(w.GetId()); err != nil {
				return err
			} else if known != instance && req.GetTransfer() {
				if err := d.moveDatabases(instance, w.GetId()); err != nil {
					return err
				}
				movedFrom = known
				if err := d.syncDatabaseAccess(ctx); err != nil {
					return err
				}
			}
			return d.pullImage(ctx, w)
		}},
		{Name: "Start new container on a copy", Do: func(ctx context.Context) error {
			if old.Stopped {
				// Batch 1, finding 7: a stopped website stays stopped. The agent writes the new
				// unit, and the website uses it at the next start.
				newPort, newSuffix = old.Port, old.Suffix
				u := d.unit(w, newPort, newSuffix)
				u.Stopped = true
				if err := d.writeSiteFiles(ctx, w, newSuffix); err != nil {
					return err
				}
				if _, err := d.Host.WriteUnit(user, u.UnitName(), quadlet.ContainerUnit(u)); err != nil {
					return err
				}
				if _, err := d.Host.Systemctl(ctx, user, "daemon-reload"); err != nil {
					return err
				}
				if err := d.State.Put(&Site{ID: w.GetId(), UnixUser: user, Port: newPort, Suffix: newSuffix, Website: w, Stopped: true, BandwidthBlocked: old.BandwidthBlocked}); err != nil {
					return err
				}
				committed = true
				// A website that is a network member answers on its new port.
				d.syncNetworkLater(ctx)
				return nil
			}
			newSuffix = "-b"
			if old.Suffix == "-b" {
				newSuffix = ""
			}
			// The state records the second port, so that a change of a different website at
			// the same time does not get it (audit finding B6).
			var err error
			if newPort, err = d.State.ReserveNext(w.GetId()); err != nil {
				return err
			}
			return d.startContainer(ctx, w, newPort, newSuffix)
		}},
		{Name: "Health check", Do: func(ctx context.Context) error {
			if old.Stopped {
				return nil
			}
			if ready != nil {
				return ready(ctx, newPort)
			}
			return d.waitSite(ctx, w, newPort, newSuffix)
		}},
		{Name: "Switch traffic", Do: func(ctx context.Context) error {
			if old.Stopped {
				return nil
			}
			// A website with a bandwidth block keeps the block on the new port.
			if err := d.Edge.Apply(ctx, d.edgeSite(&Site{Port: newPort, BandwidthBlocked: old.BandwidthBlocked}, w)); err != nil {
				return err
			}
			switched = true
			// A worker serves no HTTP, so it has no health check after the switch.
			if w.GetWorker() {
				return nil
			}
			err := d.watch(ctx, newPort, hostname, req.GetHealthCheck())
			if err != nil && keep != nil && ctx.Err() == nil {
				keep(err)
				return nil
			}
			return err
		}},
		{Name: "Stop old container", Do: func(ctx context.Context) error {
			if old.Stopped {
				return nil
			}
			if err := d.State.Put(&Site{ID: w.GetId(), UnixUser: user, Port: newPort, Suffix: newSuffix, Website: w, BandwidthBlocked: old.BandwidthBlocked}); err != nil {
				return err
			}
			// From here, the website uses the new container. If the old container does not
			// stop, the job fails, but the new container continues.
			committed = true
			// A website that is a network member answers on its new port.
			d.syncNetworkLater(ctx)
			if err := d.stopContainer(ctx, user, old.Suffix); err != nil {
				return err
			}
			d.removeOldImage(ctx, user, imageRef(old.Website), imageRef(w))
			d.PruneImages()
			return nil
		}},
	}, OnFailure: func(ctx context.Context) {
		if committed {
			return
		}
		if movedFrom != "" {
			if err := d.moveDatabases(movedFrom, w.GetId()); err != nil {
				slog.Error("restore the database ownership of the website", "website", w.GetId(), "err", err)
			} else if err := d.syncDatabaseAccess(ctx); err != nil {
				slog.Error("restore the database access of the website", "website", w.GetId(), "err", err)
			}
		}
		if old == nil || newPort == 0 || old.Stopped {
			return
		}
		// The job has failed already. The agent logs an error of the rollback.
		if switched {
			if err := d.Edge.Apply(ctx, d.edgeSite(old, old.Website)); err != nil {
				slog.Error("send the website to the old container again", "website", w.GetId(), "err", err)
			}
		}
		if err := d.stopContainer(ctx, user, newSuffix); err != nil {
			slog.Error("stop the new container", "website", w.GetId(), "err", err)
		}
		if err := d.State.ReleaseNext(w.GetId()); err != nil {
			slog.Error("give back the port of the new container", "website", w.GetId(), "err", err)
		}
	}}, nil
}

// DeleteWebsite removes the container, the network, the edge route, the databases and the user.
func (d *Deps) DeleteWebsite(req *agentv1.DeleteWebsiteRequest) (jobs.Job, error) {
	errs := []error{validate.ID(req.GetWebsiteId()), validate.UnixUser(req.GetUnixUser())}
	for _, db := range append(slices.Clone(req.GetDatabases()), req.GetDatabaseUsers()...) {
		_, err := serverKey(db.GetDatabaseServer())
		errs = append(errs, err, validate.TenantDatabaseName(req.GetUnixUser(), db.GetName()))
		if err := checkEngine(db.GetEngine()); err != nil {
			errs = append(errs, err)
		}
	}
	if err := errors.Join(errs...); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), req.GetUnixUser()); err != nil {
		return jobs.Job{}, err
	}
	user := req.GetUnixUser()
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Stop container", Do: func(ctx context.Context) error {
			site, err := d.State.Get(req.GetWebsiteId())
			if err != nil || site == nil {
				return err
			}
			// A first attempt can remove the Unix user and then fail. The user manager is
			// gone then, and there is no container to stop (audit finding B7).
			if _, err := d.Host.LookupUID(user); err != nil {
				return nil
			}
			// The sessions stop their commands in the container before it stops.
			d.closeSiteSessions(sessionsOfSite(req.GetWebsiteId()), "The website was removed.")
			// A website whose unit is not there cannot stop. The removal of the Unix user
			// stops all its services, so the job continues (adversarial review, finding
			// G2-03).
			if err := d.stopContainer(ctx, user, site.Suffix); err != nil {
				slog.Warn("stop the container of a website that the agent removes", "website", req.GetWebsiteId(), "err", err)
			}
			return nil
		}},
		{Name: "Remove edge proxy route", Do: func(ctx context.Context) error {
			if err := d.Edge.Remove(ctx, req.GetWebsiteId()); err != nil {
				return err
			}
			// The edge proxy has no route for the website now, so no entry comes after this.
			if err := d.removeLogForwarding(req.GetWebsiteId()); err != nil {
				return err
			}
			if err := d.removeVisitorStats(req.GetWebsiteId()); err != nil {
				return err
			}
			if d.AccessLogs != nil {
				return d.AccessLogs.Remove(req.GetWebsiteId())
			}
			return nil
		}},
		{Name: "Remove Unix user", Do: func(ctx context.Context) error {
			// The names of the databases start with the Unix user. Remove them, so that a later
			// website with the same Unix user does not get them (CF-01).
			instance, _, err := d.State.WebsiteDatabases(req.GetWebsiteId())
			if err != nil {
				return err
			}
			// A container that the server does not have has nothing to remove, for example a
			// database server that the customer removed. The job can run again after the record
			// of the website went, so it does not use the record to find the containers.
			for _, u := range req.GetDatabaseUsers() {
				srv, ok := d.existingServer(u.GetDatabaseServer(), u.GetEngine())
				if !ok {
					continue
				}
				if err := d.dropUser(ctx, srv, u.GetName()); err != nil {
					return err
				}
			}
			for _, db := range req.GetDatabases() {
				srv, ok := d.existingServer(db.GetDatabaseServer(), db.GetEngine())
				if !ok {
					continue
				}
				if drv, ok := sqlDriverOf(srv.Engine); ok {
					if q := drv.removeSQL(db.GetName()); q != "" {
						if _, err := d.sql(ctx, srv, q); err != nil {
							return err
						}
					}
				}
				if err := d.dropDatabase(ctx, srv, db.GetName()); err != nil {
					return err
				}
			}
			if err := d.removeDumps(ctx, user); err != nil {
				return err
			}
			if err := d.removeSftpKeys(ctx, user); err != nil {
				return err
			}
			if err := d.removeWebsiteUser(ctx, user); err != nil {
				return err
			}
			// The archives and the progress of an install of an app that did not end. A file that
			// the agent cannot remove does not stop the removal of the website.
			if err := d.removeAppData(req.GetWebsiteId()); err != nil {
				slog.Warn("remove the files of an install of an app", "website", req.GetWebsiteId(), "err", err)
			}
			if err := d.State.Delete(req.GetWebsiteId()); err != nil {
				return err
			}
			// The database servers of the customer stay on this server.
			if err := d.releaseDatabases(instance, req.GetWebsiteId()); err != nil {
				return err
			}
			// A later website can get the UID of this one, so the firewall forgets the access
			// of this website. A server with no database servers of customers has no access
			// file.
			if _, err := os.Stat(filepath.Join(d.firewallDir(), databaseAccessFile)); instance != "" || err == nil {
				if err := d.syncDatabaseAccess(ctx); err != nil {
					return err
				}
			} else if err := d.syncNetwork(ctx); err != nil {
				// The job fails and the panel tries again: the firewall must not keep the
				// access of a UID that a later website can get (adversarial review, finding
				// G2-06).
				return err
			}
			d.PruneImages()
			return nil
		}},
	}}, nil
}

// SetWebsitePower starts, stops or restarts a website (FR-204).
func (d *Deps) SetWebsitePower(req *agentv1.SetWebsitePowerRequest) (jobs.Job, error) {
	if err := validate.ID(req.GetWebsiteId()); err != nil {
		return jobs.Job{}, err
	}
	action := req.GetPower()
	if action != "start" && action != "stop" && action != "restart" {
		return jobs.Job{}, fmt.Errorf("the power action %q is not valid", action)
	}
	if err := checkEdge(req.GetEdge()); err != nil {
		return jobs.Job{}, err
	}
	var site *Site
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Change container state", Do: func(ctx context.Context) error {
			var err error
			if site, err = d.State.Get(req.GetWebsiteId()); err != nil {
				return err
			}
			if site == nil {
				return errors.New("the agent does not know this website")
			}
			// The panel sends the current pages: a stop for a suspension gets the page of a
			// suspension (edge.go).
			if req.GetEdge() != nil {
				site.Website = withEdge(site.Website, req.GetEdge())
			}
			return d.power(ctx, site, action)
		}},
		{Name: "Health check", Do: func(ctx context.Context) error {
			if action == "stop" {
				return nil
			}
			return d.waitSite(ctx, site.Website, site.Port, site.Suffix)
		}},
	}}, nil
}

// power starts, stops or restarts the container of a website, and records the state. The unit
// of a stopped website has no [Install] section, so that systemd does not start it at boot.
func (d *Deps) power(ctx context.Context, site *Site, action string) error {
	wasStopped := site.Stopped
	site.Stopped = action == "stop"
	u := d.unit(site.Website, site.Port, site.Suffix)
	u.Stopped = site.Stopped
	if _, err := d.Host.WriteUnit(site.UnixUser, u.UnitName(), quadlet.ContainerUnit(u)); err != nil {
		return err
	}
	if _, err := d.Host.Systemctl(ctx, site.UnixUser, "daemon-reload"); err != nil {
		return err
	}
	if site.Stopped {
		// The sessions stop their commands in the container before it stops.
		d.closeSiteSessions(sessionsOfSite(site.ID), "The website stopped.")
	}
	if _, err := d.Host.Systemctl(ctx, site.UnixUser, action, u.ServiceName()); err != nil {
		return err
	}
	if err := d.State.Put(site); err != nil {
		return err
	}
	if site.Stopped == wasStopped {
		return nil
	}
	return d.applyStoppedPage(ctx, site)
}

// SetLimits changes the cgroup limits of a running website, and writes them to the unit for
// the next start (FR-202).
func (d *Deps) SetLimits(req *agentv1.SetLimitsRequest) (jobs.Job, error) {
	if err := validate.ID(req.GetWebsiteId()); err != nil {
		return jobs.Job{}, err
	}
	l := req.GetLimits()
	if err := checkLimits(l); err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Update cgroup limits", Do: func(ctx context.Context) error {
			site, err := d.State.Get(req.GetWebsiteId())
			if err != nil {
				return err
			}
			if site == nil {
				return errors.New("the agent does not know this website")
			}
			// The disk limit is first: a disk image that cannot become smaller stops the job
			// before a different limit changes.
			if err := d.changeDiskLimit(ctx, site, l.GetDiskBytes(), l.GetInodes()); err != nil {
				return err
			}
			w := proto.Clone(site.Website).(*agentv1.Website)
			w.Limits = l
			u := d.unit(w, site.Port, site.Suffix)
			u.Stopped = site.Stopped
			if _, err := d.Host.WriteUnit(site.UnixUser, u.UnitName(), quadlet.ContainerUnit(u)); err != nil {
				return err
			}
			if _, err := d.Host.Systemctl(ctx, site.UnixUser, "daemon-reload"); err != nil {
				return err
			}
			// The limits are on the cgroup of the service (quadlet.Runtime.GlobalArgs). A
			// stopped website has no service. It gets the limits from the unit at the next start.
			if !site.Stopped {
				args := append([]string{"set-property", "--runtime", u.ServiceName()}, quadlet.LimitProperties(u.Limits)...)
				if _, err := d.Host.Systemctl(ctx, site.UnixUser, args...); err != nil {
					return err
				}
			}
			site.Website = w
			return d.State.Put(site)
		}},
	}}, nil
}

// applyDiskQuota sets the user quota of a website user (FR-202), when the server has user
// quotas. With no user quotas, a website has a disk image (sitedisk.go), or the status report
// tells the panel that the server does not apply the disk limit.
//
// The function also sets the quota of a website with no disk limit, to remove a limit: the
// website can have a limit from an earlier plan, and a new user can get the UID of a user
// that the agent removed. The database servers have the same rule (setDiskQuota).
func (d *Deps) applyDiskQuota(ctx context.Context, unixUser string, l *agentv1.Limits) error {
	if d.QuotaMount == "" {
		return nil
	}
	return d.Host.SetDiskQuota(ctx, unixUser, d.QuotaMount, max(l.GetDiskBytes(), 0), max(l.GetInodes(), 0))
}

// AddDomain and RemoveDomain change the domains of a website (FR-401 to FR-403).
func (d *Deps) AddDomain(req *agentv1.DomainRequest) (jobs.Job, error) {
	return d.changeDomain(req, true)
}

func (d *Deps) RemoveDomain(req *agentv1.DomainRequest) (jobs.Job, error) {
	return d.changeDomain(req, false)
}

func (d *Deps) changeDomain(req *agentv1.DomainRequest, add bool) (jobs.Job, error) {
	if err := errors.Join(validate.ID(req.GetWebsiteId()), validate.Domain(req.GetDomain())); err != nil {
		return jobs.Job{}, err
	}
	if add && req.GetKind() != "redirect" && req.GetKind() != "alias" && req.GetKind() != "primary" {
		return jobs.Job{}, fmt.Errorf("the domain kind %q is not valid", req.GetKind())
	}
	route := jobs.Step{Name: "Add edge proxy route", Do: func(ctx context.Context) error {
		site, err := d.State.Get(req.GetWebsiteId())
		if err != nil {
			return err
		}
		if site == nil {
			return errors.New("the agent does not know this website")
		}
		w := proto.Clone(site.Website).(*agentv1.Website)
		var domains []*agentv1.Domain
		for _, dom := range w.GetDomains() {
			if dom.GetName() != req.GetDomain() {
				domains = append(domains, dom)
			}
		}
		// The panel adds the primary domain after the owner verifies it (CF-03). A website
		// has only one primary domain: a new primary domain makes the old one an alias.
		if add && req.GetKind() == "primary" {
			for i, dom := range domains {
				if dom.GetKind() == "primary" {
					domains[i] = &agentv1.Domain{Name: dom.GetName(), Kind: "alias"}
				}
			}
		}
		if add {
			domains = append(domains, &agentv1.Domain{Name: req.GetDomain(), Kind: req.GetKind()})
		}
		w.Domains = domains
		if err := d.Edge.Apply(ctx, d.edgeSite(site, w)); err != nil {
			return err
		}
		site.Website = w
		return d.State.Put(site)
	}}
	if !add {
		route.Name = "Remove edge proxy route"
		return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{route}}, nil
	}
	var dnsHere bool
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		route,
		{Name: "Check DNS", Do: func(ctx context.Context) error {
			dnsHere = d.DNSPointsHere(ctx, req.GetDomain())
			return nil
		}},
		// Caddy gets the certificate itself when the DNS points here (FR-404).
		{Name: "Get TLS certificate", Do: func(context.Context) error { return nil }},
	}, Result: func() map[string]any { return map[string]any{"dnsPointsHere": dnsHere} }}, nil
}

// envNameOf checks the name of an environment variable. A plugin that the panel runs (runtime
// "custom") gets names that start with CF_, for example CF_TOKEN (docs/plugins.md). The other
// websites cannot use these names, which are for the agent and the images.
func envNameOf(runtime, name string) error {
	if quadlet.IsCustom(runtime) && strings.HasPrefix(name, "CF_") {
		return validate.SecretName(name)
	}
	return validate.EnvName(name)
}
