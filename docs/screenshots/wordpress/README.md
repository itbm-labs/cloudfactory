# WordPress (FR-206)

These screenshots show the WordPress functions in the demonstration mode, with the sample data
of `api/database/seeders/DemoSeeder.php`. To see the same pages on your computer, refer to
[development.md](../../development.md).

### 1-wordpress-tab

The **WordPress** tab of a site with updates: the version, the updates of WordPress, the
plugins and the themes with their actions, the result of the last automatic update, the
restore point, the settings of the automatic updates, the users, the debug mode, the access
list of wp-admin, the WP-CLI commands and the maintenance mode.

![1-wordpress-tab](1-wordpress-tab.png)

### 2-select-updates

Two updates are selected. **Update selected** updates them with one restore point.

![2-select-updates](2-select-updates.png)

### 3-roll-back

**Roll back** puts back the restore point. The dialog says that the database also goes back.

![3-roll-back](3-roll-back.png)

### 4-wp-cli

A WP-CLI command and its output. The history has the commands with no passwords.

![4-wp-cli](4-wp-cli.png)

### 5-install-wordpress

**Install WordPress** on a running PHP website with no WordPress, and **Find WordPress** for a
site that the user uploaded with SFTP.

![5-install-wordpress](5-install-wordpress.png)

### 6-new-wordpress-website

The **New website** page with the application WordPress: the panel installs WordPress after it
makes the website.

![6-new-wordpress-website](6-new-wordpress-website.png)

### 7-administrator-password

The panel shows the password of the first administrator one time.

![7-administrator-password](7-administrator-password.png)

### 8-new-site-installed

The new site after the install.

![8-new-site-installed](8-new-site-installed.png)

### 9-rolled-back-update

A reseller sees an update that failed the health check. The agent put back the restore point.

![9-rolled-back-update](9-rolled-back-update.png)

### 10-phone-wordpress-tab

The **WordPress** tab at phone width (390 px).

![10-phone-wordpress-tab](10-phone-wordpress-tab.png)

### 11-staging-copy-dialog

**Make staging copy** of a WordPress site. The agent writes the database copy and its user to
`wp-config.php` of the copy, so the copy never uses the live database.

![11-staging-copy-dialog](11-staging-copy-dialog.png)

### 12-staging-copy-in-progress

The **WordPress** tab of the copy while the panel changes the site address and asks search
engines not to index the copy.

![12-staging-copy-in-progress](12-staging-copy-in-progress.png)

### 13-staging-copy-ready

The WordPress copy at its own address. Its automatic updates are off.

![13-staging-copy-ready](13-staging-copy-ready.png)

### 14-add-plugin

**Add plugin** installs a plugin from WordPress.org or from the `https://` address of a ZIP
file. After the activation, the agent makes sure that WordPress loads.

![14-add-plugin](14-add-plugin.png)

### 15-users

The users of the site from the last check, with a one-time sign-in link and a new password for
each user.

![15-users](15-users.png)

### 16-sign-in-link

**Open WordPress admin** gives a link that signs in one time, for 5 minutes, with no password.

![16-sign-in-link](16-sign-in-link.png)

### 17-admin-access

The debug mode and the access list of wp-admin. The card warns when the address of the user
is not in the list.

![17-admin-access](17-admin-access.png)

### 20-publish-card

The card **Publish to the live site** on the **WordPress** tab of a staging copy. The files and
the database are selected. The card warns that the database of the copy replaces the database
of the live site.

![20-publish-card](20-publish-card.png)

### 21-publish-dialog

The dialog before the publish names the live site. The restore point does not have the uploads.

![21-publish-dialog](21-publish-dialog.png)

### 22-publish-restore-point

The restore point of the live site after the publish names the staging copy. **Roll back** undoes
the publish.

![22-publish-restore-point](22-publish-restore-point.png)
