package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"slices"
	"strings"
	"text/tabwriter"
)

// Server groups and the placement of new websites (docs/server-groups.md). A plan with a group
// puts its new websites only on the servers of the group. Only an administrator can use these
// commands.

// placementPolicies are the rules that select the server of a new website.
var placementPolicies = []string{"fewest-websites", "least-load", "random"}

type serverGroup struct {
	ID          string  `json:"id"`
	Name        string  `json:"name"`
	Description *string `json:"description"`
	Placement   string  `json:"placement"`
	Reserved    bool    `json:"reserved"`
	Servers     int     `json:"servers"`
	Plans       int     `json:"plans"`
}

func checkPolicy(policy string) error {
	if !slices.Contains(placementPolicies, policy) {
		return fmt.Errorf("give one of the policies %s", strings.Join(placementPolicies, ", "))
	}
	return nil
}

// findServerGroup gets a server group by its ID or by its name.
func (a *app) findServerGroup(ctx context.Context, ref string) (serverGroup, error) {
	var out struct {
		Data []serverGroup `json:"data"`
	}
	if err := a.api.Do(ctx, http.MethodGet, "/server-groups", nil, nil, &out); err != nil {
		return serverGroup{}, err
	}
	for _, g := range out.Data {
		if g.ID == ref || g.Name == ref {
			return g, nil
		}
	}
	return serverGroup{}, fmt.Errorf("there is no server group %s; see cf server-groups list", ref)
}

func (a *app) printServerGroup(verb string, g serverGroup) error {
	if a.json {
		return a.printJSON(g)
	}
	reserved := ""
	if g.Reserved {
		reserved = ", reserved"
	}
	fmt.Fprintf(a.out, "Server group %s %s (%s%s).\n", g.Name, verb, g.Placement, reserved)
	return nil
}

func (a *app) serverGroups(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "list", "ls":
		var out struct {
			Data []serverGroup `json:"data"`
		}
		if err := a.api.Do(ctx, http.MethodGet, "/server-groups", nil, nil, &out); err != nil {
			return err
		}
		var policy struct {
			Policy string `json:"policy"`
		}
		if err := a.api.Do(ctx, http.MethodGet, "/server-groups/placement", nil, nil, &policy); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(map[string]any{"data": out.Data, "placement": policy.Policy})
		}
		if len(out.Data) == 0 {
			fmt.Fprintln(a.out, "No server groups. To make one: cf server-groups create NAME")
		} else {
			tw := tabwriter.NewWriter(a.out, 0, 4, 2, ' ', 0)
			fmt.Fprintln(tw, "NAME\tPLACEMENT\tRESERVED\tSERVERS\tPLANS\tID")
			for _, g := range out.Data {
				fmt.Fprintf(tw, "%s\t%s\t%s\t%d\t%d\t%s\n", g.Name, g.Placement, cell(g.Reserved), g.Servers, g.Plans, g.ID)
			}
			tw.Flush()
		}
		fmt.Fprintf(a.out, "\nThe plans with no group use the policy %s.\n", policy.Policy)
		return nil
	case "create":
		if err := need(args, 1, "a name for the group"); err != nil {
			return err
		}
		fs := flag.NewFlagSet("create", flag.ContinueOnError)
		description := fs.String("description", "", "a short description for the administrators")
		placement := fs.String("placement", "fewest-websites", "fewest-websites, least-load or random")
		reserved := fs.Bool("reserved", false, "only the plans with this group can use its servers")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if err := checkPolicy(*placement); err != nil {
			return err
		}
		body := map[string]any{"name": args[0], "placement": *placement, "reserved": *reserved}
		if *description != "" {
			body["description"] = *description
		}
		var g serverGroup
		if err := a.api.Do(ctx, http.MethodPost, "/server-groups", nil, body, &g); err != nil {
			return err
		}
		return a.printServerGroup("is ready", g)
	case "set":
		if err := need(args, 1, "a server group"); err != nil {
			return err
		}
		g, err := a.findServerGroup(ctx, args[0])
		if err != nil {
			return err
		}
		fs := flag.NewFlagSet("set", flag.ContinueOnError)
		name := fs.String("name", "", "a new name")
		description := fs.String("description", "", "a short description for the administrators")
		noDescription := fs.Bool("no-description", false, "remove the description")
		placement := fs.String("placement", "", "fewest-websites, least-load or random")
		reserved := fs.Bool("reserved", false, "true: only the plans with this group can use its servers")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		body := map[string]any{}
		if *name != "" {
			body["name"] = *name
		}
		if *description != "" {
			body["description"] = *description
		}
		if *noDescription {
			body["description"] = nil
		}
		if *placement != "" {
			if err := checkPolicy(*placement); err != nil {
				return err
			}
			body["placement"] = *placement
		}
		fs.Visit(func(f *flag.Flag) {
			if f.Name == "reserved" {
				body["reserved"] = *reserved
			}
		})
		if len(body) == 0 {
			return errors.New("give --name, --description, --no-description, --placement or --reserved=true|false")
		}
		var changed serverGroup
		if err := a.api.Do(ctx, http.MethodPatch, "/server-groups/"+url.PathEscape(g.ID), nil, body, &changed); err != nil {
			return err
		}
		return a.printServerGroup("is changed", changed)
	case "delete", "remove", "rm":
		if err := need(args, 1, "a server group"); err != nil {
			return err
		}
		g, err := a.findServerGroup(ctx, args[0])
		if err != nil {
			return err
		}
		if err := a.api.Do(ctx, http.MethodDelete, "/server-groups/"+url.PathEscape(g.ID), nil, nil, nil); err != nil {
			return err
		}
		fmt.Fprintf(a.out, "Server group %s is removed.\n", g.Name)
		return nil
	case "placement":
		// With no policy, the command shows the policy of the plans with no group.
		var out struct {
			Policy string `json:"policy"`
		}
		method, body := http.MethodGet, map[string]any(nil)
		if len(args) > 0 {
			if err := checkPolicy(args[0]); err != nil {
				return err
			}
			method, body = http.MethodPut, map[string]any{"policy": args[0]}
		}
		if err := a.api.Do(ctx, method, "/server-groups/placement", nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintf(a.out, "The plans with no group use the policy %s.\n", out.Policy)
		return nil
	}
	return fmt.Errorf("unknown command server-groups %s", sub)
}

// serverGroupFlags adds the group and the switch "Accept new websites" of "cf servers set"
// to the body of the request.
func (a *app) serverGroupFlags(ctx context.Context, fs *flag.FlagSet, group string, noGroup, accept bool, body map[string]any) error {
	if group != "" && noGroup {
		return errors.New("give --group or --no-group, not both")
	}
	if group != "" {
		g, err := a.findServerGroup(ctx, group)
		if err != nil {
			return err
		}
		body["serverGroupId"] = g.ID
	}
	if noGroup {
		body["serverGroupId"] = nil
	}
	fs.Visit(func(f *flag.Flag) {
		if f.Name == "accept-websites" {
			body["acceptsWebsites"] = accept
		}
	})
	return nil
}

// joinTokenBody gives the server group and the location of a new server to its join token.
func (a *app) joinTokenBody(ctx context.Context, args []string) (any, error) {
	fs := flag.NewFlagSet("join-token", flag.ContinueOnError)
	group := fs.String("group", "", "the server group of the new server, by name or ID")
	location := fs.String("location", "", "the location of the new server, for example Frankfurt")
	if err := fs.Parse(args); err != nil {
		return nil, err
	}
	body := map[string]any{}
	if *group != "" {
		g, err := a.findServerGroup(ctx, *group)
		if err != nil {
			return nil, err
		}
		body["serverGroupId"] = g.ID
	}
	if *location != "" {
		body["location"] = *location
	}
	if len(body) == 0 {
		return nil, nil
	}
	return body, nil
}
