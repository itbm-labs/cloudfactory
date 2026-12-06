package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"sort"
	"strings"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// Projects (docs/projects.md). A project of a customer groups websites and database servers in
// environments, for example "production", "staging" and "preview". The project and each
// environment have shared environment variables. A website gets the variables of its project,
// then the variables of its environment, then its own variables. A later value replaces an
// earlier value with the same name. The panel gives the names of the variables, never the
// values.

// findProject gets a project by its name or by its ID. A name is unique only for one customer,
// so a name that more than one customer uses is an error.
func (a *app) findProject(ctx context.Context, ref string) (map[string]any, error) {
	rows, err := client.All[map[string]any](ctx, a.api, "/projects", nil)
	if err != nil {
		return nil, err
	}
	var found []map[string]any
	for _, p := range rows {
		if p["name"] == ref {
			found = append(found, p)
		}
	}
	switch len(found) {
	case 0:
		for _, p := range rows {
			if p["id"] == ref {
				return p, nil
			}
		}
		return nil, fmt.Errorf("there is no project %s", ref)
	case 1:
		return found[0], nil
	}
	return nil, fmt.Errorf("more than one customer has a project with the name %s. Use the ID: cf projects list", ref)
}

// projectEnvironments gives the environments of a project.
func projectEnvironments(p map[string]any) []map[string]any {
	return projectMembers(p["environments"])
}

// projectMembers gives the objects of a list in an answer of the API.
func projectMembers(v any) []map[string]any {
	list, _ := v.([]any)
	out := make([]map[string]any, 0, len(list))
	for _, x := range list {
		if m, ok := x.(map[string]any); ok {
			out = append(out, m)
		}
	}
	return out
}

// findEnvironment gets an environment of a project by its name or by its ID. The name of an
// environment has only lower-case letters.
func findEnvironment(p map[string]any, ref string) (map[string]any, error) {
	var names []string
	for _, e := range projectEnvironments(p) {
		if e["name"] == strings.ToLower(ref) || e["id"] == ref {
			return e, nil
		}
		names = append(names, cell(e["name"]))
	}
	return nil, fmt.Errorf("the project %s has no environment %s. Its environments are: %s", cell(p["name"]), ref, strings.Join(names, ", "))
}

// variableList gives the names of the shared variables, or "none".
func variableList(v any) string {
	names := ids(v)
	if len(names) == 0 {
		return "none"
	}
	return strings.Join(names, ", ")
}

// printProject shows a project, its environments and their members.
func (a *app) printProject(p map[string]any) error {
	if a.json {
		return a.printJSON(p)
	}
	fmt.Fprintf(a.out, "Name:          %s\nID:            %s\nCustomer:      %s\n", cell(p["name"]), cell(p["id"]), cell(p["customerId"]))
	if d, _ := p["description"].(string); d != "" {
		fmt.Fprintf(a.out, "Description:   %s\n", cell(d))
	}
	fmt.Fprintf(a.out, "Variables:     %s\n", variableList(p["environment"]))
	for _, e := range projectEnvironments(p) {
		fmt.Fprintf(a.out, "\nEnvironment:   %s (%s)\nVariables:     %s\n", cell(e["name"]), cell(e["id"]), variableList(e["environment"]))
		for _, w := range projectMembers(e["websites"]) {
			fmt.Fprintf(a.out, "Website:       %s (%s, %s)\n", cell(w["name"]), cell(w["kind"]), cell(w["status"]))
		}
		for _, s := range projectMembers(e["databaseServers"]) {
			fmt.Fprintf(a.out, "Database:      %s (%s, %s)\n", cell(s["name"]), cell(s["engine"]), cell(s["status"]))
		}
	}
	return nil
}

// projectChange sends a change that gives a job for each website whose variables change. It
// shows done, then waits for the jobs unless --no-wait is set. A failure of one website does
// not stop the wait for the others.
func (a *app) projectChange(ctx context.Context, method, path string, body any, done string) error {
	var out map[string]json.RawMessage
	if err := a.api.Do(ctx, method, path, nil, body, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	fmt.Fprintln(a.out, done)
	var jobs []client.Job
	json.Unmarshal(out["jobs"], &jobs)
	var errs []error
	for _, job := range jobs {
		if a.noWait {
			fmt.Fprintf(a.out, "Job %s is in the queue: %s\n", job.ID, job.Title)
			continue
		}
		errs = append(errs, a.wait(ctx, job.ID))
	}
	return errors.Join(errs...)
}

// databaseServerProject puts a database server in an environment of a project, or takes it
// out of its project when environmentID is nil. A database server has no shared variables, so
// the change gives no job.
func (a *app) databaseServerProject(ctx context.Context, s map[string]any, environmentID any) error {
	var out map[string]any
	if err := a.api.Do(ctx, http.MethodPut, "/database-servers/"+url.PathEscape(cell(s["id"]))+"/project", nil, map[string]any{"environmentId": environmentID}, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	if p, ok := out["project"].(map[string]any); ok {
		fmt.Fprintf(a.out, "The database server %s is in the environment %s of the project %s.\n", cell(out["name"]), cell(p["environmentName"]), cell(p["name"]))
		return nil
	}
	fmt.Fprintf(a.out, "The database server %s is in no project.\n", cell(out["name"]))
	return nil
}

// projects manages the projects of the customers and their environments.
func (a *app) projects(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "list", "ls":
		fs := flag.NewFlagSet("list", flag.ContinueOnError)
		customer := fs.String("customer", "", "show the projects of this customer ID")
		if err := fs.Parse(args); err != nil {
			return err
		}
		q := url.Values{}
		if *customer != "" {
			q.Set("customerId", *customer)
		}
		rows, err := client.All[map[string]any](ctx, a.api, "/projects", q)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(rows)
		}
		for _, p := range rows {
			var names []string
			websites, databaseServers := 0, 0
			for _, e := range projectEnvironments(p) {
				names = append(names, cell(e["name"]))
				websites += len(projectMembers(e["websites"]))
				databaseServers += len(projectMembers(e["databaseServers"]))
			}
			p["environments"] = strings.Join(names, ",")
			p["websites"] = websites
			p["databaseServers"] = databaseServers
		}
		a.table(rows, []string{"name", "environments", "websites", "databaseServers", "customerId", "id"})
		return nil
	case "create":
		if err := need(args, 1, "a name"); err != nil {
			return err
		}
		fs := flag.NewFlagSet("create", flag.ContinueOnError)
		description := fs.String("description", "", "a short description of the project")
		customer := fs.String("customer", "", "the customer ID. With none, it is your customer.")
		environments := fs.String("environments", "", `the names of the environments, for example production,staging. With none, the project has the environment "production".`)
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		body := map[string]any{"name": args[0]}
		if *description != "" {
			body["description"] = *description
		}
		if *customer != "" {
			body["customerId"] = *customer
		}
		if given(fs, "environments") {
			names := []string{}
			for _, name := range strings.Split(*environments, ",") {
				if name = strings.ToLower(strings.TrimSpace(name)); name != "" {
					names = append(names, name)
				}
			}
			body["environments"] = names
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/projects", nil, body, &out); err != nil {
			return err
		}
		return a.printProject(out)
	case "remove":
		if err := need(args, 1, "a website"); err != nil {
			return err
		}
		w, err := a.api.FindWebsite(ctx, args[0])
		if err != nil {
			return err
		}
		return a.change(ctx, http.MethodPut, "/websites/"+w.ID+"/project", map[string]any{"environmentId": nil})
	case "remove-database-server":
		if err := need(args, 1, "a database server"); err != nil {
			return err
		}
		s, err := a.findDatabaseServer(ctx, args[0])
		if err != nil {
			return err
		}
		return a.databaseServerProject(ctx, s, nil)
	}
	if err := need(args, 1, "a project"); err != nil {
		return err
	}
	p, err := a.findProject(ctx, args[0])
	if err != nil {
		return err
	}
	path := "/projects/" + url.PathEscape(cell(p["id"]))
	rest := args[1:]
	var out map[string]any
	switch sub {
	case "get", "show":
		return a.printProject(p)
	case "set":
		fs := flag.NewFlagSet("set", flag.ContinueOnError)
		name := fs.String("name", "", "the new name of the project")
		description := fs.String("description", "", `the new description. Give "" for no description.`)
		if err := fs.Parse(rest); err != nil {
			return err
		}
		body := map[string]any{}
		if given(fs, "name") {
			body["name"] = *name
		}
		if given(fs, "description") {
			body["description"] = *description
		}
		if len(body) == 0 {
			return errors.New("give --name or --description")
		}
		if err := a.api.Do(ctx, http.MethodPatch, path, nil, body, &out); err != nil {
			return err
		}
	case "delete", "rm":
		return a.projectChange(ctx, http.MethodDelete, path, nil,
			fmt.Sprintf("The project %s is removed. Its websites and database servers stay, in no project.", cell(p["name"])))
	case "environment-add":
		if err := need(rest, 1, "the name of the environment"); err != nil {
			return err
		}
		if err := a.api.Do(ctx, http.MethodPost, path+"/environments", nil, map[string]any{"name": strings.ToLower(rest[0])}, &out); err != nil {
			return err
		}
	case "environment-rename", "environment-delete", "add", "add-database-server":
		if err := need(rest, 1, "an environment"); err != nil {
			return err
		}
		e, err := findEnvironment(p, rest[0])
		if err != nil {
			return err
		}
		envPath := "/project-environments/" + url.PathEscape(cell(e["id"]))
		switch sub {
		case "environment-rename":
			if err := need(rest, 2, "the new name of the environment"); err != nil {
				return err
			}
			if err := a.api.Do(ctx, http.MethodPatch, envPath, nil, map[string]any{"name": strings.ToLower(rest[1])}, &out); err != nil {
				return err
			}
		case "environment-delete":
			return a.projectChange(ctx, http.MethodDelete, envPath, nil,
				fmt.Sprintf("The environment %s of the project %s is removed. Its websites and database servers stay, in no project.", cell(e["name"]), cell(p["name"])))
		case "add":
			if err := need(rest, 2, "a website"); err != nil {
				return err
			}
			w, err := a.api.FindWebsite(ctx, rest[1])
			if err != nil {
				return err
			}
			// The website gets the shared variables. When they change its variables, it gets a
			// new container with no stop.
			return a.change(ctx, http.MethodPut, "/websites/"+w.ID+"/project", map[string]any{"environmentId": e["id"]})
		case "add-database-server":
			if err := need(rest, 2, "a database server"); err != nil {
				return err
			}
			s, err := a.findDatabaseServer(ctx, rest[1])
			if err != nil {
				return err
			}
			return a.databaseServerProject(ctx, s, e["id"])
		}
	default:
		return fmt.Errorf("unknown command projects %s; see cf help", sub)
	}
	return a.printProject(out)
}

// projectEnv runs "cf env list|set|unset --project PROJECT [--environment ENVIRONMENT]": the
// shared variables of a project or of an environment of the project. Each website whose
// variables change gets a new container, with no stop. As for a website, a value is not an
// argument: it comes from CF_VALUE, stdin or --from ACCOUNT:PATH#KEY (a secret manager).
func (a *app) projectEnv(ctx context.Context, sub string, args []string) error {
	fs := flag.NewFlagSet("env "+sub, flag.ContinueOnError)
	project := fs.String("project", "", "the project: a name or an ID")
	environment := fs.String("environment", "", "an environment of the project. With none, the command uses the variables of the project.")
	from := fs.String("from", "", "set: the value comes from a secret manager, as ACCOUNT:PATH#KEY")
	rest, err := parseAnywhere(fs, args)
	if err != nil {
		return err
	}
	if *project == "" {
		return errors.New("give the project with --project PROJECT")
	}
	if sub != "list" && sub != "set" && sub != "unset" {
		return fmt.Errorf("unknown command env %s", sub)
	}
	if given(fs, "from") && sub != "set" {
		return errors.New("only cf env set takes --from")
	}
	p, err := a.findProject(ctx, *project)
	if err != nil {
		return err
	}
	names := ids(p["environment"])
	refs := secretRefs(p["secretReferences"])
	path := "/projects/" + url.PathEscape(cell(p["id"])) + "/environment"
	of := "project " + cell(p["name"])
	if given(fs, "environment") {
		e, err := findEnvironment(p, *environment)
		if err != nil {
			return err
		}
		names = ids(e["environment"])
		refs = secretRefs(e["secretReferences"])
		path = "/project-environments/" + url.PathEscape(cell(e["id"])) + "/environment"
		of = fmt.Sprintf("environment %s of the project %s", cell(e["name"]), cell(p["name"]))
	}
	refsPath := strings.TrimSuffix(path, "/environment") + "/secret-references"
	switch sub {
	case "list":
		if a.json {
			return a.printJSON(map[string]any{"environment": names, "secretReferences": refs})
		}
		lines := withRefs(names, refs)
		if len(lines) == 0 {
			fmt.Fprintf(a.out, "The %s has no shared variables.\n", of)
		}
		for _, line := range lines {
			fmt.Fprintln(a.out, line)
		}
		return nil
	case "set":
		if err := need(rest, 1, "the name of the variable"); err != nil {
			return err
		}
		// A second word can be a value. The shell history keeps it, so cf does not use it.
		if len(rest) > 1 {
			return errors.New("give one name. The value comes from CF_VALUE, stdin or --from, not from an argument")
		}
		if given(fs, "from") {
			owner, _ := p["customerId"].(string)
			body, err := a.refChange(ctx, rest[0], *from, owner)
			if err != nil {
				return err
			}
			return a.projectChange(ctx, http.MethodPatch, refsPath, body,
				fmt.Sprintf("The variable %s of the %s gets its value from the secret manager.", rest[0], of))
		}
		value, err := a.secret("CF_VALUE", "Value of "+rest[0]+": ")
		if err != nil {
			return err
		}
		return a.projectChange(ctx, http.MethodPatch, path, map[string]any{"variables": map[string]any{rest[0]: value}},
			fmt.Sprintf("The variable %s of the %s is set.", rest[0], of))
	}
	if err := need(rest, 1, "the name of the variable"); err != nil {
		return err
	}
	values, removed := splitRefs(rest, refs)
	if len(removed) > 0 {
		if err := a.projectChange(ctx, http.MethodPatch, refsPath, map[string]any{"references": removed},
			fmt.Sprintf("The secret references are removed from the %s.", of)); err != nil {
			return err
		}
	}
	if len(values) == 0 {
		return nil
	}
	return a.projectChange(ctx, http.MethodPatch, path, map[string]any{"variables": values},
		fmt.Sprintf("The variables are removed from the %s.", of))
}

// websiteEnvNames gives the names of the variables of a website. A reference shows the
// location of its value. A name that the website gets from its project shows the project and
// the environment.
func websiteEnvNames(w client.Website, refs []secretRef) []string {
	notes := map[string][]string{}
	for _, name := range w.Environment {
		notes[name] = nil
	}
	for _, r := range refs {
		notes[r.Name] = []string{"from the secret manager " + r.from()}
	}
	if w.Project != nil {
		from := w.Project.Name + "/" + w.Project.EnvironmentName
		for _, name := range w.Project.Variables {
			if note, own := notes[name]; own {
				notes[name] = append(note, "replaces the value from project "+from)
			} else {
				notes[name] = []string{"from project " + from}
			}
		}
	}
	names := make([]string, 0, len(notes))
	for name := range notes {
		names = append(names, name)
	}
	sort.Strings(names)
	out := make([]string, 0, len(names))
	for _, name := range names {
		if len(notes[name]) == 0 {
			out = append(out, name)
			continue
		}
		out = append(out, name+" ("+strings.Join(notes[name], ", ")+")")
	}
	return out
}
