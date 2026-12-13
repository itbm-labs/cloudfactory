# Uptime Kuma (app pack)

This directory has the app [pack](../../../docs/packs.md) of Uptime Kuma, a monitoring tool for
websites and services. The panel installs Uptime Kuma in a new website and makes the first
administrator. The pack uses the contracts `cf-pack/3` and `cf-app/1`. Refer to
[The app contract cf-app/1](../../../docs/packs.md#the-app-contract-cf-app1).

| File | Purpose |
| --- | --- |
| `pack.json` | The manifest. The tests of the agent and of the panel read this file. |

## What the customer gets

| Item | Value |
| --- | --- |
| App | Uptime Kuma 2.5.13: the source archive of the tag `2.5.13` and the built web interface (`dist.tar.gz`) of the release, both from GitHub. |
| Runtimes | Node.js 24, 22 or 26. The default is Node.js 24. |
| Database engines | No database (SQLite in `/app/data`) or MariaDB. The default is no database. |
| Values that the customer types | The user name of the first administrator and the time zone of the server. |
| Plan | At least 1024 MiB of memory and 2048 MiB of disk space. |
| Administration | `/dashboard`. The panel shows the password of the first administrator one time. |
| Cron job | None. Uptime Kuma runs its checks itself. |

With a small number of monitors, Uptime Kuma uses approximately 200 MiB of memory. The build
needs more: it installs the dependencies and compiles SQLite. Thus the pack asks for 1024 MiB.

## The install

1. The panel makes the website with the variables of the selected engine:
   - With no database, `UPTIME_KUMA_DB_TYPE` is `sqlite`.
   - With MariaDB, the `UPTIME_KUMA_DB_` variables give the type, the host, the port, the
     name, the user and the password of the database.

   Thus Uptime Kuma does not show its page to select a database.
2. The agent downloads the source archive and `dist.tar.gz`, and checks their SHA-256 hashes.
   It unpacks the source archive in `/app`, and `dist.tar.gz` in `/app/dist`.
3. The first build command installs the dependencies from `package-lock.json`
   (`npm ci --omit=dev --ignore-scripts`). Each package has a hash in the lock file.
4. The second build command runs only the install script of the SQLite module
   (`npm rebuild @louislam/sqlite3`). The install scripts of the other packages do not run.
   Uptime Kuma operates without them. The command compiles the SQLite module from its source in
   the package. It does not download a compiled module. It uses the Node.js headers of the image
   (`/usr/local/include/node`). When the image has no headers, `node-gyp` downloads them from
   `nodejs.org`. To compile, `node-gyp` uses `python3`, `make` and `g++` of the Node.js image
   of the panel. The image has these programs for `node-gyp`, but the table of programs in the
   app contract does not list them. Refer to
   [The commands](../../../docs/packs.md#the-commands).
5. The agent starts Uptime Kuma (`node server/server.js`). Uptime Kuma listens on port 8080.
   It keeps its files in `/app/data` (`DATA_DIR`). With no database, it makes its tables in
   `/app/data/kuma.db`. With MariaDB, it makes its tables in the MariaDB database.
6. The setup command connects to Uptime Kuma at `http://127.0.0.1:8080` with Socket.IO. It:
   - Makes the first administrator with the user name of the customer and the password of
     the panel. It reads the password from the environment.
   - Logs in as the administrator. When the login fails, the install fails.
   - Sets the primary base URL to the address of the website. The notifications use it.
   - Turns on **Trust Proxy**, because the edge proxy is in front of the website. Thus Uptime
     Kuma records the address of the visitor, not the address of the edge proxy.
   - Sets the time zone of the server. It also records that the time zone is set. Thus the
     first login in a browser does not replace it with the time zone of the browser. When
     Uptime Kuma does not know the time zone, the command writes a warning. The panel does not
     show the warning. The command does not record that the time zone is set. Thus Uptime Kuma
     uses the time zone `UTC` until the first login in a browser. That login replaces `UTC` with
     the time zone of the browser.
7. The agent checks that `/api/entry-page` contains the text `"type":"entryPage"`. Only the
   main server of Uptime Kuma gives this answer.

Until the setup ends, the edge proxy shows the maintenance page. Thus no visitor can make the
first administrator.

## After the install

The panel does not update Uptime Kuma, and Uptime Kuma has no updater. The update procedure of
Uptime Kuma for an install with no Docker uses Git. The agent installs Uptime Kuma from an
archive, so `/app` has no Git repository, and that procedure does not operate. This pack has no
tested update procedure yet.

Some monitor types do not operate in the container of the website:

- **Ping**: the image has no `ping` program, and the container cannot send ICMP packets. Use
  **TCP Port** or **HTTP(s)** monitors.
- **HTTP(s) - Browser Engine**: the image has no Chromium.
- **Docker Container** with a local socket: the website has no Docker socket. A Docker host
  over TCP operates.
- **SIP Options Ping**: the image has no `sipsak`.
- **System Service**: the container has no `systemctl`.
- **Tailscale Ping**: the image has no `tailscale`.
- **Apprise** notifications: the image has no Apprise.

To change the time zone, use **Settings > General** in Uptime Kuma. To change the address in
the notifications, change **Primary Base URL** on the same page.

## Backups

With no database, Uptime Kuma keeps its database in `/app/data/kuma.db`, and its other files,
for example uploaded images, in `/app/data`. The pack has a backup command and a restore
command for the database:

- Before a backup of the files, the backup command writes a copy of the database to
  `/app/data/kuma-backup.db`. The copy stays after the backup, and it uses as much disk space as
  the database.
- After a restore of the files, the restore command puts the copy back in `/app/data/kuma.db`.

The commands use the data directory in the variable `DATA_DIR`. With MariaDB, the backup of the
database has the data, and the two commands do nothing.

This release of Cloudfactory keeps the backup command and the restore command, but does not run
them yet. Refer to [Backups](../../../docs/packs.md#backups). Until it does, a backup of the
files can have a copy of `kuma.db` that changed during the backup. Thus run the commands of the
next steps in the terminal of the website (tab **Commands**, part **Terminal**). Do not copy
them from `pack.json`: there they have JSON escapes (`\"`), and in a shell that text makes no
copy and gives no error.

1. Before you make a backup, run the backup command:

   ```sh
   d="${DATA_DIR:-/app/data/}"; d="${d%/}/"; test ! -f "${d}kuma.db" || { rm -f "${d}kuma-backup.db" && node -e 'const[a,b]=process.argv.slice(1);const d=new (require("@louislam/sqlite3").Database)(a);d.configure("busyTimeout",60000);d.run("VACUUM INTO ?",b,e=>{if(e){console.error(e.message);process.exit(1)}d.close()})' "${d}kuma.db" "${d}kuma-backup.db"; }
   ```

2. Run the restore command only after a restore of a backup that you made immediately after
   step 1. A different backup, for example a nightly backup, can have an older copy in
   `kuma-backup.db`, from an earlier backup command. Run the restore command:

   ```sh
   d="${DATA_DIR:-/app/data/}"; d="${d%/}/"; test ! -f "${d}kuma-backup.db" || { rm -f "${d}kuma.db-wal" "${d}kuma.db-shm" && mv "${d}kuma-backup.db" "${d}kuma.db"; }
   ```

3. Restart the website (**Restart**). Until the restart, Uptime Kuma uses the database that it
   had before the restore command.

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

## A new version of Uptime Kuma

1. Find the new release on the releases page of Uptime Kuma. Use a release of the same major
   version that is not a pre-release.
2. Download `dist.tar.gz` of the release, and calculate its SHA-256 hash.
3. Download the source archive of the tag:
   `https://github.com/louislam/uptime-kuma/archive/refs/tags/VERSION.tar.gz`. Calculate its
   SHA-256 hash.
4. Make sure that `package.json` in the source archive has the same version, and that the
   archive has `package-lock.json`.
5. Write the new addresses, the hashes and the version of the app in `pack.json`. Increase the
   version of the pack.
6. Install the new version of the pack. It is for the next installs only.

Uptime Kuma publishes no checksums. To check the hash of the source archive, use a package of a
different project that has the same version:

- The file `distinfo` of the FreeBSD port `net-mgmt/uptime-kuma` has the SHA-256 hash of the
  source archive. For 2.5.13, it has the same hash as `pack.json`. The file also has a hash of
  `dist.tar.gz`, but do not use it: the name of that file has no version, and for 2.5.13 the
  port has the hash of the `dist.tar.gz` of 2.5.9.
- The AUR package `uptime-kuma` has the BLAKE2b-512 hash of the source archive. Calculate it
  with `b2sum`.

Do the tests of the agent and of the panel again:

```sh
cd agent && go test ./internal/packs/...
cd api && php artisan test --filter=AppPacksOfCloudfactoryTest
```
