package main

import (
	"context"
	"flag"
	"fmt"
	"net/http"
	"strings"
	"time"
)

// G04: the recovery of a lost server onto different servers.

// recoveryStep is the text of each step of a recovery (ServerRecoveries::STEPS).
var recoveryStep = map[string]string{
	"databaseServers": "the database servers",
	"websites":        "the websites",
	"storage":         "the storage instances, with empty buckets",
	"databases":       "the databases",
	"users":           "the database users",
	"data":            "the files and the databases",
	"settings":        "the cron jobs and SFTP access",
	"mailDomains":     "the mail domains",
	"mailboxes":       "the mailboxes and the aliases",
	"messages":        "the messages",
}

// serverRecovery shows the recovery of a server, starts it, or starts again the step that
// failed. The command shows each step until the recovery is complete or a step fails.
func (a *app) serverRecovery(ctx context.Context, sub string, args []string) error {
	if err := need(args, 1, "a server"); err != nil {
		return err
	}
	s, err := a.findServer(ctx, args[0])
	if err != nil {
		return err
	}
	path := fmt.Sprintf("/servers/%v/recovery", s["id"])
	switch sub {
	case "recovery":
		var out struct {
			Plan     map[string]any `json:"plan"`
			Recovery map[string]any `json:"recovery"`
		}
		if err := a.api.Do(ctx, http.MethodGet, path, nil, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		if out.Recovery == nil {
			fmt.Fprintf(a.out, "No recovery of %v started. A recovery makes these parts again:\n", s["name"])
			count := func(k string) int { items, _ := out.Plan[k].([]any); return len(items) }
			for _, k := range []string{"websites", "databaseServers", "mailDomains", "storageInstances"} {
				kind := map[string]string{"websites": "website", "databaseServers": "database server", "mailDomains": "mail domain", "storageInstances": "storage instance of"}[k]
				items, _ := out.Plan[k].([]any)
				for _, i := range items {
					m, _ := i.(map[string]any)
					name, note := m["name"], ""
					switch k {
					case "websites":
						note = " (newest backup: " + cell(m["backupAt"]) + ")"
					case "storageInstances":
						buckets := "buckets"
						if cell(m["buckets"]) == "1" {
							buckets = "bucket"
						}
						name, note = m["customerName"], fmt.Sprintf(" (%s %s, with no objects)", cell(m["buckets"]), buckets)
					}
					fmt.Fprintf(a.out, "  %s %v%s\n", kind, name, note)
				}
			}
			// Only the servers that the parts need.
			flags := ""
			if count("websites")+count("databaseServers") > 0 {
				flags += " --to SERVER"
			}
			if count("mailDomains") > 0 && out.Plan["mailCluster"] != true {
				flags += " --mail-to SERVER"
			}
			if count("storageInstances") > 0 {
				flags += " --storage-to SERVER"
				var names []string
				servers, _ := out.Plan["storageServers"].([]any)
				for _, i := range servers {
					m, _ := i.(map[string]any)
					names = append(names, cell(m["name"]))
				}
				if len(names) == 0 {
					names = []string{"none. Set up storage on a different server first"}
				}
				fmt.Fprintf(a.out, "Storage servers that can get the storage instances: %s.\n", strings.Join(names, ", "))
			}
			fmt.Fprintf(a.out, "Run cf servers recover %v%s --yes to start it.\n", s["name"], flags)
			return nil
		}
		a.printRecovery(out.Recovery)
		return nil
	case "recover-again":
		var out struct {
			Recovery map[string]any `json:"recovery"`
		}
		if err := a.api.Do(ctx, http.MethodPost, path+"/retry", nil, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		return a.waitRecovery(ctx, path, s["name"])
	}
	fs := flag.NewFlagSet(sub, flag.ContinueOnError)
	to := fs.String("to", "", "the server for the websites and the database servers")
	mailTo := fs.String("mail-to", "", "the server for the mail domains")
	storageTo := fs.String("storage-to", "", "the server for the storage instances")
	yes := fs.Bool("yes", false, "confirm that the server does not come back")
	if err := fs.Parse(args[1:]); err != nil {
		return err
	}
	if !*yes {
		return fmt.Errorf("the recovery cannot be undone: the agent of %v cannot report again. Run the command again with --yes", s["name"])
	}
	// The panel checks only the servers that the lost server needs, and names a server that is
	// missing. A server with no parts needs none.
	body := map[string]any{}
	for _, t := range []struct{ flag, key string }{{*to, "serverId"}, {*mailTo, "mailServerId"}, {*storageTo, "storageServerId"}} {
		if t.flag == "" {
			continue
		}
		server, err := a.findServer(ctx, t.flag)
		if err != nil {
			return err
		}
		body[t.key] = server["id"]
	}
	var out struct {
		Recovery  map[string]any `json:"recovery"`
		Passwords []struct {
			Address  string `json:"address"`
			Password string `json:"password"`
		} `json:"mailboxPasswords"`
	}
	if err := a.api.Do(ctx, http.MethodPost, path, nil, body, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	if len(out.Passwords) > 0 {
		fmt.Fprintln(a.out, "Each mailbox has a new password. The panel shows the passwords only now:")
		for _, p := range out.Passwords {
			fmt.Fprintf(a.out, "  %s  %s\n", p.Address, p.Password)
		}
	}
	if a.noWait {
		fmt.Fprintf(a.out, "The recovery of %v started. Run cf servers recovery %v to see its step.\n", s["name"], s["name"])
		return nil
	}
	return a.waitRecovery(ctx, path, s["name"])
}

// waitRecovery shows each step of a recovery until it is complete or a step fails.
func (a *app) waitRecovery(ctx context.Context, path string, name any) error {
	last := ""
	for {
		var out struct {
			Recovery map[string]any `json:"recovery"`
		}
		if err := a.api.Do(ctx, http.MethodGet, path, nil, nil, &out); err != nil {
			return err
		}
		r := out.Recovery
		if r == nil {
			return fmt.Errorf("the panel has no recovery of %v", name)
		}
		if step := cell(r["step"]); step != last {
			fmt.Fprintf(a.out, "Step: %s\n", recoveryStep[step])
			last = step
		}
		switch r["state"] {
		case "complete":
			a.printNotes(r)
			fmt.Fprintf(a.out, "The recovery of %v is complete.\n", name)
			return nil
		case "failed":
			a.printNotes(r)
			return fmt.Errorf("the recovery stopped: %s. Run cf servers recover-again %v to try again", cell(r["error"]), name)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(a.poll):
		}
	}
}

func (a *app) printRecovery(r map[string]any) {
	for _, k := range []string{"state", "step", "targetServerName", "mailServerName", "storageServerName", "websites", "databaseServers", "mailDomains", "mailboxes", "storageInstances", "error", "createdAt", "finishedAt"} {
		fmt.Fprintf(a.out, "%-18s %s\n", k+":", cell(r[k]))
	}
	a.printNotes(r)
}

func (a *app) printNotes(r map[string]any) {
	notes, _ := r["notes"].([]any)
	for _, n := range notes {
		fmt.Fprintf(a.out, "Note: %v\n", n)
	}
}
