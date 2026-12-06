package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// The WordPress tools (docs/wordpress.md): the plugins, the themes, the users, the one-time
// sign-in links, the debug mode, the object cache and the allow list of wp-admin. Each change is a
// job that runs WP-CLI in the container of the website.

// wordpressTools runs a WordPress tool. args has the arguments after the website.
func (a *app) wordpressTools(ctx context.Context, sub string, w client.Website, base string, args []string) error {
	kind, verb, ok := strings.Cut(sub, "-")
	if ok && (kind == "plugin" || kind == "theme") {
		return a.wordpressItem(ctx, kind, verb, base, args)
	}
	switch sub {
	case "users":
		var out struct {
			Data      []map[string]any `json:"data"`
			CheckedAt *string          `json:"checkedAt"`
		}
		if err := a.api.Do(ctx, http.MethodGet, base+"/users", nil, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		if out.CheckedAt == nil {
			fmt.Fprintf(a.out, "The panel does not know the users yet. Run: cf wordpress check %s\n", w.Name)
			return nil
		}
		for _, u := range out.Data {
			if roles, ok := u["roles"].([]any); ok {
				names := make([]string, 0, len(roles))
				for _, r := range roles {
					names = append(names, fmt.Sprint(r))
				}
				u["roles"] = strings.Join(names, ",")
			}
		}
		a.table(out.Data, []string{"id", "login", "email", "displayName", "roles"})
		fmt.Fprintf(a.out, "From the check of %s.\n", *out.CheckedAt)
		return nil
	case "password":
		if err := need(args, 1, "the ID of a WordPress user"); err != nil {
			return err
		}
		id, err := strconv.Atoi(args[0])
		if err != nil || id < 1 {
			return errors.New("the ID of a WordPress user is a number, for example 1. Show the users: cf wordpress users WEBSITE")
		}
		return a.change(ctx, http.MethodPost, base+"/users/"+args[0]+"/password", nil)
	case "sign-in", "login":
		fs := flag.NewFlagSet("sign-in", flag.ContinueOnError)
		user := fs.Int("user", 0, "the ID of the WordPress user. With no ID, the administrator of the install")
		if err := fs.Parse(args); err != nil {
			return err
		}
		if fs.NArg() > 0 {
			return fmt.Errorf("give the user with --user ID, for example: cf wordpress sign-in %s --user 3", w.Name)
		}
		body := map[string]any{}
		userSet := false
		fs.Visit(func(f *flag.Flag) { userSet = userSet || f.Name == "user" })
		if userSet && *user < 1 {
			return errors.New("the ID of a WordPress user is a number, for example 1. Show the users: cf wordpress users WEBSITE")
		}
		if userSet {
			body["userId"] = *user
		}
		return a.wordpressSignIn(ctx, base, body)
	case "debug":
		if err := need(args, 1, "on or off"); err != nil {
			return err
		}
		if args[0] != "on" && args[0] != "off" {
			return errors.New("give on or off")
		}
		return a.change(ctx, http.MethodPatch, base, map[string]any{"debug": args[0] == "on"})
	case "object-cache":
		if err := need(args, 1, "on or off"); err != nil {
			return err
		}
		if args[0] != "on" && args[0] != "off" {
			return errors.New("give on or off")
		}
		return a.change(ctx, http.MethodPatch, base, map[string]any{"objectCache": args[0] == "on"})
	case "admin-access":
		return a.wordpressAdminAccess(ctx, w, args)
	}
	return fmt.Errorf("unknown command wordpress %s", sub)
}

// wordpressItem installs, activates, deactivates or deletes a plugin or a theme.
func (a *app) wordpressItem(ctx context.Context, kind, verb, base string, args []string) error {
	path := base + "/" + kind + "s"
	if verb == "install" {
		if err := need(args, 1, "a slug from WordPress.org or the https:// address of a ZIP file"); err != nil {
			return err
		}
		fs := flag.NewFlagSet(kind+"-install", flag.ContinueOnError)
		activate := fs.Bool("activate", false, "activate the "+kind+" after the install, with the check that WordPress loads")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		return a.change(ctx, http.MethodPost, path, map[string]any{"source": args[0], "activate": *activate})
	}
	if err := need(args, 1, "the name of the "+kind); err != nil {
		return err
	}
	item := path + "/" + url.PathEscape(args[0])
	switch {
	case verb == "activate":
		return a.change(ctx, http.MethodPatch, item, map[string]any{"active": true})
	case verb == "deactivate" && kind == "plugin":
		return a.change(ctx, http.MethodPatch, item, map[string]any{"active": false})
	case verb == "delete":
		return a.change(ctx, http.MethodDelete, item, nil)
	}
	return fmt.Errorf("unknown command wordpress %s-%s", kind, verb)
}

// wordpressSignIn makes a one-time sign-in link and prints it when its job is complete.
func (a *app) wordpressSignIn(ctx context.Context, base string, body map[string]any) error {
	var out struct {
		URL              string `json:"url"`
		ExpiresInSeconds int    `json:"expiresInSeconds"`
		User             struct {
			Login string `json:"login"`
		} `json:"user"`
		Job struct {
			ID    string `json:"id"`
			Title string `json:"title"`
		} `json:"job"`
	}
	if err := a.api.Do(ctx, http.MethodPost, base+"/sign-in", nil, body, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	if !a.noWait {
		if err := a.wait(ctx, out.Job.ID); err != nil {
			return err
		}
	}
	minutes := (out.ExpiresInSeconds + 30) / 60
	fmt.Fprintf(a.out, "Sign-in link for %s. It works one time, for %d minutes", out.User.Login, minutes)
	if a.noWait {
		fmt.Fprintf(a.out, " after job %s is complete", out.Job.ID)
	}
	fmt.Fprintf(a.out, ":\n%s\nDo not give the link to other people.\n", out.URL)
	return nil
}

// wordpressAdminAccess shows or changes the IP addresses that open wp-admin.
func (a *app) wordpressAdminAccess(ctx context.Context, w client.Website, args []string) error {
	path := "/websites/" + w.ID + "/security"
	all := false
	var allow []string
	for _, v := range args {
		if v == "--all" {
			all = true
		} else {
			allow = append(allow, v)
		}
	}
	if all && len(allow) > 0 {
		return errors.New("give addresses or --all, not both")
	}
	if !all && len(allow) == 0 {
		var out struct {
			Security struct {
				WordPressAdmin struct {
					Allow []string `json:"allow"`
				} `json:"wordpressAdmin"`
			} `json:"security"`
		}
		if err := a.api.Do(ctx, http.MethodGet, path, nil, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out.Security.WordPressAdmin)
		}
		if len(out.Security.WordPressAdmin.Allow) == 0 {
			fmt.Fprintln(a.out, "All addresses open wp-admin.")
			return nil
		}
		fmt.Fprintf(a.out, "Only these addresses open wp-admin and wp-login.php:\n  %s\n", strings.Join(out.Security.WordPressAdmin.Allow, "\n  "))
		return nil
	}
	if allow == nil {
		allow = []string{}
	}
	return a.change(ctx, http.MethodPatch, path, map[string]any{"wordpressAdmin": map[string]any{"allow": allow}})
}
