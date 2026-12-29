package actions

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"google.golang.org/protobuf/proto"
)

// The tests of the object cache of a WordPress site (docs/wordpress.md#object-cache).

const (
	cachePW   = "Cachepassword1234567"
	cacheName = "acme_x7k2_wpcache"
)

// siteConfig is wp-config.php of a site from the template of WordPress.
const siteConfig = `<?php
define( 'DB_NAME', 'acme_x7k2_wp' );
define( 'DB_USER', 'acme_x7k2_wp' );
define( 'DB_PASSWORD', 'Livepassword12345678' );
define( 'DB_HOST', 'mariadb.internal' );
// define( 'WP_REDIS_HOST', 'old.example' );
$table_prefix = 'wp_';

/* That's all, stop editing! Happy publishing. */

/** Absolute path to the WordPress directory. */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
`

func objectCacheRequest(on bool) *agentv1.SetWordPressObjectCacheRequest {
	r := &agentv1.SetWordPressObjectCacheRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", On: on, Database: cacheName, DatabaseServer: databaseServer("valkey")}
	if on {
		r.Password = cachePW
	}
	return r
}

func TestWPConfigObjectCacheBlock(t *testing.T) {
	lines := objectCacheLines(cacheName, cachePW, 6380, 3)
	got, err := setWPConfigObjectCache(siteConfig, lines)
	if err != nil {
		t.Fatal(err)
	}
	block := objectCacheBegin + "\n" +
		"define( 'WP_REDIS_HOST', 'valkey.internal' );\ndefine( 'WP_REDIS_PORT', 6380 );\ndefine( 'WP_REDIS_DATABASE', 3 );\n" +
		"define( 'WP_REDIS_PASSWORD', array( '" + cacheName + "', '" + cachePW + "' ) );\ndefine( 'WP_REDIS_GRACEFUL', true );\n" +
		objectCacheEnd + "\n\n/* That's all, stop editing!"
	if !strings.Contains(got, block) {
		t.Errorf("no block before the end of the settings:\n%s", got)
	}
	// A second change replaces the block, and a removal gives the file as it was.
	again, err := setWPConfigObjectCache(got, objectCacheLines(cacheName, "Otherpassword1234567", 6379, 4))
	if err != nil || strings.Count(again, "BEGIN Cloudfactory object cache") != 1 || strings.Contains(again, cachePW) || !strings.Contains(again, "'WP_REDIS_DATABASE', 4 );") {
		t.Errorf("second change, %v:\n%s", err, again)
	}
	if back := removeWPConfigObjectCache(again); back != siteConfig {
		t.Errorf("after the removal:\n%s", back)
	}
	if removeWPConfigObjectCache(siteConfig) != siteConfig {
		t.Error("a removal changed a file with no block")
	}
	// With no comment of the template, the block goes before the line of wp-settings.php.
	plain := strings.Replace(siteConfig, "/* That's all, stop editing! Happy publishing. */\n", "", 1)
	if got, err := setWPConfigObjectCache(plain, lines); err != nil || !strings.Contains(got, objectCacheEnd+"\n\nrequire_once ABSPATH . 'wp-settings.php';") {
		t.Errorf("%v:\n%s", err, got)
	}
	if _, err := setWPConfigObjectCache("<?php\ndefine( 'DB_NAME', 'x' );\n", lines); err == nil || !strings.Contains(err.Error(), "cannot find the end of the settings") {
		t.Errorf("err = %v", err)
	}
	// A setting of the connection outside the block stops the change: the first definition
	// wins in PHP. A setting in a comment, or a different setting, does not count.
	for _, config := range []string{
		strings.Replace(siteConfig, "$table_prefix", "define( 'WP_REDIS_HOST', '10.0.0.5' );\n$table_prefix", 1),
		strings.Replace(siteConfig, "$table_prefix", "DEFINE(\"WP_REDIS_PASSWORD\", getenv('X'));\n$table_prefix", 1),
	} {
		if _, err := setWPConfigObjectCache(config, lines); err == nil || !strings.Contains(err.Error(), "sets WP_REDIS_") {
			t.Errorf("err = %v", err)
		}
	}
	if _, err := setWPConfigObjectCache(strings.Replace(siteConfig, "$table_prefix", "define( 'WP_REDIS_MAXTTL', 3600 );\n$table_prefix", 1), lines); err != nil {
		t.Errorf("a different setting stopped the change: %v", err)
	}
}

// withObjectCache gives a WordPress site with wp-config.php, a fake Valkey server and the
// answers of WP-CLI for Redis Object Cache.
func withObjectCache(t *testing.T, config string, rules ...execx.Rule) (*Deps, *execx.Fake, *fakeValkey) {
	t.Helper()
	d, f := withWordPress(t)
	customerServers(t, d, "valkey")
	v := newFakeValkey(d)
	path := d.Host.AppDir("acme_x7k2") + "/public/wp-config.php"
	f.Rules = append(append(rules,
		execx.Rule{Prefix: asSite + "sh -c for f do", Output: path + "\n" + config},
		execx.Rule{Prefix: wpCmd + "plugin is-installed redis-cache", Err: errors.New("exit status 1")},
		execx.Rule{Prefix: wpCmd + "plugin is-active redis-cache", Err: errors.New("exit status 1")},
		execx.Rule{Prefix: wpCmd + "eval " + objectCacheCheck, Output: "cf-object-cache:ok"},
		execx.Rule{Prefix: wpCmd + "eval " + objectCacheRemoveDropIn, Output: "cf-drop-in:removed"},
	), f.Rules...)
	return d, f, v
}

func TestObjectCacheOn(t *testing.T) {
	d, f, v := withObjectCache(t, siteConfig)
	job, err := d.SetWordPressObjectCache(objectCacheRequest(true))
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	if got := strings.Join(names, "|"); got != "Create the Valkey database|Connect WordPress to Valkey|Turn on the object cache|Check WordPress" {
		t.Errorf("steps = %s", got)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	if n := job.Result()["number"]; n != 1 || job.Result()["wordpress"] == nil {
		t.Errorf("result = %v", job.Result())
	}
	if !strings.Contains(strings.Join(v.rules[cacheName], " "), "db=1") || v.passwords[cacheName] != cachePW {
		t.Errorf("Valkey user: %v", v.rules[cacheName])
	}
	path := d.Host.AppDir("acme_x7k2") + "/public/wp-config.php"
	call, in := called(f, asSite+"sh -c "+writeWPConfigScript+" sh "+path)
	if call == "" || !strings.Contains(in, "define( 'WP_REDIS_DATABASE', 1 );") || !strings.Contains(in, "array( '"+cacheName+"', '"+cachePW+"' )") || !strings.Contains(in, "'WP_REDIS_PORT', 6379 );") {
		t.Errorf("wp-config.php = %q (call %q)", in, call)
	}
	install := callIndex(f.Calls, wpCmd+"plugin install redis-cache")
	activate := callIndex(f.Calls, wpCmd+"plugin activate redis-cache")
	enable := callIndex(f.Calls, wpCmd+"redis enable")
	check := callIndex(f.Calls, wpCmd+"eval "+objectCacheCheck)
	if install < 0 || activate < install || enable < activate || check < enable {
		t.Errorf("install %d, activate %d, enable %d, check %d: %v", install, activate, enable, check, f.Calls)
	}
	for _, c := range f.Calls {
		if strings.Contains(c, cachePW) {
			t.Fatalf("the password is in the arguments: %s", c)
		}
	}
	// The job records in the block that it activated the plugin, before the activation.
	if _, in := lastInput(f, asSite+"sh -c "+writeWPConfigScript); !strings.Contains(in, objectCacheActivated) {
		t.Errorf("wp-config.php = %q", in)
	}
	if write := lastCallIndex(f.Calls, asSite+"sh -c "+writeWPConfigScript); write > activate {
		t.Errorf("write %d, activate %d", write, activate)
	}

	// A plugin that is installed and active stays as it is.
	d, f, _ = withObjectCache(t, siteConfig,
		execx.Rule{Prefix: wpCmd + "plugin is-installed redis-cache"}, execx.Rule{Prefix: wpCmd + "plugin is-active redis-cache"})
	if err := run(t)(d.SetWordPressObjectCache(objectCacheRequest(true))); err != nil {
		t.Fatal(err)
	}
	if f.Called(wpCmd+"plugin install") || f.Called(wpCmd+"plugin activate") || !f.Called(wpCmd+"redis enable") {
		t.Errorf("calls: %v", f.Calls)
	}
	if _, in := lastInput(f, asSite+"sh -c "+writeWPConfigScript); strings.Contains(in, objectCacheActivated) {
		t.Errorf("wp-config.php = %q", in)
	}
}

// lastInput gives the last call with this prefix and its stdin.
func lastInput(f *execx.Fake, prefix string) (string, string) {
	i := lastCallIndex(f.Calls, prefix)
	if i < 0 {
		return "", ""
	}
	return f.Calls[i], f.Inputs[i]
}

// lastCallIndex gives the index of the last call with this prefix, or -1.
func lastCallIndex(calls []string, prefix string) int {
	for i := len(calls) - 1; i >= 0; i-- {
		if strings.HasPrefix(calls[i], prefix) {
			return i
		}
	}
	return -1
}

func TestObjectCacheOnUndoesAFailedChange(t *testing.T) {
	// A drop-in of a different plugin: the plugin refuses it.
	d, f, v := withObjectCache(t, siteConfig, execx.Rule{Prefix: wpCmd + "redis enable",
		Err: errors.New("exit status 1: Error: A foreign object cache drop-in was found. To use Redis for object caching, run: `wp redis update-dropin`.")})
	job, err := d.SetWordPressObjectCache(objectCacheRequest(true))
	err = runSteps(t, job, err)
	if err == nil || !strings.Contains(err.Error(), "wp redis enable: Error: A foreign object cache drop-in was found") {
		t.Fatalf("err = %v", err)
	}
	if _, found := v.passwords[cacheName]; found {
		t.Error("the Valkey database stays")
	}
	remove := callIndex(f.Calls, wpCmd+"eval "+objectCacheRemoveDropIn)
	deactivate := callIndex(f.Calls, wpCmd+"plugin deactivate redis-cache --skip-plugins --skip-themes")
	if remove < 0 || deactivate < remove || job.Result()["wordpress"] == nil {
		t.Errorf("drop-in %d, deactivate %d, result %v: %v", remove, deactivate, job.Result(), f.Calls)
	}

	// The check finds no connection: the error has the reason of the drop-in.
	d, _, v = withObjectCache(t, siteConfig, execx.Rule{Prefix: wpCmd + "eval " + objectCacheCheck, Output: "cf-object-cache:off WRONGPASS invalid username-password pair"})
	err = run(t)(d.SetWordPressObjectCache(objectCacheRequest(true)))
	if err == nil || err.Error() != "the object cache does not connect to Valkey: WRONGPASS invalid username-password pair" {
		t.Errorf("err = %v", err)
	}
	if _, found := v.passwords[cacheName]; found {
		t.Error("the Valkey database stays")
	}

	// A setting of the connection outside the block: wp-config.php does not change.
	foreign := strings.Replace(siteConfig, "$table_prefix", "define( 'WP_REDIS_HOST', '10.0.0.5' );\n$table_prefix", 1)
	d, f, v = withObjectCache(t, foreign)
	err = run(t)(d.SetWordPressObjectCache(objectCacheRequest(true)))
	if err == nil || !strings.Contains(err.Error(), "wp-config.php sets WP_REDIS_HOST already") {
		t.Errorf("err = %v", err)
	}
	// The plugin and the drop-in of the site stay: the undo changes only what the job did.
	if f.Called(asSite+"sh -c "+writeWPConfigScript) || f.Called(wpCmd+"plugin install") || f.Called(wpCmd+"eval "+objectCacheRemoveDropIn) || f.Called(wpCmd+"plugin deactivate") {
		t.Errorf("calls: %v", f.Calls)
	}
	if _, found := v.passwords[cacheName]; found {
		t.Error("the Valkey database stays")
	}

	// The agent cannot remove the drop-in, for example because MariaDB does not answer. The
	// block stays with WP_REDIS_DISABLED, which turns the drop-in off.
	d, f, v = withObjectCache(t, siteConfig,
		execx.Rule{Prefix: wpCmd + "eval " + objectCacheCheck, Err: errors.New("exit status 1: Error: Error establishing a database connection.")},
		execx.Rule{Prefix: wpCmd + "eval " + objectCacheRemoveDropIn, Err: errors.New("exit status 1: Error: Error establishing a database connection.")})
	if err := run(t)(d.SetWordPressObjectCache(objectCacheRequest(true))); err == nil {
		t.Fatal("no error")
	}
	if _, in := lastInput(f, asSite+"sh -c "+writeWPConfigScript); !strings.Contains(in, "define( 'WP_REDIS_DISABLED', true );") || strings.Contains(in, cachePW) {
		t.Errorf("wp-config.php = %q", in)
	}
	if _, found := v.passwords[cacheName]; found || f.Called(wpCmd+"plugin deactivate") {
		t.Errorf("Valkey user %v, calls %v", found, f.Calls)
	}

	// The job runs again after a restart of the agent: the plugin is active, and the block
	// records that the job activated it. The undo deactivates it.
	again, err := setWPConfigObjectCache(siteConfig, objectCacheOnLines(objectCacheRequest(true), 1, true))
	if err != nil {
		t.Fatal(err)
	}
	d, f, _ = withObjectCache(t, again,
		execx.Rule{Prefix: wpCmd + "plugin is-installed redis-cache"}, execx.Rule{Prefix: wpCmd + "plugin is-active redis-cache"},
		execx.Rule{Prefix: wpCmd + "eval " + objectCacheCheck, Output: "cf-object-cache:off NOAUTH"})
	if err := run(t)(d.SetWordPressObjectCache(objectCacheRequest(true))); err == nil {
		t.Fatal("no error")
	}
	if f.Called(wpCmd+"plugin activate") || !f.Called(wpCmd+"plugin deactivate redis-cache") {
		t.Errorf("calls: %v", f.Calls)
	}

	// An earlier undo could not remove the drop-in, and left WP_REDIS_DISABLED with the line
	// of the activation. The next job fails before it changes WordPress, and the agent still
	// cannot remove the drop-in: the block stays.
	disabled, err := putObjectCacheBlock(siteConfig, append(objectCacheLines("", "", 0, 0), objectCacheActivated))
	if err != nil {
		t.Fatal(err)
	}
	d, f, v = withObjectCache(t, disabled,
		execx.Rule{Prefix: wpCmd + "eval " + objectCacheRemoveDropIn, Err: errors.New("exit status 1: Error: Error establishing a database connection.")})
	v.passwords[cacheName] = "Differentpassword12345"
	v.rules[cacheName] = []string{"on", "db=1"}
	if err := run(t)(d.SetWordPressObjectCache(objectCacheRequest(true))); err == nil {
		t.Fatal("no error")
	}
	if f.Called(asSite+"sh -c "+writeWPConfigScript) || f.Called(wpCmd+"plugin deactivate") || !f.Called(wpCmd+"eval "+objectCacheRemoveDropIn) {
		t.Errorf("calls: %v", f.Calls)
	}
	// When the agent can remove the drop-in, it removes the block and deactivates the plugin
	// that the panel activated.
	d, f, v = withObjectCache(t, disabled)
	v.passwords[cacheName] = "Differentpassword12345"
	v.rules[cacheName] = []string{"on", "db=1"}
	if err := run(t)(d.SetWordPressObjectCache(objectCacheRequest(true))); err == nil {
		t.Fatal("no error")
	}
	if _, in := lastInput(f, asSite+"sh -c "+writeWPConfigScript); in != siteConfig || !f.Called(wpCmd+"plugin deactivate redis-cache") {
		t.Errorf("wp-config.php = %q, calls %v", in, f.Calls)
	}

	// WordPress does not load, because the drop-in has no settings: the agent removes the
	// drop-in from the host as the website user, and removes the block.
	d, f, _ = withObjectCache(t, siteConfig,
		execx.Rule{Prefix: wpCmd + "eval " + objectCacheCheck, Err: errors.New("exit status 1: Error: Connection refused")},
		execx.Rule{Prefix: wpCmd + "eval " + objectCacheRemoveDropIn, Err: errors.New("exit status 1: Error: Connection refused")},
		execx.Rule{Prefix: asSite + "sh -c " + removeDropInFileScript, Output: "removed\n"})
	if err := run(t)(d.SetWordPressObjectCache(objectCacheRequest(true))); err == nil {
		t.Fatal("no error")
	}
	if call, _ := called(f, asSite+"sh -c "+removeDropInFileScript); !strings.HasSuffix(call, " sh "+d.Host.AppDir("acme_x7k2")+"/public") {
		t.Errorf("call = %q", call)
	}
	if _, in := lastInput(f, asSite+"sh -c "+writeWPConfigScript); strings.Contains(in, "WP_REDIS_DISABLED") || !f.Called(wpCmd+"plugin deactivate redis-cache") {
		t.Errorf("wp-config.php = %q, calls %v", in, f.Calls)
	}
}

func TestObjectCacheOff(t *testing.T) {
	on, err := setWPConfigObjectCache(siteConfig, objectCacheLines(cacheName, cachePW, 6379, 1))
	if err != nil {
		t.Fatal(err)
	}
	d, f, v := withObjectCache(t, on, execx.Rule{Prefix: wpCmd + "plugin is-active redis-cache"})
	if err := run(t)(d.CreateDatabase(&agentv1.CreateDatabaseRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: "valkey",
		Name: cacheName, User: cacheName, Password: cachePW, Access: "website", DatabaseServer: databaseServer("valkey")})); err != nil {
		t.Fatal(err)
	}
	f.Calls, f.Inputs = nil, nil
	job, err := d.SetWordPressObjectCache(objectCacheRequest(false))
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	if got := strings.Join(names, "|"); got != "Turn off the object cache|Disconnect WordPress from Valkey|Remove the Valkey database|Check WordPress" {
		t.Errorf("steps = %s", got)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	remove := callIndex(f.Calls, wpCmd+"eval "+objectCacheRemoveDropIn)
	deactivate := callIndex(f.Calls, wpCmd+"plugin deactivate redis-cache --skip-plugins --skip-themes")
	path := d.Host.AppDir("acme_x7k2") + "/public/wp-config.php"
	write := callIndex(f.Calls, asSite+"sh -c "+writeWPConfigScript+" sh "+path)
	if remove < 0 || deactivate < remove || write < deactivate {
		t.Errorf("drop-in %d, deactivate %d, write %d: %v", remove, deactivate, write, f.Calls)
	}
	if _, in := called(f, asSite+"sh -c "+writeWPConfigScript); in != siteConfig {
		t.Errorf("wp-config.php = %q", in)
	}
	if _, found := v.passwords[cacheName]; found || job.Result()["wordpress"] == nil || job.Result()["removed"] != true {
		t.Errorf("Valkey user %v, result %v", found, job.Result())
	}

	// WordPress does not load after the change, for example because of a different plugin.
	// The job fails, and its result tells the panel that the object cache is gone.
	d, _, _ = withObjectCache(t, on, execx.Rule{Prefix: wpCmd + "eval " + wpLoadCode, Err: errors.New("exit status 255: PHP Fatal error: broken plugin")})
	job, err = d.SetWordPressObjectCache(objectCacheRequest(false))
	if err = runSteps(t, job, err); err == nil || job.Result()["removed"] != true {
		t.Errorf("err %v, result %v", err, job.Result())
	}
	// A failure before the removal: the panel keeps the object cache on.
	d, _, _ = withObjectCache(t, on, execx.Rule{Prefix: wpCmd + "eval " + objectCacheRemoveDropIn, Err: errors.New("exit status 1: Error: PHP could not remove")})
	job, err = d.SetWordPressObjectCache(objectCacheRequest(false))
	if err = runSteps(t, job, err); err == nil || job.Result()["removed"] != false {
		t.Errorf("err %v, result %v", err, job.Result())
	}

	// With no database and no block, the job changes nothing and succeeds.
	d, f, _ = withObjectCache(t, siteConfig)
	req := objectCacheRequest(false)
	req.Database, req.DatabaseServer = "", nil
	if err := run(t)(d.SetWordPressObjectCache(req)); err != nil {
		t.Fatal(err)
	}
	if f.Called(asSite+"sh -c "+writeWPConfigScript) || f.Called(wpCmd+"plugin deactivate") {
		t.Errorf("calls: %v", f.Calls)
	}
}

func TestObjectCacheRefusesBadRequests(t *testing.T) {
	d, _, _ := withObjectCache(t, siteConfig)
	for name, change := range map[string]func(r *agentv1.SetWordPressObjectCacheRequest){
		"a database of a different website": func(r *agentv1.SetWordPressObjectCacheRequest) { r.Database = "other_ab12_wpcache" },
		"a short password":                  func(r *agentv1.SetWordPressObjectCacheRequest) { r.Password = "short" },
		"a MariaDB server":                  func(r *agentv1.SetWordPressObjectCacheRequest) { r.DatabaseServer = databaseServer("mariadb") },
		"no database server":                func(r *agentv1.SetWordPressObjectCacheRequest) { r.DatabaseServer = nil },
		"a different Unix user": func(r *agentv1.SetWordPressObjectCacheRequest) {
			r.UnixUser, r.Database = "other_ab12", "other_ab12_wpcache"
		},
	} {
		bad := proto.Clone(objectCacheRequest(true)).(*agentv1.SetWordPressObjectCacheRequest)
		change(bad)
		if _, err := d.SetWordPressObjectCache(bad); err == nil {
			t.Errorf("%s was accepted", name)
		}
	}
}

// A staging copy gets its own Valkey database in the block of the object cache.
func TestStagingCopyGetsItsOwnObjectCache(t *testing.T) {
	live, err := setWPConfigObjectCache(liveConfig+"require_once ABSPATH . 'wp-settings.php';\n", objectCacheLines("acme_x7k2_wpcache", cachePW, 6379, 1))
	if err != nil {
		t.Fatal(err)
	}
	request := func(w *agentv1.Website) *agentv1.WebsiteRequest {
		r := wordPressCopyRequest(w)
		r.CopyUsers = append(r.CopyUsers, &agentv1.DatabaseUserCopy{Engine: "valkey", Name: "staging_ab12_wpcache", Password: copyPW + "v", DatabaseServer: valkeyServerID})
		r.DatabaseServers = append(r.DatabaseServers, databaseServer("valkey"))
		r.CopyWordpress.ObjectCache = "staging_ab12_wpcache"
		return r
	}
	copyConfig := func(config string, req func(*agentv1.Website) *agentv1.WebsiteRequest) string {
		t.Helper()
		d, f, _ := deps(t)
		newFakeValkey(d)
		if err := d.useDatabases(customerKey, "01JBQ3Z5K8N6T4W2X9Y7R5P3M9"); err != nil {
			t.Fatal(err)
		}
		if err := d.State.Put(&Site{ID: "01JBQ3Z5K8N6T4W2X9Y7R5P3M9", UnixUser: "acme_x7k2", Port: 20001, Website: &agentv1.Website{Id: "01JBQ3Z5K8N6T4W2X9Y7R5P3M9", UnixUser: "acme_x7k2", DatabaseInstance: customerKey}}); err != nil {
			t.Fatal(err)
		}
		w := website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")
		w.UnixUser = "staging_ab12"
		path := d.Host.AppDir("staging_ab12") + "/public/wp-config.php"
		f.Rules = append([]execx.Rule{{Prefix: asCopy + "sh -c for f do", Output: path + "\n" + config}}, f.Rules...)
		if err := run(t)(d.CreateWebsite(req(w))); err != nil {
			t.Fatal(err)
		}
		_, in := called(f, asCopy+"sh -c "+writeWPConfigScript+" sh "+path)
		return in
	}
	got := copyConfig(live, request)
	if !strings.Contains(got, "array( 'staging_ab12_wpcache', '"+copyPW+"v' )") || !strings.Contains(got, "'WP_REDIS_DATABASE', 1 );") || strings.Contains(got, cachePW) {
		t.Errorf("wp-config.php of the copy:\n%s", got)
	}
	// A copy with no Valkey database for the object cache does not use the live object cache.
	got = copyConfig(live, wordPressCopyRequest)
	if !strings.Contains(got, "define( 'WP_REDIS_DISABLED', true );") || strings.Contains(got, "acme_x7k2_wpcache") {
		t.Errorf("wp-config.php of the copy:\n%s", got)
	}
	// A copy of a site with no block keeps its wp-config.php as it is, with its database copy.
	if got = copyConfig(liveConfig, wordPressCopyRequest); strings.Contains(got, "Cloudfactory object cache") {
		t.Errorf("wp-config.php of the copy:\n%s", got)
	}
	// A setting of the connection outside the block wins in PHP: the copy gets WP_REDIS_DISABLED.
	foreign := strings.Replace(live, "$table_prefix", "define( 'WP_REDIS_HOST', '10.0.0.5' );\n$table_prefix", 1)
	if got = copyConfig(foreign, request); !strings.Contains(got, "define( 'WP_REDIS_DISABLED', true );") || strings.Contains(got, copyPW+"v") {
		t.Errorf("wp-config.php of the copy:\n%s", got)
	}

	// The object cache of the copy must be a Valkey user of the copy.
	d, _, _ := deps(t)
	w := website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")
	w.UnixUser = "staging_ab12"
	bad := request(w)
	bad.CopyWordpress.ObjectCache = "staging_ab12_other"
	if _, err := d.CreateWebsite(bad); err == nil {
		t.Error("an object cache that is not a copy user was accepted")
	}
}

// The commands of a staging copy and of a restore point read options through the object
// cache, and change the database only. Then the agent flushes the object cache.
func TestTheObjectCacheIsFlushedAfterAChangeOfTheDatabase(t *testing.T) {
	d, f := withWordPress(t)
	if err := run(t)(d.StageWordPress(&agentv1.StageWordPressRequest{JobId: jobID2, WebsiteId: websiteID, Url: "https://staging.acme.example", FromUrls: []string{"https://acme.example"}})); err != nil {
		t.Fatal(err)
	}
	replace := slices.IndexFunc(f.Calls, func(c string) bool { return strings.HasPrefix(c, wpReplaceCmd+"search-replace") })
	if flush := callIndex(f.Calls, wpCmd+"cache flush --skip-plugins --skip-themes"); flush < replace || replace < 0 {
		t.Errorf("replace %d, flush %d: %v", replace, flush, f.Calls)
	}

	// An object cache that does not connect has nothing to flush. The copy is still hidden
	// from search engines.
	d, f = withWordPress(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "cache flush", Err: errors.New("exit status 1: Error: The object cache could not be flushed.")}}, f.Rules...)
	if err := run(t)(d.StageWordPress(&agentv1.StageWordPressRequest{JobId: jobID2, WebsiteId: websiteID, Url: "https://staging.acme.example", FromUrls: []string{"https://acme.example"}})); err != nil {
		t.Fatal(err)
	}
	if !f.Called(wpCmd + "option update blog_public 0") {
		t.Errorf("calls: %v", f.Calls)
	}
}

// A restore point keeps the object cache as it is now: the panel knows the object cache, and
// the restore point can be from before a change of it.
func TestARestorePointKeepsTheObjectCache(t *testing.T) {
	on, err := setWPConfigObjectCache(siteConfig, objectCacheLines(cacheName, cachePW, 6379, 1))
	if err != nil {
		t.Fatal(err)
	}
	restore := func(t *testing.T, now, restored string, rules ...execx.Rule) *execx.Fake {
		t.Helper()
		d, f, _ := withObjectCache(t, now, rules...)
		path := d.Host.AppDir("acme_x7k2") + "/public/wp-config.php"
		read := slices.IndexFunc(f.Rules, func(r execx.Rule) bool { return r.Prefix == asSite+"sh -c for f do" })
		f.Rules = append([]execx.Rule{
			{Prefix: asSite + "sh -c [ -f \"$1/files.tar.gz\" ]", Output: "files\n"},
			// The files of the restore point have their own wp-config.php.
			{Prefix: asSite + "sh -c set -e\ndir=$1 root=$2", Do: func() error {
				f.Rules[read+2].Output = path + "\n" + restored
				return nil
			}},
		}, f.Rules...)
		if err := run(t)(d.RestoreWordPress(&agentv1.RestoreWordPressRequest{JobId: jobID2, WebsiteId: websiteID})); err != nil {
			t.Fatal(err)
		}
		return f
	}

	// The object cache is on, and the restore point is from before it: the agent writes the
	// block again, activates the plugin and copies the drop-in.
	f := restore(t, on, siteConfig)
	files := callIndex(f.Calls, asSite+"sh -c set -e\ndir=$1 root=$2")
	write := callIndex(f.Calls, asSite+"sh -c "+writeWPConfigScript)
	install := callIndex(f.Calls, wpCmd+"plugin install redis-cache")
	activate := callIndex(f.Calls, wpCmd+"plugin activate redis-cache")
	enable := callIndex(f.Calls, wpCmd+"redis enable")
	if files < 0 || write < files || install < write || activate < install || enable < activate {
		t.Errorf("files %d, write %d, install %d, activate %d, enable %d: %v", files, write, install, activate, enable, f.Calls)
	}
	if _, in := called(f, asSite+"sh -c "+writeWPConfigScript); in != on {
		t.Errorf("wp-config.php = %q", in)
	}

	// The object cache is off, and the restore point is from a time with the object cache on.
	f = restore(t, siteConfig, on, execx.Rule{Prefix: wpCmd + "plugin is-active redis-cache"})
	remove := callIndex(f.Calls, wpCmd+"eval "+objectCacheRemoveDropIn)
	deactivate := callIndex(f.Calls, wpCmd+"plugin deactivate redis-cache --skip-plugins --skip-themes")
	write = callIndex(f.Calls, asSite+"sh -c "+writeWPConfigScript)
	if remove < 0 || deactivate < remove || write < deactivate || f.Called(wpCmd+"redis enable") {
		t.Errorf("drop-in %d, deactivate %d, write %d: %v", remove, deactivate, write, f.Calls)
	}
	if _, in := called(f, asSite+"sh -c "+writeWPConfigScript); in != siteConfig {
		t.Errorf("wp-config.php = %q", in)
	}

	// No object cache before and after: the restore does not touch it.
	f = restore(t, siteConfig, siteConfig)
	if f.Called(asSite+"sh -c "+writeWPConfigScript) || f.Called(wpCmd+"eval "+objectCacheRemoveDropIn) || f.Called(wpCmd+"redis enable") {
		t.Errorf("calls: %v", f.Calls)
	}

	// A block with only WP_REDIS_DISABLED is an object cache that is off: the block stays, and
	// the plugin and the drop-in do not change.
	disabled, err := putObjectCacheBlock(siteConfig, objectCacheLines("", "", 0, 0))
	if err != nil {
		t.Fatal(err)
	}
	f = restore(t, disabled, siteConfig)
	if _, in := called(f, asSite+"sh -c "+writeWPConfigScript); in != disabled || f.Called(wpCmd+"plugin install") || f.Called(wpCmd+"plugin activate") || f.Called(wpCmd+"redis enable") {
		t.Errorf("wp-config.php = %q, calls %v", in, f.Calls)
	}

	// wp-config.php is above the document root, so the restore point does not have it. The
	// restore puts back the drop-in and the active plugin of a time with the object cache on.
	f = restore(t, siteConfig, siteConfig,
		execx.Rule{Prefix: wpCmd + "eval " + objectCacheStateCode, Output: "cf-drop-in:none cf-plugin:inactive"},
		execx.Rule{Prefix: wpCmd + "plugin is-active redis-cache"})
	if !f.Called(wpCmd+"eval "+objectCacheRemoveDropIn) || !f.Called(wpCmd+"plugin deactivate redis-cache") || f.Called(asSite+"sh -c "+writeWPConfigScript) {
		t.Errorf("calls: %v", f.Calls)
	}
	// A site with its own Redis Object Cache and no block of the panel keeps it.
	f = restore(t, siteConfig, siteConfig,
		execx.Rule{Prefix: wpCmd + "eval " + objectCacheStateCode, Output: "cf-drop-in:redis cf-plugin:active"},
		execx.Rule{Prefix: wpCmd + "plugin is-active redis-cache"})
	if f.Called(wpCmd+"eval "+objectCacheRemoveDropIn) || f.Called(wpCmd+"plugin deactivate") {
		t.Errorf("calls: %v", f.Calls)
	}

	// With the database: the flush comes before the commands that load the plugins. When the
	// drop-in and the plugin are back already, the agent does not run them.
	d, f, _ := withObjectCache(t, on, execx.Rule{Prefix: asSite + "sh -c [ -f \"$1/files.tar.gz\" ]", Output: "files\ndatabase\n"})
	customerServers(t, d, "mariadb")
	if err := run(t)(d.RestoreWordPress(&agentv1.RestoreWordPressRequest{JobId: jobID2, WebsiteId: websiteID,
		Database: &agentv1.DatabaseRef{Engine: "mariadb", Name: "acme_x7k2_wp", DatabaseServer: mariaServerID}})); err != nil {
		t.Fatal(err)
	}
	flush := callIndex(f.Calls, wpCmd+"cache flush")
	if activate := callIndex(f.Calls, wpCmd+"plugin activate redis-cache"); flush < 0 || activate < flush {
		t.Errorf("flush %d, activate %d: %v", flush, activate, f.Calls)
	}
	d, f, _ = withObjectCache(t, on, execx.Rule{Prefix: wpCmd + "eval " + objectCacheStateCode, Output: "cf-drop-in:redis cf-plugin:active"})
	f.Rules = append([]execx.Rule{{Prefix: asSite + "sh -c [ -f \"$1/files.tar.gz\" ]", Output: "files\n"}}, f.Rules...)
	if err := run(t)(d.RestoreWordPress(&agentv1.RestoreWordPressRequest{JobId: jobID2, WebsiteId: websiteID})); err != nil {
		t.Fatal(err)
	}
	if f.Called(wpCmd+"plugin activate") || f.Called(wpCmd+"redis enable") || f.Called(asSite+"sh -c "+writeWPConfigScript) {
		t.Errorf("calls: %v", f.Calls)
	}
}

// The script that writes wp-config.php keeps the mode of the file, leaves no temporary file
// and replaces the file of a symbolic link.
func TestWriteWPConfigScriptKeepsTheMode(t *testing.T) {
	dir := t.TempDir()
	file := filepath.Join(dir, "wp-config.php")
	if err := os.WriteFile(file, []byte("<?php\n"), 0o640); err != nil {
		t.Fatal(err)
	}
	write := func(path, text string) error {
		cmd := exec.Command("sh", "-c", writeWPConfigScript, "sh", path)
		cmd.Stdin = strings.NewReader(text)
		return cmd.Run()
	}
	if err := write(file, siteConfig); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(file)
	fi, _ := os.Stat(file)
	if string(b) != siteConfig || fi.Mode().Perm() != 0o640 {
		t.Errorf("mode %v, text %q", fi.Mode().Perm(), b)
	}
	if _, err := os.Stat(file + ".cf-new"); !os.IsNotExist(err) {
		t.Errorf("the temporary file stays: %v", err)
	}
	link := filepath.Join(dir, "link.php")
	if err := os.Symlink(file, link); err != nil {
		t.Fatal(err)
	}
	if err := write(link, "<?php // linked\n"); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(file); string(b) != "<?php // linked\n" {
		t.Errorf("the file of the link = %q", b)
	}
	if fi, err := os.Lstat(link); err != nil || fi.Mode()&os.ModeSymlink == 0 {
		t.Errorf("the link is not a link: %v", err)
	}
	if err := write(filepath.Join(dir, "none.php"), "x"); err == nil {
		t.Error("the script made a new wp-config.php")
	}
	if err := os.Symlink(filepath.Join(dir, "gone.php"), filepath.Join(dir, "broken.php")); err != nil {
		t.Fatal(err)
	}
	if err := write(filepath.Join(dir, "broken.php"), "x"); err == nil {
		t.Error("the script wrote through a broken link")
	}
}
