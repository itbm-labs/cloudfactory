package main

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
)

// extensionsPanel is a panel API with a PostgreSQL database with pgvector and pg_trgm, and a
// MariaDB database. The job of a change fails when the request turns off vector.
func extensionsPanel(t *testing.T, requests *[]map[string]any) *httptest.Server {
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		switch {
		case r.URL.Path == "/api/v1/websites":
			w.Write([]byte(`{"data":[{"id":"W1","name":"shop.example","status":"running"}]}`))
		case r.URL.Path == "/api/v1/websites/W1/databases" && r.Method == http.MethodGet:
			w.Write([]byte(`{"prefix":"u1a2_","databases":[{"id":"D1","engine":"mariadb","name":"u1a2_prod","databaseServerId":"DS1","host":"mariadb.internal","port":3306,"sizeBytes":4096,"extensions":[]},` +
				`{"id":"D2","engine":"postgresql","name":"u1a2_app","databaseServerId":"DS2","host":"postgresql.internal","port":5432,"sizeBytes":8192,"extensions":["pg_trgm","vector"]}],"users":[],` +
				`"servers":[{"id":"DS1","name":"mariadb-1","engine":"mariadb"},{"id":"DS2","name":"postgresql-1","engine":"postgresql"}]}`))
		case r.URL.Path == "/api/v1/websites/W1/databases" && r.Method == http.MethodPost, r.URL.Path == "/api/v1/websites/W1/databases/D2" && r.Method == http.MethodPatch:
			var body map[string]any
			json.NewDecoder(r.Body).Decode(&body)
			*requests = append(*requests, body)
			w.WriteHeader(http.StatusAccepted)
			w.Write([]byte(`{"job":{"id":"J1","title":"Set the extensions of database u1a2_app","state":"queued"}}`))
		case r.URL.Path == "/api/v1/jobs/J1":
			state, msg := "succeeded", "null"
			if last := (*requests)[len(*requests)-1]; last["extensions"] != nil && !strings.Contains(strings.Join(names(last["extensions"]), ","), "vector") {
				state, msg = "failed", `"objects of the database use the extension vector, so the database keeps its extensions: column embedding of table documents depends on type vector. Remove these objects first, then turn off the extension"`
			}
			w.Write([]byte(`{"data":{"id":"J1","title":"Set the extensions of database u1a2_app","state":"` + state + `","steps":["Set extensions"],"step":1,"error":` + msg + `}}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
		}
	}))
}

func names(v any) []string {
	var out []string
	for _, n := range v.([]any) {
		out = append(out, n.(string))
	}
	return out
}

func TestCreateADatabaseWithExtensions(t *testing.T) {
	var requests []map[string]any
	srv := extensionsPanel(t, &requests)
	defer srv.Close()
	a, _ := testApp(srv)
	if err := a.dispatch(context.Background(), []string{"databases", "create", "shop.example", "--engine", "postgresql", "--name", "maps", "--extension", "postgis", "--extension", "vector"}); err != nil {
		t.Fatal(err)
	}
	if err := a.dispatch(context.Background(), []string{"databases", "create", "shop.example", "--name", "shop"}); err != nil {
		t.Fatal(err)
	}
	if len(requests) != 2 || !reflect.DeepEqual(requests[0]["extensions"], []any{"postgis", "vector"}) {
		t.Errorf("requests = %v", requests)
	}
	// With no flag, the request has no list.
	if _, ok := requests[1]["extensions"]; ok {
		t.Errorf("request = %v", requests[1])
	}
}

func TestDatabaseExtensions(t *testing.T) {
	var requests []map[string]any
	srv := extensionsPanel(t, &requests)
	defer srv.Close()
	a, out := testApp(srv)

	// The list has the column of the extensions when a database has extensions.
	if err := a.dispatch(context.Background(), []string{"databases", "list", "shop.example"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 4 || strings.Join(strings.Fields(lines[1]), " ") != "NAME ENGINE DATABASESERVER HOST PORT SIZEBYTES EXTENSIONS ID" ||
		strings.Join(strings.Fields(lines[2]), " ") != "u1a2_prod mariadb mariadb-1 mariadb.internal 3306 4096 - D1" ||
		strings.Join(strings.Fields(lines[3]), " ") != "u1a2_app postgresql postgresql-1 postgresql.internal 5432 8192 pg_trgm,vector D2" {
		t.Errorf("output:\n%s", out)
	}

	// With no flags, the command shows the extensions.
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"databases", "extensions", "shop.example", "app"}); err != nil {
		t.Fatal(err)
	}
	if out.String() != "pg_trgm\nvector\n" {
		t.Errorf("output:\n%s", out)
	}

	// The request has the full list.
	out.Reset()
	if err := a.dispatch(context.Background(), []string{"databases", "extensions", "shop.example", "app", "--extension", "vector", "--extension", "postgis"}); err != nil {
		t.Fatal(err)
	}
	if !reflect.DeepEqual(requests[0], map[string]any{"extensions": []any{"vector", "postgis"}}) || !strings.Contains(out.String(), "complete") {
		t.Errorf("request = %v, output:\n%s", requests, out)
	}

	// --none sends an empty list. The job fails when objects use an extension.
	err := a.dispatch(context.Background(), []string{"databases", "extensions", "shop.example", "app", "--none"})
	if !reflect.DeepEqual(requests[1], map[string]any{"extensions": []any{}}) {
		t.Errorf("request = %v", requests[1])
	}
	if err == nil || !strings.Contains(err.Error(), "objects of the database use the extension vector") {
		t.Errorf("err = %v", err)
	}

	for _, c := range []struct {
		args []string
		want string
	}{
		{[]string{"prod", "--extension", "vector"}, "only a PostgreSQL database has extensions"},
		{[]string{"app", "--extension", "vector", "--none"}, "not the two"},
		{[]string{}, "give a website and a database"},
	} {
		if err := a.dispatch(context.Background(), append([]string{"databases", "extensions", "shop.example"}, c.args...)); err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%v: err = %v", c.args, err)
		}
	}
	if len(requests) != 2 {
		t.Errorf("requests = %v", requests)
	}
}
