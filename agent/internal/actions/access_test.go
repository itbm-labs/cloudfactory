package actions

import (
	"context"
	"errors"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/edgehooks"
)

func panelOnlySettings() *agentv1.WebsiteEdge {
	return &agentv1.WebsiteEdge{
		Cache:  &agentv1.WebsiteCache{TtlSeconds: 600},
		Access: &agentv1.WebsiteAccess{Key: []byte("0123456789abcdef0123456789abcdef"), SignInUrl: "https://panel.example/websites/W/open"},
	}
}

// A panel-only website has the access check in its route, and the edge hooks get its key.
func TestSetWebsiteEdgeAllowsOnlyPanelUsers(t *testing.T) {
	d, _, edge := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	if _, err := d.WebsiteAccess(context.Background(), websiteID); !errors.Is(err, edgehooks.ErrNotPanelOnly) {
		t.Errorf("a public website: %v", err)
	}
	if err := run(t)(d.SetWebsiteEdge(&agentv1.SetWebsiteEdgeRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Edge: panelOnlySettings()})); err != nil {
		t.Fatal(err)
	}
	if !edge.sites[websiteID].PanelOnly {
		t.Error("the route lets all visitors in")
	}
	a, err := d.WebsiteAccess(context.Background(), websiteID)
	if err != nil || string(a.Key) != "0123456789abcdef0123456789abcdef" || a.SignInURL != "https://panel.example/websites/W/open" {
		t.Errorf("access = %+v, %v", a, err)
	}
	if _, err := d.WebsiteAccess(context.Background(), "01UNKNOWN00000000000000000"); !errors.Is(err, edgehooks.ErrUnknownWebsite) {
		t.Errorf("an unknown website: %v", err)
	}
}

func TestTheAgentRefusesAPanelOnlyModeThatIsNotCorrect(t *testing.T) {
	for name, a := range map[string]*agentv1.WebsiteAccess{
		"short key":   {Key: []byte("short"), SignInUrl: "https://panel.example/open"},
		"no address":  {Key: make([]byte, 32)},
		"http":        {Key: make([]byte, 32), SignInUrl: "http://panel.example/open"},
		"user":        {Key: make([]byte, 32), SignInUrl: "https://a:b@panel.example/open"},
		"not a URL":   {Key: make([]byte, 32), SignInUrl: "https://panel example/open"},
		"long":        {Key: make([]byte, 32), SignInUrl: "https://panel.example/" + string(make([]byte, 2048))},
		"no host":     {Key: make([]byte, 32), SignInUrl: "https:///open"},
		"with a hash": {Key: make([]byte, 32), SignInUrl: "https://panel.example/open#x"},
	} {
		if err := checkEdge(&agentv1.WebsiteEdge{Access: a}); err == nil {
			t.Errorf("%s: no error", name)
		}
	}
	if err := checkEdge(panelOnlySettings()); err != nil {
		t.Error(err)
	}
}
