package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"text/tabwriter"
	"time"
)

// The limits of "cf stats": the API gives at most maxStatsDays days, and the report shows the
// table of the days for at most statsDayRows days and the first statsTopRows rows of each list.
const (
	maxStatsDays = 400
	statsDayRows = 31
	statsTopRows = 10
)

// statsCount is an item of a list of the visitor statistics: a page, a referrer, a country, a
// browser, a status code or a robot.
type statsCount struct {
	Name  string `json:"name"`
	Count int64  `json:"count"`
}

// visitorStats is the answer of GET /websites/{id}/visitor-stats (docs/visitor-statistics.md).
type visitorStats struct {
	Enabled bool   `json:"enabled"`
	Allowed bool   `json:"allowed"`
	From    string `json:"from"`
	To      string `json:"to"`
	Days    []struct {
		Date        string `json:"date"`
		Requests    int64  `json:"requests"`
		PageViews   int64  `json:"pageViews"`
		Visitors    int64  `json:"visitors"`
		Bytes       int64  `json:"bytes"`
		BotRequests int64  `json:"botRequests"`
	} `json:"days"`
	Totals struct {
		Requests     int64 `json:"requests"`
		PageViews    int64 `json:"pageViews"`
		Visitors     int64 `json:"visitors"`
		Bytes        int64 `json:"bytes"`
		BotRequests  int64 `json:"botRequests"`
		ClientErrors int64 `json:"clientErrors"`
		ServerErrors int64 `json:"serverErrors"`
	} `json:"totals"`
	Pages              []statsCount `json:"pages"`
	Referrers          []statsCount `json:"referrers"`
	Countries          []statsCount `json:"countries"`
	Browsers           []statsCount `json:"browsers"`
	Bots               []statsCount `json:"bots"`
	StatusCodes        []statsCount `json:"statusCodes"`
	CountryAttribution *struct {
		Text    string `json:"text"`
		URL     string `json:"url"`
		License string `json:"license"`
	} `json:"countryAttribution"`
}

// stats runs "cf stats WEBSITE [--days N]" and "cf stats on|off WEBSITE".
func (a *app) stats(ctx context.Context, first string, args []string) error {
	if first == "on" || first == "off" {
		if err := need(args, 1, "a website"); err != nil {
			return err
		}
		w, err := a.api.FindWebsite(ctx, args[0])
		if err != nil {
			return err
		}
		return a.change(ctx, http.MethodPut, "/websites/"+w.ID+"/visitor-stats", map[string]any{"enabled": first == "on"})
	}
	if first == "" {
		return errors.New("give a website, or on or off and a website")
	}
	fs := flag.NewFlagSet("stats", flag.ContinueOnError)
	fs.SetOutput(a.err)
	days := fs.Int("days", 0, "the number of days to today (UTC), from 1 to 400; the default is 30")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if *days < 0 || *days > maxStatsDays || (*days == 0 && isFlagSet(fs, "days")) {
		return fmt.Errorf("--days must be from 1 to %d", maxStatsDays)
	}
	w, err := a.api.FindWebsite(ctx, first)
	if err != nil {
		return err
	}
	q := url.Values{}
	if *days > 0 {
		today := time.Now().UTC()
		q.Set("from", today.AddDate(0, 0, 1-*days).Format(time.DateOnly))
		q.Set("to", today.Format(time.DateOnly))
	}
	var s visitorStats
	if err := a.api.Do(ctx, http.MethodGet, "/websites/"+w.ID+"/visitor-stats", q, nil, &s); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(s)
	}
	a.printStats(w.Name, &s)
	return nil
}

func isFlagSet(fs *flag.FlagSet, name string) bool {
	set := false
	fs.Visit(func(f *flag.Flag) { set = set || f.Name == name })
	return set
}

// printStats writes the short text report of "cf stats".
func (a *app) printStats(website string, s *visitorStats) {
	if !s.Enabled {
		fmt.Fprintf(a.out, "Visitor statistics are off for %s.\n", website)
		if s.Allowed {
			fmt.Fprintf(a.out, "Turn them on with: cf stats on %s\n", website)
		} else {
			fmt.Fprintln(a.out, "The plan of the website does not include visitor statistics.")
		}
		return
	}
	fmt.Fprintf(a.out, "Visitor statistics of %s, %s to %s (UTC)\n\n", website, s.From, s.To)
	t := s.Totals
	if t.Requests == 0 {
		fmt.Fprintln(a.out, "No requests in this range. The server counts the requests from the time that the statistics are on.")
		return
	}
	tw := tabwriter.NewWriter(a.out, 0, 4, 2, ' ', 0)
	fmt.Fprintf(tw, "Page views\t%s\n", thousands(t.PageViews))
	fmt.Fprintf(tw, "Unique visitors\t%s (the sum of the unique visitors of each day)\n", thousands(t.Visitors))
	fmt.Fprintf(tw, "Requests\t%s\n", thousands(t.Requests))
	fmt.Fprintf(tw, "Data sent\t%s\n", size(float64(t.Bytes)))
	fmt.Fprintf(tw, "Client errors\t%s (4xx)\n", share(t.ClientErrors, t.Requests))
	fmt.Fprintf(tw, "Server errors\t%s (5xx)\n", share(t.ServerErrors, t.Requests))
	fmt.Fprintf(tw, "Robot requests\t%s (%s of the requests)\n", thousands(t.BotRequests), share(t.BotRequests, t.Requests))
	tw.Flush()

	if len(s.Days) <= statsDayRows {
		fmt.Fprintln(a.out)
		tw = tabwriter.NewWriter(a.out, 0, 4, 2, ' ', tabwriter.AlignRight)
		fmt.Fprintln(tw, "DAY\tPAGE VIEWS\tVISITORS\tREQUESTS\tROBOTS\t")
		for _, d := range s.Days {
			fmt.Fprintf(tw, "%s\t%s\t%s\t%s\t%s\t\n", d.Date, thousands(d.PageViews), thousands(d.Visitors), thousands(d.Requests), thousands(d.BotRequests))
		}
		tw.Flush()
	}

	a.printTop("Pages", s.Pages, t.PageViews)
	a.printTop("Referrers", s.Referrers, t.PageViews)
	a.printTop("Countries", s.Countries, t.PageViews)
	a.printTop("Browsers", s.Browsers, t.PageViews)
	a.printTop("Status codes", s.StatusCodes, t.Requests)
	a.printTop("Robots", s.Bots, t.BotRequests)
	fmt.Fprintln(a.out)
	if c := s.CountryAttribution; c != nil {
		fmt.Fprintf(a.out, "Country data: %s (%s, %s).\n", c.Text, c.URL, c.License)
	}
	fmt.Fprintln(a.out, "Robots are not in the page views, the visitors, the pages, the referrers, the countries and the browsers. Use --json for all the data.")
}

// printTop writes the first rows of a list, with the share of each row of the total.
func (a *app) printTop(title string, items []statsCount, total int64) {
	if len(items) == 0 {
		return
	}
	fmt.Fprintf(a.out, "\n%s:\n", title)
	tw := tabwriter.NewWriter(a.out, 0, 4, 2, ' ', tabwriter.AlignRight)
	for _, c := range items[:min(len(items), statsTopRows)] {
		fmt.Fprintf(tw, "\t%s\t%s\t  %s\n", thousands(c.Count), share(c.Count, total), oneLine(c.Name))
	}
	tw.Flush()
	if len(items) > statsTopRows {
		fmt.Fprintf(a.out, "  and %s more\n", thousands(int64(len(items)-statsTopRows)))
	}
}

// thousands gives a number with a comma between each group of three digits: "94,415".
func thousands(n int64) string {
	s := strconv.FormatInt(n, 10)
	start := 0
	if n < 0 {
		start = 1
	}
	for i := len(s) - 3; i > start; i -= 3 {
		s = s[:i] + "," + s[i:]
	}
	return s
}

// share gives a part of a total in percent: "3.2%", or "<0.1%" for a small part that is not 0.
func share(part, total int64) string {
	if total <= 0 || part <= 0 {
		return "0%"
	}
	p := float64(part) / float64(total) * 100
	if p < 0.1 {
		return "<0.1%"
	}
	return strconv.FormatFloat(p, 'f', 1, 64) + "%"
}
