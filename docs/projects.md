# Projects

A project groups the websites and the database servers of one product of a customer, for
example an online shop with its API, its queue worker and its database servers. A project has
environments, for example `production`, `staging` and `preview`. The project and each
environment have shared environment variables. Each website of the project gets them in its
container.

> Not tested on a real server. Only one part of this feature needs a server: the new container
> of a website after a change of the variables. This is the job `SetRuntime`, which a change of
> the variables of one website also uses.

## Overview

- A project belongs to one customer. Only the websites and the database servers of that
  customer can be in it.
- A project has a name and an optional description. The name has 1 to 60 characters on one
  line, and is unique for the customer. The description has a maximum of 200 characters.
- A project has 1 to 20 environments. A new project has the environment `production` if you
  do not give other environments.
- The name of an environment has 1 to 40 lower-case letters, digits and hyphens. It starts
  with a letter, and ends with a letter or a digit. It is unique in the project.
- A website or a database server is in a maximum of one environment of one project.
- The project and each environment have shared variables. Only the websites get them. A
  database server in a project gets no variables. The project only shows the database server
  with the websites of its environment.
- A project does not change the private networks. A website connects to the members of its
  networks, as before. Refer to [private-networks.md](private-networks.md).
- A stack file makes or changes the websites, the database servers and the network of a
  project in one step. Refer to [stacks.md](stacks.md).

## The order of the variables

A website gets its environment variables in this order:

1. The shared variables of its project.
2. The shared variables of its environment.
3. The variables of the website.

A later value replaces an earlier value with the same name. For example:

| Name                | Project             | Environment `production` | Website | The website gets      |
| ------------------- | ------------------- | ------------------------ | ------- | --------------------- |
| `MAIL_FROM_ADDRESS` | `shop@example.com`  | `orders@example.com`     |         | `orders@example.com`  |
| `LOG_LEVEL`         | `warning`           |                          | `info`  | `info`                |
| `APP_ENV`           |                     | `production`             |         | `production`          |

Put the values that are the same for all environments in the project. Put the values that
are different for each environment in the environments. Put a value in the website only when
one website needs it. A staging copy gets the variables of its source website. Such a variable
replaces the value of the environment `staging`.

The shared variables have the rules of the variables of a website. Refer to
[architecture.md](architecture.md#environment-variables). The build commands of a deploy and
the install command also get the shared variables.

The panel never shows the values. The web panel, the API and the CLI show only the names. To
change a value, set it again.

A shared variable can also get its value from a secret manager, for example HashiCorp Vault.
Refer to [secret-managers.md](secret-managers.md).

## The limit of 50 variables

A website has a maximum of 50 environment variables. The agent refuses a website with more.
The 50 variables include the variables of the project, of the environment and of the website.
A variable of the website with the same name as a shared variable does not add to the total.

The panel refuses a change that gives a website more than 50 variables. This applies to a
change of the variables of a project, of an environment and of a website, and when you put a
website in an environment. The message gives the name of the website and its new total. Remove
some variables first.

## When the shared variables change

When you set or remove a shared variable, the panel examines each website of the project or
of the environment:

- A website whose variables change gets a new container with the new variables, with no stop.
  The job is `SetRuntime` with the title "Apply project variables". The agent does a health
  check of the new container, then sends the traffic to it. If the health check fails, the old
  container continues with the old values.
- A website whose variables do not change gets no job. For example, a website with its own
  value of a variable does not change when the project gets a new value of that variable.
  This also applies to a change of the variables of one website. For example, you remove a
  variable of the website that has the same value as a shared variable. The panel keeps the
  change, but the website gets no job.
- A website that the panel could not make has no container, so it gets no job. It gets the
  variables when the panel makes it again (**Try again**).

The panel adds the values to a job when it sends the job to the agent. Thus a job that waited
in the queue gets the current values.

The panel refuses a change in these conditions:

- A website whose variables change moves to a different server. Try again when the move is
  complete.
- The customer is suspended, and the variables of a website change. A website that the panel
  could not make does not count. Lift the suspension first. A change of the name or the
  description of a project is still possible.

## Staging copies and previews

A staging copy of a website in a project goes to the environment `staging` of the same
project. If the project has no environment `staging`, the copy goes to the environment of its
source website.

A preview of a pull request goes to the environment `preview` of the same project. If the
project has no environment `preview`, the preview goes to:

- the environment of its source website, when the setting **Give the environment variables and
  the build secrets of this website to the previews** is on;
- no project, when this setting is off.

A preview in the environment `preview` gets the shared variables of the project and of the
environment `preview`, also when the setting is off. The code of a pull request can read them.
Thus keep the live credentials in the environment `production`, not in the project.

The total of 50 variables includes the variables of the copy itself. A staging copy has the
variables of its source website. A preview has the variables of its source website only when
the setting is on. When the setting is off, a preview has the variables that you give to it.

- If a staging copy would have more than 50 variables in the environment `staging`, it goes to
  the environment of its source.
- A preview never goes to the environment of its source in place of the environment `preview`,
  because that environment can have the live credentials. If a preview would have more than 50
  variables in the environment `preview`, the panel refuses the change. Refer to
  [A preview follows its website](#a-preview-follows-its-website).

### A preview follows its website

The environment and the variables of a preview come from its website and from the setting.
The panel sets them again at these times:

- Before each deploy of the preview. When the panel could not make the preview, also before
  the panel makes it again.
- When you change the setting **Give the environment variables and the build secrets of this
  website to the previews**. When you turn off the setting, a preview loses the variables and
  the build secrets of the website. It also leaves the environment of the website.
- When the website goes to a different environment, or leaves its project. This includes the
  removal of the environment of the website.
- When the project gets or loses the environment `preview`. This includes a new environment
  `preview`, the removal of the environment `preview`, and a change of the name of an
  environment to `preview` or from `preview`.

Each preview whose variables change gets a new container with no stop. The job is `SetRuntime`
with the title "Apply environment variables". The panel refuses the change in these
conditions:

- A preview moves to a different server.
- The customer is suspended, and the variables of a preview change.
- A preview would have more than 50 variables. For example, you turn on the setting, and the
  variables of the project, of the environment `preview` and of the website are more than 50
  together. Remove some variables first.

A preview that the panel removes gets no new container. Its environment and its variables
change all the same, so a preview whose removal fails is in the correct environment. For
example, you turn off the previews and the setting in the same change, and the removal of a
preview fails. Then the new values of the environment of the website do not go to that
preview.

Before each deploy, the panel also checks the total of the variables of the preview. If the
preview would have more than 50 variables, the panel does not start the deploy, and the
preview shows the cause. For example, the setting is on, and you add a variable to the
website. Then the website has 50 variables or less, but its preview can have more than 50
variables in the environment `preview`. The panel also does not make a new preview with more
than 50 variables.

You cannot put a preview in a project yourself. The API gives 422. To move the previews, change
the project of the website of the pull request.

With the setting on, you cannot change the variables of a preview, because the panel copies
the variables of the website before each deploy. The API gives 422. Change the variables of the
website, the variables of the environment `preview` or the setting. With the setting off, you
can give variables to a preview, for example the address of a test database. A new commit
keeps them.

## Remove an environment or a project

When you remove an environment, its websites and its database servers stay. They are then in
no project, and keep their own variables. Each website that loses shared variables gets a new
container with no stop.

A project has a minimum of one environment. To remove the last environment, remove the project.

When you remove a project, the panel removes its environments and all its shared variables. The
websites and the database servers stay, in no project.

The previews of the websites follow them. Refer to
[A preview follows its website](#a-preview-follows-its-website).

The panel refuses the removal in these conditions:

- A website that loses variables moves to a different server.
- The customer is suspended, and the variables of a website change. A website that the panel
  could not make does not count.

## Who can use projects

- An administrator can use the projects of each customer. A reseller can use the projects of
  its own account and of its customers. A website owner can use the projects of its own
  account.
- The projects use the token scope `websites`. To read a project, a token needs
  `websites:read`. To change a project, a token needs `websites:write`. To put a database
  server in a project, a token needs `databases:write`.
- A team member with a list of websites cannot use projects. The API gives 403. In a project,
  a website of the list gets the shared variables, and the member can read them in its
  container. Ask a manager of the account to put the website in a project.

Each person with access to a website of a project can read the shared variables in its
container. For example, a person who can deploy code, change the files or run a command in the
website can print them. Put a secret in a project only when each person with access to each
website of the project can know it.

## Make a project in the web panel

1. Open **Projects**.
2. Select **New project**.
3. If you are an administrator or a reseller, select the customer in **Customer**.
4. In **Name**, type the name of the project.
5. Optional: in **Description**, type a description.
6. Optional: in **Environments**, type the names of the environments, one on each line. The
   default is `production`. For example, add `staging` and `preview`.
7. Select **Create project**.

To add an environment later, open the menu of the project and select **Add environment**.

### Set the shared variables

1. Open **Projects**.
2. Find the project.
3. Find the variables to change:
   - For all websites of the project, use **Variables of the project**.
   - For the websites of one environment, use **Variables of the environment** in that
     environment.
4. In **Name**, type the name of the variable.
5. In **Value**, type the value.
6. Select **Add variable**. For a variable that exists, select **Replace value**.

To remove a variable, select **Remove** next to its name.

Each website whose variables change gets a new container. The jobs show on the page **Jobs**.

### Put a website in a project

1. Open the website.
2. Open the tab **Settings**.
3. In the card **Project**, select the project and the environment in **Project and
   environment**.
4. Select **Save project**.

To take the website out of its project, select **No project**, then select **Save project**.
The card **Project** shows the names of the variables that the website gets from its project.

You can also add a website or a database server on the page **Projects**. In the environment,
select the website and select **Add website**, or select the database server and select **Add
database server**.

## With the CLI

```sh
cf projects list
cf projects create Shop --environments production,staging,preview --description "The online shop"
cf projects get Shop
cf projects set Shop --name "Online shop"
cf projects environment-add Shop qa
cf projects environment-rename Shop qa test
cf projects environment-delete Shop test
cf projects add Shop production shop.example.com
cf projects add-database-server Shop production shop-db
cf projects remove shop.example.com
cf projects remove-database-server shop-db
cf projects delete Shop
```

The command `cf env` changes the shared variables with `--project`. Put the options before the
name of the variable. As for a website, the value comes from `CF_VALUE` or from the standard
input, not from an argument:

```sh
cf env list --project Shop
cf env set --project Shop SENTRY_DSN
cf env set --project Shop --environment staging APP_ENV
cf env unset --project Shop --environment staging APP_ENV
```

`cf env list WEBSITE` shows the names of all variables of a website. A name that the website
gets from its project shows the project and the environment.

## With the API

| Route | Function |
| --- | --- |
| `GET /v1/projects` | List the projects. |
| `POST /v1/projects` | Make a project. |
| `GET`, `PATCH`, `DELETE /v1/projects/{id}` | Read, change or remove a project. |
| `PATCH /v1/projects/{id}/environment` | Set or remove the shared variables of a project. |
| `POST /v1/projects/{id}/environments` | Add an environment. |
| `PATCH`, `DELETE /v1/project-environments/{id}` | Rename or remove an environment. |
| `PATCH /v1/project-environments/{id}/environment` | Set or remove the shared variables of an environment. |
| `PUT /v1/websites/{websiteId}/project` | Put a website in an environment, or take it out. |
| `PUT /v1/database-servers/{id}/project` | Put a database server in an environment, or take it out. |

A value of `null` removes a variable. The answer of a website has `project`: the project, the
environment and the names of the variables that the website gets from them. Refer to
[openapi.yaml](../openapi/openapi.yaml).

A change that starts new containers gives the status 202 and the jobs. This applies to a
change of the shared variables, and to the removal of an environment or a project. With no job,
the status is 200. When a website goes to a different environment, `job` is the job of the
website. The jobs of its previews show on the page **Jobs**. When you add an environment or
change its name, the answer is the project. The jobs of the previews show on the page **Jobs**.

## Account exports

A different panel has no projects. Thus an account export puts the shared variables in the
variables of each website: `environment` of each website in `account.json` has all the
variables of its container. The export has no projects and no environments. Refer to
[account-export.md](account-export.md).

## Security

The panel keeps the shared variables encrypted, as the variables of a website. They are not
in the API and not in a job in the database. Refer to
[security.md](security.md#secrets-in-the-database).

The panel records each change in the audit log: the project, the environment and the names of
the variables. It does not record the values.
