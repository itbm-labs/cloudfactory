package actions

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"strings"
	"unicode/utf8"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
	"google.golang.org/protobuf/proto"
)

// The settings of a website in the edge proxy that are not its protection (docs/edge.md): the
// maintenance mode, the page of a stopped website, the page of a bandwidth block
// (bandwidth.go), the page cache (cache.go), the panel-only mode (access.go) and the static copy
// (static.go). The panel adds the current value to each job with the website, as for the
// protection (security.go). SetWebsiteEdge changes only the edge route.

// checkEdge checks the settings of a website in the edge proxy. No value is the defaults.
func checkEdge(e *agentv1.WebsiteEdge) error {
	if e == nil {
		return nil
	}
	errs := []error{
		checkPage("page of a stopped website", e.GetStoppedPage()),
		checkPage("page of a bandwidth block", e.GetBandwidthPage()),
		checkCache(e.GetCache()),
		checkAccess(e.GetAccess()),
	}
	if m := e.GetMaintenance(); m != nil {
		if len(m.GetAllow()) > validate.MaxIpRules {
			errs = append(errs, fmt.Errorf("a list of IP addresses can have %d values", validate.MaxIpRules))
		}
		for _, v := range m.GetAllow() {
			if _, err := ipRange(v); err != nil {
				errs = append(errs, err)
			}
		}
		errs = append(errs, checkPage("maintenance page", m.GetPage()))
	}
	return errors.Join(errs...)
}

// checkPage checks a page from the panel. An empty page is the built-in page.
func checkPage(what, page string) error {
	if len(page) > validate.MaxEdgePageBytes {
		return fmt.Errorf("the %s has more than %d bytes", what, validate.MaxEdgePageBytes)
	}
	if !utf8.ValidString(page) {
		return fmt.Errorf("the %s is not UTF-8", what)
	}
	return nil
}

// applyEdge puts the settings of a website in the edge route. The values are checked.
func applyEdge(s *caddy.Site, e *agentv1.WebsiteEdge) {
	s.StoppedPage = e.GetStoppedPage()
	s.BandwidthPage = e.GetBandwidthPage()
	s.Cache = edgeCache(e.GetCache())
	s.PanelOnly = e.GetAccess() != nil && !e.GetAccess().GetStaticCopy()
	s.StaticCopy = e.GetAccess().GetStaticCopy()
	m := e.GetMaintenance()
	if m == nil {
		return
	}
	s.Maintenance = &caddy.Maintenance{Page: m.GetPage()}
	for _, v := range m.GetAllow() {
		if p, err := ipRange(v); err == nil {
			s.Maintenance.Allow = append(s.Maintenance.Allow, p.String())
		}
	}
}

// withEdge gives a copy of a website with other settings in the edge proxy.
func withEdge(w *agentv1.Website, e *agentv1.WebsiteEdge) *agentv1.Website {
	c := proto.Clone(w).(*agentv1.Website)
	c.Edge = e
	return c
}

// SetWebsiteEdge changes the settings of a website in the edge proxy. The container of the
// website does not restart.
func (d *Deps) SetWebsiteEdge(req *agentv1.SetWebsiteEdgeRequest) (jobs.Job, error) {
	if err := errors.Join(validate.ID(req.GetWebsiteId()), validate.UnixUser(req.GetUnixUser()), checkEdge(req.GetEdge())); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), req.GetUnixUser()); err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Set edge proxy settings", Do: func(ctx context.Context) error {
			site, err := d.State.Get(req.GetWebsiteId())
			if err != nil {
				return err
			}
			if site == nil {
				return errors.New("the agent does not know this website")
			}
			w := withEdge(site.Website, req.GetEdge())
			// A worker and a private website have no route in the edge proxy. The agent keeps
			// the value for a later change of the kind.
			if !w.GetWorker() && site.Port != 0 {
				if err := d.Edge.Apply(ctx, d.edgeSite(site, w)); err != nil {
					return err
				}
			}
			before := site.Website.GetEdge()
			site.Website = w
			if err := d.State.Put(site); err != nil {
				return err
			}
			// A change of the page cache empties the cache of the website: the pages from
			// before can have a longer time, or be on a path that the cache excludes now. The
			// start and the end of the maintenance mode also empty it, because the allowed
			// addresses change the website in maintenance mode. So do the start and the end of
			// the static copy: the cache has the pages of the copy or of the website.
			if !proto.Equal(before.GetCache(), w.GetEdge().GetCache()) || (before.GetMaintenance() == nil) != (w.GetEdge().GetMaintenance() == nil) ||
				before.GetAccess().GetStaticCopy() != w.GetEdge().GetAccess().GetStaticCopy() {
				if err := d.purgeSite(ctx, site); err != nil {
					slog.Warn("purge the page cache of a website", "website", site.ID, "err", err)
				}
			}
			d.syncCachePlugin(ctx, site)
			return nil
		}},
	}}, nil
}

// defaultPageMark is in the first page of each new website. The WordPress install finds the
// page with it (wpDefaultPage), and replaces it.
const defaultPageMark = "// " + wpDefaultPage + ". Upload your files to replace it."

// checkDefaultPage checks the first page of a new website from the panel. The agent puts the
// page in index.php, so it must not have a PHP tag: the brand texts of a reseller are not code
// of the website.
func checkDefaultPage(page string) error {
	if err := checkPage("first page of the website", page); err != nil {
		return err
	}
	if strings.Contains(page, "<?") {
		return errors.New("the first page of the website must not have a PHP tag")
	}
	return nil
}

// defaultPageFile gives the index.php of the first page of a new PHP website: the page from the
// panel, or the built-in page.
func defaultPageFile(page string) string {
	if page == "" {
		return defaultPage
	}
	return "<?php\n" + defaultPageMark + "\nheader('Content-Type: text/html; charset=utf-8');\n?>" + page
}
