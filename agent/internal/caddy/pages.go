package caddy

import (
	"net/http"
	"strings"
)

// The pages that the edge proxy gives in place of a website (docs/edge.md). The panel makes the
// page of a stopped website, the page of the maintenance mode and the page of a bandwidth block
// with the brand of the customer, and the agent puts them in the route of the website. With no
// page from the panel, the edge proxy gives a built-in page.

// Maintenance is the maintenance mode of a website. The edge proxy gives the maintenance page
// with the status 503 to each visitor that is not in Allow.
type Maintenance struct {
	// Allow are IP addresses and ranges in CIDR form. A request from one of them goes to the
	// website as usual, also through its protection.
	Allow []string
	// Page is HTML. "" is MaintenancePage.
	Page string
}

// MaintenanceRetryAfter is the value of the Retry-After header of the maintenance page, in
// seconds. A search engine then tries again later, and does not remove the pages of the website.
const MaintenanceRetryAfter = "600"

// MaintenancePage is the built-in maintenance page.
const MaintenancePage = `<!doctype html>
<html lang="en-GB">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Maintenance</title>
<body style="font-family: system-ui, sans-serif; max-width: 40rem; margin: 4rem auto; padding: 0 1rem">
<h1>This website is in maintenance</h1>
<p>We are making changes to this website. Please come back soon.</p>
</body>
</html>
`

// BandwidthPage is the built-in page of a website that used the bandwidth of its plan in the
// month (Site.BandwidthBlocked). It has status 503. The panel sends a page with the brand of the
// customer in its place (Site.BandwidthPage).
const BandwidthPage = `<!doctype html>
<html lang="en-GB">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Website not available</title>
<body style="font-family: system-ui, sans-serif; max-width: 40rem; margin: 4rem auto; padding: 0 1rem">
<h1>This website is not available</h1>
<p>The website has used the traffic of its hosting plan for this month. If you are the owner of the website, sign in to your hosting panel or contact your hosting provider.</p>
</body>
</html>
`

// escapeHTMLPlaceholders prevents Caddy's static_response handler from expanding placeholders
// ({file.*}, {env.*}, {http.request.*}) in HTML pages. Inside <style> blocks, inserting a space
// after '{' keeps CSS valid while stopping Caddy's replacer (which ignores braces containing
// whitespace). Outside <style> blocks, braces are HTML-encoded.
func escapeHTMLPlaceholders(page string) string {
	if !strings.ContainsAny(page, "{}") {
		return page
	}
	var out strings.Builder
	out.Grow(len(page) + 32)
	lower := strings.ToLower(page)
	pos := 0
	for pos < len(page) {
		start := strings.Index(lower[pos:], "<style")
		if start < 0 {
			out.WriteString(escapeBracesHTML(page[pos:]))
			break
		}
		start += pos
		out.WriteString(escapeBracesHTML(page[pos:start]))
		openEnd := strings.IndexByte(page[start:], '>')
		if openEnd < 0 {
			out.WriteString(escapeBracesHTML(page[start:]))
			break
		}
		openEnd += start + 1
		out.WriteString(escapeBracesHTML(page[start:openEnd]))
		closeIdx := strings.Index(lower[openEnd:], "</style")
		if closeIdx < 0 {
			out.WriteString(strings.ReplaceAll(page[openEnd:], "{", "{ "))
			break
		}
		closeIdx += openEnd
		out.WriteString(strings.ReplaceAll(page[openEnd:closeIdx], "{", "{ "))
		pos = closeIdx
	}
	return out.String()
}

func escapeBracesHTML(s string) string {
	return strings.NewReplacer("{", "&#123;", "}", "&#125;").Replace(s)
}

// noPlaceholders prevents Caddy's static_response handler from expanding placeholders in
// plain-text responses by inserting a space after '{' when not already followed by whitespace.
func noPlaceholders(s string) string {
	if !strings.ContainsRune(s, '{') {
		return s
	}
	return strings.ReplaceAll(s, "{", "{ ")
}

// pageResponse is a static answer "503 Service Unavailable" with an HTML page that no cache
// keeps.
func pageResponse(page string, headers map[string]any) map[string]any {
	h := map[string]any{
		"Content-Type":  []string{"text/html; charset=utf-8"},
		"Cache-Control": []string{"no-store"},
	}
	for k, v := range headers {
		h[k] = v
	}
	return map[string]any{"handler": "static_response", "status_code": http.StatusServiceUnavailable, "headers": h, "body": escapeHTMLPlaceholders(page)}
}

// stoppedResponse is the answer for each request to a stopped website: the page from the panel,
// or StoppedPage.
func stoppedResponse(page string) map[string]any {
	if page == "" {
		page = StoppedPage
	}
	return pageResponse(page, nil)
}

// bandwidthResponse is the answer for each request to a website with a bandwidth block: the
// page from the panel, or BandwidthPage.
func bandwidthResponse(page string) map[string]any {
	if page == "" {
		page = BandwidthPage
	}
	return pageResponse(page, nil)
}

// maintenanceHandler puts the maintenance mode in front of the handler of a website. It comes
// first in the route, before the protection: a visitor gets the page with no more work, and a
// request from an allowed address goes through the protection as usual.
func maintenanceHandler(m *Maintenance, next map[string]any) map[string]any {
	page := m.Page
	if page == "" {
		page = MaintenancePage
	}
	closed := pageResponse(page, map[string]any{"Retry-After": []string{MaintenanceRetryAfter}})
	var routes []any
	if len(m.Allow) > 0 {
		routes = append(routes, map[string]any{
			"match":    []any{map[string]any{"remote_ip": map[string]any{"ranges": m.Allow}}},
			"handle":   []any{next},
			"terminal": true,
		})
	}
	routes = append(routes, map[string]any{"handle": []any{closed}})
	return map[string]any{"handler": "subroute", "routes": routes}
}
