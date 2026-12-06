package actions

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net/url"
	"slices"
	"strconv"
	"strings"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The static copy of a WordPress site (docs/edge.md#static-copy). The plugin Staatic crawls the
// website in its container and writes the pages and the files to staticCopyDir. The web server
// of the container gives the copy with no PHP when the edge proxy asks for it (caddy/static.go).

const (
	// staticCopyDir is the directory of the copy in the container. It is next to the document
	// root, not in it, so the website does not give the copy at other addresses.
	staticCopyDir = "/app/static-copy"
	// staticPlugin is the WordPress plugin that makes the copy.
	staticPlugin = "staatic"
	// staticLimit is the longest time of a publication. A crawl of a large website is slow.
	staticLimit = 60 * time.Minute
	// staticCrawlProxy is the web server of the container. The crawler sends each request there
	// as a proxy request (HTTP_PROXY), so it gets the website and not the copy from the edge
	// proxy. Staatic changes https to http for the crawl (staatic_http_https_to_http).
	staticCrawlProxy = "http://127.0.0.1:8080"
	// maxDestinationURL is the longest address of the copy.
	maxDestinationURL = 2048
)

// staticOptions are the settings of Staatic for a copy in staticCopyDir.
func staticOptions(destination string) [][2]string {
	return [][2]string{
		{"staatic_deployment_method", "filesystem"},
		{"staatic_destination_url", destination},
		{"staatic_filesystem_apache_configs", "0"},
		{"staatic_filesystem_nginx_configs", "0"},
		{"staatic_filesystem_symlink_uploads", "0"},
		{"staatic_filesystem_target_directory", staticCopyDir},
		{"staatic_http_https_to_http", "1"},
	}
}

// checkDestinationURL checks the address of a copy: https, a host, the path "/", and nothing
// else.
func checkDestinationURL(v string) error {
	u, err := url.Parse(v)
	if err != nil || u.Scheme != "https" || u.Host == "" || u.User != nil || u.Path != "/" || u.RawQuery != "" || u.Fragment != "" ||
		len(v) > maxDestinationURL || strings.ContainsAny(v, " \t\r\n'\"\\") {
		return errors.New("the address of the static copy must be https with a host and the path /")
	}
	return validate.Domain(u.Hostname())
}

// staticCopyFiles is the PHP code that counts the files of the copy. A copy with no index.html
// is not complete.
const staticCopyFiles = `$d = '` + staticCopyDir + `';
if (!is_file($d . '/index.html')) { fwrite(STDERR, 'The static copy has no index.html.'); exit(1); }
$n = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS)) as $f) { $n++; }
echo $n;`

// PublishStaticCopy makes the static copy of a WordPress site, and purges the page cache.
func (d *Deps) PublishStaticCopy(req *agentv1.PublishStaticCopyRequest) (jobs.Job, error) {
	if err := errors.Join(validate.ID(req.GetWebsiteId()), validate.UnixUser(req.GetUnixUser()), checkDestinationURL(req.GetDestinationUrl())); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), req.GetUnixUser()); err != nil {
		return jobs.Job{}, err
	}
	var site *Site
	files := 0
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Long: true, Steps: []jobs.Step{
		{Name: "Install Staatic", Do: func(ctx context.Context) error {
			var err error
			if site, err = d.wordpressSite(req.GetWebsiteId()); err != nil {
				return err
			}
			if err := d.checkWPCLI(ctx, site); err != nil {
				return err
			}
			if _, err := d.wp(ctx, site, "", "core", "is-installed"); err != nil {
				return errors.New("WordPress is not installed on this website")
			}
			if _, err := d.wp(ctx, site, "", "plugin", "is-installed", staticPlugin); err != nil {
				if _, err := d.wp(ctx, site, "", "plugin", "install", staticPlugin); err != nil {
					return err
				}
			}
			if _, err := d.wp(ctx, site, "", "plugin", "activate", staticPlugin); err != nil {
				return err
			}
			for _, o := range staticOptions(req.GetDestinationUrl()) {
				if _, err := d.wp(ctx, site, "", "option", "update", o[0], o[1]); err != nil {
					return err
				}
			}
			return nil
		}},
		{Name: "Publish static copy", Do: func(ctx context.Context) error {
			argv, err := d.wpArgv(site, staticLimit, false)
			if err != nil {
				return err
			}
			if argv, err = withExecEnv(argv, "HTTP_PROXY="+staticCrawlProxy); err != nil {
				return err
			}
			args := []string{"staatic", "publish", "--force"}
			ctx, cancel := context.WithTimeout(ctx, staticLimit+time.Minute)
			defer cancel()
			if _, err := d.Run.Run(ctx, argv[0], append(argv[1:], args...)...); err != nil {
				return wpError(args, err)
			}
			out, err := d.wp(ctx, site, "", "eval", staticCopyFiles)
			if err != nil {
				return err
			}
			lines := strings.Split(strings.TrimSpace(out), "\n")
			files, _ = strconv.Atoi(strings.TrimSpace(lines[len(lines)-1]))
			return nil
		}},
		{Name: "Purge page cache", Do: func(ctx context.Context) error {
			if err := d.PurgeCache(ctx, req.GetWebsiteId()); err != nil {
				slog.Warn("purge the page cache after a static copy", "website", req.GetWebsiteId(), "err", err)
			}
			return nil
		}},
	}, Result: func() map[string]any {
		return map[string]any{"staticCopy": map[string]any{"files": files}}
	}}, nil
}

// withExecEnv adds environment variables to the command of "podman exec" from wpArgv.
func withExecEnv(argv []string, env ...string) ([]string, error) {
	i := slices.Index(argv, "exec")
	if i < 1 || argv[i-1] != "podman" {
		return nil, fmt.Errorf("no podman exec in %q", argv)
	}
	extra := make([]string, 0, 2*len(env))
	for _, e := range env {
		extra = append(extra, "--env", e)
	}
	return slices.Concat(argv[:i+1], extra, argv[i+1:]), nil
}
