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
