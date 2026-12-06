package caddy

import (
	"context"
	"encoding/json"
	"net/http/httptest"
	"strings"
	"testing"
)

// The route of the S3 endpoint sends each bucket to the port of its storage instance. The
// buckets are in the order of their names, the path "/" gives the page and all other paths get
// an S3 error.
func TestStorageRouteSendsEachBucketToItsStorageInstance(t *testing.T) {
	route := StorageRoute("storage", "s3.example.com", "S3 endpoint\n", []StorageBucket{
		{Name: "photos", Port: 18001},
		{Name: "acme-media", Port: 18000},
	}, "169.254.77.1")
	if route["@id"] != "cf-storage" || route["terminal"] != true {
		t.Errorf("route = %v", route)
	}
	b, _ := json.Marshal(route["match"])
	if string(b) != `[{`+plainHostJSON+`"host":["s3.example.com"]}]` {
		t.Errorf("match = %s", b)
	}
	handle := route["handle"].([]any)
	b, _ = json.Marshal(handle[0])
	if string(b) != `{"early":true,"handler":"log_append","key":"cf_website","value":"storage"}` {
		t.Errorf("first handler = %s", b)
	}
	routes := handle[1].(map[string]any)["routes"].([]any)
	if len(routes) != 4 {
		t.Fatalf("routes = %d, want 4", len(routes))
	}
	for i, want := range []struct{ path, dial string }{
		{`["/acme-media","/acme-media/*"]`, "169.254.77.1:18000"},
		{`["/photos","/photos/*"]`, "169.254.77.1:18001"},
	} {
		b, _ := json.Marshal(routes[i])
		s := string(b)
		for _, part := range []string{`"path":` + want.path, `"dial":"` + want.dial + `"`, `"dial_timeout":"3s"`, `"terminal":true`} {
			if !strings.Contains(s, part) {
				t.Errorf("route %d has no %s: %s", i, part, s)
			}
		}
	}
	b, _ = json.Marshal(routes[2])
	if !strings.Contains(string(b), `"path":["/"]`) || !strings.Contains(string(b), `"body":"S3 endpoint\n"`) || !strings.Contains(string(b), `"status_code":200`) {
		t.Errorf("page route = %s", b)
	}
	b, _ = json.Marshal(routes[3])
	if strings.Contains(string(b), `"match"`) || !strings.Contains(string(b), `"status_code":404`) || !strings.Contains(string(b), "NoSuchBucket") {
		t.Errorf("last route = %s", b)
	}
}

// A server with no buckets has the page and the S3 error only.
func TestStorageRouteWithNoBuckets(t *testing.T) {
	route := StorageRoute("storage", "s3.example.com", "S3 endpoint\n", nil, "169.254.77.1")
	routes := route["handle"].([]any)[1].(map[string]any)["routes"].([]any)
	b, _ := json.Marshal(routes)
	if len(routes) != 2 || strings.Contains(string(b), "reverse_proxy") {
		t.Errorf("routes = %s", b)
	}
}

// A change of the buckets replaces the route in one request. With no host name, the route goes.
func TestApplyStorageReplacesTheRouteWithNoGap(t *testing.T) {
	fake := &fakeCaddy{loaded: true}
	srv := httptest.NewServer(fake)
	defer srv.Close()
	c := New(srv.URL)
	ctx := context.Background()

	if err := c.ApplyStorage(ctx, "storage", "s3.example.com", "S3 endpoint\n", nil); err != nil {
		t.Fatal(err)
	}
	fake.calls = nil
	if err := c.ApplyStorage(ctx, "storage", "s3.example.com", "S3 endpoint\n", []StorageBucket{{Name: "photos", Port: 18000}}); err != nil {
		t.Fatal(err)
	}
	for _, call := range fake.calls {
		if call == "DELETE /id/cf-storage" || strings.HasPrefix(call, "POST /config/apps/http/servers/edge/routes") {
			t.Errorf("the route was removed and added again: %v", fake.calls)
		}
	}
	b, _ := json.Marshal(fake.routes)
	if len(fake.routes) != 1 || !strings.Contains(string(b), "169.254.77.1:18000") {
		t.Errorf("routes = %s", b)
	}
	if err := c.ApplyStorage(ctx, "storage", "", "", nil); err != nil || len(fake.routes) != 0 {
		t.Fatalf("ApplyStorage with no host name: %v, routes=%d", err, len(fake.routes))
	}
}
