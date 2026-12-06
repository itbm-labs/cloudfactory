package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

// The GitHub App of the panel and the GitHub accounts of the customers (docs/github-app.md).
// An administrator makes one GitHub App for the panel in the web panel, because the app
// manifest of GitHub needs a browser. A customer connects a GitHub account: an installation of
// the app on a GitHub user or organisation. A website then deploys a repository of the account
// with a short-lived token of the app, and needs no deploy key and no webhook of its own. The
// API never gives a key, a secret or a token of the app.

// The environment variables of the secrets of the app. cf does not take a secret as an
// argument, because the shell history and the process list show arguments.
const (
	gitHubClientSecretEnv  = "CF_GITHUB_CLIENT_SECRET"
	gitHubWebhookSecretEnv = "CF_GITHUB_WEBHOOK_SECRET"
)

// maxGitHubKeyBytes is the largest private key of an app that the panel accepts.
const maxGitHubKeyBytes = 10000

// gitHubMakeApp tells where to make the app.
const gitHubMakeApp = "make the app in the web panel: Settings > GitHub App. GitHub needs a browser for this step"

// gitHubRepository is a repository as OWNER/NAME. The other forms are the addresses of a
// repository on github.com: HTTPS, SSH as a URL, and the short SSH form.
var gitHubRepository = regexp.MustCompile(`^(?:https://(?i:github\.com)/|ssh://git@(?i:github\.com)/|git@(?i:github\.com):)?([A-Za-z0-9][A-Za-z0-9-]{0,38}/[A-Za-z0-9._-]{1,100}?)(?:\.git)?/?$`)

// gitHubSource is the GitHub part of a Git source that deploys with the GitHub App.
type gitHubSource struct {
	InstallationID string `json:"installationId"`
	Account        string `json:"account"`
	Repository     string `json:"repository"`
	RepositoryURL  string `json:"repositoryUrl"`
	State          string `json:"state"`
}

// gitHubAccountList is the answer of GET /github/installations. App is nil when the panel has
// no GitHub App.
type gitHubAccountList struct {
	App  map[string]any   `json:"app"`
	Data []map[string]any `json:"data"`
}

// gitHubFullName gives OWNER/NAME of a repository on github.com, or "" for a different
// address.
func gitHubFullName(repository string) string {
	if m := gitHubRepository.FindStringSubmatch(strings.TrimSpace(repository)); m != nil {
		return m[1]
	}
	return ""
}

// gitHubStateText tells why an account that is not active cannot deploy.
func gitHubStateText(state, account string) string {
	switch state {
	case "active":
		return ""
	case "suspended":
		return "The GitHub App is suspended on the GitHub account " + account + ". Unsuspend it on GitHub."
	}
	return "The GitHub App is not installed on the GitHub account " + account + " now. Connect the account again: cf github accounts connect."
}

// gitHubPermissions shows the permissions of the app, for example "contents: read".
func gitHubPermissions(v any) string {
	m, _ := v.(map[string]any)
	names := make([]string, 0, len(m))
	for name := range m {
		names = append(names, name)
	}
	sort.Strings(names)
	parts := make([]string, len(names))
	for i, name := range names {
		parts[i] = name + ": " + cell(m[name])
	}
	if len(parts) == 0 {
		return "none"
	}
	return strings.Join(parts, ", ")
}

// printGitHubApp shows the app of the panel. The answer of the panel has no key and no secret.
func (a *app) printGitHubApp(answer map[string]any) error {
	if a.json {
		return a.printJSON(answer)
	}
	app, _ := answer["app"].(map[string]any)
	if app == nil {
		fmt.Fprintln(a.out, "The panel has no GitHub App. Make the app in the web panel: Settings > GitHub App. GitHub needs a browser for this step.")
		return nil
	}
	fmt.Fprintf(a.out, "Name:          %s (%s)\nApp ID:        %s\nOwner:         %s (%s)\nClient ID:     %s\n",
		cell(app["name"]), cell(app["slug"]), cell(app["appId"]), cell(app["owner"]), cell(app["ownerType"]), cell(app["clientId"]))
	fmt.Fprintf(a.out, "Permissions:   %s\nEvents:        %s\n", gitHubPermissions(app["permissions"]), strings.Join(ids(app["events"]), ", "))
	fmt.Fprintf(a.out, "Accounts:      %s\nWebsites:      %s\n", cell(app["installations"]), cell(app["websites"]))
	fmt.Fprintf(a.out, "Page:          %s\nSettings:      %s\nWebhook:       %s\n", cell(app["htmlUrl"]), cell(app["settingsUrl"]), cell(answer["webhookUrl"]))
	return nil
}

// printGitHubSource shows the GitHub account of a Git source that deploys with the GitHub App.
func (a *app) printGitHubSource(g *gitHubSource, trigger string) {
	fmt.Fprintf(a.out, "GitHub:         %s (account %s, with the GitHub App)\n", g.Repository, g.Account)
	if text := gitHubStateText(g.State, g.Account); text != "" {
		fmt.Fprintf(a.out, "GitHub state:   %s. %s\n", g.State, text)
	}
	if trigger == "webhook" {
		fmt.Fprintln(a.out, "Events:         the GitHub App sends the pushes and the pull requests.")
	}
}

// gitHubAccounts gets the GitHub accounts that the user can see, of one customer when
// customer is not "".
func (a *app) gitHubAccounts(ctx context.Context, customer string) (gitHubAccountList, error) {
	var out gitHubAccountList
	q := url.Values{}
	if customer != "" {
		q.Set("customerId", customer)
	}
	err := a.api.Do(ctx, http.MethodGet, "/github/installations", q, nil, &out)
	return out, err
}

// findGitHubAccount gets a GitHub account by its ID in the panel or by its login on GitHub.
// A customer that removed an account can keep a row with the same login, so an active account
// comes before the other rows.
func (a *app) findGitHubAccount(ctx context.Context, ref string) (map[string]any, error) {
	list, err := a.gitHubAccounts(ctx, "")
	if err != nil {
		return nil, err
	}
	if list.App == nil {
		return nil, errors.New("the panel has no GitHub App")
	}
	var found []map[string]any
	for _, i := range list.Data {
		if strings.EqualFold(cell(i["id"]), ref) {
			return i, nil
		}
		if strings.EqualFold(cell(i["account"]), ref) {
			found = append(found, i)
		}
	}
	if len(found) > 1 {
		var active []map[string]any
		for _, i := range found {
			if i["state"] == "active" {
				active = append(active, i)
			}
		}
		if len(active) == 1 {
			return active[0], nil
		}
	}
	switch len(found) {
	case 0:
		return nil, fmt.Errorf("there is no GitHub account %s. Connect one: cf github accounts connect", ref)
	case 1:
		return found[0], nil
	}
	return nil, fmt.Errorf("more than one customer has the GitHub account %s. Use the ID: cf github accounts list", ref)
}

// gitHubSourceFlags are the options of "cf deploys connect" for the GitHub App.
type gitHubSourceFlags struct {
	account *string
	none    *bool
}

func addGitHubSourceFlags(fs *flag.FlagSet) gitHubSourceFlags {
	return gitHubSourceFlags{
		account: fs.String("github", "", "deploy with the GitHub App from this GitHub account of the customer (login or ID, see cf github accounts list). --repository is OWNER/NAME."),
		none:    fs.Bool("no-github", false, "deploy with a deploy key, not with the GitHub App. Give --repository."),
	}
}

// apply sets the GitHub account and the repository in the body of PUT /websites/ID/deploy.
// current is the GitHub part of the source now, or nil. With no option, the source keeps its
// GitHub account, or keeps no account.
func (f gitHubSourceFlags) apply(ctx context.Context, a *app, body map[string]any, current *gitHubSource, repositoryGiven bool) error {
	switch {
	case *f.account != "" && *f.none:
		return errors.New("give --github or --no-github, not both")
	case *f.none:
		if current != nil && !repositoryGiven {
			return errors.New("give --repository with --no-github: the address for a deploy key, for example git@github.com:acme/shop.git")
		}
		body["githubInstallationId"] = nil
		return nil
	case *f.account != "":
		account, err := a.findGitHubAccount(ctx, *f.account)
		if err != nil {
			return err
		}
		body["githubInstallationId"] = account["id"]
	case current == nil:
		return nil
	}
	if !repositoryGiven && current != nil {
		body["repository"] = current.Repository
	}
	// The panel wants OWNER/NAME. An address on github.com, for example of a source with a
	// deploy key, gives OWNER/NAME.
	repository, _ := body["repository"].(string)
	if name := gitHubFullName(repository); name != "" {
		body["repository"] = name
	} else if repository == "" {
		return errors.New("give --repository OWNER/NAME of the GitHub account")
	}
	return nil
}

// refuseSecretValue refuses a value after a flag of a secret, for example
// --client-secret=VALUE. The error does not show the value.
func refuseSecretValue(args []string, flags map[string]string) error {
	for _, arg := range args {
		if arg == "--" {
			return nil
		}
		name, value, ok := strings.Cut(strings.TrimLeft(arg, "-"), "=")
		env, secret := flags[name]
		if !ok || !secret || !strings.HasPrefix(arg, "-") {
			continue
		}
		if _, err := strconv.ParseBool(value); err != nil {
			return fmt.Errorf("--%s takes no value: give the secret in %s or on stdin, not as an argument", name, env)
		}
	}
	return nil
}

// github manages the GitHub App of the panel and the GitHub accounts of the customers.
func (a *app) github(ctx context.Context, sub string, args []string) error {
	switch sub {
	case "app":
		return a.gitHubApp(ctx, args)
	case "accounts", "account":
		return a.gitHubAccountCommand(ctx, args)
	case "repositories", "repos":
		if err := need(args, 1, "a GitHub account (login or ID, see cf github accounts list)"); err != nil {
			return err
		}
		fs := flag.NewFlagSet("repositories", flag.ContinueOnError)
		search := fs.String("search", "", "show only the repositories with this text in OWNER/NAME")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		account, err := a.findGitHubAccount(ctx, args[0])
		if err != nil {
			return err
		}
		q := url.Values{}
		if *search != "" {
			q.Set("search", *search)
		}
		var out struct {
			Data                []map[string]any `json:"data"`
			RepositorySelection string           `json:"repositorySelection"`
			Truncated           bool             `json:"truncated"`
		}
		if err := a.api.Do(ctx, http.MethodGet, "/github/installations/"+url.PathEscape(cell(account["id"]))+"/repositories", q, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		if len(out.Data) == 0 && *search == "" {
			fmt.Fprintf(a.out, "The GitHub App can read no repository of %s. Select the repositories on GitHub: %s\n", cell(account["account"]), cell(account["settingsUrl"]))
			return nil
		}
		a.table(out.Data, []string{"fullName", "private", "defaultBranch", "htmlUrl"})
		if out.Truncated {
			fmt.Fprintln(a.out, "The list is not complete: the account has more repositories than the panel reads.")
		}
		return nil
	case "branches":
		if err := need(args, 2, "a GitHub account and a repository OWNER/NAME"); err != nil {
			return err
		}
		account, err := a.findGitHubAccount(ctx, args[0])
		if err != nil {
			return err
		}
		repository := args[1]
		if name := gitHubFullName(repository); name != "" {
			repository = name
		}
		var out struct {
			Data          []map[string]any `json:"data"`
			DefaultBranch string           `json:"defaultBranch"`
			Truncated     bool             `json:"truncated"`
		}
		if err := a.api.Do(ctx, http.MethodGet, "/github/installations/"+url.PathEscape(cell(account["id"]))+"/branches", url.Values{"repository": {repository}}, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		a.table(out.Data, []string{"name", "protected"})
		fmt.Fprintf(a.out, "Default branch: %s\n", cell(out.DefaultBranch))
		if out.Truncated {
			fmt.Fprintln(a.out, "The repository has more branches. The list shows the first 100.")
		}
		return nil
	}
	return fmt.Errorf("unknown command github %s", sub)
}

// gitHubApp shows, changes and removes the GitHub App of the panel. Only an administrator.
func (a *app) gitHubApp(ctx context.Context, args []string) error {
	if err := need(args, 1, "show, create, set or remove"); err != nil {
		return err
	}
	var answer map[string]any
	switch args[0] {
	case "show", "get":
		if err := a.api.Do(ctx, http.MethodGet, "/github/app", nil, nil, &answer); err != nil {
			return err
		}
		return a.printGitHubApp(answer)
	case "create", "make":
		return errors.New(gitHubMakeApp)
	case "set":
		secrets := map[string]string{"client-secret": gitHubClientSecretEnv, "webhook-secret": gitHubWebhookSecretEnv}
		if err := refuseSecretValue(args[1:], secrets); err != nil {
			return err
		}
		fs := flag.NewFlagSet("set", flag.ContinueOnError)
		keyFile := fs.String("private-key-file", "", "a file with a new private key of the app (PEM), from the page of the app on GitHub")
		clientSecret := fs.Bool("client-secret", false, "a new client secret, read from "+gitHubClientSecretEnv+" or stdin")
		webhookSecret := fs.Bool("webhook-secret", false, "a new webhook secret, read from "+gitHubWebhookSecretEnv+" or stdin")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if fs.NArg() > 0 {
			return errors.New("cf github app set takes no other argument: give the secrets in " + gitHubClientSecretEnv + ", " + gitHubWebhookSecretEnv + " or on stdin")
		}
		body := map[string]any{}
		var changed []string
		if *keyFile != "" {
			key, err := readLimited(*keyFile, maxGitHubKeyBytes)
			if err != nil {
				return fmt.Errorf("read the private key: %w", err)
			}
			if len(key) > maxGitHubKeyBytes {
				return fmt.Errorf("the private key file is larger than %d bytes", maxGitHubKeyBytes)
			}
			if !strings.Contains(string(key), "PRIVATE KEY-----") {
				return fmt.Errorf("%s is not a private key in PEM format. Generate a private key on the page of the app on GitHub", *keyFile)
			}
			body["privateKey"] = string(key)
			changed = append(changed, "private key")
		}
		if *clientSecret {
			value, err := a.secret(gitHubClientSecretEnv, "Client secret of the GitHub App: ")
			if err != nil {
				return err
			}
			body["clientSecret"] = value
			changed = append(changed, "client secret")
		}
		if *webhookSecret {
			value, err := a.secret(gitHubWebhookSecretEnv, "Webhook secret of the GitHub App: ")
			if err != nil {
				return err
			}
			body["webhookSecret"] = value
			changed = append(changed, "webhook secret")
		}
		if len(body) == 0 {
			return errors.New("give --private-key-file, --client-secret or --webhook-secret")
		}
		if err := a.api.Do(ctx, http.MethodPatch, "/github/app", nil, body, &answer); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(answer)
		}
		app, _ := answer["app"].(map[string]any)
		fmt.Fprintf(a.out, "The panel saved the new %s of the GitHub App %s.\n", strings.Join(changed, ", "), cell(app["name"]))
		if *webhookSecret {
			fmt.Fprintln(a.out, "Give the same webhook secret to the app on GitHub, or GitHub sends events that the panel refuses.")
		}
		return nil
	case "remove", "delete", "rm":
		if err := a.api.Do(ctx, http.MethodGet, "/github/app", nil, nil, &answer); err != nil {
			return err
		}
		app, _ := answer["app"].(map[string]any)
		if app == nil {
			return errors.New("the panel has no GitHub App")
		}
		if err := a.api.Do(ctx, http.MethodDelete, "/github/app", nil, nil, nil); err != nil {
			return err
		}
		fmt.Fprintf(a.out, "The panel forgot the GitHub App %s and its keys. Delete the app on GitHub also: %s\n", cell(app["name"]), cell(app["settingsUrl"]))
		return nil
	}
	return fmt.Errorf("unknown command github app %s", args[0])
}

// gitHubAccountCommand lists, connects and removes the GitHub accounts of the customers.
func (a *app) gitHubAccountCommand(ctx context.Context, args []string) error {
	if err := need(args, 1, "list, connect or remove"); err != nil {
		return err
	}
	switch args[0] {
	case "list", "ls":
		fs := flag.NewFlagSet("list", flag.ContinueOnError)
		customer := fs.String("customer", "", "show the GitHub accounts of this customer ID")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		list, err := a.gitHubAccounts(ctx, *customer)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(list)
		}
		if list.App == nil {
			fmt.Fprintln(a.out, "The panel has no GitHub App.")
			return nil
		}
		if len(list.Data) == 0 {
			fmt.Fprintln(a.out, "No GitHub accounts. Connect one: cf github accounts connect")
			return nil
		}
		a.table(list.Data, []string{"account", "accountType", "customerName", "state", "repositorySelection", "websites", "id"})
		return nil
	case "connect", "add":
		fs := flag.NewFlagSet("connect", flag.ContinueOnError)
		customer := fs.String("customer", "", "the customer ID. With none, it is your customer.")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		body := map[string]any{}
		if *customer != "" {
			body["customerId"] = *customer
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/github/installations/connect", nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintf(a.out, "Open this address in the browser where you are signed in to the panel as the same user, in the next 10 minutes:\n%s\n", cell(out["url"]))
		fmt.Fprintln(a.out, "Install the app on GitHub. GitHub then sends the browser back to the panel, and the panel shows the account.")
		return nil
	case "remove", "rm", "delete":
		if err := need(args, 2, "a GitHub account (login or ID, see cf github accounts list)"); err != nil {
			return err
		}
		account, err := a.findGitHubAccount(ctx, args[1])
		if err != nil {
			return err
		}
		if err := a.api.Do(ctx, http.MethodDelete, "/github/installations/"+url.PathEscape(cell(account["id"])), nil, nil, nil); err != nil {
			return err
		}
		fmt.Fprintf(a.out, "The panel removed the GitHub account %s. The app stays installed on GitHub: uninstall it on %s\n", cell(account["account"]), cell(account["settingsUrl"]))
		return nil
	}
	return fmt.Errorf("unknown command github accounts %s", args[0])
}
