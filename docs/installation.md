# Installation

## Requirements

- Debian 13 or Ubuntu 26.04 LTS.
- An x86-64 or ARM64 CPU.
- systemd and cgroup v2.
- 1 GB of memory for a server. 2 GB of memory for the first server with the panel.
- 10 GB of free disk space.
- Ports 80 and 443 must be free on the first server.
- Port 2200 must be free on each server, for SFTP. To use a different port, give `--sftp-port`.

## Verify the script

Each release has `install.sh`, `install.sh.sha256`, `install.sh.sig` and `cosign.pub`. Do these
steps before you run the script:

```sh
curl -fsSLO https://github.com/itbm/cloudfactory/releases/latest/download/install.sh
curl -fsSLO https://github.com/itbm/cloudfactory/releases/latest/download/install.sh.sha256
curl -fsSLO https://github.com/itbm/cloudfactory/releases/latest/download/install.sh.sig
curl -fsSLO https://github.com/itbm/cloudfactory/releases/latest/download/cosign.pub
sha256sum -c install.sh.sha256
cosign verify-blob --key cosign.pub --insecure-ignore-tlog=true --signature install.sh.sig install.sh
```

The option `--insecure-ignore-tlog=true` is necessary, because the signature of the script is
not in the public transparency log. The check is as good as your copy of `cosign.pub`. The file
of the release comes from the same place as the script. To be sure, compare it with the file
`cosign.pub` in the Git repository:

```sh
curl -fsSL https://raw.githubusercontent.com/itbm/cloudfactory/main/cosign.pub | cmp - cosign.pub
```

If you do not have cosign, OpenSSL can do the same check:

```sh
base64 -d install.sh.sig > install.sh.sig.der
openssl dgst -sha256 -verify cosign.pub -signature install.sh.sig.der install.sh
```

GitHub has the address `releases/latest` only for a release that is not a pre-release. If `curl`
gives `error: 404`, each release is a pre-release. Then put the version of the release in each
address: replace `latest/download` with `download/v0.1.9`, for example
`https://github.com/itbm/cloudfactory/releases/download/v0.1.9/install.sh`.

## Install the panel

Run the script as root on the first server:

```sh
sh install.sh --domain panel.example.com --email you@example.com
```

If you do not give `--domain`, the script uses the full host name of the server. If you do not
give `--email`, the script uses `admin@` and the domain.

At the end, the script shows the address of the panel and the password of the first
administrator. This password is temporary. When you sign in, the panel shows only the form
**Set a new password**. After you set a new password, the panel shows the page
**Set up an authenticator app**. Add the key to an authenticator app (TOTP) and type a code.
An administrator and a reseller must do this before they can use the panel. The temporary
password is also in your terminal history and in any log of the script.

### The panel certificate

A new panel gets a TLS certificate from its own certificate authority (the panel CA). This works
for all domains, also `localhost` and `panel.localhost`. At the end, the script shows the path of
the root certificate of the panel CA (`/etc/cloudfactory/panel-ca.crt`) and its SHA-256
fingerprint.

Browsers show a warning for the panel until you add the root certificate to their trusted
certificates. Do these steps on each computer that opens the panel:

1. Get the root certificate. Copy `/etc/cloudfactory/panel-ca.crt` from the server, or download
   it in the panel: **Settings > Panel certificate > Download root certificate**.
2. Compare the SHA-256 fingerprint of the file with the fingerprint that the script showed.
3. Add the file to the trusted certificates of your system or browser. The page in the panel
   shows the steps for macOS, Windows, Debian, Ubuntu and Firefox.

To show the method, the state of the certificate and the fingerprint again, run
`cf-agent panel certificate` on the server.

#### Use Let's Encrypt

When the panel domain is public, you can use a certificate from Let's Encrypt. All browsers trust
it, and you do not need the root certificate.

1. Point the DNS record of the panel domain to the server. Make sure that ports 80 and 443 are
   open.
2. Sign in as an administrator and open **Settings > Panel certificate**.
3. Select **Let's Encrypt**, then select **Change to Let's Encrypt**.

The agent on the panel server waits two minutes for the new certificate. If the certificate does
not come, the agent goes back to the panel CA and the job fails. The panel then shows the error.
With the CLI, run `cf panel-certificate set letsencrypt`. On the server, you can also run
`cf-agent panel certificate letsencrypt`, or install with `--certificate letsencrypt` when the DNS
already points to the server.

Let's Encrypt does not give certificates for `localhost` and for names that end in `.localhost`,
`.local`, `.internal`, `.home.arpa`, `.test`, `.example` or `.invalid`. For these domains, the
panel and the script refuse Let's Encrypt.

#### Go back to the panel CA

Add the root certificate to your browser before you change back to the panel CA. The panel tells
browsers to use only HTTPS for its domain (HSTS). Thus a browser that opened the panel with the
certificate from Let's Encrypt does not let you continue past the warning.

The panel changes back to its CA only when all other servers trust the panel CA. Each agent gets
the fingerprint of the panel CA from the panel. An agent from an earlier release does not. Update
the agent on these servers first. The page shows the names of the servers.

#### A panel on localhost

Browsers send `localhost` and all names that end in `.localhost` to the computer itself. Thus you
can open a panel with such a domain only in a browser on the server, for example for a test:

```sh
sh install.sh --domain panel.localhost
```

The firewall sends the connections from the server itself to ports 80 and 443 to the edge proxy.
This also applies to the full host name of the server, which `/etc/hosts` usually gives as
`127.0.1.1`.

A different server cannot connect to such a panel. Thus you cannot add a second server to it.
The **Add server** dialog shows a warning, and the installation script on the new server stops
at its checks.

A website can also have a name that Let's Encrypt cannot give a certificate for, for example
`shop.localhost` or `shop.test`. The edge proxy signs the certificate of such a name with its
own CA. On the panel server, this is the panel CA, so a browser that trusts the panel CA also
trusts the website. The panel shows the certificate as active when the edge proxy serves it.
A name that ends in `.localhost` always points to the server, so the panel does not do a DNS
check for it.

## Add a server

The panel can also create a new server at a cloud provider. Refer to
[Create a server at a provider](#create-a-server-at-a-provider).

1. In the panel, go to **Servers > Add server**. Type a name, select the roles, and copy the
   join command. The command downloads the installation script of the release of the panel, so
   the new server gets the same release.
2. Run the command as root on the new server. For example:

   ```sh
   sh install.sh --join TOKEN --panel https://panel.example.com --panel-ca-sha256 FINGERPRINT
   ```

When the panel has a CA, the command has the fingerprint of its root certificate
(`--panel-ca-sha256`). The new server then trusts a certificate of the panel domain from the
panel CA. It does not trust other certificates from that CA. The fingerprint is in the output of
`cf-agent panel certificate` on the panel server.

The two servers must be able to connect to each other:

- The new server connects to the address of the panel on port 443. The script examines this
  connection in its checks, before it changes the system.
- The panel connects to the agent of the new server on port 7443. The new server gives its
  address when it joins, and the script shows this address at the end. The address is the full
  host name of the new server, for example `web2.example.com`, when the server finds an address
  for this name. In other cases, for example with the short host name `web2`, it is the IP
  address that the new server uses for its connection to the panel. If the new server is behind
  NAT, this IP address is a private address. Then give the public address with `--address`, for
  example `--address 203.0.113.20`.
- For a tunnel between two servers (**Network** in the panel), each of the two servers must
  accept UDP port 51820 from the other server. The firewall of Cloudfactory opens the port
  for the other server automatically. If your provider has its own firewall, open the port
  there.

About one minute after the server joins, the panel tests the connection to the agent. If the
panel cannot connect, the server shows as degraded, and the page of the server shows the reason,
for example `Could not resolve host: web2`. Each job for the server fails until the connection
works. Correct the DNS or the firewall, then select **Test the connection** on the page of the
server. With the CLI: `cf servers check SERVER`. If the address is wrong, remove the server and
add it again.

### Remove a server

You can remove a server that has no websites, for example a server that joined with a wrong
address. You cannot remove the server of the panel.

1. In the panel, go to **Servers**, select **Manage** for the server, and select
   **Remove server**. With the CLI: `cf servers remove SERVER`. The panel removes the server
   and its jobs from its lists. It does not change the server itself.
2. To add the server again, delete `/etc/cloudfactory/agent.json` on the server. Then run a new
   join command from **Servers > Add server**.

The backups of the websites that the server had stay in the object storage, in the directory
`servers/<server-id>/` of the repository.

### Create a server at a provider

The panel can create a new server at a cloud provider, for example Hetzner Cloud. The new
server installs Cloudfactory with cloud-init and joins the panel. You do not run a command on
the server. A plugin gives each provider. Refer to [plugins.md](plugins.md#server-providers).

| Provider | Plugin |
| -------- | ------ |
| DigitalOcean | [plugins/server-digitalocean](../plugins/server-digitalocean/README.md) |
| Hetzner Cloud | [plugins/server-hetzner](../plugins/server-hetzner/README.md) |
| Vultr | [plugins/server-vultr](../plugins/server-vultr/README.md) |

Only an administrator can create a server at a provider. A team member needs the scope
`servers:write`, which the team roles Manager and Operator have. The team roles Support and
Viewer can see the accounts and the new servers.

Before you start, make sure of these items:

- Other servers can connect to the panel domain on port 443. A panel on `localhost`, or on a
  name that ends in `.localhost`, cannot add a server. Refer to
  [A panel on localhost](#a-panel-on-localhost).
- The plugin of the provider is installed and on. Refer to the README of the plugin.
- If the provider has its own firewall, open these ports there: port 443 to the panel, ports
  80, 443 and 2200 for the websites and SFTP, port 7443 from the panel, and UDP port 51820
  between the servers. Refer to [Ports](#ports).

The provider charges for each new server from the moment that the panel creates it. This
applies also to a server that does not join.

#### Add an account at the provider

1. Make an API token at the provider. For Hetzner Cloud, make a project for the servers of the
   panel, and make a token with the permission **Read & Write** in it. The README of the plugin
   gives the steps.
2. In the panel, go to **Server providers**.
3. Select **Add account**.
4. Select the provider.
5. Type a name for the account, for example `Hetzner production`.
6. Type the API token. For Hetzner Cloud, you can also type the project ID. The panel then
   links to each server in the console of Hetzner.
7. Select **Add account**. The plugin checks the credentials before the panel keeps them.

The panel keeps the credentials encrypted. It never shows a secret again. The panel can have
20 server provider accounts.

To change the name or the token, select **Change** in the menu of the account. Leave a secret
field empty to keep its value. The plugin checks new credentials before the panel keeps them.
When the plugin is off, the account shows **Plugin off**. You cannot then change its
credentials or create a server with it.

With the CLI, give each secret field in its environment variable or on stdin. The variable of
`apiToken` is `CF_API_TOKEN`:

```sh
CF_API_TOKEN=... cf server-providers add hetzner "Hetzner production" --set projectId=1234567
cf server-providers list
CF_API_TOKEN=... cf server-providers set "Hetzner production" --credentials
```

`set --credentials` sends the secrets from their environment variables again. Each field that is
not secret keeps its value, unless you give it with `--set`.

#### Create the server

1. Go to **Servers**.
2. Select **Create at a provider**.
3. Select the account. The panel asks the provider for its locations, server types, images and
   SSH keys.
4. Select the location.
5. Select the server type. The list shows only the server types of the location with 1 GB of
   memory and 20 GB of disk or more. It shows the CPUs, the memory, the disk and the price when
   the provider gives them.
6. Select the image: Debian 13 or Ubuntu 26.04 LTS. The list shows only the images for the
   architecture of the server type.
7. Type the name of the server. The server has this name in the panel and at the provider. Start
   the name with a lower-case letter. Use lower-case letters, digits and `-`, 2 to 31
   characters.
8. Select the roles. The default is **Web**.
9. Optional: select a server group. Refer to [server-groups.md](server-groups.md).
10. Optional: select the SSH keys that can sign in as root. With no key, use the console of the
    provider to sign in.
11. Select **Create server**.

The panel then does these steps:

1. It makes a join token for this server. The token works one time, for 60 minutes. The token
   gives the server group, and the name of the location as the location of the server, for
   example `Nuremberg`.
2. It makes the cloud-init user data. This is a shell script that does these steps on the new
   server:
   1. It waits up to 10 minutes while a different program uses APT.
   2. It installs `curl`, `ca-certificates` and `openssl` when one of `curl` and `openssl` is
      not there.
   3. It downloads the installation script of the release of the panel, as the join command of
      **Add server** does.
   4. It runs the installation script with the token, the panel address, the name and the
      roles. When the panel has a CA, it also gives the fingerprint of the panel CA. The token
      is in the variable `CF_JOIN_TOKEN`, not in the arguments (`--join -`).
   5. It deletes the installation script.
3. It asks the plugin to create the server with the user data.

The card **New servers at providers** on the page **Servers** shows the server with the status
**Creating at Hetzner**. Under the status, the card shows the step, for example
"The server installs Cloudfactory.", the time when the join token expires and the first address
of the server. The panel asks the provider for the state of the server each minute. While a
server waits, the card loads again each 10 seconds.

The installation usually takes less than 15 minutes. When the agent joins with the token, the
server goes into **All servers**. The page of the server then has the card **Provider**, with
the provider, the account, the server type, the image, the location, the ID at the provider and
the link **Open in the console of Hetzner**.

The panel accepts up to 10 new servers that did not join at the same time. A server counts
until it joins, until the provider deletes it at the request of the panel, or until 60 minutes
after its creation. A server that you remove only from the panel continues to run at the
provider, so it continues to count for this time. The name of a new server that did not join
stays in use until you remove the server from the panel.

With the CLI, read the catalogue first. Then create the server:

```sh
cf server-providers catalogue "Hetzner production" --location nbg1
cf servers create web-4 --account "Hetzner production" --location nbg1 --type cx32 --image debian-13 --group Europe --ssh-key "Admin laptop" --wait
cf servers creating
```

`cf servers create` checks the location, the server type, the image and the SSH keys against
the catalogue before it sends the request. `--ssh-key` takes the ID or the name of a key. Give
it one time for each key. `--roles` takes a list, for example `--roles web,database`. The
default is `web`. With `--wait`, the command shows each change of the state, and stops when the
server joins or fails. `cf servers creating` shows the new servers that did not join.

#### A server that does not join

When a server does not join the panel in 60 minutes, the card shows **Did not join**, the error
and the link **Open the console of Hetzner**. The join token of the server does not work now.
The server continues to run at the provider, and the provider continues to charge for it.

| Error | Cause |
| ----- | ----- |
| The server did not join the panel in 60 minutes. Open the console of Hetzner, and read /var/log/cloud-init-output.log on the server. Then delete the server. | The provider made the server, but its agent did not join in 60 minutes. |
| The panel could not get the state of the server from the plugin of Hetzner for 60 minutes. The server can exist at Hetzner: look for the server web-4 in the console of Hetzner, and delete it there. | The panel did not get a correct answer to the request to create the server. After that, the panel could not get the state of the server from the plugin. |
| Hetzner did not make the server. Delete it here, and try again. | The panel did not get a correct answer to the request to create the server. 5 minutes later, the provider has no server with the reference of the panel. |
| The server is not at Hetzner now. Somebody deleted it there. | A person deleted the server at the provider before it joined. |
| The join token of the server is gone. Delete the server, and create a new one. | The panel does not have the join token of the server now. |
| The server tried to join, but the panel has a different server with the name web-4 now. Remove the server, and create it again with a different name. | A different server took the name in the panel before the new server joined. The server fails at once, because its agent does not try again. |
| The panel stopped the join token, because you asked to delete the server. Hetzner did not delete the server. Remove the server again. | You removed the server with **Also delete the server at Hetzner**, but the plugin did not delete it. The dialog showed the error of the plugin. |

While a server waits, the card can show one of these warnings under the status:

| Warning | What to do |
| ------- | ---------- |
| The plugin of Hetzner did not answer. The panel asks Hetzner for the server again in one minute. | Wait. The panel looks for the server with its reference. |
| The panel could not get the state of the server from Hetzner: ... | Read the error of the plugin. For example, correct the API token of the account. |

To find the cause, do these steps:

1. Select **Open the console of Hetzner** in the row of the server.
2. Sign in to the server with the console of the provider, or with SSH and one of the keys that
   you selected.
3. Read `/var/log/cloud-init-output.log`. It has the output of the user data and of the
   installation script.
4. Correct the cause. These are frequent causes:
   - The server cannot connect to the panel domain on port 443. Make sure that the DNS record
     of the panel domain points to the panel. Make sure that a firewall of the provider lets
     the server connect. Refer to [Ports](#ports).
   - The installation script stopped at a check. The log shows each problem.
   - The server cannot download the installation script from GitHub.
   - The installation took more than 60 minutes, so the join token expired.

To remove the server, do these steps:

1. Select **Remove** in the row of the server.
2. Keep **Also delete the server at Hetzner** selected. The provider then deletes the server and
   its disks. You cannot undo this. When the plugin of the account is off, delete the server in
   the console of the provider.
3. Select **Remove server**.

Then create the server again. When you clear **Also delete the server at Hetzner**, the server
continues to run at the provider. Its join token stops working, so it cannot join the panel. To
add it to the panel, run a new join command on it. Refer to [Add a server](#add-a-server).

The join token stops before the panel asks the provider to delete the server. When the provider
does not delete the server, the dialog shows the error. The server stays in the card with the
status **Did not join**, because its token does not work now. Remove it again.

For 5 minutes after you create a server, the button **Remove** is off until the provider gives
the ID of the server. The provider can still make the server in this time.

With the CLI:

```sh
cf servers cancel web-4
cf servers cancel web-4 --keep-at-provider
```

`cf servers cancel` deletes the server at the provider by default. With `--keep-at-provider`,
it only removes the server from the panel. When the plugin of the account is off, give
`--keep-at-provider`, and delete the server in the console of the provider.

#### Remove a server that joined

Do the steps of [Remove a server](#remove-a-server). For a server that the panel created at a
provider, the dialog also has **Also delete the server at Hetzner**. It is off by default. When
you select it, the provider deletes the server and its disks first. You cannot undo this. When
the provider does not delete the server, the panel shows the error and keeps the server. When
the plugin of the account is off, you cannot select it.

With the CLI: `cf servers remove web-4 --at-provider`.

#### Remove a server provider account

1. Go to **Server providers**.
2. Select **Remove** in the menu of the account.
3. Select **Remove account**.

The panel removes an account only when no server that the panel made with it is in the panel.
This includes the servers that joined. Remove these servers from the panel first. The servers
at the provider do not change. With the CLI: `cf server-providers remove "Hetzner production"`.

#### The API for servers at providers

The API has these routes. Refer to `openapi/openapi.yaml`.

- `GET /v1/server-provider-accounts` and `POST /v1/server-provider-accounts`
- `PATCH /v1/server-provider-accounts/{id}` and `DELETE /v1/server-provider-accounts/{id}`
- `GET /v1/server-provider-accounts/{id}/catalogue`, with `fresh=1` to ask the plugin again
- `GET /v1/provider-servers` and `POST /v1/provider-servers`
- `DELETE /v1/provider-servers/{id}`, with `atProvider=1` to delete the server at the provider
- `DELETE /v1/servers/{id}` with `atProvider=1`

The answers never have the join token or the user data.

## Options

| Option             | Description                                                              |
| ------------------ | ------------------------------------------------------------------------ |
| `--domain DOMAIN`  | The domain of the panel.                                                 |
| `--email EMAIL`    | The email address of the first administrator.                            |
| `--certificate METHOD` | The TLS certificate of the panel domain: `internal` (from the panel CA) or `letsencrypt`. A new panel uses `internal`. A panel that operates keeps its method. |
| `--join TOKEN`     | Add this server to a panel with this join token. With `--join -`, the script reads the token from the variable `CF_JOIN_TOKEN`, so that other users of the server cannot see it in the list of processes. |
| `--panel URL`      | The `https://` address of the panel. Use it with `--join`.               |
| `--panel-ca-sha256 SHA256` | The SHA-256 fingerprint of the root certificate of the panel CA. Use it with `--join`. |
| `--name NAME`      | The name of the server in the panel. The default is the host name.       |
| `--roles ROLES`    | The roles of the server: `web`, `database`, `email`, `dns`, `backup`, `storage`. A new panel gets all roles. |
| `--address HOST`   | The host name or IP address that the panel uses to reach the server. The default is the full host name, for example `web2.example.com`, when the server finds an address for it. In other cases, the default is the IP address that the server uses for its connection to the panel. |
| `--panel-ip IP`    | Accept the agent port only from this IP address.                         |
| `--ssh-port PORT`  | Keep this SSH port open in the firewall. Give the option for each port. The default is the ports of the SSH service of the server, or 22. |
| `--sftp-port PORT` | The SFTP port of the websites. The default is `2200`. You cannot use port 22. |
| `--registry URL`   | Use a different image registry, for example a mirror.                    |
| `--allow-unsigned REGISTRY` | Let Podman pull unsigned images from this registry. You can use this option more than one time. |
| `--allow-website-smtp` | Let the websites connect to port 25 (SMTP) of other servers. Refer to [Connections from the websites](#connections-from-the-websites). |
| `--allow-website-network NETWORK` | Let the websites connect to this private address or network, for example `10.0.5.0/24`. You can use this option more than one time. |
| `--no-disk-quotas` | Do not turn on the user quotas of the file systems. Without user quotas, each new website and each new database server with a disk limit gets a disk image. Refer to [Disk quotas](#disk-quotas). |
| `--skip-panel-backup` | On an update of a panel, do not make a backup of the panel first. Refer to [Update to a new release](#update-to-a-new-release). |
| `--check`          | Do only the checks. Do not change the system.                            |

## What the script does

The script first does all checks. If a check fails, the script shows all problems and stops.
It does not change the system.

Then the script does these steps:

1. Install Podman, OpenSSH, the quota tools and the other system packages.
2. Turn off the automatic upgrades of the APT timer. The agent installs the host updates, by
   the update policy of the server and in its maintenance window. After an update, the agent
   runs `needrestart`, which restarts the services that use changed files. The script tells
   `needrestart` not to restart the agent, because a restart stops the update job.
3. Add the private service address `169.254.77.1/32` and the database network
   `169.254.80.1/20` to the loopback interface (`cloudfactory-address.service`). The
   containers publish their ports only on these addresses. Each customer gets one address of
   the database network for its database servers.
4. Let systemd give the CPU, I/O, memory and process controllers to the user services
   (`Delegate=`). Rootless Podman needs them for the limits of each website.
5. Hold the container packages, so that a host update cannot change them.
6. Install gVisor. Compare its SHA-512 sum with the sum in the script.
7. Install the AppArmor profiles for Podman and gVisor.
8. Set the image signature policy. Podman refuses all images that have no valid signature,
   except from a registry that you give with `--allow-unsigned`.
9. Make the service users, and the user `cf-agent` for the worker of the agent (refer to
   [The two processes of the agent](#the-two-processes-of-the-agent)).
10. Make the group of the website users and the directories for SFTP (refer to [SFTP](#sftp)).
    The script does not change the SSH service of the host.
11. Turn on the user quotas of the file systems of `/srv/cloudfactory` and `/var/lib/cf-db`.
    The server uses them to apply the disk limit of a website and of a database server
    (refer to [Disk quotas](#disk-quotas)). The option `--no-disk-quotas` skips this step.
12. Set the firewall. The firewall accepts SSH (port 22), HTTP, HTTPS, the agent port and the
    SFTP port. It sends connections to ports 80 and 443 to the edge proxy, also connections
    from the server itself. It also limits the connections that a website opens (refer to
    [Connections from the websites](#connections-from-the-websites)). When ufw or firewalld
    runs, the script turns it off. The firewall of Cloudfactory replaces it.
13. Download the agent and check its signature.
14. Install the agent service and the rollback service.
15. On the first server only: start the panel in gVisor. The panel has its own PostgreSQL
    database in the container `cf-panel-db`.
16. On the first server only: make the first administrator, and get the certificate of the
    panel domain from the panel CA (refer to [The panel certificate](#the-panel-certificate)).
17. Join the panel and start the agent. On the first server, the agent connects to the HTTPS
    port of the panel API on the private service address, and accepts only the certificate of
    the panel.

If a step fails, the script stops and shows the step. You can run the script again after you
correct the problem. The script does not keep your options. Give all options again each time
that you run it.

## After the installation

### Backups

The panel does not make backups until you set the backup storage.

1. Sign in as an administrator and open **Backups**.
2. In **Backup storage**, select the storage type: S3 or compatible, Backblaze B2, Azure Blob
   Storage, Google Cloud Storage, an SFTP server or a restic REST server.
3. Type the location on a different server from the websites, for example
   `s3.eu-west-2.amazonaws.com/my-bucket/cloudfactory` for S3 or `my-bucket:cloudfactory` for
   B2. The page shows the restic repository that it makes from the type and the location, for
   example `s3:s3.eu-west-2.amazonaws.com/my-bucket/cloudfactory`. You can also paste a full
   restic repository.
4. Type the credentials of the backup storage in **Credentials**, for example the access key
   ID and the secret access key. The panel keeps them encrypted and does not show them again.
5. Select **Save policy**.

The time of the nightly backups is in UTC. With the CLI, put the credentials in the
environment, then run `cf backups policy set --target REPOSITORY --credentials-from-env`.

#### An SFTP server

An SFTP server can be a storage box of a hosting provider or a server of your own. restic
connects with SSH. The panel needs a private SSH key with no passphrase and the host keys of
the SFTP server.

1. On a computer, make a key for the backups:

   ```sh
   ssh-keygen -t ed25519 -N "" -C cloudfactory-backups -f cloudfactory-backups
   ```

2. Add the public key `cloudfactory-backups.pub` to the SFTP server. For a storage box, use
   the procedure of the provider. For a server of your own, add the key to
   `~/.ssh/authorized_keys` of the backup user.
3. Get the host keys of the SFTP server. Replace `23` with the SSH port of the server:

   ```sh
   ssh-keyscan -p 23 u123456.your-storagebox.de
   ```

4. Compare the keys with the host keys that the provider shows. Do not continue if they do
   not agree.
5. In **Backups**, select **SFTP server, for example a storage box**.
6. Type the user, the host and the path, for example
   `u123456@u123456.your-storagebox.de:/home/cloudfactory`. For a port that is not 22, use
   the URL form: `//u123456@u123456.your-storagebox.de:23//home/cloudfactory`. Two slashes
   before the path make it an absolute path.
7. Paste the private key in **Private SSH key**, and the output of `ssh-keyscan` in **Host
   keys of the SFTP server**.
8. Select **Save policy**.

With the CLI, give the two files:

```sh
cf backups policy set --target sftp://u123456@u123456.your-storagebox.de:23//home/cloudfactory \
  --ssh-key cloudfactory-backups --known-hosts known_hosts
```

The servers connect only to an SFTP server with a host key that you gave. ssh on a server does
not use the SSH keys or the SSH configuration of root. Delete the private key from your
computer after you save the policy, or keep it in a safe place.

#### A restic REST server

The [REST server](https://github.com/restic/rest-server) of restic keeps the backups on a
server of your own. The servers need restic 0.17 or later, which Debian 13 and Ubuntu 26.04
have.

1. Start the REST server with HTTPS and a user for the panel, for example with
   `--tls --htpasswd-file`.
2. In **Backups**, select **restic REST server**.
3. Type the address and an optional path, for example
   `https://backup.example.com:8000/cloudfactory`.
4. Type the user and the password in **Credentials**. Do not put them in the address.
5. Select **Save policy**.

Use HTTPS: the REST server gets the password with each request.

#### One repository for each server

Each server with the role `web` or `email` has its own restic repository below the address
that you typed, and its own repository password. For example, with the address
`s3:s3.eu-west-2.amazonaws.com/my-bucket/cloudfactory`, the repository of a server is
`s3:s3.eu-west-2.amazonaws.com/my-bucket/cloudfactory/servers/SERVER-ID`. restic encrypts each
snapshot with the password of its repository. The panel sends a password only to its server.
Thus a person who has root access to one server cannot read the backups of the other servers.

Keep a copy of each repository address and password in a safe place. Without them, you cannot
restore after you lose the panel. To show them, run `cf backups policy password` or send
`GET /api/v1/backup-policy/repository-password` as an administrator. The panel records each
view in the audit log. Do this again after you add a server, because a new server gets a new
password.

#### One storage key for each server

The credentials in the backup policy are the shared key. Each server that has no key of its
own gets the shared key. The shared key has access to the repositories of all servers. A
person who has root access to one of these servers can thus delete or change the data of all
repositories, but cannot read it.

To prevent this, give each server with the role `web` or `email` its own key:

1. Open **Backups**. The card **Storage key of each server** shows each server, the path of
   its repository in the bucket, and the key that it uses.
2. At the storage provider, make a key that has access to the path of that server only.
   Refer to the examples below.
3. Select **Set key** for the server, type the credentials of the key, and select
   **Save key**. The panel keeps the key encrypted and does not show it again. The panel
   sends the key to that server only.
4. Do steps 2 and 3 again for each server. Do them also after you add a server.
5. When each server has its own key, you can remove the shared key: select
   **Remove credentials** in the backup policy, and delete the key at the storage provider.
   With no shared key, a new server makes no backups until you set its key.

With the API, send `PUT /api/v1/backup-policy/servers/SERVER-ID/credentials` with the
credentials. `DELETE` on the same address removes the key, and the server uses the shared key
again. `GET /api/v1/backup-policy` gives the servers and the names of their credentials.

The key of a server must have these permissions below the path of the server, and no
permissions for other paths: list, read, write and delete. restic deletes old data when the
panel applies the retention policy.

**Amazon S3 and S3-compatible storage.** Make one IAM user for each server, with an access
key and this policy. Replace `my-bucket` and `cloudfactory/servers/SERVER-ID` with the bucket
and the path that the **Backups** page shows for the server:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Action": "s3:GetBucketLocation",
      "Resource": "arn:aws:s3:::my-bucket"
    },
    {
      "Effect": "Allow",
      "Action": "s3:ListBucket",
      "Resource": "arn:aws:s3:::my-bucket",
      "Condition": {
        "StringLike": {
          "s3:prefix": ["cloudfactory/servers/SERVER-ID", "cloudfactory/servers/SERVER-ID/*"]
        }
      }
    },
    {
      "Effect": "Allow",
      "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"],
      "Resource": "arn:aws:s3:::my-bucket/cloudfactory/servers/SERVER-ID/*"
    }
  ]
}
```

Do not add `s3:DeleteObjectVersion`, `s3:PutBucketVersioning`, `s3:PutLifecycleConfiguration`
or `s3:PutBucketPolicy`. A storage service that is compatible with S3 can have a different
method for a key with access to one path. Refer to the documentation of the service.

**Backblaze B2.** Add one application key for each server. Permit access to the backup bucket
only, set **File name prefix** to the path of the server, and select **Read and Write**.

**Azure Blob Storage and Google Cloud Storage.** Refer to the documentation of the provider
for a key that has access to one path only. If the provider cannot limit a key to a path, the
servers must use the shared key. Then versioning or an object lock is the only protection.

**SFTP servers and REST servers.** An SFTP server and a restic REST server cannot limit a key
to the path of one server. You can give each server its own SSH key or its own user, so that
you can remove the access of one server. But each key has access to the backups of all
servers. To protect the backups from a person with root access to a server, keep a copy that
the servers cannot change, for example the snapshots of a storage box.

After you set a key, start a manual backup of one website on that server. If the backup
fails with an "access denied" error, compare the path in the policy of the key with the path
on the **Backups** page.

#### Versioning or object lock

A server must delete old data from its own repository. Thus a person who has root access to
a server can delete the backups of that server, also with a key for each server. To keep
deleted data for a set time, do one of these steps at the storage provider:

- **Versioning.** Turn on versioning for the bucket. A delete then hides an object but does
  not remove it. Add a lifecycle rule that removes the old versions after a time that is
  longer than the longest backup retention. Give no key of a server the permission to
  delete object versions.
- **Object lock.** Turn on the object lock for the bucket, with a default retention time
  that is longer than the longest backup retention. The storage refuses each delete of an
  object version until that time ends.

Give no key the permission to change the settings of the bucket.

#### Backup schedule and excluded paths

Each website has one scheduled backup each day, at the time of the backup policy. A plan can
have more backups each day:

1. Open **Plans** and edit the plan.
2. In **Backups each day**, type 1, 2, 3, 4, 6, 8, 12 or 24.
3. Select **Save plan**.

The first backup is at the time of the policy. The other backups are at the same interval
after it. For example, with 4 backups each day and the time 03:00, the backups are at 03:00,
09:00, 15:00 and 21:00 UTC. A website with a backup in progress gets its next backup at the
next time.

The retention policy keeps all backups of the last 24 hours of a website with more than one
backup each day. After that time, the daily, weekly and monthly numbers apply. To change the
number of hours, type it in **Keep hourly backups (hours)**, or use
`cf backups policy set --hourly HOURS`. 0 keeps only the daily, weekly and monthly backups.

A website can leave paths out of its backups, for example a cache:

1. Open the website, and then open **Backups**.
2. In **Paths to leave out of the backups**, type one path on each line, for example
   `/public/wp-content/cache`. A path includes all its files and folders.
3. Select **Save settings**.

With the CLI, use `cf backups settings WEBSITE --exclude PATH`. A website can have up to 20
paths. A restore keeps the files in an excluded path. With **Remove files that are not in the
backup**, the restore deletes them.

An administrator or a reseller can turn off the scheduled backups of a website: clear
**Make scheduled backups of this website**, or use `cf backups settings WEBSITE --off`. A user
can still make a backup of the website. The retention policy removes the scheduled backups
of the website in time.

#### What the panel keeps

- **Scheduled backups.** The retention policy on the **Backups** page gives the number of
  daily, weekly and monthly backups of each website and of each mailbox, and the hours in
  which the panel keeps all backups of a website with more than one backup each day.
- **Manual backups.** The panel keeps the 10 newest manual backups of each website and of each
  mailbox. The retention policy does not remove them. To change the number, set
  `CF_MANUAL_BACKUPS` in `/var/lib/cloudfactory/panel/panel.env` and restart the panel
  services.
- **Deleted websites.** Before the agent removes a website, it makes a last backup of the
  website. The backups of a deleted website stay in the repository for 30 days. In this time,
  a user can restore the website. Refer to
  [Restore a deleted website](#restore-a-deleted-website). To change the time, set
  `CF_DELETED_WEBSITE_BACKUP_DAYS`. With 0, the panel keeps no record of a deleted website.
- **Deleted mailboxes.** Before the mail server removes a mailbox, it makes a last backup of
  the mailbox. The backups of a deleted mailbox stay in the repository for 30 days. In this
  time, a user can restore the mailbox. Refer to
  [Restore a deleted mailbox](#restore-a-deleted-mailbox). To change the time, set
  `CF_DELETED_MAILBOX_BACKUP_DAYS`.

Each Sunday, each server removes the backups of the websites and the mailboxes that were
deleted more than 30 days ago, and the data that no snapshot uses. A server that is offline
does this in a later week.

#### Restore

A restore of the full website puts the files and the databases from the backup into the
website, and starts the website again. The agent checks the dump of each database before it
changes the website. Then it restores the files, and then the databases.

- To keep the current databases, clear **Restore the databases**, or use
  `cf backups restore --no-databases`.
- The restore does not delete the files that are not in the backup. To delete them, select
  **Remove files that are not in the backup**, or use `cf backups restore --remove-new-files`.

The restore includes each database that the website has now, in a database server on the
server of the website. The panel shows the other databases of the backup, with the reason:

- A database in a database server on a different server has a backup on that server.
  Restore it from that backup: select **One database**.
- A database that the website does not have now is not in the restore. Make the database
  with the same name, then restore it from the backup: select **One database**.

With an API token, a restore of the databases needs the scope `databases:write`.

#### Download a backup

A user can download a snapshot as an archive in the format of an account export:

1. Open the website, and then open **Backups**.
2. In the row of the snapshot, select **Download…**, and then **Prepare download**.
3. When the state is **Ready**, select **Download**.

With the CLI, use `cf backups download WEBSITE SNAPSHOT_ID`. To load the archive into a panel,
import it. Refer to [account-export.md](account-export.md#download-a-backup).

#### Restore a mailbox

The panel makes a backup of all folders and messages of each mailbox each night. To restore
messages that a user deleted:

1. Open **Email**.
2. In the row of the mailbox, select **Backups**.
3. Select **Restore** in the row of the backup.
4. Select **Restore messages**.

With the CLI, run `cf mail mailboxes backups ADDRESS` to show the backups, and
`cf mail mailboxes restore ADDRESS BACKUP` to restore one.

The restore adds each message of the backup that the mailbox does not have, in its folder. It
does not change or remove a message of the mailbox, so you can restore the same backup again.
A message that is larger than the mail server accepts stays in the backup. The list of backups
shows the result of the last restore of each backup.

#### Restore a deleted website

The panel keeps the record of a deleted website while its backups stay. The record has the
settings of the website, its domains, databases, database users, cron jobs and SFTP access.
To restore a deleted website:

1. Open **Websites**.
2. In **Recently deleted websites**, select **Restore…** in the row of the website.
3. Select **Restore website**.

With the CLI, run `cf websites deleted` to show the deleted websites, and
`cf websites undelete WEBSITE` to restore one.

The website gets the same ID and the same Unix user on its server. The restore has these
steps:

1. The agent makes the website.
2. The agents make the databases, each in the database server that it was in.
3. The agents make the database users, with the password hash from the newest backup. The
   application then connects with the password in its configuration.
4. The agents restore the files and the databases from the newest backup of each server.
5. The agent restores the cron jobs and SFTP access.

When a step fails, the restore stops, and the list shows the error. Correct the cause, and
then select **Try again**, or run `cf websites undelete WEBSITE` again. Only the jobs that
failed run again.

Before the restore starts, the panel checks these conditions:

- The server of the website operates. The panel restores the website only on its server.
- The server has a backup of the files of the website.
- No different website has the name, the Unix user or a domain of the website.
- Each database server of the website operates, and no different website has the name of a
  database or of a database user.
- The plan of the customer has space for the website and its databases.

Some parts do not come back as they were:

- A PostgreSQL user, or a user of a database server of a pack, gets a new password when the
  backup has no password hash of it. Set its password again in **Databases**.
- A Valkey database can get a different number. Check the number in **Databases**.
- The website is a member of the network `default` of the customer. Add it to the other
  networks again.
- A team member with a list of websites does not get the website in the list again.

An administrator and a reseller can restore a deleted website. An owner can restore a deleted
website only when the plan has the switch `self_restore`. With an API token, a restore needs
the scope `websites:write`, and also `databases:write` when the website has databases.

#### Restore a deleted mailbox

The panel keeps the record of a deleted mailbox while its backups stay. To restore a deleted
mailbox:

1. Open **Email**.
2. In **Recently deleted mailboxes**, select **Restore…** in the row of the mailbox.
3. Select **Restore mailbox**.
4. Copy the new password. The panel shows it one time.

With the CLI, run `cf mail mailboxes deleted` to show the deleted mailboxes, and
`cf mail mailboxes undelete ADDRESS` to restore one.

The mailbox gets the same ID, the same size and the same encryption keys, and a new password.
When the mail server has the mailbox, it restores the messages of the newest backup. The
private key of an encrypted mailbox keeps the password from before the removal. The aliases
and the forwarders of the mailbox do not come back. Add them again.

An owner can restore a deleted mailbox only when the plan has the switch `self_restore`.
With an API token, a restore needs the scope `mail:write`.

#### Recover a lost server

When a server is offline and does not come back, recover its parts onto different servers.
The panel makes the websites, the database servers and the mail domains of the lost server
again, from the newest backups in the repository of the lost server. It also makes the storage
instances of the lost server again on a different storage server, with no objects.

Before you start, make sure of these conditions:

- The server is offline. A server that reports is not lost.
- When the lost server has websites, database servers or mail domains, a backup target is
  set.
- When the lost server has websites or database servers, a different server with the web role
  is healthy. It gets the websites and the database servers.
- When the lost server has mail domains, a different server with email is healthy. It gets
  the mail domains. A member of a mail cluster has no mail domains of its own: its mail stays
  on the other members of the cluster.
- When the lost server has storage instances, a different storage server is healthy and its
  storage is ready. It gets the storage instances. It must not have a storage instance of the
  same customers. Refer to
  [When a storage server is lost](storage.md#when-a-storage-server-is-lost).
- No website or database server moves from the lost server. Wait until the move fails.

To recover a lost server:

1. Open **Servers**, and select the server.
2. In **Recover this server**, select **Recover the server…**.
3. Select the server for the websites and the database servers.
4. Select the server for the mail domains.
5. Select the server for the storage instances.
6. Read the list of the websites and their newest backups.
7. Select the check box, then select **Recover server**.
8. Copy the new passwords of the mailboxes. The panel shows them one time.

The dialog shows only the servers for the parts of the lost server. Skip the steps of the
other servers.

With the CLI, run `cf servers recovery SERVER` to show the parts that the recovery makes
again. Then run `cf servers recover SERVER --to SERVER --mail-to SERVER --storage-to SERVER
--yes`. Give only the servers that the command `cf servers recovery` shows.

First the panel fences the lost server. The server gets the state **Lost**, its agent cannot
report again, and its open jobs fail. Thus a server that comes back does not serve old data.
The server is not a name server and has no tunnels after the fence. The zones of the panel
lose its NS record.
The recovery cannot be undone. To use the server again, install it again and join it as a new
server.

Then the recovery has these steps:

1. The agent of the new server makes the database servers.
2. It makes the websites, with the same IDs and the same Unix users.
3. The new storage server makes the storage instances, with the same buckets and the same
   keys. The buckets are empty.
4. The agent of the new server makes the databases.
5. It makes the database users, with the password hashes from the newest backup.
6. It restores the files and the databases from the newest backups. A database of a website
   on a different server comes from the newest backup of the databases.
7. It restores the cron jobs and SFTP access.
8. The new mail server makes the mail domains.
9. It makes the mailboxes, with new passwords, and the aliases and the forwarders.
10. It restores the messages of the newest backup of each mailbox.

When a step fails, the recovery stops, and the card shows the error. Correct the cause, then
select **Try again**, or run `cf servers recover-again SERVER`. Only the jobs that failed run
again.

Some parts do not come back as they were:

- The changes after the newest backups are lost.
- A website with no backup comes back with no files. A mailbox with no backup comes back with
  no messages. The card shows a note for each.
- A database user gets a new password when the backup has no password hash of it. Set its
  password again in **Databases**.
- A Valkey database can get a different number. Check the number in **Databases**.
- Each mailbox gets a new password. The private key of an encrypted mailbox keeps the password
  from before the recovery.
- The autoresponders do not come back. Set them again.
- The panel changes the DNS records of the websites in the zones of the panel. Change the A and
  AAAA records of the websites at other DNS providers to the addresses of the new server.
- The new mail server has a different host name and DKIM key. Change the MX, SPF and DKIM
  records of each mail domain. The page of each mail domain shows the records.
- The buckets have no backups. The storage instances come back with no objects, and with the
  S3 endpoint of the new storage server. The websites get the new endpoint. Tell the customers
  to change the endpoint in their other S3 clients.

Keep the lost server in the panel until the new servers have backups of the websites, the
databases and the mailboxes. The panel removes the password of the repository of the lost
server with the server. A lost server that had only storage instances has no backups: remove it
when the recovery is complete. You cannot remove the lost server while its recovery runs or
failed.

Only an administrator can recover a server. With an API token, a recovery needs the scope
`servers:write`.

#### Back up and restore the panel

Each night, the agent of the panel server makes an encrypted backup of the panel. The backup
has:

- the panel database,
- the settings of the panel (`panel.env`, with the key that encrypts the secrets in the
  database),
- the certificates of the panel, and the certificate authority of the panel,
- the settings and the certificate of the agent of the panel server.

The backups go to the repository `panel` below the backup target, with the shared key of the
backup storage. The installer and an update from the panel also make a backup before an update
of the panel. To make a backup now, select **Back up now** in **Panel backups** on the
**Backups** page, or run `cf backups panel create`.

The recovery key of the panel server encrypts the backups. Only root on the panel server can
read the key, and the panel does not have it. A person who gets a copy of the panel database or
the storage key thus cannot read the panel backups. The installer shows the key one time, when
it makes it. To show the key again, run this command as root on the panel server:

```sh
cf-agent panel recovery-key
```

Keep a copy of the key in a safe place, away from the panel server. Without the key, nobody
can restore the panel.

To restore the panel on the same server:

1. Write the recovery key to a file that only root can read, for example
   `/root/panel-recovery.key`.
2. Set the credentials of the backup storage in the environment, for example
   `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`.
3. Run this command as root. Use the repository that **Panel backups** shows:

   ```sh
   cf-agent panel restore --target s3:s3.amazonaws.com/bucket/path/panel \
     --recovery-key-file /root/panel-recovery.key
   ```

The restore uses the newest backup. To use a different backup, add `--snapshot ID` with the
snapshot ID from **Panel backups** or `cf backups panel`. For an SFTP server, add
`--ssh-key FILE` and `--known-hosts FILE`. The restore stops the panel, puts back the files and
the database, and starts the panel again. The panel server then keeps the recovery key of the
backup, so the next backups go to the same repository.

To restore the panel on a new server:

1. Install a new panel with the same domain and the same release, or a later release. Refer to
   [Install the panel](#install-the-panel).
2. Do the steps of the restore on the new server.
3. Point the DNS of the panel domain to the new server.

The other servers then connect to the restored panel, because the panel has the same
certificates. If the new server has a different IP address, also change `--panel-ip` on the
other servers. The restore refuses a backup of a panel with a different domain.

### Users

The panel does not send email. A new user gets a temporary password, which the panel shows
one time. Give it to the user in a safe way. At the first sign-in, the user must set a new
password. A temporary password is valid for 72 hours. After that time, give the user a new
temporary password.

- To add a customer with its first user, go to **Customers > Add customer** and keep
  **Make a user who can sign in** selected. With the CLI:
  `cf customers create --name NAME --email EMAIL --plan ID --with-user`.
- A reseller can add a reseller below itself: select the role **Reseller**. With the CLI, add
  `--role reseller`. Refer to [resellers.md](resellers.md#add-a-sub-reseller).
- To add a user to a customer, or to add an administrator, go to **Customers > Users >
  Add user**. With the CLI: `cf users create --name NAME --email EMAIL --customer ID`, or
  `--administrator` in place of `--customer ID`.
- To give a user a new temporary password, select **Reset password** in the row of the user,
  or run `cf users reset-password USER`. For a user who lost the TOTP device, also select
  **Also remove TOTP** (`--remove-totp`). A reset signs the user out, deletes the API
  tokens and the passkeys of the user, and disconnects the single sign-on accounts of the
  user.

An administrator can change all users. A reseller can change only the users of the customers
directly below it. Only an administrator who is signed in with a password can make, reset or delete
an administrator. An API token cannot. A user cannot reset or delete its own account in this
way.

To make, reset or delete an administrator, you must confirm that it is you:

- In the web panel, type your password and a code from your authenticator app in the dialog.
- With the CLI, sign in with `cf login`, give your password in `CF_PASSWORD` or on stdin, and
  add `--totp CODE`. For example: `cf users delete admin2@example.com --totp 123456`.

After 5 incorrect attempts, the panel refuses these changes for 15 minutes. For 7 days, the
web panel shows a notice about the change to each other administrator.

A new administrator or reseller must set up an authenticator app (TOTP) after the first
sign-in. Until then, the panel shows only the page **Set up an authenticator app**. An API
token continues to work.

If no administrator can sign in, run these commands as root on the panel server:

```sh
# Give a user a new temporary password. Add --remove-totp for a lost TOTP device.
cf-agent panel reset-password you@example.com
# Remove the sign-in lock of an account after too many failed attempts.
cf-agent panel unlock you@example.com
# Also let administrators sign in from an address that the administrator networks do not allow.
cf-agent panel unlock you@example.com --address 203.0.113.9
```

### Single sign-on

Users can sign in with the account of an organisation, for example Microsoft Entra ID, Google
Workspace, Okta, Keycloak or Authentik. The panel supports OpenID Connect and SAML 2.0.
Single sign-on works only on the panel domain, with HTTPS. The panel does not make users:
make each user in the panel first.

To add an OpenID Connect provider:

1. In the panel, go to **Settings > Single sign-on** and select **Add provider**.
2. Select **OpenID Connect**. Copy the **Redirect URI**, for example
   `https://panel.example.com/api/v1/auth/sso/oidc/callback`.
3. At the provider, make an application of the type "web". Add the redirect URI to the
   application.
4. Copy the client ID and the client secret of the application to the panel.
5. Type the issuer of the provider, for example `https://accounts.google.com` or
   `https://login.microsoftonline.com/TENANT-ID/v2.0`. The panel reads the discovery
   document at `ISSUER/.well-known/openid-configuration`.
6. Type your password and, when TOTP is on, a code. Select **Add provider**.

To add a SAML provider:

1. In the panel, go to **Settings > Single sign-on** and select **Add provider**.
2. Select **SAML 2.0**. Copy the **Entity ID** and the **ACS URL**.
3. At the provider, make a SAML application with these values. The entity ID is also the
   address of the metadata of the panel, if the provider can read metadata.
4. Set the NameID format of the application to "persistent" or "emailAddress". The panel
   refuses a transient NameID.
5. Copy the entity ID, the sign-in URL and the signing certificate of the provider to the
   panel. The sign-in URL is for the HTTP-Redirect binding.
6. Type your password and, when TOTP is on, a code. Select **Add provider**.

Then each user connects the account in **Settings > Sign-in and security > Single sign-on**.
The panel can also connect the user with the same email at the first sign-in. To use this,
select **Connect users by email**, and type the email domains of the organisation. Use this
only when the provider controls all the email addresses of these domains. Refer to
[security.md](security.md#users-and-api-tokens).

A user who has TOTP must still give a code after the sign-in at the provider. Clear **Show
the provider on the sign-in page** to stop the sign-ins with a provider for a time. Remove
the provider to disconnect all its accounts.

The values for the providers use the panel domain. If you change the panel domain, change
the redirect URI, the entity ID and the ACS URL at each provider.

### Update to a new release

Each day, the panel checks the registry of the installation for a new release. It uses only a
release that has a good signature of the release key. You can update the panel from the panel,
or with the installer.

To update the panel from the panel:

1. Go to **Images and updates**. The card **Panel** shows the version of the panel and the new
   release.
2. To check for a new release now, select **Check now**.
3. Select **Update panel**.
4. Read the steps, then select **Update to VERSION**.

With the CLI, run `cf panel update`. The command waits until the update is complete. To see the
new release and the result of the last update, run `cf panel version`.

The agent of the panel server does these steps, one after the other:

1. It pulls the images of the release and checks their signatures. It also compares the database
   migrations of the release with the migrations of the panel.
2. Unless you update with no backup, it makes a backup of the panel of the kind "Before an
   update".
3. It installs the agent of the release. The panel then waits for the report of the new agent,
   for 10 minutes at most. When the agent of the panel server has the release already, the
   agent does not change.
4. The new agent stops the panel, makes a copy of the panel database, and starts the panel of
   the release.

The panel is not available for a few minutes during step 4. The page **Images and updates**
loads again when the panel is back.

The check of step 1 refuses a release that changes a migration of an earlier release. It also
refuses a release with a different major version of PostgreSQL. Update to such a release with the
installer, and read the release notes first.

If step 4 fails, the agent puts back the previous panel, its settings and the copy of the
database. When step 3 installed a new agent, the agent also puts back the previous agent. If the
new agent does not start in step 3, systemd puts back the previous agent, and the panel does not
change. The card **Panel** shows the error of the update.

If the agent stops during step 4, for example at a power failure, it continues the update when
it starts again. If the panel does not have the release yet and more than 150 minutes passed
since the copy of the database, the agent puts back the previous panel. A panel that has the
release already continues to the last check.

The agent does not start to put back a copy that is older than 3 hours, because the panel can
have newer data. If the agent stops while it puts back the copy, it continues when it starts
again in the first hour after the start of the rollback. Otherwise, it keeps the copy for you.

The panel does not start an update in these conditions:

- The panel server is not healthy or degraded, for example offline.
- The panel server has a job that changes the server, its agent or the panel, for example a
  reboot or host updates.
- A backup of the panel is in progress.
- An update of the agents of the servers is in progress.
- The panel cannot make a backup, for example because no backup target is set. Set the backup
  storage, or select **Update with no backup** (`cf panel update --no-backup`).

While the update runs, the panel refuses an update of the agent, an installation of host
updates, a reboot and a backup of the panel. The scheduled host updates wait until the update
is complete. The nightly backup of the panel does not occur on that night.

#### Repair a failed rollback of the panel

The card **Panel** shows the error of the update. If the panel does not operate, read the error
in the log of the agent: `journalctl -u cf-agent`.

If the error of the update says "The agent could not start the previous panel again", the update
did not change the panel database or the units. The agent removed its copy. Do these steps as
root on the panel server:

1. Find the cause in the log of the panel services.
2. Correct the cause.
3. Start the panel services:

   ```sh
   systemctl --user --machine=cf-panel@ start cf-panel-api cf-panel-queue cf-panel-scheduler cf-panel-terminal cf-panel-web
   ```

If the error says "The copy of the panel from before the update is in
/var/lib/cloudfactory/panel-update", the agent did not put back the previous panel. The agent
keeps the copy in that directory and does not continue the update. The agent keeps the version
of the release, and the panel can have the containers of the previous release or of the new
release. Do these steps as root on the panel server:

1. Copy the directory `/var/lib/cloudfactory/panel-update` to a safe location. The file
   `panel.dump` in this directory has the panel database from before the update.
2. If the error says that the copy is too old or that the agent does not continue the rollback,
   and a panel operates now, do not restore: the panel can have newer data. If the panel has
   the new release, go to step 6. If the panel has the previous release, go to step 5.
3. If this update has a backup, restore the backup of the kind "Before an update" of this
   update. Refer to [Back up and restore the panel](#back-up-and-restore-the-panel). The
   restore removes the changes after the backup, and it stops the update in the panel.
4. If this update has no backup, do not restore an older backup. An older backup does not have
   the changes after it. Put back `panel.dump` with the commands below.
5. Run `cf-agent panel update`. The panel then has the version of the agent, and the API
   applies the migrations of the release.
6. Make sure that the panel operates.
7. Remove the directory `/var/lib/cloudfactory/panel-update`. The agent refuses a new update
   while this directory has the copy.

To put back `panel.dump`, run these commands as root. They run in a separate shell, which stops
at the first error. The panel starts only after the database is back:

```sh
sh -eu <<'EOF'
cd /var/lib/cloudfactory/panel-update
test -s panel.dump
db="runuser -u cf-panel -- env XDG_RUNTIME_DIR=/run/user/$(id -u cf-panel) podman exec -i cf-panel-db"
systemctl --user --machine=cf-panel@ stop cf-panel-web cf-panel-terminal cf-panel-scheduler cf-panel-queue cf-panel-api
$db pg_restore --no-owner --no-privileges --file=- < panel.dump > /root/panel.sql
{ printf 'DROP SCHEMA public CASCADE;\nCREATE SCHEMA public;\n'; cat /root/panel.sql; } \
  | $db psql --username=cloudfactory --dbname=cloudfactory --no-psqlrc --single-transaction --set=ON_ERROR_STOP=1 --quiet
systemctl --user --machine=cf-panel@ start cf-panel-api cf-panel-queue cf-panel-scheduler cf-panel-terminal cf-panel-web
rm /root/panel.sql
EOF
```

An update from the panel does not do the host steps of `install.sh`, for example new packages or
a new firewall rule. When the release notes say that the host changes, update with the
installer.

To update the panel with the installer:

1. Download and verify the `install.sh` of the new release (refer to
   [Verify the script](#verify-the-script)).
2. Run the script as root on the panel server, with the same options as for the installation.
   The script makes a backup of the panel, and installs the new agent. The agent then changes
   the panel containers and the edge proxy to the images of the new release. The data of the
   panel stays.

If the backup of the panel fails, the script stops before it changes the panel. Correct the
cause, or run the script again with `--skip-panel-backup`. If the update fails after the
backup, restore the backup of the kind "Before an update". Refer to
[Back up and restore the panel](#back-up-and-restore-the-panel).

If you updated the agent on the panel server in a different way, run `cf-agent panel update`
as root there. This command changes the panel to the version of the agent.

After the update of the panel, update the agents of the other servers. To update all agents in
stages:

1. In the panel, go to **Images and updates**. The card **Agents** shows the servers with an
   older agent.
2. Select **Update all agents**.
3. Read the steps, then select **Update N servers**.

With the CLI, run `cf servers update-agents`. The command waits until the update is complete.
To see the state of the update, run `cf servers agent-rollout`.

The update includes each server apart from the panel server that is healthy or degraded and has
an older agent. It updates one server first: the server with the fewest websites. It then
updates 10%, 50% and all servers. A stage starts when each server of the earlier stages has the
new agent. A server is complete when its new agent reports the new version. The job of the
update ends before the new agent starts, so the panel waits for the report for 10 minutes at
most. The update skips a server that you remove from the panel, or that is lost. A skipped
server does not pause the update, and the next server takes its place in its stage. A server
with a newer agent than the panel is complete too.

If the update of a server fails, or its new agent does not report in 10 minutes, the update
pauses. The servers that update at that time complete their update. Find the cause in the error
of the server, then do one of these steps:

- To try the failed servers again and continue, select **Resume**
  (`cf servers agent-rollout resume`).
- To end the update, select **Stop** (`cf servers agent-rollout stop`). The servers that did not
  start keep their agent. A server that has a job of the update completes its update. Only the
  job of a server that is offline does not run.

You can also pause the update at any time (`cf servers agent-rollout pause`). An update of the
panel does not start while an update of the agents is in progress, and the reverse.

To update the agent of one server:

1. In the panel, go to **Servers**.
2. Open the server, and select **Update agent**. With the CLI: `cf servers update-agent SERVER`.

The agent checks the signature of the new binary. The previous binary comes back if the new
agent does not start.

Release 0.1.9 and the earlier releases had one shared MariaDB container and one shared
PostgreSQL container on each server. This release does not have them, and the update removes
their databases from the panel. Before you update such a server, refer to
[A server from release 0.1.9](#a-server-from-release-019).

The update also changes the official runtime images to the tag of the new release. An image
that no website uses changes immediately. An image that websites use shows the new tag on the
**Updates** page, and you start the rollout there. An image with the update policy `manual`
does not change.

### A website that the panel could not make

If the first job of a new website fails, the website has the status **Failed**. The page of the
website shows the cause from the agent, for example an image that the server could not pull.

1. Correct the cause.
2. On the page of the website, select **Try again**. With the CLI: `cf websites retry WEBSITE`.

If the cause is the image, select a different image on the **Runtime** tab. The panel then
makes the website with that image. You cannot start, stop or restart a failed website, and a
rollout does not include it.

### SFTP

The owner of a website signs in with SFTP as the Unix user of the website, on port 2200 (or
the port of `--sftp-port`). For example:

```sh
sftp -P 2200 acme_x7k2@web-01.example.com
```

The SFTP service is the container `cf-sftp`, not the SSH service of the host. Port 22 is only
for the administrators. The agent starts the container when it starts. The container runs
OpenSSH in gVisor. It:

- Locks the user in the directory of the website. The user starts in `/app`.
- Allows only SFTP: no shell, no terminal and no forwarding. The exception is a website with
  the setting **SSH shell**. Refer to
  [The SSH shell of a website](#the-ssh-shell-of-a-website).
- Accepts SSH keys only. Passwords are refused.
- Reads the SSH keys from `/etc/cloudfactory/sftp/USER.keys`. The agent writes these files.
- Reads the website users from `/etc/cloudfactory/sftp-users`. The agent writes this
  directory. It has only the users that have an SSH key.
- Runs each session as the Unix user of the website. Thus a file that you upload has the
  correct owner on the host and in the website container.

The container keeps its host keys in `/var/lib/cloudfactory/sftp-host-keys`. They are not the
host keys of the server. To show the fingerprints, for example for your customers:

```sh
for f in /var/lib/cloudfactory/sftp-host-keys/*.pub; do ssh-keygen -lf "$f"; done
```

To change the SFTP port of a server:

1. Set `"sftpPort"` in `/etc/cloudfactory/agent.json`, for example `"sftpPort": 2222`.
2. Restart the agent: `systemctl restart cf-agent`.

The agent changes the container and the SFTP rule in `/etc/nftables.d-cloudfactory.nft`. The
panel shows the new port after the next report of the agent (1 minute). Open sessions stop.
If the server has a firewall at your provider (for example a security group), open the SFTP
port there.

Optional: the website users cannot sign in to the SSH service of the host, because they have
no key there and a locked password. To refuse them on the host in all cases, add
`DenyGroups cf-sites` to the SSH configuration of the host.

#### The SSH shell of a website

The plan switch `ssh_shell` is off in a new plan. To let the owners use SSH, turn on
**SSH shell** in the plan (refer to [plans.md](plans.md#features)). Then the owner turns on
**SSH shell** on the tab **SFTP and SSH** of the website. With the CLI:
`cf sftp set WEBSITE --shell`. The same key then opens a shell or runs a command in the
container of the website, as the website user, in `/app`. For example:

```sh
ssh -p 2200 acme_x7k2@web-01.example.com
rsync -a -e 'ssh -p 2200' ./public/ acme_x7k2@web-01.example.com:public/
```

Only a website with a built-in image of Cloudfactory can have the shell. While the shell is
on, SFTP also runs in the container of the website. Thus SFTP needs the website to run, and
the agent and the panel to be available. Refer to [security.md](security.md#the-ssh-shell).

### Database servers

A customer makes database servers as it makes websites. A database server is one container
with one engine (MariaDB, PostgreSQL or Valkey), its own data and its own limits. Each
database of a website is in one database server of its customer.

- All websites of a customer on a server can use the database servers of the customer on
  that server. A website cannot connect to the database servers of a different customer.
- A customer can have more than one database server of an engine, if its plan permits.
- A database server that uses all its memory, all its CPU time or all its disk space does
  not stop the database servers of other customers.

#### Plans for database servers

A plan has four values for database servers. To see or change them, go to **Customers**,
select the **Plans** tab and select a plan.

| Value | Function |
| ----- | -------- |
| **Database servers** | The number of database servers of a customer with this plan. The database servers of the customers of a reseller also count against the plan of the reseller. |
| **Databases in each one** | The number of databases in a database server with this plan |
| **CPU (vCPU)**, **Memory (MB)** and **Disk (GB)** | The limits of a database server with this plan. The minimum is 512 MB of memory and 1 GB of disk space. |

A new installation has these plans:

| Plan | Database servers | Databases in each one | Limits of a database server |
| ---- | ---------------- | --------------------- | --------------------------- |
| Starter | 3 | 3 | 1 vCPU, 512 MB of memory, 5 GB of disk space |
| Business | 6 | 10 | 2 vCPU, 1 GB of memory, 20 GB of disk space |
| Agency | 12 | 50 | 4 vCPU, 2 GB of memory, 50 GB of disk space |

After an update from an earlier release, each plan permits 3 database servers. A database
server gets the vCPUs of a website of the plan, half of its memory and half of its disk
space, but not less than 512 MB of memory and 1 GB of disk space. The value **Databases** of
the plan was the number of databases of a website. It is now the number of databases in each
database server. Examine your plans after the update.

When you change the limits of a plan, each database server with the limits of the plan gets
the new limits. New limits for the CPU or the memory restart these database servers. A
database server with limits that an administrator set for it keeps them.

#### Make a database server

1. Go to **Databases** and select **New database server**.
2. Select the customer and the engine. An engine from a [database pack](packs.md), for example
   MySQL, also has a version. Select the version. The database server keeps it.
3. Optional: type a name. With no name, the panel gives one, for example `mariadb-2`.
4. If the customer has websites on more than one server, select the server. The websites on
   that server can connect to the database server.
5. An administrator, or the direct reseller of the customer, can select a plan. The plan gives
   the limits and the number of databases. For other users, the database server gets the plan
   of the customer.
6. Select **Create database server**.

With the CLI: `cf database-servers create --engine mariadb --customer ID`. For an engine of a
pack: `cf database-servers create --engine mysql --version 8.4 --customer ID`. To see the
engines and their versions, use `cf database-servers engines`.

The agent starts the container. The first start of a database server needs some minutes on
a slow server. The list shows the host name and the port for the applications.

- The first name is the network name: the name of the database server and `.internal`, with
  the usual port of the engine, for example `shop-db.internal:3306`. Each website of the
  customer can use it, on the same server and on a different server. When the website is on
  a different server, the panel makes an encrypted tunnel between the two servers. A website
  that the server had before this function gets the name at its next restart or deploy.
- The second name is the name of the engine, for example `mariadb.internal:3306`. Only a
  website on the same server can use it. There, the first database server of an engine of a
  customer has the usual port of the engine (3306, 5432 or 6379). The next one has the next
  port, for example 3307. A database server keeps its port.
- A database server of an engine from a pack has only the network name, for example
  `mysql-1.internal:3306`. It cannot move to a different server, and it has no Adminer and no
  access from anywhere.

A database server cannot have the name `mariadb`, `postgres`, `valkey` or `localhost`.

#### Private networks

Each customer has the private network `default`. Each new website and each new database
server of the customer is a member of it, so each website of the customer can connect to
each database server of the customer by its network name.

To keep some websites and database servers apart, make named networks:

1. Give the plan a number of named networks: **Plans > Edit > Private networks**. With 0, a
   customer with the plan has only the network `default`.
2. Open **Private networks** and select **New network**.
3. Type a name, and select the websites and the database servers of the network.
4. To separate the members from the other websites, open the menu of the network `default`,
   select **Change members**, and remove them from it.

A website connects to a member only when one network has the two. The change applies
immediately, and no website restarts.

With the CLI:

```sh
cf networks create backend --website shop.example.com --database-server shop-db
cf networks remove default --website shop.example.com --database-server shop-db
cf networks get backend
```

The names of the engines (for example `mariadb.internal`) do not use the networks. A website
can always use them for the database servers of its customer on its own server.

Give your customers the guide [Private networks: a guide for customers](private-networks.md).
It tells them how to connect an app with the network names, and how to make named networks.

You do not have to make the first database server. When you make a database for a website
and its customer has no database server of that engine on the server, the panel makes one
with the plan of the customer.

When you make a database, you can select the database server. With no selection, the panel
uses the first database server of the engine that has space for one more database.

#### Change or remove a database server

To change a database server, select **Change** in the list of the database servers. With the
CLI: `cf database-servers set DATABASE_SERVER`.

- You can change the name. The host name and the port do not change.
- An administrator, or the direct reseller of the customer, can select a different plan. The
  database server gets the limits of the new plan.
- An administrator can set limits that are different from the plan: **Set limits that are
  different from the plan**. With the CLI: `--vcpus`, `--memory-mb` and `--disk-gb`.
- New limits for the CPU or the memory restart the database server. The open connections
  stop, and the data stays.
- More disk space needs no restart. Less disk space stops the database server for a short
  time. If the data needs more space than the new limit, the job fails and nothing changes.

To remove a database server, first remove its databases and its database users. Then select
**Remove**. With the CLI: `cf database-servers delete DATABASE_SERVER`. The agent removes the
container and its data.

If the first job of a database server fails, for example because the server could not pull
the image, correct the cause and select **Try again**. With the CLI:
`cf database-servers retry DATABASE_SERVER`.

#### Move a database server to a different server

An administrator can move a database server to a different server, for example to make
space on a server or before you remove a server. The database server keeps its name, its
databases, its users and its network name, for example `shop-db.internal`.

Before you move a database server:

1. Make sure that the two servers are healthy, and that their agents are of this release or
   later. The panel refuses the move when an agent cannot move database servers.
2. Make sure that each app connects with the network name and the usual port of the engine,
   for example `shop-db.internal:3306`. An app that uses the engine name, for example
   `mariadb.internal:3307`, loses the connection after the move. The **Host** column of the
   list of the database servers shows the two names.
3. Make sure that each website with a database in the database server is on the new server,
   or in a network with the database server. The panel refuses the move when it is not.
4. Select a time with little traffic. The database server does not operate while its data
   moves. The time depends on the size of the data: about one minute for each 5 GB on a
   1 Gbit/s connection between the servers.

To move a database server:

1. Open **Databases**. In the list of the database servers, open the menu of the database
   server and select **Move to a different server**.
2. Select the new server, and select **Move database server**.
3. The status is **Moving** until the new server operates the database server. Then the
   status is **Running**, and the **Host** column shows the new server.

With the CLI:

```sh
cf database-servers move shop-db --server web-2
```

The data goes through the encrypted tunnel between the two servers. The panel makes the
tunnel if it does not exist, and removes it after the move when no network needs it.

If the move fails, the database server stays on the old server and operates there. The new
server removes what it received. Look at the jobs of the two servers on **Jobs** for the
cause, correct it, and move the database server again.

#### Move a website to a different server

An administrator can move a website to a different server, for example to make space on a
server or before you remove a server. The website keeps its domains, its databases, its SFTP
keys, its cron jobs and its network name.

Before you move a website:

1. Make sure that the two servers are healthy, and that their agents are of this release or
   later. The panel refuses the move when an agent cannot move websites.
2. Make sure that each database server of the website is on the new server, or in a network
   with the website. The panel refuses the move when it is not.
3. Make sure that the app connects to a database server on a different server with the
   network name and the usual port of the engine, for example `shop-db.internal:3306`. An
   app that uses the engine name, for example `mariadb.internal`, loses the connection after
   the move.
4. For a domain with no DNS zone in the panel, set a short TTL on its address records some
   hours before the move. The panel changes the records in its own DNS zones.
5. Select a time with little traffic. The website does not operate while its files move. The
   time depends on the size of the files: about one minute for each 5 GB on a 1 Gbit/s
   connection between the servers.

To move a website:

1. Open the website. Open the menu of the website and select **Move to a different
   server**.
2. Select the new server, and select **Move website**.
3. The status is **Moving** until the new server operates the website. Then the status is
   **Running**, or **Stopped** for a website that was stopped before the move.
4. For a domain with no DNS zone in the panel, change the A and AAAA records to the addresses
   of the new server.

With the CLI:

```sh
cf websites move shop.example.com --server web-2
```

The SFTP host of the website is now the host of the new server. Tell the owner of the
website.

The backups from before the move stay on the old server for the time of the backups of a
deleted website. The panel can restore only a database from them.

The visitor statistics of the website start again on the new server. The days from before
the move stay on the old server, and the agent there deletes them with the old copy of the
website. Refer to [visitor-statistics.md](visitor-statistics.md#the-limits).

If the move fails, the website stays on the old server and operates there. The new server
removes what it received. Look at the jobs of the two servers on **Jobs** for the cause,
correct it, and move the website again.

#### Transfer a website to a different customer

A transfer gives a website to a different customer. The website stays on its server. A move to
a different server is a different function (see the section above).

An administrator can transfer each website to each customer. A reseller can transfer a website
of a customer below it to a different customer below it, at all depths. The account of the
reseller is not below it. An owner cannot transfer a website.

The website keeps its ID, its Unix user, its domains, its databases, its backups, its cron
jobs, its Git source, its environment variables and its uptime checks. These go with the
website:

- Its staging copies and the previews of its pull requests.
- Each database server of its databases. No other website can use the database server.
- Each mail domain with the name of a domain of the website, or with a name below one, with
  its mailboxes and aliases. No other website of the old customer can have the name of the
  mail domain, or a nearer name above it.
- Each DNS zone with the name of a domain of the website, or with a name below one, with its
  records. No other website of the old customer can have a name in the zone.

These do not go with the website:

- The SFTP keys. SFTP and the SSH shell go off. The new customer adds its own keys and turns
  them on again.
- The log forwarders. The agent stops them. The new customer adds its own log forwarders.
- The access key of a panel-only website. The website gets a new key, and each user must
  sign in to the website again.
- The webhook address, the webhook secret and the deploy key of each Git source. Each Git
  source gets new ones. Deploys from the Git host do not operate until the new customer gives
  them to the Git host.
- The lists of websites of the team members of the old customer. The website is not in these
  lists after the transfer.
- The certificates that the old customer uploaded, and the DNS accounts of the old customer.
- The container images of the old customer. The panel refuses the transfer of a website that
  runs one.
- The GitHub accounts of the old customer. The panel refuses the transfer of a website that
  deploys from one.
- The secret manager accounts of the old customer. The panel refuses the transfer of a website
  with a secret reference.
- The S3 keys of the old customer. The panel refuses the transfer of a website with the access
  key ID of such a key in a variable.
- The buckets of the old customer. The panel refuses the transfer of a website with storage.
- The named networks of the old customer. The website and its database servers join the
  network `default` of the new customer.
- The projects of the old customer. The website, its staging copies, its previews and its
  database servers leave the project. The websites lose the shared variables of the project.
- The stacks of the old customer. The website and its database servers are not members of the
  stack after the transfer. A later apply of the stack makes new members.
- The deleted mailboxes of the mail domains. Nobody can restore them after the transfer.
- The backup downloads of the old customer. The new customer makes new downloads.
- The records of the website in a DNS zone that stays with the old customer. They become
  records of the old customer. The names continue to work, but the panel does not change
  these records again. The old customer changes or removes them.
- The entries of the audit log. Each customer gets the entry "Transferred website". The entry
  names the other customer only when the users of the log know it. Else it says "a different
  account". Refer to [resellers.md](resellers.md#transfer).

The website keeps its plan when the new customer can have it. A plan of a reseller is only for
the customers below that reseller. When the new customer cannot have the plan, the website
gets the plan of the new customer. An administrator or the direct reseller of the new customer
can also select a plan. A reseller can select only the plans that it can give. For a transfer by
a reseller further up, refer to [resellers.md](resellers.md#transfer).

Before you transfer a website:

1. Make sure that the agents of the server of the website and of the servers of its database
   servers are of this release or later. The panel refuses the transfer when an agent cannot
   do transfers.
2. Make sure that the old customer and the new customer are not suspended. A customer below a
   suspended reseller is also suspended.
3. Change the runtime of each website that runs a container image of the old customer to an
   image of the panel. A container image stays with its customer. This also applies to the
   staging copies and the previews.
4. Connect each Git source that deploys from a GitHub account of the old customer with a
   deploy key, or disconnect it. A GitHub account stays with its customer. During the
   transfer, each preview gets the Git source of its website again.
5. Remove the secret references of the websites and of their Git sources. A secret manager
   account stays with its customer. A preview that gets the environment variables of its
   website also gets its secret references again during the transfer.
6. Remove the credentials of the old customer from the environment variables and the build
   secrets of the websites, for example an S3 key. They go with the website. A preview that
   gets the environment variables of its website also gets them again during the transfer.
7. Turn off the storage of each website. A bucket and its key stay with their customer.
8. Make sure that no other website uses a database server of the website. A website also uses
   a database server when the host of the database server is in its environment variables,
   or in the shared variables of its project. A stack writes the host for `${db.host}`. On
   the same server, the host of the engine with the port of the database server is also a
   use, for example `mariadb.internal` and `3306`.
9. Move or remove the databases of the other websites in those database servers. Change the
   variables with the host, or transfer those websites first.
10. Turn off the object cache of WordPress on each other website with its Valkey database in
    those database servers.
11. Make sure that no deleted website of the old customer had databases in those database
    servers. A restore of a deleted website makes its databases again in the same database
    servers.
12. Restore that deleted website, and move or remove its databases. Or wait until the panel
    removes the backups of the deleted website.
13. Make sure that no other website of the old customer has a name in a DNS zone of the website.
14. Make sure that no other website of the old customer has the name of a mail domain of the
    website.
15. Transfer those other websites first, or remove their domains.
16. Make sure that each alias and its mailbox go together, or stay together. Change or remove
    an alias that sends to a mailbox on the other side. A forwarder can stay.
17. Restore each deleted mailbox of the mail domains that the old customer needs again.
18. Move a DNS zone at a DNS account of the old customer to the DNS servers of the panel. A
    DNS account stays with its customer.
19. Stop the zone transfers of each DNS zone that goes with the website. The new customer can
    set them up again.
20. Make sure that the mail domains of the website are on the mail server of the new customer.
    A customer has all its mail domains on one server.
21. Make sure that the plan of the new customer has the room for the websites, the websites
    with an app, the database servers, the mailboxes, the mail storage and the DNS zones that
    go with the website. The plans of the resellers above the new customer must also have the
    room.
22. Make sure that the new plan of each database server allows the number of its databases.
23. Make sure that the plans include the features that the website uses, for example WordPress,
    deploys from Git, staging copies, visitor statistics, own container images for a build
    from a Dockerfile, email and DNS.
24. Wait until all changes of the website, its database servers, its mail and its DNS zones are
    complete. The website must run or be stopped.
25. Complete each restore of the website from the deleted websites.
26. Wait until each backup or restore of a mailbox that goes with the website is complete.
27. Close the terminal sessions of the website. The panel cannot close an SSH session. To end
    it, turn off the SFTP access of the website.
28. Wait until the imports of the old customer and the sign-ins of the database tool to the
    database servers are complete.

To transfer a website:

1. Open the website.
2. Open the tab **Settings**.
3. In the card **Customer**, select **Transfer to a different customer**.
4. Select the new customer.
5. Optional: select a plan.
6. Read the list of what goes with the website.
7. Select **Transfer website**.

With the CLI:

```sh
cf websites transfer shop.example.com --customer 01m7cqzs80h56kh10000000003
```

With the API: `POST /v1/websites/{id}/transfer`. A token needs the scope `databases:write`,
`mail:write` or `dns:write` when the transfer moves database servers, mail domains or DNS
zones.

The new customer can use the name or the port of a database server of the website already.
Then the database server gets a free name and a free port of the new customer. The panel shows
the new name and port after the transfer. Change the database host in the settings of the
application, for example `DB_HOST` in `wp-config.php`. The application cannot connect to the
database server until you change it. The panel refuses a new port for the Valkey database
server of the object cache of WordPress. Turn off the object cache first, and turn it on again
after the transfer.

After the transfer, the agent writes the address of the new customer into the units, the
hosts files and the firewall of the server. The old customer cannot see the website, its
backups or its jobs.

A website with a Git source gets a new webhook address, a new webhook secret and a new deploy
key. Add the new deploy key to the repository, and change the webhook in the Git host. The
deploy settings of the website show them.

If a job of the agent fails, the website stays with the new customer. The panel does not go
back to the old customer, and it does not send the job again. When the agent kept the old
limits of a database server, the panel shows the old limits again. Look at the job on **Jobs**
for the cause, and correct it. Then change the runtime of the website, or the limits of the
database server. The next job of the website or of the database server gives it to the new
customer on the server again, and the agent writes the units again.

#### Limits of a database server

- **Memory.** When MariaDB or PostgreSQL uses more memory than its limit, the kernel stops
  that database server, and systemd starts it again. For Valkey, refer to [Valkey](#valkey).
- **Disk space.** The server applies the disk limit of a database server as it applies the
  disk limit of a website: with the user quota of the Unix user of the database server
  (refer to [Disk quotas](#disk-quotas)). A database server that is at its limit gets the
  error "disk quota exceeded" and cannot write. MariaDB can then stop and start again, and
  PostgreSQL can refuse connections, until the database server has free disk space. Give the
  database server more disk space first, and then remove the data that is not necessary.
  The sum of the disk limits can be more than the disk of the server, so monitor the free
  disk space of the server.
- **A smaller disk limit.** The new limit must be more than the disk space that the
  database server uses. If it is not, the job fails and the limit stays as it is.
- **Servers with no user quotas.** On a file system with no user quotas, each new database
  server has a disk image file with the size of its disk limit, in `/var/lib/cf-db/servers`.
  The file uses only the disk space that the database server uses. A database server that
  fills its disk gets the error "no space left on device". The disk image needs the device
  `/dev/loop-control`. A virtual machine and a physical server have it. A container of an
  LXC host usually does not. Refer to [Disk images](#disk-images).
- **A database server from before the disk images.** A database server that has a directory
  on a file system with no user quotas keeps it, and has no disk limit. The panel then shows
  `database-disk-limits` as an optional part that is off, with the number of these database
  servers. To give them a limit, turn on the user quotas.
- **Servers with no user quotas and no loop devices.** On such a server, the database
  servers have no disk limit, and the panel shows `database-disk-limits` as an optional part
  that is off. This does not make the server degraded.
- **Connections.** Each MariaDB user can have 100 connections at the same time, and each
  PostgreSQL user 80.
- **Memory of the server.** Each container uses memory, also when its databases have no
  work. The limits do not reserve memory: the sum of the limits can be more than the memory
  of the server. Give a server with many database servers sufficient memory.
- **Restart of the server.** When the server stops, each database server has 60 seconds to
  write its data to the disk. The installer gives the containers of the server this time on
  Ubuntu, where the default is 5 seconds. A server of an earlier release gets the setting
  from the agent of this release, when the agent adds the database network.
- **Unix user.** Each database server has its own Unix user with the name `db-<id>`, as each
  website has its own Unix user. `<id>` is the ID of the database server in lower case. The
  user owns the files of the database server in `/var/lib/cf-db/servers/<id>`, and has a UID
  from 10000 to 19999. The removal of a database server removes the user. Do not make users
  of your own with a UID in this range or in the range of the website users (20000 to 59999).
- **Connections from a database server.** A database server answers its clients, and opens
  no connection itself. The firewall refuses each connection that a database server opens.
- **Disk limit of a website.** The disk limit of a website applies to the files of the
  website only, not to its databases.

#### A server from release 0.1.9

In release 0.1.9 and earlier, all websites of a server used one shared MariaDB container and
one shared PostgreSQL container. The two containers ran as the Unix user `cf-db`. This release
does not have the shared containers, and it has no procedure that moves their databases to
database servers.

- The update of the panel removes the records of the databases and of the database users of
  the shared containers. After the update, the panel shows no databases for a website that
  used them.
- The update does not change the data on the server. The shared containers continue to run
  until you remove them. Their data is in `/var/lib/cf-db/mariadb` and
  `/var/lib/cf-db/postgresql`.
- The agent of this release does not operate the shared containers. A website gets only the
  host names of the database servers of its customer.

If you need the data of a shared container, export each database before the update, for
example with `mariadb-dump` or `pg_dump`. After the update, make a database in a database
server of the customer and import the data.

To remove the shared containers after the update, run these commands as root on the server:

```sh
loginctl disable-linger cf-db
systemctl stop "user@$(id -u cf-db).service"
userdel cf-db
rm -rf /var/lib/cf-db/mariadb /var/lib/cf-db/postgresql
rm -rf /var/lib/cf-db/mariadb.env /var/lib/cf-db/postgresql.env /var/lib/cf-db/.config /var/lib/cf-db/.local
rm -f /var/lib/cf-db/.bash_logout /var/lib/cf-db/.bashrc /var/lib/cf-db/.profile
chown root:root /var/lib/cf-db
chmod 0711 /var/lib/cf-db
```

Do not use `userdel -r`. The home directory of `cf-db` is `/var/lib/cf-db`, and this directory
also has the files of the database servers of the customers.

Then run the installation script of this release on the server, with all your options. The
script writes the firewall rules of this release, which have no rule for the ports of the
shared containers.

### Storage

A server with the role `storage` gives the customers S3-compatible storage for their
websites (SeaweedFS). Each customer gets its own storage instance, with its own limits.

1. At the DNS provider of a host name for the S3 endpoint, for example `s3.example.net`, add
   an A record with the address of the server. Add an AAAA record for an IPv6 address.
2. On the page of the server, in the card **Storage**, type the host name and select
   **Turn on storage**.
3. Go to **Storage** and make a storage instance for a customer.

Refer to [storage.md](storage.md) for the full procedure and the limits.

> Not tested on a real server.

### DNS hosting

The panel can be the DNS provider of the domains of your customers. A customer makes a DNS
zone for a domain, adds records, and gives the name servers of the panel to the registrar of
the domain.

#### Make a server a DNS server

Use two servers, because most registrars want two name servers. The servers can also have
other roles.

1. Select a host name for each name server, for example `ns1.example.net` and
   `ns2.example.net`. At the DNS provider of `example.net`, add an A record for each host name
   with the public IPv4 address of its server, and an AAAA record if the server has an IPv6
   address. If the host names are in a domain that the panel hosts, the registrar of that
   domain must also have glue records for them.
2. Make sure that port 53 (UDP and TCP) of each server is open in the firewall of your
   provider. The firewall of the server opens the port itself.
3. On the page of each server, in the card **DNS server**, type the host name and select
   **Turn on DNS**. With the CLI:

   ```sh
   cf servers set web-1 --roles web,database,dns --dns-name ns1.example.net
   cf servers set web-2 --roles web,database,dns --dns-name ns2.example.net
   ```

4. Set the number of DNS zones of each plan in **Plans**. A plan from an earlier release has
   5 DNS zones. With 0, the customers of the plan cannot make a zone.

The server starts its DNS container, `cf-dns`, when it gets its first zone. A server whose
agent is from an earlier release cannot be a DNS server: update the agent first.

#### Make a zone

A customer, a reseller or an administrator makes a zone on the **DNS** page, or with the CLI:

```sh
cf dns create example.com
cf dns add example.com MX @ mx1.example.net --priority 10
cf dns add example.com TXT @ "v=spf1 include:example.net -all"
cf dns records example.com
```

- The panel makes the NS records of the zone. It also makes the A and AAAA records of each
  domain of a website of the customer that is in the zone.
- The zone also gets the records of the DNS template of the brand, for example an MX record.
  Refer to [dns.md](dns.md#zone-templates).
- Copy the other records that the domain uses at its current DNS provider to the zone. Then
  set the name servers of the panel at the registrar of the domain. The page of the zone
  shows if the registrar has them. `cf dns check example.com` checks again.
- Refer to [dns.md](dns.md#record-types) for the record types and the form of their values.
  A TTL is from 60 seconds to 7 days.
- If a different customer has a zone for the domain or for a name above or below it, the
  panel gives a TXT record. Add the record at the current DNS provider of the domain to prove
  that you control the domain, and then make the zone again.

#### Import the records from a different DNS provider

Most DNS providers and hosting panels can export a zone as a zone file (the format of BIND).
For example, cPanel keeps the zone of each domain in `dnszones/<domain>.db`.

1. Export the zone at the current DNS provider of the domain.
2. On the page of the zone, select **Import**.
3. Paste the zone file, or select **Open a file**.
4. Select **Preview**. The panel shows the records that it adds, and each line that it does
   not import, with the reason.
5. Select **Import**.

With the CLI:

```sh
cf dns import example.com example.com.db --dry-run    # the preview
cf dns import example.com example.com.db
```

The panel checks each record as it checks a record that you add. The import adds only the
records that the zone does not have. It does not change or remove a record of the zone. The
panel does not import these lines:

- The SOA record and the NS records of the zone itself. The panel makes these records.
- Records of a type that the panel does not have, for example PTR. Refer to
  [dns.md](dns.md#record-types).
- Names that are not in the zone, and records of a class that is not `IN`.
- `$INCLUDE` and `$GENERATE`. Put the records of these lines in the file.
- The A, AAAA and CNAME records of a name that a website of the panel has. The panel makes
  the address records of each website.

A TTL that is shorter than 60 seconds becomes 60 seconds. A TTL that is longer than 7 days
becomes 7 days.

![The preview of an import: the records to add, and the lines that the panel does not import](screenshots/dns/1-import-preview.png)

To get the records of a zone as a zone file, select **Export** on the page of the zone, or
run `cf dns export example.com --file example.com.zone`.

#### Use an external DNS provider

A zone can use an external DNS provider, for example Cloudflare, and not the DNS servers of
the panel. The panel keeps the records. After each change, the panel sends the full zone to
the provider. A plugin gives each provider. Refer to [plugins.md](plugins.md#dns-providers).

Install the plugin of each provider that you offer. The panel needs no DNS server for a zone
at a provider.

| Provider | Plugin | DNSSEC |
| -------- | ------ | ------ |
| Cloudflare | [plugins/dns-cloudflare](../plugins/dns-cloudflare/README.md) | Yes |
| Amazon Route 53 | [plugins/dns-route53](../plugins/dns-route53/README.md) | Yes, with a KMS key |
| PowerDNS | [plugins/dns-powerdns](../plugins/dns-powerdns/README.md) | Yes |
| Hetzner | [plugins/dns-hetzner](../plugins/dns-hetzner/README.md) | No |
| DigitalOcean | [plugins/dns-digitalocean](../plugins/dns-digitalocean/README.md) | No |

The README of each plugin tells which credentials to make at the provider. A zone with DNSSEC
can move only to a provider with DNSSEC.

1. Make the credentials at the provider. For example, for Cloudflare, make an API token with
   the permissions **Zone: Read** and **DNS: Edit**. To let the panel add and remove zones at
   Cloudflare, also give **Zone: Edit**, and give the account ID in the next step.
2. On the **DNS** page, in the card **External DNS providers**, select **Add account**.
3. Select the provider, type a name and the credentials, and select **Add account**. The
   plugin checks the credentials before the panel keeps them.

With the CLI, give each secret field in its environment variable or on stdin:

```sh
CF_API_TOKEN=... cf dns accounts add cloudflare "Main account" --set accountId=0123abcd
cf dns accounts list
```

An administrator can add an account of the panel. Each customer can make zones with it, but
only an administrator sees its credentials. Use `--panel` with the CLI.

![The DNS page with the accounts at external DNS providers](screenshots/dns/5-providers.png)

To make a zone at the provider:

1. Select **New DNS zone**.
2. In **Name servers**, select the account.
3. Keep **Copy the records that Cloudflare has for the domain now** selected, so that the
   zone keeps the records that the domain uses now.
4. Select **Create zone**.
5. Give the name servers on the page of the zone to the registrar of the domain.

With the CLI: `cf dns create example.com --account "Main account"`.

![The page of a zone at Cloudflare, with the name servers for the registrar](screenshots/dns/6-zone-at-cloudflare.png)

The panel sends a TXT record `_cloudfactory-challenge` with the zone. Do not remove it at the
provider. The page of the zone shows that the domain uses the zone only when the public DNS
gives this record. A different account at the provider can have the same name servers, so the
name servers alone do not prove that the domain uses your zone.

You change the records of the zone in the panel, as for a zone on the DNS servers of the
panel. Do not change the records at the provider: the next change in the panel removes them.
The panel does not change the NS records of the zone at the provider, and records of a type
that the panel does not have, for example HTTPS.

The card **Name servers** shows if the provider has the last change. When the provider could
not take a change, the zone has the status **Failed**, and the page shows the error of the
plugin. The provider continues to answer with the records that it had before. The panel tries
again after 1 minute, 5 minutes, 30 minutes and 2 hours, and then each hour. To try again
immediately, select **Send again now**, or run `cf dns sync example.com`. When the error is
about the token, change the credentials of the account first.

#### Move a zone to a different DNS provider

1. On the page of the zone, select **Move**.
2. Select the new provider, or **This panel** for the DNS servers of the panel.
3. Select **Move zone**.
4. Give the new name servers to the registrar of the domain.

With the CLI: `cf dns move example.com "Main account"`, or `cf dns move example.com panel`.

The records of the zone do not change. When the zone moves to a provider, the panel also keeps
the records that the provider has for the domain and that the zone does not have. To use only
the records of the panel, clear **Also keep the records** (`--no-import` with the CLI).

When a zone moves from the DNS servers of the panel to a provider, the DNS servers of the panel
continue to answer for the zone until two days after the registrar has the new name servers.
Thus the domain continues to work during the change.

When a zone moves away from a provider, the zone stays at that provider with its records.
Remove it there after the registrar has the new name servers.

Turn off DNSSEC before you move a zone, because the new provider signs the zone with a
different key. Refer to [DNSSEC](#dnssec).

![The dialog that moves a zone to Cloudflare](screenshots/dns/7-move.png)

#### Secondary DNS servers

A secondary DNS server outside the panel can copy the zones from the DNS servers of the panel
with zone transfers (AXFR and IXFR). For example, use the secondary DNS service of a different
company to get name servers in more networks. The panel never copies a zone from a different
server. To move a zone into the panel, import its zone file.

To let a secondary copy all zones (administrators only):

1. On the **DNS** page, in the card **Secondary DNS servers**, select **Add secondary**.
2. Type a name and the IP addresses of the secondary. Only these addresses can copy the zones.
3. If the secondary answers the public, type its host name in **Name server**. Each zone then
   gets an NS record for it. Give the host name to the registrar of each domain too.
4. To let the secondary find each new zone itself, select **Also copy the catalog zone**. Each
   DNS server of the panel restarts one time to make the catalog zone.
5. Keep **Sign the transfers with a TSIG key** selected. To use the key of the secondary DNS
   service, type its key name and its secret. With no secret, the panel makes the key.
6. Select **Add secondary**.
7. Open the menu of the secondary, and select **Show the TSIG key**. Give the key to the
   secondary DNS service.
8. At the secondary DNS service, give the addresses in the card as the primary servers. Give
   the catalog zone, or each zone, to copy.

With the CLI:

```sh
cf dns secondaries add "Backup DNS" --address 198.51.100.53 --address 2001:db8::53 \
  --name-server ns3.backup-dns.example --catalog
cf dns secondaries secret "Backup DNS"
cf dns secondaries list
```

To use the secret of the secondary DNS service, put it in `CF_TSIG_SECRET`, or give it on
stdin, and add `--own-secret`.

The card shows if each DNS server of the panel has the last list. A DNS server that was
offline gets the list when its agent starts.

The catalog zone has the name `catalog.cloudfactory.invalid`. When one secondary copies the
zones of more than one panel, give each panel a different name. Set `CF_DNS_CATALOG_ZONE` in
`/var/lib/cloudfactory/panel/panel.env` and restart the panel services. Each DNS server gets
the new name in the next minute. Then give the new name to the secondary.

![The secondary DNS servers of the panel](screenshots/dns/8-secondaries.png)

Before you remove a secondary with a name server, remove its host name at the registrar of
each domain.

The owner of a zone can also let their own secondary DNS servers copy one zone:

1. On the page of the zone, in the card **Zone transfers**, select **Set up**.
2. Type the public IP addresses of the secondaries.
3. If the secondaries answer the public, type their host names. The zone gets an NS record for
   each of them.
4. Select **Save**.
5. Select **Show the secret**, and give the key `transfer.<zone>` to the secondaries.

With the CLI: `cf dns transfers example.com set --address 192.0.2.200`, then
`cf dns transfers example.com secret`. `cf dns transfers example.com stop` stops the transfers.

![The zone transfers of one zone](screenshots/dns/9-zone-transfers.png)

A zone at an external DNS provider has no zone transfers.

#### DNSSEC

Turn on DNSSEC on the page of the zone, or with `cf dns dnssec example.com on`. The panel
then shows a DS record. Give the DS record to the registrar of the domain.

For a zone at an external DNS provider, the provider makes the key and signs the zone. The DS
record comes some minutes after you turn on DNSSEC. Some providers cannot sign zones. Then the
page of the zone shows that the plugin cannot turn on DNSSEC.

Before you turn off DNSSEC, or remove a zone that has DNSSEC, remove the DS record at the
registrar and wait one day. If the registrar still has the DS record, resolvers refuse all
answers for the domain.

The page of the zone shows the DS records that the registry of the domain has. The panel asks
the public DNS once each day. To ask again now, click "Check" on the page of the zone, or run
`cf dns check example.com`. "Wrong DS record" tells you that the registry has a DS record for
a different key. Then the resolvers that check DNSSEC refuse all answers for the domain. Give
the DS record of the zone to the registrar, and remove the other DS record.

#### Change the DNSSEC key

You can change the key of a zone on the DNS servers of the panel. The zone has correct
signatures during the change.

1. On the page of the zone, click "Change key". Or run `cf dns dnssec example.com rollover`.
2. Wait approximately 3 hours. The DNS servers publish the new key.
3. When the page shows step 2, give the new DS record to the registrar. You can replace the
   old DS record or add the new DS record.
4. Wait. The panel checks the registry each 15 minutes. When the registry has the new DS
   record, both keys sign the zone for at least one day.
5. Remove the old DS record at the registrar, if the registrar has it.

Then the panel removes the old key. To see the step, run `cf dns get example.com`.

In step 2, the DNS servers also publish CDS and CDNSKEY records for the new key. A registry
that reads these records gets the new DS record by itself.

To stop a change before the registry has the new DS record, click "Stop the change", or run
`cf dns dnssec example.com cancel`. The new key goes. Do not stop a change after you removed
the old DS record at the registrar.

![A change of the DNSSEC key in step 2: the new DS record for the registrar](screenshots/dns/10-dnssec-key-change.png)

A zone at an external DNS provider has the key of the provider. The panel cannot change it.

#### A zone that a DNS server could not load

The page of the zone shows the state of the zone on each name server. When a server could
not load a change, it continues to answer with the records that it had before.

The panel sends the zone again by itself. Each agent reports the zones of its server each
minute and when it starts, and the panel sends each zone that the server does not have with
the last serial. So a DNS server that was offline, or that you installed again, needs no
work: it gets its zones in the first minutes after its agent starts. After a try with no
result, the panel waits 1 minute, then 2, then 4, up to 60 minutes.

To send a zone immediately, select **Send again now** or run `cf dns sync example.com`. To
see the log of the DNS server, run on the server:

```sh
sudo -u cf-dns XDG_RUNTIME_DIR=/run/user/$(id -u cf-dns) journalctl --user -u cf-dns
```

#### Remove a zone or a DNS server

- Before you remove a zone, set other name servers at the registrar of the domain. While the
  registrar has the name servers of the panel, the domain does not resolve, and a different
  customer can make a zone for it (refer to [security.md](security.md#known-limits)).
- When you remove a zone at an external DNS provider, the panel also removes the zone at the
  provider. To keep the zone at the provider, select **Keep the zone at Cloudflare** (with the
  name of the provider), or run `cf dns delete example.com --keep-at-provider`. The panel then
  forgets the zone and does not change it at the provider again.
- To remove an account at a DNS provider, first move or remove each zone that uses it.
- Before you turn off DNS on a server, remove its host name from the name servers at the
  registrar of each domain. The panel then removes the zones from the server and sends the
  new name server records to the other DNS servers.

### Valkey

Valkey is a key-value store that keeps its data in memory. Use it for a cache, for sessions
and for queues. An application that can use Redis can use Valkey with the same client library.

A Valkey database is in a Valkey database server of the customer (refer to
[Database servers](#database-servers)). When you make the first Valkey database of a customer
on a server, the panel makes a Valkey database server with the plan of the customer. The
agent of the server must be from a release that has Valkey. If it is not, the panel does not
let you select Valkey. Update the agent (refer to
[Update to a new release](#update-to-a-new-release)).

A Valkey database has three parts:

- A database number from 1 to 1023. The agent gives the smallest number that is free in the
  database server.
- A user with the name of the database. The user has access to this database number only.
- A password. The panel shows it one time only.

To make a Valkey database:

1. On the page of the website, go to **Databases** and select **New database**.
2. Select **Valkey** and type a name. If the customer has more than one Valkey database
   server, you can select one.
3. Select **Create database**.
4. Copy the password.
5. When the job is complete, read the port and the database number in the list of the
   databases.

With the CLI: `cf databases create WEBSITE --engine valkey --name cache`. The command shows
the password, and then the host, the port, the user and the database number.

Give these values to the application:

| Setting | Value |
| ------- | ----- |
| Host | `valkey.internal` |
| Port | The port from the list of the databases. The first Valkey database server of a customer on a server has port `6379`. |
| User | The name of the database, for example `acme_x7k2_cache` |
| Password | The password from the panel |
| Database number | The number from the list of the databases, for example `3` |
| TLS | Off. The connection does not leave the server. |

As an address: `redis://acme_x7k2_cache:PASSWORD@valkey.internal:6379/3`.

The application must select its database number. A new connection starts in database 0, and
the user has no access to database 0. If the application does not select its number, Valkey
answers each command with `NOPERM`.

For a PHP website, turn on the extension `redis` on the **Runtime** tab. The plan of the
website must permit this extension.

Example for Laravel (`.env`). Laravel uses one database for the cache and one for all other
data. Give the two settings the same number:

```sh
REDIS_HOST=valkey.internal
REDIS_PORT=6379
REDIS_USERNAME=acme_x7k2_cache
REDIS_PASSWORD=PASSWORD
REDIS_DB=3
REDIS_CACHE_DB=3
```

For a WordPress site that is ready, the panel can do this for you: turn on the object cache
on the **WordPress** tab (refer to [wordpress.md](wordpress.md#object-cache)). To set the
plugin Redis Object Cache yourself, use this example (`wp-config.php`):

```php
define( 'WP_REDIS_HOST', 'valkey.internal' );
define( 'WP_REDIS_PORT', 6379 );
define( 'WP_REDIS_PASSWORD', [ 'acme_x7k2_cache', 'PASSWORD' ] );
define( 'WP_REDIS_DATABASE', 3 );
```

To make a new password, select **New password** for the user of the database, or use
`cf database-users set WEBSITE USER --reset-password`. Valkey closes the connections that use
the old password.

These limits apply:

- **Memory.** All the Valkey databases of one database server use the memory of that
  database server. Valkey can use a part of the memory limit for its data: half of the limit
  after 128 MB. For example, a database server with 512 MB of memory keeps 192 MB of data,
  and one with 1 GB keeps 448 MB. When the data memory is full, Valkey removes the keys that
  were not used for the longest time, from all databases of that database server. The
  database servers of other customers are not affected. Do not keep data in Valkey that the
  application cannot make again. To give one website its own memory, make a second Valkey
  database server for it.
- **Backups.** A backup has no Valkey data, and a restore does not change it. Valkey keeps
  its data on the disk of the server (an append-only file), so the data stays after a restart.
- **Staging copy.** The data of a Valkey database is not copied. The copy gets a new, empty
  Valkey database with its own number, user and password for each Valkey database of the
  website.
- **Users.** A Valkey database always has one user. The user can connect only from the
  container of the website. You cannot give it more databases or remove it. To remove the
  user, remove the database.
- **Channels.** All databases of a database server use the same channels for publish and
  subscribe.
  A website can use only the channels with a name that starts with its prefix, for example
  `acme_x7k2_events`.
- **Commands.** Valkey refuses the commands of an administrator (for example `CONFIG`, `ACL`,
  `MONITOR` and `CLIENT LIST`) and the commands that change or show other databases (for
  example `FLUSHALL`, `SWAPDB`, `MOVE`, `FUNCTION`, `SCRIPT FLUSH` and `PUBSUB`). To remove
  all the keys of the database, use `FLUSHDB`. Scripts with `EVAL` are permitted.

To change the memory limit, change the database server (refer to
[Change or remove a database server](#change-or-remove-a-database-server)).

### Adminer

Adminer is a web tool for MariaDB and PostgreSQL databases. To open a database:

1. On the page of the website, go to **Databases**.
2. In the row of the database, select **Open in Adminer**.

Adminer opens in a new window. You do not type a password: the panel makes a temporary
database user with access to this database only. The user is valid for 60 minutes. After this
time, open the database from the panel again. With the CLI, run
`cf databases adminer WEBSITE DATABASE`. Add `--read-only` for a user that cannot change the
data.

Before you use Adminer, do these steps:

1. Add a DNS record for `adminer.<panel domain>`, for example `adminer.panel.example.com`,
   that points to the panel server. To use a different name, set `CF_ADMINER_DOMAIN` in
   `/var/lib/cloudfactory/panel/panel.env` and restart the panel services. The name must not
   be the domain of a website.
2. The edge proxy gets a certificate for the name. It uses Let's Encrypt for a public name and
   the panel CA for a local name, as for the panel domain (refer to
   [The panel certificate](#the-panel-certificate)).

The panel makes one Adminer container for each customer on the panel server, the first time
that a user of the customer opens a database. The container uses the image `adminer` of the
release of the panel server. To change the time that a temporary user is valid, set
`CF_ADMINER_MINUTES`.

Adminer does not open Valkey databases.

### Servers that you installed with release 0.1

Release 0.1 used the SSH service of the host for SFTP, on port 22. Later releases move SFTP to
the container. You do not have to run the script again. When the agent starts with the new
release, it does these steps:

1. It writes the user list of the container from the SSH keys in `/etc/cloudfactory/sftp`. The
   keys stay the same.
2. It starts the container `cf-sftp` on port 2200.
3. It adds the SFTP rule after the rule for port 22 in `/etc/nftables.d-cloudfactory.nft`.
4. It checks that the container answers on port 2200.
5. It removes `/etc/ssh/sshd_config.d/50-cloudfactory-sftp.conf` and reloads the SSH service.
   Open SSH sessions of the administrators do not stop.

If step 4 fails, the agent keeps the SSH configuration of release 0.1, so SFTP continues on
port 22, and the panel continues to show port 22. The agent tries again at its next start. If
you changed `50-cloudfactory-sftp.conf`, the agent does not remove it. Remove it yourself.

Before you update, do these steps:

1. Open port 2200 in the firewall of your provider, if the server has one.
2. Tell the website owners that the SFTP port changes to 2200. Their SFTP client also shows a
   new host key on the first connection, because the container has its own host keys.

### The two processes of the agent

The agent service (`cf-agent.service`) has two processes. The root helper runs as root. The
worker runs as the user `cf-agent`, and it has the agent port and the connection to the
panel. The worker asks the root helper for each step that needs root, and the root helper
does only the work of a fixed list. Refer to
[security.md](security.md#the-root-helper-of-the-agent).

`ps -eo user,args | grep cf-agent` shows the two processes:

```text
root      /usr/local/bin/cf-agent serve
cf-agent  /usr/local/bin/cf-agent work --sealed
```

You do not have to run the script again on a server from release 0.1.9 or an earlier
release. When the new agent starts, it does these steps:

1. It makes the user and the group `cf-agent`, with no home directory and no shell.
2. It lets the group `cf-agent` read `/etc/cloudfactory/agent.json` and the TLS key of the
   agent. It gives the records of the jobs in `/var/lib/cloudfactory/jobs` to the user
   `cf-agent`.
3. It starts the worker.

The firewall needs no rule for the user `cf-agent`, and the websites do not restart.

If a step fails, the agent operates as one root process, as in release 0.1.9. The panel then
shows `agent-root-helper` as an optional part that is off. This does not make the server
degraded. To see the cause, run `journalctl -u cf-agent | grep "one root process"`.

If the two processes cause a fault, you can make the agent operate as one root process until
the correction:

1. Run `systemctl edit cf-agent` and add these lines:

   ```ini
   [Service]
   Environment=CF_AGENT_ONE_PROCESS=1
   ```

2. Run `systemctl restart cf-agent`.

With this setting, a fault in the agent gives an attacker the rights of root. Remove the lines
when you have the correction.

The agent does not update itself to a release that has no root helper, also when you permit
an older version. `cf-agent rollback` and the automatic rollback after a failed update
continue to operate, because all releases use the same service unit and the same files.

After the update from release 0.1.9 or an earlier release, the previous binary is one root
process. If the new agent does not start, the service goes back to that binary, as before.
When the worker has operated for 10 minutes, the root helper removes that binary. After that
time, `cf-agent rollback` has no binary until the next update of the agent. Thus a person
who can stop the worker again and again cannot make the service go back to an agent with no
root helper. To go back to release 0.1.9 or an earlier release after that time, run the
`install.sh` of that release as root.

### Disk quotas

The server applies the disk limit of a website and of a database server. The type of the
limit comes from the file system:

| File system | Disk limit |
| ----------- | ---------- |
| User quotas are on | A user quota |
| No user quotas, and the server has loop devices | A disk image for each new website and each new database server (refer to [Disk images](#disk-images)) |
| No user quotas and no loop devices | No limit |

With a user quota, each website and each database server has its own Unix user, and the file
system counts the disk space of each user. When a website or a database server is at its
limit, a write to its files fails with the error `Disk quota exceeded`. The other websites
and database servers continue to operate. The user quota of a website also limits the number
of its files and directories: the files limit of the plan. A website or a database server
with no disk limit has no user quota: the agent removes the user quota when you remove the
limit.

The script turns on the user quotas of the file system of `/srv/cloudfactory`, which has the
files of the websites. It does the same for the file system of `/var/lib/cf-db`, which has the
files of the database servers. The two directories are usually on one file system.

The script shows the result for each file system:

| File system | What the script does |
| ----------- | -------------------- |
| ext4 | The script mounts the file system again with the options `usrjquota=aquota.user,jqfmt=vfsv1`, makes the quota file with `quotacheck -cum`, and turns on the quotas with `quotaon`. The websites continue to operate. On a large file system, `quotacheck` can use some minutes. |
| ext4 with the feature `quota` | The script only turns on the quotas with `quotaon`. |
| XFS | The script changes nothing, because XFS accepts the quota option only when it mounts the file system. Add the mount option `uquota` to the file system in `/etc/fstab`. For the root file system, add `rootflags=uquota` to the kernel command line. Restart the server and run the script again. |
| A different file system | The script changes nothing. The server uses disk images (refer to [Disk images](#disk-images)). |
| A file system that has user quotas | The script changes nothing. |

The script does not change `/etc/fstab`. It writes the mount points where it turned on the
quotas to `/etc/cloudfactory/quota-mounts`. The service `cloudfactory-quota.service` turns on
the quotas of these mount points at each start of the server, before a website starts. If the
service cannot turn on the quotas, `systemctl status cloudfactory-quota.service` shows the
service as failed with the cause, and the panel shows `disk-quotas` as off.

After the script turns on the quotas, it restarts the agent. At its start, the agent sets the
disk limit of each website and of each database server that the server has. A website or a
database server that has a disk image keeps the disk image.

To turn on the quotas on a server of an earlier release, run the installation script on that
server again. To turn the quotas off again, do these steps:

1. Run `systemctl disable cloudfactory-quota.service`.
2. Delete `/etc/cloudfactory/quota-mounts`.
3. Run `quotaoff -u MOUNT` for each mount point.
4. Restart the agent: `systemctl restart cf-agent`.

A quota does not turn on in some environments, for example in a container that cannot mount
a file system again. Then the script shows a message and continues. The message tells you if
the server uses disk images or has no disk limits.

The shared runtime images in `/var/lib/cloudfactory-images` belong to root, so they do not
count toward the disk limit of a website. Each runtime image uses about 0.6 to 0.8 GB one time
for each server, not one time for each website.

#### Disk images

On a file system with no user quotas, the agent gives each new website and each new database
server with a disk limit its own file system: a disk image file with the size of the limit,
which the server mounts as a loop device. You do not configure this.

- The disk image of a website is `/srv/cloudfactory/disks/<user>.img`. The server mounts it
  on `/srv/cloudfactory/sites/<user>`, the directory of the website user. For the disk image
  of a database server, refer to [Limits of a database server](#limits-of-a-database-server).
- The file uses only the disk space that the website or the database server uses. The sum of
  the disk limits can be more than the disk of the server, so monitor the free disk space of
  the server.
- A website or a database server that fills its disk gets the error
  `No space left on device`. The other websites and database servers continue to operate.
- A larger disk limit makes the file system larger while the website operates.
- A smaller disk limit must be more than the disk space that the website uses. If it is
  not, the job fails and the limit stays as it is. If it is, the agent stops the website for
  the change, closes its open SFTP sessions, and starts the website again. In the check in a
  slow virtual machine, this job was complete in less than 1 minute.
- The disk limit of a website with a disk image applies to the files of the website. It does
  not apply to the home directory of the website user, which has the files of Podman, the log
  file of the website and, for a custom image, the copy of the image.
- The disk image of a website has its own user quotas (the ext4 feature `quota`), and the
  server mounts it with the option `usrquota`. The agent sets the files limit of the website
  in the image, with a user quota that has only a files limit. This user quota does not need
  the user quotas of the file system of the server.
- The file system of a disk image has one inode for each 4 KiB of the disk limit. A larger
  files limit does not apply, and the panel shows "Not applied on this server" next to the
  files limit.
- The directory of a website with a disk image has the directory `lost+found`, which only
  root can open. An SFTP user sees its name next to `app`.
- The disk image needs the device `/dev/loop-control`. A virtual machine and a physical
  server have it. A container of an LXC host usually does not.
- The agent mounts the disk images with systemd mount units in `/etc/systemd/system`, for
  example `srv-cloudfactory-sites-acme_x7k2.mount`. Do not change or remove these units, the
  directory `/srv/cloudfactory/disks` or its files.

A website and a database server keep the type of disk that they started with:

- A website that the server made with no user quotas and no loop devices, or with an earlier
  release, has a directory. It keeps the directory, with no disk limit, until the file
  system has user quotas. The agent does not move its files into a disk image. The same
  applies to a database server that has a directory.
- A website or a database server with a disk image keeps the image when you turn on the
  user quotas later.

The panel shows the part `disk-quotas` of a server as on when the server applies the disk
limit of each website: with user quotas, or when each website with a disk limit has a disk
image. If not, the part is an optional part that is off, and its text gives the cause. This
does not make the server degraded. The setup checklist of the panel then has the item
"Turn on disk limits on each server". The pages of each website that does not get its disk
limit show "Not applied on this server" next to the disk limit and next to the files limit.
The part `database-disk-limits` has the same rule for the database servers. To correct this,
turn on the user quotas: run the installation script on the server again, or do the steps for
your file system in the table above.

#### Disk I/O limits

The server applies the disk I/O limit and the disk operations (IOPS) limit of a website with
the I/O controller of cgroup v2. The limit needs a block device:

- A website with a disk image gets the limits on the loop device of its image.
- A website with a directory gets the limits on the disk of `/srv/cloudfactory/sites`. At its
  start, the agent finds this disk with `findmnt` and `lsblk`. It uses the whole disk or the
  device-mapper volume (for example an LVM volume), not the partition. For btrfs, it removes
  the subvolume from the source of the mount.

The agent does not find a block device for some file systems, for example ZFS, a network file
system, or a file system of a container host. On such a server, a website with a directory
gets no disk I/O and disk operations limits. The panel shows "Not applied on this server"
next to these limits of each such website.

The panel shows the part `disk-io-limits` of a server as on when each website with one of
these limits gets it. If not, the part is an optional part that is off, and its text gives
the cause and the number of websites. The part is also off when a new website gets no disk
image on such a server. This does not make the server degraded. To correct this, do these
steps:

1. Put `/srv/cloudfactory/sites` on a file system of a disk or of an LVM volume.
2. Restart the agent: `systemctl restart cf-agent`.

At its start, the agent writes the unit of each website with a directory again, with the
limits on the disk that it found. A website that operates gets the limits immediately, and it
does not restart. A stopped website gets the limits when it starts.

#### A server that already has websites

Before the quotas are on, a website with no disk image has no disk limit on the server. When
the script turns on the quotas, each website gets its limit immediately. Read these notes
before you run the script on a server with websites:

- A website that uses more disk space than its limit cannot write files after the quotas are
  on. Compare the disk use of each website with its limit in the panel first. Then increase
  the limit, or remove files.
- The limit counts all files of the Unix user of the website on that file system. A website
  that release 0.1.9 or an earlier release made has its own copy of its runtime image in its
  home directory, until the next change of its runtime. The copy uses about 0.7 to 0.9 GB of
  the limit. To remove the copy, change the runtime or the runtime version of the website in the
  panel. The website then uses the shared runtime images.
- To install the release with no quotas, use the option `--no-disk-quotas`. You can run the
  script again without this option later.

### The state of a server

A server is **degraded** when its agent answers but a necessary service does not run. The
necessary services are the agent (`cf-agent`), SSH (`ssh`), the SFTP container (`cf-sftp`), the
edge proxy (`cf-edge.service`) and the firewall rules (`firewall`). While the virus scan of
incoming mail is on, the virus scanner (`mail-virus-scan`) is also necessary. The page of the
server shows each service that does not run, the reason, and the command that repairs it when
there is one. A degraded server continues to do work: it gets new websites when no healthy
server is available, and it makes backups and installs scheduled updates.

A server is also degraded when the panel cannot connect to its agent. The page of the server
shows the address and the reason. Each job for such a server fails, and a new website goes to a
different server when one is available. Refer to [Add a server](#add-a-server).

A server is **offline** when its agent sent no report in the last 5 minutes. A server is
**lost** after a recovery. Refer to [Recover a lost server](#recover-a-lost-server).

The `firewall` check looks for the table `inet cloudfactory`. If the table is not there, run
`nft -f /etc/nftables.d-cloudfactory.nft` as root.

The page of the server also shows the optional parts: the disk limits of the websites
(`disk-quotas`), the disk I/O limits of the websites (`disk-io-limits`), the disk limits of the
database servers (`database-disk-limits`) and the two processes of the agent
(`agent-root-helper`). An optional part that is off does not make the server degraded.

### Ports

The firewall accepts only SSH, SFTP, HTTP, HTTPS and the agent port. A server that has
tunnels to other servers also accepts the UDP port of the tunnels (51820), only from those
servers. While a database server or a website moves to a server, that server also accepts TCP
port 7445 on its mesh address, only from the mesh address of the old server. A server that has DNS
zones also accepts port 53 (UDP and TCP). The database servers
publish their ports only on the database network `169.254.80.0/20` of the loopback interface,
so the databases are not open to the internet.

A MariaDB user with the access "anywhere" is not limited to the address of the website
containers, and its connections must use TLS. A PostgreSQL user cannot get the access
"anywhere": the PostgreSQL servers have no TLS. Do not send a PostgreSQL port to a different
computer. A different computer can connect only after you
send a port of the server to the database address of the customer with your own firewall
rules. Cloudfactory does not make such rules. Give only the addresses that need it. A Valkey
user cannot have the access "anywhere".

The firewall has an output rule for the private service address `169.254.77.1`. Only root and
the edge proxy (`cf-edge`) can open a new connection to a port there. So a website cannot
connect to a different website on the server. The port of the panel database is different:
only root and the containers of the panel (`cf-panel`) can connect to it. Each element of
the set `service_access` is a Unix user and a port there that the user can also connect to.
The agent writes the elements. With the virus scan of the mail, it adds the mail server
(`cf-mail`) and the port of its virus scanner (19028). It also refuses the edge proxy for
that port. Thus only root and the mail server can connect to the virus scanner.

The firewall also has rules for the database network:

- Only root and the website users can open a new connection to an address of the network.
- A website user can connect only to the address of its customer, on the ports of the
  database servers of its customer. The ports are from 3306 (MariaDB), from 5432
  (PostgreSQL) and from 6379 (Valkey). The set `database_access` has one element for each
  website and each database server of its customer: the UID of the website, the address of
  the customer and the port of the database server. The agent writes the elements of the set
  in `/etc/cloudfactory/firewall/database-access.nft`. Do not change this file.

### Connections from the websites

Each website user has a UID from 20000 to 59999. The firewall applies these rules to each new
connection of these users, thus to each connection that a website opens:

| Destination | Result |
| ----------- | ------ |
| The database servers of the customer of the website | Permitted |
| The database servers of other customers | Refused |
| DNS (port 53) | Permitted |
| The addresses of this server, on the HTTP and HTTPS ports | Permitted |
| All other services of this server, for example SSH and the agent port | Refused |
| Private networks, link-local addresses (for example the metadata service of a cloud provider at `169.254.169.254`) and multicast addresses | Refused |
| Port 25 (SMTP) of other servers | Refused |
| All other addresses on the internet, with the ports 465 and 587 for email | Permitted |

To change these rules, run the script again with all your options and one of these options:

- `--allow-website-smtp` lets the websites connect to port 25. Without this option, a website
  must send email through a mail service on port 465 or 587. The sending limits of the mail
  server of the panel do not apply to the mail that a website sends directly to port 25 or
  through a different mail service. Refer to
  [architecture.md](architecture.md#sending-limits).
- `--allow-website-network NETWORK` lets the websites connect to a private address or
  network, for example a database server at `10.0.5.10`.

Do not make a Unix user with a UID from 20000 to 59999 for a different purpose. The agent
refuses a website user with a UID that is not in this range.

### Proxies in front of the panel

The panel API trusts the `X-Forwarded-For` header only from the edge proxy on the same
server. If you put a different proxy or a load balancer in front of the panel, add its
address to `CF_TRUSTED_PROXIES` in `/var/lib/cloudfactory/panel/panel.env`, separated by
commas. Otherwise the sign-in limits apply to the address of the proxy.

### Check on a real server

Release 0.1.9 was installed in a virtual machine with Debian 13 and in a virtual machine with
Ubuntu 26.04. On both, the installation completed, the administrator signed in, and a website
started and answered through the edge proxy on the private service address `169.254.77.1`.
The virtual machines had no hardware virtualisation, so gVisor used the `systrap` platform.

The database servers were checked two times, and the disk image of a website one time. Each
check sent its requests directly to the agent, not through the panel.

The first check was in the virtual machine with Ubuntu 26.04, with release 0.1.9 and an
earlier version of the agent of this release. In that version, all database servers ran as one
Unix user, and each database server had a disk image:

- The agent added the database network, the firewall rules and the stop time of the user
  services to the server of release 0.1.9.
- A MariaDB database server with 1 vCPU, 512 MB of memory and 1 GB of disk space started in
  gVisor on port 3307. Its service had the CPU limit and the memory limit, with no swap. Its
  disk image file was mounted as a loop device, and its file system had the size of the limit.
- A new database in the second MariaDB database server of the customer. The website
  container connected to it on port 3307.
- A website of a different customer and other Unix users of the server (not `root`) could not
  connect to the database servers of a customer.
- A PostgreSQL user of a website could not connect to the database `postgres`.
- A larger disk limit made the file system larger, with no restart of the database server.
- A disk limit that was smaller than the data failed with a clear message. The database
  server continued to operate, with its disk and its data.
- A smaller disk limit with sufficient space made the file system smaller. The database
  server started again, and the data stayed.
- A database server that filled its disk got the error "No space left on device". The disk
  of the server did not fill, and the other database servers answered.
- After a restart of the server, the disk images were mounted before the database servers
  started. The database network and the firewall rules were there, the database servers
  started, and the website connected to its databases with the same data.
- A second restart of the server, with the stop time of this release. MariaDB and PostgreSQL
  of the customer wrote their data and stopped with no error, and they started with no
  repair of the data. In the slow virtual machine, the database containers needed 88 seconds
  to stop. Before, with the 5 seconds of Ubuntu, systemd stopped them with `SIGKILL`, and
  each database server repaired its data at the next start.
- The removal of a database server removed its container, its mount, its disk image file and
  its firewall element. The other database servers continued to operate.

The second check was in a virtual machine with Debian 13 and user quotas on ext4, with
release 0.1.9 and the agent of this release:

- A MariaDB, a PostgreSQL and a Valkey database server of one customer started in gVisor,
  each with its own Unix user. On the server, the data files of each database server had
  that user as their owner.
- Each database server had a user quota with the size of its disk limit. A disk limit that
  was smaller than the data failed with a clear message, and the quota stayed.
- The container of a website of the customer connected to the three database servers. The
  Valkey user of the website could not select a different database number.
- A Unix user of a database server could not open a connection, and the database servers
  answered their clients with the firewall rule loaded.
- The removal of a database server removed its Unix user, its directories and its user
  quota. The next database server got the same UID with its own quota.
- The agent started on the server while the shared containers of release 0.1.9 operated, and
  the database servers continued to operate. The agent refused a database with no database
  server, and it made and removed a database in a database server.
- The commands that remove the shared containers and the user `cf-db` (refer to
  [A server from release 0.1.9](#a-server-from-release-019)) kept the database servers and
  their data.

The third check was in the same virtual machine with Debian 13, with the user quotas off,
with release 0.1.9 and the agent of this release. It examined the disk image of a website:

- A new website with a disk limit of 1 GB got a disk image. The file system of the website
  had the size of the limit, and the image file used 33 MB of the disk of the server. The
  website started in gVisor and answered.
- The website wrote until its disk was full. The disk of the server did not fill. A
  different website wrote 50 MB at that time, and the two websites answered. When the
  website removed its file, the image file used 33 MB again.
- A user uploaded a file with SFTP, through the SFTP container in gVisor on port 2200. The
  file was on the disk image, with the Unix user of the website as its owner, and the
  website container served it.
- A larger disk limit (2 GB) made the file system larger. The website container did not
  start again.
- A smaller disk limit (1 GB), with an open SFTP session. The agent stopped the website,
  closed the session, made the file system smaller and started the website again. The job
  was complete in less than 1 minute, and a file of 5 MB had the same content after it.
- A disk limit of 512 MB, with 705 MB of files. The job failed with a clear message. The
  website did not stop, and the disk kept its size.
- The status report showed `disk-quotas` as off, with the number of websites that had a disk
  limit and no disk image. It showed `database-disk-limits` as off, with the number of
  database servers that had a disk limit and no disk image. These websites and database
  servers were on the server before the check.
- After a restart of the server, the disk image was mounted before the website started. The
  website answered, and the file had the same content. The database servers with their own
  Unix users also started again.
- The removal of the website, with an open SFTP session, removed its Unix user, its mount,
  its mount unit and its disk image file. The other websites continued to operate.
- With the user quotas on again, the websites and the database servers operated, and the
  status report showed the two parts as on.

This check also found a fault of release 0.1.9. On a server with shared runtime images, a
website user could not pull an image: a custom image, or an image with no digest. The pull
stopped with the error `tar-split.gz: permission denied`. The agent of this release corrects
the fault (refer to [architecture.md](architecture.md#shared-runtime-images)). With the
correction, a new website with an image that has no digest started and answered.

In a different check, a database process with its own user ID and a user quota wrote data
until the quota was full. MariaDB stopped. PostgreSQL lost the connection and refused new
connections. Valkey refused the write. With the quota removed, PostgreSQL and Valkey
accepted data again.

The virtual machines are slow, because they have no hardware virtualisation. A new MariaDB
database server needed from 5 to 8 minutes to start there, which is more than the 3 minutes
that the agent waits. The first check used an agent with a longer time. In the second check,
the first request failed and the second request was successful. The start time of a new
database server on a server with hardware virtualisation was not measured.

These items were not checked on a real server. After you install the release, check them, and
report a problem in the issues of the repository:

- The Valkey service image in gVisor. The second check used the Valkey base image, because
  release 0.1.9 has no Valkey service image. The first release that has Valkey publishes the
  image. The access rules of the Valkey users are checked with a real Valkey server when the
  Valkey image is built.
- A database server that you make in the panel. The panel of this release was checked with
  its tests, not with a real agent.
- The SFTP container (OpenSSH as root in gVisor, with the bridge network of Podman) sees the
  real client address. The third check showed only that it answers on port 2200.
- A website that has a custom image.
- The disk image of a website together with the file manager, the cron jobs and the deploys
  of a website. They write in the directory `app`, which is on the disk image.
- A backup and a restore of a website with databases, with real object storage.
- The firewall rules for the connections from the websites, also with IPv6. They were checked
  with nftables in a network namespace, not with a real website container.
- A reboot from the panel, and the restart of the services by `needrestart` after an update.
- An update of the panel with the installation script of a later release.
