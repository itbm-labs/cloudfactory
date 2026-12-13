# Vultr servers plugin

This plugin creates servers at Vultr with the Vultr API v2. Each new server installs
Cloudfactory with cloud-init and joins the panel. The panel keeps the record of each server.
The plugin keeps no data.

The plugin uses the contract `cf-server-provider/1` (trial). Refer to
[docs/plugins.md](../../docs/plugins.md#server-providers). For the steps in the panel, refer to
[Create a server at a provider](../../docs/installation.md#create-a-server-at-a-provider).

| File | Function |
| ---- | -------- |
| `plugin.json` | The manifest. It has the provider `vultr` and its credential. |
| `server.mjs` | The server. It checks the signature of each request and refuses a request that it received before. |
| `vultr.mjs` | The operations `verify`, `catalogue`, `create`, `status` and `remove` with the Vultr API v2. |
| `Containerfile` | The image of the plugin, to run it in the panel. |
| `test/` | The tests. Run `node --test test/*.test.mjs`. |

The plugin needs Node.js 22. It has no dependencies.

## What the plugin does at Vultr

- `verify` reads one instance of the account. This checks that Vultr accepts the API key and
  the IP address of the plugin. The plugin also reads the name of the account. When the user of
  the key cannot read the account, the panel shows no name.
- `catalogue` gives the regions, the plans, the operating systems and the SSH keys of the
  account. The plugin sends the four requests to Vultr at the same time.
- The catalogue has no region without public IP addresses. It has no plan without a region, no
  plan that Vultr does not deploy on demand, and no IPv6-only plan (a plan ID that ends with
  `-v6`).
- The panel ignores a plan with less than 1 GB of memory or less than 20 GB of disk. Vultr
  gives a disk of 1 GB for the VX1 plans with block storage. Thus the panel ignores these plans.
- The name of a plan has its ID, its vCPUs, its memory and its disk, for example
  `vc2-1c-1gb (1 vCPU, 1 GB memory, 25 GB disk)`.
- The plugin marks a plan as `arm64` when its CPU vendor is ARM or Ampere, or when its ID has
  `arm`. Each other plan is `x86-64`. Vultr had no ARM plan when we wrote the plugin.
- The catalogue has only the operating systems of the families `debian` and `ubuntu`. The
  version comes from the name, for example `13` from `Debian 13 x64 (trixie)`. Vultr has a
  different operating system for each architecture.
- Vultr gives no fingerprint of an SSH key. The plugin calculates the MD5 fingerprint of the
  public key.
- The prices are in US dollars, without tax. A plan has one price for all regions. Some
  regions have a different price (`location_cost`). The catalogue also gives these prices.
- `create` makes the instance with the name, the region, the plan, the operating system, the
  SSH keys and the user data of the panel. The name is the label and the host name of the
  instance. The plugin sends the user data in Base64, because the API of Vultr needs it.
- The instance gets an IPv4 address and an IPv6 address. The automatic backups are off,
  because Vultr charges for them.
- Each new instance gets two tags: `cloudfactory`, and `cloudfactory-reference:` with the
  reference of the panel.
- `create` first looks for an instance with the tag of the reference. When the instance exists,
  the plugin gives that instance, and does not make a second instance. The labels at Vultr are
  not unique. Only the tag identifies the instance.
- `create` does not wait until the instance is ready. The panel asks for the state of the
  server each minute with `status`.
- Vultr gives a root password for each new instance (`default_password`), and a link to its
  console (`kvm`). The plugin does not give them to the panel. Use the Vultr Console to see the
  password.
- The panel links to each instance in the Vultr Console, with
  `https://my.vultr.com/subs/?id=<ID of the instance>`.
- `remove` deletes only an instance with the tag of the reference. For an instance without
  this tag, the plugin gives an error and does not delete the instance.
- `remove` does not wait until Vultr has deleted the instance.

The plugin gives the state of an instance from its `status`, `power_status` and `server_status`:

| At Vultr | State in the panel |
| -------- | ------------------ |
| `pending` or `resizing` | `starting` |
| `active`, `running` and `installingbooting` | `starting` |
| `active` and `running`, with a different `server_status` | `running` |
| `active` and `stopped` | `off` |
| `suspended` | `off` |
| A different value | `unknown` |

A pending instance has the address `0.0.0.0` and no IPv6 address. The plugin gives no address
for it. The panel asks again one minute later.

## Errors

For `create`, the status 422 tells the panel that Vultr made no instance. The status 502 tells
the panel that the plugin does not know. The panel then looks for the instance with its
reference.

Vultr gives errors as `{"error": "Invalid API token.", "status": 401}`. Vultr has no error
codes. Thus the plugin uses the HTTP status and the message.

| Error at Vultr | Answer to the panel |
| -------------- | ------------------- |
| 401 or 403, with `IP` in the message | 422: Vultr refused the IP address of the plugin. |
| A different 401 or 403 | 422: Vultr refused the API key. |
| 429, or a message with `rate limit` or `too many requests` | 422 for `create`, because Vultr did not accept the request. 502 for the other operations. |
| A message that the account reached the maximum of instances or of the monthly fee, or a message with `instance limit` or `fee limit` | 422: The Vultr account has reached its limit of instances or of monthly cost, with the message of Vultr. A different limit, for example the size of the user data, gets the answer for a different 4xx status. |
| A message with `not available`, `unavailable`, `out of stock`, `sold out`, `insufficient resources`, `insufficient capacity` or `no capacity` on `create` | 422: Vultr has no free instance of the plan in the region, with the message of Vultr. |
| 404 for an instance on `status` or `remove` | `{"server": null}` for `status`, `{}` for `remove`. |
| A different 4xx status | 422: Vultr refused the request, with the message of Vultr. |
| A 5xx status, no answer in 10 seconds, or an answer that is not JSON | 502: Vultr did not answer. |

The plugin stops each request to Vultr after 10 seconds. The panel waits 30 seconds for the
answer to `create`.

## Make an API key

1. Log in to the [Vultr Console](https://console.vultr.com).
2. Click your user name in the top navigation bar.
3. Click **Manage User**.
4. Click **API Access**.
5. In the organisation with the mark **Current**, click **Enable API Access**.
6. Copy the key. Vultr shows it only one time.
7. Select **I have successfully copied the key.**
8. Click **Finalize Key Generation**.

The key controls all the instances of the organisation. Use an organisation only for the servers
of the panel.

## Allow the IP address of the plugin

Vultr refuses a request from an address that is not in the **Access Control List** of the key.
By default, the list has the entries **Any IPv4** and **Any IPv6**, which permit all addresses.

1. On the page **API Access**, find the **Access Control List**.
2. Click **Add IP to Allowlist**.
3. Enter the IP address of the plugin. Enter the prefix length `32` for an IPv4 address, or
   `128` for an IPv6 address.
4. Click **Add Subnet**.
5. Disable **Any IPv4** and **Any IPv6**. Then Vultr refuses requests from other addresses.

When the panel runs the plugin, the address of the plugin is the address of the panel server.

## Run the plugin

1. Sign the manifest with your key:

   ```sh
   cosign sign-blob --yes --key cosign.key --output-signature plugin.json.sig plugin.json
   ```

2. In the panel, add `cosign.pub` in **Plugins > Trusted keys**.
3. Install the plugin with the address of the server. Put the server behind HTTPS.

   ```sh
   cf plugins install --manifest plugin.json --address https://server-vultr.example.net
   ```

4. Start the server with the webhook secret from the install:

   ```sh
   CF_WEBHOOK_SECRET=whsec_... PORT=8080 node server.mjs
   ```

| Variable | Value |
| -------- | ----- |
| `CF_WEBHOOK_SECRET` | The webhook secret from the install. Necessary. |
| `PORT` | The port of the server. The default is 8080. |
| `VULTR_API` | The address of the Vultr API. For tests only. |

To run the plugin in the panel, use `Containerfile`. Refer to
[Run the plugin in the panel](../dns-cloudflare/README.md#run-the-plugin-in-the-panel) in the
Cloudflare DNS plugin. The steps are the same.

## Security

- The API key controls all the instances of its organisation. Use an organisation only for the
  servers of the panel. Limit the key to the IP address of the plugin.
- The plugin gets the API key in each request from the panel. It does not keep the key and does
  not write it to the log.
- The plugin gets the user data of each new server. The user data has a join token for that
  server. The token works one time, for 60 minutes. The plugin sends the user data only to
  Vultr. It does not keep it and does not write it to the log.
- Vultr shows the user data of an instance in its console and in its API, for the life of the
  instance. This is acceptable, because the token has no use after the join or after 60
  minutes.
- The plugin removes the API key, the user data, each line of the user data, the Base64 text of
  the user data and each join token from its error texts and from its log. Then it cuts each
  error text to 300 characters.
- Give the plugin an address with `https://`. The requests have the API key and the user data.
  The developer mode of the panel permits an address with `http://`. Use it only for tests with
  a fake Vultr API.
- The plugin refuses a request with a signature that is not correct, or that is older than 5
  minutes. It also refuses a request with an ID that it received before.
- No credential is an address. The plugin sends requests only to the Vultr API.
- Install the plugin only from a source that you trust. Refer to
  [Security of a server provider](../../docs/plugins.md#security-of-a-server-provider).

## What we checked

We checked these facts against the documentation of Vultr, the official Go client of Vultr
(`govultr`) and the public answers of `api.vultr.com/v2`:

- The address of the API, the header `Authorization: Bearer`, and the form of an error.
- The pages: `per_page` up to 500, `cursor`, and `meta.links.next` (empty on the last page).
- The fields of the regions, the plans (with `location_cost` and `deploy_ondemand`), the
  operating systems and the SSH keys.
- The fields of an instance and of a new instance: `sshkey_id`, `user_data` in Base64,
  `enable_ipv6`, `backups`, `tags`, and the filter `tag` of the list of instances.
- `POST /instances` gives 202. `DELETE /instances/{id}` gives 204.
- The values of `server_status`, and the rate limit of 30 requests each second for each IP
  address, with the HTTP status 429.

Not tested on a real account. These items are not confirmed:

- The answer to a request over the rate limit. The plugin accepts the status 429, and each
  status with `rate limit` or `too many requests` in the message.
- The firewall of a new instance. Some images of Vultr start with ufw on. The install script
  of Cloudfactory turns off ufw, because the firewall of Cloudfactory replaces it.
- The messages of Vultr for a refused IP address, for the limit of instances and for a plan
  that is not available. The plugin finds them by words in the message.
- The tag `cloudfactory-reference:<reference>` with a `:`, and an exact match of the filter
  `tag`. The plugin checks the tags of each instance in the answer.
- The limit of the user data. Vultr documents no limit. The plugin sends up to 64 KiB.
- The link to the Vultr Console (`my.vultr.com/subs/?id=`).
- The status 404 for an instance that Vultr does not have.
- The form of an ARM plan. Vultr had no ARM plan and no `arm64` operating system.
