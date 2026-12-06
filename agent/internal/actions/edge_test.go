package actions

import (
	"context"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

const (
	maintenancePage = `<!doctype html><title>Maintenance</title><h1>Acme Hosting</h1><p>Back at 14:00.</p>`
	suspendedPage   = `<!doctype html><title>Suspended</title><h1>Acme Hosting</h1>`
	ownerStopPage   = `<!doctype html><title>Stopped</title><h1>Acme Hosting</h1>`
)

func edgeSettings() *agentv1.WebsiteEdge {
	return &agentv1.WebsiteEdge{
		Maintenance: &agentv1.WebsiteMaintenance{Allow: []string{"203.0.113.7/24", "2001:db8::1"}, Page: maintenancePage},
		StoppedPage: ownerStopPage,
	}
}

// SetWebsiteEdge changes the edge route and keeps the value with the website. The container
// does not restart.
func TestSetWebsiteEdgeChangesTheEdgeRoute(t *testing.T) {
	d, f, edge := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	f.Calls = nil
	if err := run(t)(d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Edge: edgeSettings()})); err != nil {
		t.Fatal(err)
	}
	for _, c := range f.Calls {
		if strings.Contains(c, "systemctl") {
			t.Errorf("the job changed the container: %s", c)
		}
	}
	got := edge.sites[websiteID]
	if got.Maintenance == nil || got.Maintenance.Page != maintenancePage || got.StoppedPage != ownerStopPage {
		t.Fatalf("edge site = %+v", got)
	}
	// The edge proxy gets the masked ranges.
	if strings.Join(got.Maintenance.Allow, " ") != "203.0.113.0/24 2001:db8::1/128" {
		t.Errorf("allow = %v", got.Maintenance.Allow)
	}
	site, _ := d.State.Get(websiteID)
	if site.Website.GetEdge().GetMaintenance().GetPage() != maintenancePage {
		t.Errorf("the state has no maintenance mode: %+v", site.Website.GetEdge())
	}
	// A start of the agent gives the route with the maintenance mode again.
	edge.sites = map[string]caddy.Site{}
	if err := d.RestoreLocalNames(context.Background()); err != nil {
		t.Fatal(err)
	}
	if edge.sites[websiteID].Maintenance == nil {
		t.Error("the route after a start has no maintenance mode")
	}
	// No settings: the route is the usual route.
	if err := run(t)(d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2"})); err != nil {
		t.Fatal(err)
	}
	if got := edge.sites[websiteID]; got.Maintenance != nil || got.StoppedPage != "" {
		t.Errorf("edge site = %+v", got)
	}
}

// A change of the protection keeps the maintenance mode, and a change of the maintenance mode
// keeps the protection: each job changes only its part of the stored website.
func TestTheEdgeSettingsAndTheProtectionAreSeparate(t *testing.T) {
	d, _, edge := deps(t)
	w := website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")
	w.Edge = edgeSettings()
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: w})); err != nil {
		t.Fatal(err)
	}
	if edge.sites[websiteID].Maintenance == nil {
		t.Fatal("a new website does not get its maintenance mode")
	}
	if err := run(t)(d.SetWebsiteSecurity(&agentv1.SetWebsiteSecurityRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Security: protection()})); err != nil {
		t.Fatal(err)
	}
	if got := edge.sites[websiteID]; got.Maintenance == nil || got.Security == nil {
		t.Fatalf("after the protection: %+v", got)
	}
	if err := run(t)(d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: "job-3", WebsiteId: websiteID, UnixUser: "acme_x7k2", Edge: &agentv1.WebsiteEdge{StoppedPage: ownerStopPage}})); err != nil {
		t.Fatal(err)
	}
	if got := edge.sites[websiteID]; got.Maintenance != nil || got.Security == nil || got.Security.Firewall != caddy.FirewallBlock {
		t.Errorf("after the maintenance mode: %+v", got)
	}
}

// A stop for a suspension gets the page of the suspension from the request, and a start keeps
// it for the next stop.
func TestSetWebsitePowerUsesThePageOfTheRequest(t *testing.T) {
	d, _, edge := deps(t)
	w := website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")
	w.Edge = &agentv1.WebsiteEdge{StoppedPage: ownerStopPage}
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: w})); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.SetWebsitePower(&agentv1.SetWebsitePowerRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Power: "stop", Edge: &agentv1.WebsiteEdge{StoppedPage: suspendedPage}})); err != nil {
		t.Fatal(err)
	}
	got := edge.sites[websiteID]
	if !got.Stopped || got.StoppedPage != suspendedPage {
		t.Fatalf("stopped site = %+v", got)
	}
	site, _ := d.State.Get(websiteID)
	if site.Website.GetEdge().GetStoppedPage() != suspendedPage {
		t.Errorf("state = %+v", site.Website.GetEdge())
	}
	// A request with no settings keeps the settings that the agent has.
	if err := run(t)(d.SetWebsitePower(&agentv1.SetWebsitePowerRequest{JobId: "job-3", WebsiteId: websiteID, UnixUser: "acme_x7k2", Power: "start"})); err != nil {
		t.Fatal(err)
	}
	if got := edge.sites[websiteID]; got.Stopped || got.StoppedPage != suspendedPage {
		t.Errorf("started site = %+v", got)
	}
}

func TestTheAgentChecksTheEdgeSettings(t *testing.T) {
	d, _, _ := deps(t)
	big := strings.Repeat("a", validate.MaxEdgePageBytes+1)
	bad := map[string]func(e *agentv1.WebsiteEdge){
		"address":         func(e *agentv1.WebsiteEdge) { e.Maintenance.Allow = []string{"203.0.113.300"} },
		"zone":            func(e *agentv1.WebsiteEdge) { e.Maintenance.Allow = []string{"fe80::1%eth0"} },
		"many addresses":  func(e *agentv1.WebsiteEdge) { e.Maintenance.Allow = make([]string, validate.MaxIpRules+1) },
		"large page":      func(e *agentv1.WebsiteEdge) { e.Maintenance.Page = big },
		"large stopped":   func(e *agentv1.WebsiteEdge) { e.StoppedPage = big },
		"large bandwidth": func(e *agentv1.WebsiteEdge) { e.BandwidthPage = big },
		"not UTF-8":       func(e *agentv1.WebsiteEdge) { e.StoppedPage = "\xff\xfe" },
	}
	for name, change := range bad {
		e := edgeSettings()
		change(e)
		if _, err := d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Edge: e}); err == nil {
			t.Errorf("%s: SetWebsiteEdge accepted it", name)
		}
		if _, err := d.SetWebsitePower(&agentv1.SetWebsitePowerRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Power: "stop", Edge: e}); err == nil {
			t.Errorf("%s: SetWebsitePower accepted it", name)
		}
		w := website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")
		w.Edge = e
		if CheckWebsite(w) == nil {
			t.Errorf("%s: CheckWebsite accepted it", name)
		}
	}
	if err := checkEdge(edgeSettings()); err != nil {
		t.Errorf("a good value: %v", err)
	}
	if _, err := d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "../root", Edge: edgeSettings()}); err == nil {
		t.Error("SetWebsiteEdge accepted a bad Unix user")
	}
}

// The first page of a new website comes from the panel. It keeps the mark of the default page,
// so that a WordPress install replaces it.
func TestANewWebsiteGetsTheFirstPageOfThePanel(t *testing.T) {
	d, f, _ := deps(t)
	page := `<!doctype html><title>Ready</title><h1>Acme Hosting</h1>`
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1"), DefaultPage: page})); err != nil {
		t.Fatal(err)
	}
	got := ""
	for i, c := range f.Calls {
		if strings.Contains(c, `cat >"$1/index.php"`) {
			got = f.Inputs[i]
		}
	}
	if !strings.HasSuffix(got, page) || !strings.Contains(got, wpDefaultPage) || !strings.HasPrefix(got, "<?php\n") {
		t.Errorf("index.php = %q", got)
	}
	// A page with a PHP tag is not a page: the brand texts are not code.
	for _, bad := range []string{`<h1>x</h1><?php system("id"); ?>`, `<?= 1 ?>`, strings.Repeat("a", validate.MaxEdgePageBytes+1)} {
		if _, err := d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID2, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1"), DefaultPage: bad}); err == nil {
			t.Errorf("CreateWebsite accepted the page %.40q", bad)
		}
	}
	if defaultPageFile("") != defaultPage {
		t.Error("no built-in page")
	}
}
