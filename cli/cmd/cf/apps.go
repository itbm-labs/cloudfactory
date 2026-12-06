package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"strings"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// apps shows the catalogue: the apps of the installed app packs (cf-app/1). A customer installs
// an app in a new website with cf websites create --app.
func (a *app) apps(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "list", "ls":
		fs := flag.NewFlagSet("list", flag.ContinueOnError)
		fs.SetOutput(a.err)
		customer := fs.String("customer", "", "the customer ID for the plan values. The default is your customer.")
		if err := fs.Parse(args); err != nil {
			return err
		}
		out, err := a.appCatalogue(ctx, *customer)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		rows := make([]map[string]any, 0, len(out.Data))
		for _, x := range out.Data {
			rows = append(rows, map[string]any{
				"slug":      x["slug"],
				"name":      x["name"],
				"version":   x["version"],
				"runtimes":  appRuntimes(x["runtimes"]),
				"databases": appEngines(x["databases"]),
				"available": x["available"],
			})
		}
		a.table(rows, []string{"slug", "name", "version", "runtimes", "databases", "available"})
		// An administrator with no customer gets no plan values.
		if out.Meta["appsLimit"] == nil {
			fmt.Fprintln(a.out, "Give --customer ID to see the number of websites with an app that the plan of a customer allows.")
			return nil
		}
		fmt.Fprintf(a.out, "Websites with an app: %s of %s\n", cell(out.Meta["appsUsed"]), cell(out.Meta["appsLimit"]))
		return nil
	}
	return fmt.Errorf("unknown command apps %s", sub)
}

// appCatalogueAnswer is the answer of GET /v1/apps.
type appCatalogueAnswer struct {
	Data []map[string]any `json:"data"`
	Meta map[string]any   `json:"meta"`
}

// appCatalogue gets the catalogue with the plan values of the customer. With no customer, the
// panel uses the customer of the user.
func (a *app) appCatalogue(ctx context.Context, customer string) (appCatalogueAnswer, error) {
	q := url.Values{}
	if customer != "" {
		q.Set("customerId", customer)
	}
	var out appCatalogueAnswer
	err := a.api.Do(ctx, http.MethodGet, "/apps", q, nil, &out)
	return out, err
}

// appRuntimes gives the runtimes of an app with the versions that the panel has:
// "frankenphp 8.5,8.4; node 24". The panel leaves out a runtime with no version.
func appRuntimes(v any) string {
	list, _ := v.([]any)
	out := make([]string, 0, len(list))
	for _, x := range list {
		r, _ := x.(map[string]any)
		versions, _ := r["versions"].([]any)
		names := make([]string, 0, len(versions))
		for _, y := range versions {
			ver, _ := y.(map[string]any)
			names = append(names, cell(ver["version"]))
		}
		out = append(out, cell(r["runtime"])+" "+strings.Join(names, ","))
	}
	if len(out) == 0 {
		return "-"
	}
	return strings.Join(out, "; ")
}

// appEngines gives the database engines of an app: "mariadb,postgresql".
func appEngines(v any) string {
	list, _ := v.([]any)
	out := make([]string, 0, len(list))
	for _, x := range list {
		d, _ := x.(map[string]any)
		out = append(out, cell(d["engine"]))
	}
	if len(out) == 0 {
		return "-"
	}
	return strings.Join(out, ",")
}

// appValues are the values of an app that cf websites create sends: the flag, the key in the
// app object of the request, and the help text of the flag.
var appValues = []struct{ flag, key, usage string }{
	{"title", "title", "the title of the site"},
	{"admin-user", "adminUser", "the user name of the first administrator"},
	{"admin-email", "adminEmail", "the email address of the first administrator"},
	{"locale", "locale", "the language of the app, for example en_GB"},
	{"timezone", "timezone", "the time zone of the app, for example Europe/London"},
}

// addAppFlags adds the flags of an app to cf websites create. Give a value only when the app
// asks for it: cf apps list --json shows the fields of each app.
func addAppFlags(fs *flag.FlagSet) {
	fs.String("app", "", "the slug of an app from cf apps list, for example joomla. The panel installs the app in the new website.")
	fs.String("engine", "", "the database engine of the app, for example mariadb, or none. The default is the first engine of the app.")
	for _, v := range appValues {
		fs.String(v.flag, "", v.usage+", when the app asks for it")
	}
}

// appBody adds the app object to the body of cf websites create. With no --image, the website
// gets the first version of the first runtime of the app that the panel has. With no --engine,
// the app gets its first engine.
func (a *app) appBody(ctx context.Context, fs *flag.FlagSet, body map[string]any) error {
	slug := strings.ToLower(fs.Lookup("app").Value.String())
	if slug == "" {
		if given(fs, "engine") {
			return errors.New("--engine is the database engine of an app: give --app SLUG")
		}
		for _, v := range appValues {
			if given(fs, v.flag) {
				return fmt.Errorf("--%s is a value of an app: give --app SLUG", v.flag)
			}
		}
		return nil
	}
	in := map[string]any{"pack": slug, "engine": fs.Lookup("engine").Value.String()}
	for _, v := range appValues {
		if given(fs, v.flag) {
			in[v.key] = fs.Lookup(v.flag).Value.String()
		}
	}
	if body["imageId"] == "" || in["engine"] == "" {
		customer, _ := body["customerId"].(string)
		out, err := a.appCatalogue(ctx, customer)
		if err != nil {
			return err
		}
		var entry map[string]any
		for _, x := range out.Data {
			if x["slug"] == slug {
				entry = x
				break
			}
		}
		if entry == nil {
			return fmt.Errorf("there is no app %s; see cf apps list", slug)
		}
		if body["imageId"] == "" {
			image := appDefaultImage(entry["runtimes"])
			if image == "" {
				return fmt.Errorf("the panel has no runtime version for the app %s; see cf apps list", slug)
			}
			body["imageId"] = image
		}
		if in["engine"] == "" {
			databases, _ := entry["databases"].([]any)
			if len(databases) == 0 {
				return fmt.Errorf("the panel has no database engine for the app %s; see cf apps list", slug)
			}
			d, _ := databases[0].(map[string]any)
			in["engine"] = d["engine"]
		}
	}
	body["app"] = in
	return nil
}

// appDefaultImage gives the image ID of the first version of the first runtime that has a
// version, or "".
func appDefaultImage(v any) string {
	list, _ := v.([]any)
	for _, x := range list {
		r, _ := x.(map[string]any)
		versions, _ := r["versions"].([]any)
		if len(versions) > 0 {
			ver, _ := versions[0].(map[string]any)
			id, _ := ver["imageId"].(string)
			return id
		}
	}
	return ""
}

// createAppWebsite sends cf websites create with an app. It shows the password of the
// administrator one time, as cf wordpress install does, then waits for the job.
func (a *app) createAppWebsite(ctx context.Context, body map[string]any) error {
	var out map[string]json.RawMessage
	if err := a.api.Do(ctx, http.MethodPost, "/websites", nil, body, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	var answer struct {
		Admin *struct {
			User     string `json:"user"`
			Email    string `json:"email"`
			Password string `json:"password"`
			URL      string `json:"url"`
		} `json:"admin"`
	}
	json.Unmarshal(out["app"], &answer)
	if admin := answer.Admin; admin != nil {
		if admin.User != "" {
			fmt.Fprintf(a.out, "Administrator: %s\n", admin.User)
		}
		if admin.Email != "" {
			fmt.Fprintf(a.out, "Email: %s\n", admin.Email)
		}
		fmt.Fprintf(a.out, "Password: %s\nSign in at: %s\nCopy the password now. The panel does not show it again.\n", admin.Password, admin.URL)
	}
	if err := a.followJob(ctx, out); err != nil {
		return err
	}
	fmt.Fprintf(a.out, "The panel installs the app after the website is ready. To see the state of the install, run: cf websites get %s\n", body["name"])
	return nil
}

// printWebsiteApp shows the app of a website in cf websites get.
func (a *app) printWebsiteApp(website string, w *client.WebsiteApp) {
	if w == nil {
		return
	}
	fmt.Fprintf(a.out, "App:      %s %s (%s)\n", w.Name, w.Version, w.Status)
	switch w.Status {
	case "ready":
		fmt.Fprintf(a.out, "Admin:    %s\n", w.AdminURL)
	case "failed":
		fmt.Fprintf(a.out, "Error:    %s\n", w.Error)
		if w.CanContinue {
			fmt.Fprintf(a.out, "To make the website and continue the install, run: cf websites retry %s\n", website)
		} else {
			fmt.Fprintln(a.out, "To try again, remove the website and install the app in a new website.")
		}
	}
}
