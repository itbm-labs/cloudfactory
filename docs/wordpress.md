# WordPress tools

This document describes the tools on the **WordPress** tab of a site that is ready: the
plugins and the themes, the users, the one-time sign-in links, the debug mode, the access
to wp-admin, the object cache and the publish of a staging copy. It also describes the plugins and the theme that a plan gives to each new
WordPress site. For the install, the updates, the restore point, WP-CLI and the staging copy,
refer to [architecture.md](architecture.md#wordpress-sites). For the maintenance mode, refer
to [edge.md](edge.md#maintenance-mode).

Not tested on a real server: the job `ConfigureWordPress` in a gVisor container, the install
of the theme of a plan, the sign-in plugin and the access rule of wp-admin in the edge
container. The test
`TestRealCaddyWordPressAdmin` checks the access rule with the Caddy build of the edge image.
Not tested on a real server: the job `SetWordPressObjectCache` and the plugin Redis Object
Cache with a Valkey database.
Not tested on a real server: the job `PublishStagingCopy`.

## How a change runs

Each change is a job `ConfigureWordPress` with two steps:

1. **Change WordPress.** The agent runs the WP-CLI commands of the change in the container of
   the website, as the website user. No shell is between the panel and WP-CLI.
2. **Check WordPress.** The agent reads the versions, the plugins, the themes, the users and
   the debug mode again.

The rules:

- To deactivate a plugin, the agent first runs `wp plugin deactivate` with all plugins, so
  that the plugin runs its deactivation code. Then it runs the command again with
  `--skip-plugins --skip-themes`. The second command deactivates the plugin also when the
  first command fails, for example because of a plugin with a fatal error.
- The commands that uninstall or delete use `--skip-plugins --skip-themes`. Thus a plugin
  with a fatal error does not stop the command that repairs the site.
- After an activation, the agent makes sure that WordPress loads with the plugins and the
  theme (`wp eval`). The agent also does this check when the command of the activation fails.
  When WordPress does not load, the agent runs the undo commands: it deactivates the plugin,
  or activates the theme that was active just before the change. The job fails with the error
  of PHP and the words "the agent undid the change". When the undo fails too, the error has
  the words "the agent could not undo the change". The error has these words also when the
  agent does not know the theme that was active before the change, for example when the job
  runs again after a restart of the agent.
- A job that fails keeps the output of its commands, and the panel reads the plugins, the
  themes and the users again.
- The panel refuses a change while a different WordPress job of the site runs (status 409).
- The panel refuses a change and a WP-CLI command while it makes a staging copy or a clone of
  the website (status 409). The automatic updates of the site wait until the copy is complete.
  Refer to [clones.md](clones.md).
- The history of WP-CLI commands on the **WordPress** tab has each change, with no
  passwords. The audit log also records each change.
- When the page cache of the website is on, the panel purges the cache after an activation,
  a deactivation and the delete of a plugin.
- The panel refuses a change when the website does not run, when WordPress is not ready, or
  when the customer is suspended.

## Plugins and themes

A user installs a plugin or a theme from one of these sources:

- A slug from WordPress.org, for example `contact-form-7`.
- The `https://` address of a ZIP file.

The rules:

- **Activate after the install** is for a slug only. A plugin or a theme from an address
  installs inactive, because the panel does not know its name before the install. Activate it
  in the list after the install.
- WordPress always has one active theme. To change the theme, activate a different theme.
  When the active theme is a child theme, you can activate its parent theme.
- **Delete** of a plugin deactivates the plugin and runs its uninstall code
  (`wp plugin uninstall --deactivate`). This is the same as **Delete** in wp-admin. The
  uninstall code can delete the data of the plugin.
- The panel does not delete the active theme or its parent theme. When you delete a theme, a
  child theme of that theme stops working.
- The panel shows the must-use plugins, the drop-ins and the plugins that are active in the
  full network, but it does not change them.

To install a plugin:

1. Open the website.
2. Open the **WordPress** tab.
3. In the **Plugins** card, click **Add plugin**.
4. In **Plugin**, type the slug or the address.
5. Optional: clear **Activate after the install**.
6. Click **Install plugin**.

![The dialog Add plugin with the slug classic-editor](screenshots/wordpress/14-add-plugin.png)

With the command line tool:

```sh
cf wordpress plugin-install shop.example.com contact-form-7 --activate
cf wordpress plugin-deactivate shop.example.com akismet
cf wordpress plugin-delete shop.example.com hello
cf wordpress theme-install shop.example.com astra
cf wordpress theme-activate shop.example.com astra
```

## Users

The **Users** card shows the users of the site from the last check: the ID, the user name,
the email address, the display name and the roles. The check reads 500 users or less. To
read the users again, click **Check for updates** in the WordPress card.

![The Users card with four users and the actions Sign in and New password](screenshots/wordpress/15-users.png)

### A new password

**New password** gives a new password to a user. The panel makes a password of 24 letters and
digits, and the API gives it one time. The password goes to WP-CLI on standard input, not in
the arguments. WordPress does not send an email to the user (`--skip-email`).

To give a user a new password:

1. In the **Users** card, click **New password** in the row of the user.
2. Click **Set new password**.
3. Copy the password. The panel does not show it again.

With the command line tool:

```sh
cf wordpress users shop.example.com
cf wordpress password shop.example.com 3
```

## Sign-in links

A sign-in link opens wp-admin with no password. It works one time, for 5 minutes. The 5
minutes start when the agent writes the link to the site.

- **Open WordPress admin** at the top of the **WordPress** tab makes a link for the
  administrator of the install. When the site does not have that administrator, the link is
  for the first administrator.
- **Sign in** in the **Users** card makes a link for that user.

How the link works:

1. The panel makes a random token of 32 bytes.
2. The job writes the must-use plugin `cloudfactory-sign-in.php` to the site. It writes the
   SHA-256 hash of the token, the user and the end time to the option
   `cloudfactory_sign_in`. The job is not in the history of WP-CLI commands. When a different
   file has the name of the plugin, the job stops and does not replace that file. The plugin
   goes in the directory of the must-use plugins of WordPress (`WPMU_PLUGIN_DIR`). By default,
   this is `wp-content/mu-plugins`. `WP_CONTENT_DIR` or `WPMU_PLUGIN_DIR` in `wp-config.php`
   can change it. That directory must be in the files of the website.
3. The panel gives the link `https://<site>/wp-login.php?cloudfactory-sign-in=<token>`. The
   panel does not keep the token. The link always uses `https`. It uses the address of the
   site in WordPress only when that address is the name of the website or a verified domain
   of the website, with no port. Otherwise, the link uses the name of the website.
4. The plugin compares the hash of the token in the link with the option. It removes the
   option, signs in the user and opens wp-admin. Only the request that removes the option
   signs in.

A new link replaces the previous link. A link that is not valid shows a page with the status
403. The audit log records each link with the user, but not the token.

The panel makes a link also while a different WordPress job of the site runs. The link works
when its job is complete.

When the site has an access list for wp-admin, the link works only from an allowed address,
because the link opens `wp-login.php`.

![The dialog with a one-time sign-in link](screenshots/wordpress/16-sign-in-link.png)

With the command line tool:

```sh
cf wordpress sign-in shop.example.com
cf wordpress sign-in shop.example.com --user 3
```

## Debug mode

The debug mode sets `WP_DEBUG` in `wp-config.php`. The errors of PHP go to the log of the
website. Open the **Logs** tab to see them.

- **On** sets `WP_DEBUG_DISPLAY` to `false` and `WP_DEBUG_LOG` to `false`, then `WP_DEBUG` to
  `true`. Thus the visitors do not see the errors.
- **Off** sets `WP_DEBUG` to `false`.
- The panel never sets `WP_DEBUG_LOG` to `true`. With `WP_DEBUG_LOG`, WordPress writes the
  errors to `wp-content/debug.log`, and each visitor can read that file.

Turn off the debug mode when you do not need it.

With the command line tool:

```sh
cf wordpress debug shop.example.com on
cf wordpress debug shop.example.com off
```

## Access to wp-admin

The edge proxy can limit wp-admin to some IP addresses and ranges. It refuses a request from
a different address with the status 403. The list applies to these paths, also for WordPress
in a directory:

- `/wp-admin` and each path in it.
- `/wp-login.php`, and each path that starts with `/wp-login.php`, for example
  `/wp-login.php/x`. PHP runs `wp-login.php` for these paths too.

The paths `/wp-admin/admin-ajax.php` and `/wp-admin/admin-post.php` stay open, because the
pages of the site use them for the forms and the requests of the visitors. A path that has a
different PHP file before these names is not open, for example
`/wp-admin/options.php/wp-admin/admin-ajax.php`. The list does not apply to `xmlrpc.php` and
to the REST API. To limit the requests to `xmlrpc.php`, use the sign-in limit on the
**Security** tab.

WordPress checks the password of a post that has a password in `wp-login.php`. Thus the
visitors from an address that is not in the list cannot open these posts.

The list is a part of the protection of the website. Refer to
[architecture.md](architecture.md#protection-of-a-website). A list can have 200 addresses and
ranges. An empty list opens wp-admin to all addresses. The change applies with no restart of
the website. The panel saves the list at once, and a job applies it to the edge proxy. The
card shows that job while it runs, and its error when it fails. Until the job is complete, the
edge proxy uses the previous list.

To limit wp-admin:

1. In the **WordPress admin access** card, type the addresses in **Allowed addresses**. Put
   one address or range on each line, or separate them with commas.
2. Click **Save**.

To open wp-admin to all addresses, click **Allow all addresses**.

![The card WordPress admin access with two addresses](screenshots/wordpress/17-admin-access.png)

With the command line tool:

```sh
cf wordpress admin-access shop.example.com
cf wordpress admin-access shop.example.com 192.0.2.10 198.51.100.0/24
cf wordpress admin-access shop.example.com --all
```

## Object cache

The object cache keeps the results of the database queries of WordPress in a Valkey database
of the website. The plugin Redis Object Cache from WordPress.org connects WordPress to Valkey.
The pages that the page cache cannot keep get faster, for example wp-admin, the cart of a
shop and the pages of a user that is signed in.

To turn on the object cache:

1. On the **WordPress** tab, find the **Object cache** card.
2. Turn on **Use Valkey for the object cache**.
3. Wait until the job is complete. The card then shows **On** and the name of the Valkey
   database.

To turn off the object cache, turn off **Use Valkey for the object cache**.

![The card Object cache with the object cache on](screenshots/wordpress/19-object-cache.png)

With the command line tool:

```sh
cf wordpress object-cache shop.example.com on
cf wordpress object-cache shop.example.com off
```

### How the object cache turns on

The panel makes a Valkey database with the name `<prefix>_wpcache`, and a user with the same
name. The database is in a Valkey database server of the customer on the server of the
website. When the customer has no Valkey database server with space on that server, the panel
makes one with the plan of the customer. Then the job `SetWordPressObjectCache` does these
steps:

1. **Create the Valkey database.** The agent makes the database and its user. It also makes
   the Valkey database server when it does not operate yet.
2. **Connect WordPress to Valkey.** The agent writes the connection to `wp-config.php`,
   between the lines `// BEGIN Cloudfactory object cache` and `// END Cloudfactory object
   cache`: the host `valkey.internal`, the port, the database number, the user and the
   password. The password goes to the agent only. The panel does not keep it.
3. **Turn on the object cache.** The agent installs and activates the plugin Redis Object
   Cache when the site does not have it. Then it runs `wp redis enable`, which copies the
   drop-in `object-cache.php` to `wp-content`.
4. **Check WordPress.** The agent makes sure that the object cache connects to Valkey and that
   WordPress loads.

When a step fails, the agent undoes the changes of the job:

- When the step **Turn on the object cache** started, or when `wp-config.php` has lines of the
  panel from an earlier job, the agent removes the drop-in. It deactivates the plugin when the
  panel activated it. Otherwise, the plugin and the drop-in of the site do not change.
- When WordPress does not load, the agent removes the drop-in file directly, as the website
  user.
- The agent removes its lines from `wp-config.php`. When it cannot remove the drop-in, the
  lines stay with `WP_REDIS_DISABLED`, which turns off the drop-in.
- The agent removes the Valkey database. The panel then removes the database from the list
  of the databases.

When the agent activates the plugin, it first adds a line to its lines in `wp-config.php`.
Thus the undo also deactivates the plugin when the job runs again after a restart of the
agent.

### How the object cache turns off

The job `SetWordPressObjectCache` does these steps:

1. **Turn off the object cache.** The agent removes the drop-in `object-cache.php` and
   deactivates the plugin. The plugin stays installed.
2. **Disconnect WordPress from Valkey.** The agent removes the lines of the panel from
   `wp-config.php`.
3. **Remove the Valkey database.** The agent removes the database and its user.
4. **Check WordPress.** The agent makes sure that WordPress loads.

When the job fails before step 4, the object cache stays on. Turn it off again. When step 4
fails, for example because a different plugin stops WordPress, the object cache is off. The
job shows the error of PHP.

### Rules and limits

- The server of the website must have an agent with Valkey. The token of the API must have the
  scope `databases:write`.
- The object cache uses the memory limit of the Valkey database server. When the memory is
  full, Valkey removes the keys that were not used for the longest time. WordPress then reads
  the data from its database again. Refer to [installation.md](installation.md#valkey).
- When Valkey does not answer, WordPress operates with no object cache. The connection uses
  the setting `WP_REDIS_GRACEFUL`.
- The PHP extension `redis` is not necessary. With no extension, the plugin uses its own PHP
  client. The extension is faster. To use it, turn it on on the **Runtime** tab.
- The job fails when `wp-config.php` already has settings `WP_REDIS_` of a connection, or
  when `wp-content` has a drop-in `object-cache.php` of a different plugin. Remove them, and
  try again.
- The panel does not remove the Valkey database of the object cache, and does not give its
  user a new password. To get a new password, turn the object cache off and on again.
- The panel does not deactivate or delete the plugin Redis Object Cache while the object
  cache is on. Turn off the object cache first.
- When `wp-config.php` is a symbolic link, the agent changes the file of the link. The website
  user must be able to change that file and its directory.
- A staging copy gets its own Valkey database with no data. The agent connects the copy to
  it. The copy never uses the Valkey database of the live site.
- A roll back of an update keeps the object cache as it is now. The restore point can be from
  before a change of the object cache. Thus the agent writes the connection to
  `wp-config.php` again, clears the object cache, and then activates the plugin and copies its
  drop-in when the restore removed them. When the object cache is off, the agent removes the
  drop-in and deactivates the plugin that the restore put back. A drop-in and a plugin that the
  site had before the roll back stay.
- After you restore a backup of the database, clear the object cache with
  `cf wordpress cli shop.example.com -- cache flush`.
- After a move of the website to a different server, the Valkey database stays on the old
  server, and WordPress operates with no object cache. Turn the object cache off and on
  again. The panel then removes the Valkey database on the old server, and makes a new one on
  the server of the website.

## Publish a staging copy

A staging copy is for tests. When the changes in the copy are good, publish the copy to its
live site. The **WordPress** tab of a staging copy has the card **Publish to the live site**.

![The card Publish to the live site of a staging copy](screenshots/wordpress/20-publish-card.png)

You select what goes to the live site:

- **Files**: WordPress, the plugins and the themes of the copy. This is the default.
  `wp-config.php` of the live site stays, so the live site keeps its database, its object
  cache and its constants. The uploads and the caches of the live site stay.
- **Uploads**: only with the files. The agent adds the uploads of the copy to the uploads of
  the live site. A file of the copy replaces the file of the live site with the same name.
  The other uploads of the live site stay.
- **Database**: the database of the copy replaces the database of the live site. The posts,
  comments, orders and users that the live site got after you made the copy go.

To publish a staging copy:

1. Open the staging copy.
2. Open the **WordPress** tab.
3. In **Publish to the live site**, select **Files**, **Uploads** and **Database**.
4. Click **Publish to live**.
5. Read the message, then click **Publish**.

![The dialog before the publish](screenshots/wordpress/21-publish-dialog.png)

The job `PublishStagingCopy` is a job of the live site. It has these steps:

1. **Check the sites.** The agent checks WP-CLI in the two sites. For the database, it reads
   the address and the value of `blog_public` of the live site, and the addresses of the copy.
2. **Save a restore point.** The agent saves a restore point of the live site, as before an
   update: the files with no uploads, and the database.
3. **Prepare the copy.** The website user of the copy reads the files of the copy. The agent
   writes them, and a dump of the database of the copy, in the home directory of the live
   website user. The copy does not change.
4. **Publish the copy.** The files and the database of the copy replace the files and the
   database of the live site. The agent replaces the addresses of the copy with the address
   of the live site, and the live site keeps its value of `blog_public`. The agent removes a
   sign-in link of the copy, and keeps the object cache and the page cache plugin of the live
   site.
5. **Health check.** The agent checks that WordPress loads, and that the live site answers.

When step 4 or 5 fails, the agent puts back the restore point. The live site then has the
files and the database from before the publish, and the **WordPress** tab of the live site
shows the error.

When the agent stops during step 4 or 5, the job runs again from step 1 after the restart. The
agent first puts back the restore point of the earlier try. Then it does the publish again.
When the agent cannot put back the restore point, the **WordPress** tab of the live site shows
the error. Then click **Roll back**.

The live site keeps the restore point. Its **Restore point** card shows the name of the staging
copy. To undo the publish, click **Roll back** on the **WordPress** tab of the live site.

![The restore point of the live site after a publish](screenshots/wordpress/22-publish-restore-point.png)

The rules:

- Only a staging copy of a WordPress site can go to its live site. The copy and the live site
  must be on the same server and must run, and WordPress must be ready in the two sites.
- The user must be able to change the live site. A team member with access only to the copy
  cannot publish it.
- The database needs a MariaDB database of each site on its server. A token needs the scope
  `databases:write` for the database.
- While the job runs, the panel refuses a WordPress job, a WP-CLI command, a restore from a
  backup, a move, a transfer and a removal of the copy and of the live site. The automatic
  checks and updates of the two sites wait until the job is complete.
- The restore point does not have the uploads. A roll back does not remove the uploads of the
  copy.
- The agent replaces the addresses with a plain replace, as for the staging copy. Thus the
  publish gives back the addresses that the staging copy changed.
- When the page cache of the live site is on, the panel purges the cache after the publish.
  The panel also purges the cache after a publish that failed in step 4 or 5, because the
  visitors could see the copy before the agent put back the restore point.

To publish with the CLI:

```sh
cf wordpress publish staging.acme.example --uploads --database
```

`--files=false --database` publishes only the database.

## Defaults of a plan

A plan can have plugins and a theme for each new WordPress site. The agent installs them when
it installs WordPress in a website of the plan. The sites that have WordPress do not change.

- The plugins of the plan install first, then the plugins of the install request. A plugin
  that is in the plan and in the request installs one time. The agent activates each plugin.
- A plan can have 10 plugins. An install request can have 10 more.
- The theme installs after the plugins. The agent activates the theme, and then it checks
  that WordPress loads. When WordPress does not load, or when WP-CLI gives an error, the agent
  activates the previous theme again.
- A plugin or a theme that does not install does not stop the install. The site is ready, and
  the **WordPress** tab shows the error. Install or activate the item on the tab.
- Each plugin and the theme is a name from WordPress.org, for example `wordfence`. The
  address of a ZIP file is not possible.

The **Install WordPress** card and the **New website** page show the plugins and the theme of
the plan.

To set the defaults of a plan (administrators only):

1. Open **Plans**.
2. Click **Edit** on the row of the plan.
3. In **New WordPress sites**, type the plugins in **Plugins**. Separate them with spaces or
   commas.
4. Type the theme in **Theme**.
5. Click **Save plan**.

To remove the defaults, clear **Plugins** and **Theme**, and save the plan.

![The fields New WordPress sites of a plan](screenshots/wordpress/18-plan-defaults.png)

## The API

| Request | What it does |
| --- | --- |
| `POST /v1/websites/{id}/wordpress/plugins` | Installs a plugin: `{"source": "...", "activate": true}`. |
| `PATCH /v1/websites/{id}/wordpress/plugins/{name}` | Activates or deactivates a plugin: `{"active": false}`. |
| `DELETE /v1/websites/{id}/wordpress/plugins/{name}` | Uninstalls and deletes a plugin. |
| `POST /v1/websites/{id}/wordpress/themes` | Installs a theme. |
| `PATCH /v1/websites/{id}/wordpress/themes/{name}` | Activates a theme: `{"active": true}`. |
| `DELETE /v1/websites/{id}/wordpress/themes/{name}` | Deletes a theme. |
| `GET /v1/websites/{id}/wordpress/users` | Gives the users of the last check. |
| `POST /v1/websites/{id}/wordpress/users/{userId}/password` | Gives a user a new password. |
| `POST /v1/websites/{id}/wordpress/sign-in` | Makes a sign-in link: `{"userId": 3}`, or `{}` for the administrator. |
| `PATCH /v1/websites/{id}/wordpress` | Turns the debug mode on or off: `{"debug": true}`. |
| `PATCH /v1/websites/{id}/wordpress` | Turns the object cache on or off: `{"objectCache": true}`. Send `objectCache` with no other field. |
| `PATCH /v1/websites/{id}/security` | Changes the access list of wp-admin: `{"wordpressAdmin": {"allow": ["192.0.2.10"]}}`. |
| `POST /v1/websites/{id}/wordpress/publish` | Publishes a staging copy to its live site: `{"files": true, "uploads": false, "database": true}`. The job is a job of the live site. |
| `PATCH /v1/plans/{id}` | Changes the defaults of a plan: `{"wordpressDefaults": {"plugins": ["wordfence"], "theme": "astra"}}`, with the other fields of the plan. A request with no `wordpressDefaults` keeps them. |

Each change of a website gives the status 202 with the job. A theme in a subdirectory of
`wp-content/themes` has one `/` in its name, for example `agency/client`. Encode it as `%2F` in
the path. Refer to `openapi/openapi.yaml`.
