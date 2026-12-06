package main

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// stackFile has the members in an order that is not alphabetical, and values with spaces and
// an empty value. The panel must get them with no change.
const stackFile = `{
  "network": "shop",
  "websites": {
    "web": {"kind": "public", "domain": "shop.example", "runtime": {"family": "frankenphp", "version": "8.4"},
      "environment": {"APP_NAME": "  The  Shop  ", "EMPTY": "", "DB_HOST": "${mariadb-1.host}", "APP_KEY": null}},
    "api": {"kind": "private", "runtime": {"family": "node", "version": "24"}}
  },
  "databaseServers": {"valkey-1": {"engine": "valkey"}, "mariadb-1": {"engine": "mariadb"}}
}
`

// stackSent is stackFile as the panel gets it: the same tokens in the same order.
const stackSent = `{"network":"shop","websites":{"web":{"kind":"public","domain":"shop.example","runtime":{"family":"frankenphp","version":"8.4"},` +
	`"environment":{"APP_NAME":"  The  Shop  ","EMPTY":"","DB_HOST":"${mariadb-1.host}","APP_KEY":null}},` +
	`"api":{"kind":"private","runtime":{"family":"node","version":"24"}}},` +
	`"databaseServers":{"valkey-1":{"engine":"valkey"},"mariadb-1":{"engine":"mariadb"}}}`

// stackPlanAnswer is a plan with a new network, a new database server, a changed website and
// a member that the file does not have.
const stackPlanAnswer = `{"valid":true,"project":{"id":"P1","name":"Shop","action":"unchanged"},` +
	`"environment":{"id":null,"name":"staging","action":"add"},"prune":false,"members":[` +
	`{"type":"network","name":"shop","action":"add","reason":"The customer has no network shop. The apply makes it.","changes":[],"environment":null,"restart":false,"resource":null},` +
	`{"type":"databaseServer","name":"valkey-1","action":"add","reason":"The stack has no member valkey-1. The apply makes a Valkey database server.","changes":[],"environment":null,"restart":false,"resource":null},` +
	`{"type":"website","name":"web","action":"change","reason":"The file changes the environment variables and the deploy settings of this website.",` +
	`"changes":[{"field":"environment","from":null,"to":null},{"field":"git.branch","from":"main","to":"release"},{"field":"command","from":null,"to":null}],` +
	`"environment":{"set":["APP_NAME","DB_HOST"],"keep":["APP_KEY"],"remove":["OLD_FLAG"]},"restart":true,"resource":{"id":"W1","name":"shop.example","status":"running"}},` +
	`{"type":"website","name":"old","action":"keep","reason":"The file has no member old. Only an apply with prune removes it.","changes":[],"environment":null,"restart":false,"resource":{"id":"W2","name":"old.example","status":"running"}}],` +
	`"counts":{"add":2,"change":1,"unchanged":0,"retry":1,"remove":0,"keep":1},"errors":{}}`

// stackInvalidPlan is a plan with two errors. The panel gives them in the order of the file.
const stackInvalidPlan = `{"valid":false,"project":{"id":null,"name":"Shop","action":"add"},` +
	`"environment":{"id":null,"name":"production","action":"add"},"prune":false,"members":[],` +
	`"counts":{"add":0,"change":0,"unchanged":0,"retry":0,"remove":0,"keep":0},"errors":{` +
	`"websites.web.environment.DB_HOST":["The value refers to the member nope. The stack has no website or database server with this name."],` +
	`"databaseServers":["The Business plan allows 2 database servers."]}}`

// stackStateAnswer is the stack of the project Shop. The website orders has a failed job.
const stackStateAnswer = `{"projectId":"P1","appliedAt":"2026-12-06T10:00:00+00:00","environment":"production",` +
	`"file":{"network":"shop","websites":{"web":{"kind":"public","domain":"shop.example","environment":{"APP_KEY":null}},` +
	`"orders":{"kind":"private","runtime":{"family":"node","version":"24"}}},"databaseServers":{"mariadb-1":{"engine":"mariadb"}}},"members":[` +
	`{"type":"website","name":"web","id":"W1","resourceName":"shop.example","status":"running","job":{"id":"J1","title":"Create website shop.example","state":"succeeded","error":null}},` +
	`{"type":"website","name":"orders","id":"W3","resourceName":"orders-1c16.internal","status":"failed","job":{"id":"J2","title":"Create website orders-1c16.internal","state":"failed","error":"The image is not on the server."}},` +
	`{"type":"databaseServer","name":"mariadb-1","id":"D1","resourceName":"mariadb-1","status":"running","job":null},` +
	`{"type":"network","name":"shop","id":"N1","resourceName":"shop","status":null,"job":null}]}`

type stackAnswer struct {
	status int
	body   string
}

// stackPanel answers for the projects, the stacks and two jobs: J1 succeeds and J2 fails. It
// keeps each request that is not a GET, with its body as the panel gets it.
func stackPanel(t *testing.T, answers map[string]stackAnswer) (*httptest.Server, *[]string) {
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		w.Header().Set("Content-Type", "application/json")
		if r.Method != http.MethodGet {
			calls = append(calls, r.Method+" "+r.URL.Path+" "+string(body))
		}
		if a, ok := answers[r.Method+" "+r.URL.Path]; ok {
			w.WriteHeader(a.status)
			w.Write([]byte(a.body))
			return
		}
		switch r.Method + " " + r.URL.Path {
		case "GET /api/v1/projects":
			w.Write([]byte(projectList))
		case "GET /api/v1/projects/P1/stack":
			w.Write([]byte(stackStateAnswer))
		case "GET /api/v1/projects/P2/stack":
			w.Write([]byte(`{"projectId":"P2","appliedAt":null,"environment":null,"file":null,"members":[]}`))
		case "GET /api/v1/jobs/J1":
			w.Write([]byte(`{"data":{"id":"J1","title":"Set database server mariadb-1","state":"succeeded","steps":["Start the container"],"step":1}}`))
		case "GET /api/v1/jobs/J2":
			w.Write([]byte(`{"data":{"id":"J2","title":"Create website orders-1c16.internal","state":"failed","error":"The image is not on the server.","steps":["Start the container"],"step":0}}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			http.NotFound(w, r)
		}
	}))
	return srv, &calls
}

// writeStackFile writes a file in a new directory and gives its path.
func writeStackFile(t *testing.T, name, content string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), name)
	if err := os.WriteFile(path, []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}
	return path
}

// stackWords gives the words of each line, so that a test does not depend on the width of a
// column.
func stackWords(s string) string {
	lines := strings.Split(s, "\n")
	for i, l := range lines {
		lines[i] = strings.Join(strings.Fields(l), " ")
	}
	return strings.Join(lines, "\n")
}

func TestStacksPreviewSendsTheFileWithNoChange(t *testing.T) {
	srv, calls := stackPanel(t, map[string]stackAnswer{"POST /api/v1/stacks/preview": {200, stackPlanAnswer}})
	defer srv.Close()
	a, out := testApp(srv)
	file := writeStackFile(t, "stack.json", stackFile)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"stacks", "preview", "-f", file, "--project", "Shop", "--environment", "Staging", "--customer", "C1", "--prune"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(ctx, []string{"stack", "preview", "--project=Shop", "-f=" + file}); err != nil {
		t.Fatal(err)
	}
	want := []string{
		`POST /api/v1/stacks/preview {"customerId":"C1","environment":"staging","project":"Shop","prune":true,"stack":` + stackSent + `}`,
		`POST /api/v1/stacks/preview {"project":"Shop","prune":false,"stack":` + stackSent + `}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	got := stackWords(out.String())
	for _, want := range []string{
		"Project: Shop (unchanged)\nEnvironment: staging (add)\nTYPE NAME ACTION REASON\n",
		"network shop add The customer has no network shop. The apply makes it.\n",
		"website web change The file changes the environment variables and the deploy settings of this website.\n",
		"website old keep The file has no member old. Only an apply with prune removes it.\n",
		"Changes:\nweb: git.branch main -> release\nweb: command changes\nweb: variables: set APP_NAME, DB_HOST; keep APP_KEY; remove OLD_FLAG\n",
	} {
		if !strings.Contains(got, want) {
			t.Errorf("no %q in:\n%s", want, out)
		}
	}
}

func TestStacksPreviewReadsTheStandardInput(t *testing.T) {
	srv, calls := stackPanel(t, map[string]stackAnswer{"POST /api/v1/stacks/preview": {200, stackPlanAnswer}})
	defer srv.Close()
	a, _ := testApp(srv)
	a.in = strings.NewReader("\xef\xbb\xbf" + stackFile)
	if err := a.dispatch(context.Background(), []string{"stacks", "preview", "-f", "-", "--project", "Shop"}); err != nil {
		t.Fatal(err)
	}
	if want := `POST /api/v1/stacks/preview {"project":"Shop","prune":false,"stack":` + stackSent + `}`; len(*calls) != 1 || (*calls)[0] != want {
		t.Errorf("calls = %v, want %s", *calls, want)
	}
}

func TestStacksPreviewPrintsTheErrorsAndFails(t *testing.T) {
	srv, _ := stackPanel(t, map[string]stackAnswer{"POST /api/v1/stacks/preview": {200, stackInvalidPlan}})
	defer srv.Close()
	a, out := testApp(srv)
	file := writeStackFile(t, "stack.json", stackFile)
	err := a.dispatch(context.Background(), []string{"stacks", "preview", "-f", file, "--project", "Shop"})
	if err == nil || err.Error() != "the stack file has 2 errors" {
		t.Errorf("error = %v", err)
	}
	// The errors keep the order of the panel.
	want := "websites.web.environment.DB_HOST: The value refers to the member nope. The stack has no website or database server with this name.\n" +
		"databaseServers: The Business plan allows 2 database servers.\n"
	if !strings.HasSuffix(out.String(), want) || !strings.Contains(out.String(), "Project:       Shop (add)\n") {
		t.Errorf("output:\n%s\nwant the end:\n%s", out, want)
	}
	// With --json, cf shows the answer and still fails.
	out.Reset()
	err = a.dispatch(context.Background(), []string{"stacks", "preview", "-f", file, "--project", "Shop", "--json"})
	var plan map[string]any
	if err == nil || json.Unmarshal(out.Bytes(), &plan) != nil || plan["valid"] != false {
		t.Errorf("--json: %v\n%s", err, out)
	}
}

func TestStacksRefuseAFileBeforeARequest(t *testing.T) {
	srv, calls := stackPanel(t, nil)
	defer srv.Close()
	a, _ := testApp(srv)
	yaml := writeStackFile(t, "stack.yaml", "websites:\n  web:\n    kind: public\n")
	list := writeStackFile(t, "list.json", ` [{"websites":{}}]`)
	flow := writeStackFile(t, "flow.yaml", "{websites: {web: {kind: public}}}")
	large := writeStackFile(t, "large.json", `{"network":"`+strings.Repeat("a", maxStackBytes)+`"}`)
	latin1 := writeStackFile(t, "latin1.json", "{\"network\":\"caf\xe9\"}")
	good := writeStackFile(t, "stack.json", stackFile)
	for _, c := range []struct {
		args []string
		err  string
	}{
		{[]string{"-f", yaml, "--project", "Shop"}, "the file " + yaml + " is not a JSON object. cf stacks reads JSON only. Convert a YAML file first, for example: yq -o=json stack.yaml > stack.json"},
		{[]string{"-f", list, "--project", "Shop"}, "is not a JSON object. cf stacks reads JSON only. Convert a YAML file first"},
		{[]string{"-f", flow, "--project", "Shop"}, "is not valid JSON: invalid character 'w' looking for beginning of object key string (byte 2). cf stacks reads JSON only."},
		{[]string{"-f", large, "--project", "Shop"}, "the file " + large + " is larger than 256 KiB"},
		{[]string{"-f", latin1, "--project", "Shop"}, "is not UTF-8 text"},
		{[]string{"-f", filepath.Join(t.TempDir(), "none.json"), "--project", "Shop"}, "no such file"},
		{[]string{"-f", good}, "give --project NAME"},
		{[]string{"--project", "Shop"}, "give the stack file with -f FILE"},
		{[]string{"-f", good, "--project", "Shop", "extra"}, "unknown argument extra"},
	} {
		for _, sub := range []string{"preview", "apply"} {
			err := a.dispatch(context.Background(), append([]string{"stacks", sub}, c.args...))
			if err == nil || !strings.Contains(err.Error(), c.err) {
				t.Errorf("%s %v: error %v, want %q", sub, c.args, err, c.err)
			}
		}
	}
	if len(*calls) != 0 {
		t.Errorf("calls = %v", *calls)
	}
	if err := a.dispatch(context.Background(), []string{"stacks", "remove", "Shop"}); err == nil || !strings.Contains(err.Error(), "unknown command stacks remove") {
		t.Errorf("an unknown command: %v", err)
	}
}

func TestStacksApplyWaitsForTheJobs(t *testing.T) {
	answer := `{"project":{"id":"P1","name":"Shop"},"plan":` + stackPlanAnswer + `,"jobs":[` +
		`{"id":"J1","title":"Set database server mariadb-1","state":"queued"},{"id":"J2","title":"Create website orders-1c16.internal","state":"queued"}]}`
	srv, calls := stackPanel(t, map[string]stackAnswer{"POST /api/v1/stacks": {202, answer}})
	defer srv.Close()
	a, out := testApp(srv)
	file := writeStackFile(t, "stack.json", stackFile)
	err := a.dispatch(context.Background(), []string{"stacks", "apply", "-f", file, "--project", "Shop", "--prune"})
	if err == nil || err.Error() != "Create website orders-1c16.internal: The image is not on the server." {
		t.Errorf("error = %v", err)
	}
	if want := `POST /api/v1/stacks {"project":"Shop","prune":true,"stack":` + stackSent + `}`; len(*calls) != 1 || (*calls)[0] != want {
		t.Errorf("calls = %v, want %s", *calls, want)
	}
	for _, want := range []string{
		"website web change The file changes",
		"Applied the stack of the project Shop: 2 added, 1 changed, 0 removed, 1 made again.\n",
		"Set database server mariadb-1: complete.\n",
		"Apply the stack again to make the failed members again.\n",
	} {
		if !strings.Contains(stackWords(out.String()), want) {
			t.Errorf("no %q in:\n%s", want, out)
		}
	}

	// --no-wait shows the jobs in the queue.
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"stacks", "apply", "-f", file, "--project", "Shop", "--no-wait"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Job J1 is in the queue: Set database server mariadb-1\nJob J2 is in the queue: Create website orders-1c16.internal\n") ||
		strings.Contains(out.String(), "complete") {
		t.Errorf("--no-wait output:\n%s", out)
	}

	// --json shows the answer with the members in the order of the panel.
	a.noWait = false
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"stacks", "apply", "-f", file, "--project", "Shop", "--json"}); err != nil {
		t.Fatal(err)
	}
	s := out.String()
	if !strings.Contains(s, `"jobs": [`) || strings.Index(s, `"name": "valkey-1"`) > strings.Index(s, `"name": "web"`) || strings.Contains(s, "complete") {
		t.Errorf("--json output:\n%s", out)
	}
}

func TestStacksApplyWithNoJobs(t *testing.T) {
	answer := `{"project":{"id":"P1","name":"Shop"},"plan":` + strings.Replace(stackPlanAnswer, `"retry":1`, `"retry":0`, 1) + `,"jobs":[]}`
	srv, _ := stackPanel(t, map[string]stackAnswer{"POST /api/v1/stacks": {200, answer}})
	defer srv.Close()
	a, out := testApp(srv)
	file := writeStackFile(t, "stack.json", stackFile)
	if err := a.dispatch(context.Background(), []string{"stacks", "apply", "-f", file, "--project", "Shop"}); err != nil {
		t.Fatal(err)
	}
	if !strings.HasSuffix(out.String(), "Applied the stack of the project Shop: 2 added, 1 changed, 0 removed.\n") {
		t.Errorf("output:\n%s", out)
	}
}

func TestStacksApplyPrintsTheErrorsOfTheFile(t *testing.T) {
	refused := `{"message":"The stack file has 3 errors.","errors":{` +
		`"websites.web.environment.DB_HOST":["The value refers to the member nope. The stack has no website or database server with this name."],` +
		`"websites":["The Business plan allows 10 websites.","Remove a website."]}}`
	srv, calls := stackPanel(t, map[string]stackAnswer{"POST /api/v1/stacks": {422, refused}})
	defer srv.Close()
	a, out := testApp(srv)
	file := writeStackFile(t, "stack.json", stackFile)
	err := a.dispatch(context.Background(), []string{"stacks", "apply", "-f", file, "--project", "Shop"})
	if err == nil || err.Error() != "The stack file has 3 errors." {
		t.Errorf("error = %v", err)
	}
	want := "websites.web.environment.DB_HOST: The value refers to the member nope. The stack has no website or database server with this name.\n" +
		"websites: The Business plan allows 10 websites.\nwebsites: Remove a website.\n"
	if out.String() != want {
		t.Errorf("output:\n%s\nwant:\n%s", out, want)
	}
	if len(*calls) != 1 {
		t.Errorf("calls = %v", *calls)
	}

	// --json shows the answer of the panel.
	out.Reset()
	err = a.dispatch(context.Background(), []string{"stacks", "apply", "-f", file, "--project", "Shop", "--json"})
	var answer map[string]any
	if err == nil || json.Unmarshal(out.Bytes(), &answer) != nil || answer["message"] != "The stack file has 3 errors." {
		t.Errorf("--json: %v\n%s", err, out)
	}
}

func TestStacksGetShowsTheMembersAndTheStoredFile(t *testing.T) {
	srv, calls := stackPanel(t, nil)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"stacks", "get", "Shop"}); err != nil {
		t.Fatal(err)
	}
	got := stackWords(out.String())
	for _, want := range []string{
		"Project: Shop (P1)\nEnvironment: production\nApplied: 2026-12-06T10:00:00+00:00\nTYPE NAME RESOURCE STATUS JOB\n",
		"website web shop.example running Create website shop.example: succeeded\n",
		"website orders orders-1c16.internal failed Create website orders-1c16.internal: failed\n",
		"databaseServer mariadb-1 mariadb-1 running -\n",
		"network shop shop - -\n",
		"orders: Create website orders-1c16.internal: The image is not on the server.\nApply the stack again to make the failed members again.\n",
		"Save it with: cf stacks get Shop --file-only > stack.json\n",
	} {
		if !strings.Contains(got, want) {
			t.Errorf("no %q in:\n%s", want, out)
		}
	}

	// The stored file keeps the order of the members, so that it can be applied again.
	out.Reset()
	if err := a.dispatch(ctx, []string{"stacks", "get", "P1", "--file-only"}); err != nil {
		t.Fatal(err)
	}
	file := writeStackFile(t, "saved.json", out.String())
	raw, err := a.readStackFile(file)
	if err != nil || string(raw) == "" || !strings.HasPrefix(out.String(), "{\n  \"network\": \"shop\",\n  \"websites\": {\n    \"web\": {") ||
		strings.Index(out.String(), `"web"`) > strings.Index(out.String(), `"orders"`) || !strings.Contains(out.String(), `"APP_KEY": null`) {
		t.Errorf("--file-only output (%v):\n%s", err, out)
	}

	out.Reset()
	if err := a.dispatch(ctx, []string{"stacks", "get", "Dashboard"}); err != nil {
		t.Fatal(err)
	}
	if want := "Project:       Dashboard (P2)\nNo stack made this project. Apply a stack file: cf stacks apply -f FILE --project Dashboard\n"; out.String() != want {
		t.Errorf("output:\n%s\nwant:\n%s", out, want)
	}
	if err := a.dispatch(ctx, []string{"stacks", "get", "Dashboard", "--file-only"}); err == nil || err.Error() != "no stack made the project Dashboard" {
		t.Errorf("--file-only with no stack: %v", err)
	}
	if err := a.dispatch(ctx, []string{"stacks", "get"}); err == nil || err.Error() != "give a project" {
		t.Errorf("no project: %v", err)
	}
	if len(*calls) != 0 {
		t.Errorf("calls = %v", *calls)
	}
	if !builtin["stacks"] || !builtin["stack"] {
		t.Error("stacks is a command of cf. A plugin must not replace it")
	}
}
