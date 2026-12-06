package actions

import (
	"context"
	"errors"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// staticCmd is the start of the crawl of Staatic: WP-CLI for one hour, with the proxy of the
// crawler.
const staticCmd = asSite + "env XDG_RUNTIME_DIR=/run/user/20001 timeout -k 10 3630 podman exec " +
	"--env HTTP_PROXY=http://127.0.0.1:8080 --workdir /app/public --env HOME=/tmp cf-acme_x7k2 timeout -k 10 3600 wp --path=/app/public "

func staticRequest(destination string) *agentv1.PublishStaticCopyRequest {
	return &agentv1.PublishStaticCopyRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", DestinationUrl: destination}
}

// The agent installs Staatic, sets the copy in /app/static-copy, crawls the website through the
// web server of the container, and counts the files of the copy.
func TestPublishStaticCopyCrawlsTheWebsiteInItsContainer(t *testing.T) {
	d, f := withWordPress(t)
	f.Rules = append([]execx.Rule{
		{Prefix: wpCmd + "plugin is-installed staatic", Err: errors.New("exit status 1")},
		{Prefix: wpCmd + "eval $d = '/app/static-copy'", Output: "PHP Notice: something\n42\n"},
	}, f.Rules...)
	job, err := d.PublishStaticCopy(staticRequest("https://acme.example/"))
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	if got := strings.Join(names, "|"); got != "Install Staatic|Publish static copy|Purge page cache" || !job.Long {
		t.Errorf("steps = %s, long = %v", got, job.Long)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		wpCmd + "core is-installed",
		wpCmd + "plugin install staatic",
		wpCmd + "plugin activate staatic",
		wpCmd + "option update staatic_deployment_method filesystem",
		wpCmd + "option update staatic_destination_url https://acme.example/",
		wpCmd + "option update staatic_filesystem_target_directory /app/static-copy",
		wpCmd + "option update staatic_http_https_to_http 1",
		staticCmd + "staatic publish --force",
	} {
		if !f.Called(want) {
			t.Errorf("no call %q in:\n%s", want, strings.Join(f.Calls, "\n"))
		}
	}
	if got := job.Result()["staticCopy"].(map[string]any)["files"]; got != 42 {
		t.Errorf("files = %v", got)
	}
}

// An installed plugin is not installed again. An error of the crawl is the error of the job.
func TestPublishStaticCopyGivesTheErrorOfStaatic(t *testing.T) {
	d, f := withWordPress(t)
	f.Rules = append([]execx.Rule{
		{Prefix: staticCmd + "staatic publish", Err: errors.New("exit status 1: Error: The destination URL is not valid.")},
	}, f.Rules...)
	job, err := d.PublishStaticCopy(staticRequest("https://acme.example/"))
	err = runSteps(t, job, err)
	if err == nil || err.Error() != "wp staatic publish: Error: The destination URL is not valid." {
		t.Errorf("err = %v", err)
	}
	if f.Called(wpCmd + "plugin install") {
		t.Error("the agent installed an installed plugin again")
	}
}

func TestPublishStaticCopyRefusesAnAddressThatIsNotCorrect(t *testing.T) {
	d, _ := withWordPress(t)
	for _, v := range []string{"", "http://acme.example/", "https://acme.example", "https://acme.example/blog/", "https://acme.example/?a=1",
		"https://a:b@acme.example/", "https://acme.example/#x", "https://acme example/", "https://acme.example/'", "https://-acme.example/"} {
		if _, err := d.PublishStaticCopy(staticRequest(v)); err == nil {
			t.Errorf("%q: no error", v)
		}
	}
	if _, err := d.PublishStaticCopy(&agentv1.PublishStaticCopyRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "other_x7k2", DestinationUrl: "https://acme.example/"}); err == nil {
		t.Error("another user: no error")
	}
}

func TestWithExecEnvNeedsPodmanExec(t *testing.T) {
	if _, err := withExecEnv([]string{"wp", "exec"}, "A=1"); err == nil {
		t.Error("no error")
	}
	got, err := withExecEnv([]string{"timeout", "podman", "exec", "-i", "c"}, "A=1", "B=2")
	if err != nil || strings.Join(got, " ") != "timeout podman exec --env A=1 --env B=2 -i c" {
		t.Errorf("argv = %q, %v", got, err)
	}
}

// With the static copy, a visitor gets the copy and a panel user gets the website. The start
// and the end of the copy empty the page cache.
func TestSetWebsiteEdgeServesTheStaticCopy(t *testing.T) {
	d, _, edge := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	set := func(e *agentv1.WebsiteEdge) {
		t.Helper()
		if err := run(t)(d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Edge: e})); err != nil {
			t.Fatal(err)
		}
	}
	set(cacheSettings(600))
	purges := len(edge.purges)
	static := panelOnlySettings()
	static.Access.StaticCopy = true
	set(static)
	if s := edge.sites[websiteID]; !s.StaticCopy || s.PanelOnly || s.Cache == nil {
		t.Errorf("site = %+v", s)
	}
	if a, err := d.WebsiteAccess(context.Background(), websiteID); err != nil || len(a.Key) != 32 {
		t.Errorf("access = %+v, %v", a, err)
	}
	set(cacheSettings(600))
	if s := edge.sites[websiteID]; s.StaticCopy || s.PanelOnly {
		t.Errorf("site = %+v", s)
	}
	if len(edge.purges) != purges+2 {
		t.Errorf("purges = %v", edge.purges[purges:])
	}
}
