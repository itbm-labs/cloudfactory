package host

import (
	"context"
	"fmt"
	"strconv"
	"strings"
	"unsafe"

	"golang.org/x/sys/unix"

	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// SetDatabaseQuota limits the disk space of the user of a database server on the file system
// at mount. The limits are the same as the limits of a website user (SetDiskQuota). 0 bytes
// removes the limit. Only root calls this function (the root helper of the agent).
func (h *Host) SetDatabaseQuota(ctx context.Context, unixUser, mount string, bytes int64) error {
	if err := CheckDatabaseUser(unixUser); err != nil {
		return err
	}
	return h.setQuota(ctx, unixUser, mount, bytes, 0)
}

// softLimit gives 95% of hard without overflowing int64.
func softLimit(hard int64) int64 {
	return (hard/100)*95 + (hard%100)*95/100
}

// SetInodeQuota limits the files of a website user on the file system at mount: the file
// system of the disk image of the website. The quota has no block limits, because the size of
// the image is the disk limit. 0 inodes is the limit from the bytes (InodeLimit), and 0 bytes
// with 0 inodes removes the limit. Only root calls this function (the root helper of the
// agent), with the mount point of the disk image of the user.
func (h *Host) SetInodeQuota(ctx context.Context, unixUser, mount string, bytes, inodes int64) error {
	if err := validate.UnixUser(unixUser); err != nil {
		return err
	}
	if bytes < 0 || inodes < 0 {
		return fmt.Errorf("host: negative quota limit (%d bytes, %d inodes)", bytes, inodes)
	}
	if inodes == 0 {
		inodes = InodeLimit(bytes)
	}
	_, err := h.Run.Run(ctx, "setquota", "--user", unixUser, "0", "0",
		strconv.FormatInt(softLimit(inodes), 10), strconv.FormatInt(inodes, 10), mount)
	return err
}

// minInodes is the smallest inode limit of a user quota.
const minInodes = 65536

// InodeBytes is the disk space for each file of the files limit from a disk limit
// (InodeLimit). The file system of the disk image of a website has one inode for each
// InodeBytes, so that it has the inodes of that files limit.
const InodeBytes = 4096

// InodeLimit gives the largest number of files of a user with a disk limit of bytes: one file
// for each 4 KiB, and not less than minInodes. 0 bytes gives 0, which is no limit. Without an
// inode limit, one user with many empty files uses all inodes of the file system of all
// users (adversarial review, finding G2-02).
func InodeLimit(bytes int64) int64 {
	if bytes <= 0 {
		return 0
	}
	return max(bytes/InodeBytes, minInodes)
}

// setQuota sets the user quota of a user. The hard limit is bytes. The soft limit is 95% of it.
// The quota also limits the number of files: inodes, or with 0 inodes the limit from the bytes
// (InodeLimit).
func (h *Host) setQuota(ctx context.Context, unixUser, mount string, bytes, inodes int64) error {
	if bytes < 0 || inodes < 0 {
		return fmt.Errorf("host: negative quota limit (%d bytes, %d inodes)", bytes, inodes)
	}
	var hard int64
	if bytes > 0 {
		hard = bytes / 1024
		if bytes%1024 != 0 {
			hard++
		}
	}
	soft := softLimit(hard)
	if inodes == 0 {
		inodes = InodeLimit(bytes)
	}
	_, err := h.Run.Run(ctx, "setquota", "--user", unixUser, strconv.FormatInt(soft, 10), strconv.FormatInt(hard, 10),
		strconv.FormatInt(softLimit(inodes), 10), strconv.FormatInt(inodes, 10), mount)
	return err
}

// QuotaUse gives the disk space that a user uses on the file system at mount, and the hard
// limit of its user quota, in bytes. The limit is 0 for a user with no limit. The kernel
// gives the two values, so the function does not read the files of the user. Only root can
// read the quota of a different user.
func (h *Host) QuotaUse(ctx context.Context, mount string, uid int) (used, limit int64, err error) {
	if h.ReadQuota != nil {
		return h.ReadQuota(mount, uid)
	}
	out, err := h.Run.Run(ctx, "findmnt", "--noheadings", "--output", "SOURCE", "--mountpoint", mount)
	if err != nil {
		return 0, 0, err
	}
	device := strings.TrimSpace(out)
	if !strings.HasPrefix(device, "/dev/") {
		return 0, 0, fmt.Errorf("host: the file system at %s is not on a block device (%s)", mount, device)
	}
	return readQuota(device, uid)
}

// dqblk is "struct if_dqblk" of the kernel (linux/quota.h). The block limits are in units
// of 1024 bytes. curSpace is in bytes.
type dqblk struct {
	bHardLimit, bSoftLimit, curSpace  uint64
	iHardLimit, iSoftLimit, curInodes uint64
	bTime, iTime                      uint64
	valid                             uint32
	_                                 uint32
}

// getUserQuota is the command of quotactl(2) that reads the quota of a user:
// QCMD(Q_GETQUOTA, USRQUOTA).
const getUserQuota = 0x800007 << 8

// readQuota reads the user quota of a UID on a block device with quotactl(2).
func readQuota(device string, uid int) (used, limit int64, err error) {
	special, err := unix.BytePtrFromString(device)
	if err != nil {
		return 0, 0, err
	}
	var q dqblk
	if _, _, errno := unix.Syscall6(unix.SYS_QUOTACTL, getUserQuota, uintptr(unsafe.Pointer(special)), uintptr(uid), uintptr(unsafe.Pointer(&q)), 0, 0); errno != 0 {
		return 0, 0, fmt.Errorf("host: read the quota of the UID %d on %s: %w", uid, device, errno)
	}
	return int64(q.curSpace), int64(q.bHardLimit) * 1024, nil
}
