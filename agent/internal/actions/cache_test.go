package actions

import (
	"context"
	"errors"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/edgehooks"
)

func cacheSettings(ttl int32, exclude ...string) *agentv1.WebsiteEdge {
	return &agentv1.WebsiteEdge{Cache: &agentv1.WebsiteCache{TtlSeconds: ttl, Exclude: exclude}}
}

// A change of the page cache changes the edge route, empties the cache of the website and
// writes the must-use plugin. The same value again does not empty the cache.
func TestSetWebsiteEdgeTurnsOnThePageCache(t *testing.T) {
	d, f, edge := deps(t)
	d.CacheToken = func(id string) string { return "token-of-" + id }
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	f.Calls, f.Inputs = nil, nil
	set := func(e *agentv1.WebsiteEdge) {
		t.Helper()
		if err := run(t)(d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Edge: e})); err != nil {
			t.Fatal(err)
		}
	}
	set(cacheSettings(600, "/shop/"))
	got := edge.sites[websiteID].Cache
	if got == nil || got.TTL != 600 || strings.Join(got.Exclude, " ") != "/shop/" {
		t.Fatalf("cache = %+v", got)
	}
	if len(edge.purges) != 1 || strings.Join(edge.purges[0], " ") != "acme.example" {
		t.Errorf("purges = %v", edge.purges)
	}
	plugin := strings.Join(f.Inputs, "\n")
	for _, want := range []string{"Plugin Name: Cloudfactory page cache", "const TOKEN = 'token-of-" + websiteID + "';", "'/.cloudfactory/purge'", "'X-Cloudfactory-Purge' => self::TOKEN"} {
		if !strings.Contains(plugin, want) {
			t.Errorf("the plugin has no %q:\n%s", want, plugin)
		}
	}
	if c := strings.Join(f.Calls, "\n"); !strings.Contains(c, "runuser -u acme_x7k2 -- sh -c") || !strings.Contains(c, "/acme_x7k2/app/public") {
		t.Errorf("calls:\n%s", c)
	}
	set(cacheSettings(600, "/shop/"))
	if len(edge.purges) != 1 {
		t.Errorf("the same value emptied the cache again: %v", edge.purges)
	}
	// The start and the end of the maintenance mode empty the cache.
	inMaintenance := cacheSettings(600, "/shop/")
	inMaintenance.Maintenance = &agentv1.WebsiteMaintenance{Allow: []string{"192.0.2.10"}}
	set(inMaintenance)
	set(cacheSettings(600, "/shop/"))
	if len(edge.purges) != 3 {
		t.Errorf("the maintenance mode did not empty the cache: %v", edge.purges)
	}
	// No page cache: the route has no cache, and the agent removes the plugin.
	f.Calls = nil
	set(nil)
	if edge.sites[websiteID].Cache != nil || len(edge.purges) != 4 {
		t.Errorf("cache = %+v, purges = %v", edge.sites[websiteID].Cache, edge.purges)
	}
	if c := strings.Join(f.Calls, "\n"); !strings.Contains(c, "grep -q 'Cloudfactory page cache'") || !strings.Contains(c, "rm -f") {
		t.Errorf("the agent did not remove the plugin:\n%s", c)
	}
}

func TestTheAgentRefusesAPageCacheThatIsNotCorrect(t *testing.T) {
	many := make([]string, 51)
	for i := range many {
		many[i] = "/p" + string(rune('a'+i%26)) + "/"
	}
	for name, c := range map[string]*agentv1.WebsiteCache{
		"short time":  {TtlSeconds: 10},
		"long time":   {TtlSeconds: 86401},
		"bad path":    {TtlSeconds: 600, Exclude: []string{"/a b"}},
		"pattern":     {TtlSeconds: 600, Exclude: []string{"/shop/*"}},
		"many paths":  {TtlSeconds: 600, Exclude: many},
		"no slash":    {TtlSeconds: 600, Exclude: []string{"shop"}},
		"parent path": {TtlSeconds: 600, Exclude: []string{"/a/../b"}},
	} {
		if err := checkEdge(&agentv1.WebsiteEdge{Cache: c}); err == nil {
			t.Errorf("%s: no error", name)
		}
	}
	if err := checkEdge(cacheSettings(60, "/", "/cart/", "/wp-login.php")); err != nil {
		t.Error(err)
	}
}

// The panel purges the cache after a deploy. A purge from the website needs a page cache.
func TestPurgeTheCacheOfAWebsite(t *testing.T) {
	d, _, edge := deps(t)
	w := website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")
	w.Domains = append(w.Domains, &agentv1.Domain{Name: "www.acme.example", Kind: "alias"}, &agentv1.Domain{Name: "old.example", Kind: "redirect"})
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: w})); err != nil {
		t.Fatal(err)
	}
	// With no page cache, a purge from the website does nothing.
	if err := d.PurgeCache(context.Background(), websiteID); err != nil || len(edge.purges) != 0 {
		t.Fatalf("PurgeCache = %v, purges = %v", err, edge.purges)
	}
	if err := d.PurgeCache(context.Background(), "01jbq3z5k8n6t4w2x9y7r5p3zz"); !errors.Is(err, edgehooks.ErrUnknownWebsite) {
		t.Errorf("PurgeCache of an unknown website = %v", err)
	}
	if err := run(t)(d.PurgeWebsiteCache(&agentv1.PurgeWebsiteCacheRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2"})); err != nil {
		t.Fatal(err)
	}
	if len(edge.purges) != 1 || strings.Join(edge.purges[0], " ") != "acme.example www.acme.example" {
		t.Errorf("purges = %v", edge.purges)
	}
	if _, err := d.PurgeWebsiteCache(&agentv1.PurgeWebsiteCacheRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "other_x7k2"}); err == nil {
		t.Error("a purge with the user of a different website")
	}
	w.Edge = cacheSettings(600)
	if err := run(t)(d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Edge: w.Edge})); err != nil {
		t.Fatal(err)
	}
	if err := d.PurgeCache(context.Background(), websiteID); err != nil || len(edge.purges) != 3 {
		t.Errorf("PurgeCache = %v, purges = %v", err, edge.purges)
	}
}
