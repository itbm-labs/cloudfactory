package actions

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"path/filepath"
	"slices"
	"strings"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/sitearchive"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The download of a backup (G18). An ExportWebsite job with a snapshot sends the parts of an
// account export from a snapshot of the website, not from the website. Thus a user can
// download a backup, and load it into a different panel or a different server with an import
// (docs/account-export.md).
//
//   - The files: "restic dump SNAPSHOT APPDIR" writes a tar stream of the directory of the
//     website in the snapshot. The worker changes it to the archive of the files of an export
//     (sitearchive.FromTar): the paths are relative to the directory, and it has no owners.
//   - The dumps: "restic dump SNAPSHOT DUMPFILE" writes the dump of one database in the
//     snapshot. A MariaDB dump goes through the filter of a restore, then through gzip, as the
//     dump of an export (writeDumpPart).
//
// restic reads only the backup storage and writes to its standard output. It writes no path
// on this server. Thus any server can send the parts, also a server that does not have the
// website now, for example after a move.

// exportBackup checks an ExportWebsite job with a snapshot, and gives the job.
func (d *Deps) exportBackup(req *agentv1.ExportWebsiteRequest) (jobs.Job, error) {
	websiteID, unixUser, snap := req.GetWebsiteId(), req.GetUnixUser(), req.GetSnapshotId()
	if err := errors.Join(validate.ID(websiteID), validate.UnixUser(unixUser)); err != nil {
		return jobs.Job{}, err
	}
	if !snapshotID.MatchString(snap) {
		return jobs.Job{}, errors.New("the snapshot ID is not valid")
	}
	if req.GetDatabasesOnly() {
		return jobs.Job{}, errors.New("the download of a backup sends the parts that are in the snapshot; it has no databases_only")
	}
	// A website on this server has the Unix user of the request (adversarial review, finding
	// X2-01).
	if err := d.checkOwner(websiteID, unixUser); err != nil {
		return jobs.Job{}, err
	}
	r, err := newRepo(req.GetTarget(), req.GetCredentials())
	if err != nil {
		return jobs.Job{}, err
	}
	parts := map[string]bool{}
	addPart := func(id string) error {
		if err := validate.ID(id); err != nil {
			return fmt.Errorf("the export part: %w", err)
		}
		if parts[id] {
			return fmt.Errorf("the export part %s is in the job two times", id)
		}
		parts[id] = true
		return nil
	}
	if req.GetFilesPart() != "" {
		if err := addPart(req.GetFilesPart()); err != nil {
			return jobs.Job{}, err
		}
	}
	for _, db := range req.GetDatabases() {
		if err := sqlEngine(db.GetEngine()); err != nil {
			return jobs.Job{}, err
		}
		if err := validate.TenantDatabaseName(unixUser, db.GetName()); err != nil {
			return jobs.Job{}, err
		}
		if err := addPart(db.GetPart()); err != nil {
			return jobs.Job{}, err
		}
	}
	if len(parts) == 0 {
		return jobs.Job{}, errors.New("the export job has no part")
	}
	if d.Exports == nil {
		return jobs.Job{}, errors.New("this agent cannot send an account export")
	}
	sent := map[string]any{}
	record := func(part string, size int64, sum string) {
		sent[part] = map[string]any{"sizeBytes": size, "sha256": sum}
	}
	return jobs.Job{ID: req.GetJobId(), Key: websiteID, Long: true, Steps: []jobs.Step{
		{Name: "Send database dumps", Do: func(ctx context.Context) error {
			// The snapshot is a snapshot of this website. The panel checks this too.
			if err := d.checkSnapshotOf(ctx, r, snap, websiteID); err != nil {
				return err
			}
			for _, db := range req.GetDatabases() {
				size, sum, err := d.exportBackupDump(ctx, r, snap, unixUser, db)
				if err != nil {
					return fmt.Errorf("database %s: %w", db.GetName(), err)
				}
				record(db.GetPart(), size, sum)
			}
			return nil
		}},
		{Name: "Send files", Do: func(ctx context.Context) error {
			if req.GetFilesPart() == "" {
				return nil
			}
			size, sum, err := d.exportBackupFiles(ctx, r, snap, websiteID, unixUser, req.GetFilesPart())
			if err != nil {
				return err
			}
			record(req.GetFilesPart(), size, sum)
			return nil
		}},
	}, Result: func() map[string]any {
		return map[string]any{"parts": sent}
	}}, nil
}

// checkSnapshotOf gives an error when the snapshot is not a snapshot of the website.
func (d *Deps) checkSnapshotOf(ctx context.Context, r repo, snap, websiteID string) error {
	out, err := d.restic(ctx, r, "snapshots", snap)
	if err != nil {
		return err
	}
	var found []struct {
		Tags []string `json:"tags"`
	}
	if err := json.Unmarshal([]byte(lastJSONLine(out)), &found); err != nil || len(found) != 1 {
		return errors.New("the agent cannot read the snapshot from the backup storage")
	}
	if !slices.Contains(found[0].Tags, "website="+websiteID) {
		return errors.New("the snapshot is not a snapshot of this website")
	}
	return nil
}

// exportBackupDump sends the dump of one database in a snapshot to the panel.
func (d *Deps) exportBackupDump(ctx context.Context, r repo, snap, unixUser string, db *agentv1.ExportDatabase) (int64, string, error) {
	drv, err := sqlOf(db.GetEngine())
	if err != nil {
		return 0, "", err
	}
	release, err := d.backupSlot(ctx)
	if err != nil {
		return 0, "", err
	}
	defer release()
	file := filepath.Join(d.dumpDir(unixUser), dumpFile(db.GetEngine(), db.GetName()))
	return d.sendPart(ctx, db.GetPart(), func(ctx context.Context, w io.Writer) error {
		return writeDumpPart(db.GetEngine(), drv, w, func(w io.Writer) error {
			return d.resticStream(ctx, r, nil, w, "dump", snap, file)
		})
	})
}

// exportBackupFiles sends the archive of the files of a website in a snapshot to the panel. The
// archive does not have a file that is larger than the disk limit of the website, as the
// archive of the files of the website does not.
func (d *Deps) exportBackupFiles(ctx context.Context, r repo, snap, websiteID, unixUser, part string) (int64, string, error) {
	var maxBytes int64
	if site, err := d.State.Get(websiteID); err == nil && site != nil {
		maxBytes = max(site.Website.GetLimits().GetDiskBytes(), 0)
	}
	release, err := d.backupSlot(ctx)
	if err != nil {
		return 0, "", err
	}
	defer release()
	app := d.Host.AppDir(unixUser)
	return d.sendPart(ctx, part, func(ctx context.Context, w io.Writer) error {
		pr, pw := io.Pipe()
		dumped := make(chan error, 1)
		go func() {
			err := d.resticStream(ctx, r, nil, pw, "dump", snap, app)
			pw.CloseWithError(err)
			dumped <- err
		}()
		_, err := sitearchive.FromTar(pr, app, maxBytes, w)
		if err != nil {
			// restic stops when the conversion stops early.
			pr.CloseWithError(errExportStopped)
			<-dumped
			return err
		}
		// A tar stream that stops at the end of an entry is a complete tar stream. Only the
		// exit status of restic tells that the dump is complete.
		_, _ = io.Copy(io.Discard, pr)
		return <-dumped
	})
}

// allowBackupDump is true for the path of a "restic dump" of the download of a backup: the
// directory of a website, or the dump of one of its databases. The website can be on a
// different server, so the Unix user does not have to exist on this server.
func (d *Deps) allowBackupDump(path string) bool {
	if filepath.Clean(path) != path {
		return false
	}
	user := filepath.Base(filepath.Dir(path))
	if validate.UnixUser(user) == nil && path == d.Host.AppDir(user) {
		return true
	}
	dir, file := filepath.Split(path)
	user = filepath.Base(dir)
	if validate.UnixUser(user) != nil || filepath.Join(d.dumpDir(user), file) != path {
		return false
	}
	base, ok := strings.CutSuffix(file, ".dump")
	if !ok {
		return false
	}
	for _, engine := range engines() {
		if name, ok := strings.CutPrefix(base, engine+"-"); ok && validate.TenantDatabaseName(user, name) == nil {
			return true
		}
	}
	return false
}
