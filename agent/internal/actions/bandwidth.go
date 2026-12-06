package actions

import (
	"context"
	"errors"
	"log/slog"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The bandwidth block of a website. The panel counts the traffic of each website in the
// calendar month. When a website used the bandwidth of its plan, the panel sends
// SetBandwidthBlock: the edge proxy then answers each request for the domains of the website
// with the status 503 and a page. The panel makes the page with the brand of the customer, and
// sends it with the edge settings of the website (WebsiteEdge.bandwidth_page). With no page
// from the panel, the edge proxy gives caddy.BandwidthPage. The container of the website
// continues to operate, so SFTP, the cron jobs, the terminal and the deploys operate. The
// panel ends the block in the next month, or when the bandwidth limit becomes larger. The end of
// the block empties the page cache of the website.
//
// The state keeps the block with the website (Site.BandwidthBlocked). Each route of the
// website comes from the state (edgeSite): the block stays after a change of the domains, of
// the protection or of the power state, after a runtime change, after a restart of the agent
// (RestoreLocalNames) and after a restart of the server. A stopped website gets the page of a
// stopped website.

// SetBandwidthBlock blocks or unblocks the public web traffic of a website. The container does
// not restart.
func (d *Deps) SetBandwidthBlock(req *agentv1.BandwidthBlockRequest) (jobs.Job, error) {
	if err := errors.Join(validate.ID(req.GetWebsiteId()), validate.UnixUser(req.GetUnixUser()), checkEdge(req.GetEdge())); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), req.GetUnixUser()); err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Set edge proxy routes", Do: func(ctx context.Context) error {
			site, err := d.State.Get(req.GetWebsiteId())
			if err != nil {
				return err
			}
			if site == nil {
				return errors.New("the agent does not know this website")
			}
			ends := site.BandwidthBlocked && !req.GetBlocked()
			site.BandwidthBlocked = req.GetBlocked()
			// The panel sends the current edge settings: a block gets the bandwidth page with
			// the brand of the customer.
			if req.GetEdge() != nil {
				site.Website = withEdge(site.Website, req.GetEdge())
			}
			// A worker and a private website have no route in the edge proxy. The agent keeps
			// the value for a later change of the kind.
			routed := !site.Website.GetWorker() && site.Port != 0
			if routed {
				if err := d.Edge.Apply(ctx, d.edgeSite(site, site.Website)); err != nil {
					return err
				}
			}
			if err := d.State.Put(site); err != nil {
				return err
			}
			// During the block, the route has no purge path and no cache. Thus the purges from
			// the website and from the panel did not remove the pages from before the block,
			// and the end of the block empties the cache of the website.
			if ends && routed && site.Website.GetEdge().GetCache() != nil {
				if err := d.purgeSite(ctx, site); err != nil {
					slog.Warn("purge the page cache of a website", "website", site.ID, "err", err)
				}
			}
			return nil
		}},
	}}, nil
}
