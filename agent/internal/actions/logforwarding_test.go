package actions

import (
	"bytes"
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/logship"
)

const forwarderID = "01JBQ3Z5K8N6T4W2X9Y7R5P3F1"

func lokiForwarder() *agentv1.LogForwarder {
	return &agentv1.LogForwarder{
		Id: forwarderID, Kind: logship.KindLoki, Url: "https://logs-prod-012.grafana.net/loki/api/v1/push",
		Sources: []string{"access", "error"}, Enabled: true,
		Credentials: &agentv1.LogForwarderCredentials{Username: "123456", Password: "glc_secret"},
	}
}

func logForwardingRequest(f ...*agentv1.LogForwarder) *agentv1.SetLogForwardingRequest {
	return &agentv1.SetLogForwardingRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", WebsiteName: "acme.example", Forwarders: f}
}

// logShip gives the worker a log forwarding that keeps its files in a directory of the test.
// The manager does not run, so it starts no forwarder.
func logShip(t *testing.T, d *Deps) string {
	t.Helper()
	dir := filepath.Join(t.TempDir(), "logship")
	d.LogShip = &logship.Manager{Dir: dir, Hostname: "web-1"}
	return dir
}

func TestSetLogForwardingSavesTheForwardersOfAWebsite(t *testing.T) {
	d, _, _ := deps(t)
	dir := logShip(t, d)
	// The website is not on this server: the job fails, and saves nothing.
	if err := run(t)(d.SetLogForwarding(logForwardingRequest(lokiForwarder()))); !errors.Is(err, ErrUnknownWebsite) {
		t.Errorf("an unknown website: %v", err)
	}
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	job, err := d.SetLogForwarding(logForwardingRequest(lokiForwarder()))
	if err != nil {
		t.Fatal(err)
	}
	if job.Key != websiteID || len(job.Steps) != 1 || job.Steps[0].Name != "Save the log forwarders" {
		t.Errorf("job = %+v", job)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(dir, websiteID+".json")
	fi, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	if fi.Mode().Perm() != 0o600 {
		t.Errorf("mode = %v", fi.Mode().Perm())
	}
	if b, _ := os.ReadFile(path); !bytes.Contains(b, []byte(`"password":"glc_secret"`)) || !bytes.Contains(b, []byte(`"unixUser":"acme_x7k2"`)) {
		t.Errorf("file = %s", b)
	}
	// An empty list removes the file.
	if err := run(t)(d.SetLogForwarding(logForwardingRequest())); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(path); !os.IsNotExist(err) {
		t.Errorf("the file is there: %v", err)
	}
	// The removal of the website removes its forwarders.
	if err := run(t)(d.SetLogForwarding(logForwardingRequest(lokiForwarder()))); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.DeleteWebsite(&agentv1.DeleteWebsiteRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2"})); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(path); !os.IsNotExist(err) {
		t.Errorf("the file is there after the removal of the website: %v", err)
	}
}

func TestSetLogForwardingRefusesBadValues(t *testing.T) {
	d, _, _ := deps(t)
	logShip(t, d)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	for name, change := range map[string]func(*agentv1.SetLogForwardingRequest){
		"website name":       func(r *agentv1.SetLogForwardingRequest) { r.WebsiteName = "acme example" },
		"Unix user of other": func(r *agentv1.SetLogForwardingRequest) { r.UnixUser = "other_a1b2" },
		"Unix user":          func(r *agentv1.SetLogForwardingRequest) { r.UnixUser = "root" },
		"private address":    func(r *agentv1.SetLogForwardingRequest) { r.Forwarders[0].Url = "https://10.0.0.7/loki/api/v1/push" },
		"loopback address":   func(r *agentv1.SetLogForwardingRequest) { r.Forwarders[0].Url = "https://[::1]/loki/api/v1/push" },
		"plain HTTP": func(r *agentv1.SetLogForwardingRequest) {
			r.Forwarders[0].Url = "http://loki.example.com/loki/api/v1/push"
		},
		"kind":   func(r *agentv1.SetLogForwardingRequest) { r.Forwarders[0].Kind = "datadog" },
		"source": func(r *agentv1.SetLogForwardingRequest) { r.Forwarders[0].Sources = []string{"debug"} },
		"password with no user": func(r *agentv1.SetLogForwardingRequest) {
			r.Forwarders[0].Credentials.Username = ""
		},
		"too many": func(r *agentv1.SetLogForwardingRequest) {
			for range 10 {
				r.Forwarders = append(r.Forwarders, lokiForwarder())
			}
		},
	} {
		req := logForwardingRequest(lokiForwarder())
		change(req)
		if _, err := d.SetLogForwarding(req); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func TestAnAgentWithNoLogForwarding(t *testing.T) {
	d, _, _ := deps(t)
	if err := run(t)(d.CreateWebsite(&agentv1.WebsiteRequest{JobId: jobID, Website: website("ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1")})); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.SetLogForwarding(logForwardingRequest(lokiForwarder()))); !errors.Is(err, errNoLogShip) {
		t.Errorf("set: %v", err)
	}
	st, err := d.GetLogForwarding(context.Background(), &agentv1.GetLogForwardingRequest{WebsiteId: websiteID})
	if err != nil || len(st.GetForwarders()) != 0 {
		t.Errorf("get: %v %v", st, err)
	}
	// The removal of a website does not need the log forwarding.
	if err := run(t)(d.DeleteWebsite(&agentv1.DeleteWebsiteRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2"})); err != nil {
		t.Fatal(err)
	}
}

func TestGetLogForwardingRefusesABadID(t *testing.T) {
	d, _, _ := deps(t)
	logShip(t, d)
	var invalid *InvalidError
	if _, err := d.GetLogForwarding(context.Background(), &agentv1.GetLogForwardingRequest{WebsiteId: "../x"}); !errors.As(err, &invalid) {
		t.Errorf("err = %v", err)
	}
	// A website with no forwarders that are on has no states.
	st, err := d.GetLogForwarding(context.Background(), &agentv1.GetLogForwardingRequest{WebsiteId: websiteID})
	if err != nil || len(st.GetForwarders()) != 0 {
		t.Errorf("get: %v %v", st, err)
	}
}

func TestTestLogForwarder(t *testing.T) {
	d, _, _ := deps(t)
	ctx := context.Background()
	req := &agentv1.TestLogForwarderRequest{WebsiteId: websiteID, WebsiteName: "acme.example", Forwarder: lokiForwarder()}
	var invalid *InvalidError
	if _, err := d.TestLogForwarder(ctx, &agentv1.TestLogForwarderRequest{WebsiteId: websiteID, WebsiteName: "acme.example"}); !errors.As(err, &invalid) {
		t.Errorf("no forwarder: %v", err)
	}
	if _, err := d.TestLogForwarder(ctx, req); !errors.Is(err, errNoLogShip) {
		t.Errorf("no log forwarding: %v", err)
	}
	logShip(t, d)
	bad := &agentv1.TestLogForwarderRequest{WebsiteId: websiteID, WebsiteName: "acme example", Forwarder: lokiForwarder()}
	if _, err := d.TestLogForwarder(ctx, bad); !errors.As(err, &invalid) {
		t.Errorf("bad website name: %v", err)
	}
	bad = &agentv1.TestLogForwarderRequest{WebsiteId: websiteID, WebsiteName: "acme.example", Forwarder: lokiForwarder()}
	bad.Forwarder.Url = "https://127.0.0.1/loki/api/v1/push"
	if _, err := d.TestLogForwarder(ctx, bad); !errors.As(err, &invalid) {
		t.Errorf("a loopback address: %v", err)
	}
	// The destination does not answer: the result has the error, and the error does not have
	// the password. Go does not ask DNS for a name in .onion (RFC 7686), so the test needs no
	// network.
	req.Forwarder.Url = "https://logs.example.onion/loki/api/v1/push"
	res, err := d.TestLogForwarder(ctx, req)
	if err != nil {
		t.Fatal(err)
	}
	if res.GetError() == "" || strings.Contains(res.GetError(), "glc_secret") {
		t.Errorf("result = %q", res.GetError())
	}
}

func TestFollowContainerLogRunsAsTheWebsiteUser(t *testing.T) {
	d, f, _ := deps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: "runuser -u acme_x7k2 -- ", Output: `{"at":"2026-11-29T10:00:00Z","source":"output","text":"hello"}` + "\n"})
	var out bytes.Buffer
	if err := d.FollowContainerLog(context.Background(), "acme_x7k2", &out); err != nil {
		t.Fatal(err)
	}
	want := "runuser -u acme_x7k2 -- " + d.agentBinary() + " log-follow " + d.logFile("acme_x7k2")
	if !f.Called(want) {
		t.Errorf("calls = %v, want %s", f.Calls, want)
	}
	if !strings.Contains(out.String(), `"text":"hello"`) {
		t.Errorf("out = %q", out.String())
	}
	if err := d.FollowContainerLog(context.Background(), "root", &out); err == nil {
		t.Error("root is accepted")
	}
}
