package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"strings"
)

// The environment variables of a website, and the install command of a Node.js or Python
// website.

// env runs "cf env list|set|unset|apply". The panel never gives the values back, so list shows
// the names only. A value is not an argument: it comes from CF_VALUE or stdin, because the
// shell history and the process list show arguments. With --from ACCOUNT:PATH#KEY, the value
// comes from a secret manager each time that the panel sends a job (docs/secret-managers.md).
// With --project, the command uses the shared variables of a project.
func (a *app) env(ctx context.Context, sub string, args []string) error {
	if len(args) > 0 && strings.HasPrefix(args[0], "-") {
		return a.projectEnv(ctx, sub, args)
	}
	if err := need(args, 1, "a website"); err != nil {
		return err
	}
	fs := flag.NewFlagSet("env "+sub, flag.ContinueOnError)
	from := fs.String("from", "", "set: the value comes from a secret manager, as ACCOUNT:PATH#KEY")
	words, err := parseAnywhere(fs, args[1:])
	if err != nil {
		return err
	}
	if given(fs, "from") && sub != "set" {
		return errors.New("only cf env set takes --from")
	}
	w, err := a.api.FindWebsite(ctx, args[0])
	if err != nil {
		return err
	}
	path := "/websites/" + w.ID + "/environment"
	refsPath := "/websites/" + w.ID + "/secret-references"
	switch sub {
	case "list":
		refs, err := a.websiteRefs(ctx, w.ID)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(map[string]any{"environment": w.Environment, "secretReferences": refs})
		}
		names := websiteEnvNames(w, refs)
		if len(names) == 0 {
			fmt.Fprintln(a.out, "The website has no environment variables.")
		}
		for _, name := range names {
			fmt.Fprintln(a.out, name)
		}
		return nil
	case "set":
		if err := need(words, 1, "the name of the variable"); err != nil {
			return err
		}
		// A second word can be a value. The shell history keeps it, so cf does not use it.
		if len(words) > 1 {
			return errors.New("give one name. The value comes from CF_VALUE, stdin or --from, not from an argument")
		}
		if given(fs, "from") {
			// A reference replaces the value with the same name.
			body, err := a.refChange(ctx, words[0], *from, w.CustomerID)
			if err != nil {
				return err
			}
			return a.change(ctx, http.MethodPatch, refsPath, body)
		}
		value, err := a.secret("CF_VALUE", "Value of "+words[0]+": ")
		if err != nil {
			return err
		}
		return a.change(ctx, http.MethodPatch, path, map[string]any{"variables": map[string]any{words[0]: value}})
	case "unset":
		if err := need(words, 1, "the name of the variable"); err != nil {
			return err
		}
		refs, err := a.websiteRefs(ctx, w.ID)
		if err != nil {
			return err
		}
		values, removed := splitRefs(words, refs)
		if len(removed) > 0 {
			if err := a.change(ctx, http.MethodPatch, refsPath, map[string]any{"references": removed}); err != nil {
				return err
			}
		}
		if len(values) == 0 {
			return nil
		}
		return a.change(ctx, http.MethodPatch, path, map[string]any{"variables": values})
	case "apply":
		// The panel reads the secrets again: the website gets a new container with no stop.
		return a.change(ctx, http.MethodPost, refsPath+"/apply", nil)
	}
	return fmt.Errorf("unknown command env %s", sub)
}

// runtimeInstall runs "cf runtime install WEBSITE": the install command in a build container,
// then a new container with no stop.
func (a *app) runtimeInstall(ctx context.Context, id string) error {
	return a.change(ctx, http.MethodPost, "/websites/"+id+"/runtime/install", nil)
}

// given tells if the flag is on the command line, also with an empty value.
func given(fs *flag.FlagSet, name string) bool {
	found := false
	fs.Visit(func(f *flag.Flag) {
		if f.Name == name {
			found = true
		}
	})
	return found
}
