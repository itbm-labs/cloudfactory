package main

import (
	"context"
	"fmt"
	"net/http"
	"net/url"
	"strings"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// imageScanSeverities are the severities of the vulnerabilities, from the most severe.
var imageScanSeverities = []string{"critical", "high", "medium", "low", "negligible", "unknown"}

// startImageScan scans the current version of an image now (docs/image-scans.md). The agent
// scans the image on a website that runs it. show is the command that shows the result.
func (a *app) startImageScan(ctx context.Context, path, name, show string) error {
	var out struct {
		Scan map[string]any `json:"scan"`
		Job  map[string]any `json:"job"`
	}
	if err := a.api.Do(ctx, http.MethodPost, path, nil, nil, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	fmt.Fprintf(a.out, "The vulnerability scan of %s started (job %s). See cf jobs list.\n", name, cell(out.Job["id"]))
	fmt.Fprintf(a.out, "When the job is complete, run: %s\n", show)
	return nil
}

// showImageScan shows the last scan of the version of an image: summary is the "imageScan" of
// the image, or nil when the version has no scan.
func (a *app) showImageScan(ctx context.Context, summary any) error {
	s, ok := summary.(map[string]any)
	if !ok || s["id"] == nil {
		return fmt.Errorf("the current version of this image has no vulnerability scan")
	}
	var scan map[string]any
	if err := a.api.Do(ctx, http.MethodGet, "/image-scans/"+url.PathEscape(cell(s["id"])), nil, nil, &scan); err != nil {
		return err
	}
	return a.printImageScan(scan)
}

// printImageScan shows the result of a scan: the number of vulnerabilities of each severity,
// and the most severe vulnerabilities.
func (a *app) printImageScan(s map[string]any) error {
	if a.json {
		return a.printJSON(s)
	}
	fmt.Fprintf(a.out, "State:         %s\n", cell(s["state"]))
	if s["scannedAt"] != nil {
		fmt.Fprintf(a.out, "Scanned:       %s with %s, database of %s\n", cell(s["scannedAt"]), cell(s["scanner"]), cell(s["databaseBuiltAt"]))
	}
	fmt.Fprintf(a.out, "System:        %s\nImage:         %s\n", cell(s["distro"]), cell(s["digest"]))
	if s["state"] == "failed" {
		fmt.Fprintf(a.out, "Error:         %s\n", cell(s["error"]))
	}
	counts, ok := s["counts"].(map[string]any)
	if !ok {
		fmt.Fprintln(a.out, "The image has no complete scan yet.")
		return nil
	}
	parts := make([]string, len(imageScanSeverities))
	for n, sev := range imageScanSeverities {
		parts[n] = fmt.Sprintf("%s %s", sev, cell(counts[sev]))
	}
	fmt.Fprintf(a.out, "Found:         %s\n", strings.Join(parts, ", "))
	fmt.Fprintf(a.out, "Fixable:       %s\nExploited:     %s (known exploited)\n", cell(s["fixable"]), cell(s["exploited"]))
	rows, _ := s["findings"].([]any)
	if len(rows) == 0 {
		return nil
	}
	table := make([]map[string]any, 0, len(rows))
	for _, r := range rows {
		if f, ok := r.(map[string]any); ok {
			table = append(table, f)
		}
	}
	fmt.Fprintln(a.out)
	a.table(table, []string{"id", "severity", "package", "version", "fixedIn", "exploited"})
	if s["truncated"] == true {
		fmt.Fprintf(a.out, "The list has the %d most severe of the %s vulnerabilities.\n", len(table), cell(s["total"]))
	}
	return nil
}

// findImage gets an image of the administrators by its ID, with the summary of its scan.
func (a *app) findImage(ctx context.Context, id string) (map[string]any, error) {
	rows, err := client.All[map[string]any](ctx, a.api, "/images", nil)
	if err != nil {
		return nil, err
	}
	for _, i := range rows {
		if i["id"] == id {
			return i, nil
		}
	}
	return nil, fmt.Errorf("there is no image %s. See cf images list", id)
}
