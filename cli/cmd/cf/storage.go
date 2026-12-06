package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"net/url"
	"strings"

	"github.com/itbm/cloudfactory/cli/internal/client"
)

// storage manages the storage instances of the customers (docs/storage.md). A server with the
// storage role runs one storage instance for each customer: one SeaweedFS process with its own
// limits, and an S3 endpoint for the websites of the customer. Only an administrator makes,
// changes and removes storage instances, and sets up a storage server.
func (a *app) storage(ctx context.Context, sub string, args []string) error {
	switch sub {
	// The buckets and the keys of the storage instances (storagebuckets.go).
	case "buckets", "bucket":
		return a.storageBuckets(ctx, args)
	case "keys", "key":
		return a.storageKeys(ctx, args)
	// The objects of a bucket (storageobjects.go).
	case "objects", "object":
		return a.storageObjects(ctx, args)
	// The bucket and the key of a website (storagewebsite.go).
	case "website":
		return a.storageWebsite(ctx, args)
	case "list", "ls":
		fs := flag.NewFlagSet("list", flag.ContinueOnError)
		customer := fs.String("customer", "", "show the storage instances of this customer ID")
		server := fs.String("server", "", "show the storage instances on this server")
		if err := fs.Parse(args); err != nil {
			return err
		}
		q := url.Values{}
		if *customer != "" {
			q.Set("customerId", *customer)
		}
		if *server != "" {
			id, err := a.serverID(ctx, *server)
			if err != nil {
				return err
			}
			q.Set("serverId", id)
		}
		rows, err := client.All[map[string]any](ctx, a.api, "/storage-instances", q)
		if err != nil {
			return err
		}
		if a.json {
			return a.printJSON(rows)
		}
		for _, s := range rows {
			s["limits"] = limitsText(s["limits"])
		}
		a.table(rows, []string{"endpoint", "status", "limits", "serverName", "customerId", "id"})
		return nil
	case "create":
		fs := flag.NewFlagSet("create", flag.ContinueOnError)
		customer := fs.String("customer", "", "the customer ID")
		server := fs.String("server", "", "the storage server. With none, it is the storage server with the smallest total disk limit of its storage instances.")
		vcpus := fs.Float64("vcpus", 0, "the CPU limit in vCPUs")
		memory := fs.Int64("memory-mb", 0, "the memory limit in MB")
		disk := fs.Int64("disk-gb", 0, "the disk limit in GB: the space for all the buckets of the customer")
		if err := fs.Parse(args); err != nil {
			return err
		}
		if *customer == "" {
			return errors.New("give the customer with --customer ID")
		}
		body := map[string]any{"customerId": *customer}
		if *server != "" {
			id, err := a.serverID(ctx, *server)
			if err != nil {
				return err
			}
			body["serverId"] = id
		}
		if *vcpus > 0 || *memory > 0 || *disk > 0 {
			limits, err := databaseServerLimits(nil, *vcpus, *memory, *disk)
			if err != nil {
				return err
			}
			body["limits"] = limits
		}
		return a.change(ctx, http.MethodPost, "/storage-instances", body)
	case "setup":
		if err := need(args, 1, "a server"); err != nil {
			return err
		}
		fs := flag.NewFlagSet("setup", flag.ContinueOnError)
		hostname := fs.String("hostname", "", "the host name of the S3 endpoint, for example s3.example.net")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if *hostname == "" {
			return errors.New("give the host name of the S3 endpoint with --hostname HOST")
		}
		id, err := a.serverID(ctx, args[0])
		if err != nil {
			return err
		}
		return a.change(ctx, http.MethodPut, "/servers/"+url.PathEscape(id)+"/storage", map[string]any{"hostname": strings.ToLower(strings.TrimSpace(*hostname))})
	case "get", "set", "retry", "delete", "rm":
		if err := need(args, 1, "a storage instance"); err != nil {
			return err
		}
		path := "/storage-instances/" + url.PathEscape(args[0])
		switch sub {
		case "retry":
			return a.change(ctx, http.MethodPost, path+"/retry", nil)
		case "delete", "rm":
			return a.change(ctx, http.MethodDelete, path, nil)
		}
		var s map[string]any
		if err := a.api.Do(ctx, http.MethodGet, path, nil, nil, &s); err != nil {
			return err
		}
		if sub == "get" {
			if a.json {
				return a.printJSON(s)
			}
			fmt.Fprintf(a.out, "ID:         %s\nEndpoint:   %s\nStatus:     %s\nCustomer:   %s\nServer:     %s\nLimits:     %s\n",
				cell(s["id"]), cell(s["endpoint"]), cell(s["status"]), cell(s["customerId"]), cell(s["serverName"]), limitsText(s["limits"]))
			return nil
		}
		fs := flag.NewFlagSet("set", flag.ContinueOnError)
		vcpus := fs.Float64("vcpus", 0, "the CPU limit in vCPUs")
		memory := fs.Int64("memory-mb", 0, "the memory limit in MB")
		disk := fs.Int64("disk-gb", 0, "the disk limit in GB")
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		if *vcpus <= 0 && *memory <= 0 && *disk <= 0 {
			return errors.New("give --vcpus, --memory-mb or --disk-gb")
		}
		// A limit that is not given keeps its value.
		base, _ := s["limits"].(map[string]any)
		limits, err := databaseServerLimits(base, *vcpus, *memory, *disk)
		if err != nil {
			return err
		}
		return a.change(ctx, http.MethodPatch, path, map[string]any{"limits": limits})
	}
	return fmt.Errorf("unknown command storage %s; see cf help", sub)
}
