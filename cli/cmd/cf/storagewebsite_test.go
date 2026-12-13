package main

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// storageWebsitePanel answers like the panel API for the storage of two websites:
// shop.acme.example (W1) has storage, and blog.acme.example (W2) has none. It records each
// change as "METHOD path body".
func storageWebsitePanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	const (
		bucket    = `{"id":"B1","name":"shop-acme-example-x7k2","customerId":"C1","storageInstanceId":"S1","serverName":"web-2","url":"https://s3.example.net/shop-acme-example-x7k2","status":"ready","corsOrigins":[],"websiteId":"W1","createdAt":"2026-11-14T10:00:00+00:00"}`
		free      = `{"id":"B2","name":"acme-media","customerId":"C1","storageInstanceId":"S1","serverName":"web-2","url":"https://s3.example.net/acme-media","status":"ready","corsOrigins":[],"websiteId":null,"createdAt":"2026-11-14T10:00:00+00:00"}`
		activeKey = `{"id":"K1","name":"Website shop.acme.example","customerId":"C1","storageInstanceId":"S1","endpoint":"https://s3.example.net","region":"us-east-1","accessKey":"CFSFWASDZSCKORDERDQP","status":"active",` +
			`"grants":[{"bucketId":"B1","bucketName":"shop-acme-example-x7k2","access":"write"}],"createdAt":"2026-11-14T10:00:00+00:00"}`
		pendingKey = `{"id":"K2","name":"Website blog.acme.example","customerId":"C1","storageInstanceId":"S1","endpoint":"https://s3.example.net","region":"us-east-1","accessKey":"CF6GZQIZ17KBPMD6URXB","status":"pending",` +
			`"grants":[{"bucketId":"B2","bucketName":"acme-media","access":"write"}],"createdAt":"2026-11-14T10:00:00+00:00"}`
		variables = `["AWS_ACCESS_KEY_ID","AWS_BUCKET","AWS_DEFAULT_REGION","AWS_ENDPOINT","AWS_ENDPOINT_URL_S3","AWS_REGION","AWS_SECRET_ACCESS_KEY","AWS_USE_PATH_STYLE_ENDPOINT","S3_BUCKET"]`
		storageOn = `{"bucket":` + bucket + `,"key":` + activeKey + `,"endpoint":"https://s3.example.net","region":"us-east-1","variables":` + variables + `}`
		pending   = `{"bucket":` + free + `,"key":` + pendingKey + `,"endpoint":"https://s3.example.net","region":"us-east-1","variables":` + variables + `}`
		storageOf = `{"bucket":null,"key":null,"endpoint":"https://s3.example.net","region":"us-east-1","variables":[]}`
	)
	job := func(id, title string) string {
		return `{"id":"` + id + `","title":"` + title + `","state":"succeeded","steps":["Write the keys"],"step":1}`
	}
	jobs := map[string]string{"J1": job("J1", "Create bucket acme-blog"), "J2": job("J2", "Write the keys of acme"), "J3": job("J3", "Remove key Website shop.acme.example")}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		path := strings.TrimPrefix(r.URL.Path, "/api/v1")
		if r.Method != http.MethodGet {
			calls = append(calls, strings.TrimSpace(r.Method+" "+path+" "+string(body)))
		}
		switch key := r.Method + " " + path; {
		case key == "GET /websites" && r.URL.Query().Get("q") == "shop.acme.example":
			w.Write([]byte(`{"data":[{"id":"W1","name":"shop.acme.example","status":"running"}]}`))
		case key == "GET /websites/W1":
			w.Write([]byte(`{"data":{"id":"W1","name":"shop.acme.example","status":"running"}}`))
		case key == "GET /websites/W2":
			w.Write([]byte(`{"data":{"id":"W2","name":"blog.acme.example","status":"running"}}`))
		case key == "GET /storage-buckets":
			w.Write([]byte(`{"data":[` + free + `,` + bucket + `]}`))
		case key == "GET /websites/W1/storage":
			w.Write([]byte(`{"storage":` + storageOn + `}`))
		case key == "GET /websites/W2/storage":
			w.Write([]byte(`{"storage":` + storageOf + `}`))
		case key == "POST /websites/W2/storage":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"storage":` + pending + `,"jobs":[` + jobs["J1"] + `,` + jobs["J2"] + `]}`))
		case key == "DELETE /websites/W1/storage":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"jobs":[` + jobs["J3"] + `]}`))
		case strings.HasPrefix(key, "GET /jobs/") && jobs[strings.TrimPrefix(path, "/jobs/")] != "":
			w.Write([]byte(`{"data":` + jobs[strings.TrimPrefix(path, "/jobs/")] + `}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.String())
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestStorageWebsiteShow(t *testing.T) {
	srv, _ := storageWebsitePanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	// A website by its name.
	if err := a.dispatch(ctx, []string{"storage", "website", "show", "shop.acme.example"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		"Storage:    on",
		"Bucket:     shop-acme-example-x7k2 (ready)",
		"URL:        https://s3.example.net/shop-acme-example-x7k2",
		"Key:        Website shop.acme.example, access key CFSFWASDZSCKORDERDQP (active)",
		"Endpoint:   https://s3.example.net",
		"Region:     us-east-1",
		"  AWS_ACCESS_KEY_ID\n",
		"  AWS_USE_PATH_STYLE_ENDPOINT\n",
		"  S3_BUCKET\n",
	} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in the output:\n%s", want, out)
		}
	}
	if strings.Contains(out.String(), "when its key is active") {
		t.Errorf("the key is active:\n%s", out)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"storage", "website", "show", "W2"}); err != nil {
		t.Fatal(err)
	}
	if got := out.String(); got != "Storage:    off\nTurn it on with: cf storage website on W2\n" {
		t.Errorf("output: %q", got)
	}
	// With --json, the command prints the answer of the API.
	out.Reset()
	if err := a.dispatch(ctx, []string{"--json", "storage", "website", "show", "W1"}); err != nil {
		t.Fatal(err)
	}
	var answer struct {
		Storage struct {
			Bucket    struct{ Name string }
			Variables []string
		}
	}
	if err := json.Unmarshal(out.Bytes(), &answer); err != nil || answer.Storage.Bucket.Name != "shop-acme-example-x7k2" || len(answer.Storage.Variables) != 9 {
		t.Errorf("output: %v\n%s", err, out)
	}
}

func TestStorageWebsiteOnAndOff(t *testing.T) {
	srv, calls := storageWebsitePanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	for _, args := range [][]string{
		// A bucket of the customer by its name, a new bucket, and a name from the panel.
		{"storage", "website", "on", "W2", "--bucket", "acme-media"},
		{"storage", "website", "on", "W2", "--name", "acme-blog"},
		{"storage", "website", "on", "W2"},
		{"storage", "website", "off", "shop.acme.example"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%q: %v", args, err)
		}
	}
	want := []string{
		`POST /websites/W2/storage {"bucketId":"B2"}`,
		`POST /websites/W2/storage {"name":"acme-blog"}`,
		`POST /websites/W2/storage {}`,
		`DELETE /websites/W1/storage`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	// The command follows the jobs of the answer, one after the other.
	for _, want := range []string{
		"Bucket:     acme-media (ready)",
		"Key:        Website blog.acme.example, access key CF6GZQIZ17KBPMD6URXB (pending)",
		"The website gets the variables when its key is active.",
		"Create bucket acme-blog: complete.",
		"Write the keys of acme: complete.",
		"The bucket and its objects stay.",
		"Remove key Website shop.acme.example: complete.",
	} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in the output:\n%s", want, out)
		}
	}
	if strings.Index(out.String(), "Create bucket acme-blog: complete.") > strings.Index(out.String(), "Write the keys of acme: complete.") {
		t.Errorf("the job of the bucket comes first:\n%s", out)
	}
	if strings.Contains(out.String(), "Secret key:") {
		t.Errorf("the command shows a secret key:\n%s", out)
	}
	// With --no-wait, the command does not wait for the jobs.
	out.Reset()
	if err := a.dispatch(ctx, []string{"--no-wait", "storage", "website", "off", "W1"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Job J3 is in the queue: Remove key Website shop.acme.example") {
		t.Errorf("output:\n%s", out)
	}
}

func TestStorageWebsiteErrors(t *testing.T) {
	srv, calls := storageWebsitePanel(t)
	a, _ := testApp(srv)
	ctx := context.Background()
	for _, c := range []struct {
		args []string
		want string
	}{
		{[]string{"storage", "website"}, "use cf storage website show, on or off WEBSITE"},
		{[]string{"storage", "website", "W1"}, "use cf storage website show, on or off WEBSITE"},
		{[]string{"storage", "website", "show"}, "give a website"},
		{[]string{"storage", "website", "on", "--name", "acme-blog"}, "give a website before the flags"},
		{[]string{"storage", "website", "on", "W2", "--bucket", "acme-media", "--name", "acme-blog"}, "not the two"},
		{[]string{"storage", "website", "on", "W2", "--bucket", "acme-nothing"}, `no bucket "acme-nothing"`},
		{[]string{"storage", "website", "off", "W1", "--bucket", "acme-media"}, "flag provided but not defined: -bucket"},
		{[]string{"storage", "website", "show", "W1", "W2"}, `unexpected argument "W2"`},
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
