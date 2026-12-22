package actions

import (
	"context"
	"encoding/binary"
	"encoding/json"
	"errors"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/panel"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
)

// mailScanPodman is the start of each Podman command of the user of the virus scanner in the
// tests of the privilege boundary.
const mailScanPodman = "runuser -u cf-mail-scan -- env XDG_RUNTIME_DIR=/run/user/982 podman "

// scannerPodman is the start of each Podman command of the user of the virus scanner in the
// other tests (testUID).
const scannerPodman = "runuser -u cf-mail-scan -- env XDG_RUNTIME_DIR=/run/user/987 podman "

// eventLog records the steps of the tests in order: the commands of the scanner unit, the
// checks of the milter and the changes of the mail server.
type eventLog struct {
	mu   sync.Mutex
	list []string
	// check, when it is set, examines each event when it occurs.
	check func(event string)
}

func (e *eventLog) add(s string) {
	e.mu.Lock()
	e.list = append(e.list, s)
	check := e.check
	e.mu.Unlock()
	if check != nil {
		check(s)
	}
}

// watch sets the function that examines each event when it occurs.
func (e *eventLog) watch(check func(event string)) {
	e.mu.Lock()
	defer e.mu.Unlock()
	e.check = check
}

// take gives the events since the last call.
func (e *eventLog) take() []string {
	e.mu.Lock()
	defer e.mu.Unlock()
	out := e.list
	e.list = nil
	return out
}

// fakeMailServer is a management API that keeps the objects of each kind. It accepts each
// change, and records the changes of the milters and each reload in events.
type fakeMailServer struct {
	mu      sync.Mutex
	objects map[string]map[string]map[string]any
	next    int
	events  *eventLog
	// fail, when it is set, gives the status 500 for each method call for which it is true.
	fail func(method string) bool
}

// failWhen sets the method calls that fail.
func (f *fakeMailServer) failWhen(fail func(method string) bool) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.fail = fail
}

// removeMilters removes the milters, as a person can do in the management API.
func (f *fakeMailServer) removeMilters() {
	f.mu.Lock()
	defer f.mu.Unlock()
	delete(f.objects, "x:MtaMilter")
}

func (f *fakeMailServer) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	var req struct {
		MethodCalls [][]json.RawMessage `json:"methodCalls"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		http.Error(w, err.Error(), http.StatusBadRequest)
		return
	}
	var method string
	var args map[string]any
	_ = json.Unmarshal(req.MethodCalls[0][0], &method)
	_ = json.Unmarshal(req.MethodCalls[0][1], &args)
	kind, verb, _ := strings.Cut(method, "/")
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.fail != nil && f.fail(method) {
		http.Error(w, "the mail server does not operate", http.StatusInternalServerError)
		return
	}
	if f.objects == nil {
		f.objects = map[string]map[string]map[string]any{}
	}
	if f.objects[kind] == nil {
		f.objects[kind] = map[string]map[string]any{}
	}
	store := f.objects[kind]
	result := map[string]any{}
	switch verb {
	case "get":
		list := []any{}
		for _, o := range store {
			list = append(list, o)
		}
		result["list"] = list
	case "query":
		ids := []string{}
		for id := range store {
			ids = append(ids, id)
		}
		result["ids"] = ids
	case "set":
		if create, ok := args["create"].(map[string]any); ok {
			created := map[string]any{}
			for key, v := range create {
				f.next++
				id := "o" + strconv.Itoa(f.next)
				o, _ := v.(map[string]any)
				o["id"] = id
				if kind != "x:Action" && kind != "x:Task" {
					store[id] = o
				}
				created[key] = map[string]any{"id": id}
				f.record(kind, "create", o)
			}
			result["created"] = created
		}
		if update, ok := args["update"].(map[string]any); ok {
			for id, v := range update {
				if store[id] == nil {
					store[id] = map[string]any{"id": id}
				}
				for k, value := range v.(map[string]any) {
					store[id][k] = value
				}
				f.record(kind, "update", nil)
			}
			result["updated"] = update
		}
		if destroy, ok := args["destroy"].([]any); ok {
			for _, id := range destroy {
				delete(store, id.(string))
				f.record(kind, "destroy", nil)
			}
			result["destroyed"] = destroy
		}
	}
	_ = json.NewEncoder(w).Encode(map[string]any{"methodResponses": []any{[]any{method, result, "0"}}})
}

// record adds a change of a milter and a reload of the settings to the events.
func (f *fakeMailServer) record(kind, change string, o map[string]any) {
	switch {
	case kind == "x:MtaMilter":
		f.events.add("milter " + change)
	case kind == "x:Action" && o["@type"] == "ReloadSettings":
		f.events.add("reload")
	}
}

// milters gives the milters of the mail server.
func (f *fakeMailServer) milters() []map[string]any {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []map[string]any
	for _, o := range f.objects["x:MtaMilter"] {
		out = append(out, o)
	}
	return out
}

// mailScanDeps gives a worker and a root helper with a mail server, the malware scanner and the
// firewall file of the installer. The milter of the scanner answers.
func mailScanDeps(t *testing.T) (*Deps, *execx.Fake, *fakeMailServer, *eventLog) {
	t.Helper()
	d := mailDeps(t)
	f := rootOf(d).Run.(*execx.Fake)
	home := filepath.Join(t.TempDir(), "cf-scan")
	if err := os.MkdirAll(home, 0o700); err != nil {
		t.Fatal(err)
	}
	both(d, func(d *Deps) {
		d.ScanImage = scanImage
		d.ScanHome = home
		// A scanner that does not answer fails at once.
		d.ReadyTimeout = time.Nanosecond
	})
	rootOf(d).Images = &recordImages{}
	if _, err := d.prepareMail(context.Background(), mailHost); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(rootOf(d).firewallFile(), []byte("# The firewall file of the installer.\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	events := &eventLog{}
	server := &fakeMailServer{events: events}
	srv := httptest.NewServer(server)
	t.Cleanup(srv.Close)
	both(d, func(d *Deps) { d.MailURL = srv.URL })
	probe := mailScanProbe
	t.Cleanup(func() { mailScanProbe = probe })
	mailScanProbe = func(context.Context, *Deps) error {
		events.add("probe")
		return nil
	}
	unit := "systemctl --user --machine=cf-mail-scan@ "
	f.Rules = append(f.Rules, freshclam(d),
		execx.Rule{Prefix: unit + "start " + mailScanService, Do: func() error { events.add("start scanner"); return nil }},
		execx.Rule{Prefix: unit + "restart " + mailScanService, Do: func() error { events.add("restart scanner"); return nil }},
		execx.Rule{Prefix: unit + "stop " + mailScanService, Do: func() error { events.add("stop scanner"); return nil }},
	)
	f.Calls = nil
	return d, f, server, events
}

// mailFirewallOf reads the firewall file of the mail server.
func mailFirewallOf(t *testing.T, d *Deps) string {
	t.Helper()
	b, err := os.ReadFile(filepath.Join(rootOf(d).firewallDir(), mailFirewallFile))
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

// virusScanStep gives the step "Set virus scan" of a mail settings job.
func virusScanStep(t *testing.T, d *Deps, on bool) func(context.Context) error {
	t.Helper()
	job, err := d.SetMailSettings(&agentv1.SetMailSettingsRequest{JobId: jobID, SpamFilter: true, SpamScore: 5, VirusScan: on})
	if err != nil {
		t.Fatal(err)
	}
	names := []string{}
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	if !slices.Equal(names, []string{"Set spam filter", "Set outbound relay", "Set virus scan"}) {
		t.Fatalf("steps = %v", names)
	}
	return job.Steps[2].Do
}

// Only root and the mail server can connect to the scanner, and the scanner can open no
// connection. The set service_access is in the file of the installer, so its element is after
// the table. The rule of the installer for the set accepts the mail server before the rule
// that refuses all other users, also the edge proxy.
func TestTheVirusScanFirewallRules(t *testing.T) {
	rules := MailFirewall(985, 986, 987, nil)
	element := "add element inet cloudfactory service_access { 985 . 19028 }\n"
	if !strings.HasSuffix(rules, "}\n"+element) {
		t.Errorf("the element of the mail server is not after the table:\n%s", rules)
	}
	output := rules[strings.Index(rules, "  chain output {"):]
	output = output[:strings.Index(output, "  }")]
	for _, want := range []string{
		"ct state new meta skuid 985 jump mail\n",
		"ct state new meta skuid 986 jump webmail\n",
		"ct state new ip daddr 169.254.77.1 tcp dport 19028 meta skuid != 0 jump refuse\n",
		"ct state new meta skuid 987 jump refuse\n",
	} {
		if !strings.Contains(output, want) {
			t.Errorf("the chain output does not have %q:\n%s", want, output)
		}
	}
	if strings.Count(rules, "987") != 1 || strings.Count(rules, "19028") != 2 {
		t.Errorf("the scanner has more rules than the element and the refusals:\n%s", rules)
	}
	checkFirewall(t, rules)
	if rules := MailFirewall(985, 986, 0, nil); strings.Contains(rules, "19028") || strings.Contains(rules, "service_access") {
		t.Errorf("the rules with the virus scan off have rules of the scanner:\n%s", rules)
	}
}

// With the virus scan on, the scanner starts and answers before the mail server sends mail to
// it. With the virus scan off, the mail server stops to send mail to the scanner before the
// scanner stops. Thus no message gets a temporary failure because of the change.
func TestSetVirusScanStartsTheScannerBeforeTheMilterAndStopsItAfter(t *testing.T) {
	d, f, server, events := mailScanDeps(t)
	ctx := context.Background()
	root := rootOf(d)
	if err := virusScanStep(t, d, true)(ctx); err != nil {
		t.Fatal(err)
	}
	if got := events.take(); !slices.Equal(got, []string{"restart scanner", "probe", "milter create", "reload"}) {
		t.Errorf("on: events = %v", got)
	}
	milters := server.milters()
	if len(milters) != 1 || milters[0]["host"] != quadlet.ServiceAddress || milters[0]["port"] != float64(quadlet.MailScanPort) {
		t.Fatalf("milters = %v", milters)
	}
	// The root helper makes the user, the unit and the flag. The worker starts the unit.
	for _, want := range []string{
		"loginctl enable-linger cf-mail-scan",
		"systemctl --user --machine=cf-scan@ start cf-scan-update.service",
		scannerPodman + "image exists " + scanImage,
		"systemctl --user --machine=cf-mail-scan@ daemon-reload",
		"nft -f " + root.firewallFile(),
	} {
		if !f.Called(want) {
			t.Errorf("not called: %s\ncalls: %v", want, f.Calls)
		}
	}
	if f.Called(scannerPodman + "pull") {
		t.Error("the scanner user pulled an image that it has")
	}
	dir, _ := root.Host.UnitDir(host.MailScanUser)
	unit, err := os.ReadFile(filepath.Join(dir, mailScanUnit))
	if err != nil || !strings.Contains(string(unit), "Image="+scanImage) || !strings.Contains(string(unit), "Volume="+root.scanSignatureDir()+":/var/lib/clamav:ro") {
		t.Errorf("unit: %v\n%s", err, unit)
	}
	if fi, err := os.Stat(root.mailScanFlag()); err != nil || fi.Mode().Perm() != 0o644 {
		t.Errorf("the flag: %v, %v", fi, err)
	}
	if info, err := d.mailInfo(ctx); err != nil || !info.VirusScan {
		t.Errorf("mailInfo = %+v, %v", info, err)
	}
	rules := mailFirewallOf(t, d)
	if !strings.Contains(rules, "meta skuid 987 jump refuse") || !strings.Contains(rules, "service_access { 988 . 19028 }") {
		t.Errorf("the firewall has no rules for the scanner:\n%s", rules)
	}

	// The same settings again: the scanner starts, and the milter does not change.
	if err := virusScanStep(t, d, true)(ctx); err != nil {
		t.Fatal(err)
	}
	if got := events.take(); !slices.Equal(got, []string{"start scanner", "probe"}) {
		t.Errorf("again: events = %v", got)
	}

	f.Calls = nil
	if err := virusScanStep(t, d, false)(ctx); err != nil {
		t.Fatal(err)
	}
	if got := events.take(); !slices.Equal(got, []string{"milter destroy", "reload", "stop scanner"}) {
		t.Errorf("off: events = %v", got)
	}
	if len(server.milters()) != 0 {
		t.Errorf("milters = %v", server.milters())
	}
	if _, err := os.Stat(filepath.Join(dir, mailScanUnit)); !os.IsNotExist(err) {
		t.Errorf("the unit stays: %v", err)
	}
	if _, err := os.Stat(root.mailScanFlag()); !os.IsNotExist(err) {
		t.Errorf("the flag stays: %v", err)
	}
	if !f.Called("systemctl --user --machine=cf-mail-scan@ daemon-reload") || f.Called("userdel") {
		t.Errorf("calls = %v", f.Calls)
	}
	if rules := mailFirewallOf(t, d); strings.Contains(rules, "987") || strings.Contains(rules, "service_access") {
		t.Errorf("the firewall keeps the rules of the scanner:\n%s", rules)
	}
	// Off again: nothing to do.
	if err := virusScanStep(t, d, false)(ctx); err != nil {
		t.Fatal(err)
	}
	if got := events.take(); !slices.Equal(got, []string{"stop scanner"}) {
		t.Errorf("off again: events = %v", got)
	}
}

// A first start that fails removes the scanner again: the panel shows the virus scan as off
// after a job that failed.
func TestSetVirusScanRemovesAScannerThatDoesNotAnswer(t *testing.T) {
	d, _, server, events := mailScanDeps(t)
	mailScanProbe = func(context.Context, *Deps) error { return errors.New("connection reset by peer") }
	err := virusScanStep(t, d, true)(context.Background())
	if err == nil || !strings.Contains(err.Error(), "the virus scanner does not answer") || !strings.Contains(err.Error(), "_SYSTEMD_USER_UNIT=cf-mail-scan.service") {
		t.Fatalf("err = %v", err)
	}
	if got := events.take(); !slices.Equal(got, []string{"restart scanner", "stop scanner"}) {
		t.Errorf("events = %v", got)
	}
	if _, err := os.Stat(rootOf(d).mailScanFlag()); !os.IsNotExist(err) {
		t.Errorf("the flag stays: %v", err)
	}
	if len(server.milters()) != 0 {
		t.Errorf("milters = %v", server.milters())
	}
}

// The removal after a first start that failed goes on after the end of the job, for example
// after its time limit. When the start fails before the mail server gets the milter, only the
// scanner goes. Thus the removal needs no mail server.
func TestAFailedStartRemovesTheScannerAlsoAfterTheEndOfTheJob(t *testing.T) {
	t.Run("the scanner does not answer", func(t *testing.T) {
		d, _, server, events := mailScanDeps(t)
		ctx, cancel := context.WithCancel(context.Background())
		defer cancel()
		mailScanProbe = func(context.Context, *Deps) error {
			events.add("probe")
			cancel()
			server.failWhen(func(string) bool { return true })
			return errors.New("connection reset by peer")
		}
		if err := virusScanStep(t, d, true)(ctx); err == nil || !strings.Contains(err.Error(), "the virus scanner does not answer") || strings.Contains(err.Error(), "mail server") {
			t.Fatalf("err = %v", err)
		}
		if got := events.take(); !slices.Equal(got, []string{"restart scanner", "probe", "stop scanner"}) {
			t.Errorf("events = %v", got)
		}
		if _, err := os.Stat(rootOf(d).mailScanFlag()); !os.IsNotExist(err) {
			t.Errorf("the flag stays: %v", err)
		}
		if rules := mailFirewallOf(t, d); strings.Contains(rules, "987") {
			t.Errorf("the firewall keeps the rules of the scanner:\n%s", rules)
		}
	})
	t.Run("the job stops after the mail server got the milter", func(t *testing.T) {
		d, _, server, events := mailScanDeps(t)
		ctx, cancel := context.WithCancel(context.Background())
		defer cancel()
		events.watch(func(event string) {
			if event == "milter create" {
				cancel()
			}
		})
		if err := virusScanStep(t, d, true)(ctx); !errors.Is(err, context.Canceled) {
			t.Fatalf("err = %v", err)
		}
		got := events.take()
		if i := slices.Index(got, "milter destroy"); i < 0 || slices.Index(got, "stop scanner") < i {
			t.Errorf("events = %v", got)
		}
		if len(server.milters()) != 0 {
			t.Errorf("milters = %v", server.milters())
		}
		if _, err := os.Stat(rootOf(d).mailScanFlag()); !os.IsNotExist(err) {
			t.Errorf("the flag stays: %v", err)
		}
	})
}

// When the mail server can have the milter and the agent cannot remove it, the scanner and the
// flag stay: the mail server must not send mail to a scanner that is not there. The error
// tells the administrator to turn off the virus scan again. When the mail server operates
// again, the milter and the scanner go.
func TestAFailedStartKeepsTheScannerWhenTheMilterCannotGo(t *testing.T) {
	d, _, server, events := mailScanDeps(t)
	ctx := context.Background()
	mailScanProbe = func(context.Context, *Deps) error {
		events.add("probe")
		server.failWhen(func(string) bool { return true })
		return nil
	}
	err := virusScanStep(t, d, true)(ctx)
	if !errors.Is(err, errMailScanStaysOn) || !strings.Contains(err.Error(), "status 500") {
		t.Fatalf("err = %v", err)
	}
	if got := events.take(); !slices.Equal(got, []string{"restart scanner", "probe"}) {
		t.Errorf("events = %v", got)
	}
	if _, err := os.Stat(rootOf(d).mailScanFlag()); err != nil {
		t.Errorf("the flag: %v", err)
	}
	if rules := mailFirewallOf(t, d); !strings.Contains(rules, "meta skuid 987 jump refuse") {
		t.Errorf("the firewall has no rules for the scanner:\n%s", rules)
	}

	// The administrator turns off the virus scan again.
	server.failWhen(nil)
	if err := virusScanStep(t, d, false)(ctx); err != nil {
		t.Fatal(err)
	}
	if got := events.take(); !slices.Equal(got, []string{"stop scanner"}) {
		t.Errorf("off: events = %v", got)
	}
	if _, err := os.Stat(rootOf(d).mailScanFlag()); !os.IsNotExist(err) {
		t.Errorf("the flag stays: %v", err)
	}

	// The mail server applies the milter, but its reload fails one time. The milter and the
	// scanner go.
	reloadFailed := false
	server.failWhen(func(method string) bool {
		if method == "x:Action/set" && !reloadFailed {
			reloadFailed = true
			return true
		}
		return false
	})
	mailScanProbe = func(context.Context, *Deps) error { events.add("probe"); return nil }
	if err := virusScanStep(t, d, true)(ctx); err == nil || errors.Is(err, errMailScanStaysOn) {
		t.Fatalf("reload: err = %v", err)
	}
	if got := events.take(); !slices.Equal(got, []string{"restart scanner", "probe", "milter create", "milter destroy", "reload", "stop scanner"}) {
		t.Errorf("reload: events = %v", got)
	}
	if len(server.milters()) != 0 {
		t.Errorf("milters = %v", server.milters())
	}
	if _, err := os.Stat(rootOf(d).mailScanFlag()); !os.IsNotExist(err) {
		t.Errorf("the flag stays: %v", err)
	}
}

// When the removal of the scanner fails, the flag stays, and the panel shows the virus scan
// as on again. The scanner then starts again with no wait for its answer, and the mail server
// gets the milter again, so that the server agrees with the panel. When the scanner cannot
// start again, the mail server has no milter, and the error tells the administrator.
func TestAFailedTurnOffStartsTheScannerAgain(t *testing.T) {
	d, f, server, events := mailScanDeps(t)
	ctx := context.Background()
	root := rootOf(d)
	if err := virusScanStep(t, d, true)(ctx); err != nil {
		t.Fatal(err)
	}
	events.take()
	unit := "systemctl --user --machine=cf-mail-scan@ "
	rules := f.Rules
	f.Rules = append([]execx.Rule{{Prefix: unit + "stop " + mailScanService, Do: func() error {
		events.add("stop scanner fails")
		return errors.New("exit status 1")
	}}}, rules...)
	err := virusScanStep(t, d, false)(ctx)
	if err == nil || !strings.Contains(err.Error(), "exit status 1") || errors.Is(err, errMailScanNoScan) {
		t.Fatalf("stop: err = %v", err)
	}
	if got := events.take(); !slices.Equal(got, []string{"milter destroy", "reload", "stop scanner fails", "start scanner", "milter create", "reload"}) {
		t.Errorf("stop: events = %v", got)
	}
	if len(server.milters()) != 1 {
		t.Errorf("stop: milters = %v", server.milters())
	}
	if _, err := os.Stat(root.mailScanFlag()); err != nil {
		t.Errorf("stop: the flag: %v", err)
	}

	// The scanner stops and its unit goes, and then systemd does not reload one time. The flag
	// stays, because the agent removes it last. The scanner gets its unit again and starts.
	reloadFailed := false
	f.Rules = append([]execx.Rule{{Prefix: unit + "daemon-reload", Do: func() error {
		if !reloadFailed {
			reloadFailed = true
			return errors.New("exit status 1")
		}
		return nil
	}}}, rules...)
	err = virusScanStep(t, d, false)(ctx)
	if err == nil || !strings.Contains(err.Error(), "exit status 1") || errors.Is(err, errMailScanNoScan) {
		t.Fatalf("daemon-reload: err = %v", err)
	}
	if got := events.take(); !slices.Equal(got, []string{"milter destroy", "reload", "stop scanner", "restart scanner", "milter create", "reload"}) {
		t.Errorf("daemon-reload: events = %v", got)
	}
	if len(server.milters()) != 1 {
		t.Errorf("daemon-reload: milters = %v", server.milters())
	}
	dir, _ := root.Host.UnitDir(host.MailScanUser)
	if _, err := os.Stat(filepath.Join(dir, mailScanUnit)); err != nil {
		t.Errorf("daemon-reload: the unit: %v", err)
	}

	// The scanner stops, and then the firewall does not load. The scanner cannot start again,
	// because the firewall still does not load. The mail server has no milter.
	f.Rules = append([]execx.Rule{{Prefix: "nft -c -f " + root.firewallFile(), Err: errors.New("exit status 1")}}, rules...)
	if err := virusScanStep(t, d, false)(ctx); !errors.Is(err, errMailScanNoScan) || !strings.Contains(err.Error(), "exit status 1") {
		t.Fatalf("firewall: err = %v", err)
	}
	if got := events.take(); !slices.Equal(got, []string{"milter destroy", "reload", "stop scanner"}) {
		t.Errorf("firewall: events = %v", got)
	}
	if len(server.milters()) != 0 {
		t.Errorf("firewall: milters = %v", server.milters())
	}
	if _, err := os.Stat(root.mailScanFlag()); err != nil {
		t.Errorf("firewall: the flag: %v", err)
	}

	// Off again: the scanner goes.
	f.Rules = rules
	if err := virusScanStep(t, d, false)(ctx); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(root.mailScanFlag()); !os.IsNotExist(err) {
		t.Errorf("the flag stays: %v", err)
	}
	if rules := mailFirewallOf(t, d); strings.Contains(rules, "987") {
		t.Errorf("the firewall keeps the rules of the scanner:\n%s", rules)
	}
}

// The removal after a first start that failed removes the flag as soon as the scanner stops,
// also when the firewall does not load. Then RefreshMail does not turn on the virus scan, and
// the next start is a first start again. When the scanner does not stop or its unit does not
// go, the flag stays, and the error tells the administrator.
func TestAFailedFirstStartRemovesTheFlagWhenTheScannerStops(t *testing.T) {
	d, f, server, events := mailScanDeps(t)
	ctx := context.Background()
	root := rootOf(d)
	rules := f.Rules
	f.Rules = append([]execx.Rule{{Prefix: "nft -c -f " + root.firewallFile(), Err: errors.New("exit status 1")}}, rules...)
	err := virusScanStep(t, d, true)(ctx)
	if err == nil || !strings.Contains(err.Error(), "exit status 1") || errors.Is(err, errMailScanNotStopped) {
		t.Fatalf("firewall: err = %v", err)
	}
	if got := events.take(); !slices.Equal(got, []string{"stop scanner"}) {
		t.Errorf("firewall: events = %v", got)
	}
	if _, err := os.Stat(root.mailScanFlag()); !os.IsNotExist(err) {
		t.Errorf("firewall: the flag stays: %v", err)
	}
	if _, ok := d.mailScanService(ctx); ok {
		t.Error("firewall: the report has a scanner that is off")
	}

	// The firewall loads again. RefreshMail does not start the scanner or add the milter.
	f.Rules = rules
	f.Calls = nil
	if err := d.RefreshMail(ctx); err != nil {
		t.Fatal(err)
	}
	if len(server.milters()) != 0 || f.Called("systemctl --user --machine=cf-mail-scan@") {
		t.Errorf("refresh: milters = %v, calls = %v", server.milters(), f.Calls)
	}
	events.take()

	// The next start is a first start: a scanner that does not answer goes again.
	mailScanProbe = func(context.Context, *Deps) error { return errors.New("connection reset by peer") }
	if err := virusScanStep(t, d, true)(ctx); err == nil || !strings.Contains(err.Error(), "the virus scanner does not answer") {
		t.Fatalf("again: err = %v", err)
	}
	if got := events.take(); !slices.Equal(got, []string{"restart scanner", "stop scanner"}) {
		t.Errorf("again: events = %v", got)
	}
	if _, err := os.Stat(root.mailScanFlag()); !os.IsNotExist(err) {
		t.Errorf("again: the flag stays: %v", err)
	}

	// The scanner does not stop.
	f.Rules = append([]execx.Rule{{Prefix: "systemctl --user --machine=cf-mail-scan@ stop " + mailScanService, Err: errors.New("exit status 1")}}, rules...)
	if err := virusScanStep(t, d, true)(ctx); !errors.Is(err, errMailScanNotStopped) || !strings.Contains(err.Error(), "the virus scanner does not answer") {
		t.Fatalf("stop: err = %v", err)
	}
	if _, err := os.Stat(root.mailScanFlag()); err != nil {
		t.Errorf("stop: the flag: %v", err)
	}
	if len(server.milters()) != 0 {
		t.Errorf("stop: milters = %v", server.milters())
	}

	// The unit cannot go. The flag stays, so that the firewall keeps the rules of the scanner,
	// which systemd can start at the next boot.
	f.Rules = rules
	if err := virusScanStep(t, d, false)(ctx); err != nil {
		t.Fatal(err)
	}
	dir, _ := root.Host.UnitDir(host.MailScanUser)
	unit := filepath.Join(dir, mailScanUnit)
	f.Rules = append([]execx.Rule{{Prefix: "systemctl --user --machine=cf-mail-scan@ stop " + mailScanService, Do: func() error {
		// A directory that is not empty in place of the unit file: its removal fails.
		if err := os.Remove(unit); err != nil {
			return err
		}
		return os.MkdirAll(filepath.Join(unit, "x"), 0o755)
	}}}, rules...)
	if err := virusScanStep(t, d, true)(ctx); !errors.Is(err, errMailScanNotStopped) {
		t.Fatalf("unit: err = %v", err)
	}
	if _, err := os.Stat(root.mailScanFlag()); err != nil {
		t.Errorf("unit: the flag: %v", err)
	}
}

// With the virus scan already on, the step repairs the scanner and the milter. A scanner that
// does not answer in time does not stop the change of the other mail settings: the status
// report shows it. Other errors stop the step.
func TestAStepWithTheVirusScanOnRepairsTheScanner(t *testing.T) {
	d, f, server, events := mailScanDeps(t)
	ctx := context.Background()
	if err := virusScanStep(t, d, true)(ctx); err != nil {
		t.Fatal(err)
	}
	events.take()
	server.removeMilters()
	mailScanProbe = func(context.Context, *Deps) error {
		events.add("probe")
		return errors.New("connection reset by peer")
	}
	if err := virusScanStep(t, d, true)(ctx); err != nil {
		t.Fatal(err)
	}
	if got := events.take(); !slices.Equal(got, []string{"start scanner", "probe", "milter create", "reload"}) {
		t.Errorf("events = %v", got)
	}
	if len(server.milters()) != 1 {
		t.Errorf("milters = %v", server.milters())
	}

	f.Rules = append([]execx.Rule{{Prefix: "systemctl --user --machine=cf-mail-scan@ start " + mailScanService, Err: errors.New("exit status 1")}}, f.Rules...)
	if err := virusScanStep(t, d, true)(ctx); err == nil || !strings.Contains(err.Error(), "exit status 1") {
		t.Fatalf("start: err = %v", err)
	}
	if _, err := os.Stat(rootOf(d).mailScanFlag()); err != nil {
		t.Errorf("start: the flag: %v", err)
	}
	if len(server.milters()) != 1 {
		t.Errorf("start: milters = %v", server.milters())
	}
}

// The firewall refuses each connection of the scanner user, also a pull. For a new image, the
// scanner stops and the firewall has no rules of the scanner during the pull. After a pull
// that failed, the scanner starts again with its image.
func TestTheScannerGetsANewImageWithTheFirewallOpenOnlyForThePull(t *testing.T) {
	d, f, _, events := mailScanDeps(t)
	ctx := context.Background()
	if err := virusScanStep(t, d, true)(ctx); err != nil {
		t.Fatal(err)
	}
	events.take()
	missing, pullFails := true, false
	f.Rules = append([]execx.Rule{
		{Prefix: scannerPodman + "image exists", Do: func() error {
			if missing {
				return errors.New("exit status 1")
			}
			return nil
		}},
		{Prefix: scannerPodman + "pull --quiet", Do: func() error {
			b, _ := os.ReadFile(filepath.Join(rootOf(d).firewallDir(), mailFirewallFile))
			events.add("pull, scanner rules " + strconv.FormatBool(strings.Contains(string(b), "skuid 987")))
			if pullFails {
				return errors.New("exit status 125")
			}
			missing = false
			return nil
		}},
	}, f.Rules...)
	newImage := "ghcr.io/itbm-labs/scan:0.3.0"
	both(d, func(d *Deps) { d.ScanImage = newImage })
	if err := d.startMailScan(ctx); err != nil {
		t.Fatal(err)
	}
	if got := events.take(); !slices.Equal(got, []string{"stop scanner", "pull, scanner rules false", "restart scanner", "probe"}) {
		t.Errorf("events = %v", got)
	}
	if !f.Called(scannerPodman + "pull --quiet " + newImage) {
		t.Errorf("calls = %v", f.Calls)
	}
	dir, _ := rootOf(d).Host.UnitDir(host.MailScanUser)
	if unit, _ := os.ReadFile(filepath.Join(dir, mailScanUnit)); !strings.Contains(string(unit), "Image="+newImage) {
		t.Errorf("unit:\n%s", unit)
	}
	if rules := mailFirewallOf(t, d); !strings.Contains(rules, "meta skuid 987 jump refuse") {
		t.Errorf("the firewall has no rules for the scanner after the pull:\n%s", rules)
	}

	missing, pullFails = true, true
	both(d, func(d *Deps) { d.ScanImage = "ghcr.io/itbm-labs/scan:0.4.0" })
	if err := d.startMailScan(ctx); err == nil {
		t.Fatal("no error")
	}
	if got := events.take(); !slices.Equal(got, []string{"stop scanner", "pull, scanner rules false", "start scanner"}) {
		t.Errorf("events = %v", got)
	}
	if unit, _ := os.ReadFile(filepath.Join(dir, mailScanUnit)); !strings.Contains(string(unit), "Image="+newImage) {
		t.Errorf("the unit changed after a pull that failed:\n%s", unit)
	}
	if rules := mailFirewallOf(t, d); !strings.Contains(rules, "meta skuid 987 jump refuse") {
		t.Errorf("the firewall has no rules for the scanner after a pull that failed:\n%s", rules)
	}
}

// A fault of the scanner does not stop the mail server, the firewall or the certificate, and
// the milter stays: the mail server asks the senders to send again later. With the virus scan
// off, the agent removes a milter that stays.
func TestRefreshMailDoesTheScannerLast(t *testing.T) {
	d, f, server, events := mailScanDeps(t)
	ctx := context.Background()
	edge := d.Edge.(*fakeEdge)

	// A milter with no flag, for example from a job that stopped.
	server.objects = map[string]map[string]map[string]any{"x:MtaMilter": {"m1": {"id": "m1", "host": quadlet.ServiceAddress, "port": float64(quadlet.MailScanPort)}}}
	if err := d.RefreshMail(ctx); err != nil {
		t.Fatal(err)
	}
	if len(server.milters()) != 0 {
		t.Errorf("the milter with no scanner stays: %v", server.milters())
	}
	if f.Called("systemctl --user --machine=cf-mail-scan@") {
		t.Errorf("the agent started a scanner that is off: %v", f.Calls)
	}

	if err := virusScanStep(t, d, true)(ctx); err != nil {
		t.Fatal(err)
	}
	events.take()
	f.Calls = nil
	delete(edge.sites, mailRoute)
	mailScanProbe = func(context.Context, *Deps) error { return errors.New("connection reset by peer") }
	err := d.RefreshMail(ctx)
	if err == nil || !strings.Contains(err.Error(), "the virus scanner does not answer") {
		t.Fatalf("err = %v", err)
	}
	for _, want := range []string{"systemctl --user --machine=cf-mail@ start cf-mail.service", "nft -c -f " + rootOf(d).firewallFile()} {
		if !f.Called(want) && !f.Called(strings.Replace(want, " start ", " restart ", 1)) {
			t.Errorf("not called: %s\ncalls: %v", want, f.Calls)
		}
	}
	if _, ok := edge.sites[mailRoute]; !ok {
		t.Error("the edge proxy has no route for the mail host name")
	}
	if got := events.take(); !slices.Contains(got, "start scanner") || slices.Contains(got, "milter destroy") || slices.Contains(got, "stop scanner") {
		t.Errorf("events = %v", got)
	}
	if len(server.milters()) != 1 {
		t.Errorf("milters = %v", server.milters())
	}
}

// hookEdge is an edge proxy that runs a function before the first change of a route.
type hookEdge struct {
	Edge
	once   *sync.Once
	before func()
}

func (e hookEdge) Apply(ctx context.Context, s caddy.Site) error {
	e.once.Do(e.before)
	return e.Edge.Apply(ctx, s)
}

// A job step "Set virus scan" can change the virus scan while RefreshMail operates. Then
// RefreshMail uses the virus scan of the step, in both directions.
func TestRefreshMailUsesTheVirusScanOfAStepThatChangesIt(t *testing.T) {
	for _, on := range []bool{true, false} {
		t.Run("on "+strconv.FormatBool(on), func(t *testing.T) {
			d, _, server, events := mailScanDeps(t)
			ctx := context.Background()
			if !on {
				if err := virusScanStep(t, d, true)(ctx); err != nil {
					t.Fatal(err)
				}
				events.take()
			}
			d.Edge = hookEdge{Edge: d.Edge, once: &sync.Once{}, before: func() {
				if err := virusScanStep(t, d, on)(ctx); err != nil {
					t.Error(err)
				}
				events.add("step done")
			}}
			if err := d.RefreshMail(ctx); err != nil {
				t.Fatal(err)
			}
			got := events.take()
			after := got[slices.Index(got, "step done")+1:]
			want := 0
			if on {
				want = 1
			}
			if milters := server.milters(); len(milters) != want {
				t.Errorf("milters = %v, events = %v", milters, got)
			}
			if _, err := os.Stat(rootOf(d).mailScanFlag()); (err == nil) != on {
				t.Errorf("the flag: %v", err)
			}
			if on && !slices.Equal(after, []string{"start scanner", "probe"}) || !on && len(after) != 0 {
				t.Errorf("events after the step = %v", after)
			}
		})
	}
}

// The step "Set virus scan" and the part of RefreshMail for the virus scan each have the lock
// for all their changes.
func TestTheChangesOfTheVirusScanHaveTheLock(t *testing.T) {
	d, _, _, events := mailScanDeps(t)
	ctx := context.Background()
	events.watch(func(event string) {
		if d.mailScanMu.TryLock() {
			d.mailScanMu.Unlock()
			t.Errorf("%s with no lock", event)
		}
	})
	for _, on := range []bool{true, false, true} {
		if err := virusScanStep(t, d, on)(ctx); err != nil {
			t.Fatal(err)
		}
	}
	if err := d.refreshMailScan(ctx); err != nil {
		t.Fatal(err)
	}
	if got := events.take(); len(got) < 10 {
		t.Errorf("events = %v", got)
	}
}

// The status report has the scanner only while the virus scan is on. A scanner that does not
// operate makes the server degraded. systemd shows the container as active as soon as it runs,
// so the report also asks the milter.
func TestTheReportHasTheVirusScanner(t *testing.T) {
	d, f, _, _ := mailScanDeps(t)
	ctx := context.Background()
	if _, ok := d.mailScanService(ctx); ok {
		t.Error("the report has a scanner that is off")
	}
	if err := virusScanStep(t, d, true)(ctx); err != nil {
		t.Fatal(err)
	}
	s, ok := d.mailScanService(ctx)
	if !ok || s.Name != "mail-virus-scan" || s.State != "stopped" || s.Optional || !strings.Contains(s.Detail, "journalctl _SYSTEMD_USER_UNIT=cf-mail-scan.service -n 50") {
		t.Errorf("stopped: %+v, %v", s, ok)
	}
	f.Rules = append([]execx.Rule{{Prefix: "systemctl --user --machine=cf-mail-scan@ is-active cf-mail-scan.service", Output: "active\n"}}, f.Rules...)
	if s, ok := d.mailScanService(ctx); !ok || s != (panel.Service{Name: "mail-virus-scan", State: "running"}) {
		t.Errorf("running: %+v, %v", s, ok)
	}
	var r panel.Report
	d.FillReport(ctx, &r)
	if !slices.Contains(r.Services, panel.Service{Name: "mail-virus-scan", State: "running"}) {
		t.Errorf("services = %+v", r.Services)
	}
	// A connection that does not answer, as from a scanner that hangs: the report waits
	// at most mailScanReportWait for the milter.
	mailScanProbe = func(ctx context.Context, d *Deps) error { return d.milterAnswers(ctx) }
	d.Gate = silentGate{Gate: d.Gate}
	start := time.Now()
	if s, ok := d.mailScanService(ctx); !ok || s.State != "stopped" || !strings.Contains(s.Detail, "journalctl") {
		t.Errorf("active with no answer: %+v, %v", s, ok)
	}
	if took := time.Since(start); took > mailScanReportWait+time.Second {
		t.Errorf("the report waited %v for the milter", took)
	}
}

// silentGate is a root helper that gives a connection that accepts each message and never
// answers.
type silentGate struct {
	gate.Gate
}

func (g silentGate) Dial(context.Context, string) (net.Conn, error) {
	a, b := net.Pipe()
	go func() { _, _ = io.Copy(io.Discard, b) }()
	return a, nil
}

// The signatures update every 3 hours only while the virus scan is on.
func TestUpdateMailSignatures(t *testing.T) {
	d, f, _, _ := mailScanDeps(t)
	ctx := context.Background()
	d.UpdateMailSignatures(ctx)
	if f.Called("systemctl --user --machine=cf-scan@ start cf-scan-update.service") {
		t.Error("the signatures update with the virus scan off")
	}
	if err := os.WriteFile(rootOf(d).mailScanFlag(), []byte("on\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	d.UpdateMailSignatures(ctx)
	if !f.Called("systemctl --user --machine=cf-scan@ start cf-scan-update.service") {
		t.Errorf("calls = %v", f.Calls)
	}
}

// The root helper refuses the virus scan on a server with no mail server and with no image of
// the malware scanner. The worker cannot run a program as the scanner user.
func TestTheRootHelperChecksTheVirusScan(t *testing.T) {
	d := mailDeps(t)
	ctx := context.Background()
	both(d, func(d *Deps) { d.ScanImage = scanImage })
	if _, err := d.setMailScan(ctx, true); err == nil || err.Error() != ErrNoMail.Error() {
		t.Errorf("no mail server: %v", err)
	}
	if err := virusScanStepErr(d, true); !errors.Is(err, ErrNoMail) {
		t.Errorf("the step with no mail server: %v", err)
	}
	if _, err := d.prepareMail(ctx, mailHost); err != nil {
		t.Fatal(err)
	}
	both(d, func(d *Deps) { d.ScanImage = "" })
	if _, err := d.setMailScan(ctx, true); err == nil || !strings.Contains(err.Error(), "no malware scanner image") {
		t.Errorf("no image: %v", err)
	}
	// Off with no scanner user is not an error.
	if _, err := d.setMailScan(ctx, false); err != nil {
		t.Errorf("off: %v", err)
	}
}

// virusScanStepErr runs the step "Set virus scan" of a job.
func virusScanStepErr(d *Deps, on bool) error {
	job, err := d.SetMailSettings(&agentv1.SetMailSettingsRequest{JobId: jobID, SpamScore: 5, VirusScan: on})
	if err != nil {
		return err
	}
	return job.Steps[2].Do(context.Background())
}

// The worker can only examine and pull the image of the malware scanner as the scanner user,
// and manage its unit.
func TestThePolicyOfTheScannerUser(t *testing.T) {
	d, _ := boundary(t)
	for _, command := range []string{
		mailScanPodman + "image exists " + scanImage,
		mailScanPodman + "pull --quiet " + scanImage,
		"systemctl --user --machine=cf-mail-scan@ stop cf-mail-scan.service",
	} {
		if _, err := d.Run.Run(context.Background(), words(command)[0], words(command)[1:]...); err != nil {
			t.Errorf("%s: %v", command, err)
		}
	}
	for _, command := range []string{
		mailScanPodman + "image exists " + mailImage,
		mailScanPodman + "pull --quiet " + webmailImage,
		mailScanPodman + "image exists",
		mailScanPodman + "run --rm " + scanImage,
		"runuser -u cf-mail-scan -- env XDG_RUNTIME_DIR=/run/user/983 podman image exists " + scanImage,
		"runuser -u cf-mail-scan -- clamscan /",
	} {
		if _, err := d.Run.Run(context.Background(), words(command)[0], words(command)[1:]...); err == nil {
			t.Errorf("the root helper ran %s", command)
		}
	}
}

// fakeMilter answers the option negotiation of the milter protocol as clamav-milter does.
func fakeMilter(conn net.Conn, answer []byte) {
	defer conn.Close()
	head := make([]byte, 5)
	if _, err := io.ReadFull(conn, head); err != nil || head[4] != 'O' {
		return
	}
	if _, err := io.CopyN(io.Discard, conn, int64(binary.BigEndian.Uint32(head)-1)); err != nil {
		return
	}
	_, _ = conn.Write(answer)
	_, _ = io.Copy(io.Discard, conn)
}

func TestMilterHandshake(t *testing.T) {
	ok := []byte{0, 0, 0, 13, 'O', 0, 0, 0, 6, 0, 0, 0, 0x11, 0, 0, 0x01, 0x7f}
	for name, c := range map[string]struct {
		answer []byte
		ok     bool
	}{
		"clamav-milter":       {ok, true},
		"no answer":           {nil, false},
		"a different command": {[]byte{0, 0, 0, 13, 'Y', 0, 0, 0, 6, 0, 0, 0, 0, 0, 0, 0, 0}, false},
		"a short answer":      {ok[:9], false},
		"a very long answer":  {[]byte{0, 0x10, 0, 0, 'O'}, false},
	} {
		client, server := net.Pipe()
		go fakeMilter(server, c.answer)
		_ = client.SetDeadline(time.Now().Add(5 * time.Second))
		err := milterHandshake(client)
		client.Close()
		if (err == nil) != c.ok {
			t.Errorf("%s: err = %v", name, err)
		}
	}
}
