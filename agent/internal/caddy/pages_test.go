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

// A website that used the bandwidth of its plan in the month gets the bandwidth page with the
// status 503 and no cache. The route keeps the domains of the website, so that the edge proxy
// keeps their certificates, and it sends no request to the container, through the protection
// or the maintenance mode.
func TestABandwidthBlockGivesTheBandwidthPage(t *testing.T) {
	s := securedSite()
	s.Maintenance = &Maintenance{Allow: []string{"192.0.2.10/32"}}
	s.BandwidthBlocked = true
	route := SiteRoute(s, "169.254.77.1")
	b, _ := json.Marshal(route)
	got := string(b)
	for _, want := range []string{`"@id":"cf-` + securedID + `"`, `"host":["shop.example"]`, `"status_code":503`, `"Cache-Control":["no-store"]`, `text/html; charset=utf-8`} {
		if !strings.Contains(got, want) {
			t.Errorf("the route has no %s:\n%s", want, got)
		}
	}
	for _, unwanted := range []string{"reverse_proxy", `"handler":"waf"`, "remote_ip", "Retry-After"} {
		if strings.Contains(got, unwanted) {
			t.Errorf("the route of a blocked website has %s:\n%s", unwanted, got)
		}
	}
	page, _ := json.Marshal(route["handle"].([]any)[1])
	if want, _ := json.Marshal(pageResponse(503, BandwidthPage, nil)); string(page) != string(want) {
		t.Errorf("handler = %s, want %s", page, want)
	}
	// The access log has the requests of the website.
	if first, _ := json.Marshal(route["handle"].([]any)[0]); !strings.Contains(string(first), `"cf_website"`) {
		t.Errorf("first handler = %s", first)
	}
}

// The bandwidth page tells the visitor why the website is not available, and what its owner
// can do. Search engines do not keep it.
func TestTheBandwidthPage(t *testing.T) {
	for _, want := range []string{`<html lang="en-GB">`, `<meta name="robots" content="noindex">`, "This website is not available", "used the traffic of its hosting plan for this month", "sign in to your hosting panel or contact your hosting provider"} {
		if !strings.Contains(BandwidthPage, want) {
			t.Errorf("the bandwidth page has no %q", want)
		}
	}
}

// A website with a bandwidth block gives the page from the panel, with the brand of the
// customer. With no page from the panel, it gives the built-in page. A website with no block
// ignores the page.
func TestABandwidthBlockGivesThePageOfThePanel(t *testing.T) {
	const branded = `<!doctype html><title>This website is not available</title><h1>Acme Hosting</h1>`
	got := routeJSON(t, Site{WebsiteID: "w1", Port: 20001, Hosts: []string{"acme.example"}, BandwidthBlocked: true, BandwidthPage: branded})
	for _, want := range []string{`"status_code":503`, `"Cache-Control":["no-store"]`, `Acme Hosting`} {
		if !strings.Contains(got, want) {
			t.Errorf("the route has no %s:\n%s", want, got)
		}
	}
	if strings.Contains(got, "hosting plan for this month") || strings.Contains(got, "reverse_proxy") {
		t.Errorf("the route has the built-in page or the container:\n%s", got)
	}
	if got := routeJSON(t, Site{WebsiteID: "w1", Port: 20001, Hosts: []string{"acme.example"}, BandwidthBlocked: true}); !strings.Contains(got, "hosting plan for this month") {
		t.Errorf("no built-in page:\n%s", got)
	}
	if got := routeJSON(t, Site{WebsiteID: "w1", Port: 20001, Hosts: []string{"acme.example"}, BandwidthPage: branded}); strings.Contains(got, "Acme Hosting") || !strings.Contains(got, "reverse_proxy") {
		t.Errorf("route of a website with no block:\n%s", got)
	}
}

// A stopped website gets its stopped page, also with a bandwidth block.
func TestAStoppedWebsiteWithABandwidthBlockGivesTheStoppedPage(t *testing.T) {
	got := routeJSON(t, Site{WebsiteID: "w1", Port: 20001, Hosts: []string{"acme.example"}, Stopped: true, StoppedPage: brandedStopped, BandwidthBlocked: true})
	if !strings.Contains(got, "Acme Hosting") || strings.Contains(got, "hosting plan for this month") {
		t.Errorf("route of a stopped website with a bandwidth block:\n%s", got)
	}
	// With no block, the website gets its route to the container again.
	if got := routeJSON(t, Site{WebsiteID: "w1", Port: 20001, Hosts: []string{"acme.example"}}); strings.Contains(got, "hosting plan for this month") || !strings.Contains(got, "reverse_proxy") {
		t.Errorf("route with no block:\n%s", got)
	}
}
