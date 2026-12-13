# DigitalOcean servers plugin

This plugin creates servers (Droplets) at DigitalOcean with the DigitalOcean API. Each new
Droplet installs Cloudfactory with cloud-init and joins the panel. The panel keeps the record of
each server. The plugin keeps no data.

The plugin uses the contract `cf-server-provider/1` (trial). Refer to
[docs/plugins.md](../../docs/plugins.md#server-providers). For the steps in the panel, refer to
[Create a server at a provider](../../docs/installation.md#create-a-server-at-a-provider).

| File | Function |
| ---- | -------- |
| `plugin.json` | The manifest. It has the provider `digitalocean` and its credentials. |
| `server.mjs` | The server. It checks the signature of each request and refuses a request that it received before. |
| `digitalocean.mjs` | The operations `verify`, `catalogue`, `create`, `status` and `remove` with the DigitalOcean API. |
| `Containerfile` | The image of the plugin, to run it in the panel. |
| `test/` | The tests. Run `node --test test/*.test.mjs`. |

The plugin needs Node.js 22. It has no dependencies.

## What the plugin does at DigitalOcean

- `verify` reads the Droplets with the tag `cloudfactory`. This checks that DigitalOcean accepts
  the token, and that the token can read Droplets and tags.
- `catalogue` gives the regions, the sizes, the distribution images and the SSH keys of the
  account. The plugin sends the four requests to DigitalOcean at the same time.
- `create` makes the Droplet with the name, the region, the size, the image, the SSH keys and
  the user data of the panel. The Droplet starts immediately. The plugin asks for an IPv4
  address and an IPv6 address.
- Each new Droplet gets two tags: `cloudfactory`, and `cloudfactory-reference:` with the
  reference of the panel.
- `create` first looks for a Droplet with the tag of the reference. When the Droplet exists, the
  plugin gives that Droplet, and does not make a second Droplet.
- Before `create` makes the Droplet, it makes the two tags with `POST /v2/tags`. A tag that
  exists already is not an error. Thus a token with no scope `tag:create` fails before
  DigitalOcean makes a Droplet.
- When DigitalOcean gives the new Droplet with no tag of the reference, `create` answers 502
  with the ID of the Droplet. The panel then does not keep a server that `status` cannot find.
- DigitalOcean permits two Droplets with the same name. Only the tag of the reference identifies
  the Droplet of the panel.
- `create` does not wait until the Droplet is ready. A new Droplet has no IP address yet. The
  panel asks for the state of the Droplet each minute with `status`, and `status` gives the
  addresses.
- The addresses are the public IPv4 and IPv6 addresses of the Droplet. The plugin does not give
  the private addresses.
- The plugin does not install the monitoring agent of DigitalOcean. DigitalOcean installs its
  Droplet agent for the web console.
- The prices are in US dollars, without tax. They are the same in all regions. DigitalOcean
  charges for a Droplet also when the Droplet is off.
- DigitalOcean gives no country for a region. The plugin finds the country from the start of the
  slug of the region, for example `fra` in `fra1`. A new region with different letters has no
  country.
- The catalogue has only the regions and the sizes that are available now, and no GPU size. A
  region offers a size only when the region and the size both give it.
- The catalogue has the distribution images with a slug, for example `debian-13-x64`. The panel
  shows only Debian 13 and Ubuntu 26.04 LTS.
- The panel links to each Droplet in the control panel of DigitalOcean.
- `remove` deletes only a Droplet with the tag of the reference. For a Droplet with no such tag,
  the plugin gives an error and does not delete the Droplet. DigitalOcean keeps the volumes, the
  snapshots and the reserved IP addresses of the Droplet.
- `remove` does not wait until DigitalOcean deleted the Droplet.

## Errors

For `create`, the status 422 tells the panel that DigitalOcean made no Droplet. The status 502
tells the panel that the plugin does not know. The panel then looks for the Droplet with its
reference.

| Error at DigitalOcean | Answer to the panel |
| --------------------- | ------------------- |
| `unauthorized` (401) | 422: DigitalOcean refused the API token. |
| A message with "droplet limit" (403 or 422) | 422: The DigitalOcean account has no room for a new Droplet. |
| `forbidden` (403) | 422: The API token cannot do this. The answer has the scopes that the token needs, and the message of DigitalOcean. |
| `unprocessable_entity` (422) on `create`, for a size, a region or an image that DigitalOcean cannot use | 422: DigitalOcean cannot make a Droplet of the size in the region, or with the image. The answer has the message of DigitalOcean. |
| `too_many_requests` (429) | 422 for `create`, because DigitalOcean did not accept the request. 502 for the other operations. |
| Another 4xx status | 422: DigitalOcean refused the request, with the message and the ID of the error. |
| A 5xx status, no answer in 8 seconds, or an answer that is not JSON | 502: DigitalOcean did not answer. |
| A new Droplet with no tag of the reference, on `create` | 502: DigitalOcean made the Droplet, but did not give it the tag of the reference. The answer has the ID of the Droplet. |

The plugin stops each request to DigitalOcean after 8 seconds. `create` sends three requests
one after the other. The panel waits 30 seconds for the answer to `create`.

DigitalOcean accepts 250 requests in one minute and 5000 requests in one hour for each token.
It accepts only 10 requests for the SSH keys in one minute. The panel keeps the catalogue for 10
minutes when you open the dialog again. But each **Try again** in the dialog asks DigitalOcean
for the SSH keys again. When the dialog shows "DigitalOcean refused too many requests", wait
one minute. Then select **Try again**.

## Make an API token

1. In the DigitalOcean control panel, go to **API > Tokens**.
2. Select **Generate New Token**.
3. Enter a name for the token.
4. Select an expiration.
5. Select **Full Access**, or select **Custom Scopes** and give the scopes of the list below.
6. Select **Generate Token**.
7. Copy the token. DigitalOcean shows it only one time.

A token with custom scopes needs these scopes:

- `droplet:create`, `droplet:read` and `droplet:delete`
- `regions:read`
- `sizes:read`
- `image:read`
- `ssh_key:read`
- `tag:create` and `tag:read`

A token with **Read Only** access passes the check of the account in the panel. The first
`create` then fails with the error "The API token cannot do this".

When the token expires, the panel cannot create, check or remove Droplets. Make a new token.
Then enter it in the account in the panel.

## Run the plugin

1. Sign the manifest with your key:

   ```sh
   cosign sign-blob --yes --key cosign.key --output-signature plugin.json.sig plugin.json
   ```

2. In the panel, add `cosign.pub` in **Plugins > Trusted keys**.
3. Install the plugin with the address of the server. Put the server behind HTTPS.

   ```sh
   cf plugins install --manifest plugin.json --address https://server-digitalocean.example.net
   ```

4. Start the server with the webhook secret from the install:

   ```sh
   CF_WEBHOOK_SECRET=whsec_... PORT=8080 node server.mjs
   ```

| Variable | Value |
| -------- | ----- |
| `CF_WEBHOOK_SECRET` | The webhook secret from the install. Necessary. |
| `PORT` | The port of the server. The default is 8080. |
| `DIGITALOCEAN_API` | The address of the DigitalOcean API. For tests only. |

To run the plugin in the panel, use `Containerfile`. Refer to
[Run the plugin in the panel](../dns-cloudflare/README.md#run-the-plugin-in-the-panel) in the
Cloudflare DNS plugin. The steps are the same.

## Security

- A token with full access controls all the resources of its team. Use a team only for the
  servers of the panel.
- Custom scopes limit the token to Droplets, regions, sizes, images, SSH keys and tags. But the
  token can still create and delete each Droplet of its team. Use custom scopes in addition to
  a separate team, not in place of it.
- The plugin gets the API token in each request from the panel. It does not keep the token
  and does not write it to the log.
- The plugin gets the user data of each new Droplet. The user data has a join token for that
  Droplet. The token works one time, for 60 minutes. The plugin sends the user data only to
  DigitalOcean. It does not keep it and does not write it to the log.
- The plugin removes the API token, the user data, each line of the user data, each join token
  and each text that looks like a token of DigitalOcean (`dop_v1_...`) from its error texts and
  from its log. Then it cuts each error text to 300 characters.
- Give the plugin an address with `https://`. The requests have the API token and the user
  data. The developer mode of the panel permits an address with `http://`. Use it only for
  tests with a fake DigitalOcean API.
- The plugin refuses a request with a signature that is not correct, or that is older than 5
  minutes. It also refuses a request with an ID that it received before.
- No credential is an address. The plugin sends requests only to the DigitalOcean API.
- Install the plugin only from a source that you trust. Refer to
  [Security of a server provider](../../docs/plugins.md#security-of-a-server-provider).

## Tests

The tests use a fake DigitalOcean API. The plugin follows the
[DigitalOcean API reference](https://docs.digitalocean.com/reference/api/reference/).

Not tested on a real account. These items are not in the API reference, and are not confirmed:

- The exact messages of DigitalOcean for a size, a region or an image that it cannot use. The
  plugin looks for "not available", "unavailable", "invalid" or "capacity" in the message.
- The country of each region. DigitalOcean gives no country. The plugin uses the letters at the
  start of the slug.
- That each region accepts a Droplet with IPv6.
- The message for the Droplet limit. The plugin looks for "droplet limit" in the message.
- The answer to `GET /v2/droplets?tag_name=...` for a tag that does not exist yet. The plugin
  accepts an empty list and 404.
- The answer to `POST /v2/tags` for a tag that exists. The plugin accepts a status from 200 to
  299, and 409 or 422 with "exists" in the message.
- That DigitalOcean makes no Droplet when it cannot put the tags on the Droplet. The plugin makes
  the tags before the Droplet, so that a token with no scope `tag:create` fails first.
- That the answer to `POST /v2/droplets` has the tags of the new Droplet. For a list of tags with
  no tag of the reference, the plugin answers 502. The panel then looks for the Droplet with
  `status`.
- The form of the link to a Droplet in the control panel:
  `https://cloud.digitalocean.com/droplets/<ID>`.
