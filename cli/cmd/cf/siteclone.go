package main

import (
	"context"
	"errors"
	"flag"
	"net/http"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// cloneWebsite clones a website to a new domain: a new live website on the same server, with a
// copy of the files, the databases, the variables and the cron jobs (off) of the website. The
// output shows the passwords of the new database users once.
func (a *app) cloneWebsite(ctx context.Context, w client.Website, args []string) error {
	fs := flag.NewFlagSet("clone", flag.ContinueOnError)
	fs.SetOutput(a.err)
	name := fs.String("name", "", "the domain of the clone")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if *name == "" {
		return errors.New("give the domain of the clone with --name DOMAIN")
	}
	return a.change(ctx, http.MethodPost, "/websites/"+w.ID+"/clone", map[string]string{"name": *name})
}
