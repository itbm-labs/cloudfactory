package main

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// storageObjectsPanel answers like the panel API for the objects, the links and the CORS
// origins of the buckets. It records each change as "METHOD path body", and each list of
// objects as "GET path?query".
func storageObjectsPanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	const (
		media   = `{"id":"B1","name":"acme-media","customerId":"C1","storageInstanceId":"S1","serverName":"web-2","url":"https://s3.example.net/acme-media","status":"ready","corsOrigins":["https://shop.example.com","https://*.example.org"],"websiteId":"W1","createdAt":"2026-11-14T10:00:00+00:00"}`
		backups = `{"id":"B2","name":"acme-backups","customerId":"C1","storageInstanceId":"S1","serverName":"web-2","url":"https://s3.example.net/acme-backups","status":"ready","corsOrigins":[],"websiteId":null,"createdAt":"2026-11-14T10:00:00+00:00"}`
		job     = `{"id":"J1","title":"Change bucket acme-media","state":"succeeded","steps":["Start SeaweedFS","Create bucket","Configure bucket","Configure edge proxy"],"step":4}`
	)
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		path := strings.TrimPrefix(r.URL.Path, "/api/v1")
		if r.Method != http.MethodGet {
			calls = append(calls, strings.TrimSpace(r.Method+" "+path+" "+string(body)))
		}
		if r.Method == http.MethodGet && strings.HasSuffix(path, "/objects") {
			calls = append(calls, "GET "+path+"?"+r.URL.RawQuery)
		}
		q := r.URL.Query()
		switch key := r.Method + " " + path; {
		case key == "GET /storage-buckets":
			w.Write([]byte(`{"data":[` + backups + `,` + media + `]}`))
		case key == "GET /storage-buckets/B1/objects" && q.Get("token") == "":
			w.Write([]byte(`{"data":[{"key":"index.html","size":2048,"lastModified":"2026-11-30T09:00:00+00:00","etag":"\"a1\""}],"prefixes":["photos/"],"nextToken":"T2"}`))
		case key == "GET /storage-buckets/B1/objects" && q.Get("token") == "T2":
			w.Write([]byte(`{"data":[{"key":"robots.txt","size":12,"lastModified":"2026-11-30T09:05:00+00:00","etag":"\"b2\""}],"prefixes":[],"nextToken":null}`))
		case key == "GET /storage-buckets/B2/objects":
			w.Write([]byte(`{"data":[],"prefixes":[],"nextToken":null}`))
		case key == "POST /storage-buckets/B1/links":
			var in struct{ Method string }
			json.Unmarshal(body, &in)
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(`{"url":"https://s3.example.net/acme-media/photos/cat%20one.jpg?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Signature=abc","method":"` + in.Method + `","expiresAt":"2026-12-06T10:15:00+00:00"}`))
		case key == "DELETE /storage-buckets/B1/objects":
			w.WriteHeader(http.StatusNoContent)
		case key == "PATCH /storage-buckets/B1" && strings.Contains(string(body), `"corsOrigins":[]`):
			w.Write([]byte(`{"storageBucket":` + media + `,"job":` + job + `}`))
		case key == "PATCH /storage-buckets/B1":
			// The same origins change nothing on the storage server.
			w.Write([]byte(`{"storageBucket":` + media + `,"job":null}`))
		case key == "GET /jobs/J1":
			w.Write([]byte(`{"data":` + job + `}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.String())
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestStorageObjectsList(t *testing.T) {
	srv, calls := storageObjectsPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	// The command reads each page of the list. The folders come first.
	if err := a.dispatch(ctx, []string{"storage", "objects", "list", "acme-media", "--prefix", "site/"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"SIZE", "MODIFIED", "KEY", "photos/", "2.0 KiB", "2026-11-30T09:00:00+00:00", "index.html", "12 bytes", "robots.txt"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in the output:\n%s", want, out)
		}
	}
	if strings.Index(out.String(), "photos/") > strings.Index(out.String(), "index.html") {
		t.Errorf("the folders come first:\n%s", out)
	}
	want := []string{
		"GET /storage-buckets/B1/objects?prefix=site%2F",
		"GET /storage-buckets/B1/objects?prefix=site%2F&token=T2",
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	// With --json, the command gives the two pages as one answer.
	out.Reset()
	if err := a.dispatch(ctx, []string{"--json", "storage", "objects", "list", "B1"}); err != nil {
		t.Fatal(err)
	}
	var answer struct {
		Data []struct {
			Key  string `json:"key"`
			Size int64  `json:"size"`
		} `json:"data"`
		Prefixes  []string `json:"prefixes"`
		NextToken *string  `json:"nextToken"`
	}
	if err := json.Unmarshal(out.Bytes(), &answer); err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
	if len(answer.Data) != 2 || answer.Data[1].Key != "robots.txt" || answer.Data[0].Size != 2048 || len(answer.Prefixes) != 1 || answer.NextToken != nil {
		t.Errorf("answer: %+v", answer)
	}
	// An empty bucket.
	a.json = false
	out.Reset()
	if err := a.dispatch(ctx, []string{"storage", "objects", "ls", "acme-backups"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "The bucket acme-backups has no objects.") {
		t.Errorf("output:\n%s", out)
	}
}

func TestStorageObjectsLinkAndRemove(t *testing.T) {
	srv, calls := storageObjectsPanel(t)
	a, out := testApp(srv)
	var stderr bytes.Buffer
	a.err = &stderr
	ctx := context.Background()
	const link = "https://s3.example.net/acme-media/photos/cat%20one.jpg?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Signature=abc"
	// Only the link goes to stdout, so that a script can use it. The command does not download.
	if err := a.dispatch(ctx, []string{"storage", "objects", "link", "acme-media", "photos/cat one.jpg"}); err != nil {
		t.Fatal(err)
	}
	if got := out.String(); got != link+"\n" {
		t.Errorf("stdout: %q", got)
	}
	if !strings.Contains(stderr.String(), "Anyone with the link can download the object photos/cat one.jpg until 2026-12-06T10:15:00+00:00.") {
		t.Errorf("stderr:\n%s", &stderr)
	}
	stderr.Reset()
	for _, args := range [][]string{
		{"storage", "objects", "link", "B1", "photos/cat one.jpg", "--put", "--expires", "7d"},
		{"storage", "objects", "link", "acme-media", "index.html", "--expires", "1h30m"},
		{"storage", "objects", "rm", "acme-media", "photos/cat one.jpg"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%q: %v", args, err)
		}
	}
	if !strings.Contains(stderr.String(), "Anyone with the link can upload the object photos/cat one.jpg") {
		t.Errorf("stderr:\n%s", &stderr)
	}
	want := []string{
		// With no --expires, the panel uses 15 minutes.
		`POST /storage-buckets/B1/links {"key":"photos/cat one.jpg","method":"get"}`,
		`POST /storage-buckets/B1/links {"expiresIn":604800,"key":"photos/cat one.jpg","method":"put"}`,
		`POST /storage-buckets/B1/links {"expiresIn":5400,"key":"index.html","method":"get"}`,
		`DELETE /storage-buckets/B1/objects {"key":"photos/cat one.jpg"}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	if !strings.HasSuffix(out.String(), "Done.\n") {
		t.Errorf("output:\n%s", out)
	}
	// With --json, the command prints the answer of the API.
	out.Reset()
	if err := a.dispatch(ctx, []string{"--json", "storage", "objects", "link", "acme-media", "index.html", "--put"}); err != nil {
		t.Fatal(err)
	}
	var answer struct{ URL, Method, ExpiresAt string }
	if err := json.Unmarshal(out.Bytes(), &answer); err != nil || answer.URL != link || answer.Method != "put" || answer.ExpiresAt == "" {
		t.Errorf("output: %v\n%s", err, out)
	}
}

func TestStorageBucketsCors(t *testing.T) {
	srv, calls := storageObjectsPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	// With no flags, the command shows the origins.
	if err := a.dispatch(ctx, []string{"storage", "buckets", "cors", "acme-media"}); err != nil {
		t.Fatal(err)
	}
	if got := out.String(); got != "https://shop.example.com\nhttps://*.example.org\n" {
		t.Errorf("output: %q", got)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"storage", "buckets", "cors", "acme-backups"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "The bucket acme-backups has no CORS origins.") {
		t.Errorf("output:\n%s", out)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"--json", "storage", "buckets", "cors", "B2"}); err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(strings.Fields(out.String()), ""); got != `{"corsOrigins":[]}` {
		t.Errorf("output: %s", got)
	}
	a.json = false
	out.Reset()
	for _, args := range [][]string{
		{"storage", "buckets", "cors", "acme-media", "--origin", "https://Shop.Example.com/", "--origin", "https://*.example.org", "--origin", "https://shop.example.com"},
		{"storage", "buckets", "cors", "B1", "--clear"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%q: %v", args, err)
		}
	}
	want := []string{
		// The command gives each origin in the form that a browser sends, one time only.
		`PATCH /storage-buckets/B1 {"corsOrigins":["https://shop.example.com","https://*.example.org"]}`,
		`PATCH /storage-buckets/B1 {"corsOrigins":[]}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	for _, want := range []string{"Done.", "Change bucket acme-media: complete."} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in the output:\n%s", want, out)
		}
	}
}

func TestStorageObjectsErrors(t *testing.T) {
	srv, calls := storageObjectsPanel(t)
	a, _ := testApp(srv)
	ctx := context.Background()
	for _, c := range []struct {
		args []string
		want string
	}{
		{[]string{"storage", "objects", "list"}, "give a bucket"},
		{[]string{"storage", "objects", "--prefix", "a/"}, "give a bucket before the flags"},
		{[]string{"storage", "objects", "list", "acme-nothing"}, `no bucket "acme-nothing"`},
		{[]string{"storage", "objects", "link", "acme-media"}, "give an object key"},
		{[]string{"storage", "objects", "link", "acme-media", "--put"}, "give an object key before the flags"},
		{[]string{"storage", "objects", "link", "acme-media", "cat", "one.jpg"}, `unexpected argument "one.jpg"`},
		{[]string{"storage", "objects", "link", "acme-media", "cat.jpg", "--expires", "30s"}, "give a time from 1m to 7d"},
		{[]string{"storage", "objects", "link", "acme-media", "cat.jpg", "--expires", "8d"}, "give a time from 1m to 7d"},
		{[]string{"storage", "objects", "link", "acme-media", "cat.jpg", "--expires", "169h"}, "give a time from 1m to 7d"},
		{[]string{"storage", "objects", "link", "acme-media", "cat.jpg", "--expires", "90500ms"}, "give a time from 1m to 7d"},
		{[]string{"storage", "objects", "link", "acme-media", "cat.jpg", "--expires", "soon"}, "give a time from 1m to 7d"},
		{[]string{"storage", "objects", "rm", "acme-media"}, "give an object key"},
		{[]string{"storage", "objects", "move", "acme-media"}, "unknown command storage objects move"},
		{[]string{"storage", "buckets", "cors"}, "give a bucket"},
		{[]string{"storage", "buckets", "cors", "acme-media", "--origin", "https://a.example", "--clear"}, "not the two"},
		{[]string{"storage", "buckets", "cors", "acme-nothing", "--clear"}, `no bucket "acme-nothing"`},
	} {
		err := a.dispatch(ctx, c.args)
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%q: error %v, want %q", c.args, err, c.want)
		}
	}
	if len(*calls) != 0 {
		t.Errorf("calls: %q", *calls)
	}
}
