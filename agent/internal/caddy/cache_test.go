package caddy

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"regexp"
	"strings"
	"testing"
)

func cachedSite() Site {
	return Site{WebsiteID: "W1", Port: 20001, Hosts: []string{"acme.example", "www.acme.example"}, Primary: "acme.example",
		Security: &Security{Firewall: FirewallBlock}, Maintenance: &Maintenance{Allow: []string{"203.0.113.0/24"}},
		Cache: &Cache{TTL: 900, Exclude: []string{"/shop/", "/feed"}}}
}

// handlers gives the handlers of a route of a subroute.
func handlers(t *testing.T, h any, route int) []any {
	t.Helper()
	routes := h.(map[string]any)["routes"].([]any)
	return routes[route].(map[string]any)["handle"].([]any)
}

func jsonOf(v any) string {
	b, _ := json.Marshal(v)
	return string(b)
}

// The purge path comes first, the maintenance mode and the protection examine each request
// before the cache, and the cache comes before the website.
func TestThePageCacheComesAfterTheProtection(t *testing.T) {
	route := SiteRoute(cachedSite(), "169.254.77.1")
	purge := route["handle"].([]any)[1]
	if got := jsonOf(purge.(map[string]any)["routes"].([]any)[0]); !strings.Contains(got, `"path":["/.cloudfactory/purge"]`) ||
		!strings.Contains(got, `"dial":"169.254.77.1:19515"`) || !strings.Contains(got, `"rewrite":{"uri":"/purge"}`) || !strings.Contains(got, `"X-Cloudfactory-Website":["W1"]`) {
		t.Errorf("purge route = %s", got)
	}
	maintenance := handlers(t, purge, 1)[0]
	if !strings.Contains(jsonOf(maintenance.(map[string]any)["routes"].([]any)[0]), `"remote_ip"`) {
		t.Fatalf("no maintenance mode: %s", jsonOf(maintenance))
	}
	protection := handlers(t, maintenance, 0)[0]
	routes := protection.(map[string]any)["routes"].([]any)
	if !strings.Contains(jsonOf(routes[0]), `"handler":"waf"`) {
		t.Fatalf("no firewall: %s", jsonOf(protection))
	}
	cache := handlers(t, protection, len(routes)-1)[0]
	bypass := cache.(map[string]any)["routes"].([]any)[0].(map[string]any)
	if jsonOf(bypass["handle"]) != `[{"handler":"reverse_proxy","headers":{"request":{"delete":["X-Cf-Firewall-Id"],"set":{"X-Cloudfactory-Static":["{http.vars.cf_static}"]}}},"upstreams":[{"dial":"169.254.77.1:20001"}]}]` {
		t.Errorf("bypass = %s", jsonOf(bypass["handle"]))
	}
	match := jsonOf(bypass["match"])
	for _, want := range []string{
		`"Cookie":{"pattern"`, `"/feed"`, `"/shop"`, `"/shop/*"`, `"/wp-admin/*"`, `"/wp-login.php"`, `"/cart"`, `"/cart/*"`,
		`"query":{"wc-ajax":["*"]}`, `"Authorization":[]`, `"Range":[]`, `"not":[{"method":["GET","HEAD"]}]`,
	} {
		if !strings.Contains(match, want) {
			t.Errorf("the bypass has no %s:\n%s", want, match)
		}
	}
	cached := jsonOf(handlers(t, cache, 1))
	want := `[{"Configuration":{"DefaultCache":{"ttl":"900s"}},"handler":"cache"},` +
		`{"handler":"headers","response":{"deferred":true,"require":{"headers":{"Set-Cookie":[]}},"set":{"Cache-Control":["no-store"]}}},` +
		`{"handler":"reverse_proxy","headers":{"request":{"delete":["X-Cf-Firewall-Id"],"set":{"X-Cloudfactory-Static":["{http.vars.cf_static}"]}}},"upstreams":[{"dial":"169.254.77.1:20001"}]}]`
	if cached != want {
		t.Errorf("cached route:\n%s\nwant:\n%s", cached, want)
	}
}

// A stopped website, a page and the routes of the services of the panel have no cache.
func TestSomeRoutesHaveNoPageCache(t *testing.T) {
	stopped := cachedSite()
	stopped.Stopped = true
	page := cachedSite()
	page.Page = "mail"
	prefix := cachedSite()
	prefix.Path = "/01jbq3z5k8n6/"
	for name, s := range map[string]Site{"stopped": stopped, "page": page, "path": prefix} {
		b, _ := json.Marshal(SiteRoute(s, "169.254.77.1"))
		if strings.Contains(string(b), `"handler":"cache"`) || strings.Contains(string(b), CachePurgePath) {
			t.Errorf("%s: the route has the cache:\n%s", name, b)
		}
	}
	none := cachedSite()
	none.Cache = nil
	if b, _ := json.Marshal(SiteRoute(none, "169.254.77.1")); strings.Contains(string(b), `"handler":"cache"`) {
		t.Errorf("a website with no cache: %s", b)
	}
}

// The cache key has no cookies. Thus each request with a cookie of a visitor who signed in, has
// a cart or wrote a comment goes to the website. Other cookies, for example of statistics, do
// not stop the cache.
func TestThePageCacheSkipsTheVisitorsWhoSignedIn(t *testing.T) {
	re := regexp.MustCompile(cacheBypassCookies)
	for cookie, want := range map[string]bool{
		"wordpress_logged_in_0a1b=admin%7C1":                 true,
		"_ga=GA1.1; wp_woocommerce_session_0a1b=x":           true,
		"woocommerce_items_in_cart=1":                        true,
		"woocommerce_cart_hash=ab":                           true,
		"comment_author_0a1b=Ann":                            true,
		"wp-postpass_0a1b=%24P%24":                           true,
		"edd_items_in_cart=1":                                true,
		"_ga=GA1.1.1; _gid=GA1.2":                            false,
		"wordpress_test_cookie=WP+Cookie+check":              false,
		"my_wordpress_logged_in_=x":                          false,
		"pll_language=en; wp-settings-1=libraryContent%3Dbr": false,
	} {
		if got := re.MatchString(cookie); got != want {
			t.Errorf("%q: %v, want %v", cookie, got, want)
		}
	}
}

func TestThePurgePatternHasOnlyTheHostsOfTheWebsite(t *testing.T) {
	re := regexp.MustCompile(PurgePattern([]string{"acme.example", "www.acme.example"}))
	for key, want := range map[string]bool{
		"GET-https-acme.example-/":               true,
		"HEAD-https-www.acme.example-/a?b=1":     true,
		"IDX_GET-https-ACME.Example:443-/a":      true,
		"GET-http-acme.example-/":                true,
		"GET-https-acme.example.evil.example-/":  false,
		"GET-https-xacme.example-/":              false,
		"GET-https-acmexexample-/":               false,
		"GET-https-shop.example-/acme.example-/": false,
	} {
		if got := re.MatchString(key); got != want {
			t.Errorf("%q: %v, want %v", key, got, want)
		}
	}
}

// The agent sends the pattern in the raw request line: Souin reads it from there.
func TestPurgeSendsThePatternToTheAdminAPI(t *testing.T) {
	var method, uri string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		method, uri = r.Method, r.RequestURI
		w.WriteHeader(http.StatusNoContent)
	}))
	defer srv.Close()
	c := New(srv.URL)
	if err := c.Purge(context.Background(), []string{"acme.example"}); err != nil {
		t.Fatal(err)
	}
	if method != "PURGE" || uri != "/souin-api/souin/"+PurgePattern([]string{"acme.example"}) {
		t.Errorf("request = %s %s", method, uri)
	}
	method = ""
	if err := c.Purge(context.Background(), nil); err != nil || method != "" {
		t.Errorf("a purge with no hosts: %v, %q", err, method)
	}
	// With no route with the cache, Souin has no API.
	missing := httptest.NewServer(http.NotFoundHandler())
	defer missing.Close()
	if err := New(missing.URL).Purge(context.Background(), []string{"acme.example"}); err != nil {
		t.Errorf("a purge with no cache: %v", err)
	}
	broken := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusInternalServerError) }))
	defer broken.Close()
	if err := New(broken.URL).Purge(context.Background(), []string{"acme.example"}); err == nil {
		t.Error("no error for status 500")
	}
}

// The cache uses 1/16 of the memory of the server or less, with answers of the largest size.
func TestTheCacheHasALimitForTheMemoryOfTheServer(t *testing.T) {
	for memory, want := range map[uint64]int{0: 256, 1 << 30: 256, 4 << 30: 1024, 16 << 30: 4096, 256 << 30: 8192} {
		if got := CacheEntriesFor(memory); got != want {
			t.Errorf("CacheEntriesFor(%d) = %d, want %d", memory, got, want)
		}
	}
	if CacheEntriesFor(4<<30) != DefaultCacheEntries {
		t.Error("the image has a different size")
	}
}

// The edge proxy gets the cache app of the server one time. The image starts with the default
// size.
func TestEnsureBaseSetsTheCache(t *testing.T) {
	fake := &fakeCaddy{loaded: true}
	srv := httptest.NewServer(fake)
	defer srv.Close()
	c := New(srv.URL)
	c.CacheEntries = 2048
	for range 2 {
		if err := c.EnsureBase(context.Background()); err != nil {
			t.Fatal(err)
		}
	}
	want, _ := json.Marshal(CacheConfig(2048))
	if !sameJSON([]byte(fake.config["/config/apps/cache"]), want) {
		t.Errorf("cache = %s", fake.config["/config/apps/cache"])
	}
	posts := strings.Count(strings.Join(fake.calls, "\n"), "POST /config/apps/cache")
	if posts != 1 {
		t.Errorf("the agent set the cache %d times: %v", posts, fake.calls)
	}
	var image map[string]map[string]any
	raw, err := os.ReadFile("../../../images/edge/base.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(raw, &image); err != nil {
		t.Fatal(err)
	}
	got, _ := json.Marshal(image["apps"]["cache"])
	want, _ = json.Marshal(CacheConfig(DefaultCacheEntries))
	if !sameJSON(got, want) {
		t.Errorf("images/edge/base.json has the cache\n%s\nwant\n%s", got, want)
	}
}
