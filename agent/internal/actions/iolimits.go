package actions

import (
	"context"
	"errors"
	"fmt"

	"github.com/itbm/cloudfactory/agent/internal/quadlet"
)

// ApplyIOLimits gives each website with a directory the disk speed and disk operations limits
// on the disk that the agent found at its start (BlockDevice).
//
// The I/O limits are in the unit of a website. The agent writes the unit when it makes the
// website, and when the limits, the power or the runtime of the website change. A different
// disk for the directory of the websites changes the device of the limits, for example when
// the operator moves the directory from ZFS to an LVM volume and starts the agent again.
// Without this function, such a website would keep the limits of the old disk, or no limits,
// until its next change, and the report would give its limits as applied
// (limitsNotApplied). A website with a disk image keeps its unit: its limits name the mount
// point of its image (ioDevice), which does not change.
func (d *Deps) ApplyIOLimits(ctx context.Context) error {
	sites, err := d.State.All()
	if err != nil {
		return err
	}
	var errs []error
	for _, s := range sites {
		l := s.Website.GetLimits()
		if l.GetDiskIoBytesPerSecond() <= 0 && l.GetDiskIops() <= 0 {
			continue
		}
		if d.siteDiskState(ctx, s.UnixUser, false).Known {
			continue
		}
		if err := d.writeIOLimits(ctx, s); err != nil {
			errs = append(errs, fmt.Errorf("the disk I/O limits of %s: %w", s.UnixUser, err))
		}
	}
	return errors.Join(errs...)
}

// writeIOLimits writes the unit of a website again. When the unit changed, systemd reads it
// again, and a website that operates gets its limits on its service now. The website does not
// restart.
func (d *Deps) writeIOLimits(ctx context.Context, s *Site) error {
	u := d.unit(s.Website, s.Port, s.Suffix)
	u.Stopped = s.Stopped
	changed, err := d.Host.WriteUnit(s.UnixUser, u.UnitName(), quadlet.ContainerUnit(u))
	if err != nil || !changed {
		return err
	}
	if _, err := d.Host.Systemctl(ctx, s.UnixUser, "daemon-reload"); err != nil {
		return err
	}
	if s.Stopped {
		return nil
	}
	args := append([]string{"set-property", "--runtime", u.ServiceName()}, quadlet.LimitProperties(u.Limits)...)
	_, err = d.Host.Systemctl(ctx, s.UnixUser, args...)
	return err
}
