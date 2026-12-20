package caddy

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/textproto"
	"regexp"
	"slices"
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
	if len(routes) != 5 {
		t.Fatalf("routes = %d, want 5", len(routes))
	}
	// The first route refuses the requests for a bucket with no signature.
	b, _ = json.Marshal(routes[0])
	body, _ := json.Marshal(storageNoSignature)
	pattern, _ := json.Marshal(storageSignedQuery)
	long, _ := json.Marshal(storageLongQuery)
	if want := `{"handle":[{"body":` + string(body) + `,"handler":"static_response","headers":{"Content-Type":["application/xml"]},"status_code":403}],` +
		`"match":[{"not":[{"method":["OPTIONS"]},` +
		`{"method":["POST"],"not":[{"vars_regexp":{"{http.request.uri.query}":{"pattern":"."}}}],"vars_regexp":{"{http.request.header.Content-Type}":{"pattern":"^multipart/form-data"}}},` +
		`{"vars_regexp":{"{http.request.header.Authorization}":{"pattern":"^(AWS|Bearer)"}}},` +
		`{"not":[{"vars_regexp":{"{http.request.uri.query}":{"pattern":` + string(long) + `}}}],"vars_regexp":{"{http.request.uri.query}":{"pattern":` + string(pattern) + `}}}],` +
		`"path":["/acme-media","/acme-media/*","/photos","/photos/*"]}],"terminal":true}`; string(b) != want {
		t.Errorf("first route:\n got %s\nwant %s", b, want)
	}
	for i, want := range []struct{ path, dial string }{
		{`["/acme-media","/acme-media/*"]`, "169.254.77.1:18000"},
		{`["/photos","/photos/*"]`, "169.254.77.1:18001"},
	} {
		b, _ := json.Marshal(routes[i+1])
		s := string(b)
		for _, part := range []string{`"path":` + want.path, `"handle":[{"handler":"headers","request":{"delete":["Connection"]}},{"handler":"reverse_proxy"`, `"dial":"` + want.dial + `"`, `"dial_timeout":"3s"`, `"terminal":true`} {
			if !strings.Contains(s, part) {
				t.Errorf("route %d has no %s: %s", i, part, s)
			}
		}
	}
	b, _ = json.Marshal(routes[3])
	if !strings.Contains(string(b), `"path":["/"]`) || !strings.Contains(string(b), `"body":"S3 endpoint\n"`) || !strings.Contains(string(b), `"status_code":200`) {
		t.Errorf("page route = %s", b)
	}
	b, _ = json.Marshal(routes[4])
	if strings.Contains(string(b), `"match"`) || !strings.Contains(string(b), `"status_code":404`) || !strings.Contains(string(b), "NoSuchBucket") {
		t.Errorf("last route = %s", b)
	}
}

// The route of the S3 endpoint refuses a request for a bucket with no signature. It sends a
// request with a signature in the Authorization header or in the query, a preflight request
// and a form upload to the storage instance. The test reads the matchers as Caddy does
// (modules http.matchers.not, method, vars_regexp and path).
func TestStorageRouteRefusesRequestsWithNoSignature(t *testing.T) {
	route := StorageRoute("storage", "s3.example.com", "S3 endpoint\n", []StorageBucket{{Name: "photos", Port: 18000}}, "169.254.77.1")
	b, _ := json.Marshal(route["handle"].([]any)[1].(map[string]any)["routes"])
	var routes []struct {
		Match  []map[string]json.RawMessage `json:"match"`
		Handle []map[string]any             `json:"handle"`
	}
	if err := json.Unmarshal(b, &routes); err != nil {
		t.Fatal(err)
	}
	// answer gives the last handler of the first route that matches a request.
	answer := func(method, target string, header map[string]string) string {
		r := httptest.NewRequest(method, "https://s3.example.com"+target, nil)
		for k, v := range header {
			r.Header.Set(k, v)
		}
		for _, route := range routes {
			if len(route.Match) == 0 || matchSets(t, route.Match, r) {
				h := route.Handle[len(route.Handle)-1]
				if h["handler"] == "static_response" {
					return fmt.Sprintf("%v", h["status_code"])
				}
				return fmt.Sprint(h["handler"])
			}
		}
		return "none"
	}
	for _, c := range []struct {
		method, target string
		header         map[string]string
		want           string
	}{
		{"GET", "/photos/a.jpg", nil, "403"},
		{"HEAD", "/photos/a.jpg", nil, "403"},
		{"PUT", "/photos/a.jpg", nil, "403"},
		{"DELETE", "/photos", nil, "403"},
		{"GET", "/photos?list-type=2", nil, "403"},
		{"GET", "/photos/a.jpg?X-Amz-Algorithm=AWS4-HMAC-SHA256", nil, "403"},
		{"GET", "/photos/a.jpg", map[string]string{"Authorization": "AWS4-HMAC-SHA256 Credential=CF0123456789ABCDEFGH/20260101/us-east-1/s3/aws4_request"}, "reverse_proxy"},
		{"GET", "/photos/a.jpg?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=CF0123456789ABCDEFGH%2F20260101%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Signature=00ff", nil, "reverse_proxy"},
		{"GET", "/photos/a.jpg?X-Amz-SignedHeaders=content-type;host&X-Amz-Credential=CF0123456789ABCDEFGH%2F20260101%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Signature=00ff", nil, "reverse_proxy"},
		{"GET", "/photos/a.jpg?AWSAccessKeyId=CF0123456789ABCDEFGH&Signature=x&Expires=1", nil, "reverse_proxy"},
		{"GET", "/photos/a.jpg?X-Amz-Credential=", nil, "reverse_proxy"},
		{"GET", "/photos/a.jpg?X-Amz-Credential=a" + strings.Repeat("&", 998), nil, "reverse_proxy"},
		// SeaweedFS reads these requests as anonymous: they have no parameter that it checks, or
		// the query parser of SeaweedFS ignores the parameter.
		{"PUT", "/photos/a.jpg?X-Amz-Signature=00ff", nil, "403"},
		{"GET", "/photos/a.jpg?Signature=00ff", nil, "403"},
		{"GET", "/photos/a.jpg?X-Amz-Credential=%zz", nil, "403"},
		{"GET", "/photos/a.jpg?x-amz-credential=CF0123456789ABCDEFGH", nil, "403"},
		{"GET", "/photos/a.jpg?a=1;X-Amz-Credential=CF0123456789ABCDEFGH", nil, "403"},
		{"GET", "/photos/a.jpg?X-Amz-Credential=a;b", nil, "403"},
		{"GET", "/photos/a.jpg?NoX-Amz-Credential=CF0123456789ABCDEFGH", nil, "403"},
		// The query parser of Go reads no parameter of a query with more than 10000 parameters.
		{"GET", "/photos/a.jpg?X-Amz-Credential=a" + strings.Repeat("&", 999), nil, "403"},
		{"GET", "/photos/a.jpg?X-Amz-Credential=a" + strings.Repeat("&", 10000), nil, "403"},
		{"GET", "/photos/a.jpg?" + strings.Repeat("&", 10000) + "X-Amz-Credential=a", nil, "403"},
		// SeaweedFS checks only an Authorization header of Signature Version 4 or 2, or a token.
		// It refuses a different header, but it reads an unsigned streaming upload with such a
		// header as anonymous.
		{"GET", "/photos/a.jpg", map[string]string{"Authorization": "AWS CF0123456789ABCDEFGH:c2lnbmF0dXJl"}, "reverse_proxy"},
		{"GET", "/photos/a.jpg", map[string]string{"Authorization": "Bearer eyJhbGciOi"}, "reverse_proxy"},
		{"GET", "/photos/a.jpg", map[string]string{"Authorization": ""}, "403"},
		{"GET", "/photos/a.jpg", map[string]string{"Authorization": "aws4-hmac-sha256 Credential=CF0123456789ABCDEFGH"}, "403"},
		{"PUT", "/photos/a.jpg", map[string]string{"Authorization": "x", "X-Amz-Content-Sha256": "STREAMING-UNSIGNED-PAYLOAD-TRAILER"}, "403"},
		{"PUT", "/photos/a.jpg", map[string]string{"Authorization": "AWS4-HMAC-SHA256 Credential=CF0123456789ABCDEFGH/20260101/us-east-1/s3/aws4_request", "X-Amz-Content-Sha256": "STREAMING-UNSIGNED-PAYLOAD-TRAILER"}, "reverse_proxy"},
		{"OPTIONS", "/photos/a.jpg", map[string]string{"Origin": "https://panel.example.com"}, "reverse_proxy"},
		// Only the form of a browser upload has its signature in the body.
		{"POST", "/photos", map[string]string{"Content-Type": "multipart/form-data; boundary=x"}, "reverse_proxy"},
		{"POST", "/photos", nil, "403"},
		{"POST", "/photos?delete", map[string]string{"Content-Type": "multipart/form-data; boundary=x"}, "403"},
		{"POST", "/photos/a.jpg?uploads", nil, "403"},
		{"POST", "/photos/a.jpg?uploads", map[string]string{"Authorization": "AWS4-HMAC-SHA256 Credential=CF0123456789ABCDEFGH/20260101/us-east-1/s3/aws4_request"}, "reverse_proxy"},
		{"GET", "/", nil, "200"},
		{"GET", "/other/a.jpg", nil, "404"},
	} {
		if got := answer(c.method, c.target, c.header); got != c.want {
			target := c.target
			if len(target) > 80 {
				target = fmt.Sprintf("%s... (%d characters)", target[:80], len(target))
			}
			t.Errorf("%s %s %v: %s, want %s", c.method, target, c.header, got, c.want)
		}
	}
}

// matchSets reads matcher sets as Caddy does: the sets are OR'ed, and the matchers of one set
// are AND'ed. It knows only the matchers of the S3 endpoint.
func matchSets(t *testing.T, sets []map[string]json.RawMessage, r *http.Request) bool {
	t.Helper()
	for _, set := range sets {
		ok := true
		for name, raw := range set {
			switch name {
			case "path":
				var paths []string
				_ = json.Unmarshal(raw, &paths)
				ok = ok && slices.ContainsFunc(paths, func(p string) bool {
					prefix, wild := strings.CutSuffix(p, "*")
					return r.URL.Path == p || wild && strings.HasPrefix(r.URL.Path, prefix)
				})
			case "method":
				var methods []string
				_ = json.Unmarshal(raw, &methods)
				ok = ok && slices.Contains(methods, r.Method)
			case "vars_regexp":
				// The placeholders of Caddy: the raw query, and the values of a request header
				// joined with ",". Caddy matches when one of the keys matches.
				var vars map[string]struct {
					Pattern string `json:"pattern"`
				}
				_ = json.Unmarshal(raw, &vars)
				if len(vars) != 1 {
					t.Fatalf("the test knows only one key in a vars_regexp matcher: %s", raw)
				}
				for key, v := range vars {
					var value string
					if key == "{http.request.uri.query}" {
						value = r.URL.RawQuery
					} else if field, found := strings.CutPrefix(key, "{http.request.header."); found {
						value = strings.Join(r.Header[http.CanonicalHeaderKey(strings.TrimSuffix(field, "}"))], ",")
					} else {
						t.Fatalf("the test does not know the vars_regexp matcher %s", raw)
					}
					ok = ok && regexp.MustCompile(v.Pattern).MatchString(value)
				}
			case "not":
				var not []map[string]json.RawMessage
				_ = json.Unmarshal(raw, &not)
				ok = ok && !matchSets(t, not, r)
			default:
				t.Fatalf("the test does not know the matcher %s", name)
			}
		}
		if ok {
			return true
		}
	}
	return false
}

// The proxy removes each header that the Connection header names. The proxy route removes the
// Connection header first, so that the storage instance gets the Authorization header that the
// first route found. The test does what Caddy does: the headers handler, then the proxy.
func TestStorageRouteSendsTheAuthorizationHeader(t *testing.T) {
	route := StorageRoute("storage", "s3.example.com", "S3 endpoint\n", []StorageBucket{{Name: "photos", Port: 18000}}, "169.254.77.1")
	b, _ := json.Marshal(route["handle"].([]any)[1].(map[string]any)["routes"].([]any)[1])
	var proxy struct {
		Handle []struct {
			Handler string `json:"handler"`
			Request struct {
				Delete []string `json:"delete"`
			} `json:"request"`
		} `json:"handle"`
	}
	if err := json.Unmarshal(b, &proxy); err != nil {
		t.Fatal(err)
	}
	h := http.Header{"Authorization": {"AWS4-HMAC-SHA256 Credential=CF0123456789ABCDEFGH/20260101/us-east-1/s3/aws4_request"}, "Connection": {"keep-alive, Authorization"}}
	for _, handler := range proxy.Handle {
		switch handler.Handler {
		case "headers":
			for _, field := range handler.Request.Delete {
				h.Del(field)
			}
		case "reverse_proxy":
			// removeConnectionHeaders of Caddy.
			for _, f := range h["Connection"] {
				for _, sf := range strings.Split(f, ",") {
					if sf = textproto.TrimString(sf); sf != "" {
						h.Del(sf)
					}
				}
			}
		default:
			t.Fatalf("the test does not know the handler %s", handler.Handler)
		}
	}
	if h.Get("Authorization") == "" {
		t.Errorf("the storage instance gets no Authorization header: %v", h)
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
