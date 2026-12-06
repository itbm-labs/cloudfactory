package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/url"
)

// websiteStorage is the storage of a website as the API gives it.
type websiteStorage struct {
	Bucket    map[string]any `json:"bucket"`
	Key       map[string]any `json:"key"`
	Endpoint  *string        `json:"endpoint"`
	Region    string         `json:"region"`
	Variables []string       `json:"variables"`
}

// storageWebsite manages the storage of a website (docs/storage.md). A website with storage
// has one bucket and one key with a write grant for the bucket. The panel adds the S3
// environment variables to the website when it sends the website to the agent. It does not
// store them. A static website gets no environment variables, so it cannot have storage.
func (a *app) storageWebsite(ctx context.Context, args []string) error {
	if len(args) == 0 || (args[0] != "show" && args[0] != "on" && args[0] != "off") {
		return errors.New("use cf storage website show, on or off WEBSITE; see cf help")
	}
	sub := args[0]
	ref, rest, err := storageArg(args[1:], "a website")
	if err != nil {
		return err
	}
	fs := a.storageFlagSet(sub)
	var bucket, name *string
	if sub == "on" {
		bucket = fs.String("bucket", "", "use this bucket of the customer: a bucket name or ID. The bucket must have no website.")
		name = fs.String("name", "", "the name of the new bucket. With no --bucket and no --name, the panel makes a name from the website.")
	}
	if err := parseStorageFlags(fs, rest); err != nil {
		return err
	}
	if sub == "on" && *bucket != "" && *name != "" {
		return errors.New("give --bucket or --name, not the two")
	}
	w, err := a.api.FindWebsite(ctx, ref)
	if err != nil {
		return err
	}
	path := "/websites/" + url.PathEscape(w.ID) + "/storage"
	switch sub {
	case "show":
		var out struct {
			Storage websiteStorage `json:"storage"`
		}
		if err := a.api.Do(ctx, http.MethodGet, path, nil, nil, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		if out.Storage.Bucket == nil && out.Storage.Key == nil {
			fmt.Fprintf(a.out, "Storage:    off\nTurn it on with: cf storage website on %s\n", ref)
			return nil
		}
		a.printWebsiteStorage(out.Storage)
		return nil
	case "on":
		body := map[string]any{}
		if *bucket != "" {
			b, err := a.storageBucket(ctx, *bucket)
			if err != nil {
				return err
			}
			body["bucketId"] = cell(b["id"])
		}
		if *name != "" {
			body["name"] = *name
		}
		var out map[string]json.RawMessage
		if err := a.api.Do(ctx, http.MethodPost, path, nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		var s websiteStorage
		json.Unmarshal(out["storage"], &s)
		a.printWebsiteStorage(s)
		fmt.Fprintln(a.out, "When the key is active, the panel sends the variables to the website in a new job.")
		return a.storageJobs(ctx, jobList(out["jobs"])...)
	}
	var out map[string]json.RawMessage
	if err := a.api.Do(ctx, http.MethodDelete, path, nil, nil, &out); err != nil {
		return err
	}
	if a.json {
		return a.printJSON(out)
	}
	fmt.Fprintln(a.out, "The website loses its key and the variables. The bucket and its objects stay.")
	return a.storageJobs(ctx, jobList(out["jobs"])...)
}

// printWebsiteStorage shows the bucket, the key and the variables of a website.
func (a *app) printWebsiteStorage(s websiteStorage) {
	bucket, bucketURL, key := "-", "-", "-"
	if s.Bucket != nil {
		bucket = fmt.Sprintf("%s (%s)", cell(s.Bucket["name"]), cell(s.Bucket["status"]))
		bucketURL = cell(s.Bucket["url"])
	}
	if s.Key != nil {
		key = fmt.Sprintf("%s, access key %s (%s)", cell(s.Key["name"]), cell(s.Key["accessKey"]), cell(s.Key["status"]))
	}
	endpoint := "-"
	if s.Endpoint != nil {
		endpoint = cell(*s.Endpoint)
	}
	fmt.Fprintf(a.out, "Storage:    on\nBucket:     %s\nURL:        %s\nKey:        %s\nEndpoint:   %s\nRegion:     %s\n", bucket, bucketURL, key, endpoint, cell(s.Region))
	if len(s.Variables) == 0 {
		fmt.Fprintln(a.out, "Variables:  -")
	} else {
		fmt.Fprintln(a.out, "Variables:")
		for _, v := range s.Variables {
			fmt.Fprintf(a.out, "  %s\n", cell(v))
		}
	}
	if s.Key != nil && s.Key["status"] != "active" {
		fmt.Fprintln(a.out, "The website gets the variables when its key is active.")
	}
}

// jobList reads a list of jobs of an answer.
func jobList(raw json.RawMessage) []json.RawMessage {
	var jobs []json.RawMessage
	if notNull(raw) {
		json.Unmarshal(raw, &jobs)
	}
	return jobs
}
