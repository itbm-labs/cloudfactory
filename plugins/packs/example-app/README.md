# Example app (example pack)

This directory is an example of an app [pack](../../../docs/packs.md): an app that the panel
installs in a new website, with no new agent code. It is the test case for the contracts
`cf-pack/3` and `cf-app/1`.

| File | Purpose |
| --- | --- |
| `pack.json` | The manifest. The tests of the agent and of the panel read this file. |

The archive in `pack.json` is an example. Its address and its hash are not real. Before you
install the pack, put the address and the SHA-256 hash of your archive in the manifest.

## The app contract

The app uses a runtime of the panel. The pack has no images. When a customer installs the app:

1. The panel makes a website with Node.js and the environment variables of the manifest. The
   website shows the maintenance page until the install ends. The panel makes a PostgreSQL
   database when the customer selects it. With no database, the app uses SQLite.
2. The agent downloads the archive, checks its hash and unpacks it in `/app`.
3. The agent runs `npm ci` in a build container. The archive has `package-lock.json`, so the
   build installs the exact dependencies of the lock file.
4. The agent starts the website with the start command, and checks the path `/health`.
5. The agent runs the setup command in the container of the website. The command makes the
   administrator with `CF_ADMIN_EMAIL` and `CF_ADMIN_PASSWORD`.
6. The agent checks `/health` again. The answer must contain `"status":"ok"`.

Before each backup of the files, `backup.js` writes a copy of the SQLite database. After a
restore, `restore.js` puts the copy back in its place.

The commands run only in a container of the website, as the Unix user of the website, with the
isolation of each website. Refer to
[The app contract cf-app/1](../../../docs/packs.md#the-app-contract-cf-app1).

## Make and install the pack

1. Make an archive of the app, with `package.json` and `package-lock.json`, for example
   `tar czf example-app-1.0.0.tar.gz example-app`.
2. Put the archive on an HTTPS server with a DNS name.
3. Write the address of the archive and its hash in `pack.json`:

   ```sh
   sha256sum example-app-1.0.0.tar.gz
   ```

4. Sign the manifest:

   ```sh
   cosign sign-blob --yes --key cosign.key --tlog-upload=false --output-signature pack.json.sig pack.json
   ```

5. In the panel, add `cosign.pub` on **Packs > Trusted keys**.
6. Select **Install pack**, then select `pack.json` and `pack.json.sig`.
