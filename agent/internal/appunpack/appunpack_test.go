package appunpack

import (
	"archive/tar"
	"archive/zip"
	"bytes"
	"compress/gzip"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// entry is one entry of an archive of a test.
type entry struct {
	name string
	typ  byte
	body string
	mode int64
	// link is the target of a symbolic link or of a hard link.
	link string
}

func file(name, body string) entry {
	return entry{name: name, typ: tar.TypeReg, body: body, mode: 0o644}
}
func dir(name string) entry { return entry{name: name, typ: tar.TypeDir, mode: 0o755} }
func symlink(name, target string) entry {
	return entry{name: name, typ: tar.TypeSymlink, link: target, mode: 0o777}
}
func hardlink(name, target string) entry { return entry{name: name, typ: tar.TypeLink, link: target} }

// tarOf gives a plain tar archive with the entries.
func tarOf(t *testing.T, entries ...entry) []byte {
	t.Helper()
	var b bytes.Buffer
	tw := tar.NewWriter(&b)
	for _, e := range entries {
		h := &tar.Header{Name: e.name, Typeflag: e.typ, Mode: e.mode, Linkname: e.link, Size: int64(len(e.body)), Format: tar.FormatPAX}
		if e.typ != tar.TypeReg {
			h.Size = 0
		}
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
		if e.typ == tar.TypeReg {
			if _, err := tw.Write([]byte(e.body)); err != nil {
				t.Fatal(err)
			}
		}
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	return b.Bytes()
}

func gzipOf(t *testing.T, b []byte) []byte {
	t.Helper()
	var out bytes.Buffer
	zw := gzip.NewWriter(&out)
	if _, err := zw.Write(b); err != nil {
		t.Fatal(err)
	}
	if err := zw.Close(); err != nil {
		t.Fatal(err)
	}
	return out.Bytes()
}

// zipOf gives a zip archive with the entries. A symbolic link has its target as its content.
func zipOf(t *testing.T, entries ...entry) []byte {
	t.Helper()
	var b bytes.Buffer
	zw := zip.NewWriter(&b)
	for _, e := range entries {
		h := &zip.FileHeader{Name: e.name, Method: zip.Deflate}
		body := e.body
		switch e.typ {
		case tar.TypeDir:
			h.SetMode(fs.ModeDir | fs.FileMode(e.mode))
		case tar.TypeSymlink:
			h.SetMode(fs.ModeSymlink | 0o777)
			body = e.link
		default:
			h.SetMode(fs.FileMode(e.mode))
		}
		w, err := zw.CreateHeader(h)
		if err != nil {
			t.Fatal(err)
		}
		if _, err := w.Write([]byte(body)); err != nil {
			t.Fatal(err)
		}
	}
	if err := zw.Close(); err != nil {
		t.Fatal(err)
	}
	return b.Bytes()
}

// bzip2Tar is a tar archive with bzip2 (the "tar" and "bzip2" programs made it). It has the
// directory "app" and the file "app/index.php" with the text "hello".
const bzip2Tar = "QlpoOTFBWSZTWaMxbhAAAJL7hMmAAEhAAf+ACARmZd5AAACACCAAlISkjanqnoIaYZTQep6agkpA0AAAGQHnzqLqoyNIBzUJIvtY2cHkxVFANEIYJiOcjN4hAcARkwhjspJxgKPVLSIpBJWmC7MdC+9nIRruUn9fpxOlHcB7CDE6B5PxUYKlTLESD8XckU4UJCjMW4QA"

// site is the directory of a website of a test: app is the directory of the website.
type site struct {
	t   *testing.T
	app string
	tmp string
}

func newSite(t *testing.T) *site {
	dir := t.TempDir()
	s := &site{t: t, app: filepath.Join(dir, "app"), tmp: filepath.Join(dir, "home", ".cf-app", "unpack")}
	if err := os.Mkdir(s.app, 0o750); err != nil {
		t.Fatal(err)
	}
	return s
}

// unpack unpacks an archive in the directory of the website with the options of the test.
func (s *site) unpack(archive []byte, change ...func(o *Options)) (Summary, error) {
	s.t.Helper()
	o := Options{AppDir: s.app, Path: ".", MaxBytes: 1 << 20, MaxEntries: 100, TempDir: s.tmp}
	for _, c := range change {
		c(&o)
	}
	root, err := os.OpenRoot(s.app)
	if err != nil {
		s.t.Fatal(err)
	}
	defer root.Close()
	return Unpack(root, o, bytes.NewReader(archive))
}

func (s *site) read(name string) string {
	s.t.Helper()
	b, err := os.ReadFile(filepath.Join(s.app, name))
	if err != nil {
		s.t.Fatal(err)
	}
	return string(b)
}

func (s *site) mode(name string) fs.FileMode {
	s.t.Helper()
	fi, err := os.Lstat(filepath.Join(s.app, name))
	if err != nil {
		s.t.Fatal(err)
	}
	return fi.Mode()
}

func (s *site) exists(name string) bool {
	_, err := os.Lstat(filepath.Join(s.app, name))
	return err == nil
}

func refused(t *testing.T, err error, want string) {
	t.Helper()
	if err == nil || !strings.Contains(err.Error(), want) {
		t.Fatalf("err = %v, want an error with %q", err, want)
	}
}

func TestStripRemovesTheFirstDirectoriesAndPathIsTheDirectory(t *testing.T) {
	s := newSite(t)
	sum, err := s.unpack(tarOf(t, dir("joomla-6.2.1/"), file("joomla-6.2.1/index.php", "<?php echo 1;"), dir("joomla-6.2.1/lib/"), file("joomla-6.2.1/lib/a.php", "abc")),
		func(o *Options) { o.Path, o.Strip = "public", 1 })
	if err != nil {
		t.Fatal(err)
	}
	if got := s.read("public/index.php"); got != "<?php echo 1;" {
		t.Errorf("index.php = %q", got)
	}
	if got := s.read("public/lib/a.php"); got != "abc" {
		t.Errorf("a.php = %q", got)
	}
	if s.exists("public/joomla-6.2.1") || s.exists("joomla-6.2.1") {
		t.Error("the strip kept the first directory")
	}
	if sum != (Summary{Entries: 4, Bytes: 16}) {
		t.Errorf("summary = %+v", sum)
	}
}

func TestAFileThatIsEmptyAfterTheStripIsRefused(t *testing.T) {
	s := newSite(t)
	_, err := s.unpack(tarOf(t, file("README", "x")), func(o *Options) { o.Strip = 1 })
	refused(t, err, "empty after the strip")
}

func TestAnAbsoluteNameIsRefused(t *testing.T) {
	s := newSite(t)
	_, err := s.unpack(tarOf(t, file("/etc/cron.d/x", "x")))
	refused(t, err, "absolute name")
}

func TestANameWithDotDotIsRefused(t *testing.T) {
	s := newSite(t)
	_, err := s.unpack(tarOf(t, file("a/../../x", "x")))
	refused(t, err, `".."`)
	if _, err := os.Lstat(filepath.Join(filepath.Dir(s.app), "x")); err == nil {
		t.Error("the file is outside the directory of the website")
	}
}

func TestALinkOutOfTheDirectoryIsRefused(t *testing.T) {
	s := newSite(t)
	// From /app/public/a, "../.." is /app.
	if _, err := s.unpack(tarOf(t, dir("a/"), symlink("a/l", "../../etc")), func(o *Options) { o.Path = "public" }); err != nil {
		t.Fatal(err)
	}
	_, err := s.unpack(tarOf(t, dir("a/"), symlink("a/m", "../../../etc")), func(o *Options) { o.Path = "public" })
	refused(t, err, "goes out of the directory of the website")
	if s.exists("public/a/m") {
		t.Error("the link is there")
	}
}

func TestAnAbsoluteLinkIsRefused(t *testing.T) {
	s := newSite(t)
	_, err := s.unpack(tarOf(t, symlink("l", "/etc/passwd")))
	refused(t, err, "absolute target")
}

func TestALinkInTheDirectoryIsKept(t *testing.T) {
	s := newSite(t)
	if _, err := s.unpack(tarOf(t, file("lib/a.php", "a"), symlink("public/a.php", "../lib/a.php"))); err != nil {
		t.Fatal(err)
	}
	target, err := os.Readlink(filepath.Join(s.app, "public/a.php"))
	if err != nil || target != "../lib/a.php" {
		t.Errorf("target = %q, %v", target, err)
	}
}

// Below a link, the name in the archive is not the place of a new link. A link "a/b" to ".."
// puts "a/b/l" at the top of the directory, where "../x" goes out of it.
func TestALinkBelowALinkIsRefused(t *testing.T) {
	s := newSite(t)
	_, err := s.unpack(tarOf(t, dir("a/"), symlink("a/b", ".."), symlink("a/b/l", "../x")))
	refused(t, err, "below the link /app/a/b")
	if s.exists("l") {
		t.Error("the link is there")
	}
}

func TestAHardLinkToAnEarlierFileOfTheArchive(t *testing.T) {
	s := newSite(t)
	sum, err := s.unpack(tarOf(t, dir("x/"), file("x/a.txt", "text"), hardlink("x/b.txt", "x/a.txt")), func(o *Options) { o.Strip = 1 })
	if err != nil {
		t.Fatal(err)
	}
	a, _ := os.Stat(filepath.Join(s.app, "a.txt"))
	b, _ := os.Stat(filepath.Join(s.app, "b.txt"))
	if a == nil || b == nil || !os.SameFile(a, b) {
		t.Error("b.txt is not a hard link of a.txt")
	}
	if sum.Bytes != 4 {
		t.Errorf("bytes = %d; a hard link writes no bytes", sum.Bytes)
	}
}

func TestAHardLinkToAnUnknownFileIsRefused(t *testing.T) {
	s := newSite(t)
	_, err := s.unpack(tarOf(t, hardlink("b", "missing")))
	refused(t, err, "does not point to an earlier file of the archive")
	// A file of an earlier archive is not a file of this archive.
	if err := os.WriteFile(filepath.Join(s.app, "old.txt"), []byte("old"), 0o644); err != nil {
		t.Fatal(err)
	}
	_, err = s.unpack(tarOf(t, hardlink("b", "old.txt")))
	refused(t, err, "does not point to an earlier file of the archive")
	_, err = s.unpack(tarOf(t, hardlink("b", "/etc/passwd")))
	refused(t, err, "absolute name")
}

func TestDevicesFIFOsAndSocketsAreRefused(t *testing.T) {
	for _, typ := range []byte{tar.TypeChar, tar.TypeBlock, tar.TypeFifo} {
		s := newSite(t)
		_, err := s.unpack(tarOf(t, entry{name: "dev", typ: typ, mode: 0o666}))
		refused(t, err, "not a file, a directory or a link")
		if s.exists("dev") {
			t.Errorf("type %c: the entry is there", typ)
		}
	}
	s := newSite(t)
	var b bytes.Buffer
	zw := zip.NewWriter(&b)
	h := &zip.FileHeader{Name: "sock"}
	h.SetMode(fs.ModeSocket | 0o666)
	if _, err := zw.CreateHeader(h); err != nil {
		t.Fatal(err)
	}
	zw.Close()
	_, err := s.unpack(b.Bytes())
	refused(t, err, "not a file, a directory or a link")
}

func TestThePermissionsAreAtMost0755(t *testing.T) {
	s := newSite(t)
	_, err := s.unpack(tarOf(t,
		entry{name: "open/", typ: tar.TypeDir, mode: 0o1777},
		entry{name: "open/all.sh", typ: tar.TypeReg, mode: 0o777, body: "x"},
		entry{name: "open/setuid", typ: tar.TypeReg, mode: 0o6755, body: "x"},
		entry{name: "open/private", typ: tar.TypeReg, mode: 0o640, body: "x"},
	))
	if err != nil {
		t.Fatal(err)
	}
	for name, want := range map[string]fs.FileMode{"open": fs.ModeDir | 0o755, "open/all.sh": 0o755, "open/setuid": 0o755, "open/private": 0o640} {
		if got := s.mode(name); got != want {
			t.Errorf("%s: mode %v, want %v", name, got, want)
		}
	}
}

func TestAFileWhereADirectoryIsIsRefused(t *testing.T) {
	s := newSite(t)
	_, err := s.unpack(tarOf(t, file("a/b.txt", "x"), file("a", "x")))
	refused(t, err, "where a directory is")
	s = newSite(t)
	_, err = s.unpack(tarOf(t, file("a", "x"), dir("a/")))
	refused(t, err, "where a file or a link is")
}

// A file of an archive replaces a file or a link of an earlier archive.
func TestAFileReplacesALinkOfAnEarlierArchive(t *testing.T) {
	s := newSite(t)
	if _, err := s.unpack(tarOf(t, file("b", "b"), symlink("a", "b"))); err != nil {
		t.Fatal(err)
	}
	if _, err := s.unpack(tarOf(t, file("a", "new"), file("b", "new b"))); err != nil {
		t.Fatal(err)
	}
	if s.mode("a")&fs.ModeSymlink != 0 || s.read("a") != "new" || s.read("b") != "new b" {
		t.Errorf("a: mode %v, %q; b: %q", s.mode("a"), s.read("a"), s.read("b"))
	}
}

func TestAPathThatIsALinkIsRefused(t *testing.T) {
	s := newSite(t)
	if err := os.Mkdir(filepath.Join(s.app, "elsewhere"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink("elsewhere", filepath.Join(s.app, "public")); err != nil {
		t.Fatal(err)
	}
	archive := tarOf(t, file("index.php", "x"))
	_, err := s.unpack(archive, func(o *Options) { o.Path = "public" })
	refused(t, err, "/app/public is a symbolic link")
	_, err = s.unpack(archive, func(o *Options) { o.Path = "public/web" })
	refused(t, err, "/app/public is a symbolic link")
	if err := os.WriteFile(filepath.Join(s.app, "web"), []byte("x"), 0o644); err != nil {
		t.Fatal(err)
	}
	_, err = s.unpack(archive, func(o *Options) { o.Path = "web/htdocs" })
	refused(t, err, "/app/web is not a directory")
	if s.exists("elsewhere/index.php") {
		t.Error("the file went through the link")
	}
}

func TestTheLimitOfBytes(t *testing.T) {
	archive := tarOf(t, file("a", strings.Repeat("x", 60)), file("b", strings.Repeat("y", 40)))
	s := newSite(t)
	if sum, err := s.unpack(archive, func(o *Options) { o.MaxBytes = 100 }); err != nil || sum.Bytes != 100 {
		t.Fatalf("at the limit: %+v, %v", sum, err)
	}
	s = newSite(t)
	_, err := s.unpack(archive, func(o *Options) { o.MaxBytes = 99 })
	if !errors.Is(err, errTooLarge) {
		t.Fatalf("err = %v", err)
	}
	if s.exists("b") {
		t.Error("the file over the limit is there")
	}
}

func TestTheLimitOfEntries(t *testing.T) {
	archive := tarOf(t, dir("d/"), file("d/a", "a"), symlink("d/l", "a"))
	s := newSite(t)
	if _, err := s.unpack(archive, func(o *Options) { o.MaxEntries = 3 }); err != nil {
		t.Fatal(err)
	}
	s = newSite(t)
	_, err := s.unpack(archive, func(o *Options) { o.MaxEntries = 2 })
	refused(t, err, "more than the limit of files, directories and links")
}

func TestTheFormats(t *testing.T) {
	plain := tarOf(t, dir("app/"), file("app/index.php", "hello"))
	bz, err := base64.StdEncoding.DecodeString(bzip2Tar)
	if err != nil {
		t.Fatal(err)
	}
	for name, archive := range map[string][]byte{
		"tar":   plain,
		"gzip":  gzipOf(t, plain),
		"bzip2": bz,
		"zip":   zipOf(t, dir("app/"), file("app/index.php", "hello")),
	} {
		s := newSite(t)
		sum, err := s.unpack(archive, func(o *Options) { o.Strip = 1 })
		if err != nil {
			t.Errorf("%s: %v", name, err)
			continue
		}
		if got := s.read("index.php"); got != "hello" || sum != (Summary{Entries: 2, Bytes: 5}) {
			t.Errorf("%s: index.php = %q, summary %+v", name, got, sum)
		}
	}
}

func TestAZipArchiveHasTheSameRules(t *testing.T) {
	s := newSite(t)
	if _, err := s.unpack(zipOf(t, file("lib/a.php", "a"), symlink("a.php", "lib/a.php"))); err != nil {
		t.Fatal(err)
	}
	if target, _ := os.Readlink(filepath.Join(s.app, "a.php")); target != "lib/a.php" {
		t.Errorf("target = %q", target)
	}
	if entries, err := os.ReadDir(s.tmp); err != nil || len(entries) != 0 {
		t.Errorf("the copy of the zip archive stays: %v, %v", entries, err)
	}
	_, err := s.unpack(zipOf(t, file("../x", "x")))
	refused(t, err, `".."`)
	_, err = s.unpack(zipOf(t, symlink("l", "../../etc")))
	refused(t, err, "goes out of the directory of the website")
}

// The copy of a zip archive leaves DiskReserve free on the file system of TempDir. The program
// checks the free space at the start of the copy and after each 64 MiB.
func TestTheCopyOfAZipArchiveLeavesFreeDiskSpace(t *testing.T) {
	defer func(old func(string) (int64, error)) { freeBytes = old }(freeBytes)
	var dirs []string
	free := int64(DiskReserve - 1)
	freeBytes = func(dir string) (int64, error) {
		dirs = append(dirs, dir)
		return free, nil
	}
	s := newSite(t)
	_, err := s.unpack(zipOf(t, file("index.php", "hello")))
	refused(t, err, "the server has too little free disk space")
	if len(dirs) != 1 || dirs[0] != s.tmp {
		t.Errorf("the program checked %q", dirs)
	}
	if entries, err := os.ReadDir(s.tmp); err != nil || len(entries) != 0 {
		t.Errorf("the copy of the zip archive stays: %v, %v", entries, err)
	}
	free = DiskReserve
	if _, err := s.unpack(zipOf(t, file("index.php", "hello"))); err != nil || s.read("index.php") != "hello" {
		t.Fatalf("err = %v", err)
	}

	// 160 MiB in parts of 32 MiB: checks at 0, 64 and 128 MiB.
	dirs = nil
	w := &spaceWriter{w: io.Discard, dir: s.tmp}
	part := make([]byte, 32<<20)
	for range 5 {
		if _, err := w.Write(part); err != nil {
			t.Fatal(err)
		}
	}
	if len(dirs) != 3 {
		t.Errorf("%d checks, want 3", len(dirs))
	}
}

func TestAnArchiveOfNoKnownFormatIsRefused(t *testing.T) {
	s := newSite(t)
	_, err := s.unpack([]byte("this is not an archive, only some text that is long enough for a tar block"))
	refused(t, err, "is not a tar file")
	_, err = s.unpack(nil)
	refused(t, err, "empty")
}

func TestArgsChecksTheOptions(t *testing.T) {
	o, err := Args([]string{"/srv/sites/u/app", "public", "1", "100", "10", "/home/u/.cf-app/unpack"})
	if err != nil {
		t.Fatal(err)
	}
	if want := (Options{AppDir: "/srv/sites/u/app", Path: "public", Strip: 1, MaxBytes: 100, MaxEntries: 10, TempDir: "/home/u/.cf-app/unpack"}); o != want {
		t.Errorf("options = %+v", o)
	}
	if got, _ := Args(o.Args()); got != o {
		t.Errorf("Args(o.Args()) = %+v", got)
	}
	for _, bad := range [][]string{
		{"/srv/sites/u/app", "public", "4", "100", "10", "/tmp/x"},
		{"/srv/sites/u/app", "public", "1", "-1", "10", "/tmp/x"},
		{"/srv/sites/u/app", "public", "1", "100", "x", "/tmp/x"},
		{"/srv/sites/u/app", "../public", "1", "100", "10", "/tmp/x"},
		{"/srv/sites/u/app", ".hidden", "1", "100", "10", "/tmp/x"},
		{"/srv/sites/u/app", "public", "1", "100", "10", "/srv/sites/u/app/tmp"},
		{"relative/app", "public", "1", "100", "10", "/tmp/x"},
		{"/srv/sites/u/app", "public", "1", "100", "10"},
	} {
		if _, err := Args(bad); err == nil {
			t.Errorf("%v was accepted", bad)
		}
	}
}

func TestMainWritesTheSummary(t *testing.T) {
	s := newSite(t)
	var out bytes.Buffer
	o := Options{AppDir: s.app, Path: ".", MaxBytes: 100, MaxEntries: 10, TempDir: s.tmp}
	if err := Main(o, bytes.NewReader(tarOf(t, file("a", "abc"))), &out); err != nil {
		t.Fatal(err)
	}
	var sum Summary
	if err := json.Unmarshal(out.Bytes(), &sum); err != nil || sum != (Summary{Entries: 1, Bytes: 3}) {
		t.Errorf("output %q: %+v, %v", out.String(), sum, err)
	}
}
