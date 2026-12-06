package actions

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"
	"sync"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// Storage servers (docs/storage.md). A server with the role "storage" gives S3-compatible
// storage to the websites. Each customer has its own SeaweedFS process on the server: a
// storage instance. The isolation of the customers does not depend on the access control of
// SeaweedFS:
//
//   - Each storage instance has its own Unix user, in the UID range of the database servers.
//     The firewall refuses each new outbound connection of that range.
//   - The process runs in its own gVisor sandbox. Only its S3 port is open, on the private
//     service address, which only root and the edge proxy can connect to.
//   - The user quota of the Unix user, or a disk image, is the hard disk limit. The bucket
//     quota of SeaweedFS is soft: it checks the size about once a minute.
//
// The root helper makes the user, the disk, the identity file and the unit of each storage
// instance from the values of the worker (storageroot.go). The worker gives an ID, a customer,
// a port and limits, never a path.

const (
	// storageKey is the key of the jobs of the storage server: they run one at a time.
	storageKey = "storage"
	// storageRoute is the ID of the route of the storage host name in the edge proxy.
	storageRoute = "storage"
	// storagePage is the answer of the edge proxy for the path "/" of the storage host name,
	// for example in a browser.
	storagePage = "This is an S3-compatible storage server. Use an S3 client with a key from your hosting panel.\n"
	// storageFeature is the optional feature of the status report: the agent can operate
	// storage instances.
	storageFeature = "storage"
	// minStorageMemory and minStorageDisk are the smallest limits of a storage instance. The
	// panel has the same values (App\Models\StorageInstance::MIN_MEMORY and MIN_DISK).
	minStorageMemory = 256 << 20
	minStorageDisk   = 1 << 30
)

// storageCertificateWait is the maximum time that the job waits for the edge proxy to get the
// certificate of the storage host name. A test makes it shorter.
var storageCertificateWait = 3 * time.Minute

// storageRestoreTime is the maximum time to start a storage instance again with its old limits
// after new limits failed.
const storageRestoreTime = 10 * time.Minute

// StorageState is what the agent knows about the storage of the server.
type StorageState struct {
	// Hostname is the name of the S3 endpoint, for example "s3.example.net".
	Hostname string `json:"hostname,omitempty"`
	// Instances are the storage instances. The key is the ID of the storage instance in lower
	// case.
	Instances map[string]*StorageRecord `json:"instances,omitempty"`
	// Buckets gives the key of the storage instance of each bucket. The edge proxy sends the
	// requests for a bucket to its storage instance.
	Buckets map[string]string `json:"buckets,omitempty"`
	// KeysVersions gives the version of the keys of each storage instance on the server
	// (writeStorageKeys).
	KeysVersions map[string]int64 `json:"keysVersions,omitempty"`
}

// StorageRecord is what the agent knows about one storage instance.
type StorageRecord struct {
	// Customer is the ID of the customer in lower case. It does not change.
	Customer string `json:"customer"`
	// Port is the port of the S3 API on the private service address. It does not change.
	Port        int     `json:"port"`
	VCPUs       float64 `json:"vcpus,omitempty"`
	MemoryBytes int64   `json:"memoryBytes,omitempty"`
	DiskBytes   int64   `json:"diskBytes,omitempty"`
	// Removing is set when a removal of the storage instance stopped it. The agent then does
	// not start the storage instance again: a removal that failed possibly removed a part of
	// the data. Only a new record from the panel (SetStorageInstance) clears it.
	Removing bool `json:"removing,omitempty"`
}

// storageInstanceKey checks the ID of a storage instance from the panel, and gives its key:
// the ID in lower case.
func storageInstanceKey(id string) (string, error) {
	if id == "" {
		return "", errors.New("the request has no storage instance")
	}
	if err := validate.ID(id); err != nil {
		return "", fmt.Errorf("the storage instance: %w", err)
	}
	return strings.ToLower(id), nil
}

// checkStorageRecord checks the values of a storage instance.
func checkStorageRecord(r StorageRecord) error {
	var errs []error
	if err := validate.ID(r.Customer); err != nil || r.Customer != strings.ToLower(r.Customer) {
		errs = append(errs, fmt.Errorf("the customer of the storage instance is not valid: %q", r.Customer))
	}
	errs = append(errs, quadlet.CheckStoragePort(r.Port))
	if r.VCPUs < 0 || r.MemoryBytes < 0 || r.DiskBytes < 0 {
		errs = append(errs, errors.New("a limit of the storage instance is less than 0"))
	}
	if r.MemoryBytes > 0 && r.MemoryBytes < minStorageMemory {
		errs = append(errs, fmt.Errorf("the memory limit of a storage instance must be %d MB or more", minStorageMemory>>20))
	}
	if r.DiskBytes > 0 && r.DiskBytes < minStorageDisk {
		errs = append(errs, fmt.Errorf("the disk limit of a storage instance must be %d MB or more", minStorageDisk>>20))
	}
	return errors.Join(errs...)
}

// storageRecordOf gives the key and the record of a storage instance from the panel.
func storageRecordOf(s *agentv1.StorageInstance) (string, StorageRecord, error) {
	key, err := storageInstanceKey(s.GetId())
	if err != nil {
		return "", StorageRecord{}, err
	}
	l := s.GetLimits()
	r := StorageRecord{Customer: strings.ToLower(s.GetCustomer()), Port: int(s.GetPort()),
		VCPUs: l.GetVcpus(), MemoryBytes: l.GetMemoryBytes(), DiskBytes: l.GetDiskBytes()}
	if s.GetCustomer() == "" {
		return key, r, errors.New("the storage instance has no customer")
	}
	return key, r, checkStorageRecord(r)
}

// SetStorageServer sets up storage on this server, or gives it a new host name.
func (d *Deps) SetStorageServer(req *agentv1.SetStorageServerRequest) (jobs.Job, error) {
	hostname := req.GetHostname()
	if err := validate.Domain(hostname); err != nil {
		return jobs.Job{}, fmt.Errorf("host name: %w", err)
	}
	return jobs.Job{ID: req.GetJobId(), Key: storageKey, Steps: []jobs.Step{
		{Name: "Check SeaweedFS image", Do: d.ensureStorageImage},
		{Name: "Configure edge proxy", Do: func(ctx context.Context) error {
			// The edge proxy gets the TLS certificate of the name.
			if err := d.State.SetStorageHostname(hostname); err != nil {
				return err
			}
			return d.applyStorageEdge(ctx)
		}},
		{Name: "Get TLS certificate", Do: func(ctx context.Context) error {
			deadline := time.Now().Add(storageCertificateWait)
			for {
				_, err := d.certificate(ctx, hostname)
				if err == nil {
					return nil
				}
				if !errors.Is(err, errNoCertificate) {
					return err
				}
				if time.Now().After(deadline) {
					return fmt.Errorf("the server has no TLS certificate for %s. Make sure that the name has an A or AAAA record with the address of this server, then do the step again", hostname)
				}
				select {
				case <-ctx.Done():
					return ctx.Err()
				case <-time.After(5 * time.Second):
				}
			}
		}},
	}}, nil
}

// SetStorageInstance makes a storage instance and starts it, or gives it new limits. New
// limits restart the process.
func (d *Deps) SetStorageInstance(req *agentv1.SetStorageInstanceRequest) (jobs.Job, error) {
	key, record, err := storageRecordOf(req.GetStorageInstance())
	if err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: storageKey + "-" + key, Steps: []jobs.Step{
		{Name: "Start SeaweedFS", Do: func(ctx context.Context) error {
			lock := d.storageLock(key)
			lock.Lock()
			defer lock.Unlock()
			return d.ensureStorageInstance(ctx, key, record)
		}},
	}}, nil
}

// DeleteStorageInstance stops a storage instance, removes its Unix user and its data, and then
// removes the routes of its buckets. The routes go last: when a step before fails, the panel
// keeps the storage instance and its buckets, and the buckets keep their routes. A job that
// runs again finds nothing to remove, and succeeds.
func (d *Deps) DeleteStorageInstance(req *agentv1.DeleteStorageInstanceRequest) (jobs.Job, error) {
	key, err := storageInstanceKey(req.GetStorageInstance())
	if err != nil {
		return jobs.Job{}, err
	}
	return jobs.Job{ID: req.GetJobId(), Key: storageKey + "-" + key, Steps: []jobs.Step{
		{Name: "Stop SeaweedFS", Do: func(ctx context.Context) error {
			lock := d.storageLock(key)
			lock.Lock()
			defer lock.Unlock()
			if err := d.stopStorage(ctx, key); err != nil {
				return err
			}
			// When this step fails, the panel gives the storage instance its old status. The record
			// has no mark, so the start of the agent and the next job of the storage instance start
			// it again. After this step, the panel can only make it again.
			return d.markStorageRemoving(key)
		}},
		{Name: "Remove data", Do: func(ctx context.Context) error {
			lock := d.storageLock(key)
			lock.Lock()
			defer lock.Unlock()
			if err := d.removeStorage(ctx, key); err != nil {
				return err
			}
			return d.State.DeleteStorageInstance(key)
		}},
		{Name: "Configure edge proxy", Do: func(ctx context.Context) error {
			// The records of the buckets went with the record of the storage instance. A job
			// that runs again also removes the records of buckets with no storage instance.
			if err := d.State.DeleteStorageBuckets(key); err != nil {
				return err
			}
			return d.applyStorageEdge(ctx)
		}},
	}}, nil
}

// markStorageRemoving marks the record of a storage instance for removal. The caller holds the
// lock of the storage instance.
func (d *Deps) markStorageRemoving(key string) error {
	record, ok, err := d.State.StorageInstance(key)
	if err != nil || !ok || record.Removing {
		return err
	}
	record.Removing = true
	return d.State.PutStorageInstance(key, record)
}

// storageLock gives the lock of one storage instance. A job and the start of the agent hold
// it while they start, change or remove the storage instance. The prefix keeps the keys apart
// from the keys of the database servers.
func (d *Deps) storageLock(key string) *sync.Mutex { return d.instanceLock("s3-" + key) }

// ensureStorageInstance records a storage instance, starts it, and waits until its S3 API
// answers. The caller holds the lock of the storage instance.
//
// When new limits fail, for example because the data does not fit on a smaller disk, the
// storage instance gets its old limits again and operates with them. The panel then also
// keeps the old limits. The restore has its own time limit: the job can fail because its own
// time ended.
func (d *Deps) ensureStorageInstance(ctx context.Context, key string, record StorageRecord) error {
	old, known, err := d.State.StorageInstance(key)
	if err != nil {
		return err
	}
	if err := d.State.PutStorageInstance(key, record); err != nil {
		return err
	}
	err = d.startStorage(ctx, key, record)
	// A storage instance that a removal stopped does not start again with its old record.
	if err != nil && known && !old.Removing && old != record {
		restore, cancel := context.WithTimeout(context.WithoutCancel(ctx), storageRestoreTime)
		defer cancel()
		return errors.Join(err, d.State.PutStorageInstance(key, old), d.startStorage(restore, key, old))
	}
	return err
}

// startStorage starts a storage instance with the unit of this agent version, and waits until
// its S3 API answers.
func (d *Deps) startStorage(ctx context.Context, key string, record StorageRecord) error {
	if err := d.prepareStorage(ctx, key, record); err != nil {
		return err
	}
	return d.waitStorage(ctx, key, record.Port)
}

// waitStorage waits until the S3 API of a storage instance answers. The API refuses a request
// with no key (status 403): the answer shows that SeaweedFS operates.
func (d *Deps) waitStorage(ctx context.Context, key string, port int) error {
	timeout := orDefault(d.ReadyTimeout, 3*time.Minute)
	deadline := time.Now().Add(timeout)
	for {
		status, err := d.Health(ctx, port, "localhost")
		if err == nil && status > 0 && status < 500 {
			return nil
		}
		if err == nil {
			err = fmt.Errorf("status %d", status)
		}
		if time.Now().After(deadline) {
			return fmt.Errorf("the storage instance %s did not answer in %s: %w", key, timeout, err)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(2 * time.Second):
		}
	}
}

// RefreshStorage gives the route of the S3 endpoint to the edge proxy again, and starts each
// storage instance with the image and the unit of this agent version. The agent calls it when
// it starts, while jobs can already run. On a server with no storage, it does nothing.
func (d *Deps) RefreshStorage(ctx context.Context) error {
	st, err := d.State.Storage()
	if err != nil {
		return err
	}
	var errs []error
	if st.Hostname != "" {
		errs = append(errs, d.applyStorageEdge(ctx))
	}
	for _, key := range slices.Sorted(maps.Keys(st.Instances)) {
		if err := d.refreshStorageInstance(ctx, key); err != nil {
			errs = append(errs, fmt.Errorf("the storage instance %s: %w", key, err))
		}
	}
	return errors.Join(errs...)
}

// refreshStorageInstance starts one storage instance with its record of now. A job can change
// or remove the storage instance after RefreshStorage read the state: the lock and a new read
// make sure that the agent does not start a removed storage instance or give it old limits.
func (d *Deps) refreshStorageInstance(ctx context.Context, key string) error {
	lock := d.storageLock(key)
	lock.Lock()
	defer lock.Unlock()
	record, ok, err := d.State.StorageInstance(key)
	if err != nil || !ok || record.Removing {
		return err
	}
	return d.startStorage(ctx, key, record)
}

// Storage gives the storage state of the server.
func (s *State) Storage() (StorageState, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil || f.Storage == nil {
		return StorageState{}, err
	}
	return *f.Storage, nil
}

// SetStorageHostname records the storage host name.
func (s *State) SetStorageHostname(hostname string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return err
	}
	if f.Storage == nil {
		f.Storage = &StorageState{}
	}
	if f.Storage.Hostname == hostname {
		return nil
	}
	f.Storage.Hostname = hostname
	return s.write(f)
}

// StorageInstance gives the record of a storage instance. ok is false when the state does not
// have it.
func (s *State) StorageInstance(key string) (record StorageRecord, ok bool, err error) {
	st, err := s.Storage()
	if err != nil {
		return record, false, err
	}
	if r := st.Instances[key]; r != nil {
		return *r, true, nil
	}
	return record, false, nil
}

// PutStorageInstance records a storage instance. The customer and the port of a storage
// instance do not change, and two storage instances do not have the same port.
func (s *State) PutStorageInstance(key string, record StorageRecord) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return err
	}
	if f.Storage == nil {
		f.Storage = &StorageState{}
	}
	if f.Storage.Instances == nil {
		f.Storage.Instances = map[string]*StorageRecord{}
	}
	if old := f.Storage.Instances[key]; old != nil {
		switch {
		case old.Customer != record.Customer:
			return fmt.Errorf("the storage instance %s is a storage instance of the customer %s, not %s", key, old.Customer, record.Customer)
		case old.Port != record.Port:
			return fmt.Errorf("the storage instance %s has the port %d, not %d", key, old.Port, record.Port)
		case *old == record:
			return nil
		}
	}
	for other, r := range f.Storage.Instances {
		if other != key && r.Port == record.Port {
			return fmt.Errorf("the storage instance %s has the port %d", other, record.Port)
		}
	}
	f.Storage.Instances[key] = &record
	return s.write(f)
}

// DeleteStorageInstance removes the record of a storage instance.
func (s *State) DeleteStorageInstance(key string) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	f, err := s.read()
	if err != nil {
		return err
	}
	if f.Storage == nil || f.Storage.Instances[key] == nil {
		return nil
	}
	delete(f.Storage.Instances, key)
	delete(f.Storage.KeysVersions, key)
	maps.DeleteFunc(f.Storage.Buckets, func(_, owner string) bool { return owner == key })
	return s.write(f)
}
