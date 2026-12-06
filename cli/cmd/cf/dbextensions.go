package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"slices"
)

// The PostgreSQL extensions of a database (docs/databases.md). A user turns them on when it
// makes a PostgreSQL database (cf databases create --extension NAME), and changes them later
// (cf databases extensions). The agent makes them as the superuser of the database server.

// extensionFlag adds the flag --extension to a command. The flag can occur more than one time.
func extensionFlag(fs *flag.FlagSet) *multi {
	var names multi
	fs.Var(&names, "extension", "a PostgreSQL extension of the database, for example vector. Give the flag one time for each extension.")
	return &names
}

// extensionColumn adds the column "extensions" before the column "id" of the list of
// databases, when a database has extensions.
func extensionColumn(databases []map[string]any, cols []string) []string {
	has := false
	for _, d := range databases {
		if list, ok := d["extensions"].([]any); ok && len(list) > 0 {
			has = true
		} else {
			d["extensions"] = nil
		}
	}
	if !has {
		return cols
	}
	return slices.Insert(cols, len(cols)-1, "extensions")
}

// databaseExtensions shows or changes the extensions of a PostgreSQL database:
// cf databases extensions WEBSITE DATABASE [--extension NAME]... [--none].
func (a *app) databaseExtensions(ctx context.Context, websiteID string, args []string) error {
	if err := need(args, 2, "a website and a database"); err != nil {
		return err
	}
	fs := flag.NewFlagSet("extensions", flag.ContinueOnError)
	fs.SetOutput(a.err)
	names := extensionFlag(fs)
	none := fs.Bool("none", false, "remove all the extensions of the database")
	if err := fs.Parse(args[2:]); err != nil {
		return err
	}
	if *none && len(*names) > 0 {
		return errors.New("give --extension or --none, not the two")
	}
	l, err := a.dbList(ctx, websiteID)
	if err != nil {
		return err
	}
	db, err := l.find(l.Databases, args[1], "database")
	if err != nil {
		return err
	}
	if db["engine"] != "postgresql" {
		return fmt.Errorf("only a PostgreSQL database has extensions: %v is a %v database", db["name"], db["engine"])
	}
	if len(*names) == 0 && !*none {
		list, _ := db["extensions"].([]any)
		if a.json {
			return a.printJSON(map[string]any{"extensions": append([]any{}, list...)})
		}
		if len(list) == 0 {
			fmt.Fprintf(a.out, "The database %v has no extensions. To add one, run: cf databases extensions WEBSITE DATABASE --extension NAME\n", db["name"])
		}
		for _, n := range list {
			fmt.Fprintln(a.out, n)
		}
		return nil
	}
	// The list is the full list: the server removes the extensions of the panel that are not
	// in it. When objects use one of them, the job fails, and the database keeps all its
	// extensions.
	return a.change(ctx, http.MethodPatch, fmt.Sprintf("/websites/%s/databases/%v", websiteID, db["id"]), map[string]any{"extensions": append([]string{}, *names...)})
}
