# Resellers and sub-resellers

This guide tells administrators and resellers how the tree of resellers operates.

A reseller is a customer that gives service to its own customers. A customer of a reseller can
also be a reseller. This customer is a sub-reseller. The panel has no limit on the number of
levels.

## Terms

| Term                | Meaning                                                                                              |
| ------------------- | ---------------------------------------------------------------------------------------------------- |
| Tree of a reseller  | The reseller, its customers, the customers of its customers, and so on, at all depths.               |
| Direct reseller     | The reseller directly above a customer. The API gives it in `resellerId` and `resellerName`.          |
| Reseller further up | A reseller above the direct reseller of a customer.                                                  |
| Provider            | The direct reseller of a customer. A customer with no reseller gets its service from the panel.      |
| Top-level reseller  | A reseller with no reseller above it. Its provider is the panel.                                     |

The provider gives the plan of a customer. A reseller further up can see and operate a customer
in its tree. It cannot change what the provider gives. Refer to [Rights](#rights).

The sample data of the demonstration mode has two levels of resellers:

```text
Panel (administrators)
├── Acme Ltd (website owner)
├── Lawson & Co (website owner)
└── Northwind Agency (reseller, plan Agency)
    ├── Corner Bakery (website owner)
    ├── Harbour Books (website owner)
    └── Fjord Web Studio (reseller, plan Northwind Small)
        └── Birch Florist (website owner, plan Fjord Mini)
```

Northwind Agency made the plan Northwind Small. Fjord Web Studio made the plan Fjord Mini. To see
the tree as a sub-reseller, sign in as `freya@fjordweb.example.net`. To see it as a customer of a
sub-reseller, sign in as `bo@birchflorist.example.org`. The password is `password`. Refer to
[development.md](development.md#web-panel).

## Add a sub-reseller

A reseller adds customers directly below itself. Each new customer can be a website owner or a
reseller.

An administrator adds only customers of the panel. An administrator cannot add a customer below a
reseller. To do this, start a support session as a user of the reseller (refer to
[security.md](security.md#support-sessions)).

The user needs the scope `customers:write`. The team roles Manager and Support have it. To also
make the first user of the new customer, the user needs the scope `users:write`.

### With the web panel

1. Go to **Customers**.
2. Select **Add customer**.
3. Type the name and the email of the new reseller.
4. In **Role**, select **Reseller**.
5. In **Plan**, select the plan of the new reseller. The list shows only the plans that you can
   give. Refer to [Plans](#plans).
6. To make the first user, keep **Make a user who can sign in** selected.
7. Select **Add customer**.
8. Give the temporary password to the user in a safe way. The panel shows it only one time.

The new reseller can now add its own customers. It can give them its own plan and the plans that
it makes. To let it give more plans, set its allowed plans:

1. Go to **Customers**.
2. Open the menu of the row of the reseller.
3. Select **Allowed plans…**.
4. Select each plan that the reseller can give to its customers.
5. Select **Save**.

The dialog does not show the plan of the reseller, or the plans that the reseller made. The
reseller can always give these plans. Only an administrator and the direct reseller see
**Allowed plans…**.

### With the CLI

```sh
# Add a reseller below your own account, with its first user.
cf customers create --name "Fjord Web Studio" --email studio@fjordweb.example.net \
  --plan PLAN_ID --role reseller --with-user
# Let the reseller give two more plans.
cf customers set CUSTOMER_ID --allowed-plans PLAN_ID,PLAN_ID
# Remove all the allowed plans.
cf customers set CUSTOMER_ID --allowed-plans ""
# Show each customer with its role and its direct reseller (the column resellerName).
cf customers list
```

`--allowed-plans` replaces the full list. Give all the plans in one command.

### With the API

- `POST /v1/customers` with `role` set to `reseller`, a `planId` and, optionally,
  `createUser: true`.
- `PATCH /v1/customers/{id}` with `allowedPlanIds`, a list of plan IDs. The list replaces the
  current list. An empty list removes all the allowed plans.
- `GET /v1/customers` gives `resellerId` and `resellerName` for each customer. They name the
  direct reseller.

Refer to `openapi/openapi.yaml`.

## Rights

The table shows who can do each action on a customer C. "C itself" is a user of C.

| Action on the customer C                                                           | Administrator | Direct reseller of C              | Reseller further up | C itself                           |
| ---------------------------------------------------------------------------------- | ------------- | --------------------------------- | ------------------- | ---------------------------------- |
| See C, its websites, its users and its plan                                        | Yes           | Yes                               | Yes                 | Yes                                |
| Add a customer directly below C (C is a reseller)                                  | No            | No                                | No                  | Yes                                |
| Change the name of C                                                               | Yes           | Yes                               | Yes                 | No                                 |
| Change the plan of C                                                               | Yes           | Yes                               | No                  | No                                 |
| Set the allowed plans of C (C is a reseller)                                       | Yes           | Yes, only plans that it can give  | No                  | No                                 |
| Suspend C, or lift the suspension                                                  | Yes           | Yes                               | No                  | No                                 |
| Change the brand of C (C is a reseller)                                            | Yes           | No                                | No                  | Yes                                |
| Select the plan of a website or of a database server of C                          | Yes           | Yes, only plans that it can give  | No                  | No                                 |
| Make, change and delete the websites, database servers, mail and DNS zones of C    | Yes           | Yes                               | Yes                 | Yes                                |
| Make, reset and delete the users of C on **Customers > Users**                     | Yes           | Yes                               | No                  | No. A manager uses **Team**.       |
| Sign in as a user of C (support session)                                           | Yes           | Yes                               | Yes                 | No                                 |
| Transfer a website of C to a different customer                                    | Yes           | Yes                               | Yes                 | Only a reseller, in its own tree   |
| Export the account of C                                                            | Yes           | Yes                               | Yes                 | Yes                                |
| Change or delete a plan that C made                                                | Yes           | No                                | No                  | Yes                                |
| Delete C, change the role of C, or move C to a different reseller                  | No            | No                                | No                  | No                                 |

Obey these rules:

- The panel answers 404 for a customer outside the tree of the user. The list of customers of a
  reseller does not show its provider, the other customers of its provider or a different branch.
- A reseller cannot change its own name, plan, allowed plans or suspension.
- A reseller further up cannot suspend a customer of a reseller below it. It suspends the reseller
  between them. Thus a reseller below cannot lift a suspension that a reseller above set.
- Only an administrator can lift a suspension that an administrator set.
- The plans that a reseller can give are in [Plans](#plans). The plan of the customer, and the
  plan of each reseller above it, must also have the features that a request needs. Refer to
  [plans.md](plans.md#features).
- The API checks the scopes of the team role on each request. A reseller needs
  `customers:write` to add customers, and to change plans, allowed plans and suspensions. It needs
  `users:write` to change users and to start a support session. To make, change or delete its own
  plans, it needs `customers:write` and `platform:write`. Refer to
  [security.md](security.md#team-roles).

The web panel shows only the actions that the user can do. On **Customers**, a reseller sees all
the customers of its tree. Below the email of each customer that is not directly below it, the
page shows "customer of" and the name of the direct reseller. **Change plan…**,
**Allowed plans…** and **Suspend…** are only in the rows of the customers directly below it. On
the **Settings** tab of a website, a reseller further up sees "Only an administrator or" and the
name of the provider of the customer, in the place of the plan list.

### Suspension

A suspension of a reseller stops the websites of its whole tree. The users of the tree cannot
sign in, and the panel deletes their API tokens. When the suspension ends, the panel starts only
the websites that the suspension stopped. A customer below stays stopped while it, or a
different reseller between them, is still suspended.

The users of each customer that the suspension stops get the email `account.suspended`. Refer
to [email-notifications.md](email-notifications.md).

## Plans

### The plans that a reseller can give

A reseller can give these plans to the customers directly below it, and to their websites and
database servers:

- Its own plan.
- Its allowed plans (`allowedPlanIds`). Its provider sets them: an administrator, or the direct
  reseller.
- The plans that it made.

A reseller can allow only the plans that it can give itself. Else the panel refuses the plan with
the message "Select a plan that you can give to your customers." An administrator can allow each
plan of the panel for a reseller of the provider. For a sub-reseller, an administrator can allow
only the plans that the reseller above can give. Else the panel refuses the plan, and the message
tells the administrator to allow the plan for the reseller above first.

The allowed plans follow the chain. For a sub-reseller, an allowed plan counts only while each
reseller above it can still give that plan. For example, an administrator removes Starter from
the allowed plans of Northwind Agency. Then Fjord Web Studio cannot give Starter any more, also
when Starter is still in its list. The panel keeps the list. When Northwind Agency can give
Starter again, Fjord Web Studio can give it again. A customer that has the plan keeps it.

The field `allowedPlanIds` of a reseller in the API gives the result: the own plan of the
reseller, and each plan of its list that the resellers above can still give.

A reseller sees more plans than it can give. On **Plans**, it also sees the plans of all the
customers of its tree, and the plans that the resellers below it made. Below the name of a plan,
the page shows one of these texts:

- "Your plan": the reseller made the plan.
- "Made by" and the name of a reseller below: that reseller made the plan.
- "From" and the name of the provider: the plan comes from the provider. A top-level reseller
  sees "From your provider".

### Plans that a sub-reseller makes

A sub-reseller makes plans for its customers on **Plans**, as each reseller does. Refer to
[plans.md](plans.md#plans-of-a-reseller).

- Only the customers below the maker can have a plan that it made, at all depths. A reseller
  below the maker can give the plan only when the plan is in its allowed plans.
- Only the maker and an administrator can change or delete the plan. A different reseller gets a
  message that names the maker, for example "Northwind Agency made this plan." For a plan of the
  panel, or a plan of a reseller above the provider, the message is "Northwind Agency gives you
  this plan." It names the provider, so the reseller does not learn the resellers above its
  provider. A top-level reseller gets "Your provider made this plan."

### Plan fit down the chain

A plan that a reseller makes must fit in the own plan of the reseller. The fields are in
[plans.md](plans.md#plans-of-a-reseller). They include the CPU, the memory and the disk space of
each website.

The own plan of a sub-reseller comes from its provider. When the provider made that plan, it
fits in the plan of the provider. Thus each plan that a reseller made fits in each plan above
it that a reseller made. In the sample data, Fjord Mini fits in Northwind Small. Northwind Small
fits in Agency, the plan of Northwind Agency.

The panel checks each link of the chain when it changes:

- A reseller makes or changes a plan. The plan must fit in the plan of the reseller.
- A reseller or an administrator changes a plan that resellers have. Each plan that those
  resellers made must still fit in it.
- A provider gives a reseller a different plan. Each plan that the reseller made must fit in the
  new plan.

If a plan does not fit, the panel refuses the change with a message like this one: "The Fjord
Mini plan of Fjord Web Studio does not fit in the Northwind Small plan. Fjord Web Studio or an
administrator must change the Fjord Mini plan first." To make the plans of a chain smaller,
start at the bottom of the chain.

The check applies only to the plans that resellers make. A plan of the panel in the allowed
plans keeps the values that the administrator set for it.

## Totals

The plan of a reseller sets the totals of its whole tree. These items count:

- The websites. A staging copy and a preview of a pull request are also websites.
- The websites with an app.
- The database servers.
- The mailboxes.
- The mail storage: the total of the sizes that the mailboxes get.
- The DNS zones.
- The named networks. The network `default` does not count.
- The S3 buckets.

The items of the reseller itself and of each customer of its tree, at all depths, count against
the plan of the reseller. Each reseller above a customer checks its own total. Thus a new website
of Birch Florist must fit in the Fjord Mini plan of Birch Florist, in the total of Fjord Web
Studio and in the total of Northwind Agency.

The panel does not add the CPU, the memory or the disk space of the websites. These values are
limits of each website. Each plan below must fit them (refer to
[Plan fit down the chain](#plan-fit-down-the-chain)).

The totals show in these places:

- **My account** of a reseller. The numbers of websites, database servers, DNS zones, named
  networks, mailboxes and mail storage are the totals of its tree. The databases, the disk space
  and the traffic are only of the websites of its own account. The page shows the mailboxes and
  the mail storage only when the plan has mailboxes.
- **Customers**. In the row of a reseller, the columns **Websites** and **Database servers**
  show the totals of its tree.
- `GET /v1/account`, in `usage`. The fields `websites`, `databaseServers`, `dnsZones`,
  `networks`, `mailboxes` and `mailStorageBytes` are totals. The fields `databases`,
  `diskBytes` and `bandwidthBytes` are only of the websites of the account. The field
  `customers` is the number of customers in the tree of the reseller.

A provider cannot give a customer a plan with less space than the customer uses. For a reseller,
its whole tree counts. The message gives the plan and the use, for example "The Northwind Small
plan allows 5 DNS zones. Fjord Web Studio has 6."

### Messages about a total

A message names a reseller only when the user knows it. An administrator knows all resellers. A
different user knows its own account, the customers of its tree and its provider. Thus a customer
does not learn the resellers above its provider.

For example, the plan Agency of Northwind Agency allows 50 websites, and the tree of Northwind
Agency has 50 websites. A user makes a website for Birch Florist and gets this message:

| User                         | Message                                                                 |
| ---------------------------- | ----------------------------------------------------------------------- |
| Administrator                | The plan of Northwind Agency allows 50 websites in total.               |
| A user of Northwind Agency   | The Agency plan allows 50 websites in total, for you and your customers. |
| A user of Fjord Web Studio   | The plan of Northwind Agency allows 50 websites in total.               |
| A user of Birch Florist      | Fjord Web Studio has no space for more websites.                        |

A message about the mail storage also gives the free space. The messages about a plan feature
use the same rule, for example "Fjord Web Studio cannot give staging copies now."

## Brand and host names

Each reseller has its own brand, also a sub-reseller. The reseller sets it on the **Brand** page.
Only the reseller itself or an administrator can change the brand. A reseller above cannot change
the brand of a sub-reseller.

These users see these brands in the web panel:

- A reseller sees its own brand.
- A website owner below a reseller sees the brand of its direct reseller.
- A customer of the panel sees the default brand.

Thus the users of Fjord Web Studio and of Birch Florist see the brand of Fjord Web Studio. They do
not see the brand of Northwind Agency.

A field that a sub-reseller did not set does not come from the reseller above it:

- The name and the support email come from the sub-reseller itself.
- The colour, the logo, the theme and the language are the built-in values.
- The panel domain is the domain of the panel.
- The name servers have the host names of the panel.
- The mail host has no value until the sub-reseller sets one.
- The texts of the pages of the websites (**Brand > Website pages**) are the built-in texts.

Thus the links in the pages of the websites and in the emails go to the domain of the panel
until the sub-reseller sets its own panel domain. If the customers of a sub-reseller must not see
the host names of the panel, set a panel domain, name servers and a mail host for the
sub-reseller. The rules for each host name are in
[architecture.md](architecture.md#white-label).

A change of a brand applies only to the reseller and to its direct customers that are not
resellers. For example, new name servers of Northwind Agency change the zones of Northwind
Agency, Corner Bakery and Harbour Books. They do not change the zones of Fjord Web Studio or of
Birch Florist.

### Emails

- The users of a customer of a sub-reseller get emails with the brand of the sub-reseller. The
  emails go through the SMTP server of the sub-reseller. If the sub-reseller has no SMTP server,
  they go through the SMTP server of the panel, not through the server of the reseller above.
- A template that the sub-reseller did not change is the template of the panel. It is not the
  template of the reseller above.
- The users of the sub-reseller itself are users of a customer of the reseller above. Thus they
  get emails with the brand, the SMTP server and the templates of the reseller above. The links
  in these emails go to the panel domain of the reseller above.
- An email about a customer goes to the users of the customer and of its direct reseller. The
  resellers further up do not get it.

Refer to [email-notifications.md](email-notifications.md#smtp-server-and-templates-of-a-reseller).

## Transfer

An administrator or a reseller can transfer a website to a different customer. A website owner
cannot. A reseller can transfer a website between two customers below it, at all depths. Its
own account is not below it. Thus a reseller cannot transfer a website to or from its own
account. The full procedure is in
[installation.md](installation.md#transfer-a-website-to-a-different-customer).

The plan of the website after the transfer:

- An administrator can select each plan that the new customer can have.
- The direct reseller of the new customer can select a plan that it can give.
- A different reseller can select only the plan of the new customer. If it selects a different
  plan, the panel refuses the transfer. The message tells it to leave out the plan.
- Each user can leave out the plan. Then the website keeps its plan when the new customer can
  have it. After a transfer by a reseller further up, the website keeps its plan only when it is
  the plan of the new customer or a plan that the direct reseller of the new customer can give.
  Else the website gets the plan of the new customer.

The account of a sub-reseller is below the resellers above it. Thus a reseller further up can
transfer a website to or from that account. The provider of the sub-reseller is the direct
reseller of that account. The same rules apply.

The staging copies, the previews and the database servers that go with the website use the same
rule as the website. Each one keeps its plan when the new customer can have that plan. After a
transfer by a reseller further up, each one keeps its plan only when it is the plan of the new
customer or a plan that the direct reseller of the new customer can give. Else it gets the plan
of the website.

The audit log of each of the two customers gets the entry "Transferred website". The entry names
the other customer only when the users of the log know it: the other customer is below the
customer of the log, or is its direct reseller. Else the entry says "a different account". Thus a
transfer between two branches of a tree does not tell the name of a customer in the other branch.

The plan of the new customer and the plan of each reseller above it must have the space and the
features for the website. Refer to [Totals](#totals).

## Deletion

- The panel cannot delete a customer. The API has no route for it. To stop a customer, its
  provider suspends it. Refer to [Suspension](#suspension).
- The role of a customer does not change. The API ignores `role` in
  `PATCH /v1/customers/{id}`. A reseller stays a reseller, also with no customers.
- A customer stays below its direct reseller. The API has no field to move a customer to a
  different reseller.
- The panel refuses a loop. A customer cannot be below itself, and only a reseller can have
  customers. The reads of the tree stop at a loop in bad data.
- On **Customers > Users**, only an administrator and the direct reseller can delete a user of a
  customer. A manager of the customer removes the members of its own team on **Team**. An
  account with more members keeps at least one manager.
- Only the maker and an administrator can delete a plan of a reseller. The panel refuses to
  delete a plan that a customer, a website or a database server has. It also refuses to delete a
  plan that is in the list of allowed plans of a reseller. The message gives the number of each
  kind of user, for example "1 reseller can give it". Give them a different plan first.

The list of allowed plans of a sub-reseller can keep a plan that the reseller above cannot give
any more. That plan also stops the deletion. To remove it, the direct reseller or an
administrator saves the allowed plans of the sub-reseller again. The dialog and
`--allowed-plans` send only the plans that you select.

## Not done yet

- An administrator cannot add a customer below a reseller. A user of the reseller must add it.
- Nobody can move a customer to a different reseller.
- Nobody can delete a customer.
