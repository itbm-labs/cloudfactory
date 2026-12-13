package main

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// storageObjects manages the objects of a bucket (docs/storage.md). The panel sends each
// request to the bucket with its own key. A link is a presigned URL: anyone with the link can
// download or upload the object until the link expires. The command does not download or
// upload. It only shows the link.
func (a *app) storageObjects(ctx context.Context, args []string) error {
	sub, args := storageSub(args)
	switch sub {
	case "list", "ls":
		ref, rest, err := storageArg(args, "a bucket")
		if err != nil {
			return err
		}
		fs := a.storageFlagSet("list")
		prefix := fs.String("prefix", "", "show only the keys that start with PREFIX. Use photos/ to show the folder photos.")
		if err := parseStorageFlags(fs, rest); err != nil {
			return err
		}
		b, err := a.storageBucket(ctx, ref)
		if err != nil {
			return err
		}
		return a.storageObjectList(ctx, b, *prefix)
	case "link":
		ref, rest, err := storageArg(args, "a bucket")
		if err != nil {
			return err
		}
		key, rest, err := storageArg(rest, "an object key")
		if err != nil {
			return err
		}
		fs := a.storageFlagSet("link")
		put := fs.Bool("put", false, "make a link that uploads the object, not a link that downloads it")
		expires := fs.String("expires", "", "the time until the link expires: 1m to 7d, for example 15m, 1h or 7d. The default is 15m.")
		if err := parseStorageFlags(fs, rest); err != nil {
			return err
		}
		body := map[string]any{"key": key, "method": "get"}
		if *put {
			body["method"] = "put"
		}
		// With no --expires, the panel uses 15 minutes.
		if *expires != "" {
			seconds, err := linkSeconds(*expires)
			if err != nil {
				return err
			}
			body["expiresIn"] = seconds
		}
		b, err := a.storageBucket(ctx, ref)
		if err != nil {
			return err
		}
		var link struct {
			URL       string `json:"url"`
			Method    string `json:"method"`
			ExpiresAt string `json:"expiresAt"`
		}
		if err := a.api.Do(ctx, http.MethodPost, storageBucketPath(b)+"/links", nil, body, &link); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(link)
		}
		// Only the link goes to stdout, so that a script can use it.
		fmt.Fprintln(a.out, link.URL)
		if link.Method == "put" {
			fmt.Fprintf(a.err, "Anyone with the link can upload the object %s until %s. Send the file with an HTTP PUT request, for example: curl -T FILE 'URL'\n", key, link.ExpiresAt)
		} else {
			fmt.Fprintf(a.err, "Anyone with the link can download the object %s until %s.\n", key, link.ExpiresAt)
		}
		return nil
	case "delete", "rm":
		ref, rest, err := storageArg(args, "a bucket")
		if err != nil {
			return err
		}
		key, rest, err := storageArg(rest, "an object key")
		if err != nil {
			return err
		}
		if err := parseStorageFlags(a.storageFlagSet(sub), rest); err != nil {
			return err
		}
		b, err := a.storageBucket(ctx, ref)
		if err != nil {
			return err
		}
		return a.change(ctx, http.MethodDelete, storageBucketPath(b)+"/objects", map[string]any{"key": key})
	}
	return fmt.Errorf("unknown command storage objects %s; see cf help", sub)
}

// storageObjectList shows the folders and the objects of a bucket. It reads each page of the
// list.
func (a *app) storageObjectList(ctx context.Context, b map[string]any, prefix string) error {
	type object struct {
		Key          string `json:"key"`
		Size         int64  `json:"size"`
		LastModified string `json:"lastModified"`
		ETag         string `json:"etag"`
	}
	all := struct {
		Data      []object `json:"data"`
		Prefixes  []string `json:"prefixes"`
		NextToken *string  `json:"nextToken"`
	}{Data: []object{}, Prefixes: []string{}}
	token := ""
	for {
		q := url.Values{}
		if prefix != "" {
			q.Set("prefix", prefix)
		}
		if token != "" {
			q.Set("token", token)
		}
		var page struct {
			Data      []object `json:"data"`
			Prefixes  []string `json:"prefixes"`
			NextToken *string  `json:"nextToken"`
		}
		if err := a.api.Do(ctx, http.MethodGet, storageBucketPath(b)+"/objects", q, nil, &page); err != nil {
			return err
		}
		all.Data = append(all.Data, page.Data...)
		all.Prefixes = append(all.Prefixes, page.Prefixes...)
		if page.NextToken == nil || *page.NextToken == "" {
			break
		}
		// The same token again gives the same page again, and the command does not stop.
		if *page.NextToken == token {
			return errors.New("the panel gave the same page of the list two times")
		}
		token = *page.NextToken
	}
	if a.json {
		return a.printJSON(all)
	}
	if len(all.Data) == 0 && len(all.Prefixes) == 0 {
		if prefix == "" {
			fmt.Fprintf(a.out, "The bucket %s has no objects.\n", cell(b["name"]))
		} else {
			fmt.Fprintf(a.out, "The bucket %s has no objects that start with %s.\n", cell(b["name"]), prefix)
		}
		return nil
	}
	// The folders come first. A folder has no size and no date.
	rows := make([]map[string]any, 0, len(all.Prefixes)+len(all.Data))
	for _, p := range all.Prefixes {
		rows = append(rows, map[string]any{"key": p})
	}
	for _, o := range all.Data {
		rows = append(rows, map[string]any{"size": size(float64(o.Size)), "modified": o.LastModified, "key": o.Key})
	}
	a.table(rows, []string{"size", "modified", "key"})
	return nil
}

// storageBucket gives a bucket from its name or its ID.
func (a *app) storageBucket(ctx context.Context, ref string) (map[string]any, error) {
	buckets, err := client.All[map[string]any](ctx, a.api, "/storage-buckets", nil)
	if err != nil {
		return nil, err
	}
	return findStorageBucket(buckets, ref)
}

// storageBucketPath gives the API path of a bucket.
func storageBucketPath(b map[string]any) string {
	return "/storage-buckets/" + url.PathEscape(cell(b["id"]))
}

// linkSeconds reads the time until a link expires: a duration such as 15m or 1h, or a number
// of days such as 7d. The panel accepts 1 minute to 7 days.
func linkSeconds(v string) (int, error) {
	if days, ok := strings.CutSuffix(v, "d"); ok {
		if n, err := strconv.Atoi(days); err == nil && n >= 1 && n <= 7 {
			return n * 24 * 60 * 60, nil
		}
	} else if d, err := time.ParseDuration(v); err == nil && d >= time.Minute && d <= 7*24*time.Hour && d%time.Second == 0 {
		return int(d / time.Second), nil
	}
	return 0, fmt.Errorf("--expires %s: give a time from 1m to 7d, for example 15m, 1h or 7d", v)
}
