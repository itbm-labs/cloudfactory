package actions

import (
	"context"
	"encoding/json"
	"strings"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// block sends SetBandwidthBlock for the website of the tests.
func block(t *testing.T, d *Deps, job string, blocked bool) {
	t.Helper()
	if err := run(t)(d.SetBandwidthBlock(&agentv1.BandwidthBlockRequest{JobId: job, WebsiteId: websiteID, UnixUser: "acme_x7k2", Blocked: blocked})); err != nil {
		t.Fatal(err)
	}
}

// A bandwidth block changes only the edge route: the edge proxy gives the bandwidth page, and
// the container of the website continues to operate. The state keeps the block.
func TestSetBandwidthBlockChangesTheEdgeRoute(t *testing.T) {
	d, f, edge := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	f.Calls = nil
	job, err := d.SetBandwidthBlock(&agentv1.BandwidthBlockRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Blocked: true})
	if err != nil {
		t.Fatal(err)
	}
	// The step names agree with the steps of AgentAction::SetBandwidthBlock in the panel.
	if len(job.Steps) != 1 || job.Steps[0].Name != "Set edge proxy routes" || job.Key != websiteID {
		t.Errorf("job = %+v", job)
	}
	if err := run(t)(job, nil); err != nil {
		t.Fatal(err)
	}
	for _, c := range f.Calls {
		if strings.Contains(c, "systemctl") || strings.Contains(c, "podman") {
			t.Errorf("the job changed the container: %s", c)
		}
	}
	site, _ := d.State.Get(websiteID)
	got := edge.sites[websiteID]
	if !got.BandwidthBlocked || got.Stopped || len(got.Hosts) != 1 || got.Port != site.Port || !site.BandwidthBlocked {
		t.Errorf("edge site = %+v, state = %+v", got, site)
	}
	route, _ := json.Marshal(caddy.SiteRoute(got, "169.254.77.1"))
	if !strings.Contains(string(route), "hosting plan for this month") || strings.Contains(string(route), "reverse_proxy") {
		t.Errorf("route = %s", route)
	}
	// The end of the block gives the route to the container again.
	block(t, d, "job-3", false)
	if got := edge.sites[websiteID]; got.BandwidthBlocked {
		t.Errorf("edge site = %+v", got)
	}
	if site, _ := d.State.Get(websiteID); site.BandwidthBlocked {
		t.Errorf("the state keeps the block: %+v", site)
	}
}

// The panel sends the edge settings with the block: the edge proxy gives the bandwidth page with
// the brand of the customer. The state keeps the page, so a start of the agent gives it again.
func TestSetBandwidthBlockGivesThePageOfThePanel(t *testing.T) {
	const branded = `<!doctype html><title>This website is not available</title><h1>Acme Hosting</h1>`
	d, _, edge := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	e := &agentv1.WebsiteEdge{StoppedPage: ownerStopPage, BandwidthPage: branded}
	if err := run(t)(d.SetBandwidthBlock(&agentv1.BandwidthBlockRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Blocked: true, Edge: e})); err != nil {
		t.Fatal(err)
	}
	routed := func(after string) {
		t.Helper()
		got := edge.sites[websiteID]
		route, _ := json.Marshal(caddy.SiteRoute(got, "169.254.77.1"))
		if !got.BandwidthBlocked || got.BandwidthPage != branded || !strings.Contains(string(route), "Acme Hosting") || strings.Contains(string(route), "hosting plan for this month") {
			t.Errorf("after %s: route = %s", after, route)
		}
	}
	routed("the block")
	if site, _ := d.State.Get(websiteID); site.Website.GetEdge().GetBandwidthPage() != branded || site.Website.GetEdge().GetStoppedPage() != ownerStopPage {
		t.Errorf("the state has no pages: %+v", site.Website.GetEdge())
	}
	edge.sites = map[string]caddy.Site{}
	if err := d.RestoreLocalNames(context.Background()); err != nil {
		t.Fatal(err)
	}
	routed("a start of the agent")
	// A block with no edge settings keeps the settings of the state.
	block(t, d, "job-3", true)
	routed("a block with no edge settings")
}

// The block stays after each change that sets the edge route again: a domain, the protection,
// the edge settings, a runtime change and a start of the agent.
func TestTheBandwidthBlockStaysAfterAChangeOfTheRoute(t *testing.T) {
	d, _, edge := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	block(t, d, jobID2, true)
	blocked := func(after string) {
		t.Helper()
		if got := edge.sites[websiteID]; !got.BandwidthBlocked || got.Stopped {
			t.Errorf("after %s: edge site = %+v", after, got)
		}
		if site, _ := d.State.Get(websiteID); site == nil || !site.BandwidthBlocked {
			t.Errorf("after %s: state = %+v", after, site)
		}
	}
	if err := run(t)(d.AddDomain(&agentv1.DomainRequest{JobId: "job-3", WebsiteId: websiteID, Domain: "www.acme.example", Kind: "alias"})); err != nil {
		t.Fatal(err)
	}
	blocked("a new domain")
	if err := run(t)(d.SetWebsiteSecurity(&agentv1.SetWebsiteSecurityRequest{JobId: "job-4", WebsiteId: websiteID, UnixUser: "acme_x7k2", Security: protection()})); err != nil {
		t.Fatal(err)
	}
	blocked("a change of the protection")
	if err := run(t)(d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: "job-5", WebsiteId: websiteID, UnixUser: "acme_x7k2", Edge: edgeSettings()})); err != nil {
		t.Fatal(err)
	}
	blocked("a change of the edge settings")
	if err := run(t)(d.SetRuntime(&agentv1.WebsiteRequest{JobId: "job-6", Website: website("ghcr.io/cloudfactory/frankenphp-php8.5:8.5.0-1")})); err != nil {
		t.Fatal(err)
	}
	blocked("a runtime change")
	if site, _ := d.State.Get(websiteID); edge.sites[websiteID].Port != site.Port || site.Suffix != "-b" {
		t.Errorf("the route does not have the new port: %+v, state %+v", edge.sites[websiteID], site)
	}
	// An edge proxy that lost its configuration, or a restart of the agent or of the server.
	edge.sites = map[string]caddy.Site{}
	if err := d.RestoreLocalNames(context.Background()); err != nil {
		t.Fatal(err)
	}
	blocked("a start of the agent")
}

// During a block, the route has no purge path and no cache: a purge from the website or from the
// panel does not reach the pages from before the block. Thus the end of a block empties the
// cache of a website with a page cache. The start of a block does not.
func TestTheEndOfABandwidthBlockEmptiesThePageCache(t *testing.T) {
	d, _, edge := deps(t)
	w := website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")
	w.Domains = append(w.Domains, &agentv1.Domain{Name: "www.acme.example", Kind: "alias"})
	w.Edge = cacheSettings(600)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: w})); err != nil {
		t.Fatal(err)
	}
	edge.purges = nil
	block(t, d, jobID2, true)
	block(t, d, "job-3", true)
	if len(edge.purges) != 0 {
		t.Errorf("the block emptied the cache: %v", edge.purges)
	}
	block(t, d, "job-4", false)
	if got := edge.sites[websiteID]; got.BandwidthBlocked || got.Cache == nil {
		t.Errorf("edge site = %+v", got)
	}
	if len(edge.purges) != 1 || strings.Join(edge.purges[0], " ") != "acme.example www.acme.example" {
		t.Errorf("purges = %v", edge.purges)
	}
	// A website that has no block, and a website with no page cache, keep their pages.
	block(t, d, "job-5", false)
	if err := run(t)(d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: "job-6", WebsiteId: websiteID, UnixUser: "acme_x7k2"})); err != nil {
		t.Fatal(err)
	}
	edge.purges = nil
	block(t, d, "job-7", true)
	block(t, d, "job-8", false)
	if len(edge.purges) != 0 {
		t.Errorf("purges = %v", edge.purges)
	}
}

// A stopped website gives the page of a stopped website, also with a bandwidth block. A start
// gives the bandwidth page again, not the route to the container.
func TestAStoppedWebsiteWinsOverTheBandwidthBlock(t *testing.T) {
	d, _, edge := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	block(t, d, jobID2, true)
	if err := run(t)(d.SetWebsitePower(&agentv1.SetWebsitePowerRequest{JobId: "job-3", WebsiteId: websiteID, UnixUser: "acme_x7k2", Power: "stop"})); err != nil {
		t.Fatal(err)
	}
	got := edge.sites[websiteID]
	route, _ := json.Marshal(caddy.SiteRoute(got, "169.254.77.1"))
	if !got.Stopped || !strings.Contains(string(route), "The website is stopped") || strings.Contains(string(route), "hosting plan for this month") {
		t.Errorf("route of a stopped website = %s", route)
	}
	// The block of a stopped website stays for its next start.
	block(t, d, "job-4", true)
	if got := edge.sites[websiteID]; !got.Stopped || !got.BandwidthBlocked {
		t.Errorf("edge site = %+v", got)
	}
	if err := run(t)(d.SetWebsitePower(&agentv1.SetWebsitePowerRequest{JobId: "job-5", WebsiteId: websiteID, UnixUser: "acme_x7k2", Power: "start"})); err != nil {
		t.Fatal(err)
	}
	if got := edge.sites[websiteID]; got.Stopped || !got.BandwidthBlocked {
		t.Errorf("edge site after the start = %+v", got)
	}
}

// A worker has no route in the edge proxy. The agent keeps the block for a later change.
func TestAWorkerKeepsTheBandwidthBlockWithNoRoute(t *testing.T) {
	d, _, edge := deps(t)
	// The container of a worker must operate for this time only.
	d.ReadyTimeout = 10 * time.Millisecond
	w := website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")
	w.Worker, w.Domains, w.Runtime, w.Command = true, nil, "node", []string{"node", "worker.js"}
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: w})); err != nil {
		t.Fatal(err)
	}
	edge.sites = map[string]caddy.Site{}
	block(t, d, jobID2, true)
	if len(edge.sites) != 0 {
		t.Errorf("edge sites = %+v", edge.sites)
	}
	if site, _ := d.State.Get(websiteID); !site.BandwidthBlocked {
		t.Errorf("state = %+v", site)
	}
}

// The agent checks the request: the IDs, the Unix user, and that the Unix user is the user of
// the website.
func TestSetBandwidthBlockChecksTheRequest(t *testing.T) {
	d, _, _ := deps(t)
	for name, req := range map[string]*agentv1.BandwidthBlockRequest{
		"website": {JobId: jobID, WebsiteId: "../x", UnixUser: "acme_x7k2", Blocked: true},
		"user":    {JobId: jobID, WebsiteId: websiteID, UnixUser: "../root", Blocked: true},
	} {
		if _, err := d.SetBandwidthBlock(req); err == nil {
			t.Errorf("%s: the agent accepted it", name)
		}
	}
	// The agent does not know the website.
	if err := run(t)(d.SetBandwidthBlock(&agentv1.BandwidthBlockRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Blocked: true})); err == nil || !strings.Contains(err.Error(), "does not know") {
		t.Errorf("err = %v", err)
	}
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	// The agent checks the edge settings, as for SetWebsiteEdge.
	big := &agentv1.WebsiteEdge{BandwidthPage: strings.Repeat("a", validate.MaxEdgePageBytes+1)}
	if _, err := d.SetBandwidthBlock(&agentv1.BandwidthBlockRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Blocked: true, Edge: big}); err == nil || !strings.Contains(err.Error(), "page of a bandwidth block") {
		t.Errorf("err = %v", err)
	}
	// A different Unix user is not the user of the website.
	if _, err := d.SetBandwidthBlock(&agentv1.BandwidthBlockRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "bolt_k3m9", Blocked: true}); err == nil {
		t.Error("the agent accepted the Unix user of a different website")
	}
}
