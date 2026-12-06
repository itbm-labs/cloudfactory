package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"strings"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// storageBuckets manages the S3 buckets of the customers (docs/storage.md#buckets). The plan of
// the customer limits the number of buckets. The first bucket of a customer also makes its
// storage instance. A bucket name is unique on all storage servers.
func (a *app) storageBuckets(ctx context.Context, args []string) error {
	sub, args := storageSub(args)
	switch sub {
	case "list", "ls":
		fs := a.storageFlagSet("list")
		scope := storageScope(fs, "show the buckets of")
		if err := parseStorageFlags(fs, args); err != nil {
			return err
		}
		q := url.Values{}
		for k, v := range scope() {
			q.Set(k, v)
		}
		rows, err := client.All[map[string]any](ctx, a.api, "/storage-buckets", q)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(rows)
		}
		a.table(rows, []string{"name", "status", "url", "serverName", "customerId", "id"})
		return nil
	case "create":
		name, rest, err := storageArg(args, "a bucket name")
		if err != nil {
			return err
		}
		fs := a.storageFlagSet("create")
		scope := storageScope(fs, "make the bucket for")
		if err := parseStorageFlags(fs, rest); err != nil {
			return err
		}
		body := map[string]any{"name": name}
		for k, v := range scope() {
			body[k] = v
		}
		var out map[string]json.RawMessage
		if err := a.api.Do(ctx, http.MethodPost, "/storage-buckets", nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		// A null field gives "".
		var b struct {
			Name       string `json:"name"`
			URL        string `json:"url"`
			ServerName string `json:"serverName"`
		}
		json.Unmarshal(out["storageBucket"], &b)
		if notNull(out["storageInstance"]) {
			fmt.Fprintf(a.out, "This is the first bucket of the customer. The panel also makes its storage instance on %s.\n", b.ServerName)
		}
		if b.URL != "" {
			fmt.Fprintf(a.out, "Bucket %s: %s\n", b.Name, b.URL)
		}
		// The agent makes the storage instance first, and then the bucket.
		return a.storageJobs(ctx, out["instanceJob"], out["job"])
	case "cors":
		return a.storageBucketCors(ctx, args)
	case "retry", "delete", "rm":
		ref, rest, err := storageArg(args, "a bucket")
		if err != nil {
			return err
		}
		if err := parseStorageFlags(a.storageFlagSet(sub), rest); err != nil {
			return err
		}
		buckets, err := client.All[map[string]any](ctx, a.api, "/storage-buckets", nil)
		if err != nil {
			return err
		}
		b, err := findStorageBucket(buckets, ref)
		if err != nil {
			return err
		}
		path := "/storage-buckets/" + url.PathEscape(cell(b["id"]))
		if sub == "retry" {
			return a.change(ctx, http.MethodPost, path+"/retry", nil)
		}
		return a.change(ctx, http.MethodDelete, path, nil)
	}
	return fmt.Errorf("unknown command storage buckets %s; see cf help", sub)
}

// storageKeys manages the S3 keys of the customers (docs/storage.md#the-keys). A key can use
// only the buckets of its grants. The panel shows the secret key of a key one time only.
func (a *app) storageKeys(ctx context.Context, args []string) error {
	sub, args := storageSub(args)
	switch sub {
	case "list", "ls":
		fs := a.storageFlagSet("list")
		scope := storageScope(fs, "show the keys of")
		if err := parseStorageFlags(fs, args); err != nil {
			return err
		}
		q := url.Values{}
		for k, v := range scope() {
			q.Set(k, v)
		}
		rows, err := client.All[map[string]any](ctx, a.api, "/storage-keys", q)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(rows)
		}
		table := make([]map[string]any, 0, len(rows))
		for _, k := range rows {
			table = append(table, map[string]any{"name": k["name"], "accessKey": k["accessKey"], "status": k["status"], "grants": grantsText(k["grants"]), "customerId": k["customerId"], "id": k["id"]})
		}
		a.table(table, []string{"name", "accessKey", "status", "grants", "customerId", "id"})
		return nil
	case "create":
		name, rest, err := storageArg(args, "a key name")
		if err != nil {
			return err
		}
		fs := a.storageFlagSet("create")
		scope := storageScope(fs, "make the key for")
		var grant multi
		fs.Var(&grant, "grant", "BUCKET=read or BUCKET=write. BUCKET is a bucket name or ID. You can give it more than one time.")
		if err := parseStorageFlags(fs, rest); err != nil {
			return err
		}
		grants, err := a.storageGrants(ctx, grant)
		if err != nil {
			return err
		}
		body := map[string]any{"name": name, "grants": grants}
		for k, v := range scope() {
			body[k] = v
		}
		var out map[string]json.RawMessage
		if err := a.api.Do(ctx, http.MethodPost, "/storage-keys", nil, body, &out); err != nil {
			return err
		}
		if a.json {
			if err := a.printJSON(out); err != nil {
				return err
			}
			fmt.Fprintln(a.err, "Copy the secret key now. The panel shows the secret key only one time.")
			return nil
		}
		var k map[string]any
		var secret string
		json.Unmarshal(out["storageKey"], &k)
		json.Unmarshal(out["secretKey"], &secret)
		fmt.Fprintf(a.out, "Endpoint:   %s\nRegion:     %s\nAccess key: %s\nSecret key: %s\n", cell(k["endpoint"]), cell(k["region"]), cell(k["accessKey"]), secret)
		fmt.Fprintln(a.err, "Copy the secret key now. The panel shows the secret key only one time.")
		return a.storageJobs(ctx, out["job"])
	case "get", "retry", "delete", "rm":
		ref, rest, err := storageArg(args, "a key")
		if err != nil {
			return err
		}
		if err := parseStorageFlags(a.storageFlagSet(sub), rest); err != nil {
			return err
		}
		k, err := a.findStorageKey(ctx, ref)
		if err != nil {
			return err
		}
		path := "/storage-keys/" + url.PathEscape(cell(k["id"]))
		switch sub {
		case "retry":
			return a.change(ctx, http.MethodPost, path+"/retry", nil)
		case "delete", "rm":
			return a.change(ctx, http.MethodDelete, path, nil)
		}
		if a.json {
			return a.printJSON(k)
		}
		fmt.Fprintf(a.out, "ID:         %s\nName:       %s\nStatus:     %s\nCustomer:   %s\nEndpoint:   %s\nRegion:     %s\nAccess key: %s\nGrants:     %s\n",
			cell(k["id"]), cell(k["name"]), cell(k["status"]), cell(k["customerId"]), cell(k["endpoint"]), cell(k["region"]), cell(k["accessKey"]), cell(grantsText(k["grants"])))
		return nil
	case "set":
		ref, rest, err := storageArg(args, "a key")
		if err != nil {
			return err
		}
		fs := a.storageFlagSet("set")
		name := fs.String("name", "", "the new name of the key")
		noGrants := fs.Bool("no-grants", false, "remove all the grants of the key")
		var grant multi
		fs.Var(&grant, "grant", "BUCKET=read or BUCKET=write. The list replaces all the grants of the key.")
		if err := parseStorageFlags(fs, rest); err != nil {
			return err
		}
		if len(grant) > 0 && *noGrants {
			return errors.New("give --grant or --no-grants, not the two")
		}
		if *name == "" && len(grant) == 0 && !*noGrants {
			return errors.New("set needs --name, --grant or --no-grants")
		}
		k, err := a.findStorageKey(ctx, ref)
		if err != nil {
			return err
		}
		body := map[string]any{}
		if *name != "" {
			body["name"] = *name
		}
		// With no --grant and no --no-grants, the grants do not change.
		if len(grant) > 0 || *noGrants {
			grants, err := a.storageGrants(ctx, grant)
			if err != nil {
				return err
			}
			body["grants"] = grants
		}
		return a.change(ctx, http.MethodPatch, "/storage-keys/"+url.PathEscape(cell(k["id"])), body)
	}
	return fmt.Errorf("unknown command storage keys %s; see cf help", sub)
}

// storageSub gives the command of "cf storage buckets" and "cf storage keys". With no command,
// or with a flag first, it is "list".
func storageSub(args []string) (string, []string) {
	if len(args) == 0 || strings.HasPrefix(args[0], "-") {
		return "list", args
	}
	return args[0], args[1:]
}

// storageArg gives the first argument of a command. It comes before the flags.
func storageArg(args []string, what string) (string, []string, error) {
	if len(args) == 0 {
		return "", nil, fmt.Errorf("give %s", what)
	}
	if strings.HasPrefix(args[0], "-") {
		return "", nil, fmt.Errorf("give %s before the flags", what)
	}
	return args[0], args[1:], nil
}

func (a *app) storageFlagSet(name string) *flag.FlagSet {
	fs := flag.NewFlagSet(name, flag.ContinueOnError)
	fs.SetOutput(a.err)
	return fs
}

// parseStorageFlags refuses an argument after the flags. Without this, the flags after a key
// name with a space and no quotes have no effect.
func parseStorageFlags(fs *flag.FlagSet, args []string) error {
	if err := fs.Parse(args); err != nil {
		return err
	}
	if fs.NArg() > 0 {
		return fmt.Errorf("unexpected argument %q. Put quotes around a name with spaces", fs.Arg(0))
	}
	return nil
}

// storageScope adds --customer and --storage-instance. It gives the fields that are set.
func storageScope(fs *flag.FlagSet, what string) func() map[string]string {
	customer := fs.String("customer", "", what+" this customer ID")
	instance := fs.String("storage-instance", "", what+" this storage instance ID")
	return func() map[string]string {
		out := map[string]string{}
		if *customer != "" {
			out["customerId"] = *customer
		}
		if *instance != "" {
			out["storageInstanceId"] = *instance
		}
		return out
	}
}

// findStorageBucket gives a bucket from its name or its ID.
func findStorageBucket(buckets []map[string]any, ref string) (map[string]any, error) {
	for _, b := range buckets {
		if b["id"] == ref || b["name"] == ref {
			return b, nil
		}
	}
	return nil, fmt.Errorf("no bucket %q. See cf storage buckets list", ref)
}

// findStorageKey gives a key from its ID or its access key.
func (a *app) findStorageKey(ctx context.Context, ref string) (map[string]any, error) {
	keys, err := client.All[map[string]any](ctx, a.api, "/storage-keys", nil)
	if err != nil {
		return nil, err
	}
	for _, k := range keys {
		if k["id"] == ref || k["accessKey"] == ref {
			return k, nil
		}
	}
	return nil, fmt.Errorf("no key %q. See cf storage keys list", ref)
}

// storageGrants reads --grant BUCKET=read|write values. It gives the bucket IDs.
func (a *app) storageGrants(ctx context.Context, values []string) ([]map[string]string, error) {
	grants := []map[string]string{}
	if len(values) == 0 {
		return grants, nil
	}
	for _, v := range values {
		bucket, access, ok := strings.Cut(v, "=")
		if !ok || bucket == "" || (access != "read" && access != "write") {
			return nil, fmt.Errorf("--grant %s: use BUCKET=read or BUCKET=write", v)
		}
	}
	buckets, err := client.All[map[string]any](ctx, a.api, "/storage-buckets", nil)
	if err != nil {
		return nil, err
	}
	for _, v := range values {
		bucket, access, _ := strings.Cut(v, "=")
		b, err := findStorageBucket(buckets, bucket)
		if err != nil {
			return nil, err
		}
		grants = append(grants, map[string]string{"bucketId": cell(b["id"]), "access": access})
	}
	return grants, nil
}

// grantsText gives the grants of a key as BUCKET=ACCESS, or nil when the key has none.
func grantsText(v any) any {
	gs, _ := v.([]any)
	var parts []string
	for _, g := range gs {
		if m, ok := g.(map[string]any); ok {
			parts = append(parts, fmt.Sprintf("%v=%v", m["bucketName"], m["access"]))
		}
	}
	if len(parts) == 0 {
		return nil
	}
	return strings.Join(parts, " ")
}

// notNull tells if an answer has a value that is not null.
func notNull(raw json.RawMessage) bool {
	return len(raw) > 0 && string(raw) != "null"
}

// storageJobs follows the jobs of an answer, one after the other. A null job is not there.
func (a *app) storageJobs(ctx context.Context, raws ...json.RawMessage) error {
	var jobs []client.Job
	for _, raw := range raws {
		var j client.Job
		if notNull(raw) && json.Unmarshal(raw, &j) == nil && j.ID != "" {
			jobs = append(jobs, j)
		}
	}
	if len(jobs) == 0 {
		fmt.Fprintln(a.out, "Done.")
		return nil
	}
	var errs []error
	for _, j := range jobs {
		if a.noWait {
			fmt.Fprintf(a.out, "Job %s is in the queue: %s\n", j.ID, j.Title)
			continue
		}
		errs = append(errs, a.wait(ctx, j.ID))
	}
	return errors.Join(errs...)
}
