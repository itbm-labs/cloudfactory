// Package visitorstats makes the visitor statistics of the websites (docs/visitor-statistics.md)
// from the access log of the edge proxy, while the agent receives it. Each website that has
// statistics on gets one file for each day in UTC, with the requests, the page views, the
// unique visitors, the bytes, the status codes, and the top pages, referrers, countries,
// browsers and robots. The agent keeps no IP address and no full user agent.
package visitorstats

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"log/slog"
	"net/netip"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The limits of the aggregator.
const (
	// queueEntries is the number of entries that wait for the aggregator. When the queue is
	// full, the aggregator drops new entries and counts them: the receiver never waits.
	queueEntries = 20000
	// batchEntries is the number of entries that the aggregator counts with one lock.
	batchEntries = 256
	// flushInterval is the time between two writes of the current days.
	flushInterval = time.Minute
)

// UnknownCountry is the country of a visitor when the agent has no country database, or when
// the database has no country for the address.
const UnknownCountry = "unknown"

// websitesFile is the file with the websites that have statistics on, in Dir.
const websitesFile = "websites.json"

// saltPrefix starts the name of the file of the salt of a day, in Dir: "salt-2026-12-06".
const saltPrefix = "salt-"

// Aggregator counts the entries of the access log of the websites that have statistics on. It
// keeps the current day of each website in memory, and writes it to <Dir>/<website ID>/<day>.json
// each minute and when it stops. It is a tap of the receiver of the access log
// (sitelogs.Receiver.Taps), so it never blocks the receiver.
type Aggregator struct {
	// Dir is the directory of the files. Only the worker can open it.
	Dir string
	// Country gives the ISO code of the country of an address, or "". Nil means no countries.
	Country func(netip.Addr) string
	// OnEnable is called when a website gets statistics, for example to get the country
	// database. It must not block.
	OnEnable func()
	// Now is the clock. Nil means time.Now.
	Now func() time.Time

	once    sync.Once
	queue   chan queued
	dropped atomic.Int64
	// enabled has the websites that have statistics on. Access reads it with no lock.
	enabled atomic.Pointer[map[string]bool]

	// mu protects the current days and the salt.
	mu    sync.Mutex
	today string
	salt  []byte
	days  map[string]*live
	// files is held while the aggregator writes or removes the files of a website.
	files sync.Mutex
}

type queued struct {
	site string
	a    sitelogs.Access
}

func (g *Aggregator) init() {
	g.once.Do(func() {
		g.queue = make(chan queued, queueEntries)
		g.days = map[string]*live{}
	})
}

func (g *Aggregator) now() time.Time {
	if g.Now != nil {
		return g.Now().UTC()
	}
	return time.Now().UTC()
}

// Dropped gives the number of entries that the aggregator dropped because its queue was full,
// since the start of the agent.
func (g *Aggregator) Dropped() int64 { return g.dropped.Load() }

// Enabled gives the number of websites that have statistics on.
func (g *Aggregator) Enabled() int {
	if set := g.enabled.Load(); set != nil {
		return len(*set)
	}
	return 0
}

// IsEnabled reports whether a website has statistics on.
func (g *Aggregator) IsEnabled(websiteID string) bool {
	set := g.enabled.Load()
	return set != nil && (*set)[websiteID]
}

// Access puts an entry of the access log in the queue, when its website has statistics on. It
// never waits: when the queue is full, it drops the entry and counts it.
func (g *Aggregator) Access(site string, a sitelogs.Access) {
	if !g.IsEnabled(site) {
		return
	}
	g.init()
	select {
	case g.queue <- queued{site: site, a: a}:
	default:
		g.dropped.Add(1)
	}
}

// Run reads the files and counts the entries of the queue until ctx ends. Then it writes the
// current days and returns.
func (g *Aggregator) Run(ctx context.Context) {
	g.init()
	g.mu.Lock()
	loaded := g.today != ""
	g.mu.Unlock()
	if !loaded {
		if err := g.Load(); err != nil {
			slog.Error("read the visitor statistics", "err", err)
		}
	}
	tick := time.NewTicker(flushInterval)
	defer tick.Stop()
	for {
		select {
		case <-ctx.Done():
			g.countQueued()
			g.Flush()
			return
		case e := <-g.queue:
			g.countBatch(e)
		case <-tick.C:
			g.Flush()
		}
	}
}

// countBatch counts an entry and at most batchEntries entries that wait after it, with one lock.
func (g *Aggregator) countBatch(first queued) {
	g.mu.Lock()
	defer g.mu.Unlock()
	g.rollover()
	g.safeCount(first)
	for range batchEntries {
		select {
		case e := <-g.queue:
			g.safeCount(e)
		default:
			return
		}
	}
}

// countQueued counts the entries that wait in the queue now.
func (g *Aggregator) countQueued() {
	g.mu.Lock()
	defer g.mu.Unlock()
	for {
		select {
		case e := <-g.queue:
			g.safeCount(e)
		default:
			return
		}
	}
}

// safeCount counts an entry. When the count fails, it drops the entry and logs the error: an
// entry of the access log must never stop the agent. The caller holds g.mu.
func (g *Aggregator) safeCount(e queued) {
	defer func() {
		if r := recover(); r != nil {
			g.dropped.Add(1)
			slog.Error("count an entry of the visitor statistics", "website", e.site, "err", r)
		}
	}()
	g.count(e.site, &e.a)
}

// Load reads the websites, the salt of the current day and the current day of each website.
// Before that, it tidies the files (see tidy). Load holds g.mu and g.files so concurrent Set
// calls cannot be overwritten or have newly created website directories removed by tidy.
func (g *Aggregator) Load() error {
	g.init()
	g.mu.Lock()
	defer g.mu.Unlock()
	g.files.Lock()
	defer g.files.Unlock()
	if err := os.MkdirAll(g.Dir, 0o700); err != nil {
		return err
	}
	ids, err := g.readWebsites()
	if err != nil {
		return err
	}
	set := map[string]bool{}
	for _, id := range ids {
		set[id] = true
	}
	g.enabled.Store(&set)
	today := g.now().Format(DateLayout)
	errs := []error{g.tidyLocked(set, today)}
	errs = append(errs, g.useSalt(today))
	g.today = today
	for id := range set {
		l := newLive(today)
		if d, err := g.readDay(id, today); err == nil {
			if l, err = liveFrom(d); err != nil {
				slog.Warn("the visitor statistics of the current day are not valid", "website", id, "err", err)
				l = newLive(today)
			}
		} else if !errors.Is(err, fs.ErrNotExist) {
			errs = append(errs, err)
		}
		g.days[id] = l
	}
	return errors.Join(errs...)
}

// tidyLocked removes the files of the websites that have statistics off, closes the days
// before today that are still open, and removes the days older than MaxDays. Caller holds g.files.
func (g *Aggregator) tidyLocked(set map[string]bool, today string) error {
	entries, err := os.ReadDir(g.Dir)
	if err != nil {
		return err
	}
	var errs []error
	for _, e := range entries {
		if !e.IsDir() || validate.ID(e.Name()) != nil {
			continue
		}
		if !set[e.Name()] {
			errs = append(errs, os.RemoveAll(filepath.Join(g.Dir, e.Name())))
		}
	}
	for id := range set {
		errs = append(errs, os.MkdirAll(g.siteDir(id), 0o700))
		errs = append(errs, g.closeOld(id, today))
	}
	errs = append(errs, g.prune(today))
	return errors.Join(errs...)
}

// Set turns the statistics of a website on or off. Off removes all files of the website.
func (g *Aggregator) Set(websiteID string, enabled bool) error {
	if err := validate.ID(websiteID); err != nil {
		return err
	}
	g.init()
	g.mu.Lock()
	defer g.mu.Unlock()
	g.files.Lock()
	defer g.files.Unlock()
	set := map[string]bool{}
	if old := g.enabled.Load(); old != nil {
		for id := range *old {
			set[id] = true
		}
	}
	if enabled {
		set[websiteID] = true
	} else {
		delete(set, websiteID)
	}
	if err := g.writeWebsites(set); err != nil {
		return err
	}
	g.enabled.Store(&set)
	if !enabled {
		delete(g.days, websiteID)
		return os.RemoveAll(g.siteDir(websiteID))
	}
	if err := os.MkdirAll(g.siteDir(websiteID), 0o700); err != nil {
		return err
	}
	if g.days[websiteID] == nil {
		today := g.today
		if today == "" {
			today = g.now().Format(DateLayout)
		}
		g.days[websiteID] = newLive(today)
	}
	if g.OnEnable != nil {
		g.OnEnable()
	}
	return nil
}

// Remove turns the statistics of a website off and removes its files, for example when the
// agent removes the website.
func (g *Aggregator) Remove(websiteID string) error { return g.Set(websiteID, false) }

// Flush starts a new day when the day ended, and writes the current day of each website that
// changed.
func (g *Aggregator) Flush() {
	g.mu.Lock()
	g.rollover()
	type write struct {
		site string
		day  Day
	}
	var writes []write
	for id, l := range g.days {
		if l.dirty {
			writes = append(writes, write{id, l.day(true)})
			l.dirty = false
		}
	}
	g.mu.Unlock()
	g.files.Lock()
	defer g.files.Unlock()
	for _, w := range writes {
		if !g.IsEnabled(w.site) {
			continue
		}
		if err := g.writeDay(w.site, &w.day); err != nil {
			slog.Warn("write the visitor statistics", "website", w.site, "err", err)
		}
	}
}

// rollover closes the days of all websites when the day in UTC ended: it writes each closed
// day with the estimate of its visitors and no registers, removes the salt of the day, and
// starts the new day with a new salt. The caller holds g.mu.
func (g *Aggregator) rollover() {
	today := g.now().Format(DateLayout)
	if g.today == "" {
		g.today = today
	}
	if today <= g.today {
		return
	}
	g.files.Lock()
	defer g.files.Unlock()
	for id, l := range g.days {
		if l.date >= today {
			continue
		}
		// A day with no request has no file.
		if l.requests > 0 {
			d := l.day(false)
			if err := g.writeDay(id, &d); err != nil {
				slog.Warn("write the visitor statistics of the closed day", "website", id, "err", err)
			}
		}
		g.days[id] = newLive(today)
	}
	if err := g.useSalt(today); err != nil {
		slog.Error("make the salt of the visitor statistics", "err", err)
	}
	g.today = today
	if err := g.prune(today); err != nil {
		slog.Warn("remove old visitor statistics", "err", err)
	}
}

// pageView reports whether a request is a page view of a person: GET or HEAD, a successful
// answer or "not modified", and a path that is not a file that a page loads. A redirect is not
// a page view: the next request is.
func pageView(a *sitelogs.Access) bool {
	if a.Method != "GET" && a.Method != "HEAD" {
		return false
	}
	if (a.Status < 200 || a.Status > 299) && a.Status != 304 {
		return false
	}
	return !isAsset(pagePath(a.URI))
}

// count adds an entry to the current day of its website. The caller holds g.mu.
func (g *Aggregator) count(site string, a *sitelogs.Access) {
	l := g.days[site]
	if l == nil {
		return
	}
	l.dirty = true
	l.requests++
	l.bytes += max(a.Size, 0)
	if a.Status >= 100 && a.Status <= 599 {
		l.status[a.Status]++
	}
	// The robots have their own count. They are not page views, visitors, pages or countries.
	if name := bot(a.UserAgent); name != "" {
		l.botRequests++
		l.bots.add(name, 1)
		return
	}
	if !pageView(a) {
		return
	}
	l.pageViews++
	l.visitors.add(g.visitor(a.Client, a.UserAgent))
	l.pages.add(pagePath(a.URI), 1)
	if r := referrerHost(a.Referer, a.Host); r != "" {
		l.referrers.add(r, 1)
	}
	l.countries.add(g.country(a.Client), 1)
	l.browsers.add(browser(a.UserAgent), 1)
}

// visitor gives the hash of a visitor: SHA-256 of the salt of the day, the address and the user
// agent. Without the salt, nobody can find the address from the hash, and the agent removes the
// salt when the day ends. The caller holds g.mu.
func (g *Aggregator) visitor(client, userAgent string) uint64 {
	h := sha256.New()
	h.Write(g.salt)
	h.Write([]byte{0})
	h.Write([]byte(client))
	h.Write([]byte{0})
	h.Write([]byte(userAgent))
	return binary.BigEndian.Uint64(h.Sum(nil))
}

func (g *Aggregator) country(client string) string {
	if g.Country == nil {
		return UnknownCountry
	}
	ip, err := netip.ParseAddr(client)
	if err != nil {
		return UnknownCountry
	}
	c := strings.ToUpper(g.Country(ip.Unmap()))
	if len(c) != 2 || c[0] < 'A' || c[0] > 'Z' || c[1] < 'A' || c[1] > 'Z' || c == "ZZ" {
		return UnknownCountry
	}
	return c
}

// Stats gives the statistics of a website for a range of days: the files of the days, and the
// current day from memory.
func (g *Aggregator) Stats(websiteID, from, to string) (Result, error) {
	if err := validate.ID(websiteID); err != nil {
		return Result{}, err
	}
	dates, err := parseRange(from, to)
	if err != nil {
		return Result{}, err
	}
	if !g.IsEnabled(websiteID) {
		return Result{}, nil
	}
	g.init()
	g.mu.Lock()
	var current *Day
	if l := g.days[websiteID]; l != nil && l.requests > 0 && l.date >= from && l.date <= to {
		d := l.day(false)
		current = &d
	}
	g.mu.Unlock()
	var days []Day
	for _, date := range dates {
		if current != nil && date == current.Date {
			days = append(days, *current)
			continue
		}
		d, err := g.readDay(websiteID, date)
		if errors.Is(err, fs.ErrNotExist) {
			continue
		}
		if err != nil {
			slog.Warn("read the visitor statistics of a day", "website", websiteID, "day", date, "err", err)
			continue
		}
		closeDay(d)
		days = append(days, *d)
	}
	return merge(days), nil
}

func (g *Aggregator) siteDir(websiteID string) string { return filepath.Join(g.Dir, websiteID) }

func (g *Aggregator) dayPath(websiteID, date string) string {
	return filepath.Join(g.siteDir(websiteID), date+".json")
}

// maxDayFile is the largest file of a day that the aggregator reads.
const maxDayFile = 16 << 20

func (g *Aggregator) readDay(websiteID, date string) (*Day, error) {
	p := g.dayPath(websiteID, date)
	fi, err := os.Stat(p)
	if err != nil {
		return nil, err
	}
	if fi.Size() > maxDayFile {
		return nil, fmt.Errorf("%s is too large", filepath.Base(p))
	}
	b, err := os.ReadFile(p)
	if err != nil {
		return nil, err
	}
	var d Day
	if err := json.Unmarshal(b, &d); err != nil {
		return nil, fmt.Errorf("read %s: %w", filepath.Base(p), err)
	}
	if d.Date != date {
		return nil, fmt.Errorf("%s has the day %q", filepath.Base(p), d.Date)
	}
	return &d, nil
}

// writeDay writes the file of a day atomically. The caller holds g.files.
func (g *Aggregator) writeDay(websiteID string, d *Day) error {
	b, err := json.Marshal(d)
	if err != nil {
		return err
	}
	return writeFile(g.siteDir(websiteID), d.Date+".json", b)
}

// closeOld closes the days of a website before today that still have registers: the agent
// stopped before the end of the day, and started after it. Only the last days of the agent can
// be open, so closeOld reads the days from the newest, and stops at the first closed day. (Stats
// also closes an open day when it reads it.) The caller holds g.files.
func (g *Aggregator) closeOld(websiteID, today string) error {
	entries, err := os.ReadDir(g.siteDir(websiteID))
	if err != nil {
		return err
	}
	var errs []error
	for _, e := range slices.Backward(entries) {
		date, ok := strings.CutSuffix(e.Name(), ".json")
		if !ok || !isDate(date) || date >= today {
			continue
		}
		d, err := g.readDay(websiteID, date)
		if err != nil {
			errs = append(errs, err)
			continue
		}
		if d.Sketch == nil {
			break
		}
		closeDay(d)
		errs = append(errs, g.writeDay(websiteID, d))
	}
	return errors.Join(errs...)
}

// prune removes the days that are MaxDays or more before today. The caller holds g.files.
func (g *Aggregator) prune(today string) error {
	t, err := time.Parse(DateLayout, today)
	if err != nil {
		return err
	}
	oldest := t.AddDate(0, 0, -(MaxDays - 1)).Format(DateLayout)
	sites, err := os.ReadDir(g.Dir)
	if err != nil {
		return err
	}
	var errs []error
	for _, s := range sites {
		if !s.IsDir() || validate.ID(s.Name()) != nil {
			continue
		}
		entries, err := os.ReadDir(filepath.Join(g.Dir, s.Name()))
		if err != nil {
			errs = append(errs, err)
			continue
		}
		for _, e := range entries {
			date, ok := strings.CutSuffix(e.Name(), ".json")
			if ok && isDate(date) && date < oldest {
				errs = append(errs, os.Remove(filepath.Join(g.Dir, s.Name(), e.Name())))
			}
		}
	}
	return errors.Join(errs...)
}

func isDate(s string) bool {
	_, err := time.Parse(DateLayout, s)
	return err == nil
}

// useSalt reads the salt of a day, or makes a new one. It removes the salts of all other days.
// The caller holds g.mu and g.files.
func (g *Aggregator) useSalt(today string) error {
	entries, err := os.ReadDir(g.Dir)
	if err != nil {
		return err
	}
	var errs []error
	for _, e := range entries {
		if strings.HasPrefix(e.Name(), saltPrefix) && e.Name() != saltPrefix+today {
			errs = append(errs, os.Remove(filepath.Join(g.Dir, e.Name())))
		}
	}
	name := saltPrefix + today
	if b, err := os.ReadFile(filepath.Join(g.Dir, name)); err == nil {
		if salt, err := hex.DecodeString(strings.TrimSpace(string(b))); err == nil && len(salt) == 32 {
			g.salt = salt
			return errors.Join(errs...)
		}
	}
	salt := make([]byte, 32)
	if _, err := rand.Read(salt); err != nil {
		return err
	}
	g.salt = salt
	errs = append(errs, writeFile(g.Dir, name, []byte(hex.EncodeToString(salt)+"\n")))
	return errors.Join(errs...)
}

type websitesState struct {
	Websites []string `json:"websites"`
}

func (g *Aggregator) readWebsites() ([]string, error) {
	b, err := os.ReadFile(filepath.Join(g.Dir, websitesFile))
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var s websitesState
	if err := json.Unmarshal(b, &s); err != nil {
		return nil, fmt.Errorf("read %s: %w", websitesFile, err)
	}
	var ids []string
	for _, id := range s.Websites {
		if validate.ID(id) == nil {
			ids = append(ids, id)
		}
	}
	return ids, nil
}

func (g *Aggregator) writeWebsites(set map[string]bool) error {
	s := websitesState{Websites: []string{}}
	for id := range set {
		s.Websites = append(s.Websites, id)
	}
	slices.Sort(s.Websites)
	b, err := json.Marshal(s)
	if err != nil {
		return err
	}
	if err := os.MkdirAll(g.Dir, 0o700); err != nil {
		return err
	}
	return writeFile(g.Dir, websitesFile, b)
}

// writeFile writes a file atomically, with mode 0600: a new file, then a rename.
func writeFile(dir, name string, b []byte) error {
	f, err := os.CreateTemp(dir, ".tmp-*")
	if err != nil {
		return err
	}
	tmp := f.Name()
	defer os.Remove(tmp)
	err = f.Chmod(0o600)
	if err == nil {
		_, err = f.Write(b)
	}
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return err
	}
	return os.Rename(tmp, filepath.Join(dir, name))
}
