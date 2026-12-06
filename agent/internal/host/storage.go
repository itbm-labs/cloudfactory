package host

import (
	"context"
	"fmt"
	"regexp"
)

// The Unix users of the storage instances (docs/storage.md). Each storage instance is one
// SeaweedFS process of one customer, and it has its own Unix user, as a database server has.
// The user owns the data of the storage instance, and its user quota is the disk limit.
//
// The users have UIDs in the range of the users of the database servers (DatabaseIDMin to
// DatabaseIDMax). The firewall of the installer refuses each new outbound connection of a UID
// in this range, so a storage instance opens no connection.

// StorageInstanceUserPrefix starts the name of the Unix user of a storage instance. The name
// of a website user has no "-", so the two types of user never have the same name.
const StorageInstanceUserPrefix = "s3-"

var storageInstanceUserRE = regexp.MustCompile(`^s3-[0-9a-z]{26}$`)

// StorageInstanceUser gives the Unix user of a storage instance. id is the ID of the storage
// instance in lower case.
func StorageInstanceUser(id string) string { return StorageInstanceUserPrefix + id }

// CheckStorageInstanceUser checks the name of the Unix user of a storage instance: "s3-" and
// the ID of the storage instance in lower case.
func CheckStorageInstanceUser(name string) error {
	if !storageInstanceUserRE.MatchString(name) {
		return fmt.Errorf("host: %q is not the Unix user of a storage instance", name)
	}
	return nil
}

// EnsureStorageInstanceUser makes the Unix user of a storage instance if it does not exist,
// with its home directory, as EnsureDatabaseUser does for a database server. Only root calls
// this function (the root helper of the agent).
func (h *Host) EnsureStorageInstanceUser(ctx context.Context, unixUser, home string) error {
	if err := CheckStorageInstanceUser(unixUser); err != nil {
		return err
	}
	if _, err := h.addUser(ctx, unixUser, home, DatabaseIDMin, DatabaseIDMax, "users of the database servers and the storage instances"); err != nil {
		return err
	}
	for _, args := range [][]string{
		{"chmod", "0700", home},
		{"loginctl", "enable-linger", unixUser},
	} {
		if _, err := h.Run.Run(ctx, args[0], args[1:]...); err != nil {
			return err
		}
	}
	if err := h.linkStorageConfig(unixUser, home); err != nil {
		return err
	}
	return h.startUserManager(ctx, unixUser)
}

// SetStorageInstanceQuota sets the user quota of the Unix user of a storage instance on the
// file system at mount. The limits are the same as the limits of a database server
// (SetDatabaseQuota): the number of files comes from the bytes. 0 bytes removes the limit.
func (h *Host) SetStorageInstanceQuota(ctx context.Context, unixUser, mount string, bytes int64) error {
	if err := CheckStorageInstanceUser(unixUser); err != nil {
		return err
	}
	return h.setQuota(ctx, unixUser, mount, bytes, 0)
}

// RemoveStorageInstanceUser removes the Unix user of a storage instance, its processes, its
// home directory and its units.
func (h *Host) RemoveStorageInstanceUser(ctx context.Context, unixUser string) error {
	if err := CheckStorageInstanceUser(unixUser); err != nil {
		return err
	}
	return h.removeAccount(ctx, unixUser)
}
