// Package edgehooks answers the calls of the edge proxy to the agent on the private service
// address (quadlet.EdgeHookPort): the purge of the page cache of a website from the website
// (docs/edge.md#page-cache), and the access cookie of a panel-only website (access.go).
//
// The must-use plugin of a WordPress site sends PURGE to the purge path on the domain of the
// website (caddy.CachePurgePath), with the token of the website. The route of the website in the
// edge proxy sends the request here, and sets the ID of the website. The host firewall lets only
// root and the edge user connect to the private service address (install.sh), so a visitor or a
// website cannot call the agent directly, and cannot give the ID of a different website.
package edgehooks

import (
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"io/fs"
	"log/slog"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"sync"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// ErrUnknownWebsite is the error of Purge for a website that the agent does not know.
var ErrUnknownWebsite = errors.New("the agent does not know this website")

// Server answers the calls of the edge proxy.
type Server struct {
	Addr string
	// Key is the secret of the purge tokens (Token).
	Key []byte
	// Purge removes the pages of a website from the page cache.
	Purge func(ctx context.Context, websiteID string) error
	// Interval is the shortest time between two purges of one website. 0 is one second. A
	// purge in the interval waits for its end: thus a change always gets a purge after it.
	Interval time.Duration
	Now      func() time.Time
	// Access gives the panel-only mode of a website: ErrNotPanelOnly for a website for all visitors, and
	// ErrUnknownWebsite for a website that the agent does not know.
	Access func(ctx context.Context, websiteID string) (Access, error)

	mu      sync.Mutex
	last    map[string]time.Time
	waiting map[string]bool
	nonces  nonces
}

// keyBytes is the size of the secret.
const keyBytes = 32

// LoadKey reads the secret of the tokens from a file, or makes the file with a new secret. Only
// root can read the file.
func LoadKey(path string) ([]byte, error) {
	b, err := os.ReadFile(path)
	if err == nil && len(b) == keyBytes {
		return b, nil
	}
	if err != nil && !errors.Is(err, fs.ErrNotExist) {
		return nil, err
	}
	key := make([]byte, keyBytes)
	if _, err := rand.Read(key); err != nil {
		return nil, err
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return nil, err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, key, 0o600); err != nil {
		return nil, err
	}
	if err := os.Rename(tmp, path); err != nil {
		return nil, err
	}
	return key, nil
}

// Token gives the purge token of a website: a hex HMAC of its ID. The agent writes it in the
// must-use plugin of the website. A new secret gives new tokens.
func Token(key []byte, websiteID string) string {
	m := hmac.New(sha256.New, key)
	m.Write([]byte("purge:" + websiteID))
	return hex.EncodeToString(m.Sum(nil))
}

// Run listens on Addr until the context ends. When the address is not there yet, it tries
// again after 30 seconds.
func (s *Server) Run(ctx context.Context) {
	var l net.Listener
	for {
		var err error
		if l, err = (&net.ListenConfig{}).Listen(ctx, "tcp", s.Addr); err == nil {
			break
		}
		slog.Warn("the agent cannot answer the calls of the edge proxy; it tries again in 30 seconds", "address", s.Addr, "err", err)
		select {
		case <-ctx.Done():
			return
		case <-time.After(30 * time.Second):
		}
	}
	srv := &http.Server{Handler: s, ReadHeaderTimeout: 10 * time.Second, ReadTimeout: 30 * time.Second, WriteTimeout: 60 * time.Second, MaxHeaderBytes: 16 << 10}
	go func() {
		<-ctx.Done()
		srv.Close()
	}()
	if err := srv.Serve(l); err != nil && !errors.Is(err, http.ErrServerClosed) {
		slog.Error("the calls of the edge proxy", "err", err)
	}
}

// ServeHTTP answers the calls of the edge proxy. The edge proxy sets the ID of the website.
func (s *Server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	id := r.Header.Get(caddy.HookWebsiteHeader)
	switch {
	case validate.ID(id) != nil:
		http.Error(w, "no website", http.StatusBadRequest)
	case r.Method == "PURGE" && r.URL.Path == "/purge":
		s.purge(w, r, id)
	case r.Method == http.MethodGet && r.URL.Path == "/sign-in":
		s.signIn(w, r, id)
	case r.Method == http.MethodGet && r.URL.Path == "/verify":
		s.verify(w, r, id)
	default:
		http.NotFound(w, r)
	}
}

// purge answers a purge: 204 when the pages are removed, 202 when the purge waits for the end of
// the interval, 403 for a wrong token and 404 for a website that the agent does not know.
func (s *Server) purge(w http.ResponseWriter, r *http.Request, id string) {
	if len(s.Key) == 0 {
		http.Error(w, "the agent has no secret for the purge tokens", http.StatusServiceUnavailable)
		return
	}
	want := Token(s.Key, id)
	if !hmac.Equal([]byte(r.Header.Get(caddy.PurgeTokenHeader)), []byte(want)) {
		http.Error(w, "wrong token", http.StatusForbidden)
		return
	}
	if !s.schedule(id) {
		w.WriteHeader(http.StatusAccepted)
		return
	}
	ctx, cancel := context.WithTimeout(r.Context(), 30*time.Second)
	defer cancel()
	switch err := s.Purge(ctx, id); {
	case errors.Is(err, ErrUnknownWebsite):
		http.Error(w, "unknown website", http.StatusNotFound)
	case err != nil:
		slog.Warn("purge the page cache of a website", "website", id, "err", err)
		http.Error(w, "the purge failed", http.StatusBadGateway)
	default:
		w.WriteHeader(http.StatusNoContent)
	}
}

func (s *Server) now() time.Time {
	if s.Now != nil {
		return s.Now()
	}
	return time.Now()
}

func (s *Server) interval() time.Duration {
	if s.Interval > 0 {
		return s.Interval
	}
	return time.Second
}

// schedule reports whether a purge of a website can run now. In the interval after the last
// purge, it starts one purge at the end of the interval, and a purge that waits covers all
// requests until it runs.
func (s *Server) schedule(id string) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.last == nil {
		s.last, s.waiting = map[string]time.Time{}, map[string]bool{}
	}
	if s.waiting[id] {
		return false
	}
	wait := s.interval() - s.now().Sub(s.last[id])
	if wait <= 0 {
		s.last[id] = s.now()
		return true
	}
	s.waiting[id] = true
	time.AfterFunc(wait, func() {
		s.mu.Lock()
		delete(s.waiting, id)
		s.last[id] = s.now()
		s.mu.Unlock()
		ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
		defer cancel()
		if err := s.Purge(ctx, id); err != nil {
			slog.Warn("purge the page cache of a website", "website", id, "err", err)
		}
	})
	return false
}
