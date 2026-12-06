# Storage

A server with the role `storage` gives the customers S3-compatible object storage for their
websites. The storage uses [SeaweedFS](https://github.com/seaweedfs/seaweedfs) (licence
Apache-2.0).

This release has the storage servers and the storage instances. The buckets, the keys, the
variables of the websites and the presigned links come in later changes. Refer to
[status.md](status.md).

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

The host name must be a name that nothing else in the panel uses: a different server, a mail
cluster, the panel, the panel of a reseller, a plugin, a website or a domain. The panel then
reserves the name and each name in it, for example `bucket.s3.example.net`. A customer cannot
add these names to a website, a DNS zone or a certificate.

## Make a storage instance

Only an administrator with the team role Manager or Operator makes, changes and removes
storage instances.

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

The limits have these minimums:

| Limit  | Minimum |
| ------ | ------- |
| Memory | 256 MB  |
| Disk   | 1 GB    |

A customer has a maximum of one storage instance on each storage server. A storage server has
a maximum of 1000 storage instances.

## Change the limits

1. Go to **Storage**.
2. In the row of the storage instance, open the menu and select **Change limits**.
3. Type the new limits and select **Save limits**.

With the CLI:

```sh
cf storage set STORAGE_INSTANCE --disk-gb 20
```

SeaweedFS starts again with the new limits. The S3 endpoint does not answer for some seconds.
To make the disk smaller, the agent stops SeaweedFS, makes the disk smaller and starts
SeaweedFS again. If the data needs more space than the new limit, the job fails and the
storage instance keeps its old limits. If SeaweedFS does not start with the new limits, the
storage instance also keeps its old limits.

## Remove a storage instance

1. Go to **Storage**.
2. In the row of the storage instance, open the menu and select **Remove**.
3. Select **Remove storage instance**.

With the CLI:

```sh
cf storage delete STORAGE_INSTANCE
```

The agent stops SeaweedFS and removes the Unix user, the buckets and the files. You cannot
restore them.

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
- `-volume.max=256`: a storage instance has a maximum of 256 volumes. A volume uses disk
  space only when it gets data.
- `-master.volumeSizeLimitMB`: 1/16 of the disk limit, from 64 MB to 1024 MB. A small volume
  size lets a small disk have more buckets.

The image has `/etc/seaweedfs/master.toml`:

- `copy_1 = 1`: the master makes one new volume when a bucket needs one, not 7.
- The maintenance of the master removes the metadata logs of the filer that are older than
  7 days, the empty volumes, and the multipart uploads that did not end in 24 hours.

### The edge proxy

The edge proxy of the storage server has the route `cf-storage` for the host name of the S3
endpoint. The edge proxy gets the TLS certificate for the name. In this release, the route
gives a page only. The routes of the buckets to the storage instances come with the buckets.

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

## Security

Refer to [security.md](security.md#storage).
