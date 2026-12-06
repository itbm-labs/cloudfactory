package actions

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

const (
	storageAccessKey = "CF0123456789ABCDEFGH"
	storageSecretKey = "wJalrXUtnFEMIK7MDENGbPxRfiCYEXAMPLEKEY12"
	storageKeyID     = "01jbq3z5k8n6t4w2x9y7r5p3k1"
)

// ApplyStorage keeps the route of the S3 endpoint as a site: the page, and one path for each
// bucket with the port of its storage instance.
func (f *fakeEdge) ApplyStorage(_ context.Context, id, hostname, page string, buckets []caddy.StorageBucket) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	if hostname == "" {
		delete(f.sites, id)
		return nil
	}
	site := caddy.Site{WebsiteID: id, Hosts: []string{hostname}, Primary: hostname, Page: page}
	for _, b := range buckets {
		site.Paths = append(site.Paths, caddy.PathRoute{Paths: []string{"/" + b.Name}, Port: b.Port})
	}
	f.sites[id] = site
	return nil
}

// fakeWeed is a "weed shell" that keeps the buckets of the storage instances. The fake runner
// records each command.
type fakeWeed struct {
	*execx.Fake
	buckets map[string]map[string]bool
}

// useFakeWeed gives the root helper the fake "weed shell".
func useFakeWeed(d *Deps, f *execx.Fake) *fakeWeed {
	w := &fakeWeed{Fake: f, buckets: map[string]map[string]bool{}}
	rootOf(d).Run = w
	return w
}

func (w *fakeWeed) RunInput(ctx context.Context, stdin, name string, args ...string) (string, error) {
	out, err := w.Fake.RunInput(ctx, stdin, name, args...)
	line := strings.Join(args, " ")
	if err != nil || !strings.Contains(line, " weed shell ") {
		return out, err
	}
	account := args[1]
	if w.buckets[account] == nil {
		w.buckets[account] = map[string]bool{}
	}
	for cmd := range strings.SplitSeq(strings.TrimSpace(stdin), "\n") {
		f := strings.Fields(cmd)
		switch {
		case len(f) == 3 && f[0] == "s3.bucket.create":
			w.buckets[account][f[2]] = true
		case len(f) == 3 && f[0] == "s3.bucket.delete":
			delete(w.buckets[account], f[2])
		case len(f) == 1 && f[0] == "s3.bucket.list":
			for _, b := range slices.Sorted(maps.Keys(w.buckets[account])) {
				out += "  " + b + "\tsize:0\tlogical:0\tchunk:0\n"
			}
		}
	}
	return out, nil
}

func storageTestKey(grants ...storageGrant) s3Key {
	return s3Key{ID: storageKeyID, AccessKey: storageAccessKey, SecretKey: storageSecretKey, Grants: grants}
}

func storageKeys(version int64, grants ...*agentv1.StorageGrant) *agentv1.StorageKeys {
	return &agentv1.StorageKeys{Version: version, Keys: []*agentv1.StorageKey{
		{Id: strings.ToUpper(storageKeyID), AccessKey: storageAccessKey, SecretKey: storageSecretKey, Grants: grants},
	}}
}

// storageReady gives Deps whose storage instances answer, on a server with a storage host name.
// The S3 API of the storage instances is a fake.
func storageReady(t *testing.T) (*Deps, *execx.Fake, *fakeEdge, *fakeWeed, *fakeS3) {
	d, f, edge := deps(t)
	d.Health = func(context.Context, int, string) (int, error) { return 403, nil }
	if err := d.State.SetStorageHostname("s3.example.net"); err != nil {
		t.Fatal(err)
	}
	return d, f, edge, useFakeWeed(d, f), useFakeS3(t, d, edge)
}

func TestSetStorageBucketMakesTheBucketAndItsRoute(t *testing.T) {
	d, f, edge, weed, _ := storageReady(t)
	account := host.StorageInstanceUser(storageKey1)
	bucket := func(id string, port int32, name string) error {
		return run(t)(d.SetStorageBucket(&agentv1.SetStorageBucketRequest{JobId: jobID, StorageInstance: storageInstance(id, port), Bucket: name}))
	}
	// The job of the bucket runs before the job of the storage instance: it makes the storage
	// instance.
	if err := bucket(storageID, 18000, "acme-photos"); err != nil {
		t.Fatal(err)
	}
	if r, ok, _ := d.State.StorageInstance(storageKey1); !ok || r.Port != 18000 {
		t.Errorf("the storage instance: %+v %v", r, ok)
	}
	if !weed.buckets[account]["acme-photos"] {
		t.Errorf("buckets: %v", weed.buckets)
	}
	shell := "runuser -u " + account + " -- env XDG_RUNTIME_DIR=/run/user/10501 podman exec -i --env HOME=/tmp cf-storage-" + storageKey1 + " weed shell -master=127.0.0.1:9333 -filer=127.0.0.1:8888"
	if !f.Called(shell) || !slices.Contains(f.Inputs, "s3.bucket.create -name acme-photos\n") {
		t.Errorf("calls %q, inputs %q", f.Calls, f.Inputs)
	}
	if paths := edge.sites[storageRoute].Paths; len(paths) != 1 || paths[0].Paths[0] != "/acme-photos" || paths[0].Port != 18000 || edge.sites[storageRoute].Page != storagePage {
		t.Errorf("edge route: %+v", edge.sites[storageRoute])
	}

	// The job again: the bucket exists, and the agent does not make it again. The job of a
	// bucket does not change the limits of a storage instance that the agent has.
	larger := storageInstance(storageID, 18000)
	larger.Limits.MemoryBytes = 1 << 30
	f.Inputs = nil
	if err := run(t)(d.SetStorageBucket(&agentv1.SetStorageBucketRequest{JobId: jobID, StorageInstance: larger, Bucket: "acme-photos"})); err != nil {
		t.Fatal(err)
	}
	if slices.Contains(f.Inputs, "s3.bucket.create -name acme-photos\n") {
		t.Errorf("the agent made the bucket again: %q", f.Inputs)
	}
	if r, _, _ := d.State.StorageInstance(storageKey1); r.MemoryBytes != 512<<20 {
		t.Errorf("the job of a bucket changed the limits: %+v", r)
	}

	// The routes of the buckets of all storage instances, in the order of the names.
	if err := bucket(storageID2, 18001, "acme-archive"); err != nil {
		t.Fatal(err)
	}
	paths := edge.sites[storageRoute].Paths
	if len(paths) != 2 || paths[0].Paths[0] != "/acme-archive" || paths[0].Port != 18001 || paths[1].Port != 18000 {
		t.Errorf("edge routes: %+v", paths)
	}
	// A bucket name is unique on the server.
	if err := bucket(storageID2, 18001, "acme-photos"); err == nil || !strings.Contains(err.Error(), "is a bucket of the storage instance "+storageKey1) {
		t.Errorf("a bucket of a different storage instance: %v", err)
	}
	for _, name := range []string{"Acme", "acme.photos", "a", "photos;s3.bucket.delete -name x"} {
		if _, err := d.SetStorageBucket(&agentv1.SetStorageBucketRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), Bucket: name}); err == nil {
			t.Errorf("the bucket name %q", name)
		}
	}

	// The start of the agent gives the routes of the buckets again.
	delete(edge.sites, storageRoute)
	if err := d.RefreshStorage(context.Background()); err != nil {
		t.Fatal(err)
	}
	if len(edge.sites[storageRoute].Paths) != 2 {
		t.Errorf("edge routes after a start: %+v", edge.sites)
	}
}

func TestSetStorageKeysWritesOnlyNewerKeys(t *testing.T) {
	d, f, _, _, _ := storageReady(t)
	account := host.StorageInstanceUser(storageKey1)
	keys := func(k *agentv1.StorageKeys) error {
		return run(t)(d.SetStorageKeys(&agentv1.SetStorageKeysRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), StorageKeys: k}))
	}
	if err := keys(storageKeys(2, &agentv1.StorageGrant{Bucket: "acme-photos", Access: "write"}, &agentv1.StorageGrant{Bucket: "acme-backups", Access: "read"})); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(rootOf(d).storageConfigDir(storageKey1), "s3.json")
	b, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	agent, err := rootOf(d).readStorageAgentKey(storageKey1)
	if err != nil {
		t.Fatal(err)
	}
	// The write level can set ACLs, and the read level can read them: Flysystem sends an ACL
	// with each upload. The public access block of the bucket refuses public ACLs.
	want := `{
  "identities": [
    {
      "name": "` + storageKeyID + `",
      "credentials": [
        {
          "accessKey": "` + storageAccessKey + `",
          "secretKey": "` + storageSecretKey + `"
        }
      ],
      "actions": [
        "List:acme-backups",
        "List:acme-photos",
        "Read:acme-backups",
        "Read:acme-photos",
        "ReadAcp:acme-backups",
        "ReadAcp:acme-photos",
        "Tagging:acme-photos",
        "Write:acme-photos",
        "WriteAcp:acme-photos"
      ]
    },
    {
      "name": "cf-agent",
      "credentials": [
        {
          "accessKey": "` + agent.AccessKey + `",
          "secretKey": "` + agent.SecretKey + `"
        }
      ],
      "actions": [
        "Admin"
      ]
    }
  ]
}
`
	if string(b) != want {
		t.Errorf("identities:\n%s", b)
	}
	if fi, _ := os.Stat(path); fi.Mode().Perm() != 0o640 {
		t.Errorf("mode %v", fi.Mode().Perm())
	}
	hup := "runuser -u " + account + " -- env XDG_RUNTIME_DIR=/run/user/10501 podman kill --signal HUP cf-storage-" + storageKey1
	if !f.Called(hup) {
		t.Errorf("no signal: %q", f.Calls)
	}
	// The secret key is not in a command.
	for _, c := range f.Calls {
		if strings.Contains(c, storageSecretKey) {
			t.Errorf("a command has the secret key: %s", c)
		}
	}
	if v, _ := d.State.StorageKeysVersion(storageKey1); v != 2 {
		t.Errorf("version %d", v)
	}

	// A job with an older version, or the same version, changes nothing: a newer job ran first.
	// The result has the version of the server.
	f.Calls = nil
	for _, v := range []int64{1, 2} {
		job, err := d.SetStorageKeys(&agentv1.SetStorageKeysRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), StorageKeys: &agentv1.StorageKeys{Version: v}})
		if err := runSteps(t, job, err); err != nil {
			t.Fatal(err)
		}
		if got := job.Result()["keysVersion"]; got != int64(2) {
			t.Errorf("the result of a job with the version %d: %v", v, got)
		}
	}
	if b2, _ := os.ReadFile(path); string(b2) != want || f.Called(hup) {
		t.Errorf("an older job changed the keys: %s %q", b2, f.Calls)
	}
	// A newer job with no keys leaves no key, only the identity of the agent. SeaweedFS then
	// refuses each request of a customer.
	if err := keys(&agentv1.StorageKeys{Version: 3}); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(path); string(b) != storageIdentities(agent, nil, nil) || strings.Count(string(b), `"name"`) != 1 {
		t.Errorf("identities: %s", b)
	}

	// The checks of the keys. An error does not show the secret key.
	for name, k := range map[string]*agentv1.StorageKey{
		"an access key in lower case": {Id: storageID, AccessKey: strings.ToLower(storageAccessKey), SecretKey: storageSecretKey},
		"a short secret key":          {Id: storageID, AccessKey: storageAccessKey, SecretKey: storageSecretKey[:39]},
		"a key with no ID":            {AccessKey: storageAccessKey, SecretKey: storageSecretKey},
		"the access of an admin":      {Id: storageID, AccessKey: storageAccessKey, SecretKey: storageSecretKey, Grants: []*agentv1.StorageGrant{{Bucket: "acme-photos", Access: "admin"}}},
		"a grant for all buckets":     {Id: storageID, AccessKey: storageAccessKey, SecretKey: storageSecretKey, Grants: []*agentv1.StorageGrant{{Bucket: "*", Access: "read"}}},
		"two grants for a bucket": {Id: storageID, AccessKey: storageAccessKey, SecretKey: storageSecretKey, Grants: []*agentv1.StorageGrant{
			{Bucket: "acme-photos", Access: "read"}, {Bucket: "acme-photos", Access: "write"}}},
	} {
		_, err := d.SetStorageKeys(&agentv1.SetStorageKeysRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), StorageKeys: &agentv1.StorageKeys{Version: 9, Keys: []*agentv1.StorageKey{k}}})
		if err == nil || strings.Contains(err.Error(), storageSecretKey[:30]) {
			t.Errorf("%s: %v", name, err)
		}
	}
	two := &agentv1.StorageKeys{Version: 9, Keys: []*agentv1.StorageKey{
		{Id: storageID, AccessKey: storageAccessKey, SecretKey: storageSecretKey},
		{Id: storageID2, AccessKey: storageAccessKey, SecretKey: storageSecretKey},
	}}
	if _, err := d.SetStorageKeys(&agentv1.SetStorageKeysRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), StorageKeys: two}); err == nil {
		t.Error("two keys with the same access key ID")
	}
}

func TestDeleteStorageBucketRemovesTheGrantsFirst(t *testing.T) {
	d, f, edge, weed, _ := storageReady(t)
	account := host.StorageInstanceUser(storageKey1)
	for _, name := range []string{"acme-photos", "acme-backups"} {
		if err := run(t)(d.SetStorageBucket(&agentv1.SetStorageBucketRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), Bucket: name})); err != nil {
			t.Fatal(err)
		}
	}
	if err := run(t)(d.SetStorageKeys(&agentv1.SetStorageKeysRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000),
		StorageKeys: storageKeys(1, &agentv1.StorageGrant{Bucket: "acme-photos", Access: "write"}, &agentv1.StorageGrant{Bucket: "acme-backups", Access: "read"})})); err != nil {
		t.Fatal(err)
	}
	f.Calls, f.Inputs = nil, nil
	remove := &agentv1.DeleteStorageBucketRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), Bucket: "acme-photos",
		StorageKeys: storageKeys(2, &agentv1.StorageGrant{Bucket: "acme-backups", Access: "read"})}
	if err := run(t)(d.DeleteStorageBucket(remove)); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(filepath.Join(rootOf(d).storageConfigDir(storageKey1), "s3.json"))
	if strings.Contains(string(b), "acme-photos") || !strings.Contains(string(b), `"Read:acme-backups"`) {
		t.Errorf("identities: %s", b)
	}
	// The keys change before the bucket goes.
	hup, del := -1, -1
	for i, c := range f.Calls {
		if strings.Contains(c, "podman kill --signal HUP") && hup < 0 {
			hup = i
		}
		if f.Inputs[i] == "s3.bucket.delete -name acme-photos\n" {
			del = i
		}
	}
	if hup < 0 || del < hup {
		t.Errorf("signal at %d, removal at %d: %q", hup, del, f.Calls)
	}
	if weed.buckets[account]["acme-photos"] || !weed.buckets[account]["acme-backups"] {
		t.Errorf("buckets: %v", weed.buckets[account])
	}
	if paths := edge.sites[storageRoute].Paths; len(paths) != 1 || paths[0].Paths[0] != "/acme-backups" {
		t.Errorf("edge routes: %+v", paths)
	}
	// The job again finds nothing to remove.
	f.Inputs = nil
	if err := run(t)(d.DeleteStorageBucket(remove)); err != nil {
		t.Fatal(err)
	}
	if slices.Contains(f.Inputs, "s3.bucket.delete -name acme-photos\n") {
		t.Errorf("the agent removed the bucket again: %q", f.Inputs)
	}

	// A storage instance that the agent does not have has no bucket.
	f.Calls = nil
	other := &agentv1.DeleteStorageBucketRequest{JobId: jobID, StorageInstance: storageInstance(storageID2, 18001), Bucket: "acme-backups", StorageKeys: &agentv1.StorageKeys{Version: 5}}
	if err := run(t)(d.DeleteStorageBucket(other)); err != nil || len(f.Calls) != 0 || !weed.buckets[account]["acme-backups"] {
		t.Errorf("a bucket of a different storage instance: %v %q", err, f.Calls)
	}

	// A removal of the storage instance that fails before the last step keeps the routes of
	// its buckets: the panel keeps the storage instance.
	stop := storageSystemctl(storageKey1) + "stop cf-storage-" + storageKey1 + ".service"
	f.Rules = append(f.Rules, execx.Rule{Prefix: stop, Err: errors.New("stop failed")})
	if err := run(t)(d.DeleteStorageInstance(&agentv1.DeleteStorageInstanceRequest{JobId: jobID, StorageInstance: storageID})); err == nil {
		t.Fatal("the stop failed, but the job succeeded")
	}
	if paths := edge.sites[storageRoute].Paths; len(paths) != 1 || paths[0].Paths[0] != "/acme-backups" {
		t.Errorf("edge routes after a removal that failed: %+v", paths)
	}
	f.Rules = f.Rules[:len(f.Rules)-1]
	// A stop that fails does not mark the record: the panel gives the storage instance its old
	// status, and the agent starts it again.
	if record, _, _ := d.State.StorageInstance(storageKey1); record.Removing {
		t.Error("a stop that failed marked the record for removal")
	}
	// A removal that fails after the stop marks the record. The agent then does not start the
	// storage instance: not for the removal of a bucket, and not at its start.
	linger := "loginctl disable-linger " + host.StorageInstanceUser(storageKey1)
	f.Rules = append(f.Rules, execx.Rule{Prefix: linger, Err: errors.New("loginctl failed")})
	if err := run(t)(d.DeleteStorageInstance(&agentv1.DeleteStorageInstanceRequest{JobId: jobID, StorageInstance: storageID})); err == nil {
		t.Fatal("the removal of the data failed, but the job succeeded")
	}
	f.Rules = f.Rules[:len(f.Rules)-1]
	if paths := edge.sites[storageRoute].Paths; len(paths) != 1 || paths[0].Paths[0] != "/acme-backups" {
		t.Errorf("edge routes after a removal that failed: %+v", paths)
	}
	if record, _, _ := d.State.StorageInstance(storageKey1); !record.Removing {
		t.Error("the record is not marked for removal")
	}
	f.Calls = nil
	late := &agentv1.DeleteStorageBucketRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), Bucket: "acme-backups", StorageKeys: &agentv1.StorageKeys{Version: 9}}
	if err := run(t)(d.DeleteStorageBucket(late)); err == nil || !strings.Contains(err.Error(), "Make the storage instance again") {
		t.Errorf("a bucket removal in a storage instance that a removal stopped: %v", err)
	}
	if err := d.RefreshStorage(context.Background()); err != nil {
		t.Fatal(err)
	}
	if slices.ContainsFunc(f.Calls, func(c string) bool { return strings.Contains(c, "start cf-storage-") }) {
		t.Errorf("the agent started the storage instance: %q", f.Calls)
	}
	// The panel made the storage instance again ("Try again"). A job of a bucket with the new
	// record can run first: it makes the storage instance again and clears the mark.
	if err := run(t)(d.SetStorageBucket(&agentv1.SetStorageBucketRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), Bucket: "acme-backups"})); err != nil {
		t.Fatal(err)
	}
	if record, _, _ := d.State.StorageInstance(storageKey1); record.Removing {
		t.Error("the record is still marked for removal")
	}

	// The removal of the storage instance removes the routes of its buckets last.
	if err := run(t)(d.DeleteStorageInstance(&agentv1.DeleteStorageInstanceRequest{JobId: jobID, StorageInstance: storageID})); err != nil {
		t.Fatal(err)
	}
	st, _ := d.State.Storage()
	if len(edge.sites[storageRoute].Paths) != 0 || len(st.Buckets) != 0 || len(st.KeysVersions) != 0 {
		t.Errorf("edge %+v, state %+v", edge.sites[storageRoute], st)
	}
}

func TestCheckStorageKeysBoundsTheKeysAndTheGrants(t *testing.T) {
	key := s3Key{ID: storageKeyID, AccessKey: storageAccessKey, SecretKey: storageSecretKey}
	for i := range validate.MaxStorageKeyGrants {
		key.Grants = append(key.Grants, storageGrant{Bucket: fmt.Sprintf("bucket-%04d", i), Access: "read"})
	}
	if err := checkStorageKeys([]s3Key{key}, nil); err != nil {
		t.Fatalf("a key with the largest number of grants: %v", err)
	}
	key.Grants = append(key.Grants, storageGrant{Bucket: "bucket-extra", Access: "read"})
	if err := checkStorageKeys([]s3Key{key}, nil); err == nil || !strings.Contains(err.Error(), "grants") {
		t.Errorf("a key with too many grants: %v", err)
	}
	if err := checkStorageKeys(make([]s3Key, validate.MaxStorageKeys+1), nil); err == nil || !strings.Contains(err.Error(), "keys") {
		t.Errorf("too many keys: %v", err)
	}
	// The key of the panel does not count in the number of keys.
	many := make([]s3Key, validate.MaxStorageKeys)
	for i := range many {
		many[i] = s3Key{ID: fmt.Sprintf("01jbq3z5k8n6t4w2x9y7r5%04d", i), AccessKey: fmt.Sprintf("CF%018d", i), SecretKey: storageSecretKey}
	}
	if err := checkStorageKeys(many, &s3Credential{AccessKey: storagePanelAccessKey, SecretKey: storageSecretKey}); err != nil {
		t.Errorf("the largest number of keys and the key of the panel: %v", err)
	}
}

const storagePanelAccessKey = "CFPANEL0123456789ABC"

// The key of the panel gets the bare actions of the bucket browser: they are for all buckets
// of the storage instance. It has no ID and no grants, and the same rules as the keys.
func TestSetStorageKeysWritesTheKeyOfThePanel(t *testing.T) {
	d, _, _, _, _ := storageReady(t)
	keys := storageKeys(1, &agentv1.StorageGrant{Bucket: "acme-photos", Access: "read"})
	keys.Panel = &agentv1.StorageKey{AccessKey: storagePanelAccessKey, SecretKey: storageSecretKey}
	if err := run(t)(d.SetStorageKeys(&agentv1.SetStorageKeysRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), StorageKeys: keys})); err != nil {
		t.Fatal(err)
	}
	b, err := os.ReadFile(filepath.Join(rootOf(d).storageConfigDir(storageKey1), "s3.json"))
	if err != nil {
		t.Fatal(err)
	}
	var file struct {
		Identities []s3Identity `json:"identities"`
	}
	if err := json.Unmarshal(b, &file); err != nil || len(file.Identities) != 3 {
		t.Fatalf("identities: %s %v", b, err)
	}
	names := []string{file.Identities[0].Name, file.Identities[1].Name, file.Identities[2].Name}
	if !slices.Equal(names, []string{storageKeyID, "cf-agent", "cf-panel"}) {
		t.Errorf("names: %q", names)
	}
	panel := file.Identities[2]
	if !slices.Equal(panel.Actions, []string{"List", "Read", "Tagging", "Write"}) || len(panel.Credentials) != 1 ||
		panel.Credentials[0] != (s3Credential{AccessKey: storagePanelAccessKey, SecretKey: storageSecretKey}) {
		t.Errorf("the identity of the panel: %+v", panel)
	}

	// A job with no key of the panel writes no identity of the panel.
	if err := run(t)(d.SetStorageKeys(&agentv1.SetStorageKeysRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), StorageKeys: storageKeys(2)})); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(filepath.Join(rootOf(d).storageConfigDir(storageKey1), "s3.json")); strings.Contains(string(b), "cf-panel") {
		t.Errorf("identities: %s", b)
	}

	for name, p := range map[string]*agentv1.StorageKey{
		"an ID":                          {Id: storageID, AccessKey: storagePanelAccessKey, SecretKey: storageSecretKey},
		"a grant":                        {AccessKey: storagePanelAccessKey, SecretKey: storageSecretKey, Grants: []*agentv1.StorageGrant{{Bucket: "acme-photos", Access: "read"}}},
		"an access key in lower case":    {AccessKey: strings.ToLower(storagePanelAccessKey), SecretKey: storageSecretKey},
		"no access key":                  {SecretKey: storageSecretKey},
		"a short secret key":             {AccessKey: storagePanelAccessKey, SecretKey: storageSecretKey[:39]},
		"the access key ID of a key":     {AccessKey: storageAccessKey, SecretKey: storageSecretKey},
		"a secret key with a line break": {AccessKey: storagePanelAccessKey, SecretKey: storageSecretKey[:39] + "\n"},
	} {
		keys := storageKeys(9)
		keys.Panel = p
		_, err := d.SetStorageKeys(&agentv1.SetStorageKeysRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), StorageKeys: keys})
		if err == nil || strings.Contains(err.Error(), storageSecretKey[:30]) {
			t.Errorf("%s: %v", name, err)
		}
	}
	// The root helper checks the key of the panel again.
	err = d.Gate.Call(context.Background(), opStorageKeys, storageKeysIn{ID: storageKey1, Panel: &s3Credential{AccessKey: "x", SecretKey: storageSecretKey}}, nil)
	if err == nil || !strings.Contains(err.Error(), "panel") {
		t.Errorf("the root helper accepted the key of the panel: %v", err)
	}
}

func TestParseStorageBuckets(t *testing.T) {
	got := parseStorageBuckets("  acme-photos\tsize:12\tlogical:10\tchunk:1\tquota:100\tusage:10.00%\n  acme-backups\tsize:0\tlogical:0\tchunk:0\towner:\"x\"\nerror: x\n   bad\tsize:0\n  Bad\tsize:0\n")
	if len(got) != 2 || !got["acme-photos"] || !got["acme-backups"] {
		t.Errorf("buckets: %v", got)
	}
}
