package main

import (
	"context"
	"fmt"
	"net/http"
	"strings"
)

// The static copy of a WordPress site (docs/edge.md#static-copy). Staatic makes the copy, and
// the edge proxy gives it to the visitors with no PHP.

func (a *app) staticCopy(ctx context.Context, sub string, args []string) error {
	if err := need(args, 1, "a website"); err != nil {
		return err
	}
	w, err := a.api.FindWebsite(ctx, args[0])
	if err != nil {
		return err
	}
	base := "/websites/" + w.ID + "/static-copy"
	switch sub {
	case "show", "get":
		var state struct {
			StaticCopy struct {
				Serving        bool    `json:"serving"`
				PublishedAt    *string `json:"publishedAt"`
				Files          *int    `json:"files"`
				DestinationURL string  `json:"destinationUrl"`
			} `json:"staticCopy"`
			WordPress bool `json:"wordpress"`
			PanelOnly bool `json:"panelOnly"`
		}
		if err := a.api.Do(ctx, http.MethodGet, base, nil, nil, &state); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(state)
		}
		s := state.StaticCopy
		switch {
		case !state.WordPress:
			fmt.Fprintln(a.out, "Static copy: none. The website has no WordPress site that is ready.")
		case s.PublishedAt == nil:
			fmt.Fprintln(a.out, "Static copy: none. Publish it first.")
		default:
			files := 0
			if s.Files != nil {
				files = *s.Files
			}
			fmt.Fprintf(a.out, "Static copy: published %s, %d files, for %s\n", *s.PublishedAt, files, s.DestinationURL)
		}
		switch {
		case s.Serving && state.PanelOnly:
			fmt.Fprintln(a.out, "Visitors: only panel users can open the website, so the visitors do not get the copy.")
		case s.Serving && s.PublishedAt != nil:
			fmt.Fprintln(a.out, "Visitors: they get the static copy. Open WordPress with cf static-copy open.")
		default:
			fmt.Fprintln(a.out, "Visitors: they get WordPress.")
		}
		return nil
	case "publish":
		return a.change(ctx, http.MethodPost, base+"/publish", nil)
	case "on":
		return a.change(ctx, http.MethodPatch, base, map[string]any{"serving": true})
	case "off":
		return a.change(ctx, http.MethodPatch, base, map[string]any{"serving": false})
	case "open":
		path := "/wp-admin/"
		if len(args) > 1 {
			path = args[1]
			if !strings.HasPrefix(path, "/") {
				path = "/" + path
			}
		}
		var out struct {
			URL string `json:"url"`
		}
		body := map[string]any{"to": "https://" + w.Name + path}
		if err := a.api.Do(ctx, http.MethodPost, "/websites/"+w.ID+"/access/ticket", nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintln(a.out, out.URL)
		fmt.Fprintln(a.err, "Open the address in your browser in the next 60 seconds. It works one time only.")
		return nil
	}
	return fmt.Errorf("unknown command static-copy %q; use show, publish, on, off or open", sub)
}
