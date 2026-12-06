package main

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"
)

// dumpsPanel is a panel API with a MariaDB database that has one export and takes one import.
// The first part of the upload gets a conflict: the panel has it already.
func dumpsPanel(t *testing.T, size int64) (*httptest.Server, *[]string) {
	var mu sync.Mutex
	var calls []string
	exportStatus, received, conflict := "running", int64(0), size > importChunk
	const file = "u1a2_prod-20261206-1015.sql.gz"
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		path := strings.TrimPrefix(r.URL.Path, "/api/v1")
		base := "/websites/W1/databases/D1"
		switch {
		case path == "/websites":
			w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","status":"running"}]}`))
		case path == "/websites/W1/databases":
			w.Write([]byte(`{"prefix":"u1a2_","databases":[{"id":"D1","engine":"mariadb","name":"u1a2_prod","databaseServerId":"DS1"}],"users":[],"servers":[]}`))
		case path == base+"/dumps" && r.Method == http.MethodPost:
			calls = append(calls, "POST /dumps")
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"dump":{"id":"X1","direction":"export","status":"running"},"job":{"id":"J1","title":"Export database u1a2_prod","state":"queued"}}`))
		case path == base+"/dumps" && r.Method == http.MethodGet:
			w.Write([]byte(`{"data":[{"id":"X1","direction":"export","status":"` + exportStatus + `","fileName":"` + file + `","sizeBytes":5,"error":null},` +
				`{"id":"I1","direction":"import","status":"imported","fileName":"shop.sql","sizeBytes":` + strconv.FormatInt(size, 10) + `,"error":null}]}`))
		case path == "/jobs/J1" || path == "/jobs/J2":
			exportStatus = "ready"
			w.Write([]byte(`{"data":{"id":"` + path[6:] + `","title":"Job ` + path[6:] + `","state":"succeeded","steps":["One"],"step":1,"error":null}}`))
		case path == base+"/dumps/X1/download-link" && r.Method == http.MethodGet:
			calls = append(calls, "GET /dumps/X1/download-link")
			w.Write([]byte(`{"url":"/api/v1/database-dump-downloads/X1?expires=1&signature=s","fileName":"` + file + `","sizeBytes":5}`))
		case path == "/database-dump-downloads/X1":
			if r.Header.Get("Authorization") != "" {
				t.Error("the download sends the token")
			}
			w.Write([]byte("dump!"))
		case path == base+"/imports" && r.Method == http.MethodPost:
			calls = append(calls, "POST /imports "+string(body))
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(`{"dump":{"id":"I1","direction":"import","status":"uploading"}}`))
		case path == base+"/imports/I1/parts" && r.Method == http.MethodPut:
			offset, _ := strconv.ParseInt(r.URL.Query().Get("offset"), 10, 64)
			calls = append(calls, "PUT offset="+strconv.FormatInt(offset, 10)+" bytes="+strconv.Itoa(len(body)))
			if conflict {
				conflict, received = false, importChunk
				w.WriteHeader(http.StatusConflict)
				w.Write([]byte(`{"message":"Send the part from that offset.","receivedBytes":` + strconv.FormatInt(received, 10) + `}`))
				return
			}
			received = offset + int64(len(body))
			w.Write([]byte(`{"receivedBytes":` + strconv.FormatInt(received, 10) + `}`))
		case path == base+"/imports/I1/start" && r.Method == http.MethodPost:
			calls = append(calls, "POST /start "+string(body))
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"dump":{"id":"I1","status":"running"},"job":{"id":"J2","title":"Replace database u1a2_prod","state":"queued"}}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	return srv, &calls
}

func TestDatabasesExportMakesADumpAndDownloadsIt(t *testing.T) {
	srv, calls := dumpsPanel(t, 10)
	defer srv.Close()
	a, out := testApp(srv)
	output := filepath.Join(t.TempDir(), "prod.sql.gz")
	if err := a.dispatch(context.Background(), []string{"databases", "export", "shop.example", "prod", "--output", output}); err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
	if got, err := os.ReadFile(output); err != nil || string(got) != "dump!" {
		t.Errorf("file %q %v", got, err)
	}
	if strings.Join(*calls, "\n") != "POST /dumps\nGET /dumps/X1/download-link" {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}
	if !strings.Contains(out.String(), "Saved "+output) {
		t.Errorf("output:\n%s", out)
	}

	// --dump downloads an export that is ready, with no new export.
	*calls = nil
	if err := a.dispatch(context.Background(), []string{"databases", "export", "shop.example", "prod", "--dump", "X1", "--output", output + ".2"}); err != nil {
		t.Fatal(err)
	}
	if strings.Join(*calls, "\n") != "GET /dumps/X1/download-link" {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}

	// The list of the recent dumps.
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"databases", "dumps", "shop.example", "prod"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out.String(), "u1a2_prod-20261206-1015.sql.gz") || !strings.Contains(out.String(), "imported") {
		t.Errorf("output:\n%s", out)
	}
}

func TestDatabasesExportDoesNotContinueTheFileOfAnEarlierExport(t *testing.T) {
	const dump = "NEWDUMP-BBBBBBBB"
	sum := sha256.Sum256([]byte(dump))
	var mu sync.Mutex
	sha, cut, ranges := hex.EncodeToString(sum[:]), false, []string{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		path := strings.TrimPrefix(r.URL.Path, "/api/v1")
		base := "/websites/W1/databases/D1"
		if path != "/database-dump-downloads/X2" {
			w.Header().Set("Content-Type", "application/json")
		}
		switch {
		case path == "/websites":
			w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","status":"running"}]}`))
		case path == "/websites/W1/databases":
			w.Write([]byte(`{"prefix":"u1a2_","databases":[{"id":"D1","engine":"mariadb","name":"u1a2_prod","databaseServerId":"DS1"}],"users":[],"servers":[]}`))
		case path == base+"/dumps" && r.Method == http.MethodPost:
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"dump":{"id":"X2","direction":"export","status":"running"},"job":null}`))
		case path == base+"/dumps":
			w.Write([]byte(`{"data":[{"id":"X2","direction":"export","status":"ready","fileName":"u1a2_prod.sql.gz","sizeBytes":16,"error":null}]}`))
		case path == base+"/dumps/X2/download-link":
			w.Write([]byte(`{"url":"/api/v1/database-dump-downloads/X2?expires=1&signature=s","fileName":"u1a2_prod.sql.gz","sizeBytes":16,"sha256":"` + sha + `"}`))
		case path == "/database-dump-downloads/X2":
			ranges = append(ranges, r.Header.Get("Range"))
			if cut {
				// The connection stops after 4 bytes.
				cut = false
				w.Header().Set("Content-Length", strconv.Itoa(len(dump)))
				w.Write([]byte(dump[:4]))
				w.(http.Flusher).Flush()
				panic(http.ErrAbortHandler)
			}
			// The panel honours a range, as BinaryFileResponse does.
			http.ServeContent(w, r, "dump", time.Time{}, strings.NewReader(dump))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer srv.Close()
	a, out := testApp(srv)
	output := filepath.Join(t.TempDir(), "prod.sql.gz")
	ctx := context.Background()

	// An earlier export stopped. A new export downloads its own file from the first byte.
	if err := os.WriteFile(output+".partial", []byte("OLDDUMP"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(ctx, []string{"databases", "export", "shop.example", "prod", "--output", output}); err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
	if got, _ := os.ReadFile(output); string(got) != dump || ranges[0] != "" || strings.Contains(out.String(), "Continuing") {
		t.Errorf("file %q, ranges %q, output:\n%s", got, ranges, out)
	}

	// The download of a new export stops: --dump continues it.
	cut, ranges = true, nil
	err := a.dispatch(ctx, []string{"databases", "export", "shop.example", "prod", "--output", output})
	if err == nil || !strings.Contains(err.Error(), "To continue, run: cf databases export shop.example prod --dump X2 --output "+output) {
		t.Fatalf("error %v", err)
	}
	out.Reset()
	if err := a.dispatch(ctx, []string{"databases", "export", "shop.example", "prod", "--dump", "X2", "--output", output}); err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
	if got, _ := os.ReadFile(output); string(got) != dump || ranges[1] != "bytes=4-" || !strings.Contains(out.String(), "Continuing the download at 4 bytes") {
		t.Errorf("file %q, ranges %q, output:\n%s", got, ranges, out)
	}

	// A file that does not agree with the hash of the panel is not saved.
	os.Remove(output)
	other := sha256.Sum256([]byte("a different file"))
	sha = hex.EncodeToString(other[:])
	if err := a.dispatch(ctx, []string{"databases", "export", "shop.example", "prod", "--output", output}); err == nil || !strings.Contains(err.Error(), "SHA-256") {
		t.Fatalf("error %v", err)
	}
	for _, f := range []string{output, output + ".partial"} {
		if _, err := os.Stat(f); !os.IsNotExist(err) {
			t.Errorf("%s stays: %v", f, err)
		}
	}
}

func TestDatabasesImportSendsTheFileInPartsAndStarts(t *testing.T) {
	size := int64(importChunk*2 + 10)
	srv, calls := dumpsPanel(t, size)
	defer srv.Close()
	a, out := testApp(srv)
	file := filepath.Join(t.TempDir(), "shop.sql")
	if err := os.WriteFile(file, make([]byte, size), 0o600); err != nil {
		t.Fatal(err)
	}
	// The flag can come after the file.
	if err := a.dispatch(context.Background(), []string{"databases", "import", "shop.example", "prod", file, "--replace"}); err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
	want := []string{
		`POST /imports {"fileName":"shop.sql","replace":true,"sizeBytes":` + strconv.FormatInt(size, 10) + `}`,
		"PUT offset=0 bytes=" + strconv.Itoa(importChunk),
		// The panel had the first part: the command continues from its offset.
		"PUT offset=" + strconv.Itoa(importChunk) + " bytes=" + strconv.Itoa(importChunk),
		"PUT offset=" + strconv.Itoa(importChunk*2) + " bytes=10",
		`POST /start {"replace":true}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}
	if !strings.Contains(out.String(), "The dump replaced the data of the database u1a2_prod.") {
		t.Errorf("output:\n%s", out)
	}

	// With no --replace, the import and the start ask for "Add". The panel checks the free
	// space with this choice before the upload.
	srv2, calls2 := dumpsPanel(t, 10)
	defer srv2.Close()
	a, out = testApp(srv2)
	small := filepath.Join(t.TempDir(), "shop.sql")
	os.WriteFile(small, []byte("0123456789"), 0o600)
	if err := a.dispatch(context.Background(), []string{"databases", "import", "shop.example", "prod", small}); err != nil {
		t.Fatal(err)
	}
	var made, start map[string]any
	first, last := (*calls2)[0], (*calls2)[len(*calls2)-1]
	if json.Unmarshal([]byte(strings.TrimPrefix(first, "POST /imports ")), &made) != nil || made["replace"] != false ||
		json.Unmarshal([]byte(strings.TrimPrefix(last, "POST /start ")), &start) != nil || start["replace"] != false {
		t.Errorf("calls:\n%s", strings.Join(*calls2, "\n"))
	}
	if !strings.Contains(out.String(), "The panel added the dump to the database u1a2_prod.") {
		t.Errorf("output:\n%s", out)
	}

	// A command with no file.
	if err := a.dispatch(context.Background(), []string{"databases", "import", "shop.example", "prod", "--replace"}); err == nil || !strings.Contains(err.Error(), "give the dump file") {
		t.Errorf("error %v", err)
	}
}
