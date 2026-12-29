package caddy

import (
	"cmp"
	"context"
	"net"
	"slices"
	"strconv"
)

// The S3 endpoint of a storage server (docs/storage.md#the-edge-proxy). The edge proxy has one
// route for the host name of the endpoint. The route sends the requests for each bucket to the
// S3 port of the storage instance that has the bucket. The clients use path-style addresses:
// https://<host name>/<bucket>/<key>.
//
// The route does not keep the customers apart. Caddy matches the paths with no case and after
// it cleans them, and the storage instance gets the path of the request. Each storage instance
// has only the keys of its own customer, so a request that the route sends to the storage
// instance of a different customer gets no access.
//
// The route refuses a request for a bucket that has no signature. This does not depend on the
// access control of SeaweedFS, and it operates also before the job of a bucket sets its public
// access block: no object is public. The route does not change the host or the path of a
// request, because the signature covers them.

// StorageBucket is a bucket and the port of its storage instance on the upstream address.
type StorageBucket struct {
	Name string
	Port int
}

// storageNoBucket is the answer for a path that is not in a bucket of the server, in the form
// of an S3 error.
const storageNoBucket = `<?xml version="1.0" encoding="UTF-8"?>
<Error><Code>NoSuchBucket</Code><Message>The specified bucket does not exist.</Message></Error>
`

// storageNoSignature is the answer for a request for a bucket with no signature, in the form
// of an S3 error.
const storageNoSignature = `<?xml version="1.0" encoding="UTF-8"?>
<Error><Code>AccessDenied</Code><Message>Access Denied. The request has no signature.</Message></Error>
`

// storageSignedQuery matches the raw query of a presigned URL: a query with the parameter that
// makes SeaweedFS check a presigned signature. That parameter is X-Amz-Credential for Signature
// Version 4 and AWSAccessKeyId for Version 2. SeaweedFS reads a request with only
// X-Amz-Signature or Signature as anonymous, so these do not count. The parameter must be
// between "&" characters, and its value must have only valid escapes and no ";". Then the query
// parser of SeaweedFS (Go net/url) also reads the parameter, if the query is not too long
// (storageLongQuery). The matcher reads the raw query, because the query matcher of Caddy does
// not match a query with a raw ";": SeaweedFS accepts such a query, for example
// "X-Amz-SignedHeaders=content-type;host".
const storageSignedQuery = `(^|&)(X-Amz-Credential|AWSAccessKeyId)=([^&%;]|%[0-9A-Fa-f]{2})*(&|$)`

// storageLongQuery matches a raw query with 1000 or more parameters (999 or more "&"). The
// query parser of Go reads no parameter of a query with more than 10000 parameters, so
// SeaweedFS reads such a request as anonymous. A presigned URL has fewer than 20 parameters.
// The pattern starts at the start of the query, so that the regexp engine of Go reads each
// character one time.
const storageLongQuery = `^(?:[^&]*&){999}`

// storageSignedHeader matches the Authorization header that makes SeaweedFS check a
// signature: Signature Version 4 ("AWS4-HMAC-SHA256"), Version 2 ("AWS") or a token
// ("Bearer"). SeaweedFS reads only the first value of the header (Header.Get), and the
// placeholder of Caddy joins the values with ",", so the pattern examines the first value.
// SeaweedFS refuses a request with a different Authorization header, but it reads a PUT with
// "X-Amz-Content-Sha256: STREAMING-UNSIGNED-PAYLOAD-TRAILER" and such a header as anonymous.
const storageSignedHeader = `^(AWS|Bearer)`

// storageFormUpload matches the Content-Type of the form of a browser upload. SeaweedFS sends
// a POST with this Content-Type and no query to the form upload, which checks the signature in
// the body. A POST with a query is a different operation, for example "?delete", and needs a
// signature as each other request.
const storageFormUpload = `^multipart/form-data`

// storageUnsigned gives the route that refuses a request for one of the paths with no
// signature. A request has a signature when it has an Authorization header that SeaweedFS
// checks (storageSignedHeader) or the query of a presigned URL. A preflight request of a
// browser (OPTIONS) has no signature, and the form of a browser upload (POST) has its
// signature in the body: SeaweedFS checks them. The proxy route sends the Authorization header
// (storageKeepHeaders).
func storageUnsigned(paths []string) map[string]any {
	vars := func(placeholder, pattern string) map[string]any {
		return map[string]any{"vars_regexp": map[string]any{placeholder: map[string]any{"pattern": pattern}}}
	}
	presigned := vars("{http.request.uri.query}", storageSignedQuery)
	presigned["not"] = []any{vars("{http.request.uri.query}", storageLongQuery)}
	form := vars("{http.request.header.Content-Type}", storageFormUpload)
	form["method"] = []string{"POST"}
	form["not"] = []any{vars("{http.request.uri.query}", ".")}
	signed := []any{
		map[string]any{"method": []string{"OPTIONS"}},
		form,
		vars("{http.request.header.Authorization}", storageSignedHeader),
		presigned,
	}
	return map[string]any{
		"match": []any{map[string]any{"path": paths, "not": signed}},
		"handle": []any{map[string]any{
			"handler":     "static_response",
			"status_code": 403,
			"headers":     map[string]any{"Content-Type": []string{"application/xml"}},
			"body":        storageNoSignature,
		}},
		"terminal": true,
	}
}

// storageKeepHeaders removes the Connection header of a request before the proxy. The proxy
// removes each header that the Connection header names, for example "Connection:
// Authorization". Then SeaweedFS would get no Authorization header, and it would read the
// request as anonymous after the first route found a signature. The Go server of Caddy has
// already read the Connection header for its own connection.
func storageKeepHeaders() map[string]any {
	return map[string]any{"handler": "headers", "request": map[string]any{"delete": []string{"Connection"}}}
}

// StorageRoute gives the route of the S3 endpoint. The path "/" gives the page, for a browser.
// The buckets are in the order of their names, so that the same buckets give the same route.
// The first route refuses the requests for a bucket that have no signature.
func StorageRoute(id, hostname, page string, buckets []StorageBucket, upstream string) map[string]any {
	sorted := slices.SortedFunc(slices.Values(buckets), func(a, b StorageBucket) int { return cmp.Compare(a.Name, b.Name) })
	routes := make([]any, 0, len(sorted)+3)
	if len(sorted) > 0 {
		paths := make([]string, 0, 2*len(sorted))
		for _, b := range sorted {
			paths = append(paths, "/"+b.Name, "/"+b.Name+"/*")
		}
		routes = append(routes, storageUnsigned(paths))
	}
	for _, b := range sorted {
		routes = append(routes, map[string]any{
			"match": []any{map[string]any{"path": []string{"/" + b.Name, "/" + b.Name + "/*"}}},
			"handle": []any{storageKeepHeaders(), map[string]any{
				"handler":   "reverse_proxy",
				"upstreams": []any{map[string]any{"dial": net.JoinHostPort(upstream, strconv.Itoa(b.Port))}},
				// A storage instance that does not answer gets a short time. The default has
				// no time limit for the body, so that large uploads and downloads work.
				"transport": map[string]any{"protocol": "http", "dial_timeout": "3s"},
			}},
			"terminal": true,
		})
	}
	routes = append(routes,
		map[string]any{
			"match": []any{map[string]any{"path": []string{"/"}}},
			"handle": []any{map[string]any{
				"handler":     "static_response",
				"status_code": 200,
				"headers":     map[string]any{"Content-Type": []string{"text/plain; charset=utf-8"}},
				"body":        noPlaceholders(page),
			}},
			"terminal": true,
		},
		map[string]any{
			"handle": []any{map[string]any{
				"handler":     "static_response",
				"status_code": 404,
				"headers":     map[string]any{"Content-Type": []string{"application/xml"}},
				"body":        storageNoBucket,
			}},
		},
	)
	return map[string]any{
		"@id":      "cf-" + id,
		"match":    []any{hostMatch([]string{hostname})},
		"handle":   []any{logField(id), map[string]any{"handler": "subroute", "routes": routes}},
		"terminal": true,
	}
}

// ApplyStorage sets the route of the S3 endpoint, as Apply does for a website: the
// certificate policy of a local name first, then the route in one request. With no host name,
// it removes the route.
func (c *Client) ApplyStorage(ctx context.Context, id, hostname, page string, buckets []StorageBucket) error {
	if hostname == "" {
		return c.Remove(ctx, id)
	}
	if err := c.applyLocalPolicy(ctx, Site{WebsiteID: id, Hosts: []string{hostname}}); err != nil {
		return err
	}
	return c.put(ctx, "cf-"+id, StorageRoute(id, hostname, page, buckets, c.Upstream))
}
