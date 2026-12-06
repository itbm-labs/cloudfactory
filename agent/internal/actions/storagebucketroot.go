package actions

import (
	"cmp"
	"context"
	"encoding/json"
	"fmt"
	"slices"
	"strconv"
	"strings"

	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The root work of the buckets and the keys of a storage instance (docs/storage.md#buckets).
// The worker gives the ID of a storage instance, a bucket name and the keys. The root helper
// checks them, and makes the commands and the identity file itself.

// storageBucketIn is the input of the operation storage.bucket.
type storageBucketIn struct {
	ID     string
	Bucket string
	// Delete removes the bucket and its objects.
	Delete bool
}

// storageKeysIn is the input of the operation storage.keys.
type storageKeysIn struct {
	ID   string
	Keys []s3Key
	// Panel is the key of the panel. It is nil when the job has no key of the panel.
	Panel *s3Credential
}

// The addresses of the master and the filer of SeaweedFS in the container (StorageArgs: the
// default ports, on 127.0.0.1 only).
const (
	storageMaster = "127.0.0.1:9333"
	storageFiler  = "127.0.0.1:8888"
)

// storageBucket makes or removes a bucket with "weed shell" in the container of a storage
// instance. A bucket that exists, or that does not exist for a removal, gives no change. The
// list of the buckets after the command shows that the change is complete. Removal of a bucket
// also removes its objects and its volumes.
func (d *Deps) storageBucket(ctx context.Context, key, bucket string, remove bool) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opStorageBucket, storageBucketIn{ID: key, Bucket: bucket, Delete: remove}, nil)
	}
	names, err := d.storageBucketNames(ctx, key)
	if err != nil {
		return err
	}
	if names[bucket] != remove {
		return nil
	}
	command, verb := "s3.bucket.create -name "+bucket, "make"
	if remove {
		command, verb = "s3.bucket.delete -name "+bucket, "remove"
	}
	if _, err := d.weedShell(ctx, key, command); err != nil {
		return err
	}
	if names, err = d.storageBucketNames(ctx, key); err != nil {
		return err
	}
	if names[bucket] == remove {
		return fmt.Errorf("SeaweedFS did not %s the bucket %s", verb, bucket)
	}
	return nil
}

// storageBucketNames gives the buckets of a storage instance.
func (d *Deps) storageBucketNames(ctx context.Context, key string) (map[string]bool, error) {
	out, err := d.weedShell(ctx, key, "s3.bucket.list")
	if err != nil {
		return nil, err
	}
	return parseStorageBuckets(out), nil
}

// parseStorageBuckets reads the output of "s3.bucket.list". Each bucket is on one line, with
// two spaces before the name and a tab after it, for example "  photos\tsize:0\t...".
func parseStorageBuckets(out string) map[string]bool {
	names := map[string]bool{}
	for line := range strings.SplitSeq(out, "\n") {
		rest, ok := strings.CutPrefix(line, "  ")
		if !ok {
			continue
		}
		if name, _, ok := strings.Cut(rest, "\t"); ok && validate.StorageBucket(name) == nil {
			names[name] = true
		}
	}
	return names
}

// weedShell runs commands of "weed shell" in the container of a storage instance, as its Unix
// user. The commands go on stdin. In SeaweedFS 4.55, "weed shell" with no terminal fails when a
// command fails (RunShell in weed/shell/shell_liner.go). The root file system of the container
// is read-only, so HOME is /tmp.
func (d *Deps) weedShell(ctx context.Context, key, commands string) (string, error) {
	account := storageUser(key)
	uid, err := d.Host.LookupUID(account)
	if err != nil {
		return "", err
	}
	return d.Run.RunInput(ctx, commands+"\n", "runuser", "-u", account, "--", "env", "XDG_RUNTIME_DIR=/run/user/"+strconv.Itoa(uid),
		"podman", "exec", "-i", "--env", "HOME=/tmp", quadlet.StorageContainer(key),
		"weed", "shell", "-master="+storageMaster, "-filer="+storageFiler)
}

// setStorageKeys writes the identity file of a storage instance with the keys, the key of the
// panel and the key of the agent, and tells SeaweedFS to read it again. The signal goes also
// when the file did not change: a job that stopped after the write runs again, and SeaweedFS
// must get the keys of the file.
func (d *Deps) setStorageKeys(ctx context.Context, key string, keys []s3Key, panel *s3Credential) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opStorageKeys, storageKeysIn{ID: key, Keys: keys, Panel: panel}, nil)
	}
	agent, err := d.ensureStorageAgentKey(ctx, key)
	if err != nil {
		return err
	}
	if _, err := d.writeStorageIdentities(ctx, key, storageIdentities(agent, keys, panel), true); err != nil {
		return err
	}
	// SeaweedFS reads the identity file again when it gets SIGHUP. It keeps the keys that it
	// has when it cannot read the file.
	_, err = d.Host.Podman(ctx, storageUser(key), "kill", "--signal", "HUP", quadlet.StorageContainer(key))
	return err
}

// s3Identity is an identity of the identity file of SeaweedFS (s3.json).
type s3Identity struct {
	Name        string         `json:"name"`
	Credentials []s3Credential `json:"credentials"`
	Actions     []string       `json:"actions"`
}

type s3Credential struct {
	AccessKey string `json:"accessKey"`
	SecretKey string `json:"secretKey"`
}

// The names of the identities of the agent and of the panel in the identity file. The name of
// the identity of a key is the ID of the key, a ULID in lower case: it cannot be one of these
// names.
const (
	storageAgentIdentity = "cf-agent"
	storagePanelIdentity = "cf-panel"
)

// storageIdentities gives the identity file of a storage instance with the keys, then the
// identity of the agent and the identity of the panel. Each key gets the actions of its grants,
// for its buckets only, for example "Read:photos". The keys and the actions are sorted, so that
// the same keys give the same file.
//
//   - The agent gets the bare action "Admin": it sets the public access block and the CORS rule
//     of each bucket (storagebucketconfig.go).
//   - The panel gets the bare actions of storagePanelActions, for all buckets of the storage
//     instance. A storage instance has the buckets of one customer, so a new bucket needs no
//     new keys. With no key of the panel (nil), the file has no identity of the panel.
func storageIdentities(agent s3Credential, keys []s3Key, panel *s3Credential) string {
	identities := make([]s3Identity, 0, len(keys)+2)
	for _, k := range slices.SortedFunc(slices.Values(keys), func(a, b s3Key) int { return cmp.Compare(a.ID, b.ID) }) {
		actions := []string{}
		for _, g := range k.Grants {
			for _, a := range storageGrantActions[g.Access] {
				actions = append(actions, a+":"+g.Bucket)
			}
		}
		slices.Sort(actions)
		identities = append(identities, s3Identity{
			Name:        k.ID,
			Credentials: []s3Credential{{AccessKey: k.AccessKey, SecretKey: k.SecretKey}},
			Actions:     slices.Compact(actions),
		})
	}
	identities = append(identities, s3Identity{Name: storageAgentIdentity, Credentials: []s3Credential{agent}, Actions: []string{"Admin"}})
	if panel != nil {
		identities = append(identities, s3Identity{Name: storagePanelIdentity, Credentials: []s3Credential{*panel}, Actions: storagePanelActions})
	}
	b, _ := json.MarshalIndent(map[string]any{"identities": identities}, "", "  ")
	return string(b) + "\n"
}
