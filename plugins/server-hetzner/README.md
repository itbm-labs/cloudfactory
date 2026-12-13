# Hetzner Cloud servers plugin

This plugin creates servers in Hetzner Cloud with the Hetzner Cloud API. Each new server
installs Cloudfactory with cloud-init and joins the panel. The panel keeps the record of each
server. The plugin keeps no data.

The plugin uses the contract `cf-server-provider/1` (trial). Refer to
[docs/plugins.md](../../docs/plugins.md#server-providers). For the steps in the panel, refer to
[Create a server at a provider](../../docs/installation.md#create-a-server-at-a-provider).

| File | Function |
| ---- | -------- |
| `plugin.json` | The manifest. It has the provider `hetzner` and its credentials. |
| `server.mjs` | The server. It checks the signature of each request and refuses a request that it received before. |
| `hetzner.mjs` | The operations `verify`, `catalogue`, `create`, `status` and `remove` with the Hetzner Cloud API. |
| `Containerfile` | The image of the plugin, to run it in the panel. |
| `test/` | The tests. Run `node --test test/*.test.mjs`. |

The plugin needs Node.js 22. It has no dependencies.

## What the plugin does at Hetzner

- `verify` reads the SSH keys of the project. This checks that Hetzner accepts the token.
- `catalogue` gives the locations, the server types, the system images and the SSH keys of the
  project. The plugin sends the five requests to Hetzner at the same time.
- `create` makes the server with the name, the location, the server type, the image, the SSH
  keys and the user data of the panel. The server starts immediately. It gets an IPv4 address
  and an IPv6 network.
- Each new server gets two labels: `managed-by=cloudfactory`, and `cloudfactory-reference` with
  the reference of the panel.
- `create` first looks for a server with the reference. When the server exists, the plugin
  gives that server, and does not make a second server.
- `create` does not wait until the server is ready. The panel asks for the state of the server
  each minute with `status`.
- With no SSH key, Hetzner gives a root password for the new server. The plugin does not give
  it to the panel. Use the console of Hetzner to sign in to such a server.
- The names of the servers are unique in a Hetzner project. Hetzner refuses a server with the
  name of a different server.
- The prices are the net prices, without VAT, in the currency of the Hetzner project. The price
  of a server type does not include the primary IPv4 address. Hetzner charges for it
  separately.
- The catalogue has no deprecated server type and no deprecated image. A location where a
  server type is deprecated does not offer that type.
- The panel links to each server in the Hetzner Console. The link needs the project ID. With no
  project ID, the link goes to the list of the projects.
- `remove` deletes only a server with the reference of the panel in its label. For a server
  with a different reference, the plugin gives an error and does not delete the server.
  Hetzner keeps the volumes of the server.
- `remove` does not wait until Hetzner deleted the server.

## Errors

For `create`, the status 422 tells the panel that Hetzner made no server. The status 502 tells
the panel that the plugin does not know. The panel then looks for the server with its
reference.

| Error at Hetzner | Answer to the panel |
| ---------------- | ------------------- |
| `unauthorized` (401) | 422: Hetzner refused the API token. |
| `forbidden` or `token_readonly` (403) | 422: The API token can only read. |
| `uniqueness_error` (409) on `create` | 422: Hetzner has a different server with the name. When that server has the reference of the panel, the plugin gives that server. |
| `resource_limit_exceeded` | 422: The Hetzner project has no room for a new server. |
| `placement_error` or `resource_unavailable` on `create` | 422: Hetzner has no free server of the type in the location. |
| `rate_limit_exceeded` (429) | 422 for `create`, because Hetzner did not accept the request. 502 for the other operations. |
| `locked` | 422 for `create`, 502 for the other operations: Hetzner runs an action on the server now. |
| `protected` | 422: Hetzner protects the server against deletion. |
| Another 4xx status | 422: Hetzner refused the request, with the message and the code of Hetzner. |
| A 5xx status, no answer in 10 seconds, or an answer that is not JSON | 502: Hetzner did not answer. |

The plugin stops each request to Hetzner after 10 seconds. The panel waits 30 seconds for the
answer to `create`.

## Make an API token

1. In the Hetzner Console, make a project for the servers of the panel.
2. Open the project.
3. Go to **Security > API tokens**, and select **Generate API token**.
4. Select the permission **Read & Write**.
5. Select **Generate API token**.
6. Copy the token. Hetzner shows it only one time.

A token with the permission **Read** passes the check of the account in the panel. The first
`create` then fails with the error "The API token can only read".

## Find the project ID

1. In the Hetzner Console, open the project.
2. Look at the address in the browser, for example
   `https://console.hetzner.com/projects/1234567/servers`.
3. The number after `/projects/` is the project ID. In this example, it is `1234567`.

Enter the project ID in the field **Project ID** of the account in the panel. This field is
optional.

## Run the plugin

1. Sign the manifest with your key:

   ```sh
   cosign sign-blob --yes --key cosign.key --output-signature plugin.json.sig plugin.json
   ```

2. In the panel, add `cosign.pub` in **Plugins > Trusted keys**.
3. Install the plugin with the address of the server. Put the server behind HTTPS.

   ```sh
   cf plugins install --manifest plugin.json --address https://server-hetzner.example.net
   ```

4. Start the server with the webhook secret from the install:

   ```sh
   CF_WEBHOOK_SECRET=whsec_... PORT=8080 node server.mjs
   ```

| Variable | Value |
| -------- | ----- |
| `CF_WEBHOOK_SECRET` | The webhook secret from the install. Necessary. |
| `PORT` | The port of the server. The default is 8080. |
| `HETZNER_API` | The address of the Hetzner Cloud API. For tests only. |

To run the plugin in the panel, use `Containerfile`. Refer to
[Run the plugin in the panel](../dns-cloudflare/README.md#run-the-plugin-in-the-panel) in the
Cloudflare DNS plugin. The steps are the same.

## Security

- The API token controls all the servers of its project. Use a project only for the servers of
  the panel.
- The plugin gets the API token in each request from the panel. It does not keep the token
  and does not write it to the log.
- The plugin gets the user data of each new server. The user data has a join token for that
  server. The token works one time, for 60 minutes. The plugin sends the user data only to
  Hetzner. It does not keep it and does not write it to the log.
- The plugin removes the API token, the user data, each line of the user data and each join
  token from its error texts and from its log. Then it cuts each error text to 300 characters.
- Give the plugin an address with `https://`. The requests have the API token and the user
  data. The developer mode of the panel permits an address with `http://`. Use it only for
  tests with a fake Hetzner API.
- The plugin refuses a request with a signature that is not correct, or that is older than 5
  minutes. It also refuses a request with an ID that it received before.
- No credential is an address. The plugin sends requests only to the Hetzner Cloud API.
- Install the plugin only from a source that you trust. Refer to
  [Security of a server provider](../../docs/plugins.md#security-of-a-server-provider).
