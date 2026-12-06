package actions

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/visitorstats"
)

// visitorStats gives the worker visitor statistics that keep their files in a directory of the
// test.
func visitorStats(t *testing.T, d *Deps) string {
	t.Helper()
	dir := filepath.Join(t.TempDir(), "stats")
	d.VisitorStats = &visitorstats.Aggregator{Dir: dir}
	if err := d.VisitorStats.Load(); err != nil {
		t.Fatal(err)
	}
	return dir
}

func TestSetVisitorStatsTurnsTheStatisticsOnAndOff(t *testing.T) {
	d, _, _ := deps(t)
	dir := visitorStats(t, d)
	on := &agentv1.SetVisitorStatsRequest{JobId: jobID, WebsiteId: websiteID, Enabled: true}
	// The website is not on this server: the job fails.
	if err := run(t)(d.SetVisitorStats(on)); !errors.Is(err, ErrUnknownWebsite) {
		t.Errorf("an unknown website: %v", err)
	}
	if _, err := d.SetVisitorStats(&agentv1.SetVisitorStatsRequest{JobId: jobID, WebsiteId: "../x", Enabled: true}); err == nil {
		t.Error("a website ID that is not valid: accepted")
	}
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	job, err := d.SetVisitorStats(on)
	if err != nil {
		t.Fatal(err)
	}
	if job.Key != websiteID || len(job.Steps) != 1 || job.Steps[0].Name != "Set visitor statistics" {
		t.Errorf("job = %+v", job)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	if !d.VisitorStats.IsEnabled(websiteID) {
		t.Fatal("the statistics are off")
	}
	stats, err := d.GetVisitorStats(context.Background(), &agentv1.GetVisitorStatsRequest{WebsiteId: websiteID, From: "2020-01-01", To: "2020-01-31"})
	if err != nil || !stats.GetEnabled() || len(stats.GetDays()) != 0 {
		t.Errorf("an old range: %v %v", stats, err)
	}
	var invalid *InvalidError
	if _, err := d.GetVisitorStats(context.Background(), &agentv1.GetVisitorStatsRequest{WebsiteId: websiteID, From: "2026-12-07", To: "2026-12-06"}); !errors.As(err, &invalid) {
		t.Errorf("a range that is not valid: %v", err)
	}
	if _, err := d.GetVisitorStats(context.Background(), &agentv1.GetVisitorStatsRequest{WebsiteId: "x", From: "2026-12-06", To: "2026-12-06"}); !errors.As(err, &invalid) {
		t.Errorf("a website ID that is not valid: %v", err)
	}

	// Off removes the files of the website.
	if err := run(t)(d.SetVisitorStats(&agentv1.SetVisitorStatsRequest{JobId: jobID2, WebsiteId: websiteID})); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(dir, websiteID)); !os.IsNotExist(err) {
		t.Errorf("the files are there: %v", err)
	}
}

func TestTheRemovalOfAWebsiteRemovesItsStatistics(t *testing.T) {
	d, _, _ := deps(t)
	dir := visitorStats(t, d)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.SetVisitorStats(&agentv1.SetVisitorStatsRequest{JobId: jobID2, WebsiteId: websiteID, Enabled: true})); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(dir, websiteID)); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.DeleteWebsite(&agentv1.DeleteWebsiteRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2"})); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(dir, websiteID)); !os.IsNotExist(err) {
		t.Errorf("the statistics are there after the removal of the website: %v", err)
	}
	if d.VisitorStats.IsEnabled(websiteID) {
		t.Error("the website has statistics on after its removal")
	}
}

func TestAnAgentWithNoVisitorStatistics(t *testing.T) {
	d, _, _ := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.SetVisitorStats(&agentv1.SetVisitorStatsRequest{JobId: jobID2, WebsiteId: websiteID, Enabled: true})); !errors.Is(err, errNoVisitorStats) {
		t.Errorf("set: %v", err)
	}
	if _, err := d.GetVisitorStats(context.Background(), &agentv1.GetVisitorStatsRequest{WebsiteId: websiteID, From: "2026-12-06", To: "2026-12-06"}); !errors.Is(err, errNoVisitorStats) {
		t.Errorf("get: %v", err)
	}
	// The removal of a website works with no statistics.
	if err := run(t)(d.DeleteWebsite(&agentv1.DeleteWebsiteRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2"})); err != nil {
		t.Fatal(err)
	}
}
