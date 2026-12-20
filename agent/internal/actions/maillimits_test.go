package actions

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/mailcluster"
)

func domainLimits(domain string, mailbox, total int32) *agentv1.MailDomainLimits {
	return &agentv1.MailDomainLimits{Domain: domain, MailboxPerHour: mailbox, DomainPerHour: total}
}

func TestTheSendingLimitsCheckTheirValues(t *testing.T) {
	d := mailDeps(t)
	many := make([]*agentv1.MailDomainLimits, MaxMailLimitDomains+1)
	for i := range many {
		many[i] = domainLimits(fmt.Sprintf("d%d.example", i), 10, 0)
	}
	tiers := make([]*agentv1.MailDomainLimits, 101)
	for i := range tiers {
		tiers[i] = domainLimits(fmt.Sprintf("d%d.example", i), int32(i+1), 0)
	}
	for name, req := range map[string]*agentv1.SetMailLimitsRequest{
		"a domain with a space":           {Domains: []*agentv1.MailDomainLimits{domainLimits("a b.example", 10, 0)}},
		"a domain in upper case":          {Domains: []*agentv1.MailDomainLimits{domainLimits("Acme.example", 10, 0)}},
		"no domain":                       {Domains: []*agentv1.MailDomainLimits{domainLimits("", 10, 0)}},
		"a negative limit of the server":  {ServerPerHour: -1},
		"a limit of the server too large": {ServerPerHour: 1000001},
		"a negative limit of a mailbox":   {Domains: []*agentv1.MailDomainLimits{domainLimits("acme.example", -1, 10)}},
		"a limit of a domain too large":   {Domains: []*agentv1.MailDomainLimits{domainLimits("acme.example", 10, 1000001)}},
		"a domain with no limit":          {Domains: []*agentv1.MailDomainLimits{domainLimits("acme.example", 0, 0)}},
		"a domain two times":              {Domains: []*agentv1.MailDomainLimits{domainLimits("acme.example", 10, 0), domainLimits("acme.example", 0, 20)}},
		"too many domains":                {Domains: many},
		"too many different limits":       {Domains: tiers},
	} {
		if _, err := d.SetMailLimits(req); err == nil {
			t.Errorf("SetMailLimits accepted %s", name)
		}
	}
	for name, req := range map[string]*agentv1.SetMailLimitsRequest{
		"no limits":          {},
		"limits":             {ServerPerHour: 5000, Domains: []*agentv1.MailDomainLimits{domainLimits("acme.example", 200, 0), domainLimits("shop.example", 0, 1000)}},
		"the largest limits": {ServerPerHour: 1000000, Domains: append(many[:MaxMailLimitDomains-1], domainLimits("acme.example", 1000000, 1000000))},
	} {
		job, err := d.SetMailLimits(req)
		if err != nil || job.Key != mailKey || len(job.Steps) != 1 || job.Steps[0].Name != "Set sending limits" {
			t.Errorf("%s: %+v, err %v", name, job, err)
		}
	}
}

func TestTheSendingLimitsJob(t *testing.T) {
	d := mailDeps(t)
	ctx := context.Background()
	job, err := d.SetMailLimits(&agentv1.SetMailLimitsRequest{JobId: jobID, ServerPerHour: 5000, Domains: []*agentv1.MailDomainLimits{
		domainLimits("acme.example.com", 200, 1000), domainLimits("shop.example", 50, 0),
	}})
	if err != nil {
		t.Fatal(err)
	}
	if err := job.Steps[0].Do(ctx); !errors.Is(err, ErrNoMail) {
		t.Fatalf("a server with no mail server: %v", err)
	}
	if _, err := d.prepareMail(ctx, mailHost); err != nil {
		t.Fatal(err)
	}
	server := &fakeMailServer{events: &eventLog{}}
	srv := httptest.NewServer(server)
	defer srv.Close()
	both(d, func(d *Deps) { d.MailURL = srv.URL })
	check := func() {
		t.Helper()
		if err := job.Steps[0].Do(ctx); err != nil {
			t.Fatal(err)
		}
		var throttles, entries []string
		for _, o := range server.objects["x:MtaInboundThrottle"] {
			throttles = append(throttles, fmt.Sprint(o["description"]))
		}
		for _, o := range server.objects["x:MemoryLookupKeyValue"] {
			entries = append(entries, fmt.Sprintf("%v %v=%v", o["namespace"], o["key"], o["value"]))
		}
		slices.Sort(throttles)
		slices.Sort(entries)
		if want := []string{"cf-send-domain-1000", "cf-send-mailbox-200", "cf-send-mailbox-50", "cf-send-server"}; !slices.Equal(throttles, want) {
			t.Errorf("throttles %q", throttles)
		}
		if want := []string{"cf-send-domain @acme.example.com=1000", "cf-send-mailbox @acme.example.com=200", "cf-send-mailbox @shop.example=50"}; !slices.Equal(entries, want) {
			t.Errorf("entries %q", entries)
		}
		if got := server.events.take(); !slices.Equal(got, []string{"reload", "reload"}) {
			t.Errorf("reloads %q", got)
		}
	}
	check()

	// A member of a mail cluster applies the limits too: they are in the store that all the
	// members share.
	var keys mailNodeKeys
	if _, keys.WireGuardKey, err = mailcluster.NewWireGuardKey(); err != nil {
		t.Fatal(err)
	}
	_, keys.KeepKey, _ = mailcluster.NewKey()
	_, keys.NodeKey, _ = mailcluster.NewKey()
	cluster, err := json.Marshal(mailClusterOf(t, keys))
	if err != nil {
		t.Fatal(err)
	}
	file := rootOf(d).mailClusterFile()
	if err := os.MkdirAll(filepath.Dir(file), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(file, cluster, 0o600); err != nil {
		t.Fatal(err)
	}
	if info, err := d.mailInfo(ctx); err != nil || info.Cluster == nil {
		t.Fatalf("the server is not a member of a cluster: %+v, err %v", info, err)
	}
	server.objects = nil
	check()
}
