package visitorstats

import (
	"cmp"
	"errors"
	"maps"
	"slices"
	"strconv"
	"time"
)

// DateLayout is the form of a day in the names of the files and in the requests: a day in UTC.
const DateLayout = "2006-01-02"

// Day is the statistics of a website on one day in UTC, as the file of the day has them.
type Day struct {
	Date      string `json:"date"`
	Requests  int64  `json:"requests"`
	PageViews int64  `json:"pageViews"`
	// Visitors is the estimate of the distinct visitors of the day (sketch).
	Visitors    int64 `json:"visitors"`
	Bytes       int64 `json:"bytes"`
	BotRequests int64 `json:"botRequests"`
	// Status has the exact number of the requests with each status code.
	Status    map[int]int64 `json:"status,omitempty"`
	Pages     []Count       `json:"pages,omitempty"`
	Referrers []Count       `json:"referrers,omitempty"`
	Countries []Count       `json:"countries,omitempty"`
	Browsers  []Count       `json:"browsers,omitempty"`
	Bots      []Count       `json:"bots,omitempty"`
	// Sketch has the registers of the visitor sketch. Only the current day has them: a closed
	// day keeps the estimate only.
	Sketch []byte `json:"sketch,omitempty"`
}

// ClientErrors gives the number of the requests with a status from 400 to 499.
func (d *Day) ClientErrors() int64 { return d.statusRange(400, 500) }

// ServerErrors gives the number of the requests with a status from 500 to 599.
func (d *Day) ServerErrors() int64 { return d.statusRange(500, 600) }

func (d *Day) statusRange(from, to int) int64 {
	var n int64
	for code, c := range d.Status {
		if code >= from && code < to {
			n += c
		}
	}
	return n
}

// live is the current day of a website in memory.
type live struct {
	date                                    string
	requests, pageViews, bytes, botRequests int64
	status                                  map[int]int64
	pages, referrers, countries, browsers   *topK
	bots                                    *topK
	visitors                                *sketch
	// dirty is true when the day changed after the last write of its file.
	dirty bool
}

func newLive(date string) *live {
	return &live{
		date: date, status: map[int]int64{}, visitors: newSketch(),
		pages: newTopK(topCapacity), referrers: newTopK(topCapacity), countries: newTopK(topCapacity),
		browsers: newTopK(topCapacity), bots: newTopK(topCapacity),
	}
}

// liveFrom makes the current day again from its file, after a start of the agent.
func liveFrom(d *Day) (*live, error) {
	s, err := sketchFrom(d.Sketch)
	if err != nil {
		return nil, err
	}
	l := &live{
		date: d.Date, requests: d.Requests, pageViews: d.PageViews, bytes: d.Bytes, botRequests: d.BotRequests,
		status: map[int]int64{}, visitors: s,
		pages: topFrom(topCapacity, d.Pages), referrers: topFrom(topCapacity, d.Referrers), countries: topFrom(topCapacity, d.Countries),
		browsers: topFrom(topCapacity, d.Browsers), bots: topFrom(topCapacity, d.Bots),
	}
	maps.Copy(l.status, d.Status)
	return l, nil
}

// day gives the day for a file or a result. An open day has all its counts and the registers
// of its sketch. A closed day has the top values and the estimate of the visitors only.
func (l *live) day(open bool) Day {
	n := topKept
	if open {
		n = topCapacity
	}
	d := Day{
		Date: l.date, Requests: l.requests, PageViews: l.pageViews, Visitors: l.visitors.estimate(), Bytes: l.bytes, BotRequests: l.botRequests,
		Status: maps.Clone(l.status), Pages: l.pages.top(n), Referrers: l.referrers.top(n), Countries: l.countries.top(n),
		Browsers: l.browsers.top(n), Bots: l.bots.top(n),
	}
	if open {
		d.Sketch = l.visitors.bytes()
	}
	return d
}

// closeDay closes a day of a file: it keeps the estimate of the visitors with no registers,
// and the top values only.
func closeDay(d *Day) {
	if d.Sketch != nil {
		if s, err := sketchFrom(d.Sketch); err == nil {
			d.Visitors = s.estimate()
		}
		d.Sketch = nil
	}
	for _, list := range []*[]Count{&d.Pages, &d.Referrers, &d.Countries, &d.Browsers, &d.Bots} {
		sortCounts(*list)
		if len(*list) > topKept {
			*list = (*list)[:topKept]
		}
	}
}

// Result is the statistics of a website for a range of days.
type Result struct {
	// Days has the totals of each day in the range that has statistics, the oldest first. A day
	// has no lists and no status codes.
	Days      []Day
	Pages     []Count
	Referrers []Count
	Countries []Count
	Browsers  []Count
	Bots      []Count
	// Status has the number of the requests with each status code, by code.
	Status []Count
}

// MaxDays is the largest range of a request, and the number of days that the agent keeps.
const MaxDays = 400

// ErrRange is the error of a range of days that is not valid.
var ErrRange = errors.New("the range of days is not valid: give two days in the form YYYY-MM-DD, the first not after the last, and at most 400 days")

// parseRange checks a range of days and gives the days in it, the oldest first.
func parseRange(from, to string) ([]string, error) {
	f, err1 := time.Parse(DateLayout, from)
	t, err2 := time.Parse(DateLayout, to)
	if err1 != nil || err2 != nil || t.Before(f) || t.Sub(f) >= MaxDays*24*time.Hour {
		return nil, ErrRange
	}
	var days []string
	for d := f; !d.After(t); d = d.AddDate(0, 0, 1) {
		days = append(days, d.Format(DateLayout))
	}
	return days, nil
}

// merge adds the days to a result. The visitors of a range are the sum of the visitors of
// each day: a person who visits on two days counts on each day.
func merge(days []Day) Result {
	var r Result
	sums := make([]map[string]int64, 5)
	for i := range sums {
		sums[i] = map[string]int64{}
	}
	status := map[int]int64{}
	slices.SortFunc(days, func(a, b Day) int { return cmp.Compare(a.Date, b.Date) })
	for _, d := range days {
		for i, list := range [][]Count{d.Pages, d.Referrers, d.Countries, d.Browsers, d.Bots} {
			for _, c := range list {
				sums[i][c.Name] += c.Count
			}
		}
		for code, n := range d.Status {
			status[code] += n
		}
		r.Days = append(r.Days, Day{Date: d.Date, Requests: d.Requests, PageViews: d.PageViews, Visitors: d.Visitors, Bytes: d.Bytes, BotRequests: d.BotRequests})
	}
	top := func(m map[string]int64) []Count {
		out := make([]Count, 0, len(m))
		for name, n := range m {
			out = append(out, Count{Name: name, Count: n})
		}
		sortCounts(out)
		if len(out) > topKept {
			out = out[:topKept]
		}
		return out
	}
	r.Pages, r.Referrers, r.Countries, r.Browsers, r.Bots = top(sums[0]), top(sums[1]), top(sums[2]), top(sums[3]), top(sums[4])
	for _, code := range slices.Sorted(maps.Keys(status)) {
		r.Status = append(r.Status, Count{Name: strconv.Itoa(code), Count: status[code]})
	}
	return r
}
