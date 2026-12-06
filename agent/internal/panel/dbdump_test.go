package panel

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"slices"
	"strconv"
	"testing"
)

// The file of a database export goes to its own route, in pieces, as a part of an account
// export does.
func TestUploadDatabaseDumpSendsPieces(t *testing.T) {
	var file []byte
	var requests []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests = append(requests, r.Method+" "+r.URL.RequestURI())
		offset, _ := strconv.Atoi(r.URL.Query().Get("offset"))
		body, _ := io.ReadAll(r.Body)
		file = append(file[:offset], body...)
		fmt.Fprintf(w, `{"sizeBytes":%d}`, len(file))
	}))
	defer srv.Close()
	c := New(srv.URL, "cfa_x", nil, "", "")
	data := bytes.Repeat([]byte("x"), ExportChunk+5)
	size, sum, err := c.UploadDatabaseDump(context.Background(), "01JBQ3Z5K8N6T4W2X9Y7R5P3F1", bytes.NewReader(data))
	if err != nil {
		t.Fatal(err)
	}
	want := sha256.Sum256(data)
	if size != int64(len(data)) || sum != hex.EncodeToString(want[:]) || !bytes.Equal(file, data) {
		t.Errorf("size %d, sum %s, the panel has %d bytes", size, sum, len(file))
	}
	path := "PUT /api/agent/v1/database-dumps/01JBQ3Z5K8N6T4W2X9Y7R5P3F1/file?offset="
	if wantRequests := []string{path + "0", path + strconv.Itoa(ExportChunk)}; !slices.Equal(requests, wantRequests) {
		t.Errorf("requests %v", requests)
	}
}
