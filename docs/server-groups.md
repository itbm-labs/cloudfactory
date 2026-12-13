# Server groups and the placement of new websites

The panel selects the server of each new website. This guide tells administrators how to
control that selection with three settings:

- **Server groups.** A group is a set of servers, for example the servers in one region. A plan
  with a group puts its new websites only on the servers of that group.
- **Placement policies.** A policy is the rule that selects one server from the candidates. Each
  group has a policy. The plans with no group use the default policy of the panel.
- **Accept new websites.** This switch is on each server. When it is off, the panel puts no new
  website on the server. The current websites stay on the server.

Only an administrator can change these settings. Customers and resellers do not see the server
groups.

## How the panel selects the server

When a customer or a reseller makes a website, the panel does these steps:

1. It finds the candidates. A candidate is a server with the web role, in the state healthy or
   degraded, with **Accept new websites** on.
2. It applies the server group of the plan of the website:
   - A plan with a group uses only the servers of the group.
   - A plan with no group uses the servers in no group and the servers of each group that is
     not reserved.
3. It puts the candidates in tiers. A server that the panel can connect to comes first, because
   the jobs of a different server fail. Then a healthy server comes before a degraded server.
4. In each tier, it puts the servers in the order of the policy. The policy is the policy of the
   group of the plan, or the default policy for a plan with no group.
5. It selects the first server that can run the image of the website. The image of a pack goes
   only to a server whose agent loaded the pack. For a website with an app, it first tries the
   servers whose agent can install apps and has the version of the app pack that the panel has.
   If no server can run the image, the panel selects the first server, and then refuses the
   website with the cause.

A plan with a group never gets a server outside its group. If no server of the group is a
candidate, the panel refuses the new website. An administrator sees this message: "No server in
the server group NAME of the plan PLAN can get a new website now." A customer or a reseller sees
this message: "No server can get a new website of the plan PLAN now." The message does not show
the name of the group. To correct the problem, add a server to the group, or turn on **Accept
new websites** for a server of the group.

An administrator can select the server of a new website. On the page **New website**, the
default server is **Automatic**. With this value, the panel does the steps above. The
administrator can also select each server with the web role. The list shows the group of each
server, and "No new websites" for a server with the switch off. The administrator can select a
server outside the group of the plan. The administrator can also select a server that does not
accept new websites. The panel then does not do the steps above.

## Placement policies

| Policy          | Label in the panel | The server that gets the new website                                                                 |
| --------------- | ------------------ | ---------------------------------------------------------------------------------------------------- |
| fewest-websites | Fewest websites    | The server with the fewest websites. This is the default.                                            |
| least-load      | Least load         | The server with the lowest load in the last 30 minutes.                                              |
| random          | Random             | A random server.                                                                                     |

The load of a server is the higher of two values: the average CPU use and the average memory
use. The two values are for the last 30 minutes, in percent of the server. The panel calculates
the load from the usage history of the server, in buckets of 5 minutes. The panel rounds the
load to a whole percent. If two servers have the same load, the server with fewer websites comes
first. A server with no usage samples in the last 30 minutes comes after the servers with a load.
The servers with no samples are in the order of the number of websites. A new server has no
samples for its first minutes.

All policies keep the tiers. For example, with the policy **Random**, a random healthy server
gets the new website before each degraded server.

## Make a server group

1. Go to **Server groups**.
2. Select **New group**.
3. Type a name, for example `Europe`. Each group must have a different name. The panel does not
   compare the case of the letters: `Europe` and `europe` are the same name.
4. Optionally, type a description. Only the administrators see it.
5. Select the policy under **Placement of new websites**.
6. To keep the servers of the group for the plans of the group, select **Reserved**.
7. Select **Save group**.

To change a group, select **Edit** in the row of the group.

## Reserved groups

Each plan with no group can use the servers of a group that is not reserved. Only the plans with
a reserved group can use the servers of a reserved group.

Use a reserved group for servers that you keep for some customers, for example servers with more
memory for a premium plan. Use a group that is not reserved to send the websites of some plans
to some servers. The other plans can then also use these servers.

The rule of reserved groups also applies to the first mail domain of a customer. The panel
selects a server with email in this order:

1. A server of the group of the plan.
2. A server in no group, or a server of a group that is not reserved.

The panel does not select a server of a reserved group for a plan with a different group or
with no group. Thus a plan with a group can use a mail server that is in no group.

## Put a server in a group

Do these steps for a server that joined the panel:

1. Go to **Servers**.
2. Select the server.
3. In the card **New websites**, select the group under **Server group**.

The change applies to the next new website. The current websites of the server stay on the
server.

To give a group to a new server before it joins, do these steps:

1. Go to **Servers**.
2. Select **Add server**.
3. Select the group under **Server group**.
4. Optionally, type the location of the server, for example `Frankfurt`.
5. Copy the join command.
6. Run the command on the new server as root.

The panel makes a new join command when you change the group or the location. The new server
gets the group and the location of its token.

A server that the panel creates at a cloud provider can also get a group. Select the group in
the dialog **Create a server at a provider**. The new server gets the name of the location at
the provider as its location, for example `Nuremberg`. Refer to
[installation.md](installation.md#create-a-server-at-a-provider).

## Give a plan a group

1. Go to **Plans**.
2. Select **Edit** in the row of the plan.
3. Select the group under **Server group**.
4. Select **Save plan**.

The new websites of the plan go only to the servers of the group. The current websites of the
plan stay on their servers. A plan that a reseller made has no group: its new websites go to the
group of the plan of the reseller. To move a website to a different server, use the action **Move to a
different server** of the website.

## Stop new websites on a server

Turn off **Accept new websites** before you do maintenance on a server, or when a server is
almost full. Do these steps:

1. Go to **Servers**.
2. Select the server.
3. In the card **New websites**, turn off **Accept new websites**.

The list on the page **Servers** shows "No new websites" for the server. When the switch is off,
the panel does not select the server for these items:

- A new website.
- A new database server. The panel usually selects the server with the most websites of the
  customer. It now selects the server with the most websites of the customer that accepts new
  websites.
- The first mail domain of a customer. The next mail domains of the customer go to the server of
  the first mail domain, as before.
- A new database server for WordPress. An owner or a reseller can install WordPress on a website
  of the server. The panel then uses a MariaDB database server of the customer on the server. If
  no such database server has space, the panel refuses the install. An administrator can install
  WordPress. The panel then makes a database server on the server.
- A new plugin container, when the panel has no panel server. The container then goes to a
  server with the web role that is not in a reserved group. When the panel has a panel server,
  the container goes to the panel server, as before.
- A clone of a website. The clone must be on the server of its source, so the panel refuses
  the clone. An administrator can still clone the website. Refer to [clones.md](clones.md).

The switch does not stop the current websites, their deploys, their staging copies or their
previews. An administrator can still select the server. This applies to a new website, a
database server, a mail domain, a plugin container, an import and a move. An owner or a reseller
cannot select a server with the switch off for a new database server.

## Remove a server group

The panel removes only a group with no servers and no plans. Do these steps:

1. Move each server of the group to a different group, or select **No group** for the server.
2. Select a different group, or **No group**, for each plan of the group.
3. Go to **Server groups**.
4. Select **Remove** in the row of the group.
5. Select **Remove group**.

The panel also stops each join command of the group that no server used. A server that joined
with such a command would get no group. To add a server after you remove the group, make a new
join command.

The panel does not remove a group while a server that the panel creates at a provider waits to
join the group. Wait until the server joins, or remove it on the page **Servers**, first.

## Change the default policy

The default policy applies to the plans with no group. Do these steps:

1. Go to **Server groups**.
2. Under **Policy for the plans with no group**, select the policy.

The panel saves the change immediately. The card also shows the servers with the web role that
are in no group.

## The command line and the API

The command line tool `cf` has these commands:

```sh
cf server-groups list
cf server-groups create Europe --placement least-load --reserved
cf server-groups set Europe --name "Europe West" --reserved=false
cf server-groups delete "Europe West"
cf server-groups placement random
cf servers set web-1 --group Europe
cf servers set web-1 --no-group
cf servers set web-1 --accept-websites=false
cf servers join-token --group Europe --location Frankfurt
cf servers create web-4 --account "Hetzner production" --location nbg1 --type cx32 --image debian-13 --group Europe
```

A command accepts the name or the ID of a group. `cf server-groups placement` with no policy
shows the default policy.

The API has these routes. Refer to `openapi/openapi.yaml`.

- `GET /v1/server-groups` and `POST /v1/server-groups`
- `PATCH /v1/server-groups/{id}` and `DELETE /v1/server-groups/{id}`
- `GET /v1/server-groups/placement` and `PUT /v1/server-groups/placement`
- `PATCH /v1/servers/{id}` with `serverGroupId` and `acceptsWebsites`
- `POST /v1/servers/join-tokens` with `serverGroupId` and `location`
- `POST /v1/provider-servers` with `serverGroupId`
- `PATCH /v1/plans/{id}` with `serverGroupId`

An API token needs the scope `servers` for the server group routes.

## Not tested on a real server

The tests of the policy **Least load** use usage samples that the tests make. The policy is not
tested with the load numbers of real agents.
