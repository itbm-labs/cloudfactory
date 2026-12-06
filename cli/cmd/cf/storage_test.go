package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// storagePanel answers like the panel API for the storage instances. It records each change as
// "METHOD path body".
func storagePanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	const instance = `{"id":"S1","customerId":"C1","serverId":"V2","serverName":"web-2","endpoint":"https://s3.example.net","port":18000,"status":"running",` +
		`"limits":{"vcpus":1,"memoryBytes":536870912,"diskBytes":10737418240},"createdAt":"2026-11-14T10:00:00+00:00"}`
	const job = `{"id":"J1","title":"Start storage instance","state":"succeeded","steps":["Start SeaweedFS"],"step":1}`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		path := strings.TrimPrefix(r.URL.Path, "/api/v1")
		if r.Method != http.MethodGet {
			calls = append(calls, strings.TrimSpace(r.Method+" "+path+" "+string(body)))
		}
		switch key := r.Method + " " + path; key {
		case "GET /storage-instances":
			if q := r.URL.RawQuery; q != "" {
				calls = append(calls, "GET /storage-instances?"+q)
			}
			w.Write([]byte(`{"data":[` + instance + `]}`))
		case "GET /storage-instances/S1":
			w.Write([]byte(instance))
		case "GET /servers":
			w.Write([]byte(`{"data":[{"id":"V2","name":"web-2","roles":["web","storage"]}]}`))
		case "POST /storage-instances", "PATCH /storage-instances/S1", "POST /storage-instances/S1/retry":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"storageInstance":` + instance + `,"job":` + job + `}`))
		case "DELETE /storage-instances/S1", "PUT /servers/V2/storage":
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"job":` + job + `}`))
		case "GET /jobs/J1":
			w.Write([]byte(`{"data":` + job + `}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	t.Cleanup(srv.Close)
	return srv, &calls
}

func TestStorageListAndGet(t *testing.T) {
	srv, calls := storagePanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	if err := a.dispatch(ctx, []string{"storage", "list", "--customer", "C1", "--server", "web-2"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"ENDPOINT", "https://s3.example.net", "1 vCPU, 512 MB memory, 10 GB disk", "web-2", "S1"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in the output:\n%s", want, out)
		}
	}
	if len(*calls) != 1 || (*calls)[0] != "GET /storage-instances?customerId=C1&page=1&perPage=100&serverId=V2" {
		t.Errorf("calls: %q", *calls)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"storage", "get", "S1"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "Limits:     1 vCPU, 512 MB memory, 10 GB disk") || !strings.Contains(out.String(), "Server:     web-2") {
		t.Errorf("output:\n%s", out)
	}
}

func TestStorageChanges(t *testing.T) {
	srv, calls := storagePanel(t)
	a, out := testApp(srv)
	ctx := context.Background()
	for _, args := range [][]string{
		{"storage", "create", "--customer", "C1", "--server", "web-2", "--vcpus", "2", "--memory-mb", "1024", "--disk-gb", "20"},
		{"storage", "set", "S1", "--disk-gb", "40"},
		{"storage", "retry", "S1"},
		{"storage", "delete", "S1"},
		{"storage", "setup", "web-2", "--hostname", "S3.Example.NET"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%q: %v", args, err)
		}
	}
	want := []string{
		`POST /storage-instances {"customerId":"C1","limits":{"diskBytes":21474836480,"memoryBytes":1073741824,"vcpus":2},"serverId":"V2"}`,
		// The limits that are not given keep their values.
		`PATCH /storage-instances/S1 {"limits":{"diskBytes":42949672960,"memoryBytes":536870912,"vcpus":1}}`,
		`POST /storage-instances/S1/retry`,
		`DELETE /storage-instances/S1`,
		`PUT /servers/V2/storage {"hostname":"s3.example.net"}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s\nwant:\n%s", strings.Join(*calls, "\n"), strings.Join(want, "\n"))
	}
	if !strings.Contains(out.String(), "Start storage instance: complete.") {
		t.Errorf("output:\n%s", out)
	}
	for _, args := range [][]string{{"storage", "create"}, {"storage", "set", "S1"}, {"storage", "setup", "web-2"}} {
		if err := a.dispatch(ctx, args); err == nil {
			t.Errorf("%q: no error", args)
		}
	}
	if !builtin["storage"] {
		t.Error("storage is a command of cf. A plugin must not replace it")
	}
}
