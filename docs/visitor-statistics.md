# Visitor statistics

The agent of a server can count the requests to the domains of a website and make a report
for each day: page views, unique visitors, pages, referrers, countries, browsers, status codes
and robots. This document tells what the agent counts, how it keeps the privacy of the
visitors, and the limits.

The statistics are off by default. The user turns them on for each website. The
**Statistics** tab of a website shows them. `cf stats` and the API
(`/v1/websites/{id}/visitor-stats`) do the same work.

The agent counts the requests while it receives the access log of the edge proxy. A website
needs no JavaScript and no change to its pages.

## Turn on the statistics

1. Open the website.
2. Open the **Statistics** tab.
3. Click **Turn on statistics**.

The job `SetVisitorStats` turns on the statistics on the server of the website. The agent
counts the requests from that time. It does not count the requests from before.

Only a website with domains (a public website) can have statistics. The plan of the website
must include visitor statistics (the switch `visitor_stats`). Refer to
[plans.md](plans.md#features).

To turn off the statistics:

1. Open the **Statistics** tab.
2. Click **Turn off statistics**.
3. Click **Turn off and delete**.

When the statistics go off, the agent deletes all the days of the website. You cannot get
them back.

### The command line

```sh
cf stats on shop.example.com
cf stats shop.example.com
cf stats shop.example.com --days 7
cf stats off shop.example.com
```

`cf stats` shows the last 30 days. `--days` sets a different number of days to today, from 1
to 400. Add `--json` for all the data.

## What the agent counts

The agent counts each day in UTC. For each day of each website, it keeps these values:

| Value | What it is |
| --- | --- |
| Requests | All requests to the domains of the website, also the requests of robots. |
| Page views | The requests for a page by a person. Refer to [Page views](#page-views). |
| Unique visitors | An estimate of the number of persons that viewed a page on that day. Refer to [Unique visitors](#unique-visitors). |
| Bytes | The size of the answers. |
| Robot requests | The requests of robots. |
| Status codes | The number of requests of each HTTP status code. |
| Pages | The page views of each path. |
| Referrers | The page views of each referring host. |
| Countries | The page views of each country. |
| Browsers | The page views of each browser family. |
| Robots | The requests of each robot. |

The panel also shows the share of the requests with a status from 400 to 499 (client
errors) and from 500 to 599 (server errors).

### Page views

A request is a page view when all these conditions are true:

- The method is `GET` or `HEAD`.
- The status is from 200 to 299, or 304. A redirect is not a page view, because the browser
  then requests the new address.
- The path is not a file that a page loads. The agent finds these files by the extension
  of the path: for example `.css`, `.js`, `.map`, `.json`, images, fonts, sound and video,
  `.pdf`, archives and `.ico`.
- The user agent is not a robot.

### Unique visitors

The agent does not keep the IP address or the user agent of a visitor. It uses a hash of the
IP address and the user agent, with a random key (the salt) of the day:

1. At the start of each day (UTC), the agent makes a new random salt of 32 bytes.
2. For each page view, it calculates SHA-256 of the salt, the IP address and the user agent.
3. It adds the hash to a HyperLogLog sketch of the website. The sketch has 16,384 registers.
4. At the end of the day, it keeps only the estimate of the sketch, and deletes the salt.

The error of the estimate is about 1%. Without the salt, the hash of a visitor is not
possible to calculate again. Thus a visitor on two days counts once on each day. The unique
visitors of a range of days are the sum of the unique visitors of each day. The panel and
`cf stats` say so.

### Robots

The agent finds a robot from the user agent of the request:

- A list of known robots and tools, for example Googlebot, Bingbot, AhrefsBot, GPTBot,
  ClaudeBot, curl, Wget, python-requests and the Go HTTP client. The uptime checks of the
  panel show as `Cloudfactory`.
- A user agent with one of the words `bot`, `crawl`, `spider`, `slurp`, `scan`, `monitor`,
  `check`, `fetch`, `preview`, `http-client` or `headless`.
- A user agent that does not start with `Mozilla/` or `Opera/`. The agent keeps the first
  product name of the user agent, at most 40 bytes.
- A request with no user agent. The name of the robot is "No user agent".

The requests of robots are in the requests, the bytes, the status codes and the robots. They
are not in the page views, the unique visitors, the pages, the referrers, the countries and
the browsers.

### Pages and referrers

- A page is the path of the request with no query string and no fragment. The path stays
  encoded, as the request sent it. The agent keeps at most 512 bytes of a path.
- A referrer is the host of the `Referer` header, in lower case, with no `www.` and no port.
  The agent keeps only `http` and `https` referrers. It removes the host of the request
  itself, so a link from a page of the website to a different page is not a referrer.

### Browsers

The agent finds the family of the browser from the user agent: Chrome, Edge, Firefox, Opera,
Safari, Samsung Internet or Other. It keeps only the family.

### The top lists

The agent counts each list (pages, referrers, countries, browsers and robots) with the
space-saving algorithm. It keeps 1,000 items for the current day, and the 100 largest items
for each day that ended. The counts of the items at the end of a long list can be a little
too large. A range of days merges the lists of the days, and keeps the 100 largest items.

## Privacy

- The statistics are off by default. The user turns them on for each website.
- The agent keeps no IP address and no full user agent. It keeps the country of the IP
  address, the family of the browser, or the name of the robot.
- The agent keeps a page without the query string, and a referrer as the host only.
- The salt of the current day is in a file of mode `0600`. The agent deletes it when the day
  ends. The agent never writes the hash of a visitor to a file. It writes only the registers
  of the HyperLogLog sketch of the current day, and the estimate of the days that ended.
- The files are on the server of the website, in a directory that only the worker of the
  agent can open. The panel does not copy them. The panel reads a range of days from the
  agent when a user opens the **Statistics** tab.
- When the statistics go off, or when the website is removed, the agent deletes the files of
  the website.

## Countries

The agent finds the country of an IP address in a MaxMind DB file. It keeps only the ISO
3166-1 code of the country. The country is "unknown" when the agent has no database, or
when the database has no country for the address.

### The DB-IP database

By default, the agent downloads the DB-IP Country Lite database each month from
`https://download.db-ip.com/free/dbip-country-lite-YYYY-MM.mmdb.gz`. The database has the
license [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). The panel shows the
attribution "IP geolocation by DB-IP" with a link to <https://db-ip.com> below the
countries.

- The agent downloads the database only when at least one website of the server has
  statistics on.
- It tries the database of the current month first, then the database of the previous month.
- It refuses a download of more than 30 MB, and a database of more than 150 MB.
- It checks that the database opens, that its type contains "Country", and that a lookup
  gives a country. Then it replaces the old file and uses the new database. The agent does
  not restart.
- When a download fails, the agent keeps the old database, and tries again after 24 hours.
- The agent keeps the database in `<dataDir>/geoip/country.mmdb`, with the month in
  `<dataDir>/geoip/country.json`.

### The setting `geoip`

The setting `geoip` in `/etc/cloudfactory/agent.json` selects the database:

| Value | Effect |
| --- | --- |
| `"download"` (default) | The agent downloads the DB-IP Country Lite database each month. |
| `"off"` | The agent does not download a database. All countries are "unknown". |
| An absolute path | The agent uses that MaxMind DB file of countries, for example a GeoLite2-Country file. It does not download a database. |

To use a local file, for example the GeoLite2-Country database of MaxMind:

1. Copy the file to the server, for example to `/etc/cloudfactory/GeoLite2-Country.mmdb`.
2. Make sure that the user `cf-agent` can read the file.
3. Set `"geoip": "/etc/cloudfactory/GeoLite2-Country.mmdb"` in
   `/etc/cloudfactory/agent.json`.
4. Restart the agent: `systemctl restart cf-agent`.

The agent checks the local file as it checks a download. When the file changes, the agent
opens the new file within one hour. The panel shows the attribution of MaxMind for a
GeoLite2 database. For a different database, the panel shows no attribution. The license of
a different database is your responsibility.

## How the agent keeps the statistics

```text
 Caddy (cf-edge) ──► sitelogs.Receiver ──► tap ──► queue (20,000 entries) ──► aggregator
                                                                                 │
                         <dataDir>/stats/<website ID>/<YYYY-MM-DD>.json  ◄───────┘
```

- The receiver of the access log gives each entry to a tap of the statistics. The tap puts
  the entry in a queue of 20,000 entries and returns at once. When the queue is full, the
  agent drops the entry and counts it. The edge proxy never waits.
- When the aggregator cannot count an entry, it drops the entry, counts it and writes an
  error to the log of the agent. An entry of the access log cannot stop the agent.
- The aggregator keeps the current day of each website in memory. It writes the day to a
  file each minute and when the agent stops. It writes a new file and then renames it. The
  files have mode `0600`.
- When the agent starts, it reads the current day again. A day that ended while the agent
  was stopped closes when the agent starts.
- The agent keeps the websites that have statistics on in `<dataDir>/stats/websites.json`.
- The agent writes a file only for a day with requests.

## The limits

- The agent keeps 400 days. Each day, it deletes the files that are older.
- A range has at most 400 days. The default range is the last 30 days.
- Days are UTC days. The panel shows the dates in UTC.
- The statistics start when the user turns them on. The agent does not read the old access
  log.
- After a move of a website to a different server, the panel turns on the statistics on the
  new server. The new server counts from the move. The days from before the move stay on the
  old server, and the agent there deletes them with the old copy of the website. The panel
  shows only the days of the new server.
- The API permits 300 requests in each minute for each user, with the other tools of the
  websites.
