package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"strings"
	"text/tabwriter"
)

// logForwarder is a log forwarder as the API gives it (LogForwarderController::resource). The
// API never gives the credentials.
type logForwarder struct {
	ID             string   `json:"id"`
	Kind           string   `json:"kind"`
	Name           string   `json:"name"`
	URL            string   `json:"url"`
	Sources        []string `json:"sources"`
	Enabled        bool     `json:"enabled"`
	HasCredentials bool     `json:"hasCredentials"`
	State          *struct {
		Sent       int64   `json:"sent"`
		Dropped    int64   `json:"dropped"`
		LastError  *string `json:"lastError"`
		LastSentAt *string `json:"lastSentAt"`
	} `json:"state"`
}

// logForwardersCommand reports whether "cf logs ARGS" is a command of the log forwarders:
// "cf logs forwarders list WEBSITE". A word with no dot is the ID of a website for
// FindWebsite, and an ID is never "forwarders".
func logForwardersCommand(website string) bool { return website == "forwarders" }

// logForwarders runs "cf logs forwarders list|add|set|remove|test WEBSITE".
func (a *app) logForwarders(ctx context.Context, args []string) error {
	if err := need(args, 1, "list, add, set, remove or test"); err != nil {
		return err
	}
	sub, args := args[0], args[1:]
	if err := need(args, 1, "a website"); err != nil {
		return err
	}
	w, err := a.api.FindWebsite(ctx, args[0])
	if err != nil {
		return err
	}
	base := "/websites/" + w.ID + "/log-forwarders"
	one := func() (string, error) {
		if err := need(args, 2, "a website and the ID of a log forwarder (cf logs forwarders list WEBSITE)"); err != nil {
			return "", err
		}
		return base + "/" + url.PathEscape(args[1]), nil
	}
	switch sub {
	case "list", "ls":
		return a.listLogForwarders(ctx, base)
	case "add", "create":
		body, err := a.logForwarderInput(args[1:])
		if err != nil {
			return err
		}
		return a.change(ctx, http.MethodPost, base, body)
	case "set":
		path, err := one()
		if err != nil {
			return err
		}
		fs := flag.NewFlagSet("set", flag.ContinueOnError)
		fs.SetOutput(a.err)
		on := fs.Bool("on", false, "send the logs")
		off := fs.Bool("off", false, "stop sending the logs, and keep the forwarder")
		if err := fs.Parse(args[2:]); err != nil {
			return err
		}
		if *on == *off {
			return errors.New("give --on or --off")
		}
		return a.change(ctx, http.MethodPatch, path, map[string]any{"enabled": *on})
	case "remove", "rm", "delete":
		path, err := one()
		if err != nil {
			return err
		}
		return a.change(ctx, http.MethodDelete, path, nil)
	case "test":
		path, err := one()
		if err != nil {
			return err
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPost, path+"/test", nil, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintln(a.out, "The destination accepted the test entry.")
		return nil
	}
	return fmt.Errorf("unknown command %q; use list, add, set, remove or test", sub)
}

func (a *app) listLogForwarders(ctx context.Context, path string) error {
	var out struct {
		Data  []logForwarder `json:"data"`
		Limit int            `json:"limit"`
	}
	if err := a.api.Do(ctx, http.MethodGet, path, nil, nil, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	tw := tabwriter.NewWriter(a.out, 0, 4, 2, ' ', 0)
	fmt.Fprintln(tw, "ID\tKIND\tNAME\tURL\tSOURCES\tON\tSENT\tDROPPED\tLAST ERROR")
	for _, f := range out.Data {
		sent, dropped, last := "-", "-", "-"
		if s := f.State; s != nil {
			sent, dropped = fmt.Sprint(s.Sent), fmt.Sprint(s.Dropped)
			if s.LastError != nil {
				last = oneLine(*s.LastError)
			}
		}
		fmt.Fprintf(tw, "%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n", f.ID, f.Kind, oneLine(f.Name), f.URL, strings.Join(f.Sources, ","), cell(f.Enabled), sent, dropped, last)
	}
	tw.Flush()
	if out.Limit == 0 {
		fmt.Fprintln(a.out, "The plan of the website does not include log forwarding.")
	} else {
		fmt.Fprintf(a.out, "The plan of the website permits %s.\n", plural(out.Limit, "log forwarder", "log forwarders"))
	}
	return nil
}

// logForwarderInput reads the flags of "cf logs forwarders add". The secret (a password, a
// token or the value of a header) comes from CF_LOG_SECRET or from one line of the standard
// input, because the shell history and the process list show the arguments.
func (a *app) logForwarderInput(args []string) (map[string]any, error) {
	fs := flag.NewFlagSet("add", flag.ContinueOnError)
	fs.SetOutput(a.err)
	kind := fs.String("kind", "", "syslog, loki or http")
	name := fs.String("name", "", "a name for you, for example the name of the service")
	address := fs.String("url", "", "syslog+tls://HOST:PORT, https://HOST/loki/api/v1/push or https://HOST/PATH")
	sources := fs.String("source", "access,output,error", "the logs to send, with commas between them")
	user := fs.String("user", "", "Loki: the user name. The password is the secret")
	token := fs.Bool("token", false, "Loki: the secret is a bearer token")
	tenant := fs.String("tenant", "", "Loki: the tenant (X-Scope-OrgID), also with no authentication")
	header := fs.String("header", "", "HTTP: the name of the header, for example Authorization. Its value is the secret")
	off := fs.Bool("off", false, "do not send logs yet")
	if err := fs.Parse(args); err != nil {
		return nil, err
	}
	if *kind == "" || *name == "" || *address == "" {
		return nil, errors.New("give --kind, --name and --url")
	}
	credentials := map[string]string{}
	secret := func(key string) error {
		v, err := a.secret("CF_LOG_SECRET", "Secret: ")
		if err != nil {
			return err
		}
		if v == "" {
			return errors.New("give the secret in CF_LOG_SECRET or on the standard input")
		}
		credentials[key] = v
		return nil
	}
	switch {
	case *kind != "loki" && (*user != "" || *token || *tenant != ""):
		return nil, errors.New("--user, --token and --tenant are for a Loki forwarder")
	case *kind != "http" && *header != "":
		return nil, errors.New("--header is for an HTTP forwarder")
	case *user != "" && *token:
		return nil, errors.New("give --user or --token, not both")
	}
	var err error
	switch {
	case *user != "":
		credentials["username"] = *user
		err = secret("password")
	case *token:
		err = secret("token")
	case *header != "":
		credentials["headerName"] = *header
		err = secret("headerValue")
	}
	if err != nil {
		return nil, err
	}
	if *tenant != "" {
		credentials["tenant"] = *tenant
	}
	var list []string
	for _, s := range strings.Split(*sources, ",") {
		if s = strings.TrimSpace(s); s != "" {
			list = append(list, s)
		}
	}
	body := map[string]any{"kind": *kind, "name": *name, "url": *address, "sources": list, "enabled": !*off}
	if len(credentials) > 0 {
		body["credentials"] = credentials
	}
	return body, nil
}
