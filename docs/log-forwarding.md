# Log forwarding

The agent of a server can send the logs of a website to a service of the customer. This
document tells what the agent sends, how to set up a destination, and the limits and the
security rules.

A destination is a **log forwarder**. A website can have log forwarders of three kinds:

- **Syslog over TLS**: a syslog server that receives RFC 5424 messages over TLS (RFC 5425),
  for example Papertrail.
- **Grafana Loki**: the push API of Loki or of Grafana Cloud Logs.
- **HTTP (NDJSON)**: an HTTPS address that receives one JSON object on each line, for example
  Axiom or Better Stack.

The **Forwarding** card in the **Logs** tab of a website shows the forwarders.
`cf logs forwarders` and the API (`/v1/websites/{id}/log-forwarders`) do the same work.

## The sources

Each forwarder sends one or more of these sources:

| Source | Name in the panel | What it has |
| --- | --- | --- |
| `access` | Requests | The access log of the edge proxy: one entry for each request to a domain of the website. |
| `output` | Output | The standard output of the containers of the website. |
| `error` | Errors | The standard error of the containers of the website. |

An entry of the access log has the same fields as the log search: the time, the client
address, the method, the host, the URI, the protocol, the status, the size of the answer, the
duration in seconds, the user agent and the referrer. The edge proxy does not keep cookies or
the `Authorization` header. Refer to
[architecture.md](architecture.md#the-access-log-of-the-edge-proxy).

A line of the containers has the time and the text. The agent joins the parts of a long line
that Podman cut. It cuts a line to 4000 bytes, and it replaces the control characters.

The agent sends only new entries. It does not send the entries from before the start of the
forwarder.

## The formats

### Syslog over TLS

The agent sends each entry as one RFC 5424 message with octet counting (RFC 6587):
`LENGTH SP MESSAGE`. The message has these parts:

- PRI: the facility `user` (1). The severity is `info` (6) for `access` and `output`, and
  `err` (3) for `error`.
- TIMESTAMP: the time of the entry in UTC, with microseconds.
- HOSTNAME: the host name of the server.
- APP-NAME: the name of the website. When the name has more than 48 characters, APP-NAME is
  the ID of the website.
- MSGID: the source.
- MSG: the JSON of an entry of the access log, or the text of a line of the containers.

Example of an error and of a request:

```text
99 <11>1 2026-11-29T10:00:00.123456Z web-1 shop.example.com - error - PHP Fatal error: x in /app/a.php
261 <14>1 2026-11-29T10:00:01.000000Z web-1 shop.example.com - access - {"at":"2026-11-29T10:00:01Z","client":"203.0.113.7","method":"GET","host":"shop.example.com","uri":"/cart","proto":"HTTP/2.0","status":200,"size":512,"duration":0.012,"userAgent":"Mozilla/5.0"}
```

### Grafana Loki

The agent sends a batch with `POST` and the body of the push API (`Content-Type:
application/json`). The batch has one stream for each source. Each stream has the labels
`website` (the name of the website), `source` and `server` (the host name of the server).
Each value is the time in nanoseconds and the line.

```json
{"streams":[
  {"stream":{"website":"shop.example.com","source":"error","server":"web-1"},
   "values":[["1795946400123456000","PHP Fatal error: x in /app/a.php"]]}
]}
```

The agent uses HTTP basic authentication with a user name and a password, or a bearer token.
It sends the tenant in the header `X-Scope-OrgID`.

### HTTP (NDJSON)

The agent sends a batch with `POST` and `Content-Type: application/x-ndjson`. Each line is
one JSON object with these fields: `at`, `website`, `websiteId`, `server` and `source`. A
line of the containers also has `text`. An entry of the access log also has the fields of the
request.

```text
{"at":"2026-11-29T10:00:00.123456Z","website":"shop.example.com","websiteId":"01jbq3z5k8n6t4w2x9y7r5p3aa","server":"web-1","source":"error","text":"PHP Fatal error: x"}
{"at":"2026-11-29T10:00:01Z","website":"shop.example.com","websiteId":"01jbq3z5k8n6t4w2x9y7r5p3aa","server":"web-1","source":"access","client":"203.0.113.7","method":"GET","host":"shop.example.com","uri":"/cart","proto":"HTTP/2.0","status":200,"size":512,"duration":0.012}
```

The agent sends one header as the credential, for example `Authorization: Bearer TOKEN`. The
headers of HTTP itself, for example `Host` and `Content-Type`, are not available.

## Set up a forwarder

1. Open the website.
2. Open the **Logs** tab.
3. In the **Forwarding** card, click **Add forwarder**.
4. Select the kind.
5. Enter a name and the address.
6. Enter the credentials of the kind.
7. Select the logs to send.
8. Click **Add forwarder**.
9. In the menu of the forwarder, click **Send test entry**.

The test entry has the source `output` and the text "Cloudfactory test entry: the log
forwarding of WEBSITE works.". The panel shows the error of the destination when the
destination does not accept it.

### Grafana Cloud Loki

1. In Grafana Cloud, open the details of the Loki instance.
2. Copy the URL, the user number and the push address (`https://HOST/loki/api/v1/push`).
3. Make an access policy token with the scope `logs:write`.
4. In the panel, select **Grafana Loki**.
5. Enter the push address in **Address**.
6. Select **User name and password**.
7. Enter the user number in **User name** and the token in **Password**.

For a Loki server of your own with more than one tenant, enter the tenant in **Tenant**.
The tenant is also available with the authentication **None**.

### Change a forwarder

1. In the menu of the forwarder, click **Edit**.
2. Change the values.
3. Click **Save**.

The panel keeps the credentials when you do not change them. When you change the kind, or
the host or the port of the address, enter the credentials again. The panel does not send
the credentials of a forwarder to a different host.

### A syslog service over TLS

1. In the syslog service, make a log destination that accepts TLS.
2. Copy the host and the port, for example `logs5.papertrailapp.com:21234`.
3. In the panel, select **Syslog over TLS**.
4. Enter `syslog+tls://HOST:PORT` in **Address**.

The agent checks the certificate of the server with the root certificates of the system. It
sends no client certificate. A syslog forwarder has no credentials.

### An HTTP log intake

The agent sends NDJSON. Make sure that the intake accepts NDJSON with `POST`.

For Axiom:

1. In Axiom, make a dataset and an API token that can ingest into it.
2. In the panel, select **HTTP (NDJSON)**.
3. Enter `https://api.axiom.co/v1/datasets/DATASET/ingest` in **Address**.
4. Enter `Authorization` in **Header name**.
5. Enter `Bearer TOKEN` in **Header value**.

For Better Stack:

1. In Better Stack, make an HTTP source.
2. Copy the ingesting host and the source token.
3. In the panel, select **HTTP (NDJSON)**.
4. Enter `https://HOST` in **Address**.
5. Enter `Authorization` in **Header name**.
6. Enter `Bearer TOKEN` in **Header value**.

### The command line

```sh
cf logs forwarders list shop.example.com
printf '%s\n' "$LOKI_TOKEN" | cf logs forwarders add shop.example.com --kind loki --name "Grafana Cloud" \
  --url https://logs-prod-012.grafana.net/loki/api/v1/push --user 1029384 --source access,error
cf logs forwarders test shop.example.com FORWARDER_ID
cf logs forwarders set shop.example.com FORWARDER_ID --off
cf logs forwarders remove shop.example.com FORWARDER_ID
```

The command reads the password, the token or the value of the header from `CF_LOG_SECRET` or
from one line of the standard input. It does not accept a secret as an argument, because the
shell history and the process list show the arguments.

## The state of a forwarder

The list of the forwarders shows the state from the agent:

- **Sent**: the entries that the destination accepted.
- **Dropped**: the entries that the agent did not send.
- **Last error**: the last error of the destination. The agent removes the credentials and
  the local address of the server from the text.
- **Last sent**: the time of the last batch that the destination accepted.

The counts start again when the agent starts. When the agent does not answer in 5 seconds,
the list shows no state. A forwarder that is off has no state.

## The limits

- A plan permits a number of forwarders for each website (`log_forwarders`). The default is
  3, and the maximum is 10. 0 turns off log forwarding for the websites of the plan. Refer to
  [plans.md](plans.md#features).
- Each forwarder has a queue of 10,000 entries or 4 MiB, with its batch. All queues of a
  server have 64 MiB. When a queue is full, the agent drops each new entry and counts it in
  **Dropped**. The agent never makes the edge proxy or the containers wait.
- The agent sends a batch after 1 second, or at 500 entries, or at 1 MiB.
- When a destination is slow or does not answer, the agent tries again. The time between two
  tries starts at 1 second and increases to 60 seconds. The entries stay in the queue.
- When a destination refuses a batch with a status from 400 to 499, the agent drops the
  batch and counts it. The statuses 408 and 429 are not a refusal: the agent tries again.
- The agent waits 10 seconds for a connection, and 30 seconds for a batch.
- A test entry waits at most 15 seconds. The panel permits 10 tests in each minute.

## The security rules

- The agent connects only to public addresses. It finds the addresses of the host each time
  that it connects, and it refuses the connection when an address is not public: a private,
  loopback, link-local, multicast or reserved address, and the same addresses in an IPv6 form,
  for example `::ffff:10.0.0.1`, NAT64 (`64:ff9b::/96`) and `2001:db8::/32`. The dialer
  checks the address again before it connects. The panel refuses the same IP addresses in the
  address of a forwarder.
- The agent uses TLS for each kind. A syslog address starts with `syslog+tls://`. A Loki or
  an HTTP address starts with `https://`. The agent checks the certificate with the root
  certificates of the system and the host name of the address.
- The agent uses no proxy, and it does not follow a redirect.
- An address cannot have a user name or a password. The credentials are separate fields.
- The panel keeps the credentials encrypted. The API, the audit log and the jobs list never
  show them. Only the payload of the job to the agent has them, and the panel keeps that
  payload encrypted too.
- The worker of the agent keeps the forwarders of each website in
  `<dataDir>/logship/<website ID>.json`, with mode `0600`, in a directory that only the worker
  can open (`0700`). It writes a new file and then renames it. It checks each value of the
  file again with the shared input rules when it starts.
- The worker reads the log file of the containers as the Unix user of the website
  (`cf-agent log-follow`), because only that user can read the file. The worker checks each
  line of the command again.

## How the agent reads the logs

```text
 Caddy ──► sitelogs.Receiver ──► tap ──► queue of each forwarder ──► syslog / Loki / HTTP
 website.log ──► cf-agent log-follow (website user) ──► worker ──┘
```

- The receiver of the access log gives each entry to the log forwarding (a tap). The tap puts
  a copy in the queue of each forwarder of the website and returns at once.
- For the output and the errors, the worker starts `cf-agent log-follow` as the website user
  when a forwarder that is on sends `output` or `error`. The command starts at the end of the
  file. It follows the file when Podman starts a new file or truncates the file: it keeps the
  inode and the offset of the file. The worker starts the command again when it stops. The
  time between two starts increases to 60 seconds.

## Move and removal of a website

- When the name of a website changes, for example when a different domain becomes the
  primary domain, the panel sends the forwarders to the server again. The entries after the
  change have the new name.
- When a website moves to a different server, the panel sends the forwarders to the new
  server after the move. The agent of the old server removes the forwarders when it removes
  the old copy of the website.
- When the panel removes a website, the agent removes the forwarders of the website and its
  file. The table of the panel removes the forwarders with the website.
