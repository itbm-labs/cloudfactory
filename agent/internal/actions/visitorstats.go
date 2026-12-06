package actions

import (
	"context"
	"errors"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
	"github.com/itbm/cloudfactory/agent/internal/visitorstats"
)

// Visitor statistics (docs/visitor-statistics.md). The worker counts the entries of the access
// log of each website that has statistics on (visitorstats.Aggregator), and keeps one file for
// each day.

// errNoVisitorStats is the error of an agent that has no visitor statistics, for example in a
// test.
var errNoVisitorStats = errors.New("this agent has no visitor statistics")

// SetVisitorStats turns the statistics of a website on or off. Off removes the days of the
// website.
func (d *Deps) SetVisitorStats(req *agentv1.SetVisitorStatsRequest) (jobs.Job, error) {
	id := req.GetWebsiteId()
	if err := validate.ID(id); err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: id, Steps: []jobs.Step{
		{Name: "Set visitor statistics", Do: func(context.Context) error {
			if d.VisitorStats == nil {
				return errNoVisitorStats
			}
			// Off can remove the days of a website that this server does not have.
			if req.GetEnabled() {
				if _, err := d.knownSite(id); err != nil {
					return err
				}
			}
			return d.VisitorStats.Set(id, req.GetEnabled())
		}},
	}}, nil
}

// GetVisitorStats gives the statistics of a website for a range of days.
func (d *Deps) GetVisitorStats(_ context.Context, req *agentv1.GetVisitorStatsRequest) (*agentv1.VisitorStats, error) {
	id := req.GetWebsiteId()
	if err := validate.ID(id); err != nil {
		return nil, &InvalidError{err}
	}
	if d.VisitorStats == nil {
		return nil, errNoVisitorStats
	}
	r, err := d.VisitorStats.Stats(id, req.GetFrom(), req.GetTo())
	if errors.Is(err, visitorstats.ErrRange) {
		return nil, &InvalidError{err}
	}
	if err != nil {
		return nil, err
	}
	out := &agentv1.VisitorStats{
		Enabled: d.VisitorStats.IsEnabled(id), Dropped: d.VisitorStats.Dropped(),
		Pages: visitorCounts(r.Pages), Referrers: visitorCounts(r.Referrers), Countries: visitorCounts(r.Countries),
		Browsers: visitorCounts(r.Browsers), Bots: visitorCounts(r.Bots), StatusCodes: visitorCounts(r.Status),
	}
	if d.Geo != nil {
		out.CountryDatabase = d.Geo.Database()
	}
	for _, day := range r.Days {
		out.Days = append(out.Days, &agentv1.VisitorStatsDay{
			Date: day.Date, Requests: day.Requests, PageViews: day.PageViews, Visitors: day.Visitors, Bytes: day.Bytes, BotRequests: day.BotRequests,
		})
	}
	return out, nil
}

func visitorCounts(list []visitorstats.Count) []*agentv1.VisitorStatsCount {
	out := make([]*agentv1.VisitorStatsCount, 0, len(list))
	for _, c := range list {
		out = append(out, &agentv1.VisitorStatsCount{Name: c.Name, Count: c.Count})
	}
	return out
}

// removeVisitorStats removes the days of a website that the agent removes.
func (d *Deps) removeVisitorStats(websiteID string) error {
	if d.VisitorStats == nil {
		return nil
	}
	return d.VisitorStats.Remove(websiteID)
}
