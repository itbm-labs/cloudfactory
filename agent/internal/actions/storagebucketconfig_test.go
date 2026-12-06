package actions

import (
	"context"
	"encoding/json"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"slices"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// fakeS3 is the S3 API of the storage instances of a test. It checks the signature of each
// request with the key of the agent of the storage instance of the port, and keeps the public
// access block and the CORS configuration of each bucket, as the bodies that it got.
type fakeS3 struct {
	t    *testing.T
	root *Deps
	edge *fakeEdge

	mu sync.Mutex
	// requests are the requests that it got, for example "PUT 169.254.77.1:18000
	// /photos?cors".
	requests []string
	blocks   map[string]string
	cors     map[string]string
	// routed records each bucket that had a route in the edge proxy when its configuration
	// changed.
	routed []string
	// answer gives an error answer for a request: a status and an S3 error code. A status of 0
	// gives the normal answer.
	answer func(r *http.Request) (int, string)
}

// useFakeS3 sends the requests of the root helper of d to the S3 API to a fake.
func useFakeS3(t *testing.T, d *Deps, edge *fakeEdge) *fakeS3 {
	s3 := &fakeS3{t: t, root: rootOf(d), edge: edge, blocks: map[string]string{}, cors: map[string]string{}}
	srv := httptest.NewServer(s3)
	t.Cleanup(srv.Close)
	dial, wait, retry := storageS3Dial, storageConfigWait, storageConfigRetry
	t.Cleanup(func() { storageS3Dial, storageConfigWait, storageConfigRetry = dial, wait, retry })
	storageS3Dial = func(_ *Deps, ctx context.Context, _ string) (net.Conn, error) {
		return (&net.Dialer{}).DialContext(ctx, "tcp", srv.Listener.Addr().String())
	}
	storageConfigWait, storageConfigRetry = time.Second, time.Millisecond
	return s3
}

func (s *fakeS3) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	s.mu.Lock()
	defer s.mu.Unlock()
	body, _ := io.ReadAll(r.Body)
	s.requests = append(s.requests, r.Method+" "+r.Host+" "+r.URL.RequestURI())
	if err := s.verify(r, body); err != nil {
		s.t.Errorf("%s %s: %v", r.Method, r.URL, err)
		s3Answer(w, http.StatusForbidden, "SignatureDoesNotMatch")
		return
	}
	if s.answer != nil {
		if status, code := s.answer(r); status != 0 {
			s3Answer(w, status, code)
			return
		}
	}
	bucket := strings.TrimPrefix(r.URL.Path, "/")
	s.edge.mu.Lock()
	if slices.ContainsFunc(s.edge.sites[storageRoute].Paths, func(p caddy.PathRoute) bool { return p.Paths[0] == r.URL.Path }) {
		s.routed = append(s.routed, bucket)
	}
	s.edge.mu.Unlock()
	switch {
	case r.Method == http.MethodPut && r.URL.RawQuery == "publicAccessBlock":
		s.blocks[bucket] = string(body)
	case r.Method == http.MethodPut && r.URL.RawQuery == "cors":
		s.cors[bucket] = string(body)
	case r.Method == http.MethodDelete && r.URL.RawQuery == "cors":
		if _, ok := s.cors[bucket]; !ok {
			s3Answer(w, http.StatusNotFound, "NoSuchCORSConfiguration")
			return
		}
		delete(s.cors, bucket)
		w.WriteHeader(http.StatusNoContent)
		return
	default:
		s.t.Errorf("an unknown request: %s %s", r.Method, r.URL)
		s3Answer(w, http.StatusBadRequest, "InvalidRequest")
		return
	}
	w.WriteHeader(http.StatusOK)
}

func s3Answer(w http.ResponseWriter, status int, code string) {
	w.Header().Set("Content-Type", "application/xml")
	w.WriteHeader(status)
	fmt.Fprintf(w, `<?xml version="1.0" encoding="UTF-8"?>`+"\n<Error><Code>%s</Code><Message>The fake S3 API refused the request.</Message></Error>", code)
}

// verify checks that a request goes to the private service address with the port of a storage
// instance, and that it has a valid signature of the key of the agent of that storage
// instance, for the region us-east-1 and the payload of the request.
func (s *fakeS3) verify(r *http.Request, body []byte) error {
	host, p, err := net.SplitHostPort(r.Host)
	if err != nil || host != "169.254.77.1" {
		return fmt.Errorf("the host is %q", r.Host)
	}
	port, _ := strconv.Atoi(p)
	st, err := s.root.State.Storage()
	if err != nil {
		return err
	}
	key := ""
	for k, rec := range st.Instances {
		if rec.Port == port {
			key = k
		}
	}
	agent, err := s.root.readStorageAgentKey(key)
	if err != nil {
		return err
	}
	if got := r.Header.Get("X-Amz-Content-Sha256"); got != sigV4Hash(body) {
		return fmt.Errorf("the payload hash %s is not the hash of the body", got)
	}
	date, err := time.Parse(sigV4DateFormat, r.Header.Get("X-Amz-Date"))
	if err != nil || time.Since(date) > time.Minute {
		return fmt.Errorf("the date %q: %v", r.Header.Get("X-Amz-Date"), err)
	}
	auth := r.Header.Get("Authorization")
	rest, ok := strings.CutPrefix(auth, "AWS4-HMAC-SHA256 Credential="+agent.AccessKey+"/"+date.Format("20060102")+"/us-east-1/s3/aws4_request,SignedHeaders=")
	if !ok {
		return fmt.Errorf("the Authorization header %q has no credential of the agent", auth)
	}
	signed, _, _ := strings.Cut(rest, ",")
	again, _ := http.NewRequest(r.Method, "http://"+r.Host+r.URL.RequestURI(), nil)
	again.Host = r.Host
	for name := range strings.SplitSeq(signed, ";") {
		if name != "host" && name != "x-amz-date" && name != "x-amz-content-sha256" {
			again.Header[http.CanonicalHeaderKey(name)] = r.Header.Values(name)
		}
	}
	sigV4Key{AccessKey: agent.AccessKey, SecretKey: agent.SecretKey, Region: "us-east-1", Service: "s3"}.sign(again, sigV4Hash(body), date)
	if again.Header.Get("Authorization") != auth {
		return fmt.Errorf("the signature is not valid: %s", auth)
	}
	return nil
}

func (s *fakeS3) snapshot() ([]string, map[string]string, map[string]string, []string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	cors := map[string]string{}
	for k, v := range s.cors {
		cors[k] = v
	}
	blocks := map[string]string{}
	for k, v := range s.blocks {
		blocks[k] = v
	}
	return slices.Clone(s.requests), blocks, cors, slices.Clone(s.routed)
}

// The bodies as SeaweedFS 4.55 reads them (PublicAccessBlockConfiguration in
// weed/s3api/s3api_public_access_block.go and CORSConfiguration in weed/s3api/cors/cors.go).
type seaweedPublicAccessBlock struct {
	XMLName               xml.Name   `xml:"PublicAccessBlockConfiguration"`
	BlockPublicAcls       bool       `xml:"BlockPublicAcls"`
	IgnorePublicAcls      bool       `xml:"IgnorePublicAcls"`
	BlockPublicPolicy     bool       `xml:"BlockPublicPolicy"`
	RestrictPublicBuckets bool       `xml:"RestrictPublicBuckets"`
	Unknown               []xml.Name `xml:",any"`
}

type seaweedCORSConfiguration struct {
	CORSRules []struct {
		AllowedHeaders []string `xml:"AllowedHeader,omitempty"`
		AllowedMethods []string `xml:"AllowedMethod"`
		AllowedOrigins []string `xml:"AllowedOrigin"`
		ExposeHeaders  []string `xml:"ExposeHeader,omitempty"`
		MaxAgeSeconds  *int     `xml:"MaxAgeSeconds,omitempty"`
		ID             string   `xml:"ID,omitempty"`
	} `xml:"CORSRule"`
}

func TestSetStorageBucketConfiguresTheBucketBeforeItsRoute(t *testing.T) {
	d, _, edge, _, s3 := storageReady(t)
	origins := []string{"https://panel.example.com", "https://*.shop.example", "http://localhost:3000"}
	job, err := d.SetStorageBucket(&agentv1.SetStorageBucketRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), Bucket: "acme-photos", CorsOrigins: origins})
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	if strings.Join(names, "|") != "Start SeaweedFS|Create bucket|Configure bucket|Configure edge proxy" {
		t.Errorf("steps: %q", names)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	requests, blocks, cors, routed := s3.snapshot()
	if want := []string{"PUT 169.254.77.1:18000 /acme-photos?publicAccessBlock", "PUT 169.254.77.1:18000 /acme-photos?cors"}; !slices.Equal(requests, want) {
		t.Errorf("requests: %q", requests)
	}
	if len(routed) != 0 {
		t.Errorf("the edge proxy had the route of the bucket before its configuration: %q", routed)
	}
	var block seaweedPublicAccessBlock
	if err := xml.Unmarshal([]byte(blocks["acme-photos"]), &block); err != nil || !block.BlockPublicAcls || !block.IgnorePublicAcls || !block.BlockPublicPolicy || !block.RestrictPublicBuckets || len(block.Unknown) != 0 {
		t.Errorf("public access block %s: %+v %v", blocks["acme-photos"], block, err)
	}
	var config seaweedCORSConfiguration
	if err := xml.Unmarshal([]byte(cors["acme-photos"]), &config); err != nil || len(config.CORSRules) != 1 {
		t.Fatalf("CORS %s: %v", cors["acme-photos"], err)
	}
	rule := config.CORSRules[0]
	if !slices.Equal(rule.AllowedOrigins, origins) || !slices.Equal(rule.AllowedMethods, []string{"GET", "HEAD", "PUT", "POST", "DELETE"}) ||
		!slices.Equal(rule.AllowedHeaders, []string{"*"}) || !slices.Equal(rule.ExposeHeaders, []string{"ETag"}) || rule.MaxAgeSeconds == nil || *rule.MaxAgeSeconds != 3600 {
		t.Errorf("CORS rule: %+v", rule)
	}
	if paths := edge.sites[storageRoute].Paths; len(paths) != 1 || paths[0].Paths[0] != "/acme-photos" {
		t.Errorf("edge routes: %+v", paths)
	}

	// The job again with no origins: the bucket has no CORS configuration. A bucket with no
	// CORS configuration is not an error.
	for range 2 {
		if err := run(t)(d.SetStorageBucket(&agentv1.SetStorageBucketRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), Bucket: "acme-photos"})); err != nil {
			t.Fatal(err)
		}
	}
	requests, blocks, cors, _ = s3.snapshot()
	if _, ok := cors["acme-photos"]; ok || blocks["acme-photos"] == "" {
		t.Errorf("blocks %v, CORS %v", blocks, cors)
	}
	if want := []string{"PUT 169.254.77.1:18000 /acme-photos?publicAccessBlock", "DELETE 169.254.77.1:18000 /acme-photos?cors"}; !slices.Equal(requests[2:4], want) || !slices.Equal(requests[4:], want) {
		t.Errorf("requests: %q", requests)
	}
}

// SeaweedFS reads a new identity file, and learns about a new bucket, a short time later. The
// agent tries again for a short time, with a new signature each time.
func TestConfigureStorageBucketWaitsForSeaweedFS(t *testing.T) {
	d, _, _, _, s3 := storageReady(t)
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000)})); err != nil {
		t.Fatal(err)
	}
	codes := []string{"InvalidAccessKeyId", "SignatureDoesNotMatch", "NoSuchBucket"}
	s3.answer = func(*http.Request) (int, string) {
		if len(codes) == 0 {
			return 0, ""
		}
		code := codes[0]
		codes = codes[1:]
		return http.StatusForbidden, code
	}
	in := storageBucketConfigIn{ID: storageKey1, Port: 18000, Bucket: "acme-photos", CorsOrigins: []string{"https://panel.example.com"}}
	if err := d.configureStorageBucket(context.Background(), in); err != nil {
		t.Fatal(err)
	}
	if requests, _, cors, _ := s3.snapshot(); len(requests) != 5 || cors["acme-photos"] == "" {
		t.Errorf("requests %q, CORS %v", requests, cors)
	}

	// After the time, the error of SeaweedFS stays.
	storageConfigWait = 20 * time.Millisecond
	s3.answer = func(*http.Request) (int, string) { return http.StatusForbidden, "InvalidAccessKeyId" }
	err := d.configureStorageBucket(context.Background(), in)
	if err == nil || !strings.Contains(err.Error(), "InvalidAccessKeyId") || !strings.Contains(err.Error(), "public access block of the bucket acme-photos") {
		t.Errorf("error: %v", err)
	}
	// A different error does not get a second try.
	before, _, _, _ := s3.snapshot()
	s3.answer = func(r *http.Request) (int, string) {
		if r.URL.RawQuery == "cors" {
			return http.StatusBadRequest, "MalformedXML"
		}
		return 0, ""
	}
	err = d.configureStorageBucket(context.Background(), in)
	after, _, _, _ := s3.snapshot()
	if err == nil || !strings.Contains(err.Error(), "MalformedXML") || len(after) != len(before)+2 {
		t.Errorf("error %v, requests %q", err, after[len(before):])
	}
	// A failed removal of the CORS configuration fails the step.
	s3.answer = func(r *http.Request) (int, string) {
		if r.Method == http.MethodDelete {
			return http.StatusInternalServerError, "InternalError"
		}
		return 0, ""
	}
	in.CorsOrigins = nil
	if err := d.configureStorageBucket(context.Background(), in); err == nil || !strings.Contains(err.Error(), "InternalError") {
		t.Errorf("error: %v", err)
	}
}

func TestSetStorageBucketRefusesBadCorsOrigins(t *testing.T) {
	d, f, _ := deps(t)
	many := make([]string, validate.MaxStorageCorsOrigins+1)
	for i := range many {
		many[i] = fmt.Sprintf("https://site%d.example.com", i)
	}
	for name, origins := range map[string][]string{
		"too many origins":   many,
		"an origin twice":    {"https://shop.example.com", "https://shop.example.com"},
		"a path":             {"https://shop.example.com/path"},
		"upper case":         {"https://Shop.example.com"},
		"no scheme":          {"shop.example.com"},
		"a different scheme": {"ftp://shop.example.com"},
		"an empty origin":    {""},
		"an XML element":     {"https://a.example</AllowedOrigin><AllowedOrigin>*"},
	} {
		if _, err := d.SetStorageBucket(&agentv1.SetStorageBucketRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), Bucket: "acme-photos", CorsOrigins: origins}); err == nil {
			t.Errorf("%s: the agent accepted the origins", name)
		}
	}
	if err := checkStorageCorsOrigins(many[:validate.MaxStorageCorsOrigins]); err != nil {
		t.Errorf("the largest number of origins: %v", err)
	}
	if err := checkStorageCorsOrigins([]string{"*"}); err != nil {
		t.Errorf("all origins: %v", err)
	}
	if len(f.Calls) != 0 {
		t.Errorf("calls: %q", f.Calls)
	}
}

// The root helper checks the values of the worker again. The worker cannot send the key of the
// agent to an address that is not the S3 port of a storage instance.
func TestTheRootHelperChecksTheBucketConfiguration(t *testing.T) {
	d, _, _ := deps(t)
	good := storageBucketConfigIn{ID: storageKey1, Port: 18000, Bucket: "acme-photos"}
	for name, change := range map[string]func(*storageBucketConfigIn){
		"a storage instance with a path": func(in *storageBucketConfigIn) { in.ID = "../.." },
		"a storage instance in upper case": func(in *storageBucketConfigIn) {
			in.ID = storageID
		},
		"the port of the edge proxy":  func(in *storageBucketConfigIn) { in.Port = edgeHTTPSPort },
		"the SSH port":                func(in *storageBucketConfigIn) { in.Port = 22 },
		"a bucket name in upper case": func(in *storageBucketConfigIn) { in.Bucket = "Photos" },
		"a bucket name with a path":   func(in *storageBucketConfigIn) { in.Bucket = "photos/../x" },
		"an origin with a path":       func(in *storageBucketConfigIn) { in.CorsOrigins = []string{"https://a.example/x"} },
		"an origin twice":             func(in *storageBucketConfigIn) { in.CorsOrigins = []string{"*", "*"} },
	} {
		in := good
		change(&in)
		err := d.Gate.Call(context.Background(), opStorageBucketConfig, in, nil)
		if err == nil || strings.Contains(err.Error(), "no key of the agent") {
			t.Errorf("%s: %v", name, err)
		}
	}
	// A storage instance with no key of the agent has not started.
	err := d.Gate.Call(context.Background(), opStorageBucketConfig, good, nil)
	if err == nil || !strings.Contains(err.Error(), "no key of the agent") {
		t.Errorf("error: %v", err)
	}
}

// The root helper makes the key of the agent once. Only root can read the file, and the key is
// never in a command. The first identity file has the identity of the agent.
func TestTheKeyOfTheAgentIsForRootOnly(t *testing.T) {
	d, f, _, _, _ := storageReady(t)
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000)})); err != nil {
		t.Fatal(err)
	}
	root := rootOf(d)
	path := root.storageAgentKeyPath(storageKey1)
	agent, err := root.readStorageAgentKey(storageKey1)
	if err != nil {
		t.Fatal(err)
	}
	if validate.StorageAccessKey(agent.AccessKey) != nil || validate.StorageSecretKey(agent.SecretKey) != nil {
		t.Errorf("key: %+v", agent)
	}
	if fi, err := os.Stat(path); err != nil || fi.Mode().Perm() != 0o600 || !f.Called("chown root:root "+path) {
		t.Errorf("the file of the key: %v, calls %q", err, f.Calls)
	}
	b, _ := os.ReadFile(root.storageConfigDir(storageKey1) + "/s3.json")
	var file struct {
		Identities []s3Identity `json:"identities"`
	}
	if err := json.Unmarshal(b, &file); err != nil || len(file.Identities) != 1 {
		t.Fatalf("identities: %s %v", b, err)
	}
	if id := file.Identities[0]; id.Name != "cf-agent" || !slices.Equal(id.Actions, []string{"Admin"}) || len(id.Credentials) != 1 || id.Credentials[0] != agent {
		t.Errorf("the identity of the agent: %+v", id)
	}
	// A second start and a job of the keys keep the key.
	if err := run(t)(d.SetStorageKeys(&agentv1.SetStorageKeysRequest{JobId: jobID, StorageInstance: storageInstance(storageID, 18000), StorageKeys: storageKeys(1)})); err != nil {
		t.Fatal(err)
	}
	if again, err := root.readStorageAgentKey(storageKey1); err != nil || again != agent {
		t.Errorf("the key changed: %+v %v", again, err)
	}
	if b, _ := os.ReadFile(root.storageConfigDir(storageKey1) + "/s3.json"); !strings.Contains(string(b), agent.SecretKey) {
		t.Errorf("the job of the keys removed the identity of the agent: %s", b)
	}
	for _, c := range append(slices.Clone(f.Calls), f.Inputs...) {
		if strings.Contains(c, agent.SecretKey) {
			t.Errorf("a command has the secret key of the agent: %s", c)
		}
	}
	// A storage instance with a different key file has a different key: each storage instance
	// has its own.
	if err := run(t)(d.SetStorageInstance(&agentv1.SetStorageInstanceRequest{JobId: jobID, StorageInstance: storageInstance(storageID2, 18001)})); err != nil {
		t.Fatal(err)
	}
	if other, err := root.readStorageAgentKey(strings.ToLower(storageID2)); err != nil || other == agent {
		t.Errorf("the second storage instance: %+v %v", other, err)
	}
	// A key file that is not valid gives an error, and the agent does not write a new key.
	if err := os.WriteFile(path, []byte(`{"accessKey": "x"}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := root.ensureStorageAgentKey(context.Background(), storageKey1); err == nil {
		t.Error("a key file that is not valid")
	}
	if _, err := root.readStorageAgentKey("01jbq3z5k8n6t4w2x9y7r5p3s9"); !errors.Is(err, os.ErrNotExist) {
		t.Errorf("no key file: %v", err)
	}
}
