# Databases

A website can have MariaDB, PostgreSQL and Valkey databases, and databases of the engines of
the database packs. Each database is in a database server of the customer of the website.

- To make and change database servers, refer to
  [Database servers](installation.md#database-servers).
- For Valkey databases, refer to [Valkey](installation.md#valkey).
- To open a database in Adminer, refer to [Adminer](installation.md#adminer).

## PostgreSQL extensions

An extension adds data types, functions, operators and indexes to PostgreSQL. A user turns on
the extensions for each PostgreSQL database. The users of the websites are not superusers, so
the agent makes the extensions. Only the built-in engine PostgreSQL has extensions. MariaDB,
Valkey and the engines of the database packs do not have extensions.

> Not tested on a real server. A manual check with Docker made each extension in the image
> `postgresql`. No automated test checks the extensions in the image. The database server in
> gVisor with Podman has no test.

### The extensions

A user can turn on these extensions. The list is the set `postgresExtensions` of
`schema/input-rules.json`. The image `postgresql` has each of them.

| Extension | What it adds | Made by |
| --- | --- | --- |
| `btree_gin` | GIN indexes for the usual data types | The owner of the database |
| `btree_gist` | GiST indexes for the usual data types, for exclusion constraints | The owner of the database |
| `citext` | Text that compares with no difference between upper case and lower case | The owner of the database |
| `fuzzystrmatch` | Levenshtein, Soundex and Metaphone for text | The owner of the database |
| `hstore` | Pairs of keys and values in one value | The owner of the database |
| `ltree` | Labels in a tree | The owner of the database |
| `pg_trgm` | Fast `LIKE` searches and text similarity, with trigrams | The owner of the database |
| `pgcrypto` | Hash and encryption functions | The owner of the database |
| `postgis` | PostGIS 3: geographic data and spatial queries | The superuser |
| `unaccent` | Text search that ignores accents | The owner of the database |
| `uuid-ossp` | Functions that make UUIDs | The owner of the database |
| `vector` | pgvector: vectors and similarity search, for example for AI embeddings | The superuser |

The image `postgresql` installs pgvector and PostGIS from the PostgreSQL apt repository of
the base image, with no recommended packages. The other extensions are in the base image.

### Turn on extensions for a new database

1. On the page of the website, go to **Databases**.
2. Select **New database**.
3. Select **PostgreSQL**.
4. Under **Extensions**, select the extensions.
5. Type a name.
6. Select **Create database**.

The agent makes the extensions in the job that makes the database.

With the CLI, give the flag `--extension` one time for each extension:

```sh
cf databases create WEBSITE --engine postgresql --name app --extension vector --extension pg_trgm
```

With the API, add the list `extensions` to `POST /v1/websites/{websiteId}/databases`.

### Change the extensions

1. On the page of the website, go to **Databases**.
2. In the row of the database, select **Extensions**.
3. Select the extensions that the database must have.
4. Clear the extensions that the database must not have.
5. Select **Save extensions**.

The dialog stays open until the job is complete. If the job fails, the dialog shows the
reason. The row of the database shows its extensions.

With the CLI, give the full list:

```sh
cf databases extensions WEBSITE DATABASE --extension vector --extension postgis
```

To show the extensions, run the command with no flags. To remove all the extensions, add
`--none`.

With the API, send the full list to `PATCH /v1/websites/{websiteId}/databases/{databaseId}`:

```json
{ "extensions": ["postgis", "vector"] }
```

The answer has the status 202 and a job. The list of the database changes when the job
succeeds. While a job changes the extensions of a database, a second change gets the status
409.

### How the agent makes the extensions

- The agent makes `postgis` and `vector` as the superuser. PostgreSQL does not let a user that
  is not a superuser make them.
- The role `<database>:rw` owns the database. The agent makes the other extensions with this
  role. A dump of the database thus has them, and the user of a restore can make them again.
- The agent makes each extension in the schema `public`.
- All the changes of one job are in one transaction. If one statement fails, the database
  keeps all its extensions.
- The agent removes only the extensions that the user turned off in the panel. An extension
  that the application of the website made itself stays.

### An extension that objects use

The agent removes an extension with `DROP EXTENSION` and no `CASCADE`. If a column, an index,
a function or a different object uses the extension, PostgreSQL refuses the change. Then the
job fails, the database keeps all its extensions, and the panel keeps its list. The error
tells which objects use the extension, for example:

```text
Objects of the database use the extension vector, so the database keeps its extensions:
column embedding of table documents depends on type vector. Remove these objects first, then
turn off the extension.
```

To turn off the extension, do these steps:

1. Remove the objects that use the extension.
2. Turn off the extension again.

### Backups, restores and staging copies

The user of a restore is not a superuser, so it cannot make `postgis` and `vector`. Thus a dump
of a database does not have these two extensions (`pg_dump --exclude-extension`). The dump
has the tables, the columns and the data that use them.

- A backup records the extensions `postgis` and `vector` of each database with its dump. The
  panel keeps the list with the backup.
- A restore makes the extensions of the backup and the extensions `postgis` and `vector` that
  the database has now. The superuser makes them after the restore empties the database, and
  then the restore loads the dump. Thus you can restore a database that you made again with no
  extensions. After the restore, the list of the database also has the extensions of the
  backup. A restore of the full website does the same for each database that it restores.
- A staging copy reads the extensions `postgis` and `vector` of the source database. The
  superuser makes them in the copy before the copy loads the dump. The copy has the list of
  extensions of the source.
- A move of a database server to a different server copies the data directory. The databases
  keep all their extensions.
- The dump of an account export has all the extensions of the database. Load it as a
  superuser (refer to [Account export](account-export.md)).

These limits apply:

- A dump does not have the rows that you add to the table `spatial_ref_sys` of PostGIS. Add
  them again after a restore.
- The panel does not update the version of an extension in a database
  (`ALTER EXTENSION ... UPDATE`) after an update of the image.

## Export and import a dump

A user can export a database as a dump file, and download the file. A user can also send a
dump file to the panel and import it into a database.

| Engine | Export | Import |
| --- | --- | --- |
| MariaDB | Yes | Yes |
| PostgreSQL | Yes | Yes |
| The engine of a database pack | Yes | No |
| Valkey | No | No |

> Not tested on a real server. The tests use fakes of the database clients and of the panel.
> No test makes a real dump, or loads a real dump into a database container in gVisor. A
> manual check with Docker and the image `postgresql` loaded a plain dump and a dump in the
> custom format of `pg_dump` 18 with PostGIS, pgvector and hstore as the role of the database.

### The dump file of an export

The dump has no owners and no permissions, so that a database user can load it. The agent
compresses it with gzip.

- MariaDB: SQL from `mariadb-dump`, with no `DEFINER` clauses. The name of the file is
  `DATABASE-YYYYMMDD-HHMM.sql.gz`.
- PostgreSQL: plain SQL from `pg_dump`. The dump does not make the extensions `postgis` and
  `vector` (refer to [Backups, restores and staging copies](#backups-restores-and-staging-copies)).
  The name of the file is `DATABASE-YYYYMMDD-HHMM.sql.gz`.
- A database pack: the output of the operation `dump` of the image of the pack. The name of
  the file is `DATABASE-YYYYMMDD-HHMM.dump.gz`.

A PostgreSQL export is plain SQL, not the custom format of `pg_dump`, for these reasons:

- You can read the file, and `psql` or a different tool can load it on a different server.
- The file has the same form as a MariaDB export: SQL with gzip.
- The custom format is compressed. Thus gzip does not make it smaller.

The agent sends the dump to the panel in pieces of 4 MiB while the dump command operates. The
server keeps no copy. The panel compares the size of the file with the result of the job. If
the sizes are different, the export fails. The result of the job also has the SHA-256 hash of
the file that the agent sent. The panel does not calculate the hash again. The download link
gives the hash (`sha256`), so that you can examine the file that you download.

### Export a database

1. On the page of the website, go to **Databases**.
2. In the row of the database, select **Export or import**.
3. Select **Export now**.
4. Wait until the state of the export in **Recent dumps** is **Ready**.
5. Select **Download**.

With the CLI, run this command. It makes the export, waits for it, and downloads the file:

```sh
cf databases export WEBSITE DATABASE --output shop.sql.gz
```

- To download an export that is ready, add `--dump DUMP`. The command then makes no export.
- If the download stops, the command shows the ID of the export. To continue the download,
  run the command again with `--dump DUMP`. A run with no `--dump` makes a new export and
  downloads it from the start.
- The command compares the file with the SHA-256 hash that the panel gives. If they are
  different, the command removes the file and stops with an error.
- To show the recent exports and imports of a database, run
  `cf databases dumps WEBSITE DATABASE`.

With the API, do these steps:

1. Send `POST /v1/websites/{websiteId}/databases/{databaseId}/dumps`. The answer has the
   status 202, the dump and the job.
2. Wait until the job is complete.
3. Send `GET /v1/websites/{websiteId}/databases/{databaseId}/dumps/{dumpId}/download-link`.
   The answer has `url`, `fileName`, `sizeBytes`, `sha256` and `expiresAt`.
4. Download the file from `url` with no token. The link has a signature, and it stops after 10
   minutes (`CF_EXPORT_LINK_MINUTES`).

A download with a `Range` header continues a download that stopped. While an export of a
database operates, a second export gets the status 422.

A dump has all the data of the database. Thus the download link needs the scope
`databases:write`, as Adminer does. A team member with the role **Viewer** sees the list of
dumps, but cannot download a dump.

### Import a dump

The import takes a dump of MariaDB or PostgreSQL. The file can be plain SQL, or SQL with gzip,
bzip2 or zstd. A PostgreSQL database also takes the custom format of `pg_dump`. The largest
file is 50 GiB (`CF_IMPORT_MAX_BYTES`).

The dump must not select or make a database. The import removes the statements `USE`,
`CREATE DATABASE` and `CREATE SCHEMA` of a MariaDB dump. A PostgreSQL dump must not have psql
commands, for example `\connect`. Make the PostgreSQL dump with `pg_dump` and no `--create`.

The role of the database owns all the objects of the import. Thus the import removes these
statements of a plain PostgreSQL dump, as `pg_restore --no-owner --no-privileges` does:

- `ALTER ... OWNER TO`
- `GRANT` and `REVOKE`
- `ALTER DEFAULT PRIVILEGES`
- `SET SESSION AUTHORIZATION` and `RESET SESSION AUTHORIZATION`

The import removes only the statements that start a line and end on the same line, as
`pg_dump` writes them. The import does not remove a line in a string, in a quoted name or in a
comment that starts on a line before. For example, a line in the body of a function or in the
text of `COMMENT ON` stays. If a different tool made the dump, make the dump again with
`pg_dump --no-owner --no-privileges`.

The superuser owns the extensions `postgis` and `vector` (refer to
[How the agent makes the extensions](#how-the-agent-makes-the-extensions)). The role of the
database cannot make them again, change their comments, remove them or add rows to their
tables. Thus the import also removes these parts of a PostgreSQL dump:

- The statements `CREATE EXTENSION`, `COMMENT ON EXTENSION` and `DROP EXTENSION` of `postgis`,
  `vector` and `plpgsql`.
- The rows of the table `spatial_ref_sys` of PostGIS. The rows that you added to this table do
  not go into the database.

Before you import a dump that uses `postgis` or `vector`, turn on the extension for the
database. If the dump makes such an extension and the database does not have it, the import
fails before the load changes the database.

Select one of these options for the data of the database:

- **Replace**: the agent removes all the data of the database, and then loads the dump. You
  cannot undo this. If the load fails, the data does not come back. Make a backup or an
  export first.
- **Add**: the agent loads the dump into the database, and keeps the data of the database.

To import a dump, do these steps:

1. On the page of the website, go to **Databases**.
2. In the row of the database, select **Export or import**.
3. Under **Import**, select the dump file.
4. Select **Replace** or **Add**.
5. Select **Replace the data** or **Upload and import**.
6. Keep the window open until the upload is complete.

The browser sends the file in parts of 4 MiB. Then the import starts. The dialog shows the
state of the job.

With the CLI, run this command. It sends the file in parts, starts the import and waits for
it:

```sh
cf databases import WEBSITE DATABASE shop.sql.gz --replace
```

With no `--replace`, the command adds the dump to the database.

With the API, do these steps:

1. Send `POST /v1/websites/{websiteId}/databases/{databaseId}/imports` with `fileName`,
   `sizeBytes` and `replace`. The answer has the status 201 and the dump. If the dump is
   larger than the free disk space of the database server with this choice, the answer has
   the status 422, and you do not send the file.
2. Send each part with
   `PUT /v1/websites/{websiteId}/databases/{databaseId}/imports/{dumpId}/parts?offset=N`. The
   body is the bytes of the part, at most 4 MiB, with the type `application/octet-stream`.
   The offset is the number of bytes that the panel has. With a different offset, the answer
   has the status 409 and `receivedBytes`. Continue from `receivedBytes`.
3. Send `POST /v1/websites/{websiteId}/databases/{databaseId}/imports/{dumpId}/start` with
   `{"replace": true}` or `{"replace": false}`. The answer has the status 202, the dump and
   the job. The panel examines the free disk space again with this choice.

### How the agent loads a dump

1. The agent downloads the file from the panel to its own directory. If the file does not
   have the size that the panel gave, the job fails, and the database does not change.
2. The agent prepares a database user that can use only this database. For MariaDB, it is
   the definer account of the database. For PostgreSQL, it is a temporary role with the role
   `<database>:rw`.
3. With **Replace**, the agent removes all the data of the database.
4. The agent makes the extensions of the database again. The superuser makes `postgis` and
   `vector`.
5. The database client in the container of the database server loads the dump as this
   user.
6. The agent removes the file. For MariaDB, the agent locks the definer account and gives it a
   new random password. The account stays on the database server. For PostgreSQL, the agent
   first stops the sign-in of the temporary role and removes its password. Then the role
   `<database>:rw` gets the objects of the role, and the agent removes the role. Thus SQL in
   the dump cannot keep the user.

The client of each format is different:

- MariaDB: `mariadb --sandbox --local-infile=0`. `--sandbox` refuses the commands of the
  client, for example `system` and `source`. `--local-infile=0` refuses `LOAD DATA LOCAL
  INFILE`. Thus the dump cannot read the files of the container, for example the files of the
  other databases. The agent removes the `DEFINER` clauses.
- PostgreSQL, plain SQL: `psql` in restricted mode (`\restrict` with a random key). psql
  refuses all the psql commands of the dump, for example `\!` and `\connect`. The agent
  removes the `\restrict` and `\unrestrict` lines of a dump of `pg_dump`, the statements of
  the owners and the privileges, and the statements of the extensions of the superuser. The
  load is one transaction. psql gets `COMMIT` only after the last line of a complete file. If
  a statement fails or the file is damaged, the load changes nothing.
- PostgreSQL, custom format: `pg_restore` with `--no-owner` and `--no-privileges` writes the
  SQL of the dump. Then `psql` loads the SQL as a plain dump.

With **Replace**, the agent removes the data before the load. If the load fails, the old data
does not come back. A PostgreSQL database is then empty. A MariaDB database has the statements
before the statement that failed.

A MariaDB load is not one transaction. If a statement fails, the import stops, and the
statements before it stay. With **Add**, a `DROP TABLE` statement of the dump removes the
table of the database with the same name.

### Limits

- The panel refuses a dump that is larger than the free disk space of the database server. The
  free disk space is the disk size of the database server, less the data in it. With
  **Replace**, the free disk space also has the data of the database. The panel does the check
  with the choice **Replace** or **Add** when it makes the import, before the upload. It does
  the check again when the import starts.
- The panel refuses an import for a suspended customer.
- The panel needs free disk space for the file. It keeps 2 GiB free
  (`CF_EXPORT_RESERVE_BYTES`). With less free space, a part gets the status 507.
- The panel refuses a new import or export when its free disk space is less than the file,
  the reserve and the parts of all the uploads that are not complete.
- A database has one import that did not start. A new import of the database removes that
  import and its file.
- The panel does not import a dump into the database of a database pack. The operation
  `restore` of a pack operates as the administrator of the engine, and it always replaces the
  database. Load the dump with the tools of the engine.

### Keep and remove the files

The panel keeps the files in the directory of the account exports (`CF_EXPORT_PATH`), in
`database-dumps/`. These rules apply:

- The panel keeps the file of an export for 7 days (`CF_EXPORT_DAYS`). Then the export has the
  status **Expired**.
- The panel keeps the file of an import that did not start until 1 day after the last part.
  Each part that the panel gets moves this time. Then the import has the status **Expired**.
  Send the file again.
- The panel keeps the last 3 dumps of each database (`CF_EXPORT_KEEP`). A new dump removes the
  older dumps and their files. A removed dump is not in **Recent dumps**, and it does not get
  the status **Expired**.
- The panel removes the file of an import when the job of the import ends. After a failed
  import, send the file again.
- The command `php artisan cloudfactory:expire-database-dumps` removes the files that
  expired. The scheduler runs it each hour.

To remove a dump and its file, select **Remove** in **Recent dumps**. The database does not
change. With the API, send `DELETE /v1/websites/{websiteId}/databases/{databaseId}/dumps/{dumpId}`.
While the job of a dump operates, the panel does not remove it. While the dialog sends the file
of an import, it does not show **Remove** for that import.
