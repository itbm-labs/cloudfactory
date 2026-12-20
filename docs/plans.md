# Plans

A plan sets the limits and the features of the customers that have it. An administrator makes
the plans of the provider in **Plans**. A reseller gives its customers the plans that its
provider allows, and the plans that it makes (refer to
[Plans of a reseller](#plans-of-a-reseller) and [resellers.md](resellers.md#plans)).

Each customer has a plan. Each website and each database server also has a plan. A new
website gets the plan of its customer. An administrator or the direct reseller of the customer
can give a website a different plan.

## Counts of a customer

A plan sets the largest number of these items of a customer:

- Websites. A staging copy and a preview of a pull request are also websites.
- Websites with an app from an app pack (`apps`), for example Joomla. WordPress does not
  count. The default is 0: the customer cannot install an app. Refer to
  [apps.md](apps.md#the-plan-limit).
- Database servers.
- S3 buckets (`storage_buckets`). The default is 0, which turns S3 storage off.
- S3 storage (`storage_bytes`): the total disk limit of the storage instances. The default is
  10 GB.
- Mailboxes, and the total size of the mailboxes.
- DNS zones.
- Named networks, in addition to the network "default".

The use of the customers below a reseller also counts against the plan of the reseller, at all
levels (refer to [resellers.md](resellers.md#totals)). The S3 storage is different: it
applies to each customer alone. Refer to [storage.md](storage.md#plan-limits).

The panel refuses a different plan for a customer when the customer has more of one of these
items than the new plan allows. For a reseller, the items of the customers below it count too.
The panel checks the new plan and gives it to the customer in one transaction. The transaction
locks the same rows as the checks of a new website, database server, mailbox, DNS zone or named
network. Thus a different request at the same time cannot pass its check against the old plan.

## Limits of each website

The plan of a website sets these limits of the container of the website:

- CPU, in vCPU.
- Memory. The website cannot use swap.
- Disk space.
- Disk I/O: the bytes of each second that the website reads and writes.
- Disk operations (IOPS): the read and the write operations of each second. 0 is no limit.
- Files: the number of files and directories (inodes). 0 is one file for each 4 KiB of the disk
  limit, and not less than 65,536 files. A limit that is not 0 must be 10,000 files or more.
- Processes.
- Bandwidth: the traffic of each calendar month (UTC), in and out. 0 is no limit. The panel
  shows the traffic and sends an alert near the limit. At the limit, the visitors cannot open
  the website until the next month. Refer to [Bandwidth block](#bandwidth-block).

An administrator can give one website its own limits on the **Settings** tab of the website.
When the plan changes, a website with its own limits keeps them.

### How the server applies the limits

The agent applies the limits on the server of the website. The panel applies the bandwidth
limit.

| Limit | How the server applies it | When the server does not apply it |
| ----- | ------------------------- | --------------------------------- |
| CPU | The systemd property `CPUQuota` of the service of the website. | The server always applies it. |
| Memory | The systemd properties `MemoryMax` and `MemorySwapMax=0`. | The server always applies it. |
| Disk | The user quota of the website user, when the file system of the websites has user quotas. If not, a new website gets a disk image with the size of the limit. | The website has a directory, and the file system of the websites has no user quotas. |
| Disk I/O | The systemd properties `IOReadBandwidthMax` and `IOWriteBandwidthMax`. For a website with a disk image, they name the mount point of the image, and systemd finds the loop device of the image. For a website with a directory, they name the disk of the directory of the websites. | The website has a directory, and the agent does not find the disk of the directory of the websites. Examples: ZFS, a network file system, or a file system of a container host. |
| Disk operations | The systemd properties `IOReadIOPSMax` and `IOWriteIOPSMax`, on the same device as the disk I/O limit. | The same as the disk I/O limit. |
| Files | For a website with a directory, the files limit of the user quota of the website user. For a website with a disk image, a user quota in the file system of the image. This quota has only a files limit, because the size of the image is the disk limit. | The website has a directory, and the file system of the websites has no user quotas. Or the files limit is larger than the number of inodes of the disk image of the website. The image has one inode for each 4 KiB, so the website then has fewer files than the limit. Examples: a files limit that is larger than one file for each 4 KiB of the disk limit, or a disk limit of less than 256 MiB with a files limit of 0. |
| Processes | The systemd property `TasksMax`. | The server always applies it. |
| Bandwidth | The panel counts the traffic. At the limit, the edge proxy blocks the visitors. | The panel always applies it. |

A limit of 0 is no limit. A files limit of 0 is the limit from the disk limit, so it is a limit
when the website has a disk limit.

The status report of the agent gives the limits that the server does not apply to each
website now. The panel shows "Not applied on this server" next to each of these limits:

- On the **Resources** card of the **Overview** tab of the website. An administrator also
  gets the link **See the server**.
- Below the field of the limit on the **Settings** tab of the website.
- On the **Disk** graph of the **Usage** tab, for the disk limit.
- On the **Disk** card of the **Websites** page, with the number of websites that do not
  get their disk limit.

A website that the agent did not report yet has no note. The page of the server gives the
cause and the fix in the optional parts `disk-quotas` (the disk limits) and `disk-io-limits`
(the disk I/O and disk operations limits). Refer to
[installation.md](installation.md#disk-quotas) and to
[architecture.md](architecture.md#disk-limit-of-a-website).

The agent examines the disk of each website every 30 minutes. Thus the panel can show a
change of the disk of a website up to 30 minutes later.

## Bandwidth block

The panel counts the traffic of each website in each calendar month (UTC). The traffic is the
size of the requests and of the answers through the edge proxy, for all domains of the
website. The agent sends the traffic in each status report, each 60 seconds.

When the traffic of the month reaches the bandwidth limit of the website, the panel blocks the
website:

1. The panel records the block and sends the job `SetBandwidthBlock` to the server of the
   website.
2. The edge proxy answers each request for the domains of the website with the status 503 and
   a page. The page has the heading "This website is not available". It says that the website
   used the traffic of its hosting plan for this month. It tells the owner to sign in to the
   panel or to send an email to the support email of the brand.
3. The panel writes the audit entry "Blocked website traffic", with the traffic and the limit.
4. The panel sends the email `website.bandwidth_blocked` to the users of the customer, to the
   users of its reseller and to the administrators. The email gives the traffic and the limit.
   It says what the visitors see, what continues to operate and when the block ends. It has a
   link to the **Usage** tab of the website. Refer to
   [email-notifications.md](email-notifications.md#events).

The block starts with the first report after the traffic reaches the limit. Thus the traffic
can be a little more than the limit. A change of the limits can also start a block, for
example a bandwidth limit that is smaller than the traffic of the month.

During the block, the container of the website continues to operate. SFTP, the cron jobs, the
web terminal, the commands, the deploys, the backups and the panel continue to operate. The
edge proxy answers the ACME HTTP challenges before the routes of the websites, so the
certificates of the domains continue to renew.

The panel shows the block:

- The page of the website shows the badge "Traffic blocked" and a warning with the end of the
  block.
- The **Websites** page shows the badge "Traffic blocked" next to the website. Its card
  **Needs attention** has an item for the website.
- The bandwidth meter on the **Usage** tab is red, and says when the block ends.
- The API gives `bandwidthBlocked: true` for the website.

These rules apply to the block:

- A stopped website shows the page of a stopped website, also during a block. For example, a
  website of a suspended customer shows the `suspended` page. When the website starts again
  in the same month, the visitors see the bandwidth page.
- The bandwidth page has the brand of the customer, as the page of a stopped website: the
  name and the colour of the brand, a link to sign in to the panel and the support email. A
  brand cannot change its texts. The page is in English, and it has the tag
  `<meta name="robots" content="noindex">` and the header `Cache-Control: no-store`. Refer to
  [edge.md](edge.md#the-pages).
- When the brand changes, the panel sends the new bandwidth page to each website with a block.
- The agent keeps the block with the website in its state. The block stays after a change of
  the domains, of the protection or of the power state, after a runtime change, and after a
  restart of the agent or of the server.
- When the website moves to a different server, the new server gets the block with the
  website. The first route of the website on the new server is the bandwidth page. At the end
  of the move, the panel sends the current state of the block to the new server.

The block ends in these cases:

- A new month starts. The first report of the agent in the new month starts the traffic of
  the month again at 0, and the panel ends the block.
- The bandwidth limit becomes 0 or larger than the traffic of the month. An administrator
  changes the limits of the website or of its plan, or an administrator or a reseller gives
  the website a plan with a larger limit.

When the block ends, the panel sends the job `SetBandwidthBlock` again and writes the audit
entry "Unblocked website traffic" with the reason. It sends the email
`website.bandwidth_unblocked` to the same users. The email gives the reason and says that the
visitors can open the website again. The agent empties the page cache of the website. Refer
to [edge.md](edge.md#purge).

The panel starts and ends a block only when the agent sends a report or when the limits
change. A website on a server that does not report stays blocked until the next report.

If the job `SetBandwidthBlock` fails, the agent keeps the state that it had:

1. The users get the email of the failed job.
2. The panel shows the state of the agent again.
3. After 15 minutes, the next report sends the job again. This job has no new audit entry and
   no new email.
4. If this job also fails, the panel waits two times as long before the next job. The longest
   time is one day.

## Features

A plan has a switch for each of these features. Each switch is on in a new plan, except
`ssh_shell`. Each item gives what occurs when the switch is off.

- **DNS hosting** (`dns`): the customer cannot make a DNS zone or change a zone. The panel
  still changes the records of the websites in the zones.

- **Email** (`email`): the customer cannot add a mail domain, a mailbox or an alias. The
  mailboxes that it has continue to operate.

- **Git deploys** (`git_deploys`): a website cannot connect a repository, start a deploy or
  change its previews. The webhook and the branch checks do not start a deploy.

- **Restore by owners** (`self_restore`): an owner cannot restore a website or a mailbox from
  a backup. Administrators and resellers can always restore.

- **SSH shell** (`ssh_shell`): nobody can turn on the SSH shell of a website. When a website
  gets a plan with the switch off, or the plan of the website loses the switch, the panel
  turns off the SSH shell of the website. When the plan of a reseller does not have the
  switch, the websites of its customers keep the setting, but the panel refuses their SSH
  sessions and closes the open sessions in 30 seconds. SFTP continues to operate. Such a
  website also keeps the setting when it gets a different plan with the switch, and when it
  moves to a different server. When SFTP of such a website goes on again, the panel turns off
  its SSH shell. A suspension of the customer turns off SFTP, but the websites keep the
  setting. Refer to [security.md](security.md#the-ssh-shell).

- **Staging copies** (`staging`): nobody can make a staging copy of a website.

- **Web terminal and commands** (`terminal`): nobody can open the web terminal or run a
  command in the container of a website.

- **Visitor statistics** (`visitor_stats`): nobody can turn on the visitor statistics of a
  website. Statistics that are on stay on, and a user can turn them off. Refer to
  [visitor-statistics.md](visitor-statistics.md).

- **WordPress** (`wordpress`): the panel does not install WordPress, and the WordPress tools
  of a website do not operate.

A switch of a website uses the plan of the website. A switch of a customer (`dns`, `email`)
uses the plan of the customer. For a customer of a reseller, the plan of each reseller above the
customer must also have the switch on: a reseller cannot give a feature that its own plan does
not have.

The switches apply to all users, also to administrators, because they are a part of the plan of
the website. To use a feature that the plan does not have, give the website or the customer a
different plan. The switch `self_restore` is different: it applies only to owners.

A plan also has these limits:

- **Log forwarders** (`log_forwarders`): the number of log forwarders of each website, from 0
  to 10. The default is 3. 0 turns off log forwarding. Refer to
  [log-forwarding.md](log-forwarding.md).

- **Emails each hour from a mail domain** (`mail_domain_sends_per_hour`): the emails that all
  the mailboxes of one mail domain of the customer can send together in one UTC hour, from 0
  to 1,000,000. Each recipient counts as one email. The default is 0, which is no limit. Refer
  to [architecture.md](architecture.md#sending-limits).

- **Emails each hour from a mailbox** (`mail_sends_per_hour`): the emails that each mailbox of
  the customer can send in one UTC hour, from 0 to 1,000,000. Each recipient counts as one
  email. The default is 0, which is no limit. Refer to
  [architecture.md](architecture.md#sending-limits).

For the two sending limits of the mail, the limit of a customer is the smallest limit above 0
of its plan and of the plans of the resellers above it.

A mail server can apply at most 100 different values of each of the two sending limits. When
the customers of a mail server have more different values, the mail server applies a smaller
value for some of them. The panel still shows the value of the plan. Refer to
[architecture.md](architecture.md#sending-limits).

To see the switches and the limits that a plan can set, use `GET /v1/plan-features` or
`cf plans features`. The customer sees the features of its plan on the **My account** page.

## Plans of a reseller

A reseller makes plans for the customers below it in **Plans**. A sub-reseller does the same
(refer to [resellers.md](resellers.md#plans-that-a-sub-reseller-makes)). The panel shows
"Your plan" below the name of each plan that the reseller made, and "From" and the name of its
provider below the name of each plan of its provider. A top-level reseller sees
"From your provider". A plan that a reseller below it made has "Made by" and the name of that
reseller. An administrator sees all plans. The panel shows "Made by" and the name of the
reseller below the name of a plan of a reseller.

A website owner does not see the name of a reseller above its own provider. For such a plan,
the API gives no `resellerId` and no `resellerName`.

Who can do what:

- A reseller makes a plan, and changes and deletes the plans that it made. It cannot change or
  delete a plan of its provider, also not its own plan.
- An administrator changes and deletes each plan, also a plan of a reseller.
- A website owner cannot make, change or delete a plan.
- A reseller can make, change and delete plans 60 times in one hour. A change of a plan sends
  the new limits to each website of the plan.

A plan of a reseller must fit in the plan of the reseller. The panel refuses a value that is
more than the plan of the reseller gives, with an error on the field. The rule applies to:

- Each count of a customer: websites, database servers, databases in each database server,
  mailboxes, mail storage, DNS zones and named networks.
- Each limit of a website: CPU, memory, disk space, disk I/O and processes.
- The disk operations (IOPS), the files and the bandwidth of each website. When the plan of the
  reseller has a limit, the plan must also have a limit: 0 (no limit) is more than a limit.
- The files of each website when the plan of the reseller has 0 files. Then the plan of the
  reseller has the limit from its disk space: one file for each 4 KiB, and not less than 65536.
  The plan can have 0 files, or a limit that is not more than that limit.
- Each limit of a database server: CPU, memory and disk space.
- The PHP extensions: only the extensions of the plan of the reseller.
- The features: a switch can be on only when the plan of the reseller has it on. A limit of a
  feature cannot be more than the limit of the plan of the reseller.
- The sending limits of the mail (`mail_sends_per_hour` and `mail_domain_sends_per_hour`).
  For these limits, 0 is no limit. When the plan of the reseller has a limit, the plan must
  also have a limit: 0 (no limit) is more than a limit.

The rule applies also when an administrator changes the plan. A request can omit a field. Then
the panel checks the value that the plan keeps, or the default value of a new plan.

The rule also applies in the other direction. The panel refuses a change of the plan of a
reseller when a plan that the reseller made does not fit in it any more. It also refuses to
give a reseller a different plan when a plan that the reseller made does not fit in it. Make
the plan that the reseller made smaller first. Then change the plan of the reseller. For a chain
of sub-resellers, refer to [resellers.md](resellers.md#plan-fit-down-the-chain).

A plan of a reseller has no server group. The new websites of the plan go to the server group of
the plan of the reseller (docs/server-groups.md). Thus a reseller cannot put websites on servers
that its own plan does not give it.

Who can get a plan of a reseller:

- Only the customers below that reseller, at all depths, and their websites and database
  servers. A sub-reseller can give the plan only when the plan is in its allowed plans.
- Not the reseller itself, and not a customer of a different reseller or of the provider. This
  rule applies also to an administrator.

The panel refuses to delete a plan that a customer, a website or a database server has, or that
is in the allowed plans of a reseller (`allowedPlanIds`). The message gives the number of the
users of the plan. Give them a different plan first.

The use of all the customers below a reseller counts against the plan of the reseller: the
websites, the database servers, the mailboxes, the mail storage, the DNS zones and the named
networks. Each reseller above a customer checks the total of its own plan, at all levels. The
panel does not add the CPU, the memory or the disk space of the websites. Refer to
[resellers.md](resellers.md#totals).

## New WordPress sites

A plan can install plugins and a theme from WordPress.org in each new WordPress site of the
plan. Refer to [wordpress.md](wordpress.md#defaults-of-a-plan).

## Add a switch or a limit

Refer to [development.md](development.md#plan-features).
