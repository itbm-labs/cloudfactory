# DNS zones and their records

This guide tells customers, resellers and administrators how to write the records of a DNS
zone in the panel. A zone is on the DNS servers of the panel, or at an external DNS provider,
for example Cloudflare. The records have the same form in the two cases.

To make a server a DNS server, to make a zone, to import a zone file and to use an external
DNS provider, refer to [DNS hosting](installation.md#dns-hosting) in the installation guide.

## Add a record

1. On the **DNS** page, open the zone.
2. Select **Add record**.
3. Select the type.
4. Type the name. Leave the name empty, or type `@`, for the domain itself.
5. Type the value. Refer to [Record types](#record-types).
6. For an MX, SRV, HTTPS or SVCB record, type the priority.
7. Select the TTL.
8. For an A, AAAA or CNAME record of a zone at Cloudflare, turn the proxy on or off. Refer to
   [The proxy of Cloudflare](#the-proxy-of-cloudflare).
9. Select **Add record**.

With the CLI:

```sh
cf dns add example.com MX @ mx1.example.net --priority 10
cf dns add example.com HTTPS @ ". alpn=h3,h2" --priority 1
```

The panel checks each record before it keeps it. These rules apply to all types:

- The name is `@`, `*` for a wildcard, or labels, for example `www`, `_dmarc` or `*.dev`. The
  full name has at most 253 characters.
- The TTL is from 60 seconds to 7 days.
- A name with a CNAME record has no other records. The domain itself has no CNAME record.
- The panel keeps the NS records of the domain itself. You add NS records only for a
  sub-domain.
- A zone has at most 1000 records.
- The panel writes a host name in lower case, with no dot at the end.

## Record types

| Type | Value | Example of a value |
| ---- | ----- | ------------------ |
| A | An IPv4 address. | `203.0.113.10` |
| AAAA | An IPv6 address. | `2001:db8::10` |
| CNAME | The full host name that the name is an alias of. | `shop.example.net` |
| HTTPS | The target and the SvcParams of an HTTPS service. The priority is in its own field. Refer to [HTTPS and SVCB records](#https-and-svcb-records). | `. alpn=h3,h2` |
| SVCB | The target and the SvcParams of a different service. The priority is in its own field. | `svc.example.net alpn=h2 port=8443` |
| MX | The full host name of a mail server. The priority is in its own field. | `mx1.example.net` |
| TXT | A text with no quotation marks, up to 2048 characters. | `v=spf1 include:example.net -all` |
| SRV | The weight, the port and the host name of the service. The priority is in its own field. | `5 5060 sip.example.net` |
| CAA | The flags, the tag and a value in quotation marks. | `0 issue "letsencrypt.org"` |
| TLSA | The usage, the selector, the matching type and the data of a certificate. Refer to [TLSA records](#tlsa-records). | `3 1 1 2236bc74006fa2d31e9fc6a3c62ae7056dba0722f215f68b243f81e6a733ee66` |
| NS | The name server of a sub-domain. | `ns1.example.net` |
| DS | The key tag, the algorithm, the digest type and the digest of the DNSSEC key of a sub-domain. Refer to [DS records](#ds-records). | `12345 13 2 D0BAF1297BC6A7C6EE1A8F1A9A8D4A1E5B3C2D1E0F9A8B7C6D5E4F3A2B1C0D9E` |

The panel and the agent check the values with the same rules
([schema/input-rules.json](../schema/input-rules.json)) and the same test cases
([schema/dns-record-vectors.json](../schema/dns-record-vectors.json)).

### HTTPS and SVCB records

An HTTPS record tells a browser how to connect to a website: for example with HTTP/3, at a
different port, or at a different host (RFC 9460). An SVCB record gives the same data for a
different protocol, for example DNS over TLS.

The priority (the SvcPriority) is from 0 to 65535:

- **0** is the alias mode. The record sends the client to a different name. The value has only
  the target, for example `cdn.provider.example`.
- **1 to 65535** is the service mode. The value has the target and the parameters. A client
  uses the record with the lowest priority first.

The value is the target, then the parameters (SvcParams), with a space between them:

- The target `.` is the name of the record itself. A different target is a full host name.
- The panel takes these parameters:

  | Parameter | Value | Example |
  | --------- | ----- | ------- |
  | `mandatory` | The other parameters of the record that a client must know, with commas. | `mandatory=alpn,port` |
  | `alpn` | The protocols (ALPN IDs), with commas. | `alpn=h3,h2` |
  | `no-default-alpn` | No value. The service does not use the default protocol. | `no-default-alpn` |
  | `port` | One port from 0 to 65535. | `port=8443` |
  | `ipv4hint` | IPv4 addresses, with commas. | `ipv4hint=203.0.113.10` |
  | `ech` | The ECH configuration list in Base64, as your server or CDN gives it. | `ech=` and the Base64 text |
  | `ipv6hint` | IPv6 addresses, with commas. | `ipv6hint=2001:db8::10` |

These rules apply to the parameters:

- Write each parameter one time.
- Write a list with commas and with no spaces.
- Do not use quotation marks or backslashes.
- An ALPN ID has lower-case letters, digits, dots, hyphens, underscores and slashes.
- In a list of ALPN IDs, each ID before the last ID has 2 or more characters. The DNS servers
  of the panel (Knot DNS) cannot load a list with a shorter ID there. All the registered ALPN
  IDs have 2 or more characters.
- `mandatory` names only other parameters of the same record.
- `no-default-alpn` needs `alpn` in the same record.
- The panel does not take other parameters, for example `dohpath` or `key65000`.

The panel keeps the parameters in the order of their numbers. For example, you type
`port=8443 alpn=h2`, and the panel keeps `alpn=h2 port=8443`.

Keep the A and AAAA records of the name. A client that does not use HTTPS records uses them.
An HTTPS record is not a CNAME record, so the domain itself can have an HTTPS record with the
priority 0.

Examples:

| Name | Type | Priority | Value | Function |
| ---- | ---- | -------- | ----- | -------- |
| `@` | HTTPS | 1 | `. alpn=h3,h2` | The website of the domain also takes HTTP/3. |
| `@` | HTTPS | 0 | `cdn.provider.example` | An alias of the domain itself to a CDN. |
| `www` | HTTPS | 1 | `. alpn=h2 port=8443 ipv4hint=203.0.113.10` | The website is at the port 8443. |
| `_dns` | SVCB | 1 | `dns.example.net alpn=dot port=853` | DNS over TLS at `dns.example.net`. |

### TLSA records

A TLSA record gives the certificate of a TLS service for DANE (RFC 6698), for example for a
mail server.

The name starts with the port and the protocol, then comes the name of the host:

- `_443._tcp` for HTTPS on the domain itself.
- `_443._tcp.www` for HTTPS on `www`.
- `_25._tcp.mail` for SMTP on `mail`.

The protocol is `tcp`, `udp` or `sctp`.

The value has four parts, with a space between them:

1. The usage: 0 to 3. Use 3 (DANE-EE) for the certificate of your own server, or 2 (DANE-TA)
   for the certificate of your certificate authority.
2. The selector: 0 for the full certificate, or 1 for its public key.
3. The matching type: 0 for the full data, 1 for SHA-256, or 2 for SHA-512.
4. The data in hexadecimal: 64 digits for the matching type 1, 128 digits for 2, and at most
   4096 digits for 0.

The panel keeps the data in lower case, with no spaces.

To get the data of the usage 3, the selector 1 and the matching type 1 from a certificate,
run this command:

```sh
openssl x509 -in cert.pem -noout -pubkey | openssl pkey -pubin -outform DER | openssl dgst -sha256
```

A client trusts a TLSA record only when the zone has DNSSEC. Turn on DNSSEC for the zone. The
panel does not change a TLSA record when a certificate changes. Before the server uses a new
key, add the TLSA record of the new key. Remove the old record after the change.

### DS records

A DS record gives the DNSSEC key of a sub-domain that has different name servers, for example
`shop.example.com` at a different DNS provider. The zone itself has no DS record in the zone.
For the DS record of the zone itself, refer to [DNSSEC](installation.md#dnssec): the panel
gives it, and you give it to the registrar of the domain.

To add the DS record of a sub-domain:

1. Add the NS records of the sub-domain, for example `shop` NS `ns1.shop-dns.example`.
2. Get the DS record of the sub-domain from its DNS provider.
3. Add the DS record with the same name, for example `shop`.

These rules apply:

- The name is not `@` and not a wildcard.
- The zone must have an NS record with the same name.
- The algorithm is 8, 10, 13, 14, 15 or 16. The panel does not take older algorithms.
- The digest type is 2 (SHA-256, 64 hexadecimal digits) or 4 (SHA-384, 96 hexadecimal
  digits). The panel does not take the digest type 1 (SHA-1), because it is not safe.
- The panel keeps the digest in upper case, with no spaces.

The panel does not remove the last NS record of a name with DS records. Remove the DS records
of the name first. A DS record is useful only when the zone has DNSSEC.

## Record types at external DNS providers

An external DNS provider can take fewer record types than the panel. The form of a record
shows only the types of the provider of the zone.

| Provider | Record types |
| -------- | ------------ |
| Cloudflare | All the types of the panel. |
| Amazon Route 53 | All the types of the panel. The priority of an HTTPS or SVCB record is from 0 to 32767. A value has up to 4000 characters in the form of a zone file. |
| PowerDNS | All the types of the panel. The server must have the version 4.4 or later. |
| Hetzner | All the types of the panel. |
| DigitalOcean | A, AAAA, CNAME, MX, TXT, SRV, CAA and NS. |

The panel refuses a record above the limits of the provider of the zone when you save it.

A zone moves to a provider only when the provider takes the types and the values of all its
records. Remove or change the other records first. When a zone comes from a provider, the
panel copies the records of its types, and it shows the other records as skipped.

An HTTPS or SVCB record at a provider can have a parameter that the panel does not take, for
example `dohpath`. The panel shows the record as skipped, and the sync does not change or remove
it. Route 53, PowerDNS and Hetzner keep one record set for each name and type. At these
providers, the panel cannot have HTTPS or SVCB records with the same name and type: the sync
fails until you remove the record set at the provider or the records in the panel.

## The proxy of Cloudflare

Cloudflare has a proxy for web traffic. When the proxy of a name is on, Cloudflare gives its
own addresses for the name in the public DNS. Cloudflare receives the HTTP and HTTPS requests
of the visitors, and sends them to the value of the record. Visitors do not see the address of
the server.

The panel keeps the proxy setting of each A, AAAA and CNAME record of a zone at Cloudflare. The
panel is the source of the setting. When you change the setting at Cloudflare, the next sync of
the zone sets it back to the setting of the panel.

To turn on the proxy of a record:

1. On the **DNS** page, open the zone.
2. Open the menu of the record, and select **Change**.
3. Turn on **Proxy through Cloudflare**.
4. Select **Save record**.

The list of records shows **Proxied** below the type of a record with the proxy on.

With the CLI:

```sh
cf dns add example.com A shop 203.0.113.10 --proxied
cf dns set example.com RECORD_ID --no-proxied
```

These rules apply:

- Only A, AAAA and CNAME records can use the proxy. The panel refuses the proxy setting for
  other types.
- Only a zone at a DNS provider with a proxy can use it. Of the DNS plugins of the panel, only
  Cloudflare has a proxy. The panel refuses the setting for a zone on the DNS servers of the
  panel.
- A new A, AAAA or CNAME record has the proxy off. The records that the panel makes for a
  website also have the proxy off.
- A change of only the proxy setting of a record of a website keeps the record of the website.
  When the website moves to a different server, the panel changes the address and keeps the
  proxy setting.
- While the proxy is on, Cloudflare uses an automatic TTL. The panel keeps the TTL of the
  record, and Cloudflare uses it again when you turn off the proxy.
- Cloudflare uses the proxy for all the A and AAAA records of a name when one of them has the
  proxy on. Give the same setting to all the address records of a name.
- The proxy is only for HTTP and HTTPS. Do not turn it on for a mail server, an SSH host or a
  different service. Turn it off for the name of an MX record.
- Set the SSL/TLS encryption mode of the zone at Cloudflare to **Full (strict)**. With the mode
  **Flexible**, Cloudflare sends HTTP to the server, the server sends the visitor to HTTPS
  again, and the page does not open. The panel does not change the settings of the zone at
  Cloudflare.

### Websites behind the proxy

The public DNS gives the addresses of Cloudflare for a name with the proxy on. Thus the server
does not find its own address for the domain. Also, a certificate with HTTP validation can fail
through the proxy, for example when Cloudflare sends all requests to HTTPS.

For each domain of a website, the panel looks at the records of the zone of the panel. The
domain is behind the proxy when these conditions are true:

- The zone has an A, AAAA or CNAME record for the domain with the proxy on.
- The records lead to an address of the server of the website. The panel follows CNAME records
  to the zones of the same customer, and it uses a wildcard record when the domain has no
  records.
- The public DNS uses each of these zones. Thus the registrar of the domain gives the name
  servers of Cloudflare. Until then, the public DNS gives the old records of the domain.

For a domain behind the proxy, the panel does these things:

- The panel shows that the domain points to the server. It does this when the server reports
  the state of its domains, approximately one time each minute.
- The panel gets a certificate with DNS validation for the domain, when the customer has no
  certificate for the name. The certificate is on the **Certificates** page, and the panel
  renews it as it renews the other certificates.

The panel does not get the certificate in these conditions:

- The customer has the maximum number of certificates.
- The customer is suspended.
- The panel uses the name for its own certificate.

When the order of the certificate fails, the panel does not try again. Open the certificate on
the **Certificates** page to see the error, and try again there. When you remove the
certificate and the proxy is on, the panel gets a new certificate after the next report of the
server.

When you turn off the proxy, the certificate stays. Remove it on the **Certificates** page when
you do not need it.

### Moves and imports

- When a zone moves to Cloudflare, the A, AAAA and CNAME records have the proxy off.
- When a zone moves between two accounts at Cloudflare, each record keeps its setting.
- When a zone moves to a DNS provider with no proxy, or to the DNS servers of the panel, the
  records have no proxy setting.
- When a zone comes from Cloudflare, the panel copies the proxy setting of each record that it
  adds.
- When Cloudflare has the proxy on for a record that the zone has already, the panel turns on
  the proxy of the record. When Cloudflare has the proxy on for a name of a website, the panel
  turns on the proxy of the records of the website for the name.
- A move or an import does not turn off the proxy of a record. When the proxy goes off, the
  public DNS shows the address of the server.

## Zone files

The import of a zone file reads DS, TLSA, HTTPS and SVCB records in the form of BIND:

- A DS record can have the name of its algorithm, for example `ECDSAP256SHA256` for 13.
- The digest of a DS record and the data of a TLSA record can be in more than one part.
- The parameters of an HTTPS or SVCB record can have quotation marks, for example
  `alpn="h3,h2"`. The panel removes them.
- The panel imports a DS record after the NS records of the file. Thus the NS records can come
  after the DS record in the file.

The export writes the records in the same form as the DNS servers of the panel. A host name has
a dot at the end, and the parameters have no quotation marks.

## Zone templates

A DNS template is a list of records that the panel adds to each new zone. For example, a
template can have the MX, SPF and DMARC records of the mail service of a brand. The records of
a template are ordinary records of the zone. The customer can change or remove them later.

### Which template a zone gets

- The administrator sets the default template of the panel.
- A reseller can set the template of its brand. The zones of the reseller and the zones of its
  customers get this template.
- When the reseller has no template, the zones get the template of the nearest reseller above
  it. When no reseller above it has a template, the zones get the default template.
- A customer of the panel itself, and an administrator, get the default template.

The panel uses the same rule as for the brand. A customer sees the brand of its reseller, and a
reseller sees its own brand. Thus the zones of a reseller get the template of its own brand.
With this rule, the MX record of a zone and the mail host name that the customer sees in the
panel come from the same brand.

### Variables

The name and the value of a record can have these variables. The panel puts the values of the
new zone in their place.

| Variable | Value |
| --- | --- |
| `{domain}` | The name of the zone, for example `example.com`. |
| `{ipv4}` | The public IPv4 addresses of the server of the oldest website of the customer that has a domain in the zone. The zone gets one record for each address. |
| `{ipv6}` | The public IPv6 addresses of the same server. The zone gets one record for each address. |
| `{mailHost}` | The mail host name of the brand of the customer. A mail host name of a reseller above that brand does not apply. When the brand has no mail host name, the mail host name of the server that has the mail domains of the customer. Else, the mail host name of the first server of the panel with a mail server that runs. |

For example, the record `@ MX 10 {mailHost}` gives `example.com. MX 10 mail.example.net.` in
the zone `example.com`.

A record with `{ipv4}` or `{ipv6}` gives one record for each address of the server. Thus, do
not use these variables in an SPF record: a domain with two SPF records fails the SPF check
(RFC 7208). Use the mechanism `a` or `mx` in the SPF record. The panel does not save an SPF
record with `{ipv4}` or `{ipv6}`.

### Set the template

To set the default template:

1. Go to **Settings** > **Brand**.
2. In **DNS template**, select **Add record**.
3. Select the type.
4. Type the name.
5. Type the value.
6. Select **Add record**.
7. Do steps 2 to 6 again for each record.
8. Select **Save template**.

A reseller sets the template of its brand in **DNS template** on the **Brand** page.

With the CLI:

```sh
cf dns template --json > template.json
cf dns template --file template.json
```

- `cf dns template` shows the template that you can change. For an administrator, it is the
  default template. `--default` also selects the default template.
- The file is a JSON list of records, or the output of `cf dns template --json`. Each record
  has a `name`, a `type` and a `value`. It can also have a `ttl` (3600 when it has none), a
  `priority` (MX, SRV, HTTPS and SVCB records) and `proxied` (A, AAAA and CNAME records).
- An empty list removes the template. The zones then get the template of a reseller above, or
  the default template.

The panel checks the records when you save the template:

- A template has at most 50 records.
- The panel puts sample values in the variables: `example.com`, `192.0.2.1`, `2001:db8::1` and
  `mail.example.net`. Then it checks each record as a record of a zone.
- A template cannot have NS records for `@`, because the panel makes the NS records of the
  zone. It also cannot have a CNAME record for `@`.
- A name with a CNAME record cannot have other records, and a template cannot have the same
  record two times.
- A DS record needs the NS records of its name in the template.
- An SPF record cannot have `{ipv4}` or `{ipv6}`.

When a record is not correct, the panel shows the message under the record. A message can give
the number of a different record. The column **#** shows the number of each record.

### Make a zone with the template

A new zone gets the records of the template after its NS records and the records of the
websites of the customer.

- On the **DNS** page, the form **New DNS zone** has the option **Add the records of the DNS
  template**. The option shows the number of records of the template of the customer that you
  select. When no template applies to the customer, the form does not show the option. Clear
  the option to make a zone without the template. With the CLI, use
  `cf dns create example.com --no-template`.
- A zone at an external DNS provider gets the template only when it gets no records from the
  provider. When the provider has records for the domain, the panel copies them, and the zone
  does not get the template.
- A zone that an account import makes does not get the template, because its records come from
  the export.

The panel checks each record again with the real zone. It does not add a record that the zone
cannot take, and it shows the record and the reason after it makes the zone. For example:

- The record has a variable with no value, for example `{ipv4}` when no website of the customer
  has a domain in the zone.
- The record is an A, AAAA or CNAME record for the name of a website on the panel. The website
  keeps its address records.
- The zone has the same record already, or the DNS provider of the zone does not take the type,
  for example a CAA record at a provider without CAA records.
- The zone has the maximum number of records.
