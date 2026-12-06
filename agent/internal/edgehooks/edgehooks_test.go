package edgehooks

import (
	"context"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"sync"
	"testing"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/caddy"
)

// purges counts the purges of each website.
type purges struct {
	mu   sync.Mutex
	done map[string]int
}

func (p *purges) purge(_ context.Context, id string) error {
	p.mu.Lock()
	defer p.mu.Unlock()
	if id == "01UNKNOWN00000000000000000" {
		return ErrUnknownWebsite
	}
	if p.done == nil {
		p.done = map[string]int{}
	}
	p.done[id]++
	return nil
}

func (p *purges) count(id string) int {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.done[id]
}

func call(s *Server, method, id, token string) int {
	r := httptest.NewRequest(method, "/purge", nil)
	if id != "" {
		r.Header.Set(caddy.HookWebsiteHeader, id)
	}
	if token != "" {
		r.Header.Set(caddy.PurgeTokenHeader, token)
	}
	w := httptest.NewRecorder()
	s.ServeHTTP(w, r)
	return w.Code
}

func TestAPurgeNeedsTheTokenOfTheWebsite(t *testing.T) {
	key := []byte("0123456789abcdef0123456789abcdef")
	p := &purges{}
	s := &Server{Key: key, Purge: p.purge, Interval: time.Millisecond}
	const id = "01JBQ3Z5K8N6W1EBSITE000001"
	other := "01JBQ3Z5K8N6W1EBSITE000002"
	for name, c := range map[string]struct {
		method, id, token string
		want              int
	}{
		"no token":                 {"PURGE", id, "", http.StatusForbidden},
		"token of other website":   {"PURGE", id, Token(key, other), http.StatusForbidden},
		"token with another key":   {"PURGE", id, Token([]byte("x"), id), http.StatusForbidden},
		"no website":               {"PURGE", "", Token(key, id), http.StatusBadRequest},
		"a GET":                    {"GET", id, Token(key, id), http.StatusNotFound},
		"website that is not here": {"PURGE", "01UNKNOWN00000000000000000", Token(key, "01UNKNOWN00000000000000000"), http.StatusNotFound},
	} {
		if got := call(s, c.method, c.id, c.token); got != c.want {
			t.Errorf("%s: status %d, want %d", name, got, c.want)
		}
	}
	if p.count(id) != 0 {
		t.Fatalf("purges = %d", p.count(id))
	}
	if got := call(s, "PURGE", id, Token(key, id)); got != http.StatusNoContent {
		t.Fatalf("status %d", got)
	}
	if p.count(id) != 1 {
		t.Errorf("purges = %d", p.count(id))
	}
}

// Many changes in a short time get one purge now and one purge at the end of the interval, so
// the last change also gets a purge.
func TestPurgesInTheIntervalWaitForItsEnd(t *testing.T) {
	key := []byte("k")
	p := &purges{}
	s := &Server{Key: key, Purge: p.purge, Interval: 50 * time.Millisecond}
	const id = "01JBQ3Z5K8N6W1EBSITE000001"
	codes := []int{}
	for range 5 {
		codes = append(codes, call(s, "PURGE", id, Token(key, id)))
	}
	if codes[0] != http.StatusNoContent || codes[1] != http.StatusAccepted || codes[4] != http.StatusAccepted {
		t.Errorf("codes = %v", codes)
	}
	deadline := time.Now().Add(2 * time.Second)
	for p.count(id) < 2 && time.Now().Before(deadline) {
		time.Sleep(5 * time.Millisecond)
	}
	time.Sleep(80 * time.Millisecond)
	if got := p.count(id); got != 2 {
		t.Errorf("purges = %d, want 2", got)
	}
}

func TestTheKeyStaysInItsFile(t *testing.T) {
	path := filepath.Join(t.TempDir(), "edge", "hooks.key")
	a, err := LoadKey(path)
	if err != nil || len(a) != keyBytes {
		t.Fatalf("LoadKey = %x, %v", a, err)
	}
	b, err := LoadKey(path)
	if err != nil || string(a) != string(b) {
		t.Fatalf("second LoadKey = %x, %v", b, err)
	}
	if fi, err := os.Stat(path); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("mode = %v, %v", fi.Mode(), err)
	}
	if Token(a, "W1") == Token(a, "W2") || len(Token(a, "W1")) != 64 {
		t.Errorf("tokens: %s %s", Token(a, "W1"), Token(a, "W2"))
	}
}
