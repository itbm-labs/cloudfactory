// Package sitefiles does the file work of the file manager of the panel in the directory of
// one website.
//
// The agent starts this code as the Unix user of the website ("cf-agent site-files"), not as
// root and not as the worker of the agent. Thus two limits apply to each request:
//
//   - The kernel gives the process only the rights of the website user.
//   - Each path opens in an os.Root of the directory of the website. A path with ".." or a
//     symbolic link that goes out of that directory gives an error.
//
// A request is one JSON value on the standard input. The answer is one JSON value on the
// standard output.
//
// The archives (archive.go) and the changes of permissions (mode.go) obey the same limits.
package sitefiles

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"os/signal"
	"path"
	"sort"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"

	"golang.org/x/sys/unix"
)

// The operations of a request.
const (
	OpList   = "list"
	OpRead   = "read"
	OpWrite  = "write"
	OpMkdir  = "mkdir"
	OpMove   = "move"
	OpDelete = "delete"
	// OpChmod changes the permission bits of a file or a directory (mode.go).
	OpChmod = "chmod"
	// OpArchive makes an archive of files and directories (archive.go).
	OpArchive = "archive"
	// OpExtract extracts the files of an archive into a directory (archive.go).
	OpExtract = "extract"
)

// The codes of an error. The agent gives each code its own status to the panel.
const (
	CodeNotFound = "not_found"
	CodeExists   = "exists"
	CodeInvalid  = "invalid"
	CodeTooLarge = "too_large"
	CodeDenied   = "denied"
	CodeFull     = "full"
	CodeFailed   = "failed"
)

// Limits of one request.
const (
	// MaxEntries is the largest number of entries in the list of a directory.
	MaxEntries = 2000
	// MaxRead is the largest file that the file manager reads. Larger files are for SFTP.
	MaxRead = 2 << 20
	// MaxWrite is the largest file that the file manager writes.
	MaxWrite = 5 << 20
)

// Request is one operation on a path. Path, To and Paths start with "/", which is the
// directory of the website.
type Request struct {
	Op   string `json:"op"`
	Path string `json:"path"`
	// To is the new path of a move.
	To string `json:"to,omitempty"`
	// Content is the content of a file to write.
	Content []byte `json:"content,omitempty"`
	// CreateOnly makes a write fail when the file exists.
	CreateOnly bool `json:"createOnly,omitempty"`
	// Paths are the files and the directories for a new archive. Path is then the path of the
	// archive.
	Paths []string `json:"paths,omitempty"`
	// Overwrite lets an extract replace the files that exist. To is then the directory for
	// the files of the archive.
	Overwrite bool `json:"overwrite,omitempty"`
	// Mode is the permission bits of a change of mode, as an octal number, for example "0644".
	Mode string `json:"mode,omitempty"`
	// Recursive also changes each file and each directory in a directory. Mode is then the
	// mode of each directory, and FileMode is the mode of each file.
	Recursive bool   `json:"recursive,omitempty"`
	FileMode  string `json:"fileMode,omitempty"`
}

// Entry is one file or directory.
type Entry struct {
	Name string `json:"name"`
	// Type is "file", "directory", "link" or "other".
	Type      string    `json:"type"`
	SizeBytes int64     `json:"sizeBytes"`
	Modified  time.Time `json:"modified"`
	// Mode has the permission bits, for example 0640.
	Mode uint32 `json:"mode"`
	// Target is the target of a symbolic link.
	Target string `json:"target,omitempty"`
}

// Response is the answer to a request.
type Response struct {
	Entries   []Entry `json:"entries,omitempty"`
	Truncated bool    `json:"truncated,omitempty"`
	Entry     *Entry  `json:"entry,omitempty"`
	Content   []byte  `json:"content,omitempty"`
	// Changed is the number of files and directories that a change of mode changed.
	Changed int `json:"changed,omitempty"`
	// Summary is the result of an archive operation.
	Summary *Summary `json:"summary,omitempty"`
	// Code and Error are set when the operation failed.
	Code  string `json:"code,omitempty"`
	Error string `json:"error,omitempty"`
}

// Error is an error with a code.
type Error struct {
	Code string
	Text string
}

func (e *Error) Error() string { return e.Text }

func fail(code, format string, args ...any) *Error {
	return &Error{Code: code, Text: fmt.Sprintf(format, args...)}
}

// CheckPath checks a path of a request: it starts with "/", and it has no empty part, no "."
// part, no ".." part, no control character and no "/" at the end. The rule "filePath" of
// schema/input-rules.json is the same rule.
func CheckPath(p string) error {
	if p == "/" {
		return nil
	}
	if len(p) > 1024 || !strings.HasPrefix(p, "/") || strings.HasSuffix(p, "/") {
		return fail(CodeInvalid, "the path is not valid")
	}
	for _, part := range strings.Split(p[1:], "/") {
		if part == "" || part == "." || part == ".." {
			return fail(CodeInvalid, "the path is not valid")
		}
		for _, c := range part {
			if c < 0x20 || c == 0x7f {
				return fail(CodeInvalid, "the path is not valid")
			}
		}
	}
	return nil
}

// local gives the path for os.Root: "." for "/", and "a/b" for "/a/b".
func local(p string) string {
	if p == "/" {
		return "."
	}
	return p[1:]
}

// Main reads one request from in, does it in the directory dir and writes the answer to out.
// It gives an error only when it cannot write the answer.
func Main(dir string, in io.Reader, out io.Writer) error {
	var req Request
	resp := Response{}
	if err := json.NewDecoder(io.LimitReader(in, 2*MaxWrite+1<<16)).Decode(&req); err != nil {
		resp.Code, resp.Error = CodeInvalid, "the request is not valid"
	} else if r, err := Do(dir, req); err != nil {
		resp.Code, resp.Error = codeOf(err), message(err)
	} else {
		resp = r
	}
	return json.NewEncoder(out).Encode(resp)
}

// codeOf gives the code of an error of the file system.
func codeOf(err error) string {
	var e *Error
	switch {
	case errors.As(err, &e):
		return e.Code
	case errors.Is(err, fs.ErrNotExist):
		return CodeNotFound
	case errors.Is(err, fs.ErrExist), errors.Is(err, syscall.ENOTEMPTY):
		return CodeExists
	case errors.Is(err, fs.ErrPermission):
		return CodeDenied
	case errors.Is(err, syscall.EDQUOT), errors.Is(err, syscall.ENOSPC):
		return CodeFull
	case errors.Is(err, syscall.ENOTDIR), errors.Is(err, syscall.EISDIR), errors.Is(err, syscall.ELOOP), errors.Is(err, syscall.EXDEV):
		return CodeInvalid
	}
	// os.Root gives an error with no type for a path that goes out of the directory.
	if strings.Contains(err.Error(), "path escapes from parent") {
		return CodeDenied
	}
	return CodeFailed
}

// message gives a text for the user. It has no path of the host: the paths of the errors of
// os.Root are the paths in the directory of the website.
func message(err error) string {
	var e *Error
	if errors.As(err, &e) {
		return e.Text
	}
	switch codeOf(err) {
	case CodeNotFound:
		return "the file or the directory does not exist"
	case CodeExists:
		return "a file or a directory with this name exists already"
	case CodeDenied:
		return "the website user cannot open this path, or the path goes out of the directory of the website"
	case CodeFull:
		return "the website has no free disk space"
	case CodeInvalid:
		return "the path is not a file or a directory of the correct type"
	}
	var pe *fs.PathError
	if errors.As(err, &pe) {
		return pe.Op + ": " + pe.Err.Error()
	}
	return "the operation failed"
}

// Do does one request in the directory dir.
func Do(dir string, req Request) (Response, error) {
	if err := CheckPath(req.Path); err != nil {
		return Response{}, err
	}
	root, err := os.OpenRoot(dir)
	if err != nil {
		return Response{}, fail(CodeFailed, "the directory of the website is not available")
	}
	defer root.Close()
	switch req.Op {
	case OpList:
		return list(root, req.Path)
	case OpRead:
		return read(root, req.Path)
	case OpWrite:
		return write(root, req)
	case OpMkdir:
		if req.Path == "/" {
			return Response{}, fail(CodeExists, "the directory exists already")
		}
		if err := root.Mkdir(local(req.Path), 0o750); err != nil {
			return Response{}, err
		}
		return entryOf(root, req.Path)
	case OpMove:
		return move(root, req)
	case OpDelete:
		if req.Path == "/" {
			return Response{}, fail(CodeInvalid, "the directory of the website cannot be removed")
		}
		if _, err := root.Lstat(local(req.Path)); err != nil {
			return Response{}, err
		}
		return Response{}, root.RemoveAll(local(req.Path))
	case OpChmod:
		return chmod(root, req)
	case OpArchive:
		return makeArchive(root, req)
	case OpExtract:
		return extract(root, req)
	}
	return Response{}, fail(CodeInvalid, "the operation %q is not valid", req.Op)
}

func toEntry(root *os.Root, dir string, fi fs.FileInfo) Entry {
	e := Entry{Name: fi.Name(), Type: "other", SizeBytes: fi.Size(), Modified: fi.ModTime().UTC().Truncate(time.Second), Mode: uint32(fi.Mode().Perm())}
	switch {
	case fi.Mode().IsRegular():
		e.Type = "file"
	case fi.IsDir():
		e.Type, e.SizeBytes = "directory", 0
	case fi.Mode()&fs.ModeSymlink != 0:
		e.Type, e.SizeBytes = "link", 0
		if target, err := root.Readlink(path.Join(local(dir), fi.Name())); err == nil {
			e.Target = target
		}
	}
	return e
}

func entryOf(root *os.Root, p string) (Response, error) {
	fi, err := root.Lstat(local(p))
	if err != nil {
		return Response{}, err
	}
	e := toEntry(root, path.Dir(p), fi)
	if p == "/" {
		e.Name = "/"
	}
	return Response{Entry: &e}, nil
}

// list gives the entries of a directory: the directories first, then the files, each by name.
func list(root *os.Root, p string) (Response, error) {
	// O_DIRECTORY: the open of a FIFO fails, and does not wait for a writer.
	f, err := root.OpenFile(local(p), os.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NONBLOCK, 0)
	if errors.Is(err, syscall.ENOTDIR) {
		return Response{}, fail(CodeInvalid, "the path is not a directory")
	}
	if err != nil {
		return Response{}, err
	}
	defer f.Close()
	if fi, err := f.Stat(); err != nil {
		return Response{}, err
	} else if !fi.IsDir() {
		return Response{}, fail(CodeInvalid, "the path is not a directory")
	}
	infos, err := f.Readdir(MaxEntries + 1)
	if err != nil && !errors.Is(err, io.EOF) {
		return Response{}, err
	}
	resp := Response{Truncated: len(infos) > MaxEntries, Entries: []Entry{}}
	if resp.Truncated {
		infos = infos[:MaxEntries]
	}
	for _, fi := range infos {
		resp.Entries = append(resp.Entries, toEntry(root, p, fi))
	}
	sort.Slice(resp.Entries, func(i, j int) bool {
		a, b := resp.Entries[i], resp.Entries[j]
		if (a.Type == "directory") != (b.Type == "directory") {
			return a.Type == "directory"
		}
		return a.Name < b.Name
	})
	return resp, nil
}

// openFile opens a regular file to read it.
func openFile(root *os.Root, name string) (*os.File, fs.FileInfo, error) {
	// The type check comes before the open, and the open does not block. The open of a FIFO
	// waited for a writer with no limit (adversarial review, findings A2-03 and G5-03). The
	// website can change the path between the two calls, so the check after the open stays.
	if fi, err := root.Stat(name); err != nil {
		return nil, nil, err
	} else if !fi.Mode().IsRegular() {
		return nil, nil, fail(CodeInvalid, "the path is not a file")
	}
	f, err := root.OpenFile(name, os.O_RDONLY|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, nil, err
	}
	fi, err := f.Stat()
	if err == nil && !fi.Mode().IsRegular() {
		err = fail(CodeInvalid, "the path is not a file")
	}
	if err != nil {
		f.Close()
		return nil, nil, err
	}
	return f, fi, nil
}

func read(root *os.Root, p string) (Response, error) {
	f, fi, err := openFile(root, local(p))
	if err != nil {
		return Response{}, err
	}
	defer f.Close()
	if fi.Size() > MaxRead {
		return Response{}, fail(CodeTooLarge, "the file has more than %d MB; use SFTP to download it", MaxRead>>20)
	}
	b, err := io.ReadAll(io.LimitReader(f, MaxRead+1))
	if err != nil {
		return Response{}, err
	}
	if len(b) > MaxRead {
		return Response{}, fail(CodeTooLarge, "the file has more than %d MB; use SFTP to download it", MaxRead>>20)
	}
	e := toEntry(root, path.Dir(p), fi)
	e.Name = path.Base(p)
	return Response{Entry: &e, Content: b}, nil
}

// write writes a file in one step: it writes a temporary file in the same directory and then
// gives it the name of the file. A file that exists keeps its permission bits.
func write(root *os.Root, req Request) (Response, error) {
	if req.Path == "/" {
		return Response{}, fail(CodeInvalid, "the path is not a file")
	}
	if len(req.Content) > MaxWrite {
		return Response{}, fail(CodeTooLarge, "the file has more than %d MB; use SFTP to upload it", MaxWrite>>20)
	}
	name := local(req.Path)
	mode := fs.FileMode(0o640)
	if fi, err := root.Lstat(name); err == nil {
		switch {
		case req.CreateOnly:
			return Response{}, fail(CodeExists, "a file or a directory with this name exists already")
		case !fi.Mode().IsRegular():
			return Response{}, fail(CodeInvalid, "the path is not a file")
		}
		mode = fi.Mode().Perm()
	} else if !errors.Is(err, fs.ErrNotExist) {
		return Response{}, err
	}
	tmp := tempName(path.Dir(name), ".cf-upload-")
	f, err := root.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return Response{}, err
	}
	defer removeAtStop(root, tmp)()
	_, err = f.Write(req.Content)
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err == nil {
		err = root.Chmod(tmp, mode)
	}
	switch {
	case err != nil:
	case req.CreateOnly:
		// A link does not replace a file that appeared after the check above.
		if err = root.Link(tmp, name); errors.Is(err, fs.ErrExist) {
			err = fail(CodeExists, "a file or a directory with this name exists already")
		}
		_ = root.Remove(tmp)
	default:
		err = root.Rename(tmp, name)
	}
	if err != nil {
		_ = root.Remove(tmp)
		return Response{}, err
	}
	return entryOf(root, req.Path)
}

// move gives a file or a directory a new path. It does not replace a path that exists.
func move(root *os.Root, req Request) (Response, error) {
	if err := CheckPath(req.To); err != nil {
		return Response{}, err
	}
	if req.Path == "/" || req.To == "/" {
		return Response{}, fail(CodeInvalid, "the directory of the website cannot be moved")
	}
	if req.To == req.Path || strings.HasPrefix(req.To, req.Path+"/") {
		return Response{}, fail(CodeInvalid, "a directory cannot be moved into itself")
	}
	if _, err := root.Lstat(local(req.Path)); err != nil {
		return Response{}, err
	}
	if _, err := root.Lstat(local(req.To)); err == nil {
		return Response{}, fail(CodeExists, "a file or a directory with this name exists already")
	} else if !errors.Is(err, fs.ErrNotExist) {
		return Response{}, err
	}
	if err := renameNoReplace(root, local(req.Path), local(req.To)); err != nil {
		return Response{}, err
	}
	return entryOf(root, req.To)
}

// renameNoReplace gives a path a new name, and fails when the new name exists. The check and
// the change are one step, so a file that appears between them is not replaced.
func renameNoReplace(root *os.Root, from, to string) error {
	fromDir, err := root.OpenFile(path.Dir(from), os.O_RDONLY|syscall.O_DIRECTORY, 0)
	if err != nil {
		return err
	}
	defer fromDir.Close()
	toDir, err := root.OpenFile(path.Dir(to), os.O_RDONLY|syscall.O_DIRECTORY, 0)
	if err != nil {
		return err
	}
	defer toDir.Close()
	err = unix.Renameat2(int(fromDir.Fd()), path.Base(from), int(toDir.Fd()), path.Base(to), unix.RENAME_NOREPLACE)
	switch {
	case errors.Is(err, syscall.EEXIST):
		return fail(CodeExists, "a file or a directory with this name exists already")
	case errors.Is(err, syscall.EINVAL), errors.Is(err, syscall.ENOSYS):
		// The file system has no RENAME_NOREPLACE.
		return root.Rename(from, to)
	}
	return err
}

var tempSeq atomic.Uint64

// tempName gives a unique name for a temporary file in the directory dir.
func tempName(dir, prefix string) string {
	return path.Join(dir, fmt.Sprintf("%s%d-%d-%d", prefix, os.Getpid(), time.Now().UnixNano(), tempSeq.Add(1)))
}

// stop has the temporary file that the program writes now.
var stop struct {
	sync.Mutex
	once sync.Once
	root *os.Root
	name string
}

// removeAtStop records the temporary file that the program writes now, and gives the function
// that ends the record. The agent stops this program at its time limit (SIGTERM). The program
// then removes the temporary file and ends, so that the file does not stay.
func removeAtStop(root *os.Root, name string) func() {
	stop.once.Do(func() {
		stopped := make(chan os.Signal, 1)
		signal.Notify(stopped, syscall.SIGTERM, syscall.SIGINT)
		go func() {
			<-stopped
			stop.Lock()
			if stop.root != nil {
				_ = stop.root.Remove(stop.name)
			}
			os.Exit(1)
		}()
	})
	stop.Lock()
	stop.root, stop.name = root, name
	stop.Unlock()
	return func() {
		stop.Lock()
		stop.root = nil
		stop.Unlock()
	}
}
