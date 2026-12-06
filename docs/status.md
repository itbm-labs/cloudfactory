# Status of release 0.1

The specification, section 10, gives the contents of release 0.1 (Foundation). This document
shows what this repository has now.

Each item is one paragraph, with a blank line before it and after it. Thus two pull requests
that change different items do not conflict. Change the item of your feature. Put a new item
after the item that is nearest to it in subject, not at the end of the list. Each item has
one feature. In the list **Where**, put one path on each line.

## Complete

- Web panel with all screens of the specification, section 9, and their actions

  Where: `web/`

- Web panel on the real API (live mode). The production build uses it.

  Where: `web/src/api/live.ts`

- Theme and language of each user: each user chooses a theme (system, light or dark) and a language. The default brand and the brand of each reseller give the defaults. The sign-in page gets the defaults of the brand of its domain. The web panel has a dark theme, with the colours of the brand made easy to see on it. The user menu selects the theme and the language

  Where:

  - `api/app/Http/Controllers/Api/InterfacePreferenceController.php`
  - `api/app/Services/InterfacePreferences.php`
  - `docs/interface.md`
  - `web/public/theme.js`
  - `web/src/api/interface.ts`
  - `web/src/components/UserMenu.tsx`
  - `web/src/lib/theme.ts`
  - `web/src/styles/app.css`

- Translations of the web panel: i18next with the ICU message format, one catalogue for each source file, and German as a pilot. The files in `web/src/i18n/migrated.txt` are in German. The other pages, the texts of the API, dates and numbers are in English

  Where:

  - `docs/translations.md`
  - `web/src/i18n/index.ts`
  - `web/src/i18n/Language.tsx`
  - `web/src/i18n/migrated.txt`
  - `web/src/locales/de/`

- One console for each role: an administrator console, a reseller console and an owner console, each with its own menu and first page

  Where: `web/src/lib/roles.ts`, `web/src/App.tsx`

- Setup checklist for the administrator, with the effect of each open item

  Where: `api/app/Http/Controllers/Api/SetupController.php`, `web/src/pages/SetupPage.tsx`

- Account page for owners and resellers: plan, use, provider and users

  Where: `api/app/Http/Controllers/Api/AccountController.php`, `web/src/pages/AccountPage.tsx`

- Plan switches for DNS hosting, email, Git deploys, restore by owners, staging copies, the web terminal and commands, and WordPress. The plan of the reseller of a customer must also allow each switch. The account page shows the features of the plan. Refer to [plans.md](plans.md#features)

  Where:

  - `api/app/Plans/Features`
  - `api/app/Plans/PlanFeatures.php`
  - `web/src/features/PlanFeatureFields.tsx`
  - `docs/plans.md`

- Limits of the disk operations (IOPS) and of the files (inodes) of each website, in the plan and for one website. Not tested on a real server: the cgroup IOPS limit and the inode limit of the user quota

  Where:

  - `api/app/Plans/WebsiteLimits.php`
  - `agent/internal/quadlet/quadlet.go`
  - `agent/internal/host/quota.go`

- Server groups and the placement of new websites: an administrator puts servers in groups and gives a plan a group. A plan with a group puts its new websites only on the servers of the group. Only the plans with a reserved group can use its servers. Each group has a placement policy (fewest websites, least load in the last 30 minutes, or random), and the plans with no group use the default policy. The switch **Accept new websites** of a server stops new websites, database servers and mail domains on the server. The join token of a new server can give its group and its location. The page **Server groups**, `cf server-groups` and `/v1/server-groups`. Not tested on a real server: the policy least load with the load numbers of real agents

  Where:

  - `api/app/Services/Placement.php`
  - `api/app/Http/Controllers/Api/ServerGroupController.php`
  - `api/routes/api/server-groups.php`
  - `web/src/pages/ServerGroupsPage.tsx`
  - `web/src/api/serverGroups.ts`
  - `cli/cmd/cf/servergroups.go`
  - `docs/server-groups.md`

- Servers at cloud providers: an administrator adds an account of a provider on the page **Server providers**, and creates a server there with **Servers > Create at a provider**. The dialog shows only the locations, the server types with 1 GB of memory and 20 GB of disk or more, and the Debian 13 and Ubuntu 26.04 LTS images that the provider offers, with the prices. The panel makes a join token for this server that works one time for 60 minutes, makes cloud-init user data that installs Cloudfactory and joins the panel, and asks the plugin of the provider to create the server. The page **Servers** shows the server as **Creating at Hetzner** until it joins, and as **Did not join** with a link to the console of the provider after 60 minutes. The removal of a server can also delete it at the provider. A plugin offers a provider with `serverProviders` and the trial contract `cf-server-provider/1`. The first plugin is Hetzner Cloud (`plugins/server-hetzner`). `cf server-providers`, `cf servers create`, `/v1/server-provider-accounts` and `/v1/provider-servers`. Refer to [installation.md](installation.md#create-a-server-at-a-provider) and [plugins.md](plugins.md#server-providers). Not tested on a real server: the Hetzner Cloud API (the tests use a fake Hetzner API), cloud-init with the user data, and the join of the new server. Not done yet: DigitalOcean and Vultr

  Where:

  - `api/app/Services/ServerProviders/Providers.php`
  - `api/app/Services/ServerProviders/ProviderServers.php`
  - `api/app/Services/ServerProviders/UserData.php`
  - `api/app/Http/Controllers/Api/ServerProviderAccountController.php`
  - `api/app/Http/Controllers/Api/ProviderServerController.php`
  - `api/app/Console/Commands/CheckProviderServers.php`
  - `api/routes/api/server-providers.php`
  - `web/src/api/serverProviders.ts`
  - `web/src/pages/ServerProvidersPage.tsx`
  - `web/src/pages/ProviderServers.tsx`
  - `cli/cmd/cf/serverproviders.go`
  - `plugins/server-hetzner`
  - `docs/installation.md`
  - `docs/plugins.md`

- Plans that resellers make for the customers below them. Each plan must fit in the plan of the reseller, and only the customers below the reseller can have it. The reseller or an administrator can delete a plan that nobody has. The mailboxes and the mail storage of all customers below a reseller count against the plan of the reseller, and the plan of each reseller above a customer must allow a switch. Refer to [plans.md](plans.md#plans-of-a-reseller)

  Where:

  - `api/app/Plans/ResellerPlanFit.php`
  - `api/app/Http/Controllers/Api/PlanController.php`
  - `api/app/Plans/MailTotals.php`
  - `web/src/pages/PlansPage.tsx`
  - `docs/plans.md`

- Transfer of a website to a different customer, by an administrator or by a reseller with the two customers below it (**Settings > Customer**, `cf websites transfer` and `/v1/websites/{id}/transfer`). The staging copies, the previews, the database servers that only the website uses, and the mail domains and the DNS zones with the name of a domain of the website go with it. A database server gets a free name and a free port of the new customer when it needs them. The plans of the new customer and of the resellers above it must have the room and the features. The plugins get the hook `website.transferring` and the event `website.transferred`. Refer to [installation.md](installation.md#transfer-a-website-to-a-different-customer). A mail domain or a DNS zone that a different website needs, an alias with its mailbox on the other side, a zone with zone transfers, and a container image of the old customer stop the transfer. The records of the website in a zone that stays become records of the old customer. When a job of the transfer fails, the next job of the website or of the database server sends the failed step again. Not tested on a real server: the agent writes the address of the new customer into the units, the hosts files and the firewall. Not done yet: the application must get the new database host by hand

  Where:

  - `api/app/Services/WebsiteTransfer.php`
  - `api/app/Http/Controllers/Api/WebsiteTransferController.php`
  - `agent/internal/actions/transfer.go`
  - `web/src/pages/website/TransferDialog.tsx`
  - `cli/cmd/cf/sitetransfer.go`
  - `docs/installation.md`

- Password reset by email: a link that works one time for 60 minutes, to the panel domain of the brand of the user

  Where: `api/app/Http/Controllers/Api/PasswordResetController.php`, `web/src/pages/PasswordResetPages.tsx`

- Passkeys (FR-103): a user adds, renames and removes passkeys in **Settings**, and signs in with a passkey in place of the password and the TOTP code. A passkey must verify the user, and works only on the panel domain where the user added it

  Where: `api/app/Services/Passkeys.php`, `api/app/Http/Controllers/Api/PasskeyController.php`, `web/src/lib/webauthn.ts`, `web/src/features/Passkeys.tsx`

- Single sign-on with OpenID Connect and SAML 2.0: an administrator adds providers in **Settings > Single sign-on**, and the sign-in page shows a button for each provider. A user connects the account in **Settings**, or the panel connects the user with the same verified email of an accepted domain. The panel still asks for TOTP when TOTP is on

  Where: `api/app/Services/Sso`, `api/app/Http/Controllers/Api/SsoController.php`, `api/app/Http/Controllers/Api/IdentityProviderController.php`, `web/src/features/SingleSignOn.tsx`, `web/src/pages/SsoPage.tsx`

- New image tags from the registry: the panel checks each hour and accepts a tag only with a good signature (FR-1110)

  Where: `api/app/Services/ImageUpdateChecker.php`

- Host CPU, memory and disk use in the agent report

  Where: `agent/internal/status`

- CPU, memory and disk use of each website in the agent report

  Where: `agent/internal/actions/observe.go`

- Usage history and usage alerts: the agent reports the traffic of each website (from the metrics of the edge proxy) and of each server. The panel keeps buckets of 5 minutes for 8 days and of 1 hour for 400 days, and shows graphs of CPU, memory, disk and traffic for each website, server and database server (**Usage** tab, server page). A plan can have a bandwidth limit for each month. An alert opens at the warning threshold of a limit (80% by default) and becomes critical at the critical threshold (95%). The page **Usage alerts** shows the alerts of each role, and an administrator sets the thresholds. The events `UsageAlertRaised` and `UsageAlertResolved` and the email notifier deliver them. A mailbox gets an alert at 90% of its size limit, and a critical alert at 98% (FR-603). The panel does not stop a website at a limit because of an alert

  Where: `agent/internal/caddy/traffic.go`, `api/app/Services/UsageRecorder.php`, `api/app/Http/Controllers/Api/UsageController.php`, `web/src/components/UsageCharts.tsx`, `web/src/pages/AlertsPage.tsx`

- Panel API: accounts, users with temporary passwords, scoped tokens, TOTP, customers, plans, websites, domains, runtimes, databases, backups, servers, images, rollouts, jobs and audit events

  Where: `api/`

- Users: administrators and resellers add users, reset passwords and delete users in the web panel and the CLI. Root on the panel server can reset a password and remove a sign-in lock

  Where: `api/app/Http/Controllers/Api/UserController.php`, `web/src/pages/CustomersPage.tsx`, `cli/cmd/cf/admin.go`

- Team roles: each user has a team role in its account: manager, support, operator, collaborator or viewer. A sign-in session has the scopes of the role. The settings of the panel that apply to all customers need the scope `platform`, and a request that shows a secret needs the write scope. The web panel shows only the pages of the scopes of the session. A manager adds members to the team of the own account, changes their roles and removes them. A new role signs the member out. Each account keeps at least one manager. A collaborator or a viewer of a website owner can have a list of websites: the member then sees and changes only those websites

  Where:

  - `api/app/Enums/TeamRole.php`
  - `api/app/Http/Controllers/Api/AuthController.php`
  - `api/app/Http/Controllers/Api/TeamController.php`
  - `api/app/Http/Middleware/EnsureScope.php`
  - `api/app/Http/Middleware/EnsureWebsiteList.php`
  - `api/app/Models/AccessToken.php`
  - `cli/cmd/cf/team.go`
  - `web/src/lib/roles.ts`
  - `web/src/pages/TeamPage.tsx`

- Session controls: each user sees its sign-in sessions, with the device and the address, and signs out one session or all other sessions. A manager signs out all sessions of a team member. An administrator sets the networks that administrators use the panel from, and the domain names that nobody can add

  Where:

  - `api/app/Http/Controllers/Api/SecurityPolicyController.php`
  - `api/app/Http/Controllers/Api/SessionController.php`
  - `api/app/Services/SecurityPolicy.php`
  - `web/src/features/SecurityPolicy.tsx`
  - `web/src/features/Sessions.tsx`

- Sign in as a customer: an administrator, or a reseller for its own customers, starts a support session as a user of a customer. The session ends after 60 minutes, and needs a reason, the password and a TOTP code. The user gets an email, sees the session and can end it. The audit log records each change with the staff member

  Where:

  - `api/app/Http/Controllers/Api/SupportSessionController.php`
  - `api/app/Services/SupportSession.php`
  - `web/src/features/SupportSession.tsx`

- A PostgreSQL database for the panel, and HTTPS with a pinned certificate between the panel and the agent on the panel server

  Where: `agent/internal/quadlet`, `install/install.sh`

- The panel certificate: a new panel gets a certificate from its own CA, also for `localhost` and `panel.localhost`. An administrator downloads the root certificate and changes to Let's Encrypt in **Settings > Panel certificate**. The agent goes back to the previous method if the new certificate does not come

  Where: `agent/internal/caddy/panelcert.go`, `api/app/Http/Controllers/Api/PanelCertificateController.php`, `web/src/pages/SettingsPage.tsx`

- A firewall for the connections that a website opens: no private networks, no cloud metadata service, no port 25, and only the database servers of its own customer

  Where: `install/install.sh`, `agent/internal/actions/instances.go`

- Database servers: a customer makes database servers as it makes websites. The plan of the customer gives their number. The plan of a database server gives its limits and the number of its databases. Each database server has its own Unix user, and the user quota of that user applies its disk limit. On a file system with no user quotas, a disk image applies the limit

  Where: `api/app/Services/DatabaseServers.php`, `api/app/Http/Controllers/Api/DatabaseServerController.php`, `agent/internal/actions/dbserver.go`, `agent/internal/actions/dbdisk.go`, `web/src/features/DatabaseServersPanel.tsx`, `cli/cmd/cf/dbservers.go`

- Storage servers (part 1 of 5): a server with the role `storage` gets an S3 endpoint with a TLS certificate. An administrator makes one storage instance for a customer: one SeaweedFS 4.55 process in its own gVisor sandbox, with its own Unix user and limits. The page **Storage**, `cf storage` and `/v1/storage-instances`. Not done yet: the buckets, the keys, the website variables, the presigned links, the status and usage report of the storage instances, the usage alerts and the backups of the buckets. Not tested on a real server: the SeaweedFS image, the unit in gVisor and the memory use

  Where:

  - `api/app/Services/Storage`
  - `api/app/Http/Controllers/Api/StorageInstanceController.php`
  - `api/app/Http/Controllers/Api/StorageServerController.php`
  - `agent/internal/actions/storage.go`
  - `agent/internal/actions/storageroot.go`
  - `agent/internal/quadlet/storage.go`
  - `images/seaweedfs`
  - `web/src/pages/StoragePage.tsx`
  - `web/src/features/StorageServerCard.tsx`
  - `cli/cmd/cf/storage.go`
  - `docs/storage.md`

- Email: an administrator turns on a mail server (Stalwart) for a server. A customer adds mail domains with their DNS records, mailboxes with a size limit, aliases and forwarders. The email page shows the mailboxes that are 90% full or more. The plan gives the number and the total size of the mailboxes

  Where:

  - `api/app/Http/Controllers/Api/MailDomainController.php`
  - `api/app/Services/Mail.php`
  - `agent/internal/actions/mail.go`
  - `agent/internal/stalwart`
  - `images/mail`
  - `web/src/pages/EmailPage.tsx`
  - `cli/cmd/cf/mail.go`

- Webmail: each mail server has a webmail (Bulwark). A mailbox can encrypt its stored mail with OpenPGP keys that the panel makes

  Where:

  - `api/app/Services/Mail.php`
  - `agent/internal/actions/mail.go`
  - `images/mail`
  - `web/src/pages/EmailPage.tsx`

- Autoresponder: a mailbox can have an autoresponder with a first and a last day. The filter rules of the webmail continue to operate while the autoresponder is on

  Where:

  - `api/app/Http/Controllers/Api/MailAutoresponderController.php`
  - `agent/internal/actions/autoresponder.go`
  - `web/src/pages/Autoresponder.tsx`
  - `cli/cmd/cf/autoresponder.go`

- Backups of the mailboxes: the panel makes a backup of each mailbox each night, and the owner restores the messages of a backup

  Where:

  - `agent/internal/actions/mailbox_backup.go`
  - `web/src/pages/MailboxBackups.tsx`
  - `cli/cmd/cf/mailbackups.go`

- Mail clusters and mail settings: an administrator makes mail clusters of 3 or 5 servers. An administrator sets the spam filter and an outbound relay of each mail server. The image has the rules of the spam filter

  Where:

  - `api/app/Services/MailSettings.php`
  - `agent/internal/stalwart`
  - `images/mail`
  - `web/src/pages/MailSettings.tsx`

- Delivery log: the agent reads the log of the mail server from the journal of the host and gives one entry for each step of a message: accepted, delivered, junk, deferred, bounced or refused. The owner of a mail domain searches the entries of the domain by address, status, words and time on the Email page (tab **Delivery log**) or with `cf mail logs`. An administrator searches the full mail server of a server. In a mail cluster, the panel merges the journals of the members

  Where:

  - `agent/internal/maillogs`
  - `api/app/Services/MailLogs.php`
  - `web/src/pages/MailLogs.tsx`
  - `cli/cmd/cf/maillogs.go`

- Filter rules: the user of a mailbox makes filter rules in the webmail. A rule moves, copies, marks, tags, forwards, refuses or deletes a message. On the Email page, the menu of a mailbox opens the filter rules in the webmail

  Where:

  - `agent/internal/stalwart/filters.go`
  - `agent/internal/stalwart/autoresponder.go`
  - `web/src/pages/FilterRules.tsx`

- Uptime checks: the panel requests up to 5 addresses of each public website on a schedule (each 1 to 60 minutes), from the panel server. A check can expect an HTTP status and a text. After the number of failed requests in a row that the check has, the panel opens an incident and sends the email `uptime.down`, and sends `uptime.up` when the address answers again. Plugins get the same events. The panel connects only to public addresses that it checked, and does not follow redirects. The **Uptime** tab of a website shows the last 24 hours, the response time, the last 30 days and the incidents. The page **Uptime checks** shows the checks of all websites. `cf uptime-checks` does the same work

  Where: `api/app/Services/Uptime`, `api/app/Http/Controllers/Api/UptimeController.php`, `web/src/pages/website/UptimeTab.tsx`, `web/src/pages/UptimePage.tsx`, `cli/cmd/cf/uptime.go`

- File manager, logs, cron jobs and deploys from Git for each website, in the API, the agent, the web panel and the CLI. The file manager makes and extracts archives (zip, tar, tar.gz and tar.bz2) as jobs, and changes permissions, also for a full directory. The agent does all of this work as the Unix user of the website, and the root helper has no new operation for it

  Where: `api/app/Http/Controllers/Api/FileController.php`, `LogController.php`, `CronJobController.php`, `DeployController.php`, `agent/internal/actions/files.go`, `cron.go`, `deploy.go`, `agent/internal/sitefiles`, `web/src/features/FileManager.tsx`, `web/src/pages/website/`, `cli/cmd/cf/sitetools.go`

- WordPress (FR-206): a one-click install on the **New website** page or on the **WordPress** tab, with a MariaDB database and user. In the API, the agent, the web panel and the CLI (`cf wordpress`)

  Where:

  - `api/app/Services/WordPress.php`
  - `api/app/Http/Controllers/Api/WordPressController.php`
  - `agent/internal/actions/wordpress.go`
  - `web/src/pages/website/WordPressTab.tsx`
  - `cli/cmd/cf/wordpress.go`

- WordPress updates: updates of WordPress, plugins and themes with a restore point (the files with no uploads, and the database), a health check and an automatic roll back. Automatic updates in the maintenance window of the server, with settings for each site. **Roll back** of the last update

  Where:

  - `api/app/Services/WordPress.php`
  - `agent/internal/actions/wordpress.go`
  - `web/src/pages/website/WordPressTab.tsx`
  - `cli/cmd/cf/wordpress.go`

- WP-CLI commands with no shell, with a history and an audit log with no passwords

  Where:

  - `api/app/Http/Controllers/Api/WordPressController.php`
  - `agent/internal/actions/wordpress.go`
  - `web/src/pages/website/WordPressTab.tsx`
  - `cli/cmd/cf/wordpress.go`

- WordPress staging: a staging copy of a WordPress site connects to its database copy, gets the address of the copy and asks search engines not to index it

  Where:

  - `api/app/Services/WordPress.php`
  - `agent/internal/actions/wordpress_staging.go`
  - `web/src/pages/website/WordPressTab.tsx`

- Protection of each website in the edge proxy: a firewall (Coraza with the OWASP Core Rule Set) in the mode off, detect or block, with rules that are off and paths with no firewall, the last firewall events, IP address allow and block lists, password-protected paths and a sign-in limit for each IP address. The **Security** tab of a website, `cf security` and `/v1/websites/{id}/security`. The change applies with no restart of the website. Not tested on a real server: the edge image with the two new Caddy modules in gVisor

  Where: `agent/internal/caddy/security.go`, `agent/internal/actions/security.go`, `api/app/Services/WebsiteSecurity.php`, `api/app/Http/Controllers/Api/SecurityController.php`, `web/src/pages/website/SecurityTab.tsx`, `cli/cmd/cf/security.go`, `images/edge/Containerfile`

- Maintenance mode of each website in the edge proxy, with allowed IP addresses and an own message, and branded pages for maintenance, a suspended website, a stopped website and a new PHP website. The pages have the name, the colour, the panel link and the support email of the brand. The administrator and each reseller change the texts of the pages (**Website pages** on the brand page, `/v1/edge-pages`), and the panel sends the new pages to the websites that show one. The **Settings** and **WordPress** tabs of a website, `cf maintenance` and `/v1/websites/{id}/maintenance`. The change applies with no restart of the website. Not tested on a real server: the maintenance route and the pages in the edge container

  Where: `agent/internal/caddy/pages.go`, `agent/internal/actions/edge.go`, `api/app/Services/EdgePages.php`, `api/app/Services/WebsiteEdge.php`, `api/app/Http/Controllers/Api/MaintenanceController.php`, `api/app/Http/Controllers/Api/EdgePageController.php`, `web/src/pages/website/MaintenanceCard.tsx`, `web/src/features/EdgePages.tsx`, `cli/cmd/cf/maintenance.go`

- Page cache of each website in the edge proxy (Souin with the Otter memory store), after the protection of the website. It keeps the pages for the visitors who did not sign in, and skips the requests with the sign-in, cart and comment cookies of WordPress and WooCommerce, the administration, cart and checkout paths, files, answers with a cookie and the excluded paths. The time is 60 seconds to 24 hours. The panel purges the cache after each deploy, restore, import, WordPress update and WP-CLI command, and a must-use plugin of WordPress purges it when the content changes, through the purge path of the edge route and the agent. The memory of the cache is one sixteenth of the memory of the server, from 64 MB to 2 GB. The plan switch `page_cache`. The **Cache** tab of a website, `cf cache` and `/v1/websites/{id}/cache`. The change applies with no restart of the website. Not tested on a real server: the cache module in the edge container in gVisor, and the purge from a WordPress site through pasta

  Where: `agent/internal/caddy/cache.go`, `agent/internal/actions/cache.go`, `agent/internal/edgehooks/`, `api/app/Services/WebsiteCache.php`, `api/app/Http/Controllers/Api/CacheController.php`, `web/src/pages/website/CacheTab.tsx`, `cli/cmd/cf/cache.go`, `docs/edge.md#page-cache`

- Panel users only for each website in the edge proxy: only the users of the panel who can see the website can open it. The edge route asks the agent first, and the agent checks an HMAC access cookie of the website for 12 hours. A visitor with no cookie goes to the page `/websites/{id}/open` of the panel, which signs a one-time ticket for 60 seconds. The panel is not part of each request. **Sign out all users** makes a new key. The website has no page cache in this mode, and programs such as uptime checks get a redirect (302). The card **Panel users only** on the **Security** and **WordPress** tabs, `cf panel-only` and `/v1/websites/{id}/access`. The change applies with no restart of the website. Not tested on a real server: the check through the edge container in gVisor

  Where: `agent/internal/caddy/access.go`, `agent/internal/edgehooks/access.go`, `agent/internal/actions/access.go`, `api/app/Services/WebsiteAccess.php`, `api/app/Http/Controllers/Api/AccessController.php`, `web/src/pages/website/PanelOnlyCard.tsx`, `web/src/pages/OpenWebsitePage.tsx`, `cli/cmd/cf/panelonly.go`. Docs: [edge.md](edge.md#panel-users-only).

- Malware scan of each website with ClamAV: a scan now and a weekly schedule, the infected files of the last scan with a delete action, the last 20 scans, and the email `malware.found`. The scan runs as the website user in a gVisor container with no network, with the website and the signatures read-only. The **Security** tab of a website, `cf security scan` and `/v1/websites/{id}/malware-scans`. The image workflow checks the scan image with a test signature. Not tested on a real server: freshclam as `cf-scan` and the scan container with `systemd-run --user` in gVisor

  Where: `agent/internal/actions/scan.go`, `agent/internal/quadlet/scan.go`, `images/scan/Containerfile`, `api/app/Services/MalwareScans.php`, `api/app/Http/Controllers/Api/MalwareScanController.php`, `web/src/pages/website/MalwareScanCard.tsx`, `cli/cmd/cf/security.go`

- Run a command and the command log: a user runs one command line in the container of a website, without a terminal, in the web panel (**Commands**), the API and the CLI (`cf commands run`). The panel records each command before it runs: the user or the token, the time, the IP address, and then the exit code and the end of the output

  Where: `api/app/Http/Controllers/Api/WebsiteCommandController.php`, `agent/internal/actions/command.go`, `web/src/pages/website/CommandsTab.tsx`, `cli/cmd/cf/commands.go`

- The web terminal: a user opens a shell in the container of a website, as the website user, in the web panel (**Commands**). The terminal relay of the panel connects the browser to the agent. The command log keeps each command line of the session. The panel keeps each session with a recording of the output

  Where: `agent/internal/actions/terminal.go`, `agent/internal/termlog`, `agent/internal/relay`, `api/app/Http/Controllers/Api/TerminalSessionController.php`, `web/src/features/WebTerminal.tsx`

- Deploys from Git that start by hand, from a signed webhook (GitHub, GitLab, Gitea, Forgejo, Gogs and Bitbucket) or from a check of the branch on a schedule (FR-1004). A health check for 5 minutes after the switch, and an automatic return to the previous release when it fails (FR-1008). A migration command before the switch: after a migration, the panel keeps the release and sends an email (FR-1009)

  Where: `api/app/Services/Deploys/`, `api/app/Http/Controllers/Api/DeployController.php`, `agent/internal/actions/deploy.go`, `branches.go`, `web/src/pages/website/DeploysTab.tsx`

- Previews of pull requests: a website for each pull request to the branch of a Git source. The webhook makes the preview when the pull request opens, deploys each new commit, and removes the preview when the pull request closes. It reads the events of GitHub, GitLab, Gitea, Forgejo, Gogs and Bitbucket Cloud, and ignores a pull request from a fork

  Where: `api/app/Services/Previews.php`, `api/app/Services/Deploys/PullRequest.php`, `api/app/Http/Controllers/Api/PreviewController.php`, `web/src/pages/website/PreviewsCard.tsx`, `cli/cmd/cf/previews.go`

- DNS hosting: a customer makes zones and records, and the plan of the customer gives the number of its zones. Each server with the role `dns` has one Knot DNS container in gVisor

  Where:

  - `api/app/Services/Dns`
  - `agent/internal/actions/dns.go`
  - `images/dns`
  - `web/src/pages/DnsPage.tsx`
  - `cli/cmd/cf/dns.go`

- DNS servers: the panel sends each change to each DNS server, makes the name server records and the address records of the websites, and sends the zones again to a DNS server that does not have them (after it was offline or lost its data)

  Where:

  - `api/app/Services/Dns`
  - `agent/internal/actions/dns.go`
  - `images/dns`

- DNS checks: the panel checks the name servers at the registrar

  Where:

  - `api/app/Services/Dns`
  - `web/src/pages/DnsPage.tsx`

- DNSSEC: the panel signs a zone with DNSSEC when the user turns it on, changes the DNSSEC key with double signatures when the user asks, and checks the DS records at the registry

  Where:

  - `api/app/Services/Dns`
  - `agent/internal/actions/dns.go`
  - `web/src/pages/DnsPage.tsx`
  - `cli/cmd/cf/dns.go`

- Adminer for MariaDB and PostgreSQL databases: **Open in Adminer** in the web panel and `cf databases adminer`. Each customer has one Adminer container in gVisor on the panel server, which connects only to the database servers of the customer. The panel signs the user in with a temporary database user for one database, and removes the user after 60 minutes

  Where: `api/app/Services/DatabaseTools.php`, `api/app/Http/Controllers/Api/DatabaseToolController.php`, `images/adminer`, `web/src/features/DatabasesPanel.tsx`, `cli/cmd/cf/app.go`

- OpenAPI 3.1 document, with a test that compares it to the routes

  Where: `openapi/`, `api/tests/Feature/OpenApiTest.php`

- Agent: websites, limits, runtime changes without downtime, domains and TLS, MariaDB, PostgreSQL and Valkey database servers for each customer (one container for each database server, with limits for the CPU, the memory and the disk space), backups and restores, host security updates, reboots, gVisor install and rollback, signed self-update with rollback

  Where: `agent/`

- A privilege boundary in the agent: a worker with the user `cf-agent` has the network port and the jobs, and a root helper does only the commands, the operations and the connections of its lists

  Where: `agent/cmd/cf-agent/serve.go`, `agent/internal/gate`, `agent/internal/actions/policy.go`

- The mesh: encrypted WireGuard tunnels between the servers. Each server makes its own key, and the panel is the directory of the public keys. An administrator makes, repairs and removes tunnels and makes new keys on the **Network** page and with `cf mesh`

  Where: `agent/internal/mesh`, `agent/internal/actions/mesh.go`, `api/app/Services/Mesh.php`, `web/src/pages/NetworkPage.tsx`, `cli/cmd/cf/mesh.go`

- The networks of the customers: each customer has the network `default`. A website connects to each database server of its customer by the name `<name>.internal` and the usual port of the engine, on the same server and on a different server. The panel makes and removes the tunnels that the networks need. A website can have a database in a database server on a different server: the agent of that server runs the jobs for the database and its users. The agent of that server also makes the backup of such a database, as a second snapshot in its own repository. A website is also a member: a different website of its customer connects to it by the name `<unix-user>.internal` on port 80, on the same server and on a different server. A website can have no public address: a private website has no domain and answers only in its networks, and a worker runs a command of the customer and serves no HTTP. Each one is a website of the plan. Not done yet: a staging copy does not include a database on a different server, and the kind of a website cannot change. A customer can make named networks in addition to `default`, when the plan lets it (`networks` of the plan): the page **Private networks**, `cf networks` and `/v1/networks`. An administrator can move a database server to a different server: the data goes through the tunnel between the two servers, and the database server keeps its name and its member address (**Move to a different server**, `cf database-servers move` and `/v1/database-servers/{id}/move`). An administrator can also move a website to a different server: the files go through the same tunnel, and the website keeps its domains, its databases, its SFTP keys, its cron jobs and its network name (**Move to a different server**, `cf websites move` and `/v1/websites/{id}/move`). A test makes the networks at the reference size: 20 servers, 100 websites and 20 database servers

  Where: `agent/internal/mesh/network.go`, `agent/internal/actions/network.go`, `agent/internal/actions/move.go`, `agent/internal/actions/sitemove.go`, `api/app/Services/Networks.php`, `api/app/Services/Mesh.php`, `api/app/Http/Controllers/Api/NetworkController.php`, `api/tests/Feature/NetworkScaleTest.php`

- Plugins: programs outside the panel with their own token and only the scopes of a signed manifest, signed webhooks for the audit, job and named events, pages in a frame with a short page token, action buttons on websites, servers and customers, before hooks that can refuse a change, `cf-NAME` commands, and plugins that the panel runs from a signed image in a gVisor container. The page **Plugins**, `cf plugins` and `/v1/plugins`

  Where: `api/app/Http/Controllers/Api/PluginController.php`, `api/app/Services/Plugins`, `api/app/Services/Plugins/Hosting.php`, `api/app/Jobs/DeliverPluginEvent.php`, `web/src/pages/PluginsPage.tsx`, `web/src/pages/PluginFramePage.tsx`, `web/src/components/PluginActions.tsx`, `cli/cmd/cf/plugins.go`, [plugins.md](plugins.md)

- Packs: signed manifests from publishers that add a website runtime, for example Go, with no new agent code. The stable contracts `cf-pack/1`, `cf-runtime/1` and `cf-php/1`, with test cases that the panel and the agent share. A `cf-php/1` pack adds versions of PHP to FrankenPHP or to Apache + PHP-FPM. Each release has two packs that the release key signs: PHP 8.3 and 8.2 for each PHP runtime, for websites that come from cPanel (FR-301). An administrator installs, updates and removes a pack on the page **Packs**, with `cf packs` and `/v1/packs`. The panel sends the packs to each web server and sends them again when a server reports different packs. Each server lets Podman pull an image of a pack only with the signature of the publisher. A database pack (`cf-pack/2`, `cf-database/1`) adds a database engine: the image has the program `/cf/manage`, and the agent runs it for the databases, the users, the sizes, the backups, the restores and the staging copies. Each database pack gets a block of 50 host ports, and each database server keeps the version of the engine that it got. The example database pack `plugins/packs/mysql` adds MySQL 8.4, with a contract test against a real MySQL server; the release does not publish it. Customers select the engine and its version for a new database server, with `cf database-servers create --version` and `GET /v1/database-engines`. Not done yet: a database server of a pack engine cannot move, has no Adminer and no access from anywhere, and cannot change its version. Not tested on a real server: the image policy of a pack with Podman and a real registry, and a database server of a pack engine in gVisor

  Where: `agent/internal/packs`, `agent/internal/actions/packs.go`, `api/app/Services/Packs`, `api/app/Http/Controllers/Api/PackController.php`, `web/src/pages/PacksPage.tsx`, `cli/cmd/cf/packs.go`, `agent/internal/actions/engine_pack.go`, `api/app/Services/DatabaseEngines.php`, `schema/pack-vectors.json`, `plugins/packs`, [packs.md](packs.md)

- WooCommerce on install: for the application WooCommerce on the **New website** page, the panel installs WordPress and the WooCommerce plugin from WordPress.org. The install request has a list of up to 10 plugins (`wordpress.plugins`). A plugin that does not install does not stop the install: the site is ready and shows the error. Not tested on a real server: the download of a plugin from WordPress.org in a gVisor container

  Where:

  - `api/app/Services/WordPress.php`
  - `agent/internal/actions/wordpress.go`
  - `web/src/pages/NewWebsitePage.tsx`

- Certificates of the customers: uploads, and certificates with DNS validation from Let's Encrypt (also wildcard certificates) through the DNS hosting of the panel, with renewals. Each domain uses the best certificate of its customer. Zones at external DNS providers work too, and other DNS services can hold the TXT records through the interface `ChallengeDns`. Refer to [certificates.md](certificates.md)

  Where: `api/app/Services/Certificates/`, `agent/internal/caddy/certificates.go`, `web/src/pages/CertificatesPage.tsx`, `cli/cmd/cf/certificates.go`

- Mutual TLS between the panel and each agent, with pinned certificates

  Where: `agent/internal/server`, `api/app/Services/AgentClient.php`

- Rollouts in batches with a canary, a health check, a stop and a roll back

  Where: `api/app/Services/RolloutEngine.php`

- SFTP for each website in its own gVisor container on port 2200: SSH keys only (no passwords), locked in the directory of the website. The agent moves servers of release 0.1 from the SSH service of the host

  Where: `images/sftp`, `agent/internal/actions/sftp.go`, `api/app/Http/Controllers/Api/SftpController.php`

- Backups each night at the policy time, with retention and a weekly prune, in one repository with its own password for each server. Updates in the maintenance window. Checks for jobs and servers that stop answering

  Where: `api/app/Console/Commands/`

- Backup storage on an SFTP server (for example a storage box) and on a restic REST server, as well as S3, B2, Azure and Google Cloud Storage. ssh gets the key and the host keys of the SFTP server in a new directory for each restic command, and no key or configuration of root. Not tested on a real server: a real storage box and a real REST server (a restic backup over SFTP to a local OpenSSH server works)

  Where:

  - `schema/input-rules.json` (`backupTarget`)
  - `agent/internal/actions/backup_targets.go`
  - `api/app/Services/Backups/SftpCredentials.php`
  - `web/src/pages/BackupsPage.tsx`

- A restore of a full website also restores its databases. The agent checks the dump of each database before it changes the website, then restores the files, and then the databases. The administrator or the owner can restore the files only

  Where:

  - `agent/internal/actions/data.go` (`Restore`)
  - `api/app/Http/Controllers/Api/BackupController.php` (`fullRestoreDatabases`)
  - `web/src/features/BackupsPanel.tsx`

- An encrypted backup of the panel each night, before an update and on request: the panel database, the settings, the certificates and the identity of the agent of the panel server. A recovery key that only root on the panel server can read encrypts the backups, and the panel does not have it. `cf-agent panel restore` puts a backup back on the same server or on a new server. Not tested on a real server: a restore on a new server

  Where:

  - `agent/internal/actions/panelbackup.go`
  - `agent/internal/actions/panelrestore.go`
  - `api/app/Services/Backups/PanelBackups.php`
  - `web/src/features/PanelBackupsCard.tsx`

- Account import from cPanel, DirectAdmin, Plesk and HestiaCP (and VestaCP), and from the account export of a different Cloudfactory panel: the agent reads a backup (an upload in parts, or a download from an HTTPS URL) and gives a plan. An administrator selects the parts, and the panel makes the websites, domains, databases with their dumps, cron jobs (turned off), mail domains, mailboxes with their password hashes and messages, aliases, forwarders and DNS records with its own API. The page **Imports**, `cf imports` and `/v1/imports`. Not done yet: CyberPanel and Virtualmin backups, Plesk for Windows backups, and PostgreSQL databases. Not tested on a real server: refer to [imports.md](imports.md#not-tested-on-a-real-server)

  Where: `agent/internal/migrate`, `agent/internal/actions/imports.go`, `api/app/Services/Imports`, `api/app/Http/Controllers/Api/ImportController.php`, `web/src/pages/ImportsPage.tsx`, `cli/cmd/cf/imports.go`, [imports.md](imports.md)

- Account export: an owner, a reseller or an administrator exports an account as one tar archive with the description of the account (`cf-account/1`), the files of the websites, a dump of each MariaDB and PostgreSQL database and the DNS zones. The agents send the parts to the panel in pieces, and the panel keeps the archive for 7 days. A download can continue after it stops. Not done yet: the email messages

  Where: `agent/internal/actions/export.go`, `agent/internal/sitearchive`, `api/app/Services/Exports`, `api/app/Http/Controllers/Api/AccountExportController.php`, `web/src/features/AccountExports.tsx`, `cli/cmd/cf/exports.go`, [account-export.md](account-export.md)

- `cf` CLI for all public API areas, with `--json` and `--no-wait`. Lists read all pages

  Where: `cli/`

- Installation script with checks before changes, for a panel and for a new server

  Where: `install/`

- Shared read-only runtime images: one copy of each image on a server for all websites, so a new website starts with no pull

  Where: `agent/internal/images`

- Container images of the customers: a customer adds an image from a public or private registry, the panel pins the digest of its tag, and the websites of the customer run it in gVisor. The agent pulls the digest as the website user with a policy that accepts an image with no signature, and removes the sign-in file after the pull. A plan switch permits it. Not tested on a real server: the pull with that policy and the pull from a private registry

  Where: `agent/internal/actions/containerimages.go`, `api/app/Services/ContainerImages.php`, `api/app/Services/Registry/ContainerRegistry.php`, `api/app/Http/Controllers/Api/ContainerImageController.php`, `web/src/pages/ContainerImagesPage.tsx`, `cli/cmd/cf/containerimages.go`, [container-images.md](container-images.md)

- Node.js (22, 24 and 26) and Python (3.13 and 3.14) websites: a start command, an install command that runs in a build container, a change of version with no stop, Git deploys, private websites and workers. Environment variables for each website, encrypted in the panel and written to a file that only the website user can read

  Where: `images/node`, `images/python`, `agent/internal/actions/deploy.go`, `api/app/Http/Controllers/Api/RuntimeController.php`, `web/src/pages/website/RuntimeTab.tsx`

- Images: FrankenPHP and Apache with PHP-FPM for PHP 8.4 and 8.5 (and PHP 8.2 and 8.3 in the packs of older PHP versions), Node.js and Python, the Caddy edge, the panel API and web, MariaDB, PostgreSQL, Valkey, SFTP and the mail server

  Where: `images/`

- php.ini editor: each PHP website can change 20 php.ini settings. The table `phpIni` of the input rules gives the type and the range of each setting, and the panel API and the agent check each value with it. The editor shows the error of each line and lists the settings. When the memory limit of the website is smaller than a value, the agent writes the memory limit in its place. Refer to [php.md](php.md)

  Where:

  - `schema/input-rules.json`
  - `api/app/Validation/PhpIni.php`
  - `agent/internal/validate/phpini.go`
  - `agent/internal/quadlet/phpini.go`
  - `web/src/pages/website/PhpIniCard.tsx`
  - `cli/cmd/cf/php.go`

- CI, image scans, signed multi-arch releases with SBOMs, and a daily rebuild (the schedule is off, refer to [releasing.md](releasing.md#daily-image-rebuild))

  Where: `.github/workflows/`

## Not complete

- **Areas without an API**: The API of release 0.1 has no SSH shell and no system settings. The web panel has no pages for these areas. The web terminal and **Run a command** give a shell and commands in the container of a website. The CLI has no terminal.

- **File manager**: The file manager reads files up to 2 MiB and writes files up to 5 MiB. Use SFTP or an archive for large files. It cannot make a `.tar.bz2` archive or extract a `.7z` or `.rar` archive, or an archive with a password. It cannot change the owner of a file.

- **Logs**: The search covers the access log of the edge proxy for 30 days and the last 10 MB that the containers of a website wrote. The agent does not keep the log of the containers after Podman starts a new file. The search reads each file from its end, at most 16 MiB, with no index. The panel has no live view of new entries and no alerts from the logs.

- **Deploys**: The build and the migration command run in the runtime image of the website. The PHP images have Git and Composer but not Node.js: to build front-end files with npm, use a Node.js website or build the files before the push. A website with a custom image cannot deploy from Git. A preview of a pull request does not get a copy of the databases or the files of the website, and the panel does not show its address on the pull request.

- **WordPress**: WP-CLI commands that need a terminal, such as `wp shell` and `wp db cli`, do not run. The restore point has the database only when the database is in a MariaDB server of the customer on the same server. In a staging copy of a multisite network, the panel does not change the domains of the sites of the network. Nobody has tested WP-CLI in a gVisor container on a real server yet.

- **Staging copy**: A staging copy gets its own copies of the databases. The panel changes the database settings only of a WordPress site. A different application keeps the database settings of the original website, so it uses the live databases until the owner changes its configuration.

- **Restore of a full website**: A restore of the full website restores only the databases in the database servers on the server of the website. Restore a database on a different server from the backup of that server. A database that the website does not have now is not in the restore: make the database first, then restore it.

- **Email from the panel**: A new user gets a temporary password from the person who makes the user, not an email with a link. A user who lost the authenticator app cannot reset TOTP by email: an administrator or the reseller resets it.

- **Known security limits**: Refer to [security.md](security.md#known-limits): image tags in the signature policy, service images between releases, and one set of object storage credentials for all servers.

- **Disk limits**: The agent applies the disk limit of each website and each database server with a user quota. The installer turns the user quotas on for an ext4 file system. For XFS, you turn them on. On a file system with no user quotas, each new website and each new database server with a disk limit gets a disk image, which needs loop devices. A website that has a directory on such a file system keeps it, and has no disk limit: the agent does not move its files into a disk image. A server with no user quotas and no loop devices has no disk limits. Refer to [installation.md](installation.md#disk-quotas).

- **gVisor benchmark**: Release 0.1 must measure websites, MariaDB and DNS in gVisor (R-08). This is not done.

- **Single sign-on**: Single sign-on works only on the panel domain, not on the panel domain of a reseller brand. The panel does not make a user at the first sign-in: an administrator or a reseller makes each user first. The panel does not read groups or roles from the provider, does not accept a sign-in that starts at the provider, and does not sign the user out of the provider. The `cf` CLI cannot sign in with a provider. Nobody has tested the providers on a real panel yet: the tests use a fake OpenID Connect provider and SAML answers that the tests sign.

- **Passkeys**: The `cf` CLI cannot add or use a passkey: it signs in with a password and TOTP. Passkeys do not work on a panel that has no domain, for example on an IP address. Nobody has tested the passkeys of Windows Hello and of Android on a real panel yet.

- **Email on a real server**: The tests of the mail server use a Stalwart container with Docker, not the unit of the agent with Podman and gVisor. Nobody has turned on email on a real server yet. Test these items there: the first start in the recovery mode, the nftables redirect of the mail ports, the rules for the user `cf-mail`, the copy of the certificate from the edge proxy, and delivery to and from other mail servers. Also test the spam filter with real mail, and delivery through an outbound relay. A mail cluster has the default spam settings and no relay.

- **Delivery log on a real server**: The tests use the lines of a real Stalwart 1.1.1 and a journal file. Nobody has read the journal of a real mail container with Podman and gVisor yet. Test that the journal has the lines of `cf-mail.service` with the user `cf-mail`. The spam filter, the milters and the hooks write some refusals with no sender and no recipients: the agent takes them from the earlier lines of the same SMTP connection, so a refusal can show no recipient when those lines are more than 500 lines before it. Entries of a mail server with much traffic can need several pages ("Load older entries"). The owner of a forwarder sees the delivery to a destination only when the destination is in a domain of the owner, and the owner of a mailbox does not see the replies of its autoresponder.

- **Autoresponder**: A test with a Stalwart container showed that the mail server answers a message, and that the filter rules of the webmail move the same message to a folder. Nobody has received an answer on a real server yet. While the autoresponder is on, the filter rules of a mail program stop. They start again when the panel turns off the autoresponder, but only when the mailbox has one script that is not `vacation`. A full mailbox refuses the change of the filter rules of the webmail, so the panel does not turn on the autoresponder until the mailbox has space. The panel does not change the period of the vacation forwarding of the webmail (refer to [Filter rules and the autoresponder](architecture.md#filter-rules-and-the-autoresponder)).

- **Backups of the mailboxes**: Tests with a Stalwart container and a local restic repository made a backup, a second backup that added less than 1 KB, and a restore of the deleted messages and folders. Nobody has made a backup to real object storage yet. A backup has the folders and the messages only. It does not have the filter rules (Sieve scripts), the autoresponder, the files of the mailbox (for example the OpenPGP key file), the contacts or the calendars. A restore does not add a message that is larger than the upload limit of the mail server. The panel does not restore the backup of a removed mailbox: restore it with restic. Refer to [Backups of the mailboxes](architecture.md#backups-of-the-mailboxes).

- **Webmail on a real server**: A test starts Bulwark, Stalwart and Caddy with Docker, and a browser signs in through the routes of the agent. The unit with Podman and gVisor, the firewall chain `webmail` and the connection from the webmail to the public address of its own server are not tested on a real server. The image installs the PGP plugin. In a browser test, the plugin gets the key from the files of the mailbox after one password prompt, and decrypts a message. A mailbox that had keys before this change gets the key file at its next change in the panel. A release of the image must also give the source of the plugin (GPL-3.0); the Containerfile names the commit.

- **Mail clusters on real servers**: A test makes a cluster of three members with Docker, stops one member while mail arrives, and starts it again. WireGuard, the nftables rules, Podman with host networking and Linux 6.12 on the hosts are not tested. After a member fails, the cluster store refuses some locks for about 10 minutes, so some senders get a temporary error (452) and send again. In one of two test runs, one sender got this error for more than 15 minutes, and the test failed. The cause is not known yet. The panel cannot add, replace or remove a member, cannot remove a cluster, and cannot move a mail server with its own data into a cluster. The shared name has no valid certificate.

- **Tests on real servers**: The tests use fakes for the system commands. The Caddy routes have a test with a real edge container. Nobody has installed release 0.1 on a real Debian 13 or Ubuntu 26.04 server yet. Test these items on a real server: the Caddy admin socket in gVisor (`--runtime-flag=host-uds=create`), the route from the edge to a website through the private service address `169.254.77.1`, the MariaDB client host of a website container and the nftables rule between websites (all checked with Debian 13 packages in a container only, with cgroup v1 and no systemd), file owners with `--userns=keep-id` in gVisor, the shared image store with fuse-overlayfs under systemd and AppArmor, a restore with the PostgreSQL group roles, the firewall rules for the connections from the websites (checked with nftables in a network namespace only), the PostgreSQL container of the panel, the tunnels of the mesh with the WireGuard of the kernel (checked between network namespaces with `wireguard-go` only), the connection of a website to a database server on a different server by its network name (checked between network namespaces with `wireguard-go`, a gVisor container for the website and a test program in place of the database server), the connection of a website to a different website by its network name (checked the same way, with a test program in place of the website container), the move of a database server between two servers through the tunnel (checked with a pipe in place of the tunnel only), a reboot from the panel, `needrestart` after an update, backups to real object storage, the log file of a website container (`--log-opt path=` with the `k8s-file` driver in rootless Podman), the access log from the edge container in gVisor through pasta to `169.254.77.1:19514` (checked with Caddy 2.11.7 on the host only), a cron command and a command of **Run a command** with `podman exec` in gVisor (with the time limit of `timeout` in the container), the web terminal with `podman exec -it` in gVisor through the root helper (the PTY, `SIGHUP` to the shell when the connection closes, and the route of the edge proxy to the terminal relay with a WebSocket for 12 hours), and a deploy: the build container with `systemd-run --user`, a clone with the deploy key, and the switch to the new release.

- **DNS: not complete**: The panel changes a DNSSEC key only when a user asks, not on a schedule. Secondary DNS is only outbound: other DNS servers can copy the zones of the panel, but the panel does not copy a zone from a different server. Import a zone file to move a zone into the panel. The tests of the zone transfers, NOTIFY, the catalog zone and the change of the DNSSEC key use a real Knot DNS, but nobody has run the container `cf-dns` on a real server yet.

- **Migration, Terraform**: Account import from CyberPanel and Virtualmin, and Terraform, are in releases 0.2 to 1.0.
