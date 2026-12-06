# Edge settings and pages of the brand

This document describes the settings of a website in the edge proxy that are not its
protection: the maintenance mode, the page cache and the panel-only mode. It also describes the
pages that the visitors see in place of a website. For the edge proxy and
the protection of a website, refer to
[architecture.md](architecture.md#the-edge-proxy).

## The pages

The panel makes four pages. Each page is a full HTML page with no script, no image and no
external file.

| Page | When the visitors see it |
| --- | --- |
| `maintenance` | The website is in maintenance mode. |
| `suspended` | The customer of the website is suspended. |
| `stopped` | The owner of the website stopped it. |
| `newWebsite` | The PHP website is new, and the owner did not upload files. |

Each page has the brand of the customer of the website: the name and the colour of the brand,
a link to the panel and the support email. The `suspended` and `stopped` pages have a link to
sign in to the panel. The `newWebsite` page says who hosts the website. The pages have no logo,
because a logo can be 256 KB and the agent keeps each page in its state.

The page has the header `Cache-Control: no-store` and the tag `<meta name="robots"
content="noindex">`.

### Texts of the pages

Each page has a title and a message. The panel has a built-in text for each one.

- An administrator changes the texts of the default brand. Go to **Settings** > **Brand** >
  **Website pages**.
- A reseller changes the texts of its own brand. Go to **Brand** > **Website pages**.
- The API is `/v1/edge-pages`. A website owner cannot change the texts.

A reseller that changed no text gets the built-in texts, never the texts of the default brand.
Thus a customer of a reseller never sees the hosting company.

The texts are plain text. The panel escapes each character, so a text cannot add HTML or a
script to the domain of a customer. An empty line in a message starts a new paragraph. A title
is one line of 120 characters or less. A message is 1000 characters or less.

When a brand changes its texts, its name, its colour, its support email or its panel domain,
the panel sends the new pages to each website of the brand that shows a page now: each stopped
website and each website in maintenance mode. The limit is 500 websites for each change. The
other websites get the new pages with their next job.

## Maintenance mode

In maintenance mode, the edge proxy gives the maintenance page with the status 503 and the
header `Retry-After: 600` to each visitor. Search engines keep the pages of the website when
they get the status 503. The container of the website continues to run.

The allowed addresses see the website. The edge proxy compares the address that connects to
it. The protection of the website (the IP address rules, the sign-in limit, the protected
paths and the firewall) applies to the allowed addresses.

To turn on maintenance mode:

1. Open the website.
2. Open the **Settings** tab. The **WordPress** tab also has the card.
3. In **Allowed addresses**, add the addresses that must see the website. Click **Allow my
   address** to add the address of your computer.
4. Optional: in **Message**, write a message for the visitors. An empty message uses the
   message of the brand.
5. Click **Turn on maintenance mode**.

To see the page before you turn it on, click **Preview the page**.

With the command line tool:

```sh
cf maintenance on shop.example.com --allow-me --message "The shop opens again at 14:00."
cf maintenance show shop.example.com
cf maintenance off shop.example.com
```

A change keeps the parts that it does not have. When you turn off maintenance mode, the
allowed addresses and the message stay for the next time.

Only a website with domains has a maintenance mode. A private website and a worker get no
requests from the internet. You cannot change the maintenance mode of a suspended customer.

## Page cache

The page cache keeps the pages of a website in the memory of the server. The edge proxy gives a
page from the cache to the visitors who did not sign in, with no request to the website. Thus
the pages open faster, and the website does less work. The cache is
[Souin](https://github.com/darkweak/souin) (`cache-handler` for Caddy) with the Otter memory
store.

### What the cache keeps

The cache keeps an answer to a GET or HEAD request for a page: a path with no file extension,
or a path that ends with `.html`, `.htm` or `.php`. The cache key is the method, the scheme, the
domain, the path and the query. All visitors who did not sign in get the same page.

These requests always go to the website:

- A request that is not GET or HEAD.
- A request with a cookie of a visitor who signed in to WordPress, who has products in a
  WooCommerce or Easy Digital Downloads cart, or who wrote a comment
  (`wordpress_logged_in_`, `wordpress_sec_`, `wp-postpass_`, `comment_author_`,
  `woocommerce_items_in_cart`, `woocommerce_cart_hash`, `wp_woocommerce_session_` and
  `edd_items_in_cart`). Other cookies, for example the cookies of statistics, do not stop the
  cache.
- A request with the header `Authorization`, for example to a password-protected path.
- A request with the header `Range`, and a request for server-sent events.
- The paths `/wp-admin/`, `/wp-login.php`, `/wp-cron.php`, `/wp-json/`, `/xmlrpc.php`,
  `/cart/`, `/checkout/`, `/my-account/` and `/.well-known/`.
- A request with the query parameter `add-to-cart`, `download_file`, `rest_route` or
  `wc-ajax`.
- The paths that the owner excludes.
- A file that is not a page, for example an image, a style sheet or a script.

The cache does not keep these answers:

- An answer with `Set-Cookie`. The edge proxy also adds `Cache-Control: no-store` to it.
- An answer with `Cache-Control: private` or `no-store`.
- An answer that is larger than 512 KB.

If the website changes a page for each visitor, it must set a cookie or send
`Cache-Control: private`. The header `Cache-Status` of each answer shows if the page came from
the cache.

### Turn on the page cache

1. Open the website.
2. Open the **Cache** tab.
3. In **Time in the cache**, select the time. The default is 10 minutes.
4. Optional: in **Paths that the cache does not keep**, add the paths, for example
   `/members/`.
5. Click **Turn on page cache**.

With the command line tool:

```sh
cf cache on shop.example.com --ttl 10m
cf cache exclude shop.example.com --add /members/
cf cache show shop.example.com
cf cache purge shop.example.com
cf cache off shop.example.com
```

The time is 60 seconds to 24 hours. A path has the same rules as a path of the protection: a
path that ends with `/` is the directory and all paths in it. The list has 50 paths or less.

Only a website with domains has a page cache. The plan of the website and the plan of its
reseller must have the switch
**Page cache** (`page_cache`). The switch is on by default. When an administrator turns off the
switch, the edge proxy stops the cache of the websites of the plan at the next job of each
website.

### Purge

A purge removes the pages of the website from the cache. These events start a purge:

- A change of the settings of the cache. The agent purges after it changes the route.
- The start and the end of maintenance mode. The allowed addresses can change the website in
  maintenance mode.
- A job that changes the files or the database: `ActivateRelease`, `Deploy`, `ExtractArchive`,
  `ImportDatabase`, `ImportFiles`, `InstallWordPress`, `Restore`, `RestoreWordPress`,
  `RunWpCli` and `UpdateWordPress`. The panel sends a `PurgeWebsiteCache` job after the job is
  successful.
- **Purge the cache** in the **Cache** tab, `cf cache purge` or
  `POST /v1/websites/{id}/cache/purge`.
- A change of the content of a WordPress site. Refer to [The purge plugin of
  WordPress](#the-purge-plugin-of-wordpress).

A change of a file through SFTP or the file manager does not start a purge. The page changes
when its time ends. Purge the cache to see the change at once.

The purge removes the pages of all domains of the website. It does not remove the pages of a
different website. A change of a route, for example a new domain, does not empty the cache.

A CDN in front of the website keeps its own copies of the pages. Purge the CDN too.

### The purge plugin of WordPress

The agent writes a must-use plugin to `wp-content/mu-plugins/cloudfactory-cache.php` in a
WordPress site with a page cache. The agent writes the file as the user of the website. It
writes the file again at each change of the cache and at each purge from the panel. It removes
the file when the cache is off. It removes only a file that has the text "Cloudfactory page
cache".

The plugin notes these changes in a request:

- A post or a page that visitors can see, or could see before the change, changes status or is
  deleted. A revision and an autosave do not change the pages.
- A new approved comment, a change of a comment, or a deleted comment.
- A change of a term, a menu, the widgets, the theme, the customiser or the reading settings.
- A plugin is turned on or off, or WordPress, a plugin or a theme is updated.
- The stock of a WooCommerce product changes.

At the end of a request with changes, the plugin sends one `PURGE` request to
`https://<home domain>/.cloudfactory/purge`, with the token of the website in the header
`X-Cloudfactory-Purge`. The route of the website in the edge proxy sends the request to the
agent, and sets the ID of the website. The agent:

- Refuses a wrong token with the status 403. The token is an HMAC-SHA256 of the ID of the
  website with a secret of the agent.
- Purges at most one time each second for each website. A purge in that second waits for the
  end of the second, so a change always gets a purge after it.

The plugin must reach the home domain of the site. If a CDN or a different proxy is in front of
the website, the purge does not reach the agent. The pages then change when their time ends.

### Memory

The cache of a server keeps a number of pages, not a number of bytes. The agent calculates the
number from the memory of the server: one sixteenth of the memory, from 64 MB to 2 GB, divided
by 512 KB, the largest page. For example, a server with 4 GB of memory keeps 512 pages, and a
server with 16 GB keeps 2048 pages. Most pages are smaller than 512 KB, so the cache usually
uses less memory. All websites on the server share the cache. When the cache is full, it
removes the pages that the visitors use least.

## Panel users only

A website can be for panel users only. Then only the users of the panel who can see the website
can open it, for example for an intranet, a staging site or a website that is not ready. The
edge proxy sends each other visitor to the sign-in page of the panel. The website does not
restart, and it does not need a plugin.

To turn on the mode, use one of these:

- The card **Panel users only** on the **Security** tab of the website. A WordPress site also
  has the card on the **WordPress** tab.
- `cf panel-only on WEBSITE`.
- `PATCH /v1/websites/{id}/access` with `{"panelOnly": true}`.

Only a website with domains can be for panel users only. The customer must not be suspended.

### How a user opens the website

```text
 Browser ──► website ──► edge route ──► agent /verify ──► no cookie: 302 to the panel
    │                                                       │
    │   panel /websites/{id}/open?to=<address>  ◄───────────┘
    │     The user signs in. The panel checks that the user can see the website, and
    │     signs a one-time ticket.
    └─► website /.cloudfactory/sign-in?t=<ticket>&to=<path>
          The agent checks the ticket, sets the access cookie, and sends the browser to the path.
```

1. The user opens the website. The edge proxy sends the request to the agent first. With no
   valid access cookie, the agent sends the browser to the page `/websites/{id}/open` of the
   panel, with the address of the request.
2. The user signs in to the panel, if necessary. The panel checks that the user can see the
   website, and records the sign-in in the audit log.
3. The panel signs a ticket for 60 seconds, and sends the browser to `/.cloudfactory/sign-in`
   on the domain of the request. A ticket works one time only.
4. The agent checks the ticket, and sets the cookie `__Host-cf-access` for 12 hours. The cookie
   is for the host only, with the attributes `Secure`, `HttpOnly` and `SameSite=Lax`.
5. The agent sends the browser to the path of the request. Each later request goes to the
   website after the agent checks the cookie.

The card has the button **Open the website**, and `cf panel-only open WEBSITE [PATH]` gives the
address of a ticket. The page of the panel accepts only an address on a domain of the website
that is not a redirect domain. Each other address opens the home page of the primary domain.

The panel is not part of each request. The agent checks the cookie with the key of the website,
so a website stays open to its users when the panel is stopped. A new sign-in needs the panel.

### Sign out all users

**Sign out all users** (`cf panel-only sign-out WEBSITE`) makes a new key for the website. The
cookies and the tickets of the old key are not valid. Each user must open the website from the
panel again. A user of the panel who loses access to the website can use the cookie until it
expires. Use **Sign out all users** to stop that at once.

### Limits

- The edge proxy keeps no pages of the website in the page cache. The settings of the page
  cache stay, and apply again when all visitors can open the website.
- Search engines, uptime checks, webhooks and other programs get a redirect to the panel
  (302). A request that is not GET or HEAD gets the status 401. Thus an uptime check of the
  website reports the status 302.
- The cookie is for one host. A user who opens a different domain of the website opens it from
  the panel again.
- The protection of the website and the maintenance mode apply after the check of the cookie.

## How the panel sends the pages

The panel keeps the maintenance mode, the page cache and the panel-only mode in the column
`edge` of the website. The key of the panel-only mode is encrypted. The panel keeps
the texts of a reseller in the column `edge_pages` of the customer. The texts of the default brand are in the
setting `edge_pages`.

The jobs do not have the pages. The panel makes the pages each time that it sends a job, as
for the protection. Thus a job that waited in the queue does not undo a later change.

- `SetWebsiteEdge` has the value `edge`: the maintenance mode with its page and allowed
  addresses, the page of a stopped website, the page cache and the panel-only mode. The agent
  changes only the route of the website. The value has the page cache only when the cache is
  on, the plan permits it, the website has domains and it is not for panel users only. The
  value has the panel-only mode (`access`) with the key and the sign-in page of the panel.
- `SetWebsitePower` has the value `edge`, so that a stop for a suspension gets the `suspended`
  page and a stop by the owner gets the `stopped` page.
- Each job with the website (for example `SetRuntime` and `Deploy`) has the value in
  `website.edge`.
- `CreateWebsite` has the value `defaultPage`: the `newWebsite` page.

When a suspension starts or ends, a website that its owner stopped before gets a
`SetWebsiteEdge` job with the new page.

## How the agent applies the settings

The agent checks the value before it changes the route:

- Each allowed address is an IPv4 or IPv6 address or a range, with no zone. The edge proxy gets
  the masked range, for example `203.0.113.0/24` for `203.0.113.7/24`.
- The list has 200 addresses or less.
- Each page is valid UTF-8 and 32 KB or less.
- The time of the page cache is 60 to 86400 seconds, and it has 50 excluded paths or less.
- The key of the panel-only mode has 32 bytes. The sign-in page is an `https` address with a
  host, and with no user and no fragment.

The route of a website has these handlers, in this order:

1. `log_append`, for the access log.
2. A stopped website: the stopped page with the status 503. The route has no other handler.
3. Panel users only: the path `/.cloudfactory/sign-in` goes to the agent. Each other request
   goes to the agent first, with the method GET and no body. An answer 2xx lets the request
   continue. Each other answer goes to the browser.
4. With a page cache: the purge path. A `PURGE` request to `/.cloudfactory/purge` goes to the
   agent.
5. The maintenance mode: a request from an allowed address goes to the next handler. Each other
   request gets the maintenance page with the status 503.
6. The protection of the website. Thus the firewall examines each request, also a request for
   a page in the cache.
7. With a page cache: the cache. A request that the cache does not keep goes to the website.
8. The website.

The route of a website with a path prefix (a path of a different website) has no page cache.

The agent keeps the value with the website in its state file. A start of the agent makes the
routes again with the value.

The agent writes the `newWebsite` page to `public/index.php` of a new PHP website, when the
document root is `public` and the directory is empty. The file starts with a PHP comment that
has the text "Cloudfactory made this page", so that the WordPress install replaces the file.
The agent refuses a page that has `<?`: the texts of a brand are not code.
