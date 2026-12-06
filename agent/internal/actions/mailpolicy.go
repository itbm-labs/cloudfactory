package actions

import (
	"context"
	"fmt"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/stalwart"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// mailMaxSenderRules is the largest number of sender rules of one mail domain. The panel has a
// lower limit.
const mailMaxSenderRules = 1000

// SetMailDomainPolicy sets the catch-all address and the sender rules of a mail domain. The
// request has all rules of the domain, so the job can run again.
func (d *Deps) SetMailDomainPolicy(req *agentv1.SetMailDomainPolicyRequest) (jobs.Job, error) {
	domain, catchAll := req.GetDomain(), req.GetCatchAll()
	if err := validate.Domain(domain); err != nil {
		return jobs.Job{}, fmt.Errorf("domain: %w", err)
	}
	if catchAll != "" {
		if err := validate.MailLocalPart(catchAll); err != nil {
			return jobs.Job{}, fmt.Errorf("catch-all address: %w", err)
		}
	}
	if len(req.GetSenderRules()) > mailMaxSenderRules {
		return jobs.Job{}, fmt.Errorf("a mail domain has at most %d sender rules", mailMaxSenderRules)
	}
	rules := make([]stalwart.SenderRule, 0, len(req.GetSenderRules()))
	for _, r := range req.GetSenderRules() {
		if r.GetLocalPart() != "" {
			if err := validate.MailLocalPart(r.GetLocalPart()); err != nil {
				return jobs.Job{}, fmt.Errorf("the mailbox of a sender rule: %w", err)
			}
		}
		if err := validate.MailSender(r.GetSender()); err != nil {
			return jobs.Job{}, fmt.Errorf("the sender of a sender rule: %w", err)
		}
		rules = append(rules, stalwart.SenderRule{LocalPart: r.GetLocalPart(), Sender: r.GetSender(), Allow: r.GetAllow()})
	}
	step := func(name string, do func(ctx context.Context, c *stalwart.Client) error) jobs.Step {
		return jobs.Step{Name: name, Do: func(ctx context.Context) error {
			c, err := d.mailClient(ctx)
			if err != nil {
				return err
			}
			return do(ctx, c)
		}}
	}
	return jobs.Job{ID: req.GetJobId(), Key: mailKey, Steps: []jobs.Step{
		step("Set catch-all address", func(ctx context.Context, c *stalwart.Client) error {
			return c.SetCatchAll(ctx, domain, catchAll)
		}),
		step("Set sender rules", func(ctx context.Context, c *stalwart.Client) error {
			return c.SetSenderRules(ctx, domain, rules)
		}),
	}}, nil
}
