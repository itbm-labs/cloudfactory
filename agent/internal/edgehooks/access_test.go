package edgehooks

import (
	"context"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"testing"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/caddy"
)

const panelOnlyID = "01JBQ3Z5K8N6W1EBSITE000001"

var accessKey = []byte("0123456789abcdef0123456789abcdef")

// panelOnlyServer is the edge hooks with one panel-only website, one public website, and a clock.
func panelOnlyServer(now *time.Time) *Server {
	return &Server{Now: func() time.Time { return *now }, Access: func(_ context.Context, id string) (Access, error) {
		switch id {
		case panelOnlyID:
			return Access{Key: accessKey, SignInURL: "https://panel.example/websites/" + panelOnlyID + "/open"}, nil
		case "01JBQ3Z5K8N6W1EBSITE000002":
			return Access{}, ErrNotPanelOnly
		}
		return Access{}, ErrUnknownWebsite
	}}
}

func hook(s *Server, path, id string, header map[string]string, cookie string) *httptest.ResponseRecorder {
	r := httptest.NewRequest(http.MethodGet, path, nil)
	r.Header.Set(caddy.HookWebsiteHeader, id)
	for k, v := range header {
		r.Header.Set(k, v)
	}
	if cookie != "" {
		r.AddCookie(&http.Cookie{Name: caddy.AccessCookie, Value: cookie})
	}
	w := httptest.NewRecorder()
	s.ServeHTTP(w, r)
	return w
}

func signInPath(ticket, to string) string {
	return "/sign-in?t=" + url.QueryEscape(ticket) + "&to=" + url.QueryEscape(to)
}

func TestATicketGivesTheCookieOneTime(t *testing.T) {
	now := time.Unix(1_800_000_000, 0)
	s := panelOnlyServer(&now)
	ticket := Ticket(accessKey, panelOnlyID, "01USER", "n1", now.Add(time.Minute))

	w := hook(s, signInPath(ticket, "/wp-admin/?x=1"), panelOnlyID, nil, "")
	if w.Code != http.StatusFound || w.Header().Get("Location") != "/wp-admin/?x=1" {
		t.Fatalf("sign-in: %d %q", w.Code, w.Header().Get("Location"))
	}
	c := w.Result().Cookies()
	if len(c) != 1 || c[0].Name != "__Host-cf-access" || !c[0].Secure || !c[0].HttpOnly || c[0].Path != "/" || c[0].SameSite != http.SameSiteLaxMode || c[0].MaxAge != 43200 || c[0].Domain != "" {
		t.Fatalf("cookie = %+v", c)
	}
	if c[0].Value != Cookie(accessKey, panelOnlyID, "01USER", now.Add(CookieTime)) {
		t.Errorf("cookie value = %q", c[0].Value)
	}
	if w := hook(s, signInPath(ticket, "/"), panelOnlyID, nil, ""); w.Code != http.StatusForbidden {
		t.Errorf("the same ticket again: %d", w.Code)
	}

	for name, ticket := range map[string]string{
		"expired":          Ticket(accessKey, panelOnlyID, "01USER", "n2", now.Add(-time.Second)),
		"too long":         Ticket(accessKey, panelOnlyID, "01USER", "n3", now.Add(10*time.Minute)),
		"other key":        Ticket([]byte("another key of 32 bytes for test"), panelOnlyID, "01USER", "n4", now.Add(time.Minute)),
		"other website":    Ticket(accessKey, "01JBQ3Z5K8N6W1EBSITE000003", "01USER", "n5", now.Add(time.Minute)),
		"changed user":     strings.Replace(Ticket(accessKey, panelOnlyID, "01USER", "n6", now.Add(time.Minute)), ".01USER.", ".01ADMIN.", 1),
		"not a ticket":     "abc",
		"bad characters":   Ticket(accessKey, panelOnlyID, "01 USER", "n7", now.Add(time.Minute)),
		"no ticket at all": "",
	} {
		if w := hook(s, signInPath(ticket, "/"), panelOnlyID, nil, ""); w.Code != http.StatusForbidden || len(w.Result().Cookies()) != 0 {
			t.Errorf("%s: %d %v", name, w.Code, w.Result().Cookies())
		}
	}
	if w := hook(s, signInPath(ticket, "/"), "01JBQ3Z5K8N6W1EBSITE000002", nil, ""); w.Code != http.StatusNotFound {
		t.Errorf("a public website: %d", w.Code)
	}
}

func TestTheSignInStaysOnTheHost(t *testing.T) {
	for to, want := range map[string]string{
		"/shop/?a=1":           "/shop/?a=1",
		"":                     "/",
		"//evil.example/":      "/",
		"https://evil.example": "/",
		`/\evil.example`:       "/",
		"shop":                 "/",
	} {
		if got := localPath(to); got != want {
			t.Errorf("localPath(%q) = %q, want %q", to, got, want)
		}
	}
}

func TestTheEdgeProxyChecksTheCookie(t *testing.T) {
	now := time.Unix(1_800_000_000, 0)
	s := panelOnlyServer(&now)
	get := map[string]string{"X-Forwarded-Method": "GET", "X-Forwarded-Host": "intranet.example", "X-Forwarded-Uri": "/docs/?page=2"}
	good := Cookie(accessKey, panelOnlyID, "01USER", now.Add(time.Hour))

	if w := hook(s, "/verify", panelOnlyID, get, good); w.Code != http.StatusNoContent {
		t.Errorf("a good cookie: %d", w.Code)
	}
	want := "https://panel.example/websites/" + panelOnlyID + "/open?to=" + url.QueryEscape("https://intranet.example/docs/?page=2")
	for name, cookie := range map[string]string{
		"no cookie":     "",
		"expired":       Cookie(accessKey, panelOnlyID, "01USER", now.Add(-time.Second)),
		"too long":      Cookie(accessKey, panelOnlyID, "01USER", now.Add(13*time.Hour)),
		"other key":     Cookie([]byte("another key of 32 bytes for test"), panelOnlyID, "01USER", now.Add(time.Hour)),
		"other website": Cookie(accessKey, "01JBQ3Z5K8N6W1EBSITE000003", "01USER", now.Add(time.Hour)),
		"not a cookie":  "a.b",
	} {
		w := hook(s, "/verify", panelOnlyID, get, cookie)
		if w.Code != http.StatusFound || w.Header().Get("Location") != want {
			t.Errorf("%s: %d %q", name, w.Code, w.Header().Get("Location"))
		}
	}
	// A form or a request of a script gets 401, not a page of the panel.
	post := map[string]string{"X-Forwarded-Method": "POST", "X-Forwarded-Host": "intranet.example", "X-Forwarded-Uri": "/wp-admin/admin-ajax.php"}
	if w := hook(s, "/verify", panelOnlyID, post, ""); w.Code != http.StatusUnauthorized {
		t.Errorf("a POST with no cookie: %d", w.Code)
	}
	// The route of a website that is public now continues. An unknown website does not.
	if w := hook(s, "/verify", "01JBQ3Z5K8N6W1EBSITE000002", get, ""); w.Code != http.StatusNoContent {
		t.Errorf("a public website: %d", w.Code)
	}
	if w := hook(s, "/verify", "01UNKNOWN00000000000000000", get, ""); w.Code != http.StatusNotFound {
		t.Errorf("an unknown website: %d", w.Code)
	}
	// After 12 hours, the cookie is not valid.
	now = now.Add(CookieTime)
	if w := hook(s, "/verify", panelOnlyID, get, good); w.Code != http.StatusFound {
		t.Errorf("an old cookie: %d", w.Code)
	}
}

func TestAPurgeNeedsTheSecretOfTheAgent(t *testing.T) {
	p := &purges{}
	s := &Server{Purge: p.purge}
	if code := call(s, "PURGE", panelOnlyID, Token(nil, panelOnlyID)); code != http.StatusServiceUnavailable || p.count(panelOnlyID) != 0 {
		t.Errorf("a purge with no secret: %d", code)
	}
}

// The panel signs the tickets with the same form (WebsiteAccessTest in the panel has this value).
func TestTheTicketOfThePanel(t *testing.T) {
	got := Ticket(accessKey, panelOnlyID, "7", "n1", time.Unix(1_800_000_060, 0))
	if got != "1800000060.7.n1.Lnuhlsdrl5HvFVCUp5CUti3n9QYP6uy1zqD2TGyVWMU" {
		t.Errorf("ticket = %q", got)
	}
}
