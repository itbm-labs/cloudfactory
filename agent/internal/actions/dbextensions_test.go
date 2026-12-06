package actions

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

func extensionsRequest(add, remove []string) *agentv1.SetDatabaseExtensionsRequest {
	return &agentv1.SetDatabaseExtensionsRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: "postgresql", Name: "acme_x7k2_shop",
		Extensions: add, Remove: remove, DatabaseServer: pgServerID, Customer: customerID}
}

// The superuser makes PostGIS and pgvector. The owner role of the database makes the trusted
// extensions, as the website can. All changes are in one transaction, and DROP has no CASCADE.
func TestSetDatabaseExtensionsInOneTransaction(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d, "postgresql")
	job, err := d.SetDatabaseExtensions(extensionsRequest([]string{"pg_trgm", "postgis", "uuid-ossp", "vector"}, []string{"hstore"}))
	if err != nil {
		t.Fatal(err)
	}
	if len(job.Steps) != 1 || job.Steps[0].Name != "Set extensions" {
		t.Errorf("steps = %v", job.Steps)
	}
	if err := run(t)(job, nil); err != nil {
		t.Fatal(err)
	}
	in := inputsOf(f, execOf("postgresql", pgServerKey)+"psql")
	want := `\connect "acme_x7k2_shop"
SET search_path = pg_catalog, pg_temp;
BEGIN;
DROP EXTENSION IF EXISTS "hstore";
CREATE EXTENSION IF NOT EXISTS "postgis" WITH SCHEMA public;
CREATE EXTENSION IF NOT EXISTS "vector" WITH SCHEMA public;
SET LOCAL ROLE "acme_x7k2_shop:rw";
CREATE EXTENSION IF NOT EXISTS "pg_trgm" WITH SCHEMA public;
CREATE EXTENSION IF NOT EXISTS "uuid-ossp" WITH SCHEMA public;
RESET ROLE;
COMMIT;
`
	if !strings.Contains(in, want) {
		t.Errorf("inputs do not contain\n%s\ninputs:\n%s", want, in)
	}
	if strings.Contains(in, "CASCADE") {
		t.Errorf("the agent removes the objects that use an extension:\n%s", in)
	}
}

// The panel keeps the extension in its list when the job fails. The error tells the user what
// to do, and has no details of the server, so that the panel can show it.
func TestSetDatabaseExtensionsKeepsAnExtensionThatObjectsUse(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d, "postgresql")
	f.Rules = []execx.Rule{{Prefix: execOf("postgresql", pgServerKey) + "psql", Input: `DROP EXTENSION IF EXISTS "vector"`,
		Err: errors.New("psql --username=postgres: exit status 3: ERROR:  cannot drop extension vector because other objects depend on it\nDETAIL:  column embedding of table documents depends on type vector\nHINT:  Use DROP ... CASCADE to drop the dependent objects too.")}}
	err := run(t)(d.SetDatabaseExtensions(extensionsRequest([]string{"pg_trgm"}, []string{"vector"})))
	want := "Objects of the database use the extension vector, so the database keeps its extensions: column embedding of table documents depends on type vector. Remove these objects first, then turn off the extension."
	if err == nil || err.Error() != want {
		t.Errorf("err = %v", err)
	}
	// A different error stays as it is.
	f.Rules[0].Err = errors.New("exit status 2: connection to server failed")
	if err := run(t)(d.SetDatabaseExtensions(extensionsRequest(nil, []string{"vector"}))); err == nil || !strings.Contains(err.Error(), "connection to server failed") {
		t.Errorf("err = %v", err)
	}
}

func TestSetDatabaseExtensionsRefusesBadRequests(t *testing.T) {
	d, _, _ := deps(t)
	customerServers(t, d, "postgresql", "mariadb", "valkey")
	for name, change := range map[string]func(*agentv1.SetDatabaseExtensionsRequest){
		"a name with a quote": func(r *agentv1.SetDatabaseExtensionsRequest) {
			r.Extensions = []string{`vector"; DROP DATABASE postgres; --`}
		},
		"an extension not in the list":      func(r *agentv1.SetDatabaseExtensionsRequest) { r.Extensions = []string{"dblink"} },
		"a name to remove that is bad":      func(r *agentv1.SetDatabaseExtensionsRequest) { r.Remove = []string{"plpgsql"} },
		"a name two times":                  func(r *agentv1.SetDatabaseExtensionsRequest) { r.Extensions = []string{"vector", "vector"} },
		"a name in the two lists":           func(r *agentv1.SetDatabaseExtensionsRequest) { r.Remove = []string{"vector"} },
		"MariaDB":                           func(r *agentv1.SetDatabaseExtensionsRequest) { r.Engine, r.DatabaseServer = "mariadb", mariaServerID },
		"Valkey":                            func(r *agentv1.SetDatabaseExtensionsRequest) { r.Engine, r.DatabaseServer = "valkey", valkeyServerID },
		"a pack engine":                     func(r *agentv1.SetDatabaseExtensionsRequest) { r.Engine = "mysql" },
		"a database of a different website": func(r *agentv1.SetDatabaseExtensionsRequest) { r.Name = "other_zz99_shop" },
		"a system database":                 func(r *agentv1.SetDatabaseExtensionsRequest) { r.Name = "postgres" },
		"no database server":                func(r *agentv1.SetDatabaseExtensionsRequest) { r.DatabaseServer = "" },
	} {
		req := extensionsRequest([]string{"vector"}, nil)
		change(req)
		if _, err := d.SetDatabaseExtensions(req); err == nil {
			t.Errorf("%s: the request was accepted", name)
		}
	}
}

// A new database gets its extensions in the step that makes it, so the steps stay the same.
func TestCreateDatabaseMakesTheExtensions(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d)
	req := &agentv1.CreateDatabaseRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: "postgresql", Name: "acme_x7k2_shop", DatabaseServer: databaseServer("postgresql"), Extensions: []string{"pg_trgm", "vector"}}
	job, err := d.CreateDatabase(req)
	if err != nil {
		t.Fatal(err)
	}
	if len(job.Steps) != 1 {
		t.Errorf("steps = %v", job.Steps)
	}
	if err := run(t)(job, nil); err != nil {
		t.Fatal(err)
	}
	in := strings.Join(f.Inputs, "")
	created, vector, trgm := strings.Index(in, `CREATE DATABASE "acme_x7k2_shop"`), strings.Index(in, `CREATE EXTENSION IF NOT EXISTS "vector" WITH SCHEMA public;`), strings.Index(in, `CREATE EXTENSION IF NOT EXISTS "pg_trgm" WITH SCHEMA public;`)
	if created < 0 || vector < created || trgm < vector {
		t.Errorf("inputs:\n%s", in)
	}

	for _, engine := range []string{"mariadb", "valkey"} {
		req := &agentv1.CreateDatabaseRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: engine, Name: "acme_x7k2_shop", User: "acme_x7k2_shop", Password: "Abcdefghijklmnop1234", DatabaseServer: databaseServer(engine), Extensions: []string{"vector"}}
		if _, err := d.CreateDatabase(req); err == nil || !strings.Contains(err.Error(), "has no extensions") {
			t.Errorf("%s: err = %v", engine, err)
		}
	}
	req.Extensions = []string{"adminpack"}
	if _, err := d.CreateDatabase(req); err == nil {
		t.Error("an extension that is not in the list was accepted")
	}
}

// transcript gives each command of the fake with its stdin, in the order of the calls.
func transcript(f *execx.Fake) string {
	var b strings.Builder
	for i, c := range f.Calls {
		b.WriteString("$ " + c + "\n" + f.Inputs[i])
	}
	return b.String()
}

// pgExtensionsQuery is the query of the extensions that a dump does not have.
const pgExtensionsQuery = "SELECT extname FROM pg_extension WHERE extname IN ('postgis', 'vector')"

// A dump does not have PostGIS and pgvector: the user of a restore cannot make them. The
// superuser makes them again after the restore empties the database, before the load: those
// of the database now, and those that the dump needs.
func TestRestoreMakesTheExtensionsOfTheDatabaseAndOfTheDumpFirst(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d, "postgresql")
	f.Rules = []execx.Rule{{Prefix: execOf("postgresql", pgServerKey) + "psql", Input: pgExtensionsQuery, Output: "SET\nYou are now connected to database \"acme_x7k2_shop\" as user \"postgres\".\nSET\nvector\n"}}
	err := d.restoreDump(context.Background(), testServer("postgresql"), "acme_x7k2_shop", []string{"postgis", "vector"}, func(ctx context.Context, client []string) error {
		return d.Run.Stream(ctx, strings.NewReader("PGDMP"), nil, client[0], client[1:]...)
	})
	if err != nil {
		t.Fatal(err)
	}
	all := strings.Join(f.Inputs, "")
	query, empty := strings.Index(all, pgExtensionsQuery), strings.Index(all, "DROP SCHEMA IF EXISTS public CASCADE;")
	made, load := strings.Index(all, "BEGIN;\nCREATE EXTENSION IF NOT EXISTS \"postgis\" WITH SCHEMA public;\nCREATE EXTENSION IF NOT EXISTS \"vector\" WITH SCHEMA public;\nCOMMIT;\n"), strings.Index(all, "PGDMP")
	if query < 0 || empty < query || made < empty || load < made {
		t.Errorf("the restore does not make the extensions between the empty database and the load:\n%s", all)
	}
	if strings.Count(all, `CREATE EXTENSION IF NOT EXISTS "vector"`) != 1 {
		t.Errorf("the restore makes an extension two times:\n%s", all)
	}
	if strings.Contains(all, "SET LOCAL ROLE") {
		t.Errorf("a restore makes a trusted extension: the dump has it:\n%s", all)
	}

	// MariaDB has no extensions.
	d, f, _ = deps(t)
	customerServers(t, d, "mariadb")
	if err := d.restoreDump(context.Background(), testServer("mariadb"), "acme_x7k2_shop", nil, func(context.Context, []string) error { return nil }); err != nil {
		t.Fatal(err)
	}
	if all := strings.Join(f.Inputs, ""); strings.Contains(all, "EXTENSION") || strings.Contains(all, "pg_extension") {
		t.Errorf("inputs:\n%s", all)
	}
}

// The result of a backup has the extensions that each dump does not have. The panel keeps them
// with the snapshot.
func TestBackupRecordsTheExtensionsOfEachDump(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d, "mariadb", "postgresql")
	os.MkdirAll(d.Host.AppDir("acme_x7k2"), 0o755)
	f.Rules = []execx.Rule{
		{Prefix: "/usr/local/bin/cf-agent jail --ro ", Output: `{"message_type":"summary","snapshot_id":"1a2b3c4d","total_bytes_processed":2048}`},
		{Prefix: execOf("postgresql", pgServerKey) + "psql", Input: "\\connect \"acme_x7k2_shop\"\nSET search_path = pg_catalog, pg_temp;\n" + pgExtensionsQuery, Output: "postgis\nvector\n"},
	}
	job, err := d.Backup(&agentv1.BackupRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Kind: "manual", Target: "s3:b/c", Databases: []*agentv1.DatabaseRef{
		{Engine: "mariadb", Name: "acme_x7k2_blog", DatabaseServer: mariaServerID},
		{Engine: "postgresql", Name: "acme_x7k2_shop", DatabaseServer: pgServerID},
		{Engine: "postgresql", Name: "acme_x7k2_app", DatabaseServer: pgServerID},
	}})
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	got := job.Result()["extensions"].(map[string]any)
	if len(got) != 1 || !slices.Equal(got["postgresql:acme_x7k2_shop"].([]string), []string{"postgis", "vector"}) {
		t.Errorf("extensions = %v", got)
	}
	// The query comes after the dump: the service runs then.
	all := transcript(f)
	if dump, query := strings.Index(all, "pg_dump --username=postgres --format=custom --no-owner --no-privileges --exclude-extension=postgis --exclude-extension=vector acme_x7k2_shop"), strings.Index(all, "\\connect \"acme_x7k2_shop\"\nSET search_path = pg_catalog, pg_temp;\n"+pgExtensionsQuery); dump < 0 || query < dump {
		t.Errorf("calls:\n%s", all)
	}
}

func restoreRequest(item string, sum [32]byte, extensions []string) *agentv1.RestoreRequest {
	return &agentv1.RestoreRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", SnapshotId: "1a2b3c4d", Scope: "database", Item: item, Target: "s3:b/c",
		DumpSha256: hex.EncodeToString(sum[:]), DatabaseServer: pgServerID, Extensions: extensions}
}

// A database that the user made again after the backup has no extensions. The restore makes
// the extensions of the backup before it loads the dump (review of PR 4 of stream L).
func TestRestoreOfADatabaseMakesTheExtensionsOfTheBackup(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d, "postgresql")
	dump := []byte("PGDMP-places")
	file := filepath.Join(d.DataDir, "restore", jobID, d.DataDir, "dumps", "acme_x7k2", "postgresql-acme_x7k2_shop.dump")
	f.Rules = []execx.Rule{ownSnapshot, {Prefix: "restic --repo s3:b/c --password-file  --json --retry-lock 30m restore", Do: func() error { return writeFile(file, dump) }}}
	if err := run(t)(d.Restore(restoreRequest("postgresql:acme_x7k2_shop", sha256.Sum256(dump), []string{"postgis", "vector"}))); err != nil {
		t.Fatal(err)
	}
	all := transcript(f)
	empty := strings.Index(all, "DROP SCHEMA IF EXISTS public CASCADE;")
	made := strings.Index(all, "BEGIN;\nCREATE EXTENSION IF NOT EXISTS \"postgis\" WITH SCHEMA public;\nCREATE EXTENSION IF NOT EXISTS \"vector\" WITH SCHEMA public;\nCOMMIT;\n")
	load := strings.Index(all, "pg_restore --host=127.0.0.1 --username=cfrestore_")
	if empty < 0 || made < empty || load < made {
		t.Errorf("the restore does not make the extensions of the backup before the load:\n%s", all)
	}
}

// A full restore of a website makes the extensions of each PostgreSQL dump before it loads
// the dump.
func TestFullRestoreMakesTheExtensionsOfEachDatabase(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d, "mariadb", "postgresql")
	req, rule := fullRestore(t, d, map[string]string{"mariadb-acme_x7k2_shop.dump": "CREATE TABLE shop (id int);\n", "postgresql-acme_x7k2_blog.dump": "PGDMP blog"})
	req.Databases[1].Extensions = []string{"vector"}
	f.Rules = []execx.Rule{ownSnapshot, rule}
	if err := run(t)(d.Restore(req)); err != nil {
		t.Fatal(err)
	}
	all := transcript(f)
	made := strings.Index(all, "\\connect \"acme_x7k2_blog\"\nSET search_path = pg_catalog, pg_temp;\nBEGIN;\nCREATE EXTENSION IF NOT EXISTS \"vector\" WITH SCHEMA public;\nCOMMIT;\n")
	load := strings.Index(all, "pg_restore --host=127.0.0.1 --username=cfrestore_")
	if made < 0 || load < made {
		t.Errorf("the full restore does not make the extension before the load:\n%s", all)
	}
	bad, _ := fullRestore(t, d, nil)
	bad.Databases[0].Extensions = []string{"vector"}
	if _, err := d.Restore(bad); err == nil {
		t.Error("a MariaDB database of a full restore can have extensions")
	}
}

func TestRestoreRefusesBadExtensions(t *testing.T) {
	d, _, _ := deps(t)
	customerServers(t, d, "postgresql", "mariadb")
	sum := sha256.Sum256([]byte("PGDMP"))
	for name, req := range map[string]*agentv1.RestoreRequest{
		"a name with a quote":          restoreRequest("postgresql:acme_x7k2_shop", sum, []string{`vector"; DROP DATABASE postgres; --`}),
		"an extension not in the list": restoreRequest("postgresql:acme_x7k2_shop", sum, []string{"dblink"}),
		"a name two times":             restoreRequest("postgresql:acme_x7k2_shop", sum, []string{"vector", "vector"}),
		"MariaDB":                      restoreRequest("mariadb:acme_x7k2_shop", sum, []string{"vector"}),
		"a full website":               {JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", SnapshotId: "1a2b3c4d", Scope: "website", Target: "s3:b/c", Extensions: []string{"vector"}},
	} {
		if _, err := d.Restore(req); err == nil {
			t.Errorf("%s: the request was accepted", name)
		}
	}
}

// A staging copy makes the extensions of the source that the dump does not have in the new
// database, before it loads the dump.
func TestCopyOfADatabaseMakesTheExtensionsOfTheSource(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d, "postgresql")
	f.Rules = []execx.Rule{{Prefix: execOf("postgresql", pgServerKey) + "psql", Input: "\\connect \"acme_x7k2_shop\"\nSET search_path = pg_catalog, pg_temp;\nSELECT extname", Output: "vector\n"}}
	srv := testServer("postgresql")
	if err := d.copyDatabase(context.Background(), srv, "acme_x7k2_shop", srv, "staging_ab12_shop"); err != nil {
		t.Fatal(err)
	}
	all := transcript(f)
	want := "\\connect \"staging_ab12_shop\"\nSET search_path = pg_catalog, pg_temp;\nBEGIN;\nCREATE EXTENSION IF NOT EXISTS \"vector\" WITH SCHEMA public;\nCOMMIT;\n"
	made, empty, load := strings.Index(all, want), strings.LastIndex(all, "DROP SCHEMA IF EXISTS public CASCADE;"), strings.Index(all, "pg_restore --host=127.0.0.1")
	if made < 0 || made < empty || load < made {
		t.Errorf("the copy does not have the extension before the load:\n%s", all)
	}
	if strings.Contains(all, `"postgis"`) {
		t.Errorf("the copy made an extension that the source does not have:\n%s", all)
	}
}

func TestDumpHasNoExtensionThatNeedsASuperuser(t *testing.T) {
	args := pgDriver{}.dumpArgs("acme_x7k2_shop")
	if args[len(args)-1] != "acme_x7k2_shop" {
		t.Errorf("args = %v", args)
	}
	for _, e := range pgSuperuserExtensions {
		if validate.PostgresExtension(e) != nil {
			t.Errorf("%s is not in the set postgresExtensions", e)
		}
		if !slices.Contains(args, "--exclude-extension="+e) {
			t.Errorf("the dump has %s: %v", e, args)
		}
	}
}

// The dump of an account export has all the extensions: a person loads it as a superuser.
func TestArchiveDumpHasAllExtensions(t *testing.T) {
	args := pgDriver{}.archiveDumpArgs("acme_x7k2_shop")
	if !slices.Equal(args, []string{"pg_dump", "--username=postgres", "--format=custom", "--no-owner", "--no-privileges", "acme_x7k2_shop"}) {
		t.Errorf("args = %v", args)
	}
}
