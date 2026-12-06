# Clone a website

A clone is a new live website with a copy of a different website. Use a clone to start a new
website from a website that you have, for example a shop for a second country. The clone and
its source then change separately.

A clone is not a staging copy. A staging copy is for tests: search engines do not index it,
and its automatic updates of WordPress are off. A clone is a live website: search engines can
index it, and it keeps the settings of its source.

Not tested on a real server: the job `CreateWebsite` of a clone and the job `StageWordPress`
of a clone of a WordPress site.

## What the clone gets

The clone is on the server of its source, for the same customer. It gets these items from
its source:

- The files.
- A copy of each MariaDB and PostgreSQL database. Each copy is in the database server of its
  source database. Each database server gets one new database user with read-write access to
  the copies in it. The panel shows the passwords of the new users one time.
- A new, empty Valkey database for each Valkey database. The panel does not copy the data of a
  Valkey database.
- The environment variables, also the references to secret managers.
- The cron jobs. The cron jobs of the clone are off.
- The plan, the runtime, the limits, the PHP settings, the project environment and the settings
  of the edge proxy.

The clone does not get these items:

- The other domains of the source.
- The SFTP access and the SFTP keys.
- The membership in the networks of the customer. The clone gets its own member address when
  it joins a network.
- The backups of the source.
- The static copy of a WordPress site. The files of the static copy have the links of the
  source, so the visitors of the clone get WordPress. Publish a static copy of the clone when
  the clone needs one. Refer to [edge.md](edge.md#static-copy).
- The key of the panel-only mode. When only the users of the panel can open the source, the
  same applies to the clone, with a new key. Thus a sign-in to the source does not open the
  clone.

## Clone a website

1. Go to **Websites**.
2. Open the actions menu of the website.
3. Select **Clone website**.
4. Type the domain of the clone, for example `shop.example.com`.
5. Select **Clone website**.
6. Copy the passwords of the new database users. The panel shows them one time.
7. Put the new database users in the configuration of the clone, so that the clone does not
   change the data of its source. The panel does this for a WordPress site.
8. Turn on each cron job that the clone needs, on the **Cron jobs** tab of the clone.

The command line tool does the same:

```sh
cf websites clone shop.example.com --name shop.example.org
```

The API is `POST /v1/websites/{id}/clone` with the body `{"name": "shop.example.org"}`.

As for a new website, the edge proxy serves a new domain only after you prove control of it.
A subdomain of a verified domain of the customer does not need the proof. For a different
domain, add the DNS TXT record that the **Domains** tab of the clone shows.

## A clone of a WordPress site

The panel changes the clone of a WordPress site in two jobs:

1. The job `CreateWebsite` sets the database copy and its new user in `wp-config.php` of the
   clone. Thus the clone never connects to the database of its source.
2. When the clone runs, the job `StageWordPress` replaces the addresses of the source with the
   address of the clone in the database copy. Then it checks WordPress.

The job of a clone does not ask search engines not to index the site, and does not set
`WP_ENVIRONMENT_TYPE`. The clone keeps the automatic updates of its source. The panel does
this only when the WordPress site of the source is ready and its database is a MariaDB
database of the website. For a different site, the clone has the files only. Then set the
database in `wp-config.php` of the clone.

When the object cache of the source is on, the clone gets its own Valkey database for the
object cache. Refer to [wordpress.md](wordpress.md#object-cache).

## Rules and limits

The panel refuses a clone in these conditions:

- The source is a staging copy, a preview of a pull request or an app website.
- The source is a private website or a worker. These websites have no domain.
- The source failed. Repair the source first.
- The source has a database in a database server on a different server.
- A database server has no space for the database copies.
- The plan of the customer allows no more websites.
- The server of the source does not accept new websites. An administrator can still clone
  the website. Refer to [server-groups.md](server-groups.md#stop-new-websites-on-a-server).
- The API token does not have the scope `databases:write`, and the source has databases. The
  answer has the passwords of the new database users.
- The user is a team member with a list of websites. Such a member cannot add websites.

When the panel cannot make the clone, the website of the clone shows the cause. You cannot
make the clone again with **Try again**, because the panel does not keep the passwords of the
database copies. Delete the clone, and clone the website again.

The panel does not start a move of the source while the job that makes a clone of it runs.
That job reads the files of the source on its server.
