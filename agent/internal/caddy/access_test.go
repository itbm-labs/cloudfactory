package caddy

import (
	"encoding/json"
	"strings"
	"testing"
)

// The panel-only mode comes first, after the access log: a visitor with no cookie sees nothing of
// the website. The protection still examines each request, and the website has no page cache.
func TestThePanelOnlyModeComesFirst(t *testing.T) {
	s := cachedSite()
	s.PanelOnly = true
	route := SiteRoute(s, "169.254.77.1")
	access := route["handle"].([]any)[1]
	signIn := jsonOf(access.(map[string]any)["routes"].([]any)[0])
	for _, want := range []string{`"path":["/.cloudfactory/sign-in"]`, `"dial":"169.254.77.1:19515"`, `"rewrite":{"method":"GET","uri":"/sign-in?{http.request.uri.query}"}`, `"X-Cloudfactory-Website":["W1"]`, `"terminal":true`} {
		if !strings.Contains(signIn, want) {
			t.Errorf("the sign-in route has no %s:\n%s", want, signIn)
		}
	}
	h := handlers(t, access, 1)
	if len(h) != 2 {
		t.Fatalf("handlers = %s", jsonOf(h))
	}
	check := jsonOf(h[0])
	for _, want := range []string{`"handle_response":[{"match":{"status_code":[2]},"routes":[]}]`, `"rewrite":{"method":"GET","uri":"/verify"}`, `"X-Forwarded-Uri":["{http.request.uri}"]`, `"X-Forwarded-Method":["{http.request.method}"]`, `"X-Cloudfactory-Website":["W1"]`} {
		if !strings.Contains(check, want) {
			t.Errorf("the check has no %s:\n%s", want, check)
		}
	}
	// The maintenance mode and the protection follow. There is no page cache and no purge path.
	if !strings.Contains(jsonOf(h[1].(map[string]any)["routes"].([]any)[0]), `"remote_ip"`) {
		t.Errorf("no maintenance mode after the check: %s", jsonOf(h[1]))
	}
	b, _ := json.Marshal(route)
	if strings.Contains(string(b), `"handler":"cache"`) || strings.Contains(string(b), CachePurgePath) || !strings.Contains(string(b), `"handler":"waf"`) {
		t.Errorf("route = %s", b)
	}
}

// A stopped website and a website for all visitors have no access check.
func TestOnlyAPanelOnlyWebsiteHasTheAccessCheck(t *testing.T) {
	stopped := cachedSite()
	stopped.PanelOnly, stopped.Stopped = true, true
	public := cachedSite()
	for name, s := range map[string]Site{"stopped": stopped, "public": public} {
		if b, _ := json.Marshal(SiteRoute(s, "169.254.77.1")); strings.Contains(string(b), AccessSignInPath) || strings.Contains(string(b), "/verify") {
			t.Errorf("%s: %s", name, b)
		}
	}
}
