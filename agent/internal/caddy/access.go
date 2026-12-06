package caddy

// The panel-only mode of a website (docs/edge.md#panel-users-only). The edge proxy lets a request
// through only with the access cookie of the website. The agent gives the cookie for a one-time
// ticket from the panel, and checks the cookie for each request (edgehooks). A request with no
// valid cookie goes to the sign-in page of the panel.

// AccessSignInPath is the path on each domain of a panel-only website that changes a ticket from
// the panel for the access cookie.
const AccessSignInPath = "/.cloudfactory/sign-in"

// AccessCookie is the name of the access cookie. The prefix "__Host-" makes the browser keep the
// cookie for the host only, with the attribute Secure and the path "/".
const AccessCookie = "__Host-cf-access"

// hookProxy sends a request to the edge hooks of the agent, with the ID of the website. The edge
// proxy replaces the ID that the request gives.
func hookProxy(websiteID string, rewrite map[string]any, set map[string][]string) map[string]any {
	headers := map[string][]string{HookWebsiteHeader: {websiteID}}
	for k, v := range set {
		headers[k] = v
	}
	return map[string]any{
		"handler":   "reverse_proxy",
		"upstreams": []any{map[string]any{"dial": HookAddress}},
		"rewrite":   rewrite,
		"headers":   map[string]any{"request": map[string]any{"set": headers}},
	}
}

// accessHandler puts the panel-only mode in front of the handler of a website:
//
//  1. The sign-in path goes to the agent, which sets the cookie and sends the browser to the
//     path of the ticket.
//  2. Each other request goes to the agent first (accessCheck). An answer 2xx lets the request
//     continue to the website. Each other answer of the agent goes to the browser: a redirect
//     to the panel, or 401.
func accessHandler(websiteID string, next map[string]any) map[string]any {
	return map[string]any{"handler": "subroute", "routes": []any{
		accessSignIn(websiteID),
		map[string]any{"handle": []any{accessCheck(websiteID), next}},
	}}
}

// accessSignIn is the route of the sign-in path to the agent.
func accessSignIn(websiteID string) map[string]any {
	return map[string]any{
		"match":    []any{map[string]any{"path": []string{AccessSignInPath}}},
		"handle":   []any{hookProxy(websiteID, map[string]any{"method": "GET", "uri": "/sign-in?{http.request.uri.query}"}, nil)},
		"terminal": true,
	}
}

// accessCheck sends a request to the agent first, with the method GET and no body. An answer
// 2xx continues to the next handler.
func accessCheck(websiteID string) map[string]any {
	check := hookProxy(websiteID, map[string]any{"method": "GET", "uri": "/verify"}, map[string][]string{
		"X-Forwarded-Method": {"{http.request.method}"},
		"X-Forwarded-Uri":    {"{http.request.uri}"},
	})
	// A matching route with no handler continues to the next handler: the website.
	check["handle_response"] = []any{map[string]any{"match": map[string]any{"status_code": []int{2}}, "routes": []any{}}}
	return check
}
