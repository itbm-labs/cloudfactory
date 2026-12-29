// Command manage is the program /cf/manage of the example MongoDB pack: the management
// contract cf-database/1 (docs/packs.md).
//
// The agent runs "podman exec -i <container> /cf/manage <operation>" in the container of a
// database server. The first line of stdin is one JSON object. The program writes one JSON
// object on stdout. An exit code that is not 0 is an error, and stderr has its text.
//
// The operations "dump" and "restore" stream the data: "dump" writes the archive of mongodump
// to stdout, and "restore" reads it from stdin, after the first line.
//
// The program sends the commands to the server with the official Go driver of MongoDB, as the
// administrator "root" (mongo.go). The agent sends only names and passwords that obey the
// rules of the panel. The program checks them again.
//
// SPDX-License-Identifier: AGPL-3.0-only
package main

import (
	"bufio"
	"bytes"
	"context"
	"crypto/rand"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"regexp"
	"slices"
	"strings"
	"time"

	"go.mongodb.org/mongo-driver/v2/bson"
	"go.mongodb.org/mongo-driver/v2/mongo"
)

const contract = "cf-database/1"

// port is the port of the engine in the container (pack.json).
const port = "27017"

// setupPort is the port of the server of the first start (cf-start). That server listens on
// 127.0.0.1 only, and the agent does not publish the port.
const setupPort = "27018"

// superuser is the administrator, in the database admin. It can authenticate only on a
// connection to 127.0.0.1 in the container (authenticationRestrictions), so the websites
// cannot use it.
const superuser = "root"

// registry is the collection in the database admin with the names of the databases of the
// customer. MongoDB makes a database only with its first collection, but a new database of
// the contract is empty, and "sizes" gives it.
const registry = "cf_databases"

// The rules of the panel (schema/input-rules.json): "databaseName" and "databasePassword".
var (
	namePattern     = regexp.MustCompile(`^[a-z][a-z0-9_]{1,62}$`)
	passwordPattern = regexp.MustCompile(`^[A-Za-z0-9]{16,64}$`)
	// The agent makes the password of the administrator: hexadecimal digits.
	superuserPattern = regexp.MustCompile(`^[A-Za-z0-9]{16,128}$`)
	versionPattern   = regexp.MustCompile(`db version v([0-9][0-9A-Za-z.\-]*)`)
)

// system are the databases of MongoDB itself.
var system = map[string]bool{"admin": true, "config": true, "local": true}

// reserved are the names that a database or a user cannot have: the databases of MongoDB and
// the administrator. A website user is in the database with its own name, so a user cannot
// have the name of a database of MongoDB either. Each name of the panel has the Unix user of
// the website and "_", so the panel never sends these names.
var reserved = map[string]bool{"admin": true, "config": true, "local": true, superuser: true}

// mechanisms are the authentication mechanisms of the users that the program makes, and of a
// user that gets a new password. The program does not use SCRAM-SHA-1: its credential comes
// from an MD5 digest of the password.
var mechanisms = bson.A{"SCRAM-SHA-256"}

// The codes of the errors of the server that the program expects.
const (
	codeUserNotFound    = 11
	codeUnauthorized    = 13
	codeNamespaceExists = 48
	codeDuplicateKey    = 11000
)

// maxLine is the limit of the first line of stdin.
const maxLine = 1 << 20

var operations = []string{"describe", "ready", "sizes", "create-database", "drop-database", "set-user", "drop-user", "dump", "restore"}

// runner runs a program of the image: mongod, mongodump or mongorestore. The tests replace it.
type runner interface {
	run(ctx context.Context, stdin io.Reader, stdout io.Writer, name string, args ...string) error
}

type execRunner struct{}

func (execRunner) run(ctx context.Context, stdin io.Reader, stdout io.Writer, name string, args ...string) error {
	cmd := exec.CommandContext(ctx, name, args...)
	cmd.Stdin = stdin
	cmd.Stdout = stdout
	var stderr tail
	cmd.Stderr = &stderr
	if err := cmd.Run(); err != nil {
		text := strings.TrimSpace(stderr.String())
		if text == "" {
			return fmt.Errorf("%s: %w", name, err)
		}
		return fmt.Errorf("%s: %w: %s", name, err, text)
	}
	return nil
}

// tailBytes is the size of the end of stderr that an error has.
const tailBytes = 4096

// tail keeps the end of the stderr of a program. A database tool writes one line for each
// collection, and its error is on the last lines.
type tail struct {
	b []byte
}

func (t *tail) Write(p []byte) (int, error) {
	t.b = append(t.b, p...)
	if len(t.b) > 2*tailBytes {
		t.b = append(t.b[:0], t.b[len(t.b)-tailBytes:]...)
	}
	return len(p), nil
}

// String gives the complete lines of the last tailBytes bytes.
func (t *tail) String() string {
	b := t.b
	if len(b) > tailBytes {
		b = b[len(b)-tailBytes:]
		if i := bytes.IndexByte(b, '\n'); i >= 0 {
			b = b[i+1:]
		}
	}
	return string(b)
}

// session sends commands to the server. The tests replace it.
type session interface {
	// command runs one command on a database. It decodes the answer into out when out is not
	// nil. An answer with "ok" 0 is an error.
	command(ctx context.Context, db string, cmd bson.D, out any) error
	close()
}

// dialer opens a session to the server on a port of 127.0.0.1. With admin, the session
// authenticates as the administrator.
type dialer func(ctx context.Context, port string, admin bool) (session, error)

func main() {
	ctx, cancel := context.WithTimeout(context.Background(), 6*time.Hour)
	defer cancel()
	password := os.Getenv("CF_SUPERUSER_PASSWORD")
	m := &manager{run: execRunner{}, dial: driverDialer(password), password: password, tmp: os.TempDir(), pause: time.Second}
	op := ""
	if len(os.Args) > 1 {
		op = os.Args[1]
	}
	if err := m.do(ctx, op, os.Stdin, os.Stdout); err != nil {
		fmt.Fprintln(os.Stderr, "cf-manage:", err)
		os.Exit(1)
	}
}

// manager runs the operations.
type manager struct {
	run  runner
	dial dialer
	// password is the password of the administrator, from CF_SUPERUSER_PASSWORD.
	password string
	// tmp is the directory of the configuration file of the database tools.
	tmp string
	// pause is the time between two tries while the server of the first start starts.
	pause time.Duration
}

// do runs one operation.
func (m *manager) do(ctx context.Context, op string, stdin io.Reader, stdout io.Writer) error {
	in := bufio.NewReader(stdin)
	line, err := firstLine(in)
	if err != nil {
		return err
	}
	switch op {
	case "describe":
		if err := decode(line, &struct{}{}); err != nil {
			return err
		}
		var out bytes.Buffer
		if err := m.run.run(ctx, nil, &out, "mongod", "--version"); err != nil {
			return err
		}
		version := ""
		if v := versionPattern.FindStringSubmatch(out.String()); v != nil {
			version = v[1]
		}
		return write(stdout, map[string]any{"contract": contract, "engine": "mongodb", "version": version, "operations": operations})
	case "ready":
		if err := decode(line, &struct{}{}); err != nil {
			return err
		}
		return write(stdout, map[string]bool{"ready": m.ready(ctx) == nil})
	case "sizes":
		if err := decode(line, &struct{}{}); err != nil {
			return err
		}
		return m.withAdmin(ctx, func(s session) error { return m.sizes(ctx, s, stdout) })
	case "create-database":
		var req nameRequest
		if err := decodeName(line, &req); err != nil {
			return err
		}
		return m.withAdmin(ctx, func(s session) error { return m.createDatabase(ctx, s, stdout, req.Name) })
	case "drop-database":
		var req nameRequest
		if err := decodeName(line, &req); err != nil {
			return err
		}
		return m.withAdmin(ctx, func(s session) error { return m.dropDatabase(ctx, s, stdout, req.Name) })
	case "set-user":
		var req userRequest
		if err := decode(line, &req); err != nil {
			return err
		}
		roles, err := checkUserRequest(req)
		if err != nil {
			return err
		}
		return m.withAdmin(ctx, func(s session) error { return m.setUser(ctx, s, stdout, req, roles) })
	case "drop-user":
		var req struct {
			User string `json:"user"`
		}
		if err := decode(line, &req); err != nil {
			return err
		}
		if err := checkUser(req.User); err != nil {
			return err
		}
		return m.withAdmin(ctx, func(s session) error { return m.dropUser(ctx, s, stdout, req.User) })
	case "dump":
		var req nameRequest
		if err := decodeName(line, &req); err != nil {
			return err
		}
		return m.withAdmin(ctx, func(s session) error { return m.dump(ctx, s, stdout, req.Name) })
	case "restore":
		var req nameRequest
		if err := decodeName(line, &req); err != nil {
			return err
		}
		return m.withAdmin(ctx, func(s session) error { return m.restore(ctx, s, stdout, req.Name, in) })
	case "setup":
		// Not an operation of the contract: cf-start runs it at the first start.
		if err := decode(line, &struct{}{}); err != nil {
			return err
		}
		return m.setup(ctx, stdout)
	}
	return fmt.Errorf("the operation %q is not known; the operations are %s", op, strings.Join(operations, ", "))
}

type nameRequest struct {
	Name string `json:"name"`
}

type access struct {
	Name   string `json:"name"`
	Access string `json:"access"`
}

type userRequest struct {
	User      string   `json:"user"`
	Password  string   `json:"password"`
	Databases []access `json:"databases"`
}

// role is a built-in role of MongoDB on one database.
type role struct {
	Role string `bson:"role"`
	DB   string `bson:"db"`
}

// firstLine reads the JSON object on the first line of stdin. An empty stdin is "{}".
func firstLine(in *bufio.Reader) ([]byte, error) {
	var line []byte
	for {
		part, prefix, err := in.ReadLine()
		if err == io.EOF && len(line) == 0 {
			return []byte("{}"), nil
		}
		if err != nil && err != io.EOF {
			return nil, err
		}
		line = append(line, part...)
		if len(line) > maxLine {
			return nil, errors.New("the first line of stdin is too long")
		}
		if !prefix || err == io.EOF {
			break
		}
	}
	if len(bytes.TrimSpace(line)) == 0 {
		return []byte("{}"), nil
	}
	return line, nil
}

// decode reads the JSON object of an operation. An unknown key is an error.
func decode(line []byte, v any) error {
	dec := json.NewDecoder(bytes.NewReader(line))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return fmt.Errorf("the input is not valid: %w", err)
	}
	if dec.More() {
		return errors.New("the input is not valid: more than one JSON value")
	}
	return nil
}

func decodeName(line []byte, req *nameRequest) error {
	if err := decode(line, req); err != nil {
		return err
	}
	return checkName(req.Name)
}

func checkName(name string) error {
	if !namePattern.MatchString(name) || reserved[name] {
		return fmt.Errorf("the database name %q is not valid", name)
	}
	return nil
}

func checkUser(user string) error {
	if !namePattern.MatchString(user) || reserved[user] || strings.HasPrefix(user, "cfrestore_") {
		return fmt.Errorf("the user name %q is not valid", user)
	}
	return nil
}

// checkUserRequest checks the input of set-user, and gives the roles of the user.
func checkUserRequest(req userRequest) ([]role, error) {
	if err := checkUser(req.User); err != nil {
		return nil, err
	}
	if req.Password != "" && !passwordPattern.MatchString(req.Password) {
		return nil, errors.New("the password is not valid: use 16 to 64 letters and digits")
	}
	if len(req.Databases) > 1000 {
		return nil, errors.New("a user can have access to at most 1000 databases")
	}
	// Not nil: the command needs an array, also an empty one.
	roles := []role{}
	seen := map[string]bool{}
	for _, a := range req.Databases {
		if err := checkName(a.Name); err != nil {
			return nil, err
		}
		if seen[a.Name] {
			return nil, fmt.Errorf("the database %s is in the list more than one time", a.Name)
		}
		seen[a.Name] = true
		r, err := roleOf(a.Access)
		if err != nil {
			return nil, err
		}
		roles = append(roles, role{r, a.Name})
	}
	return roles, nil
}

// roleOf gives the built-in role of an access level. readWrite also lets the user make and
// remove collections and indexes.
func roleOf(level string) (string, error) {
	switch level {
	case "readonly":
		return "read", nil
	case "readwrite":
		return "readWrite", nil
	}
	return "", fmt.Errorf("the access %q is not valid; use readonly or readwrite", level)
}

// isWebsiteUser reports whether a user is a user that set-user made: a user in the database
// with its own name.
func isWebsiteUser(user, db string) bool {
	return user == db && checkUser(user) == nil
}

// hasCode reports whether an error is an error of the server with the code.
func hasCode(err error, code int) bool {
	var se mongo.ServerError
	return errors.As(err, &se) && se.HasErrorCode(code)
}

func (m *manager) checkPassword() error {
	if !superuserPattern.MatchString(m.password) {
		return errors.New("the password of the administrator in CF_SUPERUSER_PASSWORD is not valid")
	}
	return nil
}

// withAdmin runs fn with a session of the administrator on the port of the engine.
func (m *manager) withAdmin(ctx context.Context, fn func(s session) error) error {
	if err := m.checkPassword(); err != nil {
		return err
	}
	s, err := m.dial(ctx, port, true)
	if err != nil {
		return err
	}
	defer s.close()
	return fn(s)
}

// ready sends "ping" with no user: the server answers it before the authentication. The server
// of the first start is on a different port, so only the final server answers.
func (m *manager) ready(ctx context.Context) error {
	ctx, cancel := context.WithTimeout(ctx, 10*time.Second)
	defer cancel()
	s, err := m.dial(ctx, port, false)
	if err != nil {
		return err
	}
	defer s.close()
	return s.command(ctx, "admin", bson.D{{Key: "ping", Value: 1}}, nil)
}

// databases gives the size of each database of the customer: the databases in the registry,
// also an empty one, and each database on the disk. It has no database of MongoDB itself.
func databases(ctx context.Context, s session) (map[string]int64, error) {
	var list struct {
		Databases []struct {
			Name       string `bson:"name"`
			SizeOnDisk int64  `bson:"sizeOnDisk"`
		} `bson:"databases"`
	}
	if err := s.command(ctx, "admin", bson.D{{Key: "listDatabases", Value: 1}}, &list); err != nil {
		return nil, err
	}
	var known struct {
		Values []string `bson:"values"`
	}
	if err := s.command(ctx, "admin", bson.D{{Key: "distinct", Value: registry}, {Key: "key", Value: "_id"}}, &known); err != nil {
		return nil, err
	}
	sizes := map[string]int64{}
	for _, name := range known.Values {
		sizes[name] = 0
	}
	for _, db := range list.Databases {
		if db.SizeOnDisk < 0 {
			return nil, fmt.Errorf("the server gave a size that is not valid for the database %s", db.Name)
		}
		sizes[db.Name] = db.SizeOnDisk
	}
	for name := range system {
		delete(sizes, name)
	}
	return sizes, nil
}

func (m *manager) sizes(ctx context.Context, s session, stdout io.Writer) error {
	all, err := databases(ctx, s)
	if err != nil {
		return err
	}
	type size struct {
		Name  string `json:"name"`
		Bytes int64  `json:"bytes"`
	}
	sizes := []size{}
	for name, n := range all {
		sizes = append(sizes, size{name, n})
	}
	slices.SortFunc(sizes, func(a, b size) int { return strings.Compare(a.Name, b.Name) })
	return write(stdout, map[string]any{"sizes": sizes})
}

// writeResult is the answer of the commands insert, update and delete. An error of a document
// does not make "ok" 0.
type writeResult struct {
	WriteErrors []struct {
		Code   int    `bson:"code"`
		Errmsg string `bson:"errmsg"`
	} `bson:"writeErrors"`
	WriteConcernError *struct {
		Errmsg string `bson:"errmsg"`
	} `bson:"writeConcernError"`
}

func (r writeResult) err() error {
	if len(r.WriteErrors) > 0 {
		return mongo.CommandError{Code: int32(r.WriteErrors[0].Code), Message: r.WriteErrors[0].Errmsg}
	}
	if r.WriteConcernError != nil {
		return errors.New(r.WriteConcernError.Errmsg)
	}
	return nil
}

// writeRegistry runs an insert, update or delete command on the registry.
func writeRegistry(ctx context.Context, s session, cmd bson.D) error {
	var res writeResult
	if err := s.command(ctx, "admin", cmd, &res); err != nil {
		return err
	}
	return res.err()
}

// createDatabase adds the database to the registry. An error when the database exists: the
// agent asks for a new database only.
func (m *manager) createDatabase(ctx context.Context, s session, stdout io.Writer, name string) error {
	all, err := databases(ctx, s)
	if err != nil {
		return err
	}
	if _, ok := all[name]; ok {
		return fmt.Errorf("the database %s exists", name)
	}
	err = writeRegistry(ctx, s, bson.D{{Key: "insert", Value: registry}, {Key: "documents", Value: bson.A{bson.D{{Key: "_id", Value: name}}}}})
	if hasCode(err, codeDuplicateKey) {
		return fmt.Errorf("the database %s exists", name)
	}
	if err != nil {
		return err
	}
	return write(stdout, struct{}{})
}

// dropDatabase removes the roles of the website users on the database, then the database.
// MongoDB keeps a role after dropDatabase: a new database with the same name would give access
// to the old users. A user stays in its own database, also when that database goes.
func (m *manager) dropDatabase(ctx context.Context, s session, stdout io.Writer, name string) error {
	var info struct {
		Users []struct {
			User  string `bson:"user"`
			DB    string `bson:"db"`
			Roles []role `bson:"roles"`
		} `bson:"users"`
	}
	if err := s.command(ctx, "admin", bson.D{{Key: "usersInfo", Value: bson.D{{Key: "forAllDBs", Value: true}}}}, &info); err != nil {
		return err
	}
	for _, u := range info.Users {
		if !isWebsiteUser(u.User, u.DB) {
			// A user that this program did not make. It is not a website user.
			continue
		}
		var revoke []role
		for _, r := range u.Roles {
			if r.DB == name {
				revoke = append(revoke, r)
			}
		}
		if len(revoke) == 0 {
			continue
		}
		if err := s.command(ctx, u.DB, bson.D{{Key: "revokeRolesFromUser", Value: u.User}, {Key: "roles", Value: revoke}}, nil); err != nil {
			return err
		}
	}
	if err := s.command(ctx, name, bson.D{{Key: "dropDatabase", Value: 1}}, nil); err != nil {
		return err
	}
	deletes := bson.A{bson.D{{Key: "q", Value: bson.D{{Key: "_id", Value: name}}}, {Key: "limit", Value: 1}}}
	if err := writeRegistry(ctx, s, bson.D{{Key: "delete", Value: registry}, {Key: "deletes", Value: deletes}}); err != nil {
		return err
	}
	return write(stdout, struct{}{})
}

// setUser makes the user when it is not there, and sets its roles to exactly the list. No
// password keeps the password of the user. The user is in the database with its own name: an
// application authenticates against that database (authSource). With a password and no
// mechanisms, updateUser makes credentials for each mechanism of the server, also SCRAM-SHA-1.
// Thus each command with a password gives the mechanisms.
func (m *manager) setUser(ctx context.Context, s session, stdout io.Writer, req userRequest, roles []role) error {
	var info struct {
		Users []bson.Raw `bson:"users"`
	}
	if err := s.command(ctx, req.User, bson.D{{Key: "usersInfo", Value: bson.D{{Key: "user", Value: req.User}, {Key: "db", Value: req.User}}}}, &info); err != nil {
		return err
	}
	exists := len(info.Users) > 0
	var cmd bson.D
	switch {
	case !exists && req.Password == "":
		return fmt.Errorf("the user %s does not exist; give a password to make it", req.User)
	case !exists:
		cmd = bson.D{{Key: "createUser", Value: req.User}, {Key: "pwd", Value: req.Password}, {Key: "roles", Value: roles},
			{Key: "mechanisms", Value: mechanisms}}
	case req.Password != "":
		cmd = bson.D{{Key: "updateUser", Value: req.User}, {Key: "pwd", Value: req.Password}, {Key: "roles", Value: roles},
			{Key: "mechanisms", Value: mechanisms}}
	default:
		cmd = bson.D{{Key: "updateUser", Value: req.User}, {Key: "roles", Value: roles}}
	}
	if err := s.command(ctx, req.User, cmd, nil); err != nil {
		return err
	}
	if exists && req.Password != "" {
		// Invalidate active sessions of this user after password rotation.
		_ = s.command(ctx, "admin", bson.D{{Key: "killAllSessionsByPattern", Value: bson.A{
			bson.D{{Key: "users", Value: bson.A{bson.D{{Key: "user", Value: req.User}, {Key: "db", Value: req.User}}}}},
		}}}, nil)
	}
	return write(stdout, struct{}{})
}

// dropUser removes a website user. No error when the user does not exist.
func (m *manager) dropUser(ctx context.Context, s session, stdout io.Writer, user string) error {
	err := s.command(ctx, user, bson.D{{Key: "dropUser", Value: user}}, nil)
	if err != nil && !hasCode(err, codeUserNotFound) {
		return err
	}
	return write(stdout, struct{}{})
}

func randomHex(nBytes int) (string, error) {
	b := make([]byte, nBytes)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return hex.EncodeToString(b), nil
}

// withConfig writes a configuration file of the database tools with the address and the
// password of the administrator, which only this process can read, for one program. The
// password is not in the arguments of the program.
func (m *manager) withConfig(fn func(path string) error) error {
	if err := m.checkPassword(); err != nil {
		return err
	}
	return m.withUserConfig(superuser, m.password, "admin", fn)
}

func (m *manager) withUserConfig(user, password, authSource string, fn func(path string) error) error {
	f, err := os.CreateTemp(m.tmp, "cf-manage-*.yaml")
	if err != nil {
		return err
	}
	defer os.Remove(f.Name())
	if _, err := fmt.Fprintf(f, "uri: \"mongodb://%s:%s@127.0.0.1:%s/?authSource=%s&authMechanism=SCRAM-SHA-256\"\n", user, password, port, authSource); err != nil {
		f.Close()
		return err
	}
	if err := f.Close(); err != nil {
		return err
	}
	return fn(f.Name())
}

// dump writes the archive of mongodump to stdout, with no compression: the agent compresses
// an export. The archive has the name of the database in each namespace, and restore changes
// it to the name of the database of the restore.
func (m *manager) dump(ctx context.Context, s session, stdout io.Writer, name string) error {
	all, err := databases(ctx, s)
	if err != nil {
		return err
	}
	if _, ok := all[name]; !ok {
		return fmt.Errorf("the database %s does not exist", name)
	}
	return m.withConfig(func(config string) error {
		// One collection at a time: the database server can have little memory.
		return m.run.run(ctx, nil, stdout, "mongodump", "--config="+config, "--db="+name, "--archive", "--numParallelCollections=1")
	})
}

// archiveMagic is the first 4 bytes of an archive of mongodump.
var archiveMagic = []byte{0x6d, 0xe2, 0x99, 0x81}

// blockEnd ends a block of an archive: the prelude, or a part of the documents of a collection.
var blockEnd = []byte{0xff, 0xff, 0xff, 0xff}

// maxPrelude is the limit of the prelude of an archive, and maxPreludeDoc caps any single BSON
// header document to MongoDB's 16 MiB document limit before allocation.
const (
	maxPrelude    = 64 << 20
	maxPreludeDoc = 16 << 20
)

var errNotArchive = errors.New("the dump is not an archive of mongodump")

func allowedRestoreCollection(name string) bool {
	if name == "" || strings.ContainsRune(name, '\x00') {
		return false
	}
	if !strings.HasPrefix(name, "system.") {
		return true
	}
	return name == "system.views" || strings.HasPrefix(name, "system.buckets.")
}

// prelude reads the prelude at the start of an archive of mongodump: the magic number, a header
// document, and one document for each collection, with its database and collection name. It
// verifies that all collections belong to a single source database and contain no privileged
// system collections (such as system.users or system.roles).
func prelude(r io.Reader) ([]byte, string, []string, error) {
	var read bytes.Buffer
	in := io.TeeReader(io.LimitReader(r, maxPrelude), &read)
	magic := make([]byte, 4)
	if _, err := io.ReadFull(in, magic); err != nil || !bytes.Equal(magic, archiveMagic) {
		return nil, "", nil, errNotArchive
	}
	var sourceDB string
	var names []string
	for header := true; ; header = false {
		size := make([]byte, 4)
		if _, err := io.ReadFull(in, size); err != nil {
			return nil, "", nil, errNotArchive
		}
		if bytes.Equal(size, blockEnd) {
			return read.Bytes(), sourceDB, names, nil
		}
		n := binary.LittleEndian.Uint32(size)
		remaining := maxPrelude - read.Len() + 4
		if n < 5 || int(n) > maxPreludeDoc || int(n) > remaining {
			return nil, "", nil, errNotArchive
		}
		doc := make([]byte, n)
		copy(doc, size)
		if _, err := io.ReadFull(in, doc[4:]); err != nil {
			return nil, "", nil, errNotArchive
		}
		if err := bson.Raw(doc).Validate(); err != nil {
			return nil, "", nil, errNotArchive
		}
		if header {
			continue
		}
		db, ok := bson.Raw(doc).Lookup("db").StringValueOK()
		if !ok || db == "" || strings.ContainsAny(db, "*.\x00") {
			return nil, "", nil, errNotArchive
		}
		if sourceDB == "" {
			sourceDB = db
		} else if db != sourceDB {
			return nil, "", nil, errors.New("the archive contains more than one database")
		}
		name, ok := bson.Raw(doc).Lookup("collection").StringValueOK()
		if !ok || !allowedRestoreCollection(name) {
			return nil, "", nil, errNotArchive
		}
		names = append(names, name)
	}
}

// restore replaces all data of a database with an archive from stdin. dropDatabase removes
// the collections that are not in the archive too. The users keep their roles on the
// database, and stay in their own databases.
//
// The website can write while the restore runs. Thus mongorestore drops each collection
// immediately before it loads it (--drop), as the DROP TABLE lines of a dump of MySQL do.
// Otherwise a collection that the website makes again keeps the documents of the website, and
// a document with the _id of a document of the archive stops the restore. mongorestore reads
// the list of the collections of the database only once, before the first collection, and
// --drop drops only the collections of that list. Thus the program makes each collection of
// the archive before mongorestore starts. mongorestore then makes each collection again with
// its options from the archive.
func (m *manager) restore(ctx context.Context, s session, stdout io.Writer, name string, archive io.Reader) error {
	// An input that is not an archive stops before the database changes.
	head, sourceDB, collections, err := prelude(archive)
	if err != nil {
		return err
	}
	if err := s.command(ctx, name, bson.D{{Key: "dropDatabase", Value: 1}}, nil); err != nil {
		return err
	}
	// A restore can make a database that is not there, for example from a backup.
	updates := bson.A{bson.D{{Key: "q", Value: bson.D{{Key: "_id", Value: name}}}, {Key: "u", Value: bson.D{{Key: "_id", Value: name}}}, {Key: "upsert", Value: true}}}
	if err := writeRegistry(ctx, s, bson.D{{Key: "update", Value: registry}, {Key: "updates", Value: updates}}); err != nil {
		return err
	}
	for _, c := range collections {
		// mongorestore makes the collections of the server itself, for example system.buckets.
		if strings.HasPrefix(c, "system.") {
			continue
		}
		// The website can make the collection first. mongorestore drops it too.
		err := s.command(ctx, name, bson.D{{Key: "create", Value: c}}, nil)
		if err != nil && !hasCode(err, codeNamespaceExists) {
			return err
		}
	}
	if sourceDB == "" {
		return write(stdout, struct{}{})
	}
	suffix, err := randomHex(8)
	if err != nil {
		return err
	}
	restorePW, err := randomHex(24)
	if err != nil {
		return err
	}
	restoreUser := "cfrestore_" + suffix
	createCmd := bson.D{
		{Key: "createUser", Value: restoreUser},
		{Key: "pwd", Value: restorePW},
		{Key: "roles", Value: []role{{Role: "readWrite", DB: name}, {Role: "dbAdmin", DB: name}}},
		{Key: "mechanisms", Value: mechanisms},
		{Key: "authenticationRestrictions", Value: bson.A{bson.D{
			{Key: "clientSource", Value: bson.A{"127.0.0.1", "::1"}},
			{Key: "serverAddress", Value: bson.A{"127.0.0.1", "::1"}},
		}}},
	}
	if err := s.command(ctx, name, createCmd, nil); err != nil {
		return err
	}
	defer func() {
		_ = s.command(context.WithoutCancel(ctx), name, bson.D{{Key: "dropUser", Value: restoreUser}}, nil)
	}()
	err = m.withUserConfig(restoreUser, restorePW, name, func(config string) error {
		return m.run.run(ctx, io.MultiReader(bytes.NewReader(head), archive), io.Discard, "mongorestore", "--config="+config, "--archive", "--drop", "--stopOnError",
			"--bypassDocumentValidation", "--numParallelCollections=1", "--nsInclude="+sourceDB+".*", "--nsFrom="+sourceDB+".$collection$", "--nsTo="+name+".$collection$")
	})
	if err != nil {
		return err
	}
	return write(stdout, struct{}{})
}

// setup makes the administrator on the server of the first start. With access control on and
// no user, MongoDB lets a connection from 127.0.0.1 make the first user (the localhost
// exception). That connection cannot set authentication restrictions, so the administrator
// sets them itself next. When the administrator exists already, because an earlier first start
// stopped after it made the user, setup continues with the next step.
func (m *manager) setup(ctx context.Context, stdout io.Writer) error {
	if err := m.checkPassword(); err != nil {
		return err
	}
	ctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	s, err := m.dial(ctx, setupPort, false)
	if err != nil {
		return err
	}
	defer s.close()
	// The server starts while cf-start runs this step.
	for {
		try, stop := context.WithTimeout(ctx, 5*time.Second)
		err := s.command(try, "admin", bson.D{{Key: "ping", Value: 1}}, nil)
		stop()
		if err == nil {
			break
		}
		select {
		case <-ctx.Done():
			return fmt.Errorf("the server of the first start does not answer: %w", err)
		case <-time.After(m.pause):
		}
	}
	err = s.command(ctx, "admin", bson.D{{Key: "createUser", Value: superuser}, {Key: "pwd", Value: m.password},
		{Key: "roles", Value: []role{{"root", "admin"}}}, {Key: "mechanisms", Value: mechanisms}}, nil)
	if err != nil && !hasCode(err, codeUnauthorized) {
		return err
	}
	// The administrator can authenticate only on a connection to 127.0.0.1 in the container.
	a, err := m.dial(ctx, setupPort, true)
	if err != nil {
		return err
	}
	defer a.close()
	local := bson.A{"127.0.0.1", "::1"}
	restrict := bson.D{{Key: "updateUser", Value: superuser},
		{Key: "authenticationRestrictions", Value: bson.A{bson.D{{Key: "clientSource", Value: local}, {Key: "serverAddress", Value: local}}}}}
	if err := a.command(ctx, "admin", restrict, nil); err != nil {
		return fmt.Errorf("the administrator cannot authenticate with CF_SUPERUSER_PASSWORD, or cannot set its restrictions: %w", err)
	}
	return write(stdout, struct{}{})
}

func write(w io.Writer, v any) error {
	b, err := json.Marshal(v)
	if err != nil {
		return err
	}
	_, err = fmt.Fprintf(w, "%s\n", b)
	return err
}
