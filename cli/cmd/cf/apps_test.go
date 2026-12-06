package main

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// appPanel answers like the panel API for the app catalogue and the new websites with an app.
// It records each request as "METHOD path?query body".
func appPanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	const joomla = `{"slug":"joomla","name":"Joomla","description":"Joomla with a database.","publisher":"Cloudfactory","packVersion":"1.0.0","version":"6.2.1",` +
		`"runtimes":[{"runtime":"frankenphp","label":"FrankenPHP","versions":[{"version":"8.5","imageId":"IMG85"},{"version":"8.4","imageId":"IMG84"}]},` +
		`{"runtime":"apache-php-fpm","label":"Apache with PHP-FPM","versions":[{"version":"8.4","imageId":"IMGA84"}]}],` +
		`"databases":[{"engine":"mariadb","name":"MariaDB"},{"engine":"postgresql","name":"PostgreSQL"}],` +
		`"fields":["title","adminUser","adminEmail"],"minMemory":"256","minDisk":"1024","phpExtensions":["intl","gd","zip"],"adminPath":"/administrator/","available":true}`
	const notes = `{"slug":"notes","name":"Notes","description":"Notes with SQLite.","publisher":"Example Packs Ltd","packVersion":"2.0.0","version":"1.4",` +
		`"runtimes":[],"databases":[{"engine":"none","name":"No database"}],"fields":["timezone"],"minMemory":null,"minDisk":null,"phpExtensions":[],"adminPath":"/","available":false}`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		call := r.Method + " " + strings.TrimPrefix(r.URL.Path, "/api/v1")
		if r.URL.RawQuery != "" {
			call += "?" + r.URL.RawQuery
		}
		calls = append(calls, strings.TrimSpace(call+" "+string(body)))
		switch path := strings.TrimPrefix(r.URL.Path, "/api/v1"); {
		case path == "/apps":
			meta := `{"appsLimit":5,"appsUsed":1}`
			if r.URL.Query().Get("customerId") == "" && r.Header.Get("Authorization") == "Bearer cft_admin" {
				meta = `{"appsLimit":null,"appsUsed":null}`
			}
			w.Write([]byte(`{"data":[` + joomla + `,` + notes + `],"meta":` + meta + `}`))
		case path == "/websites" && r.Method == http.MethodPost:
			var in map[string]any
			json.Unmarshal(body, &in)
			admin := `null`
			if app, _ := in["app"].(map[string]any); app["pack"] == "joomla" {
				admin = `{"user":"olu","email":"olu@example.com","password":"Pw4AbCdEfGhIjKlMnOpQrSt","url":"https://shop.example/administrator/"}`
			}
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"website":{"id":"W3","name":"shop.example"},"job":{"id":"J1","title":"Create website shop.example","state":"queued"},"app":{"admin":` + admin + `}}`))
		case path == "/jobs/J1":
			w.Write([]byte(`{"data":{"id":"J1","title":"Create website shop.example","state":"succeeded","steps":["Create the website"],"step":1,"error":null}}`))
		case path == "/websites/W3":
			w.Write([]byte(`{"data":{"id":"W3","name":"shop.example","status":"running","runtime":{"image":"FrankenPHP 8.5"},` +
				`"app":{"slug":"joomla","name":"Joomla","version":"6.2.1","packVersion":"1.0.0","engine":"mariadb","status":"ready","error":null,"adminUser":"olu","adminUrl":"https://shop.example/administrator/"}}}`))
		case path == "/websites/W4":
			w.Write([]byte(`{"data":{"id":"W4","name":"notes.example","status":"stopped","runtime":{"image":"Node.js 24"},` +
				`"app":{"slug":"notes","name":"Notes","version":"1.4","packVersion":"2.0.0","engine":"none","status":"failed","error":"the build command 1 failed with the exit status 1","adminUser":null,"adminUrl":"https://notes.example/"}}}`))
		case path == "/websites/W6":
			w.Write([]byte(`{"data":{"id":"W6","name":"wiki.example","status":"failed","runtime":{"image":"FrankenPHP 8.5"},` +
				`"app":{"slug":"joomla","name":"Joomla","version":"6.2.1","packVersion":"1.0.0","engine":"mariadb","status":"failed","error":"registry gave status 503","canContinue":true,"adminUser":"olu","adminUrl":"https://wiki.example/administrator/"}}}`))
		case path == "/websites/W5":
			w.Write([]byte(`{"data":{"id":"W5","name":"plain.example","status":"running","runtime":{"image":"FrankenPHP 8.5"},"app":null}}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	return srv, &calls
}

// The catalogue shows each app with the runtime versions and the engines that the panel has,
// and the plan line of the customer.
func TestAppsList(t *testing.T) {
	srv, calls := appPanel(t)
	defer srv.Close()
	a, out := testApp(srv)

	if err := a.dispatch(context.Background(), []string{"apps", "list", "--customer", "C1"}); err != nil {
		t.Fatal(err)
	}
	if len(*calls) != 1 || (*calls)[0] != "GET /apps?customerId=C1" {
		t.Errorf("calls: %v", *calls)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 4 {
		t.Fatalf("output:\n%s", out)
	}
	for i, want := range [][]string{
		{"SLUG", "NAME", "VERSION", "RUNTIMES", "DATABASES", "AVAILABLE"},
		{"joomla", "Joomla", "6.2.1", "frankenphp 8.5,8.4; apache-php-fpm 8.4", "mariadb,postgresql", "yes"},
		{"notes", "Notes", "1.4", " - ", "none", "no"},
	} {
		for _, s := range want {
			if !strings.Contains(lines[i], s) {
				t.Errorf("line %d has no %q:\n%s", i, s, out)
			}
		}
	}
	if lines[3] != "Websites with an app: 1 of 5" {
		t.Errorf("plan line: %q", lines[3])
	}

	out.Reset()
	if err := a.dispatch(context.Background(), []string{"apps", "list", "--json"}); err != nil {
		t.Fatal(err)
	}
	var answer struct {
		Data []map[string]any `json:"data"`
		Meta map[string]any   `json:"meta"`
	}
	if err := json.Unmarshal(out.Bytes(), &answer); err != nil || len(answer.Data) != 2 || answer.Meta["appsLimit"] != float64(5) {
		t.Errorf("json output (%v):\n%s", err, out)
	}
}

// An administrator with no customer gets no plan values. The command tells how to see them.
func TestAppsListWithNoCustomer(t *testing.T) {
	srv, _ := appPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	a.api.Token = "cft_admin"

	if err := a.dispatch(context.Background(), []string{"apps", "list"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Give --customer ID") || strings.Contains(out.String(), "Websites with an app:") {
		t.Errorf("output:\n%s", out)
	}
}

// cf websites create --app sends the app object with the values that the user gave, and shows
// the password of the administrator one time.
func TestWebsitesCreateWithAnApp(t *testing.T) {
	srv, calls := appPanel(t)
	defer srv.Close()
	a, out := testApp(srv)

	err := a.dispatch(context.Background(), []string{"websites", "create", "shop.example", "--image", "IMG84", "--plan", "P1",
		"--app", "joomla", "--engine", "postgresql", "--title", "My site", "--admin-user", "olu", "--admin-email", "olu@example.com"})
	if err != nil {
		t.Fatal(err)
	}
	want := `POST /websites {"app":{"adminEmail":"olu@example.com","adminUser":"olu","engine":"postgresql","pack":"joomla","title":"My site"},"imageId":"IMG84","name":"shop.example","planId":"P1"}`
	if len(*calls) != 2 || (*calls)[0] != want || (*calls)[1] != "GET /jobs/J1" {
		t.Errorf("calls:\n%v\nwant first:\n%s", *calls, want)
	}
	for _, s := range []string{
		"Administrator: olu\n",
		"Email: olu@example.com\n",
		"Password: Pw4AbCdEfGhIjKlMnOpQrSt\n",
		"Sign in at: https://shop.example/administrator/\n",
		"Copy the password now. The panel does not show it again.\n",
		"Create website shop.example: complete.\n",
		"To see the state of the install, run: cf websites get shop.example\n",
	} {
		if !strings.Contains(out.String(), s) {
			t.Errorf("output has no %q:\n%s", s, out)
		}
	}
}

// With no --image and no --engine, the website gets the first runtime version and the first
// engine of the app in the catalogue of the customer.
func TestWebsitesCreateWithAnAppUsesTheDefaults(t *testing.T) {
	srv, calls := appPanel(t)
	defer srv.Close()
	a, out := testApp(srv)

	err := a.dispatch(context.Background(), []string{"websites", "create", "shop.example", "--plan", "P1", "--customer", "C1",
		"--app", "Joomla", "--title", "My site", "--admin-user", "olu", "--admin-email", "olu@example.com", "--no-wait"})
	if err != nil {
		t.Fatal(err)
	}
	want := []string{
		"GET /apps?customerId=C1",
		`POST /websites {"app":{"adminEmail":"olu@example.com","adminUser":"olu","engine":"mariadb","pack":"joomla","title":"My site"},"customerId":"C1","imageId":"IMG85","name":"shop.example","planId":"P1"}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	if !strings.Contains(out.String(), "Job J1 is in the queue") || !strings.Contains(out.String(), "Password: ") {
		t.Errorf("output:\n%s", out)
	}
}

// An app with no administrator gets no password. An app with no runtime version that the panel
// has cannot get a default image, and an unknown app is an error.
func TestWebsitesCreateWithAnAppRefusals(t *testing.T) {
	srv, calls := appPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"websites", "create", "notes.example", "--plan", "P1", "--image", "IMGN", "--app", "notes", "--timezone", "Europe/London", "--no-wait"}); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(out.String(), "Password") {
		t.Errorf("an app with no administrator shows a password:\n%s", out)
	}
	if last := (*calls)[len(*calls)-1]; !strings.Contains(last, `"app":{"engine":"none","pack":"notes","timezone":"Europe/London"}`) {
		t.Errorf("request: %s", last)
	}
	for _, c := range []struct {
		args []string
		want string
	}{
		{[]string{"--app", "notes"}, "the panel has no runtime version for the app notes; see cf apps list"},
		{[]string{"--app", "wiki"}, "there is no app wiki; see cf apps list"},
		{[]string{"--title", "My site"}, "--title is a value of an app: give --app SLUG"},
		{[]string{"--engine", "mariadb"}, "--engine is the database engine of an app: give --app SLUG"},
	} {
		*calls = nil
		args := append([]string{"websites", "create", "x.example", "--plan", "P1"}, c.args...)
		err := a.dispatch(ctx, args)
		if err == nil || err.Error() != c.want {
			t.Errorf("%v: err = %v, want %s", c.args, err, c.want)
		}
		for _, call := range *calls {
			if strings.HasPrefix(call, "POST") {
				t.Errorf("%v: the command sent %s", c.args, call)
			}
		}
	}
}

// The label of the application has its own flag, because --app selects an app pack.
func TestWebsitesCreateSendsTheApplicationLabel(t *testing.T) {
	srv, calls := appPanel(t)
	defer srv.Close()
	a, _ := testApp(srv)

	if err := a.dispatch(context.Background(), []string{"websites", "create", "shop.example", "--image", "IMG85", "--plan", "P1", "--application", "Shop", "--no-wait"}); err != nil {
		t.Fatal(err)
	}
	want := `POST /websites {"application":"Shop","imageId":"IMG85","name":"shop.example","planId":"P1"}`
	if len(*calls) != 1 || (*calls)[0] != want {
		t.Errorf("calls:\n%v\nwant:\n%s", *calls, want)
	}
}

// cf websites get shows the app, the link to the administration page, or the error of the
// install.
func TestWebsitesGetShowsTheApp(t *testing.T) {
	srv, _ := appPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"websites", "get", "W3"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "App:      Joomla 6.2.1 (ready)\nAdmin:    https://shop.example/administrator/\n") {
		t.Errorf("output:\n%s", out)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"websites", "get", "W4"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "App:      Notes 1.4 (failed)\nError:    the build command 1 failed with the exit status 1\nTo try again, remove the website and install the app in a new website.\n") || strings.Contains(out.String(), "Admin:") {
		t.Errorf("output:\n%s", out)
	}
	out.Reset()
	// The panel could not make the website: a retry continues the install.
	if err := a.dispatch(ctx, []string{"websites", "get", "W6"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Error:    registry gave status 503\nTo make the website and continue the install, run: cf websites retry wiki.example\n") {
		t.Errorf("output:\n%s", out)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"websites", "get", "W5"}); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(out.String(), "App:") {
		t.Errorf("output:\n%s", out)
	}
}

// A plugin cannot add a command with the name of the app commands.
func TestAppsIsABuiltInCommand(t *testing.T) {
	for _, name := range []string{"apps", "app"} {
		if !builtin[name] {
			t.Errorf("%s is not in the built-in commands", name)
		}
	}
}
