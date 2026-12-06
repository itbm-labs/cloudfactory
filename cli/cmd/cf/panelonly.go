package main

import (
	"context"
	"fmt"
	"net/http"
	"strings"
)

// The panel-only mode of a website in the edge proxy (docs/edge.md#panel-users-only). Only the
// users of the panel who can see the website can open it.

func (a *app) panelOnly(ctx context.Context, sub string, args []string) error {
	if err := need(args, 1, "a website"); err != nil {
		return err
	}
	w, err := a.api.FindWebsite(ctx, args[0])
	if err != nil {
		return err
	}
	base := "/websites/" + w.ID + "/access"
	switch sub {
	case "show", "get":
		var state struct {
			Access struct {
				PanelOnly bool `json:"panelOnly"`
			} `json:"access"`
		}
		if err := a.api.Do(ctx, http.MethodGet, base, nil, nil, &state); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(state)
		}
		if state.Access.PanelOnly {
			fmt.Fprintln(a.out, "Panel users only: on. Each other visitor goes to the sign-in page of the panel.")
		} else {
			fmt.Fprintln(a.out, "Panel users only: off. All visitors can open the website.")
		}
		return nil
	case "on":
		return a.change(ctx, http.MethodPatch, base, map[string]any{"panelOnly": true})
	case "off":
		return a.change(ctx, http.MethodPatch, base, map[string]any{"panelOnly": false})
	case "sign-out":
		return a.change(ctx, http.MethodPost, base+"/sign-out", nil)
	case "open":
		body := map[string]any{"to": nil}
		if len(args) > 1 {
			path := args[1]
			if !strings.HasPrefix(path, "/") {
				path = "/" + path
			}
			body["to"] = "https://" + w.Name + path
		}
		var out struct {
			URL string `json:"url"`
		}
		if err := a.api.Do(ctx, http.MethodPost, base+"/ticket", nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintln(a.out, out.URL)
		fmt.Fprintln(a.err, "Open the address in your browser in the next 60 seconds. It works one time only.")
		return nil
	}
	return fmt.Errorf("unknown command panel-only %q; use show, on, off, open or sign-out", sub)
}
