//go:build integration

package caddy

import (
	"context"
	"crypto/tls"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

// TestRealCaddyCache checks the page cache with a real edge proxy: the pages that it keeps, the
// requests that go to the website, the purge, the firewall in front of the cache, and the purge
// path to the edge hooks. Set CF_CADDY_ADMIN and CF_CADDY_HTTPS. The test website and the edge
// hooks listen on CF_CADDY_UPSTREAM (default 127.0.0.1), which the edge proxy must reach.
func TestRealCaddyCache(t *testing.T) {
	admin, address := os.Getenv("CF_CADDY_ADMIN"), os.Getenv("CF_CADDY_HTTPS")
	if admin == "" || address == "" {
		t.Skip("set CF_CADDY_ADMIN and CF_CADDY_HTTPS")
	}
	upstream := os.Getenv("CF_CADDY_UPSTREAM")
	if upstream == "" {
		upstream = "127.0.0.1"
	}
	ctx := context.Background()

	// The website: each answer has a new number. The cache keeps the pages of an earlier run
	// for a short time, so each run has its own name.
	var n atomic.Int64
	runName := fmt.Sprint(time.Now().UnixNano())
	website := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		c := n.Add(1)
		switch r.URL.Path {
		case "/cookie":
			http.SetCookie(w, &http.Cookie{Name: "wp_woocommerce_session_x", Value: fmt.Sprint(c)})
		case "/private":
			w.Header().Set("Cache-Control", "private")
		case "/no-store":
			w.Header().Set("Cache-Control", "no-cache, must-revalidate, max-age=0, no-store, private")
		case "/big":
			w.Write(make([]byte, CacheMaxBodyBytes+1))
		case "/slow":
			time.Sleep(11 * time.Second)
		}
		fmt.Fprintf(w, "%s n=%d", runName, c)
	})}
	wl, err := net.Listen("tcp", upstream+":0")
	if err != nil {
		t.Fatal(err)
	}
	go website.Serve(wl)
	defer website.Close()

	// The edge hooks: the test notes each request.
	var mu sync.Mutex
	var hooks []string
	hookServer := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		hooks = append(hooks, r.Method+" "+r.URL.Path+" "+r.Header.Get(HookWebsiteHeader)+" "+r.Header.Get(PurgeTokenHeader))
		mu.Unlock()
		w.WriteHeader(http.StatusNoContent)
	})}
	hl, err := net.Listen("tcp", upstream+":0")
	if err != nil {
		t.Fatal(err)
	}
	go hookServer.Serve(hl)
	defer hookServer.Close()
	defer func(old string) { HookAddress = old }(HookAddress)
	HookAddress = hl.Addr().String()

	c := New(admin)
	c.Upstream = upstream
	if err := c.EnsureBase(ctx); err != nil {
		t.Fatal(err)
	}
	port := wl.Addr().(*net.TCPAddr).Port
	site := Site{WebsiteID: "ITESTCACHE", Port: port, Hosts: []string{"cache.localhost"}, Primary: "cache.localhost",
		Security: &Security{Firewall: FirewallBlock}, Cache: &Cache{TTL: 60, Exclude: []string{"/nocache/"}}}
	if err := c.Apply(ctx, site); err != nil {
		t.Fatal(err)
	}
	defer c.Remove(ctx, site.WebsiteID)

	client := &http.Client{Timeout: 30 * time.Second, Transport: &http.Transport{
		TLSClientConfig: &tls.Config{InsecureSkipVerify: true, ServerName: "cache.localhost"},
		DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
			return (&net.Dialer{}).DialContext(ctx, network, address)
		},
	}}
	get := func(method, path string, header ...string) (string, *http.Response) {
		t.Helper()
		req, _ := http.NewRequest(method, "https://cache.localhost"+path, nil)
		for i := 0; i+1 < len(header); i += 2 {
			req.Header.Set(header[i], header[i+1])
		}
		var resp *http.Response
		for range 20 {
			if resp, err = client.Do(req); err == nil {
				break
			}
			time.Sleep(500 * time.Millisecond)
		}
		if err != nil {
			t.Fatal(err)
		}
		defer resp.Body.Close()
		b, _ := io.ReadAll(resp.Body)
		return string(b), resp
	}
	same := func(name, path string, header ...string) {
		t.Helper()
		a, _ := get(http.MethodGet, path, header...)
		b, resp := get(http.MethodGet, path, header...)
		if a != b {
			t.Errorf("%s: the cache did not keep %s: %q, then %q (%s)", name, path, a, b, resp.Header.Get("Cache-Status"))
		}
	}
	differ := func(name, method, path string, header ...string) {
		t.Helper()
		a, _ := get(method, path, header...)
		b, resp := get(method, path, header...)
		if a == b {
			t.Errorf("%s: the cache kept %s %s: %q (%s)", name, method, path, a, resp.Header.Get("Cache-Status"))
		}
	}

	same("a page", "/page")
	same("a page with a cookie of statistics", "/page", "Cookie", "_ga=GA1.1.1")
	same("an HTML file", "/about.html")
	differ("a visitor who signed in", http.MethodGet, "/page", "Cookie", "wordpress_logged_in_ab=admin")
	differ("an answer with a cookie", http.MethodGet, "/cookie")
	differ("an excluded path", http.MethodGet, "/nocache/a")
	differ("a file", http.MethodGet, "/logo.png")
	differ("a POST", http.MethodPost, "/page")
	differ("the cart", http.MethodGet, "/?wc-ajax=get_refreshed_fragments")
	differ("an answer that is too large", http.MethodGet, "/big")
	differ("a private answer", http.MethodGet, "/private")
	differ("an answer of WordPress with no cache", http.MethodGet, "/no-store")
	if _, resp := get(http.MethodGet, "/cookie"); resp.Header.Get("Cache-Control") != "no-store" {
		t.Errorf("an answer with a cookie has Cache-Control %q", resp.Header.Get("Cache-Control"))
	}

	// The firewall examines a request for a page in the cache.
	if _, resp := get(http.MethodGet, "/page", "User-Agent", "sqlmap/1.7"); resp.StatusCode != http.StatusForbidden {
		t.Errorf("a scanner got a page from the cache: status %d", resp.StatusCode)
	}

	// A change of a route does not empty the cache. A purge does.
	before, _ := get(http.MethodGet, "/page")
	site.Redirects = []string{"www.cache.localhost"}
	if err := c.Apply(ctx, site); err != nil {
		t.Fatal(err)
	}
	if after, resp := get(http.MethodGet, "/page"); after != before {
		t.Errorf("a change of the route emptied the cache: %q, then %q (%s)", before, after, resp.Header.Get("Cache-Status"))
	}
	if err := c.Purge(ctx, site.Hosts); err != nil {
		t.Fatal(err)
	}
	if after, _ := get(http.MethodGet, "/page"); after == before {
		t.Errorf("the purge did not remove /page: %q", after)
	}
	// A purge of a different host keeps the page.
	before, _ = get(http.MethodGet, "/page")
	if err := c.Purge(ctx, []string{"other.localhost"}); err != nil {
		t.Fatal(err)
	}
	if after, _ := get(http.MethodGet, "/page"); after != before {
		t.Errorf("the purge of a different host removed /page")
	}

	// The purge path goes to the edge hooks with the ID of the website.
	if _, resp := get("PURGE", CachePurgePath, PurgeTokenHeader, "abc", HookWebsiteHeader, "OTHER"); resp.StatusCode != http.StatusNoContent {
		t.Errorf("purge path: status %d", resp.StatusCode)
	}
	mu.Lock()
	if strings.Join(hooks, "\n") != "PURGE /purge ITESTCACHE abc" {
		t.Errorf("hooks = %q", hooks)
	}
	mu.Unlock()

	// With no route with the cache, the cache API is not there, and a purge does nothing.
	if err := c.Remove(ctx, site.WebsiteID); err != nil {
		t.Fatal(err)
	}
	if err := c.Purge(ctx, site.Hosts); err != nil {
		t.Errorf("a purge with no cache: %v", err)
	}
	if err := c.Apply(ctx, site); err != nil {
		t.Fatal(err)
	}

	// The edge proxy waits for a slow page as long as with no cache.
	if body, resp := get(http.MethodGet, "/slow"); resp.StatusCode != http.StatusOK || !strings.HasPrefix(body, runName) {
		t.Errorf("a slow page: status %d, %q", resp.StatusCode, body)
	}
}
