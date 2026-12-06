package actions

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"maps"
	"slices"
	"strings"
	"sync"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The buckets and the keys of the storage instances (docs/storage.md#buckets).
//
//   - The panel makes and removes the buckets. The keys of the customers cannot make or remove
//     a bucket: they have no "Admin" action.
//   - The edge proxy finds the storage instance of a request from the name of the bucket. The
//     agent keeps the storage instance of each bucket in its state.
//   - The panel sends all keys of a storage instance in each job that changes them, with the
//     keys version of the panel. The jobs can run in a different order: the agent writes only
//     keys that are newer than the keys on the server.
//
// Each job of a bucket or of the keys has the storage instance. When the job runs before the
// job that makes the storage instance, it makes the storage instance first.

// storageGrantActions gives the SeaweedFS actions of each access level of a grant. No level
// has "Admin" or "DeleteBucket": a key cannot change the public access block or the CORS rule
// of a bucket, or remove a bucket.
//
// SeaweedFS 4.55 checks "WriteAcp" for each upload with an ACL header, also "private", and
// "ReadAcp" for GetObjectAcl. Flysystem (Laravel) sends an ACL with each upload, and reads the
// ACL before a copy or a move. Thus the levels have these actions. The public access block of
// each bucket (storagebucketconfig.go) refuses public ACLs, and SeaweedFS ignores public ACLs
// when it reads an object: a key cannot make an object or a bucket public.
var storageGrantActions = map[string][]string{
	"read":  {"Read", "List", "ReadAcp"},
	"write": {"Read", "List", "ReadAcp", "Tagging", "Write", "WriteAcp"},
}

// storagePanelActions are the actions of the key of the panel, for its bucket browser. They
// are bare actions, for all buckets of the storage instance (storageIdentities).
var storagePanelActions = []string{"List", "Read", "Tagging", "Write"}

// s3Key is one key of a storage instance, as the root helper gets it.
type s3Key struct {
	// ID is the ID of the key in the panel, in lower case.
	ID        string
	AccessKey string
	SecretKey string
	Grants    []storageGrant
}

type storageGrant struct {
	Bucket string
	Access string
}

// storageKeysOf checks the keys and the key of the panel of a request. The key of the panel
// is nil when the request has none.
func storageKeysOf(all *agentv1.StorageKeys) ([]s3Key, *s3Credential, error) {
	var panel *s3Credential
	if p := all.GetPanel(); p != nil {
		if p.GetId() != "" || len(p.GetGrants()) > 0 {
			return nil, nil, errors.New("the key of the panel must have no ID and no grants")
		}
		panel = &s3Credential{AccessKey: p.GetAccessKey(), SecretKey: p.GetSecretKey()}
	}
	keys := all.GetKeys()
	out := make([]s3Key, 0, len(keys))
	for _, k := range keys {
		key := s3Key{ID: k.GetId(), AccessKey: k.GetAccessKey(), SecretKey: k.GetSecretKey()}
		for _, g := range k.GetGrants() {
			key.Grants = append(key.Grants, storageGrant{Bucket: g.GetBucket(), Access: g.GetAccess()})
		}
		id, err := storageInstanceKey(key.ID)
		if err != nil {
			return nil, nil, fmt.Errorf("a key: %w", err)
		}
		key.ID = id
		out = append(out, key)
	}
	return out, panel, checkStorageKeys(out, panel)
}

// checkStorageKeys checks the keys of a storage instance: the number of keys and grants, the
// IDs, the access key IDs and the secret keys, and each grant. It checks the access key ID and
// the secret key of the key of the panel (when it is not nil) with the same rules. The key of
// the panel does not count in the number of keys. The errors do not show a secret key. The
// root helper does this check again.
func checkStorageKeys(keys []s3Key, panel *s3Credential) error {
	if len(keys) > validate.MaxStorageKeys {
		return fmt.Errorf("a storage instance can have %d keys, not %d", validate.MaxStorageKeys, len(keys))
	}
	var errs []error
	ids, access := map[string]bool{}, map[string]bool{}
	if panel != nil {
		if err := validate.StorageAccessKey(panel.AccessKey); err != nil {
			errs = append(errs, errors.New("the key of the panel has no valid access key ID"))
		}
		if err := validate.StorageSecretKey(panel.SecretKey); err != nil {
			errs = append(errs, fmt.Errorf("the key of the panel: %w", err))
		}
		access[panel.AccessKey] = true
	}
	for _, k := range keys {
		if len(k.Grants) > validate.MaxStorageKeyGrants {
			errs = append(errs, fmt.Errorf("the key %s can have %d grants, not %d", k.ID, validate.MaxStorageKeyGrants, len(k.Grants)))
			continue
		}
		if err := validate.ID(k.ID); err != nil || k.ID != strings.ToLower(k.ID) || ids[k.ID] {
			errs = append(errs, fmt.Errorf("the key %q has no valid ID, or the ID is not unique", k.ID))
		}
		if err := validate.StorageAccessKey(k.AccessKey); err != nil || access[k.AccessKey] {
			errs = append(errs, fmt.Errorf("the key %s has no valid access key ID, or the access key ID is not unique", k.ID))
		}
		if err := validate.StorageSecretKey(k.SecretKey); err != nil {
			errs = append(errs, fmt.Errorf("the key %s: %w", k.ID, err))
		}
		ids[k.ID], access[k.AccessKey] = true, true
		buckets := map[string]bool{}
		for _, g := range k.Grants {
			if err := validate.StorageBucket(g.Bucket); err != nil {
				errs = append(errs, fmt.Errorf("a grant of the key %s: %w", k.ID, err))
			} else if buckets[g.Bucket] {
				errs = append(errs, fmt.Errorf("the key %s has two grants for the bucket %s", k.ID, g.Bucket))
			}
			if storageGrantActions[g.Access] == nil {
				errs = append(errs, fmt.Errorf("the access of a grant of the key %s must be read or write, not %q", k.ID, g.Access))
			}
			buckets[g.Bucket] = true
		}
	}
	return errors.Join(errs...)
}

// SetStorageBucket makes a bucket in a storage instance, gives it its public access block and
// its CORS rule, and gives its route to the edge proxy.
func (d *Deps) SetStorageBucket(req *agentv1.SetStorageBucketRequest) (jobs.Job, error) {
	key, record, err := storageRecordOf(req.GetStorageInstance())
	if err != nil {
		return jobs.Job{}, err
	}
	bucket := req.GetBucket()
	if err := validate.StorageBucket(bucket); err != nil {
		return jobs.Job{}, err
	}
	origins := req.GetCorsOrigins()
	if err := checkStorageCorsOrigins(origins); err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: storageKey + "-" + key, Steps: []jobs.Step{
		{Name: "Start SeaweedFS", Do: d.storageStep(key, func(ctx context.Context) error { return d.ensureKnownStorage(ctx, key, record) })},
		{Name: "Create bucket", Do: d.storageStep(key, func(ctx context.Context) error { return d.storageBucket(ctx, key, bucket, false) })},
		// The bucket gets its public access block before the edge proxy gives it a route.
		{Name: "Configure bucket", Do: d.storageStep(key, func(ctx context.Context) error {
			return d.configureKnownStorageBucket(ctx, key, bucket, origins)
		})},
		{Name: "Configure edge proxy", Do: func(ctx context.Context) error {
			if err := d.State.PutStorageBucket(bucket, key); err != nil {
				return err
			}
			return d.applyStorageEdge(ctx)
		}},
	}}, nil
}

// DeleteStorageBucket removes a bucket and its objects. The keys lose their grants for the
// bucket first. A storage instance that the agent does not have has no bucket: the job then
// changes nothing.
func (d *Deps) DeleteStorageBucket(req *agentv1.DeleteStorageBucketRequest) (jobs.Job, error) {
	key, _, err := storageRecordOf(req.GetStorageInstance())
	if err != nil {
		return jobs.Job{}, err
	}
	bucket := req.GetBucket()
	if err := validate.StorageBucket(bucket); err != nil {
		return jobs.Job{}, err
	}
	keys, panel, err := storageKeysOf(req.GetStorageKeys())
	if err != nil {
		return jobs.Job{}, err
	}
	version := req.GetStorageKeys().GetVersion()
	var written int64
	return jobs.Job{ID: req.GetJobId(), Key: storageKey + "-" + key, Steps: []jobs.Step{
		{Name: "Write keys", Do: d.storageStep(key, func(ctx context.Context) error {
			if ok, err := d.startKnownStorage(ctx, key); !ok || err != nil {
				return err
			}
			written, err = d.writeStorageKeys(ctx, key, version, keys, panel)
			return err
		})},
		{Name: "Remove bucket", Do: d.storageStep(key, func(ctx context.Context) error {
			if ok, err := d.startKnownStorage(ctx, key); !ok || err != nil {
				return err
			}
			return d.storageBucket(ctx, key, bucket, true)
		})},
		{Name: "Configure edge proxy", Do: func(ctx context.Context) error {
			if err := d.State.DeleteStorageBucket(bucket, key); err != nil {
				return err
			}
			return d.applyStorageEdge(ctx)
		}},
	}, Result: func() map[string]any { return storageKeysResult(written) }}, nil
}

// SetStorageKeys writes all keys of a storage instance.
func (d *Deps) SetStorageKeys(req *agentv1.SetStorageKeysRequest) (jobs.Job, error) {
	key, record, err := storageRecordOf(req.GetStorageInstance())
	if err != nil {
		return jobs.Job{}, err
	}
	keys, panel, err := storageKeysOf(req.GetStorageKeys())
	if err != nil {
		return jobs.Job{}, err
	}
	version := req.GetStorageKeys().GetVersion()
	var written int64
	return jobs.Job{ID: req.GetJobId(), Key: storageKey + "-" + key, Steps: []jobs.Step{
		{Name: "Start SeaweedFS", Do: d.storageStep(key, func(ctx context.Context) error { return d.ensureKnownStorage(ctx, key, record) })},
		{Name: "Write keys", Do: d.storageStep(key, func(ctx context.Context) (err error) {
			written, err = d.writeStorageKeys(ctx, key, version, keys, panel)
			return err
		})},
	}, Result: func() map[string]any { return storageKeysResult(written) }}, nil
}

// storageKeysResult gives the keys version of the server after a job. The panel adds the keys
// when it sends a job, so a job can write newer keys than the version of the job. The panel
// uses this version to know which keys are on the server.
func storageKeysResult(written int64) map[string]any {
	if written == 0 {
		return nil
	}
	return map[string]any{"keysVersion": written}
}

// storageStep runs a step with the lock of a storage instance.
func (d *Deps) storageStep(key string, do func(ctx context.Context) error) func(ctx context.Context) error {
	return func(ctx context.Context) error {
		lock := d.storageLock(key)
		lock.Lock()
		defer lock.Unlock()
		return do(ctx)
	}
}

// ensureKnownStorage makes sure that a storage instance operates. A storage instance that the
// agent does not have yet gets the record of the job. A storage instance that the agent has
// keeps its record: only SetStorageInstance changes the limits. The caller holds the lock.
//
// A storage instance that a removal stopped also gets the record of the job. The panel sends a
// job of a bucket or of the keys only for a storage instance that operates: the administrator
// made it again, and this job can run before the job of the storage instance.
func (d *Deps) ensureKnownStorage(ctx context.Context, key string, record StorageRecord) error {
	known, ok, err := d.State.StorageInstance(key)
	if err != nil {
		return err
	}
	if !ok || known.Removing {
		return d.ensureStorageInstance(ctx, key, record)
	}
	return d.startStorage(ctx, key, known)
}

// startKnownStorage starts a storage instance that the agent has, and waits until it answers.
// ok is false when the agent does not have the storage instance. A storage instance that a
// removal stopped gives an error. The caller holds the lock.
func (d *Deps) startKnownStorage(ctx context.Context, key string) (ok bool, err error) {
	known, ok, err := d.State.StorageInstance(key)
	if err != nil || !ok {
		return false, err
	}
	if known.Removing {
		return true, fmt.Errorf("a removal stopped the storage instance %s. Make the storage instance again first", key)
	}
	return true, d.startStorage(ctx, key, known)
}

// writeStorageKeys writes the keys and the key of the panel of a storage instance when their
// version is newer than the version of the keys on the server. It gives the version of the
// keys on the server after the write. The caller holds the lock.
func (d *Deps) writeStorageKeys(ctx context.Context, key string, version int64, keys []s3Key, panel *s3Credential) (int64, error) {
	current, err := d.State.StorageKeysVersion(key)
	if err != nil {
		return 0, err
	}
	if version <= current {
		slog.Info("the storage instance has newer keys", "storage instance", key, "version", current, "job version", version)
		return current, nil
	}
	if err := d.setStorageKeys(ctx, key, keys, panel); err != nil {
		return 0, err
	}
	return version, d.State.SetStorageKeysVersion(key, version)
}

// storageEdgeMu makes each change of the route of the S3 endpoint one step. The jobs of
// different storage instances run at the same time, and each job puts the full route. Without
// the lock, a job could put a route that it read before the change of a different job. The
// server has one edge proxy, thus the agent has one lock.
var storageEdgeMu sync.Mutex

// applyStorageEdge gives the route of the S3 endpoint to the edge proxy, with the route of each
// bucket. A server with no storage host name has no route. Each change of the state comes
// before its apply, and the apply reads the state with the lock: the last apply thus has the
// newest state.
func (d *Deps) applyStorageEdge(ctx context.Context) error {
	storageEdgeMu.Lock()
	defer storageEdgeMu.Unlock()
	st, err := d.State.Storage()
	if err != nil || st.Hostname == "" {
		return err
	}
	return d.Edge.ApplyStorage(ctx, storageRoute, st.Hostname, storagePage, storageBuckets(st))
}

// storageBuckets gives the route of each bucket of the state. A bucket of a storage instance
// that the state does not have gets no route.
func storageBuckets(st StorageState) []caddy.StorageBucket {
	var out []caddy.StorageBucket
	for _, name := range slices.Sorted(maps.Keys(st.Buckets)) {
		if r := st.Instances[st.Buckets[name]]; r != nil {
			out = append(out, caddy.StorageBucket{Name: name, Port: r.Port})
		}
	}
	return out
}

// PutStorageBucket records the storage instance of a bucket. A bucket name is unique on the
// server.
func (s *State) PutStorageBucket(bucket, key string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return err
	}
	if f.Storage == nil || f.Storage.Instances[key] == nil {
		return fmt.Errorf("the agent has no storage instance %s", key)
	}
	switch f.Storage.Buckets[bucket] {
	case key:
		return nil
	case "":
	default:
		return fmt.Errorf("the bucket %s is a bucket of the storage instance %s", bucket, f.Storage.Buckets[bucket])
	}
	if f.Storage.Buckets == nil {
		f.Storage.Buckets = map[string]string{}
	}
	f.Storage.Buckets[bucket] = key
	return s.write(f)
}

// DeleteStorageBucket removes the record of a bucket of a storage instance.
func (s *State) DeleteStorageBucket(bucket, key string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return err
	}
	if f.Storage == nil || f.Storage.Buckets[bucket] != key {
		return nil
	}
	delete(f.Storage.Buckets, bucket)
	return s.write(f)
}

// DeleteStorageBuckets removes the records of all buckets of a storage instance.
func (s *State) DeleteStorageBuckets(key string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return err
	}
	if f.Storage == nil {
		return nil
	}
	n := len(f.Storage.Buckets)
	maps.DeleteFunc(f.Storage.Buckets, func(_, owner string) bool { return owner == key })
	if len(f.Storage.Buckets) == n {
		return nil
	}
	return s.write(f)
}

// StorageKeysVersion gives the version of the keys of a storage instance on the server.
func (s *State) StorageKeysVersion(key string) (int64, error) {
	st, err := s.Storage()
	return st.KeysVersions[key], err
}

// SetStorageKeysVersion records the version of the keys of a storage instance.
func (s *State) SetStorageKeysVersion(key string, version int64) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return err
	}
	if f.Storage == nil || f.Storage.Instances[key] == nil {
		return fmt.Errorf("the agent has no storage instance %s", key)
	}
	if f.Storage.KeysVersions[key] == version {
		return nil
	}
	if f.Storage.KeysVersions == nil {
		f.Storage.KeysVersions = map[string]int64{}
	}
	f.Storage.KeysVersions[key] = version
	return s.write(f)
}
