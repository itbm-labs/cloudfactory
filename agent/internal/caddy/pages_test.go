package caddy

import (
	"encoding/json"
	"strings"
	"testing"
)

const brandedStopped = `<!doctype html><title>Suspended</title><h1>Acme Hosting</h1>`

func routeJSON(t *testing.T, s Site) string {
	t.Helper()
	b, err := json.Marshal(SiteRoute(s, "169.254.77.1"))
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

// A stopped website gives the page from the panel, with the status 503 and no cache. With no
// page from the panel, it gives the built-in page.
func TestAStoppedWebsiteGivesThePageOfThePanel(t *testing.T) {
	got := routeJSON(t, Site{WebsiteID: "w1", Port: 20001, Hosts: []string{"acme.example"}, Stopped: true, StoppedPage: brandedStopped})
	for _, want := range []string{`"status_code":503`, `"Cache-Control":["no-store"]`, `Acme Hosting`} {
		if !strings.Contains(got, want) {
			t.Errorf("the route has no %s:\n%s", want, got)
		}
	}
	if strings.Contains(got, "This website is not available") {
		t.Errorf("the route has the built-in page in place of the page of the panel:\n%s", got)
	}
	if got := routeJSON(t, Site{WebsiteID: "w1", Port: 20001, Hosts: []string{"acme.example"}, Stopped: true}); !strings.Contains(got, "This website is not available") {
		t.Errorf("no built-in page:\n%s", got)
	}
}

// The page of a stopped website is only for a stopped website.
func TestARunningWebsiteIgnoresTheStoppedPage(t *testing.T) {
	got := routeJSON(t, Site{WebsiteID: "w1", Port: 20001, Hosts: []string{"acme.example"}, StoppedPage: brandedStopped})
	if strings.Contains(got, "Acme Hosting") || !strings.Contains(got, "reverse_proxy") {
		t.Errorf("route of a running website:\n%s", got)
	}
}

// In maintenance mode, the route gives the page with the status 503 and Retry-After to all
// visitors, and sends the requests of the allowed addresses to the website through the
// protection.
func TestMaintenanceModeGivesThePageAndLetsTheAllowedAddressesIn(t *testing.T) {
	s := securedSite()
	s.Maintenance = &Maintenance{Allow: []string{"192.0.2.10/32", "2001:db8::/32"}, Page: "<h1>Back at 14:00</h1>"}
	route := SiteRoute(s, "169.254.77.1")
	b, _ := json.Marshal(route["handle"].([]any)[1])
	var m struct {
		Handler string `json:"handler"`
		Routes  []struct {
			Match    []map[string]any `json:"match"`
			Handle   []map[string]any `json:"handle"`
			Terminal bool             `json:"terminal"`
		} `json:"routes"`
	}
	if err := json.Unmarshal(b, &m); err != nil {
		t.Fatal(err)
	}
	if m.Handler != "subroute" || len(m.Routes) != 2 {
		t.Fatalf("maintenance handler:\n%s", b)
	}
	allowed, _ := json.Marshal(m.Routes[0].Match)
	if string(allowed) != `[{"remote_ip":{"ranges":["192.0.2.10/32","2001:db8::/32"]}}]` || !m.Routes[0].Terminal {
		t.Errorf("allowed addresses: %s", allowed)
	}
	// The request of an allowed address goes through the protection: the security subroute
	// with the firewall, then the proxy.
	inner, _ := json.Marshal(m.Routes[0].Handle)
	for _, want := range []string{`"handler":"waf"`, `"handler":"reverse_proxy"`, `"dial":"169.254.77.1:20001"`} {
		if !strings.Contains(string(inner), want) {
			t.Errorf("the handler of the allowed addresses has no %s:\n%s", want, inner)
		}
	}
	closed, _ := json.Marshal(m.Routes[1])
	for _, want := range []string{`"status_code":503`, `"Retry-After":["600"]`, `"Cache-Control":["no-store"]`, `Back at 14:00`} {
		if !strings.Contains(string(closed), want) {
			t.Errorf("the maintenance page has no %s:\n%s", want, closed)
		}
	}
	if len(m.Routes[1].Match) != 0 {
		t.Errorf("the maintenance page must be for all other requests:\n%s", closed)
	}
	if strings.Contains(string(closed), "reverse_proxy") {
		t.Errorf("a visitor reaches the website in maintenance mode:\n%s", closed)
	}
}

// With no allowed address, nobody reaches the website. With no page from the panel, the edge
// proxy gives the built-in page.
func TestMaintenanceModeWithNoAllowedAddress(t *testing.T) {
	got := routeJSON(t, Site{WebsiteID: "w1", Port: 20001, Hosts: []string{"acme.example"}, Maintenance: &Maintenance{}})
	if strings.Contains(got, "reverse_proxy") || strings.Contains(got, "remote_ip") {
		t.Errorf("route in maintenance mode with no allowed address:\n%s", got)
	}
	if !strings.Contains(got, "This website is in maintenance") || !strings.Contains(got, `"status_code":503`) {
		t.Errorf("no built-in maintenance page:\n%s", got)
	}
}

// A stopped website gives the stopped page also in maintenance mode: its container does not
// operate, so an allowed address cannot reach it.
func TestAStoppedWebsiteInMaintenanceModeGivesTheStoppedPage(t *testing.T) {
	got := routeJSON(t, Site{WebsiteID: "w1", Port: 20001, Hosts: []string{"acme.example"}, Stopped: true, StoppedPage: brandedStopped, Maintenance: &Maintenance{Allow: []string{"192.0.2.10/32"}}})
	if !strings.Contains(got, "Acme Hosting") || strings.Contains(got, "Retry-After") || strings.Contains(got, "remote_ip") {
		t.Errorf("route of a stopped website in maintenance mode:\n%s", got)
	}
}

// The route of the host name of the mail server (Page) has no maintenance mode.
func TestAPageRouteHasNoMaintenanceMode(t *testing.T) {
	got := routeJSON(t, Site{WebsiteID: "mailhost", Hosts: []string{"mail.example.net"}, Page: "ok", Maintenance: &Maintenance{}})
	if strings.Contains(got, "Retry-After") || !strings.Contains(got, `"status_code":200`) {
		t.Errorf("page route: %s", got)
	}
}
