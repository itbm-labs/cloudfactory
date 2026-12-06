package main

import (
	"context"
	"flag"
	"fmt"
	"net/http"
	"net/url"
)

// G18: the download of a backup (BackupDownloadController). The panel prepares an archive of
// one snapshot in the format of an account export. The command waits until the archive is
// ready, and downloads it as "cf exports download" does.

// backupDownload runs "cf backups download WEBSITE SNAPSHOT [--output FILE]".
func (a *app) backupDownload(ctx context.Context, websiteID string, args []string) error {
	if err := need(args, 1, "a snapshot ID"); err != nil {
		return err
	}
	fs := flag.NewFlagSet("backups download", flag.ContinueOnError)
	output := fs.String("output", "", "the file. With none, the name that the panel gives, in this directory.")
	if err := fs.Parse(args[1:]); err != nil {
		return err
	}
	var e map[string]any
	if err := a.api.Do(ctx, http.MethodPost, "/websites/"+websiteID+"/snapshots/"+url.PathEscape(args[0])+"/download", nil, nil, &e); err != nil {
		return err
	}
	id := fmt.Sprint(e["id"])
	if a.noWait {
		if a.json {
			return a.printJSON(e)
		}
		fmt.Fprintf(a.out, "The panel prepares the download %s. Run: cf exports get %s, then cf exports download %s\n", id, id, id)
		return nil
	}
	if _, err := a.awaitExport(ctx, id); err != nil {
		return err
	}
	return a.downloadExport(ctx, "/exports/"+url.PathEscape(id), *output)
}
