package main

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"strings"
)

// storageBucketCors shows or changes the CORS origins of a bucket: the origins that can send
// requests to the bucket from a browser (docs/storage.md). The panel always adds the origin of
// the web panel, so that the bucket browser of the panel works. It does not store it.
func (a *app) storageBucketCors(ctx context.Context, args []string) error {
	ref, rest, err := storageArg(args, "a bucket")
	if err != nil {
		return err
	}
	fs := a.storageFlagSet("cors")
	var origin multi
	fs.Var(&origin, "origin", "an origin such as https://shop.example.com or https://*.example.com. You can give it more than one time. The list replaces the origins of the bucket.")
	clearAll := fs.Bool("clear", false, "remove all the origins of the bucket")
	if err := parseStorageFlags(fs, rest); err != nil {
		return err
	}
	if len(origin) > 0 && *clearAll {
		return errors.New("give --origin or --clear, not the two")
	}
	b, err := a.storageBucket(ctx, ref)
	if err != nil {
		return err
	}
	if len(origin) > 0 || *clearAll {
		return a.change(ctx, http.MethodPatch, storageBucketPath(b), map[string]any{"corsOrigins": corsOrigins(origin)})
	}
	// With no flags, the command shows the origins.
	list := corsOrigins(nil)
	values, _ := b["corsOrigins"].([]any)
	for _, v := range values {
		if s, ok := v.(string); ok {
			list = append(list, s)
		}
	}
	if a.json {
		return a.printJSON(map[string]any{"corsOrigins": list})
	}
	if len(list) == 0 {
		fmt.Fprintf(a.out, "The bucket %s has no CORS origins. Only the bucket browser of the panel can send requests to it from a browser.\n", cell(b["name"]))
		return nil
	}
	for _, o := range list {
		fmt.Fprintln(a.out, o)
	}
	return nil
}

// corsOrigins gives the origins in lower case, with no slash at the end and with no
// duplicates. A browser sends an origin in this form. No origins give an empty list, not null.
func corsOrigins(values []string) []string {
	out := []string{}
	seen := map[string]bool{}
	for _, v := range values {
		o := strings.ToLower(strings.TrimSuffix(strings.TrimSpace(v), "/"))
		if !seen[o] {
			seen[o] = true
			out = append(out, o)
		}
	}
	return out
}
