// SPDX-License-Identifier: AGPL-3.0-only
package main

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"strings"
	"testing"

	"go.mongodb.org/mongo-driver/v2/bson"
	"go.mongodb.org/mongo-driver/v2/mongo"
)

// fakeServer records each command as "port admin db: JSON" and each program with its stdin.
// A command gets the answer of the first rule whose text is in its record.
type fakeServer struct {
	calls []string
	// answers are answers in extended JSON. A command with no answer gets {"ok":1}.
	answers map[string]string
	fail    map[string]error
	// config is the content of the configuration file of the last program.
	config string
	// output is the stdout of the programs.
	output map[string]string
}

type fakeSession struct {
	f     *fakeServer
	label string
}

func (f *fakeServer) dial(_ context.Context, port string, admin bool) (session, error) {
	label := port + " user"
	if admin {
		label = port + " admin"
	}
	return fakeSession{f, label}, nil
}

func (s fakeSession) command(_ context.Context, db string, cmd bson.D, out any) error {
	b, err := bson.MarshalExtJSON(cmd, false, false)
	if err != nil {
		return err
	}
	call := s.label + " " + db + ": " + string(b)
	s.f.calls = append(s.f.calls, call)
	for text, err := range s.f.fail {
		if strings.Contains(call, text) {
			return err
		}
	}
	answer := `{"ok":1}`
	for text, a := range s.f.answers {
		if strings.Contains(call, text) {
			answer = a
			break
		}
	}
	if out == nil {
		return nil
	}
	return bson.UnmarshalExtJSON([]byte(answer), false, out)
}

func (fakeSession) close() {}

func (f *fakeServer) run(_ context.Context, stdin io.Reader, stdout io.Writer, name string, args ...string) error {
	in := ""
	if stdin != nil {
		b, _ := io.ReadAll(stdin)
		in = string(b)
	}
	for _, a := range args {
		if path, ok := strings.CutPrefix(a, "--config="); ok {
			b, _ := os.ReadFile(path)
			f.config = string(b)
		}
	}
	call := name + " " + strings.Join(args, " ")
	if in != "" {
		call += "\n" + in
	}
	f.calls = append(f.calls, call)
	for text, err := range f.fail {
		if strings.Contains(call, text) {
			return err
		}
	}
	for text, out := range f.output {
		if strings.Contains(call, text) {
			_, _ = io.WriteString(stdout, out)
		}
	}
	return nil
}

const password = "0123456789abcdef0123456789abcdef0123456789abcdef"

func manageWith(t *testing.T, f *fakeServer) func(op, stdin string) (string, error) {
	t.Helper()
	m := &manager{run: f, dial: f.dial, password: password, tmp: t.TempDir()}
	return func(op, stdin string) (string, error) {
		var out bytes.Buffer
		err := m.do(context.Background(), op, strings.NewReader(stdin), &out)
		return out.String(), err
	}
}

// serverError is an error of the server with a code, as the driver gives it.
func serverError(code int32, message string) error {
	return mongo.CommandError{Code: code, Message: message}
}

func TestDescribeAndReady(t *testing.T) {
	f := &fakeServer{output: map[string]string{"mongod --version": "db version v9.0.8\nBuild Info: {\n    \"version\": \"9.0.8\"\n}\n"}}
	manage := manageWith(t, f)
	out, err := manage("describe", "{}\n")
	if err != nil || !strings.Contains(out, `"contract":"cf-database/1"`) || !strings.Contains(out, `"engine":"mongodb"`) ||
		!strings.Contains(out, `"version":"9.0.8"`) || !strings.Contains(out, `"restore"`) || strings.Contains(out, `"setup"`) {
		t.Fatalf("describe = %q, %v", out, err)
	}
	if out, err := manage("ready", "{}\n"); err != nil || out != "{\"ready\":true}\n" {
		t.Errorf("ready = %q, %v", out, err)
	}
	// The ping needs no user, and goes to the port of the engine: the server of the first
	// start has a different port.
	if got := f.calls[len(f.calls)-1]; got != `27017 user admin: {"ping":1}` {
		t.Errorf("call = %q", got)
	}
	f.fail = map[string]error{"ping": errors.New("server selection error")}
	if out, err := manage("ready", ""); err != nil || out != "{\"ready\":false}\n" {
		t.Errorf("ready = %q, %v", out, err)
	}
}

func TestSizesHasEachDatabase(t *testing.T) {
	f := &fakeServer{answers: map[string]string{
		`"listDatabases"`: `{"databases":[{"name":"admin","sizeOnDisk":102400},{"name":"config","sizeOnDisk":12288},{"name":"local","sizeOnDisk":40960},` +
			`{"name":"shop_a1b2_app","sizeOnDisk":{"$numberLong":"49152"}},{"name":"shop_a1b2_logs","sizeOnDisk":{"$numberDouble":"8192.0"}}],"ok":1}`,
		`"distinct"`: `{"values":["shop_a1b2_app","shop_a1b2_empty","shop_a1b2_logs"],"ok":1}`,
	}}
	manage := manageWith(t, f)
	out, err := manage("sizes", "{}\n")
	want := `{"sizes":[{"name":"shop_a1b2_app","bytes":49152},{"name":"shop_a1b2_empty","bytes":0},{"name":"shop_a1b2_logs","bytes":8192}]}` + "\n"
	if err != nil || out != want {
		t.Fatalf("sizes = %q, %v", out, err)
	}
	if f.calls[0] != `27017 admin admin: {"listDatabases":1}` || f.calls[1] != `27017 admin admin: {"distinct":"cf_databases","key":"_id"}` {
		t.Errorf("calls = %q", f.calls)
	}
	f.answers = map[string]string{`"listDatabases"`: `{"databases":[{"name":"admin","sizeOnDisk":102400}],"ok":1}`, `"distinct"`: `{"values":[],"ok":1}`}
	if out, err := manage("sizes", ""); err != nil || out != "{\"sizes\":[]}\n" {
		t.Errorf("sizes = %q, %v", out, err)
	}
	f.answers = map[string]string{`"listDatabases"`: `{"databases":[{"name":"shop","sizeOnDisk":"many"}],"ok":1}`}
	if _, err := manage("sizes", ""); err == nil {
		t.Error("a size that is not a number must be an error")
	}
}

func TestCreateDatabase(t *testing.T) {
	f := &fakeServer{answers: map[string]string{
		`"listDatabases"`: `{"databases":[{"name":"shop_a1b2_logs","sizeOnDisk":8192}],"ok":1}`,
		`"distinct"`:      `{"values":["shop_a1b2_old"],"ok":1}`,
	}}
	manage := manageWith(t, f)
	if out, err := manage("create-database", `{"name":"shop_a1b2_app"}`+"\n"); err != nil || out != "{}\n" {
		t.Fatalf("create-database = %q, %v", out, err)
	}
	if got := f.calls[2]; got != `27017 admin admin: {"insert":"cf_databases","documents":[{"_id":"shop_a1b2_app"}]}` {
		t.Errorf("call = %q", got)
	}
	// An error when the database exists: on the disk, in the registry, or from a second job at
	// the same time.
	for _, name := range []string{"shop_a1b2_logs", "shop_a1b2_old"} {
		if _, err := manage("create-database", `{"name":"`+name+`"}`+"\n"); err == nil || !strings.Contains(err.Error(), "exists") {
			t.Errorf("%s: err = %v", name, err)
		}
	}
	f.answers[`"insert"`] = `{"n":0,"writeErrors":[{"index":0,"code":11000,"errmsg":"E11000 duplicate key error"}],"ok":1}`
	if _, err := manage("create-database", `{"name":"shop_a1b2_new"}`+"\n"); err == nil || !strings.Contains(err.Error(), "the database shop_a1b2_new exists") {
		t.Errorf("err = %v", err)
	}
	f.answers[`"insert"`] = `{"n":0,"writeErrors":[{"index":0,"code":2,"errmsg":"bad value"}],"ok":1}`
	if _, err := manage("create-database", `{"name":"shop_a1b2_new"}`+"\n"); err == nil || !strings.Contains(err.Error(), "bad value") {
		t.Errorf("err = %v", err)
	}
}

func TestDropDatabaseRemovesTheRolesOfTheUsers(t *testing.T) {
	f := &fakeServer{answers: map[string]string{`"usersInfo"`: `{"users":[` +
		`{"user":"root","db":"admin","roles":[{"role":"root","db":"admin"}]},` +
		`{"user":"shop_a1b2_app","db":"shop_a1b2_app","roles":[{"role":"readWrite","db":"shop_a1b2_app"},{"role":"read","db":"shop_a1b2_logs"}]},` +
		`{"user":"shop_a1b2_ro","db":"shop_a1b2_ro","roles":[{"role":"read","db":"shop_a1b2_app"}]},` +
		`{"user":"shop_a1b2_logs","db":"shop_a1b2_logs","roles":[{"role":"readWrite","db":"shop_a1b2_logs"}]},` +
		`{"user":"reporting","db":"test","roles":[{"role":"read","db":"shop_a1b2_app"}]}],"ok":1}`}}
	manage := manageWith(t, f)
	if out, err := manage("drop-database", `{"name":"shop_a1b2_app"}`+"\n"); err != nil || out != "{}\n" {
		t.Fatalf("drop-database = %q, %v", out, err)
	}
	// Only the roles on the database go, and only from the website users. Then the database
	// and its name in the registry go.
	want := []string{
		`27017 admin admin: {"usersInfo":{"forAllDBs":true}}`,
		`27017 admin shop_a1b2_app: {"revokeRolesFromUser":"shop_a1b2_app","roles":[{"role":"readWrite","db":"shop_a1b2_app"}]}`,
		`27017 admin shop_a1b2_ro: {"revokeRolesFromUser":"shop_a1b2_ro","roles":[{"role":"read","db":"shop_a1b2_app"}]}`,
		`27017 admin shop_a1b2_app: {"dropDatabase":1}`,
		`27017 admin admin: {"delete":"cf_databases","deletes":[{"q":{"_id":"shop_a1b2_app"},"limit":1}]}`,
	}
	if strings.Join(f.calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls =\n%s\nwant\n%s", strings.Join(f.calls, "\n"), strings.Join(want, "\n"))
	}
	f.fail = map[string]error{"revokeRolesFromUser": serverError(13, "not authorized")}
	f.calls = nil
	if _, err := manage("drop-database", `{"name":"shop_a1b2_app"}`+"\n"); err == nil {
		t.Error("a failed revoke must be an error")
	}
	for _, call := range f.calls {
		if strings.Contains(call, "dropDatabase") {
			t.Errorf("the database went before the roles: %q", f.calls)
		}
	}
}

func TestSetUser(t *testing.T) {
	f := &fakeServer{answers: map[string]string{`"usersInfo"`: `{"users":[],"ok":1}`}}
	manage := manageWith(t, f)
	in := `{"user":"shop_a1b2_app","password":"Abcdefghij0123456789","databases":[{"name":"shop_a1b2_app","access":"readwrite"},{"name":"shop_a1b2_logs","access":"readonly"}]}` + "\n"
	if out, err := manage("set-user", in); err != nil || out != "{}\n" {
		t.Fatalf("set-user = %q, %v", out, err)
	}
	// The user is in the database with its own name.
	want := []string{
		`27017 admin shop_a1b2_app: {"usersInfo":{"user":"shop_a1b2_app","db":"shop_a1b2_app"}}`,
		`27017 admin shop_a1b2_app: {"createUser":"shop_a1b2_app","pwd":"Abcdefghij0123456789","roles":[{"role":"readWrite","db":"shop_a1b2_app"},{"role":"read","db":"shop_a1b2_logs"}],"mechanisms":["SCRAM-SHA-256"]}`,
	}
	if strings.Join(f.calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls = %q", f.calls)
	}

	// A user that exists keeps its password when the input has none, and can have no databases.
	f.answers = map[string]string{`"usersInfo"`: `{"users":[{"user":"shop_a1b2_ro","db":"shop_a1b2_ro"}],"ok":1}`}
	f.calls = nil
	if _, err := manage("set-user", `{"user":"shop_a1b2_ro","databases":[]}`+"\n"); err != nil {
		t.Fatal(err)
	}
	if got := f.calls[1]; got != `27017 admin shop_a1b2_ro: {"updateUser":"shop_a1b2_ro","roles":[]}` {
		t.Errorf("call = %q", got)
	}
	// A new password gives only SCRAM-SHA-256 credentials, as createUser does, and ends
	// existing sessions of the user so the old password cannot keep live sessions open.
	f.calls = nil
	if _, err := manage("set-user", `{"user":"shop_a1b2_ro","password":"Zyxwvutsrq9876543210","databases":[{"name":"shop_a1b2_app","access":"readonly"}]}`+"\n"); err != nil {
		t.Fatal(err)
	}
	if got := f.calls[1]; got != `27017 admin shop_a1b2_ro: {"updateUser":"shop_a1b2_ro","pwd":"Zyxwvutsrq9876543210","roles":[{"role":"read","db":"shop_a1b2_app"}],"mechanisms":["SCRAM-SHA-256"]}` {
		t.Errorf("call = %q", got)
	}
	if len(f.calls) != 3 || f.calls[2] != `27017 admin admin: {"killAllSessionsByPattern":[{"users":[{"user":"shop_a1b2_ro","db":"shop_a1b2_ro"}]}]}` {
		t.Errorf("kill sessions call = %q", f.calls)
	}

	// A new user needs a password.
	f.answers = map[string]string{`"usersInfo"`: `{"users":[],"ok":1}`}
	if _, err := manage("set-user", `{"user":"shop_a1b2_new","databases":[]}`+"\n"); err == nil || !strings.Contains(err.Error(), "give a password") {
		t.Errorf("err = %v", err)
	}
	if _, err := manage("drop-user", `{"user":"shop_a1b2_app"}`+"\n"); err != nil || f.calls[len(f.calls)-1] != `27017 admin shop_a1b2_app: {"dropUser":"shop_a1b2_app"}` {
		t.Errorf("drop-user: %v, %q", err, f.calls[len(f.calls)-1])
	}
	// No error when the user does not exist. A different error stays an error.
	f.fail = map[string]error{"dropUser": serverError(11, "User shop_a1b2_app@shop_a1b2_app not found")}
	if out, err := manage("drop-user", `{"user":"shop_a1b2_app"}`+"\n"); err != nil || out != "{}\n" {
		t.Errorf("drop-user = %q, %v", out, err)
	}
	f.fail = map[string]error{"dropUser": serverError(13, "not authorized")}
	if _, err := manage("drop-user", `{"user":"shop_a1b2_app"}`+"\n"); err == nil {
		t.Error("an error of the server must be an error")
	}
}

func TestRefusesInputThatIsNotValid(t *testing.T) {
	f := &fakeServer{}
	manage := manageWith(t, f)
	for _, c := range []struct{ op, in string }{
		{"create-database", `{"name":"shop; db.dropDatabase()"}`},
		{"create-database", `{"name":"Shop"}`},
		{"create-database", `{"name":"shop.app"}`},
		{"create-database", `{"name":"shop$app"}`},
		{"create-database", `{"name":"admin"}`},
		{"create-database", `{"name":"local"}`},
		{"create-database", `{"name":"config"}`},
		{"create-database", `{"name":"a_database_name_with_more_than_sixty_three_characters_is_too_long"}`},
		{"create-database", `{"name":"shop_a1b2_app","owner":"x"}`},
		{"create-database", `{"name":"a1"} {"name":"b2"}`},
		{"create-database", `{}`},
		{"drop-database", `{"name":"shop`},
		{"dump", `{"name":"admin"}`},
		{"restore", `{"name":"local"}`},
		{"set-user", `{"user":"root","password":"Abcdefghij0123456789","databases":[]}`},
		{"set-user", `{"user":"cfrestore_0123456789abcdef","password":"Abcdefghij0123456789","databases":[]}`},
		{"set-user", `{"user":"admin","password":"Abcdefghij0123456789","databases":[]}`},
		{"set-user", `{"user":"shop_a1b2_app","password":"short","databases":[]}`},
		{"set-user", `{"user":"shop_a1b2_app","password":"Abcdefghij0123456789'","databases":[]}`},
		{"set-user", `{"user":"shop_a1b2_app","databases":[{"name":"shop_a1b2_app","access":"admin"}]}`},
		{"set-user", `{"user":"shop_a1b2_app","databases":[{"name":"shop_a1b2_app","access":"readonly"},{"name":"shop_a1b2_app","access":"readwrite"}]}`},
		{"set-user", `{"user":"shop_a1b2_app","databases":[{"name":"admin","access":"readonly"}]}`},
		{"set-user", `{"user":"shop_a1b2_app","databases":[{"name":"x%","access":"readonly"}]}`},
		{"drop-user", `{"user":"root"}`},
		{"describe", `{"x":1}`},
		{"setup", `{"password":"x"}`},
		{"backup", `{}`},
	} {
		if _, err := manage(c.op, c.in+"\n"); err == nil {
			t.Errorf("%s %s: no error", c.op, c.in)
		}
	}
	// The checks come before each command.
	if len(f.calls) != 0 {
		t.Errorf("a refused input ran %q", f.calls)
	}
	m := &manager{run: f, dial: f.dial, password: "", tmp: t.TempDir()}
	if err := m.do(context.Background(), "sizes", strings.NewReader("{}\n"), io.Discard); err == nil || !strings.Contains(err.Error(), "CF_SUPERUSER_PASSWORD") {
		t.Errorf("err = %v", err)
	}
}

// testArchive is an archive of mongodump: the prelude with the collections, then some data.
func testArchive(t *testing.T, collections ...string) string {
	t.Helper()
	return testArchiveForDB(t, "shop_a1b2_app", collections...)
}

func testArchiveForDB(t *testing.T, db string, collections ...string) string {
	t.Helper()
	b := append([]byte{}, archiveMagic...)
	docs := []bson.D{{{Key: "concurrent_collections", Value: int32(1)}, {Key: "version", Value: "0.1"}}}
	for _, c := range collections {
		docs = append(docs, bson.D{{Key: "db", Value: db}, {Key: "collection", Value: c}, {Key: "metadata", Value: "{}"},
			{Key: "size", Value: int32(0)}, {Key: "type", Value: "collection"}})
	}
	for _, d := range docs {
		raw, err := bson.Marshal(d)
		if err != nil {
			t.Fatal(err)
		}
		b = append(b, raw...)
	}
	b = append(b, blockEnd...)
	return string(b) + "binary\ndata\x00\n"
}

func TestDumpAndRestoreStreamTheData(t *testing.T) {
	archive := testArchive(t, "notes", "audit.log", "system.buckets.weather")
	f := &fakeServer{
		answers: map[string]string{`"distinct"`: `{"values":["shop_a1b2_app"],"ok":1}`},
		output:  map[string]string{"mongodump": archive},
	}
	manage := manageWith(t, f)
	out, err := manage("dump", `{"name":"shop_a1b2_app"}`+"\n")
	if err != nil || out != archive {
		t.Fatalf("dump = %q, %v", out, err)
	}
	got := f.calls[len(f.calls)-1]
	if !strings.HasPrefix(got, "mongodump --config=") || !strings.HasSuffix(got, " --db=shop_a1b2_app --archive --numParallelCollections=1") || strings.Contains(got, "--gzip") {
		t.Errorf("call = %q", got)
	}
	// The password is in the configuration file, not in the arguments.
	if strings.Contains(got, password) || f.config != `uri: "mongodb://root:`+password+`@127.0.0.1:27017/?authSource=admin&authMechanism=SCRAM-SHA-256"`+"\n" {
		t.Errorf("call = %q, config = %q", got, f.config)
	}
	if _, err := manage("dump", `{"name":"shop_a1b2_none"}`+"\n"); err == nil || !strings.Contains(err.Error(), "does not exist") {
		t.Errorf("err = %v", err)
	}

	f.calls = nil
	out, err = manage("restore", `{"name":"shop_c3d4_copy"}`+"\n"+archive)
	if err != nil || out != "{}\n" {
		t.Fatalf("restore = %q, %v", out, err)
	}
	// The restore removes all collections first, adds the name to the registry, creates the
	// collections, creates an ephemeral per-database restore user (never root), runs
	// mongorestore scoped with --nsInclude, and drops the ephemeral user.
	wantPrefix := []string{
		`27017 admin shop_c3d4_copy: {"dropDatabase":1}`,
		`27017 admin admin: {"update":"cf_databases","updates":[{"q":{"_id":"shop_c3d4_copy"},"u":{"_id":"shop_c3d4_copy"},"upsert":true}]}`,
		`27017 admin shop_c3d4_copy: {"create":"notes"}`,
		`27017 admin shop_c3d4_copy: {"create":"audit.log"}`,
	}
	if len(f.calls) != 7 || strings.Join(f.calls[:4], "\n") != strings.Join(wantPrefix, "\n") {
		t.Fatalf("calls = %q", f.calls)
	}
	if !strings.Contains(f.calls[4], `"createUser":"cfrestore_`) || !strings.Contains(f.calls[4], `"role":"readWrite","db":"shop_c3d4_copy"`) || !strings.Contains(f.calls[4], `"role":"dbAdmin","db":"shop_c3d4_copy"`) {
		t.Errorf("ephemeral user call = %q", f.calls[4])
	}
	args := " --archive --drop --stopOnError --bypassDocumentValidation --numParallelCollections=1 --nsInclude=shop_a1b2_app.* --nsFrom=shop_a1b2_app.$collection$ --nsTo=shop_c3d4_copy.$collection$\n" + archive
	if got := f.calls[5]; !strings.HasPrefix(got, "mongorestore --config=") || !strings.HasSuffix(got, args) {
		t.Errorf("call = %q", got)
	}
	if !strings.Contains(f.config, "mongodb://cfrestore_") || !strings.Contains(f.config, "authSource=shop_c3d4_copy") {
		t.Errorf("mongorestore must not use root config: %q", f.config)
	}
	if !strings.Contains(f.calls[6], `"dropUser":"cfrestore_`) {
		t.Errorf("ephemeral user drop call = %q", f.calls[6])
	}

	// The website made a collection first: the restore continues.
	f.calls = nil
	f.fail = map[string]error{`{"create":"notes"}`: serverError(codeNamespaceExists, "Collection shop_c3d4_copy.notes already exists.")}
	if out, err := manage("restore", `{"name":"shop_c3d4_copy"}`+"\n"+archive); err != nil || out != "{}\n" || len(f.calls) != 7 {
		t.Errorf("restore = %q, %v, calls = %q", out, err, f.calls)
	}
	f.fail = map[string]error{`{"create":"notes"}`: serverError(73, "Invalid collection name")}
	if _, err := manage("restore", `{"name":"shop_c3d4_copy"}`+"\n"+archive); err == nil {
		t.Error("a failed create must be an error")
	}
	f.fail = map[string]error{"mongorestore": errors.New("exit status 1")}
	if _, err := manage("restore", `{"name":"shop_c3d4_copy"}`+"\n"+archive); err == nil {
		t.Error("a failed mongorestore must be an error")
	}

	// An input that is not an archive, a prelude with no end, empty collection names,
	// privileged system.* collections, or empty db names must be refused before modifying DB.
	f.calls, f.fail = nil, nil
	badArchives := []string{
		"", "binary\ndata\n", archive[:4], archive[:len(archive)-30], string(archiveMagic) + "\x03\x00\x00\x00",
		testArchive(t, ""),
		testArchive(t, "system.users"),
		testArchive(t, "system.roles"),
		testArchive(t, "system.version"),
		testArchiveForDB(t, "", "notes"),
	}
	for _, in := range badArchives {
		if _, err := manage("restore", `{"name":"shop_c3d4_copy"}`+"\n"+in); err == nil {
			t.Errorf("restore %q: expected error", in)
		}
	}
	if len(f.calls) != 0 {
		t.Errorf("calls = %q", f.calls)
	}
}

func TestSetupMakesTheAdministrator(t *testing.T) {
	pings := 0
	f := &fakeServer{}
	m := &manager{run: f, dial: func(ctx context.Context, port string, admin bool) (session, error) {
		s, _ := f.dial(ctx, port, admin)
		return pingSession{s.(fakeSession), &pings}, nil
	}, password: password, tmp: t.TempDir()}
	var out bytes.Buffer
	if err := m.do(context.Background(), "setup", strings.NewReader(""), &out); err != nil || out.String() != "{}\n" {
		t.Fatalf("setup = %q, %v", out.String(), err)
	}
	// The server of the first start answers after some tries. The first connection has no
	// user: the localhost exception lets it make the first user. Then the administrator sets
	// its authentication restrictions.
	want := []string{
		`27018 user admin: {"createUser":"root","pwd":"` + password + `","roles":[{"role":"root","db":"admin"}],"mechanisms":["SCRAM-SHA-256"]}`,
		`27018 admin admin: {"updateUser":"root","authenticationRestrictions":[{"clientSource":["127.0.0.1","::1"],"serverAddress":["127.0.0.1","::1"]}]}`,
	}
	if pings != 3 || strings.Join(f.calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("pings = %d, calls = %q", pings, f.calls)
	}

	// An earlier first start made the administrator: setup continues with the restrictions.
	f.calls = nil
	f.fail = map[string]error{`user admin: {"createUser"`: serverError(13, "command createUser requires authentication")}
	out.Reset()
	if err := m.do(context.Background(), "setup", strings.NewReader("{}\n"), &out); err != nil || out.String() != "{}\n" {
		t.Fatalf("setup = %q, %v", out.String(), err)
	}
	if len(f.calls) != 2 || f.calls[1] != want[1] {
		t.Errorf("calls = %q", f.calls)
	}
	f.fail["27018 admin"] = serverError(18, "Authentication failed.")
	if err := m.do(context.Background(), "setup", strings.NewReader("{}\n"), io.Discard); err == nil || !strings.Contains(err.Error(), "cannot authenticate") {
		t.Errorf("err = %v", err)
	}
	f.fail = map[string]error{"createUser": serverError(2, "bad value")}
	f.calls = nil
	if err := m.do(context.Background(), "setup", strings.NewReader("{}\n"), io.Discard); err == nil || !strings.Contains(err.Error(), "bad value") || len(f.calls) != 1 {
		t.Errorf("err = %v, calls = %q", err, f.calls)
	}
}

// pingSession fails the first two pings, as a server that starts.
type pingSession struct {
	fakeSession
	pings *int
}

func (s pingSession) command(ctx context.Context, db string, cmd bson.D, out any) error {
	if cmd[0].Key == "ping" {
		*s.pings++
		if *s.pings < 3 {
			return errors.New("connection refused")
		}
		return nil
	}
	return s.fakeSession.command(ctx, db, cmd, out)
}

func TestTheErrorHasTheEndOfStderr(t *testing.T) {
	var stderr tail
	for i := range 2000 {
		fmt.Fprintf(&stderr, "done dumping shop_a1b2_app.c%d (1 document)\n", i)
	}
	fmt.Fprint(&stderr, "Failed: the archive is not complete\n")
	got := stderr.String()
	if len(got) > tailBytes || !strings.HasPrefix(got, "done dumping") || !strings.HasSuffix(got, "c1999 (1 document)\nFailed: the archive is not complete\n") {
		t.Errorf("stderr = %q", got)
	}
	short := tail{}
	fmt.Fprint(&short, "Failed: no archive")
	if short.String() != "Failed: no archive" {
		t.Errorf("stderr = %q", short.String())
	}
	err := execRunner{}.run(context.Background(), nil, io.Discard, "sh", "-c", "echo one >&2; echo two >&2; exit 3")
	if err == nil || err.Error() != "sh: exit status 3: one\ntwo" {
		t.Errorf("err = %v", err)
	}
}
