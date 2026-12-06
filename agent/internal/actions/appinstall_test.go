package actions

import (
	"archive/tar"
	"archive/zip"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/packs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The tests of the install of an app from an app pack (appinstall.go).

const (
	adminPassword = "Abcdefghijkl0123456789Zz"
	dbPassword    = "Pw0123456789abcdefXY"
)

var (
	appSecret = strings.Repeat("a1", 32)
	jwtSecret = strings.Repeat("b2", 32)
)

// appInstallSteps are the steps that the panel shows for InstallApp.
var appInstallSteps = []string{"Check the website", "Download the archives", "Unpack the archives", "Build the app", "Start the app",
	"Check the app", "Set up the app", "Check the app", "Clean up"}

// joomlaTarGz is the first archive of the test app: a tar archive with gzip.
func joomlaTarGz(t *testing.T) []byte {
	t.Helper()
	var b bytes.Buffer
	zw := gzip.NewWriter(&b)
	tw := tar.NewWriter(zw)
	for _, h := range []*tar.Header{{Name: "joomla/", Typeflag: tar.TypeDir, Mode: 0o755}, {Name: "joomla/index.php", Typeflag: tar.TypeReg, Mode: 0o644, Size: 5}} {
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
	}
	if _, err := tw.Write([]byte("<?php")); err != nil {
		t.Fatal(err)
	}
	if err := errors.Join(tw.Close(), zw.Close()); err != nil {
		t.Fatal(err)
	}
	return b.Bytes()
}

// joomlaZip is the second archive of the test app.
func joomlaZip(t *testing.T) []byte {
	t.Helper()
	var b bytes.Buffer
	zw := zip.NewWriter(&b)
	w, err := zw.Create("joomla/cli/install.php")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := w.Write([]byte("<?php // install")); err != nil {
		t.Fatal(err)
	}
	if err := zw.Close(); err != nil {
		t.Fatal(err)
	}
	return b.Bytes()
}

func sha256Hex(b []byte) string {
	h := sha256.Sum256(b)
	return hex.EncodeToString(h[:])
}

// archiveOf gives an archive of the manifest at a path of the test server.
func archiveOf(path string, content []byte) map[string]string {
	return map[string]string{"url": "https://example.com" + path, "sha256": sha256Hex(content), "strip": "1"}
}

// appPackOf gives the manifest of the test app pack "joomla" for a runtime.
func appPackOf(t *testing.T, runtime string, archives ...map[string]string) []byte {
	t.Helper()
	if archives == nil {
		archives = []map[string]string{}
	}
	app := map[string]any{
		"contract": "cf-app/1",
		"version":  "6.2.1",
		"databases": []any{
			map[string]any{"engine": "mariadb", "environment": map[string]string{"JOOMLA_DB_HOST": "{database.host}"}},
			map[string]any{"engine": "none"},
		},
		"fields":         []string{"title", "adminUser", "adminEmail", "locale", "timezone"},
		"secrets":        []string{"jwt"},
		"archives":       archives,
		"build":          []string{"composer install --no-dev"},
		"setup":          []string{`php cli/install.php --admin-password="$CF_ADMIN_PASSWORD"`},
		"environment":    map[string]string{"JOOMLA_URL": "{url}"},
		"adminPath":      "/administrator/",
		"health":         "/health.php",
		"healthContains": "ok",
		"startTimeout":   "30",
	}
	if runtime == "node" {
		app["runtimes"] = []any{map[string]any{"runtime": "node", "versions": []string{"24"}}}
		app["start"] = "exec node server.js"
	} else {
		app["runtimes"] = []any{map[string]any{"runtime": runtime, "versions": []string{"8.4"}}}
	}
	raw, err := json.Marshal(map[string]any{"contract": "cf-pack/3", "kind": "app", "slug": "joomla", "name": "Joomla", "version": "1.0.0",
		"publisher": "Test Packs", "description": "The app of the tests.", "app": app})
	if err != nil {
		t.Fatal(err)
	}
	return raw
}

// useAppPack gives the agent the pack, as SetPacks does, and gives the hash of its manifest.
func useAppPack(t *testing.T, d *Deps, raw []byte) string {
	t.Helper()
	m, err := packs.Parse(raw)
	if err != nil {
		t.Fatal(err)
	}
	d.packsMu.Lock()
	d.packs = []packs.Pack{{Manifest: m, Raw: raw}}
	d.packsMu.Unlock()
	return sha256Hex(raw)
}

// appServer starts a test HTTPS server for the archives. The client of the agent connects to
// it for each host name. The certificate of the server is for example.com.
func appServer(t *testing.T, d *Deps, handler http.HandlerFunc) {
	t.Helper()
	srv := httptest.NewTLSServer(handler)
	t.Cleanup(srv.Close)
	client := srv.Client()
	tr := client.Transport.(*http.Transport).Clone()
	address := srv.Listener.Addr().String()
	tr.DialContext = func(ctx context.Context, network, _ string) (net.Conn, error) {
		return (&net.Dialer{}).DialContext(ctx, network, address)
	}
	client.Transport = tr
	d.AppHTTP = client
}

// serveFiles answers each path of files with its content.
func serveFiles(files map[string][]byte) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		if b, ok := files[r.URL.Path]; ok {
			_, _ = w.Write(b)
			return
		}
		http.NotFound(w, r)
	}
}

func appValues() *agentv1.AppValues {
	return &agentv1.AppValues{Title: "My \"best\" site", Locale: "en_GB", Timezone: "Europe/London", AdminUser: "olu", AdminEmail: "olu@example.com",
		AdminPassword: adminPassword, Secret: appSecret, Secrets: map[string]string{"jwt": jwtSecret},
		DatabaseHost: "mariadb.internal", DatabasePort: 3306, DatabaseName: "acme_x7k2_app", DatabaseUser: "acme_x7k2_app", DatabasePassword: dbPassword}
}

func appRequest(sum string) *agentv1.InstallAppRequest {
	return &agentv1.InstallAppRequest{JobId: jobID2, WebsiteId: websiteID, Pack: "joomla", ManifestSha256: sum, Engine: "mariadb", Values: appValues(), Domain: "acme.example"}
}

// unpackStart is the start of the command that unpacks an archive.
func unpackStart(d *Deps) string {
	w := website(siteImage)
	var props strings.Builder
	for _, p := range quadlet.LimitProperties(d.unit(w, 0, "").Limits) {
		props.WriteString("-p " + p + " ")
	}
	return buildStart + "-p RuntimeMaxSec=1200 -p KillMode=control-group -p TimeoutStopSec=15 " + props.String() + "-- /usr/local/bin/cf-agent app-unpack "
}

// setupStart is the start of the command that runs a setup command in the container.
const setupStart = asSite + "env XDG_RUNTIME_DIR=/run/user/20001 sh -c { timeout"

// appSite gives a PHP website with an app pack of two archives on a test server.
func appSite(t *testing.T) (*Deps, *execx.Fake, *fakeEdge, string) {
	t.Helper()
	d, f, edge := withSite(t)
	tgz, zp := joomlaTarGz(t), joomlaZip(t)
	appServer(t, d, serveFiles(map[string][]byte{"/joomla.tar.gz": tgz, "/joomla.zip": zp}))
	sum := useAppPack(t, d, appPackOf(t, "frankenphp", archiveOf("/joomla.tar.gz", tgz), archiveOf("/joomla.zip", zp)))
	d.AppHealth = func(context.Context, int, string, string) (int, []byte, error) { return 200, []byte("status: ok"), nil }
	f.Rules = append(f.Rules,
		execx.Rule{Prefix: asSite + "sh -c " + appEmptyScript, Output: "empty\n"},
		execx.Rule{Prefix: unpackStart(d), Output: `{"entries":3,"bytes":10}` + "\n"},
		execx.Rule{Prefix: setupStart, Output: "Joomla is installed.\ncf-exit:0\n"},
	)
	return d, f, edge, sum
}

// inputOf gives the standard input of the first command with the prefix and the text.
func inputOf(f *execx.Fake, prefix, text string) string {
	for i, c := range f.Calls {
		if strings.HasPrefix(c, prefix) && strings.Contains(c, text) {
			return f.Inputs[i]
		}
	}
	return ""
}

func TestInstallAppInstallsAPHPApp(t *testing.T) {
	d, f, edge, sum := appSite(t)
	// A PHP app gets one health check, after the setup.
	checks := 0
	d.AppHealth = func(context.Context, int, string, string) (int, []byte, error) {
		if !f.Called(setupStart) {
			t.Error("the agent checked the PHP app before the setup")
		}
		checks++
		return 200, []byte("status: ok"), nil
	}
	job, err := d.InstallApp(appRequest(sum))
	if err != nil {
		t.Fatal(err)
	}
	if !slices.Equal(stepNames(job), appInstallSteps) || !job.Long || job.Key != websiteID {
		t.Fatalf("job = %v, long %v, key %s", stepNames(job), job.Long, job.Key)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	if got, _ := json.Marshal(job.Result()); string(got) != `{"app":{"version":"6.2.1"}}` {
		t.Errorf("result = %s", got)
	}
	if checks != 1 {
		t.Errorf("the agent checked the app %d times, want 1", checks)
	}
	user, app, home := "acme_x7k2", d.Host.AppDir("acme_x7k2"), d.Host.Home("acme_x7k2")

	// The archives go to the unpack, in their order, with the limits that the earlier
	// archives left.
	var unpacks []string
	for i, c := range f.Calls {
		if strings.HasPrefix(c, unpackStart(d)) {
			unpacks = append(unpacks, strings.TrimPrefix(c, unpackStart(d)))
			if want := [][]byte{joomlaTarGz(t)[:2], []byte("PK")}[len(unpacks)-1]; !strings.HasPrefix(f.Inputs[i], string(want)) {
				t.Errorf("unpack %d got the wrong archive", len(unpacks))
			}
		}
	}
	tmp := home + "/.cf-app/unpack"
	if want := []string{app + " . 1 4294967296 200000 " + tmp, app + " . 1 4294967286 199997 " + tmp}; !slices.Equal(unpacks, want) {
		t.Errorf("unpacks = %q, want %q", unpacks, want)
	}

	// The build command runs in a build container with the variables, but not the password
	// of the administrator.
	var build string
	for _, c := range f.Calls {
		if strings.HasPrefix(c, buildStart) && strings.Contains(c, " -- podman ") {
			build = c
		}
	}
	for _, want := range []string{"--workdir=/app", "--env-file=" + home + "/.cf-app/build.env", siteImage + " sh -c set -e\nexec 2>&1\ncomposer install --no-dev sh"} {
		if !strings.Contains(build, want) {
			t.Errorf("the build command has no %q:\n%s", want, build)
		}
	}
	buildEnv := inputOf(f, asSite+"sh -c umask 077", "build.env")
	for _, want := range []string{
		"CF_APP_DIR=/app\n", "CF_APP_URL=https://acme.example\n", "CF_APP_DOMAIN=acme.example\n", "CF_APP_DOMAINS=acme.example\n", "CF_APP_TITLE=My \"best\" site\n",
		"CF_APP_SECRET=" + appSecret + "\n", "CF_APP_SECRET_JWT=" + jwtSecret + "\n", "CF_ADMIN_USER=olu\n", "CF_ADMIN_EMAIL=olu@example.com\n",
		"CF_APP_LOCALE=en_GB\n", "CF_APP_TIMEZONE=Europe/London\n", "CF_DB_ENGINE=mariadb\n", "CF_DB_HOST=mariadb.internal\n", "CF_DB_PORT=3306\n",
		"CF_DB_NAME=acme_x7k2_app\n", "CF_DB_USER=acme_x7k2_app\n", "CF_DB_PASSWORD=" + dbPassword + "\n",
	} {
		if !strings.Contains(buildEnv, want) {
			t.Errorf("the variables of the build have no %q:\n%s", want, buildEnv)
		}
	}
	if strings.Contains(buildEnv, adminPassword) {
		t.Error("the build commands get the password of the administrator")
	}

	// The setup command runs in the container of the website with the password.
	// A PHP image has no start script, so the command line ends with the file of the variables.
	setup, _ := called(f, setupStart)
	if !strings.HasSuffix(setup, "cf-acme_x7k2 "+strconv.Itoa(4*appOutputMax)+` php cli/install.php --admin-password="$CF_ADMIN_PASSWORD" `+home+"/.cf-app/setup.env") {
		t.Errorf("setup = %s", setup)
	}
	if setupEnv := inputOf(f, asSite+"sh -c umask 077", "setup.env"); !strings.Contains(setupEnv, "CF_ADMIN_PASSWORD="+adminPassword+"\n") || !strings.Contains(setupEnv, "HOME=/tmp\n") ||
		!strings.Contains(setupEnv, "CF_APP_DIR=/app\n") {
		t.Errorf("the variables of the setup:\n%s", setupEnv)
	}

	// No secret is on a command line of the host.
	for _, c := range f.Calls {
		for _, secret := range []string{adminPassword, dbPassword, appSecret, jwtSecret} {
			if strings.Contains(c, secret) {
				t.Errorf("a secret is on a command line: %s", c)
			}
		}
	}

	// The agent removes the files of the install, and the website runs.
	if !f.Called(asSite + "rm -rf -- " + home + "/.cf-app") {
		t.Error("the agent did not remove the files of the variables")
	}
	for _, p := range []string{d.appProgressFile(websiteID), d.appArchives(websiteID)} {
		if _, err := os.Stat(p); err == nil {
			t.Errorf("%s stays", p)
		}
	}
	if site, _ := d.State.Get(websiteID); site.Stopped || edge.sites[websiteID].Stopped {
		t.Errorf("the website stopped: %+v", site)
	}
	if f.Called("systemctl --user --machine=" + user + "@ stop") {
		t.Error("the agent stopped the website")
	}
}

func TestInstallAppStartsANodeApp(t *testing.T) {
	d, f, edge := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: nodeWebsite()})); err != nil {
		t.Fatal(err)
	}
	tgz := joomlaTarGz(t)
	appServer(t, d, serveFiles(map[string][]byte{"/app.tar.gz": tgz}))
	sum := useAppPack(t, d, appPackOf(t, "node", archiveOf("/app.tar.gz", tgz)))
	var checks []int
	d.AppHealth = func(_ context.Context, port int, host, path string) (int, []byte, error) {
		if host != "acme.example" || path != "/health.php" {
			t.Errorf("health check of %s%s", host, path)
		}
		checks = append(checks, port)
		return 200, []byte("ok"), nil
	}
	f.Rules = append(f.Rules,
		execx.Rule{Prefix: asSite + "sh -c " + appEmptyScript, Output: "empty\n"},
		execx.Rule{Prefix: buildStart, Input: "\x1f\x8b", Output: `{"entries":2,"bytes":5}`},
		execx.Rule{Prefix: setupStart, Output: "cf-exit:0\n"},
	)
	if err := run(t)(d.InstallApp(appRequest(sum))); err != nil {
		t.Fatal(err)
	}
	site, _ := d.State.Get(websiteID)
	if !slices.Equal(site.Website.GetCommand(), []string{"sh", "-c", "exec node server.js"}) || site.Suffix != "-b" {
		t.Errorf("site = %+v, command %q", site, site.Website.GetCommand())
	}
	if edge.sites[websiteID].Port != site.Port || !slices.Equal(checks, []int{site.Port, site.Port}) {
		t.Errorf("edge port %d, checks %v, site port %d", edge.sites[websiteID].Port, checks, site.Port)
	}
	// The build container of a Node.js website gets the variables of the website too.
	if env := inputOf(f, asSite+"sh -c umask 077", "build.env"); !strings.Contains(env, "NODE_ENV=production\n") || !strings.Contains(env, "CF_APP_TITLE=") {
		t.Errorf("the variables of the build:\n%s", env)
	}
	// The setup command runs through the start script of the image, so it has the PATH of the
	// start command.
	if setup, _ := called(f, setupStart); !strings.HasSuffix(setup, "/.cf-app/setup.env /usr/local/bin/cf-app") {
		t.Errorf("setup = %s", setup)
	}
}

func TestInstallAppRefusesBadRequests(t *testing.T) {
	d, _, _, sum := appSite(t)
	for name, c := range map[string]struct {
		change func(r *agentv1.InstallAppRequest)
		want   string
	}{
		"job":            {func(r *agentv1.InstallAppRequest) { r.JobId = "x" }, "ID"},
		"no domain":      {func(r *agentv1.InstallAppRequest) { r.Domain = "" }, `the domain "" is not valid`},
		"domain":         {func(r *agentv1.InstallAppRequest) { r.Domain = "https://acme.example" }, "is not valid"},
		"website":        {func(r *agentv1.InstallAppRequest) { r.WebsiteId = jobID }, ErrUnknownWebsite.Error()},
		"pack":           {func(r *agentv1.InstallAppRequest) { r.Pack = "drupal" }, "does not have the pack drupal"},
		"hash":           {func(r *agentv1.InstallAppRequest) { r.ManifestSha256 = strings.Repeat("0", 64) }, "is a different version; send the packs again"},
		"engine":         {func(r *agentv1.InstallAppRequest) { r.Engine = "postgresql" }, `cannot use the database engine "postgresql"`},
		"missing field":  {func(r *agentv1.InstallAppRequest) { r.Values.Locale = "" }, "the value of the field locale is missing"},
		"title":          {func(r *agentv1.InstallAppRequest) { r.Values.Title = "evil\u202etxt" }, "U+202E"},
		"title start":    {func(r *agentv1.InstallAppRequest) { r.Values.Title = "-rf" }, "title of an app"},
		"admin user":     {func(r *agentv1.InstallAppRequest) { r.Values.AdminUser = "Admin" }, "user name"},
		"mail case":      {func(r *agentv1.InstallAppRequest) { r.Values.AdminEmail = "Olu@example.com" }, "lower case"},
		"weak password":  {func(r *agentv1.InstallAppRequest) { r.Values.AdminPassword = strings.Repeat("a", 24) }, "password of the administrator"},
		"secret":         {func(r *agentv1.InstallAppRequest) { r.Values.Secret = strings.ToUpper(appSecret) }, "the secret must have"},
		"named secrets":  {func(r *agentv1.InstallAppRequest) { r.Values.Secrets = map[string]string{"other": jwtSecret} }, "the secret jwt must have"},
		"extra secret":   {func(r *agentv1.InstallAppRequest) { r.Values.Secrets["other"] = jwtSecret }, "2 named secrets; the app has 1"},
		"foreign db":     {func(r *agentv1.InstallAppRequest) { r.Values.DatabaseName = "other_user_app" }, "does not start with"},
		"db port":        {func(r *agentv1.InstallAppRequest) { r.Values.DatabasePort = 70000 }, "port 70000"},
		"db host":        {func(r *agentv1.InstallAppRequest) { r.Values.DatabaseHost = "10.0.0.1" }, "host name of the database server"},
		"db password":    {func(r *agentv1.InstallAppRequest) { r.Values.DatabasePassword = "short" }, "password of the database user"},
		"none with a db": {func(r *agentv1.InstallAppRequest) { r.Engine = "none" }, "no database values"},
	} {
		req := appRequest(sum)
		c.change(req)
		if _, err := d.InstallApp(req); err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%s: err = %v, want %q", name, err, c.want)
		}
	}

	// The runtime of the website is a runtime of the app.
	sum = useAppPack(t, d, appPackOf(t, "apache-php-fpm"))
	if _, err := d.InstallApp(appRequest(sum)); err == nil || err.Error() != "the app of the pack joomla cannot use the runtime frankenphp of the website" {
		t.Errorf("err = %v", err)
	}

	// A field that the app does not ask for is empty. With no administrator, the password is
	// empty.
	var m map[string]any
	_ = json.Unmarshal(appPackOf(t, "frankenphp"), &m)
	m["app"].(map[string]any)["fields"] = []string{"title"}
	m["app"].(map[string]any)["setup"] = []string{}
	raw, _ := json.Marshal(m)
	sum = useAppPack(t, d, raw)
	if _, err := d.InstallApp(appRequest(sum)); err == nil || !strings.Contains(err.Error(), "does not ask for the field adminUser") ||
		!strings.Contains(err.Error(), "does not ask for the field timezone") || !strings.Contains(err.Error(), "the password must be empty") {
		t.Errorf("err = %v", err)
	}
}

// With the engine "none", the job has no database values, and the commands get empty CF_DB_
// variables.
func TestInstallAppWithNoDatabase(t *testing.T) {
	d, f, _, sum := appSite(t)
	req := appRequest(sum)
	req.Engine = "none"
	req.Values.DatabaseHost, req.Values.DatabasePort, req.Values.DatabaseName, req.Values.DatabaseUser, req.Values.DatabasePassword = "", 0, "", "", ""
	if err := run(t)(d.InstallApp(req)); err != nil {
		t.Fatal(err)
	}
	env := inputOf(f, asSite+"sh -c umask 077", "build.env")
	for _, want := range []string{"CF_DB_ENGINE=none\n", "CF_DB_HOST=\n", "CF_DB_PORT=\n", "CF_DB_PASSWORD=\n"} {
		if !strings.Contains(env, want) {
			t.Errorf("the variables have no %q:\n%s", want, env)
		}
	}
}

func TestInstallAppStopsTheWebsiteWhenAHashIsWrong(t *testing.T) {
	d, f, edge, _ := appSite(t)
	tgz := joomlaTarGz(t)
	bad := archiveOf("/joomla.tar.gz", tgz)
	bad["sha256"] = sha256Hex([]byte("a different file"))
	sum := useAppPack(t, d, appPackOf(t, "frankenphp", bad))
	before := edge.sites[websiteID]
	err := run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != "the archive 1 has a different SHA-256 hash" {
		t.Fatalf("err = %v", err)
	}
	if f.Called(unpackStart(d)) {
		t.Error("the agent unpacked the archive")
	}
	// OnFailure stops the container, keeps the maintenance page and removes the files.
	if !f.Called("systemctl --user --machine=acme_x7k2@ stop cf-acme_x7k2.service") {
		t.Errorf("the container did not stop: %v", f.Calls)
	}
	if site, _ := d.State.Get(websiteID); !site.Stopped {
		t.Error("the state does not know that the website is stopped")
	}
	if after := edge.sites[websiteID]; after.Stopped || after.Port != before.Port {
		t.Errorf("the edge route changed: %+v", after)
	}
	for _, p := range []string{d.appProgressFile(websiteID), d.appArchives(websiteID)} {
		if _, err := os.Stat(p); err == nil {
			t.Errorf("%s stays", p)
		}
	}
	if !f.Called(asSite + "rm -rf -- " + d.Host.Home("acme_x7k2") + "/.cf-app") {
		t.Error("the agent did not remove the files of the variables")
	}
}

func TestInstallAppGivesOnlyTheStatusOfAFailedDownload(t *testing.T) {
	d, _, _, _ := appSite(t)
	appServer(t, d, func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/moved":
			http.Redirect(w, r, "https://downloads.example.com/joomla.tar.gz?token=s3cret", http.StatusFound)
		default:
			http.Error(w, "the secret body of the server", http.StatusForbidden)
		}
	})
	sum := useAppPack(t, d, appPackOf(t, "frankenphp", archiveOf("/moved", []byte("x"))))
	err := run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != "could not download the archive 1: the server answered with the status 403" {
		t.Fatalf("err = %v", err)
	}
	if _, err := os.Stat(filepath.Join(d.appArchives(websiteID), "1.part")); err == nil {
		t.Error("the part of the download stays")
	}
}

func TestInstallAppRefusesARedirectToAPrivateAddress(t *testing.T) {
	d, _, _, _ := appSite(t)
	hops := 0
	appServer(t, d, func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/private":
			http.Redirect(w, r, "https://10.0.0.1/joomla.tar.gz", http.StatusFound)
		case "/http":
			http.Redirect(w, r, "http://example.com/joomla.tar.gz", http.StatusFound)
		case "/loop":
			hops++
			http.Redirect(w, r, "/loop", http.StatusFound)
		}
	})
	for path, want := range map[string]string{
		"/private": "could not download the archive 1: a redirect goes to an address that is not a valid HTTPS address of an archive",
		"/http":    "could not download the archive 1: a redirect goes to an address that is not a valid HTTPS address of an archive",
		"/loop":    "could not download the archive 1: the server sent more than 5 redirects",
	} {
		sum := useAppPack(t, d, appPackOf(t, "frankenphp", archiveOf(path, []byte("x"))))
		if err := run(t)(d.InstallApp(appRequest(sum))); err == nil || err.Error() != want {
			t.Errorf("%s: err = %v", path, err)
		}
		// The website stopped after the failure. A new try needs a website that runs.
		site, _ := d.State.Get(websiteID)
		site.Stopped = false
		if err := d.State.Put(site); err != nil {
			t.Fatal(err)
		}
	}
	if hops != 6 {
		t.Errorf("the client followed %d redirects of the loop, want 5 and the first request", hops)
	}

	// With no test client, the agent connects only to public addresses.
	d.AppHTTP = nil
	tr := d.appClient().Transport.(*http.Transport)
	if tr.Proxy != nil {
		t.Error("the client uses a proxy")
	}
	for _, address := range []string{"127.0.0.1:443", "10.0.0.1:443", "169.254.77.1:443", "100.64.0.1:443"} {
		if _, err := tr.DialContext(context.Background(), "tcp", address); err == nil || !strings.Contains(err.Error(), "is not a public address") {
			t.Errorf("%s: err = %v", address, err)
		}
	}
	if got := appDownloadError(1, errors.New("dial tcp 10.0.0.1:443: the address 10.0.0.1 is not a public address")); got.Error() != "could not download the archive 1: the server is not at a public address" {
		t.Errorf("err = %v", got)
	}
}

func TestInstallAppStopsASlowDownload(t *testing.T) {
	d, _, _, _ := appSite(t)
	defer func(old time.Duration) { appSlowWindow = old }(appSlowWindow)
	appSlowWindow = 100 * time.Millisecond
	appServer(t, d, func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Length", "100000")
		_, _ = w.Write([]byte("slow"))
		w.(http.Flusher).Flush()
		select {
		case <-r.Context().Done():
		case <-time.After(5 * time.Second):
		}
	})
	sum := useAppPack(t, d, appPackOf(t, "frankenphp", archiveOf("/slow", []byte("x"))))
	err := run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != "could not download the archive 1: less than 64 KiB arrived in 60 seconds" {
		t.Fatalf("err = %v", err)
	}
}

// When the agent stops during a build command, the job runs again after the restart. It
// continues after the archives, but it does not run the command again.
func TestInstallAppDoesNotRunABuildCommandTwice(t *testing.T) {
	d, f, _, sum := appSite(t)
	builds := 0
	f.Rules = append([]execx.Rule{{Prefix: buildStart, Input: "", Do: func() error {
		builds++
		return jobs.ErrInterrupted
	}}}, f.Rules...)
	// The rule of the build is first, so the unpacks need their own rule before it.
	f.Rules = append([]execx.Rule{{Prefix: unpackStart(d), Output: `{"entries":3,"bytes":10}`}}, f.Rules...)
	job, err := d.InstallApp(appRequest(sum))
	if err != nil {
		t.Fatal(err)
	}
	// The agent stops in the build step: the runner does not run OnFailure.
	for _, s := range job.Steps[:4] {
		if err := s.Do(context.Background()); err != nil {
			if s.Name != "Build the app" {
				t.Fatalf("%s: %v", s.Name, err)
			}
			break
		}
	}
	unpacks := 0
	for _, c := range f.Calls {
		if strings.HasPrefix(c, unpackStart(d)) {
			unpacks++
		}
	}
	err = run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != "the agent stopped during the build command 1; remove the website and install the app again" {
		t.Fatalf("err = %v", err)
	}
	again := 0
	for _, c := range f.Calls {
		if strings.HasPrefix(c, unpackStart(d)) {
			again++
		}
	}
	if builds != 1 || again != unpacks || unpacks != 2 {
		t.Errorf("builds %d, unpacks %d then %d", builds, unpacks, again)
	}
}

// A different job of the same website starts with no progress. A progress file of the same
// job keeps the start time, so the install cannot take more than 120 minutes.
func TestInstallAppHasATimeLimitFromItsStart(t *testing.T) {
	d, f, _, sum := appSite(t)
	if err := os.MkdirAll(d.appsDir(), 0o700); err != nil {
		t.Fatal(err)
	}
	old, _ := json.Marshal(appProgress{JobID: jobID2, Started: time.Now().Add(-3 * time.Hour)})
	if err := os.WriteFile(d.appProgressFile(websiteID), old, 0o600); err != nil {
		t.Fatal(err)
	}
	err := run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != "the install of the app took more than "+strconv.Itoa(validate.MaxAppInstallMinutes)+" minutes" {
		t.Fatalf("err = %v", err)
	}
	if f.Called(unpackStart(d)) {
		t.Error("the agent unpacked an archive after the time limit")
	}

	other, _ := json.Marshal(appProgress{JobID: jobID, Started: time.Now().Add(-3 * time.Hour), Downloaded: 2, Unpacked: 2})
	if err := os.WriteFile(d.appProgressFile(websiteID), other, 0o600); err != nil {
		t.Fatal(err)
	}
	site, _ := d.State.Get(websiteID)
	site.Stopped = false
	_ = d.State.Put(site)
	if err := run(t)(d.InstallApp(appRequest(sum))); err != nil {
		t.Fatal(err)
	}
	if !f.Called(unpackStart(d)) {
		t.Error("the progress of a different job stayed")
	}
}

// The error of a command has the end of its output with no secret of the install.
func TestInstallAppHidesTheSecretsInTheOutput(t *testing.T) {
	d, f, _, sum := appSite(t)
	output := strings.Repeat("vendor/package installed\n", 200) + "connect to mysql://acme_x7k2_app:" + dbPassword + "@mariadb.internal failed\n" +
		"admin " + adminPassword + " secret " + appSecret + " jwt " + jwtSecret + "\n"
	f.Rules = append([]execx.Rule{
		{Prefix: unpackStart(d), Output: `{"entries":3,"bytes":10}`},
		{Prefix: buildStart, Output: output, Err: errors.New("runuser -u acme_x7k2 -- env …: exit status 2: ")},
	}, f.Rules...)
	err := run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || !strings.HasPrefix(err.Error(), "the build command 1 failed with the exit status 2: …") {
		t.Fatalf("err = %v", err)
	}
	text := err.Error()
	for _, secret := range []string{adminPassword, dbPassword, appSecret, jwtSecret} {
		if strings.Contains(text, secret) {
			t.Errorf("the error has a secret: %s", text)
		}
	}
	if !strings.Contains(text, "mysql://acme_x7k2_app:[hidden]@mariadb.internal failed\nadmin [hidden] secret [hidden] jwt [hidden]") {
		t.Errorf("err = %s", text)
	}
	if len(text) > 2200 {
		t.Errorf("the error has %d bytes", len(text))
	}

	// The output of a setup command too.
	d, f, _, sum = appSite(t)
	f.Rules = append([]execx.Rule{{Prefix: setupStart, Output: "the password " + adminPassword + " is too weak\ncf-exit:1\n"}}, f.Rules...)
	err = run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != "the setup command 1 failed with the exit status 1: the password [hidden] is too weak" {
		t.Fatalf("err = %v", err)
	}

	// "tail" can cut the output in a secret. Then the first line, with the end of the secret,
	// is not in the error.
	d, f, _, sum = appSite(t)
	// The secrets are most of the output, so the text with no secrets is shorter than the
	// limit of the error.
	head, middle, tail := adminPassword[10:]+" end\n", strings.Repeat(appSecret+"\n", 120), "failed\ncf-exit:1\n"
	output = head + middle + strings.Repeat("y", 4*appOutputMax-len(head)-len(middle)-len(tail)-1) + "\n" + tail
	f.Rules = append([]execx.Rule{{Prefix: setupStart, Output: output}}, f.Rules...)
	err = run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || strings.Contains(err.Error(), adminPassword[10:]) || !strings.HasPrefix(err.Error(), "the setup command 1 failed with the exit status 1: [hidden]\n") ||
		!strings.HasSuffix(err.Error(), "y\nfailed") {
		t.Fatalf("err = %v", err)
	}
}

func TestInstallAppKeepsTheErrorsOfPodmanOutOfTheOutput(t *testing.T) {
	// podman run failed (exit status 125): the error is of the host, not of the command.
	d, f, _, sum := appSite(t)
	f.Rules = append([]execx.Rule{
		{Prefix: unpackStart(d), Output: `{"entries":3,"bytes":10}`},
		{Prefix: buildStart, Err: errors.New("runuser -u acme_x7k2 -- env …: exit status 125: Error: open /srv/cloudfactory/homes/acme_x7k2/.cf-app/build.env: permission denied")},
	}, f.Rules...)
	err := run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || strings.Contains(err.Error(), "failed with the exit status") || !strings.HasPrefix(err.Error(), "the build command 1: exit status 125") {
		t.Fatalf("err = %v", err)
	}

	// systemd-run failed: no output, and a text on the standard error. The error is of the
	// host, and the panel shows only the step to the customer.
	d, f, _, sum = appSite(t)
	f.Rules = append([]execx.Rule{
		{Prefix: unpackStart(d), Output: `{"entries":3,"bytes":10}`},
		{Prefix: buildStart, Err: errors.New("runuser -u acme_x7k2 -- env …: exit status 1: Failed to start transient service unit: Unit run-u42.service already exists.")},
	}, f.Rules...)
	err = run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != "the build command 1: exit status 1: Failed to start transient service unit: Unit run-u42.service already exists." {
		t.Fatalf("err = %v", err)
	}

	// A command that failed with no output.
	d, f, _, sum = appSite(t)
	f.Rules = append([]execx.Rule{
		{Prefix: unpackStart(d), Output: `{"entries":3,"bytes":10}`},
		{Prefix: buildStart, Err: errors.New("runuser -u acme_x7k2 -- env …: exit status 1: ")},
	}, f.Rules...)
	err = run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != "the build command 1 failed with the exit status 1" {
		t.Fatalf("err = %v", err)
	}

	// A command can give the status 125 itself, for example xargs. Its output shows that it ran.
	d, f, _, sum = appSite(t)
	f.Rules = append([]execx.Rule{
		{Prefix: unpackStart(d), Output: `{"entries":3,"bytes":10}`},
		{Prefix: buildStart, Output: "xargs: php: terminated by signal 9\n", Err: errors.New("runuser -u acme_x7k2 -- env …: exit status 125: ")},
	}, f.Rules...)
	err = run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != "the build command 1 failed with the exit status 125: xargs: php: terminated by signal 9" {
		t.Fatalf("err = %v", err)
	}
	d, f, _, sum = appSite(t)
	f.Rules = append([]execx.Rule{{Prefix: setupStart, Output: "xargs: php: terminated by signal 9\ncf-exit:125\n"}}, f.Rules...)
	err = run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != "the setup command 1 failed with the exit status 125: xargs: php: terminated by signal 9" {
		t.Fatalf("err = %v", err)
	}

	// podman exec failed (exit status 125) for a setup command.
	d, f, _, sum = appSite(t)
	f.Rules = append([]execx.Rule{{Prefix: setupStart, Output: "Error: no container with name or ID \"cf-acme_x7k2\" found " + adminPassword + "\ncf-exit:125\n"}}, f.Rules...)
	err = run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != `the setup command 1 did not start in the container of the website: Error: no container with name or ID "cf-acme_x7k2" found [hidden]` {
		t.Fatalf("err = %v", err)
	}
}

func TestInstallAppNeedsAnEmptyDirectory(t *testing.T) {
	d, f, _, sum := appSite(t)
	f.Rules = append([]execx.Rule{{Prefix: asSite + "sh -c " + appEmptyScript, Output: "used\n"}}, f.Rules...)
	err := run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || !strings.Contains(err.Error(), "the directory of the website has files") {
		t.Fatalf("err = %v", err)
	}
	// The script removes only the default page of a new website.
	if c, _ := called(f, asSite+"sh -c "+appEmptyScript); !strings.HasSuffix(c, " sh "+d.Host.AppDir("acme_x7k2")+" "+wpDefaultPage) {
		t.Errorf("check = %s", c)
	}
}

func TestInstallAppFailsWhenTheHealthCheckFails(t *testing.T) {
	d, _, _, sum := appSite(t)
	defer func(old time.Duration) { appHealthEvery = old }(appHealthEvery)
	appHealthEvery = time.Hour
	d.AppHealth = func(context.Context, int, string, string) (int, []byte, error) {
		return 200, []byte("the welcome page"), nil
	}
	err := run(t)(d.InstallApp(appRequest(sum)))
	if err == nil || err.Error() != `the app did not pass the health check of /health.php in 30 seconds: the answer did not contain "ok"` {
		t.Fatalf("err = %v", err)
	}
}

// nodeAppSite gives a new Node.js website and an app pack with one archive and the start
// command start.
func nodeAppSite(t *testing.T, start string) (*Deps, *execx.Fake, string) {
	t.Helper()
	d, f, _ := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: nodeWebsite()})); err != nil {
		t.Fatal(err)
	}
	tgz := joomlaTarGz(t)
	appServer(t, d, serveFiles(map[string][]byte{"/app.tar.gz": tgz}))
	var m map[string]any
	if err := json.Unmarshal(appPackOf(t, "node", archiveOf("/app.tar.gz", tgz)), &m); err != nil {
		t.Fatal(err)
	}
	m["app"].(map[string]any)["start"] = start
	raw, err := json.Marshal(m)
	if err != nil {
		t.Fatal(err)
	}
	sum := useAppPack(t, d, raw)
	d.AppHealth = func(context.Context, int, string, string) (int, []byte, error) { return 200, []byte("ok"), nil }
	f.Rules = append(f.Rules,
		execx.Rule{Prefix: asSite + "sh -c " + appEmptyScript, Output: "empty\n"},
		execx.Rule{Prefix: buildStart, Input: "\x1f\x8b", Output: `{"entries":2,"bytes":5}`},
		execx.Rule{Prefix: setupStart, Output: "cf-exit:0\n"},
	)
	return d, f, sum
}

// A new Node.js website has the command "npm start". Before the unpack it serves the welcome
// page of the image. The agent starts the website again also when the start command of the app
// is the same, and it starts it only once.
func TestInstallAppStartsTheWebsiteAgainWithTheSameCommand(t *testing.T) {
	d, f, sum := nodeAppSite(t, "npm start")
	job, err := d.InstallApp(appRequest(sum))
	if err != nil {
		t.Fatal(err)
	}
	// The agent stops after the start.
	for _, s := range job.Steps[:5] {
		if err := s.Do(context.Background()); err != nil {
			t.Fatalf("%s: %v", s.Name, err)
		}
	}
	site, _ := d.State.Get(websiteID)
	if site.Suffix != "-b" || !f.Called("systemctl --user --machine=acme_x7k2@ restart cf-acme_x7k2-b.service") {
		t.Fatalf("the website did not start again: suffix %q", site.Suffix)
	}
	// The job runs again after the restart of the agent. The progress has the start.
	n := len(f.Calls)
	if err := run(t)(d.InstallApp(appRequest(sum))); err != nil {
		t.Fatal(err)
	}
	for _, c := range f.Calls[n:] {
		if strings.Contains(c, " restart ") {
			t.Errorf("the website started again: %s", c)
		}
	}
	site, _ = d.State.Get(websiteID)
	if site.Suffix != "-b" || !slices.Equal(site.Website.GetCommand(), []string{"sh", "-c", "npm start"}) {
		t.Errorf("site = %+v, command %q", site, site.Website.GetCommand())
	}
}

// The start does not wait for an answer on "/". The app check uses the health path and the
// start timeout of the app, on the port of the new container.
func TestInstallAppChecksOnlyTheHealthPathOfTheApp(t *testing.T) {
	d, f, sum := nodeAppSite(t, "exec node server.js")
	both(d, func(d *Deps) {
		d.ReadyTimeout = time.Millisecond
		d.Health = func(context.Context, int, string) (int, error) { return 500, nil }
	})
	var ports []int
	d.AppHealth = func(_ context.Context, port int, _, path string) (int, []byte, error) {
		if path != "/health.php" {
			t.Errorf("the agent checked %s", path)
		}
		ports = append(ports, port)
		return 200, []byte("ok"), nil
	}
	if err := run(t)(d.InstallApp(appRequest(sum))); err != nil {
		t.Fatal(err)
	}
	site, _ := d.State.Get(websiteID)
	if site.Suffix != "-b" || !slices.Equal(ports, []int{site.Port, site.Port}) {
		t.Errorf("suffix %q, checks of the ports %v, port %d", site.Suffix, ports, site.Port)
	}
	if !f.Called("systemctl --user --machine=acme_x7k2@ stop cf-acme_x7k2.service") {
		t.Error("the old container did not stop")
	}
}

// CF-03: while the domain of the website is not verified, the agent does not have it in its
// records. The address of the app comes from the name in the request.
func TestInstallAppUsesTheNameOfTheWebsiteInTheRequest(t *testing.T) {
	d, f, _, sum := appSite(t)
	site, _ := d.State.Get(websiteID)
	site.Website.Domains = nil
	if err := d.State.Put(site); err != nil {
		t.Fatal(err)
	}
	var hosts []string
	d.AppHealth = func(_ context.Context, _ int, host, _ string) (int, []byte, error) {
		hosts = append(hosts, host)
		return 200, []byte("ok"), nil
	}
	req := appRequest(sum)
	req.Domain = "news.example.com"
	if err := run(t)(d.InstallApp(req)); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"build.env", "setup.env"} {
		env := inputOf(f, asSite+"sh -c umask 077", name)
		for _, want := range []string{"CF_APP_URL=https://news.example.com\n", "CF_APP_DOMAIN=news.example.com\n", "CF_APP_DOMAINS=news.example.com\n"} {
			if !strings.Contains(env, want) {
				t.Errorf("%s has no %q:\n%s", name, want, env)
			}
		}
	}
	if !slices.Equal(hosts, []string{"news.example.com"}) {
		t.Errorf("the health check used the names %q", hosts)
	}

	// The name of the request is the first name of CF_APP_DOMAINS. The other names of the
	// website follow, each name once.
	d, f, _, sum = appSite(t)
	site, _ = d.State.Get(websiteID)
	site.Website.Domains = []*agentv1.Domain{{Name: "www.acme.example", Kind: "alias"}, {Name: "acme.example", Kind: "primary"}}
	if err := d.State.Put(site); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.InstallApp(appRequest(sum))); err != nil {
		t.Fatal(err)
	}
	if env := inputOf(f, asSite+"sh -c umask 077", "build.env"); !strings.Contains(env, "CF_APP_DOMAINS=acme.example www.acme.example\n") {
		t.Errorf("the variables of the build:\n%s", env)
	}
}

// The build container gets the text of a build command as it is: systemd does not replace
// ${NAME} and $$ in the arguments of the unit.
func TestInstallAppGivesTheBuildCommandToPodmanAsItIs(t *testing.T) {
	d, f, _, _ := appSite(t)
	command := `npm run build -- --base-url="${CF_APP_URL}" && mktemp /tmp/x.$$`
	var m map[string]any
	tgz, zp := joomlaTarGz(t), joomlaZip(t)
	if err := json.Unmarshal(appPackOf(t, "frankenphp", archiveOf("/joomla.tar.gz", tgz), archiveOf("/joomla.zip", zp)), &m); err != nil {
		t.Fatal(err)
	}
	m["app"].(map[string]any)["build"] = []string{command}
	raw, _ := json.Marshal(m)
	sum := useAppPack(t, d, raw)
	if err := run(t)(d.InstallApp(appRequest(sum))); err != nil {
		t.Fatal(err)
	}
	var build string
	for _, c := range f.Calls {
		if strings.HasPrefix(c, asSite+"env XDG_RUNTIME_DIR=/run/user/20001 systemd-run ") && strings.Contains(c, " -- podman ") {
			build = c
		}
	}
	options, rest, _ := strings.Cut(build, " -- podman ")
	if !strings.Contains(options+" ", " --expand-environment=no ") {
		t.Errorf("systemd can change the arguments: %s", options)
	}
	if !strings.Contains(rest, " sh -c set -e\nexec 2>&1\n"+command+" sh") {
		t.Errorf("the build command changed:\n%s", rest)
	}
}

// A build command can connect to each database server of the customer, also of a pack engine:
// the build container has the hosts file of the website, as the container of the website has.
func TestABuildContainerHasTheHostsFileOfTheWebsite(t *testing.T) {
	d, f, _, sum := appSite(t)
	if err := run(t)(d.InstallApp(appRequest(sum))); err != nil {
		t.Fatal(err)
	}
	build, _ := called(f, buildStart+"-p RuntimeMaxSec=1200 -p KillMode=control-group -p TimeoutStopSec=15 -p CPUQuota=100% -p MemoryMax=1073741824 -p MemorySwapMax=0 -p TasksMax=100 -- podman ")
	if !strings.Contains(build, " --no-hosts --volume="+d.hostsPath("acme_x7k2")+":/etc/hosts:ro ") || strings.Contains(build, "--add-host") {
		t.Errorf("build = %s", build)
	}

	// A website with no hosts file gets the names of the built-in engines.
	if err := os.Remove(d.hostsPath("acme_x7k2")); err != nil {
		t.Fatal(err)
	}
	site, _ := d.State.Get(websiteID)
	f.Calls = nil
	if _, err := d.buildFor(context.Background(), time.Minute, site.Website, "/app", nil, "true"); err != nil {
		t.Fatal(err)
	}
	if build, _ = called(f, buildStart); !strings.Contains(build, " --add-host=mariadb.internal:") || strings.Contains(build, "--no-hosts") {
		t.Errorf("build = %s", build)
	}
}

// The setup script gives the start script of the image to podman exec only when the agent
// gives it as the sixth argument.
func TestTheSetupScriptRunsTheCommandThroughTheStartScript(t *testing.T) {
	dir := t.TempDir()
	// A podman that writes each of its arguments on a line.
	if err := os.WriteFile(filepath.Join(dir, "podman"), []byte("#!/bin/sh\nfor a in \"$@\"; do printf '%s\\n' \"$a\"; done\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	for _, c := range []struct {
		extra []string
		want  string
	}{
		{nil, "exec\n--env-file\n/f.env\n--workdir\n/app\ncf-x\nsh\n-c\n"},
		{[]string{appEntrypoint}, "exec\n--env-file\n/f.env\n--workdir\n/app\ncf-x\n/usr/local/bin/cf-app\nsh\n-c\n"},
	} {
		cmd := exec.Command("sh", append([]string{"-c", appSetupScript, "sh", "60", "cf-x", "8000", `echo "$HOME"`, "/f.env"}, c.extra...)...)
		cmd.Env = append(os.Environ(), "PATH="+dir+":"+os.Getenv("PATH"))
		out, err := cmd.Output()
		if err != nil || !strings.HasPrefix(string(out), c.want) || !strings.HasSuffix(string(out), "\n60\necho \"$HOME\"\ncf-exit:0\n") {
			t.Errorf("%v: %v\n%s", c.extra, err, out)
		}
	}
}

// The archives give no more than the disk of the plan.
func TestInstallAppUnpacksNoMoreThanTheDiskOfThePlan(t *testing.T) {
	d, f, _, sum := appSite(t)
	site, _ := d.State.Get(websiteID)
	site.Website.Limits.DiskBytes = 1000
	if err := d.State.Put(site); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.InstallApp(appRequest(sum))); err != nil {
		t.Fatal(err)
	}
	var unpacks []string
	for _, c := range f.Calls {
		if strings.HasPrefix(c, unpackStart(d)) {
			unpacks = append(unpacks, strings.TrimPrefix(c, unpackStart(d)))
		}
	}
	app, tmp := d.Host.AppDir("acme_x7k2"), d.Host.Home("acme_x7k2")+"/.cf-app/unpack"
	if want := []string{app + " . 1 1000 200000 " + tmp, app + " . 1 990 199997 " + tmp}; !slices.Equal(unpacks, want) {
		t.Errorf("unpacks = %q, want %q", unpacks, want)
	}
}

// An app with no archives also needs an empty directory, and the agent removes the default page
// first. The progress records the check: a run again after a restart of the agent does not
// check the files of the install.
func TestInstallAppWithNoArchivesNeedsAnEmptyDirectory(t *testing.T) {
	d, f, _, _ := appSite(t)
	sum := useAppPack(t, d, appPackOf(t, "frankenphp"))
	used := execx.Rule{Prefix: asSite + "sh -c " + appEmptyScript, Output: "used\n"}
	f.Rules = append([]execx.Rule{used}, f.Rules...)
	if err := run(t)(d.InstallApp(appRequest(sum))); err == nil || !strings.Contains(err.Error(), "the directory of the website has files") {
		t.Fatalf("err = %v", err)
	}

	d, f, _, _ = appSite(t)
	sum = useAppPack(t, d, appPackOf(t, "frankenphp"))
	job, err := d.InstallApp(appRequest(sum))
	if err != nil {
		t.Fatal(err)
	}
	// The agent stops after the unpack.
	for _, s := range job.Steps[:3] {
		if err := s.Do(context.Background()); err != nil {
			t.Fatalf("%s: %v", s.Name, err)
		}
	}
	if !f.Called(asSite + "sh -c " + appEmptyScript) {
		t.Fatal("the agent did not check the directory of the website")
	}
	f.Rules = append([]execx.Rule{used}, f.Rules...)
	if err := run(t)(d.InstallApp(appRequest(sum))); err != nil {
		t.Fatal(err)
	}
}

// An install that nothing continues, for example after the panel failed its job, leaves its
// archives and its progress. DeleteWebsite removes them.
func TestDeleteWebsiteRemovesTheFilesOfAnInstall(t *testing.T) {
	d, _, _, sum := appSite(t)
	job, err := d.InstallApp(appRequest(sum))
	if err != nil {
		t.Fatal(err)
	}
	for _, s := range job.Steps[:2] {
		if err := s.Do(context.Background()); err != nil {
			t.Fatalf("%s: %v", s.Name, err)
		}
	}
	files := []string{d.appProgressFile(websiteID), filepath.Join(d.appArchives(websiteID), "1")}
	for _, p := range files {
		if _, err := os.Stat(p); err != nil {
			t.Fatal(err)
		}
	}
	if err := run(t)(d.DeleteWebsite(&agentv1.DeleteWebsiteRequest{JobId: "01JBQ3Z5K8N6T4W2X9Y7R5P3M5", WebsiteId: websiteID, UnixUser: "acme_x7k2"})); err != nil {
		t.Fatal(err)
	}
	for _, p := range append(files, d.appArchives(websiteID)) {
		if _, err := os.Stat(p); !os.IsNotExist(err) {
			t.Errorf("%s stays: %v", p, err)
		}
	}
}
