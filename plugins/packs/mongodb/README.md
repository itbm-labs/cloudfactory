# MongoDB (example database pack)

This directory is an example of a database [pack](../../../docs/packs.md): a database engine
with no new agent code. It is the second test case for the contracts `cf-pack/2` and
`cf-database/1`, for an engine with no SQL. The release does not publish this pack. Build it,
sign it and install it as a publisher does.

| File | Purpose |
| --- | --- |
| `pack.json` | The manifest. |
| `Containerfile` | The image. It starts from the official image `mongo` of Docker Hub, and it obeys the database contract `cf-database/1`. |
| `cf-start` | The start program. At the first start, it makes the administrator. |
| `mongod.conf` | The settings of MongoDB for a read-only root file system. |
| `manage/` | The program `/cf/manage`, in Go, with its unit tests. It uses the official MongoDB driver for Go. |
| `test.sh` | The contract test. It runs each operation against a real MongoDB server. |

The digest in `pack.json` is an example. Before you install the pack, build the image, then
write its real digest in the manifest.

## The licence

MongoDB Community Server uses the
[Server Side Public License](https://www.mongodb.com/legal/licensing/server-side-public-license)
(SSPL) version 1. The SSPL has special conditions for a service that gives the software to
other persons. For this reason, the release of Cloudfactory does not publish this pack or its
image.

The files in this directory use the licence of Cloudfactory (AGPL-3.0-only). The image also
has MongoDB, with the SSPL. Read the SSPL before you offer MongoDB to your customers.

## The database contract

The agent starts a database server of the pack as it starts a built-in database server:

- The container runs in gVisor as the user 999, with a read-only root file system and no
  capabilities. Only `/tmp` and the data directory `/data/db` are writable. The base image
  also has the volume `/data/configdb`. A standalone server does not use it.
- The environment has the password of the administrator in `CF_SUPERUSER_PASSWORD`.
- The engine is a standalone server with access control (`security.authorization` in
  `mongod.conf`, the same setting as `--auth`). It listens on port 27017, on all addresses of
  the container. The websites of the customer connect to the network name of the database
  server, for example `mongodb-1.internal:27017`.
- The agent runs `/cf/manage` for each task: it makes databases and users, gives the sizes,
  and makes and loads dumps.

### The first start

At the first start, the data directory is empty. `cf-start` does these steps:

1. It starts `mongod` on `127.0.0.1:27018` only. The agent does not publish this port.
2. It runs `/cf/manage setup`. With access control and no user, MongoDB lets a connection
   from `127.0.0.1` make the first user (the localhost exception). The program makes the
   administrator `root` in the database `admin`, with the password in
   `CF_SUPERUSER_PASSWORD`.
3. The administrator gives itself authentication restrictions. Then `root` can authenticate
   only on a connection to `127.0.0.1` in the container. The websites cannot use it.
4. It stops the server, and writes the file `/data/db/cf-setup-complete`.
5. It starts the final server on port 27017.

The next starts find `cf-setup-complete`, and start the final server at once. The password of
the administrator then comes from the data directory. If a first start stops before step 4,
the next start does the steps again. The program then finds the administrator, and does steps
3 to 5.

The operation `ready` sends `ping` to port 27017. Thus it answers `{"ready":true}` only when
the final server operates.

### Databases

MongoDB makes a database only when the database gets its first collection. But a new database
of the contract is empty. Thus `create-database` adds the name of the database to the
collection `cf_databases` in the database `admin`. The operation `sizes` gives each database
in this collection and each database on the disk. An empty database has 0 bytes.

`sizes` does not give the databases of MongoDB itself: `admin`, `config` and `local`.

### Users

Each website user is in the database with its own name. That database is the authentication
database of the user (`authSource`). The panel gives a database and its first user the same
name. Thus the application of a website connects with this address:

```text
mongodb://USER:PASSWORD@mongodb-1.internal:27017/DATABASE
```

A user with a different name needs `authSource`. For example, the user `shop_a1b2_ro` reads
the database `shop_a1b2_app`:

```text
mongodb://shop_a1b2_ro:PASSWORD@mongodb-1.internal:27017/shop_a1b2_app?authSource=shop_a1b2_ro
```

The access levels of the contract are built-in roles of MongoDB on one database:

| Access | Role | What the user can do |
| --- | --- | --- |
| `readonly` | `read` | Read the documents, the collections and the indexes. |
| `readwrite` | `readWrite` | Also add, change and remove documents, collections and indexes. |

The users authenticate only with SCRAM-SHA-256, also after a password change. MongoDB keeps a
role after `dropDatabase`. Thus `drop-database` removes the roles of the users on the database
first. Then a new database with the same name gives no access to them. The users stay.

### Dumps

- `dump` writes the archive of `mongodump --archive` for one database to stdout. The archive
  has no compression, because the agent compresses the file of an export.
- The archive has the name of the database. `restore` removes the database, then
  `mongorestore` loads the archive and changes the name of the database to the name of the
  restore. Thus a dump loads into a database of a different name, for example for a staging
  website.
- `restore` reads the start of the archive (the prelude) before it changes the database. If
  the input is not an archive of `mongodump`, the database does not change.
- The website can write to the database while a restore runs. Thus `mongorestore` removes
  each collection immediately before it loads the collection (`--drop`). The data that the
  website writes to a collection before this step does not stay.
- `mongorestore` gets the list of the collections only one time, before it loads the first
  collection. `--drop` removes only the collections of this list. Thus `restore` makes each
  collection of the archive before `mongorestore` starts. Then `mongorestore` makes each
  collection again with the options from the archive.
- The users keep their roles after a restore.
- A dump is not a snapshot. On a standalone server, `mongodump` reads each collection at a
  different time.

The program gives the password of the administrator to the database tools in a configuration
file in `/tmp`, not in their arguments.

### Transactions and change streams

MongoDB has transactions with more than one document, and change streams, only on a replica
set. This example does not configure a replica set. An application that needs transactions or
change streams cannot use this pack.

### Memory and disk

- The smallest plan gives a database server 512 MB of memory. The agent sets this limit on
  the systemd service, outside the gVisor sandbox. Thus `mongod` does not see the limit: it
  sees the memory of the host. With no setting, `mongod` sets its caches from that memory, and
  the caches can go past the limit of the plan.
- `mongod.conf` sets the cache of WiredTiger to 256 MB (`cacheSizeGB: 0.25`, the smallest
  value), and the cache of the spill instance of WiredTiger to 100 MB. A database server with
  more memory keeps these caches.
- `test.sh` starts the container with no memory limit, as the agent does. It checks the cache
  sizes in the log of `mongod`.
- The journal of WiredTiger uses about 200 MB of the data directory, also on an empty server.
  The data directory has the disk limit of the database server.
- `mongod.conf` turns off the diagnostic data of MongoDB (FTDC). It can use 250 MB of the
  data directory.

## Test the image

No workflow of the repository runs these steps. Do them after each change to this directory.

1. Build the image:

   ```sh
   podman build --build-arg MONGO_VERSION=9.0 -t cf-mongodb:test -f plugins/packs/mongodb/Containerfile plugins/packs/mongodb
   ```

2. Run the contract test:

   ```sh
   CONTAINER=podman sh plugins/packs/mongodb/test.sh cf-mongodb:test
   ```

3. Run the unit tests of `/cf/manage`:

   ```sh
   cd plugins/packs/mongodb/manage
   test -z "$(gofmt -l .)" && go vet ./... && go test ./...
   ```

4. Check the shell files:

   ```sh
   shellcheck -s sh plugins/packs/mongodb/cf-start plugins/packs/mongodb/test.sh
   ```

With Docker, use `docker build` in step 1, and `CONTAINER=docker` in step 2. The test uses
the host port 20000. To use a different port, set `PORT`.

## Make and install the pack

1. In `pack.json`, change the registry in each `ref` to your registry. This example uses
   `ghcr.io/example`.
2. Build and push an image for each version, for example:

   ```sh
   podman build --build-arg MONGO_VERSION=9.0 -t ghcr.io/example/cf-mongodb:9.0 -f plugins/packs/mongodb/Containerfile plugins/packs/mongodb
   podman push --digestfile digest ghcr.io/example/cf-mongodb:9.0
   ```

3. Sign each image, and write its digest in `pack.json`:

   ```sh
   cosign sign --yes --key cosign.key ghcr.io/example/cf-mongodb@$(cat digest)
   ```

4. Sign the manifest:

   ```sh
   cosign sign-blob --yes --key cosign.key --tlog-upload=false --output-signature pack.json.sig pack.json
   ```

5. In the panel, add `cosign.pub` on **Packs > Trusted keys**.
6. Select **Install pack**, then select `pack.json` and `pack.json.sig`.

Customers can then select MongoDB for a new database server. The panel makes these database
servers only on the servers that loaded the pack. Refer to
[packs.md](../../../docs/packs.md) for each step.

## Limits

- A database server of a pack engine keeps its version. It cannot move to a different server,
  and it has no Adminer and no access from outside the server. To use a newer version, make a
  new database server with that version. Then move the data with `mongodump` and
  `mongorestore`.
- The panel does not import a dump into a database of a pack.
- The panel does not show the `authSource` of a user. Tell your customers that a user with a
  name that is not the name of the database needs `?authSource=USER` in the address.
- This example has no replica set and no sharding.
