package actions

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"log/slog"
	"path/filepath"
	"slices"
	"strings"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The publish of a staging copy to its live site (FR-205, FR-206). The live site and the copy
// are websites of one customer on this server. The job:
//
//  1. Saves a restore point of the live site, as before an update.
//  2. Copies the files of the copy and a dump of its database to the home directory of the live
//     user. The copy user reads the copy, and the live user writes the files. The website and
//     SFTP cannot read the home directory.
//  3. Replaces the files and the database of the live site, and replaces the addresses of the
//     copy with the address of the live site. wp-config.php of the live site stays, so the
//     live site keeps its database, its object cache and its constants.
//  4. Checks the live site.
//
// When step 3 or 4 fails, the agent puts back the restore point. The restore point has no
// uploads, so a restore does not remove the uploads that the publish added.
//
// When the agent stops during a job, the job runs again from its first step (jobs.go). Before
// step 3 changes the live site, the agent writes the ID of the job in the directory of the
// publish. When the job runs again and finds its ID there, the agent first puts back the
// restore point of the first try. Thus the new restore point is not a restore point of a
// half-published site. The directory stays until the end of the job.

const (
	// wpPublishDir is the directory of the files and the dump of the copy in the home directory
	// of the live user.
	wpPublishDir = ".cf-wordpress-publish"
	// wpSignInOption is the option of the sign-in links (signInOption). A sign-in link of the
	// copy must not open the live site.
	wpSignInOption = signInOption
	// wpPublishMark is the file in wpPublishDir with the ID of the job that changes the live
	// site.
	wpPublishMark = "started"
	// wpEarlierTry is in the error of a job that changed the live site in an earlier try. The
	// panel reads it (WordPressPublish::EARLIER_TRY).
	wpEarlierTry = "an earlier try of the publish changed the live site"
)

// wpPublishKeep are the files in the document root of the live site that the publish does not
// change. The copy has its own wp-config.php: its database and its object cache.
var wpPublishKeep = []string{"wp-config.php"}

// wpPublishExclude are the files in the document root of the copy that do not go to the live
// site. .maintenance is the maintenance mode of WordPress during an update of the copy.
var wpPublishExclude = []string{"wp-config.php", ".maintenance"}

// checkPublish checks a request to publish a staging copy.
func checkPublish(req *agentv1.PublishStagingCopyRequest) error {
	errs := []error{validate.ID(req.GetWebsiteId()), validate.ID(req.GetCopyId())}
	if strings.EqualFold(req.GetWebsiteId(), req.GetCopyId()) {
		errs = append(errs, errors.New("the staging copy and the live site must be two websites"))
	}
	db := req.GetCopyDatabase().GetName() != ""
	if !req.GetFiles() && !db {
		errs = append(errs, errors.New("the publish has nothing to publish: send the files, the database or both"))
	}
	if req.GetUploads() && !req.GetFiles() {
		errs = append(errs, errors.New("the uploads go with the files"))
	}
	if db && req.GetDatabase().GetName() == "" {
		errs = append(errs, errors.New("the database of the copy needs the database of the live site"))
	}
	if _, err := wpHost(req.GetUrl()); err != nil || !strings.HasPrefix(req.GetUrl(), "https://") {
		errs = append(errs, errors.New("the address of the live site must be https:// and a domain"))
	}
	if len(req.GetFromUrls()) > 10 {
		errs = append(errs, errors.New("the panel can send 10 addresses of the copy"))
	}
	for _, u := range req.GetFromUrls() {
		_, err := wpHost(u)
		errs = append(errs, err)
	}
	return errors.Join(errs...)
}

// wpPublish is the state of a publish between its steps.
type wpPublish struct {
	// to is the host of the live site, and hosts are the hosts of the copy in its database.
	to    string
	hosts []string
	// public is the value of blog_public of the live site.
	public string
}

// PublishStagingCopy publishes the WordPress site of a staging copy to its live site.
func (d *Deps) PublishStagingCopy(req *agentv1.PublishStagingCopyRequest) (jobs.Job, error) {
	if err := checkPublish(req); err != nil {
		return jobs.Job{}, err
	}
	db := req.GetCopyDatabase().GetName() != ""
	var before, after wpInventory
	var p wpPublish
	// resumed tells that an earlier try of the job changed the live site, and that the agent put
	// back its restore point.
	var resumed bool
	// guarded runs a step that changes the live site. When it fails, the restore point goes
	// back.
	guarded := func(do func(ctx context.Context, live *Site) error) func(ctx context.Context) error {
		return func(ctx context.Context) error {
			live, err := d.wordpressSite(req.GetWebsiteId())
			if err != nil {
				return err
			}
			err = do(ctx, live)
			if err == nil {
				return nil
			}
			s, name, derr := d.wpDatabase(live, req.GetDatabase())
			if derr == nil {
				derr = d.putBackRestorePoint(context.WithoutCancel(ctx), live, s, name)
			}
			if derr != nil {
				return fmt.Errorf("%w; the agent could not put back the restore point: %v", err, derr)
			}
			return fmt.Errorf("%w; the agent put back the restore point", err)
		}
	}
	steps := []jobs.Step{
		{Name: "Check the sites", Do: func(ctx context.Context) error {
			// An earlier try of the job can have changed the live site. Its restore point goes
			// back before the checks of the copy, which can be stopped now.
			live, err := d.wordpressSite(req.GetWebsiteId())
			if err != nil {
				return err
			}
			if resumed, err = d.resumePublish(ctx, req, live); err != nil {
				return err
			}
			live, cp, err := d.publishSites(req)
			if err != nil {
				return err
			}
			if err := errors.Join(d.checkWPCLI(ctx, live), d.checkWPCLI(ctx, cp)); err != nil {
				return err
			}
			if db {
				if p, err = d.publishHosts(ctx, req, live, cp); err != nil {
					return err
				}
			}
			before, err = d.checkWordPress(ctx, live)
			return err
		}},
		{Name: "Save a restore point", Do: func(ctx context.Context) error {
			live, err := d.wordpressSite(req.GetWebsiteId())
			if err != nil {
				return err
			}
			s, name, err := d.wpDatabase(live, req.GetDatabase())
			if err != nil {
				return err
			}
			return d.saveRestorePoint(ctx, live, s, name)
		}},
		{Name: "Prepare the copy", Do: func(ctx context.Context) error {
			live, cp, err := d.publishSites(req)
			if err != nil {
				return err
			}
			return d.preparePublish(ctx, req, live, cp)
		}},
		{Name: "Publish the copy", Do: guarded(func(ctx context.Context, live *Site) error {
			return d.publishCopy(ctx, req, live, p)
		})},
		{Name: "Health check", Do: guarded(func(ctx context.Context, live *Site) error {
			if err := d.wpHealthCheck(ctx, live, req.GetHealthCheck(), "the publish"); err != nil {
				return err
			}
			var err error
			if after, err = d.checkWordPress(ctx, live); err != nil {
				return err
			}
			d.removePublishDir(ctx, live)
			return nil
		})},
	}
	// The panel reads from the error that the visitors could see the copy (WordPressPublish).
	for i := range steps[:3] {
		do := steps[i].Do
		steps[i].Do = func(ctx context.Context) error {
			err := do(ctx)
			if err != nil && resumed {
				return fmt.Errorf("%w; %s, and the agent put back the restore point", err, wpEarlierTry)
			}
			return err
		}
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Long: true, Steps: steps,
		// The files and the dump of the copy can be large. A failed publish removes them.
		OnFailure: func(ctx context.Context) {
			if live, err := d.wordpressSite(req.GetWebsiteId()); err == nil {
				d.removePublishDir(ctx, live)
			}
		},
		Result: func() map[string]any {
			return map[string]any{"before": before.result(), "wordpress": after.result()}
		}}, nil
}

// publishSites gives the live site and the staging copy of a publish: two running PHP websites
// of one customer on this server, with two website users.
func (d *Deps) publishSites(req *agentv1.PublishStagingCopyRequest) (*Site, *Site, error) {
	live, err := d.wordpressSite(req.GetWebsiteId())
	if err != nil {
		return nil, nil, err
	}
	cp, err := d.wordpressSite(req.GetCopyId())
	if err != nil {
		return nil, nil, fmt.Errorf("the staging copy: %w", err)
	}
	if live.UnixUser == cp.UnixUser {
		return nil, nil, errors.New("the staging copy and the live site have the same website user")
	}
	a, errA := d.customerOf(live.ID, "")
	b, errB := d.customerOf(cp.ID, "")
	if err := errors.Join(errA, errB); err != nil {
		return nil, nil, err
	}
	if a != b {
		return nil, nil, errors.New("the staging copy and the live site are not websites of one customer")
	}
	// The databases must be databases of their websites.
	if _, _, err := d.wpDatabase(live, req.GetDatabase()); err != nil {
		return nil, nil, err
	}
	if _, _, err := d.wpDatabase(cp, req.GetCopyDatabase()); err != nil {
		return nil, nil, fmt.Errorf("the database of the staging copy: %w", err)
	}
	return live, cp, nil
}

// publishHosts reads the addresses before a publish of the database. The host of the live site
// is the host of its home option, so that the live site keeps its address, for example with
// "www.". The hosts of the copy are the addresses from the panel and the addresses in the
// database of the copy.
func (d *Deps) publishHosts(ctx context.Context, req *agentv1.PublishStagingCopyRequest, live, cp *Site) (wpPublish, error) {
	p := wpPublish{}
	p.to, _ = wpHost(req.GetUrl())
	out, err := d.wp(ctx, live, "", append([]string{"option", "get", "home"}, wpMaintenance...)...)
	if err != nil {
		return p, fmt.Errorf("WordPress does not operate in the live site: %w", err)
	}
	if h, err := wpHost(strings.TrimSpace(out)); err == nil {
		p.to = h
	}
	out, err = d.wp(ctx, live, "", append([]string{"option", "get", "blog_public"}, wpMaintenance...)...)
	if err != nil {
		return p, err
	}
	p.public = "1"
	if strings.TrimSpace(out) == "0" {
		p.public = "0"
	}
	for _, u := range req.GetFromUrls() {
		if h, err := wpHost(u); err == nil {
			p.hosts = append(p.hosts, h)
		}
	}
	for _, option := range []string{"home", "siteurl"} {
		out, err := d.wp(ctx, cp, "", append([]string{"option", "get", option}, wpMaintenance...)...)
		if err != nil {
			return p, fmt.Errorf("WordPress does not operate in the staging copy: %w", err)
		}
		if h, err := wpHost(strings.TrimSpace(out)); err == nil {
			p.hosts = append(p.hosts, h)
		}
	}
	p.hosts = slices.DeleteFunc(p.hosts, func(h string) bool { return h == p.to })
	// The longest host first: www.staging.acme.example before staging.acme.example.
	slices.SortFunc(p.hosts, func(a, b string) int { return cmp.Or(len(b)-len(a), strings.Compare(a, b)) })
	p.hosts = slices.Compact(p.hosts)
	return p, nil
}

// resumePublish puts back the restore point when an earlier try of the job changed the live
// site, and tells if it did. The files of the earlier try go.
func (d *Deps) resumePublish(ctx context.Context, req *agentv1.PublishStagingCopyRequest, live *Site) (bool, error) {
	out, err := d.asUser(ctx, live.UnixUser, "", "sh", "-c", `cat -- "$1" 2>/dev/null; exit 0`, "sh", filepath.Join(d.publishDir(live), wpPublishMark))
	if err != nil || strings.TrimSpace(out) != req.GetJobId() {
		return false, nil
	}
	s, name, err := d.wpDatabase(live, req.GetDatabase())
	if err == nil {
		err = d.putBackRestorePoint(ctx, live, s, name)
	}
	if err != nil {
		return false, fmt.Errorf("%s, and the agent could not put back the restore point: %w", wpEarlierTry, err)
	}
	d.removePublishDir(ctx, live)
	return true, nil
}

// publishDir gives the directory of the files and the dump of the copy on the host.
func (d *Deps) publishDir(live *Site) string {
	return filepath.Join(d.Host.Home(live.UnixUser), wpPublishDir)
}

// removePublishDir removes the files and the dump of the copy.
func (d *Deps) removePublishDir(ctx context.Context, live *Site) {
	if _, err := d.asUser(ctx, live.UnixUser, "", "rm", "-rf", "--", d.publishDir(live)); err != nil {
		slog.Warn("remove the files of a publish", "website", live.ID, "err", err)
	}
}

// preparePublish copies the files of the copy, with no uploads and no caches, and a dump of
// its database to the home directory of the live user. The copy and the live site do not
// change.
func (d *Deps) preparePublish(ctx context.Context, req *agentv1.PublishStagingCopyRequest, live, cp *Site) error {
	dir := d.publishDir(live)
	if _, err := d.asUser(ctx, live.UnixUser, "", "sh", "-c", `umask 077 && rm -rf "$1" && mkdir "$1"`, "sh", dir); err != nil {
		return commandError("make the directory of the publish", err)
	}
	write := func(file string) []string {
		return []string{"runuser", "-u", live.UnixUser, "--", "sh", "-c", `umask 077 && cat > "$1"`, "sh", filepath.Join(dir, file)}
	}
	if req.GetFiles() {
		read := []string{"runuser", "-u", cp.UnixUser, "--", "tar", "-C", d.siteRoot(cp), "--anchored"}
		for _, e := range wpPublishExclude {
			read = append(read, "--exclude=./"+e)
		}
		for _, k := range wpKeep {
			read = append(read, "--exclude=./wp-content/"+k)
		}
		if err := d.Run.Pipe(ctx, append(read, "-czf", "-", "."), write("files.tar.gz")); err != nil {
			return commandError("copy the files of the staging copy", err)
		}
	}
	if req.GetCopyDatabase().GetName() != "" {
		s, name, err := d.wpDatabase(cp, req.GetCopyDatabase())
		if err != nil {
			return err
		}
		dump, err := d.dumpCommand(ctx, s, name)
		if err != nil {
			return err
		}
		if err := d.Run.Pipe(ctx, dump, write("database.sql")); err != nil {
			return commandError("copy the database of the staging copy", err)
		}
	}
	return nil
}

// publishCopy replaces the files and the database of the live site with the files and the dump
// of the copy.
func (d *Deps) publishCopy(ctx context.Context, req *agentv1.PublishStagingCopyRequest, live *Site, p wpPublish) error {
	// The object cache stays as it is now, as after a restore point: wp-config.php stays, but
	// the drop-in and the plugin come from the copy (wordpress_object_cache.go).
	cache, known := d.objectCacheNow(ctx, live)
	dir := d.publishDir(live)
	if _, err := d.asUser(ctx, live.UnixUser, req.GetJobId()+"\n", "sh", "-c", `umask 077 && cat > "$1"`, "sh", filepath.Join(dir, wpPublishMark)); err != nil {
		return commandError("mark the publish", err)
	}
	if req.GetFiles() {
		if err := d.replaceFiles(ctx, live, dir, wpPublishKeep); err != nil {
			return commandError("publish the files", err)
		}
		if req.GetUploads() {
			if err := d.publishUploads(ctx, req, live); err != nil {
				return err
			}
		}
		// Keep the object cache configuration of the live site before running WP-CLI
		// commands against the replaced files, so a staging copy with a different object
		// cache setting cannot break publishAddresses or leave stale drop-in config.
		if known {
			if err := d.keepObjectCacheConfig(ctx, live, cache); err != nil {
				return err
			}
		}
	}
	if s, name, err := d.wpDatabase(live, req.GetDatabase()); err != nil {
		return err
	} else if req.GetCopyDatabase().GetName() != "" {
		if err := d.replaceDatabase(ctx, live, s, name, filepath.Join(dir, "database.sql")); err != nil {
			return err
		}
		if err := d.publishAddresses(ctx, live, p); err != nil {
			return err
		}
	}
	var err error
	if known && !req.GetFiles() {
		err = d.keepObjectCacheConfig(ctx, live, cache)
	}
	if known && err == nil {
		err = d.keepObjectCachePlugin(ctx, live, cache)
	}
	// Flush after restoring the live object cache drop-in so the Valkey cache is cleared
	// even when the staging copy had object caching turned off.
	if _, ferr := d.wp(ctx, live, "", append([]string{"cache", "flush"}, wpMaintenance...)...); ferr != nil {
		slog.Warn("no flush of the object cache after the publish", "website", live.ID, "err", ferr)
	}
	if err != nil {
		return err
	}
	if req.GetFiles() {
		// The must-use plugin of the page cache has the purge token of each website: the live
		// site gets its own plugin again.
		d.syncCachePlugin(ctx, live)
	}
	return nil
}

// publishUploads adds the uploads of the copy to the uploads of the live site. A file of the
// copy replaces the file of the live site with the same name. The copy user reads the copy,
// and the live user writes the files.
func (d *Deps) publishUploads(ctx context.Context, req *agentv1.PublishStagingCopyRequest, live *Site) error {
	cp, err := d.wordpressSite(req.GetCopyId())
	if err != nil {
		return fmt.Errorf("the staging copy: %w", err)
	}
	from := filepath.Join(d.siteRoot(cp), "wp-content", "uploads")
	to := filepath.Join(d.siteRoot(live), "wp-content", "uploads")
	if _, err := d.asUser(ctx, cp.UnixUser, "", "test", "-d", from); err != nil {
		// The copy has no uploads.
		return nil
	}
	if _, err := d.asUser(ctx, live.UnixUser, "", "sh", "-c", `[ ! -L "$1" ] && mkdir -p "$1"`, "sh", to); err != nil {
		return errors.New("wp-content/uploads of the live site is a symbolic link or not a directory, so the agent does not publish the uploads")
	}
	read := []string{"runuser", "-u", cp.UnixUser, "--", "tar", "-C", from, "-cf", "-", "."}
	extract := []string{"runuser", "-u", live.UnixUser, "--", "tar", "-C", to, "-xf", "-"}
	if err := d.Run.Pipe(ctx, read, extract); err != nil {
		return commandError("publish the uploads", err)
	}
	return nil
}

// publishAddresses replaces the addresses of the copy in the database of the live site. The
// replace is plain, as for the staging copy (wpReplaceHosts): the publish thus gives back the
// addresses that StageWordPress changed. The live site then gets its value of blog_public,
// and no sign-in link of the copy.
func (d *Deps) publishAddresses(ctx context.Context, live *Site, p wpPublish) error {
	if len(p.hosts) > 0 {
		if err := d.wpReplaceHosts(ctx, live, p.hosts, p.to, false); err != nil {
			return err
		}
	}
	// The object cache has the options from before the publish, and the import and the replace
	// changed the database only. With the old value in the cache, "option update" sees no
	// change and writes nothing. An object cache that does not connect has nothing to flush.
	if _, err := d.wp(ctx, live, "", append([]string{"cache", "flush"}, wpMaintenance...)...); err != nil {
		slog.Warn("no flush of the object cache before the options of the publish", "website", live.ID, "err", err)
	}
	if _, err := d.wp(ctx, live, "", append([]string{"option", "update", "blog_public", p.public}, wpMaintenance...)...); err != nil {
		return err
	}
	// The option is not there when the copy has no sign-in link.
	if _, err := d.wp(ctx, live, "", append([]string{"option", "delete", wpSignInOption}, wpMaintenance...)...); err != nil {
		slog.Info("no sign-in link of the copy in the live site", "website", live.ID, "err", err)
	}
	return nil
}
