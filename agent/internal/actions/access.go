package actions

import (
	"context"
	"errors"
	"net/url"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/edgehooks"
)

// The panel-only mode of a website (docs/edge.md#panel-users-only). The value is part of the edge
// settings of the website (edge.go). The edge hooks give the access cookie and check it
// (edgehooks/access.go).

// accessKeyBytes is the size of the key of the tickets and the cookies.
const accessKeyBytes = 32

// maxSignInURL is the longest address of the sign-in page of the panel.
const maxSignInURL = 2048

// checkAccess checks the panel-only mode of a website. No value: all visitors can open the website.
func checkAccess(a *agentv1.WebsiteAccess) error {
	if a == nil {
		return nil
	}
	if len(a.GetKey()) != accessKeyBytes {
		return errors.New("the key of the panel-only mode must have 32 bytes")
	}
	u, err := url.Parse(a.GetSignInUrl())
	if err != nil || u.Scheme != "https" || u.Host == "" || u.User != nil || u.Fragment != "" || len(a.GetSignInUrl()) > maxSignInURL {
		return errors.New("the sign-in page of the panel-only mode must be an https address")
	}
	return nil
}

// WebsiteAccess gives the panel-only mode of a website to the edge hooks.
func (d *Deps) WebsiteAccess(_ context.Context, websiteID string) (edgehooks.Access, error) {
	site, err := d.State.Get(websiteID)
	if err != nil {
		return edgehooks.Access{}, err
	}
	if site == nil || site.Website == nil {
		return edgehooks.Access{}, edgehooks.ErrUnknownWebsite
	}
	a := site.Website.GetEdge().GetAccess()
	if a == nil {
		return edgehooks.Access{}, edgehooks.ErrNotPanelOnly
	}
	return edgehooks.Access{Key: a.GetKey(), SignInURL: a.GetSignInUrl()}, nil
}
