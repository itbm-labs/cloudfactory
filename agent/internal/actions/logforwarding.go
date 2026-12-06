package actions

import (
	"context"
	"errors"
	"io"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/logship"
	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// Log forwarding (docs/log-forwarding.md). The worker keeps the forwarders of each website in
// a file of its own (logship.Manager), and sends the new entries of the access log and of the
// log of the containers to them.

// errNoLogShip is the error of an agent that has no log forwarding, for example in a test.
var errNoLogShip = errors.New("this agent has no log forwarding")

// logForwarder gives a forwarder of the panel as the agent keeps it.
func logForwarder(f *agentv1.LogForwarder) logship.Forwarder {
	c := f.GetCredentials()
	return logship.Forwarder{
		ID: f.GetId(), Kind: f.GetKind(), URL: f.GetUrl(), Sources: f.GetSources(), Enabled: f.GetEnabled(),
		Credentials: logship.Credentials{
			Username: c.GetUsername(), Password: c.GetPassword(), Token: c.GetToken(), Tenant: c.GetTenant(),
			HeaderName: c.GetHeaderName(), HeaderValue: c.GetHeaderValue(),
		},
	}
}

// SetLogForwarding replaces the log forwarders of a website.
func (d *Deps) SetLogForwarding(req *agentv1.SetLogForwardingRequest) (jobs.Job, error) {
	site := logship.Site{WebsiteID: req.GetWebsiteId(), WebsiteName: req.GetWebsiteName(), UnixUser: req.GetUnixUser()}
	for _, f := range req.GetForwarders() {
		site.Forwarders = append(site.Forwarders, logForwarder(f))
	}
	if err := site.Check(); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(site.WebsiteID, site.UnixUser); err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: site.WebsiteID, Steps: []jobs.Step{
		{Name: "Save the log forwarders", Do: func(context.Context) error {
			if d.LogShip == nil {
				return errNoLogShip
			}
			// An empty list can remove the forwarders of a website that this server does not have.
			if len(site.Forwarders) > 0 {
				if _, err := d.knownSite(site.WebsiteID); err != nil {
					return err
				}
			}
			return d.LogShip.Set(site)
		}},
	}}, nil
}

// GetLogForwarding gives the state of the forwarders of a website.
func (d *Deps) GetLogForwarding(_ context.Context, req *agentv1.GetLogForwardingRequest) (*agentv1.LogForwardingState, error) {
	if err := validate.ID(req.GetWebsiteId()); err != nil {
		return nil, &InvalidError{err}
	}
	out := &agentv1.LogForwardingState{}
	if d.LogShip == nil {
		return out, nil
	}
	for _, s := range d.LogShip.States(req.GetWebsiteId()) {
		st := &agentv1.LogForwarderState{Id: s.ID, Sent: s.Sent, Dropped: s.Dropped, LastError: s.LastError}
		if !s.LastSentAt.IsZero() {
			st.LastSentAt = s.LastSentAt.UTC().Format(time.RFC3339)
		}
		out.Forwarders = append(out.Forwarders, st)
	}
	return out, nil
}

// TestLogForwarder sends one test entry to a forwarder. The result has the error of the
// destination. A request that is not valid is an error.
func (d *Deps) TestLogForwarder(ctx context.Context, req *agentv1.TestLogForwarderRequest) (*agentv1.TestLogForwarderResult, error) {
	if req.GetForwarder() == nil {
		return nil, &InvalidError{errors.New("the request has no log forwarder")}
	}
	f := logForwarder(req.GetForwarder())
	if err := errors.Join(validate.ID(req.GetWebsiteId()), validate.WebsiteName(req.GetWebsiteName()), f.Check()); err != nil {
		return nil, &InvalidError{err}
	}
	if d.LogShip == nil {
		return nil, errNoLogShip
	}
	if err := d.LogShip.Test(ctx, req.GetWebsiteId(), req.GetWebsiteName(), f); err != nil {
		return &agentv1.TestLogForwarderResult{Error: err.Error()}, nil
	}
	return &agentv1.TestLogForwarderResult{}, nil
}

// FollowContainerLog writes the new lines of the log of the containers of a website to out
// until ctx ends (logship.Manager.Follow). The command runs as the Unix user of the website,
// because only that user can read the file. The root helper permits each program as a website
// user, so this adds no form to its policy.
func (d *Deps) FollowContainerLog(ctx context.Context, unixUser string, out io.Writer) error {
	if err := validate.UnixUser(unixUser); err != nil {
		return err
	}
	return d.Run.Stream(ctx, nil, out, "runuser", "-u", unixUser, "--", d.agentBinary(), sitelogs.FollowCommand, d.logFile(unixUser))
}

// removeLogForwarding stops the forwarders of a website that the agent removes.
func (d *Deps) removeLogForwarding(websiteID string) error {
	if d.LogShip == nil {
		return nil
	}
	return d.LogShip.Remove(websiteID)
}
