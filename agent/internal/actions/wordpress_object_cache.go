package actions

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The object cache of a WordPress site (docs/wordpress.md#object-cache). The plugin Redis
// Object Cache keeps the results of the database queries of WordPress in a Valkey database of
// the website. The panel makes the database with its own user and password. The agent writes
// the connection to a block of wp-config.php between two marks, so that it can change and
// remove the block again. With WP_REDIS_GRACEFUL, WordPress continues with no object cache when
// Valkey is not available: without it, the drop-in of version 3 stops each page.

const (
	// objectCachePlugin is the slug of Redis Object Cache on WordPress.org.
	objectCachePlugin = "redis-cache"
	objectCacheBegin  = "// BEGIN Cloudfactory object cache. The panel writes these lines (docs/wordpress.md#object-cache)."
	objectCacheEnd    = "// END Cloudfactory object cache"
	// objectCacheUndoLimit is the time of the undo after a failed change.
	objectCacheUndoLimit = 5 * time.Minute
)

// objectCacheBlock finds the block of the panel in wp-config.php, with the line break after it.
var objectCacheBlock = regexp.MustCompile(`(?m)^[ \t]*// BEGIN Cloudfactory object cache\b[^\n]*\n(?:[^\n]*\n)*?[ \t]*// END Cloudfactory object cache[^\n]*(?:\n|$)`)

// objectCacheSettings finds a definition of a setting of Redis Object Cache that selects the
// Valkey server, the database, the client or the failure mode. When wp-config.php has one
// outside the block of the panel, the first definition wins in PHP, so the agent does not turn
// on the object cache.
var objectCacheSettings = regexp.MustCompile(`\b(?i:define)\s*\(\s*['"](WP_REDIS_(?:HOST|PORT|DATABASE|PASSWORD|USERNAME|SCHEME|PATH|SERVERS|CLUSTER|SHARDS|SENTINEL|CLIENT|GRACEFUL|DISABLED))['"]`)

// wpSettingsEnd finds the end of the settings in wp-config.php: the comment of the template of
// WordPress, or the line that loads wp-settings.php. The settings of the object cache must be
// before it, because wp-settings.php loads the drop-in.
var wpSettingsEnd = []*regexp.Regexp{
	regexp.MustCompile(`(?m)^[^\n]*That's all, stop editing`),
	regexp.MustCompile(`(?m)^[^\n]*\brequire(?:_once)?\s*\(?\s*ABSPATH\s*\.\s*['"]wp-settings\.php['"]`),
}

// objectCacheLines are the settings of the object cache in the block of the panel: the Valkey
// database of the website, or WP_REDIS_DISABLED for a site with no Valkey database. The user
// name has only letters, digits and "_", and the password only letters and digits, so they
// need no escape in single quotes.
func objectCacheLines(user, password string, port int32, number int) []string {
	if user == "" {
		return []string{"define( 'WP_REDIS_DISABLED', true );"}
	}
	return []string{
		"define( 'WP_REDIS_HOST', '" + quadlet.ValkeyHost + "' );",
		"define( 'WP_REDIS_PORT', " + strconv.Itoa(int(port)) + " );",
		"define( 'WP_REDIS_DATABASE', " + strconv.Itoa(number) + " );",
		"define( 'WP_REDIS_PASSWORD', array( '" + user + "', '" + password + "' ) );",
		"define( 'WP_REDIS_GRACEFUL', true );",
	}
}

// foreignObjectCacheSetting gives the first setting of the object cache that wp-config.php
// defines outside the block of the panel, or "". A line in a comment does not count.
func foreignObjectCacheSetting(config string) string {
	for _, line := range strings.Split(objectCacheBlock.ReplaceAllString(config, ""), "\n") {
		t := strings.TrimSpace(line)
		if strings.HasPrefix(t, "//") || strings.HasPrefix(t, "#") || strings.HasPrefix(t, "*") || strings.HasPrefix(t, "/*") {
			continue
		}
		if m := objectCacheSettings.FindStringSubmatch(t); m != nil {
			return m[1]
		}
	}
	return ""
}

// setWPConfigObjectCache gives wp-config.php with the block of the panel and these lines. A
// block that is there already gets the new lines. A new block goes before the end of the
// settings.
func setWPConfigObjectCache(config string, lines []string) (string, error) {
	if name := foreignObjectCacheSetting(config); name != "" {
		return "", fmt.Errorf("wp-config.php sets %s already. Remove the settings WP_REDIS_ of the connection from wp-config.php, and try again", name)
	}
	return putObjectCacheBlock(config, lines)
}

// putObjectCacheBlock gives wp-config.php with the block of the panel and these lines.
func putObjectCacheBlock(config string, lines []string) (string, error) {
	block := objectCacheBegin + "\n" + strings.Join(lines, "\n") + "\n" + objectCacheEnd + "\n"
	if loc := objectCacheBlock.FindStringIndex(config); loc != nil {
		return config[:loc[0]] + block + config[loc[1]:], nil
	}
	for _, re := range wpSettingsEnd {
		if loc := re.FindStringIndex(config); loc != nil {
			return config[:loc[0]] + block + "\n" + config[loc[0]:], nil
		}
	}
	return "", errors.New("the agent cannot find the end of the settings in wp-config.php: the line that loads wp-settings.php")
}

// objectCacheBlockLines gives the lines in the block of the panel, and false when
// wp-config.php has no block.
func objectCacheBlockLines(config string) ([]string, bool) {
	block := objectCacheBlock.FindString(config)
	if block == "" {
		return nil, false
	}
	lines := strings.Split(strings.TrimRight(block, "\n"), "\n")
	inner := make([]string, 0, len(lines))
	for _, line := range lines[1 : len(lines)-1] {
		inner = append(inner, strings.TrimSpace(line))
	}
	return inner, true
}

// removeWPConfigObjectCache gives wp-config.php with no block of the panel, and with no empty
// line that the block added.
func removeWPConfigObjectCache(config string) string {
	loc := objectCacheBlock.FindStringIndex(config)
	if loc == nil {
		return config
	}
	end := loc[1]
	if strings.HasPrefix(config[end:], "\n") {
		end++
	}
	return config[:loc[0]] + config[end:]
}

// wpConfigPaths gives the two places of wp-config.php of a website on the host: the document
// root, and the directory above it in the app directory. WordPress reads the first that exists.
func (d *Deps) wpConfigPaths(w *agentv1.Website) []string {
	app := d.Host.AppDir(w.GetUnixUser())
	root := filepath.Join(app, strings.TrimPrefix(documentRoot(w), "/app"))
	paths := []string{filepath.Join(root, "wp-config.php")}
	if root != app {
		paths = append(paths, filepath.Join(filepath.Dir(root), "wp-config.php"))
	}
	return paths
}

// errNoWPConfig is the error of readWPConfig when the website has no wp-config.php.
var errNoWPConfig = errors.New("no wp-config.php")

// readWPConfig reads wp-config.php of a website as the website user (CF-05). It gives the path
// on the host and the text.
func (d *Deps) readWPConfig(ctx context.Context, w *agentv1.Website) (string, string, error) {
	paths := d.wpConfigPaths(w)
	out, err := d.asUser(ctx, w.GetUnixUser(), "", append([]string{"sh", "-c", wpConfigScript, "sh"}, paths...)...)
	if err != nil {
		if strings.Contains(err.Error(), "exit status 3") {
			return "", "", fmt.Errorf("%w in %s", errNoWPConfig, documentRoot(w))
		}
		return "", "", commandError("read wp-config.php", err)
	}
	path, config, _ := strings.Cut(out, "\n")
	if !slices.Contains(paths, path) {
		return "", "", errors.New("the agent could not read wp-config.php")
	}
	return path, config, nil
}

// writeWPConfigScript replaces wp-config.php with the text on stdin. The text goes to a new
// file with the mode of the old file first, so that PHP never reads a part of the file. When
// wp-config.php is a symbolic link, for example to a shared directory of a deployment, the
// script replaces the file of the link. It runs as the website user, so it can only replace
// a file that the website user can change.
const writeWPConfigScript = `f=$(readlink -e -- "$1") && [ -f "$f" ] || exit 3
t="$f.cf-new"
rm -f -- "$t" && cat >"$t" && chmod --reference="$f" -- "$t" && mv -f -- "$t" "$f"`

// writeWPConfig writes wp-config.php of a website as the website user. The text goes on
// stdin: it can have passwords.
func (d *Deps) writeWPConfig(ctx context.Context, unixUser, path, config string) error {
	if _, err := d.asUser(ctx, unixUser, config, "sh", "-c", writeWPConfigScript, "sh", path); err != nil {
		if strings.Contains(err.Error(), "exit status 3") {
			return fmt.Errorf("%s is not a file, so the agent does not change it", strings.TrimPrefix(path, d.Host.AppDir(unixUser)))
		}
		return commandError("write wp-config.php", err)
	}
	return nil
}

// objectCacheRemoveDropIn is the PHP code that removes the drop-in of Redis Object Cache. It
// leaves the drop-in of a different plugin.
const objectCacheRemoveDropIn = `$f = WP_CONTENT_DIR . "/object-cache.php";
if (!file_exists($f)) { echo "cf-drop-in:none"; }
elseif (strpos((string) file_get_contents($f, false, null, 0, 8192), "Plugin Name: Redis Object Cache Drop-In") === false) { echo "cf-drop-in:other"; }
elseif (unlink($f)) { echo "cf-drop-in:removed"; }
else { WP_CLI::error("PHP could not remove " . $f); }`

// objectCacheCheck is the PHP code that checks that WordPress uses the drop-in, and that the
// drop-in connects to Valkey.
const objectCacheCheck = `global $wp_object_cache;
if (wp_using_ext_object_cache() && is_object($wp_object_cache) && method_exists($wp_object_cache, "redis_status") && $wp_object_cache->redis_status()) { echo "cf-object-cache:ok"; }
else { echo "cf-object-cache:off ", implode("; ", is_object($wp_object_cache) && isset($wp_object_cache->errors) ? (array) $wp_object_cache->errors : array()); }`

// removeDropInFileScript removes the drop-in of Redis Object Cache in the directory wp-content
// of the document root, with no PHP. It says "removed" when it removed the file.
const removeDropInFileScript = `f="$1/wp-content/object-cache.php"
[ -f "$f" ] && [ ! -L "$f" ] || exit 0
head -c 8192 -- "$f" | grep -q "Plugin Name: Redis Object Cache Drop-In" || exit 0
rm -f -- "$f" && echo removed`

// removeObjectCacheDropIn removes the drop-in of Redis Object Cache with no plugins loaded.
// When WordPress does not load, for example because the drop-in has no settings and stops
// each page, the agent removes the file from the host as the website user.
func (d *Deps) removeObjectCacheDropIn(ctx context.Context, site *Site) error {
	out, err := d.wp(ctx, site, "", append([]string{"eval", objectCacheRemoveDropIn}, wpMaintenance...)...)
	if err == nil && strings.Contains(out, "cf-drop-in:") {
		return nil
	}
	if file, ferr := d.asUser(ctx, site.UnixUser, "", "sh", "-c", removeDropInFileScript, "sh", d.siteRoot(site)); ferr == nil && strings.Contains(file, "removed") {
		return nil
	}
	if err != nil {
		return fmt.Errorf("the agent could not remove the drop-in wp-content/object-cache.php: %s", strings.TrimPrefix(err.Error(), "wp eval "+objectCacheRemoveDropIn+": "))
	}
	return errors.New("the agent could not remove the drop-in wp-content/object-cache.php: WP-CLI gave no answer")
}

// objectCacheStateCode is the PHP code that tells if wp-content has the drop-in of Redis Object
// Cache, and if the plugin is active. It runs with no plugins loaded.
const objectCacheStateCode = `$f = WP_CONTENT_DIR . "/object-cache.php";
$redis = file_exists($f) && strpos((string) file_get_contents($f, false, null, 0, 8192), "Plugin Name: Redis Object Cache Drop-In") !== false;
$active = in_array("redis-cache/redis-cache.php", (array) get_option("active_plugins", array()), true);
echo "cf-drop-in:", $redis ? "redis" : "none", " cf-plugin:", $active ? "active" : "inactive";`

// objectCacheState is the drop-in and the plugin of Redis Object Cache in a site.
type objectCacheState struct {
	dropIn, active bool
}

// readObjectCacheState reads the drop-in and the plugin of Redis Object Cache.
func (d *Deps) readObjectCacheState(ctx context.Context, site *Site) (objectCacheState, error) {
	out, err := d.wp(ctx, site, "", append([]string{"eval", objectCacheStateCode}, wpMaintenance...)...)
	if err != nil {
		return objectCacheState{}, err
	}
	if !strings.Contains(out, "cf-drop-in:") {
		return objectCacheState{}, errors.New("WP-CLI gave no answer")
	}
	return objectCacheState{dropIn: strings.Contains(out, "cf-drop-in:redis"), active: strings.Contains(out, "cf-plugin:active")}, nil
}

// checkObjectCache checks that WordPress loads with its plugins and its theme, and that the
// object cache connects to Valkey.
func (d *Deps) checkObjectCache(ctx context.Context, site *Site) error {
	if err := d.wpLoads(ctx, site); err != nil {
		return err
	}
	out, err := d.wp(ctx, site, "", append([]string{"eval", objectCacheCheck}, wpMaintenance...)...)
	if err != nil {
		return fmt.Errorf("the agent could not check the object cache: %s", strings.TrimPrefix(err.Error(), "wp eval "+objectCacheCheck+": "))
	}
	if strings.Contains(out, "cf-object-cache:ok") {
		return nil
	}
	_, reason, _ := strings.Cut(out, "cf-object-cache:off")
	if reason = wpText(strings.TrimSpace(reason), 300); reason == "" {
		reason = "WordPress does not use the drop-in wp-content/object-cache.php"
	}
	return fmt.Errorf("the object cache does not connect to Valkey: %s", reason)
}

// changeWPConfigObjectCache writes the block of the panel with these lines to wp-config.php of
// a website. No lines: the agent removes the block.
func (d *Deps) changeWPConfigObjectCache(ctx context.Context, w *agentv1.Website, lines []string) error {
	path, config, err := d.readWPConfig(ctx, w)
	if errors.Is(err, errNoWPConfig) && lines == nil {
		return nil
	}
	if err != nil {
		return err
	}
	changed := removeWPConfigObjectCache(config)
	if lines != nil {
		if changed, err = setWPConfigObjectCache(config, lines); err != nil {
			return err
		}
	}
	if changed == config {
		return nil
	}
	return d.writeWPConfig(ctx, w.GetUnixUser(), path, changed)
}

// checkObjectCacheRequest checks a request to turn the object cache on or off.
func (d *Deps) checkObjectCacheRequest(req *agentv1.SetWordPressObjectCacheRequest) error {
	user, name := req.GetUnixUser(), req.GetDatabase()
	errs := []error{validate.ID(req.GetWebsiteId()), validate.UnixUser(user)}
	if req.GetOn() || name != "" {
		errs = append(errs, validate.TenantDatabaseName(user, name), checkWebsiteServer(req.GetDatabaseServer(), "valkey"))
	}
	if req.GetOn() && validate.DatabasePassword(req.GetPassword()) != nil {
		errs = append(errs, errors.New("the password of the Valkey user must have 16 to 64 letters and digits"))
	}
	if err := errors.Join(errs...); err != nil {
		return err
	}
	return d.checkOwner(req.GetWebsiteId(), user)
}

// SetWordPressObjectCache turns the object cache of a WordPress site on or off.
func (d *Deps) SetWordPressObjectCache(req *agentv1.SetWordPressObjectCacheRequest) (jobs.Job, error) {
	if err := d.checkObjectCacheRequest(req); err != nil {
		return jobs.Job{}, err
	}
	if req.GetOn() {
		return d.objectCacheOn(req), nil
	}
	return d.objectCacheOff(req), nil
}

// objectCacheActivated is the line in the block of the panel when the job that turns the
// object cache on activated the plugin.
const objectCacheActivated = "// The panel activated the plugin Redis Object Cache."

// objectCacheOnLines are the lines of the block of the job that turns the object cache on.
func objectCacheOnLines(req *agentv1.SetWordPressObjectCacheRequest, number int, activated bool) []string {
	lines := objectCacheLines(req.GetDatabase(), req.GetPassword(), req.GetDatabaseServer().GetPort(), number)
	if activated {
		lines = append(lines, objectCacheActivated)
	}
	return lines
}

// undoObjectCache undoes the changes of a job that turns the object cache on. A block of
// the panel can be in wp-config.php from before the job: from a run before a restart of the
// agent, or from an undo that could not remove the drop-in. Thus the agent reads wp-config.php
// again. The drop-in goes first: without the settings of the panel, it connects to no Valkey
// and stops each page. When the agent cannot remove it, the block stays with
// WP_REDIS_DISABLED, which turns the drop-in off.
func (d *Deps) undoObjectCache(ctx context.Context, site *Site, pluginStep, connected, activated bool) {
	_, config, err := d.readWPConfig(ctx, site.Website)
	block, hasBlock := objectCacheBlockLines(config)
	if err == nil && !connected {
		activated = slices.Contains(block, objectCacheActivated)
	}
	if !pluginStep && !hasBlock {
		return
	}
	var lines []string
	if err := d.removeObjectCacheDropIn(ctx, site); err != nil {
		lines = objectCacheLines("", "", 0, 0)
		if activated {
			lines = append(lines, objectCacheActivated)
		}
	} else if activated {
		_, _ = d.wp(ctx, site, "", append([]string{"plugin", "deactivate", objectCachePlugin}, wpMaintenance...)...)
	}
	_ = d.changeWPConfigObjectCache(ctx, site.Website, lines)
}

// objectCacheOn is the job that turns the object cache on. When a step fails, the agent undoes
// all steps: a step can fail after it changed the site.
func (d *Deps) objectCacheOn(req *agentv1.SetWordPressObjectCacheRequest) jobs.Job {
	var (
		number int
		// connected is true when the step "Connect WordPress to Valkey" read wp-config.php.
		connected bool
		// pluginStep is true when the step "Turn on the object cache" can have changed the
		// plugin or the drop-in. The undo removes the drop-in then, or when wp-config.php
		// has a block of the panel. Otherwise it keeps the plugin and the drop-in of the
		// site as they are.
		pluginStep bool
		// activated is true when the panel activated the plugin: this job, or a run of it
		// before a restart of the agent. The line objectCacheActivated in the block records
		// it, and the undo then deactivates the plugin.
		activated bool
		inv       *wpInventory
	)
	name, websiteID := req.GetDatabase(), req.GetWebsiteId()
	return jobs.Job{ID: req.GetJobId(), Key: websiteID, Long: true, Steps: []jobs.Step{
		{Name: "Create the Valkey database", Do: func(ctx context.Context) error {
			if _, err := d.wordpressSite(websiteID); err != nil {
				return err
			}
			srv, err := d.websiteServer(ctx, websiteID, req.GetDatabaseServer(), "valkey")
			if err != nil {
				return err
			}
			number, err = d.valkeyCreate(ctx, srv, name, req.GetUnixUser()+"_", req.GetPassword())
			return err
		}},
		{Name: "Connect WordPress to Valkey", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			_, config, err := d.readWPConfig(ctx, site.Website)
			if err != nil {
				return err
			}
			old, _ := objectCacheBlockLines(config)
			connected, activated = true, slices.Contains(old, objectCacheActivated)
			return d.changeWPConfigObjectCache(ctx, site.Website, objectCacheOnLines(req, number, activated))
		}},
		{Name: "Turn on the object cache", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			pluginStep = true
			if _, err := d.wp(ctx, site, "", append([]string{"plugin", "is-installed", objectCachePlugin}, wpMaintenance...)...); err != nil {
				if _, err := d.wp(ctx, site, "", "plugin", "install", objectCachePlugin); err != nil {
					return err
				}
			}
			if _, err = d.wp(ctx, site, "", append([]string{"plugin", "is-active", objectCachePlugin}, wpMaintenance...)...); err != nil {
				// The line goes to wp-config.php before the activation, so that a run
				// after a restart of the agent knows that the site did not use the plugin.
				activated = true
				if err := d.changeWPConfigObjectCache(ctx, site.Website, objectCacheOnLines(req, number, true)); err != nil {
					return err
				}
				if _, err := d.wp(ctx, site, "", "plugin", "activate", objectCachePlugin); err != nil {
					return err
				}
			}
			// The plugin connects to Valkey first. Then it copies its drop-in to
			// wp-content/object-cache.php. It refuses a drop-in of a different plugin.
			_, err = d.wp(ctx, site, "", "redis", "enable")
			return err
		}},
		{Name: "Check WordPress", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			if err := d.checkObjectCache(ctx, site); err != nil {
				return err
			}
			got, err := d.checkWordPress(ctx, site)
			if err != nil {
				return err
			}
			inv = &got
			return nil
		}},
	}, OnFailure: func(ctx context.Context) {
		ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), objectCacheUndoLimit)
		defer cancel()
		site, err := d.wordpressSite(websiteID)
		if err == nil {
			d.undoObjectCache(ctx, site, pluginStep, connected, activated)
		}
		if srv, err := d.serverFor(websiteID, req.GetDatabaseServer().GetCustomer(), req.GetDatabaseServer().GetId(), "valkey"); err == nil {
			_ = d.valkeyDelete(ctx, srv, name)
		}
		if site != nil {
			if got, err := d.checkWordPress(ctx, site); err == nil {
				inv = &got
			}
		}
	}, ResultOnFailure: true, Result: func() map[string]any {
		r := map[string]any{"number": number}
		if inv != nil {
			r["wordpress"] = inv.result()
		}
		return r
	}}
}

// objectCacheOff is the job that turns the object cache off. Each step does nothing when its
// part is not there, so the job can run again after a failure.
func (d *Deps) objectCacheOff(req *agentv1.SetWordPressObjectCacheRequest) jobs.Job {
	var (
		inv *wpInventory
		// removed is true when the drop-in, the settings and the Valkey database are gone.
		// The panel then records that the object cache is off, also when the check of
		// WordPress after it fails.
		removed bool
	)
	name, websiteID := req.GetDatabase(), req.GetWebsiteId()
	return jobs.Job{ID: req.GetJobId(), Key: websiteID, Long: true, Steps: []jobs.Step{
		{Name: "Turn off the object cache", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			// The drop-in goes first, while the settings of the panel are in wp-config.php.
			if err := d.removeObjectCacheDropIn(ctx, site); err != nil {
				return err
			}
			if _, err := d.wp(ctx, site, "", append([]string{"plugin", "is-active", objectCachePlugin}, wpMaintenance...)...); err != nil {
				return nil
			}
			_, err = d.wp(ctx, site, "", append([]string{"plugin", "deactivate", objectCachePlugin}, wpMaintenance...)...)
			return err
		}},
		{Name: "Disconnect WordPress from Valkey", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			return d.changeWPConfigObjectCache(ctx, site.Website, nil)
		}},
		{Name: "Remove the Valkey database", Do: func(ctx context.Context) error {
			if name != "" {
				srv, err := d.serverFor(websiteID, req.GetDatabaseServer().GetCustomer(), req.GetDatabaseServer().GetId(), "valkey")
				if err != nil {
					return err
				}
				if err := d.valkeyDelete(ctx, srv, name); err != nil {
					return err
				}
			}
			removed = true
			return nil
		}},
		{Name: "Check WordPress", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			if err := d.wpLoads(ctx, site); err != nil {
				return err
			}
			got, err := d.checkWordPress(ctx, site)
			if err != nil {
				return err
			}
			inv = &got
			return nil
		}},
	}, ResultOnFailure: true, Result: func() map[string]any {
		r := map[string]any{"removed": removed}
		if inv != nil {
			r["wordpress"] = inv.result()
		}
		return r
	}}
}

// objectCacheBefore is the object cache of a site before a restore point goes back.
type objectCacheBefore struct {
	// lines are the lines of the block of the panel in wp-config.php, or nil.
	lines []string
	// state is the drop-in and the plugin, when stateKnown.
	state      objectCacheState
	stateKnown bool
}

// on is true when the block connects WordPress to Valkey. A block with only
// WP_REDIS_DISABLED turns off a drop-in: the object cache is off.
func (b objectCacheBefore) on() bool {
	return slices.ContainsFunc(b.lines, func(l string) bool { return strings.Contains(l, "'WP_REDIS_HOST'") })
}

// objectCacheNow reads the object cache of a site before a restore point goes back. known is
// false when the agent cannot read wp-config.php: the restore then does not change the object
// cache.
func (d *Deps) objectCacheNow(ctx context.Context, site *Site) (objectCacheBefore, bool) {
	var b objectCacheBefore
	_, config, err := d.readWPConfig(ctx, site.Website)
	if err != nil && !errors.Is(err, errNoWPConfig) {
		slog.Warn("the restore point does not keep the object cache", "website", site.ID, "err", err)
		return b, false
	}
	b.lines, _ = objectCacheBlockLines(config)
	if state, err := d.readObjectCacheState(ctx, site); err == nil {
		b.state, b.stateKnown = state, true
	}
	return b, true
}

// keepObjectCacheConfig makes wp-config.php and the drop-in after a restore point agree with
// the object cache before it. The files and the database of the restore point can be from
// before a change of the object cache. It runs no plugins, so it can run before the flush of
// the cache. With the object cache on, keepObjectCachePlugin does the rest after the flush.
func (d *Deps) keepObjectCacheConfig(ctx context.Context, site *Site, b objectCacheBefore) error {
	_, config, err := d.readWPConfig(ctx, site.Website)
	if err != nil {
		if errors.Is(err, errNoWPConfig) && b.lines == nil {
			return nil
		}
		return fmt.Errorf("keep the object cache: %w", err)
	}
	restored, had := objectCacheBlockLines(config)
	if b.lines != nil {
		// The object cache is on, or a block turns off a drop-in.
		if slices.Equal(restored, b.lines) {
			return nil
		}
		if err := d.changeWPConfigObjectCache(ctx, site.Website, b.lines); err != nil {
			return fmt.Errorf("keep the object cache: %w", err)
		}
		return nil
	}
	// The object cache is off. The restore point can be from a time with the object cache
	// on: a block in wp-config.php, the drop-in and the active plugin. The drop-in goes
	// first, while its settings are in wp-config.php. A drop-in or a plugin that the site
	// had before the restore stays.
	if had || (b.stateKnown && !b.state.dropIn) {
		if err := d.removeObjectCacheDropIn(ctx, site); err != nil {
			return fmt.Errorf("keep the object cache off: %w", err)
		}
	}
	if had || (b.stateKnown && !b.state.active) {
		if !b.stateKnown || !b.state.active {
			if _, err := d.wp(ctx, site, "", append([]string{"plugin", "is-active", objectCachePlugin}, wpMaintenance...)...); err == nil {
				if _, err := d.wp(ctx, site, "", append([]string{"plugin", "deactivate", objectCachePlugin}, wpMaintenance...)...); err != nil {
					return fmt.Errorf("keep the object cache off: %w", err)
				}
			}
		}
	}
	if had {
		if err := d.changeWPConfigObjectCache(ctx, site.Website, nil); err != nil {
			return fmt.Errorf("keep the object cache off: %w", err)
		}
	}
	return nil
}

// keepObjectCachePlugin makes sure that the plugin is active and that the drop-in is there
// after a restore point, when the object cache was on before it.
func (d *Deps) keepObjectCachePlugin(ctx context.Context, site *Site, b objectCacheBefore) error {
	if !b.on() {
		return nil
	}
	if state, err := d.readObjectCacheState(ctx, site); err == nil && state.dropIn && state.active {
		return nil
	}
	if _, err := d.wp(ctx, site, "", append([]string{"plugin", "is-installed", objectCachePlugin}, wpMaintenance...)...); err != nil {
		if _, err := d.wp(ctx, site, "", "plugin", "install", objectCachePlugin); err != nil {
			return fmt.Errorf("keep the object cache on: %w", err)
		}
	}
	if _, err := d.wp(ctx, site, "", append([]string{"plugin", "is-active", objectCachePlugin}, wpMaintenance...)...); err != nil {
		if _, err := d.wp(ctx, site, "", "plugin", "activate", objectCachePlugin); err != nil {
			return fmt.Errorf("keep the object cache on: %w", err)
		}
	}
	if _, err := d.wp(ctx, site, "", "redis", "enable"); err != nil {
		return fmt.Errorf("keep the object cache on: %w", err)
	}
	return nil
}
