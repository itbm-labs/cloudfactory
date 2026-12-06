package actions

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/host"
)

const (
	storageID   = "01JBQ3Z5K8N6T4W2X9Y7R5P3S1"
	storageKey1 = "01jbq3z5k8n6t4w2x9y7r5p3s1"
	storageID2  = "01JBQ3Z5K8N6T4W2X9Y7R5P3S2"
)

func storageInstance(id string, port int32) *agentv1.StorageInstance {
	return &agentv1.StorageInstance{Id: id, Customer: customerID, Port: port,
		Limits: &agentv1.StorageLimits{Vcpus: 1, MemoryBytes: 512 << 20, DiskBytes: 10 << 30}}
}

func storageSystemctl(key string) string {
	return "systemctl --user --machine=" + host.StorageInstanceUser(key) + "@ "
}

func TestSetStorageServerGivesTheHostNameToTheEdgeProxy(t *testing.T) {
	d, _, edge := deps(t)
	d.Certificate = func(context.Context, string) (time.Time, error) { return time.Now().Add(time.Hour), nil }
	if err := run(t)(d.SetStorageServer(&agentv1.SetStorageServerRequest{JobId: jobID, Hostname: "s3.example.net"})); err != nil {
		t.Fatal(err)
	}
	site := edge.sites[storageRoute]
	if len(site.Hosts) != 1 || site.Hosts[0] != "s3.example.net" || site.Page != storagePage {
		t.Errorf("edge route: %+v", site)
	}
	if st, err := d.State.Storage(); err != nil || st.Hostname != "s3.example.net" {
		t.Errorf("state: %+v %v", st, err)
	}
	// A new host name replaces the route.
	if err := run(t)(d.SetStorageServer(&agentv1.SetStorageServerRequest{JobId: jobID, Hostname: "s3-new.example.net"})); err != nil {
		t.Fatal(err)
	}
	if site := edge.sites[storageRoute]; site.Hosts[0] != "s3-new.example.net" || len(edge.sites) != 1 {
		t.Errorf("edge routes: %+v", edge.sites)
	}
	if _, err := d.SetStorageServer(&agentv1.SetStorageServerRequest{JobId: jobID, Hostname: "s3.example.net\nevil"}); err == nil {
		t.Error("a host name with a line break")
	}
}

func TestSetStorageServerFailsWithNoCertificate(t *testing.T) {
	d, _, _ := deps(t)
	wait := storageCertificateWait
	storageCertificateWait = 0
	t.Cleanup(func() { storageCertificateWait = wait })
	d.Certificate = func(context.Context, string) (time.Time, error) { return time.Time{}, errNoCertificate }
	err := run(t)(d.SetStorageServer(&agentv1.SetStorageServerRequest{JobId: jobID, Hostname: "s3.example.net"}))
	if err == nil || !strings.Contains(err.Error(), "no TLS certificate for s3.example.net") {
		t.Errorf("error: %v", err)
	}
}

func TestSetStorageInstanceStartsSeaweedFSInItsOwnSandbox(t *testing.T) {
	d, f, _ := deps(t)
	var checked []int
	d.Health = func(_ context.Context, port int, _ string) (int, error) {
		checked = append(checked, port)
		return 403, nil
	}
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000)})); err != nil {
		t.Fatal(err)
	}
	account := host.StorageInstanceUser(storageKey1)
	root := rootOf(d)
	unit := unitFile(t, d, account, "cf-storage-"+storageKey1+".container")
	for _, line := range []string{
		"PublishPort=169.254.77.1:18000:8333\n",
		"UserNS=keep-id:uid=999,gid=999\n",
		"ReadOnly=true\n",
		"DropCapability=all\n",
		"MemoryMax=536870912\n",
		"CPUQuota=100%\n",
		"Volume=" + root.storageDataDir(storageKey1) + ":/data:Z\n",
		"Volume=" + root.storageConfigDir(storageKey1) + ":/etc/cloudfactory-s3:ro\n",
		" -s3.config=/etc/cloudfactory-s3/s3.json ",
		" -master.volumeSizeLimitMB=640 ",
		" -s3.iam=false -iam=false ",
		" -iam=false -webdav=false -sftp=false\n",
		"Label=io.cloudfactory.customer=" + customerKey + "\n",
	} {
		if !strings.Contains(unit, line) {
			t.Errorf("the unit has no %q:\n%s", line, unit)
		}
	}
	// The user manager of the user starts before the unit. The UID of the user is in the range
	// of the users of the database servers: the firewall refuses its connections.
	if !f.Called("systemctl start user@10501.service") || !f.Called(storageSystemctl(storageKey1)+"restart cf-storage-"+storageKey1+".service") {
		t.Errorf("calls: %q", f.Calls)
	}
	// The first identity file has only the identity of the agent.
	identities := filepath.Join(root.storageConfigDir(storageKey1), "s3.json")
	agent, err := root.readStorageAgentKey(storageKey1)
	if err != nil {
		t.Fatal(err)
	}
	b, err := os.ReadFile(identities)
	if err != nil || string(b) != storageIdentities(agent, nil, nil) {
		t.Fatalf("identities: %q %v", b, err)
	}
	if fi, _ := os.Stat(identities); fi.Mode().Perm() != 0o640 || !f.Called("chown root:"+account+" "+identities) {
		t.Errorf("identity file mode %v, calls %q", fi.Mode().Perm(), f.Calls)
	}
	if len(checked) == 0 || checked[0] != 18000 {
		t.Errorf("checks: %v", checked)
	}
	if r, ok, err := d.State.StorageInstance(storageKey1); err != nil || !ok || r.Port != 18000 || r.Customer != customerKey {
		t.Errorf("state: %+v %v %v", r, ok, err)
	}

	// The same limits again: no restart, and the keys stay.
	if err := os.WriteFile(identities, []byte(`{"identities": [{"name": "x"}]}`), 0o640); err != nil {
		t.Fatal(err)
	}
	f.Calls = nil
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000)})); err != nil {
		t.Fatal(err)
	}
	if f.Called(storageSystemctl(storageKey1)+"restart") || !f.Called(storageSystemctl(storageKey1)+"start cf-storage-"+storageKey1+".service") {
		t.Errorf("calls: %q", f.Calls)
	}
	if b, _ := os.ReadFile(identities); !strings.Contains(string(b), `"x"`) {
		t.Errorf("the agent wrote the identities again: %s", b)
	}
	// New limits restart SeaweedFS.
	larger := storageInstance(storageID, 18000)
	larger.Limits.MemoryBytes = 1 << 30
	f.Calls = nil
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: larger})); err != nil {
		t.Fatal(err)
	}
	if !f.Called(storageSystemctl(storageKey1)+"restart") || !strings.Contains(unitFile(t, d, account, "cf-storage-"+storageKey1+".container"), "MemoryMax=1073741824\n") {
		t.Errorf("calls: %q", f.Calls)
	}
}

func TestSetStorageInstanceRefusesBadValues(t *testing.T) {
	d, f, _ := deps(t)
	for name, change := range map[string]func(*agentv1.StorageInstance){
		"no ID":               func(s *agentv1.StorageInstance) { s.Id = "" },
		"an ID with a path":   func(s *agentv1.StorageInstance) { s.Id = "../../etc" },
		"no customer":         func(s *agentv1.StorageInstance) { s.Customer = "" },
		"a customer path":     func(s *agentv1.StorageInstance) { s.Customer = "../x" },
		"a port of a website": func(s *agentv1.StorageInstance) { s.Port = 20000 },
		"the SSH port":        func(s *agentv1.StorageInstance) { s.Port = 22 },
		"too little memory":   func(s *agentv1.StorageInstance) { s.Limits.MemoryBytes = 1 << 20 },
		"a small disk":        func(s *agentv1.StorageInstance) { s.Limits.DiskBytes = 1 << 20 },
		"a limit below 0":     func(s *agentv1.StorageInstance) { s.Limits.Vcpus = -1 },
	} {
		s := storageInstance(storageID, 18000)
		change(s)
		if _, err := d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: s}); err == nil {
			t.Errorf("%s: the agent accepted the storage instance", name)
		}
	}
	if len(f.Calls) != 0 {
		t.Errorf("calls: %q", f.Calls)
	}
	// Two storage instances cannot have the same port, and a port does not change.
	d.Health = func(context.Context, int, string) (int, error) { return 403, nil }
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000)})); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID2, 18000)})); err == nil || !strings.Contains(err.Error(), "has the port 18000") {
		t.Errorf("same port: %v", err)
	}
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18001)})); err == nil {
		t.Error("a new port for a storage instance")
	}
}

func TestSetStorageInstanceFailsWhenSeaweedFSDoesNotAnswer(t *testing.T) {
	d, _, _ := deps(t)
	d.ReadyTimeout = time.Millisecond
	d.Health = func(context.Context, int, string) (int, error) { return 502, nil }
	err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000)}))
	if err == nil || !strings.Contains(err.Error(), "did not answer") {
		t.Errorf("error: %v", err)
	}
}

func TestSetStorageInstanceKeepsTheOldLimitsWhenTheChangeFails(t *testing.T) {
	d, _, _ := deps(t)
	d.ReadyTimeout = time.Millisecond
	account := host.StorageInstanceUser(storageKey1)
	// SeaweedFS does not answer with the new memory limit.
	d.Health = func(context.Context, int, string) (int, error) {
		if strings.Contains(unitFile(t, d, account, "cf-storage-"+storageKey1+".container"), "MemoryMax=1073741824\n") {
			return 502, nil
		}
		return 403, nil
	}
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000)})); err != nil {
		t.Fatal(err)
	}
	larger := storageInstance(storageID, 18000)
	larger.Limits.MemoryBytes = 1 << 30
	err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: larger}))
	if err == nil || !strings.Contains(err.Error(), "did not answer") {
		t.Fatalf("error: %v", err)
	}
	// The agent and the panel keep the old limits, and SeaweedFS operates with them.
	if r, _, _ := d.State.StorageInstance(storageKey1); r.MemoryBytes != 512<<20 {
		t.Errorf("state: %+v", r)
	}
	if unit := unitFile(t, d, account, "cf-storage-"+storageKey1+".container"); !strings.Contains(unit, "MemoryMax=536870912\n") {
		t.Errorf("unit:\n%s", unit)
	}
}

// The job can fail because its own time ended. The restore of the old limits then has its own
// time.
func TestSetStorageInstanceKeepsTheOldLimitsWhenTheJobTimeEnds(t *testing.T) {
	d, _, _ := deps(t)
	account := host.StorageInstanceUser(storageKey1)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	restored := false
	d.Health = func(check context.Context, _ int, _ string) (int, error) {
		if err := check.Err(); err != nil {
			return 0, err
		}
		if strings.Contains(unitFile(t, d, account, "cf-storage-"+storageKey1+".container"), "MemoryMax=1073741824\n") {
			cancel()
			return 502, nil
		}
		restored = ctx.Err() != nil
		return 403, nil
	}
	if err := d.ensureStorageInstance(context.Background(), storageKey1, StorageRecord{Customer: customerKey, Port: 18000, VCPUs: 1, MemoryBytes: 512 << 20, DiskBytes: 10 << 30}); err != nil {
		t.Fatal(err)
	}
	err := d.ensureStorageInstance(ctx, storageKey1, StorageRecord{Customer: customerKey, Port: 18000, VCPUs: 1, MemoryBytes: 1 << 30, DiskBytes: 10 << 30})
	if !errors.Is(err, context.Canceled) || !restored {
		t.Fatalf("restored %v, error: %v", restored, err)
	}
	if r, _, _ := d.State.StorageInstance(storageKey1); r.MemoryBytes != 512<<20 {
		t.Errorf("state: %+v", r)
	}
	if unit := unitFile(t, d, account, "cf-storage-"+storageKey1+".container"); !strings.Contains(unit, "MemoryMax=536870912\n") {
		t.Errorf("the unit keeps the new limits:\n%s", unit)
	}
}

// A new gVisor platform restarts the storage instances with units for that platform.
func TestConfigureHostRestartsTheStorageInstances(t *testing.T) {
	d, f, _ := deps(t)
	both(d, func(d *Deps) { d.Gvisor.Platform = "kvm" })
	d.Health = func(context.Context, int, string) (int, error) { return 403, nil }
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000)})); err != nil {
		t.Fatal(err)
	}
	rootOf(d).SavePlatform = func(string) error { return nil }
	f.Calls = nil
	if err := run(t)(d.ConfigureHost(&agentv1.ConfigureHostRequest{JobId: jobID2, GvisorPlatform: "systrap"})); err != nil {
		t.Fatal(err)
	}
	unit := unitFile(t, d, host.StorageInstanceUser(storageKey1), "cf-storage-"+storageKey1+".container")
	if !strings.Contains(unit, "platform=systrap") || !f.Called(storageSystemctl(storageKey1)+"restart cf-storage-"+storageKey1+".service") {
		t.Errorf("calls %q, unit:\n%s", f.Calls, unit)
	}
}

func TestDeleteStorageInstanceRemovesTheUserAndTheData(t *testing.T) {
	d, f, _ := deps(t)
	d.Health = func(context.Context, int, string) (int, error) { return 403, nil }
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000)})); err != nil {
		t.Fatal(err)
	}
	root := rootOf(d)
	if err := os.MkdirAll(root.storageDataDir(storageKey1), 0o700); err != nil {
		t.Fatal(err)
	}
	f.Calls = nil
	if err := run(t)(d.DeleteStorageInstance(&agentv1.DeleteStorageInstanceRequest{JobId: jobID, StorageInstance: storageID})); err != nil {
		t.Fatal(err)
	}
	account := host.StorageInstanceUser(storageKey1)
	if !f.Called(storageSystemctl(storageKey1)+"stop cf-storage-"+storageKey1+".service") || !f.Called("userdel --remove "+account) {
		t.Errorf("calls: %q", f.Calls)
	}
	if _, err := os.Stat(root.storageDir(storageKey1)); !os.IsNotExist(err) {
		t.Errorf("the data is still there: %v", err)
	}
	if _, ok, _ := d.State.StorageInstance(storageKey1); ok {
		t.Error("the state has the storage instance")
	}
	// A job that runs again has nothing to remove.
	if err := run(t)(d.DeleteStorageInstance(&agentv1.DeleteStorageInstanceRequest{JobId: jobID, StorageInstance: storageID})); err != nil {
		t.Error(err)
	}
	if _, err := d.DeleteStorageInstance(&agentv1.DeleteStorageInstanceRequest{JobId: jobID, StorageInstance: "../x"}); err == nil {
		t.Error("an ID with a path")
	}
	// A removal that did not complete left a directory. The agent removes it at its start.
	old := filepath.Join(root.dbHome(), "storage", removedPrefix+storageKey1+"-0123abcd")
	if err := os.MkdirAll(filepath.Join(old, "disk", "data"), 0o700); err != nil {
		t.Fatal(err)
	}
	d.removeOldServerData(context.Background())
	if _, err := os.Stat(old); !os.IsNotExist(err) {
		t.Errorf("the directory of an old removal stays: %v", err)
	}
}

func TestRefreshStorageStartsTheStorageOfTheServerAgain(t *testing.T) {
	d, f, edge := deps(t)
	if err := d.RefreshStorage(context.Background()); err != nil || len(f.Calls) != 0 || len(edge.sites) != 0 {
		t.Fatalf("a server with no storage: %v %q %v", err, f.Calls, edge.sites)
	}
	d.Health = func(context.Context, int, string) (int, error) { return 403, nil }
	if err := d.State.SetStorageHostname("s3.example.net"); err != nil {
		t.Fatal(err)
	}
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000)})); err != nil {
		t.Fatal(err)
	}
	f.Calls = nil
	if err := d.RefreshStorage(context.Background()); err != nil {
		t.Fatal(err)
	}
	if edge.sites[storageRoute].Primary != "s3.example.net" || !f.Called(storageSystemctl(storageKey1)+"start cf-storage-"+storageKey1+".service") {
		t.Errorf("edge %+v, calls %q", edge.sites, f.Calls)
	}
	// A job removed the storage instance after the agent read the state: the agent does not
	// start it.
	f.Calls = nil
	if err := d.refreshStorageInstance(context.Background(), strings.ToLower(storageID2)); err != nil || len(f.Calls) != 0 {
		t.Errorf("a removed storage instance: %v %q", err, f.Calls)
	}
}
