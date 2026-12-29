package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"os"
	"path/filepath"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// The dumps of a database (docs/databases.md). "cf databases export" makes a dump of a MariaDB,
// PostgreSQL or pack database and downloads it. "cf databases import" sends a dump file to the
// panel in parts and loads it into a MariaDB or PostgreSQL database. "cf databases dumps"
// shows the recent dumps of a database.

// dumpAnswer is the answer of the panel to a change of a dump.
type dumpAnswer struct {
	Dump map[string]any `json:"dump"`
	Job  *client.Job    `json:"job"`
}

// dumpsPath gives the route of the dumps of a database, and the database.
func (a *app) dumpsPath(ctx context.Context, websiteID, ref string) (string, map[string]any, error) {
	l, err := a.dbList(ctx, websiteID)
	if err != nil {
		return "", nil, err
	}
	db, err := l.find(l.Databases, ref, "database")
	if err != nil {
		return "", nil, err
	}
	return fmt.Sprintf("/websites/%s/databases/%v", websiteID, db["id"]), db, nil
}

// databaseDumps shows the recent dumps of a database: cf databases dumps WEBSITE DATABASE.
func (a *app) databaseDumps(ctx context.Context, websiteID string, args []string) error {
	if err := need(args, 2, "a website and a database"); err != nil {
		return err
	}
	base, _, err := a.dumpsPath(ctx, websiteID, args[1])
	if err != nil {
		return err
	}
	var out struct {
		Data []map[string]any `json:"data"`
	}
	if err := a.api.Do(ctx, http.MethodGet, base+"/dumps", nil, nil, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out.Data)
	}
	for _, d := range out.Data {
		d["size"] = exportSize(d)
	}
	a.table(out.Data, []string{"id", "direction", "status", "fileName", "size", "createdAt", "expiresAt"})
	return nil
}

// databaseExport makes a dump of a database and downloads it:
// cf databases export WEBSITE DATABASE [--output FILE] [--dump DUMP].
func (a *app) databaseExport(ctx context.Context, websiteID string, args []string) error {
	if err := need(args, 2, "a website and a database"); err != nil {
		return err
	}
	fs := flag.NewFlagSet("export", flag.ContinueOnError)
	fs.SetOutput(a.err)
	output := fs.String("output", "", "the file. With none, the name that the panel gives, in this directory.")
	existing := fs.String("dump", "", "download this export, which is ready, and make no new export (cf databases dumps)")
	if err := fs.Parse(args[2:]); err != nil {
		return err
	}
	base, db, err := a.dumpsPath(ctx, websiteID, args[1])
	if err != nil {
		return err
	}
	id := *existing
	// --dump continues the download of an export, which stopped.
	fresh, again := false, "Run the command again to continue"
	if id == "" {
		var out dumpAnswer
		if err := a.api.Do(ctx, http.MethodPost, base+"/dumps", nil, nil, &out); err != nil {
			return err
		}
		id = cell(out.Dump["id"])
		if a.noWait {
			if a.json {
				return a.printJSON(out)
			}
			fmt.Fprintf(a.out, "The export %s of the database %v is in progress. When it is ready, run: cf databases export %s %v --dump %s\n", id, db["name"], args[0], args[1], id)
			return nil
		}
		if out.Job != nil {
			if err := a.wait(ctx, out.Job.ID); err != nil {
				return err
			}
		}
		// The panel compares the file with the result of the job.
		dump, err := a.findDump(ctx, base, id)
		if err != nil {
			return err
		}
		if dump["status"] != "ready" {
			return fmt.Errorf("the export failed: %s", cell(dump["error"]))
		}
		// A FILE.partial has the data of an earlier export. A new run of the command makes a
		// new export, so only --dump continues the download of this export.
		fresh, again = true, fmt.Sprintf("To continue, run: cf databases export %s %s --dump %s", args[0], args[1], id)
		if *output != "" {
			again += " --output " + *output
		}
	}
	return a.downloadLink(ctx, http.MethodGet, base+"/dumps/"+url.PathEscape(id)+"/download-link", *output, fresh, again)
}

// findDump gives one dump from the list of the recent dumps of a database.
func (a *app) findDump(ctx context.Context, base, id string) (map[string]any, error) {
	var out struct {
		Data []map[string]any `json:"data"`
	}
	if err := a.api.Do(ctx, http.MethodGet, base+"/dumps", nil, nil, &out); err != nil {
		return nil, err
	}
	for _, d := range out.Data {
		if d["id"] == id {
			return d, nil
		}
	}
	return nil, fmt.Errorf("the database has no dump %s", id)
}

// databaseImport sends a dump file to the panel and loads it into a database:
// cf databases import WEBSITE DATABASE FILE [--replace].
func (a *app) databaseImport(ctx context.Context, websiteID string, args []string) error {
	if err := need(args, 2, "a website and a database"); err != nil {
		return err
	}
	fs := flag.NewFlagSet("import", flag.ContinueOnError)
	fs.SetOutput(a.err)
	replace := fs.Bool("replace", false, "remove all the data of the database first. With none, the dump goes into the database with its data.")
	// The flags can come before or after the file.
	if err := fs.Parse(args[2:]); err != nil {
		return err
	}
	if fs.NArg() == 0 {
		return errors.New("give the dump file: cf databases import WEBSITE DATABASE FILE [--replace]")
	}
	file := fs.Arg(0)
	if err := fs.Parse(fs.Args()[1:]); err != nil {
		return err
	}
	if fs.NArg() > 0 {
		return fmt.Errorf("unknown argument %q", fs.Arg(0))
	}
	st, err := os.Stat(file)
	if err != nil {
		return err
	}
	if !st.Mode().IsRegular() || st.Size() == 0 {
		return fmt.Errorf("%s is not a file with data", file)
	}
	base, db, err := a.dumpsPath(ctx, websiteID, args[1])
	if err != nil {
		return err
	}
	var made dumpAnswer
	if err := a.api.Do(ctx, http.MethodPost, base+"/imports", nil, map[string]any{"fileName": filepath.Base(file), "sizeBytes": st.Size(), "replace": *replace}, &made); err != nil {
		return err
	}
	id := cell(made.Dump["id"])
	if !a.json {
		fmt.Fprintf(a.out, "Sending %s (%s).\n", filepath.Base(file), size(float64(st.Size())))
	}
	if err := a.uploadParts(ctx, base+"/imports/"+url.PathEscape(id)+"/parts", file, st.Size(), 0); err != nil {
		return err
	}
	var started dumpAnswer
	if err := a.api.Do(ctx, http.MethodPost, base+"/imports/"+url.PathEscape(id)+"/start", nil, map[string]any{"replace": *replace}, &started); err != nil {
		return err
	}
	if a.json && (a.noWait || started.Job == nil) {
		return a.printJSON(started)
	}
	if a.noWait || started.Job == nil {
		fmt.Fprintf(a.out, "The import %s into the database %v is in progress. Run: cf databases dumps %s %v\n", id, db["name"], args[0], args[1])
		return nil
	}
	if err := a.wait(ctx, started.Job.ID); err != nil {
		return err
	}
	if a.json {
		dump, err := a.findDump(ctx, base, id)
		if err != nil {
			return err
		}
		return a.printJSON(dump)
	}
	if *replace {
		fmt.Fprintf(a.out, "The dump replaced the data of the database %v.\n", db["name"])
	} else {
		fmt.Fprintf(a.out, "The panel added the dump to the database %v.\n", db["name"])
	}
	return nil
}
