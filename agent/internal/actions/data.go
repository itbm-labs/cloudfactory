package actions

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"maps"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/jail"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/safefs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// dbUser gives the Unix user of a database server. Each database server has its own user, as
// each website has: the user owns the data files, and the disk limit of the database server
// is the user quota of that user. The user has the name "db-" and the ID of the database
// server, so the root helper finds it from the ID.
func dbUser(s dbServer) string { return host.DatabaseUser(s.ID) }

// dbExec gives the start of a command that runs a program in a database container, as the
// Unix user of the container:
//
//	runuser -u <user> -- env XDG_RUNTIME_DIR=/run/user/<UID> podman exec <options> <container>
func (d *Deps) dbExec(s dbServer, options ...string) ([]string, error) {
	user := dbUser(s)
	uid, err := d.Host.LookupUID(user)
	if err != nil {
		return nil, err
	}
	args := []string{"runuser", "-u", user, "--", "env", fmt.Sprintf("XDG_RUNTIME_DIR=/run/user/%d", uid), "podman", "exec"}
	return append(append(args, options...), s.container()), nil
}

// checkEngine checks the name of a database engine.
func checkEngine(engine string) error {
	if slices.Contains(engines(), engine) {
		return nil
	}
	return fmt.Errorf("the database engine %q is not valid", engine)
}

// sqlEngine is checkEngine for the actions that use SQL or a dump. Valkey has neither.
func sqlEngine(engine string) error {
	if isNumbered(engine) {
		return errValkeyNoCopy
	}
	return checkEngine(engine)
}

// sql sends statements on stdin to the database client in a database container. It starts the
// container first if it does not operate.
//
// The agent starts a database container one time and then records that it answered. When
// statements fail, the container possibly stopped after that, for example because the server
// had no memory for it. Then the agent forgets the record, so that the next call starts the
// container again and waits for it. Without this, each later job would fail until the agent
// starts again.
func (d *Deps) sql(ctx context.Context, s dbServer, statements string) (string, error) {
	if err := d.EnsureDatabaseService(ctx, s); err != nil {
		return "", err
	}
	out, err := d.sqlNow(ctx, s, statements)
	if err != nil && ctx.Err() == nil && d.databaseListens(ctx, s) != nil {
		d.dbMu.Lock()
		delete(d.dbReady, s)
		d.dbMu.Unlock()
	}
	return out, err
}

// sqlNow is sql with no start of the container.
func (d *Deps) sqlNow(ctx context.Context, s dbServer, statements string) (string, error) {
	drv, err := sqlOf(s.Engine)
	if err != nil {
		return "", err
	}
	args, err := d.dbExec(s, "-i")
	if err != nil {
		return "", err
	}
	args = append(args, drv.client()...)
	return d.Run.RunInput(ctx, drv.prepareSQL(statements), args[0], args[1:]...)
}

// mariaHost is the host part of a MariaDB user (CF-19). "website" users can connect only from
// the address that the database server sees for the website containers. "anywhere" users can
// connect from any address, with TLS.
//
// A database server sees quadlet.DatabaseClientAddress for each website container.
func mariaHost(access string) (string, error) {
	switch access {
	case "", "website":
		return quadlet.DatabaseClientAddress, nil
	case "anywhere":
		return "%", nil
	}
	return "", fmt.Errorf("the database access %q is not valid", access)
}

// mariaDB gives a database name for GRANT. In GRANT, "_" and "%" are patterns, so the agent
// escapes "_". Then a grant on "acme_x7k2_shop" never matches a different database.
func mariaDB(name string) string { return "`" + strings.ReplaceAll(name, "_", `\_`) + "`" }

// The maximum number of connections of one database user at the same time. A database
// server accepts 151 connections (MariaDB) or 100 connections (PostgreSQL, with 3 of them for
// the superuser). With a limit for each user, the application of one website cannot use all
// connections of its database server: the other websites of the customer and the agent can
// connect.
const (
	mariaUserConnections = 100
	pgUserConnections    = 80
)

// mariaRequire gives the options of a MariaDB user: TLS for a user that can connect from any
// address, and the connection limit.
func mariaRequire(access string) string {
	require := "REQUIRE NONE"
	if access == "anywhere" {
		require = "REQUIRE SSL"
	}
	return fmt.Sprintf("%s WITH MAX_USER_CONNECTIONS %d", require, mariaUserConnections)
}

// pgHarden is the SQL that the agent sends to a PostgreSQL server each time it starts the
// server. By default, each user can connect to the databases "postgres" and "template1",
// and read the names of all databases and all users there. The users of the websites get no
// access to these two databases. A user connects only to its own databases
// (pgCreateDatabase). The superuser of the agent can always connect.
//
// It also removes the users of restores that did not end, for example because the agent
// stopped. A restore that runs now has a session, and keeps its user (adversarial review,
// finding G3-09). The SQL of an imported dump can make objects that such a user owns, and DROP
// ROLE then fails. The user then stays with no sign-in and no password, and the server starts
// (review of the database dumps, round 3).
const pgHarden = "REVOKE CONNECT ON DATABASE postgres, template1 FROM PUBLIC;\n" + `DO $$DECLARE r name; BEGIN
  FOR r IN SELECT rolname FROM pg_roles WHERE rolname LIKE 'cfrestore\_%' AND NOT EXISTS (SELECT FROM pg_stat_activity WHERE usename = rolname) LOOP
    EXECUTE format('ALTER ROLE %I NOLOGIN PASSWORD NULL', r);
    BEGIN
      EXECUTE format('DROP ROLE IF EXISTS %I', r);
    EXCEPTION WHEN dependent_objects_still_exist THEN NULL;
    END;
  END LOOP;
END$$;
`

// mariaPrivileges gives the MariaDB privileges for "readonly" and "readwrite".
func mariaPrivileges(p string) (string, error) {
	switch p {
	case "readonly":
		return "SELECT, SHOW VIEW", nil
	case "readwrite":
		return "ALL PRIVILEGES", nil
	}
	return "", fmt.Errorf("the database privileges %q are not valid", p)
}

// pgRole gives the group role of a PostgreSQL database for "readonly" or "readwrite". The
// read-write role owns the database. A read-write user takes this role when it connects, so that
// all objects have one owner. The ":" cannot be in a user name, so a user cannot have these names.
func pgRole(database, privileges string) string {
	if privileges == "readonly" {
		return database + ":ro"
	}
	return database + ":rw"
}

// exists runs a query that gives one row for each object, and reports whether it gave a row.
func (d *Deps) exists(ctx context.Context, s dbServer, query string) (bool, error) {
	out, err := d.sql(ctx, s, query)
	return strings.TrimSpace(out) != "", err
}

// CreateDatabase makes a database, and optionally a user with read-write access to it (FR-501,
// FR-502). The names are checked, so they are safe in SQL. The password has only letters and
// digits. CF-01: each name starts with the Unix user of the website, and the job fails when the
// database or the user exists.
func (d *Deps) CreateDatabase(req *agentv1.CreateDatabaseRequest) (jobs.Job, error) {
	unixUser, name, user, pass, engine := req.GetUnixUser(), req.GetName(), req.GetUser(), req.GetPassword(), req.GetEngine()
	if err := errors.Join(validate.ID(req.GetWebsiteId()), validate.TenantDatabaseName(unixUser, name)); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), unixUser); err != nil {
		return jobs.Job{}, err
	}
	if err := checkEngine(engine); err != nil {
		return jobs.Job{}, err
	}
	if user != "" {
		if err := validate.TenantDatabaseName(unixUser, user); err != nil {
			return jobs.Job{}, err
		}
		if validate.DatabasePassword(pass) != nil {
			return jobs.Job{}, errors.New("the database password must have 16 to 64 letters and digits")
		}
	}
	if _, err := mariaHost(req.GetAccess()); err != nil {
		return jobs.Job{}, err
	}
	if err := checkWebsiteServer(req.GetDatabaseServer(), engine); err != nil {
		return jobs.Job{}, err
	}
	if err := checkCreateExtensions(engine, req.GetExtensions()); err != nil {
		return jobs.Job{}, err
	}
	if isManaged(engine) {
		return d.createPackDatabase(req)
	}
	drv, ok := sqlDriverOf(engine)
	if !ok {
		return d.createValkeyDatabase(req)
	}
	steps := []jobs.Step{
		{Name: "Create database", Do: func(ctx context.Context) error {
			srv, err := d.websiteServer(ctx, req.GetWebsiteId(), req.GetDatabaseServer(), engine)
			if err != nil {
				return err
			}
			if err := drv.createDatabase(ctx, d, srv, name); err != nil {
				return err
			}
			return d.makeExtensions(ctx, srv, name, req.GetExtensions())
		}},
	}
	if user != "" {
		steps = append(steps,
			jobs.Step{Name: "Create user", Do: func(ctx context.Context) error {
				srv, err := d.serverFor(req.GetWebsiteId(), req.GetDatabaseServer().GetCustomer(), req.GetDatabaseServer().GetId(), engine)
				if err != nil {
					return err
				}
				host, err := mariaHost(req.GetAccess())
				if err != nil {
					return err
				}
				return d.createUser(ctx, srv, user, pass, host, req.GetAccess())
			}},
			jobs.Step{Name: "Allow the website container only", Do: func(ctx context.Context) error {
				srv, err := d.serverFor(req.GetWebsiteId(), req.GetDatabaseServer().GetCustomer(), req.GetDatabaseServer().GetId(), engine)
				if err != nil {
					return err
				}
				host, err := mariaHost(req.GetAccess())
				if err != nil {
					return err
				}
				_, err = d.sql(ctx, srv, grantSQL(engine, user, host, name, "readwrite"))
				return err
			}},
		)
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: steps}, nil
}

// createValkeyDatabase makes a Valkey database in a Valkey database server of the customer of
// the website. It always has one user with the same name: the user is the record of the
// database number. Only the website containers can connect. The result of the job has the
// number.
func (d *Deps) createValkeyDatabase(req *agentv1.CreateDatabaseRequest) (jobs.Job, error) {
	name := req.GetName()
	if req.GetUser() != name {
		return jobs.Job{}, errors.New("a Valkey database must have a user with the same name")
	}
	if a := req.GetAccess(); a != "" && a != "website" {
		return jobs.Job{}, errors.New("only the website containers can connect to Valkey")
	}
	var number int
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Create database and user", Do: func(ctx context.Context) error {
			srv, err := d.websiteServer(ctx, req.GetWebsiteId(), req.GetDatabaseServer(), "valkey")
			if err != nil {
				return err
			}
			n, err := d.valkeyCreate(ctx, srv, name, req.GetUnixUser()+"_", req.GetPassword())
			number = n
			return err
		}},
	}, Result: func() map[string]any { return map[string]any{"number": number} }}, nil
}

// createPackDatabase makes a database of a pack engine, and optionally a user with read-write
// access to it. The user connects from the website containers only.
func (d *Deps) createPackDatabase(req *agentv1.CreateDatabaseRequest) (jobs.Job, error) {
	name, user, engine := req.GetName(), req.GetUser(), req.GetEngine()
	if a := req.GetAccess(); a != "" && a != "website" {
		return jobs.Job{}, errPackEngine(engine, "the access from anywhere")
	}
	drv := packDriver{}
	steps := []jobs.Step{
		{Name: "Create database", Do: func(ctx context.Context) error {
			srv, err := d.websiteServer(ctx, req.GetWebsiteId(), req.GetDatabaseServer(), engine)
			if err != nil {
				return err
			}
			return drv.createDatabase(ctx, d, srv, name)
		}},
	}
	if user != "" {
		steps = append(steps, jobs.Step{Name: "Create user", Do: func(ctx context.Context) error {
			srv, err := d.serverFor(req.GetWebsiteId(), req.GetDatabaseServer().GetCustomer(), req.GetDatabaseServer().GetId(), engine)
			if err != nil {
				return err
			}
			return drv.setUser(ctx, d, srv, user, req.GetPassword(), []packAccess{{Name: name, Access: "readwrite"}})
		}})
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: steps}, nil
}

// pgCreateDatabase makes the database and its two group roles. Only the roles can connect.
func pgCreateDatabase(name string) string {
	return fmt.Sprintf(`CREATE ROLE "%[1]s:rw" NOLOGIN;
CREATE ROLE "%[1]s:ro" NOLOGIN;
CREATE DATABASE "%[1]s" OWNER "%[1]s:rw";
REVOKE ALL ON DATABASE "%[1]s" FROM PUBLIC;
GRANT CONNECT, TEMPORARY ON DATABASE "%[1]s" TO "%[1]s:ro";
\connect "%[1]s"
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO "%[1]s:ro";
ALTER DEFAULT PRIVILEGES FOR ROLE "%[1]s:rw" IN SCHEMA public GRANT SELECT ON TABLES TO "%[1]s:ro";
ALTER DEFAULT PRIVILEGES FOR ROLE "%[1]s:rw" IN SCHEMA public GRANT SELECT ON SEQUENCES TO "%[1]s:ro";
`, name)
}

// createUser makes a user. It fails when a user with the name exists, with any host.
func (d *Deps) createUser(ctx context.Context, s dbServer, user, pass, host, access string) error {
	drv, err := sqlOf(s.Engine)
	if err != nil {
		return err
	}
	return drv.createUser(ctx, d, s, user, pass, host, access)
}

// grantSQL gives one database to a user with "readonly" or "readwrite" privileges. The
// engine has SQL: the callers check it first.
func grantSQL(engine, user, host, database, privileges string) string {
	drv, ok := sqlDriverOf(engine)
	if !ok {
		return ""
	}
	return drv.grantSQL(user, host, database, privileges)
}

// sqlOf gives the driver of an engine with SQL, or the error of sqlNow.
func sqlOf(engine string) (sqlDriver, error) {
	if _, err := driverOf(engine); err != nil {
		return nil, err
	}
	drv, ok := sqlDriverOf(engine)
	if !ok {
		return nil, fmt.Errorf("%s has no SQL", engineLabel(engine))
	}
	return drv, nil
}

// pgRevokeSQL removes the access of a PostgreSQL user to one database.
func pgRevokeSQL(user, database string) string {
	return fmt.Sprintf("REVOKE \"%[2]s:rw\" FROM \"%[1]s\";\nREVOKE \"%[2]s:ro\" FROM \"%[1]s\";\nALTER ROLE \"%[1]s\" IN DATABASE \"%[2]s\" RESET role;\n", user, database)
}

// mariaCurrentHost gives the host part of a MariaDB user.
func (d *Deps) mariaCurrentHost(ctx context.Context, s dbServer, user string) (string, error) {
	out, err := d.sql(ctx, s, fmt.Sprintf("SELECT Host FROM mysql.user WHERE User = '%s';\n", user))
	if err != nil {
		return "", err
	}
	hosts := strings.Fields(out)
	if len(hosts) != 1 || validate.DatabaseClientHost(hosts[0]) != nil {
		return "", fmt.Errorf("the database user %s has %d hosts, not 1", user, len(hosts))
	}
	return hosts[0], nil
}

// SetDatabaseUser sets the full state of a database user: its password, where it can connect
// from, and its access to each database of the website in its database server (FR-502). A
// user can read one database and change a different database, for example.
func (d *Deps) SetDatabaseUser(req *agentv1.SetDatabaseUserRequest) (jobs.Job, error) {
	unixUser, user, engine := req.GetUnixUser(), req.GetName(), req.GetEngine()
	errs := []error{validate.ID(req.GetWebsiteId()), validate.TenantDatabaseName(unixUser, user)}
	if err := checkEngine(engine); err != nil {
		errs = append(errs, err)
	}
	all := map[string]bool{}
	for _, db := range req.GetWebsiteDatabases() {
		errs = append(errs, validate.TenantDatabaseName(unixUser, db))
		all[db] = true
	}
	for _, g := range req.GetGrants() {
		errs = append(errs, validate.TenantDatabaseName(unixUser, g.GetDatabase()))
		if _, err := mariaPrivileges(g.GetPrivileges()); err != nil {
			errs = append(errs, err)
		}
		if !all[g.GetDatabase()] {
			errs = append(errs, fmt.Errorf("the database %s is not a database of the website", g.GetDatabase()))
		}
	}
	pass, hash := req.GetPassword(), req.GetPasswordHash()
	switch {
	case hash != "" && pass != "":
		errs = append(errs, errors.New("a request has a password or a password hash, not both"))
	case hash != "":
		errs = append(errs, checkUserHash(engine, hash))
		if isManaged(engine) {
			errs = append(errs, errPackEngine(engine, "a password hash"))
		}
		// A new user gets a random password first. The next statement replaces it.
		if req.GetCreate() {
			pass = randomHex(24)
		}
	case (pass != "" || req.GetCreate()) && validate.DatabasePassword(pass) != nil:
		errs = append(errs, errors.New("the database password must have 16 to 64 letters and digits"))
	}
	_, err := mariaHost(req.GetAccess())
	errs = append(errs, err, checkWebsiteServer(req.GetDatabaseServer(), engine))
	if err := errors.Join(errs...); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), unixUser); err != nil {
		return jobs.Job{}, err
	}
	// server gives the container of the user, and the host part of the user.
	server := func(ctx context.Context) (dbServer, string, error) {
		srv, err := d.websiteServer(ctx, req.GetWebsiteId(), req.GetDatabaseServer(), engine)
		if err != nil {
			return srv, "", err
		}
		host, err := mariaHost(req.GetAccess())
		return srv, host, err
	}
	if isManaged(engine) {
		if a := req.GetAccess(); a != "" && a != "website" {
			return jobs.Job{}, errPackEngine(engine, "the access from anywhere")
		}
		databases := []packAccess{}
		for _, g := range req.GetGrants() {
			databases = append(databases, packAccess{Name: g.GetDatabase(), Access: g.GetPrivileges()})
		}
		var created bool
		return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
			{Name: "Set user, password and access to databases", Do: func(ctx context.Context) error {
				srv, _, err := server(ctx)
				if err != nil {
					return err
				}
				if err := (packDriver{}).setUser(ctx, d, srv, user, pass, databases); err != nil {
					return err
				}
				created = req.GetCreate()
				return nil
			}},
		}, OnFailure: func(ctx context.Context) {
			if !created {
				return
			}
			if srv, _, err := server(ctx); err == nil {
				if err := d.dropUser(ctx, srv, user); err != nil {
					slog.Warn("remove the database user of a job that failed", "user", user, "err", err)
				}
			}
		}}, nil
	}
	drv, ok := sqlDriverOf(engine)
	if !ok {
		// The user of a Valkey database comes and goes with its database, and has access to
		// that database only. Thus only its password can change.
		if req.GetCreate() || (req.GetAccess() != "" && req.GetAccess() != "website") {
			return jobs.Job{}, errors.New("a Valkey database has one user, and only the website containers can connect")
		}
		return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
			{Name: "Set password", Do: func(ctx context.Context) error {
				if pass == "" && hash == "" {
					return nil
				}
				srv, _, err := server(ctx)
				if err != nil {
					return err
				}
				if hash != "" {
					return d.valkeySetUser(ctx, srv, user, "#"+hash)
				}
				return d.valkeySetPassword(ctx, srv, user, pass)
			}},
		}}, nil
	}
	var grants []grant
	for _, g := range req.GetGrants() {
		grants = append(grants, grant{database: g.GetDatabase(), privileges: g.GetPrivileges()})
	}
	var created bool
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Set user and password", Do: func(ctx context.Context) error {
			srv, host, err := server(ctx)
			if err != nil {
				return err
			}
			if req.GetCreate() {
				if err = d.createUser(ctx, srv, user, pass, host, req.GetAccess()); err != nil {
					return err
				}
				created = true
			} else {
				err = drv.setUser(ctx, d, srv, user, pass, host, req.GetAccess())
			}
			if err != nil || hash == "" {
				return err
			}
			return d.setUserHash(ctx, srv, user, host, hash)
		}},
		{Name: "Set access to databases", Do: func(ctx context.Context) error {
			srv, host, err := server(ctx)
			if err != nil {
				return err
			}
			if _, err = d.sql(ctx, srv, drv.accessSQL(user, host, req.GetWebsiteDatabases(), grants)); err != nil {
				return err
			}
			if !req.GetCreate() {
				d.closeSessions(ctx, srv, user)
			}
			return nil
		}},
	}, OnFailure: func(ctx context.Context) {
		// A new user with no access does not stay when the second step fails: the panel
		// then has no record of it (adversarial review, finding G3-09). Never drop a user
		// if step 1 did not create it (e.g. a pre-existing user).
		if !created {
			return
		}
		if srv, _, err := server(ctx); err == nil {
			if err := d.dropUser(ctx, srv, user); err != nil {
				slog.Warn("remove the database user of a job that failed", "user", user, "err", err)
			}
		}
	}}, nil
}

// DeleteDatabaseUser removes a database user.
func (d *Deps) DeleteDatabaseUser(req *agentv1.DeleteDatabaseUserRequest) (jobs.Job, error) {
	unixUser, user, engine := req.GetUnixUser(), req.GetName(), req.GetEngine()
	_, serverErr := serverKey(req.GetDatabaseServer())
	if err := errors.Join(validate.ID(req.GetWebsiteId()), validate.TenantDatabaseName(unixUser, user), serverErr); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), unixUser); err != nil {
		return jobs.Job{}, err
	}
	if err := checkEngine(engine); err != nil {
		return jobs.Job{}, err
	}
	if isNumbered(engine) {
		return jobs.Job{}, errors.New("the user of a Valkey database goes with its database; remove the database")
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Remove user", Do: func(ctx context.Context) error {
			srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), req.GetDatabaseServer(), engine)
			if err != nil {
				return err
			}
			return d.dropUser(ctx, srv, user)
		}},
	}}, nil
}

func (d *Deps) dropUser(ctx context.Context, s dbServer, user string) error {
	drv, err := driverOf(s.Engine)
	if err != nil {
		return err
	}
	return drv.dropUser(ctx, d, s, user)
}

// DeleteDatabase removes the access of all users to a database, then the database.
func (d *Deps) DeleteDatabase(req *agentv1.DeleteDatabaseRequest) (jobs.Job, error) {
	unixUser, name, engine := req.GetUnixUser(), req.GetName(), req.GetEngine()
	_, serverErr := serverKey(req.GetDatabaseServer())
	errs := []error{validate.ID(req.GetWebsiteId()), validate.TenantDatabaseName(unixUser, name), serverErr}
	for _, u := range req.GetUsers() {
		errs = append(errs, validate.TenantDatabaseName(unixUser, u))
	}
	if err := checkEngine(engine); err != nil {
		errs = append(errs, err)
	}
	if err := errors.Join(errs...); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), unixUser); err != nil {
		return jobs.Job{}, err
	}
	drv, ok := sqlDriverOf(engine)
	if !ok {
		// A Valkey database goes with its user. The image of a pack engine removes the
		// access of all users to the database with the database.
		step := "Remove database and user"
		if isManaged(engine) {
			step = "Remove database"
		}
		return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
			{Name: step, Do: func(ctx context.Context) error {
				srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), req.GetDatabaseServer(), engine)
				if err != nil {
					return err
				}
				return d.dropDatabase(ctx, srv, name)
			}},
		}}, nil
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Remove access of users", Do: func(ctx context.Context) error {
			srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), req.GetDatabaseServer(), engine)
			if err != nil {
				return err
			}
			revoke := drv.revokeDatabaseSQL(name, req.GetUsers())
			if revoke == "" {
				return nil
			}
			_, err = d.sql(ctx, srv, revoke)
			return err
		}},
		{Name: "Remove database", Do: func(ctx context.Context) error {
			srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), req.GetDatabaseServer(), engine)
			if err != nil {
				return err
			}
			return d.dropDatabase(ctx, srv, name)
		}},
	}}, nil
}

// mariaRevokeDatabase removes all grants on one database, for all users. MariaDB keeps the
// grants of a database that it drops, so a later database with the same name would get them.
func mariaRevokeDatabase(name string) string {
	escaped := strings.ReplaceAll(name, "_", `\\_`)
	var b strings.Builder
	for _, table := range []string{"db", "tables_priv", "columns_priv", "procs_priv"} {
		fmt.Fprintf(&b, "DELETE FROM mysql.%s WHERE Db IN ('%s', '%s');\n", table, name, escaped)
	}
	b.WriteString("FLUSH PRIVILEGES;\n")
	return b.String()
}

func (d *Deps) dropDatabase(ctx context.Context, s dbServer, name string) error {
	drv, err := driverOf(s.Engine)
	if err != nil {
		return err
	}
	return drv.dropDatabase(ctx, d, s, name)
}

// resticEnv are the environment variables of restic that the panel can set for the backup
// target. The agent refuses all other names, so that the panel cannot change how restic runs.
var resticEnv = map[string]bool{
	// The password of the repository. The panel keeps it, so that all servers use the same
	// repository with the same password.
	"RESTIC_PASSWORD":   true,
	"AWS_ACCESS_KEY_ID": true, "AWS_SECRET_ACCESS_KEY": true, "AWS_DEFAULT_REGION": true,
	"B2_ACCOUNT_ID": true, "B2_ACCOUNT_KEY": true,
	"AZURE_ACCOUNT_NAME": true, "AZURE_ACCOUNT_KEY": true, "AZURE_ACCOUNT_SAS": true,
	"GOOGLE_PROJECT_ID": true, "GOOGLE_ACCESS_TOKEN": true,
	// The user and the password of a restic REST server (restic 0.17 or later).
	"RESTIC_REST_USERNAME": true, "RESTIC_REST_PASSWORD": true,
}

// checkCredentials checks the names and the values of the environment variables of restic.
func checkCredentials(creds map[string]string) error {
	for k, v := range creds {
		if !resticEnv[k] {
			return fmt.Errorf("the backup credential %q is not allowed", k)
		}
		if len(v) > 4096 || strings.ContainsAny(v, "\x00\n\r") {
			return fmt.Errorf("the backup credential %s is not valid", k)
		}
	}
	return nil
}

// repo is a restic repository and the credentials of its backup target.
type repo struct {
	target string
	// creds are the environment variables of restic.
	creds map[string]string
	// ssh is the SSH key of an SFTP target (backup_targets.go), or nil.
	ssh *sftpKey
	// sshDir is the directory of the SSH files of one restic command, or "".
	sshDir string
	// passwordFile is the file of the password of a repository with no RESTIC_PASSWORD: the
	// recovery key of the panel backups (panelbackup.go). Empty means the key file of the agent.
	passwordFile string
}

func newRepo(target string, creds map[string]string) (repo, error) {
	// "s3://bucket" is a common mistake for "s3:bucket". Change only the "://" after the type,
	// not the one in "s3:https://host/bucket". An SFTP target has a URL form of its own.
	kind, rest, isURL := strings.Cut(target, "://")
	if isURL && slices.Contains([]string{"s3", "b2", "azure", "gs"}, kind) {
		target = kind + ":" + rest
	}
	if target == "" || validate.BackupTarget(target) != nil {
		return repo{}, errors.New("no valid backup target is set; an administrator sets it in Backups")
	}
	// The target is in the errors of restic and in the log. A name and a password are not
	// part of it: the credentials have their own fields (adversarial review, finding G4-13).
	// The rule of the target refuses them for an SFTP server and a REST server.
	if hasUserInfo(target) {
		return repo{}, errors.New("the backup target must not have a user name or a password in its address; set the access key in Backups")
	}
	env, ssh, err := splitCredentials(target, creds)
	if err != nil {
		return repo{}, err
	}
	if err := checkCredentials(env); err != nil {
		return repo{}, err
	}
	return repo{target: target, creds: env, ssh: ssh}, nil
}

// hasUserInfo is true when the URL of an object storage target has a user name or a password,
// for example "s3:https://key:secret@host/bucket".
func hasUserInfo(target string) bool {
	if !strings.Contains(target, "@") || !strings.Contains(target, "://") || strings.HasPrefix(target, "sftp:") {
		return false
	}
	u, err := url.Parse(target[strings.Index(target, ":")+1:])
	return err == nil && u.User != nil
}

// restic runs restic on the repository. The credentials go in the environment, not in the
// arguments. restic waits for a lock of a different job, for example a prune.
func (d *Deps) restic(ctx context.Context, r repo, args ...string) (string, error) {
	r, done, err := d.openSSH(ctx, r)
	if err != nil {
		return "", err
	}
	defer done()
	argv, env := d.resticCommand(r, args)
	if len(args) > 0 && args[0] == "backup" {
		// A backup reads the files of a website, which the website can change at any time.
		// restic runs in a jail, where a symbolic link in these files cannot point to a file
		// of the host (adversarial review, finding G2-01).
		j := jail.Options{Tmp: d.resticTmp(), Argv: argv}
		for _, a := range args[1:] {
			if strings.HasPrefix(a, "-") {
				break
			}
			j.ReadOnly = append(j.ReadOnly, a)
		}
		if r.passwordFile != "" {
			j.ReadOnly = append(j.ReadOnly, r.passwordFile)
		} else if r.creds["RESTIC_PASSWORD"] == "" && d.ResticPasswordFile != "" {
			j.ReadOnly = append(j.ReadOnly, d.ResticPasswordFile)
		}
		// ssh reads the key and the known hosts of an SFTP target in the jail.
		if r.sshDir != "" {
			j.ReadOnly = append(j.ReadOnly, r.sshDir)
		}
		return d.Run.RunEnv(ctx, env, "", d.agentBinary(), j.Args()...)
	}
	return d.Run.RunEnv(ctx, env, "", argv[0], argv[1:]...)
}

// resticCommand gives the command line and the environment of a restic command.
func (d *Deps) resticCommand(r repo, args []string) (argv, env []string) {
	argv = []string{"restic", "--repo", r.target}
	if r.passwordFile != "" {
		argv = append(argv, "--password-file", r.passwordFile)
	} else if r.creds["RESTIC_PASSWORD"] == "" {
		// The panel sends the password of the repository of this server (RESTIC_PASSWORD).
		// A local key file is only for a manual set-up.
		argv = append(argv, "--password-file", d.ResticPasswordFile)
	}
	if r.sshDir != "" {
		argv = append(argv, "-o", "sftp.args="+sftpArgs(r.sshDir))
	}
	argv = append(argv, "--json", "--retry-lock", "30m")
	env = make([]string, 0, len(r.creds))
	for _, k := range slices.Sorted(maps.Keys(r.creds)) {
		env = append(env, k+"="+r.creds[k])
	}
	return append(argv, args...), env
}

// resticStream runs restic with its stdin and stdout connected to a reader and a writer. It is
// for the commands that read no path and write no path: the backup of a mailbox from stdin,
// and its restore to stdout. Thus they need no jail.
func (d *Deps) resticStream(ctx context.Context, r repo, stdin io.Reader, stdout io.Writer, args ...string) error {
	r, done, err := d.openSSH(ctx, r)
	if err != nil {
		return err
	}
	defer done()
	argv, env := d.resticCommand(r, args)
	return d.Run.StreamEnv(ctx, env, stdin, stdout, argv[0], argv[1:]...)
}

// resticTmp is the directory of the temporary files of restic in the jail of a backup. Only
// root can open it.
func (d *Deps) resticTmp() string { return filepath.Join(d.DataDir, "restic-tmp") }

// ensureRepo makes the repository when it does not exist, for example in a new bucket.
// restic gives exit code 10 when there is no repository at the target.
func (d *Deps) ensureRepo(ctx context.Context, r repo) error {
	_, err := d.restic(ctx, r, "cat", "config")
	if err == nil {
		return nil
	}
	if !strings.Contains(err.Error(), "exit status 10") && !strings.Contains(err.Error(), "repository does not exist") {
		return err
	}
	_, err = d.restic(ctx, r, "init")
	return err
}

// forget removes the snapshots of a website or a mailbox that the retention policy does not
// keep (FR-902). The tags are, for example, "website=<ID>,kind=scheduled". It gives the IDs of
// the removed snapshots. The data stays in the repository until PruneBackups.
//
// Audit finding R8: the policy is for the snapshots of one kind. The retention of the
// scheduled backups thus does not remove the backups that a user made.
func (d *Deps) forget(ctx context.Context, r repo, tags string, keep *agentv1.Retention) ([]string, error) {
	if keep.GetDaily() <= 0 && keep.GetWeekly() <= 0 && keep.GetMonthly() <= 0 && keep.GetLast() <= 0 && keep.GetHourly() <= 0 {
		return nil, nil
	}
	args := []string{"forget", "--tag", tags, "--group-by", ""}
	if keep.GetLast() > 0 {
		args = append(args, "--keep-last", fmt.Sprint(keep.GetLast()))
	}
	if keep.GetDaily() > 0 || keep.GetWeekly() > 0 || keep.GetMonthly() > 0 {
		args = append(args, "--keep-daily", fmt.Sprint(keep.GetDaily()), "--keep-weekly", fmt.Sprint(keep.GetWeekly()), "--keep-monthly", fmt.Sprint(keep.GetMonthly()))
	}
	if keep.GetHourly() > 0 {
		args = append(args, "--keep-within-hourly", fmt.Sprintf("%dh", keep.GetHourly()))
	}
	out, err := d.restic(ctx, r, args...)
	if err != nil {
		return nil, err
	}
	var groups []struct {
		Remove []struct {
			ID string `json:"id"`
		} `json:"remove"`
	}
	if err := json.Unmarshal([]byte(lastJSONLine(out)), &groups); err != nil {
		return nil, fmt.Errorf("read the output of restic forget: %w", err)
	}
	ids := []string{}
	for _, g := range groups {
		for _, s := range g.Remove {
			ids = append(ids, s.ID)
		}
	}
	return ids, nil
}

// forgetWebsite removes all snapshots of a website that the panel deleted (audit finding R8).
func (d *Deps) forgetWebsite(ctx context.Context, r repo, websiteID string) error {
	return d.forgetTagged(ctx, r, "website="+websiteID)
}

// forgetWebsiteFiles removes the snapshots of the files of a website that moved to a different
// server: the kinds "scheduled" and "manual". The snapshots of the databases that this server
// makes for the website stay, because the database servers can stay on this server.
func (d *Deps) forgetWebsiteFiles(ctx context.Context, r repo, websiteID string) error {
	for _, kind := range []string{"scheduled", "manual"} {
		if err := d.forgetTagged(ctx, r, "website="+websiteID+",kind="+kind); err != nil {
			return err
		}
	}
	return nil
}

// forgetTagged removes all snapshots with the tags of tag, for example "mailbox=<ID>": the
// snapshots of a mailbox that the panel deleted (audit finding R8).
func (d *Deps) forgetTagged(ctx context.Context, r repo, tag string) error {
	out, err := d.restic(ctx, r, "snapshots", "--tag", tag)
	if err != nil {
		return err
	}
	var snapshots []struct {
		ID string `json:"id"`
	}
	if err := json.Unmarshal([]byte(lastJSONLine(out)), &snapshots); err != nil {
		return fmt.Errorf("read the output of restic snapshots: %w", err)
	}
	ids := []string{}
	for _, s := range snapshots {
		if snapshotID.MatchString(s.ID) {
			ids = append(ids, s.ID)
		}
	}
	// Some snapshots for each command, so that the command line stays short.
	for chunk := range slices.Chunk(ids, 100) {
		if _, err := d.restic(ctx, r, append([]string{"forget"}, chunk...)...); err != nil {
			return err
		}
	}
	return nil
}

var snapshotID = regexp.MustCompile(`^[0-9a-f]{8,64}$`)

// lastJSONLine gives the last line of the output that is not empty.
func lastJSONLine(out string) string {
	lines := strings.Split(strings.TrimSpace(out), "\n")
	return lines[len(lines)-1]
}

// PruneBackups removes the data that no snapshot uses from the repository (FR-902). The panel
// sends it to one server after the nightly backups. Before that, the agent removes the
// snapshots of the websites and the mailboxes that the panel deleted some time ago (audit
// finding R8).
func (d *Deps) PruneBackups(req *agentv1.PruneBackupsRequest) (jobs.Job, error) {
	r, err := newRepo(req.GetTarget(), req.GetCredentials())
	if err != nil {
		return jobs.Job{}, err
	}
	for _, id := range append(slices.Clone(req.GetForgetWebsiteIds()), req.GetForgetMovedWebsiteIds()...) {
		if err := validate.ID(id); err != nil {
			return jobs.Job{}, err
		}
	}
	for _, id := range req.GetForgetMailboxIds() {
		if err := validate.ID(id); err != nil {
			return jobs.Job{}, err
		}
	}
	return jobs.Job{ID: req.GetJobId(), Key: "backup-repository", Long: true, Steps: []jobs.Step{
		{Name: "Remove backups of deleted and moved websites, and of deleted mailboxes", Do: func(ctx context.Context) error {
			if len(req.GetForgetWebsiteIds()) == 0 && len(req.GetForgetMovedWebsiteIds()) == 0 && len(req.GetForgetMailboxIds()) == 0 {
				return nil
			}
			if err := d.ensureRepo(ctx, r); err != nil {
				return err
			}
			for _, id := range req.GetForgetWebsiteIds() {
				if err := d.forgetWebsite(ctx, r, id); err != nil {
					return err
				}
			}
			for _, id := range req.GetForgetMailboxIds() {
				if err := d.forgetTagged(ctx, r, "mailbox="+id); err != nil {
					return err
				}
			}
			// A website that moved to a different server has its new backups there.
			for _, id := range req.GetForgetMovedWebsiteIds() {
				if err := d.forgetWebsiteFiles(ctx, r, id); err != nil {
					return err
				}
			}
			return nil
		}},
		{Name: "Remove unused data", Do: func(ctx context.Context) error {
			if err := d.ensureRepo(ctx, r); err != nil {
				return err
			}
			_, err := d.restic(ctx, r, "prune")
			return err
		}},
	}}, nil
}

// BackupSlots is the number of backups that dump or upload at the same time. The panel starts
// the nightly backups of all websites together, and each one takes memory and disk I/O.
const BackupSlots = 2

// backupSlot waits for a free backup slot. The caller calls release when the step is done.
func (d *Deps) backupSlot(ctx context.Context) (release func(), err error) {
	d.dbMu.Lock()
	if d.backupSlots == nil {
		d.backupSlots = make(chan struct{}, BackupSlots)
	}
	slots := d.backupSlots
	d.dbMu.Unlock()
	select {
	case slots <- struct{}{}:
		return func() { <-slots }, nil
	case <-ctx.Done():
		return nil, ctx.Err()
	}
}

// dumpDir holds the database dumps of one website. Only root can read it, and the website
// cannot change it (CF-06). Each backup snapshot includes it.
func (d *Deps) dumpDir(unixUser string) string { return filepath.Join(d.DataDir, "dumps", unixUser) }

func dumpFile(engine, name string) string { return engine + "-" + name + ".dump" }

// Backup makes an encrypted, incremental snapshot of the files and databases of a website (FR-901).
// The result has the SHA-256 hash of each dump. The panel keeps it, and a restore checks it.
func (d *Deps) Backup(req *agentv1.BackupRequest) (jobs.Job, error) {
	if err := errors.Join(validate.ID(req.GetWebsiteId()), validate.UnixUser(req.GetUnixUser())); err != nil {
		return jobs.Job{}, err
	}
	// Adversarial review, finding X2-01: the Unix user of the request is the Unix user of
	// this website in the state of the agent.
	if err := d.checkOwner(req.GetWebsiteId(), req.GetUnixUser()); err != nil {
		return jobs.Job{}, err
	}
	if k := req.GetRetention(); k.GetLast() < 0 || k.GetDaily() < 0 || k.GetWeekly() < 0 || k.GetMonthly() < 0 || k.GetHourly() < 0 {
		return jobs.Job{}, errors.New("a retention value must not be negative")
	}
	if err := checkBackupExcludes(req.GetExcludes()); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkBackupUsers(req); err != nil {
		return jobs.Job{}, err
	}
	if req.GetDatabasesOnly() && len(req.GetExcludes()) > 0 {
		return jobs.Job{}, errors.New("a backup of the databases only has no excluded paths")
	}
	r, err := newRepo(req.GetTarget(), req.GetCredentials())
	if err != nil {
		return jobs.Job{}, err
	}
	for _, db := range req.GetDatabases() {
		if err := d.backupEngine(db.GetEngine()); err != nil {
			return jobs.Job{}, err
		}
		if err := validate.TenantDatabaseName(req.GetUnixUser(), db.GetName()); err != nil {
			return jobs.Job{}, err
		}
		if _, err := serverKey(db.GetDatabaseServer()); err != nil {
			return jobs.Job{}, err
		}
	}
	// The kind is a tag of the snapshot, and the retention policy uses it.
	if k := req.GetKind(); k != "manual" && k != "scheduled" {
		return jobs.Job{}, fmt.Errorf("the backup kind %q is not valid", k)
	}
	// A backup of the databases only is for a website of a different server. Its snapshots
	// have their own kind, so that the retention of this server keeps them apart from the
	// backups of a website that this server has.
	only := req.GetDatabasesOnly()
	kind := req.GetKind()
	if only {
		if len(req.GetDatabases()) == 0 {
			return jobs.Job{}, errors.New("a backup of the databases only needs a database")
		}
		if _, err := instanceKey(req.GetCustomer()); err != nil {
			return jobs.Job{}, err
		}
		kind += "-databases"
	}
	unixUser := req.GetUnixUser()
	app := d.Host.AppDir(unixUser)
	dumps := d.dumpDir(unixUser)
	// Audit finding R8: the dumps are plain text. They stay on the disk only until the upload
	// is complete or the job fails.
	removeDumps := func(ctx context.Context) { _ = d.removeDumps(context.WithoutCancel(ctx), unixUser) }
	hashes := map[string]any{}
	// "engine:name" => the extensions that the dump does not have. A restore makes them first.
	extensions := map[string]any{}
	users := map[string]any{}
	var snapshotID string
	var size float64
	forgotten := []string{}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Long: true, Steps: []jobs.Step{
		{Name: "Snapshot files", Do: func(ctx context.Context) error {
			if only {
				return nil
			}
			_, err := d.appExists(ctx, unixUser)
			return err
		}},
		{Name: "Dump databases", Do: func(ctx context.Context) error {
			release, err := d.backupSlot(ctx)
			if err != nil {
				return err
			}
			defer release()
			// A new directory for each backup, so that the snapshot has no old dumps.
			if err := d.resetDumps(ctx, unixUser); err != nil {
				return err
			}
			for _, db := range req.GetDatabases() {
				srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), db.GetDatabaseServer(), db.GetEngine())
				if err != nil {
					return err
				}
				dump := d.dumpToFile
				if isNumbered(srv.Engine) {
					dump = d.valkeyDumpToFile
				}
				sum, err := dump(ctx, srv, unixUser, db.GetName())
				if err != nil {
					return err
				}
				hashes[db.GetEngine()+":"+db.GetName()] = sum
				if err := d.noteDumpExtensions(ctx, srv, db.GetName(), extensions); err != nil {
					return err
				}
			}
			users = d.backupUserHashes(ctx, req)
			return nil
		}},
		{Name: "Upload to object storage", Do: func(ctx context.Context) error {
			release, err := d.backupSlot(ctx)
			if err != nil {
				return err
			}
			defer release()
			defer removeDumps(ctx)
			if err := d.ensureRepo(ctx, r); err != nil {
				return err
			}
			paths := []string{app, dumps}
			if only {
				paths = []string{dumps}
			}
			args := append(append([]string{"backup"}, paths...), "--tag", "website="+req.GetWebsiteId(), "--tag", "kind="+kind)
			// A file that is larger than the disk limit of the website is a sparse file: the
			// length of a file is not a part of the disk limit. restic reads each byte of it,
			// so one file of many terabytes held a backup slot for the full time limit, and
			// the backups of the other websites did not run (adversarial review, G4-04).
			// The backup does not have such a file.
			if site, err := d.State.Get(req.GetWebsiteId()); err == nil && site != nil && !only {
				if limit := site.Website.GetLimits().GetDiskBytes(); limit > 0 {
					args = append(args, "--exclude-larger-than", strconv.FormatInt(limit, 10))
				}
			}
			args = append(args, backupExcludeArgs(app, req.GetExcludes())...)
			out, err := d.restic(ctx, r, args...)
			if err != nil {
				return err
			}
			snapshotID, size = parseResticSummary(out)
			if snapshotID == "" {
				return errors.New("restic did not give a snapshot ID")
			}
			return nil
		}},
		{Name: "Apply retention", Do: func(ctx context.Context) error {
			if req.GetRetention() == nil {
				return nil
			}
			ids, err := d.forget(ctx, r, "website="+req.GetWebsiteId()+",kind="+kind, req.GetRetention())
			forgotten = ids
			return err
		}},
	}, OnFailure: removeDumps, Result: func() map[string]any {
		result := map[string]any{"snapshotId": snapshotID, "sizeBytes": int64(size), "dumps": hashes, "extensions": extensions, "forgotten": forgotten}
		// G15: the password hashes of the database users, for a restore of a deleted website.
		if len(users) > 0 {
			result["userHashes"] = users
		}
		return result
	}}, nil
}

// dumpCommand gives the command of a dump that a database user can restore: no owners and no
// privileges. The PostgreSQL dump uses the custom format, which pg_restore reads. It has no
// psql commands. The command writes the dump to its stdout.
func (d *Deps) dumpCommand(ctx context.Context, s dbServer, name string) ([]string, error) {
	if err := d.EnsureDatabaseService(ctx, s); err != nil {
		return nil, err
	}
	if isManaged(s.Engine) {
		// The first line of stdin names the database (writeDump).
		return d.manageArgs(s, "dump")
	}
	args, err := d.dbExec(s)
	if err != nil {
		return nil, err
	}
	drv, err := sqlOf(s.Engine)
	if err != nil {
		return nil, err
	}
	return append(args, drv.dumpArgs(name)...), nil
}

// dumpToFile writes the dump of a database of a website to its file in the dump directory of
// the website, and gives the SHA-256 hash of the dump.
func (d *Deps) dumpToFile(ctx context.Context, s dbServer, unixUser, name string) (string, error) {
	args, err := d.dumpCommand(ctx, s, name)
	if err != nil {
		return "", err
	}
	return d.writeDump(ctx, unixUser, s.Engine, name, args)
}

// resetDumps makes the dump directory of a website new and empty. Only root can read it.
func (d *Deps) resetDumps(ctx context.Context, unixUser string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opDumpsReset, userIn{User: unixUser}, nil)
	}
	dumps := d.dumpDir(unixUser)
	if err := os.RemoveAll(dumps); err != nil {
		return err
	}
	return os.MkdirAll(dumps, 0o700)
}

// removeDumps removes the dump directory of a website.
func (d *Deps) removeDumps(ctx context.Context, unixUser string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opDumpsRemove, userIn{User: unixUser}, nil)
	}
	return os.RemoveAll(d.dumpDir(unixUser))
}

// writeDump runs a dump command and writes its output to the dump file of a database. It
// gives the SHA-256 hash of the dump. The dump goes from the client to the file, so that a
// large database does not stay in the memory of the agent (audit batch 2, finding 6).
//
// The root helper makes the path of the file. It runs the command only when its policy
// accepts the command.
func (d *Deps) writeDump(ctx context.Context, unixUser, engine, name string, argv []string) (sum string, err error) {
	if d.Gate != nil {
		err = d.Gate.Call(ctx, opDumpsWrite, dumpIn{User: unixUser, Engine: engine, Name: name, Argv: argv}, &sum)
		return sum, err
	}
	f, err := os.OpenFile(filepath.Join(d.dumpDir(unixUser), dumpFile(engine, name)), os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return "", err
	}
	h := sha256.New()
	var stdin io.Reader
	if isManaged(engine) {
		// The root helper writes the first line from the checked name of the database.
		stdin = strings.NewReader(manageInput(name))
	}
	err = d.Run.Stream(ctx, stdin, io.MultiWriter(f, h), argv[0], argv[1:]...)
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return "", err
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

// fileHash gives the SHA-256 hash of an open file. It reads the file in parts.
func fileHash(f io.Reader) (string, error) {
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return "", err
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

// parseResticSummary reads the "summary" line of "restic backup --json".
func parseResticSummary(out string) (id string, size float64) {
	for _, line := range strings.Split(out, "\n") {
		var m struct {
			Type       string  `json:"message_type"`
			SnapshotID string  `json:"snapshot_id"`
			Bytes      float64 `json:"total_bytes_processed"`
		}
		if json.Unmarshal([]byte(line), &m) == nil && m.Type == "summary" {
			return m.SnapshotID, m.Bytes
		}
	}
	return "", 0
}

// Restore puts back a full website, one database or one file from a snapshot (FR-903). A
// full website can also have its databases: the agent then restores the files and the
// databases of the snapshot.
//
// CF-05: restic restores as root into a new, empty directory that only root can read. Then the
// website user copies the files into place, so that a link in the website cannot make root
// write outside the website.
//
// CF-06: the agent restores a dump only when its hash agrees with the hash from the backup. It
// restores the dump as a temporary database user with access to that database only, not as the
// superuser, and the client cannot run commands on the database server.
func (d *Deps) Restore(req *agentv1.RestoreRequest) (jobs.Job, error) {
	unixUser := req.GetUnixUser()
	if err := errors.Join(validate.ID(req.GetJobId()), validate.ID(req.GetWebsiteId()), validate.UnixUser(unixUser)); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkOwner(req.GetWebsiteId(), unixUser); err != nil {
		return jobs.Job{}, err
	}
	if !snapshotID.MatchString(req.GetSnapshotId()) {
		return jobs.Job{}, errors.New("the snapshot ID is not valid")
	}
	r, err := newRepo(req.GetTarget(), req.GetCredentials())
	if err != nil {
		return jobs.Job{}, err
	}
	app := d.Host.AppDir(unixUser)
	// includes are the absolute paths in the snapshot. rel is the path in the app directory,
	// or "" when the restore has no files.
	var includes []string
	var rel string
	var dbs []restoreDB
	switch req.GetScope() {
	case "website":
		includes, rel = []string{app}, "."
		for _, db := range req.GetDatabases() {
			dbs = append(dbs, restoreDB{engine: db.GetEngine(), name: db.GetName(), sum: db.GetDumpSha256(), server: db.GetDatabaseServer(), extensions: db.GetExtensions()})
		}
		if len(dbs) > 0 {
			includes = append(includes, d.dumpDir(unixUser))
		}
	case "file":
		if err := validate.RestorePath(req.GetItem()); err != nil {
			return jobs.Job{}, err
		}
		if req.GetItem() == "/" || strings.ContainsFunc(req.GetItem(), func(r rune) bool { return r < 0x20 || r == 0x7f }) {
			return jobs.Job{}, errors.New("the path of the file is not valid; to restore all files, restore the website")
		}
		// restic reads the value of --include as a pattern. With no escape, the file
		// "a[1].txt" was not restored, and "/*" was all the website (adversarial review,
		// findings A4-12, G4-08 and X2-04).
		includes, rel = []string{app + resticLiteral.Replace(req.GetItem())}, strings.TrimPrefix(req.GetItem(), "/")
	case "database":
		engine, name, ok := strings.Cut(req.GetItem(), ":")
		if !ok {
			return jobs.Job{}, errors.New(`the database must be "engine:name"`)
		}
		dbs = []restoreDB{{engine: engine, name: name, sum: req.GetDumpSha256(), server: req.GetDatabaseServer(), extensions: req.GetExtensions()}}
		includes = []string{filepath.Join(d.dumpDir(unixUser), dumpFile(engine, name))}
	default:
		return jobs.Job{}, fmt.Errorf("the restore scope %q is not valid", req.GetScope())
	}
	if len(req.GetDatabases()) > 0 && req.GetScope() != "website" {
		return jobs.Job{}, errors.New("only the restore of a full website can have a list of databases")
	}
	if len(req.GetExtensions()) > 0 && req.GetScope() != "database" {
		return jobs.Job{}, errors.New("only the restore of one database can have extensions; a full restore gives them for each database")
	}
	if len(dbs) > maxRestoreDatabases {
		return jobs.Job{}, fmt.Errorf("a restore can have up to %d databases", maxRestoreDatabases)
	}
	seen := map[string]bool{}
	for _, db := range dbs {
		if err := d.checkRestoreDB(unixUser, db); err != nil {
			return jobs.Job{}, err
		}
		if seen[db.engine+":"+db.name] {
			return jobs.Job{}, fmt.Errorf("the database %s is in the restore twice", db.name)
		}
		seen[db.engine+":"+db.name] = true
	}
	if req.GetDeleteExtra() && req.GetScope() != "website" {
		return jobs.Job{}, errors.New("only the restore of a full website can remove the other files")
	}
	if len(req.GetExtensions()) > 0 && req.GetScope() != "database" {
		return jobs.Job{}, errors.New("only the restore of a database makes extensions")
	}
	staging := d.stageDir(req.GetJobId())
	cleanup := func(ctx context.Context) { _ = d.removeStage(context.WithoutCancel(ctx), req.GetJobId()) }
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Long: true, Steps: []jobs.Step{
		{Name: "Download snapshot", Do: func(ctx context.Context) error {
			// The snapshot is a snapshot of this website. The panel checks this too
			// (adversarial review, findings G4-10 and X2-02).
			return d.checkSnapshotOf(ctx, r, req.GetSnapshotId(), req.GetWebsiteId())
		}},
		{Name: "Restore", Do: func(ctx context.Context) error {
			// A restore makes a copy of the website on the file system of the agent. It takes
			// a backup slot, so only a small number of copies are there at the same time
			// (adversarial review, finding G4-09).
			release, err := d.backupSlot(ctx)
			if err != nil {
				return err
			}
			defer release()
			defer cleanup(ctx)
			if err := d.makeStage(ctx, req.GetJobId()); err != nil {
				return err
			}
			args := []string{"restore", req.GetSnapshotId(), "--target", staging}
			for _, include := range includes {
				args = append(args, "--include", include)
			}
			if _, err := d.restic(ctx, r, args...); err != nil {
				return err
			}
			// Each dump and each database server is correct before the website changes.
			servers := make([]dbServer, len(dbs))
			for i, db := range dbs {
				sum, err := d.stagedDumpHash(ctx, req.GetJobId(), unixUser, db.engine, db.name)
				if err != nil {
					return fmt.Errorf("the snapshot does not have the dump of the database %s: %w", db.name, err)
				}
				if sum != db.sum {
					return fmt.Errorf("the dump of the database %s does not agree with the hash from the backup", db.name)
				}
				if servers[i], err = d.serverFor(req.GetWebsiteId(), req.GetCustomer(), db.server, db.engine); err != nil {
					return err
				}
			}
			if rel != "" {
				if req.GetDeleteExtra() {
					// The snapshot is on this server now, so the old files can go.
					if err := d.emptyAsUser(ctx, unixUser, app); err != nil {
						return err
					}
				}
				if err := d.copyStaged(ctx, req.GetJobId(), unixUser, rel); err != nil {
					return err
				}
			}
			for i, db := range dbs {
				if err := d.restoreStagedDB(ctx, req.GetJobId(), unixUser, servers[i], db); err != nil {
					if req.GetScope() == "website" {
						return fmt.Errorf("the files are restored, but the database %s is not: %w", db.name, err)
					}
					return err
				}
			}
			return nil
		}},
		{Name: "Health check", Do: func(ctx context.Context) error {
			site, err := d.State.Get(req.GetWebsiteId())
			if err != nil || site == nil {
				return err
			}
			// A stopped website stays stopped: a restore does not start the website of a
			// suspended customer, and there is no answer to wait for (adversarial review,
			// finding A4-08).
			if site.Stopped {
				return nil
			}
			if req.GetScope() == "website" {
				u := quadlet.Website{UnixUser: site.UnixUser, Suffix: site.Suffix}
				if _, err := d.Host.Systemctl(ctx, site.UnixUser, "restart", u.ServiceName()); err != nil {
					return err
				}
			}
			return d.waitSite(ctx, site.Website, site.Port, site.Suffix)
		}},
	}, OnFailure: cleanup}, nil
}

// maxRestoreDatabases is the largest number of databases in one restore.
const maxRestoreDatabases = 50

// restoreDB is a database of a restore: its dump in the snapshot and its database server.
type restoreDB struct {
	engine, name, sum, server string
	// extensions are the PostgreSQL extensions that the dump does not have. The superuser
	// makes them before the load.
	extensions []string
}

// checkRestoreDB checks a database of a restore before the job starts.
func (d *Deps) checkRestoreDB(unixUser string, db restoreDB) error {
	if err := d.backupEngine(db.engine); err != nil {
		return err
	}
	_, serverErr := serverKey(db.server)
	return errors.Join(validate.TenantDatabaseName(unixUser, db.name), validate.SHA256(db.sum), serverErr, checkCreateExtensions(db.engine, db.extensions))
}

// restoreStagedDB loads the restored dump of a database into its database server.
func (d *Deps) restoreStagedDB(ctx context.Context, jobID, unixUser string, srv dbServer, db restoreDB) error {
	load := func(ctx context.Context, client []string) error {
		return d.loadStagedDump(ctx, jobID, unixUser, db.engine, db.name, client)
	}
	if isNumbered(db.engine) {
		return d.valkeyRestoreStaged(ctx, jobID, unixUser, srv, db.name)
	}
	if isManaged(db.engine) {
		return d.restorePack(ctx, srv, load)
	}
	return d.restoreDump(ctx, srv, db.name, db.extensions, load)
}

// resticLiteral makes a path a pattern of restic that agrees only with that path.
var resticLiteral = strings.NewReplacer(`\`, `\\`, `*`, `\*`, `?`, `\?`, `[`, `\[`)

// stageDir is the directory of one restore job. restic restores a snapshot into it. Only
// root can read it.
func (d *Deps) stageDir(jobID string) string { return filepath.Join(d.DataDir, "restore", jobID) }

// makeStage makes the directory of a restore job new and empty.
func (d *Deps) makeStage(ctx context.Context, jobID string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opRestoreStage, jobIn{Job: jobID}, nil)
	}
	staging := d.stageDir(jobID)
	if err := os.RemoveAll(staging); err != nil {
		return err
	}
	return os.MkdirAll(staging, 0o700)
}

// removeStage removes the directory of a restore job.
func (d *Deps) removeStage(ctx context.Context, jobID string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opRestoreClean, jobIn{Job: jobID}, nil)
	}
	return os.RemoveAll(d.stageDir(jobID))
}

// staged opens the directory of a restore job. A snapshot has the full path of each file,
// so the files of a website are in the directory "<stage>/<path of the website>".
//
// Second audit, the privilege boundary: a snapshot that does not come from this agent can
// have a symbolic link in place of a directory. Root would then read files outside the
// directory of the job. Thus root opens each path below the directory with no symbolic links.
func (d *Deps) staged(jobID string) (*safefs.Dir, error) { return safefs.Open(d.stageDir(jobID)) }

// copyStaged copies rel of the restored files of a website into the directory of the
// website. rel is a path in the directory of the website, or "." for all files.
func (d *Deps) copyStaged(ctx context.Context, jobID, unixUser, rel string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opRestoreCopy, copyIn{Job: jobID, User: unixUser, Rel: rel}, nil)
	}
	app := d.Host.AppDir(unixUser)
	stage, err := d.staged(jobID)
	if err != nil {
		return err
	}
	defer stage.Close()
	src := strings.TrimPrefix(app, "/")
	if fi, err := stage.Lstat(src); err != nil {
		return fmt.Errorf("the snapshot does not have the files of the website: %w", err)
	} else if !fi.IsDir() {
		return errors.New("the snapshot does not have the directory of the website")
	}
	if rel != "." {
		// The last part of rel can be a link: tar copies the link, not the file that it
		// points to.
		if _, err := stage.Lstat(filepath.Join(src, rel)); err != nil {
			return fmt.Errorf("the snapshot does not have %s: %w", rel, err)
		}
	}
	return d.copyAsUser(ctx, filepath.Join(d.stageDir(jobID), app), rel, unixUser, app)
}

// stagedDump opens the restored dump of a database of a website.
func (d *Deps) stagedDump(jobID, unixUser, engine, name string) (*os.File, error) {
	stage, err := d.staged(jobID)
	if err != nil {
		return nil, err
	}
	defer stage.Close()
	rel := strings.TrimPrefix(filepath.Join(d.dumpDir(unixUser), dumpFile(engine, name)), "/")
	return stage.OpenFile(rel, os.O_RDONLY, 0)
}

// stagedDumpHash gives the SHA-256 hash of the restored dump of a database.
func (d *Deps) stagedDumpHash(ctx context.Context, jobID, unixUser, engine, name string) (sum string, err error) {
	if d.Gate != nil {
		err = d.Gate.Call(ctx, opRestoreHash, restoreIn{Job: jobID, User: unixUser, Engine: engine, Name: name}, &sum)
		return sum, err
	}
	f, err := d.stagedDump(jobID, unixUser, engine, name)
	if err != nil {
		return "", err
	}
	defer f.Close()
	return fileHash(f)
}

// loadStagedDump runs a database client with the restored dump of a database on its stdin.
// The root helper runs the command only when its policy accepts the command.
func (d *Deps) loadStagedDump(ctx context.Context, jobID, unixUser, engine, name string, client []string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opRestoreLoad, restoreIn{Job: jobID, User: unixUser, Engine: engine, Name: name, Argv: client}, nil)
	}
	f, err := d.stagedDump(jobID, unixUser, engine, name)
	if err != nil {
		return err
	}
	defer f.Close()
	var dump io.Reader = f
	if drv, ok := sqlDriverOf(engine); ok && drv.dumpFilter() != nil {
		dump = drv.dumpFilter()(f)
	}
	if isManaged(engine) {
		// The root helper writes the first line from the checked name of the database. The
		// image replaces all data of the database.
		dump = io.MultiReader(strings.NewReader(manageInput(name)), f)
	}
	return d.Run.Stream(ctx, dump, nil, client[0], client[1:]...)
}

// copyAsUser copies rel from the directory src (that only root can read) into dst, as the
// website user. root only reads. The website user writes, so it cannot write outside the
// files that it can already change.
func (d *Deps) copyAsUser(ctx context.Context, src, rel, unixUser, dst string) error {
	return d.Run.Pipe(ctx,
		[]string{"tar", "--create", "--file=-", "--directory=" + src, "--", rel},
		[]string{"runuser", "-u", unixUser, "--", "tar", "--extract", "--file=-", "--directory=" + dst, "--no-same-owner", "--preserve-permissions"},
	)
}

// emptyAsUser removes all files in dir, as the website user (audit finding R8). After a
// restore, the website then has only the files of the snapshot, for example no file that an
// attacker added. The website user removes the files, so a link in the website cannot make
// root remove files outside the website. find does not follow links.
func (d *Deps) emptyAsUser(ctx context.Context, unixUser, dir string) error {
	// The user can remove a file only from a directory that the user can write.
	if _, err := d.Run.Run(ctx, "runuser", "-u", unixUser, "--", "find", dir, "-mindepth", "1", "-type", "d", "-exec", "chmod", "u+rwx", "--", "{}", "+"); err != nil {
		return err
	}
	_, err := d.Run.Run(ctx, "runuser", "-u", unixUser, "--", "find", dir, "-mindepth", "1", "-delete")
	return err
}

// restoreDump loads a dump as a temporary user that can use only this database. The password
// goes to the client in a file that only the database service user can read. feed runs the
// client command with the dump on its stdin. extensions are the extensions that the dump needs
// and does not have (dumpExtensions of the source).
//
// Audit batch 2, finding 5: the database is empty before the restore, so that the result is
// the database of the backup, with no tables that the website made later.
func (d *Deps) restoreDump(ctx context.Context, s dbServer, name string, extensions []string, feed func(ctx context.Context, client []string) error) error {
	return d.loadDump(ctx, s, name, extensions, true, func(ctx context.Context, c dumpClients) error {
		return feed(ctx, c.restore)
	})
}

// dumpClients are the commands of loadDump in the container of the database server, as the
// temporary user.
type dumpClients struct {
	// exec runs a command in the container, with the password of the temporary user.
	exec []string
	// restore is the restore client (restoreClients), and sql is the SQL client.
	restore, sql []string
	// extensions are the extensions that the agent made before the load.
	extensions []string
}

// loadDump is restoreDump. With empty false, the database keeps its data (the import of a
// dump with "Add").
func (d *Deps) loadDump(ctx context.Context, s dbServer, name string, extensions []string, empty bool, feed func(ctx context.Context, c dumpClients) error) error {
	drv, err := sqlOf(s.Engine)
	if err != nil {
		return err
	}
	pass := randomHex(24)
	tmpUser, create, drop, passwordEnv := drv.restoreAccount(name, pass)
	if _, err := d.sql(ctx, s, create); err != nil {
		return err
	}
	defer func() {
		// The load is complete or failed already. The error is only in the log.
		if _, err := d.sql(context.WithoutCancel(ctx), s, drop); err != nil {
			slog.Error("remove the temporary user of a restore", "database", name, "user", tmpUser, "err", err)
		}
	}()

	envFile, err := d.secretFile(ctx, s, passwordEnv+"="+pass+"\n")
	if err != nil {
		return err
	}
	defer d.removeSecret(context.WithoutCancel(ctx), envFile)
	base, err := d.dbExec(s, "-i", "--env-file", envFile)
	if err != nil {
		return err
	}
	client, check := drv.restoreClients(tmpUser, name)
	// The temporary user signs in before the database loses its data. A fault of the server,
	// for example a secret file that the database user cannot read, then stops the restore
	// while the database still has its data.
	if _, err := d.Run.RunInput(ctx, "SELECT 1;\n", base[0], slices.Concat(base[1:], check)...); err != nil {
		return fmt.Errorf("the restore did not start, and the database keeps its data: %w", err)
	}
	// The extensions that a dump does not have go with the data. The superuser makes them
	// again before the load: those of the database now and those of the dump
	// (docs/databases.md).
	have, err := d.dumpExtensions(ctx, s, name)
	if err != nil {
		return err
	}
	if empty {
		if _, err := d.sql(ctx, s, drv.emptySQL(name)); err != nil {
			return err
		}
	}
	made := slices.Compact(slices.Sorted(slices.Values(slices.Concat(have, extensions))))
	if err := d.makeExtensions(ctx, s, name, made); err != nil {
		return err
	}
	return feed(ctx, dumpClients{exec: base, restore: slices.Concat(base, client), sql: slices.Concat(base, check), extensions: made})
}

// secretsDir holds short-lived files with passwords for the database clients.
func (d *Deps) secretsDir() string {
	if d.SecretsDir != "" {
		return d.SecretsDir
	}
	return "/run/cloudfactory/secrets"
}

// SecretFilesDir gives the directory of the secret files. The Unix user of a database
// container must go through each directory of this path, so the root helper does not close
// one of them.
func (d *Deps) SecretFilesDir() string { return d.secretsDir() }

// secretFile writes a file that only the Unix user of a database container can read, and
// gives its path.
func (d *Deps) secretFile(ctx context.Context, s dbServer, content string) (path string, err error) {
	if d.Gate != nil {
		err = d.Gate.Call(ctx, opSecretMake, secretIn{Server: s, Content: content}, &path)
		return path, err
	}
	dir := d.secretsDir()
	// Other users can go through the directory, but cannot list it. The file has a random name.
	if err := os.MkdirAll(dir, 0o711); err != nil {
		return "", err
	}
	f, err := os.CreateTemp(dir, secretPrefix+"*")
	if err != nil {
		return "", err
	}
	defer f.Close()
	if _, err := f.WriteString(content); err != nil {
		os.Remove(f.Name())
		return "", err
	}
	if err := f.Chmod(0o400); err != nil {
		os.Remove(f.Name())
		return "", err
	}
	if _, err := d.Run.Run(ctx, "chown", dbUser(s), f.Name()); err != nil {
		os.Remove(f.Name())
		return "", err
	}
	return f.Name(), nil
}

// secretPrefix starts the name of each file that secretFile makes.
const secretPrefix = "env-"

// isSecretFile reports whether path is a file that secretFile made: a file in the directory
// of the secrets, with a name of secretFile.
func (d *Deps) isSecretFile(path string) bool {
	name := filepath.Base(path)
	return path == filepath.Join(d.secretsDir(), name) && secretNameRE.MatchString(name)
}

var secretNameRE = regexp.MustCompile(`^` + secretPrefix + `[0-9]{1,20}$`)

// removeSecret removes a file that secretFile made.
func (d *Deps) removeSecret(ctx context.Context, path string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opSecretRemove, pathIn{Path: path}, nil)
	}
	if !d.isSecretFile(path) {
		return fmt.Errorf("%q is not a secret file of the agent", path)
	}
	if err := os.Remove(path); err != nil && !os.IsNotExist(err) {
		return err
	}
	return nil
}

func randomHex(n int) string {
	b := make([]byte, n/2)
	if _, err := rand.Read(b); err != nil {
		panic(err)
	}
	return hex.EncodeToString(b)
}
