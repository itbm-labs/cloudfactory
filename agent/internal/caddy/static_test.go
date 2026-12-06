package caddy

import (
	"encoding/json"
	"strings"
	"testing"
)

// The static copy comes first, after the access log. A request with the access cookie goes to the
// check of the agent. Each other request gets the variable of the static copy. The handler of the
// website follows one time only, with the page cache.
func TestTheStaticCopyComesFirst(t *testing.T) {
	s := cachedSite()
	s.StaticCopy = true
	route := SiteRoute(s, "169.254.77.1")
	static := route["handle"].([]any)[1].(map[string]any)
	routes := static["routes"].([]any)
	if len(routes) != 4 {
		t.Fatalf("routes = %s", jsonOf(routes))
	}
	if signIn := jsonOf(routes[0]); !strings.Contains(signIn, `"path":["/.cloudfactory/sign-in"]`) || !strings.Contains(signIn, `"terminal":true`) {
		t.Errorf("sign-in = %s", signIn)
	}
	cookie := `{"header_regexp":{"Cookie":{"pattern":"(^|;\\s*)__Host-cf-access="}}}`
	if check := jsonOf(routes[1]); !strings.Contains(check, `"match":[`+cookie+`]`) || !strings.Contains(check, `"uri":"/verify"`) || strings.Contains(check, `"terminal"`) {
		t.Errorf("check = %s", check)
	}
	if visitor := jsonOf(routes[2]); visitor != `{"handle":[{"cf_static":"1","handler":"vars"}],"match":[{"not":[`+cookie+`]}]}` {
		t.Errorf("visitor = %s", visitor)
	}
	// The purge path, the maintenance mode, the protection and the cache follow.
	website := jsonOf(routes[3])
	for _, want := range []string{CachePurgePath, `"remote_ip"`, `"handler":"waf"`, `"handler":"cache"`, `"set":{"X-Cloudfactory-Static":["{http.vars.cf_static}"]}`} {
		if !strings.Contains(website, want) {
			t.Errorf("the website has no %s:\n%s", want, website)
		}
	}
	if b, _ := json.Marshal(route); strings.Count(string(b), `"handler":"waf"`) != 1 {
		t.Errorf("the route has the website more than one time: %s", b)
	}
}

// A stopped website, a page, a website for all visitors and a panel-only website have no static
// copy. The panel-only mode comes before the static copy.
func TestOnlyAStaticWebsiteHasTheStaticRoutes(t *testing.T) {
	stopped := cachedSite()
	stopped.StaticCopy, stopped.Stopped = true, true
	page := cachedSite()
	page.StaticCopy, page.Page = true, "Moving"
	panelOnly := cachedSite()
	panelOnly.StaticCopy, panelOnly.PanelOnly = true, true
	for name, s := range map[string]Site{"stopped": stopped, "page": page, "public": cachedSite(), "panel-only": panelOnly} {
		if b, _ := json.Marshal(SiteRoute(s, "169.254.77.1")); strings.Contains(string(b), `"handler":"vars"`) {
			t.Errorf("%s: %s", name, b)
		}
	}
}

// The edge proxy sets the header of the static copy for each website, also with an empty value,
// so that a visitor cannot select the copy. The services of the panel do not get the header.
func TestTheEdgeProxySetsTheStaticHeader(t *testing.T) {
	plain := Site{WebsiteID: "W1", Port: 20001, Hosts: []string{"shop.example"}, Primary: "shop.example"}
	if got := jsonOf(SiteRoute(plain, "169.254.77.1")["handle"].([]any)[1]); got != `{"handler":"reverse_proxy","headers":{"request":{"set":{"X-Cloudfactory-Static":["{http.vars.cf_static}"]}}},"upstreams":[{"dial":"169.254.77.1:20001"}]}` {
		t.Errorf("website = %s", got)
	}
	panel := Site{WebsiteID: "P1", Port: 18000, Hosts: []string{"panel.example"}, Primary: "panel.example", Paths: []PathRoute{{Paths: []string{"/api/*"}, Port: 18001}}}
	adminer := Site{WebsiteID: "A1", Port: 18500, Hosts: []string{"panel.example"}, Primary: "panel.example", Path: "/adminer"}
	for name, s := range map[string]Site{"panel": panel, "adminer": adminer} {
		if b, _ := json.Marshal(SiteRoute(s, "169.254.77.1")); strings.Contains(string(b), StaticHeader) {
			t.Errorf("%s: %s", name, b)
		}
	}
}
