package caddy

// The static copy of a WordPress site (docs/edge.md#static-copy). The plugin Staatic writes the
// copy to /app/static-copy in the container of the website. The web server of the container
// gives the files of the copy, with no PHP, for a request with StaticHeader. The edge proxy sets
// the header for each visitor with no access cookie. A user of the panel with the access cookie
// (access.go) gets the website, for example the administration of WordPress.

// StaticHeader is the request header that selects the static copy in the container of the
// website (images/frankenphp/Caddyfile and images/apache-php-fpm/apache.conf).
const StaticHeader = "X-Cloudfactory-Static"

// staticVar is the variable of the route that has the value of StaticHeader.
const staticVar = "cf_static"

// accessCookiePattern finds the access cookie in the Cookie header.
const accessCookiePattern = `(^|;\s*)` + AccessCookie + `=`

// staticHandler puts the static copy in front of the handler of a website:
//
//  1. The sign-in path goes to the agent, as for the panel-only mode.
//  2. A request with the access cookie goes to the agent first, as for the panel-only mode. With
//     a valid cookie, the request continues to the website.
//  3. Each other request gets the variable of StaticHeader, and continues to the static copy.
//     The page cache can keep these pages.
//
// The handler of the website comes one time only, after these routes.
func staticHandler(websiteID string, next map[string]any) map[string]any {
	cookie := map[string]any{"header_regexp": map[string]any{"Cookie": map[string]any{"pattern": accessCookiePattern}}}
	return map[string]any{"handler": "subroute", "routes": []any{
		accessSignIn(websiteID),
		map[string]any{"match": []any{cookie}, "handle": []any{accessCheck(websiteID)}},
		map[string]any{"match": []any{map[string]any{"not": []any{cookie}}}, "handle": []any{map[string]any{"handler": "vars", staticVar: "1"}}},
		map[string]any{"handle": []any{next}},
	}}
}
