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

// gitHubAppAnswer is the answer of GET /github/app for an administrator. It has no key and no
// secret, as the answer of the panel.
const gitHubAppAnswer = `{"app":{"appId":1234567,"slug":"cloudfactory-demo","name":"Cloudfactory Demo","owner":"cloudfactory-demo","ownerType":"Organization",` +
	`"htmlUrl":"https://github.com/apps/cloudfactory-demo","settingsUrl":"https://github.com/organizations/cloudfactory-demo/settings/apps/cloudfactory-demo",` +
	`"installUrl":"https://github.com/apps/cloudfactory-demo/installations/new","clientId":"Iv23liDEMO0000000000",` +
	`"permissions":{"contents":"read","deployments":"write","metadata":"read","pull_requests":"write","statuses":"write"},"events":["pull_request","push"],` +
	`"installations":1,"websites":0,"createdAt":"2026-11-14T10:00:00+00:00"},` +
	`"webhookUrl":"https://panel.example.com/api/v1/hooks/github","redirectUrl":"https://panel.example.com/settings/github","callbackUrl":"https://panel.example.com/github/connected"}`

// gitHubAccountsAnswer is the answer of GET /github/installations. Customer C2 removed the app
// from acme-example, and then customer C1 connected the account.
const gitHubAccountsAnswer = `{"app":{"name":"Cloudfactory Demo","slug":"cloudfactory-demo"},"data":[` +
	`{"id":"I1","customerId":"C1","customerName":"Acme Ltd","installationId":55500001,"account":"acme-example","accountType":"Organization","repositorySelection":"selected","state":"active","settingsUrl":"https://github.com/organizations/acme-example/settings/installations/55500001","websites":1,"createdAt":"2026-11-14T10:00:00+00:00"},` +
	`{"id":"I2","customerId":"C2","customerName":"Beta Ltd","installationId":55500002,"account":"acme-example","accountType":"Organization","repositorySelection":"all","state":"removed","settingsUrl":"https://github.com/organizations/acme-example/settings/installations/55500002","websites":0,"createdAt":"2026-11-10T10:00:00+00:00"},` +
	`{"id":"I3","customerId":"C2","customerName":"Beta Ltd","installationId":55500003,"account":"beta-dev","accountType":"User","repositorySelection":"all","state":"suspended","settingsUrl":"https://github.com/settings/installations/55500003","websites":0,"createdAt":"2026-11-10T10:00:00+00:00"}]}`

// The Git source of the website with the GitHub App, and with a deploy key.
const (
	gitHubDeploySource = `{"source":{"repository":"https://github.com/acme-example/api.git","github":{"installationId":"I1","account":"acme-example","repository":"acme-example/api","repositoryUrl":"https://github.com/acme-example/api","state":"active"},` +
		`"branch":"main","webDirectory":"public","trigger":"webhook","checkMinutes":5,"buildCommands":[],"migrationCommand":null,"deployKey":null,"webhookUrl":null,"webhookSecret":null,"deployQueued":false,"secrets":[]},"releases":[]}`
	keyDeploySource = `{"source":{"repository":"git@github.com:acme-example/api.git","github":null,` +
		`"branch":"main","webDirectory":"public","trigger":"webhook","checkMinutes":5,"buildCommands":[],"migrationCommand":null,"deployKey":"ssh-ed25519 AAAA cloudfactory","webhookUrl":"https://panel.example/api/v1/hooks/deploy/tok","webhookSecret":"hook-secret","deployQueued":false,"secrets":[]},"releases":[]}`
)

// gitHubPanel answers like the panel API for the GitHub App, the GitHub accounts and the
// deploys of one website. app and accounts are the answers of GET /github/app and GET
// /github/installations, and source is the answer of GET /websites/W1/deploy. It records each
// request.
func gitHubPanel(t *testing.T, app, accounts, source string) (*httptest.Server, *[]siteCall) {
	t.Helper()
	var calls []siteCall
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		call := siteCall{Method: r.Method, Path: strings.TrimPrefix(r.URL.Path, "/api/v1"), Query: r.URL.RawQuery}
		if b, _ := io.ReadAll(r.Body); len(b) > 0 {
			if err := json.Unmarshal(b, &call.Body); err != nil {
				t.Errorf("%s %s: the body is not JSON: %v", r.Method, r.URL.Path, err)
			}
		}
		calls = append(calls, call)
		w.Header().Set("Content-Type", "application/json")
		switch r.Method + " " + call.Path {
		case "GET /github/app", "PATCH /github/app":
			w.Write([]byte(app))
		case "DELETE /github/app", "DELETE /github/installations/I1":
			w.WriteHeader(http.StatusNoContent)
		case "GET /github/installations":
			w.Write([]byte(accounts))
		case "POST /github/installations/connect":
			w.Write([]byte(`{"url":"https://github.com/apps/cloudfactory-demo/installations/new?state=Q2xvdWQ"}`))
		case "GET /github/installations/I1/repositories":
			w.Write([]byte(`{"data":[{"id":810000001,"fullName":"acme-example/api","private":true,"defaultBranch":"main","htmlUrl":"https://github.com/acme-example/api"}],"repositorySelection":"selected","truncated":true}`))
		case "GET /github/installations/I1/branches":
			w.Write([]byte(`{"data":[{"name":"main","protected":true},{"name":"develop","protected":false}],"defaultBranch":"main","truncated":false}`))
		case "GET /websites":
			w.Write([]byte(`{"data":[{"id":"W1","name":"acme.example","status":"running"}]}`))
		case "GET /websites/W1/deploy":
			w.Write([]byte(source))
		case "PUT /websites/W1/deploy":
			w.Write([]byte(gitHubDeploySource))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

// changes gives the requests that are not GET.
func changes(calls *[]siteCall) []siteCall {
	var out []siteCall
	for _, c := range *calls {
		if c.Method != http.MethodGet {
			out = append(out, c)
		}
	}
	return out
}

func TestGitHubAppShow(t *testing.T) {
	srv, _ := gitHubPanel(t, gitHubAppAnswer, gitHubAccountsAnswer, keyDeploySource)
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"github", "app", "show"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"Name:          Cloudfactory Demo (cloudfactory-demo)\n", "App ID:        1234567\n", "Client ID:     Iv23liDEMO0000000000\n",
		"Permissions:   contents: read, deployments: write, metadata: read, pull_requests: write, statuses: write\n", "Events:        pull_request, push\n",
		"Webhook:       https://panel.example.com/api/v1/hooks/github\n"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in:\n%s", want, out)
		}
	}
	// GitHub needs a browser to make the app.
	if err := a.dispatch(context.Background(), []string{"github", "app", "create"}); err == nil || !strings.Contains(err.Error(), "Settings > GitHub App") {
		t.Errorf("create: %v", err)
	}
}

func TestGitHubAppShowWithNoApp(t *testing.T) {
	noApp := `{"app":null,"webhookUrl":"https://panel.example.com/api/v1/hooks/github","redirectUrl":"https://panel.example.com/settings/github","callbackUrl":"https://panel.example.com/github/connected"}`
	srv, calls := gitHubPanel(t, noApp, `{"app":null,"data":[]}`, keyDeploySource)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"github", "app", "show"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "The panel has no GitHub App. Make the app in the web panel: Settings > GitHub App.") {
		t.Errorf("output:\n%s", out)
	}
	if err := a.dispatch(ctx, []string{"github", "app", "remove"}); err == nil || !strings.Contains(err.Error(), "no GitHub App") {
		t.Errorf("remove: %v", err)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"github", "accounts", "list"}); err != nil || out.String() != "The panel has no GitHub App.\n" {
		t.Errorf("accounts list = %q, %v", out, err)
	}
	if err := a.dispatch(ctx, []string{"deploys", "connect", "acme.example", "--github", "acme-example", "--repository", "acme-example/api"}); err == nil ||
		!strings.Contains(err.Error(), "no GitHub App") {
		t.Errorf("deploys connect --github: %v", err)
	}
	if c := changes(calls); len(c) != 0 {
		t.Errorf("changes = %+v", c)
	}
}

// The secrets of the app come from the environment or from stdin, and the private key from a
// file. cf does not show them.
func TestGitHubAppSetReadsTheSecretsFromTheEnvironmentAndStdin(t *testing.T) {
	srv, calls := gitHubPanel(t, gitHubAppAnswer, gitHubAccountsAnswer, keyDeploySource)
	a, out := testApp(srv)
	key := "-----BEGIN RSA PRIVATE KEY-----\nMIIEpAIBAAKCAQEAexample\n-----END RSA PRIVATE KEY-----\n"
	file := filepath.Join(t.TempDir(), "app.pem")
	if err := os.WriteFile(file, []byte(key), 0o600); err != nil {
		t.Fatal(err)
	}
	t.Setenv(gitHubClientSecretEnv, "client-secret-from-the-environment")
	t.Setenv(gitHubWebhookSecretEnv, "")
	a.in = strings.NewReader("webhook-secret-from-stdin-0001\n")
	if err := a.dispatch(context.Background(), []string{"github", "app", "set", "--private-key-file", file, "--client-secret", "--webhook-secret"}); err != nil {
		t.Fatal(err)
	}
	c := changes(calls)
	if len(c) != 1 || c[0].Method != http.MethodPatch || c[0].Path != "/github/app" {
		t.Fatalf("changes = %+v", c)
	}
	if c[0].Body["privateKey"] != key || c[0].Body["clientSecret"] != "client-secret-from-the-environment" || c[0].Body["webhookSecret"] != "webhook-secret-from-stdin-0001" || len(c[0].Body) != 3 {
		t.Errorf("body = %+v", c[0].Body)
	}
	if !strings.Contains(out.String(), "The panel saved the new private key, client secret, webhook secret of the GitHub App Cloudfactory Demo.\n") {
		t.Errorf("output:\n%s", out)
	}
	for _, secret := range []string{"client-secret-from-the-environment", "webhook-secret-from-stdin-0001", "MIIEpAIBAAKCAQEAexample"} {
		if strings.Contains(out.String(), secret) {
			t.Errorf("the output shows a secret:\n%s", out)
		}
	}

	// Only the given field.
	*calls = nil
	if err := a.dispatch(context.Background(), []string{"github", "app", "set", "--client-secret"}); err != nil {
		t.Fatal(err)
	}
	if c := changes(calls); len(c) != 1 || len(c[0].Body) != 1 || c[0].Body["clientSecret"] != "client-secret-from-the-environment" {
		t.Errorf("changes = %+v", c)
	}
}

func TestGitHubAppSetRefusesASecretAsAnArgument(t *testing.T) {
	srv, calls := gitHubPanel(t, gitHubAppAnswer, gitHubAccountsAnswer, keyDeploySource)
	a, _ := testApp(srv)
	notKey := filepath.Join(t.TempDir(), "notes.txt")
	if err := os.WriteFile(notKey, []byte("hello"), 0o600); err != nil {
		t.Fatal(err)
	}
	for _, tc := range []struct {
		args []string
		want string
	}{
		{[]string{"--client-secret=a-secret-value-in-the-arguments"}, "--client-secret takes no value: give the secret in CF_GITHUB_CLIENT_SECRET or on stdin"},
		{[]string{"-webhook-secret=a-secret-value-in-the-arguments"}, "--webhook-secret takes no value: give the secret in CF_GITHUB_WEBHOOK_SECRET or on stdin"},
		{[]string{"--client-secret", "a-secret-value-in-the-arguments"}, "takes no other argument"},
		{[]string{}, "give --private-key-file, --client-secret or --webhook-secret"},
		{[]string{"--private-key-file", notKey}, "is not a private key in PEM format"},
	} {
		err := a.dispatch(context.Background(), append([]string{"github", "app", "set"}, tc.args...))
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%v: %v, want %q", tc.args, err, tc.want)
		} else if strings.Contains(err.Error(), "a-secret-value") {
			t.Errorf("%v: the error shows the secret: %v", tc.args, err)
		}
	}
	if len(*calls) != 0 {
		t.Errorf("calls = %+v", *calls)
	}
}

func TestGitHubAppRemove(t *testing.T) {
	srv, calls := gitHubPanel(t, gitHubAppAnswer, gitHubAccountsAnswer, keyDeploySource)
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"github", "app", "remove"}); err != nil {
		t.Fatal(err)
	}
	if c := changes(calls); len(c) != 1 || c[0].Method != http.MethodDelete || c[0].Path != "/github/app" {
		t.Errorf("changes = %+v", c)
	}
	if !strings.Contains(out.String(), "Delete the app on GitHub also: https://github.com/organizations/cloudfactory-demo/settings/apps/cloudfactory-demo\n") {
		t.Errorf("output:\n%s", out)
	}
}

func TestGitHubAccounts(t *testing.T) {
	srv, calls := gitHubPanel(t, gitHubAppAnswer, gitHubAccountsAnswer, keyDeploySource)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"github", "accounts", "list", "--customer", "C1"}); err != nil {
		t.Fatal(err)
	}
	if c := (*calls)[0]; c.Path != "/github/installations" || c.Query != "customerId=C1" {
		t.Errorf("list = %+v", c)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 4 || strings.Join(strings.Fields(lines[1]), " ") != "acme-example Organization Acme Ltd active selected 1 I1" {
		t.Errorf("output:\n%s", out)
	}

	// A user of one customer gives no customer. An administrator gives one.
	out.Reset()
	if err := a.dispatch(ctx, []string{"github", "accounts", "connect"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(ctx, []string{"github", "accounts", "connect", "--customer", "C1"}); err != nil {
		t.Fatal(err)
	}
	c := changes(calls)
	if len(c) != 2 || c[0].Path != "/github/installations/connect" || len(c[0].Body) != 0 || c[1].Body["customerId"] != "C1" || len(c[1].Body) != 1 {
		t.Errorf("connect = %+v", c)
	}
	if !strings.Contains(out.String(), "the browser where you are signed in to the panel as the same user, in the next 10 minutes:\nhttps://github.com/apps/cloudfactory-demo/installations/new?state=Q2xvdWQ\n") {
		t.Errorf("output:\n%s", out)
	}

	// The login finds the active account, not the row that a different customer removed.
	*calls = nil
	out.Reset()
	if err := a.dispatch(ctx, []string{"github", "accounts", "remove", "Acme-Example"}); err != nil {
		t.Fatal(err)
	}
	if c := changes(calls); len(c) != 1 || c[0].Method != http.MethodDelete || c[0].Path != "/github/installations/I1" {
		t.Errorf("remove = %+v", c)
	}
	if !strings.Contains(out.String(), "The panel removed the GitHub account acme-example. The app stays installed on GitHub: uninstall it on https://github.com/organizations/acme-example/settings/installations/55500001\n") {
		t.Errorf("output:\n%s", out)
	}
	if err := a.dispatch(ctx, []string{"github", "accounts", "remove", "nobody"}); err == nil || !strings.Contains(err.Error(), "there is no GitHub account nobody") {
		t.Errorf("remove nobody: %v", err)
	}
}

func TestGitHubAccountWithTheSameLoginInTwoCustomers(t *testing.T) {
	twoActive := strings.Replace(gitHubAccountsAnswer, `"state":"removed"`, `"state":"active"`, 1)
	srv, calls := gitHubPanel(t, gitHubAppAnswer, twoActive, keyDeploySource)
	a, _ := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"github", "accounts", "remove", "acme-example"}); err == nil || !strings.Contains(err.Error(), "Use the ID") {
		t.Errorf("remove: %v", err)
	}
	if err := a.dispatch(context.Background(), []string{"github", "accounts", "remove", "I1"}); err != nil {
		t.Fatal(err)
	}
	if c := changes(calls); len(c) != 1 || c[0].Path != "/github/installations/I1" {
		t.Errorf("changes = %+v", c)
	}
}

func TestGitHubRepositoriesAndBranches(t *testing.T) {
	srv, calls := gitHubPanel(t, gitHubAppAnswer, gitHubAccountsAnswer, keyDeploySource)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"github", "repositories", "acme-example", "--search", "api"}); err != nil {
		t.Fatal(err)
	}
	if c := (*calls)[len(*calls)-1]; c.Path != "/github/installations/I1/repositories" || c.Query != "search=api" {
		t.Errorf("repositories = %+v", c)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 3 || strings.Join(strings.Fields(lines[1]), " ") != "acme-example/api yes main https://github.com/acme-example/api" ||
		!strings.Contains(lines[2], "The list is not complete") {
		t.Errorf("output:\n%s", out)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"github", "branches", "acme-example", "https://github.com/acme-example/api.git"}); err != nil {
		t.Fatal(err)
	}
	if c := (*calls)[len(*calls)-1]; c.Path != "/github/installations/I1/branches" || c.Query != "repository=acme-example%2Fapi" {
		t.Errorf("branches = %+v", c)
	}
	if !strings.Contains(out.String(), "develop") || !strings.Contains(out.String(), "Default branch: main\n") {
		t.Errorf("output:\n%s", out)
	}
}

func TestDeploysConnectWithGitHub(t *testing.T) {
	srv, calls := gitHubPanel(t, gitHubAppAnswer, gitHubAccountsAnswer, keyDeploySource)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"deploys", "connect", "acme.example", "--github", "acme-example", "--repository", "acme-example/api", "--branch", "main"}); err != nil {
		t.Fatal(err)
	}
	c := changes(calls)
	if len(c) != 1 || c[0].Method != http.MethodPut || c[0].Path != "/websites/W1/deploy" {
		t.Fatalf("changes = %+v", c)
	}
	if c[0].Body["githubInstallationId"] != "I1" || c[0].Body["repository"] != "acme-example/api" || c[0].Body["branch"] != "main" {
		t.Errorf("body = %+v", c[0].Body)
	}
	// The answer is a source with the GitHub App: no deploy key and no webhook.
	if !strings.Contains(out.String(), "GitHub:         acme-example/api (account acme-example, with the GitHub App)\n") ||
		strings.Contains(out.String(), "Deploy key") || strings.Contains(out.String(), "Webhook") {
		t.Errorf("output:\n%s", out)
	}

	// A source with a deploy key and a repository on github.com changes to the GitHub App.
	*calls = nil
	if err := a.dispatch(ctx, []string{"deploys", "connect", "acme.example", "--github", "I1"}); err != nil {
		t.Fatal(err)
	}
	if c := changes(calls); len(c) != 1 || c[0].Body["githubInstallationId"] != "I1" || c[0].Body["repository"] != "acme-example/api" || c[0].Body["branch"] != "main" {
		t.Errorf("changes = %+v", c)
	}

	// --no-github sends null. With a source that has no GitHub account, it needs no --repository.
	*calls = nil
	if err := a.dispatch(ctx, []string{"deploys", "connect", "acme.example", "--no-github"}); err != nil {
		t.Fatal(err)
	}
	if c := changes(calls); len(c) != 1 || c[0].Body["githubInstallationId"] != nil || c[0].Body["repository"] != "git@github.com:acme-example/api.git" {
		t.Errorf("changes = %+v", c)
	} else if _, has := c[0].Body["githubInstallationId"]; !has {
		t.Errorf("--no-github sent no githubInstallationId: %+v", c[0].Body)
	}

	// With no option, the body has no githubInstallationId.
	*calls = nil
	if err := a.dispatch(ctx, []string{"deploys", "connect", "acme.example", "--trigger", "manual"}); err != nil {
		t.Fatal(err)
	}
	if c := changes(calls); len(c) != 1 || c[0].Body["repository"] != "git@github.com:acme-example/api.git" {
		t.Errorf("changes = %+v", c)
	} else if _, has := c[0].Body["githubInstallationId"]; has {
		t.Errorf("the body has githubInstallationId: %+v", c[0].Body)
	}

	*calls = nil
	if err := a.dispatch(ctx, []string{"deploys", "connect", "acme.example", "--github", "acme-example", "--no-github"}); err == nil || !strings.Contains(err.Error(), "not both") {
		t.Errorf("both: %v", err)
	}
	if err := a.dispatch(ctx, []string{"deploys", "connect", "acme.example", "--github", "beta-dev", "--repository", "https://gitlab.com/beta/app.git"}); err != nil {
		t.Fatal(err)
	}
	// An address that is not on github.com goes to the panel, which refuses it.
	if c := changes(calls); len(c) != 1 || c[0].Body["githubInstallationId"] != "I3" || c[0].Body["repository"] != "https://gitlab.com/beta/app.git" {
		t.Errorf("changes = %+v", c)
	}
}

func TestDeploysWithAGitHubSource(t *testing.T) {
	suspended := strings.Replace(gitHubDeploySource, `"state":"active"`, `"state":"suspended"`, 1)
	srv, calls := gitHubPanel(t, gitHubAppAnswer, gitHubAccountsAnswer, suspended)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"deploys", "show", "acme.example"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"Repository:     https://github.com/acme-example/api.git\n", "GitHub:         acme-example/api (account acme-example, with the GitHub App)\n",
		"GitHub state:   suspended. The GitHub App is suspended on the GitHub account acme-example. Unsuspend it on GitHub.\n",
		"Events:         the GitHub App sends the pushes and the pull requests.\n"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in:\n%s", want, out)
		}
	}
	if strings.Contains(out.String(), "Deploy key") || strings.Contains(out.String(), "Webhook") {
		t.Errorf("output:\n%s", out)
	}

	// A change keeps the GitHub account and the repository.
	if err := a.dispatch(ctx, []string{"deploys", "connect", "acme.example", "--branch", "develop"}); err != nil {
		t.Fatal(err)
	}
	c := changes(calls)
	if len(c) != 1 || c[0].Body["repository"] != "acme-example/api" || c[0].Body["branch"] != "develop" {
		t.Fatalf("changes = %+v", c)
	}
	if _, has := c[0].Body["githubInstallationId"]; has {
		t.Errorf("the body has githubInstallationId: %+v", c[0].Body)
	}

	// Back to a deploy key: the GitHub repository is not an address for a deploy key.
	*calls = nil
	if err := a.dispatch(ctx, []string{"deploys", "connect", "acme.example", "--no-github"}); err == nil || !strings.Contains(err.Error(), "give --repository with --no-github") {
		t.Errorf("--no-github: %v", err)
	}
	if err := a.dispatch(ctx, []string{"deploys", "connect", "acme.example", "--no-github", "--repository", "git@github.com:acme-example/api.git"}); err != nil {
		t.Fatal(err)
	}
	if c := changes(calls); len(c) != 1 || c[0].Body["githubInstallationId"] != nil || c[0].Body["repository"] != "git@github.com:acme-example/api.git" {
		t.Errorf("changes = %+v", c)
	}
}

func TestGitHubFullName(t *testing.T) {
	for in, want := range map[string]string{
		"acme/shop":                           "acme/shop",
		"acme/shop.js":                        "acme/shop.js",
		"https://github.com/acme/shop":        "acme/shop",
		"https://GitHub.com/acme/shop.git":    "acme/shop",
		"https://github.com/acme/shop/":       "acme/shop",
		"git@github.com:acme/shop.git":        "acme/shop",
		"ssh://git@github.com/acme/shop.git":  "acme/shop",
		"https://gitlab.com/acme/shop.git":    "",
		"git@gitlab.com:acme/shop.git":        "",
		"https://github.com/acme/shop/issues": "",
		"-acme/shop":                          "",
		"acme":                                "",
	} {
		if got := gitHubFullName(in); got != want {
			t.Errorf("gitHubFullName(%q) = %q, want %q", in, got, want)
		}
	}
}
