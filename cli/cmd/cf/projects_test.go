package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// projectList is the answer of GET /projects: the project Shop with two environments, and the
// project Dashboard.
const projectList = `{"data":[` +
	`{"id":"P1","customerId":"C1","name":"Shop","description":"The online shop.","environment":["MAIL_FROM_ADDRESS","SENTRY_DSN"],"environments":[` +
	`{"id":"E1","name":"production","environment":["APP_ENV","LOG_LEVEL"],"websites":[{"id":"W1","name":"shop.example","kind":"public","status":"running"}],"databaseServers":[{"id":"D1","name":"mariadb-1","engine":"mariadb","status":"running"}]},` +
	`{"id":"E2","name":"staging","environment":[],"websites":[],"databaseServers":[]}]},` +
	`{"id":"P2","customerId":"C1","name":"Dashboard","description":"","environment":[],"environments":[` +
	`{"id":"E3","name":"production","environment":[],"websites":[],"databaseServers":[]}]}]}`

// projectPanel answers for the projects, one website in the environment production of Shop and
// one database server. It keeps the changes.
func projectPanel(t *testing.T, projects string) (*httptest.Server, *[]string) {
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		w.Header().Set("Content-Type", "application/json")
		if r.Method == http.MethodGet {
			switch r.URL.Path {
			case "/api/v1/projects":
				w.Write([]byte(projects))
			case "/api/v1/websites":
				w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","status":"running","environment":["APP_ENV","DATABASE_URL"],` +
					`"project":{"id":"P1","name":"Shop","environmentId":"E1","environmentName":"production","variables":["APP_ENV","LOG_LEVEL","MAIL_FROM_ADDRESS"]}}]}`))
			case "/api/v1/websites/W1/secret-references":
				w.Write([]byte(`{"data":[]}`))
			case "/api/v1/database-servers":
				w.Write([]byte(`{"data":[{"id":"D1","name":"mariadb-1","engine":"mariadb","status":"running","project":null}]}`))
			case "/api/v1/jobs/J1":
				w.Write([]byte(`{"data":{"id":"J1","title":"Apply project variables","state":"succeeded","steps":["Start the container"],"step":1}}`))
			default:
				http.NotFound(w, r)
			}
			return
		}
		calls = append(calls, r.Method+" "+r.URL.Path+" "+strings.TrimSpace(string(body)))
		switch {
		case r.Method == http.MethodPost && r.URL.Path == "/api/v1/projects":
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(`{"id":"P9","customerId":"C1","name":"Blog","description":"","environment":[],"environments":[` +
				`{"id":"E8","name":"production","environment":[],"websites":[],"databaseServers":[]},` +
				`{"id":"E9","name":"staging","environment":[],"websites":[],"databaseServers":[]}]}`))
		case r.URL.Path == "/api/v1/websites/W1/project":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"website":{"id":"W1"},"job":{"id":"J1","title":"Apply environment variables"}}`))
		case r.URL.Path == "/api/v1/database-servers/D1/project":
			if strings.Contains(string(body), "null") {
				w.Write([]byte(`{"id":"D1","name":"mariadb-1","project":null}`))
				return
			}
			w.Write([]byte(`{"id":"D1","name":"mariadb-1","project":{"id":"P1","name":"Shop","environmentId":"E2","environmentName":"staging"}}`))
		case r.URL.Path == "/api/v1/projects/P1/environment":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"project":{"id":"P1"},"jobs":[{"id":"J1","title":"Apply project variables"}]}`))
		default:
			w.Write([]byte(`{"project":{"id":"P1"},"jobs":[]}`))
		}
	}))
	return srv, &calls
}

func TestProjectsListShowsTheEnvironmentsAndTheMembers(t *testing.T) {
	srv, _ := projectPanel(t, projectList)
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"projects", "list"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 3 || strings.Join(strings.Fields(lines[1]), " ") != "Shop production,staging 1 1 C1 P1" ||
		strings.Join(strings.Fields(lines[2]), " ") != "Dashboard production 0 0 C1 P2" {
		t.Errorf("output:\n%s", out)
	}
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"projects", "get", "Shop"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"Variables:     MAIL_FROM_ADDRESS, SENTRY_DSN\n", "Environment:   production (E1)\nVariables:     APP_ENV, LOG_LEVEL\n",
		"Website:       shop.example (public, running)\n", "Database:      mariadb-1 (mariadb, running)\n", "Environment:   staging (E2)\nVariables:     none\n"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in:\n%s", want, out)
		}
	}
}

func TestProjectsCreateSendsTheEnvironments(t *testing.T) {
	srv, calls := projectPanel(t, projectList)
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"projects", "create", "Blog", "--customer", "C1", "--environments", "production, Staging,"}); err != nil {
		t.Fatal(err)
	}
	if want := `POST /api/v1/projects {"customerId":"C1","environments":["production","staging"],"name":"Blog"}`; len(*calls) != 1 || (*calls)[0] != want {
		t.Errorf("calls = %v, want %s", *calls, want)
	}
	if !strings.Contains(out.String(), "Name:          Blog\n") || !strings.Contains(out.String(), "Environment:   staging (E9)\n") {
		t.Errorf("output:\n%s", out)
	}
}

func TestProjectsAddAndRemoveMembers(t *testing.T) {
	srv, calls := projectPanel(t, projectList)
	defer srv.Close()
	a, out := testApp(srv)
	for _, args := range [][]string{
		{"projects", "add", "Shop", "Staging", "shop.example"},
		{"projects", "remove", "shop.example"},
		{"projects", "add-database-server", "Shop", "staging", "mariadb-1"},
		{"projects", "remove-database-server", "mariadb-1"},
	} {
		if err := a.dispatch(context.Background(), args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	want := []string{
		`PUT /api/v1/websites/W1/project {"environmentId":"E2"}`,
		`PUT /api/v1/websites/W1/project {"environmentId":null}`,
		`PUT /api/v1/database-servers/D1/project {"environmentId":"E2"}`,
		`PUT /api/v1/database-servers/D1/project {"environmentId":null}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	for _, want := range []string{"Apply project variables: complete.\n", "The database server mariadb-1 is in the environment staging of the project Shop.\n",
		"The database server mariadb-1 is in no project.\n"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in:\n%s", want, out)
		}
	}
	if err := a.dispatch(context.Background(), []string{"projects", "add", "Shop", "preview", "shop.example"}); err == nil ||
		!strings.Contains(err.Error(), "Its environments are: production, staging") {
		t.Errorf("an unknown environment: %v", err)
	}
}

func TestProjectsChangeTheProjectAndItsEnvironments(t *testing.T) {
	srv, calls := projectPanel(t, projectList)
	defer srv.Close()
	a, out := testApp(srv)
	for _, args := range [][]string{
		{"projects", "set", "Shop", "--name", "Store", "--description", ""},
		{"projects", "environment-add", "Shop", "Preview"},
		{"projects", "environment-rename", "Shop", "staging", "qa"},
		{"projects", "environment-delete", "Shop", "staging"},
		{"projects", "delete", "Dashboard"},
	} {
		if err := a.dispatch(context.Background(), args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	want := []string{
		`PATCH /api/v1/projects/P1 {"description":"","name":"Store"}`,
		`POST /api/v1/projects/P1/environments {"name":"preview"}`,
		`PATCH /api/v1/project-environments/E2 {"name":"qa"}`,
		`DELETE /api/v1/project-environments/E2 `,
		`DELETE /api/v1/projects/P2 `,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	if !strings.Contains(out.String(), "The project Dashboard is removed. Its websites and database servers stay, in no project.\n") {
		t.Errorf("output:\n%s", out)
	}
	if err := a.dispatch(context.Background(), []string{"projects", "set", "Shop"}); err == nil {
		t.Error("set with no change: no error")
	}
}

func TestEnvSetWithProjectAndEnvironmentReadsTheValueFromStdin(t *testing.T) {
	srv, calls := projectPanel(t, projectList)
	defer srv.Close()
	a, out := testApp(srv)
	a.in = strings.NewReader("https://key@sentry.example/1\ndebug\n")
	for _, args := range [][]string{
		{"env", "set", "--project", "Shop", "SENTRY_DSN"},
		{"env", "set", "--project", "P1", "--environment", "staging", "LOG_LEVEL"},
		{"env", "unset", "--environment=staging", "--project=Shop", "LOG_LEVEL", "DEBUG"},
	} {
		if err := a.dispatch(context.Background(), args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	want := []string{
		`PATCH /api/v1/projects/P1/environment {"variables":{"SENTRY_DSN":"https://key@sentry.example/1"}}`,
		`PATCH /api/v1/project-environments/E2/environment {"variables":{"LOG_LEVEL":"debug"}}`,
		`PATCH /api/v1/project-environments/E2/environment {"variables":{"DEBUG":null,"LOG_LEVEL":null}}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	if strings.Contains(out.String(), "sentry.example") || !strings.Contains(out.String(), "Apply project variables: complete.\n") ||
		!strings.Contains(out.String(), "The variable LOG_LEVEL of the environment staging of the project Shop is set.\n") {
		t.Errorf("output:\n%s", out)
	}
	// A value is never an argument.
	if err := a.dispatch(context.Background(), []string{"env", "set", "--project", "Shop", "SENTRY_DSN", "value"}); err == nil {
		t.Error("a value as an argument: no error")
	}
	if err := a.dispatch(context.Background(), []string{"env", "set", "--environment", "staging", "LOG_LEVEL"}); err == nil {
		t.Error("no --project: no error")
	}
	if len(*calls) != 3 {
		t.Errorf("calls = %v", *calls)
	}
}

func TestEnvListShowsTheNamesFromTheProject(t *testing.T) {
	srv, _ := projectPanel(t, projectList)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"env", "list", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	want := "APP_ENV (replaces the value from project Shop/production)\nDATABASE_URL\n" +
		"LOG_LEVEL (from project Shop/production)\nMAIL_FROM_ADDRESS (from project Shop/production)\n"
	if out.String() != want {
		t.Errorf("output:\n%s\nwant:\n%s", out, want)
	}
	// The JSON output keeps the names of the variables of the website and its references only.
	out.Reset()
	if err := a.dispatch(ctx, []string{"env", "list", "shop.example", "--json"}); err != nil {
		t.Fatal(err)
	}
	if strings.Join(strings.Fields(out.String()), "") != `{"environment":["APP_ENV","DATABASE_URL"],"secretReferences":[]}` {
		t.Errorf("JSON output:\n%s", out)
	}
	a.json = false
	out.Reset()
	for _, args := range [][]string{{"env", "list", "--project", "Shop"}, {"env", "list", "--project", "Shop", "--environment", "staging"}} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatal(err)
		}
	}
	if want := "MAIL_FROM_ADDRESS\nSENTRY_DSN\nThe environment staging of the project Shop has no shared variables.\n"; out.String() != want {
		t.Errorf("output:\n%s\nwant:\n%s", out, want)
	}
}

func TestFindProjectByNameOrID(t *testing.T) {
	// Two customers have a project with the name Shop.
	list := strings.TrimSuffix(projectList, "]}") + `,{"id":"P3","customerId":"C2","name":"Shop","environment":[],"environments":[]}]}`
	for _, c := range []struct {
		projects, ref, id, err string
	}{
		{projectList, "Shop", "P1", ""},
		{projectList, "P2", "P2", ""},
		{projectList, "shop", "", "there is no project shop"},
		{list, "Shop", "", "Use the ID"},
		{list, "P3", "P3", ""},
	} {
		srv, _ := projectPanel(t, c.projects)
		a, _ := testApp(srv)
		p, err := a.findProject(context.Background(), c.ref)
		srv.Close()
		if c.err != "" {
			if err == nil || !strings.Contains(err.Error(), c.err) {
				t.Errorf("%s: error %v, want %q", c.ref, err, c.err)
			}
			continue
		}
		if err != nil || p["id"] != c.id {
			t.Errorf("%s: %v %v, want %s", c.ref, p["id"], err, c.id)
		}
	}
	if !builtin["projects"] || !builtin["project"] {
		t.Error("projects is a command of cf. A plugin must not replace it")
	}
}
