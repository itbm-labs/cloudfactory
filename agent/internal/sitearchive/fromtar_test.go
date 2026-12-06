package sitearchive

import (
	"archive/tar"
	"bytes"
	"sort"
	"strings"
	"testing"
	"time"
)

// G18: the download of a backup. "restic dump SNAPSHOT DIR" gives each entry below the
// directory with its full path, with no "/" at the start, and the owner of the files.
func resticTar(t *testing.T, prefix string, extra ...*tar.Header) []byte {
	t.Helper()
	var b bytes.Buffer
	tw := tar.NewWriter(&b)
	at := time.Date(2026, 11, 29, 3, 0, 0, 500, time.UTC)
	for _, h := range append([]*tar.Header{
		{Typeflag: tar.TypeDir, Name: prefix + "/public/", Mode: 0o2755, Uid: 20001, Gid: 20001, Uname: "acme_x7k2", ModTime: at},
		{Typeflag: tar.TypeReg, Name: prefix + "/public/index.php", Mode: 0o644, Uid: 20001, Size: 13, ModTime: at},
		{Typeflag: tar.TypeReg, Name: prefix + "/.env", Mode: 0o6640, Uid: 20001, Size: 5, ModTime: at},
		{Typeflag: tar.TypeSymlink, Name: prefix + "/current", Linkname: "public/index.php", Uid: 20001, ModTime: at},
		{Typeflag: tar.TypeFifo, Name: prefix + "/pipe", Mode: 0o600, ModTime: at},
		{Typeflag: tar.TypeReg, Name: prefix + "/sparse.img", Mode: 0o600, Size: 2048, ModTime: at},
	}, extra...) {
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
		body := map[string]string{"index.php": "<?php echo 1;", ".env": "KEY=1", "sparse.img": strings.Repeat("x", 2048)}[h.Name[strings.LastIndex(h.Name, "/")+1:]]
		if h.Typeflag == tar.TypeReg {
			if _, err := tw.Write([]byte(body)); err != nil {
				t.Fatal(err)
			}
		}
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	return b.Bytes()
}

func TestAnArchiveFromTheTarStreamOfABackup(t *testing.T) {
	const prefix = "var/lib/cloudfactory/sites/acme_x7k2/app"
	want := []string{
		"dir public/ 0755",
		"file .env 0640 KEY=1",
		"file public/index.php 0644 <?php echo 1;",
		"link current -> public/index.php",
	}
	sort.Strings(want)
	// The names of restic, with "/" at the start, and relative to the directory.
	for _, p := range []string{prefix, "/" + prefix, "."} {
		var b bytes.Buffer
		sum, err := FromTar(bytes.NewReader(resticTar(t, p)), "/"+prefix, 1024, &b)
		if err != nil {
			t.Fatal(err)
		}
		// The same form as the archive of the files of the website (Write): no owner, no
		// set-group-ID bit, no named pipe and no file larger than the limit.
		if got := entries(t, b.Bytes()); strings.Join(got, "\n") != strings.Join(want, "\n") {
			t.Fatalf("%s: the archive has\n%s\nwant\n%s", p, strings.Join(got, "\n"), strings.Join(want, "\n"))
		}
		if sum.Files != 2 || sum.Bytes != 18 || sum.Skipped != 2 {
			t.Errorf("%s: summary %+v", p, sum)
		}
	}
}

func TestAnArchiveFromATarStreamRefusesAPathOutOfTheDirectory(t *testing.T) {
	const prefix = "var/lib/cloudfactory/sites/acme_x7k2/app"
	for _, name := range []string{prefix + "/../../bolt_k3m9/app/x", "../x"} {
		stream := resticTar(t, prefix, &tar.Header{Typeflag: tar.TypeReg, Name: name, Mode: 0o644})
		if _, err := FromTar(bytes.NewReader(stream), prefix, 0, &bytes.Buffer{}); err == nil {
			t.Errorf("%s was accepted", name)
		}
	}
	// A stream that ends in a file. The last file is 2048 bytes, and the end of the archive is
	// 1024 bytes.
	stream := resticTar(t, prefix)
	if _, err := FromTar(bytes.NewReader(stream[:len(stream)-1024-1000]), prefix, 0, &bytes.Buffer{}); err == nil {
		t.Error("a short stream was accepted")
	}
}
