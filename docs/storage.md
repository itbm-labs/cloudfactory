# Storage

A server with the role `storage` gives the customers S3-compatible object storage for their
websites. The storage uses [SeaweedFS](https://github.com/seaweedfs/seaweedfs) (licence
Apache-2.0).

This release has the storage servers, the storage instances, the buckets, the keys, the
storage of the websites, the bucket browser, the presigned links and the CORS origins of the
buckets. The status and usage report of the storage instances, the usage alerts and the backups
of the buckets come in later changes. Refer to [status.md](status.md).

> Not tested on a real server. The agent, the image and the unit have tests with a fake
> runner only. The requests to the S3 API of SeaweedFS (the public access block, the CORS
> rule, and the requests of the panel) have tests with a fake S3 server only.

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
- A website can get a bucket and a key in its environment variables. Refer to
  [Website storage](#website-storage).
- The panel shows the objects of a bucket, and makes links that download or upload an object.
  Refer to [The bucket browser](#the-bucket-browser).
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

The panel then starts two jobs: one job for the storage instance and one job that writes its
keys. The second job gives the storage instance the panel key. Refer to
[The panel key](#the-panel-key).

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

## When a storage server is lost

A storage instance operates only on its storage server. While a storage server is offline, its
storage instances do not operate, and the panel does not put a new storage instance on it. The
panel also does not make a failed storage instance again on it: the panel refuses **Try again**
and a change of the limits of a failed storage instance until the server reports again. The
other jobs of its storage instances wait until the server reports again. A job that waits for
more than 3 hours fails.

When a storage server does not come back, recover it. Refer to
[Recover a lost server](installation.md#recover-a-lost-server). For storage, the recovery does
these steps:

1. The panel removes the records of the storage instances and the buckets that it removed when
   the server stopped. Their data is gone with the server.
2. It moves the other storage instances to the storage server that you select. Each storage
   instance gets a free port on that server. Its limits do not change.
3. The new storage server makes each storage instance, then its buckets with their CORS
   origins, then its keys. The keys have the same access keys and secret keys. The panel key
   does not change.
4. When the keys are active, the websites get their storage variables again, with the new
   endpoint.

When a storage job of the recovery fails, **Try again** sends again only the jobs that failed.
But when a storage instance is failed, for example after a removal that failed, **Try again**
makes the storage instance again, then all its buckets and its keys.

The buckets have no backups in this release. Thus the buckets come back with no objects. The
recovery shows a note for each storage instance that has buckets.

The S3 endpoint changes to the host name of the new storage server. Each storage server has its
own host name, so the new server cannot get the host name of the lost server. The websites get
the new endpoint. Tell the customers to change the endpoint in their other S3 clients.

A customer has one storage instance on each storage server. Select a storage server that has no
storage instance of the customers of the lost server. If no storage server is available, set up
storage on a different server first. Refer to [Set up a storage server](#set-up-a-storage-server).

When the recovery is complete, the lost server has no storage instances, and you can remove it.

> Not tested on a real server: the recovery of a storage server.

## Buckets

A bucket holds the objects (the files) of a customer. Each bucket is in one storage instance.
The buckets are private. Only these can use a bucket:

- A key with a grant for the bucket.
- The panel, for the bucket browser. Refer to [The panel key](#the-panel-key).
- A presigned link, for one object, until the link expires.

Each bucket has a public access block. A key cannot make an object or a bucket public. Refer
to [ACLs](#acls).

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
cf storage buckets cors BUCKET [--origin ORIGIN]... [--clear]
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

The panel then starts three jobs: one job for the storage instance, one job for the bucket,
and one job that writes the keys of the storage instance. The third job gives the storage
instance the panel key.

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

### CORS origins

A web page can send requests to a bucket from a browser only when the bucket permits the
origin of the page (CORS). For example, a page on `https://shop.example.com` that uploads a
file with a presigned link needs the origin `https://shop.example.com`. CORS gives no access
alone: each request also needs a key or a presigned link.

1. Go to **Storage**.
2. In the card **Buckets**, open the menu in the row of the bucket and select **CORS**.
3. Select **Add an origin**, and type the origin, for example `https://shop.example.com`.
4. Select **Save origins**.
5. Wait for the job **Change bucket NAME**.

With the CLI:

```sh
cf storage buckets cors acme-photos --origin https://shop.example.com --origin https://*.example.com
```

With no flags, the command shows the origins. `--origin` replaces all the origins. `--clear`
removes all the origins. The API also accepts `corsOrigins` when it makes a bucket
(`POST /v1/storage-buckets`), and changes them with `PATCH /v1/storage-buckets/{id}`.

An origin has these rules:

- It is `*`, or `http://` or `https://` and a host name, with an optional port. For example
  `https://shop.example.com` or `http://localhost:3000`.
- `https://*.example.com` agrees with all the subdomains of `example.com`. `*` agrees with all
  origins.
- It is in lower case, and it has no path. It has 253 characters or fewer.

A bucket can have 20 origins, with the origins of the panel. The panel uses these origins:
the address of the panel (`CF_PANEL_DOMAIN`), the panel domain of the reseller of the
customer, and the panel domain of each reseller above that reseller. A reseller further up
sees the buckets of the customers below it in its own brand. Thus the customer can add 20
origins, less the origins of the panel. The panel does not keep its own origins in the bucket,
and the list of the bucket does not show them.

These rules apply to a change:

- The bucket must have the status **Ready**, and its storage instance must operate.
- The panel makes one change of a storage instance at a time. While a job of the storage
  instance runs or waits, the panel refuses the change. Wait until the job is complete.
- If the job fails before the end of the step **Configure bucket**, the bucket gets its old
  origins again. If the job fails in the step **Configure edge proxy**, the bucket keeps the
  new origins, because SeaweedFS has them. In the two cases, the bucket keeps the status
  **Ready**.
- The audit log records each change.

Each job of a bucket gives the agent the origins of the panel first, then the origins of the
bucket. The agent gives the bucket one CORS rule. Refer to
[The configuration of a bucket](#the-configuration-of-a-bucket).

### Remove a bucket

> The removal of a bucket removes all its objects. You cannot restore them.

1. Go to **Storage**.
2. In the card **Buckets**, open the menu in the row of the bucket and select **Remove**.
3. Select **Remove bucket**.

You cannot remove a bucket while its status is **Creating**. Wait until the job is complete.
You cannot remove a bucket of a storage instance with the status **Failed**. An administrator
must make the storage instance again first. You cannot remove the bucket of a website. Turn off
the storage of the website first. Refer to [Website storage](#website-storage).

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

| Access  | S3 actions                                    | The client can                                                                  |
| ------- | --------------------------------------------- | ------------------------------------------------------------------------------- |
| `read`  | Read, List, ReadAcp                           | Download and list the objects, and read their ACLs.                             |
| `write` | Read, List, ReadAcp, Tagging, Write, WriteAcp | Also upload, replace, tag and remove objects, and set ACLs that are not public. |

No key gets the S3 action Admin or DeleteBucket. A key cannot make or remove a bucket. It
cannot change the public access block, the CORS rule or the policy of a bucket. A key can set
only ACLs that are not public. Refer to [ACLs](#acls).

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

The S3 clients can send an ACL that is not public, for example `private`. Do not give a public
ACL, for example `--acl public-read` or the visibility `public` of Laravel. The storage server
refuses it with the status 403. Refer to [ACLs](#acls). For Laravel, refer to
[Laravel](#laravel).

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

You cannot change the grants of the key of a website. It can use only the bucket of the
website. Refer to [Website storage](#website-storage).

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

You cannot remove the key of a website. Turn off the storage of the website first. Refer to
[Website storage](#website-storage).

### ACLs

SeaweedFS 4.55 examines the action WriteAcp for each upload with an ACL header (`x-amz-acl` or
`x-amz-grant-*`), also for `x-amz-acl: private`. Laravel and the other Flysystem clients send
an ACL with each upload, and read the ACL of an object before they copy or move it. Thus the
access level `write` has WriteAcp, and both access levels have ReadAcp.

Each bucket has a public access block with its four values true (`BlockPublicAcls`,
`IgnorePublicAcls`, `BlockPublicPolicy` and `RestrictPublicBuckets`). The agent sets it when
it makes the bucket. Thus:

- An ACL that is not public operates, for example `private` or `bucket-owner-full-control`.
- The storage server refuses a public ACL with the status 403 (`AccessDenied`). A public ACL
  gives access to `AllUsers` or `AuthenticatedUsers`, for example `public-read`,
  `public-read-write` or `authenticated-read`. This applies to uploads, copies, multipart
  uploads and changes of the ACL of an object or a bucket.
- SeaweedFS ignores the public ACLs when it reads an object.
- The edge proxy also refuses each request for a bucket with no signature. Refer to
  [The edge proxy](#the-edge-proxy).

A key thus cannot make an object or a bucket public. To give an object to a browser, make a
presigned link.

> Not tested on a real server. The ACL rules come from the source of SeaweedFS 4.55. Nobody
> has sent an ACL to a real storage server yet.

## Website storage

A website with a runtime can get a bucket and a key in its environment variables. The key has
a write grant for the bucket. The S3 libraries and the `s3` disk of Laravel then operate with
no other settings.

A website has a maximum of one bucket and one key. A bucket and a key have a maximum of one
website. The routes of the storage of a website have the access rules of the website and the
API scope `websites`. To turn the storage on or off, the user needs write access to the
websites and to the storage (API scopes `websites:write` and `storage:write`), because the
change makes or removes a bucket and a key of the customer. Of the team roles, only Manager has
the two scopes. Thus the team roles Support, Operator, Collaborator and Viewer cannot turn the
storage of a website on or off. A team member with a list of websites cannot turn it on or off,
but can see the storage of a website of the list.

### Turn on the storage of a website

1. Open the page of the website.
2. Select the tab **Storage**.
3. Select **Turn on storage**.
4. If the customer has a bucket that no website uses, select **A new bucket** or **A bucket
   that no website uses**.
5. For a new bucket, you can type a name. With no name, the panel makes a name from the name
   of the website, for example `shop-example-com-k3x9`.
6. Select **Turn on storage**.
7. Wait for the jobs. When the key is **Active**, the website starts again with the storage
   variables.

With the CLI:

```sh
cf storage website on shop.example.com --name acme-shop
```

The CLI has these commands for the storage of a website. WEBSITE is the name or the ID of a
website. BUCKET is the name or the ID of a bucket.

```text
cf storage website show WEBSITE
cf storage website on WEBSITE [--bucket BUCKET] [--name NAME]
cf storage website off WEBSITE
```

The API has the routes `GET`, `POST` and `DELETE /v1/websites/{websiteId}/storage`. `POST`
takes `{bucketId}` for a bucket that no website uses, or `{name}` for a new bucket, or no
value.

The panel does these steps:

1. With a new bucket, it makes the bucket as **New bucket** does, with the same plan limits.
   If the customer has no storage instance, the panel makes one. With a bucket that no website
   uses (`--bucket`), it uses a bucket of the same customer with the status **Ready** or
   **Creating**. The website can then read, change and remove all the objects of that bucket.
2. It makes the key `Website <name of the website>` with a write grant for the bucket, and
   starts the job **Create key NAME**.
3. When the agent wrote the key, the key is **Active**. The panel then starts the job **Apply
   storage variables** for the website. The website starts again with the variables.

The jobs of the bucket and of the key are jobs of the storage instance. Only a user who can
read the storage (API scope `storage:read`) can see them. Only **Apply storage variables** is a
job of the website.

The panel refuses to turn on the storage in these cases:

- The website is static. A static website has no environment variables.
- The storage of the website is on.
- A variable of the website has the name of a storage variable. This applies also to a
  reference to a secret manager. A preview that gets the variables of its website is not
  refused: the storage variable replaces the copy.
- The panel removes the website.
- The variables of the project, of the environment and of the website, with the 9 storage
  variables, are more than 50.
- The website has the status **Failed**, or its customer is suspended.

### The variables

| Variable                      | Value                                                    |
| ----------------------------- | -------------------------------------------------------- |
| `AWS_ACCESS_KEY_ID`           | The access key ID of the key of the website.             |
| `AWS_BUCKET`                  | The name of the bucket.                                  |
| `AWS_DEFAULT_REGION`          | `us-east-1`.                                             |
| `AWS_ENDPOINT`                | The S3 endpoint, for example `https://s3.example.net`.   |
| `AWS_ENDPOINT_URL_S3`         | The S3 endpoint.                                         |
| `AWS_REGION`                  | `us-east-1`.                                             |
| `AWS_SECRET_ACCESS_KEY`       | The secret key of the key of the website.                |
| `AWS_USE_PATH_STYLE_ENDPOINT` | `true`.                                                  |
| `S3_BUCKET`                   | The name of the bucket.                                  |

- The panel adds the variables each time that it sends a job with the website, and only while
  the key of the website is **Active**. SeaweedFS does not know a key before the agent wrote
  it.
- The panel does not keep the variables in the variables of the website. The tab **Runtime**,
  the exports, the previews and the staging copies do not have them. The API and the tab
  **Storage** give only their names.
- The panel never shows the secret key of the key of a website.
- While the storage is on, a variable of the website cannot have one of these names. This
  applies also to a reference to a secret manager and to the variables of a stack file. A
  variable of the project or of the environment of the website can have one of these names.
  The storage variable then replaces it. A preview that gets the variables of its website can
  get these names from its website. The storage variable then replaces them too.
- While the storage is on, the storage variables count in the 50 variables of the website, with
  the variables of its project and of its environment. A change of the variables that gives the
  website more than 50 variables gets the status 422.
- A website with the status **Failed**, a website that moves, and a website of a suspended
  customer do not get **Apply storage variables**. They get the variables with their next job.

### Laravel

The default `config/filesystems.php` of Laravel reads `AWS_ACCESS_KEY_ID`,
`AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_ENDPOINT` and
`AWS_USE_PATH_STYLE_ENDPOINT` for the disk `s3`.

1. Install the S3 adapter of Flysystem in the application:

   ```sh
   composer require league/flysystem-aws-s3-v3 "^3.0" --with-all-dependencies
   ```

2. On the tab **Runtime**, add the variable `FILESYSTEM_DISK` with the value `s3`. Or use
   `Storage::disk('s3')` in the code.
3. Keep the visibility `private`, the default. The storage server refuses the visibility
   `public`, because it is a public ACL.
4. To give an object to a browser, use `Storage::temporaryUrl()`. A URL from `Storage::url()`
   has no signature, and the storage server refuses it with the status 403.

Flysystem sends `x-amz-acl: private` with each upload, and reads the ACL before a copy or a
move. The key of the website has the actions WriteAcp and ReadAcp for this. Refer to
[ACLs](#acls).

> Not tested on a real server. Nobody has run a Laravel website with the storage variables
> on a real storage server yet.

### Turn off the storage of a website

1. Open the page of the website.
2. Select the tab **Storage**.
3. Select **Turn off storage**.
4. Select **Turn off storage** again.

With the CLI:

```sh
cf storage website off shop.example.com
```

The panel refuses this for a website with the status **Failed** and for a suspended customer.

The panel removes the key of the website with the job **Remove key NAME**. It also starts the
job **Remove storage variables**: the website starts again with no storage variables. The
bucket and its objects stay. The bucket is then a bucket of the customer. You can remove it on
the page **Storage**.

If the storage instance has the status **Failed** or **Removing**, the panel does not remove
the key. The key stays as a key of the customer, with no website. Remove it on the page
**Storage** later.

When a website goes, the panel removes the key of the website in the same way. This applies
to each removal, also to the removal of a preview when its pull request closes. The bucket
stays. The panel removes the key at the start of the removal. While the removal runs, the
panel refuses to turn on the storage of the website. When the agent has removed the website,
the panel removes a key of the website again, if one is there.

On the page **Storage**, the row of the bucket shows the website. You cannot remove the bucket
or the key of a website there, and you cannot change the grants of the key. Turn off the
storage of the website first.

## The bucket browser

The panel shows the folders and the objects of a bucket. A folder is a part of the keys of the
objects that ends with `/`, for example `uploads/`.

1. Go to **Storage**.
2. In the card **Buckets**, open the menu in the row of the bucket and select **Browse**. The
   bucket must have the status **Ready**.
3. To open a folder, select it. To go back, select **.. (up one folder)**.
4. The panel shows 1000 objects at a time. To see more objects, select **Load more**.

The browser has these actions:

- **Upload**: select one or more files. The browser uploads them to the open folder, with the
  name of each file.
- **Download**: the browser opens a new window with a link that is valid for 15 minutes.
- **Copy link**: select the time, **15 minutes**, **1 hour**, **1 day** or **7 days**, and
  select **Make link**. Then copy the link.
- **Delete**: select **Delete object**. You cannot restore the object.

With the CLI:

```sh
cf storage objects link acme-photos uploads/cat.jpg --expires 1h
```

The CLI has these commands for the objects. KEY is the full key of an object, for example
`uploads/cat.jpg`. DURATION is from 1m to 7d, for example 15m (the default), 1h or 7d.

```text
cf storage objects list BUCKET [--prefix PREFIX]
cf storage objects link BUCKET KEY [--put] [--expires DURATION]
cf storage objects rm BUCKET KEY
```

The API has these routes:

- `GET /v1/storage-buckets/{id}/objects?prefix=&token=`: one page of the objects and the
  folders. `nextToken` gives the next page.
- `DELETE /v1/storage-buckets/{id}/objects` with `{key}`: removes an object.
- `POST /v1/storage-buckets/{id}/links` with `{key, method, expiresIn}`: makes a presigned
  link. `method` is `get` (download) or `put` (upload). `expiresIn` is from 60 to 604800
  seconds. The default is 900 seconds.

These rules apply:

- A user that can read the storage can list the objects (API scope `storage:read`). A download,
  an upload, a link and a removal need write access (`storage:write`), because each one makes a
  change or a link.
- The bucket must have the status **Ready**, its storage instance must operate, and the storage
  server must have a host name.
- The key of an object has 1 to 1024 bytes of UTF-8. It has no control characters, and it does
  not start with `/`. It has no `//`, and no part `.` or `..`. The edge proxy cleans a path with
  these parts, and could send the request to a different bucket.
- A key and a prefix can start or end with a space. The panel does not remove these spaces, so
  that it uses the object that you selected.
- The audit log records each removal and each link.
- Anyone with a link can use it until it expires. A link with `put` lets anyone upload that
  object. The panel cannot cancel a link. Give a link the shortest time that operates.

### How the bucket browser operates

- The panel lists and removes the objects with the panel key of the storage instance. It sends
  the requests to the S3 endpoint `https://<host name>`, with a signature in the headers. Thus
  the panel server must be able to connect to the S3 endpoint on port 443. The requests have a
  time limit of 15 seconds. When SeaweedFS refuses a request, the panel answers with the status
  502 and the S3 error code.
- A download and an upload use a presigned link: the browser sends the request to the S3
  endpoint, not to the panel. An upload sends the file in a `PUT` request with no other
  headers.
- The browser can send an upload only when the bucket permits the origin of the panel (CORS).
  The panel adds its origin to each bucket. Refer to [CORS origins](#cors-origins).
- The panel signs the links with SigV4 (`App\Services\Storage\SigV4`). A link signs only the
  `Host` header, and not the body.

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
| `storage/<id>/config/cf-agent.json` | The key of the identity `cf-agent`. Root owns the file, with the mode 0600. |
| `homes/s3-<id>`         | The home directory of the Unix user, with its Podman storage.              |

The first identity file of a new storage instance has only the identity `cf-agent`, and no key
of a customer. SeaweedFS refuses each request that has no key of this file. Refer to
[The key of the agent](#the-key-of-the-agent).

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
- `-s3.allowedOrigins=` with no value: a bucket with no CORS configuration gives no access to
  a browser on a different origin. The default of SeaweedFS is all origins (`*`). The agent
  gives each bucket a CORS rule with the origins from the panel. Refer to
  [CORS origins](#cors-origins).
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
  key (one grant for each bucket of a customer). The panel key does not count in the 100 keys.
  The worker and the root helper of the agent both do this check.
- After the write, the agent sends `SIGHUP` to SeaweedFS. SeaweedFS then reads the file again.
  When SeaweedFS cannot read the file, it keeps its old keys.
- The secret keys are never in a command line. The worker of the agent gives the keys and the
  panel key to the root helper on its socket. The root helper writes the file.
- Each key is one identity in `s3.json`, with the ID of the key as its name. The identity gets
  the S3 actions of the grants of the key, for its buckets only, for example
  `Read:acme-photos` and `List:acme-photos`.
- After the keys, `s3.json` has the identity `cf-agent`, and then the identity `cf-panel`. The
  IDs of the keys are ULIDs, so they cannot have these names. Refer to
  [The panel key](#the-panel-key) and [The key of the agent](#the-key-of-the-agent).
- A key is **Pending** until a job with its keys version, or a newer version, is complete. The
  key is then **Active**. If the job of the key fails, the key is **Failed**.
- A removed key stays in `s3.json` until a newer job writes the other keys.

### The panel key

Each storage instance has a panel key. The panel uses it for the bucket browser: it lists and
removes the objects, and it signs the presigned links. Refer to
[The bucket browser](#the-bucket-browser).

- The panel makes the panel key when it makes the storage instance. The access key ID has 20
  characters: `CP` and 18 capital letters and digits. The keys of the customers start with
  `CF`. The secret key has 40 letters and digits.
- The panel keeps the secret key encrypted with `APP_KEY`. No API answer has the panel key.
- The panel adds the panel key to each job that writes the keys (`SetStorageKeys` and
  `DeleteStorageBucket`), in `storageKeys.panel`. It is not one of the keys of the customer.
- The agent writes it as the identity `cf-panel`, with the actions List, Read, Tagging and
  Write. These actions have no bucket name, so they apply to all the buckets of the storage
  instance. A storage instance has the buckets of one customer only, so a new bucket needs no
  new keys.
- The panel key has no Admin, DeleteBucket, ReadAcp or WriteAcp action. It cannot make or
  remove a bucket, and it cannot set an ACL.
- A new storage instance has no keys of the customer. Thus the panel also starts a job that
  writes the keys when it makes a storage instance, and when it makes a storage instance again
  (**Try again**).

### The key of the agent

The keys of the customers and the panel key cannot change the public access block or the CORS
rule of a bucket. SeaweedFS lets an identity with the S3 action Admin change them. Thus each
storage instance has the identity `cf-agent`, with the action Admin for all its buckets. Only
the root helper of the agent uses it.

- The root helper makes the key one time, with `crypto/rand`, when it prepares the storage
  instance. It keeps the key in `config/cf-agent.json`. Root owns the file, with the mode
  0600. SeaweedFS runs as a different user and cannot read this file.
- The root helper adds the identity to each `s3.json` that it writes. The first identity file
  of a new storage instance already has it. Thus the agent can configure a bucket before the
  first job of the keys.
- The worker of the agent and the panel never get the secret key. The secret key is never in a
  command line.
- SeaweedFS has the key in `s3.json`. A request with this key also operates through the edge
  proxy. Keep `s3.json` and `cf-agent.json` as secrets.

### The configuration of a bucket

The step **Configure bucket** of the job of a bucket comes after **Create bucket** and before
**Configure edge proxy**. Thus a bucket has its public access block before the edge proxy has
a route to it.

- The worker gives the root helper the ID of the storage instance, the port, the bucket and the
  CORS origins (`storage.bucket.config`). The root helper examines them again.
- The root helper sends the requests with the key of the agent to the S3 port of the storage
  instance, on the private service address (`http://169.254.77.1:<port>`). The requests have a
  SigV4 signature (region `us-east-1`, service `s3`) with the SHA-256 hash of the body
  (`agent/internal/actions/storagesigv4.go`).
- `PUT /<bucket>?publicAccessBlock`: the four values are true.
- With origins, `PUT /<bucket>?cors` with one CORS rule:

  | Part            | Value                          |
  | --------------- | ------------------------------ |
  | `AllowedOrigin` | The origins from the panel.    |
  | `AllowedMethod` | GET, HEAD, PUT, POST, DELETE.  |
  | `AllowedHeader` | `*`.                           |
  | `ExposeHeader`  | `ETag`.                        |
  | `MaxAgeSeconds` | 3600.                          |

- With no origins, `DELETE /<bucket>?cors`. The answer `NoSuchCORSConfiguration` is a success.
- SeaweedFS reads a new `s3.json` a short time after the signal, and learns about a new bucket
  from the metadata of the filer. Thus the root helper tries a request again for up to 15
  seconds when SeaweedFS answers `InvalidAccessKeyId`, `SignatureDoesNotMatch` or
  `NoSuchBucket`. It does not try again after a different error.
- The worker and the root helper refuse more than 20 origins, an origin that is not valid, and
  an origin that is in the list two times.
- The step makes no change when it runs again with the same values.

> Not tested on a real server. A fake S3 server examined the requests and their signatures,
> with the XML types of SeaweedFS 4.55. Nobody has sent these requests to a real SeaweedFS
> yet.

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

- `SetStorageBucket`: **Start SeaweedFS**, **Create bucket**, **Configure bucket** and
  **Configure edge proxy**.

- `SetStorageInstance`: **Start SeaweedFS**.

- `SetStorageKeys`: **Start SeaweedFS** and **Write keys**.

### The edge proxy

The edge proxy of the storage server has the route `cf-storage` for the host name of the S3
endpoint. The edge proxy gets the TLS certificate for the name. The route has these parts, in
this order:

- When the server has buckets, a route that refuses the requests for a bucket with no
  signature. Refer to [Requests with no signature](#requests-with-no-signature).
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
> examined the routes of the buckets. The route for the requests with no signature has a test
> of its configuration only. Its matcher `vars_regexp` comes from the source of Caddy 2.11.7.
> Nobody has examined it with a real Caddy yet.

#### Requests with no signature

The first route refuses a request for a bucket when all these conditions are true:

- The method is not `OPTIONS`.
- The request is not the form of a browser upload: a `POST` with a `Content-Type` that starts
  with `multipart/form-data`, and no query.
- The request has no `Authorization` header that starts with `AWS` (Signature Version 4 or 2)
  or `Bearer`. The route examines the first `Authorization` header, as SeaweedFS does.
- The query has no parameter `X-Amz-Credential` (a presigned link of Signature Version 4) and
  no parameter `AWSAccessKeyId` (Version 2), or the query has 1000 parameters or more.

SeaweedFS refuses a request with a different `Authorization` header. But it reads a `PUT` with
`X-Amz-Content-Sha256: STREAMING-UNSIGNED-PAYLOAD-TRAILER` and such a header as a request with
no signature. Thus the route refuses each request with such a header.

The route reads the raw query. A parameter counts when it is at the start of the query or after
`&`, and its value has only valid escapes (`%` and two hexadecimal digits) and no `;`. SeaweedFS
reads the same parameters to select a presigned link. A request with only `X-Amz-Signature` or
`Signature` is not presigned for SeaweedFS: it is a request with no signature. A presigned link
with a `;` in a different parameter, for example `X-Amz-SignedHeaders=content-type;host`, goes
to SeaweedFS.

The query parser of Go reads no parameter of a query with more than 10000 parameters. Thus
SeaweedFS reads such a request as a request with no signature. The route counts the parameters
from the `&` characters. A presigned link has fewer than 20 parameters.

The answer has the status 403 and the S3 error `AccessDenied`, with the message *Access Denied.
The request has no signature.*

- A request with a signature in the headers, and a presigned link, go to SeaweedFS.
- A preflight request of a browser (`OPTIONS`) has no signature. SeaweedFS answers it with the
  CORS rule of the bucket.
- A form upload of a browser (`POST`) has its signature in the body. SeaweedFS examines it. A
  `POST` with a query is a different operation, for example `?delete` or `?uploads`. It needs
  a signature in the headers or in the query.
- The edge proxy does not examine a signature. SeaweedFS examines each signature.
- The route does not change the `Host` header or the path of a request, because the signature
  includes them.
- The route removes the `Connection` header before it sends a request to SeaweedFS. The proxy
  removes each header that the `Connection` header names, for example `Connection:
  Authorization`. Without this step, SeaweedFS would get a request with no `Authorization`
  header.

Thus a request with no signature cannot read an object through the edge proxy, also when the
object has a public ACL. This check does not depend on the access control of SeaweedFS.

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

17. Give the key with write access to the AWS CLI again, as in step 8.
18. Make sure that an upload with a private ACL operates:

    ```sh
    aws --endpoint-url https://<host name> s3 cp test.txt s3://<bucket>/private.txt --acl private
    ```

19. Make sure that an upload with a public ACL fails with the error `AccessDenied`:

    ```sh
    aws --endpoint-url https://<host name> s3 cp test.txt s3://<bucket>/public.txt --acl public-read
    ```

20. Make sure that a request with no signature gets the error `AccessDenied` with the message
    *The request has no signature*:

    ```sh
    curl -s https://<host name>/<bucket>/test.txt
    ```

21. Make sure that a presigned link gets the status 200:

    ```sh
    curl -s -o /dev/null -w '%{http_code}\n' "$(aws --endpoint-url https://<host name> s3 presign s3://<bucket>/test.txt --expires-in 60)"
    ```

22. Make sure that a preflight request from the origin of the panel gets the status 200:

    ```sh
    curl -s -o /dev/null -w '%{http_code}\n' -X OPTIONS -H 'Origin: https://<panel domain>' -H 'Access-Control-Request-Method: PUT' https://<host name>/<bucket>/test.txt
    ```

23. Make sure that a preflight request from a different origin gets the status 403. Use the
    command of step 22 with `Origin: https://example.com`.
24. In the panel, open the bucket browser of the bucket. Upload a file, download it, copy a
    link and remove the file. Refer to [The bucket browser](#the-bucket-browser).
25. Make a PHP website, and turn on its storage. Refer to
    [Website storage](#website-storage).
26. Wait until the job **Apply storage variables** is complete. Then, on the website, use **Run
    a command** with `printenv AWS_BUCKET`. The output must be the name of the bucket.

## Security

Refer to [security.md](security.md#storage).
