package actions

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"io"
	"slices"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// G18: the download of a backup. The parts of the export come from a snapshot.

// downloadRequest is the download of the snapshot 1a2b3c4d of the website of the tests.
func downloadRequest() *agentv1.ExportWebsiteRequest {
	req := exportRequest()
	req.SnapshotId, req.Target = "1a2b3c4d", "s3:b/c"
	req.Credentials = map[string]string{"AWS_ACCESS_KEY_ID": "AKIA1", "AWS_SECRET_ACCESS_KEY": "s3cret", "RESTIC_PASSWORD": "pw"}
	for _, db := range req.Databases {
		db.DatabaseServer = ""
	}
	return req
}

// dumpTar is the tar stream of "restic dump SNAPSHOT DIR" for the directory dir.
func dumpTar(t *testing.T, dir string, files map[string]string) string {
	t.Helper()
	var b bytes.Buffer
	tw := tar.NewWriter(&b)
	for _, name := range slices.Sorted(func(yield func(string) bool) {
		for k := range files {
			if !yield(k) {
				return
			}
		}
	}) {
		if err := tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: strings.TrimPrefix(dir, "/") + "/" + name, Mode: 0o644, Uid: 20001, Size: int64(len(files[name]))}); err != nil {
			t.Fatal(err)
		}
		if _, err := tw.Write([]byte(files[name])); err != nil {
			t.Fatal(err)
		}
	}
	if err := tw.Close(); err != nil {
		t.Fatal(err)
	}
	return b.String()
}

// namesOf gives the names of the entries of an archive of the files of an export.
func namesOf(t *testing.T, part []byte) []string {
	t.Helper()
	gz, err := gzip.NewReader(bytes.NewReader(part))
	if err != nil {
		t.Fatal(err)
	}
	tr := tar.NewReader(gz)
	var names []string
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			return names
		}
		if err != nil {
			t.Fatal(err)
		}
		names = append(names, h.Name)
	}
}

func TestTheDownloadOfABackupSendsThePartsOfTheSnapshot(t *testing.T) {
	d, f, up := exportDeps(t)
	head := "restic --repo s3:b/c --json --retry-lock 30m "
	app, dumps := d.Host.AppDir("acme_x7k2"), d.dumpDir("acme_x7k2")
	f.Rules = []execx.Rule{
		{Prefix: head + "snapshots 1a2b3c4d", Output: `[{"id":"1a2b3c4d","tags":["website=` + websiteID + `","kind=scheduled"]}]`},
		{Prefix: head + "dump 1a2b3c4d " + dumps + "/mariadb-acme_x7k2_shop.dump",
			Output: "CREATE TABLE t (id int);\n/*!50013 DEFINER=`root`@`%` SQL SECURITY DEFINER */\nINSERT INTO t VALUES (1);\n"},
		{Prefix: head + "dump 1a2b3c4d " + dumps + "/postgresql-acme_x7k2_app.dump", Output: "PGDMP-custom"},
		{Prefix: head + "dump 1a2b3c4d " + app, Output: dumpTar(t, app, map[string]string{"public/index.php": "<?php echo 1;"})},
	}
	job, err := d.ExportWebsite(downloadRequest())
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	if job.Key != websiteID || !job.Long {
		t.Errorf("key %q, long %v", job.Key, job.Long)
	}
	// The parts have the form of the parts of an export of the website.
	if got := gunzip(t, up.parts[mariaPartID]); strings.Contains(got, "DEFINER=") || !strings.Contains(got, "INSERT INTO t VALUES (1);") {
		t.Errorf("the MariaDB dump is %q", got)
	}
	if got := string(up.parts[pgPartID]); got != "PGDMP-custom" {
		t.Errorf("the PostgreSQL dump is %q", got)
	}
	if got := namesOf(t, up.parts[filesPartID]); !slices.Equal(got, []string{"public/index.php"}) {
		t.Errorf("the files are %v", got)
	}
	if parts := job.Result()["parts"].(map[string]any); len(parts) != 3 {
		t.Errorf("the result has %d parts", len(parts))
	}
	// restic gets the credentials of the backup storage, and dumps no other path.
	for i, c := range f.Calls {
		if strings.HasPrefix(c, "restic ") && !strings.Contains(strings.Join(f.Envs[i], " "), "RESTIC_PASSWORD=pw") {
			t.Errorf("%s: environment %v", c, f.Envs[i])
		}
	}
	if f.Called("runuser -u acme_x7k2") || f.Called(podmanOf(mariaServerKey)) {
		t.Errorf("the download of a backup read the website or its databases: %v", f.Calls)
	}
}

// The website can be on a different server now, for example after a move.
func TestTheDownloadOfABackupOfAWebsiteOfADifferentServer(t *testing.T) {
	d, f, up := exportDeps(t)
	head := "restic --repo s3:b/c --json --retry-lock 30m "
	app := d.Host.AppDir("zeta_q1w2")
	f.Rules = []execx.Rule{
		{Prefix: head + "snapshots 1a2b3c4d", Output: `[{"id":"1a2b3c4d","tags":["website=` + otherWebsiteID + `"]}]`},
		{Prefix: head + "dump 1a2b3c4d " + app, Output: dumpTar(t, app, map[string]string{".env": "KEY=1"})},
	}
	req := downloadRequest()
	req.WebsiteId, req.UnixUser, req.Databases = otherWebsiteID, "zeta_q1w2", nil
	job, err := d.ExportWebsite(req)
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	if got := namesOf(t, up.parts[filesPartID]); !slices.Equal(got, []string{".env"}) {
		t.Errorf("the files are %v", got)
	}
}

func TestTheDownloadOfABackupRefusesASnapshotOfADifferentWebsite(t *testing.T) {
	d, f, up := exportDeps(t)
	head := "restic --repo s3:b/c --json --retry-lock 30m "
	f.Rules = []execx.Rule{{Prefix: head + "snapshots 1a2b3c4d", Output: `[{"id":"1a2b3c4d","tags":["website=` + otherWebsiteID + `"]}]`}}
	job, err := d.ExportWebsite(downloadRequest())
	if err := run(t)(job, err); err == nil || !strings.Contains(err.Error(), "not a snapshot of this website") {
		t.Errorf("a snapshot of a different website: %v", err)
	}
	if len(up.parts) != 0 || f.Called(head+"dump") {
		t.Errorf("parts %v, calls %v", up.parts, f.Calls)
	}
}

func TestTheDownloadOfABackupFailsWhenResticFails(t *testing.T) {
	d, f, up := exportDeps(t)
	head := "restic --repo s3:b/c --json --retry-lock 30m "
	app := d.Host.AppDir("acme_x7k2")
	// restic writes a complete entry, then fails.
	f.Rules = []execx.Rule{
		{Prefix: head + "snapshots 1a2b3c4d", Output: `[{"id":"1a2b3c4d","tags":["website=` + websiteID + `"]}]`},
		{Prefix: head + "dump 1a2b3c4d " + app, Output: dumpTar(t, app, map[string]string{"a": "1"})[:1024], Err: errors.New("restic: Fatal: the repository is damaged")},
	}
	req := downloadRequest()
	req.Databases = nil
	job, err := d.ExportWebsite(req)
	if err := run(t)(job, err); err == nil || !strings.Contains(err.Error(), "damaged") {
		t.Errorf("restic failed: %v", err)
	}
	if len(up.parts) != 0 {
		t.Errorf("the panel got the parts %v", up.parts)
	}
}

func TestTheDownloadOfABackupChecksTheRequest(t *testing.T) {
	d, _, _ := exportDeps(t)
	for name, change := range map[string]func(r *agentv1.ExportWebsiteRequest){
		"snapshot":       func(r *agentv1.ExportWebsiteRequest) { r.SnapshotId = "latest" },
		"target":         func(r *agentv1.ExportWebsiteRequest) { r.Target = "/etc" },
		"databases only": func(r *agentv1.ExportWebsiteRequest) { r.DatabasesOnly = true },
		// The website of this server has a different Unix user.
		"unix user":  func(r *agentv1.ExportWebsiteRequest) { r.UnixUser = "bolt_k3m9" },
		"database":   func(r *agentv1.ExportWebsiteRequest) { r.Databases[0].Name = "bolt_k3m9_shop" },
		"valkey":     func(r *agentv1.ExportWebsiteRequest) { r.Databases[0].Engine = "valkey" },
		"same part":  func(r *agentv1.ExportWebsiteRequest) { r.Databases[0].Part = filesPartID },
		"no part":    func(r *agentv1.ExportWebsiteRequest) { r.FilesPart, r.Databases = "", nil },
		"credential": func(r *agentv1.ExportWebsiteRequest) { r.Credentials["LD_PRELOAD"] = "/tmp/x.so" },
	} {
		req := downloadRequest()
		change(req)
		if _, err := d.ExportWebsite(req); err == nil {
			t.Errorf("%s: the request was accepted", name)
		}
	}
}

func TestTheRootHelperAndTheDownloadOfABackup(t *testing.T) {
	d, f := boundary(t)
	root := rootOf(d)
	app, dumps := root.Host.AppDir("acme_x7k2"), root.dumpDir("acme_x7k2")
	for _, command := range []string{
		resticHead + "dump 1a2b3c4d " + app,
		resticHead + "dump 1a2b3c4d " + dumps + "/mariadb-acme_x7k2_shop.dump",
		resticHead + "dump 1a2b3c4d " + dumps + "/postgresql-acme_x7k2_app.dump",
		// A website that is not on this server.
		resticHead + "dump 1a2b3c4d " + root.Host.AppDir("zeta_q1w2"),
	} {
		if _, err := d.Run.Run(context.Background(), words(command)[0], words(command)[1:]...); err != nil {
			t.Errorf("%s: %v", command, err)
		}
	}
	if len(f.Calls) == 0 {
		t.Error("the fake runner got no command")
	}
	f.Calls = nil
	for _, command := range []string{
		resticHead + "dump 1a2b3c4d " + root.Host.SitesDir,
		resticHead + "dump 1a2b3c4d " + app + "/public",
		resticHead + "dump 1a2b3c4d " + app + "/../../bolt_k3m9/app",
		resticHead + "dump 1a2b3c4d " + root.Host.SiteRoot("acme_x7k2"),
		resticHead + "dump 1a2b3c4d " + dumps,
		resticHead + "dump 1a2b3c4d " + dumps + "/mariadb-bolt_k3m9_shop.dump",
		resticHead + "dump 1a2b3c4d " + dumps + "/mariadb-acme_x7k2_shop.sql",
		resticHead + "dump 1a2b3c4d " + dumps + "/sh-acme_x7k2_shop.dump",
		resticHead + "dump 1a2b3c4d " + root.Host.AppDir("Root"),
		resticHead + "dump latest " + app,
		resticHead + "dump 1a2b3c4d " + app + " --archive zip",
		resticHead + "dump --target /etc 1a2b3c4d " + app,
	} {
		if _, err := d.Run.Run(context.Background(), words(command)[0], words(command)[1:]...); err == nil {
			t.Errorf("the root helper ran %s", command)
		}
	}
	if len(f.Calls) != 0 {
		t.Errorf("the fake runner got %v", f.Calls)
	}
}
