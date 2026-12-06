package logship

import (
	"bufio"
	"bytes"
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math/big"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

const (
	siteID   = "01jbq3z5k8n6t4w2x9y7r5p3aa"
	fwdID    = "01jbq3z5k8n6t4w2x9y7r5p3bb"
	otherID  = "01jbq3z5k8n6t4w2x9y7r5p3cc"
	siteName = "shop.example.com"
)

// local lets a test connect to a server on 127.0.0.1 with a certificate of its own CA. The
// agent itself never changes the address check.
func local(t *testing.T, roots *x509.CertPool) {
	t.Helper()
	allowAddress = func(netip.Addr) bool { return true }
	testRoots = roots
	t.Cleanup(func() { allowAddress, testRoots = validate.PublicAddress, nil })
}

// fast are short limits for the tests.
var fast = options{queue: 50, queueBytes: 1 << 20, totalBytes: 8 << 20, batchEntries: 3, batchBytes: 1 << 20, batchWait: 20 * time.Millisecond, minBackoff: 10 * time.Millisecond, maxBackoff: 40 * time.Millisecond}

func manager(t *testing.T) *Manager {
	t.Helper()
	m := &Manager{Dir: filepath.Join(t.TempDir(), "logship"), Hostname: "web-1", opts: fast}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() {
		m.Run(ctx)
		close(done)
	}()
	t.Cleanup(func() {
		cancel()
		<-done
	})
	// Run sets the context before it reads the files.
	waitFor(t, "the start of the manager", func() bool {
		m.mu.Lock()
		defer m.mu.Unlock()
		return m.ctx != nil
	})
	return m
}

func waitFor(t *testing.T, what string, ok func() bool) {
	t.Helper()
	deadline := time.Now().Add(5 * time.Second)
	for !ok() {
		if time.Now().After(deadline) {
			t.Fatalf("timeout: %s", what)
		}
		time.Sleep(5 * time.Millisecond)
	}
}

func site(f ...Forwarder) Site {
	return Site{WebsiteID: siteID, WebsiteName: siteName, UnixUser: "acme_x7k2", Forwarders: f}
}

func access(uri string) sitelogs.Access {
	return sitelogs.Access{At: time.Date(2026, 11, 29, 10, 0, 0, 123456000, time.UTC), Client: "203.0.113.7", Method: "GET", Host: siteName, URI: uri, Proto: "HTTP/2.0", Status: 200, Size: 512, Duration: 0.012}
}

func state(m *Manager, id string) State {
	for _, s := range m.States(siteID) {
		if s.ID == id {
			return s
		}
	}
	return State{}
}

// testCA makes a CA and a certificate for 127.0.0.1.
func testCA(t *testing.T) (*x509.CertPool, tls.Certificate) {
	t.Helper()
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	tmpl := &x509.Certificate{
		SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "test"}, NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(time.Hour),
		IPAddresses: []net.IP{net.ParseIP("127.0.0.1")}, IsCA: true, BasicConstraintsValid: true,
		KeyUsage: x509.KeyUsageCertSign | x509.KeyUsageDigitalSignature, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
	}
	der, err := x509.CreateCertificate(rand.Reader, tmpl, tmpl, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	cert, _ := x509.ParseCertificate(der)
	pool := x509.NewCertPool()
	pool.AddCert(cert)
	return pool, tls.Certificate{Certificate: [][]byte{der}, PrivateKey: key}
}

// syslogServer is a syslog server over TLS. It reads the messages with octet counting.
type syslogServer struct {
	addr     string
	mu       sync.Mutex
	messages []string
}

func newSyslogServer(t *testing.T) *syslogServer {
	t.Helper()
	pool, cert := testCA(t)
	local(t, pool)
	l, err := tls.Listen("tcp", "127.0.0.1:0", &tls.Config{Certificates: []tls.Certificate{cert}})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { l.Close() })
	s := &syslogServer{addr: l.Addr().String()}
	go func() {
		for {
			conn, err := l.Accept()
			if err != nil {
				return
			}
			go func() {
				defer conn.Close()
				br := bufio.NewReader(conn)
				for {
					n, err := br.ReadString(' ')
					if err != nil {
						return
					}
					size, err := strconv.Atoi(strings.TrimSpace(n))
					if err != nil {
						return
					}
					b := make([]byte, size)
					if _, err := io.ReadFull(br, b); err != nil {
						return
					}
					s.mu.Lock()
					s.messages = append(s.messages, string(b))
					s.mu.Unlock()
				}
			}()
		}
	}()
	return s
}

func (s *syslogServer) got() []string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return append([]string(nil), s.messages...)
}

func TestSyslogFrame(t *testing.T) {
	info := siteInfo{websiteID: siteID, websiteName: siteName, hostname: "web-1"}
	at := time.Date(2026, 11, 29, 10, 0, 0, 123456000, time.UTC)
	var out bytes.Buffer
	frame(&out, info, &Entry{At: at, Source: sitelogs.SourceError, Text: "PHP Fatal error: x"})
	msg := "<11>1 2026-11-29T10:00:00.123456Z web-1 shop.example.com - error - PHP Fatal error: x"
	if want := strconv.Itoa(len(msg)) + " " + msg; out.String() != want {
		t.Errorf("frame:\n got %q\nwant %q", out.String(), want)
	}
	out.Reset()
	a := access("/cart")
	frame(&out, info, &Entry{At: a.At, Source: sitelogs.SourceAccess, Access: &a})
	if !strings.Contains(out.String(), "<14>1 2026-11-29T10:00:00.123456Z web-1 shop.example.com - access - {\"at\":") || !strings.Contains(out.String(), `"uri":"/cart"`) {
		t.Errorf("an access entry: %q", out.String())
	}
	// A long name of a website gives its ID. A host name with a space loses the space.
	out.Reset()
	long := siteInfo{websiteID: siteID, websiteName: strings.Repeat("a", 49) + ".example.com", hostname: "web 1"}
	frame(&out, long, &Entry{At: at, Source: sitelogs.SourceOutput, Text: "ok"})
	if !strings.Contains(out.String(), " web1 "+siteID+" - output - ok") {
		t.Errorf("a long name: %q", out.String())
	}
}

func TestSyslogOverTLS(t *testing.T) {
	srv := newSyslogServer(t)
	m := manager(t)
	if err := m.Set(site(Forwarder{ID: fwdID, Kind: KindSyslog, URL: "syslog+tls://" + srv.addr, Sources: []string{"access", "output"}, Enabled: true})); err != nil {
		t.Fatal(err)
	}
	m.Access(siteID, access("/a"))
	m.Access(otherID, access("/other-website"))
	m.route(siteID, Entry{At: time.Now(), Source: sitelogs.SourceOutput, Text: "started"})
	m.route(siteID, Entry{At: time.Now(), Source: sitelogs.SourceError, Text: "not a source of the forwarder"})
	waitFor(t, "two messages", func() bool { return len(srv.got()) == 2 })
	got := srv.got()
	if !strings.Contains(got[0], " shop.example.com - access - ") || !strings.Contains(got[0], `"uri":"/a"`) {
		t.Errorf("first message: %q", got[0])
	}
	if !strings.HasPrefix(got[1], "<14>1 ") || !strings.HasSuffix(got[1], " shop.example.com - output - started") {
		t.Errorf("second message: %q", got[1])
	}
	waitFor(t, "the state", func() bool { return state(m, fwdID).Sent == 2 })
	if s := state(m, fwdID); s.LastError != "" || s.LastSentAt.IsZero() || s.Dropped != 0 {
		t.Errorf("state: %+v", s)
	}
	// The test entry goes on a connection of its own.
	if err := m.Test(context.Background(), siteID, siteName, Forwarder{ID: fwdID, Kind: KindSyslog, URL: "syslog+tls://" + srv.addr, Sources: []string{"error"}}); err != nil {
		t.Fatal(err)
	}
	waitFor(t, "the test entry", func() bool { return len(srv.got()) == 3 })
	if !strings.Contains(srv.got()[2], "Cloudfactory test entry") {
		t.Errorf("test entry: %q", srv.got()[2])
	}
}

func TestSyslogRefusesACertificateOfADifferentCA(t *testing.T) {
	srv := newSyslogServer(t)
	other, _ := testCA(t)
	testRoots = other
	m := manager(t)
	err := m.Test(context.Background(), siteID, siteName, Forwarder{ID: fwdID, Kind: KindSyslog, URL: "syslog+tls://" + srv.addr, Sources: []string{"access"}})
	if err == nil || !strings.Contains(err.Error(), "certificate") {
		t.Errorf("a certificate of a different CA: %v", err)
	}
}

// request is a request that a test server received.
type request struct {
	header http.Header
	body   string
}

func httpServer(t *testing.T, answer func(n int) int) (*httptest.Server, func() []request) {
	t.Helper()
	var mu sync.Mutex
	var got []request
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		mu.Lock()
		got = append(got, request{header: r.Header.Clone(), body: string(b)})
		n := len(got)
		mu.Unlock()
		status := answer(n)
		if status == http.StatusFound {
			w.Header().Set("Location", "https://example.com/elsewhere")
		}
		w.WriteHeader(status)
		if status >= 400 {
			// A server that repeats the credential in its answer.
			_, _ = io.WriteString(w, "token "+r.Header.Get("Authorization")+" is not valid")
		}
	}))
	t.Cleanup(srv.Close)
	pool := x509.NewCertPool()
	pool.AddCert(srv.Certificate())
	local(t, pool)
	return srv, func() []request {
		mu.Lock()
		defer mu.Unlock()
		return append([]request(nil), got...)
	}
}

func TestLokiPush(t *testing.T) {
	srv, got := httpServer(t, func(int) int { return http.StatusNoContent })
	m := manager(t)
	f := Forwarder{ID: fwdID, Kind: KindLoki, URL: srv.URL + "/loki/api/v1/push", Sources: []string{"access", "error"}, Enabled: true,
		Credentials: Credentials{Username: "123456", Password: "glc_secret", Tenant: "team-a"}}
	if err := m.Set(site(f)); err != nil {
		t.Fatal(err)
	}
	m.route(siteID, Entry{At: time.Unix(1700000001, 5), Source: sitelogs.SourceError, Text: "second"})
	m.Access(siteID, access("/first"))
	waitFor(t, "a push", func() bool { return len(got()) == 1 })
	r := got()[0]
	if user, pass, _ := (&http.Request{Header: r.header}).BasicAuth(); user != "123456" || pass != "glc_secret" {
		t.Errorf("basic authentication: %q %q", user, pass)
	}
	if r.header.Get("X-Scope-OrgID") != "team-a" || r.header.Get("Content-Type") != "application/json" {
		t.Errorf("headers: %v", r.header)
	}
	var body struct {
		Streams []struct {
			Stream map[string]string `json:"stream"`
			Values [][2]string       `json:"values"`
		} `json:"streams"`
	}
	if err := json.Unmarshal([]byte(r.body), &body); err != nil {
		t.Fatal(err)
	}
	if len(body.Streams) != 2 {
		t.Fatalf("streams: %s", r.body)
	}
	// The oldest entry comes first.
	if s := body.Streams[0]; s.Stream["source"] != "error" || s.Stream["website"] != siteName || s.Stream["server"] != "web-1" || s.Values[0][0] != "1700000001000000005" || s.Values[0][1] != "second" {
		t.Errorf("first stream: %+v", s)
	}
	if s := body.Streams[1]; s.Stream["source"] != "access" || !strings.Contains(s.Values[0][1], `"uri":"/first"`) {
		t.Errorf("second stream: %+v", s)
	}

	// A token is a bearer token.
	f.Credentials = Credentials{Token: "glc_token"}
	if err := m.Set(site(f)); err != nil {
		t.Fatal(err)
	}
	m.Access(siteID, access("/b"))
	waitFor(t, "a second push", func() bool { return len(got()) == 2 })
	if h := got()[1].header; h.Get("Authorization") != "Bearer glc_token" || h.Get("X-Scope-OrgID") != "" {
		t.Errorf("bearer token: %v", h)
	}
}

func TestHTTPIntake(t *testing.T) {
	srv, got := httpServer(t, func(int) int { return http.StatusOK })
	m := manager(t)
	f := Forwarder{ID: fwdID, Kind: KindHTTP, URL: srv.URL + "/v1/datasets/web/ingest?timestamp-field=at", Sources: []string{"access", "output"}, Enabled: true,
		Credentials: Credentials{HeaderName: "Authorization", HeaderValue: "Bearer xaat-1"}}
	if err := m.Set(site(f)); err != nil {
		t.Fatal(err)
	}
	m.Access(siteID, access("/a"))
	m.route(siteID, Entry{At: time.Date(2026, 11, 29, 10, 0, 1, 0, time.UTC), Source: sitelogs.SourceOutput, Text: "hello"})
	waitFor(t, "a request", func() bool { return len(got()) > 0 })
	waitFor(t, "two entries", func() bool { return state(m, fwdID).Sent == 2 })
	var lines []map[string]any
	for _, r := range got() {
		if r.header.Get("Authorization") != "Bearer xaat-1" || r.header.Get("Content-Type") != "application/x-ndjson" {
			t.Errorf("headers: %v", r.header)
		}
		for _, l := range strings.Split(strings.TrimSpace(r.body), "\n") {
			var v map[string]any
			if err := json.Unmarshal([]byte(l), &v); err != nil {
				t.Fatalf("%q: %v", l, err)
			}
			lines = append(lines, v)
		}
	}
	if len(lines) != 2 {
		t.Fatalf("lines: %v", lines)
	}
	if a := lines[0]; a["source"] != "access" || a["uri"] != "/a" || a["status"] != float64(200) || a["website"] != siteName || a["websiteId"] != siteID || a["server"] != "web-1" || a["at"] != "2026-11-29T10:00:00.123456Z" {
		t.Errorf("access line: %v", a)
	}
	if o := lines[1]; o["source"] != "output" || o["text"] != "hello" || o["uri"] != nil {
		t.Errorf("output line: %v", o)
	}
}

func TestHTTPDoesNotFollowARedirect(t *testing.T) {
	srv, got := httpServer(t, func(int) int { return http.StatusFound })
	m := manager(t)
	err := m.Test(context.Background(), siteID, siteName, Forwarder{ID: fwdID, Kind: KindHTTP, URL: srv.URL + "/ingest", Sources: []string{"access"},
		Credentials: Credentials{HeaderName: "Authorization", HeaderValue: "Bearer xaat-1"}})
	if err == nil || !strings.Contains(err.Error(), "status 302") {
		t.Errorf("a redirect: %v", err)
	}
	if len(got()) != 1 {
		t.Errorf("requests: %d", len(got()))
	}
}

func TestBatches(t *testing.T) {
	srv, got := httpServer(t, func(int) int { return http.StatusOK })
	m := manager(t)
	if err := m.Set(site(Forwarder{ID: fwdID, Kind: KindHTTP, URL: srv.URL + "/ingest", Sources: []string{"access"}, Enabled: true})); err != nil {
		t.Fatal(err)
	}
	for i := range 7 {
		m.Access(siteID, access("/"+strconv.Itoa(i)))
	}
	waitFor(t, "7 entries", func() bool { return state(m, fwdID).Sent == 7 })
	// Batches of at most 3 entries (fast.batchEntries), the last after batchWait.
	var sizes []int
	for _, r := range got() {
		sizes = append(sizes, strings.Count(r.body, "\n"))
	}
	if len(sizes) != 3 || sizes[0] != 3 || sizes[1] != 3 || sizes[2] != 1 {
		t.Errorf("batches: %v", sizes)
	}
}

func TestBackoffAndTheLastError(t *testing.T) {
	var times []time.Time
	var mu sync.Mutex
	srv, got := httpServer(t, func(n int) int {
		mu.Lock()
		times = append(times, time.Now())
		mu.Unlock()
		if n <= 3 {
			return http.StatusServiceUnavailable
		}
		return http.StatusOK
	})
	m := manager(t)
	if err := m.Set(site(Forwarder{ID: fwdID, Kind: KindHTTP, URL: srv.URL + "/ingest", Sources: []string{"access"}, Enabled: true,
		Credentials: Credentials{HeaderName: "Authorization", HeaderValue: "Bearer secret-token"}})); err != nil {
		t.Fatal(err)
	}
	m.Access(siteID, access("/a"))
	waitFor(t, "a failure", func() bool { return state(m, fwdID).LastError != "" })
	if s := state(m, fwdID).LastError; !strings.Contains(s, "status 503") || strings.Contains(s, "secret-token") {
		t.Errorf("last error: %q", s)
	}
	waitFor(t, "the entry after the failures", func() bool { return state(m, fwdID).Sent == 1 })
	if s := state(m, fwdID); s.LastError != "" || s.Dropped != 0 {
		t.Errorf("state after the success: %+v", s)
	}
	// The same batch, four times: the waits are 10, 20 and 40 ms.
	if len(got()) != 4 {
		t.Fatalf("requests: %d", len(got()))
	}
	mu.Lock()
	defer mu.Unlock()
	for i, want := range []time.Duration{10, 20, 40} {
		if d := times[i+1].Sub(times[i]); d < want*time.Millisecond {
			t.Errorf("wait %d: %v, want at least %v ms", i, d, want)
		}
	}
}

func TestARefusedBatchGoes(t *testing.T) {
	srv, got := httpServer(t, func(n int) int {
		if n == 1 {
			return http.StatusUnauthorized
		}
		return http.StatusOK
	})
	m := manager(t)
	if err := m.Set(site(Forwarder{ID: fwdID, Kind: KindHTTP, URL: srv.URL + "/ingest", Sources: []string{"access"}, Enabled: true,
		Credentials: Credentials{HeaderName: "Authorization", HeaderValue: "Bearer secret-token"}})); err != nil {
		t.Fatal(err)
	}
	m.Access(siteID, access("/a"))
	waitFor(t, "the refusal", func() bool { return state(m, fwdID).Dropped == 1 })
	if s := state(m, fwdID).LastError; !strings.Contains(s, "status 401") || strings.Contains(s, "secret-token") || !strings.Contains(s, "***") {
		t.Errorf("last error: %q", s)
	}
	m.Access(siteID, access("/b"))
	waitFor(t, "the next entry", func() bool { return state(m, fwdID).Sent == 1 })
	if len(got()) != 2 || !strings.Contains(got()[1].body, `"uri":"/b"`) {
		t.Errorf("requests: %v", got())
	}
}

func TestAFullQueueDropsEntriesAndNeverWaits(t *testing.T) {
	release := make(chan struct{})
	var once sync.Once
	srv, _ := httpServer(t, func(int) int {
		<-release
		return http.StatusOK
	})
	t.Cleanup(func() { once.Do(func() { close(release) }) })
	m := manager(t)
	if err := m.Set(site(Forwarder{ID: fwdID, Kind: KindHTTP, URL: srv.URL + "/ingest", Sources: []string{"access"}, Enabled: true})); err != nil {
		t.Fatal(err)
	}
	// The receiver of the access log calls the tap for each entry. The destination does not
	// answer, so the queue gets full, and the tap drops entries with no wait.
	receiver := &sitelogs.Receiver{Store: &sitelogs.Store{Dir: t.TempDir()}, Taps: []func(string, sitelogs.Access){m.Access}}
	line := `{"ts":1700000000.5,"cf_website":"` + siteID + `","status":200,"request":{"method":"GET","host":"shop.example.com","uri":"/x"}}`
	start := time.Now()
	const total = 1000
	for range total {
		receiver.Receive([]byte(line))
	}
	if d := time.Since(start); d > 2*time.Second {
		t.Errorf("the receiver waited %v", d)
	}
	waitFor(t, "dropped entries", func() bool { return state(m, fwdID).Dropped > 0 })
	once.Do(func() { close(release) })
	// Each entry is sent or dropped: the queue (50) and the first batch (3) are all that is not dropped.
	waitFor(t, "the queue", func() bool {
		s := state(m, fwdID)
		return s.Sent+s.Dropped == total
	})
	if s := state(m, fwdID); s.Sent > int64(fast.queue+fast.batchEntries) || s.Sent == 0 {
		t.Errorf("state: %+v", s)
	}
}

func TestTheQueuesHaveALimitOfBytes(t *testing.T) {
	release := make(chan struct{})
	var once sync.Once
	srv, _ := httpServer(t, func(int) int {
		<-release
		return http.StatusOK
	})
	t.Cleanup(func() { once.Do(func() { close(release) }) })
	m := &Manager{Dir: filepath.Join(t.TempDir(), "logship"), Hostname: "web-1", opts: fast}
	m.opts.queue, m.opts.queueBytes, m.opts.totalBytes = 1000, 64<<10, 96<<10
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() {
		m.Run(ctx)
		close(done)
	}()
	t.Cleanup(func() {
		cancel()
		<-done
	})
	waitFor(t, "the start of the manager", func() bool {
		m.mu.Lock()
		defer m.mu.Unlock()
		return m.ctx != nil
	})
	fwd := func(id string) Forwarder {
		return Forwarder{ID: id, Kind: KindHTTP, URL: srv.URL + "/ingest", Sources: []string{"access"}, Enabled: true}
	}
	if err := m.Set(site(fwd(fwdID), fwd(otherID))); err != nil {
		t.Fatal(err)
	}
	// Large entries: the limit of bytes applies long before the limit of 1000 entries.
	big := access("/" + strings.Repeat("a", 2000))
	big.UserAgent, big.Referer = strings.Repeat("u", 500), "https://example.com/"+strings.Repeat("r", 980)
	const total = 200
	for range total {
		m.Access(siteID, big)
	}
	if q := m.queued.Load(); q > m.opts.totalBytes || q == 0 {
		t.Errorf("bytes of all queues: %d, limit %d", q, m.opts.totalBytes)
	}
	m.mu.Lock()
	for id, sh := range m.sites[siteID].shippers {
		if b := sh.bytes.Load(); b > m.opts.queueBytes {
			t.Errorf("%s: bytes %d, limit %d", id, b, m.opts.queueBytes)
		}
		if sh.dropped.Load() == 0 {
			t.Errorf("%s: no entry dropped", id)
		}
	}
	m.mu.Unlock()
	// A forwarder that stops gives back the bytes of its queue and of its batch.
	if err := m.Set(site(fwd(fwdID))); err != nil {
		t.Fatal(err)
	}
	waitFor(t, "the bytes of the stopped forwarder", func() bool {
		m.mu.Lock()
		defer m.mu.Unlock()
		return m.queued.Load() == m.sites[siteID].shippers[fwdID].bytes.Load()
	})
	// Each entry is sent or dropped, and then the queues are empty.
	once.Do(func() { close(release) })
	waitFor(t, "the queue", func() bool {
		s := state(m, fwdID)
		return s.Sent+s.Dropped == total && m.queued.Load() == 0
	})
	if err := m.Set(site()); err != nil {
		t.Fatal(err)
	}
	if q := m.queued.Load(); q != 0 {
		t.Errorf("bytes after the removal: %d", q)
	}
}

func TestAnErrorTextHasNoLocalAddress(t *testing.T) {
	// A destination that resets the connection after the first byte.
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	go func() {
		if c, err := ln.Accept(); err == nil {
			c.Read(make([]byte, 1))
			c.(*net.TCPConn).SetLinger(0)
			c.Close()
		}
	}()
	conn, err := net.Dial("tcp", ln.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	if _, err := conn.Write([]byte("x")); err != nil {
		t.Fatal(err)
	}
	conn.SetReadDeadline(time.Now().Add(5 * time.Second))
	_, reset := conn.Read(make([]byte, 1))
	var oe *net.OpError
	if !errors.As(reset, &oe) || oe.Source == nil {
		t.Fatalf("the read after a reset: %v", reset)
	}
	local := conn.LocalAddr().String()
	wrapped := fmt.Errorf("send the batch: %w", reset)
	v6 := errors.New("read tcp [fd00::5%eth0]:40000->[2001:4860::1]:443: read: connection reset by peer")
	for _, err := range []error{reset, wrapped, v6} {
		text := errorText(err, nil)
		if strings.Contains(text, local) || strings.Contains(text, "fd00::5") || strings.Contains(text, "->") || !strings.Contains(text, "connection reset by peer") {
			t.Errorf("%v: %q", err, text)
		}
	}
	if text := errorText(wrapped, nil); !strings.HasPrefix(text, "send the batch: read tcp "+ln.Addr().String()+": ") {
		t.Errorf("the address of the destination is not in %q", text)
	}
}

func TestTheAgentDialsOnlyPublicAddresses(t *testing.T) {
	ctx := context.Background()
	for _, host := range []string{"127.0.0.1", "10.1.2.3", "192.168.1.1", "169.254.169.254", "169.254.77.1", "::1", "fe80::1", "fd00::1", "::ffff:127.0.0.1", "[::ffff:10.0.0.1]", "100.64.0.1", "0.0.0.0", "localhost"} {
		conn, err := dialPublic(ctx, host, "443")
		if err == nil {
			conn.Close()
			t.Errorf("%s: connected", host)
			continue
		}
		if !strings.Contains(err.Error(), "not a public address") {
			t.Errorf("%s: %v", host, err)
		}
	}
	// A forwarder with an IP address that is not public is not valid.
	for _, u := range []string{"https://10.0.0.1/ingest", "https://[::ffff:127.0.0.1]/ingest", "https://169.254.169.254/latest"} {
		f := Forwarder{ID: fwdID, Kind: KindHTTP, URL: u, Sources: []string{"access"}}
		if err := f.Check(); err == nil {
			t.Errorf("accepted %s", u)
		}
	}
	// The test of a forwarder to a host name with a loopback address fails, and gives no
	// credential in its error.
	m := &Manager{Hostname: "web-1"}
	err := m.Test(ctx, siteID, siteName, Forwarder{ID: fwdID, Kind: KindLoki, URL: "https://localhost.localdomain.example/loki/api/v1/push", Sources: []string{"access"}, Credentials: Credentials{Token: "tkn"}})
	if err == nil || strings.Contains(err.Error(), "tkn") {
		t.Errorf("a host that does not resolve: %v", err)
	}
}

func TestTheConfigurationFile(t *testing.T) {
	srv, _ := httpServer(t, func(int) int { return http.StatusOK })
	dir := filepath.Join(t.TempDir(), "logship")
	f := Forwarder{ID: fwdID, Kind: KindHTTP, URL: srv.URL + "/ingest", Sources: []string{"access"}, Enabled: true, Credentials: Credentials{HeaderName: "X-Key", HeaderValue: "secret"}}
	// Set before the start: the manager reads the file when it starts.
	early := &Manager{Dir: dir, opts: fast}
	if err := early.Set(site(f)); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(dir, siteID+".json")
	fi, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	if fi.Mode().Perm() != 0o600 {
		t.Errorf("mode of the file: %o", fi.Mode().Perm())
	}
	if di, _ := os.Stat(dir); di.Mode().Perm() != 0o700 {
		t.Errorf("mode of the directory: %o", di.Mode().Perm())
	}
	var saved Site
	b, _ := os.ReadFile(path)
	if err := json.Unmarshal(b, &saved); err != nil || saved.Forwarders[0].Credentials.HeaderValue != "secret" || saved.UnixUser != "acme_x7k2" {
		t.Errorf("file: %s %v", b, err)
	}
	// The write is a rename of a new file: no other file stays.
	entries, _ := os.ReadDir(dir)
	if len(entries) != 1 {
		t.Errorf("files: %v", entries)
	}
	// A file that is not valid does not stop the other files.
	_ = os.WriteFile(filepath.Join(dir, otherID+".json"), []byte(`{"websiteId":"`+otherID+`","forwarders":[{"kind":"ftp"}]}`), 0o600)
	_ = os.WriteFile(filepath.Join(dir, "notes.txt"), []byte("x"), 0o600)

	m := &Manager{Dir: dir, opts: fast}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() {
		m.Run(ctx)
		close(done)
	}()
	waitFor(t, "the forwarder from the file", func() bool { return len(m.States(siteID)) == 1 })
	if len(m.States(otherID)) != 0 {
		t.Error("the file that is not valid started a forwarder")
	}
	m.Access(siteID, access("/a"))
	waitFor(t, "an entry", func() bool { return state(m, fwdID).Sent == 1 })

	// An empty list removes the file and stops the forwarder.
	if err := m.Set(site()); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(path); !os.IsNotExist(err) {
		t.Errorf("the file is there: %v", err)
	}
	if len(m.States(siteID)) != 0 {
		t.Error("the forwarder still sends")
	}
	// Remove removes the file of a website.
	if err := m.Set(site(f)); err != nil {
		t.Fatal(err)
	}
	if err := m.Remove(siteID); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(path); !os.IsNotExist(err) {
		t.Errorf("the file is there after Remove: %v", err)
	}
	cancel()
	<-done
}

func TestTheValuesOfAForwarder(t *testing.T) {
	ok := Forwarder{ID: fwdID, Kind: KindLoki, URL: "https://logs-prod-012.grafana.net/loki/api/v1/push", Sources: []string{"access", "error"}, Enabled: true,
		Credentials: Credentials{Username: "123456", Password: "glc_x"}}
	if s := site(ok); s.Check() != nil {
		t.Fatal(s.Check())
	}
	change := func(fn func(*Site)) Site {
		s := site(ok)
		s.Forwarders = []Forwarder{ok}
		s.Forwarders[0].Sources = append([]string(nil), ok.Sources...)
		fn(&s)
		return s
	}
	f0 := func(fn func(*Forwarder)) func(*Site) { return func(s *Site) { fn(&s.Forwarders[0]) } }
	for name, s := range map[string]Site{
		"kind":                 change(f0(func(f *Forwarder) { f.Kind = "datadog" })),
		"url of another kind":  change(f0(func(f *Forwarder) { f.URL = "syslog+tls://logs.example.com:6514" })),
		"http url":             change(f0(func(f *Forwarder) { f.URL = "http://loki.example.com/loki/api/v1/push" })),
		"user info":            change(f0(func(f *Forwarder) { f.URL = "https://a:b@loki.example.com/loki/api/v1/push" })),
		"no source":            change(f0(func(f *Forwarder) { f.Sources = nil })),
		"unknown source":       change(f0(func(f *Forwarder) { f.Sources = []string{"debug"} })),
		"same source twice":    change(f0(func(f *Forwarder) { f.Sources = []string{"access", "access"} })),
		"user, no password":    change(f0(func(f *Forwarder) { f.Credentials.Password = "" })),
		"user and token":       change(f0(func(f *Forwarder) { f.Credentials.Token = "x" })),
		"header on loki":       change(f0(func(f *Forwarder) { f.Credentials.HeaderName = "X-Key" })),
		"secret with newline":  change(f0(func(f *Forwarder) { f.Credentials.Password = "a\nb" })),
		"tenant":               change(f0(func(f *Forwarder) { f.Credentials.Tenant = "a b" })),
		"bad id":               change(f0(func(f *Forwarder) { f.ID = "../x" })),
		"two with the same ID": change(func(s *Site) { s.Forwarders = append(s.Forwarders, s.Forwarders[0]) }),
		"too many":             change(func(s *Site) { s.Forwarders = make([]Forwarder, validate.MaxLogForwarders+1) }),
		"website name":         change(func(s *Site) { s.WebsiteName = "Shop Example" }),
		"unix user":            change(func(s *Site) { s.UnixUser = "root" }),
		"syslog credentials": change(func(s *Site) {
			s.Forwarders[0] = Forwarder{ID: fwdID, Kind: KindSyslog, URL: "syslog+tls://logs.example.com:6514", Sources: []string{"access"}, Credentials: Credentials{Token: "x"}}
		}),
		"http header with no value": change(func(s *Site) {
			s.Forwarders[0] = Forwarder{ID: fwdID, Kind: KindHTTP, URL: "https://logs.example.com/ingest", Sources: []string{"access"}, Credentials: Credentials{HeaderName: "X-Key"}}
		}),
		"http header host": change(func(s *Site) {
			s.Forwarders[0] = Forwarder{ID: fwdID, Kind: KindHTTP, URL: "https://logs.example.com/ingest", Sources: []string{"access"}, Credentials: Credentials{HeaderName: "Host", HeaderValue: "x"}}
		}),
		"http with a password": change(func(s *Site) {
			s.Forwarders[0] = Forwarder{ID: fwdID, Kind: KindHTTP, URL: "https://logs.example.com/ingest", Sources: []string{"access"}, Credentials: Credentials{Username: "a", Password: "b"}}
		}),
	} {
		if err := s.Check(); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func TestTheLinesOfTheReaderOfTheContainers(t *testing.T) {
	srv, got := httpServer(t, func(int) int { return http.StatusOK })
	var starts atomic.Int32
	m := &Manager{Dir: filepath.Join(t.TempDir(), "logship"), Hostname: "web-1", opts: fast}
	m.Follow = func(ctx context.Context, unixUser string, out io.Writer) error {
		if unixUser != "acme_x7k2" {
			t.Errorf("user: %s", unixUser)
		}
		if starts.Add(1) == 1 {
			// The lines come in parts. A line that is not valid, a source that is not of the
			// containers and a long line go.
			for _, part := range []string{
				`{"at":"2026-11-29T10:00:00Z","source":"output","te`, `xt":"one"}` + "\n",
				"not json\n",
				`{"at":"2026-11-29T10:00:01Z","source":"access","text":"x"}` + "\n",
				`{"source":"output","text":"` + strings.Repeat("a", maxFollowedLine) + `"}` + "\n",
				`{"at":"2026-11-29T10:00:02Z","source":"error","text":"two\u0007"}` + "\n",
			} {
				_, _ = io.WriteString(out, part)
			}
			// The reader ends: the manager starts it again.
			return io.ErrUnexpectedEOF
		}
		_, _ = io.WriteString(out, `{"at":"2026-11-29T10:00:03Z","source":"output","text":"three"}`+"\n")
		<-ctx.Done()
		return nil
	}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() {
		m.Run(ctx)
		close(done)
	}()
	defer func() {
		cancel()
		<-done
	}()
	waitFor(t, "the start", func() bool {
		m.mu.Lock()
		defer m.mu.Unlock()
		return m.ctx != nil
	})
	if err := m.Set(site(Forwarder{ID: fwdID, Kind: KindHTTP, URL: srv.URL + "/ingest", Sources: []string{"output", "error"}, Enabled: true})); err != nil {
		t.Fatal(err)
	}
	waitFor(t, "three lines", func() bool { return state(m, fwdID).Sent == 3 })
	var texts []string
	for _, r := range got() {
		for _, l := range strings.Split(strings.TrimSpace(r.body), "\n") {
			var v struct{ Source, Text string }
			_ = json.Unmarshal([]byte(l), &v)
			texts = append(texts, v.Source+":"+v.Text)
		}
	}
	if strings.Join(texts, ",") != "output:one,error:two\uFFFD,output:three" {
		t.Errorf("lines: %v", texts)
	}
	if starts.Load() != 2 {
		t.Errorf("starts: %d", starts.Load())
	}
	// A forwarder of the access log only does not read the log of the containers.
	if err := m.Set(site(Forwarder{ID: fwdID, Kind: KindHTTP, URL: srv.URL + "/ingest", Sources: []string{"access"}, Enabled: true})); err != nil {
		t.Fatal(err)
	}
	m.mu.Lock()
	following := m.sites[siteID].follow != nil
	m.mu.Unlock()
	if following {
		t.Error("the reader still runs")
	}
	// A forwarder that is off sends nothing.
	if err := m.Set(site(Forwarder{ID: fwdID, Kind: KindHTTP, URL: srv.URL + "/ingest", Sources: []string{"access"}})); err != nil {
		t.Fatal(err)
	}
	if len(m.States(siteID)) != 0 {
		t.Error("a forwarder that is off has a state")
	}
}
