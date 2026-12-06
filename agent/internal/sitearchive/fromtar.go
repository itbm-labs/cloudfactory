package sitearchive

import (
	"archive/tar"
	"compress/gzip"
	"errors"
	"fmt"
	"io"
	"path"
	"strings"
	"time"
)

// FromTar writes the archive of a website from a tar stream of its directory, for example the
// output of "restic dump SNAPSHOT DIR" (G18: the download of a backup). The archive has the
// same form as the archive of Write: the paths are relative to the directory of the website,
// and it has regular files, directories and symbolic links with their permission bits only.
//
// prefix is the directory of the website in the names of the stream, with no "/" at the start,
// for example "var/lib/cloudfactory/sites/acme_x7k2/app". A name in the stream can start with
// the prefix, with "/" and the prefix, or be relative to the directory. A name with a ".."
// part gives an error. maxBytes is the largest file in the archive (0: no limit).
func FromTar(r io.Reader, prefix string, maxBytes int64, w io.Writer) (Summary, error) {
	var sum Summary
	prefix = strings.Trim(prefix, "/")
	gz, err := gzip.NewWriterLevel(w, gzip.DefaultCompression)
	if err != nil {
		return sum, err
	}
	tw := tar.NewWriter(gz)
	tr := tar.NewReader(r)
	buf := make([]byte, 256<<10)
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return sum, fmt.Errorf("the tar stream of the backup: %w", err)
		}
		name, err := relativeName(h.Name, prefix)
		if err != nil {
			return sum, err
		}
		if name == "." {
			continue
		}
		out := &tar.Header{Name: name, Mode: h.Mode & 0o777, ModTime: h.ModTime.UTC().Truncate(time.Second), Format: tar.FormatPAX}
		switch h.Typeflag {
		case tar.TypeDir:
			out.Typeflag, out.Name = tar.TypeDir, name+"/"
		case tar.TypeSymlink:
			out.Typeflag, out.Linkname = tar.TypeSymlink, h.Linkname
		case tar.TypeReg:
			if maxBytes > 0 && h.Size > maxBytes {
				sum.Skipped++
				continue
			}
			out.Typeflag, out.Size = tar.TypeReg, h.Size
		default:
			// A hard link, a socket, a named pipe or a device file.
			sum.Skipped++
			continue
		}
		if err := tw.WriteHeader(out); err != nil {
			return sum, err
		}
		if out.Typeflag != tar.TypeReg {
			continue
		}
		n, err := io.CopyBuffer(tw, io.LimitReader(tr, h.Size), buf)
		if err != nil {
			return sum, err
		}
		if n != h.Size {
			return sum, fmt.Errorf("the tar stream of the backup ends in the file %s", name)
		}
		sum.Files++
		sum.Bytes += n
	}
	if err := tw.Close(); err != nil {
		return sum, err
	}
	return sum, gz.Close()
}

// relativeName gives the path of an entry relative to the directory of the website.
func relativeName(name, prefix string) (string, error) {
	clean := strings.TrimPrefix(path.Clean("/"+name), "/")
	if clean == prefix {
		return ".", nil
	}
	clean = strings.TrimPrefix(clean, prefix+"/")
	for _, part := range strings.Split(name, "/") {
		if part == ".." {
			return "", fmt.Errorf("the tar stream of the backup has the path %q", name)
		}
	}
	if clean == "" {
		return ".", nil
	}
	return clean, nil
}
