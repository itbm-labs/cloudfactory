# Storage

A server with the role `storage` gives the customers S3-compatible object storage for their
websites. The storage uses [SeaweedFS](https://github.com/seaweedfs/seaweedfs) (licence
Apache-2.0).

This release has the storage servers, the storage instances, the buckets and the keys. The
variables of the websites, the presigned links, the usage alerts and the backups of the buckets
come in later changes. Refer to [status.md](status.md).

> Not tested on a real server. The agent, the image and the unit have tests with a fake
> runner only.

## Overview

- A storage server is a server with the role `storage`. It also can have other roles.
- An administrator sets the host name of the S3 endpoint of the storage server, for example
  `s3.example.net`. The edge proxy of the server gets a TLS certificate for this name.
- Each customer has one storage instance on a storage server. A storage instance is one
  SeaweedFS process: `weed server` with a master, a volume server, a filer and the S3 API.
- Each storage instance has its own Unix user, its own gVisor sandbox and its own limits for
  the CPU, the memory and the disk space, as a database server has.
- The S3 clients use path-style addresses: `https://<host name>/<bucket>/<key>`.
- A customer makes its buckets and its keys in the panel. The first bucket of a customer makes
  its storage instance.
- A key can use only the buckets of its grants, with read access or write access.
- The plan of the customer limits the number of buckets and the S3 storage. Refer to
  [Plan limits](#plan-limits).

## Why one process for each customer

One SeaweedFS process for all customers is smaller, but it has these problems:

- CVE-2026-54917 and CVE-2026-58372 let a user of the S3 API read or change the data of a
  different identity in the same process. A fault of this type in a process of one customer
  gives access only to the data of that customer.
- The bucket quota of SeaweedFS is soft: a client can write more data before SeaweedFS
  refuses writes. With one process for each customer, the user quota of the Unix user of the
  storage instance is the hard limit. A customer that fills its disk cannot fill the disk of
  the server or the storage of a different customer.
- A customer that sends many requests uses only the CPU time and the memory of its own
  storage instance.

## Set up a storage server

1. Select a host name for the S3 endpoint, for example `s3.example.net`.
2. At the DNS provider of the name, add an A record with the public IPv4 address of the
   server. If the server has an IPv6 address, also add an AAAA record.
3. Open the page of the server. In the card **Storage**, type the host name and select
   **Turn on storage**. The server gets the role `storage`. With the CLI:

   ```sh
   cf servers set web-2 --roles web,database,storage
   cf storage setup web-2 --hostname s3.example.net
   ```

4. Wait for the job. The job checks the SeaweedFS image, adds the host name to the edge
   proxy and gets the TLS certificate. The status of the card then is **Running**.

A new server can get the role when you install it. Give `--roles storage` to the installation
script, or add the role to the other roles, for example `--roles web,storage`. Then do steps 1
to 4.

The agent of the server must have the feature `storage`. If the card shows an error about the
agent, update the agent first.

You cannot change the host name while the server has storage instances, because the websites
use the name. Remove the storage instances first.

The host name must be a name that nothing else in the panel uses: the S3 endpoint of a
different server, a mail server, a mail cluster, the panel, the panel of a reseller, a plugin,
a website or a domain. The panel then reserves the name and each name in it, for example
`bucket.s3.example.net`. A customer cannot add these names to a website or a DNS zone. The
panel also refuses a certificate of a customer that is valid for the host name.

If the job fails, the server keeps the new host name with the status **Failed**. Correct the
cause, and save the host name again.

## Make a storage instance

Only an administrator with the team role Manager or Operator makes, changes and removes
storage instances.

The first bucket of a customer makes its storage instance. Refer to
[Make a bucket](#make-a-bucket). Make a storage instance yourself only to select the storage
server or the limits.

1. Go to **Storage**.
2. Select **New storage instance**.
3. Select the customer.
4. Optional: select the storage server. With **Automatic**, the panel selects the ready
   storage server with the smallest total disk limit of its storage instances.
5. Optional: change the limits. The defaults are 1 vCPU, 512 MB memory and 10 GB disk.
6. Select **Create storage instance**.

With the CLI:

```sh
cf storage create --customer CUSTOMER_ID --vcpus 1 --memory-mb 512 --disk-gb 10
```

With no limits, the storage instance gets 1 vCPU, 512 MB memory and all the free S3 storage of
the plan as its disk limit, as for the first bucket.

The limits have these minimums:

| Limit  | Minimum |
| ------ | ------- |
| Memory | 256 MB  |
| Disk   | 1 GB    |

The disk limit must fit in the free S3 storage of the plan of the customer. Refer to
[Plan limits](#plan-limits).

A customer has a maximum of one storage instance on each storage server. A storage server has
a maximum of 1000 storage instances.

If the job fails, the status of the storage instance is **Failed**. Correct the cause. Then, in
the row of the storage instance, open the menu and select **Try again**. With the CLI, use
`cf storage retry STORAGE_INSTANCE`. The panel then also makes the buckets of the storage
instance again and writes its keys again. For the buckets and the keys that exist, these jobs
make no change.

A job of a bucket or of the keys also starts the storage instance. If such a job succeeds after
the job of the storage instance failed, the panel sends the job of the storage instance again.

## Change the limits

1. Go to **Storage**.
2. In the row of the storage instance, open the menu and select **Change limits**.
3. Type the new limits and select **Save limits**.

With the CLI:

```sh
cf storage set STORAGE_INSTANCE --disk-gb 20
```

The disk limits of all storage instances of the customer must fit in the S3 storage of its
plan.

SeaweedFS starts again with the new limits. The S3 endpoint does not answer for some seconds.
To make the disk smaller, the agent stops SeaweedFS, makes the disk smaller and starts
SeaweedFS again. If the data needs more space than the new limit, the job fails and the
storage instance keeps its old limits. If SeaweedFS does not start with the new limits, the
storage instance also keeps its old limits.

If the storage instance has the status **Failed**, a change of the limits makes it again with
the new limits, as **Try again** does. It also makes the buckets and the keys again. If this job
fails, the storage instance keeps the new limits, and its status is **Failed** again. You cannot
make the storage instance of a suspended customer again.

## Remove a storage instance

1. Go to **Storage**.
2. In the row of the storage instance, open the menu and select **Remove**.
3. Select **Remove storage instance**.

With the CLI:

```sh
cf storage delete STORAGE_INSTANCE
```

The job does these steps:

1. It stops SeaweedFS.
2. It removes the Unix user, the buckets and the files. You cannot restore them.
3. It removes the routes of the buckets from the edge proxy.

When the job is complete, the panel removes the records of the storage instance, its buckets and
its keys. If the job fails, the result depends on the step:

- In step 1, the storage instance gets its previous status again.
- In step 2, the status of the storage instance is **Failed**, because SeaweedFS does not
  operate. The agent does not start it again. Remove the storage instance again, or select
  **Try again** to make it again. **Try again** also makes its buckets and its keys again,
  because the job possibly removed a part of the data.
- In step 3, the data is gone, and the panel removes the records. The next job of the edge
  proxy removes the routes.

You cannot remove a storage instance while a job of the storage instance, of its buckets or of
its keys runs. Wait until the job is complete.

## Buckets

A bucket holds the objects (the files) of a customer. Each bucket is in one storage instance.
The buckets are private: only a key with a grant for the bucket can use it.

The status of a bucket is one of these:

| Status       | Meaning                                                                         |
| ------------ | ------------------------------------------------------------------------------- |
| **Creating** | The agent makes the bucket.                                                     |
| **Ready**    | The bucket operates.                                                            |
| **Failed**   | The agent could not make the bucket, or a removal failed after its first step.  |
| **Removing** | The agent removes the bucket and its objects.                                   |

### Make a bucket

A user that controls the customer makes its buckets and its keys: the website owner, the
reseller of the customer and an administrator. A team member needs the team role Manager, or
the team role Operator in an administrator account. The team roles Support, Collaborator and
Viewer can only read the buckets and the keys. An API token needs the scope `storage:write`.

1. Go to **Storage**.
2. Select **New bucket**.
3. Type the name of the bucket, for example `acme-photos`.
4. If you control more than one customer, select the customer.
5. Select **Create bucket**.
6. Wait for the job. The status of the bucket then is **Ready**.

With the CLI:

```sh
cf storage buckets create acme-photos
```

The CLI has these commands for the buckets. BUCKET is the name or the ID of a bucket.

```text
cf storage buckets list [--customer ID] [--storage-instance ID]
cf storage buckets create NAME [--customer ID] [--storage-instance ID]
cf storage buckets retry BUCKET
cf storage buckets delete BUCKET
```

The name of a bucket has these rules:

- It has 3 to 63 characters.
- It has only lower-case letters, digits and hyphens (`-`). It has no dots.
- It starts and ends with a letter or a digit.
- It does not start with `xn--` or `sthree-`. It does not end with `-s3alias`, `--ol-s3`,
  `--x-s3` or `--table-s3`. Amazon S3 keeps these forms for its own use.
- It is not `filemeta`, `healthz`, `readyz` or `status`. SeaweedFS uses these names.
- It is unique on all storage servers of the panel. If a different customer has the name, the
  panel refuses it. Use a different name, for example with the name of your company.

You cannot change the name of a bucket.

If the customer has no storage instance, the first bucket makes one:

- The panel selects the ready storage server with the smallest total disk limit of its storage
  instances.
- The storage instance gets 1 vCPU and 512 MB memory.
- The disk limit of the storage instance is the free S3 storage of the plan of the customer.

The panel then starts two jobs: one job for the storage instance and one job for the bucket.

A new bucket goes in the storage instance of the customer. If the customer has more than one
storage instance, the bucket goes in the oldest storage instance that operates. To select a
different storage instance, use `--storage-instance`, or select it in the dialog.

If the job fails, the status of the bucket is **Failed**. Correct the cause. Then, in the row
of the bucket, open the menu and select **Try again**. With the CLI, use
`cf storage buckets retry BUCKET`.

If the storage instance has the status **Failed**, the panel cannot make buckets or keys in it,
and **Try again** of a bucket or a key fails. An administrator must make the storage instance
again first. In the row of the storage instance, open the menu and select **Try again**. With
the CLI, use `cf storage retry STORAGE_INSTANCE`.

### Remove a bucket

> The removal of a bucket removes all its objects. You cannot restore them.

1. Go to **Storage**.
2. In the card **Buckets**, open the menu in the row of the bucket and select **Remove**.
3. Select **Remove bucket**.

You cannot remove a bucket while its status is **Creating**. Wait until the job is complete.
You cannot remove a bucket of a storage instance with the status **Failed**. An administrator
must make the storage instance again first.

With the CLI:

```sh
cf storage buckets delete acme-photos
```

The job does these steps:

1. It removes the grants for the bucket from the keys. The keys then cannot use the bucket.
2. It removes the bucket and all its objects.
3. It removes the route of the bucket from the edge proxy.

When the job is complete, the panel removes the bucket. A new bucket can then use the name.

If the job fails in step 1, the bucket gets its previous status again. If the job fails in a
later step, SeaweedFS possibly removed the bucket, and the status of the bucket is **Failed**.
Remove the bucket again, or select **Try again** to make it again. In the two cases, the panel
gives the keys their grants for the bucket again. The keys with a grant for the bucket have the
status **Pending** until the agent wrote the keys.

While the panel removes a bucket, a change of a key keeps the grant of the key for the bucket.

## The keys

A key gives an S3 client access to buckets. A key has an access key ID, a secret key and
grants. Each grant gives one bucket and an access level. A key can use only the buckets of its
grants. A key is in one storage instance. Its grants can have only the buckets of that storage
instance.

The access levels are these:

| Access  | S3 actions                 | The client can                                |
| ------- | -------------------------- | --------------------------------------------- |
| `read`  | Read, List                 | Download and list the objects.                |
| `write` | Read, List, Tagging, Write | Also upload, replace, tag and remove objects. |

No key gets the S3 action Admin. A key cannot make or remove a bucket. It cannot change the
ACLs or the policy of a bucket.

> The storage server refuses an upload with an ACL header with the status 403. This is also
> true for `x-amz-acl: private`. A key has no permission to set ACLs, and SeaweedFS examines
> this permission for each ACL header. Configure your S3 client to send no ACL headers
> (`x-amz-acl` and `x-amz-grant-*`). Refer to the list below the client settings.

The status of a key is one of these:

| Status       | Meaning                                                                       |
| ------------ | ----------------------------------------------------------------------------- |
| **Pending**  | The agent did not write the key to the storage instance yet.                  |
| **Active**   | The storage instance has the key.                                             |
| **Failed**   | The agent could not write the key. Select **Try again** to write it again.    |
| **Removing** | The agent removes the key. The key operates until the agent wrote the others. |

The panel and the agent keep the newest keys on the server. Refer to
[The keys in SeaweedFS](#the-keys-in-seaweedfs).

### Make a key

The customer must have a bucket before it makes a key.

1. Go to **Storage**.
2. Select **New key**.
3. Type a name for the key, for example `Shop uploads`.
4. For each bucket that the key needs, select the bucket and the access level.
5. Select **Create key**.
6. Copy the secret key, and keep it in a safe place. The panel shows the secret key one time
   only.
7. Wait for the job. The status of the key then is **Active**.

With the CLI:

```sh
cf storage keys create "Shop uploads" --grant acme-photos=write --grant acme-backups=read
```

The CLI has these commands for the keys. KEY is the ID or the access key ID of a key. BUCKET is
the name or the ID of a bucket. Give `--grant` one time for each bucket.

```text
cf storage keys list [--customer ID] [--storage-instance ID]
cf storage keys get KEY
cf storage keys create NAME [--grant BUCKET=read|write]... [--customer ID] [--storage-instance ID]
cf storage keys set KEY [--name NAME] [--grant BUCKET=read|write]... [--no-grants]
cf storage keys retry KEY
cf storage keys delete KEY
```

Give these values to the S3 client:

| Setting           | Value                                                                        |
| ----------------- | ---------------------------------------------------------------------------- |
| Endpoint          | The S3 endpoint of the storage server, for example `https://s3.example.net`. |
| Region            | `us-east-1`.                                                                 |
| Access key ID     | The access key ID of the key, for example `CF6GZQIZ17KBPMD6URXB`.            |
| Secret access key | The secret key.                                                              |
| Addressing style  | Path-style.                                                                  |

The S3 clients must use path-style addresses: `https://<host name>/<bucket>/<key>`. The
storage server does not accept virtual-host addresses (`https://<bucket>.<host name>/<key>`)
yet. Set the addressing style of your client, for example:

- AWS SDK for JavaScript: `forcePathStyle: true`.
- AWS SDK for PHP: `'use_path_style_endpoint' => true`.
- AWS CLI: `aws configure set default.s3.addressing_style path`.

The S3 clients must not send ACL headers:

- AWS CLI and AWS SDKs: do not give an ACL (`--acl`, `ACL`). They then send no ACL header.
- rclone: set `acl` to an empty value. rclone then sends no ACL header.
- Laravel and other Flysystem clients: the Flysystem S3 adapter sends an ACL with each upload,
  also with the visibility `private`. These clients cannot upload to the storage server yet.

The name of a key has 100 characters or fewer. It is unique in the storage instance. A storage
instance can have 100 keys, and a key can have 100 grants. A key with no grants is valid, but
it cannot use a bucket.

The key is in the storage instance of its first bucket. A key with no grants is in the storage
instance of the customer. To select a different storage instance, use `--storage-instance`.

If the job fails, the status of the key is **Failed**. Correct the cause. Then, in the row of
the key, open the menu and select **Try again**. With the CLI, use `cf storage keys retry KEY`.
The agent then writes all the keys of the storage instance again. The next change of a key of
the storage instance, or the removal of one of its buckets, also writes the key.

### Change a key

You can change the name and the grants of a key. You cannot see the secret key again. If you
lose the secret key, make a new key and remove the old key.

1. Go to **Storage**.
2. In the card **Keys**, open the menu in the row of the key and select **Change**.
3. Change the name or the grants.
4. Select **Save key**.

With the CLI:

```sh
cf storage keys set KEY --grant acme-photos=read
```

`--grant` replaces all the grants of the key. `--no-grants` removes all the grants.

A new name does not start a job. New grants start a job that writes the keys. The key has the
status **Pending** until the job is complete. Until then, the key operates with its old grants.

### Remove a key

1. Go to **Storage**.
2. In the card **Keys**, open the menu in the row of the key and select **Remove**.
3. Select **Remove key**.

With the CLI:

```sh
cf storage keys delete KEY
```

The key operates until the agent wrote the other keys. Then the panel removes the key. An S3
client with the key then gets the status 403.

If the job fails, the key keeps the status **Removing**, and the key still operates. The row of
the key shows the error while the job is in the list of the newest jobs. Correct the cause. Then
open the menu in the row of the key and select **Remove** again. With the CLI, use
`cf storage keys delete KEY` again.

## Plan limits

The plan of the customer has two limits for S3 storage. Refer to [plans.md](plans.md).

| Limit      | Key               | Default | What it limits                                                 |
| ---------- | ----------------- | ------- | -------------------------------------------------------------- |
| S3 buckets | `storage_buckets` | 0       | The number of buckets of the customer. 0 turns S3 storage off. |
| S3 storage | `storage_bytes`   | 10 GB   | The total disk limit of the storage instances of the customer. |

These rules apply:

- A plan has no S3 storage until you set `storage_buckets` to 1 or more.
- For a reseller, `storage_buckets` is the total of the reseller and its customers. A customer
  of a reseller needs a free bucket in its own plan and in the plan of the reseller.
- `storage_bytes` applies to each customer alone. The S3 storage of the customers of a reseller
  does not count against the plan of the reseller.
- The first bucket gives its storage instance all the free S3 storage of the plan as its disk
  limit. A storage instance needs 1 GB or more.
- When the plan gets more S3 storage, the storage instance keeps its disk limit. To give the
  storage instance more disk space, an administrator changes its limits. Refer to
  [Change the limits](#change-the-limits).
- A customer cannot get a plan with fewer buckets or less S3 storage than it uses.

The panel shows these messages. They name the plan, for example the plan Business:

- *The Business plan does not include S3 storage.* The plan has 0 buckets. Ask your provider
  for a different plan.
- *The Business plan allows 2 buckets.* The customer has all the buckets of its plan. Remove a
  bucket, or ask for a larger plan.
- *The Business plan of your provider allows 10 buckets in total.* Your provider and its
  customers have all the buckets of the plan of your provider. Ask your provider.
- *The Business plan allows 10 buckets in total, for you and your customers.* You are a
  reseller, and you and your customers have all the buckets of your plan. Remove a bucket, or
  ask for a larger plan.
- *The Business plan has no free S3 storage for a new storage instance.* The other storage
  instances of the customer use all the S3 storage of the plan, or the plan has less than 1 GB.
  Ask for a larger plan.
- *The Business plan of Acme Ltd allows 10 GB of S3 storage.* An administrator gave a storage
  instance a disk limit that is more than the free S3 storage. Give the customer a different
  plan, or a smaller disk.
- *No storage server can get a storage instance for this customer.* No storage server is
  ready. Ask your provider to set up storage on a server.
- *A bucket with this name exists.* A different bucket on a storage server has the name. Use a
  different name.
- *This customer has no S3 storage. Make a bucket first.* A key needs a storage instance. Make
  a bucket first.

## How a storage instance operates

### The Unix user

The Unix user of a storage instance is `s3-<ID>`, with the ID of the storage instance in lower
case. Its UID is in the range of the users of the database servers, 10000 to 19999. The
firewall refuses each new outbound connection of a UID in this range. Thus SeaweedFS answers
its clients, but cannot open a connection to the internet, to a private network or to a
service of the server.

The Unix user owns the data of the storage instance. Its user quota is the disk limit. On a
file system with no user quotas, the agent makes a disk image with the size of the limit, as
for a database server. Refer to [architecture.md](architecture.md#disk-limit).

### The files

The files of a storage instance are in the directory of the database servers
(`/var/lib/cf-db` by default):

| Path                    | Contents                                                                   |
| ----------------------- | -------------------------------------------------------------------------- |
| `storage/<id>/disk`     | The disk: a directory, or the mount point of the disk image. Root owns it. |
| `storage/<id>/disk/data`| The data of SeaweedFS. The Unix user owns it, with the mode 0700.          |
| `storage/<id>/disk.img` | The disk image. Only on a file system with no user quotas.                 |
| `storage/<id>/config`   | `s3.json`, the S3 identities. Root owns the file. Only the group of the Unix user can read it. |
| `homes/s3-<id>`         | The home directory of the Unix user, with its Podman storage.              |

A new storage instance has an empty identity file. SeaweedFS then refuses each request,
also a request with no signature.

### The container

The unit of a storage instance is `cf-storage-<id>.container` in the systemd user services of
its Unix user. The root helper of the agent writes it. The worker of the agent cannot give
the text of the unit.

- The container runs in gVisor, with no capabilities, `NoNewPrivileges` and a read-only root
  file system.
- SeaweedFS runs as the user `weed` of the image (UID 999). This UID is the Unix user of the
  storage instance on the host.
- The limits of the CPU and the memory are on the cgroup of the service.
- The container publishes only the S3 API (port 8333) on the private service address
  `169.254.77.1`, on a port from 18000 to 18999. Only root and the edge proxy can connect to
  this address.

### The arguments of SeaweedFS

The agent starts `weed server` with these settings:

- The master, the volume server and the filer listen only on `127.0.0.1` in the container.
- The S3 API listens on all addresses of the container. The container publishes only its
  port.
- The IAM API, the embedded IAM API on the S3 port (`-s3.iam=false`), WebDAV, SFTP, the
  Iceberg endpoint, the Lance endpoint and the telemetry of the master are off. The command gives these values also when they are the defaults of
  SeaweedFS 4.55. Thus a new version with different defaults does not open them.
- `-s3.config` gives the identity file. The S3 API refuses each request that has no key of
  this file.
- `-s3.autoCreateBucket=false`: an upload to a bucket that does not exist does not make the
  bucket. Only the panel makes buckets.
- `-volume.max=256`: a storage instance has a maximum of 256 volumes. A volume uses disk
  space only when it gets data.
- `-master.volumeSizeLimitMB`: 1/16 of the disk limit, from 64 MB to 1024 MB. A small volume
  size lets a small disk have more buckets.

The image has `/etc/seaweedfs/master.toml`:

- `copy_1 = 1`: the master makes one new volume when a bucket needs one, not 7.
- The maintenance of the master removes the metadata logs of the filer that are older than
  7 days, the empty volumes, and the multipart uploads that did not end in 24 hours.

### The keys in SeaweedFS

> Not tested on a real server. The jobs of the buckets and the keys have tests with a fake
> runner only. Nobody has run them with a real SeaweedFS.

The panel is the only source of the keys. The IAM API of SeaweedFS is off, so nothing else can
make or change a key.

- Each change of the keys increases the keys version of the storage instance: a new key, new
  grants and the removal of a key. The removal of a bucket also increases it, because the keys
  lose their grants for the bucket.
- The job that the panel keeps does not have the keys. The panel adds the current keys and the
  keys version to each job when it sends the job to the agent.
- The agent writes `s3.json` only when the keys version of the job is newer than the version
  that it wrote last. Thus the jobs can run in a different order, and the server keeps the
  newest keys.
- The agent reports the keys version of the server in the result of the job. A job that the
  panel sends late can write newer keys than the version of the job. The panel then uses the
  version of the server to find the keys that are on the server.
- The agent refuses more than 100 keys for a storage instance, and more than 1000 grants for a
  key (one grant for each bucket of a customer). The worker and the root helper of the agent
  both do this check.
- After the write, the agent sends `SIGHUP` to SeaweedFS. SeaweedFS then reads the file again.
  When SeaweedFS cannot read the file, it keeps its old keys.
- The secret keys are never in a command line. The worker of the agent gives the keys to the
  root helper on its socket. The root helper writes the file.
- Each key is one identity in `s3.json`. The identity gets the S3 actions of the grants of the
  key, for its buckets only, for example `Read:acme-photos` and `List:acme-photos`.
- A key is **Pending** until a job with its keys version, or a newer version, is complete. The
  key is then **Active**. If the job of the key fails, the key is **Failed**.
- A removed key stays in `s3.json` until a newer job writes the other keys.

### The buckets in SeaweedFS

- The agent makes a bucket with `weed shell` in the container of the storage instance, as the
  Unix user of the storage instance. The command `s3.bucket.create` goes on the standard input
  of `weed shell`.
- Then the agent reads the list of the buckets (`s3.bucket.list`). It makes sure that the
  bucket is in the list. A bucket that exists gives no change.
- To remove a bucket, the agent first writes the keys with no grants for the bucket. Then it
  runs `s3.bucket.delete` and makes sure that the bucket is not in the list. SeaweedFS removes
  the objects and the volumes of the bucket.
- When a removal of a storage instance stopped SeaweedFS, the agent marks the record of the
  storage instance. The agent then does not start the storage instance again, also not at the
  start of the agent. A later removal of a bucket fails. A job that makes a bucket or writes
  the keys has the record of the panel: it makes the storage instance again and removes the
  mark. The panel sends these jobs only after an administrator made the storage instance
  again. If the stop fails, the agent does not mark the record, and the storage instance gets
  its previous status again.
- The agent keeps the storage instance of each bucket in its state. The edge proxy gets a route
  for each bucket from this record. The jobs of different storage instances run at the same
  time. A lock in the agent makes each change of the route one step, so that a job does not
  put a route with old data.
- A job that makes a bucket or writes the keys has the data of the storage instance. When this
  job runs before the job that makes the storage instance, it makes the storage instance first.
  A job that removes a bucket of a storage instance that the agent does not have changes
  nothing.

### The jobs

Each job of a storage instance, of its buckets and of its keys has the reference
`storage-instance:<ID>`, with the ID of the storage instance. The agent runs the jobs of one
storage instance one at a time. The jobs have these steps:

- `DeleteStorageBucket`: **Write keys**, **Remove bucket** and **Configure edge proxy**.

- `DeleteStorageInstance`: **Stop SeaweedFS**, **Remove data** and **Configure edge proxy**.

- `SetStorageBucket`: **Start SeaweedFS**, **Create bucket** and **Configure edge proxy**.

- `SetStorageInstance`: **Start SeaweedFS**.

- `SetStorageKeys`: **Start SeaweedFS** and **Write keys**.

### The edge proxy

The edge proxy of the storage server has the route `cf-storage` for the host name of the S3
endpoint. The edge proxy gets the TLS certificate for the name. The route has these parts, in
this order:

- One route for each bucket, for the paths `/<bucket>` and `/<bucket>/*`. It sends the request
  to the S3 port of the storage instance of the bucket, on the private service address. The
  connection to the storage instance has a time limit of 3 seconds. The body of a request has
  no time limit, so large uploads and downloads operate.
- The path `/` gives a page with a short text, for a browser.
- Each other path gets the S3 error `NoSuchBucket` with the status 404.

Caddy matches the paths with no case, and after it cleans them. The storage instance gets the
original path and the `Host` header of the request. Thus the route does not keep the customers
apart. The storage instance keeps them apart, because each storage instance has only the keys
of its own customer. A request that goes to the storage instance of a different customer gets
the status 403.

These requests do not operate:

- A request for the list of all buckets (`ListBuckets`, `GET /`). The clients must use a
  bucket. For example, `aws s3 ls` with no bucket does not operate. Use
  `aws s3 ls s3://<bucket>/`.
- A request with a virtual-host address, for example `https://<bucket>.<host name>/`. The
  clients must use path-style addresses.

> Not tested on a real server. A check with a real build of Caddy 2.11.7 and fake upstreams
> examined the routes.

## The image

The image `seaweedfs` (`images/seaweedfs`) has SeaweedFS 4.55 on Debian 13. The build
downloads the release archive of SeaweedFS and checks its SHA-256 sum for each architecture
(amd64 and arm64).

To change the version of SeaweedFS:

1. Read the release notes of SeaweedFS. Find the changes to the defaults of `weed server`.
2. In `images/seaweedfs/Containerfile`, change `SEAWEEDFS_VERSION` and the two checksums.
3. Change the arguments in `agent/internal/quadlet/storage.go` if necessary.
4. Do the checks in [Check a storage server](#check-a-storage-server).

## Memory

The memory use of SeaweedFS 4.55 is not measured. The default memory limit is 512 MB, and
the minimum is 256 MB.

> Not tested on a real server. Measure the memory use before you change the defaults.

To measure the memory use of a storage instance:

1. Make a storage instance with the default limits.
2. On the server, find the service of the storage instance:

   ```sh
   systemctl --user --machine=s3-<id>@ status cf-storage-<id>.service
   ```

3. Read the memory of the service with no data and after you write 1000 files to a bucket:

   ```sh
   systemctl --user --machine=s3-<id>@ show -p MemoryCurrent cf-storage-<id>.service
   ```

## Check a storage server

Do these checks on a test server after a change to the image, the unit or the arguments.

1. Set up storage on the server, and make a storage instance.
2. Make sure that the status of the storage instance is **Running**.
3. Make sure that the container publishes only one port:

   ```sh
   runuser -u s3-<id> -- env XDG_RUNTIME_DIR=/run/user/$(id -u s3-<id>) podman port cf-storage-<id>
   ```

4. Make sure that a request with no key gets the status 403:

   ```sh
   curl -s -o /dev/null -w '%{http_code}\n' http://169.254.77.1:<port>/
   ```

5. Make sure that a website user cannot connect to the port. As a website user, run the
   command of step 4. The connection must fail.
6. Make a bucket. Refer to [Make a bucket](#make-a-bucket).
7. Make a key with write access to the bucket. Refer to [Make a key](#make-a-key).
8. On a computer with the AWS CLI, give the key to the AWS CLI:

   ```sh
   export AWS_ACCESS_KEY_ID=<access key ID>
   export AWS_SECRET_ACCESS_KEY=<secret key>
   export AWS_DEFAULT_REGION=us-east-1
   aws configure set default.s3.addressing_style path
   ```

9. Upload a file:

   ```sh
   aws --endpoint-url https://<host name> s3 cp test.txt s3://<bucket>/
   ```

10. Download the file:

    ```sh
    aws --endpoint-url https://<host name> s3 cp s3://<bucket>/test.txt copy.txt
    ```

11. Make sure that the two files are the same:

    ```sh
    cmp test.txt copy.txt
    ```

12. Make a key with read access to the bucket.
13. Give this key to the AWS CLI, as in step 8.
14. Make sure that an upload with this key fails with the error `AccessDenied`. Use the
    command of step 9.
15. Make a bucket for a different customer.
16. Make sure that a request with a key of the first customer to this bucket gets the status
    403:

    ```sh
    aws --endpoint-url https://<host name> s3 ls s3://<bucket of the other customer>/
    ```

## Security

Refer to [security.md](security.md#storage).
