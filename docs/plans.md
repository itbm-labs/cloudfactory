# Plans

A plan sets the limits and the features of the customers that have it. An administrator makes
the plans of the provider in **Plans**. A reseller gives its customers the plans that the
administrator allows, and the plans that it makes (refer to
[Plans of a reseller](#plans-of-a-reseller)).

Each customer has a plan. Each website and each database server also has a plan. A new
website gets the plan of its customer. An administrator or the reseller of the customer can
give a website a different plan.

## Counts of a customer

A plan sets the largest number of these items of a customer:

- Websites. A staging copy and a preview of a pull request are also websites.
- Database servers.
- Mailboxes, and the total size of the mailboxes.
- DNS zones.
- Named networks, in addition to the network "default".

The use of the customers below a reseller also counts against the plan of the reseller, at all
levels (refer to [Plans of a reseller](#plans-of-a-reseller)).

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
- Bandwidth: the traffic of each calendar month. 0 is no limit. The panel shows the traffic and
  sends an alert near the limit. It does not stop the website.

An administrator can give one website its own limits on the **Settings** tab of the website.
When the plan changes, a website with its own limits keeps them.

The agent applies the disk I/O and the IOPS limits only when it knows the disk of the websites.
It applies the file limit with the user quota of the website user. A website with a disk image
in place of a user quota has its own file system, and the file limit does not apply. Refer to
[architecture.md](architecture.md#disk-limit-of-a-website).

## Features

A plan has a switch for each of these features. Each switch is on in a new plan. Each item
gives what occurs when the switch is off.

- **DNS hosting** (`dns`): the customer cannot make a DNS zone or change a zone. The panel
  still changes the records of the websites in the zones.

- **Email** (`email`): the customer cannot add a mail domain, a mailbox or an alias. The
  mailboxes that it has continue to operate.

- **Git deploys** (`git_deploys`): a website cannot connect a repository, start a deploy or
  change its previews. The webhook and the branch checks do not start a deploy.

- **Restore by owners** (`self_restore`): an owner cannot restore a website or a mailbox from
  a backup. Administrators and resellers can always restore.

- **Staging copies** (`staging`): nobody can make a staging copy of a website.

- **Web terminal and commands** (`terminal`): nobody can open the web terminal or run a
  command in the container of a website.

- **WordPress** (`wordpress`): the panel does not install WordPress, and the WordPress tools
  of a website do not operate.

A switch of a website uses the plan of the website. A switch of a customer (`dns`, `email`)
uses the plan of the customer. For a customer of a reseller, the plan of each reseller above the
customer must also have the switch on: a reseller cannot give a feature that its own plan does
not have.

The switches apply to all users, also to administrators, because they are a part of the plan of
the website. To use a feature that the plan does not have, give the website or the customer a
different plan. The switch `self_restore` is different: it applies only to owners.

To see the switches and the limits that a plan can set, use `GET /v1/plan-features` or
`cf plans features`. The customer sees the features of its plan on the **My account** page.

## Plans of a reseller

A reseller makes plans for the customers below it in **Plans**. The panel shows "Your plan"
below the name of each plan that the reseller made, and "From your provider" below the name of
each plan of its provider. A plan that a reseller below it made has "Made by" and the name of
that reseller. An administrator sees all plans. The panel shows "Made by" and the name of the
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

The rule applies also when an administrator changes the plan. A request can omit a field. Then
the panel checks the value that the plan keeps, or the default value of a new plan.

The rule also applies in the other direction. The panel refuses a change of the plan of a
reseller when a plan that the reseller made does not fit in it any more. It also refuses to
give a reseller a different plan when a plan that the reseller made does not fit in it. Make
the plan that the reseller made smaller first. Then change the plan of the reseller.

A plan of a reseller has no server group. The new websites of the plan go to the server group of
the plan of the reseller (docs/server-groups.md). Thus a reseller cannot put websites on servers
that its own plan does not give it.

Who can get a plan of a reseller:

- Only the customers below that reseller, and their websites and database servers.
- Not the reseller itself, and not a customer of a different reseller or of the provider. This
  rule applies also to an administrator.

The panel refuses to delete a plan that a customer, a website or a database server has, or that
an administrator lets a reseller give (`allowedPlanIds`). The message gives the number of the
users of the plan. Give them a different plan first.

The use of all the customers below a reseller counts against the plan of the reseller: the
websites, the database servers, the mailboxes, the mail storage, the DNS zones and the named
networks. Each reseller above a customer checks the total of its own plan, at all levels. The
panel does not add the CPU, the memory or the disk space of the websites.

## Add a switch or a limit

Refer to [development.md](development.md#plan-features).
