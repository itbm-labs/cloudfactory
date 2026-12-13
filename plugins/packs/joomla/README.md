# Joomla (app pack)

This directory has the app [pack](../../../docs/packs.md) of Joomla, a content management
system. The panel installs Joomla in a new website and makes the first administrator. The pack
uses the contracts `cf-pack/3` and `cf-app/1`. Refer to
[The app contract cf-app/1](../../../docs/packs.md#the-app-contract-cf-app1).

| File | Purpose |
| --- | --- |
| `pack.json` | The manifest. The tests of the agent and of the panel read this file. |

## What the customer gets

| Item | Value |
| --- | --- |
| App | Joomla 6.2.2, the full package from `downloads.joomla.org`. |
| Runtimes | FrankenPHP or Apache + PHP-FPM, with PHP 8.4 or 8.5. The default is FrankenPHP with PHP 8.4. |
| Database engines | MariaDB or PostgreSQL. The default is MariaDB. |
| Values that the customer types | The title of the site, the user name and the mail address of the first administrator. |
| Plan | At least 256 MiB of memory, 1024 MiB of disk space, and the PHP extensions `gd`, `intl`, `mysqli`, `pdo_pgsql` and `zip`. |
| Administration | `/administrator/`. The panel shows the password of the first administrator one time. |
| Cron job | `php cli/joomla.php scheduler:run --all` each 15 minutes. It runs the scheduled tasks of Joomla. |

## The install

1. The panel makes the website with the document root `public`, and a database.
2. The agent downloads the full package of Joomla and checks its SHA-256 hash. It unpacks the
   package in `/app`.
3. The setup command runs the command-line installer of Joomla
   (`php installation/joomla.php install`). The installer:
   - Writes the tables to the database, with a random prefix.
   - Makes the first administrator, with the values of the customer and the password of the
     panel.
   - Writes `configuration.php` in `/app`.
   - Removes the directory `installation`.
   - Makes the public directory `/app/public` (`--public-folder=public`). It has only the
     entry files (`index.php`, `administrator/index.php` and `api/index.php`), `defines.php`
     and copies of `robots.txt` and `htaccess.txt`. It also has relative symbolic links to
     `media`, `images`, `files` and `administrator/components/com_joomlaupdate/extract.php`.
     The updater of Joomla uses `extract.php`. Thus the web server does not serve the other
     files of Joomla.
4. The agent checks that the home page contains the text
   `Joomla! - Open Source Content Management`. Joomla writes this text in the `generator`
   meta tag.

The installer of Joomla does not read the passwords from the environment. Thus the setup
command writes these lines to the standard input of the installer, in the sequence of its
questions:

1. The title of the site.
2. The password of the administrator.
3. The password of the database user.
4. An empty line. Thus the installer keeps the random prefix of the tables.

No password is an argument of the installer. The title is also not an argument, because the
installer reads an argument that contains `db-pass=` or `admin-password=` as that option, and
then stops. A new version of Joomla can change the questions. Thus test the install again
with each new version.

The command-line installer installs Joomla in English (`en-GB`). To add a different language,
use **System > Install > Languages** in the administration of Joomla.

## After the install

The panel does not update Joomla. Use the updater of Joomla: **System > Update > Joomla**.

Joomla cannot send email after the install. Its mailer is **PHP Mail**, and the images of the
panel have no `sendmail` program. To send email through an SMTP server:

1. Open **System > Setup > Global Configuration**, tab **Server**.
2. Set **Mailer** to **SMTP**.
3. Type the values of your SMTP server. Use the port 587 or 465, because by default a website
   cannot connect to port 25 of other servers.
4. Select **Save**.
5. Select **Send Test Mail**.

Joomla does not send a password reset to a Super User. To set a new password for the first
administrator:

1. Open the terminal of the website (tab **Commands**, part **Terminal**).
2. Run this command, with the user name of the administrator in place of `NAME`:

   ```sh
   php cli/joomla.php user:reset-password --username=NAME
   ```

3. Type the new password when the command asks for it.

To use addresses with no `index.php`, turn on **Use URL Rewriting** in the global
configuration of Joomla:

- FrankenPHP sends each address that is not a file to `index.php`. It needs no other change.
- For Apache + PHP-FPM, rename `public/htaccess.txt` to `public/.htaccess` first.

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

## A new version of Joomla

1. Download the full package (`.tar.gz`) of the new version from `downloads.joomla.org`.
2. Compare its SHA-256 hash with the hash that Joomla publishes in the announcement of the
   release.
3. Write the new address, the hash and the version of the app in `pack.json`. Increase the
   version of the pack.
4. Install the new version of the pack. It is for the next installs only.

Do the tests of the agent and of the panel again:

```sh
cd agent && go test ./internal/packs/...
cd api && php artisan test --filter=AppPacksOfCloudfactoryTest
```
