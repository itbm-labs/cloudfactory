package caddy

import (
	"bufio"
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/quadlet"
)

// The page cache of the websites (docs/edge.md#page-cache). The edge proxy keeps the answers of
// a website in memory, and gives them to the next visitors with no request to the website. The
// cache module is Souin (caddyserver/cache-handler) with the memory store Otter.
//
// All websites of a server share one store with a fixed number of entries (CacheConfig). The
// store keeps the entries that the visitors request most, so one website with many pages cannot
// remove all pages of the other websites. A website cannot have its own limit: Otter shares a
// store between all handlers with the same size, and never frees a store.
//
// The cache comes after the protection of the website, so the firewall, the IP address rules and
// the password-protected paths examine each request, also a request for a page in the cache.

// Cache is the page cache of a website.
type Cache struct {
	// TTL is the time in seconds that the edge proxy keeps a page when the website gives no
	// time in Cache-Control. A shorter time from the website applies.
	TTL int
	// Exclude are paths that the edge proxy never keeps, in the form of the paths of the
	// protection: a path that ends with "/" is the directory and all paths in it.
	Exclude []string
}

// CacheMaxBodyBytes is the largest answer that the edge proxy keeps. The edge proxy reads each
// answer into memory before it sends it, so the entries have a known largest size.
const CacheMaxBodyBytes = 512 << 10

// cacheBackendTimeout is the longest time that the edge proxy waits for an answer that it can
// keep. Souin has 10 seconds by default, and then answers with the status 504. A website gets
// as much time with the cache as with no cache.
const cacheBackendTimeout = "300s"

// cacheAPIPath is the path of the cache API on the admin API (Purge). Only the agent can open
// the admin socket (CF-13). The edge server does not serve the cache API.
const cacheAPIPath = "/souin-api/souin"

// CachePurgePath is the path on the domain of a website for a purge from the website: the
// must-use plugin of WordPress sends PURGE to it with its token. The edge proxy sends the
// request to the agent (edgehooks), which checks the token.
const CachePurgePath = "/.cloudfactory/purge"

// HookAddress is the address of the edge hooks of the agent (edgehooks.Server). The host
// firewall lets only root and the edge user connect to the private service address.
var HookAddress = quadlet.ServiceAddress + ":" + strconv.Itoa(quadlet.EdgeHookPort)

// HookWebsiteHeader is the header with the ID of the website in a request to the edge hooks.
// The edge proxy sets it from the route, so a visitor cannot give a different website.
const HookWebsiteHeader = "X-Cloudfactory-Website"

// PurgeTokenHeader is the header with the purge token of a website (edgehooks.Token).
const PurgeTokenHeader = "X-Cloudfactory-Purge"

// cacheBypassCookies are the cookies of a visitor who signed in, has a cart or wrote a comment
// in WordPress, WooCommerce or Easy Digital Downloads, and the access cookie of a panel user
// (static.go). The pages for such a visitor are not the same for all visitors, and the key of an
// entry has no cookies. Thus the edge proxy sends each request with one of these cookies to the
// website.
const cacheBypassCookies = `(^|;\s*)(__Host-cf-access=|wordpress_logged_in_|wordpress_sec_|wp-postpass_|comment_author_|woocommerce_items_in_cart|woocommerce_cart_hash|wp_woocommerce_session_|edd_items_in_cart)`

// cacheBypassPaths go to the website at all times: the administration, the sign-in, the API,
// the cart and the account pages of WordPress and WooCommerce, and the ACME and other
// well-known paths.
var cacheBypassPaths = []string{
	"/.well-known/",
	"/cart/",
	"/checkout/",
	"/my-account/",
	"/wp-admin/",
	"/wp-cron.php",
	"/wp-json/",
	"/wp-login.php",
	"/xmlrpc.php",
}

// cacheBypassQueries are query parameters that change the cart or give a file or the API.
var cacheBypassQueries = []string{
	"add-to-cart",
	"download_file",
	"rest_route",
	"wc-ajax",
}

// cachePageExtensions are the file extensions of the pages that the edge proxy keeps. A path
// with a different extension is a file, for example an image or a download. It goes to the
// website, which sends files with no copy in memory.
var cachePageExtensions = []string{"*.htm", "*.html", "*.php"}

// CacheConfig is the cache app of the edge proxy, with a store of entries. Each page uses two
// entries: the answer and an index.
func CacheConfig(entries int) map[string]any {
	return map[string]any{
		"ttl":                      "600s",
		"max_cacheable_body_bytes": CacheMaxBodyBytes,
		"timeout":                  map[string]any{"backend": cacheBackendTimeout},
		// Without "found", Souin uses its default store, which has no limit.
		"otter": map[string]any{"found": true, "configuration": map[string]any{"size": entries}},
		"api":   map[string]any{"basepath": "/souin-api", "souin": map[string]any{"enable": true, "basepath": "/souin"}},
	}
}

// The memory for the page cache: 1/16 of the memory of the server, from 64 MiB to 2 GiB.
const (
	minCacheMemory = 64 << 20
	maxCacheMemory = 2 << 30
)

// DefaultCacheEntries is the size of the store in the image (images/edge/base.json): the
// value for a server with 4 GiB of memory. The agent sets the value of its server.
const DefaultCacheEntries = 1024

// CacheEntriesFor gives the number of entries for a server with this memory in bytes. With
// answers of CacheMaxBodyBytes, the cache uses 1/16 of the memory or less.
func CacheEntriesFor(memory uint64) int {
	budget := min(max(memory/16, minCacheMemory), maxCacheMemory)
	return int(budget/CacheMaxBodyBytes) * 2
}

// hostMemory gives the memory of the server in bytes, or 0.
func hostMemory() uint64 {
	f, err := os.Open("/proc/meminfo")
	if err != nil {
		return 0
	}
	defer f.Close()
	s := bufio.NewScanner(f)
	for s.Scan() {
		if v, ok := strings.CutPrefix(s.Text(), "MemTotal:"); ok {
			kb, err := strconv.ParseUint(strings.TrimSpace(strings.TrimSuffix(strings.TrimSpace(v), "kB")), 10, 64)
			if err == nil {
				return kb << 10
			}
		}
	}
	return 0
}

// cacheEntries is the size of the store for this client.
func (c *Client) cacheEntries() int {
	if c.CacheEntries > 0 {
		return c.CacheEntries
	}
	if m := hostMemory(); m > 0 {
		return CacheEntriesFor(m)
	}
	return DefaultCacheEntries
}

// ensureCache sets the cache app of this agent version when the edge proxy has a different one.
// Caddy keeps the store when it loads a configuration again with the same size, so a change of
// a route does not empty the cache.
func (c *Client) ensureCache(ctx context.Context) error {
	status, body, err := c.do(ctx, http.MethodGet, "/config/apps/cache", nil)
	if err != nil {
		return err
	}
	want := CacheConfig(c.cacheEntries())
	b, err := json.Marshal(want)
	if err != nil {
		return err
	}
	if status == http.StatusOK && sameJSON(body, b) {
		return nil
	}
	return c.expect(ctx, http.MethodPost, "/config/apps/cache", want, http.StatusOK)
}

// cacheHandler puts the page cache in front of the handler of a website. A request that can
// get a page for a different visitor goes to the website directly: a method that is not GET or
// HEAD, a cookie of a visitor who signed in, an Authorization header, a part of a file (Range),
// server-sent events, the paths and queries of cacheBypassPaths and cacheBypassQueries, a file
// and the paths that the website excludes.
func cacheHandler(c *Cache, next map[string]any) map[string]any {
	bypass := []any{
		map[string]any{"not": []any{map[string]any{"method": []string{"GET", "HEAD"}}}},
		map[string]any{"header_regexp": map[string]any{"Cookie": map[string]any{"pattern": cacheBypassCookies}}},
		map[string]any{"header": map[string]any{"Authorization": []string{}}},
		map[string]any{"header": map[string]any{"Range": []string{}}},
		map[string]any{"header": map[string]any{"Accept": []string{"*text/event-stream*"}}},
		map[string]any{"path": pathPatterns(append(slices.Clone(cacheBypassPaths), c.Exclude...))},
		map[string]any{"path_regexp": map[string]any{"pattern": `\.[^./]+$`}, "not": []any{map[string]any{"path": cachePageExtensions}}},
	}
	for _, q := range cacheBypassQueries {
		bypass = append(bypass, map[string]any{"query": map[string]any{q: []string{"*"}}})
	}
	ttl := c.TTL
	if ttl <= 0 {
		ttl = 600
	}
	return map[string]any{"handler": "subroute", "routes": []any{
		map[string]any{"match": bypass, "handle": []any{next}, "terminal": true},
		map[string]any{"handle": []any{
			// The time of the website. The other values come from the cache app. The module reads
			// only this nested form from JSON.
			map[string]any{"handler": "cache", "Configuration": map[string]any{"DefaultCache": map[string]any{"ttl": strconv.Itoa(ttl) + "s"}}},
			// Souin keeps an answer with Set-Cookie and gives the cookie to the next visitors. An
			// answer with a cookie gets "Cache-Control: no-store", and the cache does not keep it.
			map[string]any{"handler": "headers", "response": map[string]any{
				"require":  map[string]any{"headers": map[string]any{"Set-Cookie": []string{}}},
				"set":      map[string]any{"Cache-Control": []string{"no-store"}},
				"deferred": true,
			}},
			next,
		}},
	}}
}

// purgeHandler puts the purge path of a website in front of its handler. It comes first, also
// before the maintenance mode and the protection: the website sends the purge from the address
// of the server, and the agent checks the token. The edge proxy sets the ID of the website.
func purgeHandler(websiteID string, next map[string]any) map[string]any {
	return map[string]any{"handler": "subroute", "routes": []any{
		map[string]any{
			"match": []any{map[string]any{"method": []string{"PURGE"}, "path": []string{CachePurgePath}}},
			"handle": []any{map[string]any{
				"handler":   "reverse_proxy",
				"upstreams": []any{map[string]any{"dial": HookAddress}},
				"rewrite":   map[string]any{"uri": "/purge"},
				"headers":   map[string]any{"request": map[string]any{"set": map[string]any{HookWebsiteHeader: []string{websiteID}}}},
			}},
			"terminal": true,
		},
		map[string]any{"handle": []any{next}},
	}}
}

// PurgePattern is the pattern of the keys of the pages of some hosts. A key is
// "METHOD-scheme-host-path?query", and the index of a page has the prefix "IDX_". The Host
// header can have other capital letters and the HTTPS port.
func PurgePattern(hosts []string) string {
	quoted := make([]string, 0, len(hosts))
	for _, h := range hosts {
		quoted = append(quoted, regexp.QuoteMeta(h))
	}
	return `^(IDX_)?[A-Z]+-https?-(?i:` + strings.Join(quoted, "|") + `)(:[0-9]+)?-`
}

// Purge removes the pages of some hosts from the cache. No host does nothing.
func (c *Client) Purge(ctx context.Context, hosts []string) error {
	if len(hosts) == 0 {
		return nil
	}
	for try := 0; ; try++ {
		status, err := c.purge(ctx, PurgePattern(hosts))
		switch {
		case err != nil:
			return err
		case status == http.StatusNoContent || status == http.StatusOK:
			return nil
		case status == http.StatusNotFound && try == 0:
			// Souin serves its API only while a route has the cache, and it starts the API a
			// moment after a new configuration. Thus the agent tries again one time.
			select {
			case <-ctx.Done():
				return ctx.Err()
			case <-time.After(purgeRetry):
			}
		case status == http.StatusNotFound:
			// No route has the cache, so the edge proxy gives no page from the store.
			return nil
		default:
			return fmt.Errorf("caddy: purge the page cache: status %d", status)
		}
	}
}

// purgeRetry is the time before the second try of a purge.
var purgeRetry = 250 * time.Millisecond

func (c *Client) purge(ctx context.Context, pattern string) (int, error) {
	req, err := http.NewRequestWithContext(ctx, "PURGE", c.Admin+cacheAPIPath, nil)
	if err != nil {
		return 0, err
	}
	// Souin reads the pattern from the raw request line, so the path goes as it is.
	req.URL.Opaque = cacheAPIPath + "/" + pattern
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, fmt.Errorf("caddy: %w", err)
	}
	resp.Body.Close()
	return resp.StatusCode, nil
}
