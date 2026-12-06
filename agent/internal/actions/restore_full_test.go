package actions

import (
	"crypto/sha256"
	"encoding/hex"
	"path/filepath"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// G18: a full restore of a website with its databases.

// fullRestore gives the request of a full restore with a MariaDB and a PostgreSQL database,
// and a rule of the fake runner that "restores" the files and the two dumps.
func fullRestore(t *testing.T, d *Deps, dumps map[string]string) (*agentv1.RestoreRequest, execx.Rule) {
	t.Helper()
	staging := d.stageDir(jobID)
	sum := func(s string) string { h := sha256.Sum256([]byte(s)); return hex.EncodeToString(h[:]) }
	req := &agentv1.RestoreRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", SnapshotId: "1a2b3c4d", Scope: "website", Target: "s3:b/c", Customer: customerID, Databases: []*agentv1.DatabaseRestore{
		{Engine: "mariadb", Name: "acme_x7k2_shop", DumpSha256: sum("CREATE TABLE shop (id int);\n"), DatabaseServer: mariaServerID},
		{Engine: "postgresql", Name: "acme_x7k2_blog", DumpSha256: sum("PGDMP blog"), DatabaseServer: pgServerID},
	}}
	rule := execx.Rule{Prefix: "restic --repo s3:b/c --password-file  --json --retry-lock 30m restore", Do: func() error {
		if err := writeFile(filepath.Join(staging, d.Host.AppDir("acme_x7k2"), "public/index.php"), []byte("<?php\n")); err != nil {
			return err
		}
		for name, content := range dumps {
			if err := writeFile(filepath.Join(staging, d.dumpDir("acme_x7k2"), name), []byte(content)); err != nil {
				return err
			}
		}
		return nil
	}}
	return req, rule
}

func TestFullRestoreRestoresTheFilesAndThenTheDatabases(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d, "mariadb", "postgresql")
	req, rule := fullRestore(t, d, map[string]string{"mariadb-acme_x7k2_shop.dump": "CREATE TABLE shop (id int);\n", "postgresql-acme_x7k2_blog.dump": "PGDMP blog"})
	f.Rules = []execx.Rule{ownSnapshot, rule}
	if err := run(t)(d.Restore(req)); err != nil {
		t.Fatal(err)
	}
	app := d.Host.AppDir("acme_x7k2")
	staging := d.stageDir(jobID)
	if !f.Called("restic --repo s3:b/c --password-file  --json --retry-lock 30m restore 1a2b3c4d --target " + staging + " --include " + app + " --include " + d.dumpDir("acme_x7k2")) {
		t.Errorf("calls = %v", f.Calls)
	}
	// The files first, then each database as a temporary user of that database.
	copied, maria, pg := -1, -1, -1
	for i, c := range f.Calls {
		switch {
		case strings.Contains(c, "tar --create --file=- --directory="+staging+app+" -- ."):
			copied = i
		case strings.Contains(c, "mariadb --sandbox --local-infile=0 --user=cfdefiner_") && strings.HasSuffix(c, "--batch acme_x7k2_shop"):
			maria = i
		case strings.Contains(c, "pg_restore") && strings.Contains(c, "acme_x7k2_blog"):
			pg = i
		}
	}
	if copied < 0 || maria < copied || pg < copied {
		t.Errorf("copy %d, MariaDB %d, PostgreSQL %d: calls = %v", copied, maria, pg, f.Calls)
	}
}

// The agent checks each dump before the website changes.
func TestFullRestoreChangesNothingWhenADumpIsWrong(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d, "mariadb", "postgresql")
	for _, dumps := range []map[string]string{
		// The second dump is changed.
		{"mariadb-acme_x7k2_shop.dump": "CREATE TABLE shop (id int);\n", "postgresql-acme_x7k2_blog.dump": "DROP DATABASE postgres"},
		// The second dump is not in the snapshot.
		{"mariadb-acme_x7k2_shop.dump": "CREATE TABLE shop (id int);\n"},
	} {
		req, rule := fullRestore(t, d, dumps)
		f.Rules = []execx.Rule{ownSnapshot, rule}
		f.Calls = nil
		err := run(t)(d.Restore(req))
		if err == nil || !strings.Contains(err.Error(), "acme_x7k2_blog") {
			t.Fatalf("err = %v", err)
		}
		for _, c := range f.Calls {
			if strings.Contains(c, "tar --create") || strings.Contains(c, "--env-file") || strings.Contains(c, "-delete") {
				t.Errorf("the website changed: %s", c)
			}
		}
	}
}

func TestFullRestoreRefusesABadListOfDatabases(t *testing.T) {
	d, _, _ := deps(t)
	customerServers(t, d, "mariadb", "postgresql")
	for name, change := range map[string]func(r *agentv1.RestoreRequest){
		"a database of a different website": func(r *agentv1.RestoreRequest) { r.Databases[0].Name = "bolt_k3m9_shop" },
		"no hash":                           func(r *agentv1.RestoreRequest) { r.Databases[1].DumpSha256 = "" },
		"an unknown engine":                 func(r *agentv1.RestoreRequest) { r.Databases[0].Engine = "oracle" },
		"no database server":                func(r *agentv1.RestoreRequest) { r.Databases[0].DatabaseServer = "../x" },
		"a database twice":                  func(r *agentv1.RestoreRequest) { r.Databases[1] = r.Databases[0] },
		"a list with one file":              func(r *agentv1.RestoreRequest) { r.Scope, r.Item = "file", "/public/index.php" },
	} {
		req, _ := fullRestore(t, d, nil)
		change(req)
		if _, err := d.Restore(req); err == nil {
			t.Errorf("%s: the agent accepted the restore", name)
		}
	}
}
