package caddy

import (
	"encoding/json"
	"reflect"
	"regexp"
	"strings"
	"testing"
)

// The administration of WordPress opens only for the addresses of AdminAllow. The edge proxy
// refuses the other addresses after the block list and the allow list of the website, and the
// paths that the pages of the site use stay open.
func TestWordPressAdminAllowList(t *testing.T) {
	s := Site{WebsiteID: securedID, Port: 20001, Hosts: []string{"shop.example"}, Primary: "shop.example", Security: &Security{
		Block:      []string{"198.51.100.7/32"},
		AdminAllow: []string{"203.0.113.10", "2001:db8::/32"},
	}}
	routes := subroutes(t, SiteRoute(s, "169.254.77.1"))
	if len(routes) != 3 {
		t.Fatalf("routes = %v", routes)
	}
	b, _ := json.Marshal(routes[1])
	text := string(b)
	for _, want := range []string{
		`"path":["*/wp-admin","*/wp-admin/*","*/wp-login.php*"]`,
		`"not":[{"not":[{"path_regexp":{"pattern":"(?is)\\.php.*\\.php"}}],"path":["*/wp-admin/admin-ajax.php","*/wp-admin/admin-post.php"]},{"remote_ip":{"ranges":["203.0.113.10","2001:db8::/32"]}}]`,
		`"status_code":403`,
		`"terminal":true`,
	} {
		if !strings.Contains(text, want) {
			t.Errorf("the route does not have %s:\n%s", want, text)
		}
	}
	if b, _ := json.Marshal(routes[0]); !strings.Contains(string(b), "198.51.100.7/32") {
		t.Errorf("the block list is not first: %s", b)
	}
	if handlerOf(routes[2], 0)["handler"] != "reverse_proxy" {
		t.Errorf("the last route = %v", routes[2])
	}
}

// An allow list of the administration alone turns the protection on.
func TestWordPressAdminAllowListIsProtection(t *testing.T) {
	if !(&Security{AdminAllow: []string{"203.0.113.10"}}).active() {
		t.Error("the protection is not active")
	}
}

// The sign-in limit and a password-protected script also apply to the paths after the script,
// which PHP runs as the same script.
func TestScriptPatterns(t *testing.T) {
	got := scriptPatterns([]string{"/wp-login.php", "/xmlrpc.php", "/admin/", "/", "/Tools.PHP"})
	want := []string{"*", "/Tools.PHP", "/Tools.PHP*", "/admin", "/admin/*", "/wp-login.php", "/wp-login.php*", "/xmlrpc.php", "/xmlrpc.php*"}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("patterns = %v, want %v", got, want)
	}
}

// A path with a second script after the first script does not stay open. Caddy compiles the
// pattern with regexp.Compile and matches the decoded path, so %0a is a new line.
func TestWordPressScriptInPath(t *testing.T) {
	re := regexp.MustCompile(wordPressScriptInPath)
	for path, two := range map[string]bool{
		"/wp-admin/admin-ajax.php":                         false,
		"/blog/wp-admin/admin-post.php":                    false,
		"/wp-admin/options.php/wp-admin/admin-ajax.php":    true,
		"/wp-admin/OPTIONS.PHP/wp-admin/admin-ajax.php":    true,
		"/wp-admin/options.php/\n/wp-admin/admin-ajax.php": true,
		"/wp-login.php/\r\n/wp-admin/admin-post.php":       true,
		"/wp-admin/update.phpx/wp-admin/admin-post.php":    true,
	} {
		if re.MatchString(path) != two {
			t.Errorf("%q: match = %v, want %v", path, !two, two)
		}
	}
}
