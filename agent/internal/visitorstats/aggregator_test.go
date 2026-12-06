package visitorstats

import (
	"context"
	"encoding/json"
	"net/netip"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"
	"unicode/utf8"

	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
)

const (
	site  = "01jdx9c2y8m3k5v7w9xbz4n6qp"
	other = "01jdx9c2y8m3k5v7w9xbz4n6qr"
)

const chrome = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36"

// clock is a fake clock for the tests.
type clock struct {
	mu sync.Mutex
	t  time.Time
}

func (c *clock) now() time.Time {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.t
}

func (c *clock) set(s string) {
	c.mu.Lock()
	defer c.mu.Unlock()
	t, err := time.Parse(time.RFC3339, s)
	if err != nil {
		panic(err)
	}
	c.t = t
}

func newAggregator(t *testing.T, at string) (*Aggregator, *clock) {
	t.Helper()
	c := &clock{}
	c.set(at)
	g := &Aggregator{Dir: filepath.Join(t.TempDir(), "stats"), Now: c.now, Country: func(ip netip.Addr) string {
		switch ip.String() {
		case "81.2.69.10":
			return "GB"
		case "8.8.8.8":
			return "us"
		case "185.0.0.1":
			return "ZZ"
		}
		return ""
	}}
	if err := g.Load(); err != nil {
		t.Fatal(err)
	}
	if err := g.Set(site, true); err != nil {
		t.Fatal(err)
	}
	return g, c
}

func page(client, uri string) sitelogs.Access {
	return sitelogs.Access{Client: client, Method: "GET", Host: "shop.example.com", URI: uri, Status: 200, Size: 1000, UserAgent: chrome}
}

// feed counts entries as the loop of Run does.
func feed(g *Aggregator, website string, entries ...sitelogs.Access) {
	g.mu.Lock()
	defer g.mu.Unlock()
	g.rollover()
	for _, a := range entries {
		g.safeCount(queued{site: website, a: a})
	}
}

func readFile(t *testing.T, path string) Day {
	t.Helper()
	b, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	var d Day
	if err := json.Unmarshal(b, &d); err != nil {
		t.Fatal(err)
	}
	return d
}

func mode(t *testing.T, path string) os.FileMode {
	t.Helper()
	fi, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	return fi.Mode().Perm()
}

func stats(t *testing.T, g *Aggregator, from, to string) Result {
	t.Helper()
	r, err := g.Stats(site, from, to)
	if err != nil {
		t.Fatal(err)
	}
	return r
}

func TestTheAggregatorCountsPageViewsVisitorsAndLists(t *testing.T) {
	g, _ := newAggregator(t, "2026-12-06T10:00:00Z")
	feed(g, site,
		page("81.2.69.10", "/"),
		page("81.2.69.10", "/shop?utm_source=news&id=7"),
		page("8.8.8.8", "/shop"),
		page("185.0.0.1", "/about"),
		page("192.0.2.1", "/about"),
		// Files that a page loads are requests, not page views.
		page("81.2.69.10", "/assets/app.css"),
		page("81.2.69.10", "/img/logo.png?v=2"),
		// A POST, an error and a redirect are not page views.
		sitelogs.Access{Client: "8.8.8.8", Method: "POST", Host: "shop.example.com", URI: "/cart", Status: 200, UserAgent: chrome},
		sitelogs.Access{Client: "8.8.8.8", Method: "GET", Host: "shop.example.com", URI: "/missing", Status: 404, Size: 10, UserAgent: chrome},
		sitelogs.Access{Client: "8.8.8.8", Method: "GET", Host: "shop.example.com", URI: "/old", Status: 301, UserAgent: chrome},
		sitelogs.Access{Client: "8.8.8.8", Method: "GET", Host: "shop.example.com", URI: "/", Status: 502, UserAgent: chrome},
		// Robots count separately.
		sitelogs.Access{Client: "66.249.66.1", Method: "GET", Host: "shop.example.com", URI: "/", Status: 200, Size: 500, UserAgent: "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)"},
		sitelogs.Access{Client: "66.249.66.1", Method: "GET", Host: "shop.example.com", URI: "/robots.txt", Status: 200, UserAgent: "curl/8.5.0"},
	)
	// A referrer of a different site, and of the website itself.
	withRef := page("81.2.69.10", "/blog")
	withRef.Referer = "https://www.google.com/search?q=shop"
	self := page("81.2.69.10", "/blog")
	self.Referer = "https://www.shop.example.com/"
	head := page("8.8.8.8", "/blog")
	head.Method, head.Status, head.Referer = "HEAD", 304, "https://news.ycombinator.com/item?id=1"
	feed(g, site, withRef, self, head)

	r := stats(t, g, "2026-12-06", "2026-12-06")
	if len(r.Days) != 1 {
		t.Fatalf("days: %+v", r.Days)
	}
	d := r.Days[0]
	if d.Requests != 16 || d.PageViews != 8 || d.BotRequests != 2 || d.Bytes != 1000*10+10+500 {
		t.Errorf("the day: %+v", d)
	}
	// The visitors: 81.2.69.10, 8.8.8.8, 185.0.0.1 and 192.0.2.1 with one browser.
	if d.Visitors != 4 {
		t.Errorf("visitors: %d, want 4", d.Visitors)
	}
	wantPages := []Count{{"/blog", 3}, {"/about", 2}, {"/shop", 2}, {"/", 1}}
	if !reflect.DeepEqual(r.Pages, wantPages) {
		t.Errorf("pages: %v, want %v", r.Pages, wantPages)
	}
	wantRefs := []Count{{"google.com", 1}, {"news.ycombinator.com", 1}}
	if !reflect.DeepEqual(r.Referrers, wantRefs) {
		t.Errorf("referrers: %v, want %v", r.Referrers, wantRefs)
	}
	wantCountries := []Count{{"GB", 4}, {"US", 2}, {UnknownCountry, 2}}
	if !reflect.DeepEqual(r.Countries, wantCountries) {
		t.Errorf("countries: %v, want %v", r.Countries, wantCountries)
	}
	if !reflect.DeepEqual(r.Browsers, []Count{{BrowserChrome, 8}}) {
		t.Errorf("browsers: %v", r.Browsers)
	}
	if !reflect.DeepEqual(r.Bots, []Count{{"Googlebot", 1}, {"curl", 1}}) {
		t.Errorf("bots: %v", r.Bots)
	}
	wantStatus := []Count{{"200", 12}, {"301", 1}, {"304", 1}, {"404", 1}, {"502", 1}}
	if !reflect.DeepEqual(r.Status, wantStatus) {
		t.Errorf("status: %v, want %v", r.Status, wantStatus)
	}
	// The files have no address and no full user agent.
	g.Flush()
	b, err := os.ReadFile(filepath.Join(g.Dir, site, "2026-12-06.json"))
	if err != nil {
		t.Fatal(err)
	}
	for _, secret := range []string{"81.2.69.10", "8.8.8.8", "AppleWebKit", "utm_source", "q=shop", "Googlebot/2.1"} {
		if strings.Contains(string(b), secret) {
			t.Errorf("the file has %q", secret)
		}
	}
}

func TestTheDayEndsAtMidnightInUTC(t *testing.T) {
	g, c := newAggregator(t, "2026-12-06T23:59:00Z")
	saltFile := filepath.Join(g.Dir, "salt-2026-12-06")
	salt1, err := os.ReadFile(saltFile)
	if err != nil {
		t.Fatal(err)
	}
	if m := mode(t, saltFile); m != 0o600 {
		t.Errorf("the salt has the mode %o", m)
	}
	feed(g, site, page("81.2.69.10", "/"), page("8.8.8.8", "/"))
	g.Flush()
	open := readFile(t, filepath.Join(g.Dir, site, "2026-12-06.json"))
	if open.Sketch == nil || open.PageViews != 2 {
		t.Errorf("the current day: %+v", open)
	}

	// The same visitor after midnight is a new visitor of the new day.
	c.set("2026-12-07T00:00:30Z")
	feed(g, site, page("81.2.69.10", "/"))
	closed := readFile(t, filepath.Join(g.Dir, site, "2026-12-06.json"))
	if closed.Sketch != nil || closed.Visitors != 2 || closed.PageViews != 2 {
		t.Errorf("the closed day: %+v", closed)
	}
	if _, err := os.Stat(saltFile); !os.IsNotExist(err) {
		t.Errorf("the salt of the previous day is there: %v", err)
	}
	salt2, err := os.ReadFile(filepath.Join(g.Dir, "salt-2026-12-07"))
	if err != nil {
		t.Fatal(err)
	}
	if string(salt1) == string(salt2) {
		t.Error("the new day has the same salt")
	}
	r := stats(t, g, "2026-12-06", "2026-12-07")
	if len(r.Days) != 2 || r.Days[0].Visitors != 2 || r.Days[1].Visitors != 1 || r.Days[1].Date != "2026-12-07" {
		t.Errorf("the days: %+v", r.Days)
	}
	// The visitors of a range are the sum of the visitors of each day.
	var sum int64
	for _, d := range r.Days {
		sum += d.Visitors
	}
	if sum != 3 {
		t.Errorf("the visitors of the range: %d, want 3", sum)
	}
	if !reflect.DeepEqual(r.Pages, []Count{{"/", 3}}) {
		t.Errorf("pages: %v", r.Pages)
	}
	if mode(t, filepath.Join(g.Dir, site, "2026-12-06.json")) != 0o600 {
		t.Error("the file of a day is not mode 0600")
	}
}

func TestRequestsFromTheInternetCannotStopTheAggregator(t *testing.T) {
	g, _ := newAggregator(t, "2026-12-06T10:00:00Z")
	robot := page("81.2.69.10", "/")
	robot.UserAgent = "Mozilla/5.0 ȺȺȺȺȺbot"
	absolute := page("81.2.69.10", "http://shop.example.com/%ff/../")
	feed(g, site, robot, absolute)
	// An entry that makes the count fail is dropped. The next entries are counted.
	g.Country = func(ip netip.Addr) string {
		if ip.String() == "203.0.113.9" {
			panic("a failed lookup")
		}
		return ""
	}
	feed(g, site, page("203.0.113.9", "/"), page("192.0.2.1", "/next"))
	if g.Dropped() != 1 {
		t.Errorf("dropped: %d, want 1", g.Dropped())
	}
	r := stats(t, g, "2026-12-06", "2026-12-06")
	if !reflect.DeepEqual(r.Bots, []Count{{"bot", 1}}) {
		t.Errorf("bots: %+v", r.Bots)
	}
	for _, c := range r.Pages {
		if !utf8.ValidString(c.Name) {
			t.Errorf("the page %q is not valid UTF-8", c.Name)
		}
	}
	if !slices.Contains(r.Pages, Count{"/%ff/../", 1}) || !slices.Contains(r.Pages, Count{"/next", 1}) {
		t.Errorf("pages: %+v", r.Pages)
	}
}

func TestTheAggregatorReadsTheCurrentDayAgainAfterARestart(t *testing.T) {
	g, c := newAggregator(t, "2026-12-06T09:00:00Z")
	feed(g, site, page("81.2.69.10", "/"), page("8.8.8.8", "/shop"))
	g.Flush()

	// The same day: the counts and the visitors continue.
	g2 := &Aggregator{Dir: g.Dir, Now: c.now}
	if err := g2.Load(); err != nil {
		t.Fatal(err)
	}
	if !g2.IsEnabled(site) || g2.Enabled() != 1 {
		t.Fatal("the website lost its statistics")
	}
	feed(g2, site, page("81.2.69.10", "/"), page("192.0.2.1", "/"))
	r, _ := g2.Stats(site, "2026-12-06", "2026-12-06")
	if r.Days[0].PageViews != 4 || r.Days[0].Visitors != 3 {
		t.Errorf("after the restart: %+v", r.Days[0])
	}
	g2.Flush()

	// A start on a later day closes the day before.
	c.set("2026-12-08T09:00:00Z")
	g3 := &Aggregator{Dir: g.Dir, Now: c.now}
	if err := g3.Load(); err != nil {
		t.Fatal(err)
	}
	closed := readFile(t, filepath.Join(g.Dir, site, "2026-12-06.json"))
	if closed.Sketch != nil || closed.Visitors != 3 {
		t.Errorf("the day before the start: %+v", closed)
	}
	if _, err := os.Stat(filepath.Join(g.Dir, "salt-2026-12-06")); !os.IsNotExist(err) {
		t.Error("the old salt is there after the start")
	}
}

func TestAStartClosesOnlyTheLastOpenDays(t *testing.T) {
	g, c := newAggregator(t, "2026-12-06T10:00:00Z")
	dir := filepath.Join(g.Dir, site)
	open := func(date string) {
		l := newLive(date)
		l.requests, l.pageViews = 1, 1
		l.visitors.add(7)
		d := l.day(true)
		if err := g.writeDay(site, &d); err != nil {
			t.Fatal(err)
		}
	}
	// Only the newest days can be open. The start does not read the days before the newest
	// closed day: the file that is not valid gives no error.
	if err := writeFile(dir, "2026-11-01.json", []byte("not valid")); err != nil {
		t.Fatal(err)
	}
	if err := writeFile(dir, "2026-12-04.json", []byte(`{"date":"2026-12-04","requests":1}`)); err != nil {
		t.Fatal(err)
	}
	open("2026-12-05")
	open("2026-12-06")
	c.set("2026-12-07T09:00:00Z")
	g2 := &Aggregator{Dir: g.Dir, Now: c.now}
	if err := g2.Load(); err != nil {
		t.Fatal(err)
	}
	for _, date := range []string{"2026-12-05", "2026-12-06"} {
		if d := readFile(t, filepath.Join(dir, date+".json")); d.Sketch != nil || d.Visitors != 1 {
			t.Errorf("%s: %+v", date, d)
		}
	}
}

func TestTheAggregatorKeeps400Days(t *testing.T) {
	g, c := newAggregator(t, "2026-12-06T10:00:00Z")
	dir := filepath.Join(g.Dir, site)
	for _, date := range []string{"2025-11-01", "2025-11-02", "2025-11-03", "2026-01-01"} {
		if err := writeFile(dir, date+".json", []byte(`{"date":"`+date+`","requests":1}`)); err != nil {
			t.Fatal(err)
		}
	}
	// The agent keeps 400 days: on 2026-12-07, the oldest day is 2025-11-03.
	c.set("2026-12-07T00:00:01Z")
	feed(g, site)
	for date, kept := range map[string]bool{"2025-11-01": false, "2025-11-02": false, "2025-11-03": true, "2026-01-01": true} {
		_, err := os.Stat(filepath.Join(dir, date+".json"))
		if (err == nil) != kept {
			t.Errorf("%s: kept %v, want %v", date, err == nil, kept)
		}
	}
	if _, err := g.Stats(site, "2025-11-03", "2026-12-07"); err != nil {
		t.Errorf("a range of 400 days: %v", err)
	}
	if _, err := g.Stats(site, "2025-11-02", "2026-12-07"); err == nil {
		t.Error("a range of 401 days: no error")
	}
	r := stats(t, g, "2025-11-04", "2026-12-07")
	if len(r.Days) != 1 || r.Days[0].Date != "2026-01-01" {
		t.Errorf("the days: %+v", r.Days)
	}
}

func TestTheRangeMustBeValid(t *testing.T) {
	g, _ := newAggregator(t, "2026-12-06T10:00:00Z")
	for _, r := range [][2]string{{"2026-12-07", "2026-12-06"}, {"2026-12", "2026-12-06"}, {"", ""}, {"2025-01-01", "2026-12-06"}} {
		if _, err := g.Stats(site, r[0], r[1]); err != ErrRange {
			t.Errorf("%v: %v, want ErrRange", r, err)
		}
	}
	if _, err := g.Stats("../x", "2026-12-06", "2026-12-06"); err == nil {
		t.Error("a website ID that is not valid: no error")
	}
	// A website with statistics off has none.
	r, err := g.Stats(other, "2026-12-06", "2026-12-06")
	if err != nil || len(r.Days) != 0 {
		t.Errorf("a website with statistics off: %+v %v", r, err)
	}
}

func TestTurningOffRemovesTheFiles(t *testing.T) {
	g, _ := newAggregator(t, "2026-12-06T10:00:00Z")
	enabled := 0
	g.OnEnable = func() { enabled++ }
	if err := g.Set(other, true); err != nil {
		t.Fatal(err)
	}
	if enabled != 1 {
		t.Errorf("OnEnable: %d calls", enabled)
	}
	feed(g, site, page("81.2.69.10", "/"))
	feed(g, other, page("81.2.69.10", "/"))
	g.Flush()
	b, _ := os.ReadFile(filepath.Join(g.Dir, websitesFile))
	if string(b) != `{"websites":["`+site+`","`+other+`"]}` {
		t.Errorf("websites.json: %s", b)
	}
	if err := g.Remove(site); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(g.Dir, site)); !os.IsNotExist(err) {
		t.Errorf("the directory of the website is there: %v", err)
	}
	if g.IsEnabled(site) || !g.IsEnabled(other) {
		t.Error("the wrong website has statistics off")
	}
	// An entry for the website now has no effect, and a flush makes no file.
	g.Access(site, page("81.2.69.10", "/"))
	feed(g, site, page("81.2.69.10", "/"))
	g.Flush()
	if _, err := os.Stat(filepath.Join(g.Dir, site)); !os.IsNotExist(err) {
		t.Errorf("the directory of the website is there again: %v", err)
	}
	// A start removes the files of a website that is not in the list.
	stale := filepath.Join(g.Dir, site)
	if err := os.MkdirAll(stale, 0o700); err != nil {
		t.Fatal(err)
	}
	g2 := &Aggregator{Dir: g.Dir, Now: g.Now}
	if err := g2.Load(); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(stale); !os.IsNotExist(err) {
		t.Error("the start kept the files of a website with statistics off")
	}
	if err := g.Set("../../etc", true); err == nil {
		t.Error("a website ID that is not valid: no error")
	}
}

func TestTheQueueNeverBlocks(t *testing.T) {
	g, _ := newAggregator(t, "2026-12-06T10:00:00Z")
	// No loop reads the queue: the entries after the size of the queue are dropped.
	done := make(chan struct{})
	go func() {
		for i := range queueEntries + 500 {
			g.Access(site, page("10.0.0."+strconv.Itoa(i%250), "/"))
		}
		// A website with statistics off does not use the queue.
		g.Access(other, page("10.0.0.1", "/"))
		close(done)
	}()
	select {
	case <-done:
	case <-time.After(10 * time.Second):
		t.Fatal("Access waits")
	}
	if got := g.Dropped(); got != 500 {
		t.Errorf("dropped: %d, want 500", got)
	}

	// Run counts the entries of the queue, and writes the day when it stops.
	ctx, cancel := context.WithCancel(context.Background())
	stopped := make(chan struct{})
	go func() {
		g.Run(ctx)
		close(stopped)
	}()
	deadline := time.Now().Add(10 * time.Second)
	for len(g.queue) > 0 && time.Now().Before(deadline) {
		time.Sleep(10 * time.Millisecond)
	}
	cancel()
	<-stopped
	d := readFile(t, filepath.Join(g.Dir, site, "2026-12-06.json"))
	if d.PageViews != queueEntries {
		t.Errorf("page views: %d, want %d", d.PageViews, queueEntries)
	}
}
