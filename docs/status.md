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

- Limits of each website, in the plan and for one website: CPU, memory, disk, disk I/O, disk operations (IOPS), files (inodes), processes and bandwidth of each month. A website with a disk image gets its disk I/O and disk operations limits on the loop device of the image, and its files limit in a user quota in the image. The status report of the agent gives the limits that the server does not apply to each website, and the panel shows "Not applied on this server" next to them. The optional part `disk-io-limits` of a server gives the cause and the fix. At the bandwidth limit, the edge proxy answers the visitors of the website with a page and the status 503 until the next month, and the container continues to operate. Refer to [plans.md](plans.md#how-the-server-applies-the-limits). Not tested on a real server: the cgroup IOPS limit, the inode limit of the user quota, the I/O limits on the loop device of a disk image, the user quota in the ext4 file system of a disk image, and the bandwidth block in the edge proxy

  Where:

  - `api/app/Plans/WebsiteLimits.php`
  - `api/app/Services/BandwidthBlocks.php`
  - `agent/internal/actions/bandwidth.go`
  - `agent/internal/actions/observe.go`
  - `agent/internal/actions/sitedisk.go`
  - `agent/internal/caddy/pages.go`
  - `agent/internal/quadlet/quadlet.go`
  - `agent/internal/host/quota.go`
  - `web/src/pages/WebsiteDetailPage.tsx`

- Server groups and the placement of new websites: an administrator puts servers in groups and gives a plan a group. A plan with a group puts its new websites only on the servers of the group. Only the plans with a reserved group can use its servers. Each group has a placement policy (fewest websites, least load in the last 30 minutes, or random), and the plans with no group use the default policy. The switch **Accept new websites** of a server stops new websites, database servers and mail domains on the server. The join token of a new server can give its group and its location. The page **Server groups**, `cf server-groups` and `/v1/server-groups`. Not tested on a real server: the policy least load with the load numbers of real agents

  Where:

  - `api/app/Services/Placement.php`
  - `api/app/Http/Controllers/Api/ServerGroupController.php`
  - `api/routes/api/server-groups.php`
  - `web/src/pages/ServerGroupsPage.tsx`
  - `web/src/api/serverGroups.ts`
  - `cli/cmd/cf/servergroups.go`
  - `docs/server-groups.md`

- Servers at cloud providers: an administrator adds an account of a provider on the page **Server providers**, and creates a server there with **Servers > Create at a provider**. The dialog shows only the locations, the server types with 1 GB of memory and 20 GB of disk or more, and the Debian 13 and Ubuntu 26.04 LTS images that the provider offers, with the prices. The panel makes a join token for this server that works one time for 60 minutes, makes cloud-init user data that installs Cloudfactory and joins the panel, and asks the plugin of the provider to create the server. The page **Servers** shows the server as **Creating at Hetzner** until it joins, and as **Did not join** with a link to the console of the provider after 60 minutes. The removal of a server can also delete it at the provider. A plugin offers a provider with `serverProviders` and the trial contract `cf-server-provider/1`. The project has plugins for DigitalOcean (`plugins/server-digitalocean`), Hetzner Cloud (`plugins/server-hetzner`) and Vultr (`plugins/server-vultr`). `cf server-providers`, `cf servers create`, `/v1/server-provider-accounts` and `/v1/provider-servers`. Refer to [installation.md](installation.md#create-a-server-at-a-provider) and [plugins.md](plugins.md#server-providers). Not tested on a real server: the APIs of DigitalOcean, Hetzner Cloud and Vultr (the tests use a fake API of each provider), cloud-init with the user data, and the join of the new server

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
  - `plugins/server-digitalocean`
  - `plugins/server-hetzner`
  - `plugins/server-vultr`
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

- Sub-resellers: a reseller adds resellers directly below itself, with no limit on the number of levels (**Customers > Add customer**, `cf customers create --role reseller` and `POST /v1/customers`). Only an administrator or the direct reseller changes the plan and the suspension of a customer, sets the allowed plans of a reseller (**Allowed plans…**, `cf customers set --allowed-plans` and `allowedPlanIds`) and selects the plans of the websites and database servers of the customer. A reseller allows only the plans that it can give, and an allowed plan of a sub-reseller counts only while each reseller above can still give it. A reseller further up sees the whole tree, operates the websites, starts support sessions and transfers websites at all depths. The totals of a reseller count the websites, database servers, mailboxes, mail storage, DNS zones and named networks of its whole tree, also on **My account** and in a plan change. CPU, memory and disk stay limits of each website, which each plan below must fit. Each reseller has its own brand and host names, with nothing from the reseller above. A refusal names only the resellers that the user knows. The sample data has a second level: Fjord Web Studio below Northwind Agency. Refer to [resellers.md](resellers.md). Not done yet: an administrator cannot add a customer below a reseller, and nobody can move a customer to a different reseller or delete a customer

  Where:

  - `api/app/Models/Customer.php`
  - `api/app/Plans/TreeTotals.php`
  - `api/app/Plans/ProviderNames.php`
  - `api/app/Http/Controllers/Api/CustomerController.php`
  - `api/database/seeders/Demo/SubResellerSeeder.php`
  - `web/src/api/customerTree.ts`
  - `web/src/api/selectors.ts`
  - `web/src/pages/AllowedPlansDialog.tsx`
  - `web/src/pages/CustomersPage.tsx`
  - `cli/cmd/cf/admin.go`
  - `docs/resellers.md`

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

- Storage servers (part 3 of 5): a server with the role `storage` gets an S3 endpoint with a TLS certificate. Each customer has one storage instance on a storage server: one SeaweedFS 4.55 process in its own gVisor sandbox, with its own Unix user and limits. The first bucket of a customer makes its storage instance, or an administrator makes it. A customer makes S3 buckets and S3 keys. Each key has grants for the buckets of its storage instance, with read access or write access, and the panel shows its secret key one time only. A key can set ACLs that are not public, so uploads from Laravel and Flysystem operate: each bucket has a public access block, and the edge proxy refuses the requests for a bucket with no signature. A website with a runtime can get a bucket and a key in its environment variables, for the AWS SDKs and the `s3` disk of Laravel. The panel adds the variables when it sends a job of the website. The bucket browser of the panel lists and removes objects with the panel key of the storage instance, and uploads and downloads them with presigned links. Each bucket has CORS origins. The edge proxy sends the requests for each bucket to its storage instance. The recovery of a lost storage server moves its storage instances to a different storage server, and makes them again with the same buckets and keys, with no objects. The plan limits the number of buckets (`storage_buckets`) and the S3 storage (`storage_bytes`). The page **Storage**, the tab **Storage** of a website, `cf storage`, `cf storage buckets`, `cf storage keys`, `cf storage objects`, `cf storage website`, `/v1/storage-instances`, `/v1/storage-buckets` (with its objects and links), `/v1/storage-keys` and `/v1/websites/{id}/storage`. Not done yet: the status and usage report of the storage instances, the usage alerts and the backups of the buckets. Not tested on a real server: the SeaweedFS image, the unit in gVisor, the memory use, the jobs of the buckets and the keys with a real SeaweedFS, the recovery of a storage server, the ACL rules, the public access block and the CORS rule with a real SeaweedFS (a fake S3 server only), the bucket browser and the presigned links with a real SeaweedFS, a Laravel website with the storage variables, the routes of the buckets in the edge proxy, and the refusal of the requests with no signature in a real Caddy

  Where:

  - `api/app/Services/Storage`
  - `api/app/Http/Controllers/Api/StorageBucketController.php`
  - `api/app/Http/Controllers/Api/StorageInstanceController.php`
  - `api/app/Http/Controllers/Api/StorageKeyController.php`
  - `api/app/Http/Controllers/Api/StorageObjectController.php`
  - `api/app/Http/Controllers/Api/StorageServerController.php`
  - `api/app/Http/Controllers/Api/WebsiteStorageController.php`
  - `api/app/Plans/Features/StorageBuckets.php`
  - `api/app/Plans/Features/StorageBytes.php`
  - `agent/internal/actions/storage.go`
  - `agent/internal/actions/storagebucketconfig.go`
  - `agent/internal/actions/storagebucketroot.go`
  - `agent/internal/actions/storagebuckets.go`
  - `agent/internal/actions/storageroot.go`
  - `agent/internal/actions/storagesigv4.go`
  - `agent/internal/caddy/storage.go`
  - `agent/internal/quadlet/storage.go`
  - `images/seaweedfs`
  - `web/src/pages/StoragePage.tsx`
  - `web/src/pages/website/StorageTab.tsx`
  - `web/src/features/StorageBrowser.tsx`
  - `web/src/features/StorageBucketsCard.tsx`
  - `web/src/features/StorageKeysCard.tsx`
  - `web/src/features/StorageServerCard.tsx`
  - `cli/cmd/cf/storage.go`
  - `cli/cmd/cf/storagebuckets.go`
  - `cli/cmd/cf/storagecors.go`
  - `cli/cmd/cf/storageobjects.go`
  - `cli/cmd/cf/storagewebsite.go`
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

- Catch-all address and sender rules: the owner of a mail domain sets a catch-all address, which gets the mail for each address of the domain that does not exist. Sender rules refuse the mail from an address or a domain, or let it pass the spam filter, for all addresses of the domain or for one mailbox. On the Email page (the menu of a domain or of a mailbox), and with `cf mail catch-all` and `cf mail sender-rules`

  Where:

  - `agent/internal/stalwart/policy.go`
  - `api/app/Services/MailPolicy.php`
  - `web/src/pages/MailPolicy.tsx`
  - `cli/cmd/cf/mailpolicy.go`

- Virus scan of incoming mail: an administrator turns on the virus scan in the mail settings of a server. ClamAV (clamd and clamav-milter) examines each message from the internet in the container `cf-mail-scan`, after the spam filter. The mail server refuses a message with malware (550). While the scanner does not operate, the mail server asks the senders to send again later (451). Mail that the users of the server send is not scanned. The scanner uses the signatures of the malware scan read-only, and the agent updates them each 3 hours. A stopped scanner makes the server degraded. The Servers page, `cf servers mail-settings SERVER --virus-scan=true` and `/v1/servers/{id}/mail/settings`

  Where:

  - `agent/internal/actions/mailscan.go`
  - `agent/internal/quadlet/mailscan.go`
  - `agent/internal/stalwart/milter.go`
  - `images/scan`

- Sending limits of outgoing mail: the plan of a customer gives the emails each hour of each mailbox and of each mail domain. The mail settings of a server give the emails each hour of all its mailboxes together. Each recipient counts as one email, in each UTC hour, and 0 is no limit. Over a limit, the mail server refuses the recipient with `452 4.4.5`. The agent counts the emails of each mailbox from the log of the mail server, also the mail from the webmail. The Email page shows "N of M emails this hour" for each mailbox and each mail domain with a limit. The panel opens a usage alert at 80% of a limit, and makes it critical at 100% or when that limit refuses a recipient. The delivery log tells which limit refused a recipient. The Plans page, the Servers page, `cf servers mail-settings SERVER --sends-per-hour N` and `/v1/servers/{id}/mail/settings`

  Where:

  - `agent/internal/actions/mailcounts.go`
  - `agent/internal/maillogs/counts.go`
  - `agent/internal/stalwart/limits.go`
  - `api/app/Services/MailLimits.php`
  - `web/src/pages/EmailPage.tsx`

- Uptime checks: the panel requests up to 5 addresses of each public website on a schedule (each 1 to 60 minutes), from the panel server. A check can expect an HTTP status and a text. After the number of failed requests in a row that the check has, the panel opens an incident and sends the email `uptime.down`, and sends `uptime.up` when the address answers again. Plugins get the same events. The panel connects only to public addresses that it checked, and does not follow redirects. The **Uptime** tab of a website shows the last 24 hours, the response time, the last 30 days and the incidents. The page **Uptime checks** shows the checks of all websites. `cf uptime-checks` does the same work

  Where: `api/app/Services/Uptime`, `api/app/Http/Controllers/Api/UptimeController.php`, `web/src/pages/website/UptimeTab.tsx`, `web/src/pages/UptimePage.tsx`, `cli/cmd/cf/uptime.go`

- Chat and webhook channels for the notifications: Slack (incoming webhook), Microsoft Teams (a Workflows webhook with an Adaptive Card), Discord, Telegram (a bot) and a generic webhook with an HMAC-SHA256 signature. A channel belongs to one user, to one account or to the panel, and gets the same events as the email, also when the email is off. No channel gets `password.reset`, and only a personal channel gets the sign-in events. The panel sends one message for each channel and event key, and 20 messages of one event in one hour at most. Each message uses the strict outbound mode: HTTPS only, the allowed hosts of each type, public addresses that the panel checked and pinned, no redirects and 10 seconds at most. The messages have their own queue, after the jobs to the agents, and the panel stops the messages to a channel after 5 failures in a row. The card **Chat and webhooks** in **Settings > Notifications**, the column **Via** in the sent list, `cf notifications channels` and `/v1/notification-channels`. Not tested on a real server: delivery to real Slack, Teams, Discord, Telegram and webhook services, and the panel queue worker unit with the queue `notifications`

  Where:

  - `api/app/Services/Notifications/Channels`
  - `api/app/Jobs/SendChannelNotification.php`
  - `api/app/Http/Controllers/Api/NotificationChannelController.php`
  - `api/routes/api/notification-channels.php`
  - `web/src/features/NotificationChannels.tsx`
  - `cli/cmd/cf/notificationchannels.go`
  - `docs/notification-channels.md`

- Log forwarding: the agent sends the requests (the access log of the edge proxy), the output and the errors of a website to syslog over TLS (RFC 5425), the push API of Grafana Loki or an HTTP NDJSON intake. Each forwarder has a queue of 10,000 entries or 4 MiB, all queues of a server have 64 MiB, batches have up to 500 entries, 1 MiB or 1 second, and the backoff is from 1 to 60 seconds. A full queue drops entries and counts them, and the edge proxy never waits. The agent connects only to public addresses, uses TLS only, no proxy and no redirects. The panel keeps the credentials encrypted and never shows them, and a change of the host needs the credentials again. The **Forwarding** card in the **Logs** tab shows the sent and dropped entries and the last error, and sends a test entry. A plan limit (`log_forwarders`, default 3, at most 10). `cf logs forwarders` and `/v1/websites/{id}/log-forwarders`. After a move or a change of the name of the website, the server gets the forwarders again. Not tested on a real server: the follow of real Podman k8s-file logs in gVisor, the rotation of the log file by Podman, and real Loki, syslog and HTTP intake services

  Where:

  - `agent/internal/logship`
  - `agent/internal/sitelogs/follow.go`
  - `api/app/Http/Controllers/Api/LogForwarderController.php`
  - `api/app/Services/LogForwarding.php`
  - `cli/cmd/cf/logforwarders.go`
  - `docs/log-forwarding.md`
  - `web/src/features/LogForwarders.tsx`

- Visitor statistics: an opt-in report for each website, which the agent makes from the access log of the edge proxy while it receives it: requests, page views, unique visitors, bytes, status codes, and the top pages, referrers, countries, browsers and robots, for each day in UTC. No IP address and no full user agent: pages with no query string, referrers as the host only, and unique visitors from a HyperLogLog sketch (16,384 registers) of SHA-256 of a daily salt, the address and the user agent. The salt is deleted at the end of the day, so the visitors of a range are the sum of the days. Robots are counted apart and are not in the page views, the visitors and the lists. The top lists use the space-saving algorithm (1,000 items, 100 kept). The agent keeps 400 days and deletes the files when the statistics go off or the website goes. Countries come from the DB-IP Country Lite database (CC BY 4.0), which the agent downloads each month while a website has statistics on, or from a local MaxMind DB file (the agent setting `geoip`). A queue of 20,000 entries drops and counts entries when it is full, so the edge proxy never waits. A plan switch (`visitor_stats`, default on). The **Statistics** tab of a website (7 days, 30 days, 90 days or 12 months), `cf stats` and `/v1/websites/{id}/visitor-stats`. After a move, the new server counts from the move. Not tested on a real server: the CPU cost and the memory use with real traffic volume, and the monthly download of the DB-IP database

  Where:

  - `agent/internal/visitorstats`
  - `agent/internal/actions/visitorstats.go`
  - `api/app/Http/Controllers/Api/VisitorStatsController.php`
  - `api/app/Services/VisitorStats.php`
  - `cli/cmd/cf/stats.go`
  - `docs/visitor-statistics.md`
  - `web/src/pages/website/StatisticsTab.tsx`

- MCP server for AI tools (`cf mcp`): Claude Desktop, Claude Code and other AI tools call a curated list of tools of the panel API through the Model Context Protocol, on the standard input and output. It supports the protocol versions 2025-11-25, 2025-06-18, 2025-03-26 and 2024-11-05. It offers only the tools of the scopes and the role in `GET /v1/me`, and only the read tools without `--allow-writes`. `--tools` limits the list. An error of the API is a tool result with `isError`. A remote MCP endpoint with OAuth 2.1 is not part of this release. Not tested with a real AI tool: the tests use a fake panel, and a manual JSON-RPC session ran against the demo API. [docs/mcp.md](mcp.md)

  Where:

  - `cli/internal/mcp`
  - `cli/cmd/cf/mcp.go`
  - `docs/mcp.md`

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

- Clone a website to a new domain: a new live website on the same server with the files, a copy of each database, the variables and the cron jobs (off) of its source. A WordPress site of the clone connects to its database copy and gets the address of the clone, and search engines can index it. A staging copy also gets the cron jobs, turned off. A clone and a staging copy get their own key of the panel-only mode, and no static copy, and keep the plan and the limits of the source only when the user can give them. The panel does not change the domains of a multisite network. The action **Clone website**, `cf websites clone` and `/v1/websites/{id}/clone`. Refer to [clones.md](clones.md). Not tested on a real server

  Where:

  - `api/app/Http/Controllers/Api/WebsiteCloneController.php`
  - `api/app/Services/WebsiteCopy.php`
  - `web/src/components/CloneWebsiteDialog.tsx`
  - `cli/cmd/cf/siteclone.go`

- Publish a staging copy to its live site: the files, the uploads and the database of a WordPress staging copy go to the live site, after a restore point of the live site. wp-config.php of the live site stays. The agent replaces the addresses of the copy, keeps the value of `blog_public` and the object cache of the live site, and checks the live site. When a step fails, the agent puts back the restore point. **Roll back** on the live site undoes the publish. The **WordPress** tab of the copy, `cf wordpress publish` and `/v1/websites/{id}/wordpress/publish`. Refer to [wordpress.md](wordpress.md#publish-a-staging-copy). Not tested on a real server

  Where:

  - `api/app/Services/WordPressPublish.php`
  - `agent/internal/actions/wordpress_publish.go`
  - `web/src/pages/website/PublishCard.tsx`
  - `cli/cmd/cf/wordpress.go`

- WordPress object cache: the plugin Redis Object Cache with a Valkey database of the website, which the panel makes and removes. A staging copy gets its own Valkey database. The **WordPress** tab, `cf wordpress object-cache` and `/v1/websites/{id}/wordpress`. Refer to [wordpress.md](wordpress.md#object-cache). Not tested on a real server

  Where:

  - `api/app/Services/WordPressObjectCache.php`
  - `agent/internal/actions/wordpress_object_cache.go`
  - `web/src/pages/website/ObjectCacheCard.tsx`
  - `cli/cmd/cf/wordpress_tools.go`

- WordPress tools: install plugins and themes from WordPress.org or from the `https://` address of a ZIP file, activate, deactivate and delete them, with a check that WordPress loads after an activation and an undo when it does not. The users of the site, a new password for a user, one-time sign-in links to wp-admin for 5 minutes, the debug mode with no errors for the visitors, and an access list of IP addresses for wp-admin in the edge proxy. The plugins and the theme of a plan for each new WordPress site. The **WordPress** tab, `cf wordpress` and `/v1/websites/{id}/wordpress`. Refer to [wordpress.md](wordpress.md). Not tested on a real server: the job `ConfigureWordPress` in a gVisor container, the install of the theme of a plan, the sign-in plugin and the access rule of wp-admin in the edge container. `TestRealCaddyWordPressAdmin` checks the access rule with the Caddy build of the edge image

  Where:

  - `api/app/Services/WordPressTools.php`
  - `api/app/Http/Controllers/Api/WordPressToolsController.php`
  - `agent/internal/actions/wordpress_tools.go`
  - `agent/internal/caddy/security.go`
  - `web/src/pages/website/WordPressTools.tsx`
  - `cli/cmd/cf/wordpress_tools.go`

- Protection of each website in the edge proxy: a firewall (Coraza with the OWASP Core Rule Set) in the mode off, detect or block, with rules that are off and paths with no firewall, the last firewall events, IP address allow and block lists, password-protected paths and a sign-in limit for each IP address. The **Security** tab of a website, `cf security` and `/v1/websites/{id}/security`. The change applies with no restart of the website. Not tested on a real server: the edge image with the two new Caddy modules in gVisor

  Where: `agent/internal/caddy/security.go`, `agent/internal/actions/security.go`, `api/app/Services/WebsiteSecurity.php`, `api/app/Http/Controllers/Api/SecurityController.php`, `web/src/pages/website/SecurityTab.tsx`, `cli/cmd/cf/security.go`, `images/edge/Containerfile`

- Maintenance mode of each website in the edge proxy, with allowed IP addresses and an own message, and branded pages for maintenance, a suspended website, a stopped website and a new PHP website. The pages have the name, the colour, the panel link and the support email of the brand. The administrator and each reseller change the texts of the pages (**Website pages** on the brand page, `/v1/edge-pages`), and the panel sends the new pages to the websites that show one. The **Settings** and **WordPress** tabs of a website, `cf maintenance` and `/v1/websites/{id}/maintenance`. The change applies with no restart of the website. Not tested on a real server: the maintenance route and the pages in the edge container

  Where: `agent/internal/caddy/pages.go`, `agent/internal/actions/edge.go`, `api/app/Services/EdgePages.php`, `api/app/Services/WebsiteEdge.php`, `api/app/Http/Controllers/Api/MaintenanceController.php`, `api/app/Http/Controllers/Api/EdgePageController.php`, `web/src/pages/website/MaintenanceCard.tsx`, `web/src/features/EdgePages.tsx`, `cli/cmd/cf/maintenance.go`

- Page cache of each website in the edge proxy (Souin with the Otter memory store), after the protection of the website. It keeps the pages for the visitors who did not sign in, and skips the requests with the sign-in, cart and comment cookies of WordPress and WooCommerce, the administration, cart and checkout paths, files, answers with a cookie and the excluded paths. The time is 60 seconds to 24 hours. The panel purges the cache after each deploy, restore, import, WordPress update and WP-CLI command, and a must-use plugin of WordPress purges it when the content changes, through the purge path of the edge route and the agent. The memory of the cache is one sixteenth of the memory of the server, from 64 MB to 2 GB. The plan switch `page_cache`. The **Cache** tab of a website, `cf cache` and `/v1/websites/{id}/cache`. The change applies with no restart of the website. Not tested on a real server: the cache module in the edge container in gVisor, and the purge from a WordPress site through pasta

  Where: `agent/internal/caddy/cache.go`, `agent/internal/actions/cache.go`, `agent/internal/edgehooks/`, `api/app/Services/WebsiteCache.php`, `api/app/Http/Controllers/Api/CacheController.php`, `web/src/pages/website/CacheTab.tsx`, `cli/cmd/cf/cache.go`, `docs/edge.md#page-cache`

- Panel users only for each website in the edge proxy: only the users of the panel who can see the website can open it. The edge route asks the agent first, and the agent checks an HMAC access cookie of the website for 12 hours. A visitor with no cookie goes to the page `/websites/{id}/open` of the panel, which signs a one-time ticket for 60 seconds. The panel is not part of each request. **Sign out all users** makes a new key. The website has no page cache in this mode, and programs such as uptime checks get a redirect (302). The card **Panel users only** on the **Security** and **WordPress** tabs, `cf panel-only` and `/v1/websites/{id}/access`. The change applies with no restart of the website. Not tested on a real server: the check through the edge container in gVisor

  Where: `agent/internal/caddy/access.go`, `agent/internal/edgehooks/access.go`, `agent/internal/actions/access.go`, `api/app/Services/WebsiteAccess.php`, `api/app/Http/Controllers/Api/AccessController.php`, `web/src/pages/website/PanelOnlyCard.tsx`, `web/src/pages/OpenWebsitePage.tsx`, `cli/cmd/cf/panelonly.go`. Docs: [edge.md](edge.md#panel-users-only).

- Static copy of a WordPress site: the plugin Staatic crawls the website in its container and writes HTML pages and files to `/app/static-copy`. When the copy is on, the edge proxy gives the copy to each visitor with no PHP and from the page cache, and the users of the panel open WordPress with the ticket and the access cookie of the panel-only mode. The edge proxy alone sets the header that selects the copy. The panel tells the user what the copy cannot do: the comments, forms and search of WordPress, and pages that are not the same for each visitor. The copy does not change with the content: the user publishes it again. The card **Static copy** on the **WordPress** tab, `cf static-copy` and `/v1/websites/{id}/static-copy`. Tested with Staatic 1.15.2, and the blocks of the web servers with real Caddy and Apache servers. Not tested on a real server: a crawl in a website container in gVisor

  Where: `agent/internal/caddy/static.go`, `agent/internal/actions/static.go`, `images/frankenphp/Caddyfile`, `images/apache-php-fpm/apache.conf`, `api/app/Services/WebsiteStatic.php`, `api/app/Http/Controllers/Api/StaticCopyController.php`, `web/src/pages/website/StaticCopyCard.tsx`, `cli/cmd/cf/staticcopy.go`. Docs: [edge.md](edge.md#static-copy).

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

- The GitHub App: an administrator makes one GitHub App for the panel with the app manifest. A customer connects a GitHub account and selects a repository. The panel keeps a GitHub account only after it verified that the GitHub user who connected it controls the account: the user account itself, or admin access to each repository of the app on an organisation. Each deploy gets a token that can only read that repository, for one hour, and no deploy key. The webhook of the app starts the deploys and the previews. The panel shows the state of each deploy as a commit status and a GitHub deployment, and the address of each preview in one comment on the pull request. The app is optional. Not tested with a real GitHub App: the tests use fake answers of GitHub

  Where:

  - `api/app/Services/Git/`
  - `api/app/Http/Controllers/Api/GitHubAppController.php`
  - `api/app/Http/Controllers/Api/GitHubInstallationController.php`
  - `api/app/Http/Controllers/Api/GitHubHookController.php`
  - `api/app/Jobs/ReportCommitStatus.php`
  - `api/app/Jobs/ReportPreviewComment.php`
  - `agent/internal/actions/deploy.go`
  - `web/src/features/GitHubApp.tsx`
  - `cli/cmd/cf/github.go`
  - [github-app.md](github-app.md)

- Projects: a customer groups its websites and database servers in the environments of a project, for example `production`, `staging` and `preview`. The project and each environment have shared environment variables, encrypted in the panel. A website gets the variables of its project, then of its environment, then its own, with a maximum of 50 variables in total. A change starts a new container with no stop for each website whose variables change. A staging copy goes to the environment `staging`, and a preview to the environment `preview`. An account export puts the shared variables in the variables of each website. The page **Projects**, the card **Project** of a website, `cf projects`, `cf env --project` and `/v1/projects`. A team member with a list of websites cannot use projects. Not tested on a real server: nothing here needs a server except the new container, which is the existing job `SetRuntime`

  Where:

  - `api/app/Services/Projects`
  - `api/app/Http/Controllers/Api/ProjectController.php`
  - `web/src/pages/ProjectsPage.tsx`
  - `cli/cmd/cf/projects.go`
  - `docs/projects.md`

- Secret managers: an environment variable of a website, of a project or of an environment, and a build secret of a Git source, can get its value from HashiCorp Vault or OpenBao (KV version 2, with a token or an AppRole), Infisical (a machine identity) or Doppler (a service token or a service account). Each account belongs to one customer, and the panel keeps its credentials encrypted. The panel reads the values when it sends a job, checks them with the rules of a variable or of a build secret, and keeps no copy. A reference counts as one variable in the limit of 50. If a secret manager does not answer, the job fails before the agent gets it, and the old container or the live release continues. The panel connects only to a public address that it checked, with no redirects and a time limit. Only an administrator can set an address in a private network. A staging copy gets the references of its website, and a preview gets them with the setting of the previews. The card **Secret managers** (on **My account**, and on **Projects** for an administrator), the choice **From a secret manager** in the card **Environment variables** of a website, in the variables of the projects and in the card **Build secrets**, `cf secret-managers`, `cf env set --from` and `/v1/secret-accounts`. A new address of an account needs the credentials again. All reads of one job have 20 seconds together. A team member with a list of websites cannot change the accounts or the references, and cannot replace a reference with a value. Not tested on a real Vault, OpenBao, Infisical or Doppler: the tests use fake answers of their APIs

  Where:

  - `api/app/Services/Secrets`
  - `api/app/Http/Controllers/Api/SecretAccountController.php`
  - `api/app/Http/Controllers/Api/SecretRefController.php`
  - `cli/cmd/cf/secretmanagers.go`
  - `web/src/api/secrets.ts`
  - `web/src/features/SecretReferences.tsx`
  - `web/src/pages/SecretManagers.tsx`
  - `docs/secret-managers.md`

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

- DNS record types DS, TLSA, HTTPS and SVCB: the panel and the agent check the values with the same test cases, the DNS servers of the panel serve the records, and the DNS provider plugins send them to the providers that take them. A DS record needs NS records of the same name. The form of a record shows only the types of the DNS provider of the zone, and the panel refuses a value above the limits of the provider (for example a priority above 32767 at Amazon Route 53). Refer to [dns.md](dns.md#record-types). Not tested on a real server: the new types at Cloudflare, Amazon Route 53, PowerDNS and Hetzner (the tests of the plugins use fakes of the APIs)

  Where:

  - `schema/dns-record-vectors.json`
  - `api/app/Services/Dns/ServiceBinding.php`
  - `agent/internal/validate/svcb.go`
  - `plugins/dns-cloudflare/cloudflare.mjs`
  - `plugins/dns-hetzner/hetzner.mjs`
  - `plugins/dns-powerdns/powerdns.mjs`
  - `plugins/dns-route53/route53.mjs`
  - `plugins/dns-route53/plugin.json`
  - `web/src/pages/DnsPage.tsx`
  - `docs/dns.md`

- The proxy of Cloudflare: a switch for each A, AAAA and CNAME record of a zone at Cloudflare, in the web panel and with `cf dns add` and `cf dns set` (`--proxied` and `--no-proxied`). The panel is the source of the setting, and the Cloudflare plugin sends it with an automatic TTL. A move or an import from Cloudflare turns on the proxy of the records that Cloudflare proxies, also of the records of a website, but does not turn it off. When the public DNS uses the zone, the panel shows that a proxied domain of a website points to the server of the website, and gets a certificate with DNS validation for it. Refer to [dns.md](dns.md#the-proxy-of-cloudflare). Not tested on a real server: the proxy at Cloudflare (the tests of the plugin use a fake of the API) and the certificates of proxied domains from Let's Encrypt

  Where:

  - `api/app/Services/Dns/Proxy.php`
  - `api/app/Http/Controllers/Api/DnsZoneController.php`
  - `plugins/dns-cloudflare/cloudflare.mjs`
  - `plugins/dns-cloudflare/plugin.json`
  - `web/src/pages/DnsPage.tsx`
  - `cli/cmd/cf/dns.go`
  - `docs/dns.md`

- DNS zone templates: a list of records that the panel adds to each new zone, for example the MX, SPF and DMARC records of the mail service. The administrator sets the default template in **Settings** > **Brand**, and a reseller sets the template of its brand on the **Brand** page, or with `cf dns template`. A zone gets the template of the brand of its customer, as for the brand itself, else the template of a reseller above, else the default template. The name and the value of a record can have the variables `{domain}`, `{ipv4}`, `{ipv6}` and `{mailHost}`. The panel checks the records when the user saves the template, and checks each record again when it adds it to a zone. A zone that copies the records of a DNS provider, a zone from an account import and a zone with **Add the records of the DNS template** off (`cf dns create --no-template`) do not get the template. The panel shows the records that a zone did not get, with the reason. Refer to [dns.md](dns.md#zone-templates). Not tested on a real server: the records of a template in a zone at an external DNS provider (the tests use a fake of the API)

  Where:

  - `api/app/Services/Dns/Templates.php`
  - `api/app/Http/Controllers/Api/DnsTemplateController.php`
  - `web/src/pages/DnsTemplateCard.tsx`
  - `web/src/pages/DnsPage.tsx`
  - `cli/cmd/cf/dnstemplates.go`
  - `docs/dns.md`

- Adminer for MariaDB and PostgreSQL databases: **Open in Adminer** in the web panel and `cf databases adminer`. Each customer has one Adminer container in gVisor on the panel server, which connects only to the database servers of the customer. The panel signs the user in with a temporary database user for one database, and removes the user after 60 minutes

  Where: `api/app/Services/DatabaseTools.php`, `api/app/Http/Controllers/Api/DatabaseToolController.php`, `images/adminer`, `web/src/features/DatabasesPanel.tsx`, `cli/cmd/cf/app.go`

- PostgreSQL extensions for each database: pgvector, PostGIS and 10 extensions of PostgreSQL itself. A user turns them on when it makes a PostgreSQL database, and changes them later: the dialog **Extensions** in the web panel, `cf databases create --extension`, `cf databases extensions` and `PATCH /v1/websites/{websiteId}/databases/{databaseId}`. The agent makes the extensions in one transaction, and makes PostGIS and pgvector as the superuser. When objects use an extension that the user turned off, the change fails, and the database keeps its extensions. A backup records PostGIS and pgvector with each dump, and a restore and a staging copy make them before they load the dump. The dump of an account export has all the extensions. Not tested on a real server: the image `postgresql` with PostGIS and pgvector in gVisor

  Where:

  - `images/postgresql/Containerfile`
  - `api/app/Services/DatabaseExtensions.php`
  - `agent/internal/actions/dbextensions.go`
  - `web/src/features/DatabaseExtensions.tsx`
  - `cli/cmd/cf/dbextensions.go`
  - `docs/databases.md`

- Export and import of a database dump: a user exports a MariaDB, PostgreSQL or pack database as a dump file with gzip and downloads it, and imports a dump file into a MariaDB or PostgreSQL database with **Replace** or **Add**. The dialog **Export or import** in the web panel, `cf databases export`, `cf databases import`, `cf databases dumps` and the routes `/v1/websites/{websiteId}/databases/{databaseId}/dumps` and `/imports`. The agent sends an export to the panel in pieces while the dump operates. The browser and the CLI send an import in parts of 4 MiB. The agent loads a dump as a user of the one database: `mariadb --sandbox --local-infile=0`, or `psql` in restricted mode in one transaction with no statements of owners and privileges and of the extensions that the superuser made. `pg_restore` writes the SQL of a dump in the custom format. Before the upload, the panel refuses a dump that is larger than the free disk space of the database server with the choice **Replace** or **Add**. It keeps an export for 7 days, and one import that did not start for each database until it gets no part for 1 day. Not tested on a real server: real dumps and restores in the database containers in gVisor

  Where:

  - `api/app/Services/DatabaseDumps.php`
  - `api/app/Http/Controllers/Api/DatabaseDumpController.php`
  - `api/app/Services/Imports/PartUpload.php`
  - `agent/internal/actions/dbdump.go`
  - `agent/proto/cloudfactory/agent/v1/database_dumps.proto`
  - `web/src/features/DatabaseDumps.tsx`
  - `web/src/api/database-dumps.ts`
  - `cli/cmd/cf/dbdumps.go`
  - `docs/databases.md`

- MongoDB example database pack: `plugins/packs/mongodb` adds MongoDB 9.0 as a database pack (`cf-pack/2`, `cf-database/1`) for publishers. The image starts from the official image `mongo` with no MongoDB Shell, and runs a standalone server with access control. At the first start, `cf-start` makes the administrator on a server on 127.0.0.1 only, and the administrator can authenticate only on 127.0.0.1 in the container. The program `/cf/manage` in Go uses the official MongoDB driver: each website user is in the database with its own name and gets the role `read` or `readWrite`, a list in the database `admin` keeps the empty databases, a dump is an archive of `mongodump` with no compression, and a restore loads the archive into a database of any name and replaces each collection immediately before it loads it, also while the website writes. The users have only SCRAM-SHA-256 credentials, also after a password change. `mongod.conf` sets the WiredTiger caches to 256 MB and 100 MB, because `mongod` in the gVisor sandbox does not see the memory limit of the plan. A contract test starts the image as the agent starts a database server, and runs each operation against a real MongoDB server (`test.sh`). The release does not publish the pack, because MongoDB Community Server uses the SSPL. Not done yet: a replica set (transactions and change streams) and sharding. The panel does not show the `authSource` of a user whose name is not the name of the database, and the contract `cf-database/1` gives a pack no way to add it. Not tested on a real server: the image in gVisor with Podman, the memory use of `mongod` under the memory limit of the plan in gVisor, and the agent with the pack

  Where:

  - `plugins/packs/mongodb/Containerfile`
  - `plugins/packs/mongodb/cf-start`
  - `plugins/packs/mongodb/mongod.conf`
  - `plugins/packs/mongodb/manage/main.go`
  - `plugins/packs/mongodb/test.sh`
  - `plugins/packs/mongodb/README.md`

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

- Stacks: a customer makes or changes the websites, the database servers and the network of a project in one step, from a stack file in JSON format (`schema/stack.schema.json`). The panel checks all of the file and the plan limits first, then makes the members in one transaction and sends the jobs after the commit. The value of an environment variable can refer to the network name and the port of a different member of the stack (`${shop-db.host}`, `${shop-db.port}`). A second apply changes or adds members by name, and removes only the members that the stack made, with `prune`. The panel keeps the file with no values of the variables. The page **Projects** (**New stack**), `cf stacks` and `/v1/stacks`. A team member with a list of websites cannot use stacks. Not done yet: databases and database users in a stack, YAML files and Docker Compose files. Not tested on a real server: the start order of the containers

  Where:

  - `api/app/Services/Stacks`
  - `api/app/Http/Controllers/Api/StackController.php`
  - `schema/stack.schema.json`
  - `web/src/pages/StackForm.tsx`
  - `cli/cmd/cf/stacks.go`
  - `docs/stacks.md`

- Plugins: programs outside the panel with their own token and only the scopes of a signed manifest, signed webhooks for the audit, job and named events, pages in a frame with a short page token, action buttons on websites, servers and customers, before hooks that can refuse a change, `cf-NAME` commands, and plugins that the panel runs from a signed image in a gVisor container. The page **Plugins**, `cf plugins` and `/v1/plugins`

  Where: `api/app/Http/Controllers/Api/PluginController.php`, `api/app/Services/Plugins`, `api/app/Services/Plugins/Hosting.php`, `api/app/Jobs/DeliverPluginEvent.php`, `web/src/pages/PluginsPage.tsx`, `web/src/pages/PluginFramePage.tsx`, `web/src/components/PluginActions.tsx`, `cli/cmd/cf/plugins.go`, [plugins.md](plugins.md)

- Packs: signed manifests from publishers that add a website runtime, for example Go, with no new agent code. The stable contracts `cf-pack/1`, `cf-runtime/1` and `cf-php/1`, with test cases that the panel and the agent share. A `cf-php/1` pack adds versions of PHP to FrankenPHP or to Apache + PHP-FPM. Each release has two packs that the release key signs: PHP 8.3 and 8.2 for each PHP runtime, for websites that come from cPanel (FR-301). An administrator installs, updates and removes a pack on the page **Packs**, with `cf packs` and `/v1/packs`. The panel sends the packs to each web server and sends them again when a server reports different packs. Each server lets Podman pull an image of a pack only with the signature of the publisher. A database pack (`cf-pack/2`, `cf-database/1`) adds a database engine: the image has the program `/cf/manage`, and the agent runs it for the databases, the users, the sizes, the backups, the restores and the staging copies. Each database pack gets a block of 50 host ports, and each database server keeps the version of the engine that it got. The example database pack `plugins/packs/mysql` adds MySQL 8.4, with a contract test against a real MySQL server; the release does not publish it. Customers select the engine and its version for a new database server, with `cf database-servers create --version` and `GET /v1/database-engines`. Not done yet: a database server of a pack engine cannot move, has no Adminer and no access from anywhere, and cannot change its version. Not tested on a real server: the image policy of a pack with Podman and a real registry, and a database server of a pack engine in gVisor

  Where: `agent/internal/packs`, `agent/internal/actions/packs.go`, `api/app/Services/Packs`, `api/app/Http/Controllers/Api/PackController.php`, `web/src/pages/PacksPage.tsx`, `cli/cmd/cf/packs.go`, `agent/internal/actions/engine_pack.go`, `api/app/Services/DatabaseEngines.php`, `schema/pack-vectors.json`, `plugins/packs`, [packs.md](packs.md)

- App packs: the stable contracts `cf-pack/3` and `cf-app/1` for an app that the panel installs in a new website, for example Joomla. An app pack has no images: it gives the runtimes and the database engines that the app can use, the archives with a SHA-256 hash, the build, start, setup, cron, backup and restore commands, the environment variables with placeholders, and the health check. The panel and the agent read app packs with the same rules and 248 shared test cases, also for null, escapes and levels of the JSON. An administrator installs an app pack as each other pack, and the review shows each address, each command and each variable. The panel refuses a `cf-pack/3` pack while a web server has an agent of an earlier release. The example app pack is `plugins/packs/example-app`, and the demo has a Joomla pack. Refer to [The app contract cf-app/1](packs.md#the-app-contract-cf-app1)

  Where:

  - `agent/internal/packs/app.go`
  - `agent/internal/packs/json.go`
  - `api/app/Services/Packs/AppManifest.php`
  - `web/src/components/AppPack.tsx`
  - `web/src/pages/PacksPage.tsx`
  - `schema/pack-vectors.json`
  - `plugins/packs/example-app`
  - [packs.md](packs.md#the-app-contract-cf-app1)

- App installs: a customer installs the app of an app pack in a new website, for example Joomla. The **Apps** page, `GET /v1/apps` and `cf apps list` show the catalogue: each app with the runtime versions that the panel has, the database engines that the panel can make, and the plan values of the customer, which for a reseller include its customers. The panel places the website on a server whose agent has the same version of the app pack. It makes the website in maintenance mode, a database and its user on the server of the website, the secrets and the password of the first administrator, which the API gives one time. Then it sends the install job with the name of the website, so the domain does not have to be verified first. The agent takes the app from the pack that it checked, downloads the archives from public addresses only, checks their hashes, and lets the Unix user of the website unpack them, no more than the disk limit of the website. It runs the build and setup commands in the containers of the website, with the `PATH` and `CF_APP_DIR` of the start command and, for a build, the hosts file of the website. It gives them the secrets in a file of mode `0600`, removes the secrets from their output, and checks the health of the app. A file of progress makes sure that a restart of the agent never runs a command again. The agent removes the files of an install also when it removes the website. When the panel could not make the website, **Try again** continues the install. When the install is complete, the panel turns off the maintenance mode and adds the cron jobs of the app. The plan limit **Websites with an app** (`apps`) is 0 by default. The panel refuses a staging copy of an app website, WordPress on an app website, and a runtime that the app does not have. The panel and the agent refuse an app pack with a cron schedule whose range goes down. Not tested on a real server: the install in a gVisor container, with the download, the unpack with `systemd-run --user`, the build container and the setup commands with `podman exec`. Not done yet: the backup and restore commands of an app, the new values of the placeholders after a change of the domain or of the database password, and the build commands after a change of the runtime version (refer to [apps.md](apps.md))

  Where:

  - `agent/internal/actions/appinstall.go`
  - `agent/internal/appunpack`
  - `api/app/Http/Controllers/Api/AppController.php`
  - `api/app/Plans/Features/Apps.php`
  - `api/app/Services/Apps/Apps.php`
  - `web/src/api/apps.ts`
  - `web/src/features/AppInstall.tsx`
  - `web/src/pages/AppsPage.tsx`
  - `web/src/pages/NewWebsitePage.tsx`
  - `cli/cmd/cf/apps.go`
  - [apps.md](apps.md)

- App packs of Cloudfactory: app packs in `plugins/packs` that an administrator installs with no change. Joomla 6.2.2 with FrankenPHP or Apache + PHP-FPM, PHP 8.4 or 8.5, and MariaDB or PostgreSQL: the command-line installer of Joomla reads the passwords from stdin and makes the tables, the first administrator and a public directory with only the entry files and links, and a cron job runs the scheduled tasks of Joomla. Nextcloud 35.0.3 with Apache + PHP-FPM, PHP 8.4 or 8.5, and MariaDB or PostgreSQL: `occ maintenance:install` reads the passwords from stdin and keeps the data in `/app/data`, outside the document root. The setup sets the trusted domains, the address of the website, the edge proxy and the background jobs, and a cron job runs `cron.php` each 5 minutes. Uptime Kuma 2.5.13 with Node.js 24, 22 or 26, and SQLite or MariaDB: the build installs the dependencies from the lock file and compiles SQLite from its source, and the setup makes the first administrator through Socket.IO and sets the address, Trust Proxy and the time zone. The tests of the agent and of the panel read each app pack of Cloudfactory. Tested in the runtime images of the repository with Docker, PHP 8.4, MariaDB 12.3 and PostgreSQL 18, with the database statements of the panel: Joomla with both runtimes and both engines, Nextcloud with both engines, and Uptime Kuma with Node.js 24, 22 and 26 with SQLite, and with Node.js 24 with MariaDB. The Apache image makes the addresses of its own redirects with `https` and with no port, so the redirects of `.htaccess` files, for example the CalDAV and CardDAV addresses of Nextcloud, go to `https://DOMAIN/` and not to `http://DOMAIN:8080/`. Not done yet: the release does not sign the app packs, so an administrator signs them with an own key. Not tested on a real server: PHP 8.5, the PECL extensions redis and imagick with the apps, and the installs in a gVisor container with podman (refer to [packs.md](packs.md#the-app-packs-of-cloudfactory))

  Where:

  - `plugins/packs/joomla`
  - `plugins/packs/nextcloud`
  - `plugins/packs/uptime-kuma`
  - `agent/internal/packs/cloudfactory_apps_test.go`
  - `api/tests/Feature/AppPacksOfCloudfactoryTest.php`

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

- The SSH shell: with the SFTP key, the owner of a website opens a shell, runs a command such as rsync, Git, Composer or WP-CLI, or uses SFTP, in the container of the website, as the website user. sshd in `cf-sftp` gives the members of the group `cf-shell` the relay `/cf-ssh`, which connects to a socket of the agent for each website user. The panel approves each session and keeps it with its command in the command log. A plan switch (off by default) and a setting of the website turn it on. Refer to [security.md](security.md#the-ssh-shell). Not tested on a real server:

  - `connect()` from `cf-sftp` with `host-uds=open` to a socket on a read-only bind mount, the refusal of the sentry for a different website group, the UID and the GID of the peer from the gofer of gVisor (with 0, each session fails), and the seccomp filter of the gofer and AppArmor, which must permit `setreuid` and `connect`
  - a socket that the agent binds again and a directory that the root helper makes again, through the mount with `dcache=0`, `ExecStartPre` at boot, and the sockets after a reboot and after a restart of the agent
  - `Match Group` with the groups of `libnss-extrausers`, the forced command in the chroot with the login shell `/cf-ssh`, a PTY in `cf-sftp` with `restrict,pty` in gVisor (sshd gives the PTY to the website user with the capability `CHOWN`; it also needs `FOWNER` if the `devpts` of gVisor does not use the mount option `mode=620`, and `AUDIT_WRITE` if gVisor has the audit socket of the kernel), and `SIGWINCH` from the PTY of gVisor
  - `podman exec -i` in gVisor: the end of stdin for rsync, `git-receive-pack` and `scp -t`, stderr apart from stdout, the exit codes, and binary data with `--detach-keys=`
  - whether a process of `podman exec` leads its own process group in gVisor, so that the children of a session get `SIGHUP` and `SIGKILL`
  - rsync in the two directions, `git clone` and `git push` over `ssh://…:2200`, `composer install`, `wp --ssh=`, `sftp`, `scp -O` and the `ControlMaster` of OpenSSH against the limit of 4 sessions, in the FrankenPHP and Apache images
  - the memory of the host for each session (`runuser`, the Podman client and `conmon` in `cf-agent.service`) with 32 sessions, and `cf-sftp` with `MemoryMax=512M`

  Where:

  - `agent/cmd/cf-ssh`
  - `agent/internal/actions/sitesession.go`
  - `agent/internal/actions/ssh.go`
  - `agent/internal/sshwire`
  - `api/app/Http/Controllers/Agent/SshSessionController.php`
  - `api/app/Plans/Features/SshShell.php`
  - `api/app/Services/SessionAccess.php`
  - `cli/cmd/cf/admin.go`
  - `images/sftp`
  - `web/src/pages/website/AccessTab.tsx`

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

- More than one backup of a website each day (the plan limit `backupsPerDay`: 1 to 24), with a retention policy that keeps all backups of the last hours. Paths that the backups of a website leave out, for example a cache. An administrator or a reseller can turn off the scheduled backups of a website

  Where:

  - `agent/internal/actions/backup_schedule.go`
  - `api/app/Plans/Features/BackupsPerDay.php`
  - `api/app/Services/Backups/BackupSchedule.php`
  - `web/src/features/BackupSettingsCard.tsx`

- The download of a backup of a website: the panel makes an archive of a snapshot in the format of an account export, with the files, a dump of each MariaDB and PostgreSQL database, and the settings that the website has now. An administrator loads the archive into a panel with an import. Not tested on a real server: `restic dump` from a real backup storage (a dump from a local repository gives the tar form that the agent reads)

  Where:

  - `agent/internal/actions/backup_download.go`
  - `agent/internal/sitearchive/fromtar.go`
  - `api/app/Services/Backups/BackupDownloads.php`
  - `web/src/features/BackupDownloads.tsx`

- An encrypted backup of the panel each night, before an update and on request: the panel database, the settings, the certificates and the identity of the agent of the panel server. A recovery key that only root on the panel server can read encrypts the backups, and the panel does not have it. `cf-agent panel restore` puts a backup back on the same server or on a new server. Not tested on a real server: a restore on a new server

  Where:

  - `agent/internal/actions/panelbackup.go`
  - `agent/internal/actions/panelrestore.go`
  - `api/app/Services/Backups/PanelBackups.php`
  - `web/src/features/PanelBackupsCard.tsx`

- A last backup before the removal of a website or a mailbox, and the restore of a deleted website or mailbox while its backups stay. A deleted website comes back on its server with the same ID, its domains, databases, database users with their password hashes from the backup, files, cron jobs and SFTP access. A step that fails stops the restore, and "Try again" runs only the jobs that failed. A deleted mailbox comes back with its encryption keys and a new password, and gets the messages of its newest backup. An owner can restore only with the plan switch `self_restore`. Not tested on a real server: the password hashes of MariaDB, PostgreSQL and Valkey users in a real backup (the tests give the answers of the database clients)

  Where:

  - `agent/internal/actions/user_hashes.go`
  - `api/app/Services/MailboxRestore.php`
  - `api/app/Services/WebsiteRebuild.php`
  - `web/src/features/RecentlyDeleted.tsx`

- The recovery of a lost server onto different servers. The panel fences the server (its agent cannot report again, and its open jobs fail), then makes its database servers, websites, databases, database users with their password hashes, files, cron jobs, SFTP access, mail domains, mailboxes with new passwords, aliases and messages again from the newest backups in the repository of the lost server. It moves the storage instances to a different storage server, with the same buckets and keys and with no objects. A step that fails stops the recovery, and "Try again" runs only the jobs that failed. The card on the server page, `cf servers recover` and `/v1/servers/{id}/recovery`. Not tested on a real server: a restore on a new server from the repository of a different server

  Where:

  - `api/app/Services/ServerRecoveries.php`
  - `api/app/Services/Storage/StorageRecovery.php`
  - `api/app/Http/Controllers/Api/ServerRecoveryController.php`
  - `web/src/features/ServerRecovery.tsx`
  - `cli/cmd/cf/recovery.go`

- An update of the panel to a new release from the panel: the panel finds the newest signed release in its registry each day. An administrator selects **Update panel** on the page **Images and updates**, or runs `cf panel update`. The agent of the panel server checks the release and its database migrations, makes a backup of the panel unless the administrator updates with no backup, installs the agent of the release, and the new agent installs its own panel. If the installation of the panel fails, the agent puts back the previous panel, and the previous agent when the update installed a new agent. The host steps of `install.sh` do not run. Not tested on a real server: an update from one release to the next

  Where:

  - `agent/internal/actions/panelmigrations.go`
  - `agent/internal/actions/panelupdate.go`
  - `api/app/Services/PanelUpdates.php`
  - `api/app/Services/ReleaseChecker.php`
  - `cli/cmd/cf/panel.go`
  - `web/src/features/PanelUpdateCard.tsx`

- An update of the agents of all servers in stages: an administrator selects **Update all agents** on the page **Images and updates**, or runs `cf servers update-agents`. The panel updates the agent of each server apart from the panel server: one server, then 10%, 50% and all servers. A server is complete when its new agent reports the new version. A failure pauses the update. Resume tries the failed servers again, and stop ends the update. Not tested on a real server: an update of the agents of many servers

  Where:

  - `api/app/Services/AgentRollouts.php`
  - `cli/cmd/cf/agentrollout.go`
  - `web/src/features/AgentRolloutCard.tsx`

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

- Builds from a Dockerfile: a website that runs a container image builds its image from the Dockerfile of each release with Buildah, in its own gVisor sandbox, as its Unix user and with its limits. The files of the build use the disk of the website. Each release keeps its image, so a go back runs the image of that release. A move and a staging copy take the image that the website runs with them. Not tested on a real server: a build in gVisor with the limits of a website, the network of the build, the pull of the builder image, the load of a built image next to the shared image store, the list of the built images of a website user, and the move of a built image

  Where:

  - `images/builder`
  - `agent/internal/actions/imagebuilds.go`
  - `api/app/Services/Deploys/ImageBuilds.php`
  - `web/src/pages/website/DeploysTab.tsx`
  - `cli/cmd/cf/sitetools.go`
  - [container-images.md](container-images.md#builds-from-a-dockerfile)

- Vulnerability scans of images: the servers scan the custom images, the container images of the customers and the built images with Grype, as the website user, in gVisor with no network. The panel scans each version that a website runs each week, and the user can scan at once. The Updates page, the Container images page and the Deploys tab show the result. Not tested on a real server: the update of the database as the user `cf-vulnscan`, the scanner image in the shared image store, the archive of a real image with `podman save`, and the scan with `systemd-run` and its limits

  Where:

  - `images/vulnscan`
  - `agent/internal/actions/imagescans.go`
  - `api/app/Services/ImageScans.php`
  - `web/src/features/ImageScans.tsx`
  - `cli/cmd/cf/imagescans.go`
  - [image-scans.md](image-scans.md)

- Node.js (22, 24 and 26) and Python (3.13 and 3.14) websites: a start command, an install command that runs in a build container, a change of version with no stop, Git deploys, private websites and workers. Environment variables for each website, encrypted in the panel and written to a file that only the website user can read

  Where: `images/node`, `images/python`, `agent/internal/actions/deploy.go`, `api/app/Http/Controllers/Api/RuntimeController.php`, `web/src/pages/website/RuntimeTab.tsx`

- Images: FrankenPHP and Apache with PHP-FPM for PHP 8.4 and 8.5 (and PHP 8.2 and 8.3 in the packs of older PHP versions), Node.js and Python, the Caddy edge, the panel API and web, MariaDB, PostgreSQL, Valkey, SFTP and the mail server. The FrankenPHP, Apache, Node.js and Python images have rsync and the SFTP server of OpenSSH for the SSH shell

  Where: `images/`

- ionCube loader: the built-in Apache + PHP-FPM images have the ionCube loader 15.5.1. The plan extension `ioncube` turns it on for a website. FrankenPHP cannot load it. The panel refuses the extension for FrankenPHP, for the images of packs and for custom images. Not tested on a real server with gVisor. Refer to [php.md](php.md#the-ioncube-loader)

  Where:

  - `images/apache-php-fpm/Containerfile`
  - `agent/internal/quadlet/phpini.go`
  - `api/app/Models/Image.php`
  - `api/app/Http/Controllers/Api/RuntimeController.php`
  - `web/src/pages/website/RuntimeTab.tsx`
  - [php.md](php.md#the-ioncube-loader)

- php.ini editor: each PHP website can change 20 php.ini settings. The table `phpIni` of the input rules gives the type and the range of each setting, and the panel API and the agent check each value with it. The editor shows the error of each line and lists the settings. When the memory limit of the website is smaller than a value, the agent writes the memory limit in its place. Refer to [php.md](php.md)

  Where:

  - `schema/input-rules.json`
  - `api/app/Validation/PhpIni.php`
  - `agent/internal/validate/phpini.go`
  - `agent/internal/quadlet/phpini.go`
  - `web/src/pages/website/PhpIniCard.tsx`
  - `cli/cmd/cf/php.go`

- PHP workers: the plan limit `php_workers` (default 10) gives the largest number of PHP requests that a website runs at the same time: the PHP-FPM processes of Apache, or the PHP threads of FrankenPHP. A website can set a smaller number on the **Runtime** tab, with the CLI (`cf runtime set --php-workers`) or with the API. A smaller limit of the plan reaches the websites at once. Not tested on a real server with gVisor. Refer to [php.md](php.md#php-workers)

  Where:

  - `api/app/Plans/Features/PhpWorkers.php`
  - `agent/internal/quadlet/phpworkers.go`
  - `images/apache-php-fpm/start.sh`
  - `images/frankenphp/Caddyfile`
  - `web/src/pages/website/PhpWorkersCard.tsx`

- CI, image scans, signed multi-arch releases with SBOMs, and a daily rebuild (the schedule is off, refer to [releasing.md](releasing.md#daily-image-rebuild))

  Where: `.github/workflows/`

## Not complete

- **Areas without an API**: The API of release 0.1 has no system settings. The web panel has no page for this area. The web terminal, **Run a command** and the SSH shell give a shell and commands in the container of a website. The CLI has no terminal.

- **File manager**: The file manager reads files up to 2 MiB and writes files up to 5 MiB. Use SFTP or an archive for large files. It cannot make a `.tar.bz2` archive or extract a `.7z` or `.rar` archive, or an archive with a password. It cannot change the owner of a file.

- **Logs**: The search covers the access log of the edge proxy for 30 days and the last 10 MB that the containers of a website wrote. The agent does not keep the log of the containers after Podman starts a new file. The search reads each file from its end, at most 16 MiB, with no index. The **Live** switch of the search shows new entries: every 3 seconds, the web panel sends the same search from the time of its newest entry, and keeps the newest 500 entries. The live view does not use a stream. It pauses when the page is not visible and when the user scrolls down. Not tested on a real server: the live view with a real agent. The panel has no alerts from the logs.

  Where:

  - `web/src/features/LiveLogControls.tsx`
  - `web/src/features/LogSearch.tsx`
  - `web/src/features/useLiveLogs.ts`

- **Deploys**: The build and the migration command run in the runtime image of the website. The PHP images have Git and Composer but not Node.js: to build front-end files with npm, use a Node.js website or build the files before the push. A website with a custom image gets its code with Git in the builder image, and can build its image from a Dockerfile. A preview of a pull request does not get a copy of the databases or the files of the website. For a Git host other than GitHub with the GitHub App, the panel does not show the address of a preview on the pull request.

- **GitHub App**: The app operates only with github.com, not with GitHub Enterprise Server. The panel needs a public HTTPS address, with a certificate that GitHub trusts, for the callbacks and the webhook of the app. After a rename of a repository, change the repository of the website. The panel sends commit statuses and GitHub deployments, but no check runs. Nobody has tested the app with a real GitHub account yet: the tests use fake answers of GitHub. Refer to [github-app.md](github-app.md#limits).

- **WordPress**: WP-CLI commands that need a terminal, such as `wp shell` and `wp db cli`, do not run. The restore point has the database only when the database is in a MariaDB server of the customer on the same server. In a staging copy of a multisite network, the panel does not change the domains of the sites of the network. Nobody has tested WP-CLI in a gVisor container on a real server yet.

- **Staging copy**: A staging copy gets its own copies of the databases. The panel changes the database settings only of a WordPress site. A different application keeps the database settings of the original website, so it uses the live databases until the owner changes its configuration. Only a WordPress staging copy can go to its live site: not done yet for a website with no WordPress. The restore point of a publish does not have the uploads, so a roll back does not remove the uploads of the copy.

- **Restore of a full website**: A restore of the full website restores only the databases in the database servers on the server of the website. Restore a database on a different server from the backup of that server. A database that the website does not have now is not in the restore: make the database first, then restore it.

- **Email from the panel**: A new user gets a temporary password from the person who makes the user, not an email with a link. A user who lost the authenticator app cannot reset TOTP by email: an administrator or the reseller resets it.

- **Known security limits**: Refer to [security.md](security.md#known-limits): image tags in the signature policy, service images between releases, and one set of object storage credentials for all servers.

- **Disk limits**: The agent applies the disk limit of each website and each database server with a user quota. The installer turns the user quotas on for an ext4 file system. For XFS, you turn them on. On a file system with no user quotas, each new website and each new database server with a disk limit gets a disk image, which needs loop devices. A website that has a directory on such a file system keeps it, and has no disk limit: the agent does not move its files into a disk image. A server with no user quotas and no loop devices has no disk limits. Refer to [installation.md](installation.md#disk-quotas).

- **gVisor benchmark**: Release 0.1 must measure websites, MariaDB and DNS in gVisor (R-08). This is not done.

- **Single sign-on**: Single sign-on works only on the panel domain, not on the panel domain of a reseller brand. The panel does not make a user at the first sign-in: an administrator or a reseller makes each user first. The panel does not read groups or roles from the provider, does not accept a sign-in that starts at the provider, and does not sign the user out of the provider. The `cf` CLI cannot sign in with a provider. Nobody has tested the providers on a real panel yet: the tests use a fake OpenID Connect provider and SAML answers that the tests sign.

- **Passkeys**: The `cf` CLI cannot add or use a passkey: it signs in with a password and TOTP. Passkeys do not work on a panel that has no domain, for example on an IP address. Nobody has tested the passkeys of Windows Hello and of Android on a real panel yet.

- **Email on a real server**: The tests of the mail server use a Stalwart container with Docker, not the unit of the agent with Podman and gVisor. Nobody has turned on email on a real server yet. Test these items there: the first start in the recovery mode, the nftables redirect of the mail ports, the rules for the user `cf-mail`, the copy of the certificate from the edge proxy, and delivery to and from other mail servers. Also test the spam filter with real mail, and delivery through an outbound relay. Test the virus scan there: the connection of the mail server in gVisor to its virus scanner through `169.254.77.1`, the firewall set `service_access`, and the memory of the scanner with all the signatures. A mail cluster has the default spam settings, no relay and no virus scan.

- **Delivery log on a real server**: The tests use the lines of a real Stalwart 1.1.1 and a journal file. Nobody has read the journal of a real mail container with Podman and gVisor yet. Test that the journal has the lines of `cf-mail.service` with the user `cf-mail`. The spam filter, the milters and the hooks write some refusals with no sender and no recipients: the agent takes them from the earlier lines of the same SMTP connection, so a refusal can show no recipient when those lines are more than 500 lines before it. Entries of a mail server with much traffic can need several pages ("Load older entries"). The owner of a forwarder sees the delivery to a destination only when the destination is in a domain of the owner, and the owner of a mailbox does not see the replies of its autoresponder.

- **Autoresponder**: A test with a Stalwart container showed that the mail server answers a message, and that the filter rules of the webmail move the same message to a folder. Nobody has received an answer on a real server yet. While the autoresponder is on, the filter rules of a mail program stop. They start again when the panel turns off the autoresponder, but only when the mailbox has one script that is not `vacation`. A full mailbox refuses the change of the filter rules of the webmail, so the panel does not turn on the autoresponder until the mailbox has space. The panel does not change the period of the vacation forwarding of the webmail (refer to [Filter rules and the autoresponder](architecture.md#filter-rules-and-the-autoresponder)).

- **Catch-all address and sender rules**: Tests with a Stalwart 1.1.1 container sent mail through SMTP: the catch-all address got the mail for an address that does not exist, a block rule refused only its recipient, and an allow rule stopped the spam filter only when each recipient allowed the sender. Nobody has tested them on a real server yet. A block rule of a mailbox does not apply to the mail for its aliases or for the catch-all address, but an allow rule of a mailbox does. The delivery log of a different customer shows `@` and the domain in place of a catch-all address. A message with more than 10 recipients always goes through the spam filter. An allow rule trusts the envelope sender, and other mail servers can send a false one (refer to [Catch-all address and sender rules](architecture.md#catch-all-address-and-sender-rules)).

- **Sending limits on a real server**: Tests with Stalwart 1.1.1 sent mail through SMTP submission: two mailboxes of one domain with a limit of 2 each got 2 recipients and then `452 4.4.5`, and the limit of the domain refused the next recipient. The tests did not set the limit of a server. Nobody has tested the limits on a real server yet. Test there the limits and the counts of the mail from the webmail (JMAP). The webmail can show a message as sent when the limits refused all its recipients. In a mail cluster, test that a `SetMailLimits` job on one member applies the rate limits on all members, and that the members share the counters in `cf-mail-keep`. The counts in the panel can be late after a start of the agent. A message from the webmail with the address of an alias as the sender is not counted. When two messages from the webmail are sent at the same time, the count of a message is the number of recipients of its queue entry, and a refusal at `RCPT TO` counts for no mailbox. The agent accepts the limits of at most 20,000 mail domains on one mail server or mail cluster. A website that sends directly to port 25 or through an external SMTP server has no limit (refer to [Sending limits](architecture.md#sending-limits)).

- **Backups of the mailboxes**: Tests with a Stalwart container and a local restic repository made a backup, a second backup that added less than 1 KB, and a restore of the deleted messages and folders. Nobody has made a backup to real object storage yet. A backup has the folders and the messages only. It does not have the filter rules (Sieve scripts), the autoresponder, the files of the mailbox (for example the OpenPGP key file), the contacts or the calendars. A restore does not add a message that is larger than the upload limit of the mail server. The panel does not restore the backup of a removed mailbox: restore it with restic. Refer to [Backups of the mailboxes](architecture.md#backups-of-the-mailboxes).

- **Webmail on a real server**: A test starts Bulwark, Stalwart and Caddy with Docker, and a browser signs in through the routes of the agent. The unit with Podman and gVisor, the firewall chain `webmail` and the connection from the webmail to the public address of its own server are not tested on a real server. The image installs the PGP plugin. In a browser test, the plugin gets the key from the files of the mailbox after one password prompt, and decrypts a message. A mailbox that had keys before this change gets the key file at its next change in the panel. A release of the image must also give the source of the plugin (GPL-3.0); the Containerfile names the commit.

- **Mail clusters on real servers**: A test makes a cluster of three members with Docker, stops one member while mail arrives, and starts it again. WireGuard, the nftables rules, Podman with host networking and Linux 6.12 on the hosts are not tested. After a member fails, the cluster store refuses some locks for about 10 minutes, so some senders get a temporary error (452) and send again. In one of two test runs, one sender got this error for more than 15 minutes, and the test failed. The cause is not known yet. The panel cannot add, replace or remove a member, cannot remove a cluster, and cannot move a mail server with its own data into a cluster. The shared name has no valid certificate.

- **Tests on real servers**: The tests use fakes for the system commands. The Caddy routes have a test with a real edge container. Nobody has installed release 0.1 on a real Debian 13 or Ubuntu 26.04 server yet. Test these items on a real server: the Caddy admin socket in gVisor (`--runtime-flag=host-uds=create`), the route from the edge to a website through the private service address `169.254.77.1`, the MariaDB client host of a website container and the nftables rule between websites (all checked with Debian 13 packages in a container only, with cgroup v1 and no systemd), file owners with `--userns=keep-id` in gVisor, the shared image store with fuse-overlayfs under systemd and AppArmor, a restore with the PostgreSQL group roles, the firewall rules for the connections from the websites (checked with nftables in a network namespace only), the PostgreSQL container of the panel, the tunnels of the mesh with the WireGuard of the kernel (checked between network namespaces with `wireguard-go` only), the connection of a website to a database server on a different server by its network name (checked between network namespaces with `wireguard-go`, a gVisor container for the website and a test program in place of the database server), the connection of a website to a different website by its network name (checked the same way, with a test program in place of the website container), the move of a database server between two servers through the tunnel (checked with a pipe in place of the tunnel only), a reboot from the panel, `needrestart` after an update, backups to real object storage, the log file of a website container (`--log-opt path=` with the `k8s-file` driver in rootless Podman), the access log from the edge container in gVisor through pasta to `169.254.77.1:19514` (checked with Caddy 2.11.7 on the host only), a cron command and a command of **Run a command** with `podman exec` in gVisor (with the time limit of `timeout` in the container), the web terminal with `podman exec -it` in gVisor through the root helper (the PTY, `SIGHUP` to the shell when the connection closes, and the route of the edge proxy to the terminal relay with a WebSocket for 12 hours), and a deploy: the build container with `systemd-run --user`, a clone with the deploy key, and the switch to the new release.

- **DNS: not complete**: The panel changes a DNSSEC key only when a user asks, not on a schedule. The panel does not take the record types PTR, SSHFP, NAPTR and LOC, or other SvcParams of HTTPS and SVCB records than the seven of RFC 9460 (for example `dohpath`). It does not take a list of ALPN IDs with a one-character ID before the last ID, because Knot DNS 3.3 cannot load it. DigitalOcean does not take DS, TLSA, HTTPS and SVCB records. Only the Cloudflare plugin has a proxy. A DNS template has at most 50 records, and its SPF records cannot have `{ipv4}` or `{ipv6}`. A plan does not limit the number of records of a zone. An account export does not have the DNS template of a reseller, because it does not have the brand. The panel does not change the settings of a zone at Cloudflare, for example the SSL/TLS encryption mode, and it does not try again when the certificate of a proxied domain fails. Secondary DNS is only outbound: other DNS servers can copy the zones of the panel, but the panel does not copy a zone from a different server. Import a zone file to move a zone into the panel. The tests of the zone transfers, NOTIFY, the catalog zone and the change of the DNSSEC key use a real Knot DNS, but nobody has run the container `cf-dns` on a real server yet.

- **Migration, Terraform**: Account import from CyberPanel and Virtualmin, and Terraform, are in releases 0.2 to 1.0.
