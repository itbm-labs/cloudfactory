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

// secretAccountList is the answer of GET /secret-accounts. The customer C1 has the accounts
// S1, S2 and S5. The customer C2 has an account with the same name as S1, and the account S4.
const secretAccountList = `{"data":[` +
	`{"id":"S2","customerId":"C1","kind":"doppler","name":"Acme","address":"https://api.doppler.com","settings":{},"credentials":["token"],"variables":0,"checkedAt":"2026-12-01T10:00:00Z","checkError":"Doppler refused the token."},` +
	`{"id":"S5","customerId":"C1","kind":"infisical","name":"Acme:Prod","address":"https://app.infisical.com","settings":{"projectId":"p1","environment":"prod"},"credentials":["clientId","clientSecret"],"variables":0,"checkedAt":null,"checkError":null},` +
	`{"id":"S1","customerId":"C1","kind":"vault","name":"Acme Vault","address":"https://vault.example.com:8200","settings":{"auth":"token","mount":"secret","authMount":"approle"},"credentials":["token"],"variables":2,"checkedAt":"2026-12-01T10:00:00Z","checkError":null},` +
	`{"id":"S3","customerId":"C2","kind":"vault","name":"Acme Vault","address":"https://vault.other.example","settings":{"auth":"token"},"credentials":["token"],"variables":0,"checkedAt":null,"checkError":null},` +
	`{"id":"S4","customerId":"C2","kind":"vault","name":"Other Vault","address":"https://vault.other.example","settings":{"auth":"token"},"credentials":["token"],"variables":0,"checkedAt":null,"checkError":null}],` +
	`"kinds":[` +
	`{"id":"doppler","name":"Doppler","address":"https://api.doppler.com","fixedAddress":true,"credentials":[{"id":"token","label":"Service token","secret":true,"optional":false}],"settings":[],"path":"PROJECT/CONFIG","key":"The name of the secret."},` +
	`{"id":"infisical","name":"Infisical","address":"https://app.infisical.com","fixedAddress":false,"credentials":[{"id":"clientId","label":"Client ID","secret":false,"optional":false},{"id":"clientSecret","label":"Client secret","secret":true,"optional":false}],"settings":[{"id":"projectId","label":"Project ID","optional":false},{"id":"environment","label":"Environment slug","optional":false}],"path":"The folder.","key":"The name of the secret."},` +
	`{"id":"vault","name":"HashiCorp Vault or OpenBao","address":"","fixedAddress":false,"credentials":[{"id":"token","label":"Token","secret":true,"optional":true},{"id":"roleId","label":"Role ID","secret":false,"optional":true},{"id":"secretId","label":"Secret ID","secret":true,"optional":true}],"settings":[{"id":"auth","label":"Sign-in","optional":false,"options":["token","approle"],"default":"token"},{"id":"mount","label":"Mount","optional":false,"default":"secret"},{"id":"authMount","label":"Mount of the AppRole sign-in","optional":false,"default":"approle"},{"id":"namespace","label":"Namespace","optional":true}],"path":"The path under the mount.","key":"The key in the secret."}]}`

// secretPanel answers for the accounts of secretAccountList, the website shop.example of the
// customer C1 with a reference, its deploy and the project Shop. It keeps the changes.
func secretPanel(t *testing.T) (*httptest.Server, *[]string) {
	t.Helper()
	var calls []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		w.Header().Set("Content-Type", "application/json")
		if r.Method == http.MethodGet {
			switch r.URL.Path {
			case "/api/v1/secret-accounts":
				w.Write([]byte(secretAccountList))
			case "/api/v1/websites":
				w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","customerId":"C1","status":"running","environment":["APP_ENV"],"project":null}]}`))
			case "/api/v1/websites/W1/secret-references":
				w.Write([]byte(`{"data":[{"name":"DATABASE_PASSWORD","accountId":"S1","accountName":"Acme Vault","kind":"vault","path":"shop/production","key":"password"}]}`))
			case "/api/v1/websites/W1/deploy":
				w.Write([]byte(`{"source":{"repository":"git@github.com:acme/shop.git","branch":"main","secrets":["NPM_TOKEN"],` +
					`"secretReferences":[{"name":"COMPOSER_AUTH","accountId":"S1","accountName":"Acme Vault","kind":"vault","path":"shop/build","key":"composer"}]},"releases":[]}`))
			case "/api/v1/projects":
				w.Write([]byte(`{"data":[{"id":"P1","customerId":"C1","name":"Shop","environment":["MAIL_FROM_ADDRESS"],` +
					`"secretReferences":[{"name":"STRIPE_SECRET","accountId":"S2","accountName":"Acme","kind":"doppler","path":"shop/prd","key":"STRIPE_SECRET_KEY"}],"environments":[` +
					`{"id":"E2","name":"staging","environment":[],"secretReferences":[],"websites":[],"databaseServers":[]}]}]}`))
			case "/api/v1/jobs/J1":
				w.Write([]byte(`{"data":{"id":"J1","title":"Apply secret references","state":"succeeded","steps":["Start the container"],"step":1}}`))
			default:
				http.NotFound(w, r)
			}
			return
		}
		calls = append(calls, strings.TrimSpace(r.Method+" "+r.URL.Path+" "+string(body)))
		switch {
		case r.Method == http.MethodPost && r.URL.Path == "/api/v1/secret-accounts":
			var in map[string]any
			json.Unmarshal(body, &in)
			w.WriteHeader(http.StatusCreated)
			json.NewEncoder(w).Encode(map[string]any{"id": "S9", "customerId": "C1", "kind": in["kind"], "name": in["name"], "credentials": []string{"token"}})
		case r.Method == http.MethodPatch && strings.HasPrefix(r.URL.Path, "/api/v1/secret-accounts/"):
			w.Write([]byte(`{"id":"S1","customerId":"C1","kind":"vault","name":"Shop Vault","credentials":["token"]}`))
		case r.URL.Path == "/api/v1/secret-accounts/S1/check":
			w.Write([]byte(`{"id":"S1","name":"Acme Vault","checkedAt":"2026-12-06T10:00:00Z","checkError":null}`))
		case r.URL.Path == "/api/v1/secret-accounts/S2/check":
			w.Write([]byte(`{"id":"S2","name":"Acme","checkedAt":"2026-12-06T10:00:00Z","checkError":"Doppler refused the token."}`))
		case r.Method == http.MethodDelete && strings.HasPrefix(r.URL.Path, "/api/v1/secret-accounts/"):
			w.WriteHeader(http.StatusNoContent)
		case r.URL.Path == "/api/v1/websites/W1/deploy/secret-references":
			w.Write([]byte(`{"data":[]}`))
		case strings.HasPrefix(r.URL.Path, "/api/v1/projects/") || strings.HasPrefix(r.URL.Path, "/api/v1/project-environments/"):
			w.Write([]byte(`{"project":{"id":"P1"},"jobs":[]}`))
		case r.URL.Path == "/api/v1/websites/W1/deploy/secrets/NPM_TOKEN":
			w.Write([]byte(`{"source":{"secrets":[],"secretReferences":[]},"releases":[]}`))
		default:
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"job":{"id":"J1","title":"Apply secret references"}}`))
		}
	}))
	return srv, &calls
}

// noCredentialEnv clears the environment variables of the credentials for the test.
func noCredentialEnv(t *testing.T) {
	for _, name := range []string{"CF_VAULT_TOKEN", "CF_VAULT_ROLE_ID", "CF_VAULT_SECRET_ID", "CF_DOPPLER_TOKEN", "CF_INFISICAL_CLIENT_ID", "CF_INFISICAL_CLIENT_SECRET"} {
		t.Setenv(name, "")
	}
}

func TestSecretManagersListShowsTheAccountsAndTheVariablesOfTheCredentials(t *testing.T) {
	srv, _ := secretPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"secret-managers", "list"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		"Acme Vault", "S3", "The last check of Acme failed: Doppler refused the token.\n",
		"Kind vault: HashiCorp Vault or OpenBao.\n",
		"Credential token: Token. From CF_VAULT_TOKEN or stdin.\n",
		"Credential roleId: Role ID. From CF_VAULT_ROLE_ID or stdin.\n",
		"Credential clientSecret: Client secret. From CF_INFISICAL_CLIENT_SECRET or stdin.\n",
		"Setting auth: Sign-in. token or approle. Default: token.\n",
		"Address: always https://api.doppler.com.\n",
	} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("the output has no %q:\n%s", want, out)
		}
	}
	if !builtin["secret-managers"] || !builtin["secret-manager"] {
		t.Error("secret-managers is a command of cf. A plugin must not replace it")
	}
}

func TestSecretManagersAddReadsTheCredentialsFromTheEnvironmentOrStdin(t *testing.T) {
	noCredentialEnv(t)
	srv, calls := secretPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	t.Setenv("CF_VAULT_TOKEN", "hvs.from-the-environment")
	if err := a.dispatch(ctx, []string{"secret-managers", "add", "New Vault", "--kind", "vault", "--address", "https://vault.example.com:8200", "--set", "mount=kv", "--customer", "C1"}); err != nil {
		t.Fatal(err)
	}
	// AppRole: the role ID and the secret ID come from stdin, one line for each. The flags can
	// come before the name.
	t.Setenv("CF_VAULT_TOKEN", "")
	a.in = strings.NewReader("role-from-stdin\nsecret-from-stdin\n")
	if err := a.dispatch(ctx, []string{"secret-managers", "add", "--kind", "vault", "--set", "auth=approle", "Role Vault", "--address", "https://vault.example.com:8200"}); err != nil {
		t.Fatal(err)
	}
	want := []string{
		`POST /api/v1/secret-accounts {"address":"https://vault.example.com:8200","credentials":{"token":"hvs.from-the-environment"},"customerId":"C1","kind":"vault","name":"New Vault","settings":{"mount":"kv"}}`,
		`POST /api/v1/secret-accounts {"address":"https://vault.example.com:8200","credentials":{"roleId":"role-from-stdin","secretId":"secret-from-stdin"},"kind":"vault","name":"Role Vault","settings":{"auth":"approle"}}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	// The output never shows a credential.
	for _, secret := range []string{"hvs.from-the-environment", "role-from-stdin", "secret-from-stdin"} {
		if strings.Contains(out.String(), secret) {
			t.Errorf("the output shows the credential %s:\n%s", secret, out)
		}
	}
	if !strings.Contains(out.String(), `cf env set WEBSITE NAME --from "New Vault:PATH#KEY"`) {
		t.Errorf("output:\n%s", out)
	}
}

func TestSecretManagersRefuseACredentialAsAnArgument(t *testing.T) {
	noCredentialEnv(t)
	srv, calls := secretPanel(t)
	defer srv.Close()
	a, _ := testApp(srv)
	ctx := context.Background()
	for _, c := range []struct {
		args []string
		err  string
	}{
		{[]string{"secret-managers", "add", "X", "--kind", "vault", "--address", "https://vault.example.com", "--set", "token=hvs.abc"}, "token is a credential. Give it in CF_VAULT_TOKEN"},
		{[]string{"secret-managers", "add", "X", "--kind", "infisical", "--set", "clientSecret=abc"}, "CF_INFISICAL_CLIENT_SECRET"},
		{[]string{"secret-managers", "add", "X", "hvs.abc", "--kind", "vault"}, "a credential is never an argument"},
		{[]string{"secret-managers", "set", "S1", "hvs.abc"}, "a credential is never an argument"},
		{[]string{"secret-managers", "set", "S1", "--set", "token=hvs.abc"}, "token is a credential"},
		{[]string{"secret-managers", "add", "X", "--kind", "doppler", "--address", "https://doppler.internal"}, "Doppler always uses https://api.doppler.com"},
		{[]string{"secret-managers", "add", "X", "--kind", "keepass"}, `there is no kind of secret manager "keepass"`},
		{[]string{"secret-managers", "add", "X"}, "give the kind with --kind"},
		{[]string{"secret-managers", "set", "S1"}, "give --name, --address, --set or --credentials"},
		{[]string{"secret-managers", "set", "Acme Vault", "--name", "Y"}, "more than one customer has a secret manager account with the name Acme Vault"},
	} {
		err := a.dispatch(ctx, c.args)
		if err == nil || !strings.Contains(err.Error(), c.err) {
			t.Errorf("%v: error %v, want %q", c.args, err, c.err)
		}
	}
	if len(*calls) != 0 {
		t.Errorf("calls = %v", *calls)
	}
}

func TestSecretManagersSetCheckAndRemove(t *testing.T) {
	noCredentialEnv(t)
	srv, calls := secretPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	// A new name sends no credentials: the panel keeps them.
	if err := a.dispatch(ctx, []string{"secret-managers", "set", "S1", "--name", "Shop Vault"}); err != nil {
		t.Fatal(err)
	}
	t.Setenv("CF_VAULT_TOKEN", "hvs.new-token")
	if err := a.dispatch(ctx, []string{"secret-managers", "set", "--credentials", "S1"}); err != nil {
		t.Fatal(err)
	}
	// A new sign-in reads the credentials of that sign-in from stdin.
	t.Setenv("CF_VAULT_TOKEN", "")
	a.in = strings.NewReader("role-2\nsecret-2\n")
	if err := a.dispatch(ctx, []string{"secret-managers", "set", "S1", "--set", "auth=approle"}); err != nil {
		t.Fatal(err)
	}
	// The same address in different letters keeps the credentials. A new address reads all
	// credentials of the sign-in again, also with a credential in the environment.
	if err := a.dispatch(ctx, []string{"secret-managers", "set", "S1", "--address", "HTTPS://Vault.Example.com:8200/"}); err != nil {
		t.Fatal(err)
	}
	t.Setenv("CF_VAULT_TOKEN", "hvs.moved")
	if err := a.dispatch(ctx, []string{"secret-managers", "set", "S1", "--address", "https://vault.example.net"}); err != nil {
		t.Fatal(err)
	}
	t.Setenv("CF_VAULT_TOKEN", "")
	a.in = strings.NewReader("hvs.typed\n")
	if err := a.dispatch(ctx, []string{"secret-managers", "set", "S1", "--address", "https://vault.example.net"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(ctx, []string{"secret-managers", "check", "S1"}); err != nil {
		t.Fatal(err)
	}
	err := a.dispatch(ctx, []string{"secret-managers", "check", "Acme"})
	if err == nil || !strings.Contains(err.Error(), "the panel cannot sign in with Acme: Doppler refused the token.") {
		t.Errorf("check of a failed account: %v", err)
	}
	if err := a.dispatch(ctx, []string{"secret-managers", "remove", "S1"}); err != nil {
		t.Fatal(err)
	}
	want := []string{
		`PATCH /api/v1/secret-accounts/S1 {"name":"Shop Vault"}`,
		`PATCH /api/v1/secret-accounts/S1 {"credentials":{"token":"hvs.new-token"}}`,
		`PATCH /api/v1/secret-accounts/S1 {"credentials":{"roleId":"role-2","secretId":"secret-2"},"settings":{"auth":"approle"}}`,
		`PATCH /api/v1/secret-accounts/S1 {"address":"HTTPS://Vault.Example.com:8200/"}`,
		`PATCH /api/v1/secret-accounts/S1 {"address":"https://vault.example.net","credentials":{"token":"hvs.moved"}}`,
		`PATCH /api/v1/secret-accounts/S1 {"address":"https://vault.example.net","credentials":{"token":"hvs.typed"}}`,
		`POST /api/v1/secret-accounts/S1/check`,
		`POST /api/v1/secret-accounts/S2/check`,
		`DELETE /api/v1/secret-accounts/S1`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	for _, secret := range []string{"hvs.new-token", "role-2", "secret-2", "hvs.moved", "hvs.typed"} {
		if strings.Contains(out.String(), secret) {
			t.Errorf("the output shows the credential %s:\n%s", secret, out)
		}
	}
	if !strings.Contains(out.String(), "The panel signed in with Acme Vault.\n") || !strings.Contains(out.String(), "Removed the secret manager account Acme Vault.") {
		t.Errorf("output:\n%s", out)
	}
}

func TestEnvSetFromASecretManagerSetsAReference(t *testing.T) {
	srv, calls := secretPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	for _, args := range [][]string{
		// The case of the name of the account does not matter. "Acme Vault" of the customer C2
		// has the same name, but the website belongs to the customer C1.
		{"env", "set", "shop.example", "STRIPE_KEY", "--from", "acme vault:shop/production#stripe"},
		// A Doppler service token: no path. The flag can come before the name.
		{"env", "set", "shop.example", "--from", "Acme:#STRIPE_SECRET_KEY", "STRIPE_SECRET"},
		// The longest name of an account wins: "Acme:Prod", not "Acme" with the path "Prod:/shop".
		{"env", "set", "shop.example", "SENTRY_DSN", "--from=Acme:Prod:/shop#SENTRY_DSN"},
		{"env", "set", "shop.example", "MAIL_PASSWORD", "--from", "S1:shop/mail#password"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	want := []string{
		`PATCH /api/v1/websites/W1/secret-references {"references":{"STRIPE_KEY":{"accountId":"S1","key":"stripe","path":"shop/production"}}}`,
		`PATCH /api/v1/websites/W1/secret-references {"references":{"STRIPE_SECRET":{"accountId":"S2","key":"STRIPE_SECRET_KEY","path":""}}}`,
		`PATCH /api/v1/websites/W1/secret-references {"references":{"SENTRY_DSN":{"accountId":"S5","key":"SENTRY_DSN","path":"/shop"}}}`,
		`PATCH /api/v1/websites/W1/secret-references {"references":{"MAIL_PASSWORD":{"accountId":"S1","key":"password","path":"shop/mail"}}}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	if !strings.Contains(out.String(), "Apply secret references") {
		t.Errorf("output:\n%s", out)
	}
	*calls = nil
	for _, c := range []struct {
		args []string
		err  string
	}{
		// An account of a different customer never gives a value to the website.
		{[]string{"env", "set", "shop.example", "X", "--from", "Other Vault:shop#password"}, "belongs to a different customer"},
		{[]string{"env", "set", "shop.example", "X", "--from", "S3:shop#password"}, "belongs to a different customer"},
		{[]string{"env", "set", "shop.example", "X", "--from", "Acme Vault:shop/production"}, `give the key after "#"`},
		{[]string{"env", "set", "shop.example", "X", "--from", "Unknown:shop#key"}, "No secret manager account starts"},
		// A value is never an argument, also with --from.
		{[]string{"env", "set", "shop.example", "X", "s3cret", "--from", "S1:shop#key"}, "give one name"},
		{[]string{"env", "unset", "shop.example", "X", "--from", "S1:shop#key"}, "only cf env set takes --from"},
		{[]string{"env", "unset", "--project", "Shop", "X", "--from", "S1:shop#key"}, "only cf env set takes --from"},
	} {
		err := a.dispatch(ctx, c.args)
		if err == nil || !strings.Contains(err.Error(), c.err) {
			t.Errorf("%v: error %v, want %q", c.args, err, c.err)
		}
	}
	if len(*calls) != 0 {
		t.Errorf("calls = %v", *calls)
	}
}

func TestEnvListShowsTheLocationOfAReferenceAndUnsetRemovesIt(t *testing.T) {
	srv, calls := secretPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"env", "list", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	if want := "APP_ENV\nDATABASE_PASSWORD (from the secret manager Acme Vault:shop/production#password)\n"; out.String() != want {
		t.Errorf("output:\n%s\nwant:\n%s", out, want)
	}
	out.Reset()
	a.json = true
	if err := a.dispatch(ctx, []string{"env", "list", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	a.json = false
	if strings.Join(strings.Fields(out.String()), "") != `{"environment":["APP_ENV"],"secretReferences":[{"name":"DATABASE_PASSWORD","accountId":"S1","accountName":"AcmeVault","kind":"vault","path":"shop/production","key":"password"}]}` {
		t.Errorf("JSON output:\n%s", out)
	}
	// A reference goes through its own route, a value through the route of the variables.
	if err := a.dispatch(ctx, []string{"env", "unset", "shop.example", "DATABASE_PASSWORD", "APP_ENV"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(ctx, []string{"env", "apply", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	want := []string{
		`PATCH /api/v1/websites/W1/secret-references {"references":{"DATABASE_PASSWORD":null}}`,
		`PATCH /api/v1/websites/W1/environment {"variables":{"APP_ENV":null}}`,
		`POST /api/v1/websites/W1/secret-references/apply`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
}

func TestProjectEnvSetsListsAndRemovesReferences(t *testing.T) {
	srv, calls := secretPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"env", "list", "--project", "Shop"}); err != nil {
		t.Fatal(err)
	}
	if want := "MAIL_FROM_ADDRESS\nSTRIPE_SECRET (from the secret manager Acme:shop/prd#STRIPE_SECRET_KEY)\n"; out.String() != want {
		t.Errorf("output:\n%s\nwant:\n%s", out, want)
	}
	out.Reset()
	for _, args := range [][]string{
		{"env", "set", "--project", "Shop", "--environment", "staging", "SENTRY_DSN", "--from", "Acme Vault:shop/staging#sentry"},
		{"env", "unset", "--project", "Shop", "STRIPE_SECRET", "MAIL_FROM_ADDRESS"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	want := []string{
		`PATCH /api/v1/project-environments/E2/secret-references {"references":{"SENTRY_DSN":{"accountId":"S1","key":"sentry","path":"shop/staging"}}}`,
		`PATCH /api/v1/projects/P1/secret-references {"references":{"STRIPE_SECRET":null}}`,
		`PATCH /api/v1/projects/P1/environment {"variables":{"MAIL_FROM_ADDRESS":null}}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	if !strings.Contains(out.String(), "The variable SENTRY_DSN of the environment staging of the project Shop gets its value from the secret manager.\n") {
		t.Errorf("output:\n%s", out)
	}
	// The project belongs to the customer C1: an account of C2 is refused.
	*calls = nil
	err := a.dispatch(ctx, []string{"env", "set", "--project", "Shop", "X", "--from", "Other Vault:shop#key"})
	if err == nil || !strings.Contains(err.Error(), "belongs to a different customer") || len(*calls) != 0 {
		t.Errorf("an account of a different customer: %v, calls %v", err, *calls)
	}
}

func TestDeploySecretFromASecretManager(t *testing.T) {
	srv, calls := secretPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"deploys", "secret", "set", "shop.example", "COMPOSER_AUTH", "--from", "Acme Vault:shop/build#composer"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Secrets: COMPOSER_AUTH (from the secret manager Acme Vault:shop/build#composer), NPM_TOKEN\n") {
		t.Errorf("output:\n%s", out)
	}
	// remove sends null for a reference, and DELETE for a value.
	for _, name := range []string{"COMPOSER_AUTH", "NPM_TOKEN"} {
		if err := a.dispatch(ctx, []string{"deploys", "secret", "remove", "shop.example", name}); err != nil {
			t.Fatal(err)
		}
	}
	want := []string{
		`PATCH /api/v1/websites/W1/deploy/secret-references {"references":{"COMPOSER_AUTH":{"accountId":"S1","key":"composer","path":"shop/build"}}}`,
		`PATCH /api/v1/websites/W1/deploy/secret-references {"references":{"COMPOSER_AUTH":null}}`,
		`DELETE /api/v1/websites/W1/deploy/secrets/NPM_TOKEN`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	*calls = nil
	for _, c := range []struct {
		args []string
		err  string
	}{
		{[]string{"deploys", "secret", "set", "shop.example", "NPM_TOKEN", "s3cret"}, "not from an argument"},
		{[]string{"deploys", "secret", "remove", "shop.example", "NPM_TOKEN", "--from", "S1:a#b"}, "only cf deploys secret set takes --from"},
		{[]string{"deploys", "secret", "set", "shop.example", "NPM_TOKEN", "--from", "S4:a#b"}, "belongs to a different customer"},
	} {
		err := a.dispatch(ctx, c.args)
		if err == nil || !strings.Contains(err.Error(), c.err) {
			t.Errorf("%v: error %v, want %q", c.args, err, c.err)
		}
	}
	if len(*calls) != 0 {
		t.Errorf("calls = %v", *calls)
	}
}

func TestSecretSourceAndCredentialEnv(t *testing.T) {
	var list secretAccounts
	if err := json.Unmarshal([]byte(secretAccountList), &list); err != nil {
		t.Fatal(err)
	}
	for _, c := range []struct {
		spec, customer, id, path, key, err string
	}{
		{"Acme Vault:shop/production#password", "C1", "S1", "shop/production", "password", ""},
		{"Acme Vault:shop/production#password", "C2", "S3", "shop/production", "password", ""},
		// A key can have "#".
		{"S1:shop#a#b", "C1", "S1", "shop", "a#b", ""},
		{"Acme:Prod:/#KEY", "C1", "S5", "/", "KEY", ""},
		{"Acme:shop/prd#KEY", "C1", "S2", "shop/prd", "KEY", ""},
		// With no customer, two accounts have the name.
		{"Acme Vault:shop#key", "", "", "", "", "more than one secret manager account has the name Acme Vault"},
		{"Acme Vault:shop#", "C1", "", "", "", `give the key after "#"`},
		{"Acme Vault", "C1", "", "", "", "No secret manager account starts"},
	} {
		acc, path, key, err := secretSource(c.spec, list.Data, c.customer)
		if c.err != "" {
			if err == nil || !strings.Contains(err.Error(), c.err) {
				t.Errorf("%s: error %v, want %q", c.spec, err, c.err)
			}
			continue
		}
		if err != nil || acc["id"] != c.id || path != c.path || key != c.key {
			t.Errorf("%s: %v %q %q %v, want %s %q %q", c.spec, acc["id"], path, key, err, c.id, c.path, c.key)
		}
	}
	for kind, ids := range map[string]map[string]string{
		"vault":     {"token": "CF_VAULT_TOKEN", "roleId": "CF_VAULT_ROLE_ID", "secretId": "CF_VAULT_SECRET_ID"},
		"infisical": {"clientId": "CF_INFISICAL_CLIENT_ID", "clientSecret": "CF_INFISICAL_CLIENT_SECRET"},
		"doppler":   {"token": "CF_DOPPLER_TOKEN"},
	} {
		for id, want := range ids {
			if got := credentialEnv(kind, id); got != want {
				t.Errorf("credentialEnv(%s, %s) = %s, want %s", kind, id, got, want)
			}
		}
	}
}
