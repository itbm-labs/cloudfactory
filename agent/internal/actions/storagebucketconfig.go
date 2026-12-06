package actions

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/json"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The configuration of a bucket in SeaweedFS (docs/storage.md#buckets): the public access
// block and the CORS rule. SeaweedFS lets only an identity with the action "Admin" change them.
// Each storage instance thus has the identity "cf-agent" with that action. The root helper
// makes its key once, and keeps it in a file that only root can read. The worker never gets
// the secret key: it gives the bucket and the origins, and the root helper sends the requests
// to the S3 port of the storage instance on the private service address.
//
//   - The public access block has all four values true. A key can then set only ACLs that are
//     not public, and SeaweedFS ignores the public ACLs when it reads an object.
//   - With origins, the bucket gets one CORS rule. With no origins, the bucket has no CORS
//     configuration, and a browser on a different origin gets no access ("-s3.allowedOrigins=",
//     quadlet.StorageArgs).

const (
	// storageAgentKeyFile is the file with the key of the identity "cf-agent", in the config
	// directory of the storage instance. Only root can read it.
	storageAgentKeyFile = "cf-agent.json"
	// storageRegion is the region of the S3 API (docs/storage.md). The panel has the same value
	// (App\Services\Storage\StorageInstances::REGION).
	storageRegion = "us-east-1"
	// storageS3NS is the XML namespace of the S3 API.
	storageS3NS = "http://s3.amazonaws.com/doc/2006-03-01/"
	// storageCORSMaxAge is the time in seconds that a browser keeps the answer to a preflight
	// request.
	storageCORSMaxAge = 3600
)

// storageConfigWait is the maximum time that the agent tries a request again when SeaweedFS
// does not know the key of the agent or the bucket yet. SeaweedFS reads a new identity file a
// short time after the signal, and it learns about a new bucket from the metadata of the filer.
// storageConfigRetry is the time between two tries. A test makes them shorter.
var (
	storageConfigWait  = 15 * time.Second
	storageConfigRetry = 500 * time.Millisecond
)

// storageS3Dial opens the connection to the S3 port of a storage instance. A test replaces it.
var storageS3Dial = (*Deps).DialLocal

// storageS3Retry are the S3 error codes of a request that the agent tries again.
var storageS3Retry = map[string]bool{
	"InvalidAccessKeyId":    true,
	"NoSuchBucket":          true,
	"SignatureDoesNotMatch": true,
}

// storageCORSMethods are the methods of the CORS rule of a bucket.
var storageCORSMethods = []string{"GET", "HEAD", "PUT", "POST", "DELETE"}

// storageBucketConfigIn is the input of the operation storage.bucket.config.
type storageBucketConfigIn struct {
	ID string
	// Port is the port of the S3 API of the storage instance on the service address. A
	// different port of a storage instance gives no change: the other storage instance does
	// not know the key of the agent of this storage instance.
	Port        int
	Bucket      string
	CorsOrigins []string
}

// checkStorageCorsOrigins checks the CORS origins of a bucket: their number, each origin, and
// no origin two times. The root helper does this check again.
func checkStorageCorsOrigins(origins []string) error {
	if len(origins) > validate.MaxStorageCorsOrigins {
		return fmt.Errorf("a bucket can have %d CORS origins, not %d", validate.MaxStorageCorsOrigins, len(origins))
	}
	seen := map[string]bool{}
	var errs []error
	for _, o := range origins {
		if err := validate.StorageCorsOrigin(o); err != nil {
			errs = append(errs, fmt.Errorf("the CORS origin %q: %w", o, err))
		} else if seen[o] {
			errs = append(errs, fmt.Errorf("the CORS origin %s is in the list two times", o))
		}
		seen[o] = true
	}
	return errors.Join(errs...)
}

// checkStorageBucketConfig checks the input of the operation storage.bucket.config.
func checkStorageBucketConfig(in storageBucketConfigIn) error {
	if err := checkStorageIn(storageIn{ID: in.ID}, false); err != nil {
		return err
	}
	if err := quadlet.CheckStoragePort(in.Port); err != nil {
		return err
	}
	if err := validate.StorageBucket(in.Bucket); err != nil {
		return err
	}
	return checkStorageCorsOrigins(in.CorsOrigins)
}

// configureKnownStorageBucket gives a bucket of a storage instance that the agent has its
// public access block and its CORS rule. The caller holds the lock.
func (d *Deps) configureKnownStorageBucket(ctx context.Context, key, bucket string, origins []string) error {
	record, ok, err := d.State.StorageInstance(key)
	if err != nil {
		return err
	}
	if !ok {
		return fmt.Errorf("the agent has no storage instance %s", key)
	}
	return d.configureStorageBucket(ctx, storageBucketConfigIn{ID: key, Port: record.Port, Bucket: bucket, CorsOrigins: origins})
}

// configureStorageBucket sets the public access block and the CORS rule of a bucket with the
// identity of the agent. It is safe to run it again.
func (d *Deps) configureStorageBucket(ctx context.Context, in storageBucketConfigIn) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opStorageBucketConfig, in, nil)
	}
	agent, err := d.readStorageAgentKey(in.ID)
	if err != nil {
		return err
	}
	s3 := d.storageS3(in.Port, agent)
	path := "/" + in.Bucket
	block, _ := xml.Marshal(storagePublicAccessBlock{XMLNS: storageS3NS, BlockPublicAcls: true, IgnorePublicAcls: true, BlockPublicPolicy: true, RestrictPublicBuckets: true})
	if err := s3.send(ctx, http.MethodPut, path, "publicAccessBlock", block); err != nil {
		return fmt.Errorf("set the public access block of the bucket %s: %w", in.Bucket, err)
	}
	if len(in.CorsOrigins) == 0 {
		err := s3.send(ctx, http.MethodDelete, path, "cors", nil)
		var s3err *storageS3Error
		if errors.As(err, &s3err) && s3err.Code == "NoSuchCORSConfiguration" {
			return nil
		}
		if err != nil {
			return fmt.Errorf("remove the CORS configuration of the bucket %s: %w", in.Bucket, err)
		}
		return nil
	}
	cors, _ := xml.Marshal(storageCORSConfiguration{XMLNS: storageS3NS, Rules: []storageCORSRule{{
		AllowedHeaders: []string{"*"},
		AllowedMethods: storageCORSMethods,
		AllowedOrigins: in.CorsOrigins,
		ExposeHeaders:  []string{"ETag"},
		MaxAgeSeconds:  storageCORSMaxAge,
	}}})
	if err := s3.send(ctx, http.MethodPut, path, "cors", cors); err != nil {
		return fmt.Errorf("set the CORS configuration of the bucket %s: %w", in.Bucket, err)
	}
	return nil
}

// storagePublicAccessBlock is the body of PutPublicAccessBlock
// (PublicAccessBlockConfiguration in weed/s3api/s3api_public_access_block.go).
type storagePublicAccessBlock struct {
	XMLName               xml.Name `xml:"PublicAccessBlockConfiguration"`
	XMLNS                 string   `xml:"xmlns,attr"`
	BlockPublicAcls       bool     `xml:"BlockPublicAcls"`
	IgnorePublicAcls      bool     `xml:"IgnorePublicAcls"`
	BlockPublicPolicy     bool     `xml:"BlockPublicPolicy"`
	RestrictPublicBuckets bool     `xml:"RestrictPublicBuckets"`
}

// storageCORSConfiguration is the body of PutBucketCors (CORSConfiguration in
// weed/s3api/cors/cors.go).
type storageCORSConfiguration struct {
	XMLName xml.Name          `xml:"CORSConfiguration"`
	XMLNS   string            `xml:"xmlns,attr"`
	Rules   []storageCORSRule `xml:"CORSRule"`
}

type storageCORSRule struct {
	AllowedHeaders []string `xml:"AllowedHeader"`
	AllowedMethods []string `xml:"AllowedMethod"`
	AllowedOrigins []string `xml:"AllowedOrigin"`
	ExposeHeaders  []string `xml:"ExposeHeader"`
	MaxAgeSeconds  int      `xml:"MaxAgeSeconds"`
}

// storageS3Error is an error answer of the S3 API.
type storageS3Error struct {
	Status  int
	Code    string
	Message string
}

func (e *storageS3Error) Error() string {
	if e.Code == "" {
		return fmt.Sprintf("SeaweedFS answered with the status %d", e.Status)
	}
	return fmt.Sprintf("SeaweedFS answered with the status %d, %s: %s", e.Status, e.Code, e.Message)
}

// storageS3Client sends requests with the key of the agent to the S3 API of a storage
// instance.
type storageS3Client struct {
	address string
	key     sigV4Key
	http    *http.Client
}

// storageS3 gives the client of the S3 API of a storage instance on its port of the private
// service address. Only root can connect to that address.
func (d *Deps) storageS3(port int, agent s3Credential) *storageS3Client {
	return &storageS3Client{
		address: net.JoinHostPort(quadlet.ServiceAddress, strconv.Itoa(port)),
		key:     sigV4Key{AccessKey: agent.AccessKey, SecretKey: agent.SecretKey, Region: storageRegion, Service: "s3"},
		http: &http.Client{
			Timeout: 30 * time.Second,
			Transport: &http.Transport{DisableKeepAlives: true, DialContext: func(ctx context.Context, _, address string) (net.Conn, error) {
				return storageS3Dial(d, ctx, address)
			}},
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
	}
}

// send sends a request to the S3 API. It tries again for storageConfigWait when SeaweedFS does
// not know the key of the agent or the bucket yet. Each try has a new signature.
func (c *storageS3Client) send(ctx context.Context, method, path, query string, body []byte) error {
	deadline := time.Now().Add(storageConfigWait)
	for {
		err := c.once(ctx, method, path, query, body)
		var s3err *storageS3Error
		if err == nil || !errors.As(err, &s3err) || !storageS3Retry[s3err.Code] || time.Now().After(deadline) {
			return err
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(storageConfigRetry):
		}
	}
}

// once sends one request. A status of 2xx is a success. Each other status gives a
// *storageS3Error with the S3 error code of the answer.
func (c *storageS3Client) once(ctx context.Context, method, path, query string, body []byte) error {
	req, err := http.NewRequestWithContext(ctx, method, "http://"+c.address+path+"?"+query, bytes.NewReader(body))
	if err != nil {
		return err
	}
	if len(body) > 0 {
		req.Header.Set("Content-Type", "application/xml")
	}
	c.key.sign(req, sigV4Hash(body), time.Now())
	resp, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	answer, _ := io.ReadAll(io.LimitReader(resp.Body, 64<<10))
	if resp.StatusCode >= 200 && resp.StatusCode < 300 {
		return nil
	}
	e := &storageS3Error{Status: resp.StatusCode}
	var parsed struct {
		Code    string `xml:"Code"`
		Message string `xml:"Message"`
	}
	if xml.Unmarshal(answer, &parsed) == nil {
		e.Code, e.Message = parsed.Code, parsed.Message
	}
	return e
}

// storageAgentKeyPath gives the file with the key of the identity "cf-agent" of a storage
// instance.
func (d *Deps) storageAgentKeyPath(key string) string {
	return filepath.Join(d.storageConfigDir(key), storageAgentKeyFile)
}

// ensureStorageAgentKey gives the key of the identity "cf-agent" of a storage instance. A
// storage instance with no key gets a new random key. Root owns the file, and only root can
// read it. The caller is the root helper, after it made the config directory.
func (d *Deps) ensureStorageAgentKey(ctx context.Context, key string) (s3Credential, error) {
	c, err := d.readStorageAgentKey(key)
	if !errors.Is(err, fs.ErrNotExist) {
		return c, err
	}
	// rand.Text gives 26 characters of the base32 alphabet, A-Z and 2-7, with 130 random bits.
	// The access key ID has 100 random bits, and the secret key has 200.
	c = s3Credential{AccessKey: rand.Text()[:20], SecretKey: (rand.Text() + rand.Text())[:40]}
	b, _ := json.Marshal(c)
	path := d.storageAgentKeyPath(key)
	if _, err := host.WriteFile(path, string(b)+"\n", 0o600); err != nil {
		return s3Credential{}, err
	}
	if _, err := d.Run.Run(ctx, "chown", "root:root", path); err != nil {
		return s3Credential{}, err
	}
	return c, nil
}

// readStorageAgentKey reads the key of the identity "cf-agent" of a storage instance. The error
// of a storage instance with no key is fs.ErrNotExist.
func (d *Deps) readStorageAgentKey(key string) (s3Credential, error) {
	path := d.storageAgentKeyPath(key)
	b, err := os.ReadFile(path)
	if errors.Is(err, fs.ErrNotExist) {
		return s3Credential{}, fmt.Errorf("the storage instance %s has no key of the agent. Start the storage instance first: %w", key, err)
	}
	if err != nil {
		return s3Credential{}, err
	}
	var c s3Credential
	if err := json.Unmarshal(b, &c); err != nil || validate.StorageAccessKey(c.AccessKey) != nil || validate.StorageSecretKey(c.SecretKey) != nil {
		return s3Credential{}, fmt.Errorf("the key of the agent in %s is not valid", path)
	}
	return c, nil
}
