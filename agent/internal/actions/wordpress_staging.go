package actions

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net/url"
	"regexp"
	"slices"
	"strings"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The staging copy or the clone of a WordPress site (FR-205, FR-206). The copy has the files
// and a copy of the database of the live site. Without changes, WordPress in the copy connects
// to the database of the live site, and sends each visitor to the address of the live site.
// Thus:
//
//   - In CreateWebsite, the agent sets the database copy and its user in wp-config.php of the
//     copy, before the container of the copy starts.
//   - StageWordPress then replaces the address of the live site in the database copy. For a
//     staging copy, it also asks search engines not to index the copy. A clone is a new live
//     site, so search engines can index it.

// wpQuoted is a PHP string in single or double quotes.
const wpQuoted = `'(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*"`

// wpDatabaseConstants are the constants of the database connection in wp-config.php that the
// copy changes. DB_HOST stays: the database copy is in the database server of the source.
var wpDatabaseConstants = []string{"DB_NAME", "DB_USER", "DB_PASSWORD"}

// wpDefines finds the definition of each constant with a text value, for example
// define( 'DB_NAME', 'acme_x7k2_wp' ).
var wpDefines = func() map[string]*regexp.Regexp {
	m := map[string]*regexp.Regexp{}
	for _, name := range wpDatabaseConstants {
		m[name] = regexp.MustCompile(`(\b(?i:define)\s*\(\s*['"]` + name + `['"]\s*,\s*)(?:` + wpQuoted + `)`)
	}
	return m
}()

// setWPConfigDatabase gives wp-config.php with new values of DB_NAME, DB_USER and DB_PASSWORD.
// Each value has only letters, digits and "_", so it needs no escape in single quotes.
func setWPConfigDatabase(config string, values map[string]string) (string, error) {
	for _, name := range wpDatabaseConstants {
		re := wpDefines[name]
		if !re.MatchString(config) {
			return "", fmt.Errorf("wp-config.php of the copy does not set %s with a text value, so the agent cannot connect the copy to its database copy", name)
		}
		config = re.ReplaceAllString(config, "${1}'"+values[name]+"'")
	}
	return config, nil
}

// checkWordPressCopy checks the WordPress site of a staging copy: its database is a MariaDB
// database copy, its user is a MariaDB user of the copy in the same database server, and its
// object cache is a Valkey user of the copy.
func checkWordPressCopy(req *agentv1.WebsiteRequest) error {
	wp := req.GetCopyWordpress()
	if wp == nil {
		return nil
	}
	if req.GetCopyFrom() == "" {
		return errors.New("only a staging copy or a clone has a WordPress copy")
	}
	user := req.GetWebsite().GetUnixUser()
	if err := errors.Join(validate.TenantDatabaseName(user, wp.GetDatabase()), validate.TenantDatabaseName(user, wp.GetUser())); err != nil {
		return err
	}
	i := slices.IndexFunc(req.GetCopyDatabases(), func(c *agentv1.DatabaseCopy) bool {
		return c.GetEngine() == "mariadb" && c.GetTo() == wp.GetDatabase()
	})
	if i < 0 {
		return errors.New("the database of the WordPress copy is not a MariaDB database copy")
	}
	server := req.GetCopyDatabases()[i].GetToServer()
	if wordPressCopyUser(req) == nil || !strings.EqualFold(wordPressCopyUser(req).GetDatabaseServer(), server) {
		return errors.New("the user of the WordPress copy is not a MariaDB user of the copy in the database server of its database")
	}
	if wp.GetObjectCache() != "" && objectCacheCopyUser(req) == nil {
		return errors.New("the object cache of the WordPress copy is not a Valkey user of the copy")
	}
	return nil
}

// wordPressCopyUser gives the user of the WordPress copy in copy_users, or nil.
func wordPressCopyUser(req *agentv1.WebsiteRequest) *agentv1.DatabaseUserCopy {
	for _, u := range req.GetCopyUsers() {
		if u.GetEngine() == "mariadb" && u.GetName() == req.GetCopyWordpress().GetUser() {
			return u
		}
	}
	return nil
}

// objectCacheCopyUser gives the Valkey user of the object cache of the WordPress copy in
// copy_users, or nil.
func objectCacheCopyUser(req *agentv1.WebsiteRequest) *agentv1.DatabaseUserCopy {
	name := req.GetCopyWordpress().GetObjectCache()
	for _, u := range req.GetCopyUsers() {
		if name != "" && u.GetEngine() == "valkey" && u.GetName() == name {
			return u
		}
	}
	return nil
}

// wpConfigScript prints the path and the text of the first file that exists. WordPress reads
// wp-config.php in its directory, or in the directory above it.
const wpConfigScript = `for f do
if [ -f "$f" ]; then printf '%s\n' "$f"; exec cat -- "$f"; fi
done
exit 3`

// connectWordPressCopy sets the database copy and its user in wp-config.php of a staging copy,
// and the Valkey database of its object cache. The website user of the copy reads and writes
// the file (CF-05). The passwords go on stdin.
func (d *Deps) connectWordPressCopy(ctx context.Context, req *agentv1.WebsiteRequest, valkeyNumbers map[string]any) error {
	wp := req.GetCopyWordpress()
	if wp == nil {
		return nil
	}
	w := req.GetWebsite()
	path, config, err := d.readWPConfig(ctx, w)
	if errors.Is(err, errNoWPConfig) {
		return fmt.Errorf("the copy has no wp-config.php in %s, so the agent cannot connect the copy to its database copy", documentRoot(w))
	}
	if err != nil {
		return err
	}
	config, err = setWPConfigDatabase(config, map[string]string{
		"DB_NAME": wp.GetDatabase(), "DB_USER": wp.GetUser(), "DB_PASSWORD": wordPressCopyUser(req).GetPassword(),
	})
	if err != nil {
		return err
	}
	if config, err = copyObjectCache(req, config, valkeyNumbers); err != nil {
		return err
	}
	return d.writeWPConfig(ctx, w.GetUnixUser(), path, config)
}

// copyObjectCache gives wp-config.php of a staging copy with the Valkey database of the copy in
// the block of the object cache. A copy with no Valkey database for the object cache gets
// WP_REDIS_DISABLED, when the block of the panel is there: the drop-in of the copy then does
// not use Valkey. When wp-config.php sets the connection outside the block, the first
// definition wins in PHP, so the copy also gets WP_REDIS_DISABLED. The copy never uses the
// object cache of the live site.
func copyObjectCache(req *agentv1.WebsiteRequest, config string, valkeyNumbers map[string]any) (string, error) {
	u := objectCacheCopyUser(req)
	if u == nil && !objectCacheBlock.MatchString(config) {
		return config, nil
	}
	lines := objectCacheLines("", "", 0, 0)
	if u != nil && foreignObjectCacheSetting(config) == "" {
		number, _ := valkeyNumbers[u.GetName()].(int)
		i := slices.IndexFunc(req.GetDatabaseServers(), func(s *agentv1.DatabaseServer) bool { return strings.EqualFold(s.GetId(), u.GetDatabaseServer()) })
		if number < 1 || i < 0 {
			return "", errors.New("the agent does not know the Valkey database of the object cache of the copy")
		}
		lines = objectCacheLines(u.GetName(), u.GetPassword(), req.GetDatabaseServers()[i].GetPort(), number)
	}
	return putObjectCacheBlock(config, lines)
}

// wpHost gives the host of an address of a WordPress site, for example acme.example from
// https://acme.example/blog.
func wpHost(address string) (string, error) {
	u, err := url.Parse(address)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Port() != "" || validate.Domain(u.Hostname()) != nil {
		return "", fmt.Errorf("%q is not the address of a site: http:// or https:// and a domain", wpText(address, 100))
	}
	return strings.ToLower(u.Hostname()), nil
}

// wpReplaceOptions are the options of the search-replace of a staging copy. WordPress
// recommends to keep the GUIDs of the posts. With --all-tables-with-prefix, the replace also
// changes the tables of the plugins.
var wpReplaceOptions = []string{"--all-tables-with-prefix", "--skip-columns=guid", "--report-changed-only"}

// wpConstantAddress splits an address in wp-config.php into the scheme, the host and the rest.
var wpConstantAddress = regexp.MustCompile(`^(https?://)([^/?#]+)(.*)$`)

// wpReplaceHosts replaces the hosts in the addresses of the database with to. "//" keeps
// http and https. "\/\/" is the same address in JSON, for example in the blocks of the editor.
//
// A staging copy gets a plain replace for each host, the longest host first, as WordPress
// recommends: WP-CLI does it in SQL, so it is fast. A plain replace does not see where a host
// ends: the replace of acme.example also changes acme.example.net and the bucket
// acme.example.s3.amazonaws.com. For a staging copy, which is for tests, the speed is more
// important.
//
// A clone is a live site, and bounded is true. Then the agent replaces all the hosts in one
// pass with a regular expression, and the host must end where the name ends. The same
// applies when the address of the copy starts with a host, for example acme.example.org and
// acme.example: a plain replace would also change the addresses that it wrote. This replace
// is the same when the job runs again. WP-CLI does a replace with a regular expression in PHP,
// row by row, which is much slower, so the command has a long time limit.
func (d *Deps) wpReplaceHosts(ctx context.Context, site *Site, hosts []string, to string, bounded bool) error {
	if !bounded && !slices.ContainsFunc(hosts, func(h string) bool { return strings.HasPrefix(to, h) }) {
		for _, h := range hosts {
			for _, slash := range []string{"//", `\/\/`} {
				args := append([]string{"search-replace", slash + h, slash + to}, wpReplaceOptions...)
				if _, err := d.wpFor(ctx, site, wpReplaceLimit, "", append(args, wpMaintenance...)...); err != nil {
					return err
				}
			}
		}
		return nil
	}
	quoted := make([]string, len(hosts))
	for i, h := range hosts {
		quoted[i] = regexp.QuoteMeta(h)
	}
	pattern := `(//|\\/\\/)(?:` + strings.Join(quoted, "|") + `)(?![A-Za-z0-9-]|\.[A-Za-z0-9])`
	args := append([]string{"search-replace", pattern, "${1}" + to, "--regex", "--regex-delimiter=~", "--regex-flags=i"}, wpReplaceOptions...)
	_, err := d.wpFor(ctx, site, wpReplaceLimit, "", append(args, wpMaintenance...)...)
	return err
}

// StageWordPress makes the WordPress site of a new staging copy or clone use the address of
// the copy.
func (d *Deps) StageWordPress(req *agentv1.StageWordPressRequest) (jobs.Job, error) {
	errs := []error{validate.ID(req.GetWebsiteId())}
	to, err := wpHost(req.GetUrl())
	if err != nil || !strings.HasPrefix(req.GetUrl(), "https://") {
		errs = append(errs, errors.New("the address of the copy must be https:// and a domain"))
	}
	if len(req.GetFromUrls()) > 10 {
		errs = append(errs, errors.New("the panel can send 10 addresses of the live site"))
	}
	var from []string
	for _, u := range req.GetFromUrls() {
		h, err := wpHost(u)
		errs = append(errs, err)
		from = append(from, h)
	}
	if err := errors.Join(errs...); err != nil {
		return jobs.Job{}, err
	}
	var inv wpInventory
	steps := []jobs.Step{
		{Name: "Replace the site address", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(req.GetWebsiteId())
			if err != nil {
				return err
			}
			hosts := slices.Clone(from)
			// The database copy can have a different address than the panel knows.
			for _, option := range []string{"home", "siteurl"} {
				out, err := d.wp(ctx, site, "", append([]string{"option", "get", option}, wpMaintenance...)...)
				if err != nil {
					return fmt.Errorf("WordPress does not operate in the copy: %w", err)
				}
				if h, err := wpHost(strings.TrimSpace(out)); err == nil {
					hosts = append(hosts, h)
				}
			}
			hosts = slices.DeleteFunc(hosts, func(h string) bool { return h == to })
			// The longest host first: acme.example.org before acme.example.
			slices.SortFunc(hosts, func(a, b string) int { return cmp.Or(len(b)-len(a), strings.Compare(a, b)) })
			hosts = slices.Compact(hosts)
			if len(hosts) > 0 {
				if err := d.wpReplaceHosts(ctx, site, hosts, to, req.GetClone()); err != nil {
					return err
				}
			}
			// wp-config.php can set the address in WP_HOME and WP_SITEURL.
			for _, name := range []string{"WP_HOME", "WP_SITEURL"} {
				out, err := d.wp(ctx, site, "", "config", "get", name)
				if err != nil {
					continue
				}
				m := wpConstantAddress.FindStringSubmatch(strings.TrimSpace(out))
				if m == nil || !slices.Contains(hosts, strings.ToLower(m[2])) {
					continue
				}
				if _, err := d.wp(ctx, site, "", "config", "set", name, m[1]+to+m[3], "--type=constant"); err != nil {
					return err
				}
			}
			// The commands above read options through the object cache of the copy, and the
			// replace changed them in the database only. An object cache that does not
			// connect has nothing to flush, so a failed flush does not stop the job.
			if _, err := d.wp(ctx, site, "", append([]string{"cache", "flush"}, wpMaintenance...)...); err != nil {
				slog.Warn("no flush of the object cache of the staging copy", "website", req.GetWebsiteId(), "err", err)
			}
			return nil
		}},
		{Name: "Hide from search engines", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(req.GetWebsiteId())
			if err != nil {
				return err
			}
			if _, err := d.wp(ctx, site, "", append([]string{"option", "update", "blog_public", "0"}, wpMaintenance...)...); err != nil {
				return err
			}
			// Plugins read the type of the environment, for example to send no email from a
			// copy. A wp-config.php with no anchor for a new constant is not an error.
			if _, err := d.wp(ctx, site, "", "config", "set", "WP_ENVIRONMENT_TYPE", "staging", "--type=constant"); err != nil {
				slog.Warn("no WP_ENVIRONMENT_TYPE in the staging copy", "website", req.GetWebsiteId(), "err", err)
			}
			return nil
		}},
		{Name: "Check WordPress", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(req.GetWebsiteId())
			if err != nil {
				return err
			}
			inv, err = d.checkWordPress(ctx, site)
			return err
		}},
	}
	if req.GetClone() {
		steps = slices.DeleteFunc(steps, func(s jobs.Step) bool { return s.Name == "Hide from search engines" })
	}
	// The replace of a large database can take more than an hour, mostly for a clone.
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Long: true, Steps: steps,
		Result: func() map[string]any { return map[string]any{"wordpress": inv.result()} }}, nil
}
