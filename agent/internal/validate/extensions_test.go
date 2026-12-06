package validate

import (
	"slices"
	"strings"
	"testing"
)

func TestPostgresExtension(t *testing.T) {
	for _, ok := range []string{"btree_gin", "pg_trgm", "postgis", "uuid-ossp", "vector"} {
		if err := PostgresExtension(ok); err != nil {
			t.Errorf("%s: %v", ok, err)
		}
	}
	// A name of the image that a user cannot turn on, a name with a quote, and a name with
	// a different case are not valid.
	for _, bad := range []string{"", "plpgsql", "adminpack", "dblink", "file_fdw", `vector"; DROP DATABASE x; --`, "Vector", "postgis_topology", " vector"} {
		if err := PostgresExtension(bad); err == nil {
			t.Errorf("%q was accepted", bad)
		}
	}
}

// The agent puts each name between double quotes in SQL, and a dump option takes the names.
func TestPostgresExtensionsAreSafeInSQL(t *testing.T) {
	names := PostgresExtensions()
	if len(names) == 0 || !slices.IsSorted(names) {
		t.Fatalf("the set is empty or not in alphabetical order: %v", names)
	}
	for _, n := range names {
		if strings.ContainsAny(n, "\"'\\ ;\n") {
			t.Errorf("%q cannot go into SQL", n)
		}
	}
	names[0] = "changed"
	if PostgresExtensions()[0] == "changed" {
		t.Error("the caller changed the set")
	}
}
