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

// StorageRoute gives the route of the S3 endpoint. The path "/" gives the page, for a browser.
// The buckets are in the order of their names, so that the same buckets give the same route.
func StorageRoute(id, hostname, page string, buckets []StorageBucket, upstream string) map[string]any {
	sorted := slices.SortedFunc(slices.Values(buckets), func(a, b StorageBucket) int { return cmp.Compare(a.Name, b.Name) })
	routes := make([]any, 0, len(sorted)+2)
	for _, b := range sorted {
		routes = append(routes, map[string]any{
			"match": []any{map[string]any{"path": []string{"/" + b.Name, "/" + b.Name + "/*"}}},
			"handle": []any{map[string]any{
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
				"body":        page,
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
