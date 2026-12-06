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

// TestRealCaddyPanelOnlyWebsite checks the panel-only mode with a real edge proxy and the edge hooks
// of the agent: the redirect to the panel, the ticket, the cookie, and a form with a body. Set
// CF_CADDY_ADMIN and CF_CADDY_HTTPS, as for TestRealCaddyCache.
func TestRealCaddyPanelOnlyWebsite(t *testing.T) {
	admin, address := os.Getenv("CF_CADDY_ADMIN"), os.Getenv("CF_CADDY_HTTPS")
	if admin == "" || address == "" {
		t.Skip("set CF_CADDY_ADMIN and CF_CADDY_HTTPS")
	}
	upstream := os.Getenv("CF_CADDY_UPSTREAM")
	if upstream == "" {
		upstream = "127.0.0.1"
	}
	ctx := context.Background()
	const id = "ITESTPANELONLY000000000000"
	key := []byte("0123456789abcdef0123456789abcdef")

	website := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		fmt.Fprintf(w, "website %s %s %s", r.Method, r.URL.Path, b)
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
	site := caddy.Site{WebsiteID: id, Port: wl.Addr().(*net.TCPAddr).Port, Hosts: []string{"intranet.localhost"}, Primary: "intranet.localhost",
		PanelOnly: true, Security: &caddy.Security{Firewall: caddy.FirewallBlock}, Cache: &caddy.Cache{TTL: 60}}
	if err := c.Apply(ctx, site); err != nil {
		t.Fatal(err)
	}
	defer c.Remove(ctx, id)

	client := &http.Client{Timeout: 30 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }, Transport: &http.Transport{
		TLSClientConfig: &tls.Config{InsecureSkipVerify: true, ServerName: "intranet.localhost"},
		DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
			return (&net.Dialer{}).DialContext(ctx, network, address)
		},
	}}
	do := func(method, path, cookie, body string) (string, *http.Response) {
		t.Helper()
		var resp *http.Response
		for range 20 {
			req, _ := http.NewRequest(method, "https://intranet.localhost"+path, strings.NewReader(body))
			if body != "" {
				req.Header.Set("Content-Type", "application/x-www-form-urlencoded")
			}
			if cookie != "" {
				req.AddCookie(&http.Cookie{Name: caddy.AccessCookie, Value: cookie})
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

	// No cookie: the panel, with the address of the request.
	body, resp := do(http.MethodGet, "/about/?a=1", "", "")
	want := "https://panel.localhost/websites/" + id + "/open?to=" + url.QueryEscape("https://intranet.localhost/about/?a=1")
	if resp.StatusCode != http.StatusFound || resp.Header.Get("Location") != want || strings.Contains(body, "website GET") {
		t.Errorf("no cookie: %d %q %q", resp.StatusCode, resp.Header.Get("Location"), body)
	}
	if _, resp := do(http.MethodPost, "/form", "", "a=1"); resp.StatusCode != http.StatusUnauthorized {
		t.Errorf("a form with no cookie: %d", resp.StatusCode)
	}
	if _, resp := do(http.MethodGet, "/", "1.2.3", ""); resp.StatusCode != http.StatusFound {
		t.Errorf("a wrong cookie: %d", resp.StatusCode)
	}

	// The ticket gives the cookie one time.
	ticket := edgehooks.Ticket(key, id, "user1", "nonce1", time.Now().Add(time.Minute))
	signIn := caddy.AccessSignInPath + "?t=" + url.QueryEscape(ticket) + "&to=" + url.QueryEscape("/wp-admin/")
	_, resp = do(http.MethodGet, signIn, "", "")
	var cookie string
	for _, c := range resp.Cookies() {
		if c.Name == caddy.AccessCookie && c.Secure && c.HttpOnly {
			cookie = c.Value
		}
	}
	if resp.StatusCode != http.StatusFound || resp.Header.Get("Location") != "/wp-admin/" || cookie == "" {
		t.Fatalf("sign-in: %d %q %v", resp.StatusCode, resp.Header.Get("Location"), resp.Header.Values("Set-Cookie"))
	}
	if _, resp := do(http.MethodGet, signIn, "", ""); resp.StatusCode != http.StatusForbidden {
		t.Errorf("the ticket again: %d", resp.StatusCode)
	}

	// With the cookie: the website, also a form with its body. The cache does not keep the
	// pages of a panel-only website, and the firewall still blocks a scanner.
	if body, resp := do(http.MethodGet, "/wp-admin/", cookie, ""); resp.StatusCode != http.StatusOK || body != "website GET /wp-admin/ " {
		t.Errorf("with the cookie: %d %q", resp.StatusCode, body)
	}
	if body, _ := do(http.MethodPost, "/form", cookie, "a=1&b=2"); body != "website POST /form a=1&b=2" {
		t.Errorf("a form with the cookie: %q", body)
	}
	if _, resp := do(http.MethodGet, "/", cookie, ""); resp.Header.Get("Cache-Status") != "" {
		t.Errorf("the cache kept a page of a panel-only website: %q", resp.Header.Get("Cache-Status"))
	}
	req, _ := http.NewRequest(http.MethodGet, "https://intranet.localhost/", nil)
	req.Header.Set("User-Agent", "sqlmap/1.7")
	req.AddCookie(&http.Cookie{Name: caddy.AccessCookie, Value: cookie})
	if resp, err := client.Do(req); err != nil || resp.StatusCode != http.StatusForbidden {
		t.Errorf("a scanner with the cookie: %v %v", resp, err)
	}
}
