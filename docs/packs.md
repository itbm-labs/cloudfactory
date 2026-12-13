# Packs

A pack adds a website runtime to Cloudfactory, for example Go, with no new agent code. A pack
can also add versions of PHP to a built-in PHP runtime, for example PHP 8.2 for Apache +
PHP-FPM, or a database engine, for example MySQL. An app pack adds an app, for example Joomla,
that the panel installs in a new website. A publisher makes the pack: a manifest (`pack.json`)
and, for a runtime or an engine, one image for each version. The publisher signs the manifest
and the images with one key. An administrator installs the pack in the panel. The panel then
sends the pack to each web server. Customers can then select the runtime or the app on the
**New website** page, or the engine for a new database server. Refer to [apps.md](apps.md) for
the install of an app.

This document is the contract between a publisher and Cloudfactory. The example runtime pack
is in [plugins/packs/golang](../plugins/packs/golang/README.md). The example database pack is
in [plugins/packs/mysql](../plugins/packs/mysql/README.md), and a second one, for MongoDB, is in
[plugins/packs/mongodb](../plugins/packs/mongodb/README.md). The example app pack is in
[plugins/packs/example-app](../plugins/packs/example-app/README.md). The packs of
Cloudfactory for older versions of PHP are in [plugins/packs](../plugins/packs/README.md).
Refer to [The packs of Cloudfactory](#the-packs-of-cloudfactory).

![The Packs page with the Go pack, its state on each web server, its images and the trusted keys](screenshots/packs/1-packs.png)

## The stable contract

A pack has two contracts: the contract of the manifest, and the contract of its runtime, its
database engine or its app. The `runtime` object, the `database` object or the `app` object of
the manifest names that contract.

| Contract | What it covers |
| --- | --- |
| `cf-pack/1` | The format of the manifest of a runtime pack: the keys, the values and the signature. |
| `cf-pack/2` | `cf-pack/1` and the kind `database` with its key `database`. A runtime pack can use `cf-pack/1` or `cf-pack/2`. |
| `cf-pack/3` | `cf-pack/2` and the kind `app` with its key `app`. A runtime pack can use `cf-pack/1`, `cf-pack/2` or `cf-pack/3`. A database pack can use `cf-pack/2` or `cf-pack/3`. |
| `cf-runtime/1` | A runtime contract. A new runtime: what its image must do, and what the agent gives to it. |
| `cf-php/1` | A runtime contract. More versions of PHP for a built-in PHP runtime: what the images must do. |
| `cf-database/1` | A database contract. A new database engine: what its image must do, and what the agent gives to it. |
| `cf-app/1` | An app contract. An app for a new website: what the panel and the agent do to install it, and what they give to its commands. |

From this release, the contracts are stable:

- The rules of `cf-pack/1`, `cf-pack/2`, `cf-pack/3`, `cf-runtime/1`, `cf-php/1`,
  `cf-database/1` and `cf-app/1` do not change. A change that adds a key, adds a value or
  changes what a key does gets a new contract name, for example `cf-pack/4`.
- A new runtime contract, database contract or app contract is a new contract name, for example
  `cf-php/1`. It does not change the rules of `cf-pack/1`, `cf-pack/2`, `cf-pack/3` or of a
  different contract.
- An agent refuses a contract name that it does not know. It also refuses a key that it does
  not know. Thus an agent never ignores a key of a later contract.
- A later release of Cloudfactory can read more than one contract.

While the version of Cloudfactory is 0.x, the panel and the agent keep no compatibility for
their own data (refer to [development.md](development.md#compatibility-while-the-version-is-0x)).
The pack contract is the exception, because publishers outside the project depend on it.

The test cases in [`schema/pack-vectors.json`](../schema/pack-vectors.json) are part of the
contract. Refer to [Test cases](#test-cases).

## The manifest

A manifest is one JSON object of 32 KB or less. For example:

```json
{
  "contract": "cf-pack/1",
  "kind": "runtime",
  "slug": "golang",
  "name": "Go",
  "version": "1.0.0",
  "publisher": "Example Packs Ltd",
  "description": "Go applications. The panel builds the application with the install command, then runs the start command.",
  "runtime": {
    "contract": "cf-runtime/1",
    "type": "app",
    "defaultCommand": "./server",
    "defaultInstall": "go build -o server ."
  },
  "images": [
    {
      "version": "1.27",
      "ref": "ghcr.io/example/cf-golang:1.27",
      "digest": "sha256:0000000000000000000000000000000000000000000000000000000000000127",
      "supportEndsAt": "2027-08-31"
    }
  ]
}
```

### Keys of the manifest

| Key | Necessary | Value |
| --- | --- | --- |
| `contract` | Yes | `cf-pack/1`, `cf-pack/2` or `cf-pack/3`. |
| `kind` | Yes | `runtime`, with `cf-pack/2` also `database`, and with `cf-pack/3` also `app`. The panel and the agent refuse the kind `database` with `cf-pack/1`, and the kind `app` with `cf-pack/1` or `cf-pack/2`. |
| `slug` | Yes | The name of the pack. For `cf-runtime/1`, it is also the name of the runtime. For a database pack, it is the name of the engine, for example `mysql`. For an app pack, it is the name of the app, for example `joomla`. 2 to 31 characters. Use lower-case letters, digits and hyphens. The first character is a letter. The name cannot be a built-in name (refer to the next list). |
| `name` | Yes | The name for people, 1 to 60 characters. |
| `version` | Yes | The version of the pack: three numbers with a dot between them, for example `1.2.0`. A suffix with `-` or `+` is permitted, for example `2.0.0-rc.1`. |
| `publisher` | Yes | The name of the publisher, 1 to 100 characters. |
| `description` | No | Up to 500 characters. |
| `runtime` | For the kind `runtime` | An object. Refer to [Keys of the runtime](#keys-of-the-runtime). A database pack has no `runtime`. |
| `database` | For the kind `database` | An object, with `cf-pack/2` or `cf-pack/3`. Refer to [Keys of the database](#keys-of-the-database). A runtime pack has no `database`. |
| `app` | For the kind `app` | An object, with `cf-pack/3` only. Refer to [Keys of the app](#keys-of-the-app). A runtime pack and a database pack have no `app`. An app pack has no `runtime` and no `database`. |
| `images` | For the kinds `runtime` and `database` | A list of 1 to 10 objects. Refer to [Keys of an image](#keys-of-an-image). An app pack has no `images`: the app uses the runtime images of the panel. |
| `x-...` | No | A key that starts with `x-` is for the publisher. Cloudfactory ignores it. |

Each other key is an error. Keys are case-sensitive. A text cannot have control characters.
In `runtime`, `database` and each image, each value is a string.

The JSON text of a manifest obeys these rules for each contract:

- The text is UTF-8. A `\u` escape of one half of a surrogate pair, with no other half, is an
  error.
- `null` is an error for each key, also for a key that is not necessary. To give no value,
  leave out the key. The value of an `x-` key can be `null`.
- The objects and the lists have at most 16 levels, also in the value of an `x-` key.
- When a key is two times in one object, the last value counts. Do not write a key two times.

The built-in names are `frankenphp`, `apache-php-fpm`, `node`, `python`, `custom`, `static`,
`edge`, `mail`, `dns`, `database`, `mariadb`, `postgresql` and `valkey`
(`reservedRuntimeNames` in [`schema/input-rules.json`](../schema/input-rules.json)). The panel
installs WordPress itself, so an app pack also cannot have the name `wordpress` or
`woocommerce` (`reservedAppNames`).

### Keys of the runtime

The key `contract` selects the other keys. A key of a different runtime contract is an error.

| Key | Necessary | Value |
| --- | --- | --- |
| `contract` | Yes | `cf-runtime/1` or `cf-php/1`. |

The keys of `cf-runtime/1`:

| Key | Necessary | Value |
| --- | --- | --- |
| `type` | Yes | `app`. It is the only type of `cf-runtime/1`. |
| `defaultCommand` | Yes | The usual start command of a website, for example `./server`. One line. |
| `defaultInstall` | No | The usual install command of a website, for example `go build -o server .`. One line. |

The two commands fill the **New website** form. Each website can change them. For a runtime
pack, the agent does not run a command from the manifest: it runs only the commands of the
website.

The keys of `cf-php/1`:

| Key | Necessary | Value |
| --- | --- | --- |
| `family` | Yes | The built-in PHP runtime: `frankenphp` or `apache-php-fpm` (`phpRuntimes` in [`schema/input-rules.json`](../schema/input-rules.json)). |

For example:

```json
"runtime": {
  "contract": "cf-php/1",
  "family": "apache-php-fpm"
}
```

### Keys of the database

The object `database` of a database pack (`cf-pack/2`, kind `database`):

| Key | Necessary | Value |
| --- | --- | --- |
| `contract` | Yes | `cf-database/1`. |
| `port` | Yes | The TCP port of the engine in its container, as a string, for example `"3306"`. From 1024 to 65535. |
| `dataDir` | Yes | The absolute path of the data directory in the container, for example `/var/lib/mysql`. 1 to 8 parts of lower-case letters, digits, `.`, `_` and `-`. The first directory cannot be `tmp`, `proc`, `sys`, `dev`, `run` or `cf` (`reservedPackDirs` in [`schema/input-rules.json`](../schema/input-rules.json)). |

For example:

```json
{
  "contract": "cf-pack/2",
  "kind": "database",
  "slug": "mysql",
  "name": "MySQL",
  "version": "1.0.0",
  "publisher": "Example Packs Ltd",
  "database": {
    "contract": "cf-database/1",
    "port": "3306",
    "dataDir": "/var/lib/mysql"
  },
  "images": [
    {
      "version": "8.4",
      "ref": "ghcr.io/example/cf-mysql:8.4",
      "digest": "sha256:0000000000000000000000000000000000000000000000000000000000000084",
      "supportEndsAt": "2032-04-30"
    }
  ]
}
```

### Keys of the app

The object `app` of an app pack (`cf-pack/3`, kind `app`). The rules are in
[`schema/input-rules.json`](../schema/input-rules.json):

| Key | Necessary | Value |
| --- | --- | --- |
| `contract` | Yes | `cf-app/1`. |
| `version` | Yes | The version of the app, for example `6.2.1`. The panel shows it. The rule is `packImageVersion`: 1 to 16 letters, digits, `.`, `+`, `_` and `-`. The first character is a letter or a digit. |
| `runtimes` | Yes | A list of 1 to 4 objects: the runtimes that the app can use. Refer to [Keys of a runtime of an app](#keys-of-a-runtime-of-an-app). The first runtime is the default. All the runtimes are PHP runtimes, or the list has one runtime: `node` or `python`. |
| `databases` | No | A list of 1 to 4 objects: the database engines that the customer can select. Refer to [Keys of a database of an app](#keys-of-a-database-of-an-app). The first engine is the default. With no `databases`, the app has no database: the same as `[{"engine": "none"}]`. |
| `fields` | No | A list of the values that the panel asks the customer for: `title`, `adminUser`, `adminEmail`, `locale` and `timezone` (`appFields`). Each value is in the list one time only. An empty list is the same as no `fields`. An app with `adminUser` or `adminEmail` must make the administrator in `setup`. Refer to [The commands](#the-commands). |
| `secrets` | No | A list of up to 8 names of more secrets, for example `["jwt"]`. Each name has 1 to 16 lower-case letters (`appSecretName`) and is in the list one time only. Each name gives a placeholder and a variable. Refer to [Placeholders](#placeholders). |
| `minMemory` | No | The smallest memory limit of the website, in MiB, for example `"512"`. 10 to 999999 (`appMemory`). The panel refuses the app when the plan of the website gives less memory. |
| `minDisk` | No | The smallest disk limit of the website, in MiB, for example `"2048"`. 10 to 9999999 (`appDisk`). The panel refuses the app when the plan of the website gives less disk space. |
| `documentRoot` | No | For a PHP runtime only. The directory that the web server serves, for example `public`. The default is `public`. The rule is `appDirectory` (refer to [Keys of an archive](#keys-of-an-archive)). |
| `phpExtensions` | No | For a PHP runtime only. The PHP extensions that the app needs, for example `["intl"]`: `intl`, `gd`, `zip`, `exif`, `bcmath`, `mysqli`, `pdo_mysql`, `pdo_pgsql`, `redis`, `imagick` or `soap` (`appPhpExtensions`). Each value is in the list one time only. The panel turns them on for the website. It refuses the app when the plan of the website does not have one of them. Do not give an extension that PHP always has, for example `mbstring`. |
| `archives` | No | A list of up to 4 objects. Refer to [Keys of an archive](#keys-of-an-archive). |
| `build` | No | A list of up to 10 commands. The agent runs them in a build container before it starts the app. |
| `start` | For `node` and `python` | The start command of the website. The customer can change it later on the **Runtime** tab. A PHP app has no `start`. |
| `environment` | No | An object with up to 30 environment variables of the website: the name and the value of each variable. With the variables of the engine, the website gets at most 30 variables. Refer to [Environment variables](#environment-variables). |
| `setup` | No | A list of up to 10 commands. The agent runs them in the container of the website after it starts the app. |
| `cron` | No | A list of up to 5 objects. Each object has the keys `schedule` and `command`. The rule of `schedule` is `appCronSchedule`: the fields of a cron schedule, and a job runs at most one time in 5 minutes. The minute is one number, or a step of 5, 6, 10, 12, 15, 20 or 30, for example `*/5 * * * *`. Each value is in the limits of its field. A range goes from the small value to the large value: the panel and the agent refuse a range that goes down, for example `0 22-2 * * *`. The panel adds each object as a cron job of the website. |
| `backup` | No | A list of up to 5 commands. The agent runs them in the container of the website before each backup of the files. Refer to [Backups](#backups). |
| `restore` | No | A list of up to 5 commands. The agent runs them in the container of the website after each restore of the files. |
| `adminPath` | No | The path of the administration page of the app, for example `/administrator/`. The default is `/`. After the install, the panel shows a link to it. |
| `health` | No | The path that the agent checks after the start and after the setup, for example `/status.php`. The default is `/`. |
| `healthContains` | No | A text that the answer of `health` must contain, for example `"installed":true`. 1 to 100 characters on one line (`appHealthText`). |
| `startTimeout` | No | The longest time in seconds that the agent waits for `health` after a start, for example `"600"`. 30 to 900 (`appStartTimeout`). The default is `300`. |

A path in `adminPath` and `health` starts with `/`. It has letters, digits and the characters
`. _ ~ @ : + , = -`. It has no empty part, no `.` part and no `..` part (`appUrlPath`).

Each command in `build`, `setup`, `start`, `cron`, `backup` and `restore` obeys the rule
`commandLine`: 1 to 1000 characters on one line, with no control characters.

A value of `app` is a string, a list of strings, an object or a list of objects, as the tables
give. A text key cannot be empty. A list can be empty, except `runtimes` and `databases`. An
object in `app`, `runtimes`, `databases`, `archives` and `cron` can have `x-` keys. A key of
`environment` is always the name of a variable.

#### Keys of a runtime of an app

| Key | Necessary | Value |
| --- | --- | --- |
| `runtime` | Yes | `frankenphp`, `apache-php-fpm`, `node` or `python` (`appRuntimes`). Each runtime is in the list one time only. |
| `versions` | Yes | A list of 1 to 10 versions of the runtime that the app can use, for example `["8.5", "8.4"]`. For a PHP runtime, the rule is `phpVersion`: two numbers with a dot between them. For `node` and `python`, the rule is `packImageVersion`, for example `24` or `3.14`. Each version is in the list one time only. The first version that the panel has is the default. |

The panel shows only the versions that it has. When it has none of them, it cannot install the
app.

#### Keys of a database of an app

| Key | Necessary | Value |
| --- | --- | --- |
| `engine` | Yes | `mariadb`, `postgresql`, `none` (`appDatabases`), or the name of a database pack, for example `mysql`. Each engine is in the list one time only. With `none`, the app keeps its data in its files, for example with SQLite. |
| `environment` | No | The environment variables that the website gets with this engine, as the key `environment` of the app. A variable of the engine replaces a variable of the app with the same name. |

The panel offers the engine of a database pack only when the pack is installed. The server of
the website must report the engine. `none` is never the name of a pack.

For example, an app that uses PostgreSQL, or SQLite with no database:

```json
"databases": [
  {
    "engine": "postgresql",
    "environment": {
      "DB_TYPE": "postgresdb",
      "DB_POSTGRESDB_HOST": "{database.host}",
      "DB_POSTGRESDB_PASSWORD": "{database.password}"
    }
  },
  { "engine": "none", "environment": { "DB_TYPE": "sqlite" } }
]
```

#### Keys of an archive

| Key | Necessary | Value |
| --- | --- | --- |
| `url` | Yes | The HTTPS address of the archive, for example `https://example.com/app-1.0.tar.gz`. The rule is `appArchiveUrl`: up to 1000 characters, and the host is a DNS name in lower case, not an IP address. The address has no port, no user name, no password and no fragment (`#`). |
| `sha256` | Yes | The SHA-256 hash of the archive: 64 hexadecimal digits in lower case. The agent refuses a file with a different hash. |
| `path` | No | The directory in `/app` for the files of the archive, for example `public`. The default is `.`, which is `/app`. The rule is `appDirectory`: up to 8 parts of up to 100 letters, digits, `.`, `_` and `-`, and up to 200 characters. A part does not start with a dot. |
| `strip` | No | The number of directories that the agent removes from the start of each name in the archive: `"0"` to `"3"` (`appStrip`). The default is `"0"`. For example, with `"1"`, the file `nextcloud/index.php` becomes `index.php`. |

An archive is a tar file, with gzip, bzip2 or no compression, or a zip file. All the archives
of an app have 1 GiB or less together. The agent finds the format from the first bytes of the
file, not from the address. Refer to [The archives](#the-archives).

For example, an app with PHP and a database:

```json
{
  "contract": "cf-pack/3",
  "kind": "app",
  "slug": "joomla",
  "name": "Joomla",
  "version": "1.0.0",
  "publisher": "Example Packs Ltd",
  "description": "Joomla with a database. The panel installs Joomla and makes the first administrator.",
  "app": {
    "contract": "cf-app/1",
    "version": "6.2.1",
    "runtimes": [
      { "runtime": "frankenphp", "versions": ["8.5", "8.4"] },
      { "runtime": "apache-php-fpm", "versions": ["8.5", "8.4"] }
    ],
    "databases": [{ "engine": "mariadb" }, { "engine": "postgresql" }],
    "fields": ["title", "adminUser", "adminEmail"],
    "minMemory": "256",
    "minDisk": "1024",
    "documentRoot": "public",
    "phpExtensions": ["intl", "gd", "zip"],
    "archives": [
      {
        "url": "https://github.com/joomla/joomla-cms/releases/download/6.2.1/Joomla_6.2.1-Stable-Full_Package.tar.gz",
        "sha256": "b8f0c920cfe5013a46f8b386720301290eb36f531d462d75bac99d75e4948d07"
      }
    ],
    "setup": [
      "case \"$CF_DB_ENGINE\" in postgresql) t=pgsql ;; *) t=mysqli ;; esac; php installation/joomla.php install --site-name=\"$CF_APP_TITLE\" --admin-user=\"$CF_ADMIN_USER\" --admin-username=\"$CF_ADMIN_USER\" --admin-password=\"$CF_ADMIN_PASSWORD\" --admin-email=\"$CF_ADMIN_EMAIL\" --db-type=\"$t\" --db-host=\"$CF_DB_HOST:$CF_DB_PORT\" --db-user=\"$CF_DB_USER\" --db-pass=\"$CF_DB_PASSWORD\" --db-name=\"$CF_DB_NAME\" --db-prefix=jos_ --public-folder=/app/public"
    ],
    "cron": [{ "schedule": "*/15 * * * *", "command": "php cli/joomla.php scheduler:run" }],
    "adminPath": "/administrator/",
    "healthContains": "Joomla"
  }
}
```

The archive unpacks into `/app`, and the installer makes the public folder `/app/public`. The
website serves only `public`, so the installer and the configuration are not public.

An app with Node.js has a start command, and often environment variables. This is the app of
the example pack [plugins/packs/example-app](../plugins/packs/example-app/README.md):

```json
"app": {
  "contract": "cf-app/1",
  "version": "1.0.0",
  "runtimes": [{ "runtime": "node", "versions": ["24", "22"] }],
  "databases": [
    {
      "engine": "postgresql",
      "environment": {
        "DATABASE_URL": "postgres://{database.user}:{database.password}@{database.host}:{database.port}/{database.name}"
      }
    },
    { "engine": "none", "environment": { "DATABASE_URL": "sqlite:data/app.db" } }
  ],
  "fields": ["adminEmail", "timezone"],
  "secrets": ["session"],
  "minMemory": "512",
  "minDisk": "1024",
  "archives": [
    {
      "url": "https://example.com/example-app-1.0.0.tar.gz",
      "sha256": "0000000000000000000000000000000000000000000000000000000000000100",
      "strip": "1"
    }
  ],
  "build": ["npm ci --omit=dev --no-audit --no-fund"],
  "start": "exec node server.js",
  "environment": {
    "APP_URL": "{url}",
    "APP_SECRET": "{secret}",
    "SESSION_SECRET": "{secret.session}",
    "TZ": "{timezone}",
    "DATABASE_ENGINE": "{database.engine}"
  },
  "setup": ["node setup.js"],
  "backup": ["node backup.js"],
  "restore": ["node restore.js"],
  "adminPath": "/admin/",
  "health": "/health",
  "healthContains": "\"status\":\"ok\"",
  "startTimeout": "120"
}
```

The archive has `package.json` and `package-lock.json`, so `npm ci` installs the exact
dependencies of the lock file.

### Keys of an image

| Key | Necessary | Value |
| --- | --- | --- |
| `version` | Yes | The version of the runtime or the engine, for example `1.27` or `8.4`. Customers select it. 1 to 16 characters: letters, digits, `.`, `+`, `_` and `-`. Each version is in the pack one time only. For `cf-php/1`, the version of PHP: two numbers with a dot between them, for example `8.2`. |
| `ref` | Yes | The image with its registry and a tag, for example `ghcr.io/example/cf-golang:1.27`. No digest. |
| `digest` | Yes | The `sha256:` digest of the image. The agent pulls only this digest. |
| `supportEndsAt` | No | The last day of support, for example `2027-08-31`. The panel shows it with the image. |

An image repository can be in one pack only. The panel refuses a repository that a different
pack or an own image of the panel has. The first image of a database pack is the version that
a new database server gets when the customer selects no version. Put the newest version first.

A `cf-php/1` pack can add only a version of PHP that the PHP runtime does not have. For
example, the panel refuses PHP 8.4 for Apache + PHP-FPM, because the panel has that image
already.

## The runtime contract cf-runtime/1

The agent runs a runtime of the type `app` as it runs Node.js and Python. The image must
obey these rules:

- The image has the program `/usr/local/bin/cf-app`. The program goes to the directory in
  `CF_APP_DIR` and runs the start command of the website.
- The application listens on the port in `PORT` (8080), on the address in `HOST`
  (`0.0.0.0`).
- The install command and the build command run in a build container of the same image.

The agent gives each container the same isolation as each other website: gVisor, a read-only
root file system, no capabilities and its own network namespace. A pack cannot change the
unit of the container.

## The PHP contract cf-php/1

A `cf-php/1` pack adds versions of PHP to a built-in PHP runtime. It adds no runtime of its
own. A website with an image of the pack is a PHP website of that runtime. It has the
settings of a PHP website: the extensions of its plan, the php.ini values, the document root,
and for FrankenPHP the worker mode.

Each image must do the same as the built-in image of the runtime
([images/frankenphp](../images/frankenphp/Containerfile) or
[images/apache-php-fpm](../images/apache-php-fpm/Containerfile)):

- The image has the version of PHP that `version` gives.
- The web server listens on port 8080. It serves the directory in `CF_DOCUMENT_ROOT`, for
  example `/app/public`.
- The image has all the extensions of the largest plan: `intl`, `gd`, `zip`, `exif`,
  `bcmath`, `mysqli`, `pdo_mysql`, `pdo_pgsql`, `redis`, `imagick`, `soap` and, before PHP
  8.5, `opcache`. The image turns none of them on. The image does not need the ionCube loader
  (`ioncube`), because the panel refuses it for the images of packs.
- The agent mounts the php.ini file of the website at
  `/usr/local/etc/php/conf.d/zz-cloudfactory.ini`. Each extension in the file must load. Before
  PHP 8.5, the file has the line `zend_extension=opcache`.
- The image starts as the Unix user of the website, with a read-only root file system, `/tmp`
  as the only writable directory outside `/app`, and no capabilities.
- A FrankenPHP image reads `FRANKENPHP_CONFIG` for the worker mode.
- The image has Git, an SSH client and Composer for the deploys from Git.

The agent loads the pack, but it adds no runtime for it. The website uses the driver of the
built-in runtime.

## The database contract cf-database/1

A database pack adds an engine. The agent runs a database server of the engine as it runs a
built-in database server. The image must obey these rules:

- The image starts the engine with its entrypoint and its command. The agent does not give a
  command.
- The engine listens on the port in `database.port`, on all addresses of the container.
- The engine keeps all its data in `database.dataDir`. The agent mounts the data directory of
  the database server there. At the first start, the directory is empty.
- The container runs as the user 999 and the group 999. The Unix user of the database server
  on the host owns the data files, and the disk limit is the quota of that user.
- The root file system is read-only. `/tmp` is a temporary file system. Only `/tmp` and the
  data directory are writable. Put sockets and PID files in `/tmp`.
- The environment has the password of the administrator of the engine in
  `CF_SUPERUSER_PASSWORD`: 48 hexadecimal digits. The administrator must connect only from the
  container, not from the websites.
- The image has the program `/cf/manage`. Refer to the next table.

The agent gives each container the same isolation as each built-in database server: gVisor,
no capabilities, `no-new-privileges` and the limits of the plan for CPU, memory and disk. A
pack cannot change the unit of the container.

The agent runs `/cf/manage` for each task:

```sh
podman exec -i <container> /cf/manage <operation>
```

The first line of stdin is one JSON object. The program writes one JSON object on stdout. An
exit code that is not 0 is an error, and stderr has its text. The agent gives only names and
passwords that obey the rules of the panel: a name has 2 to 63 lower-case letters, digits and
`_`, and starts with a letter (`databaseName`). A password has 16 to 64 letters and digits
(`databasePassword`). The program must check them again, and must refuse each other key.

| Operation | Input | Answer |
| --- | --- | --- |
| `describe` | `{}` | `{"contract":"cf-database/1","engine":"...","version":"...","operations":[...]}` |
| `ready` | `{}` | `{"ready":true}` when the engine accepts TCP connections, else `{"ready":false}` |
| `sizes` | `{}` | `{"sizes":[{"name":"...","bytes":N}]}`: each database of the customer, also an empty one. No database of the engine itself. |
| `create-database` | `{"name":"..."}` | `{}`. An error when the database exists. |
| `drop-database` | `{"name":"..."}` | `{}`. The users lose their access to the database. A new database with the same name gives no access to them. No error when the database does not exist. |
| `set-user` | `{"user":"...","password":"...","databases":[{"name":"...","access":"readonly"}]}` | `{}`. Makes the user when it does not exist. The user gets access to exactly these databases. With no `password`, the user keeps its password. `access` is `readonly` or `readwrite`. |
| `drop-user` | `{"user":"..."}` | `{}`. No error when the user does not exist. |
| `dump` | `{"name":"..."}` | The dump of the database, on stdout. The dump has no database name, so that it loads into a database of a different name. |
| `restore` | `{"name":"..."}`, then the dump on the next lines | `{}`. Replaces all data of the database with the dump. The users keep their access. |

The users connect from the website containers with their password. The host firewall lets
only the websites of the customer connect, so a user does not need a host of its own.

`readonly` lets the user read the data. `readwrite` lets the user read and change the data and
the tables. The pack gives the permissions of each level for its engine.

With these operations, the agent makes databases and users, shows the sizes, makes the backups
and the restores, and makes the copies for a staging website. The example pack
[plugins/packs/mysql](../plugins/packs/mysql/README.md) has a contract test that runs each
operation against a real server (`test.sh`).

### Ports and host names

The panel gives each database pack a block of 50 host ports, from 20000 (the first pack gets
20000 to 20049, the second pack 20050 to 20099). The database servers of a customer on one
server get the ports of the block in turn. The agent publishes the port of the engine on the
private address of the customer only.

A website connects to a database server of a pack by its network name and the port of the
engine, for example `mysql-1.internal:3306`. This is also so on the same server: a pack engine
has no host name of its own such as `mariadb.internal`. Thus a database server of a pack needs
a name that is not the name of an engine.

![The databases of a website: the MySQL 8.4 database has the host mysql-1.internal:3306 and no Adminer button](screenshots/packs/12-mysql-database.png)

## The app contract cf-app/1

An app pack adds an app. The panel installs the app in a new website, with a runtime of the
panel and a database server of the customer. The pack gives the files, the commands and the
settings of the app. It has no images.

### Install an app

The customer selects the app, a runtime, a version of the runtime and a database engine, and
types the values of `fields`. The panel checks the plan: the memory, the disk space, the PHP
extensions and the number of websites with an app (refer to
[The plan limit](apps.md#the-plan-limit)). Then:

1. The panel makes the website with the runtime, the document root, the PHP extensions and the
   environment variables of the app. From this step, the edge proxy gives each request for the
   domains of the website the maintenance page with the status 503. A Node.js or Python
   website starts with the usual start command of the image. While `/app` has no application,
   the image serves its welcome page.
2. The panel makes a database and a database user for the website when the engine is not
   `none`. The database server is a database server of the customer on the server of the
   website. When the customer has no database server of the engine with space there, the panel
   makes one.
3. When the website and the database are ready, the panel sends one install job to the agent.
   The job has the name of the website and the SHA-256 hash of the exact bytes of the manifest.
   The customer does not have to verify the domain before the install. The agent takes the app
   from the pack that it checked, not from the panel, and refuses the install when the hash of
   its pack is different.
4. The agent downloads each archive in the sequence of the list, checks its hash and unpacks it
   in `path`. `/app` must be empty at the start, also for an app with no archives. A new PHP
   website can have the default page of a new website in `public`: the agent removes this page
   before it checks `/app`. A file of an archive replaces a file or a link of an earlier
   archive. Refer to [The archives](#the-archives).
5. The agent runs each command of `build` in a build container.
6. For `node` and `python`, the agent sets the start command of the app and starts the website
   again. The agent then waits until `health` is correct, for at most `startTimeout` seconds. A
   PHP app gets no check before `setup`: for example, a command of `setup` can make the
   document root.
7. The agent runs each command of `setup` in the container of the website.
8. The agent checks `health` again, for at most `startTimeout` seconds.
9. The agent removes the files of the install. The panel turns off the maintenance mode, and
   the edge proxy serves the website. The panel adds the cron jobs. For `node` and `python`,
   the start command of the app becomes the command of the website.

The panel makes the password of the administrator in step 1. It shows the password one time,
with a link to `adminPath`, in the answer to the request that makes the website. After the
install, the panel shows the link with the website.

`health` is correct when the status is from 200 to 399 and, with `healthContains`, the first
64 KiB of the answer contain the text. The agent sends one request each 2 seconds to the port of
the container, with the name of the website in the `Host` header and the header
`X-Forwarded-Proto: https`. It does not follow a redirect. Thus the maintenance page does not
change the check. With no `healthContains`, each answer with a correct status passes. Give a
text that only the app gives.

The whole install has at most 120 minutes, with the downloads and the commands
(`appInstallMinutes`). A restart of the agent does not give more time. The panel refuses a new
version or the removal of an app pack while an install of it runs.

### When the install fails

When a step fails, the install stops. When a step of the install job fails, the agent stops the
container of the website. The edge proxy keeps the maintenance page. The panel shows the error
of the job. For a command, the error has the exit status and the end of the output of the
command. To try again after a failed install job, remove the website and install the app
again. Refer to [When the install fails](apps.md#when-the-install-fails).

The agent writes its progress to a file outside `/app`: the archives that it downloaded and
unpacked, and the commands that it ran. When the agent starts again during the install, the
job starts again, and each step continues after the work in the file. The agent never
downloads a complete archive again and never runs a command of `build` or `setup` again. When
the agent stopped during a command, the install fails: the command possibly did a part of its
work. When the agent stopped during the unpack of an archive, it unpacks the archive again.

### The archives

The agent downloads each archive on the server of the website:

- It connects only to public IP addresses. It checks the address of each connection, also after
  a redirect, so a DNS name that changes to a private address fails. It uses no proxy.
- It follows at most 5 redirects. Each redirect is an HTTPS address that obeys the rules of
  `url`.
- A download fails when it gets less than 64 KiB in 60 seconds. It also fails when the server
  has too little free disk space.
- The agent keeps the file in a directory that the website user cannot write. It checks the
  hash of the complete file, then unpacks the file. It removes the file after the install, and
  when it removes the website.
- When a download fails, the panel shows only that the agent could not download the archive,
  and a short reason, for example the HTTP status of the server. It does not show the address
  of a redirect or the answer of the server.

The agent unpacks each archive as the Unix user of the website, in a unit with the limits of
the website:

- The agent opens `/app` as a root and writes only below it. It makes the directory `path`. It
  refuses the install when `path`, or a directory above it, is a link or is not a directory.
- It refuses the archive when a name is absolute, has a `..` part or is empty after `strip`.
- It refuses a symbolic link whose target is absolute or goes out of `/app`. It also refuses a
  symbolic link below a link to a directory.
- A hard link can point only to an earlier regular file of the same archive.
- It refuses a file or a link where a directory is, and a directory where a file or a link is.
- It refuses devices, FIFOs, sockets and a zip file with a password.
- It unpacks a zip file from a copy in the home directory of the website user. The unpack fails
  when the server has too little free disk space for the copy.
- It ignores the owners of the files. It keeps the permissions of a file or a directory, but
  at most `0755`, so it removes the setuid, setgid and sticky bits and the write permission of
  the group and of others. The owner can always read and write a file, and open a directory.
- All the archives give at most 4 GiB of files (`appUnpackedBytes`) and at most 200,000 files,
  directories and links (`appArchiveEntries`), and no more than the disk limit of the website.
  The website is new, so its disk limit is its free disk space. The agent counts them itself,
  also on a server with no disk quotas.

### The commands

The agent runs the commands of an app only in a container of the website. It never runs a
command of a manifest on the host. Each command:

- Runs with `sh -c` in `/app`, as the Unix user of the website.
- Has the isolation of each website: gVisor, a read-only root file system, no capabilities and
  the limits of the plan. Only `/app` and `/tmp` are writable. `HOME` is `/tmp`.
- Can connect to the internet and to the database servers of the customer.
- Gets the environment variables of the website and the variables of the next table.
- Has the same `PATH` and `CF_APP_DIR` (`/app`) as the start command.
- Has 20 minutes (`appCommandSeconds`). A cron job has 15 minutes, and a command of `backup` or
  `restore` has 10 minutes. An exit code that is not 0 is an error.

A build command runs in a build container of the image of the website, as the install command
of a Node.js website does. The build container has the hosts file of the website, so a build
command finds the database servers of the customer by their names, as the website does. A setup
command runs in the container of the website, as a cron job does. In `setup`, the app answers at
`http://127.0.0.1:8080` (`PORT`). The start command runs as the start command of each Node.js or
Python website. For `node` and `python`, the build and setup commands run through the start
script of the image (`/usr/local/bin/cf-app`), as the start command does.

The agent gives these variables to each command of `build` and `setup`:

| Variable | Value |
| --- | --- |
| `CF_APP_URL` | `https://` and the name of the website, for example `https://cloud.example.com`. |
| `CF_APP_DOMAIN` | The name of the website, for example `cloud.example.com`. |
| `CF_APP_DOMAINS` | All the names of the website, with one space between them, for example `cloud.example.com www.cloud.example.com`. The name of the website is first. A different name is in the list only when the customer verified it. |
| `CF_APP_SECRET` | 64 hexadecimal digits. The panel makes a new value for each install. |
| `CF_APP_SECRET_NAME` | For each name in `secrets`, in capital letters, for example `CF_APP_SECRET_JWT`: 64 hexadecimal digits. |
| `CF_APP_TITLE` | The title of the site (`appTitle`): 1 to 100 characters on one line. It has no control characters, no U+2028, no U+2029 and no bidirectional controls, and it does not start with `-`. |
| `CF_APP_LOCALE` | The language of the site (`appLocale`), for example `en_GB` or `de`. |
| `CF_APP_TIMEZONE` | The time zone of the site (`appTimezone`), for example `Europe/London` or `UTC`. |
| `CF_ADMIN_USER` | The user name of the first administrator (`appAdminUser`): 3 to 60 letters, digits, `.`, `_` and `-`. The first character is a letter or a digit. The name is not `admin` or `administrator`, in capital letters or not. |
| `CF_ADMIN_EMAIL` | The mail address of the first administrator, in lower case (`mailAddress`). |
| `CF_ADMIN_PASSWORD` | Only for `setup`. The password of the first administrator: 24 letters and digits, with a minimum of one capital letter, one small letter and one digit. |
| `CF_DB_ENGINE` | The database engine that the customer selected: `mariadb`, `postgresql`, `none` or the name of a database pack. |
| `CF_DB_HOST` | The host name of the database server, for example `mariadb.internal`. |
| `CF_DB_PORT` | The port of the database server, for example `3306`. |
| `CF_DB_NAME` | The name of the database: 2 to 63 lower-case letters, digits and `_`. |
| `CF_DB_USER` | The name of the database user, with the same rule as the database. |
| `CF_DB_PASSWORD` | The password of the database user: 16 to 64 letters and digits. |

The panel asks only for the values of `fields`. The variable of each other field is empty. With
the database engine `none`, each `CF_DB_` variable is empty, except `CF_DB_ENGINE`.
`CF_ADMIN_PASSWORD` is empty when `fields` has no `adminUser` and no `adminEmail`.

The agent writes the variables to a file of mode `0600` in the home directory of the website
user, outside `/app`, and gives the file to Podman with `--env-file`. Thus no secret is on a
command line of the host. The agent removes the file after the install.

Write the commands with these rules:

- When `fields` has `adminUser` or `adminEmail`, `setup` makes the administrator. Many apps make
  the first administrator on their first page. Without the setup, the first visitor could do
  that.
- Put each variable in double quotes, for example `"$CF_ADMIN_PASSWORD"`, because a title can
  have spaces and quotation marks. Give a value as an option with `=`, for example
  `--site-name="$CF_APP_TITLE"`, not as a word of its own.
- Install dependencies only from a lock file in a hashed archive: `npm ci`,
  `pnpm install --frozen-lockfile`, `composer install` with `composer.lock`, or
  `pip install --require-hashes`. The signature covers the hash of each archive, but not the
  files that a command downloads.
- Do not write a password in the output. In the end of the output that the panel shows (at most
  2000 bytes), the agent replaces the values of `CF_ADMIN_PASSWORD`, `CF_DB_PASSWORD` and each
  secret with `[hidden]`. The app can still write them in other places. When a program can read
  a password from the environment or from stdin, use that and not an argument.

The images of the panel have these programs for the commands:

| Runtime | Programs |
| --- | --- |
| All | `sh`, the programs of Debian coreutils, `tar`, `gzip`, `git` and an SSH client. |
| FrankenPHP and Apache + PHP-FPM | `php`, `composer`, `curl` and `unzip`. |
| Node.js | `node`, `npm` and `npx`. There is no `curl`: use `node -e` with `fetch`. |
| Python | `python`, `pip`, `gcc` and `pkg-config`. There is no `curl`: use `python -c` with `urllib`. |

The panel releases new images with security fixes. A pack can use only these programs, and
other programs that its own archives or its build give.

### Environment variables

A value of `environment` can have placeholders. Refer to [Placeholders](#placeholders). The
names obey the rule `appEnvName`. This is the rule `envName` of the website, and some more
names are not available, because the website keeps the variable and the customer cannot see its
value:

- `PHPRC`, `PHP_INI_SCAN_DIR`, `NODE_OPTIONS`, `NODE_PATH`, `NODE_TLS_REJECT_UNAUTHORIZED` and
  `NODE_EXTRA_CA_CERTS`.
- The names that start with `LD_`, `SSL_CERT_`, `GIT_`, `COMPOSER_` or `PYTHON`.
- The names that end with `_PROXY`, and the names that start with `npm_config_`, in capital
  letters or not.

A value obeys the rule `appEnvValue`: up to 1024 characters on one line, with at most 8
placeholders. After the panel replaces the placeholders, the value obeys `envValue`.

The website gets the variables of the app and the variables of the engine that the customer
selected. A variable of the engine replaces a variable of the app with the same name.

### Placeholders

| Placeholder | Value | Variable of the commands |
| --- | --- | --- |
| `{url}` | `https://` and the name of the website. | `CF_APP_URL` |
| `{domain}` | The name of the website. | `CF_APP_DOMAIN` |
| `{secret}` | The secret of the install. | `CF_APP_SECRET` |
| `{secret.NAME}` | The secret with a name of `secrets`, for example `{secret.jwt}`. | `CF_APP_SECRET_NAME` |
| `{locale}` | The language of the site. Only with `locale` in `fields`. | `CF_APP_LOCALE` |
| `{timezone}` | The time zone of the site. Only with `timezone` in `fields`. | `CF_APP_TIMEZONE` |
| `{database.engine}` | The database engine that the customer selected. | `CF_DB_ENGINE` |
| `{database.host}` | The host name of the database server. | `CF_DB_HOST` |
| `{database.port}` | The port of the database server. | `CF_DB_PORT` |
| `{database.name}` | The name of the database. | `CF_DB_NAME` |
| `{database.user}` | The name of the database user. | `CF_DB_USER` |
| `{database.password}` | The password of the database user. | `CF_DB_PASSWORD` |

The list is `appPlaceholders` in [`schema/input-rules.json`](../schema/input-rules.json). A
placeholder is each part of a value that matches `\{[a-z]+(\.[a-z]+)*\}`: lower-case ASCII
letters in braces, with one dot between two words. The panel and the agent refuse a value with
a different placeholder, for example `{database.pasword}`. Other text in braces stays as it is,
for example `{"level":"info"}`, `{URL}` and `{.url}`.

A database placeholder other than `{database.engine}` needs a database. It can be in the
environment of an engine that is not `none`. It can be in the environment of the app only when
no engine is `none`.

The password of the administrator has no placeholder. The website does not keep it.

### The website after the install

The website is a usual website of the customer. The panel keeps the app with the website: the
app pack and its version, the hash of the manifest, the version of the app, the database
engine, the secrets and the commands of `cron`, `backup` and `restore`:

- While the app pack is installed, the customer can change the runtime and its version only to
  a runtime and a version of `runtimes`. After a change, the agent runs the commands of `build`
  again. Thus a build command must be correct when it runs on the files of the installed app.
  This release does not run the commands of `build` again yet.
- When the primary domain or the password of the database user changes, the panel replaces the
  placeholders `{url}`, `{domain}` and `{database.*}` again. The secrets stay the same. An app
  that keeps the domain in its own files does not get the change. This release does not replace
  the placeholders again yet.
- The panel does not make a staging copy of an app website.
- The panel does not update the app. Use the updater of the app. A new version of the app pack
  is for the next installs only.
- The website keeps its app when the administrator removes the app pack.

#### Backups

The backup of an app website has the files and the database. Before each backup of the files,
the agent runs the commands of `backup`. After each restore of the files, it runs the commands
of `restore`, then starts the website again. Use them for data that the app changes while it
runs, for example an SQLite database:

- In `backup`, write a copy of the data that does not change during the backup, for example
  with `VACUUM INTO` of SQLite.
- In `restore`, put the copy back in its place.

When a command of `backup` fails, the backup fails. When a command of `restore` fails, the
restore stops after the files, and the panel shows the error.

This release keeps the commands of `backup` and `restore` with the website, but does not run
them yet. Refer to [status.md](status.md).

## Make and sign a pack

The publisher signs the exact bytes of `pack.json`, and each image, with one ECDSA P-256 key.
Use cosign 2 (the release pipeline of Cloudfactory uses 2.5.2). An app pack has no images, so
do only steps 1, 5 and 6. The signature of the manifest covers the hash of each archive, so it
covers the files of the app.

1. Make a key pair one time:

   ```sh
   cosign generate-key-pair          # makes cosign.key and cosign.pub
   ```

2. Build each image and push it to your registry:

   ```sh
   podman build --build-arg GO_VERSION=1.27 -t ghcr.io/example/cf-golang:1.27 plugins/packs/golang
   podman push --digestfile digest ghcr.io/example/cf-golang:1.27
   ```

3. Sign each image by its digest:

   ```sh
   cosign sign --yes --key cosign.key ghcr.io/example/cf-golang@$(cat digest)
   ```

   Podman on each server reads this signature next to the image.

4. Write the digest of each image in `pack.json`.
5. Sign the manifest:

   ```sh
   cosign sign-blob --yes --key cosign.key --tlog-upload=false --output-signature pack.json.sig pack.json
   ```

6. Do not change `pack.json` after you sign it. A change of one byte makes the signature
   incorrect. This includes a new line at the end of the file.

The signature of the manifest covers the digests. Thus the manifest selects the images, and
the signature of each image proves that the publisher made it.

To sign the manifest with OpenSSL in place of cosign, use a key that OpenSSL made. The images
then need a signature from the same key, so import the key into cosign
(`cosign import-key-pair --key pack.key`):

```sh
openssl ecparam -name prime256v1 -genkey -noout -out pack.key    # one time
openssl ec -in pack.key -pubout -out pack.pub                     # one time
openssl dgst -sha256 -sign pack.key pack.json | base64 -w0 > pack.json.sig
```

## The packs of Cloudfactory

Cloudfactory publishes two packs with each release. They add older versions of PHP, for
example for websites that come from cPanel:

| Pack | Adds | End of support |
| --- | --- | --- |
| `php-legacy-frankenphp` | PHP 8.3 and 8.2 for FrankenPHP | PHP 8.3: 2027-12-31. PHP 8.2: 2026-12-31. |
| `php-legacy-apache` | PHP 8.3 and 8.2 for Apache + PHP-FPM | PHP 8.3: 2027-12-31. PHP 8.2: 2026-12-31. |

The release key of Cloudfactory signs the manifests and the images, so the packs need no
trusted key. Each release has the files `SLUG.pack.json` and `SLUG.pack.json.sig`. To install
a pack:

1. Download the two files of the pack from the release of your version of Cloudfactory.
2. Install the pack. Refer to [Install a pack](#install-a-pack).

![The review of the pack of older PHP versions for FrankenPHP: the release key signed it, and it adds PHP 8.3 and 8.2](screenshots/packs/6-php-pack-review.png)

The **Packs** page shows the PHP runtime of the pack and its versions:

![The pack of older PHP versions for Apache + PHP-FPM on the Packs page, with its state on each web server and its images](screenshots/packs/5-php-pack.png)

Customers select a version of the pack in the versions of the PHP runtime:

![The New website form with Apache + PHP-FPM and PHP 8.2 from the pack](screenshots/packs/8-new-website-php82.png)

Each release has new images for the packs, with the security fixes of PHP and Debian. The
panel does not install them itself. After you update Cloudfactory, install the new version of
each pack from the new release. Refer to [Install a new version](#install-a-new-version).

The panel shows the end of support of each version. Move each website to PHP 8.4 or later
before that date. Refer to [plugins/packs](../plugins/packs/README.md).

### The app packs of Cloudfactory

The directory `plugins/packs` also has app packs of Cloudfactory. Each one adds an app that
the panel installs in a new website. Refer to [apps.md](apps.md).

| Pack | App | Runtimes | Database engines |
| --- | --- | --- | --- |
| [`joomla`](../plugins/packs/joomla/README.md) | Joomla 6.2.2, a content management system | FrankenPHP and Apache + PHP-FPM, with PHP 8.4 and 8.5 | MariaDB and PostgreSQL |
| [`nextcloud`](../plugins/packs/nextcloud/README.md) | Nextcloud 35.0.3, a server to keep, synchronise and share files | Apache + PHP-FPM, with PHP 8.4 and 8.5 | MariaDB and PostgreSQL |
| [`uptime-kuma`](../plugins/packs/uptime-kuma/README.md) | Uptime Kuma 2.5.13, a tool that monitors websites and services | Node.js 24, 22 and 26 | No database (SQLite) and MariaDB |

The release does not publish the app packs yet. To install an app pack:

1. Sign its `pack.json` with your key, with no change. Refer to
   [Make and sign a pack](#make-and-sign-a-pack).
2. Add your public key on **Packs > Trusted keys**.
3. Install the pack. Refer to [Install a pack](#install-a-pack).

An app pack has its own version. A new version of the app pack can have a new version of the
app. It is for the next installs only: the panel does not update an installed app.

## Publish a pack

Give these files to the administrators:

- `pack.json`
- `pack.json.sig`
- `cosign.pub`

Give the SHA-256 fingerprint of `cosign.pub` through a different channel, for example on your
website. The administrator compares it with the fingerprint that the panel shows.

For a new version, change `version` and the images, then sign the manifest again. Keep the
same `slug` and the same key.

## Install a pack

Only an administrator can install a pack. The install, a new version and the developer mode
need the password of the administrator, and the TOTP code when TOTP is on.

1. Add the public key of the publisher. Go to **Packs > Trusted keys > Add key**, or use
   `cf packs keys add --name NAME --file cosign.pub`. Plugins and packs use the same list of
   trusted keys. A pack that the Cloudfactory release key signed needs no trusted key.
2. Compare the fingerprint in the panel with the fingerprint from the publisher.
3. Go to **Packs** and select **Install pack**.
4. Select `pack.json` and `pack.json.sig`, or paste their text.
5. Select **Check the manifest**. The panel shows the key that signed the pack, the runtime,
   the images and what the pack can do. For an app pack, it shows each address with its hash,
   each command of `build`, `start`, `setup`, `cron`, `backup` and `restore`, and the
   environment variables with their values. Nothing changes yet.
6. Type your password, and your TOTP code when TOTP is on.
7. Select **Install pack**.

![The review of a pack before the install: the key that signed it, the runtime, the images and what the pack can do](screenshots/packs/2-install-review.png)

With the CLI:

```sh
cf packs preview --manifest pack.json      # changes nothing
cf packs install --manifest pack.json      # reads pack.json.sig when it is there
```

The API requests are `POST /api/v1/packs/preview` and `POST /api/v1/packs`. A token needs the
scope `packs:write`. A plugin cannot get the scopes `packs:read` and `packs:write`.

## What the panel and the servers do

When the administrator installs a pack:

1. The panel checks the manifest with the rules of this document. It checks the signature
   with the trusted keys and the release key. For a manifest with `cf-pack/3`, the agent of
   each web server must have the release of the panel. An agent of an earlier release refuses
   the contract, and then it refuses all the packs of the job. Update the agents first.
2. The panel keeps the exact bytes of the manifest and the signature.
3. For a runtime pack, the panel adds one runtime image for each version of the pack. For
   `cf-runtime/1`, the family of each image is the slug of the pack. For `cf-php/1`, the
   family is the PHP runtime of the pack, for example `apache-php-fpm`. For a database pack,
   the panel adds no image. It gives the pack a block of host ports, and the engine becomes
   available for new database servers. For an app pack, the panel adds no image.
4. The panel sends all packs to each web server in the job **Send the packs**.

On each web server, the agent:

1. Checks each manifest and each signature again. The root helper also checks them before
   it writes a file.
2. Writes each pack to `/etc/cloudfactory/packs/SLUG/`: `pack.json`, `pack.json.sig` and
   `publisher.pub`.
3. Adds one rule to `/etc/containers/policy.json` for each image repository of a signed
   pack. With the rule, Podman pulls an image of the repository only with a signature of the
   key of the pack.
4. Writes `/etc/containers/registries.d/cloudfactory-packs.yaml`, so that Podman finds the
   signatures next to the images.
5. Removes the packs that are not in the job. It refuses to remove a pack whose runtime or
   image a website of the server uses. It also refuses to remove a database pack, or a version
   of it, that a database server of the server uses.
6. Loads the runtimes and the database engines, and reports the packs, the runtimes and the
   engines to the panel. The kind of a pack selects what it adds: only a runtime pack with
   `cf-runtime/1` adds a runtime, and only a database pack adds an engine. An app pack adds no
   runtime and no engine.

The agent never makes a rule of the installer weaker. When a rule of the installer already
covers a repository, the agent adds no rule for it. The image then needs the signature that
the installer asks for.

The **Packs** page shows the state of each pack on each web server:

| State | Meaning |
| --- | --- |
| Loaded | The server reports the version of the pack. |
| Waiting | The panel sent the pack, or will send it. |
| Not loaded | The job failed more than one time. The panel tries again. |

The panel compares the packs in each report of an agent with its own packs. When they are
different, the panel sends the packs again. After each failure, it waits longer: 1, 2, 4, 8,
16, 32 and then 60 minutes. A new web server gets the packs after its first report. To send
the packs at once, select **Send to the servers again**, or use `cf packs sync`.

The panel makes a database server of a pack engine only on a server that reports the
engine. Each database server keeps the version that it got. The agent takes the image of that
version from the pack that it checked, not from the panel.

![The MySQL database pack on the Packs page, with its engine, its block of host ports and its state on each web server](screenshots/packs/9-database-pack.png)

Administrators see the engine on the **Databases** page. A database server of a pack engine
shows its version and its network name:

![The database servers on the Databases page, with the MySQL 8.4 database server mysql-1](screenshots/packs/10-database-servers.png)

The **New database server** form shows the engines of the packs next to the built-in engines,
with one choice for each version:

![The New database server form with MySQL from a pack and its versions](screenshots/packs/11-new-mysql-server.png)

The panel puts a website of the runtime only on a server that reports the runtime. It puts a
website with an image of a `cf-php/1` pack only on a server that reports the pack. It installs
an app only on a server that reports the same version of the app pack and the agent feature
`apps`. The agent refuses the install when the hash of its manifest is different. When no
server has it, the panel refuses the website and tells the user why. The panel also refuses to
change the runtime of a website to an image that its server does not have yet.

Customers see the runtime on the **Apps** page and on the **New website** page, with one
choice for each version:

![The New website form with the Go runtime, its versions and its usual commands](screenshots/packs/4-new-go-website.png)

Customers see the apps of the app packs on the **Apps** page, and install an app on the **New
website** page. Refer to [apps.md](apps.md).

## Install a new version

1. On the **Packs** page, open the menu of the pack.
2. Select **Install a new version**.
3. Select the new `pack.json` and `pack.json.sig`, then follow the steps of the install.

With the CLI: `cf packs upgrade golang --manifest pack.json`.

The slug must be the same, and the version must be different. Then:

- A new version of the runtime becomes a new image. Customers can then select it.
- A new digest for an image that no website uses replaces the old digest at once.
- A new digest for an image that websites use waits for a rollout. Start it on the **Images
  and updates** page, or with `cf rollouts start IMAGE_ID`.
- The panel refuses a manifest that removes a version that websites use. Move the websites
  to a different version first.
- The new version must have the same runtime contract. For `cf-php/1`, it must also have the
  same `family`.
- A database pack stays a database pack. The panel refuses a manifest that removes a version
  that a database server uses. The database server keeps its block of ports.
- An app pack stays an app pack. The new version is for the next installs. It does not change
  the websites that have the app. The panel refuses a new version while an install of the app
  runs.

The panel does not check the registry for new tags of the images of a pack. The pack gives
the versions and the digests.

## Remove a pack

On the **Packs** page, open the menu of the pack and select **Remove pack**. With the CLI:
`cf packs remove golang`.

The panel refuses to remove a pack that websites use. Move or remove the websites first. The
panel also refuses to remove a database pack while it has database servers. Remove the
database servers first. The panel then removes the images of the pack, and each web server
removes the pack and its rules in the image policy. The panel refuses to remove an app pack
while an install of it runs. The websites that have an app keep it when you remove its app
pack.

The panel also refuses to remove a trusted key that signed an installed pack, because each web
server checks the images of the pack with that key.

## The developer mode for packs

The developer mode accepts a pack with no signature. Use it only to test your own pack on a
panel that is not in production. To turn it on, go to **Packs > Developer mode**, or use
`cf packs developer-mode on`. It needs your password.

A pack with no signature gets no rule in the image policy. Its images must pass the policy of
the installer, for example from a registry that you gave with `--allow-unsigned`. The
developer mode for plugins is a different setting.

## Test cases

[`schema/pack-vectors.json`](../schema/pack-vectors.json) has valid and invalid changes to the
example manifest. The tests of the agent (`agent/internal/packs`) and of the panel
(`api/tests/Feature/PackTest.php`) run each case. The two must accept each valid case and refuse
each invalid case.

A publisher can run the cases against a tool of their own. Each case changes
`plugins/packs/golang/pack.json`. A case of a database pack or of an app pack sets `contract`,
`kind`, `slug` and the object of its kind, and removes `runtime` (and `images` for an app):

- `set` gives a value to a path, for example `images.0.ref`. In a value, `{}` is an empty
  object and `[]` is an empty list. To change a list, set the whole list.
- `delete` removes a key of an object. It does not remove an item of a list.
- `raw` replaces the whole manifest.

When you change a rule of the contract, add a valid case and an invalid case.

## Limits

- `cf-pack/1` has only the kind `runtime`, and `cf-runtime/1` has only the type `app`.
- An app of `cf-app/1` uses a built-in runtime: FrankenPHP, Apache + PHP-FPM, Node.js or
  Python. It cannot use a runtime of a pack or an image of its own. It has one database or
  none, and no Valkey. It cannot ask for a minimum version of an engine. These need a later
  app contract.
- The panel installs an app one time, in a new website. It does not update the app: use the
  updater of the app. An app cannot change the PHP settings or the limits of the website.
- A `cf-php/1` pack adds versions of PHP to FrankenPHP or to Apache + PHP-FPM only. It cannot
  add an extension that the largest plan does not have.
- A website with an image of a `cf-php/1` pack cannot use the ionCube loader (the extension
  `ioncube`), because the panel cannot know if the image has the loader.
- A database server of a pack engine cannot move to a different server, and it has no
  Adminer and no access from anywhere. It cannot change its version: make a new database
  server with the new version, then move the data.
- `cf-database/1` is for engines with databases and users, as SQL engines have. An engine
  with numbered databases, as Valkey has, needs a later contract.
- A panel can have up to 50 packs. A pack can have up to 10 images.
- A pack cannot add a page, a setting or a program to the panel or to the agent. To add such
  a feature, use a [plugin](plugins.md).
