package actions

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"os"
	"os/user"
	"path/filepath"

	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The root work of the storage instances (docs/storage.md). The worker gives the ID of a
// storage instance, its customer, its port and its limits. The root helper checks them, and
// makes each path, the identity file and the unit itself. The worker cannot give the text of a
// unit: the Unix user of a storage instance owns the data of a customer.
//
// The files of a storage instance are in the directory of the database servers, so that the
// user quotas of that file system are the disk limits (dbdisk.go):
//
//	storage/<id>/disk        the disk: a directory, or the mount point of the disk image.
//	                         Root owns it.
//	storage/<id>/disk/data   the data of SeaweedFS. The Unix user of the storage instance owns it.
//	storage/<id>/disk.img    the disk image (ext4), only with no user quotas.
//	storage/<id>/config      s3.json, the S3 identities. Root owns the directory and the file,
//	                         and only the group of the user can read them.
//	storage/<id>/config/cf-agent.json
//	                         the key of the identity of the agent (storagebucketconfig.go).
//	                         Only root can read it.
//	homes/s3-<id>            the home directory of the Unix user, with its Podman storage.

// The names of the operations of the root helper.
const (
	opStorageImage  = "storage.image"
	opStorageStart  = "storage.start"
	opStorageStop   = "storage.stop"
	opStorageRemove = "storage.remove"
	opStorageBucket = "storage.bucket"
	// opStorageBucketConfig sets the public access block and the CORS rule of a bucket.
	opStorageBucketConfig = "storage.bucket.config"
	opStorageKeys         = "storage.keys"
)

// storageIn is the input of the operations of a storage instance.
type storageIn struct {
	// ID is the ID of the storage instance in lower case.
	ID     string
	Record StorageRecord
}

// storageImageName is the name of the SeaweedFS image of the agent (images/seaweedfs).
const storageImageName = "seaweedfs"

func (d *Deps) storageRootOps() map[string]gate.Handler {
	return map[string]gate.Handler{
		opStorageImage: none(func(ctx context.Context, _ gate.None) error { return d.ensureStorageImage(ctx) }),
		opStorageStart: none(func(ctx context.Context, in storageIn) error {
			if err := checkStorageIn(in, true); err != nil {
				return err
			}
			return d.prepareStorage(ctx, in.ID, in.Record)
		}),
		opStorageStop: none(func(ctx context.Context, in storageIn) error {
			if err := checkStorageIn(in, false); err != nil {
				return err
			}
			return d.stopStorage(ctx, in.ID)
		}),
		opStorageRemove: none(func(ctx context.Context, in storageIn) error {
			if err := checkStorageIn(in, false); err != nil {
				return err
			}
			return d.removeStorage(ctx, in.ID)
		}),
		opStorageBucket: none(func(ctx context.Context, in storageBucketIn) error {
			if err := checkStorageIn(storageIn{ID: in.ID}, false); err != nil {
				return err
			}
			if err := validate.StorageBucket(in.Bucket); err != nil {
				return err
			}
			return d.storageBucket(ctx, in.ID, in.Bucket, in.Delete)
		}),
		opStorageBucketConfig: none(func(ctx context.Context, in storageBucketConfigIn) error {
			if err := checkStorageBucketConfig(in); err != nil {
				return err
			}
			return d.configureStorageBucket(ctx, in)
		}),
		opStorageKeys: none(func(ctx context.Context, in storageKeysIn) error {
			if err := checkStorageIn(storageIn{ID: in.ID}, false); err != nil {
				return err
			}
			if err := checkStorageKeys(in.Keys, in.Panel); err != nil {
				return err
			}
			return d.setStorageKeys(ctx, in.ID, in.Keys, in.Panel)
		}),
	}
}

// checkStorageIn checks the values of the worker. With record, the record must be valid too.
func checkStorageIn(in storageIn, record bool) error {
	key, err := storageInstanceKey(in.ID)
	if err != nil {
		return err
	}
	if key != in.ID {
		return errors.New("the ID of the storage instance is not in lower case")
	}
	if record {
		return checkStorageRecord(in.Record)
	}
	return nil
}

// storageImage gives the SeaweedFS image of this agent version.
func (d *Deps) storageImage() string { return d.serviceImage(storageImageName) }

// ensureStorageImage puts the SeaweedFS image in the shared image store. Podman checks its
// signature (FR-1101). With no shared store, the user of each storage instance pulls the image
// when the storage instance starts.
func (d *Deps) ensureStorageImage(ctx context.Context) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opStorageImage, nil, nil)
	}
	if d.Images == nil {
		return nil
	}
	return d.Images.EnsureService(ctx, d.storageImage())
}

func storageUser(key string) string { return host.StorageInstanceUser(key) }

// storageDir holds the files of one storage instance.
func (d *Deps) storageDir(key string) string { return filepath.Join(d.dbHome(), "storage", key) }

func (d *Deps) storageHome(key string) string {
	return filepath.Join(d.dbHome(), "homes", storageUser(key))
}

func (d *Deps) storageDiskDir(key string) string { return filepath.Join(d.storageDir(key), "disk") }

func (d *Deps) storageDataDir(key string) string { return filepath.Join(d.storageDiskDir(key), "data") }

func (d *Deps) storageConfigDir(key string) string { return filepath.Join(d.storageDir(key), "config") }

func storageService(key string) string { return quadlet.StorageContainer(key) + ".service" }

// storageUnitExists reports whether the Unix user of a storage instance has the unit of its
// container.
func (d *Deps) storageUnitExists(key string) bool {
	dir, err := d.Host.UnitDir(storageUser(key))
	if err != nil {
		return false
	}
	_, err = os.Stat(filepath.Join(dir, quadlet.StorageContainer(key)+".container"))
	return err == nil
}

// prepareStorage makes the Unix user, the directories, the disk, the identity file and the unit
// of a storage instance, and starts its container. A changed unit restarts the container.
func (d *Deps) prepareStorage(ctx context.Context, key string, r StorageRecord) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opStorageStart, storageIn{ID: key, Record: r}, nil)
	}
	account := storageUser(key)
	// Root owns the directories that lead to the files. The users cannot list them.
	if _, err := d.Run.Run(ctx, "install", "-d", "-o", "root", "-g", "root", "-m", "0711", d.dbHome(), filepath.Dir(d.storageDir(key)), filepath.Dir(d.storageHome(key))); err != nil {
		return err
	}
	if err := d.Host.EnsureStorageInstanceUser(ctx, account, d.storageHome(key)); err != nil {
		return err
	}
	if _, err := d.Run.Run(ctx, "install", "-d", "-o", "root", "-g", account, "-m", "0750", d.storageDir(key), d.storageConfigDir(key)); err != nil {
		return err
	}
	if err := d.ensureStorageDisk(ctx, key, r.DiskBytes); err != nil {
		return err
	}
	if err := d.makeDataDir(ctx, d.storageDataDir(key), account); err != nil {
		return err
	}
	// The first identity file has only the identity of the agent: no key. The agent can thus
	// configure a bucket before the first job of the keys. SeaweedFS refuses each request with
	// no signature (the start of NewIdentityAccessManagement in weed/s3api/auth_credentials.go).
	agent, err := d.ensureStorageAgentKey(ctx, key)
	if err != nil {
		return err
	}
	if _, err := d.writeStorageIdentities(ctx, key, storageIdentities(agent, nil, nil), false); err != nil {
		return err
	}
	image := d.storageImage()
	if d.Images != nil {
		// The image is in the shared store of root, so it does not use the disk limit.
		if err := d.Images.EnsureService(ctx, image); err != nil {
			return err
		}
	} else if _, err := d.Host.Podman(ctx, account, "image", "exists", image); err != nil {
		// The signature policy of Podman refuses an image with no valid signature (FR-1101).
		if _, err := d.Host.Podman(ctx, account, "pull", "--quiet", image); err != nil {
			return err
		}
	}
	unit := quadlet.StorageUnit(quadlet.StorageInstance{
		ID: key, Customer: r.Customer, Image: image, Gvisor: d.runtime(),
		DataDir: d.storageDataDir(key), ConfigDir: d.storageConfigDir(key), Port: r.Port,
		Limits: quadlet.Limits{VCPUs: r.VCPUs, MemoryBytes: r.MemoryBytes}, DiskBytes: r.DiskBytes,
	})
	changed, err := d.Host.WriteUnit(account, quadlet.StorageContainer(key)+".container", unit)
	if err != nil {
		return err
	}
	if changed {
		if _, err := d.Host.Systemctl(ctx, account, "daemon-reload"); err != nil {
			return err
		}
		// A new image or new limits take effect with a restart.
		_, err = d.Host.Systemctl(ctx, account, "restart", storageService(key))
		return err
	}
	_, err = d.Host.Systemctl(ctx, account, "start", storageService(key))
	return err
}

// writeStorageIdentities writes the identity file of a storage instance. With replace false, it
// writes only a file that does not exist: a start does not change the keys of a storage
// instance. Root owns the file and its directory, and only the group of the user can read
// them: the process can read the keys, and cannot change them.
func (d *Deps) writeStorageIdentities(ctx context.Context, key, content string, replace bool) (changed bool, err error) {
	path := filepath.Join(d.storageConfigDir(key), "s3.json")
	if _, err := os.Lstat(path); replace || os.IsNotExist(err) {
		if changed, err = host.WriteFile(path, content, 0o600); err != nil {
			return false, err
		}
	} else if err != nil {
		return false, err
	}
	// The file has its final mode only after it has its owner. Each write sets them again: a
	// job that stopped after it wrote the file can leave the file with no owner and mode.
	if _, err := d.Run.Run(ctx, "chown", "root:"+storageUser(key), path); err != nil {
		return false, err
	}
	return changed, os.Chmod(path, 0o640)
}

// stopStorage stops the container of a storage instance and removes its unit. It is safe to run
// it again.
func (d *Deps) stopStorage(ctx context.Context, key string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opStorageStop, storageIn{ID: key}, nil)
	}
	account := storageUser(key)
	dir, err := d.Host.UnitDir(account)
	if err != nil {
		var unknown user.UnknownUserError
		if errors.As(err, &unknown) {
			// No Unix user: the storage instance has no container.
			return nil
		}
		return err
	}
	unit := quadlet.StorageContainer(key) + ".container"
	if _, err := os.Stat(filepath.Join(dir, unit)); err != nil {
		return nil
	}
	if _, err := d.Host.Systemctl(ctx, account, "stop", storageService(key)); err != nil {
		return err
	}
	if err := d.Host.RemoveUnit(account, unit); err != nil {
		return err
	}
	_, err = d.Host.Systemctl(ctx, account, "daemon-reload")
	return err
}

// removeStorage removes the Unix user, the disk and the files of a storage instance that does
// not operate. It is safe to run it again.
func (d *Deps) removeStorage(ctx context.Context, key string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opStorageRemove, storageIn{ID: key}, nil)
	}
	account := storageUser(key)
	if _, err := d.Host.LookupUID(account); err == nil && d.DBQuotaMount != "" {
		// A later user can get the same UID. It must not get the limit of this user.
		if err := d.Host.SetStorageInstanceQuota(ctx, account, d.DBQuotaMount, 0); err != nil {
			slog.Warn("remove the user quota of a storage instance", "storage instance", key, "err", err)
		}
	}
	// This stops all processes of the user, and removes its home directory and its units.
	if err := d.Host.RemoveStorageInstanceUser(ctx, account); err != nil {
		return err
	}
	dir := d.storageDir(key)
	if _, err := os.Lstat(dir); os.IsNotExist(err) {
		return nil
	} else if err != nil {
		return err
	}
	if err := d.unmountImage(ctx, d.storageLoopDisk(key)); err != nil {
		return err
	}
	// The directory gets a different name in one step, so that a new storage instance with the
	// same ID never starts with a part of the old data.
	removed := filepath.Join(filepath.Dir(dir), removedPrefix+key+"-"+randomHex(8))
	if err := os.Rename(dir, removed); err != nil {
		return err
	}
	return os.RemoveAll(removed)
}

// storageLoopDisk gives the disk image of a storage instance and its mount point.
func (d *Deps) storageLoopDisk(key string) loopDisk {
	account := storageUser(key)
	return loopDisk{
		Owner: "the storage instance " + key, Kind: "storage instance",
		Description: "Disk of the Cloudfactory storage instance " + key,
		Image:       filepath.Join(d.storageDir(key), "disk.img"), Dir: d.storageDiskDir(key), Group: account,
		// A file system cannot become smaller while SeaweedFS uses it.
		Stop: func(ctx context.Context) (func(context.Context) error, error) {
			if !d.storageUnitExists(key) {
				return nil, nil
			}
			if _, err := d.Host.Systemctl(ctx, account, "stop", storageService(key)); err != nil {
				return nil, err
			}
			return func(ctx context.Context) error {
				_, err := d.Host.Systemctl(ctx, account, "start", storageService(key))
				return err
			}, nil
		},
	}
}

// ensureStorageDisk makes sure that a storage instance has its disk with the limit, as
// ensureDisk does for a database server. bytes is the disk limit, and 0 means no limit.
//
//   - On a file system with user quotas, the limit is the user quota of the Unix user.
//   - With no user quotas, a new storage instance with a limit gets a disk image, when the
//     server has loop devices. A storage instance that started with a directory keeps it.
//   - A smaller limit fails when the data needs more space (errDiskKeepsSize).
func (d *Deps) ensureStorageDisk(ctx context.Context, key string, bytes int64) error {
	k := d.storageLoopDisk(key)
	if _, err := os.Lstat(k.Image); os.IsNotExist(err) {
		_, dirErr := os.Lstat(k.Dir)
		if d.DBQuotaMount != "" {
			if err := d.makeDiskDir(ctx, k.Dir, k.Group); err != nil {
				return err
			}
			return d.setStorageQuota(ctx, key, bytes)
		}
		if bytes <= 0 || !d.loopDevices() || dirErr == nil {
			if bytes > 0 {
				slog.Warn("a storage instance has no disk limit", "storage instance", key, "user quotas", false, "loop devices", d.loopDevices(), "has a directory", dirErr == nil)
			}
			return d.makeDiskDir(ctx, k.Dir, k.Group)
		}
		if err := d.makeDisk(ctx, k, bytes); err != nil {
			return err
		}
	} else if err != nil {
		return err
	}
	if err := d.mountImage(ctx, k); err != nil {
		return err
	}
	if bytes <= 0 {
		return nil
	}
	return d.resizeImage(ctx, k, bytes)
}

// setStorageQuota sets the user quota of the Unix user of a storage instance. A smaller limit
// than the disk space that the storage instance uses fails, and changes nothing.
func (d *Deps) setStorageQuota(ctx context.Context, key string, bytes int64) error {
	account := storageUser(key)
	if bytes > 0 {
		if uid, err := d.Host.LookupUID(account); err == nil {
			if used, limit, err := d.Host.QuotaUse(ctx, d.DBQuotaMount, uid); err == nil && limit > 0 && bytes < limit && used > bytes {
				return fmt.Errorf("the disk of the storage instance %s cannot have the new limit of %d MB: %w: the storage instance uses %d MB", key, bytes>>20, errDiskKeepsSize, used>>20)
			}
		}
	}
	return d.Host.SetStorageInstanceQuota(ctx, account, d.DBQuotaMount, bytes)
}
