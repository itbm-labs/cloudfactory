//go:build integration

package caddy

import (
	"bufio"
	"context"
	"crypto/tls"
	"fmt"
	"net"
	"net/http"
	"os"
	"testing"
	"time"
)

// TestRealCaddyWordPressAdmin checks the access list of wp-admin with a real edge proxy: the
// paths that PHP runs as wp-login.php or as a script in wp-admin get the status 403, also with
// encoded characters, and the two scripts that the pages of a site use stay open. Set
// CF_CADDY_ADMIN and CF_CADDY_HTTPS, as for TestRealCaddyCache.
func TestRealCaddyWordPressAdmin(t *testing.T) {
	admin, address := os.Getenv("CF_CADDY_ADMIN"), os.Getenv("CF_CADDY_HTTPS")
	if admin == "" || address == "" {
		t.Skip("set CF_CADDY_ADMIN and CF_CADDY_HTTPS")
	}
	upstream := os.Getenv("CF_CADDY_UPSTREAM")
	if upstream == "" {
		upstream = "127.0.0.1"
	}
	ctx := context.Background()

	website := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		fmt.Fprint(w, "website")
	})}
	wl, err := net.Listen("tcp", upstream+":0")
	if err != nil {
		t.Fatal(err)
	}
	go website.Serve(wl)
	defer website.Close()

	c := New(admin)
	c.Upstream = upstream
	if err := c.EnsureBase(ctx); err != nil {
		t.Fatal(err)
	}
	site := Site{WebsiteID: "ITESTWPADMIN", Port: wl.Addr().(*net.TCPAddr).Port, Hosts: []string{"wp.localhost"}, Primary: "wp.localhost",
		Security: &Security{AdminAllow: []string{"203.0.113.10", "2001:db8::/32"}}}
	if err := c.Apply(ctx, site); err != nil {
		t.Fatal(err)
	}
	defer c.Remove(ctx, site.WebsiteID)

	// status sends the request line as it is, so that the test can send paths that a URL
	// cannot have.
	status := func(target string) int {
		t.Helper()
		for range 20 {
			conn, err := tls.Dial("tcp", address, &tls.Config{InsecureSkipVerify: true, ServerName: "wp.localhost"})
			if err != nil {
				time.Sleep(500 * time.Millisecond)
				continue
			}
			defer conn.Close()
			fmt.Fprintf(conn, "GET %s HTTP/1.1\r\nHost: wp.localhost\r\nConnection: close\r\n\r\n", target)
			resp, err := http.ReadResponse(bufio.NewReader(conn), nil)
			if err != nil {
				t.Fatalf("%s: %v", target, err)
			}
			resp.Body.Close()
			return resp.StatusCode
		}
		t.Fatalf("%s: the edge proxy does not answer", target)
		return 0
	}

	denied := []string{
		"/wp-admin", "/wp-admin/", "/wp-admin/options.php", "/WP-ADMIN/Options.php", "//wp-admin/./options.php",
		"/blog/wp-admin/options.php", "/wp-login.php", "/wp-login.php?action=lostpassword", "/wp-login.php/",
		"/wp-login.php/x", "/wp-login.phpx", "/wp-login%2ephp", "/wp-login.ph%70", "/blog/wp-login.php",
		"/wp-admin/options.php/wp-admin/admin-ajax.php", "/wp-admin/options.php%2fwp-admin/admin-ajax.php",
		"/wp-admin/options.php/%0a/wp-admin/admin-ajax.php", "/wp-admin/OPTIONS.PHP/%0A/wp-admin/admin-post.php",
		"/wp-admin/options.php/%0d/wp-admin/admin-ajax.php", "/wp-login.php/%0a/wp-admin/admin-ajax.php",
		"/wp-admin/admin-ajax.phpx", "/wp-admin/admin-ajax.php/x",
	}
	open := []string{
		"/", "/wp-admin-guide/", "/wp-admin/admin-ajax.php", "/wp-admin/admin-ajax.php?action=x",
		"/wp-admin/admin-post.php", "/blog/wp-admin/admin-ajax.php", "/wp-content/x.css", "/xmlrpc.php",
	}
	for _, p := range denied {
		if got := status(p); got != http.StatusForbidden {
			t.Errorf("%s: status %d, want 403", p, got)
		}
	}
	for _, p := range open {
		if got := status(p); got != http.StatusOK {
			t.Errorf("%s: status %d, want 200", p, got)
		}
	}

	// From an allowed address, all paths are open.
	site.Security.AdminAllow = []string{"127.0.0.0/8", "::1"}
	if err := c.Apply(ctx, site); err != nil {
		t.Fatal(err)
	}
	for _, p := range []string{"/wp-admin/", "/wp-admin/options.php", "/wp-login.php", "/wp-login.php/x"} {
		if got := status(p); got != http.StatusOK {
			t.Errorf("allowed address, %s: status %d, want 200", p, got)
		}
	}
}
