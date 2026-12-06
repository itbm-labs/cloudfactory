# Cloudflare DNS plugin

This plugin sends the DNS zones of the panel to Cloudflare. The panel keeps the records. After
each change, the panel sends the full zone to the plugin, and the plugin makes the zone at
Cloudflare the same. The plugin keeps no data.

The plugin uses the contract `cf-dns-provider/1`. Refer to
[docs/plugins.md](../../docs/plugins.md#dns-providers).

| File | Function |
| ---- | -------- |
| `plugin.json` | The manifest. It has the provider `cloudflare`, its proxy (`"proxy": true`) and its credentials. |
| `server.mjs` | The server. It checks the signature of each request and refuses a request that it received before. |
| `cloudflare.mjs` | The operations `verify`, `records`, `sync` and `remove` with the Cloudflare API. |
| `test/` | The tests. Run `node --test test/*.test.mjs`. |

The plugin needs Node.js 22. It has no dependencies.

## What the plugin changes at Cloudflare

- The plugin changes only the record types in `types` of `plugin.json`: all the record types
  of the panel. Records of other types, for example SSHFP, do not change.
- The plugin sends SRV, CAA, DS, TLSA, HTTPS and SVCB records as data fields (`data`).
  Cloudflare shows the SvcParams of an HTTPS or SVCB record in quotation marks, for example
  `alpn="h3,h2"`. The panel keeps them with no quotation marks.
- The NS records of the zone itself do not change. Cloudflare keeps them.
- The panel is the source of the proxy setting of each A, AAAA and CNAME record. The plugin
  sends `proxied` with each of these records. When someone changes the proxy setting at
  Cloudflare, the next sync changes it back to the setting of the panel.
- A proxied record gets the TTL `1` (automatic) at Cloudflare. The panel keeps its own TTL for
  the record, and uses it again when the proxy is off. The compare does not see a difference
  between the two TTLs, so a sync with no changes does not change a proxied record.
- When the value of a record changes, the plugin changes the record of the same name and type
  at Cloudflare. Thus the record keeps its comment.
- An HTTPS or SVCB record with a parameter that the panel does not take, for example
  `dohpath`, does not change. The records of the panel with the same name and type go next to
  it.
- The plugin sends the changes with the batch endpoint of Cloudflare, in parts of 200 changes.
  Each part is one transaction at Cloudflare.
- A TTL that is longer than one day becomes one day, because Cloudflare does not accept more.
  The TTL "automatic" of Cloudflare is 300 seconds in the panel.
- The operation `records` gives `proxied` for each A, AAAA and CNAME record. When a zone moves
  to Cloudflare, the panel keeps the proxy setting of each record that it copies. When the zone
  has the record already, or the record is for a website, the panel only turns the proxy on.
- When the zone is not at Cloudflare and the account has an account ID, the plugin adds the
  zone. Without an account ID, add the zone at Cloudflare first.
- When DNSSEC is on in the panel, the plugin turns on DNSSEC at Cloudflare and gives the DS
  record to the panel.

## Make an API token

1. At Cloudflare, go to **My Profile > API Tokens**, and select **Create Token**.
2. Use **Create Custom Token**.
3. Give the permissions **Zone: Read** and **DNS: Edit**.
4. To let the panel add and remove zones, also give **Zone: Edit**.
5. In **Zone Resources**, select the zones, or all zones of the account.
6. Select **Continue to summary**, and then **Create Token**.

To add zones, the panel also needs the account ID. The ID is on the overview page of each zone
at Cloudflare.

## Run the plugin

1. Sign the manifest with your key:

   ```sh
   cosign sign-blob --yes --key cosign.key --output-signature plugin.json.sig plugin.json
   ```

2. In the panel, add `cosign.pub` in **Plugins > Trusted keys**.
3. Install the plugin with the address of the server. Put the server behind HTTPS.

   ```sh
   cf plugins install --manifest plugin.json --address https://dns-cloudflare.example.net
   ```

4. Start the server with the webhook secret from the install:

   ```sh
   CF_WEBHOOK_SECRET=whsec_... PORT=8080 node server.mjs
   ```

The provider Cloudflare is now in the card **External DNS providers** on the **DNS** page.
`GET /health` gives `{"ok":true}` for a health check.

| Variable | Value |
| -------- | ----- |
| `CF_WEBHOOK_SECRET` | The webhook secret from the install. Necessary. |
| `PORT` | The port of the server. The default is 8080. |
| `CLOUDFLARE_BATCH_SIZE` | The number of changes in one batch. The default is 200, the limit of the free plan. A paid plan accepts more. |
| `CLOUDFLARE_API` | The address of the Cloudflare API. For tests only. |

## Run the plugin in the panel

1. Build and push the image:

   ```sh
   podman build -t ghcr.io/example/dns-cloudflare:1.0.0 -f Containerfile .
   podman push --digestfile digest ghcr.io/example/dns-cloudflare:1.0.0
   ```

2. Add the image to `plugin.json`, with the digest from the file `digest`:

   ```json
   "image": { "ref": "ghcr.io/example/dns-cloudflare:1.0.0", "digest": "sha256:...", "port": 8080 }
   ```

3. Sign the manifest again.
4. Install the plugin in the panel:

   ```sh
   cf plugins install --hosted --manifest plugin.json
   ```

The panel gives `CF_WEBHOOK_SECRET` to the container.

## Security

- The plugin gets the API token in each request from the panel. It does not keep the token
  and does not write it to the log.
- The plugin refuses a request with a signature that is not correct, or that is older than 5
  minutes. It also refuses a request with an ID that it received before.
- Give the token only the permissions of [Make an API token](#make-an-api-token), and only
  for the zones that the panel uses.
