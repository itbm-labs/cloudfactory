package main

import (
	"context"
	"fmt"
	"net/http"
)

// G05: the encrypted backups of the panel (PanelBackupController). The agent of the panel
// server makes them with its recovery key. Only root on the panel server can restore one, with
// "cf-agent panel restore".

// panelBackups runs "cf backups panel [list|create]".
func (a *app) panelBackups(ctx context.Context, args []string) error {
	sub := "list"
	if len(args) > 0 {
		sub = args[0]
	}
	switch sub {
	case "create", "now":
		return a.change(ctx, http.MethodPost, "/panel-backups", nil)
	case "list", "ls":
	default:
		return fmt.Errorf("unknown command backups panel %s", sub)
	}
	var out struct {
		Data        []map[string]any `json:"data"`
		Repository  *string          `json:"repository"`
		Unavailable *string          `json:"unavailable"`
		Running     bool             `json:"running"`
	}
	if err := a.api.Do(ctx, http.MethodGet, "/panel-backups", nil, nil, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	if out.Repository != nil {
		fmt.Fprintf(a.out, "Repository: %s\n", *out.Repository)
	}
	if out.Unavailable != nil {
		fmt.Fprintf(a.out, "The panel makes no backups of itself. %s\n", *out.Unavailable)
	}
	if out.Running {
		fmt.Fprintln(a.out, "A backup of the panel is in progress.")
	}
	a.table(out.Data, []string{"createdAt", "kind", "sizeBytes", "resticId"})
	fmt.Fprintln(a.out, `To restore a backup, run "sudo cf-agent panel restore" on the panel server. You need the recovery key of the panel backups.`)
	return nil
}
