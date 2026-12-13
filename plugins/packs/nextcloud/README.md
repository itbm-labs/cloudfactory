# Nextcloud (app pack)

This directory has the app [pack](../../../docs/packs.md) of Nextcloud Server, a server to keep,
synchronise and share files. The panel installs Nextcloud in a new website and makes the first
administrator. The pack uses the contracts `cf-pack/3` and `cf-app/1`. Refer to
[The app contract cf-app/1](../../../docs/packs.md#the-app-contract-cf-app1).

| File | Purpose |
| --- | --- |
| `pack.json` | The manifest. The tests of the agent and of the panel read this file. |

## What the customer gets

| Item | Value |
| --- | --- |
| App | Nextcloud 35.0.3, the server package (`.tar.bz2`) from `download.nextcloud.com`. |
| Runtimes | Apache + PHP-FPM, with PHP 8.4 or 8.5. The default is PHP 8.4. |
| Database engines | MariaDB or PostgreSQL. The default is MariaDB. |
| Values that the customer types | The title of the site, the user name and the mail address of the first administrator. |
| Plan | At least 1024 MiB of memory, 4096 MiB of disk space, and the PHP extensions `gd`, `intl`, `pdo_mysql`, `pdo_pgsql` and `zip`. |
| Administration | `/`. Nextcloud shows its login page. The panel shows the password of the first administrator one time. |
| Cron job | `php -f public/cron.php` each 5 minutes. It runs the background jobs of Nextcloud. |

The pack does not offer **No database**. Nextcloud uses SQLite only for tests, not for
production.

## The files of the website

| Directory | Contents |
| --- | --- |
| `/app/public` | The code of Nextcloud. This is the document root. The configuration is in `public/config/config.php`. |
| `/app/data` | The data directory: the files of the users, the data of the apps and the log file `nextcloud.log`. The web server does not serve this directory. |

## The install

1. The panel makes the website with the document root `public`, and a database.
2. The agent downloads the server package of Nextcloud and checks its SHA-256 hash. It unpacks
   the package in `/app/public`. `"strip": "1"` removes the directory `nextcloud/` from the
   names.
3. The setup commands run the command-line tool of Nextcloud (`php public/occ`):
   1. `maintenance:install` installs Nextcloud. It writes the tables to the database, with the
      prefix `oc_`. It makes the first administrator, with the values of the customer and the
      password of the panel. It writes `config/config.php` with the data directory `/app/data`.
      It removes the file `config/CAN_INSTALL`, so the web installer cannot start again.
   2. The command removes the directory `public/data`. The installer makes this directory to
      test the web server, but Nextcloud does not use it.
   3. Each name of the website goes into `trusted_domains`. Nextcloud refuses a request for a
      different name.
   4. `overwrite.cli.url` gets the address of the website, and `overwriteprotocol` gets
      `https`. Thus the links in the mails and in the background jobs are correct.
      `trusted_proxies` gets the address of the edge proxy, `169.254.77.1`. Thus the overview
      shows no error about the headers of the reverse proxy.
   5. `maintenance_window_start` gets `1`. Nextcloud runs the long background jobs from 01:00
      to 05:00 UTC.
   6. `htaccess.RewriteBase` gets `/`, and `maintenance:update:htaccess` writes the rewrite
      rules to `public/.htaccess`. Only Apache uses this file.
   7. `background:cron` sets the background jobs to the mode **Cron**.
   8. `db:add-missing-indices` and `maintenance:repair --include-expensive` complete the
      database. Thus the overview of a new installation shows no warning about them.
   9. `theming:config` gives the title to the name of the site. This command has no option
      for the value. Thus the command gives the title after `--`, so that Nextcloud cannot
      read the title as an option.
4. The agent checks that `/status.php` contains the text
   `"installed":true,"maintenance":false,"needsDbUpgrade":false`. Nextcloud gives this text
   only when it is installed, not in maintenance mode, and not waiting for an upgrade. For a
   name that is not in `trusted_domains`, it gives the status 400.

The installer reads the password of the database user and the password of the administrator
from stdin. Thus the passwords are not on a command line.

Nextcloud refuses the user names `files_external`, `nextcloud.log`, `owncloud.log`,
`updater.log` and `audit.log`. With one of these names, the install fails.

## The runtime

The pack uses Apache + PHP-FPM, the web server that Nextcloud supports. Apache reads the file
`public/.htaccess` of Nextcloud, and PHP-FPM reads the file `public/.user.ini`:

- `/.well-known/carddav` and `/.well-known/caldav` go to `/remote.php/dav/`. Thus the calendar
  and contact apps find the server from the domain only.
- The web server refuses the directories `config`, `lib`, `3rdparty` and `templates`, and the
  file `occ`.
- The addresses have no `index.php`, for example `/apps/files/`.

The pack does not offer FrankenPHP. FrankenPHP does not read `.htaccess` and `.user.ini`, and
Nextcloud does not support it. Do not turn on the worker mode.

## After the install

1. Set the PHP limits. Nextcloud needs 512 MB of memory, and PHP gives 128 MB. With less
   memory, the overview of the administration shows an error and the updater can fail. On the
   **Runtime** tab, in the card **php.ini**, add these lines:

   ```ini
   memory_limit = 512M
   upload_max_filesize = 16G
   post_max_size = 16G
   max_input_time = 3600
   max_execution_time = 3600
   ```

2. Turn on the PHP extensions `exif` and `imagick` on the **Runtime** tab, if the plan has
   them. Nextcloud uses `exif` to turn photos, and `imagick` to make the icons of the theme.
3. Set the mail server in **Administration settings > Basic settings**.

The website has no memory cache (APCu or Redis), and Nextcloud keeps the file locks in the
database. This is correct for a small installation. The overview shows a note about it.

The overview also shows these items. You cannot change them in the panel. Ignore them:

- A warning about the header `Strict-Transport-Security`. The edge proxy does not send this
  header for websites.
- A warning about `opcache.interned_strings_buffer`. PHP keeps 8 MB of the OPcache for
  strings, and Nextcloud fills these 8 MB. The card **php.ini** does not have this setting.
- A note about the PHP modules `apcu`, `gmp` and `sysvsem`. The images do not have them.
- With MariaDB, the warning **Database configuration: 1 database check is failing**. The check
  wants an `innodb_log_file_size` of 128 MB or more. The MariaDB server has 96 MB.

Until the first cron job, the overview shows an error about the last background job. The cron
job runs each 5 minutes.

Each `occ` command shows a note about PCNTL. The images do not have this extension. Ignore the
note. Until `memory_limit` is 512M, each `occ` command also shows a note about the memory limit.

After the first cron job, the log of Nextcloud can show the warning
`Preview migration skipped` 16 times. This is not an error: a new installation has no
previews.

To add a domain to the website, also add it to `trusted_domains`. In the terminal of the
website (tab **Commands**, part **Terminal**), use the next free number, for example:

```sh
php public/occ config:system:set trusted_domains 2 --value=files.example.com
```

When the primary domain changes, also set `overwrite.cli.url` to the new address.

The panel does not update Nextcloud. Use the updater of Nextcloud: **Administration settings >
Overview**. For a large installation, use the updater in the terminal:

```sh
php public/updater/updater.phar
```

The updater keeps a copy of the old version in `/app/data`. Make sure that the website has
2 GiB of free disk space before an update.

## Backups

The pack has the restore command `php public/occ maintenance:data-fingerprint`. After a
restore, it tells the sync clients of Nextcloud that the server has older files. Thus the
clients do not remove the newer files on the computers of the users. They keep them as
conflict files. This release of the panel keeps the command, but does not run it yet.
Refer to [Backups](../../../docs/packs.md#backups).

## Install the pack

The release of Cloudfactory does not publish the app packs yet. Thus sign the manifest with
your key:

1. Sign `pack.json` with no change:

   ```sh
   cosign sign-blob --yes --key cosign.key --tlog-upload=false --output-signature pack.json.sig pack.json
   ```

2. In the panel, add `cosign.pub` on **Packs > Trusted keys**.
3. Select **Install pack**, then select `pack.json` and `pack.json.sig`.
4. Give the plans websites with an app. Refer to
   [The plan limit](../../../docs/apps.md#the-plan-limit).

## A new version of Nextcloud

1. From `https://download.nextcloud.com/server/releases/`, download the server package
   `nextcloud-VERSION.tar.bz2` of the new version, and its files `.sha256` and `.asc`.
2. Compare the SHA-256 hash of the package with the hash in the file `.sha256`.
3. Check the signature in the file `.asc` with the key of Nextcloud
   (`https://nextcloud.com/nextcloud.asc`). The fingerprint of the key is
   `2880 6A87 8AE4 23A2 8372 792E D758 99B9 A724 937A`.
4. Read `lib/versioncheck.php` in the package. Make sure that the new version supports PHP 8.4
   and 8.5.
5. Read `apps/settings/lib/SetupChecks/SupportedDatabase.php` in the package. Make sure that
   the new version supports the MariaDB and PostgreSQL versions of the panel
   (`images/mariadb` and `images/postgresql`).
6. Write the new address, the hash and the version of the app in `pack.json`. Increase the
   version of the pack.
7. Install the new version of the pack. It is for the next installs only.

Do the tests of the agent and of the panel again:

```sh
cd agent && go test ./internal/packs/...
cd api && php artisan test --filter=AppPacksOfCloudfactoryTest
```
