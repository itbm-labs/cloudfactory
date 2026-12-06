package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"time"
)

// The page cache of a website in the edge proxy (docs/edge.md#page-cache). The edge proxy keeps
// the pages for the visitors who did not sign in, in the memory of the server.

type cacheState struct {
	Enabled    bool     `json:"enabled"`
	TTLSeconds int      `json:"ttlSeconds"`
	Exclude    []string `json:"exclude"`
}

func (a *app) cache(ctx context.Context, sub string, args []string) error {
	if err := need(args, 1, "a website"); err != nil {
		return err
	}
	w, err := a.api.FindWebsite(ctx, args[0])
	if err != nil {
		return err
	}
	base := "/websites/" + w.ID + "/cache"
	var state struct {
		Cache      cacheState `json:"cache"`
		PlanAllows bool       `json:"planAllows"`
		PanelOnly  bool       `json:"panelOnly"`
	}
	read := func() error { return a.api.Do(ctx, http.MethodGet, base, nil, nil, &state) }
	switch sub {
	case "show", "get":
		if err := read(); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(state)
		}
		a.printCache(state.Cache, state.PlanAllows, state.PanelOnly)
		return nil
	case "on":
		fs := flag.NewFlagSet("on", flag.ContinueOnError)
		ttl := fs.String("ttl", "", "the time that the edge proxy keeps a page, for example 600 or 10m")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		body := map[string]any{"enabled": true}
		if *ttl != "" {
			s, err := cacheSeconds(*ttl)
			if err != nil {
				return err
			}
			body["ttlSeconds"] = s
		}
		return a.change(ctx, http.MethodPatch, base, body)
	case "off":
		return a.change(ctx, http.MethodPatch, base, map[string]any{"enabled": false})
	case "ttl":
		if err := need(args, 2, "the time, for example 600 or 10m"); err != nil {
			return err
		}
		s, err := cacheSeconds(args[1])
		if err != nil {
			return err
		}
		return a.change(ctx, http.MethodPatch, base, map[string]any{"ttlSeconds": s})
	case "exclude":
		fs := flag.NewFlagSet("exclude", flag.ContinueOnError)
		none := fs.Bool("none", false, "remove all paths")
		var add, remove multi
		fs.Var(&add, "add", "a path that the cache does not keep, for example /members/")
		fs.Var(&remove, "remove", "a path to remove from the list")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if len(add)+len(remove) == 0 && !*none {
			return errors.New("give --add, --remove or --none")
		}
		if err := read(); err != nil {
			return err
		}
		list := state.Cache.Exclude
		if *none {
			list = nil
		}
		list = slices.DeleteFunc(append(slices.Clone(list), add...), func(p string) bool { return slices.Contains(remove, p) })
		return a.change(ctx, http.MethodPatch, base, map[string]any{"exclude": nonNil(list)})
	case "purge":
		return a.change(ctx, http.MethodPost, base+"/purge", nil)
	}
	return fmt.Errorf("unknown command cache %q; use show, on, off, ttl, exclude or purge", sub)
}

// cacheSeconds reads a time in seconds, or a Go duration such as 10m or 1h.
func cacheSeconds(v string) (int, error) {
	if s, err := strconv.Atoi(v); err == nil {
		return s, nil
	}
	d, err := time.ParseDuration(v)
	if err != nil || d%time.Second != 0 {
		return 0, fmt.Errorf("the time %q is not correct; give seconds, for example 600, or a time such as 10m", v)
	}
	return int(d / time.Second), nil
}

func (a *app) printCache(c cacheState, planAllows, panelOnly bool) {
	state := "off"
	if c.Enabled {
		state = "on"
	}
	if !planAllows {
		state += " (the plan of the website has no page cache)"
	} else if panelOnly && c.Enabled {
		state += " (only panel users can open the website, so the edge proxy keeps no pages)"
	}
	fmt.Fprintf(a.out, "Page cache: %s\n", state)
	fmt.Fprintf(a.out, "Time in the cache: %s\n", time.Duration(c.TTLSeconds)*time.Second)
	if len(c.Exclude) == 0 {
		fmt.Fprintln(a.out, "Excluded paths: none")
	} else {
		fmt.Fprintf(a.out, "Excluded paths: %s\n", strings.Join(c.Exclude, ", "))
	}
}
