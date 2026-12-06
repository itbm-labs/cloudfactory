package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"strings"
)

// G18: the backup settings of a website (BackupSettingsController): the paths that its
// backups leave out, and its scheduled backups on or off. The plan sets the number of backups
// each day.

// backupSettings runs "cf backups settings WEBSITE [--exclude PATH]... [--no-excludes] [--on|--off]".
func (a *app) backupSettings(ctx context.Context, websiteID string, args []string) error {
	fs := flag.NewFlagSet("backups settings", flag.ContinueOnError)
	var excludes multi
	fs.Var(&excludes, "exclude", `a path in the website that the backups leave out, for example "/public/wp-content/cache". Give it one time for each path. The list replaces the paths.`)
	none := fs.Bool("no-excludes", false, "remove all excluded paths")
	on := fs.Bool("on", false, "administrators and resellers: make scheduled backups of the website")
	off := fs.Bool("off", false, "administrators and resellers: make no scheduled backups of the website")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if *on && *off {
		return errors.New("give --on or --off, not both")
	}
	if *none && len(excludes) > 0 {
		return errors.New("give --exclude or --no-excludes, not both")
	}
	path := "/websites/" + websiteID + "/backup-settings"
	body := map[string]any{}
	if len(excludes) > 0 {
		body["excludes"] = []string(excludes)
	}
	if *none {
		body["excludes"] = []string{}
	}
	if *on || *off {
		body["enabled"] = *on
	}
	var out struct {
		Enabled       bool     `json:"enabled"`
		Excludes      []string `json:"excludes"`
		BackupsPerDay int      `json:"backupsPerDay"`
		Times         []string `json:"times"`
	}
	method := http.MethodGet
	var send any
	if len(body) > 0 {
		method, send = http.MethodPut, body
	}
	if err := a.api.Do(ctx, method, path, nil, send, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	if out.Enabled {
		fmt.Fprintf(a.out, "Scheduled backups: %d each day, at %s UTC\n", out.BackupsPerDay, strings.Join(out.Times, ", "))
	} else {
		fmt.Fprintln(a.out, "Scheduled backups: off")
	}
	if len(out.Excludes) == 0 {
		fmt.Fprintln(a.out, "Excluded:          none")
	}
	for i, p := range out.Excludes {
		label := ""
		if i == 0 {
			label = "Excluded:"
		}
		fmt.Fprintf(a.out, "%-18s %s\n", label, p)
	}
	return nil
}
