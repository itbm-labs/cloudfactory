package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"strings"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// transferredDatabaseServer is a database server that went to the new customer with the
// website. The name and the port are new when the new customer used them.
type transferredDatabaseServer struct {
	Name         string `json:"name"`
	Port         int    `json:"port"`
	PreviousName string `json:"previousName"`
	PreviousPort int    `json:"previousPort"`
}

// transferWebsite gives a website to a different customer (a transfer). "Move" is a move to a
// different server. The staging copies, the previews, the database servers, the mail domains
// and the DNS zones of the website go with it. The command waits for the jobs of the agent.
func (a *app) transferWebsite(ctx context.Context, w client.Website, args []string) error {
	fs := flag.NewFlagSet("transfer", flag.ContinueOnError)
	customer := fs.String("customer", "", "the ID of the customer that gets the website")
	plan := fs.String("plan", "", "the plan ID of the website. With none, the website keeps its plan when the customer can have it")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if *customer == "" {
		return errors.New("give the new customer with --customer ID")
	}
	body := map[string]any{"customerId": *customer}
	if *plan != "" {
		body["planId"] = *plan
	}
	var raw map[string]json.RawMessage
	if err := a.api.Do(ctx, http.MethodPost, "/websites/"+w.ID+"/transfer", nil, body, &raw); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(raw)
	}
	var moved struct {
		Websites        []string                    `json:"websites"`
		DatabaseServers []transferredDatabaseServer `json:"databaseServers"`
		MailDomains     []string                    `json:"mailDomains"`
		DNSZones        []string                    `json:"dnsZones"`
	}
	var jobs []client.Job
	json.Unmarshal(raw["moved"], &moved)
	json.Unmarshal(raw["jobs"], &jobs)
	fmt.Fprintf(a.out, "Website %s is a website of the customer %s now.\n", w.Name, *customer)
	for _, list := range []struct {
		noun  string
		names []string
	}{{"Websites", moved.Websites}, {"Mail domains", moved.MailDomains}, {"DNS zones", moved.DNSZones}} {
		if len(list.names) > 0 && (list.noun != "Websites" || len(list.names) > 1) {
			fmt.Fprintf(a.out, "%s that went with it: %s\n", list.noun, strings.Join(list.names, ", "))
		}
	}
	for _, s := range moved.DatabaseServers {
		if s.Name == s.PreviousName && s.Port == s.PreviousPort {
			fmt.Fprintf(a.out, "Database server %s went with it.\n", s.Name)
			continue
		}
		fmt.Fprintf(a.out, "Database server %s went with it. It is %s on port %d now, not %s on port %d. Change the database host in the settings of the application.\n",
			s.PreviousName, s.Name, s.Port, s.PreviousName, s.PreviousPort)
	}
	if a.noWait {
		for _, j := range jobs {
			fmt.Fprintf(a.out, "Job %s is in the queue: %s\n", j.ID, j.Title)
		}
		return nil
	}
	for _, j := range jobs {
		if err := a.wait(ctx, j.ID); err != nil {
			return err
		}
	}
	return nil
}
