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

// storageBucketsPanel answers like the panel API for the buckets and the keys. It records each
// change as "METHOD path body", and each list with a filter as "GET path?query".
func storageBucketsPanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	const (
		media   = `{"id":"B1","name":"acme-media","customerId":"C1","storageInstanceId":"S1","serverName":"web-2","url":"https://s3.example.net/acme-media","status":"ready","createdAt":"2026-11-14T10:00:00+00:00"}`
		backups = `{"id":"B2","name":"acme-backups","customerId":"C1","storageInstanceId":"S1","serverName":"web-2","url":"https://s3.example.net/acme-backups","status":"failed","createdAt":"2026-11-14T10:00:00+00:00"}`
		logs    = `{"id":"B3","name":"acme-logs","customerId":"C1","storageInstanceId":"S1","serverName":"web-2","url":"https://s3.example.net/acme-logs","status":"creating","createdAt":"2026-11-14T10:00:00+00:00"}`
		nightly = `{"id":"K1","name":"Nightly backups","customerId":"C1","storageInstanceId":"S1","endpoint":"https://s3.example.net","region":"us-east-1","accessKey":"CFSFWASDZSCKORDERDQP","status":"active",` +
			`"grants":[{"bucketId":"B2","bucketName":"acme-backups","access":"write"},{"bucketId":"B1","bucketName":"acme-media","access":"read"}],"createdAt":"2026-11-14T10:00:00+00:00"}`
		newKey   = `{"id":"K2","name":"Shop uploads","customerId":"C1","storageInstanceId":"S1","endpoint":"https://s3.example.net","region":"us-east-1","accessKey":"CF6GZQIZ17KBPMD6URXB","status":"pending","grants":[],"createdAt":"2026-11-14T10:00:00+00:00"}`
		instance = `{"id":"S1","customerId":"C1","serverId":"V2","serverName":"web-2","endpoint":"https://s3.example.net","status":"creating"}`
	)
	job := func(id, title string) string {
		return `{"id":"` + id + `","title":"` + title + `","state":"succeeded","steps":["Write the keys"],"step":1}`
	}
	jobs := map[string]string{"J1": job("J1", "Create storage instance of Acme"), "J2": job("J2", "Create bucket acme-logs"), "J3": job("J3", "Change key Nightly backups")}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		path := strings.TrimPrefix(r.URL.Path, "/api/v1")
		if r.Method != http.MethodGet {
			calls = append(calls, strings.TrimSpace(r.Method+" "+path+" "+string(body)))
		}
		if q := r.URL.Query(); r.Method == http.MethodGet && (q.Has("customerId") || q.Has("storageInstanceId")) {
			calls = append(calls, "GET "+path+"?"+r.URL.RawQuery)
		}
		switch key := r.Method + " " + path; {
		case key == "GET /storage-buckets":
			w.Write([]byte(`{"data":[` + backups + `,` + media + `]}`))
		case key == "GET /storage-keys":
			w.Write([]byte(`{"data":[` + nightly + `]}`))
		case key == "POST /storage-buckets":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"storageBucket":` + logs + `,"storageInstance":` + instance + `,"job":` + jobs["J2"] + `,"instanceJob":` + jobs["J1"] + `}`))
		case key == "POST /storage-buckets/B2/retry":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"storageBucket":` + backups + `,"job":` + jobs["J2"] + `}`))
		case key == "POST /storage-keys/K1/retry":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"storageKey":` + nightly + `,"job":` + jobs["J3"] + `}`))
		case key == "POST /storage-keys":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"storageKey":` + newKey + `,"secretKey":"s3cr3tKeyOfTheShop","job":` + jobs["J3"] + `}`))
		case key == "PATCH /storage-keys/K1" && strings.Contains(string(body), "grants"):
			w.Write([]byte(`{"storageKey":` + nightly + `,"job":` + jobs["J3"] + `}`))
		case key == "PATCH /storage-keys/K1":
			// A new name changes nothing on the storage server.
			w.Write([]byte(`{"storageKey":` + nightly + `,"job":null}`))
		case key == "DELETE /storage-buckets/B1", key == "DELETE /storage-keys/K1":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"job":` + jobs["J3"] + `}`))
		case strings.HasPrefix(key, "GET /jobs/") && jobs[strings.TrimPrefix(path, "/jobs/")] != "":
			w.Write([]byte(`{"data":` + jobs[strings.TrimPrefix(path, "/jobs/")] + `}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestStorageBucketsAndKeysList(t *testing.T) {
	srv, calls := storageBucketsPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	// With no command, "cf storage buckets" shows the list.
	if err := a.dispatch(ctx, []string{"storage", "buckets"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"NAME", "URL", "acme-media", "https://s3.example.net/acme-backups", "failed", "web-2", "B1"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in the output:\n%s", want, out)
		}
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"storage", "buckets", "list", "--customer", "C1", "--storage-instance", "S1"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(ctx, []string{"storage", "keys", "--customer", "C1"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"ACCESSKEY", "Nightly backups", "CFSFWASDZSCKORDERDQP", "acme-backups=write acme-media=read", "K1"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in the output:\n%s", want, out)
		}
	}
	want := []string{
		"GET /storage-buckets?customerId=C1&page=1&perPage=100&storageInstanceId=S1",
		"GET /storage-keys?customerId=C1&page=1&perPage=100",
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	// A key by its access key.
	out.Reset()
	if err := a.dispatch(ctx, []string{"storage", "keys", "get", "CFSFWASDZSCKORDERDQP"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"ID:         K1", "Endpoint:   https://s3.example.net", "Region:     us-east-1", "Grants:     acme-backups=write acme-media=read"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in the output:\n%s", want, out)
		}
	}
}

func TestStorageBucketsChanges(t *testing.T) {
	srv, calls := storageBucketsPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"storage", "buckets", "create", "acme-logs", "--customer", "C1"}); err != nil {
		t.Fatal(err)
	}
	// The first bucket of the customer also makes its storage instance. The command follows
	// the two jobs.
	for _, want := range []string{
		"The panel also makes its storage instance on web-2.",
		"Bucket acme-logs: https://s3.example.net/acme-logs",
		"Create storage instance of Acme: complete.",
		"Create bucket acme-logs: complete.",
	} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in the output:\n%s", want, out)
		}
	}
	if strings.Index(out.String(), "Create storage instance of Acme: complete.") > strings.Index(out.String(), "Create bucket acme-logs: complete.") {
		t.Errorf("the job of the storage instance comes first:\n%s", out)
	}
	// A bucket by its name and by its ID.
	for _, args := range [][]string{
		{"storage", "buckets", "retry", "acme-backups"},
		{"storage", "buckets", "delete", "B1"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%q: %v", args, err)
		}
	}
	want := []string{
		`POST /storage-buckets {"customerId":"C1","name":"acme-logs"}`,
		`POST /storage-buckets/B2/retry`,
		`DELETE /storage-buckets/B1`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
}

func TestStorageKeysCreate(t *testing.T) {
	srv, calls := storageBucketsPanel(t)
	a, out := testApp(srv)
	var stderr bytes.Buffer
	a.err = &stderr
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"storage", "keys", "create", "Shop uploads", "--grant", "acme-media=write", "--grant", "B2=read"}); err != nil {
		t.Fatal(err)
	}
	// The command gives the bucket IDs of the bucket names.
	want := `POST /storage-keys {"grants":[{"access":"write","bucketId":"B1"},{"access":"read","bucketId":"B2"}],"name":"Shop uploads"}`
	if len(*calls) != 1 || (*calls)[0] != want {
		t.Errorf("calls: %q\nwant: %q", *calls, want)
	}
	for _, want := range []string{
		"Endpoint:   https://s3.example.net",
		"Region:     us-east-1",
		"Access key: CF6GZQIZ17KBPMD6URXB",
		"Secret key: s3cr3tKeyOfTheShop",
		"Change key Nightly backups: complete.",
	} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in the output:\n%s", want, out)
		}
	}
	const warning = "The panel shows the secret key only one time."
	if !strings.Contains(stderr.String(), warning) || strings.Contains(out.String(), warning) {
		t.Errorf("the warning is not on stderr only.\nstdout:\n%s\nstderr:\n%s", out, &stderr)
	}
	if strings.Contains(stderr.String(), "s3cr3tKeyOfTheShop") {
		t.Errorf("the secret key is on stderr:\n%s", &stderr)
	}
	// With --json, the command prints the answer of the API.
	out.Reset()
	if err := a.dispatch(ctx, []string{"--json", "storage", "keys", "create", "Empty"}); err != nil {
		t.Fatal(err)
	}
	var answer struct {
		SecretKey string `json:"secretKey"`
	}
	if err := json.Unmarshal(out.Bytes(), &answer); err != nil || answer.SecretKey != "s3cr3tKeyOfTheShop" {
		t.Errorf("output: %v\n%s", err, out)
	}
	if last := (*calls)[len(*calls)-1]; last != `POST /storage-keys {"grants":[],"name":"Empty"}` {
		t.Errorf("call: %s", last)
	}
}

func TestStorageKeysSetRetryAndDelete(t *testing.T) {
	srv, calls := storageBucketsPanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	for _, args := range [][]string{
		{"storage", "keys", "set", "CFSFWASDZSCKORDERDQP", "--no-grants"},
		{"storage", "keys", "set", "K1", "--grant", "acme-media=read"},
		{"storage", "keys", "set", "K1", "--name", "Old backups"},
		{"storage", "keys", "retry", "K1"},
		{"storage", "keys", "delete", "K1"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%q: %v", args, err)
		}
	}
	want := []string{
		`PATCH /storage-keys/K1 {"grants":[]}`,
		`PATCH /storage-keys/K1 {"grants":[{"access":"read","bucketId":"B1"}]}`,
		// With no --grant and no --no-grants, the grants do not change.
		`PATCH /storage-keys/K1 {"name":"Old backups"}`,
		`POST /storage-keys/K1/retry`,
		`DELETE /storage-keys/K1`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	if !strings.Contains(out.String(), "Done.") {
		t.Errorf("output:\n%s", out)
	}
}

func TestStorageBucketsAndKeysErrors(t *testing.T) {
	srv, calls := storageBucketsPanel(t)
	a, _ := testApp(srv)
	ctx := context.Background()
	for _, c := range []struct {
		args []string
		want string
	}{
		{[]string{"storage", "buckets", "delete", "acme-nothing"}, `no bucket "acme-nothing"`},
		{[]string{"storage", "keys", "create", "Shop", "--grant", "acme-nothing=read"}, `no bucket "acme-nothing"`},
		{[]string{"storage", "keys", "create", "Shop", "--grant", "acme-media=admin"}, "use BUCKET=read or BUCKET=write"},
		{[]string{"storage", "keys", "create", "Shop", "--grant", "acme-media"}, "use BUCKET=read or BUCKET=write"},
		{[]string{"storage", "keys", "create", "Shop", "uploads", "--grant", "acme-media=read"}, `unexpected argument "uploads"`},
		{[]string{"storage", "keys", "set", "K1"}, "set needs --name, --grant or --no-grants"},
		{[]string{"storage", "keys", "set", "K1", "--grant", "acme-media=read", "--no-grants"}, "not the two"},
		{[]string{"storage", "keys", "get", "CFNOTHING"}, `no key "CFNOTHING"`},
		{[]string{"storage", "buckets", "create"}, "give a bucket name"},
		{[]string{"storage", "buckets", "create", "--customer", "C1"}, "give a bucket name before the flags"},
		{[]string{"storage", "buckets", "move", "acme-media"}, "unknown command storage buckets move"},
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
