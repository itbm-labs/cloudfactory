package actions

import (
	"bufio"
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/migrate"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The export and the import of one database (docs/databases.md).
//
// The export sends a dump to the panel while the dump command operates, in pieces, as an
// account export does (export.go). The server keeps no copy. The dump is the dump of a backup
// (dumpCommand): no owners, no privileges and no DEFINER clauses, so that a database user can
// load it. The agent compresses it with gzip.
//
// A PostgreSQL export is plain SQL, not the custom format of a backup:
//
//   - A person can read it, and psql or a different tool can load it on a different server.
//   - The file has the same form as a MariaDB export: SQL with gzip.
//   - The custom format is compressed already, so gzip makes it no smaller.
//
// The import downloads the dump file from the panel first, to the directory of the worker.
// Then it loads the file as the user of a restore, which can use only the one database. The
// database container runs the client:
//
//   - MariaDB: "mariadb --sandbox --local-infile=0", which refuses the client commands and
//     LOAD DATA LOCAL INFILE. The import removes the statements that select or make a database
//     (importDump) and the DEFINER clauses.
//   - PostgreSQL, plain SQL: psql in restricted mode ("\restrict" with a random key), which
//     refuses all meta-commands of the dump, for example "\!" and "\connect". The import removes
//     the statements that set owners and privileges, as pg_restore --no-owner --no-privileges
//     does, and the statements of the extensions that the superuser made (pgPlainDump). The
//     load is one transaction, so a failed load changes nothing.
//   - PostgreSQL, custom format of pg_dump: pg_restore writes the SQL of the archive
//     (pgArchiveSQL), and the import loads the SQL as a plain dump.

// DumpUploader sends the file of a database export to the panel. It reads r to the end, and
// gives the number of bytes and their SHA-256 hash.
type DumpUploader interface {
	UploadDatabaseDump(ctx context.Context, dumpID string, r io.Reader) (size int64, sum string, err error)
}

// dumpIdle is the longest time with no data while the download of a dump file operates.
const dumpIdle = importIdle

// DumpsDir holds the dump file of each import while the job operates. The worker owns it.
func (d *Deps) DumpsDir() string { return filepath.Join(d.DataDir, "database-dumps") }

func (d *Deps) dumpFile(id string) string { return filepath.Join(d.DumpsDir(), id, "dump") }

// checkSiteUser refuses a Unix user that is not the Unix user of the website, when this server
// has the website (adversarial review, finding X2-01).
func (d *Deps) checkSiteUser(websiteID, unixUser string) error {
	site, err := d.State.Get(websiteID)
	if err != nil {
		return err
	}
	if site != nil && site.UnixUser != unixUser {
		return fmt.Errorf("the website %s does not have the Unix user %s", websiteID, unixUser)
	}
	return nil
}

// ExportDatabase sends a dump of one database to the panel. The result has "sizeBytes" and
// "sha256" of the file with gzip.
func (d *Deps) ExportDatabase(req *agentv1.ExportDatabaseRequest) (jobs.Job, error) {
	id, websiteID, unixUser, name := req.GetDumpId(), req.GetWebsiteId(), req.GetUnixUser(), req.GetName()
	if err := errors.Join(validate.ID(req.GetJobId()), validate.ID(id), validate.ID(websiteID), validate.UnixUser(unixUser), validate.TenantDatabaseName(unixUser, name)); err != nil {
		return jobs.Job{}, err
	}
	if err := sqlEngine(req.GetEngine()); err != nil {
		return jobs.Job{}, err
	}
	if _, err := serverKey(req.GetDatabaseServer()); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkSiteUser(websiteID, unixUser); err != nil {
		return jobs.Job{}, err
	}
	if d.Dumps == nil {
		return jobs.Job{}, errors.New("this agent cannot send a database export")
	}
	var size int64
	var sum string
	// The key of the website: an export, a backup and a restore of one website do not run at
	// the same time.
	return jobs.Job{ID: req.GetJobId(), Key: websiteID, Long: true, Steps: []jobs.Step{
		{Name: "Send the dump", Do: func(ctx context.Context) (err error) {
			size, sum, err = d.exportDatabase(ctx, req)
			return err
		}},
	}, Result: func() map[string]any {
		return map[string]any{"sizeBytes": size, "sha256": sum}
	}}, nil
}

// exportDatabase runs the dump command and sends its output with gzip to the panel.
func (d *Deps) exportDatabase(ctx context.Context, req *agentv1.ExportDatabaseRequest) (int64, string, error) {
	srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), req.GetDatabaseServer(), req.GetEngine())
	if err != nil {
		return 0, "", err
	}
	argv, err := d.exportDumpCommand(ctx, srv, req.GetName())
	if err != nil {
		return 0, "", err
	}
	var filter func(io.Reader) io.Reader
	if drv, err := sqlOf(srv.Engine); err == nil {
		filter = drv.dumpFilter()
	}
	release, err := d.backupSlot(ctx)
	if err != nil {
		return 0, "", err
	}
	defer release()
	upload := func(ctx context.Context, r io.Reader) (int64, string, error) {
		return d.Dumps.UploadDatabaseDump(ctx, req.GetDumpId(), r)
	}
	return d.sendStream(ctx, upload, func(ctx context.Context, w io.Writer) error {
		var stdin io.Reader
		if isManaged(srv.Engine) {
			// The first line names the database (writeDump).
			stdin = strings.NewReader(manageInput(req.GetName()))
		}
		pr, pw := io.Pipe()
		go func() { pw.CloseWithError(d.Run.Stream(ctx, stdin, pw, argv[0], argv[1:]...)) }()
		var dump io.Reader = pr
		if filter != nil {
			dump = filter(pr)
		}
		gz := gzip.NewWriter(w)
		_, err := io.Copy(gz, dump)
		// The dump command stops when the copy stops early.
		pr.CloseWithError(errExportStopped)
		if err != nil {
			return err
		}
		return gz.Close()
	})
}

// exportDumpCommand gives the dump command of a database export: the command of a backup
// (dumpCommand), but a PostgreSQL dump is plain SQL.
func (d *Deps) exportDumpCommand(ctx context.Context, s dbServer, name string) ([]string, error) {
	if s.Engine != "postgresql" {
		return d.dumpCommand(ctx, s, name)
	}
	if err := d.EnsureDatabaseService(ctx, s); err != nil {
		return nil, err
	}
	args, err := d.dbExec(s)
	if err != nil {
		return nil, err
	}
	return append(args, pgDumpArgs(name, "plain", pgSuperuserExtensions)...), nil
}

// importDumpFile loads a dump file of the panel into a database (ImportDatabase).
func (d *Deps) importDumpFile(req *agentv1.ImportDatabaseRequest) (jobs.Job, error) {
	id, websiteID, unixUser, engine, name := req.GetDumpId(), req.GetWebsiteId(), req.GetUnixUser(), req.GetEngine(), req.GetName()
	if err := errors.Join(validate.ID(req.GetJobId()), validate.ID(id), validate.ID(websiteID), validate.UnixUser(unixUser), validate.TenantDatabaseName(unixUser, name)); err != nil {
		return jobs.Job{}, err
	}
	if req.GetImportId() != "" || req.GetPath() != "" {
		return jobs.Job{}, errors.New("an import of a dump file has no archive")
	}
	if engine != "mariadb" && engine != "postgresql" {
		return jobs.Job{}, fmt.Errorf("the import cannot load a dump into a %s database", engineLabel(engine))
	}
	if err := checkCreateExtensions(engine, req.GetExtensions()); err != nil {
		return jobs.Job{}, err
	}
	if req.GetSizeBytes() <= 0 {
		return jobs.Job{}, errors.New("the job has no size for the dump file")
	}
	if _, err := serverKey(req.GetDatabaseServer()); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkSiteUser(websiteID, unixUser); err != nil {
		return jobs.Job{}, err
	}
	remove := func(context.Context) { os.RemoveAll(filepath.Dir(d.dumpFile(id))) }
	return jobs.Job{ID: req.GetJobId(), Key: websiteID, Long: true, Steps: []jobs.Step{
		{Name: "Get the dump", Do: func(ctx context.Context) error {
			return d.fetchDump(ctx, id, req.GetSizeBytes())
		}},
		{Name: "Load dump", Do: func(ctx context.Context) error {
			defer remove(ctx)
			return d.loadDumpFile(ctx, req)
		}},
	}, OnFailure: remove}, nil
}

// fetchDump downloads the dump file of an import from the panel. The file must have the size
// that the panel gave.
func (d *Deps) fetchDump(ctx context.Context, id string, size int64) error {
	if d.PanelDownload == nil {
		return errors.New("the agent cannot download from the panel")
	}
	dir := filepath.Dir(d.dumpFile(id))
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	f, err := os.OpenFile(d.dumpFile(id), os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	ctx, cancel := context.WithCancelCause(ctx)
	defer cancel(nil)
	w := &archiveWriter{what: "dump", w: f, max: size, dir: dir, idle: time.AfterFunc(dumpIdle, func() {
		cancel(errors.New("the download of the dump sent no data for 2 minutes"))
	})}
	defer w.idle.Stop()
	_, err = d.PanelDownload(ctx, "/api/agent/v1/database-dumps/"+id+"/file", w)
	if cause := context.Cause(ctx); err != nil && cause != nil && !errors.Is(cause, context.Canceled) {
		err = cause
	}
	if err != nil {
		return err
	}
	if w.n != size {
		return fmt.Errorf("the dump has %d bytes, not %d", w.n, size)
	}
	return f.Close()
}

// loadDumpFile loads the downloaded dump file into the database.
func (d *Deps) loadDumpFile(ctx context.Context, req *agentv1.ImportDatabaseRequest) error {
	f, err := os.Open(d.dumpFile(req.GetDumpId()))
	if err != nil {
		return fmt.Errorf("this server does not have the dump file: %w", err)
	}
	defer f.Close()
	plain, done, err := migrate.Decompress(f)
	if err != nil {
		return errors.New("the dump file is not plain SQL, and not SQL in gzip, bzip2 or zstd")
	}
	defer done()
	dump := bufio.NewReaderSize(plain, 64<<10)
	head, _ := dump.Peek(5)
	custom := bytes.Equal(head, []byte("PGDMP"))
	if custom && req.GetEngine() != "postgresql" {
		return errors.New("the dump file has the custom format of pg_dump; load it into a PostgreSQL database")
	}
	srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), req.GetDatabaseServer(), req.GetEngine())
	if err != nil {
		return err
	}
	drv, err := sqlOf(srv.Engine)
	if err != nil {
		return err
	}
	name := req.GetName()
	return d.loadDump(ctx, srv, name, req.GetExtensions(), !req.GetAdd(), func(ctx context.Context, c dumpClients) error {
		if srv.Engine == "mariadb" {
			in := importDump(dump)
			if filter := drv.dumpFilter(); filter != nil {
				in = filter(in)
			}
			return d.Run.Stream(ctx, in, nil, c.restore[0], c.restore[1:]...)
		}
		var sql io.Reader = dump
		if custom {
			out, stop := d.pgArchiveSQL(ctx, c.exec, dump)
			defer stop()
			sql = out
		}
		return d.loadPlainDump(ctx, c, name, sql)
	})
}

// pgArchiveSQL converts a dump in the custom format of pg_dump to plain SQL, with pg_restore
// in the container of the database server. Then the import uses one filter for both formats
// (review of the database dumps, round 2): pg_restore cannot leave out the statements of the
// extensions that the superuser made. stop ends pg_restore and waits for it.
func (d *Deps) pgArchiveSQL(ctx context.Context, exec []string, archive io.Reader) (sql io.Reader, stop func()) {
	ctx, cancel := context.WithCancel(ctx)
	pr, pw := io.Pipe()
	done := make(chan struct{})
	argv := slices.Concat(exec, []string{"pg_restore", "--no-owner", "--no-privileges", "--file=-"})
	go func() {
		defer close(done)
		pw.CloseWithError(d.Run.Stream(ctx, archive, pw, argv[0], argv[1:]...))
	}()
	return pr, func() {
		cancel()
		pr.Close()
		<-done
	}
}

// loadPlainDump loads plain PostgreSQL SQL with psql, through the filter pgPlainDump.
func (d *Deps) loadPlainDump(ctx context.Context, c dumpClients, name string, sql io.Reader) error {
	filtered := pgPlainDump(sql, pgRole(name, "readwrite"), randomHex(32), c.extensions)
	// When psql stops first, the filter stops too.
	defer filtered.Close()
	in := &readError{r: filtered}
	client := append(c.sql, "--file=-")
	err := d.Run.Stream(ctx, in, nil, client[0], client[1:]...)
	// The runner kills psql when its input fails. The error of the input tells why.
	if first := in.first.get(); first != nil {
		return first
	}
	return err
}

// readError keeps the first error of a reader, other than io.EOF.
type readError struct {
	r     io.Reader
	first firstError
}

func (e *readError) Read(p []byte) (int, error) {
	n, err := e.r.Read(p)
	if err != nil && !errors.Is(err, io.EOF) {
		e.first.set(err)
	}
	return n, err
}

// pgPlainDump prepares a plain PostgreSQL dump for psql. The first line puts psql in
// restricted mode with a random key: then psql refuses each meta-command of the dump, for
// example "\!", "\copy" and "\connect". Only "\unrestrict" with the key ends the mode, and the
// dump cannot know the key. Then the client uses the role of the database, as pg_restore
// --role does.
//
// A dump of pg_dump 18 has its own "\restrict" and "\unrestrict" lines, which psql refuses in
// restricted mode. The import removes them.
//
// A dump of pg_dump with no --no-owner and --no-privileges sets the owner and the privileges
// of each object for the roles of its server. The role of the database cannot use those
// roles, so the first such statement stops the load. The import removes these statements, as
// pg_restore --no-owner --no-privileges does: then the role of the database owns all objects
// (review of the database dumps, round 1).
//
// made has the extensions that the agent made before the load. The superuser owns those of
// pgSuperuserExtensions, and plpgsql. The role of the database cannot make them again, change
// their comments, remove them or add rows to their configuration tables. A dump of pg_dump
// does all of this when the dump has the extension, also with --no-owner. The import removes
// these statements and the data of the configuration tables (review of the database dumps,
// round 2). A dump that makes an extension of pgSuperuserExtensions that the agent did not
// make stops before the load changes the database.
//
// The dump goes into one transaction. COMMIT comes only after the last line of a complete
// dump: when the input fails, psql gets no COMMIT, and the load changes nothing.
//
// A line in the data of a COPY statement, or in a string, a quoted name or a comment of the line
// before (pgLexer), stays: for example a line of the body of a function or of the text of a
// COMMENT ON statement.
func pgPlainDump(dump io.Reader, role, key string, made []string) *io.PipeReader {
	owned := []string{"plpgsql"}
	var tables []string
	for _, e := range made {
		if slices.Contains(pgSuperuserExtensions, e) {
			owned = append(owned, e)
			tables = append(tables, pgExtensionConfigTables[e]...)
		}
	}
	pr, pw := io.Pipe()
	go func() {
		if _, err := fmt.Fprintf(pw, "\\restrict %s\nSET ROLE \"%s\";\nBEGIN;\n", key, role); err != nil {
			return
		}
		br := bufio.NewReaderSize(dump, 64<<10)
		lineStart, copying, skip := true, false, false
		var lex pgLexer
		for {
			part, err := br.ReadSlice('\n')
			if len(part) > 0 {
				ends := part[len(part)-1] == '\n'
				line := bytes.TrimRight(part, "\r\n")
				// after is the lexer at the end of the part. A statement of pg_dump on one line
				// starts and ends with no open string, quoted name or comment. The last line of
				// the dump can have no line end.
				after := lex
				if !copying {
					after.scan(part)
				}
				single := lineStart && (ends || errors.Is(err, io.EOF)) && !lex.open() && !after.open()
				switch {
				case copying:
					copying = !lineStart || !bytes.Equal(line, []byte(`\.`))
					if skip {
						part, skip = nil, copying
					}
				case !single:
					lex = after
				case pgCopyFromStdin(line):
					copying = true
					if slices.Contains(tables, pgCopyTable(line)) {
						part, skip = nil, true
					}
				case pgRestrictLine(line) || pgOwnerLine(line):
					part = nil
				default:
					lex = after
					verb, ext := pgExtensionLine(line)
					switch {
					case slices.Contains(owned, ext):
						part = nil
					case verb == "CREATE" && slices.Contains(pgSuperuserExtensions, ext):
						pw.CloseWithError(fmt.Errorf("the dump makes the extension %[1]s, and the database does not have it. Turn on %[1]s for the database, then import the dump again", ext))
						return
					}
				}
				lineStart = ends
				if len(part) > 0 {
					if _, werr := pw.Write(part); werr != nil {
						return
					}
				}
			}
			if err != nil && !errors.Is(err, bufio.ErrBufferFull) {
				switch {
				case !errors.Is(err, io.EOF):
					pw.CloseWithError(err)
				case copying:
					// psql ends the data at the end of its input, and then has no COMMIT.
					pw.CloseWithError(errors.New("the dump ends in the data of a COPY statement"))
				default:
					_, err = io.WriteString(pw, "\nCOMMIT;\n")
					pw.CloseWithError(err)
				}
				return
			}
		}
	}()
	return pr
}

// pgExtensionConfigTables are the configuration tables of the extensions of
// pgSuperuserExtensions. pg_dump writes the rows that a user added to such a table.
var pgExtensionConfigTables = map[string][]string{"postgis": {"spatial_ref_sys"}}

// pgExtensionLine gives the statement ("CREATE", "COMMENT" or "DROP") and the extension of a
// line of a dump that makes an extension, changes its comment or removes it. pg_dump writes
// each of these statements on one line, at the start of the line.
func pgExtensionLine(line []byte) (verb, name string) {
	s := string(line)
	if !strings.HasSuffix(s, ";") {
		return "", ""
	}
	for _, st := range []struct{ verb, prefix, option string }{
		{"CREATE", "CREATE EXTENSION ", "IF NOT EXISTS "},
		{"COMMENT", "COMMENT ON EXTENSION ", ""},
		{"DROP", "DROP EXTENSION ", "IF EXISTS "},
	} {
		rest, ok := strings.CutPrefix(s, st.prefix)
		if !ok {
			continue
		}
		rest = strings.TrimPrefix(rest, st.option)
		name, _, _ = strings.Cut(strings.TrimSuffix(rest, ";"), " ")
		return st.verb, pgUnquote(name)
	}
	return "", ""
}

// pgCopyTable gives the name of the table, with no schema, of a line that starts the data of
// a COPY statement (pgCopyFromStdin).
func pgCopyTable(line []byte) string {
	name, _, _ := strings.Cut(string(line[len("COPY "):]), " ")
	if i := strings.LastIndexByte(name, '.'); i >= 0 {
		name = name[i+1:]
	}
	return pgUnquote(name)
}

// pgUnquote removes the double quotes of a name.
func pgUnquote(name string) string {
	if len(name) >= 2 && name[0] == '"' && name[len(name)-1] == '"' {
		return strings.ReplaceAll(name[1:len(name)-1], `""`, `"`)
	}
	return name
}

// pgCopyFromStdin reports whether a line of a dump starts the data of a COPY statement.
func pgCopyFromStdin(line []byte) bool {
	upper := bytes.ToUpper(line)
	return bytes.HasPrefix(upper, []byte("COPY ")) && bytes.HasSuffix(upper, []byte(" FROM STDIN;"))
}

// pgOwnerLine reports whether a line of a dump is a statement of pg_dump that sets an owner or
// privileges: the statements that pg_restore --no-owner --no-privileges leaves out. pg_dump
// writes each of them on one line, at the start of the line.
func pgOwnerLine(line []byte) bool {
	s := string(line)
	if !strings.HasSuffix(s, ";") {
		return false
	}
	for _, p := range []string{"GRANT ", "REVOKE ", "ALTER DEFAULT PRIVILEGES ", "SET SESSION AUTHORIZATION ", "RESET SESSION AUTHORIZATION;"} {
		if strings.HasPrefix(s, p) {
			return true
		}
	}
	return strings.HasPrefix(s, "ALTER ") && strings.Contains(s, " OWNER TO ")
}

// pgLexer follows the strings, the quoted names and the comments of a dump, byte by byte, as
// psql does. Then pgPlainDump knows when a line starts in a string, a quoted name or a comment
// of the line before. pg_dump writes a string on many lines: the body of a function with
// dollar quotes, and the text of COMMENT ON, DEFAULT, CHECK and INSERT in single quotes
// (review of the database dumps, round 3). The lexer also follows a line that comes in pieces.
//
// The lexer expects standard_conforming_strings on, as pg_dump sets it: in '...', only a
// doubled quote is a quote in the string. In E'...', a backslash escapes the next byte. pg_dump
// doubles each quote also with the setting off, so the result is the same for its dumps.
type pgLexer struct {
	// quote is "'" (a string), "E'" (a string with backslash escapes), `"` (a quoted name), the
	// tag of a string with dollar quotes (for example "$$" or "$_$"), or "" (none).
	quote string
	// comments is the depth of the comments "/* */", which nest in PostgreSQL. line is true
	// in a comment "--" until the end of the line.
	comments int
	line     bool
	// closed is the quote of a string or a name that the last byte closed. A quote that
	// follows it is a doubled quote: the string or the name continues.
	closed string
	// escape is true after a backslash in E'...': the next byte is in the string.
	escape bool
	// tag is the start of a dollar tag ("$" and a name). matched is the number of bytes of the
	// tag in quote that the last bytes have, in a string with dollar quotes.
	tag     string
	matched int
	// prev and prev2 are the last two bytes. A token of two bytes ("/*" or "*/") clears prev,
	// so that its last byte starts no other token.
	prev, prev2 byte
}

// pgMaxTag is the length of the longest dollar tag that the lexer knows. A longer "$name" is
// not a tag.
const pgMaxTag = 256

// open reports whether a string, a quoted name or a comment "/* */" is open.
func (l *pgLexer) open() bool { return l.quote != "" || l.comments > 0 }

// scan reads the bytes of a dump, with the line ends.
func (l *pgLexer) scan(p []byte) {
	for _, c := range p {
		l.next(c)
	}
}

func (l *pgLexer) next(c byte) {
	prev, prev2 := l.prev, l.prev2
	l.prev2, l.prev = prev, c
	if l.closed != "" {
		closed := l.closed
		l.closed = ""
		if c == closed[len(closed)-1] {
			l.quote = closed
			return
		}
	}
	if l.tag != "" {
		switch {
		case c == '$':
			l.quote, l.tag = l.tag+"$", ""
			return
		case pgNameByte(c) && (len(l.tag) > 1 || !isDigit(c)) && len(l.tag) < pgMaxTag:
			l.tag += string(c)
			return
		}
		// Not a tag: the byte has its usual meaning.
		l.tag = ""
	}
	switch {
	case l.line:
		l.line = c != '\n' && c != '\r'
	case l.comments > 0:
		switch {
		case prev == '/' && c == '*':
			l.comments++
			l.prev = 0
		case prev == '*' && c == '/':
			l.comments--
			l.prev = 0
		}
	case l.escape:
		l.escape = false
	case l.quote == "E'" && c == '\\':
		l.escape = true
	case l.quote == "'" || l.quote == "E'" || l.quote == `"`:
		if c == l.quote[len(l.quote)-1] {
			l.closed, l.quote = l.quote, ""
		}
	case l.quote != "":
		switch {
		case c == l.quote[l.matched]:
			l.matched++
		case c == '$':
			l.matched = 1
		default:
			l.matched = 0
		}
		if l.matched == len(l.quote) {
			l.quote, l.matched = "", 0
		}
	case c == '\'':
		l.quote = "'"
		if (prev == 'E' || prev == 'e') && !pgNameByte(prev2) {
			l.quote = "E'"
		}
	case c == '"':
		l.quote = `"`
	case prev == '-' && c == '-':
		l.line = true
	case prev == '/' && c == '*':
		l.comments = 1
		l.prev = 0
	case c == '$' && !pgNameByte(prev):
		// A tag is "$", a name or nothing, and "$". "$1" is a parameter. A "$" in a name, for
		// example "a$b$", starts no tag.
		l.tag = "$"
	}
}

// pgNameByte reports whether c can be in a name of PostgreSQL that has no quotes.
func pgNameByte(c byte) bool {
	return c == '_' || c == '$' || c >= 0x80 || isDigit(c) || (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z')
}

func isDigit(c byte) bool { return c >= '0' && c <= '9' }

// pgRestrictLine reports whether a line of a dump is a "\restrict" or "\unrestrict" command.
func pgRestrictLine(line []byte) bool {
	s := strings.TrimLeft(string(line), " \t")
	return strings.HasPrefix(s, `\restrict`) || strings.HasPrefix(s, `\unrestrict`)
}
