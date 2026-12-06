package actions

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"strings"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// G15: the password hashes of the database users of a website. A backup reads the hash of
// each user, and the result of the job gives the hashes to the panel. When the panel makes a
// website again from its backup (a deleted website, or a website of a server that is lost),
// it makes each user again with its hash. The application of the website then connects with
// the password in its configuration.
//
// The hash of a MariaDB user is mysql_native_password, of a PostgreSQL user SCRAM-SHA-256,
// and of a Valkey user SHA-256. A database of a pack has no hash: the pack contract has no
// command for it.

// checkUserHash checks that a hash is a hash of the engine. The rule databasePasswordHash
// permits only letters, digits and "*$:+/=", so a hash is safe in SQL.
func checkUserHash(engine, hash string) error {
	if err := validate.DatabasePasswordHash(hash); err != nil {
		return err
	}
	ok := false
	switch engine {
	case "mariadb":
		ok = strings.HasPrefix(hash, "*")
	case "postgresql":
		ok = strings.HasPrefix(hash, "SCRAM-SHA-256$")
	case "valkey":
		ok = !strings.HasPrefix(hash, "*") && !strings.HasPrefix(hash, "SCRAM")
	}
	if !ok {
		return fmt.Errorf("the password hash is not a hash of %s", engineLabel(engine))
	}
	return nil
}

// userHash gives the password hash of a database user, or "" when the user has no hash that
// the agent can set again, for example a MariaDB user with a different authentication plugin.
func (d *Deps) userHash(ctx context.Context, s dbServer, user string) (string, error) {
	var out string
	var err error
	switch s.Engine {
	case "mariadb":
		out, err = d.sql(ctx, s, fmt.Sprintf("SELECT authentication_string FROM mysql.user WHERE User = '%s' AND plugin = 'mysql_native_password';\n", user))
	case "postgresql":
		out, err = d.sql(ctx, s, fmt.Sprintf("SELECT rolpassword FROM pg_authid WHERE rolname = '%s';\n", user))
	case "valkey":
		out, err = d.valkeyUserHash(ctx, s, user)
	default:
		return "", nil
	}
	if err != nil {
		return "", err
	}
	// One line for one user. A user with two hosts has no hash that the agent can use.
	lines := strings.Fields(out)
	if len(lines) != 1 || checkUserHash(s.Engine, lines[0]) != nil {
		return "", nil
	}
	return lines[0], nil
}

// valkeyUserHash gives the hash of the password of a Valkey user, from "ACL LIST". The rule
// of a password is "#" and the hash.
func (d *Deps) valkeyUserHash(ctx context.Context, s dbServer, user string) (string, error) {
	d.valkeyMu.Lock()
	defer d.valkeyMu.Unlock()
	v, err := d.valkeyService(ctx, s)
	if err != nil {
		return "", err
	}
	defer v.Close()
	res, err := v.do("ACL", "LIST")
	if err != nil {
		return "", err
	}
	lines, _ := res.([]any)
	for _, l := range lines {
		line, _ := l.(string)
		f := strings.Fields(line)
		if len(f) < 2 || f[0] != "user" || f[1] != user {
			continue
		}
		var hashes []string
		for _, rule := range f[2:] {
			if h, ok := strings.CutPrefix(rule, "#"); ok {
				hashes = append(hashes, h)
			}
		}
		return strings.Join(hashes, " "), nil
	}
	return "", nil
}

// setUserHash gives a user the password of a hash. The caller checks the hash.
func (d *Deps) setUserHash(ctx context.Context, s dbServer, user, host, hash string) error {
	switch s.Engine {
	case "mariadb":
		_, err := d.sql(ctx, s, fmt.Sprintf("ALTER USER '%s'@'%s' IDENTIFIED BY PASSWORD '%s';\n", user, host, hash))
		return err
	case "postgresql":
		// PostgreSQL keeps a SCRAM-SHA-256 value as it is: it does not hash it again.
		_, err := d.sql(ctx, s, fmt.Sprintf("ALTER ROLE \"%s\" PASSWORD '%s';\n", user, hash))
		return err
	case "valkey":
		return d.valkeySetHash(ctx, s, user, hash)
	}
	return fmt.Errorf("%s has no password hash", engineLabel(s.Engine))
}

// valkeySetHash gives a Valkey user the password of a hash, and closes its connections.
func (d *Deps) valkeySetHash(ctx context.Context, s dbServer, name, hash string) error {
	d.valkeyMu.Lock()
	defer d.valkeyMu.Unlock()
	v, err := d.valkeyService(ctx, s)
	if err != nil {
		return err
	}
	defer v.Close()
	users, err := valkeyUsers(v)
	if err != nil {
		return err
	}
	if _, found := users[name]; !found {
		return fmt.Errorf("the Valkey database %s does not exist", name)
	}
	if _, err := v.do("ACL", "SETUSER", name, "resetpass", "#"+hash); err != nil {
		return err
	}
	if _, err := v.do("ACL", "SAVE"); err != nil {
		return err
	}
	if _, err := v.do("CLIENT", "KILL", "USER", name); err != nil {
		slog.Warn("Valkey: close the connections of a user", "user", name, "err", err)
	}
	return nil
}

// checkBackupUsers checks the database users of a backup request.
func (d *Deps) checkBackupUsers(req *agentv1.BackupRequest) error {
	var errs []error
	for _, u := range req.GetUsers() {
		errs = append(errs, d.backupEngine(u.GetEngine()), validate.TenantDatabaseName(req.GetUnixUser(), u.GetName()))
		if _, err := serverKey(u.GetDatabaseServer()); err != nil {
			errs = append(errs, err)
		}
	}
	return errors.Join(errs...)
}

// backupUserHashes reads the password hash of each database user of a backup request. A user
// that the agent cannot read is not in the result: the panel then gives the user a new
// password when it makes the user again. The backup does not fail for it.
func (d *Deps) backupUserHashes(ctx context.Context, req *agentv1.BackupRequest) map[string]any {
	hashes := map[string]any{}
	for _, u := range req.GetUsers() {
		if isManaged(u.GetEngine()) {
			continue
		}
		srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), u.GetDatabaseServer(), u.GetEngine())
		if err == nil {
			var hash string
			if hash, err = d.userHash(ctx, srv, u.GetName()); err == nil && hash != "" {
				hashes[u.GetEngine()+":"+u.GetName()] = hash
			}
		}
		if err != nil {
			slog.Warn("backup: read the password hash of a database user", "user", u.GetName(), "err", err)
		}
	}
	return hashes
}
