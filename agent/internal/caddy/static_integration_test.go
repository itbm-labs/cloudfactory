//go:build integration

package caddy_test

import (
	"context"
	"crypto/tls"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/edgehooks"
)

// TestRealCaddyStaticCopy checks the static copy with a real edge proxy and the edge hooks of the
// agent: a visitor gets the copy from the cache, a panel user with the access cookie gets the
// website, and a visitor cannot select the copy with the header. Set CF_CADDY_ADMIN and
// CF_CADDY_HTTPS, as for TestRealCaddyCache.
func TestRealCaddyStaticCopy(t *testing.T) {
	admin, address := os.Getenv("CF_CADDY_ADMIN"), os.Getenv("CF_CADDY_HTTPS")
	if admin == "" || address == "" {
		t.Skip("set CF_CADDY_ADMIN and CF_CADDY_HTTPS")
	}
	upstream := os.Getenv("CF_CADDY_UPSTREAM")
	if upstream == "" {
		upstream = "127.0.0.1"
	}
	ctx := context.Background()
	const id = "ITESTSTATICCOPY00000000000"
	key := []byte("0123456789abcdef0123456789abcdef")

	// The website gives the copy for the header, as the images do.
	website := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get(caddy.StaticHeader) == "1" {
			fmt.Fprintf(w, "copy %s", r.URL.Path)
			return
		}
		w.Header().Set("Cache-Control", "no-store")
		fmt.Fprintf(w, "website %s %s %q", r.Method, r.URL.Path, r.Header.Get(caddy.StaticHeader))
	})}
	wl, err := net.Listen("tcp", upstream+":0")
	if err != nil {
		t.Fatal(err)
	}
	go website.Serve(wl)
	defer website.Close()

	hooks := &edgehooks.Server{Access: func(_ context.Context, websiteID string) (edgehooks.Access, error) {
		if websiteID != id {
			return edgehooks.Access{}, edgehooks.ErrUnknownWebsite
		}
		return edgehooks.Access{Key: key, SignInURL: "https://panel.localhost/websites/" + id + "/open"}, nil
	}}
	hl, err := net.Listen("tcp", upstream+":0")
	if err != nil {
		t.Fatal(err)
	}
	hookServer := &http.Server{Handler: hooks}
	go hookServer.Serve(hl)
	defer hookServer.Close()
	defer func(old string) { caddy.HookAddress = old }(caddy.HookAddress)
	caddy.HookAddress = hl.Addr().String()

	c := caddy.New(admin)
	c.Upstream = upstream
	if err := c.EnsureBase(ctx); err != nil {
		t.Fatal(err)
	}
	site := caddy.Site{WebsiteID: id, Port: wl.Addr().(*net.TCPAddr).Port, Hosts: []string{"static.localhost"}, Primary: "static.localhost",
		StaticCopy: true, Security: &caddy.Security{Firewall: caddy.FirewallBlock}, Cache: &caddy.Cache{TTL: 60}}
	if err := c.Apply(ctx, site); err != nil {
		t.Fatal(err)
	}
	defer c.Remove(ctx, id)

	client := &http.Client{Timeout: 30 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }, Transport: &http.Transport{
		TLSClientConfig: &tls.Config{InsecureSkipVerify: true, ServerName: "static.localhost"},
		DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
			return (&net.Dialer{}).DialContext(ctx, network, address)
		},
	}}
	do := func(method, path, cookie string, header bool) (string, *http.Response) {
		t.Helper()
		var resp *http.Response
		for range 20 {
			req, _ := http.NewRequest(method, "https://static.localhost"+path, nil)
			if cookie != "" {
				req.AddCookie(&http.Cookie{Name: caddy.AccessCookie, Value: cookie})
			}
			if header {
				req.Header.Set(caddy.StaticHeader, "1")
			}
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

	// A visitor gets the copy, the second time from the cache.
	if body, resp := do(http.MethodGet, "/about/", "", false); resp.StatusCode != http.StatusOK || body != "copy /about/" {
		t.Errorf("visitor: %d %q", resp.StatusCode, body)
	}
	if body, resp := do(http.MethodGet, "/about/", "", false); body != "copy /about/" || !strings.Contains(resp.Header.Get("Cache-Status"), "hit") {
		t.Errorf("visitor again: %q %q", body, resp.Header.Get("Cache-Status"))
	}
	// A wrong cookie goes to the panel.
	if _, resp := do(http.MethodGet, "/", "1.2.3", false); resp.StatusCode != http.StatusFound || !strings.HasPrefix(resp.Header.Get("Location"), "https://panel.localhost/") {
		t.Errorf("a wrong cookie: %d %q", resp.StatusCode, resp.Header.Get("Location"))
	}

	// A panel user signs in, and gets the website with no cache.
	ticket := edgehooks.Ticket(key, id, "user1", "nonce1", time.Now().Add(time.Minute))
	_, resp := do(http.MethodGet, caddy.AccessSignInPath+"?t="+url.QueryEscape(ticket)+"&to="+url.QueryEscape("/wp-admin/"), "", false)
	var cookie string
	for _, c := range resp.Cookies() {
		if c.Name == caddy.AccessCookie {
			cookie = c.Value
		}
	}
	if resp.StatusCode != http.StatusFound || cookie == "" {
		t.Fatalf("sign-in: %d %v", resp.StatusCode, resp.Header.Values("Set-Cookie"))
	}
	if body, resp := do(http.MethodGet, "/about/", cookie, false); body != `website GET /about/ ""` || resp.Header.Get("Cache-Status") != "" && !strings.Contains(resp.Header.Get("Cache-Status"), "bypass") {
		t.Errorf("panel user: %q %q", body, resp.Header.Get("Cache-Status"))
	}
	// The header of a visitor does not select the copy.
	if body, _ := do(http.MethodGet, "/wp-admin/", cookie, true); body != `website GET /wp-admin/ ""` {
		t.Errorf("panel user with the header: %q", body)
	}
	// The firewall still examines each request.
	req, _ := http.NewRequest(http.MethodGet, "https://static.localhost/", nil)
	req.Header.Set("User-Agent", "sqlmap/1.7")
	if resp, err := client.Do(req); err != nil || resp.StatusCode != http.StatusForbidden {
		t.Errorf("a scanner: %v %v", resp, err)
	}
}
