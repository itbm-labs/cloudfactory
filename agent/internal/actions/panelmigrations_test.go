package actions

import (
	"archive/tar"
	"bytes"
	"strings"
	"testing"
)

// migrationsTar makes the archive that "podman cp CONTAINER:/app/database/migrations -" writes.
func migrationsTar(t *testing.T, files map[string]string, extra ...*tar.Header) []byte {
	t.Helper()
	var b bytes.Buffer
	tw := tar.NewWriter(&b)
	if err := tw.WriteHeader(&tar.Header{Name: "migrations/", Typeflag: tar.TypeDir, Mode: 0o755}); err != nil {
		t.Fatal(err)
	}
	for name, content := range files {
		if err := tw.WriteHeader(&tar.Header{Name: "migrations/" + name, Typeflag: tar.TypeReg, Mode: 0o644, Size: int64(len(content))}); err != nil {
			t.Fatal(err)
		}
		if _, err := tw.Write([]byte(content)); err != nil {
			t.Fatal(err)
		}
	}
	for _, h := range extra {
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	return b.Bytes()
}

func TestMigrationHashesReadsOnlyTheMigrationFiles(t *testing.T) {
	archive := migrationsTar(t, map[string]string{
		"2026_01_01_000000_create_users.php": "<?php // users",
		"2026_02_01_000000_add_jobs.php":     "<?php // jobs",
		"README.md":                          "not a migration",
	},
		&tar.Header{Name: "migrations/link.php", Typeflag: tar.TypeSymlink, Linkname: "/etc/shadow"},
		&tar.Header{Name: "migrations/sub/2026_03_01_000000_other.php", Typeflag: tar.TypeReg, Size: 0},
		&tar.Header{Name: "other/2026_04_01_000000_other.php", Typeflag: tar.TypeReg, Size: 0},
	)
	hashes, err := migrationHashes(bytes.NewReader(archive))
	if err != nil {
		t.Fatal(err)
	}
	if len(hashes) != 2 || hashes["2026_01_01_000000_create_users.php"] == "" || hashes["2026_02_01_000000_add_jobs.php"] == "" {
		t.Fatalf("hashes = %v, want the two migration files only", hashes)
	}
}

func TestMigrationHashesRefusesAnEmptyOrLargeArchive(t *testing.T) {
	if _, err := migrationHashes(bytes.NewReader(migrationsTar(t, map[string]string{"README.md": "x"}))); err == nil {
		t.Fatal("an image with no migrations must fail the check")
	}
	// Only the header: the check refuses the file before it reads the content.
	var big bytes.Buffer
	if err := tar.NewWriter(&big).WriteHeader(&tar.Header{Name: "migrations/2026_01_01_000000_big.php", Typeflag: tar.TypeReg, Size: maxMigrationFile + 1}); err != nil {
		t.Fatal(err)
	}
	if _, err := migrationHashes(bytes.NewReader(big.Bytes())); err == nil {
		t.Fatal("a migration file larger than the limit must fail the check")
	}
	if _, err := migrationHashes(strings.NewReader("not a tar archive")); err == nil {
		t.Fatal("a broken archive must fail the check")
	}
}

func TestChangedMigrations(t *testing.T) {
	current := map[string]string{"a.php": "1", "b.php": "2", "c.php": "3"}
	next := map[string]string{"a.php": "1", "b.php": "changed", "d.php": "4"}
	got := changedMigrations(current, next)
	if strings.Join(got, ",") != "b.php,c.php" {
		t.Fatalf("changed = %v, want the changed and the removed migration", got)
	}
	if got := changedMigrations(current, map[string]string{"a.php": "1", "b.php": "2", "c.php": "3", "e.php": "5"}); len(got) != 0 {
		t.Fatalf("a new migration is not a change: %v", got)
	}
	err := migrationsError("0.4.0", "0.5.0", []string{"1.php", "2.php", "3.php", "4.php", "5.php", "6.php", "7.php"})
	if !strings.Contains(err.Error(), "release 0.5.0 changes 7 migrations of release 0.4.0") || !strings.Contains(err.Error(), "and 2 more") {
		t.Fatalf("error = %v", err)
	}
}
