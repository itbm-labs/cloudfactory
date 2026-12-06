package actions

import (
	"os"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// G15: the password hashes of the database users in a backup, and a user that the panel makes
// again with its hash.

const (
	mariaHash  = "*6BB4837EB74329105EE4568DDA7DC67ED2CA2AD9"
	pgHash     = "SCRAM-SHA-256$4096:c2FsdHNhbHRzYWx0c2FsdA==$dGVzdHRlc3R0ZXN0dGVzdHRlc3R0ZXN0dGVzdHRlc3Q=:dGVzdHRlc3R0ZXN0dGVzdHRlc3R0ZXN0dGVzdHRlc3Q="
	valkeyHash = "5e884898da28047151d0e56f8dc6292773603d0d6aabbdd62a11ef721d1542d8"
)

func TestABackupGivesThePasswordHashesOfTheUsers(t *testing.T) {
	d, f, _ := deps(t)
	customerServers(t, d, "mariadb", "postgresql")
	os.MkdirAll(d.Host.AppDir("acme_x7k2"), 0o755)
	f.Rules = []execx.Rule{
		{Prefix: "/usr/local/bin/cf-agent jail --ro ", Output: `{"message_type":"summary","snapshot_id":"aa11","total_bytes_processed":1}`},
		{Prefix: execOf("mariadb", mariaServerKey) + "mariadb", Input: "WHERE User = 'acme_x7k2_shop'", Output: mariaHash + "\n"},
		// A user with a different plugin has no hash in the answer.
		{Prefix: execOf("mariadb", mariaServerKey) + "mariadb", Input: "WHERE User = 'acme_x7k2_sso'", Output: ""},
		{Prefix: execOf("postgresql", pgServerKey) + "psql", Input: "SELECT rolpassword", Output: pgHash + "\n"},
	}
	job, err := d.Backup(&agentv1.BackupRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Kind: "manual", Target: "s3:b/c",
		Users: []*agentv1.DatabaseRef{
			{Engine: "mariadb", Name: "acme_x7k2_shop", DatabaseServer: mariaServerID},
			{Engine: "mariadb", Name: "acme_x7k2_sso", DatabaseServer: mariaServerID},
			{Engine: "postgresql", Name: "acme_x7k2_app", DatabaseServer: pgServerID},
		}})
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	got, _ := job.Result()["userHashes"].(map[string]any)
	if len(got) != 2 || got["mariadb:acme_x7k2_shop"] != mariaHash || got["postgresql:acme_x7k2_app"] != pgHash {
		t.Errorf("userHashes = %v", got)
	}
	in := strings.Join(f.Inputs, "")
	if !strings.Contains(in, "SELECT authentication_string FROM mysql.user WHERE User = 'acme_x7k2_shop' AND plugin = 'mysql_native_password';") ||
		!strings.Contains(in, "SELECT rolpassword FROM pg_authid WHERE rolname = 'acme_x7k2_app';") {
		t.Errorf("inputs = %s", in)
	}
}

func TestABackupRefusesAUserOfADifferentWebsite(t *testing.T) {
	d, _, _ := deps(t)
	os.MkdirAll(d.Host.AppDir("acme_x7k2"), 0o755)
	for _, u := range []*agentv1.DatabaseRef{
		{Engine: "mariadb", Name: "other_x7k2_shop", DatabaseServer: mariaServerID},
		{Engine: "mariadb", Name: "acme_x7k2_shop", DatabaseServer: "../x"},
		{Engine: "oracle", Name: "acme_x7k2_shop", DatabaseServer: mariaServerID},
	} {
		if _, err := d.Backup(&agentv1.BackupRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Kind: "manual", Target: "s3:b/c", Users: []*agentv1.DatabaseRef{u}}); err == nil {
			t.Errorf("accepted %v", u)
		}
	}
}

func TestANewUserGetsThePasswordOfAHash(t *testing.T) {
	for engine, hash := range map[string]string{"mariadb": mariaHash, "postgresql": pgHash} {
		d, f, _ := deps(t)
		customerServers(t, d)
		req := &agentv1.SetDatabaseUserRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: engine, Name: "acme_x7k2_shop", Create: true, PasswordHash: hash,
			DatabaseServer: databaseServer(engine), Grants: []*agentv1.DatabaseGrant{{Database: "acme_x7k2_shop", Privileges: "readwrite"}}, WebsiteDatabases: []string{"acme_x7k2_shop"}}
		if err := run(t)(d.SetDatabaseUser(req)); err != nil {
			t.Fatal(engine, err)
		}
		in := strings.Join(f.Inputs, "")
		want := "ALTER USER 'acme_x7k2_shop'@'169.254.80.1' IDENTIFIED BY PASSWORD '" + mariaHash + "';"
		if engine == "postgresql" {
			want = `ALTER ROLE "acme_x7k2_shop" PASSWORD '` + pgHash + "';"
		}
		if !strings.Contains(in, want) {
			t.Errorf("%s: inputs do not contain %s:\n%s", engine, want, in)
		}
	}
}

func TestAUserRefusesAHashThatIsNotValid(t *testing.T) {
	d, _, _ := deps(t)
	for engine, hashes := range map[string][]string{
		"mariadb":    {pgHash, valkeyHash, "*6BB4837EB74329105EE4568DDA7DC67ED2CA2AD9'; DROP USER x; --", "*abc"},
		"postgresql": {mariaHash, "md5abcdef", "SCRAM-SHA-256$4096:x$y:z"},
		"valkey":     {mariaHash, strings.ToUpper(valkeyHash)},
	} {
		for _, hash := range hashes {
			req := &agentv1.SetDatabaseUserRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: engine, Name: "acme_x7k2_shop", PasswordHash: hash, DatabaseServer: databaseServer(engine)}
			if _, err := d.SetDatabaseUser(req); err == nil {
				t.Errorf("%s: accepted %q", engine, hash)
			}
		}
	}
	// A password and a hash together.
	req := &agentv1.SetDatabaseUserRequest{JobId: jobID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: "mariadb", Name: "acme_x7k2_shop", PasswordHash: mariaHash, Password: "Abcdefghijklmnop1234", DatabaseServer: databaseServer("mariadb")}
	if _, err := d.SetDatabaseUser(req); err == nil {
		t.Error("accepted a password and a hash")
	}
}

func TestAValkeyUserKeepsItsHash(t *testing.T) {
	d, _, _ := deps(t)
	v := newFakeValkey(d)
	if err := run(t)(d.CreateDatabase(valkeyRequest("acme_x7k2_cache"))); err != nil {
		t.Fatal(err)
	}
	req := &agentv1.SetDatabaseUserRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: "valkey", Name: "acme_x7k2_cache", PasswordHash: valkeyHash, Access: "website", DatabaseServer: databaseServer("valkey"),
		Grants: []*agentv1.DatabaseGrant{{Database: "acme_x7k2_cache", Privileges: "readwrite"}}, WebsiteDatabases: []string{"acme_x7k2_cache"}}
	if err := run(t)(d.SetDatabaseUser(req)); err != nil {
		t.Fatal(err)
	}
	if !v.got("ACL SETUSER acme_x7k2_cache resetpass #"+valkeyHash) || !v.got("CLIENT KILL USER acme_x7k2_cache") {
		t.Errorf("commands = %v", v.commands)
	}
	hash, err := d.userHash(t.Context(), customerValkey, "acme_x7k2_cache")
	if err != nil || hash != valkeyHash {
		t.Errorf("hash = %q, err = %v", hash, err)
	}
}
