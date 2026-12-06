package visitorstats

import (
	"bytes"
	"compress/gzip"
	"context"
	"crypto/rand"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"
)

func testdata(t *testing.T, name string) []byte {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("testdata", name))
	if err != nil {
		t.Fatal(err)
	}
	return b
}

func gzipped(t *testing.T, b []byte) []byte {
	t.Helper()
	var out bytes.Buffer
	w := gzip.NewWriter(&out)
	if _, err := w.Write(b); err != nil {
		t.Fatal(err)
	}
	if err := w.Close(); err != nil {
		t.Fatal(err)
	}
	return out.Bytes()
}

// dbip is a fake download server of DB-IP. It gives the file of each month in files, and the
// status 404 for the other months.
type dbip struct {
	mu       sync.Mutex
	files    map[string][]byte
	requests []string
}

func (d *dbip) serve(t *testing.T) *httptest.Server {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		d.mu.Lock()
		defer d.mu.Unlock()
		d.requests = append(d.requests, r.URL.Path)
		b, ok := d.files[r.URL.Path]
		if !ok {
			http.NotFound(w, r)
			return
		}
		w.Write(b)
	}))
	t.Cleanup(srv.Close)
	return srv
}

func (d *dbip) set(month string, b []byte) {
	d.mu.Lock()
	defer d.mu.Unlock()
	if d.files == nil {
		d.files = map[string][]byte{}
	}
	d.files["/free/dbip-country-lite-"+month+".mmdb.gz"] = b
}

func (d *dbip) count() int {
	d.mu.Lock()
	defer d.mu.Unlock()
	return len(d.requests)
}

func newGeo(t *testing.T, srv *httptest.Server, c *clock) *Geo {
	return &Geo{Dir: filepath.Join(t.TempDir(), "geoip"), BaseURL: srv.URL + "/free/", Client: srv.Client(), Now: c.now}
}

func TestTheCountryOfAnAddressFromALocalFile(t *testing.T) {
	g := &Geo{Source: filepath.Join("testdata", "country.mmdb")}
	if err := g.Load(); err != nil {
		t.Fatal(err)
	}
	if g.Database() != "DBIP-Country-Lite" {
		t.Errorf("the database: %q", g.Database())
	}
	for addr, want := range map[string]string{"8.8.8.8": "US", "81.2.69.160": "GB", "2a02:8100::1": "DE", "185.0.0.1": "ZZ", "1.1.1.1": "", "::ffff:8.8.8.8": "US"} {
		if got := g.Country(netip.MustParseAddr(addr).Unmap()); got != want {
			t.Errorf("%s: %q, want %q", addr, got, want)
		}
	}
	// The aggregator gives "unknown" for no country and for "ZZ".
	a := &Aggregator{Country: g.Country}
	for addr, want := range map[string]string{"81.2.69.160": "GB", "185.0.0.1": UnknownCountry, "1.1.1.1": UnknownCountry, "not an address": UnknownCountry} {
		if got := a.country(addr); got != want {
			t.Errorf("the aggregator: %s: %q, want %q", addr, got, want)
		}
	}
	// No database: no country.
	if got := (&Geo{Source: GeoOff}).Country(netip.MustParseAddr("8.8.8.8")); got != "" {
		t.Errorf("no database: %q", got)
	}
}

func TestACorruptOrWrongDatabaseIsRefused(t *testing.T) {
	dir := t.TempDir()
	random := make([]byte, 4096)
	rand.Read(random)
	country := testdata(t, "country.mmdb")
	for name, b := range map[string][]byte{
		"random.mmdb":    random,
		"empty.mmdb":     {},
		"truncated.mmdb": country[:len(country)/2],
		"asn.mmdb":       testdata(t, "asn.mmdb"),
	} {
		path := filepath.Join(dir, name)
		if err := os.WriteFile(path, b, 0o600); err != nil {
			t.Fatal(err)
		}
		g := &Geo{Source: path}
		if err := g.Load(); err == nil {
			t.Errorf("%s: no error", name)
		} else if name == "asn.mmdb" && !strings.Contains(err.Error(), "not a database of countries") {
			t.Errorf("%s: %v", name, err)
		}
		if g.Database() != "" {
			t.Errorf("%s: the agent uses the database", name)
		}
	}
	// A database that gives no country for the test address.
	probe := probeAddr
	probeAddr = netip.MustParseAddr("1.1.1.1")
	defer func() { probeAddr = probe }()
	if err := (&Geo{Source: filepath.Join("testdata", "country.mmdb")}).Load(); err == nil || !strings.Contains(err.Error(), "no country for 1.1.1.1") {
		t.Errorf("no country for the test address: %v", err)
	}
}

func TestTheAgentDownloadsTheDatabaseOfTheMonth(t *testing.T) {
	d := &dbip{}
	d.set("2026-12", gzipped(t, testdata(t, "country.mmdb")))
	srv := d.serve(t)
	c := &clock{}
	c.set("2026-12-06T10:00:00Z")
	g := newGeo(t, srv, c)
	wanted := false
	ctx := context.Background()

	// No website has statistics on: no download.
	g.refresh(ctx, func() bool { return wanted })
	if d.count() != 0 || g.Database() != "" {
		t.Fatalf("a download with no website: %v", d.requests)
	}
	wanted = true
	g.refresh(ctx, func() bool { return wanted })
	if g.Database() != "DBIP-Country-Lite" || g.Country(netip.MustParseAddr("8.8.8.8")) != "US" {
		t.Fatalf("after the download: %q", g.Database())
	}
	if m := mode(t, filepath.Join(g.Dir, geoFile)); m != 0o600 {
		t.Errorf("the database has the mode %o", m)
	}
	// The agent has the database of the month: no other download.
	c.set("2026-12-20T10:00:00Z")
	g.refresh(ctx, func() bool { return wanted })
	if d.count() != 1 {
		t.Errorf("requests: %v", d.requests)
	}
	// A start of the agent opens the file and knows its month.
	g2 := newGeo(t, srv, c)
	g2.Dir = g.Dir
	if err := g2.Load(); err != nil {
		t.Fatal(err)
	}
	g2.refresh(ctx, func() bool { return true })
	if d.count() != 1 || g2.Database() != "DBIP-Country-Lite" {
		t.Errorf("after a start: %v %q", d.requests, g2.Database())
	}
}

func TestTheAgentUsesThePreviousMonthAndTriesAgainTheNextDay(t *testing.T) {
	d := &dbip{}
	d.set("2026-11", gzipped(t, testdata(t, "country.mmdb")))
	srv := d.serve(t)
	c := &clock{}
	c.set("2027-01-01T00:30:00Z")
	g := newGeo(t, srv, c)
	ctx := context.Background()
	yes := func() bool { return true }

	// January and December are not available: no database.
	g.refresh(ctx, yes)
	if g.Database() != "" || d.count() != 2 {
		t.Fatalf("requests: %v", d.requests)
	}
	// The agent tries again after one day only.
	c.set("2027-01-01T20:00:00Z")
	g.refresh(ctx, yes)
	if d.count() != 2 {
		t.Errorf("a download on the same day: %v", d.requests)
	}
	d.set("2026-12", gzipped(t, testdata(t, "country.mmdb")))
	c.set("2027-01-02T01:00:00Z")
	g.refresh(ctx, yes)
	if g.Database() == "" || g.month != "2026-12" || d.count() != 4 {
		t.Fatalf("the previous month: %q %v", g.month, d.requests)
	}
	// The next day: January is still not available, and the agent keeps December with no
	// download of December again.
	c.set("2027-01-03T02:00:00Z")
	g.refresh(ctx, yes)
	if d.count() != 5 || d.requests[4] != "/free/dbip-country-lite-2027-01.mmdb.gz" {
		t.Errorf("requests: %v", d.requests)
	}
	// A bad file of January: the agent keeps December.
	d.set("2027-01", gzipped(t, testdata(t, "asn.mmdb")))
	c.set("2027-01-04T02:00:00Z")
	g.refresh(ctx, yes)
	if g.month != "2026-12" || g.Country(netip.MustParseAddr("81.2.69.160")) != "GB" {
		t.Errorf("the agent lost the database: %q", g.month)
	}
	if b, _ := os.ReadFile(filepath.Join(g.Dir, geoState)); string(b) != `{"month":"2026-12"}` {
		t.Errorf("the state: %s", b)
	}
	d.set("2027-01", gzipped(t, testdata(t, "country.mmdb")))
	c.set("2027-01-05T02:00:00Z")
	g.refresh(ctx, yes)
	if g.month != "2027-01" {
		t.Errorf("the month: %q", g.month)
	}
	// No temporary file stays.
	entries, _ := os.ReadDir(g.Dir)
	var names []string
	for _, e := range entries {
		names = append(names, e.Name())
	}
	if strings.Join(names, ",") != geoState+","+geoFile {
		t.Errorf("the files: %v", names)
	}
}

func TestADownloadThatIsNotValidIsRefused(t *testing.T) {
	d := &dbip{}
	srv := d.serve(t)
	c := &clock{}
	c.set("2026-12-06T10:00:00Z")
	ctx := context.Background()
	random := make([]byte, 64<<10)
	rand.Read(random)
	big := make([]byte, 64<<10)
	oldCompressed, oldExtracted := maxCompressed, maxExtracted
	defer func() { maxCompressed, maxExtracted = oldCompressed, oldExtracted }()
	maxCompressed, maxExtracted = 16<<10, 32<<10
	for name, b := range map[string][]byte{
		"not gzip":            []byte("<html>Not found</html>"),
		"corrupt":             gzipped(t, []byte("this is not a MaxMind DB file")),
		"wrong type":          gzipped(t, testdata(t, "asn.mmdb")),
		"too large":           gzipped(t, random),
		"too large extracted": gzipped(t, big),
	} {
		d.set("2026-12", b)
		d.set("2026-11", b)
		g := newGeo(t, srv, c)
		err := g.Update(ctx)
		if err == nil {
			t.Errorf("%s: no error", name)
			continue
		}
		if strings.HasPrefix(name, "too large") && !strings.Contains(err.Error(), "larger than") {
			t.Errorf("%s: %v", name, err)
		}
		if g.Database() != "" {
			t.Errorf("%s: the agent uses the file", name)
		}
		if _, err := os.Stat(filepath.Join(g.Dir, geoFile)); !os.IsNotExist(err) {
			t.Errorf("%s: the file is there", name)
		}
	}
}

func TestALocalFileOpensAgainWhenItChanges(t *testing.T) {
	path := filepath.Join(t.TempDir(), "GeoLite2-Country.mmdb")
	if err := os.WriteFile(path, testdata(t, "country.mmdb"), 0o600); err != nil {
		t.Fatal(err)
	}
	g := &Geo{Source: path}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() {
		g.Run(ctx, func() bool { return true })
		close(done)
	}()
	deadline := time.Now().Add(5 * time.Second)
	for g.Database() == "" && time.Now().Before(deadline) {
		time.Sleep(10 * time.Millisecond)
	}
	if g.Database() != "DBIP-Country-Lite" {
		t.Fatalf("the database: %q", g.Database())
	}
	// A bad new file: the agent keeps the old database.
	replace := func(name string, at time.Time) {
		if err := os.WriteFile(path, testdata(t, name), 0o600); err != nil {
			t.Fatal(err)
		}
		if err := os.Chtimes(path, at, at); err != nil {
			t.Fatal(err)
		}
		g.Wake()
	}
	replace("asn.mmdb", time.Now().Add(time.Hour))
	time.Sleep(200 * time.Millisecond)
	if g.Country(netip.MustParseAddr("8.8.8.8")) != "US" || g.Database() != "DBIP-Country-Lite" {
		t.Error("the agent lost the database")
	}
	// A good new file opens with no restart.
	db := testdata(t, "country.mmdb")
	renamed := bytes.Replace(db, []byte("DBIP-Country-Lite"), []byte("DBIP-Country-Test"), 1)
	if err := os.WriteFile(path, renamed, 0o600); err != nil {
		t.Fatal(err)
	}
	later := time.Now().Add(2 * time.Hour)
	os.Chtimes(path, later, later)
	g.Wake()
	deadline = time.Now().Add(5 * time.Second)
	for g.Database() != "DBIP-Country-Test" && time.Now().Before(deadline) {
		time.Sleep(10 * time.Millisecond)
	}
	if g.Database() != "DBIP-Country-Test" {
		t.Errorf("the new file did not open: %q", g.Database())
	}
	cancel()
	<-done
	if g.Database() != "" {
		t.Error("the database is open after the stop")
	}
}
