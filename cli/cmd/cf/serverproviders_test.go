package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"slices"
	"strings"
	"sync/atomic"
	"testing"
)

// The catalogue of the account "Hetzner production", after the panel kept only the valid entries.
const hetznerCatalogue = `{"currency":"EUR",` +
	`"locations":[{"id":"fsn1","name":"Falkenstein","country":"DE"},{"id":"nbg1","name":"Nuremberg","country":"DE"},{"id":"hel1","name":"Helsinki","country":"FI"}],` +
	`"serverTypes":[` +
	`{"id":"cx22","name":"CX22","cpus":2,"memoryBytes":4294967296,"diskBytes":42949672960,"architecture":"x86-64","locations":["fsn1","nbg1","hel1"],` +
	`"prices":[{"location":"fsn1","monthly":3.79,"hourly":0.006},{"location":"nbg1","monthly":3.79,"hourly":0.006},{"location":"hel1","monthly":4.15,"hourly":0.0066}]},` +
	`{"id":"cax21","name":"CAX21","cpus":4,"memoryBytes":8589934592,"diskBytes":85899345920,"architecture":"arm64","locations":["fsn1","hel1"],` +
	`"prices":[{"location":null,"monthly":6.49,"hourly":0.0104}]},` +
	`{"id":"cx32","name":"CX32","cpus":4,"memoryBytes":8589934592,"diskBytes":0,"architecture":"x86-64","locations":["nbg1"],"prices":[]}],` +
	`"images":[{"id":"debian-13","name":"Debian 13","os":"debian-13","architectures":["x86-64","arm64"]},` +
	`{"id":"ubuntu-26.04","name":"Ubuntu 26.04 LTS","os":"ubuntu-26.04","architectures":["x86-64"]}],` +
	`"sshKeys":[{"id":"4711001","name":"Admin laptop","fingerprint":"b7:2f:4e"},{"id":"4711002","name":"Operations","fingerprint":null}]}`

// providerServerRow is a server at a provider, as the panel gives it.
func providerServerRow(id, name, state, extra string) string {
	return `{"id":"` + id + `","name":"` + name + `","accountId":"A1","accountName":"Hetzner production","provider":"hetzner","providerName":"Hetzner",` +
		`"available":true,"location":"nbg1","locationName":"Nuremberg","serverType":"cx22","serverTypeName":"CX22","image":"debian-13","imageName":"Debian 13",` +
		`"roles":["web"],"state":"` + state + `"` + extra + `}`
}

// serverProviderPanel answers like the panel API for a server provider account, its catalogue
// and the servers at the provider. It records each request as "METHOD URI body". The new server
// web-06 joins at the third request for the list.
func serverProviderPanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	var lists atomic.Int32
	const accounts = `{"data":[{"id":"A1","name":"Hetzner production","pluginId":"P5","provider":"hetzner","providerName":"Hetzner","available":true,` +
		`"account":null,"credentials":{"apiToken":null,"projectId":"1234567"},"servers":2},` +
		`{"id":"A2","name":"Old project","pluginId":"P9","provider":"hetzner","providerName":"Hetzner","available":false,"account":"Example Ltd","credentials":{},"servers":0}],` +
		`"providers":[{"pluginId":"P5","pluginName":"Hetzner Cloud servers","id":"hetzner","name":"Hetzner","credentials":[` +
		`{"id":"apiToken","label":"API token","secret":true,"optional":false,"hint":"A token."},` +
		`{"id":"projectId","label":"Project ID","secret":false,"optional":true,"hint":"A number."}]}]}`
	waiting := providerServerRow("R4", "web-4", "joining", `,"providerId":"61822743","providerState":"running","error":null,"consoleUrl":"https://console.hetzner.com/projects/1234567/servers/61822743/overview"`)
	failed := providerServerRow("R5", "web-5", "failed", `,"providerId":"61822519","providerState":"running","error":"The server did not join the panel in 60 minutes.","consoleUrl":"https://console.hetzner.com/projects/1234567/servers/61822519/overview"`)
	joined := providerServerRow("R2", "web-2", "joined", `,"providerId":"61800001","providerState":"running","error":null,"consoleUrl":null,"serverId":"S2"`)
	off := strings.Replace(providerServerRow("R7", "web-7", "joining", `,"providerId":null,"providerState":null,"error":null,"consoleUrl":null`), `"available":true`, `"available":false`, 1)
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		calls = append(calls, strings.TrimSpace(r.Method+" "+strings.TrimPrefix(r.URL.RequestURI(), "/api/v1")+" "+string(body)))
		switch path := strings.TrimPrefix(r.URL.Path, "/api/v1"); {
		case path == "/server-provider-accounts" && r.Method == http.MethodGet:
			w.Write([]byte(accounts))
		case path == "/server-provider-accounts" && r.Method == http.MethodPost:
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(`{"id":"A3","name":"Staging","providerName":"Hetzner","account":null}`))
		case path == "/server-provider-accounts/A1" && r.Method == http.MethodPatch:
			w.Write([]byte(`{"id":"A1","name":"Production"}`))
		case path == "/server-provider-accounts/A1" && r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusUnprocessableEntity)
			w.Write([]byte(`{"message":"x","errors":{"account":["2 servers that the panel made use this account. Remove the servers from the panel first."]}}`))
		case path == "/server-provider-accounts/A2" && r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusNoContent)
		case path == "/server-provider-accounts/A1/catalogue":
			w.Write([]byte(hetznerCatalogue))
		case path == "/provider-servers" && r.Method == http.MethodGet:
			rows := []string{waiting, failed, joined, off}
			switch n := lists.Add(1); {
			case n == 1:
				rows = append(rows, providerServerRow("R6", "web-06", "joining", `,"providerId":"61900000","providerState":"starting","error":null`))
			case n == 2:
				rows = append(rows, providerServerRow("R6", "web-06", "joining", `,"providerId":"61900000","providerState":"running","error":null`))
			default:
				rows = append(rows, providerServerRow("R6", "web-06", "joined", `,"providerId":"61900000","providerState":"running","error":null,"serverId":"S6"`))
			}
			w.Write([]byte(`{"data":[` + strings.Join(rows, ",") + `]}`))
		case path == "/provider-servers" && r.Method == http.MethodPost:
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(providerServerRow("R6", "web-06", "creating", `,"providerId":null,"providerState":null,`+
				`"error":"The plugin of Hetzner did not answer. The panel asks Hetzner for the server again in one minute."`)))
		case path == "/provider-servers/R4" && r.Method == http.MethodDelete, path == "/provider-servers/R5" && r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusNoContent)
		case path == "/server-groups" && r.Method == http.MethodGet:
			w.Write([]byte(`{"data":[{"id":"G1","name":"Europe","description":null,"placement":"fewest-websites","reserved":false,"servers":3,"plans":1}]}`))
		case path == "/servers" && r.Method == http.MethodGet:
			w.Write([]byte(`{"data":[{"id":"S2","name":"web-2","state":"healthy","roles":["web"]}],"meta":{"current_page":1,"last_page":1,"total":1}}`))
		case path == "/servers/S2" && r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusNoContent)
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.RequestURI())
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	return srv, &calls
}

// providerChanges gives the requests that are not GET.
func providerChanges(calls []string) []string {
	var out []string
	for _, c := range calls {
		if !strings.HasPrefix(c, "GET ") {
			out = append(out, c)
		}
	}
	return out
}

func TestServerProvidersIsABuiltInCommand(t *testing.T) {
	for _, name := range []string{"server-providers", "server-provider"} {
		if !builtin[name] {
			t.Errorf("%s is not in the built-in commands", name)
		}
	}
}

func TestServerProviderAccounts(t *testing.T) {
	srv, calls := serverProviderPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"server-providers", "list"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	want := []string{
		"NAME PROVIDERNAME ACCOUNT SERVERS ID",
		"Hetzner production Hetzner - 2 A1",
		"Old project Hetzner (plugin off) Example Ltd 0 A2",
		"Provider hetzner: Hetzner, from the plugin Hetzner Cloud servers. Fields: apiToken (secret: CF_API_TOKEN or stdin), projectId (optional).",
	}
	for i := range lines {
		lines[i] = row(lines[i])
	}
	if !slices.Equal(lines, want) {
		t.Errorf("output:\n%s", out)
	}

	// The secret comes from the environment, not from an argument.
	t.Setenv("CF_API_TOKEN", "token-1")
	*calls = nil
	out.Reset()
	if err := a.dispatch(ctx, []string{"server-providers", "add", "Hetzner", "Staging", "--set", "projectId=7654321"}); err != nil {
		t.Fatal(err)
	}
	if got, want := providerChanges(*calls), []string{`POST /server-provider-accounts {"credentials":{"apiToken":"token-1","projectId":"7654321"},"name":"Staging","pluginId":"P5","provider":"hetzner"}`}; !slices.Equal(got, want) {
		t.Errorf("calls: %v", got)
	}
	for _, text := range []string{
		"Added the server provider account Staging (Hetzner): A3.\n",
		"See the locations, server types and images with: cf server-providers catalogue A3\n",
		"Create a server with: cf servers create NAME --account A3 --location ID --type ID --image ID\n",
	} {
		if !strings.Contains(out.String(), text) {
			t.Errorf("no %q in:\n%s", text, out)
		}
	}

	*calls = nil
	out.Reset()
	if err := a.dispatch(ctx, []string{"server-providers", "set", "hetzner production", "--name", "Production", "--credentials"}); err != nil {
		t.Fatal(err)
	}
	// A new token keeps the project ID of the account. --set changes it, and an empty value clears it.
	if got, want := providerChanges(*calls), []string{`PATCH /server-provider-accounts/A1 {"credentials":{"apiToken":"token-1","projectId":"1234567"},"name":"Production"}`}; !slices.Equal(got, want) {
		t.Errorf("calls: %v", got)
	}
	if !strings.Contains(out.String(), "Changed the server provider account Production.") {
		t.Errorf("output:\n%s", out)
	}
	*calls = nil
	for _, args := range [][]string{{"--set", "projectId=7654321"}, {"--set", "projectId="}} {
		if err := a.dispatch(ctx, append([]string{"server-providers", "set", "A1", "--credentials"}, args...)); err != nil {
			t.Fatal(err)
		}
	}
	if got, want := providerChanges(*calls), []string{
		`PATCH /server-provider-accounts/A1 {"credentials":{"apiToken":"token-1","projectId":"7654321"}}`,
		`PATCH /server-provider-accounts/A1 {"credentials":{"apiToken":"token-1","projectId":""}}`,
	}; !slices.Equal(got, want) {
		t.Errorf("calls: %v", got)
	}

	out.Reset()
	if err := a.dispatch(ctx, []string{"server-providers", "remove", "Old project"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Removed the server provider account Old project. The servers at Hetzner did not change.") {
		t.Errorf("output:\n%s", out)
	}
	if err := a.dispatch(ctx, []string{"server-providers", "remove", "A1"}); err == nil || !strings.Contains(err.Error(), "2 servers that the panel made use this account.") {
		t.Errorf("error: %v", err)
	}

	*calls = nil
	for args, want := range map[string]string{
		"server-providers add hetzner X --set apiToken=secret": "apiToken is a secret. Give it in CF_API_TOKEN",
		"server-providers add hetzner X --set colour=blue":     `Hetzner has no field "colour"`,
		"server-providers add vultr X":                         "there is no server provider vultr",
		"server-providers add hetzner":                         "give a provider and a name",
		"server-providers set A1":                              "give --name, --set or --credentials",
		"server-providers set A2 --credentials":                "the plugin of this server provider account is off",
		"server-providers set Mars --name X":                   "there is no server provider account Mars",
		"server-providers move A1":                             "unknown command server-providers move",
	} {
		if err := a.dispatch(ctx, strings.Fields(args)); err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("%s: error %v, want %q", args, err, want)
		}
	}
	if got := providerChanges(*calls); len(got) != 0 {
		t.Errorf("calls: %v", got)
	}
}

func TestServerProvidersWithNoProvider(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		w.Write([]byte(`{"data":[],"providers":[]}`))
	}))
	defer srv.Close()
	a, out := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"server-providers", "list"}); err != nil {
		t.Fatal(err)
	}
	if out.String() != "There is no server provider. A plugin, for example the Hetzner Cloud servers plugin, gives one.\n" {
		t.Errorf("output:\n%s", out)
	}
}

func TestServerProviderCatalogue(t *testing.T) {
	srv, calls := serverProviderPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"server-providers", "catalogue", "Hetzner production", "--fresh"}); err != nil {
		t.Fatal(err)
	}
	if (*calls)[1] != "GET /server-provider-accounts/A1/catalogue?fresh=1" {
		t.Errorf("calls: %v", *calls)
	}
	var lines []string
	for _, l := range strings.Split(strings.TrimSpace(out.String()), "\n") {
		lines = append(lines, row(l))
	}
	want := []string{
		"Locations:",
		"ID NAME COUNTRY",
		"fsn1 Falkenstein DE",
		"nbg1 Nuremberg DE",
		"hel1 Helsinki FI",
		"",
		"Server types:",
		"ID CPUS MEMORY DISK ARCHITECTURE PRICE LOCATIONS",
		"cx22 2 4 GB 40 GB x86-64 from 3.79 EUR a month fsn1,nbg1,hel1",
		"cax21 4 8 GB 80 GB arm64 6.49 EUR a month fsn1,hel1",
		"cx32 4 8 GB - x86-64 - nbg1",
		"",
		"Images:",
		"ID NAME ARCHITECTURES",
		"debian-13 Debian 13 x86-64,arm64",
		"ubuntu-26.04 Ubuntu 26.04 LTS x86-64",
		"",
		"SSH keys:",
		"ID NAME FINGERPRINT",
		"4711001 Admin laptop b7:2f:4e",
		"4711002 Operations -",
		"",
		"The prices are for the server type. Hetzner can charge more, for example for the IPv4 address.",
	}
	if !slices.Equal(lines, want) {
		t.Errorf("output:\n%s", out)
	}

	// With a location: only the server types there, with the price there.
	*calls = nil
	out.Reset()
	if err := a.dispatch(ctx, []string{"server-providers", "catalogue", "A1", "--location", "hel1"}); err != nil {
		t.Fatal(err)
	}
	if (*calls)[1] != "GET /server-provider-accounts/A1/catalogue" {
		t.Errorf("calls: %v", *calls)
	}
	lines = nil
	for _, l := range strings.Split(strings.TrimSpace(out.String()), "\n") {
		lines = append(lines, row(l))
	}
	if i := slices.Index(lines, "Server types in Helsinki (hel1):"); i < 0 || !slices.Equal(lines[i+1:i+5], []string{
		"ID CPUS MEMORY DISK ARCHITECTURE PRICE",
		"cx22 2 4 GB 40 GB x86-64 4.15 EUR a month",
		"cax21 4 8 GB 80 GB arm64 6.49 EUR a month",
		"",
	}) {
		t.Errorf("output:\n%s", out)
	}
	if err := a.dispatch(ctx, []string{"server-providers", "catalogue", "A1", "--location", "ash"}); err == nil || err.Error() != `Hetzner has no location "ash". Give one of: fsn1, nbg1, hel1` {
		t.Errorf("error: %v", err)
	}
}

func TestCreateServerAtProvider(t *testing.T) {
	srv, calls := serverProviderPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	err := a.dispatch(ctx, []string{"servers", "create", "web-06", "--account", "Hetzner production", "--location", "fsn1", "--type", "cax21",
		"--image", "debian-13", "--roles", "web,database", "--group", "Europe", "--ssh-key", "Admin laptop", "--ssh-key", "4711002", "--ssh-key", "4711001"})
	if err != nil {
		t.Fatal(err)
	}
	// The catalogue comes before the request that creates the server, so the panel has it.
	want := []string{
		"GET /server-provider-accounts",
		"GET /server-provider-accounts/A1/catalogue",
		"GET /server-groups",
		`POST /provider-servers {"accountId":"A1","image":"debian-13","location":"fsn1","name":"web-06","roles":["web","database"],"serverGroupId":"G1","serverType":"cax21","sshKeys":["4711001","4711002"]}`,
	}
	if !slices.Equal(*calls, want) {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}
	if want := "Hetzner makes the server web-06. It installs Cloudfactory and joins the panel. See the state with: cf servers creating\n" +
		"Hetzner charges for the server from now, also when it does not join.\n" +
		"Warning: The plugin of Hetzner did not answer. The panel asks Hetzner for the server again in one minute.\n"; out.String() != want {
		t.Errorf("output:\n%s", out)
	}

	// The default roles, and no group and no key.
	*calls = nil
	if err := a.dispatch(ctx, []string{"servers", "create", "web-06", "--account", "A1", "--location", "nbg1", "--type", "cx32", "--image", "ubuntu-26.04"}); err != nil {
		t.Fatal(err)
	}
	if got := providerChanges(*calls); len(got) != 1 || got[0] != `POST /provider-servers {"accountId":"A1","image":"ubuntu-26.04","location":"nbg1","name":"web-06","roles":["web"],"serverType":"cx32"}` {
		t.Errorf("calls: %v", got)
	}
}

func TestCreateServerAtProviderRefusesChoicesBeforeThePost(t *testing.T) {
	srv, calls := serverProviderPanel(t)
	defer srv.Close()
	a, _ := testApp(srv)
	ctx := context.Background()

	base := "servers create web-06 --account A1 "
	for args, want := range map[string]string{
		base + "--location ash --type cx22 --image debian-13":                         `Hetzner has no location "ash". Give one of: fsn1, nbg1, hel1`,
		base + "--location nbg1 --type cx52 --image debian-13":                        `Hetzner has no server type "cx52" in Nuremberg. Give one of: cx22, cx32`,
		base + "--location nbg1 --type cax21 --image debian-13":                       `Hetzner has no server type "cax21" in Nuremberg. Give one of: cx22, cx32`,
		base + "--location fsn1 --type cax21 --image ubuntu-26.04":                    `Hetzner has no image "ubuntu-26.04" for the server type cax21 (arm64). Give one of: debian-13`,
		base + "--location fsn1 --type cx22 --image debian-12":                        `Hetzner has no image "debian-12" for the server type cx22 (x86-64). Give one of: debian-13, ubuntu-26.04`,
		base + "--location fsn1 --type cx22 --image debian-13 --ssh-key Laptop":       `Hetzner has no SSH key "Laptop". Give the ID or the name of one of: 4711001 (Admin laptop), 4711002 (Operations)`,
		base + "--location fsn1 --type cx22 --image debian-13 --group Mars":           "there is no server group Mars",
		base + "--location fsn1 --type cx22":                                          "give --account, --location, --type and --image",
		"servers create --account A1 --location fsn1 --type cx22 --image debian-13":   "give a name for the new server",
		"servers create web-06 --account Other --location fsn1 --type cx22 --image x": "there is no server provider account Other",
	} {
		if err := a.dispatch(ctx, strings.Fields(args)); err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("%s:\nerror %v\nwant  %q", args, err, want)
		}
	}
	if got := providerChanges(*calls); len(got) != 0 {
		t.Errorf("calls: %v", got)
	}
}

func TestCreateServerAtProviderWaitsForTheJoin(t *testing.T) {
	srv, _ := serverProviderPanel(t)
	defer srv.Close()
	a, out := testApp(srv)

	if err := a.dispatch(context.Background(), []string{"servers", "create", "web-06", "--account", "A1", "--location", "nbg1", "--type", "cx22", "--image", "debian-13", "--wait"}); err != nil {
		t.Fatal(err)
	}
	want := "Hetzner makes the server web-06. It installs Cloudfactory and joins the panel. See the state with: cf servers creating\n" +
		"Hetzner charges for the server from now, also when it does not join.\n" +
		"Warning: The plugin of Hetzner did not answer. The panel asks Hetzner for the server again in one minute.\n" +
		"Hetzner makes the server. The plugin of Hetzner did not answer. The panel asks Hetzner for the server again in one minute.\n" +
		"The server starts.\n" +
		"The server installs Cloudfactory.\n" +
		"web-06 joined the panel.\n"
	if out.String() != want {
		t.Errorf("output:\n%s", out)
	}
}

func TestWaitForJoinStopsWhenTheServerFails(t *testing.T) {
	srv := httptest.NewServer(http.NotFoundHandler())
	defer srv.Close()
	a, out := testApp(srv)
	row := map[string]any{"id": "R5", "name": "web-5", "providerName": "Hetzner", "state": "failed", "error": "The server did not join the panel in 60 minutes.",
		"consoleUrl": "https://console.hetzner.com/projects/1234567/servers/61822519/overview"}
	err := a.waitForJoin(context.Background(), row)
	if err == nil || err.Error() != "web-5 did not join the panel. The server did not join the panel in 60 minutes." {
		t.Errorf("error: %v", err)
	}
	if out.String() != "Open the console of Hetzner: https://console.hetzner.com/projects/1234567/servers/61822519/overview\n" {
		t.Errorf("output:\n%s", out)
	}
}

func TestServersCreating(t *testing.T) {
	srv, _ := serverProviderPanel(t)
	defer srv.Close()
	a, out := testApp(srv)

	if err := a.dispatch(context.Background(), []string{"servers", "creating"}); err != nil {
		t.Fatal(err)
	}
	var lines []string
	for _, l := range strings.Split(strings.TrimSpace(out.String()), "\n") {
		lines = append(lines, row(l))
	}
	want := []string{
		"NAME PROVIDERNAME LOCATIONNAME SERVERTYPENAME STATE ERROR CONSOLEURL ID",
		"web-4 Hetzner Nuremberg CX22 creating - https://console.hetzner.com/projects/1234567/servers/61822743/overview R4",
		"web-5 Hetzner Nuremberg CX22 did not join The server did not join the panel in 60 minutes. https://console.hetzner.com/projects/1234567/servers/61822519/overview R5",
		"web-7 Hetzner Nuremberg CX22 creating - - R7",
		"web-06 Hetzner Nuremberg CX22 creating - - R6",
		"A server that did not join still runs at its provider, and the provider charges for it. Delete it with: cf servers cancel NAME",
	}
	if !slices.Equal(lines, want) {
		t.Errorf("output:\n%s", out)
	}
}

func TestServersCancel(t *testing.T) {
	srv, calls := serverProviderPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"servers", "cancel", "web-5"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(ctx, []string{"servers", "cancel", "R4", "--keep-at-provider"}); err != nil {
		t.Fatal(err)
	}
	if got, want := providerChanges(*calls), []string{"DELETE /provider-servers/R5?atProvider=1", "DELETE /provider-servers/R4"}; !slices.Equal(got, want) {
		t.Errorf("calls: %v", got)
	}
	if want := "Deleted the server web-5 at Hetzner, and removed it from the panel.\n" +
		"Removed web-4 from the panel. The server continues to run at Hetzner.\n"; out.String() != want {
		t.Errorf("output:\n%s", out)
	}

	*calls = nil
	for args, want := range map[string]string{
		"servers cancel web-2": "web-2 joined the panel. Remove it with: cf servers remove web-2 --at-provider",
		"servers cancel web-9": "there is no new server web-9 at a provider",
		"servers cancel web-7": "the plugin of the account Hetzner production is off, so the panel cannot delete web-7 at Hetzner. Turn the plugin on, or give --keep-at-provider",
		"servers cancel":       "give the new server",
	} {
		if err := a.dispatch(ctx, strings.Fields(args)); err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("%s: error %v, want %q", args, err, want)
		}
	}
	if got := providerChanges(*calls); len(got) != 0 {
		t.Errorf("calls: %v", got)
	}
}

func TestServersRemoveAtProvider(t *testing.T) {
	srv, calls := serverProviderPanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"servers", "remove", "web-2", "--at-provider"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(ctx, []string{"servers", "remove", "web-2"}); err != nil {
		t.Fatal(err)
	}
	if got, want := providerChanges(*calls), []string{"DELETE /servers/S2?atProvider=1", "DELETE /servers/S2"}; !slices.Equal(got, want) {
		t.Errorf("calls: %v", got)
	}
	if !strings.HasPrefix(out.String(), "Deleted the server web-2 at its provider, and removed it from the panel.\n"+
		"The server web-2 is removed from the panel. The panel did not change the server itself.\n") {
		t.Errorf("output:\n%s", out)
	}
}
