package main

import (
	"context"
	"fmt"
	"net/http"
	"strings"
	"time"
)

// G15: the deleted websites and mailboxes that a user can restore while their backups stay.

// deletedRow finds a deleted website by its name or ID, or a deleted mailbox by its address
// or ID.
func (a *app) deletedRow(ctx context.Context, path, key, what, ref string) (map[string]any, error) {
	var list struct {
		Data []map[string]any `json:"data"`
	}
	if err := a.api.Do(ctx, http.MethodGet, path, nil, nil, &list); err != nil {
		return nil, err
	}
	for _, r := range list.Data {
		if r["id"] == ref || strings.EqualFold(fmt.Sprint(r[key]), ref) {
			return r, nil
		}
	}
	return nil, fmt.Errorf("no deleted %s %q: the panel removed its backups, or it was not deleted", what, ref)
}

// deletedWebsites lists the deleted websites, or restores one. The restore has five steps.
// The command shows each step until the website is complete or a step fails.
func (a *app) deletedWebsites(ctx context.Context, verb string, args []string) error {
	if verb == "deleted" {
		return a.list(ctx, "/deleted-websites", nil, []string{"name", "deletedAt", "backupAt", "removeAfter", "databases", "id"})
	}
	if err := need(args, 1, "a deleted website"); err != nil {
		return err
	}
	d, err := a.deletedRow(ctx, "/deleted-websites", "name", "website", args[0])
	if err != nil {
		return err
	}
	id := fmt.Sprint(d["id"])
	var out struct {
		Notes []string `json:"notes"`
	}
	if err := a.api.Do(ctx, http.MethodPost, "/deleted-websites/"+id+"/restore", nil, nil, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	for _, n := range out.Notes {
		fmt.Fprintln(a.out, n)
	}
	if a.noWait {
		fmt.Fprintf(a.out, "The restore of %v started. Run cf websites deleted to see its step.\n", d["name"])
		return nil
	}
	last := ""
	for {
		row, err := a.deletedRow(ctx, "/deleted-websites", "name", "website", id)
		if err != nil {
			// The panel removes the record when the last step is complete.
			fmt.Fprintf(a.out, "Website %v is restored.\n", d["name"])
			return nil
		}
		restore, _ := row["restore"].(map[string]any)
		if e, ok := restore["error"].(string); ok && e != "" {
			return fmt.Errorf("the restore stopped: %s. Run cf websites undelete %v again to try again", e, d["name"])
		}
		if step := fmt.Sprint(restore["step"]); restore != nil && step != last {
			fmt.Fprintf(a.out, "Step: %s\n", step)
			last = step
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(a.poll):
		}
	}
}

// deletedMailboxes lists the deleted mailboxes, or restores one with a new password.
func (a *app) deletedMailboxes(ctx context.Context, verb string, args []string) error {
	if verb == "deleted" {
		return a.list(ctx, "/deleted-mailboxes", nil, []string{"address", "deletedAt", "backupAt", "messages", "removeAfter", "id"})
	}
	if err := need(args, 1, "a deleted mailbox"); err != nil {
		return err
	}
	d, err := a.deletedRow(ctx, "/deleted-mailboxes", "address", "mailbox", args[0])
	if err != nil {
		return err
	}
	if err := a.change(ctx, http.MethodPost, fmt.Sprintf("/deleted-mailboxes/%v/restore", d["id"]), nil); err != nil {
		return err
	}
	if a.json {
		return nil
	}
	fmt.Fprintln(a.out, "Then the mail server restores the messages of the newest backup.")
	if d["encrypted"] == true {
		fmt.Fprintln(a.out, "The private key of the mailbox keeps the password from before the removal.")
	}
	return nil
}
