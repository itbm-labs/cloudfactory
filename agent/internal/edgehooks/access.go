package edgehooks

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"errors"
	"fmt"
	"html"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/caddy"
)

// The panel-only mode of a website (docs/edge.md#panel-users-only). The panel signs a one-time
// ticket with the access key of the website. The edge proxy sends the ticket to /sign-in, and
// the agent sets the access cookie. The edge proxy then sends each request to /verify first.
//
// Ticket: "<expiry>.<user>.<nonce>.<signature>", for 2 minutes at most, and one time only.
// Cookie: "<expiry>.<user>.<signature>", for 12 hours.
// Each signature is the base64url HMAC-SHA256 of the ID of the website and the other parts with
// the key. A new key ("Sign out all users") makes all tickets and cookies not valid.

// ErrNotPanelOnly is the error of Server.Access for a website that all visitors can open.
var ErrNotPanelOnly = errors.New("all visitors can open the website")

// Access is the panel-only mode of a website.
type Access struct {
	// Key is the secret of the tickets and the cookies. The panel makes it.
	Key []byte
	// SignInURL is the page of the panel that gives a ticket.
	SignInURL string
}

const (
	// CookieTime is the time of an access cookie.
	CookieTime = 12 * time.Hour
	// ticketTime is the longest time of a ticket.
	ticketTime = 2 * time.Minute
)

// sign gives the signature of the parts.
func sign(key []byte, kind, websiteID string, parts ...string) string {
	m := hmac.New(sha256.New, key)
	m.Write([]byte(kind + "\n" + websiteID + "\n" + strings.Join(parts, "\n")))
	return base64.RawURLEncoding.EncodeToString(m.Sum(nil))
}

// Ticket gives a ticket. The panel makes the tickets; the agent tests use this function.
func Ticket(key []byte, websiteID, user, nonce string, expiry time.Time) string {
	e := strconv.FormatInt(expiry.Unix(), 10)
	return e + "." + user + "." + nonce + "." + sign(key, "ticket", websiteID, e, user, nonce)
}

// Cookie gives the value of the access cookie.
func Cookie(key []byte, websiteID, user string, expiry time.Time) string {
	e := strconv.FormatInt(expiry.Unix(), 10)
	return e + "." + user + "." + sign(key, "cookie", websiteID, e, user)
}

// token is a part of a ticket or a cookie: letters, digits, "-" and "_".
func token(s string) bool {
	if s == "" || len(s) > 64 {
		return false
	}
	for _, r := range s {
		if !(r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || r == '-' || r == '_') {
			return false
		}
	}
	return true
}

// expiryOf reads the expiry of a ticket or a cookie, and reports whether it is in the time.
func expiryOf(s string, now time.Time, longest time.Duration) (time.Time, bool) {
	n, err := strconv.ParseInt(s, 10, 64)
	if err != nil {
		return time.Time{}, false
	}
	t := time.Unix(n, 0)
	return t, t.After(now) && !t.After(now.Add(longest))
}

// nonces are the tickets that the agent used, until their expiry.
type nonces struct {
	mu   sync.Mutex
	used map[string]time.Time
}

// use reports whether the nonce is new, and keeps it until the expiry.
func (n *nonces) use(nonce string, expiry, now time.Time) bool {
	n.mu.Lock()
	defer n.mu.Unlock()
	if n.used == nil {
		n.used = map[string]time.Time{}
	}
	for k, t := range n.used {
		if !t.After(now) {
			delete(n.used, k)
		}
	}
	if _, ok := n.used[nonce]; ok {
		return false
	}
	n.used[nonce] = expiry
	return true
}

// access gives the panel-only mode of the website of a request from the edge proxy.
func (s *Server) access(r *http.Request, id string) (Access, error) {
	if s.Access == nil {
		return Access{}, ErrNotPanelOnly
	}
	ctx, cancel := context.WithTimeout(r.Context(), 10*time.Second)
	defer cancel()
	return s.Access(ctx, id)
}

// signIn changes a ticket for the access cookie, and sends the browser to the path of the ticket.
func (s *Server) signIn(w http.ResponseWriter, r *http.Request, id string) {
	w.Header().Set("Cache-Control", "no-store")
	a, err := s.access(r, id)
	if err != nil {
		refuse(w, http.StatusNotFound, "All visitors can open this website.")
		return
	}
	now := s.now()
	parts := strings.Split(r.URL.Query().Get("t"), ".")
	if len(parts) != 4 || !token(parts[1]) || !token(parts[2]) {
		refuse(w, http.StatusForbidden, "This sign-in link is not correct. Open the website again from the panel.")
		return
	}
	expiry, ok := expiryOf(parts[0], now, ticketTime)
	want := sign(a.Key, "ticket", id, parts[0], parts[1], parts[2])
	if !ok || !hmac.Equal([]byte(parts[3]), []byte(want)) || !s.nonces.use(id+"."+parts[2], expiry, now) {
		refuse(w, http.StatusForbidden, "This sign-in link expired, or it was used before. Open the website again from the panel.")
		return
	}
	http.SetCookie(w, &http.Cookie{
		Name:     caddy.AccessCookie,
		Value:    Cookie(a.Key, id, parts[1], now.Add(CookieTime)),
		Path:     "/",
		MaxAge:   int(CookieTime / time.Second),
		Secure:   true,
		HttpOnly: true,
		SameSite: http.SameSiteLaxMode,
	})
	http.Redirect(w, r, localPath(r.URL.Query().Get("to")), http.StatusFound)
}

// localPath gives a path on the same host: "/" for a value that is not a path.
func localPath(to string) string {
	u, err := url.Parse(to)
	if err != nil || !strings.HasPrefix(to, "/") || strings.HasPrefix(to, "//") || strings.Contains(to, `\`) || u.Host != "" || u.Scheme != "" {
		return "/"
	}
	return u.RequestURI()
}

// verify answers 204 for a request with a valid access cookie. A GET or HEAD request with no
// valid cookie goes to the sign-in page of the panel, with the address of the request. Each
// other request gets 401.
func (s *Server) verify(w http.ResponseWriter, r *http.Request, id string) {
	a, err := s.access(r, id)
	switch {
	case errors.Is(err, ErrNotPanelOnly):
		// The route changes after the state: the website is public now.
		w.WriteHeader(http.StatusNoContent)
		return
	case err != nil:
		refuse(w, http.StatusNotFound, "This website is not available.")
		return
	}
	now := s.now()
	if c, err := r.Cookie(caddy.AccessCookie); err == nil {
		parts := strings.Split(c.Value, ".")
		if len(parts) == 3 && token(parts[1]) {
			if _, ok := expiryOf(parts[0], now, CookieTime); ok && hmac.Equal([]byte(parts[2]), []byte(sign(a.Key, "cookie", id, parts[0], parts[1]))) {
				w.WriteHeader(http.StatusNoContent)
				return
			}
		}
	}
	w.Header().Set("Cache-Control", "no-store")
	method := r.Header.Get("X-Forwarded-Method")
	host := r.Header.Get("X-Forwarded-Host")
	if (method != http.MethodGet && method != http.MethodHead) || host == "" || a.SignInURL == "" {
		refuse(w, http.StatusUnauthorized, "Only panel users can open this website. Open it from the panel.")
		return
	}
	back := "https://" + host + localPath(r.Header.Get("X-Forwarded-Uri"))
	sep := "?"
	if strings.Contains(a.SignInURL, "?") {
		sep = "&"
	}
	http.Redirect(w, r, a.SignInURL+sep+"to="+url.QueryEscape(back), http.StatusFound)
}

// refuse answers with a short page.
func refuse(w http.ResponseWriter, status int, message string) {
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(status)
	fmt.Fprintf(w, "<!doctype html>\n<html lang=\"en-GB\">\n<meta charset=\"utf-8\">\n<meta name=\"robots\" content=\"noindex\">\n<title>Sign in to open this website</title>\n<p>%s</p>\n", html.EscapeString(message))
}
