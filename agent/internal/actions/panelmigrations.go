package actions

import (
	"archive/tar"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"path"
	"regexp"
	"slices"
)

// G20: the check of the migrations before an update of the panel.
//
// In release 0.x, a release can change a migration of an earlier release. The API runs only
// the migrations that are new for its database, so a changed migration does not run, and the
// tables do not agree with the new code. Thus the agent compares the migrations of the image
// of the current panel with the migrations of the image of the new release, and refuses the
// update when a migration of the current image is missing or different in the new image.

// panelMigrationsDir is the directory of the migrations in the image of the panel API
// (images/panel-api/Containerfile).
const panelMigrationsDir = "/app/database/migrations"

// The limits of the archive of the migrations: "podman cp" writes it from an image. The agent
// keeps at most 8 MiB of the output of a command (execx.MaxOutput).
const (
	maxMigrationFiles = 5000
	maxMigrationFile  = 1 << 20
	maxMigrationBytes = 8 << 20
)

// migrationName is the name of a migration file, for example
// "2026_01_01_000000_create_users_table.php".
var migrationName = regexp.MustCompile(`^[0-9A-Za-z_]{1,200}\.php$`)

// migrationHashes reads the tar archive of the migrations directory, and gives the SHA-256 sum
// of each migration file by its name. It reads only regular files directly in the directory,
// and it refuses an archive that is too large.
func migrationHashes(r io.Reader) (map[string]string, error) {
	hashes := map[string]string{}
	tr := tar.NewReader(io.LimitReader(r, maxMigrationBytes+1))
	var total int64
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return nil, fmt.Errorf("read the migrations: %w", err)
		}
		if h.Typeflag != tar.TypeReg {
			continue
		}
		// The archive has the directory itself: "migrations/<file>".
		dir, name := path.Split(path.Clean(h.Name))
		if path.Clean(dir) != path.Base(panelMigrationsDir) || !migrationName.MatchString(name) {
			continue
		}
		if len(hashes) >= maxMigrationFiles {
			return nil, errors.New("the image has too many migration files")
		}
		total += h.Size
		if h.Size < 0 || h.Size > maxMigrationFile || total > maxMigrationBytes {
			return nil, errors.New("the migration files of the image are too large")
		}
		sum := sha256.New()
		if _, err := io.Copy(sum, tr); err != nil {
			return nil, fmt.Errorf("read the migrations: %w", err)
		}
		hashes[name] = hex.EncodeToString(sum.Sum(nil))
	}
	if len(hashes) == 0 {
		return nil, errors.New("the image has no migration files in " + panelMigrationsDir)
	}
	return hashes, nil
}

// changedMigrations gives the migrations of the current release that the new release does not
// have, or that it changed, in alphabetical order. A new migration is not a change.
func changedMigrations(current, next map[string]string) []string {
	var changed []string
	for name, sum := range current {
		if next[name] != sum {
			changed = append(changed, name)
		}
	}
	slices.Sort(changed)
	return changed
}

// migrationsError explains the changed migrations, with the first five names.
func migrationsError(from, to string, changed []string) error {
	names := changed
	more := ""
	if len(names) > 5 {
		names, more = names[:5], fmt.Sprintf(" and %d more", len(changed)-5)
	}
	return fmt.Errorf("release %s changes %d migrations of release %s (%v%s). An update in place cannot keep the data of the panel. Refer to \"Update to a new release\" in the installation guide",
		to, len(changed), from, names, more)
}
