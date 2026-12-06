package visitorstats

import (
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"github.com/oschwald/maxminddb-golang/v2"
)

// The sources of the country database (the setting "geoip" of the agent).
const (
	// GeoDownload is the monthly download of the DB-IP Country Lite database (CC BY 4.0). It
	// is the default.
	GeoDownload = "download"
	// GeoOff turns the country lookup off. Each visitor has the country "unknown".
	GeoOff = "off"
)

// The limits of a download of the country database. The tests change them.
var (
	// maxCompressed is the largest file that the agent downloads.
	maxCompressed int64 = 30 << 20
	// maxExtracted is the largest database that the agent extracts from the download.
	maxExtracted int64 = 150 << 20
)

const (
	// downloadTimeout is the longest time of a download.
	downloadTimeout = 5 * time.Minute
	// retryAfter is the time between two downloads after a download that failed, or when the
	// database of the month is not available yet.
	retryAfter = 24 * time.Hour
)

// DBIPURL is the address of the free downloads of DB-IP.
const DBIPURL = "https://download.db-ip.com/free/"

// The files of the downloaded database in the directory of the database.
const (
	geoFile  = "country.mmdb"
	geoState = "country.json"
)

// probeAddr is an address that each country database has. The agent refuses a database that
// gives no country for it.
var probeAddr = netip.MustParseAddr("8.8.8.8")

// Geo gives the country of an address from a MaxMind DB file: the DB-IP Country Lite database,
// which the agent downloads each month, or a local file, for example GeoLite2-Country. It
// opens a new file with no restart of the agent.
type Geo struct {
	// Dir is the directory of the downloaded database. Only the worker can open it.
	Dir string
	// Source is GeoDownload (or ""), GeoOff, or the absolute path of a local file.
	Source string
	// BaseURL is the address of the downloads. Empty means DBIPURL.
	BaseURL string
	// Client is the HTTP client of the downloads. Nil means a client with a time limit.
	Client *http.Client
	// Now is the clock. Nil means time.Now.
	Now func() time.Time

	mu     sync.RWMutex
	reader *maxminddb.Reader
	kind   string

	// The state of the updates. Only Run changes it.
	month    string
	localMod time.Time
	lastTry  time.Time
	once     sync.Once
	wake     chan struct{}
}

func (g *Geo) init() {
	g.once.Do(func() { g.wake = make(chan struct{}, 1) })
}

func (g *Geo) now() time.Time {
	if g.Now != nil {
		return g.Now().UTC()
	}
	return time.Now().UTC()
}

func (g *Geo) mode() string {
	switch g.Source {
	case "", GeoDownload:
		return GeoDownload
	case GeoOff:
		return GeoOff
	}
	return "local"
}

// Country gives the ISO code of the country of an address, or "" when the agent has no
// database or the database has no country for the address.
func (g *Geo) Country(ip netip.Addr) string {
	g.mu.RLock()
	defer g.mu.RUnlock()
	if g.reader == nil {
		return ""
	}
	return lookup(g.reader, ip)
}

func lookup(r *maxminddb.Reader, ip netip.Addr) string {
	var iso string
	if err := r.Lookup(ip).DecodePath(&iso, "country", "iso_code"); err != nil {
		return ""
	}
	return iso
}

// Database gives the type of the database that the agent uses, for example
// "DBIP-Country-Lite" or "GeoLite2-Country", or "" when it has none.
func (g *Geo) Database() string {
	g.mu.RLock()
	defer g.mu.RUnlock()
	return g.kind
}

// Wake asks Run to check the database now, for example when the first website gets
// statistics. It never waits.
func (g *Geo) Wake() {
	g.init()
	select {
	case g.wake <- struct{}{}:
	default:
	}
}

// Run opens the database, and keeps it current until ctx ends. The agent downloads a database
// only while wanted gives true: while at least one website has statistics on.
func (g *Geo) Run(ctx context.Context, wanted func() bool) {
	g.init()
	if err := g.Load(); err != nil {
		slog.Warn("open the country database", "err", err)
	}
	tick := time.NewTicker(time.Hour)
	defer tick.Stop()
	for {
		g.refresh(ctx, wanted)
		select {
		case <-ctx.Done():
			g.use(nil, "")
			return
		case <-tick.C:
		case <-g.wake:
		}
	}
}

// Load opens the database that the agent has: the downloaded file, or the local file.
func (g *Geo) Load() error {
	switch g.mode() {
	case GeoOff:
		return nil
	case "local":
		return g.loadLocal()
	}
	path := filepath.Join(g.Dir, geoFile)
	r, err := openChecked(path)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	g.use(r, r.Metadata.DatabaseType)
	var s struct {
		Month string `json:"month"`
	}
	if b, err := os.ReadFile(filepath.Join(g.Dir, geoState)); err == nil && json.Unmarshal(b, &s) == nil {
		g.month = s.Month
	}
	return nil
}

// loadLocal opens the local file when it is new or when it changed.
func (g *Geo) loadLocal() error {
	fi, err := os.Stat(g.Source)
	if err != nil {
		return err
	}
	if fi.ModTime().Equal(g.localMod) && g.Database() != "" {
		return nil
	}
	r, err := openChecked(g.Source)
	if err != nil {
		return err
	}
	g.localMod = fi.ModTime()
	g.use(r, r.Metadata.DatabaseType)
	slog.Info("opened the country database", "file", g.Source, "type", r.Metadata.DatabaseType)
	return nil
}

// refresh opens a local file again when it changed, or downloads the database of the month
// when the agent does not have it.
func (g *Geo) refresh(ctx context.Context, wanted func() bool) {
	switch g.mode() {
	case GeoOff:
		return
	case "local":
		if err := g.loadLocal(); err != nil {
			slog.Warn("open the country database", "file", g.Source, "err", err)
		}
		return
	}
	now := g.now()
	if wanted == nil || !wanted() || g.month == now.Format("2006-01") {
		return
	}
	if !g.lastTry.IsZero() && now.Sub(g.lastTry) < retryAfter {
		return
	}
	g.lastTry = now
	if err := g.Update(ctx); err != nil {
		slog.Warn("download the country database; the agent keeps the database that it has and tries again tomorrow", "err", err)
	}
}

// Update downloads the database of the current month, or of the previous month when the
// current month is not available yet. It keeps the database that it has when the download
// fails.
func (g *Geo) Update(ctx context.Context) error {
	now := g.now()
	current := now.Format("2006-01")
	previous := time.Date(now.Year(), now.Month(), 1, 0, 0, 0, 0, time.UTC).AddDate(0, 0, -1).Format("2006-01")
	var errs []error
	for _, month := range []string{current, previous} {
		if month == g.month {
			// The agent has the database of the previous month. When the database of the
			// current month is not available yet, it is not an error.
			return errors.Join(errs...)
		}
		err := g.download(ctx, month)
		if err == nil {
			return nil
		}
		if !errors.Is(err, errNotPublished) || month == previous {
			errs = append(errs, fmt.Errorf("%s: %w", month, err))
		}
	}
	return errors.Join(errs...)
}

// errNotPublished is the error of a month that DB-IP does not have yet.
var errNotPublished = errors.New("the database of this month is not available yet")

// download gets the database of a month, checks it, and puts it in the place of the old
// database.
func (g *Geo) download(ctx context.Context, month string) error {
	ctx, cancel := context.WithTimeout(ctx, downloadTimeout)
	defer cancel()
	base := g.BaseURL
	if base == "" {
		base = DBIPURL
	}
	url := strings.TrimRight(base, "/") + "/dbip-country-lite-" + month + ".mmdb.gz"
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return err
	}
	client := g.Client
	if client == nil {
		client = &http.Client{Timeout: downloadTimeout}
	}
	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode == http.StatusNotFound {
		return errNotPublished
	}
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("the server answered with the status %d", resp.StatusCode)
	}
	if resp.ContentLength > maxCompressed {
		return fmt.Errorf("the file is larger than %d MB", maxCompressed>>20)
	}
	if err := os.MkdirAll(g.Dir, 0o700); err != nil {
		return err
	}
	tmp, err := os.CreateTemp(g.Dir, ".download-*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	err = extract(tmp, resp.Body)
	if cerr := tmp.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return err
	}
	r, err := openChecked(tmp.Name())
	if err != nil {
		return err
	}
	if err := os.Rename(tmp.Name(), filepath.Join(g.Dir, geoFile)); err != nil {
		r.Close()
		return err
	}
	g.month = month
	b, _ := json.Marshal(map[string]string{"month": month})
	if err := writeFile(g.Dir, geoState, b); err != nil {
		slog.Warn("save the month of the country database", "err", err)
	}
	g.use(r, r.Metadata.DatabaseType)
	slog.Info("downloaded the country database", "month", month, "type", r.Metadata.DatabaseType)
	return nil
}

// extract writes the content of a gzip file to w, with the limits of a download.
func extract(w io.Writer, body io.Reader) error {
	compressed := &io.LimitedReader{R: body, N: maxCompressed + 1}
	gz, err := gzip.NewReader(compressed)
	if err != nil {
		return fmt.Errorf("the file is not a gzip file: %w", err)
	}
	n, err := io.Copy(w, io.LimitReader(gz, maxExtracted+1))
	if compressed.N <= 0 {
		return fmt.Errorf("the file is larger than %d MB", maxCompressed>>20)
	}
	if n > maxExtracted {
		return fmt.Errorf("the database is larger than %d MB", maxExtracted>>20)
	}
	if err != nil {
		return fmt.Errorf("extract the file: %w", err)
	}
	return gz.Close()
}

// openChecked reads a database into memory and checks it: a valid MaxMind DB file, a database
// of countries, and a country for probeAddr. The agent does not map the file: a different
// program can then write the file again with no effect on the database in use.
func openChecked(path string) (*maxminddb.Reader, error) {
	fi, err := os.Stat(path)
	if err != nil {
		return nil, err
	}
	if fi.Size() > maxExtracted {
		return nil, fmt.Errorf("the database is larger than %d MB", maxExtracted>>20)
	}
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	r, err := maxminddb.OpenBytes(b)
	if err != nil {
		return nil, fmt.Errorf("the file is not a valid MaxMind DB file: %w", err)
	}
	if err := checkReader(r); err != nil {
		r.Close()
		return nil, err
	}
	return r, nil
}

func checkReader(r *maxminddb.Reader) error {
	if kind := r.Metadata.DatabaseType; !strings.Contains(kind, "Country") {
		return fmt.Errorf("the database has the type %q, which is not a database of countries", kind)
	}
	if err := r.Verify(); err != nil {
		return fmt.Errorf("the database is not valid: %w", err)
	}
	if iso := lookup(r, probeAddr); len(iso) != 2 {
		return fmt.Errorf("the database gives no country for %s", probeAddr)
	}
	return nil
}

// use puts a new database in the place of the old one, and closes the old one.
func (g *Geo) use(r *maxminddb.Reader, kind string) {
	g.mu.Lock()
	old := g.reader
	g.reader, g.kind = r, kind
	g.mu.Unlock()
	if old != nil {
		old.Close()
	}
}
