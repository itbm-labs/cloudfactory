# Plugins

A plugin adds a function to the panel. A plugin is a program with its own token. You run it in
one of two places:

- On a host that you select, outside the panel.
- In a container that the panel runs, when the manifest gives a signed image. Refer to
  [Run a plugin in the panel](#run-a-plugin-in-the-panel).

The panel process never runs the code of a plugin. In the two cases, the plugin uses only the
public API.

A plugin can do these things:

- Use the public API with its own token. The token has only the scopes that the administrator
  approves.
- Receive the events of the panel with signed webhooks.
- Add pages to the web panel. A page opens in a frame, with the origin of the plugin.
- Add action buttons to the pages of websites, servers and customers. An action runs on the
  server of the plugin, with a short token of the user who selects it.
- Refuse some changes before the panel makes them, with before hooks.
- Add commands to the `cf` CLI. `cf NAME` runs the program `cf-NAME`.
- Send DNS zones to an external DNS provider, for example Cloudflare. Refer to
  [DNS providers](#dns-providers).
- Create servers at a cloud provider, for example Hetzner Cloud. Refer to
  [Server providers](#server-providers).

A plugin cannot do these things:

- Get root access to a server.
- Connect to an agent or to the root helper of an agent.
- Read the database of the panel, the secrets of the panel or the session of a user.
- Get the scopes `tokens:read`, `tokens:write`, `users:write`, `plugins:read` or
  `plugins:write`. With these scopes, a plugin could make tokens, take a user account or
  change its own access.
- Read the password of the backup repository or the private key of a mailbox, make a join
  token for a server, make a tunnel, change the tunnel key of a server, or create or delete a
  server at a cloud provider. The panel refuses these requests from the token of a plugin, with
  all scopes, and from the token of a page or an action.
- Get an event or a before hook when it does not have the scope to read that data. See
  [Events](#events) and [Before hooks](#before-hooks).

![The Plugins page with two signed plugins, their scopes and the trusted keys](screenshots/plugins/1-plugins.png)

## Parts of a plugin

| Part | What it is |
| ---- | ---------- |
| `plugin.json` | The manifest. It gives the name, the scopes, the events, the pages, the actions, the before hooks and the commands. |
| `plugin.json.sig` | The signature of the manifest. The publisher makes it with an ECDSA P-256 key. |
| A server | Your program. It receives the webhooks, serves the pages and calls the API. |
| A container image | Optional. The same program as an OCI image, so that the panel can run it. |
| `cf-NAME` | Optional. A program for each command of the plugin. |

[`plugins/example`](../plugins/example) has a complete example.

## The manifest

```json
{
  "schema": 1,
  "slug": "uptime",
  "name": "Uptime monitor",
  "version": "1.4.0",
  "publisher": "Example Plugins Ltd",
  "description": "Checks each website every minute.",
  "scopes": ["websites:read", "audit:read"],
  "events": ["audit.recorded", "job.finished", "website.created"],
  "webhook": "/hooks/cloudfactory",
  "pages": [
    { "id": "status", "title": "Uptime", "path": "/panel/status", "roles": ["administrator", "reseller", "owner"] }
  ],
  "actions": [
    { "id": "check", "title": "Check uptime now", "target": "website", "path": "/actions/check", "roles": ["administrator", "reseller", "owner"] }
  ],
  "hooks": [
    { "event": "website.removing", "path": "/hooks/before", "onError": "allow" }
  ],
  "commands": [
    { "name": "uptime", "description": "Shows the uptime of each website." }
  ],
  "image": {
    "ref": "ghcr.io/example/uptime:1.4.0",
    "digest": "sha256:4f1c…",
    "port": 8080
  }
}
```

| Key | Rule |
| --- | ---- |
| `schema` | Always `1`. |
| `slug` | Lower-case letters, digits and `-`. 1 to 40 characters. It must be unique on the panel. |
| `version` | For example `1.4.0`. |
| `scopes` | The scopes of the token. Use only the scopes that the plugin needs. |
| `events` | The events of the table in [Events](#events). Each event needs a scope. |
| `webhook` | The path of the webhook. Necessary when `events` is not empty. |
| `pages` | Up to 10 pages. `roles` gives the roles that see the page in the menu. |
| `actions` | Up to 20 actions. `target` is `website`, `server` or `customer`. `roles` gives the roles that see the button. `confirm` is optional: a question that the panel asks before it runs the action. |
| `hooks` | Up to 20 before hooks. `event` is a hook of the table in [Before hooks](#before-hooks). `onError` is `allow` (the default) or `refuse`. |
| `commands` | Up to 20 commands. The panel shows them only as information. |
| `dnsProviders` | Up to 10 external DNS providers. Refer to [DNS providers](#dns-providers). |
| `serverProviders` | Up to 10 cloud providers of new servers. Refer to [Server providers](#server-providers). |
| `image` | Optional. `ref` is the image with a tag. `digest` is its `sha256:` digest, with 64 hexadecimal digits. `port` is the port of the program in the container, 1024 to 65535 (default 8080). |

Each path starts with `/`. A path cannot have `..`, a query or a fragment. The paths are
relative to the address of the plugin. The administrator gives the address at the install,
because the publisher does not know where you run the plugin.

The manifest can have up to 32 KB. The panel keeps only the keys of this table.

## Sign a manifest

The publisher signs the exact bytes of `plugin.json`. Do not change the file after you sign
it. A change of one byte makes the signature incorrect.

To sign with cosign:

```sh
cosign generate-key-pair          # one time: makes cosign.key and cosign.pub
cosign sign-blob --yes --key cosign.key --output-signature plugin.json.sig plugin.json
```

To sign with OpenSSL:

```sh
openssl ecparam -name prime256v1 -genkey -noout -out plugin.key    # one time
openssl ec -in plugin.key -pubout -out plugin.pub                   # one time
openssl dgst -sha256 -sign plugin.key plugin.json | base64 -w0 > plugin.json.sig
```

Give `plugin.pub` (or `cosign.pub`) to the administrators who install your plugins.

## Install a plugin

Only an administrator can install a plugin. Each step that gives access needs the password
of the administrator, and the TOTP code when TOTP is on.

1. Add the public key of the publisher: **Plugins > Trusted keys > Add key**, or
   `cf plugins keys add --name NAME --file cosign.pub`. Plugins and [packs](packs.md) use
   the same list of trusted keys (`/api/v1/trusted-keys`).
2. Start the server of the plugin on its own host name, for example
   `https://uptime.example.net`. Do not use the host name of the panel. The panel refuses it.
3. Select **Plugins > Install plugin**. Paste the manifest and the signature. Select
   **Check the manifest**.
4. Read the scopes, the events and the pages. Give the address of the plugin.
5. Type your password, and the TOTP code when TOTP is on. Select **Install plugin**.
6. Copy the token and the webhook secret. The panel shows them one time only. Give them to
   the plugin, for example as `CF_TOKEN` and `CF_WEBHOOK_SECRET`.

With the CLI:

```sh
cf plugins install --manifest plugin.json --address https://uptime.example.net
```

The CLI reads the signature from `plugin.json.sig`. It reads your password from `CF_PASSWORD`
or stdin.

![The review before an install: the scopes in plain words, the events, the pages and the signature](screenshots/plugins/3-install-review.png)

## Run a plugin in the panel

When the manifest has an `image`, the panel can run the plugin. You do not need a host for it.

1. Do steps 1 and 3 of [Install a plugin](#install-a-plugin).
2. In **Where the plugin runs**, select **In a container of the panel**.
3. Optional: select a server with the role `web`. The default is the panel server.
4. Optional: give a host name. The default is `SLUG.plugins.` and the panel domain, for
   example `uptime.plugins.panel.example.com`. Set `CF_PLUGINS_DOMAIN` to use a different
   domain. The DNS record of the host name must point to the server.
5. Type your password, and the TOTP code when TOTP is on. Select **Install plugin**.

With the CLI:

```sh
cf plugins install --hosted --manifest plugin.json
cf plugins install --hosted --server SERVER_ID --host uptime.plugins.example.com --manifest plugin.json
```

The panel does not show the token and the webhook secret. It gives them to the container as
these environment variables:

| Variable | Value |
| -------- | ----- |
| `CF_PANEL` | The address of the panel. |
| `CF_TOKEN` | The token of the plugin. |
| `CF_WEBHOOK_SECRET` | The secret of the webhook signatures. |

The address of the plugin is `https://` and the host name. The edge proxy of the server gets a
certificate for it and sends the requests to the port of the image.

The agent runs the container in the same way as a website with the runtime `custom`:

- Its own Unix user (`plugin_<random>`), its own rootless Podman and a gVisor sandbox.
- 1 vCPU, 512 MB of memory, 1 GB of disk, 20 MB/s of disk I/O and 128 processes.
- No files of a customer, and no connection to a database server.
- The exact image of the digest. The signature of the manifest covers the digest, so the
  panel runs only the image that the publisher signed.

![The choice of where the plugin runs, with the server and the host name](screenshots/plugins/8-install-in-panel.png)

The card of the plugin shows the server and the state of the container: **Starting**,
**Running**, **Stopped**, **Failed** or **Removing**. When the state is **Failed**, select
**Start again**, or use `cf plugins restart PLUGIN`.

![The card of a plugin that runs in the panel, with its server, its state and its image](screenshots/plugins/7-hosted-plugin.png)

| Change | What the panel does |
| ------ | ------------------- |
| Turn off or on | Stops or starts the container. |
| Install a new version with a different image | Replaces the container with the new image. A new version of a plugin in the panel must have an image. |
| Make new credentials | Starts the container again with the new token and secret. |
| Remove | Removes the container, its Unix user and its route. |

### Manage a plugin

| Action | Web panel | CLI |
| ------ | --------- | --- |
| Turn off | The switch on the card of the plugin | `cf plugins disable PLUGIN` |
| Send a test event | **Send a test event** | `cf plugins test PLUGIN` |
| See the deliveries | **Show deliveries** | `cf plugins deliveries PLUGIN` |
| Install a new version | **Install a new version** | `cf plugins upgrade PLUGIN` |
| Make a new token and secret | **Make new credentials** | `cf plugins credentials PLUGIN` |
| Remove | **Remove plugin** | `cf plugins remove PLUGIN` |

A plugin that is off has no access. Its token, its page tokens and its action tokens get status
403. The panel sends it no events, shows none of its actions, and does not ask its before
hooks. A new version keeps the token, and the token gets the scopes of the
new manifest. The review shows the scopes that the new version adds.

The token of a plugin expires after one year. Make new credentials before that date.

### The developer mode

The developer mode is for the development of a plugin. Do not turn it on for a production
panel. In the developer mode, the panel accepts:

- a manifest with no signature,
- an address with `http://`,
- a webhook on the loopback interface (`127.0.0.1` or `::1`).

## The token of a plugin

The panel makes one user for each plugin. The user has the name `Plugin: NAME` and the role
"administrator". Nobody can sign in as this user. The user is not in the list of users.

The token belongs to this user. The scopes of the token are the only limit. Thus a plugin
with `websites:read` can read the websites of all customers.

The audit log shows each change of a plugin with the actor `Plugin: NAME (token Plugin)`.

## Events

The panel sends each event to the webhook of each plugin that is on and wants the event.

An event has data of all customers. Thus a plugin gets an event only when its manifest has
the scope to read that data. The panel refuses a manifest that does not have the scope.

| Event | Necessary scope |
| ----- | --------------- |
| `audit.recorded` | `audit:read` |
| `job.finished`, `website.*`, `domain.*`, `deploy.started`, `uptime.down`, `uptime.up` | `websites:read` |
| `database.*` | `databases:read` |
| `backup.started`, `restore.started` | `backups:read` |
| `customer.*` | `customers:read` |
| `user.created` | `users:read` |

The scope to change data (for example `websites:write`) is also sufficient.

| Event | When | Data |
| ----- | ---- | ---- |
| `audit.recorded` | Each change in the audit log | `action`, `target`, `actor`, `customerId`, `pluginId`, `at` |
| `job.finished` | A job of an agent succeeded or failed | `id`, `action`, `title`, `state`, `error`, `serverId`, `websiteId`, `customerId` |
| `uptime.down` | An uptime check of a website is down: the number of failed requests in a row that the check has | `check` (`id`, `url`), `website` (`id`, `name`, `customerId`), `incident` (`id`, `startedAt`, `resolvedAt`, `durationSeconds`, `error`, `endedByPause`) |
| `uptime.up` | The address of a check that was down answers correctly again | The same as `uptime.down`. `incident.resolvedAt` has a value |
| `website.transferred` | A website went to a different customer, with its staging copies and its previews | `id`, `name`, `fromCustomerId`, `toCustomerId`, `planId`, `pluginId` |
| `plugin.test` | An administrator sends a test event | `message`, `by` |

The named events are changes of the audit log with one action. Use them when your plugin wants
only some changes. Their data is the same as the data of `audit.recorded`.

| Event | Audit action |
| ----- | ------------ |
| `website.created`, `website.changed`, `website.removed` | Created website, Made preview, Cloned website, Changed website, Removed website, Removed preview |
| `domain.added`, `domain.verified`, `domain.removed` | Added domain, Verified domain, Removed domain |
| `database.created`, `database.removed` | Created database, Removed database |
| `backup.started`, `restore.started` | Backed up website, Restored from backup |
| `deploy.started` | Started deploy, Started deploy from webhook, Started deploy from branch check |
| `customer.created`, `customer.changed` | Created customer, Changed customer |
| `user.created` | Created user |

`backup.started` and `restore.started` come when a user starts the work. To know when the
work is complete, use `job.finished`.

`pluginId` is the ID of the plugin that made the change, or `null`. Use it to ignore your own
changes. If you do not ignore them, a plugin that makes a change for each event can make a
loop.

### The request

The panel sends `POST` to the webhook with a JSON body:

```json
{
  "id": "01jd2m4w3h6ya8c0vvv1q8x0zr",
  "event": "job.finished",
  "createdAt": "2026-11-15T10:42:07+00:00",
  "data": { "title": "Create website shop.example.com", "state": "succeeded" }
}
```

The headers:

| Header | Value |
| ------ | ----- |
| `Cloudfactory-Event` | The name of the event |
| `Cloudfactory-Delivery` | The ID of the delivery. It is the same for each attempt. |
| `Cloudfactory-Signature` | `t=<Unix time>,v1=<HMAC-SHA256>` |

### Check the signature

Do these steps for each request. Refuse the request if a step fails.

1. Read `t` and `v1` from `Cloudfactory-Signature`.
2. Make sure that `t` is not older than 5 minutes.
3. Calculate HMAC-SHA256 of `<t>.<body>` with the webhook secret. Use the body as bytes,
   before you parse it.
4. Compare the result with `v1` in constant time.

```js
import { createHmac, timingSafeEqual } from "node:crypto";

function verify(secret, header, body) {
  const { t, v1 } = Object.fromEntries(header.split(",").map((p) => p.split("=")));
  if (Math.abs(Date.now() / 1000 - Number(t)) > 300) return false;
  const want = createHmac("sha256", secret).update(`${t}.${body}`).digest("hex");
  return want.length === v1.length && timingSafeEqual(Buffer.from(want), Buffer.from(v1));
}
```

### Answers and attempts

Answer with a status from 200 to 299 in 10 seconds. Do slow work after the answer.

The panel does not follow a redirect. When a delivery fails, the panel tries again after 1
minute, 5 minutes, 30 minutes, 2 hours and 6 hours. After 6 attempts, the delivery is
"failed". An administrator can send it again. Use `Cloudfactory-Delivery` to ignore an event
that you received before.

### Addresses that the panel refuses

These rules apply to each request to a plugin: the webhook, the actions, the before hooks, and
the requests to DNS providers and server providers. The panel resolves the host name one time,
and connects to the address that it checked. It refuses these addresses:

- the loopback interface, except in the developer mode,
- link-local addresses, which include the private service address `169.254.77.1` and the
  cloud metadata service,
- multicast and unspecified addresses.

Private addresses, for example `10.0.0.0/8`, are permitted. Thus you can run a plugin in a
private network.

## Pages

A page opens in a frame in the web panel. The frame has the origin of the plugin, so the
script of the page cannot read the panel, its storage or the session of the user. The frame
cannot open a different page in the top window.

The web panel gives the page a page token with `postMessage`:

1. The page sends `{ "type": "cloudfactory:ready", "version": 1 }` to `window.parent`.
2. The web panel asks the API for a page token
   (`POST /v1/plugin-pages/{id}/{pageId}/session`). It sends the token only to the origin of
   the page.
3. The page receives this message:

   ```json
   {
     "type": "cloudfactory:session",
     "version": 1,
     "token": "…",
     "expiresAt": "2026-11-15T10:57:07+00:00",
     "scopes": ["audit:read", "websites:read"],
     "user": { "id": 3, "name": "Olivia Owner", "role": "owner", "customerId": "…" },
     "page": { "pluginId": "…", "id": "status", "title": "Uptime", "url": "…", "origin": "…" },
     "apiBase": "https://panel.example.com/api/v1",
     "panelOrigin": "https://panel.example.com"
   }
   ```

4. The page calls the API with `Authorization: Bearer <token>`.

![The page of the example plugin for a website owner. It shows only the websites of the owner.](screenshots/plugins/5-plugin-page-owner.png)

The page token:

- belongs to the user who opened the page, so the rights of that user apply. An owner sees
  only the websites of the owner.
- has only the scopes of the plugin that the team role of the user also has. For example, a
  Viewer gets only the read scopes. The answer of the panel gives the scopes of the token.
- expires after 15 minutes. The web panel sends a new one each 12 minutes.
- cannot make a different token or a second page token.

Check that a message comes from `window.parent`. Keep the page token in memory only.

To set the height of the frame, send `{ "type": "cloudfactory:resize", "height": N }`.

The API accepts calls from the browser (CORS) from the origin of each plugin that is on and
has pages. Your page can also send the page token to the server of the plugin, which then
calls the API.

## Actions

An action is a button on the page of a website, of a server or of a customer. The panel shows
the actions of the plugins that are on, for the roles of the manifest. Servers are only for
administrators.

When a user selects an action, the panel:

1. Asks the question of `confirm`, or "Run ... on ...?".
2. Makes sure that the user can see the target. An owner cannot run an action on the website
   of a different customer.
3. Makes a token of the user for 15 minutes, with only the scopes of the plugin that the team
   role of the user also has. The field `scopes` of the request gives these scopes.
4. Sends `POST` to the path of the action, with the signed headers of a webhook
   (`Cloudfactory-Event: plugin.action`):

   ```json
   {
     "id": "01jd2m4w3h6ya8c0vvv1q8x0zr",
     "action": { "id": "check", "title": "Check uptime now" },
     "target": { "type": "website", "id": "01jd…", "name": "shop.example.com", "customerId": "01jc…" },
     "user": { "id": 3, "name": "Olivia Owner", "role": "owner", "customerId": "01jc…" },
     "token": "…",
     "expiresAt": "2026-11-15T10:57:07+00:00",
     "scopes": ["audit:read", "websites:read"],
     "apiBase": "https://panel.example.com/api/v1",
     "createdAt": "2026-11-15T10:42:07+00:00"
   }
   ```

5. Waits 10 seconds or less for the answer.

Check the signature as for a webhook. Then do the action with the token, so that the rights of
the user apply. Answer with status 200 and JSON:

```json
{ "message": "shop.example.com answered 200 in 182 ms.", "url": "https://uptime.example.net/report/42" }
```

The panel shows `message` (up to 500 characters). It shows a link to `url` only when the URL
starts with the address of the plugin. Both keys are optional. When the plugin does not answer
with a status from 200 to 299, the panel shows an error, and the token stops at once.

![The answer of the plugin to the action "Check uptime now" on a website](screenshots/plugins/6-plugin-action.png)

Only a sign-in session of the web panel runs an action. An API token cannot. The audit log
records each action as "Ran plugin action".

## Before hooks

A before hook lets a plugin refuse a change. The panel asks each plugin that is on and has the
hook, before it makes the change.

A before hook needs a scope, as an event does: `websites:read` for `website.*` and
`domain.adding`, `databases:read` for `database.creating`, and `customers:read` for
`customer.creating`.

| Hook | Before | Data |
| ---- | ------ | ---- |
| `website.creating` | A user makes a website | `name`, `kind`, `customerId`, `customerName`, `planId`, `imageId`, `serverId` |
| `website.removing` | A user deletes a website | `id`, `name`, `customerId` |
| `website.transferring` | A user transfers a website to a different customer | `id`, `name`, `fromCustomerId`, `toCustomerId`, `planId` |
| `domain.adding` | A user adds a domain to a website | `name`, `kind`, `websiteId`, `websiteName`, `customerId` |
| `database.creating` | A user makes a database | `name`, `engine`, `websiteId`, `websiteName`, `customerId` |
| `customer.creating` | A user adds a customer | `name`, `email`, `role`, `planId`, `resellerId` |

The panel sends `POST` to the path of the hook, with the signed headers of a webhook. The header
`Cloudfactory-Event` has the name of the hook. The body has `id`, `hook`, `createdAt`, `data`
and `user`.

Answer in 5 seconds with status 200 and one of these:

```json
{ "allow": true }
```

```json
{ "allow": false, "message": "This website has an open invoice." }
```

When a plugin refuses, the panel does not make the change. The user sees "The plugin NAME
refused this change:" and the message (up to 300 characters).

When the plugin does not answer in 5 seconds, or answers with a different value, `onError`
applies. With `allow`, the panel makes the change. With `refuse`, the panel refuses it. Use
`refuse` only when the plugin must see each change, because a plugin that is down then stops
these changes.

A before hook cannot change the request. The panel does not ask a plugin about the changes
that the plugin makes with its own token. Each hook makes the change slower, so answer fast.

## Commands

`cf NAME ARG...` runs the program `cf-NAME` from the `PATH` when `cf` has no command `NAME`.
A plugin cannot replace a command of `cf`. The program gets the arguments and these
environment variables:

| Variable | Value |
| -------- | ----- |
| `CF_PANEL` | The address of the panel of your sign-in |
| `CF_TOKEN` | Your token |

The program runs as your user, with your token. Install only the programs of publishers that
you trust.

## DNS providers

A plugin can send DNS zones to an external DNS provider, for example Cloudflare. The panel
keeps the records of the zone. After each change, the panel sends the full zone to the
plugin, and the plugin makes the zone at the provider the same. Thus a customer uses the same
pages, API and CLI for a zone at the provider and for a zone on the DNS servers of the panel.

The project has plugins for [Cloudflare](../plugins/dns-cloudflare/README.md),
[Amazon Route 53](../plugins/dns-route53/README.md),
[PowerDNS](../plugins/dns-powerdns/README.md), [Hetzner](../plugins/dns-hetzner/README.md) and
[DigitalOcean](../plugins/dns-digitalocean/README.md). They have no dependencies. Use one of
them as a start for a different provider.

### The manifest of a DNS provider

```json
"dnsProviders": [
  {
    "id": "cloudflare",
    "name": "Cloudflare",
    "path": "/dns/cloudflare",
    "dnssec": true,
    "proxy": true,
    "types": ["A", "AAAA", "CNAME", "HTTPS", "SVCB", "MX", "TXT", "SRV", "CAA", "TLSA", "NS", "DS"],
    "credentials": [
      { "id": "apiToken", "label": "API token", "secret": true, "hint": "Give the token the permissions Zone: Read and DNS: Edit." },
      { "id": "accountId", "label": "Account ID", "optional": true }
    ]
  }
]
```

| Key | Rule |
| --- | ---- |
| `id` | Lower-case letters, digits and `-`. 1 to 40 characters. Unique in the manifest. |
| `name` | The name that users see. Up to 40 characters. |
| `path` | The path that gets the requests of the provider. |
| `dnssec` | `true` when the plugin can turn DNSSEC on at the provider. The default is `false`. |
| `proxy` | `true` when the provider has a proxy for web traffic, for example Cloudflare. The default is `false`. The panel then keeps a proxy setting for each A, AAAA and CNAME record, and sends it in `proxied`. Refer to [dns.md](dns.md#the-proxy-of-cloudflare). |
| `types` | The record types that the provider takes. The default is all the types of the panel. The panel refuses a record of a different type in a zone at the provider, and it shows only these types in the form of a record. Give the list always, so that a new type of the panel does not go to a provider that does not take it. |
| `maxPriority` | Optional. The largest priority that the provider takes for some types with a priority (HTTPS, MX, SRV and SVCB), for example `{ "HTTPS": 32767 }`. The default is 65535. |
| `maxValueLength` | Optional. The largest number of characters of a value in the form of a zone file (the data after the type), from 1 to 8192. For example, a TXT value has quotation marks, and a backslash before each quotation mark and backslash. The default is the limit of each type in the panel. |
| `credentials` | Up to 10 fields that a user fills in to add an account. `id` has letters and digits, and starts with a letter. `label` has up to 60 characters. `hint` has up to 200 characters. |

The panel refuses a record above `maxPriority` or `maxValueLength` when the user saves it. It
also refuses to move a zone with such a record to the provider. Thus one record does not stop
each sync of the zone.

A field with `"secret": true` is a secret, for example an API token. The panel keeps all the
credentials encrypted. It never shows a secret again, and it shows the other fields only to
the owner of the account. A field with `"optional": true` can be empty.

The panel refuses an upgrade that removes a provider that DNS accounts use. It also refuses to
remove a plugin while DNS accounts use it. Remove the accounts first.

A DNS provider needs no scope, because the panel sends the data in the request. The plugin
does not use the API of the panel.

### The contract cf-dns-provider/1 (trial)

The panel sends `POST` to the path of the provider, with the headers of an event (refer to
[The request](#the-request)). `Cloudfactory-Event` is `dns.provider`. Check the signature of
each request (refer to [Check the signature](#check-the-signature)).

```json
{
  "id": "01jd2m4w3h6ya8c0vvv1q8x0zr",
  "contract": "cf-dns-provider/1",
  "provider": "cloudflare",
  "operation": "sync",
  "credentials": { "apiToken": "...", "accountId": "..." },
  "zone": {
    "name": "example.com",
    "serial": 1794567600,
    "dnssec": false,
    "records": [
      { "name": "@", "type": "A", "ttl": 300, "value": "203.0.113.10", "priority": null },
      { "name": "@", "type": "MX", "ttl": 3600, "value": "mx1.example.net", "priority": 10 }
    ]
  },
  "createdAt": "2026-11-22T10:42:07+00:00"
}
```

The panel sends each request one time, with a new `id`. Refuse a request with an `id` that you
received before. The panel does not try again in the same request. For a zone, the panel tries
again later (refer to [The attempts of the panel](#the-attempts-of-the-panel)).

| Operation | `zone` | Time | Answer |
| --------- | ------ | ---- | ------ |
| `verify` | `null` | 15 s | `{"account": "Example Ltd"}`. `account` is a name for the account at the provider, or `null`. |
| `records` | `{"name"}` | 30 s | `{"exists": true, "records": [...], "nameServers": [...]}`. The records that the provider has for the zone now. |
| `sync` | `{"name", "serial", "dnssec", "records"}` | 60 s | Refer to the next table. |
| `remove` | `{"name"}` | 30 s | `{}`. The zone is not at the provider now. |

The answer to `sync`:

| Key | Value |
| --- | ----- |
| `nameServers` | The name servers of the zone at the provider. The user gives them to the registrar. |
| `active` | `true` when the provider answers for the zone. |
| `dnssec` | `{"state": "off" \| "pending" \| "active", "ds": [{"keyTag", "algorithm", "digestType", "digest"}]}`. The DS records for the registrar. |
| `changes` | `{"added", "changed", "removed"}`: the number of records that the plugin changed. |

Rules for `sync`:

- Make the records at the provider the same as `records`, for the types of `types`. Do not
  change records of other types.
- Do not change the NS records of the zone itself (`@`). The provider keeps them. The panel
  does not send them.
- `records` has a TXT record `_cloudfactory-challenge` with a token of the panel. Send it as the
  other records. The panel looks for the token in the public DNS. Only the token proves that
  the public DNS uses this zone, because a different account at the provider can have the same
  name servers.
- Add the zone at the provider when it is not there, if the credentials permit it.
- Turn DNSSEC on or off at the provider, as `dnssec` gives.
- `sync` must be idempotent. The panel can send the same zone again.

The records have the form of the panel. `name` is `@` or a name relative to the zone. `value`
of an MX, CNAME or NS record is a host name with no dot at the end. `value` of an SRV record is
`<weight> <port> <target>`, and `priority` has its priority. `value` of a CAA record is
`<flags> <tag> "<value>"`. `value` of a TXT record has no quotation marks.

- `proxied` is in each record only when the provider has `"proxy": true`. It is `true` or
  `false` for an A, AAAA or CNAME record, and `null` for the other types. The panel is the
  source of the setting. Set the proxy at the provider as `proxied` gives. A proxied record
  keeps its `ttl` in the panel. The provider can use a different TTL for it.
- `value` of a DS record is `<key tag> <algorithm> <digest type> <digest>`. The digest is in
  upper case.
- `value` of a TLSA record is `<usage> <selector> <matching type> <data>`. The data is in lower
  case.
- `value` of an HTTPS or SVCB record is `<target> <SvcParams>`, and `priority` has the
  SvcPriority. The target is `.` or a host name with no dot at the end. The SvcParams have no
  quotation marks, and they are in the order of their key numbers, for example
  `. alpn=h3,h2 ipv4hint=203.0.113.10`. With the priority 0, `value` has only the target.

Refer to [dns.md](dns.md#record-types) for the rules of each type.

The answer to `records` uses the same form. Remove the quotation marks of the SvcParams, and
put them in the order of their key numbers. With `"proxy": true`, give `proxied` for each A,
AAAA and CNAME record. The panel copies these records to a zone that moves
to the provider. It does not copy the NS records of the zone itself, a record of a type that the
panel does not have, or a record that is not valid. The user sees the records that the panel did
not copy. When `proxied` is `true` for a record that the zone has already, the panel turns on
the proxy of that record. When it is `true` for a name of a website, the panel turns on the
proxy of the records of the website.

### Errors

To refuse an operation, answer with a status from 400 to 599 and a JSON body:

```json
{ "error": "Cloudflare refused the API token. Make a token with the permissions Zone: Read and DNS: Edit." }
```

The panel shows `error` to the user, with up to 300 characters. Write it for the user, and do
not put a secret in it. When the answer has no `error`, the panel shows a general message. The
panel writes the details to its log, and never shows the address of the plugin.

### The attempts of the panel

A queue worker of the panel sends `sync` after each change of the zone. When `sync` fails, the
zone has the status **Failed**, and the provider continues to answer with the records that it
had before. The panel tries again after 1 minute, 5 minutes, 30 minutes and 2 hours. After
that, the hourly command `cloudfactory:check-dns` tries again each hour. A change of the credentials of the
account also sends the zones again.

### A zone that moves to a provider

When a zone moves from the DNS servers of the panel to a provider, the DNS servers of the panel
continue to answer for the zone. This is the handover. The handover stops two days after the
public DNS stops showing the name servers of the panel for the domain. Thus the domain
continues to work while the new name servers go through the DNS.

## Server providers

A plugin can create servers at a cloud provider, for example Hetzner Cloud. An administrator
selects the account, the location, the server type and the image in the panel. Then the panel
does these steps:

1. It makes a join token for the new server. The token works one time, for 60 minutes.
2. It makes the cloud-init user data. The user data is a shell script that installs
   Cloudfactory and joins the panel with the token.
3. It sends `create` to the plugin. The plugin makes the server at the provider with the user
   data.
4. It asks the plugin for the state of the server each minute, until the agent of the server
   joins the panel.

The panel keeps the record of each server. The plugin keeps no data. For the steps in the
panel, refer to [installation.md](installation.md#create-a-server-at-a-provider).

The project has plugins for these providers. They have no dependencies. Use one as a start for
a different provider.

- [DigitalOcean](../plugins/server-digitalocean/README.md)
- [Hetzner Cloud](../plugins/server-hetzner/README.md)
- [Vultr](../plugins/server-vultr/README.md)

Only administrators use the server providers. A team member of an administrator needs the
scope `servers:read` to see the accounts and the new servers. The scope `servers:write` is
necessary to add, change or remove an account, to read the catalogue, and to create or remove
a server.

### The manifest of a server provider

```json
"serverProviders": [
  {
    "id": "hetzner",
    "name": "Hetzner",
    "path": "/servers/hetzner",
    "credentials": [
      { "id": "apiToken", "label": "API token", "secret": true, "hint": "An API token of the Hetzner Cloud project for the new servers, with the permission Read & Write." },
      { "id": "projectId", "label": "Project ID", "optional": true }
    ]
  }
]
```

| Key | Rule |
| --- | ---- |
| `id` | Lower-case letters, digits and `-`. 1 to 40 characters. Unique in the manifest. |
| `name` | The name that users see, for example in **Creating at Hetzner**. Up to 40 characters. |
| `path` | The path that gets the requests of the provider. |
| `credentials` | Up to 10 fields that the administrator fills in to add an account. `id` has letters and digits, and starts with a letter. `label` has up to 60 characters. `hint` has up to 200 characters. |

A field with `"secret": true` is a secret, for example an API token. The panel keeps all the
credentials encrypted. It never shows a secret again. It shows the other fields to the
administrators. A field with `"optional": true` can be empty.

The panel refuses an upgrade that removes a provider that server provider accounts use. It
also refuses to remove a plugin while server provider accounts use it. Remove the accounts
first.

A server provider needs no scope, because the panel sends the data in the request. The plugin
does not use the API of the panel.

### The contract cf-server-provider/1 (trial)

The contract is a trial. It can change in a later release.

The panel sends `POST` to the path of the provider, with the headers of an event (refer to
[The request](#the-request)). `Cloudfactory-Event` is `server.provider`. Check the signature
of each request (refer to [Check the signature](#check-the-signature)).

```json
{
  "id": "01jefq6m2w8r4c0vk3t5y7z9ab",
  "contract": "cf-server-provider/1",
  "provider": "hetzner",
  "operation": "create",
  "credentials": { "apiToken": "...", "projectId": "1234567" },
  "server": {
    "reference": "01jefq6kz0d3x5n7p9r1t3v5w7",
    "name": "web-4",
    "location": "nbg1",
    "serverType": "cx32",
    "image": "debian-13",
    "sshKeys": ["4711001"],
    "userData": "#!/bin/sh\n# Cloudfactory: installs Cloudfactory on this server and joins the panel ..."
  },
  "createdAt": "2026-12-06T10:42:07+00:00"
}
```

The panel sends each request one time, with a new `id`. Refuse a request with an `id` that you
received before. The panel does not try again in the same request. Refer to
[The attempts of the panel for a server](#the-attempts-of-the-panel-for-a-server).

`credentials` has the values of the fields of the manifest. An optional field with no value is
not in the object.

| Operation | `server` | Time | Answer |
| --------- | -------- | ---- | ------ |
| `verify` | `null` | 15 s | `{"account": "Example Ltd"}`. `account` is a name for the account at the provider, or `null`. |
| `catalogue` | `null` | 30 s | The locations, the server types, the images and the SSH keys of the account. |
| `create` | `{"reference", "name", "location", "serverType", "image", "sshKeys", "userData"}` | 30 s | `{"server": {...}}`: the new server. |
| `status` | `{"reference", "id"}` | 15 s | `{"server": {...}}`, or `{"server": null}` when the provider does not have the server. |
| `remove` | `{"reference", "id"}` | 30 s | `{}`. The server is not at the provider now, or the provider deletes it. |

`reference` is the ID of the server in the panel: 26 lower-case letters and digits (a ULID).
`id` is the ID of the server at the provider, or `null` when the panel does not know it.

The answers of `create` and `status` give a server with these keys:

| Key | Value |
| --- | ----- |
| `id` | The ID of the server at the provider. |
| `state` | `starting`, `running`, `off`, `removing` or `unknown`. The panel makes each other value `unknown`. |
| `addresses` | The public IP addresses of the server. The panel keeps up to 8 valid addresses. It ignores `0.0.0.0` and `::`. |
| `consoleUrl` | Optional. A link to the server in the console of the provider. The panel keeps the link only when it starts with `https://` and has up to 300 characters. |

An ID at the provider has letters, digits, `.`, `_`, `:` and `-`, with 1 to 100 characters.
This applies to the IDs of servers, locations, server types, images and SSH keys. An integer ID
is also correct. The panel makes it a string. The panel ignores the keys that the contract does
not have.

#### The operation verify

The panel sends `verify` when an administrator adds an account or changes its credentials.
Check the credentials with a request to the provider that does not change data.

```json
{ "account": null }
```

When `verify` fails, the panel does not keep the credentials. It shows the error under the last
field of the credentials. The panel keeps up to 100 characters of `account`, and shows them
under the name of the account.

#### The operation catalogue

The dialog **Create a server at a provider** shows only the choices of the catalogue of the
selected account. The panel sends `catalogue` when it does not keep a catalogue of the account.
The panel also uses the catalogue to check the choices of `create`.

```json
{
  "currency": "EUR",
  "locations": [
    { "id": "nbg1", "name": "Nuremberg", "country": "DE" },
    { "id": "hel1", "name": "Helsinki", "country": "FI" }
  ],
  "serverTypes": [
    {
      "id": "cx32",
      "name": "CX32",
      "cpus": 4,
      "memoryBytes": 8589934592,
      "diskBytes": 85899345920,
      "architecture": "x86-64",
      "locations": ["nbg1", "hel1"],
      "prices": [
        { "location": "nbg1", "monthly": 6.8, "hourly": 0.0109 },
        { "location": "hel1", "monthly": 6.8, "hourly": 0.0109 }
      ]
    }
  ],
  "images": [
    { "id": "debian-13", "name": "Debian 13", "os": "debian", "version": "13", "architectures": ["x86-64", "arm64"] }
  ],
  "sshKeys": [
    { "id": "4711001", "name": "Admin laptop", "fingerprint": "b7:2f:4e:91:0c:5a:66:d3:18:a2:7b:e0:39:c4:f1:85" }
  ]
}
```

The four lists are necessary. A list can be empty. Without a list, the panel shows "The plugin
of Hetzner gave no catalogue."

| Key | Rule |
| --- | ---- |
| `currency` | The currency of the prices: three capital letters (ISO 4217), or `null`. |
| `locations` | `id`, `name` and `country`. `country` is a code of two letters (ISO 3166-1), or `null`. |
| `serverTypes` | `id`, `name`, `cpus`, `memoryBytes`, `diskBytes`, `architecture`, `locations` and `prices`. `cpus`, `memoryBytes` and `diskBytes` are integers. `diskBytes` is `0` when the provider does not give the size of the disk. `architecture` is `x86-64` or `arm64`. `locations` has the IDs of the locations that offer the type. |
| `serverTypes[].prices` | Optional. Each price has `location` (the ID of a location, or `null` for all locations), `monthly` and `hourly`. `monthly` is a number from 0 to 1 000 000. `hourly` is a number, or `null`. |
| `images` | `id`, `name`, `os`, `version` and `architectures`. `os` is the name of the system in lower-case letters, for example `debian` or `ubuntu`. `version` has digits and dots, for example `13` or `26.04`. `architectures` has `x86-64`, `arm64` or the two values. |
| `sshKeys` | `id`, `name` and `fingerprint`. `fingerprint` can be `null`. |

The panel ignores these entries:

- A server type with less than 1 GB of memory (1 073 741 824 bytes), or with a disk of less
  than 20 GB (21 474 836 480 bytes). A disk of `0` is correct.
- A server type with a different architecture, or with no location of the list `locations`.
- An image of a system that the installation script does not support. Only Debian 13 (`debian`
  and `13`) and Ubuntu 26.04 LTS (`ubuntu` and `26.04`) are correct.
- An image with no architecture of the panel.
- A price for a location that is not in the list `locations`.
- An entry with an ID that is not correct, and an entry with the ID of an earlier entry.

The panel keeps the first 100 locations, 500 server types, 100 prices for each type, 500 images
and 100 SSH keys. It keeps up to 100 characters of each name. An entry with no name gets its
ID as its name. The panel puts the server types in the order of their lowest price, and the
types with no price at the end.

Give the price of the server type only, with no tax. The dialog tells the administrator that
the provider can charge more, for example for an IPv4 address.

The panel keeps the catalogue for 10 minutes. **Try again** in the dialog asks the plugin
again. In the API, use `GET /v1/server-provider-accounts/{id}/catalogue?fresh=1`. A change of
the credentials removes the catalogue that the panel keeps.

#### The operation create

The panel sends `create` one time for each server. Do these steps:

1. Look for a server with the reference at the provider. If the server exists, give that
   server. Do not make a second server.
2. Make the server with `name`, `location`, `serverType`, `image` and `sshKeys`. Use `name` as
   the name of the server at the provider.
3. Give `userData` to the provider as the cloud-init user data. Do not change the script.
   Encode it when the provider needs it, for example in Base64.
4. Keep the reference with the server at the provider, for example in a label or a tag. Then
   `status` and `remove` can find the server with no ID.
5. Give the server a public IP address. The new server connects to the panel on port 443, and
   the panel connects to the agent on port 7443.
6. Start the server.
7. Give the server in the answer. Do not wait until the server runs.

```json
{
  "server": {
    "id": "61822743",
    "state": "starting",
    "addresses": ["203.0.113.143", "2001:db8:4b2e::1"],
    "consoleUrl": "https://console.hetzner.com/projects/1234567/servers/61822743/overview"
  }
}
```

`sshKeys` has the IDs of SSH keys from the catalogue, or no ID. With no SSH key, some providers
make a root password. Do not give it to the panel.

The status of the answer tells the panel if the provider made a server:

| Answer to `create` | What the panel does |
| ------------------ | ------------------- |
| A status from 200 to 299 with a correct server | It keeps the ID, the state, the addresses and the console link. The server waits for its agent. |
| 400, 401, 403, 404, 413 or 422 | The provider made no server. The panel removes the record of the server and its join token. It shows the error in the dialog. |
| No request, because the host name of the plugin has no address or the panel refuses the address | The provider made no server. The panel removes the record and the token, and shows "The panel cannot connect to the address of the plugin of Hetzner. The log of the panel has the details." |
| A different status, for example 409, 429, 500 or 502, no answer in 30 seconds, or no correct server | The panel does not know if the provider made a server. It keeps the record and shows a warning. One minute later, it sends `status` with the reference and no ID. |

Answer with 422 only when you are sure that the provider made no server. When the provider does
not answer, answer with 502.

#### The operation status

The panel sends `status` for each server that waits for its agent. When `id` is `null`, find
the server by its reference.

```json
{ "server": { "id": "61822743", "state": "running", "addresses": ["203.0.113.143", "2001:db8:4b2e::1"], "consoleUrl": "https://console.hetzner.com/projects/1234567/servers/61822743/overview" } }
```

Give `{"server": null}` when the provider does not have the server. Also give `null` when the
server with the ID does not have the reference. An answer with no `server` is an error.

#### The operation remove

The panel sends `remove` when an administrator removes a server and selects
**Also delete the server at Hetzner**. Delete the server, and answer with `{}`.

- When the provider does not have the server, answer with `{}`.
- When `id` is `null`, delete each server with the reference.
- Do not delete a server that does not have the reference. Give an error.
- Do not wait until the provider has deleted the server.

For a server that did not join, the panel stops the join token before it sends `remove`. Thus
no agent can join while the provider deletes the server. When `remove` fails, the panel shows
the error and keeps the server. A server that did not join then has the state `failed`, because
its token does not work now.

### Errors of a server provider

To refuse an operation, answer with a status from 400 to 599 and a JSON body:

```json
{ "error": "Hetzner refused the API token. Make a token with the permission Read & Write in the project of the new servers." }
```

The panel shows `error` to the administrator, with up to 300 characters. Write it for the
administrator. Do not put a secret, a token or the user data in it. When the answer has no
`error`, the panel shows "The plugin of Hetzner did not answer. Try again later." The panel
writes the details to its log, and never shows the address of the plugin. The log never gets
the request, because the request has the credentials and the user data.

For `create`, the status of the error tells the panel if the provider made a server. Refer to
[The operation create](#the-operation-create).

### The attempts of the panel for a server

| Operation | When the panel sends it | When it fails |
| --------- | ----------------------- | ------------- |
| `verify` | An administrator adds an account, or changes its credentials. | The panel does not keep the credentials. |
| `catalogue` | The dialog needs the catalogue of an account, and the panel does not keep it. The panel keeps the answer for 10 minutes. | The dialog shows the error and **Try again**. |
| `create` | An administrator creates a server. | Refer to [The operation create](#the-operation-create). |
| `status` | Each minute, for each server that waits for its agent. | The panel shows a warning, and asks again one minute later. |
| `remove` | An administrator removes a server, and selects **Also delete the server at Hetzner**. | The panel shows the error, and keeps the server. A server that did not join gets the state `failed`. |

The command `cloudfactory:check-provider-servers` sends `status`. The scheduler of the panel
runs it each minute. Each run checks up to 100 servers, and each server at most one time in 50
seconds. The panel stops sending `status` when the server joins or fails.

The record of a server has one of these states:

| State | Meaning |
| ----- | ------- |
| `creating` | The panel sent `create`, and has no ID at the provider yet. |
| `joining` | The provider has the server. The panel waits for its agent. |
| `joined` | The agent joined the panel with the token. The record goes with the server. |
| `failed` | The server did not join. Its join token does not work now. |

The answer to `status` can change the state:

- A server: the panel keeps the state, the addresses and the console link, and removes a
  warning. The state is `joining`.
- `{"server": null}`, and the panel has no ID: for 5 minutes after `create`, the panel waits.
  After that, the server fails with "Hetzner did not make the server. Delete it here, and try
  again."
- `{"server": null}`, and the panel has the ID: the server fails with "The server is not at
  Hetzner now. Somebody deleted it there."

60 minutes after `create`, a server that did not join fails. The panel stops its join token. The
server continues to run at the provider. The panel does not delete it.

A server also fails at once when its agent tries to join, but the panel has a different server
with its name now. The agent does not try again. The error is "The server tried to join, but
the panel has a different server with the name web-4 now. Remove the server, and create it
again with a different name."

### Security of a server provider

- The panel keeps the credentials of an account encrypted. The API never gives a secret back.
  Only the plugin of the provider gets the credentials, in a signed request.
- The user data has the join token of the new server. Only the plugin, the provider and the new
  server get it:
  - The panel keeps only the SHA-256 hash of the token. The panel never puts the token or the
    user data in a log entry, a stack trace, a queued job, the cache or the delivery list of a
    plugin. The API never gives them.
  - The token works one time, for 60 minutes. When the server fails, or when an administrator
    removes it, the token stops at once.
  - The token stays in the user data after `create`. The metadata service of the provider
    gives the user data to the server for the life of the server. Some providers also show
    the user data in their console, for example Vultr. On the server, cloud-init keeps copies
    in `/var/lib/cloud/instance/`, which only root can read. This is acceptable, because the
    token has no use after the join or after 60 minutes. The websites on the server cannot
    connect to the metadata service: the firewall refuses link-local addresses. Refer to
    [Connections from the websites](installation.md#connections-from-the-websites).
  - A machine that joins with the token gets the name and the roles that the administrator
    selected, and the group and the location of the token. The panel ignores the name and the
    roles of the join request.
- Give the plugin of a server provider an address with `https://`. The requests have the
  credentials and the user data with the join token. The developer mode permits an address with
  `http://` (refer to [The developer mode](#the-developer-mode)). Use such an address only for
  tests with a fake provider, not with a real account.
- Send the user data only to the provider. Do not keep it, and do not write it to a log.
  Remove the API token, the user data and each join token (`cfj_...`) from each error text and
  from your log.
- A person with the token can join a different machine in place of the new server, until the
  agent of the server uses the token. Thus install a plugin of a server provider only from a
  publisher that you trust, and keep the account at the provider safe.
- The API token at the provider controls all the servers of its project or account. Tell the
  administrator to use a project only for the servers of the panel. Delete only a server with
  the reference of the panel.
- Do not give a root password to the panel. The panel keeps only the keys of the contract.
- Do not use a credential as an address. If your plugin must connect to an address from a
  credential, obey the rules of
  [Zones at an external DNS provider](security.md#zones-at-an-external-dns-provider).
- The panel reads each answer only as data, and checks each value before it keeps it. It
  refuses the same addresses as for an event (refer to
  [Addresses that the panel refuses](#addresses-that-the-panel-refuses)). It does not follow a
  redirect, and it reads up to 256 KB of an answer.
- The token of a plugin cannot add, change or remove an account, read the catalogue, or create
  or remove a server. The panel answers "A plugin cannot make this request." Thus a plugin
  cannot get a join token in this way.
- The provider charges for a new server from `create`, also when the server does not join. At
  most 10 new servers that did not join can count at the same time. A server counts from
  `create` until it joins, until the provider deletes it at the request of the panel, or until
  60 minutes after `create`. A server that an administrator removes only from the panel
  continues to count for this time, because it continues to run at the provider. The API also
  accepts only 10 requests to create a server in one minute from each user.

## Security

Refer to [security.md](security.md#plugins).

## Runtimes and database engines

A [pack](packs.md) adds a website runtime, for example Go, or a database engine, for example
MySQL, with no new agent code. A publisher signs the pack, and an administrator installs it on
the **Packs** page. The panel sends the pack to each web server. Refer to
[packs.md](packs.md). A database pack obeys the database contract `cf-database/1`
([packs.md](packs.md#the-database-contract-cf-database1)).

The built-in engines have two switches for a trial. The two switches are off by default. With
no switch, the agent operates as in the previous release.

| Setting in `/etc/cloudfactory/agent.json` | Effect |
| --- | --- |
| `"valkeyBackups": true` | The backups of the websites include their Valkey databases. |
| `"manageTrial": true` | The agent asks the MariaDB image for the sizes of its databases with `/cf/manage`. |

After you change a setting, restart the agent: `systemctl restart cf-agent`. The agent
reports its runtimes, its packs and the switches that are on (`runtimes`, `packs` and
`features` in the report).

### Valkey backups

With `valkeyBackups`, root dumps each Valkey database of a website with `SCAN`, `DUMP` and
`PEXPIRETIME`. A restore empties the database number, then loads each key with
`RESTORE ... ABSTTL`. The other database numbers do not change. The panel puts a Valkey
database in a backup only when the agent of its server reports `valkey-backups`.

`SCAN` is not one point in time. A key that the website changes during the dump has the
value from before or after the change. This is correct for caches, sessions and queues.

### The management contract cf-database/1 (trial)

The image of a database pack has the program `/cf/manage` with all operations of
`cf-database/1` (refer to [packs.md](packs.md#the-database-contract-cf-database1)). The image
of the built-in MariaDB engine has the program too, with three operations only. The agent
runs:

```sh
podman exec -i <container> /cf/manage <operation>
```

The operation reads one JSON object on stdin and writes one JSON object on stdout. An exit
code that is not 0 is an error. The MariaDB image has these operations:

| Operation | Answer |
| --- | --- |
| `describe` | `{"contract":"cf-database/1","engine":"mariadb","version":"...","operations":[...]}` |
| `ready` | `{"ready":true}` when the server accepts TCP connections |
| `sizes` | `{"sizes":[{"name":"...","bytes":N}]}` |

In the trial, the agent uses only `sizes` of the MariaDB image. When the answer is not valid,
the agent uses its own query. The agent always uses its own commands for the other tasks of
the built-in engines.
