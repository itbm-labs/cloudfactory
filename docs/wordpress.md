# WordPress tools

This document describes the tools on the **WordPress** tab of a site that is ready: the
plugins and the themes, the users, the one-time sign-in links, the debug mode and the access
to wp-admin. It also describes the plugins and the theme that a plan gives to each new
WordPress site. For the install, the updates, the restore point, WP-CLI and the staging copy,
refer to [architecture.md](architecture.md#wordpress-sites). For the maintenance mode, refer
to [edge.md](edge.md#maintenance-mode).

Not tested on a real server: the job `ConfigureWordPress` in a gVisor container, the install
of the theme of a plan, the sign-in plugin and the access rule of wp-admin in the edge
container. The test
`TestRealCaddyWordPressAdmin` checks the access rule with the Caddy build of the edge image.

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
| `PATCH /v1/websites/{id}/security` | Changes the access list of wp-admin: `{"wordpressAdmin": {"allow": ["192.0.2.10"]}}`. |
| `PATCH /v1/plans/{id}` | Changes the defaults of a plan: `{"wordpressDefaults": {"plugins": ["wordfence"], "theme": "astra"}}`, with the other fields of the plan. A request with no `wordpressDefaults` keeps them. |

Each change of a website gives the status 202 with the job. A theme in a subdirectory of
`wp-content/themes` has one `/` in its name, for example `agency/client`. Encode it as `%2F` in
the path. Refer to `openapi/openapi.yaml`.
