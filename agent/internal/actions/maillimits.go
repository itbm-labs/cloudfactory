package actions

import (
	"context"
	"fmt"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/stalwart"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// MaxMailLimitDomains is the largest number of mail domains with sending limits on one mail
// server or mail cluster. A request with this number of domains fits in the largest request of
// the agent server, also when each domain has the longest name (253 characters): it is about
// 6.3 MB of the 8 MiB. A larger request would get "resource_exhausted", which the panel sends
// again later, and not a clear error.
const MaxMailLimitDomains = 20000

// SetMailLimits sets the sending limits of the signed-in senders of the mail server. The request
// has all the limits of the server, so the job can run again. On a member of a mail cluster,
// the limits are in the store that all the members share, so they apply to all the members.
func (d *Deps) SetMailLimits(req *agentv1.SetMailLimitsRequest) (jobs.Job, error) {
	server := int(req.GetServerPerHour())
	if server < 0 || server > stalwart.MaxSendLimit {
		return jobs.Job{}, fmt.Errorf("the limit of the server must be from 0 to %d", stalwart.MaxSendLimit)
	}
	if n := len(req.GetDomains()); n > MaxMailLimitDomains {
		return jobs.Job{}, fmt.Errorf("the request has sending limits for %d mail domains: at most %d mail domains of a mail server or a mail cluster can have sending limits", n, MaxMailLimitDomains)
	}
	limits := stalwart.SendLimits{Server: server, Domains: make([]stalwart.DomainLimits, 0, len(req.GetDomains()))}
	for _, l := range req.GetDomains() {
		if err := validate.Domain(l.GetDomain()); err != nil {
			return jobs.Job{}, fmt.Errorf("domain: %w", err)
		}
		mailbox, total := int(l.GetMailboxPerHour()), int(l.GetDomainPerHour())
		if mailbox < 0 || mailbox > stalwart.MaxSendLimit || total < 0 || total > stalwart.MaxSendLimit {
			return jobs.Job{}, fmt.Errorf("the limits of the domain %s must be from 0 to %d", l.GetDomain(), stalwart.MaxSendLimit)
		}
		if mailbox == 0 && total == 0 {
			return jobs.Job{}, fmt.Errorf("the domain %s has no limit: leave it out of the request", l.GetDomain())
		}
		limits.Domains = append(limits.Domains, stalwart.DomainLimits{Domain: l.GetDomain(), Mailbox: mailbox, Total: total})
	}
	// The check of the mail server finds the domains that are two times in the request, and too
	// many different limits.
	if err := limits.Check(); err != nil {
		return jobs.Job{}, err
	}
	return d.mailStep(req.GetJobId(), "Set sending limits", func(ctx context.Context, c *stalwart.Client) error {
		return c.SetSendLimits(ctx, limits)
	}), nil
}
