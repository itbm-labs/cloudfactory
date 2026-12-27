// Package appunpack unpacks one archive of an app pack in the directory of a website
// (docs/packs.md#the-archives).
//
// The agent starts this code as the Unix user of the website ("cf-agent app-unpack"), in a
// unit with the limits of the website, not as root and not as the worker of the agent. The
// worker checked the SHA-256 hash of the archive, and gives the archive on the standard input.
// Thus three limits apply, as for the file manager (package sitefiles):
//
//   - The kernel gives the process only the rights of the website user.
//   - Each path opens in an os.Root of the directory of the website. A symbolic link that goes
//     out of that directory gives an error. Thus a link of an earlier archive, or of the
//     customer, cannot send a file to a different place on the host.
//   - The program refuses the archive when a name or a link goes out of the directory of the
//     website, or when the archive has a device, a FIFO or a socket.
//
// The program counts the entries and the bytes itself, also on a server with no disk quotas.
// It writes the result as JSON on the standard output.
package appunpack

import (
	"archive/tar"
	"archive/zip"
	"bufio"
	"bytes"
	"compress/bzip2"
	"compress/gzip"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path"
	"strconv"
	"strings"
	"time"

	"golang.org/x/sys/unix"
)

// Command is the name of the command of the agent:
// "cf-agent app-unpack APP-DIR PATH STRIP MAX-BYTES MAX-ENTRIES TEMP-DIR".
const Command = "app-unpack"

// MaxStrip is the largest number of directories that the program removes from the start of
// each name (the rule appStrip).
const MaxStrip = 3

// maxLinkTarget is the longest target of a symbolic link.
const maxLinkTarget = 4095

// maxZipBytes is the largest zip archive that the program copies to TempDir. A zip archive
// needs random access, and the standard input has none.
const maxZipBytes = 1 << 30

// DiskReserve is the free disk space that the copy of a zip archive leaves on the file system
// of TempDir. The download of an archive by the worker leaves the same space.
const DiskReserve = 2 << 30

// diskCheckEvery is the number of bytes of the copy between two checks of the free space.
const diskCheckEvery = 64 << 20

// errDisk is the error of a copy that stops because the disk is almost full.
var errDisk = errors.New("the server has too little free disk space")

// freeBytes gives the free disk space of the file system of a directory for the website user.
// Tests replace it.
var freeBytes = func(dir string) (int64, error) {
	var st unix.Statfs_t
	if err := unix.Statfs(dir, &st); err != nil {
		return 0, err
	}
	return int64(st.Bavail) * int64(st.Bsize), nil
}

// Options are the arguments of the command.
type Options struct {
	// AppDir is the directory of the website on the host: /app in the containers.
	AppDir string
	// Path is the directory in AppDir for the files of the archive, for example "public". "."
	// is AppDir itself.
	Path string
	// Strip is the number of directories that the program removes from the start of each name.
	Strip int
	// MaxBytes and MaxEntries are what the archives of the app can still write: the limits of
	// the app minus what the earlier archives wrote.
	MaxBytes   int64
	MaxEntries int
	// TempDir is a directory of the website user outside AppDir, for a zip archive.
	TempDir string
}

// Args gives the arguments of the command for the options, after the name of the command.
func (o Options) Args() []string {
	return []string{o.AppDir, o.Path, strconv.Itoa(o.Strip), strconv.FormatInt(o.MaxBytes, 10), strconv.Itoa(o.MaxEntries), o.TempDir}
}

// Summary is the result of an unpack.
type Summary struct {
	// Entries is the number of files, directories and links in the archive. Bytes is the sum
	// of the sizes of the files that the program wrote.
	Entries int   `json:"entries"`
	Bytes   int64 `json:"bytes"`
}

// Args reads the arguments of the command.
func Args(args []string) (Options, error) {
	if len(args) != 6 {
		return Options{}, fmt.Errorf("usage: cf-agent %s APP-DIR PATH STRIP MAX-BYTES MAX-ENTRIES TEMP-DIR", Command)
	}
	o := Options{AppDir: args[0], Path: args[1], TempDir: args[5]}
	var err error
	if o.Strip, err = strconv.Atoi(args[2]); err != nil || o.Strip < 0 || o.Strip > MaxStrip {
		return Options{}, fmt.Errorf("strip %q is not 0 to %d", args[2], MaxStrip)
	}
	if o.MaxBytes, err = strconv.ParseInt(args[3], 10, 64); err != nil || o.MaxBytes < 0 {
		return Options{}, fmt.Errorf("the largest size %q is not a number of bytes", args[3])
	}
	if o.MaxEntries, err = strconv.Atoi(args[4]); err != nil || o.MaxEntries < 0 {
		return Options{}, fmt.Errorf("the largest number of entries %q is not a number", args[4])
	}
	if !path.IsAbs(o.AppDir) || !path.IsAbs(o.TempDir) || o.AppDir != path.Clean(o.AppDir) || o.TempDir != path.Clean(o.TempDir) {
		return Options{}, errors.New("the directories must be absolute and clean")
	}
	if o.TempDir == o.AppDir || strings.HasPrefix(o.TempDir, o.AppDir+"/") {
		return Options{}, errors.New("the temporary directory must be outside the directory of the website")
	}
	if _, err := cleanPath(o.Path); err != nil {
		return Options{}, err
	}
	return o, nil
}

// Main unpacks the archive on in, and writes the summary to out as JSON.
func Main(o Options, in io.Reader, out io.Writer) error {
	root, err := os.OpenRoot(o.AppDir)
	if err != nil {
		return err
	}
	defer root.Close()
	sum, err := Unpack(root, o, in)
	if err != nil {
		return err
	}
	return json.NewEncoder(out).Encode(sum)
}

// cleanPath checks the directory of an archive: "." or up to 8 parts with no "." and no "..".
func cleanPath(p string) ([]string, error) {
	if p == "." {
		return nil, nil
	}
	parts := strings.Split(p, "/")
	if p == "" || len(parts) > 8 || len(p) > 200 {
		return nil, fmt.Errorf("the directory %q of the archive is not valid", p)
	}
	for _, part := range parts {
		if part == "" || part == "." || part == ".." || strings.HasPrefix(part, ".") {
			return nil, fmt.Errorf("the directory %q of the archive is not valid", p)
		}
	}
	return parts, nil
}

// Unpack writes the entries of the archive on in to the directory o.Path of root.
func Unpack(root *os.Root, o Options, in io.Reader) (Summary, error) {
	parts, err := cleanPath(o.Path)
	if err != nil {
		return Summary{}, err
	}
	// The directory of the archive, and each directory above it, must be a directory and not
	// a link. The program makes the directories that do not exist.
	for i := range parts {
		dir := strings.Join(parts[:i+1], "/")
		fi, err := root.Lstat(dir)
		switch {
		case errors.Is(err, fs.ErrNotExist):
			if err := root.Mkdir(dir, 0o755); err != nil {
				return Summary{}, fmt.Errorf("make the directory /app/%s: %w", dir, err)
			}
		case err != nil:
			return Summary{}, fmt.Errorf("the directory /app/%s: %w", dir, err)
		case fi.Mode()&fs.ModeSymlink != 0:
			return Summary{}, fmt.Errorf("/app/%s is a symbolic link; the archive must go to a directory", dir)
		case !fi.IsDir():
			return Summary{}, fmt.Errorf("/app/%s is not a directory", dir)
		}
	}
	x := &unpacker{root: root, base: strings.Join(parts, "/"), strip: o.Strip, maxBytes: o.MaxBytes, maxEntries: o.MaxEntries, files: map[string]bool{}}
	br := bufio.NewReaderSize(in, 1<<16)
	head, _ := br.Peek(4)
	switch {
	case bytes.HasPrefix(head, []byte("PK\x03\x04")) || bytes.HasPrefix(head, []byte("PK\x05\x06")):
		err = x.zip(br, o.TempDir)
	case bytes.HasPrefix(head, []byte{0x1f, 0x8b}):
		gz, gerr := gzip.NewReader(br)
		if gerr != nil {
			return Summary{}, errors.New("the archive is not a valid gzip file")
		}
		defer gz.Close()
		err = x.tar(gz)
	case bytes.HasPrefix(head, []byte("BZh")):
		err = x.tar(bzip2.NewReader(br))
	default:
		err = x.tar(br)
	}
	return x.sum, err
}

// unpacker writes the entries of one archive.
type unpacker struct {
	root       *os.Root
	base       string
	strip      int
	maxBytes   int64
	maxEntries int
	sum        Summary
	// files are the regular files of this archive: the targets that a hard link can have.
	files map[string]bool
	n     int
}

// name gives the path in root of a name of the archive, or "" for an entry that the strip
// removes completely. It refuses an absolute name, a ".." part and a name with a NUL byte.
func (x *unpacker) name(raw string) (string, error) {
	if raw == "" || strings.ContainsRune(raw, 0) {
		return "", errors.New("the archive has an entry with no valid name")
	}
	if strings.HasPrefix(raw, "/") {
		return "", fmt.Errorf("the archive has the absolute name %q", printable(raw))
	}
	var parts []string
	for _, p := range strings.Split(raw, "/") {
		switch p {
		case "", ".":
			continue
		case "..":
			return "", fmt.Errorf("the archive has the name %q with \"..\"", printable(raw))
		}
		parts = append(parts, p)
	}
	if len(parts) <= x.strip {
		return "", nil
	}
	return path.Join(x.base, path.Join(parts[x.strip:]...)), nil
}

// count counts one entry of the archive.
func (x *unpacker) count() error {
	x.sum.Entries++
	if x.sum.Entries > x.maxEntries {
		return fmt.Errorf("the archives of the app have more than the limit of files, directories and links")
	}
	return nil
}

// within reports whether the target of a symbolic link at name stays in the directory of the
// website.
func within(name, target string) bool {
	joined := path.Join(path.Dir(name), target)
	return joined != ".." && !strings.HasPrefix(joined, "../")
}

// filePerm and dirPerm give the permissions of an entry: the permissions of the archive, at
// most 0755. The owner can always read and write.
func filePerm(mode int64) fs.FileMode { return fs.FileMode(mode)&0o755 | 0o600 }
func dirPerm(mode int64) fs.FileMode  { return fs.FileMode(mode)&0o755 | 0o700 }

// parent makes the directories above an entry.
func (x *unpacker) parent(name string) error {
	if dir := path.Dir(name); dir != "." {
		if err := x.root.MkdirAll(dir, 0o755); err != nil {
			return fmt.Errorf("make the directory /app/%s: %w", dir, err)
		}
	}
	return nil
}

// replaceable checks the path of a file or a link: it can replace a file or a link, but not a
// directory.
func (x *unpacker) replaceable(name string) error {
	fi, err := x.root.Lstat(name)
	if err == nil && fi.IsDir() {
		return fmt.Errorf("the archive has a file /app/%s where a directory is", name)
	}
	if err != nil && !errors.Is(err, fs.ErrNotExist) {
		return fmt.Errorf("/app/%s: %w", name, err)
	}
	return nil
}

// noLinkAbove refuses a symbolic link in a directory that is a link, or that is below a
// link. The check of the target of a link (within) uses the name in the archive. Below a
// link, the link is in a different directory, and the same target can go out of the
// directory of the website.
func (x *unpacker) noLinkAbove(name string) error {
	for dir := path.Dir(name); dir != "."; dir = path.Dir(dir) {
		fi, err := x.root.Lstat(dir)
		if err != nil {
			return fmt.Errorf("/app/%s: %w", dir, err)
		}
		if fi.Mode()&fs.ModeSymlink != 0 {
			return fmt.Errorf("the archive has the link /app/%s below the link /app/%s", name, dir)
		}
	}
	return nil
}

// temp gives a new temporary name in the directory of name.
func (x *unpacker) temp(name string) string {
	x.n++
	return path.Join(path.Dir(name), fmt.Sprintf(".cf-unpack-%d-%d", os.Getpid(), x.n))
}

// place gives the temporary entry tmp the name name. It replaces a file or a link.
func (x *unpacker) place(tmp, name string) error {
	if err := x.root.Rename(tmp, name); err != nil {
		_ = x.root.Remove(tmp)
		return fmt.Errorf("/app/%s: %w", name, err)
	}
	return nil
}

func (x *unpacker) directory(name string, mode int64) error {
	fi, err := x.root.Lstat(name)
	switch {
	case errors.Is(err, fs.ErrNotExist):
		if err := x.parent(name); err != nil {
			return err
		}
		if err := x.root.Mkdir(name, 0o700); err != nil {
			return fmt.Errorf("make the directory /app/%s: %w", name, err)
		}
	case err != nil:
		return fmt.Errorf("/app/%s: %w", name, err)
	case !fi.IsDir():
		return fmt.Errorf("the archive has a directory /app/%s where a file or a link is", name)
	}
	return x.root.Chmod(name, dirPerm(mode))
}

func (x *unpacker) file(name string, mode int64, modified time.Time, r io.Reader) error {
	if err := x.parent(name); err != nil {
		return err
	}
	if err := x.replaceable(name); err != nil {
		return err
	}
	tmp := x.temp(name)
	out, err := x.root.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return fmt.Errorf("/app/%s: %w", name, err)
	}
	n, err := io.Copy(out, &budget{r: r, left: x.maxBytes - x.sum.Bytes})
	x.sum.Bytes += n
	if err == nil {
		err = out.Chmod(filePerm(mode))
	}
	if cerr := out.Close(); err == nil {
		err = cerr
	}
	if err == nil && !modified.IsZero() {
		err = x.root.Chtimes(tmp, modified, modified)
	}
	if err != nil {
		_ = x.root.Remove(tmp)
		if errors.Is(err, errTooLarge) {
			return err
		}
		return fmt.Errorf("/app/%s: %w", name, err)
	}
	if err := x.place(tmp, name); err != nil {
		return err
	}
	x.files[name] = true
	return nil
}

// checkLinkChain follows any existing symlink chain at the resolved target of name -> target
// (up to 40 hops) to ensure a chain of relative links cannot escape the root directory.
func (x *unpacker) checkLinkChain(name, target string) error {
	cur := path.Join(path.Dir(name), target)
	for hop := 0; hop < 40; hop++ {
		if cur == ".." || strings.HasPrefix(cur, "../") || strings.HasPrefix(cur, "/") {
			return fmt.Errorf("the link /app/%s goes out of the directory of the website", name)
		}
		if cur == "." || cur == "" {
			return nil
		}
		parts := strings.Split(cur, "/")
		var prefix string
		followed := false
		for i, part := range parts {
			if prefix == "" {
				prefix = part
			} else {
				prefix = prefix + "/" + part
			}
			fi, err := x.root.Lstat(prefix)
			if err != nil {
				return nil
			}
			if fi.Mode()&fs.ModeSymlink != 0 {
				next, err := x.root.Readlink(prefix)
				if err != nil {
					return fmt.Errorf("the link /app/%s cannot be verified", name)
				}
				if strings.HasPrefix(next, "/") {
					return fmt.Errorf("the link /app/%s goes out of the directory of the website", name)
				}
				rem := strings.Join(parts[i+1:], "/")
				if rem != "" {
					cur = path.Join(path.Dir(prefix), next, rem)
				} else {
					cur = path.Join(path.Dir(prefix), next)
				}
				followed = true
				break
			}
		}
		if !followed {
			return nil
		}
	}
	return fmt.Errorf("the link /app/%s has too many levels of symbolic links", name)
}

func (x *unpacker) symlink(name, target string) error {
	if target == "" || len(target) > maxLinkTarget || strings.ContainsRune(target, 0) {
		return fmt.Errorf("the link /app/%s has no valid target", name)
	}
	if strings.HasPrefix(target, "/") {
		return fmt.Errorf("the link /app/%s has the absolute target %q", name, printable(target))
	}
	if !within(name, target) {
		return fmt.Errorf("the link /app/%s goes out of the directory of the website", name)
	}
	if err := x.parent(name); err != nil {
		return err
	}
	if err := x.noLinkAbove(name); err != nil {
		return err
	}
	if err := x.checkLinkChain(name, target); err != nil {
		return err
	}
	if err := x.replaceable(name); err != nil {
		return err
	}
	tmp := x.temp(name)
	if err := x.root.Symlink(target, tmp); err != nil {
		return fmt.Errorf("/app/%s: %w", name, err)
	}
	if err := x.place(tmp, name); err != nil {
		return err
	}
	delete(x.files, name)
	return nil
}

// hardlink makes a hard link to a regular file that this archive has before it.
func (x *unpacker) hardlink(name, raw string) error {
	old, err := x.name(raw)
	if err != nil {
		return err
	}
	if old == "" || !x.files[old] {
		return fmt.Errorf("the hard link /app/%s does not point to an earlier file of the archive", name)
	}
	if err := x.parent(name); err != nil {
		return err
	}
	if err := x.replaceable(name); err != nil {
		return err
	}
	tmp := x.temp(name)
	if err := x.root.Link(old, tmp); err != nil {
		return fmt.Errorf("/app/%s: %w", name, err)
	}
	if err := x.place(tmp, name); err != nil {
		return err
	}
	// A rename between two names of the same file changes nothing.
	_ = x.root.Remove(tmp)
	x.files[name] = true
	return nil
}

func (x *unpacker) tar(r io.Reader) error {
	tr := tar.NewReader(r)
	first := true
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			if first {
				return errors.New("the archive is empty")
			}
			return nil
		}
		if err != nil && !errors.Is(err, tar.ErrInsecurePath) {
			if first {
				return errors.New("the archive is not a tar file (plain, gzip or bzip2) or a zip file")
			}
			return fmt.Errorf("the archive is damaged: %s", printable(err.Error()))
		}
		first = false
		if h.Typeflag == tar.TypeXGlobalHeader {
			continue
		}
		if err := x.count(); err != nil {
			return err
		}
		name, err := x.name(h.Name)
		if err != nil {
			return err
		}
		switch h.Typeflag {
		case tar.TypeDir:
			if name != "" {
				err = x.directory(name, h.Mode)
			}
		case tar.TypeReg, tar.TypeGNUSparse:
			if name == "" {
				return fmt.Errorf("the name %q is empty after the strip", printable(h.Name))
			}
			err = x.file(name, h.Mode, h.ModTime, tr)
		case tar.TypeSymlink:
			if name == "" {
				return fmt.Errorf("the name %q is empty after the strip", printable(h.Name))
			}
			err = x.symlink(name, h.Linkname)
		case tar.TypeLink:
			if name == "" {
				return fmt.Errorf("the name %q is empty after the strip", printable(h.Name))
			}
			err = x.hardlink(name, h.Linkname)
		default:
			return fmt.Errorf("the archive has %q, which is not a file, a directory or a link", printable(h.Name))
		}
		if err != nil {
			return err
		}
	}
}

func (x *unpacker) zip(r io.Reader, tempDir string) error {
	if err := os.MkdirAll(tempDir, 0o700); err != nil {
		return err
	}
	f, err := os.CreateTemp(tempDir, "archive-*.zip")
	if err != nil {
		return err
	}
	defer os.Remove(f.Name())
	defer f.Close()
	size, err := io.Copy(&spaceWriter{w: f, dir: tempDir}, io.LimitReader(r, maxZipBytes+1))
	if err != nil {
		return err
	}
	if size > maxZipBytes {
		return errors.New("the zip archive is larger than the limit")
	}
	zr, err := zip.NewReader(f, size)
	if err != nil && !errors.Is(err, zip.ErrInsecurePath) {
		return errors.New("the archive is not a valid zip file")
	}
	if len(zr.File) == 0 {
		return errors.New("the archive is empty")
	}
	for _, zf := range zr.File {
		if err := x.count(); err != nil {
			return err
		}
		if zf.Flags&0x1 != 0 {
			return errors.New("the zip archive has a password")
		}
		// Some programs on Windows write "\" between the parts of a name.
		raw := strings.ReplaceAll(zf.Name, `\`, "/")
		name, err := x.name(raw)
		if err != nil {
			return err
		}
		mode := zf.Mode()
		switch {
		case mode.IsDir() || strings.HasSuffix(raw, "/"):
			if name != "" {
				err = x.directory(name, int64(mode.Perm()))
			}
		case name == "":
			return fmt.Errorf("the name %q is empty after the strip", printable(zf.Name))
		case mode&fs.ModeSymlink != 0:
			var target []byte
			target, err = readZip(zf, maxLinkTarget+1)
			if err == nil {
				err = x.symlink(name, string(target))
			}
		case mode.IsRegular():
			var rc io.ReadCloser
			if rc, err = zf.Open(); err != nil {
				return fmt.Errorf("the archive is damaged: %s", printable(err.Error()))
			}
			err = x.file(name, int64(mode.Perm()), zf.Modified, rc)
			rc.Close()
		default:
			return fmt.Errorf("the archive has %q, which is not a file, a directory or a link", printable(zf.Name))
		}
		if err != nil {
			return err
		}
	}
	return nil
}

// readZip reads a small entry, for example the target of a link.
func readZip(f *zip.File, limit int64) ([]byte, error) {
	rc, err := f.Open()
	if err != nil {
		return nil, fmt.Errorf("the archive is damaged: %s", printable(err.Error()))
	}
	defer rc.Close()
	return io.ReadAll(io.LimitReader(rc, limit))
}

// spaceWriter writes the copy of an archive. It stops when the file system of dir has less
// free space than DiskReserve. It checks at the start and after each diskCheckEvery bytes.
type spaceWriter struct {
	w   io.Writer
	dir string
	// n is the number of bytes that the copy wrote, and next is the number of the next check.
	n, next int64
}

func (s *spaceWriter) Write(p []byte) (int, error) {
	if s.n >= s.next {
		s.next = s.n + diskCheckEvery
		if free, err := freeBytes(s.dir); err == nil && free < DiskReserve {
			return 0, errDisk
		}
	}
	n, err := s.w.Write(p)
	s.n += int64(n)
	return n, err
}

// errTooLarge is the error of archives that have more bytes than the limit.
var errTooLarge = errors.New("the archives of the app have more bytes than the limit")

// budget is a reader that stops after a number of bytes.
type budget struct {
	r    io.Reader
	left int64
}

func (b *budget) Read(p []byte) (int, error) {
	if b.left <= 0 {
		// One more byte tells a file that is too large from a file that ends at the limit.
		// No other read follows: a byte after the limit is never written.
		var one [1]byte
		n, err := b.r.Read(one[:])
		if n > 0 {
			return 0, errTooLarge
		}
		return 0, err
	}
	if int64(len(p)) > b.left {
		p = p[:b.left]
	}
	n, err := b.r.Read(p)
	b.left -= int64(n)
	return n, err
}

// printable gives a name for a message: at most 200 bytes, with no control characters.
func printable(s string) string {
	s = strings.Map(func(r rune) rune {
		if r < 0x20 || r == 0x7f {
			return '?'
		}
		return r
	}, s)
	if len(s) > 200 {
		s = strings.ToValidUTF8(s[:200], "") + "…"
	}
	return s
}
