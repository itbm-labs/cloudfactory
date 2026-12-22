# Stacks: multi-service apps in one step

A stack file makes or changes the websites, the database servers and the network of one
project in one step. For example, a shop has a public website, a private API, a queue worker, a
MariaDB server and a Valkey server. One file makes all of them. It puts them in one network and
in one environment of the project. Refer to [projects.md](projects.md) for the projects.

> Not tested on a real server: the start order of the containers. The panel sends the jobs of
> the database servers first, but it does not wait for them. Configure your apps to connect
> again when a database server is not ready.

## Overview

- A stack belongs to one project of one customer. A project has a maximum of one stack.
- The file is JSON. The panel and the CLI do not read YAML. To use a YAML file, convert it
  first, for example with `yq -o=json stack.yaml > stack.json`.
- The JSON Schema of the file is [schema/stack.schema.json](../schema/stack.schema.json). Use
  it in your editor. The panel does not read the schema. It checks the file with its own rules,
  which are the same.
- The panel checks all of the file and the limits of your plan first. If one check fails, the
  panel makes nothing and gives all the errors in one answer.
- Each member has a name in the file. A second apply finds the members by this name.
- The panel never removes a member if you do not set `prune`. With `prune`, it removes only the
  members that the stack made.
- The panel keeps the file with no values of the environment variables. Refer to
  [The values of the environment variables](#the-values-of-the-environment-variables).
- A stack uses the same jobs as the other routes of the panel, for example `CreateWebsite`
  and `SetRuntime`. It does not start a deploy and does not read a repository.

## An example

This file makes the network `shop` with five members:

- `storefront`: a public Laravel website on FrankenPHP 8.4. It deploys from Git.
- `catalogue`: a private Node.js 24 website. It is an internal API.
- `queue`: a worker that runs the container image `shop-worker` of the customer.
- `shop-db`: a MariaDB server.
- `shop-cache`: a Valkey server.

```json
{
  "$schema": "https://github.com/itbm-labs/cloudfactory/blob/main/schema/stack.schema.json",
  "network": "shop",
  "websites": {
    "storefront": {
      "kind": "public",
      "domain": "shop.example.com",
      "runtime": { "family": "frankenphp", "version": "8.4" },
      "application": "Laravel",
      "git": {
        "repository": "git@github.com:example/shop.git",
        "branch": "main",
        "webDirectory": "public",
        "trigger": "webhook",
        "buildCommands": [
          "composer install --no-dev --optimize-autoloader",
          "npm ci",
          "npm run build"
        ],
        "migrationCommand": "php artisan migrate --force"
      },
      "environment": {
        "APP_ENV": "production",
        "APP_KEY": "base64:replace-this-with-the-key-of-your-app",
        "DB_CONNECTION": "mariadb",
        "DB_HOST": "${shop-db.host}",
        "DB_PORT": "${shop-db.port}",
        "REDIS_HOST": "${shop-cache.host}",
        "REDIS_PORT": "${shop-cache.port}",
        "CATALOGUE_URL": "http://${catalogue.host}:${catalogue.port}/v1"
      }
    },
    "catalogue": {
      "kind": "private",
      "runtime": { "family": "node", "version": "24" },
      "command": "node server.js",
      "installCommand": "npm ci --omit=dev",
      "git": {
        "repository": "https://github.com/example/catalogue.git",
        "branch": "main",
        "trigger": "webhook",
        "buildCommands": ["npm run build"]
      },
      "environment": {
        "NODE_ENV": "production",
        "DB_HOST": "${shop-db.host}",
        "DB_PORT": "${shop-db.port}"
      }
    },
    "queue": {
      "kind": "worker",
      "image": "shop-worker",
      "command": "php artisan queue:work --tries=3",
      "environment": {
        "APP_KEY": "base64:replace-this-with-the-key-of-your-app",
        "DB_HOST": "${shop-db.host}",
        "DB_PORT": "${shop-db.port}",
        "REDIS_HOST": "${shop-cache.host}",
        "REDIS_PORT": "${shop-cache.port}"
      }
    }
  },
  "databaseServers": {
    "shop-db": { "engine": "mariadb" },
    "shop-cache": { "engine": "valkey" }
  }
}
```

After the apply, `storefront` gets for example these values:

```sh
DB_HOST=shop-db.internal
DB_PORT=3306
REDIS_HOST=shop-cache.internal
REDIS_PORT=6379
CATALOGUE_URL=http://catalogu-k3p9.internal:80/v1
```

The website `catalogue` has the Unix user `catalogu_k3p9`. The panel makes this name when it
makes the website, so your name is different.

A stack does not make databases or database users. After the apply, make them on the website,
then add the user name and the password to the variables. Refer to
[Databases and database users](#databases-and-database-users).

## The stack file

### The top level

| Field | Necessary | Rules |
| --- | --- | --- |
| `$schema` | No | A text of a maximum of 200 characters. The panel ignores it, but keeps it in the stored file. |
| `network` | No | The name of a named network of the customer: 1 to 40 lower-case letters, digits and hyphens. It starts and ends with a letter or a digit. It is not `default`. Refer to [The network](#the-network). |
| `websites` | No | An object. Each key is the name of a member, and each value is a website. A maximum of 20 websites. |
| `databaseServers` | No | An object. Each key is the name of a member, and each value is a database server. A maximum of 10 database servers. |

- The file has a minimum of one website or one database server.
- The panel keeps the order of the members. It makes the network first, then the database
  servers, then the websites. It makes each section in the order of the file.
- A field that is not in these tables is an error. The error is at the path of the field, for
  example `websites.storefront.ports`. An unknown field at the top level is an error at
  `stack`.

### The names of the members

- A name has 1 to 40 lower-case letters, digits and hyphens. It starts with a letter, and ends
  with a letter or a digit.
- A website and a database server cannot have the same name. The network has its own names.
- The name of a database server is also its name in the panel and in the network. It cannot be
  `mariadb`, `postgres`, `valkey` or `localhost`.
- The name of a private website or a worker gives its Unix user and its network name. For
  example, the name `catalogue` gives the Unix user `catalogu_k3p9` and the network name
  `catalogu-k3p9.internal`.
- A public website gets its name in the panel and its Unix user from its domain.
- The name is the identity of the member. A new name in the file is a new member.

### A website

| Field | Necessary | Rules | A second apply |
| --- | --- | --- | --- |
| `kind` | Yes | `public`, `private` or `worker`. Refer to [private-networks.md](private-networks.md#connect-a-website-to-a-different-website). | Cannot change. |
| `domain` | For `public` only | The domain of the website, in lower-case letters. Only a public website has a domain. No website of the panel can have this domain already. | Cannot change. |
| `runtime` | One of `runtime` and `image` | An object with `family` and `version`, for example `{ "family": "node", "version": "24" }`. The panel must have one runtime image with this family and version. `GET /v1/runtime-images` gives the list. | Cannot change. To change the version, change it on the website first, then change the file. |
| `image` | One of `runtime` and `image` | The name of a container image of the customer, 1 to 100 characters. Refer to [container-images.md](container-images.md). | Cannot change. |
| `plan` | No | The name of a plan. The default is the plan of the customer. Only an administrator or the direct reseller of the customer can select a different plan. A reseller selects only a plan that it can give. | Changes the plan of the website. |
| `application` | No | A text of a maximum of 100 characters, for example `Laravel`. | Changes. |
| `command` | For `worker` only | The start command. Only a worker or an app runtime, for example Node.js or Python, has a start command. One line of a maximum of 1000 characters. | Changes. The website gets a new container. |
| `installCommand` | No | The install command of an app runtime. An empty text means no install step. | Changes. The website gets a new container. |
| `documentRoot` | No | The document root, for example `public`. An app runtime has no document root. The panel ignores this field for a website that deploys from Git: the web directory of the deploy settings replaces it. | Changes. The website gets a new container. |
| `environment` | No | The environment variables: an object with the name and the value of each variable. A maximum of 50 variables. A value is a text or `null`. | Refer to [The variables in a second apply](#the-variables-in-a-second-apply). |
| `git` | No | The deploy settings. Refer to [The deploy settings](#the-deploy-settings). The plan of the website must permit deploys from Git. | Changes the deploy settings. |

The names and the values of the variables have the rules of the variables of a website. Refer
to [architecture.md](architecture.md#environment-variables). For example, a name cannot be
`PORT` or `HOME`, and a value has one line of a maximum of 4096 characters. The panel keeps the
spaces and the empty values of the file as they are.

Not in a website of a stack: the server, the limits, WordPress, the secrets of a deploy, cron
jobs, domains after the first domain and the PHP settings. Set them on the website after the
apply. A second apply does not change them.

### The deploy settings

The field `git` has the settings of `PUT /v1/websites/{id}/deploy`.

| Field | Necessary | Rules |
| --- | --- | --- |
| `repository` | Yes | An HTTPS or SSH address of a Git repository, for example `git@github.com:example/shop.git`. |
| `branch` | Yes | The branch to deploy, for example `main`. |
| `webDirectory` | No | The directory of the release that the website serves. The default is `.` for an app runtime and `public` for the other runtimes. |
| `trigger` | No | `manual`, `webhook` or `schedule`. The default is `manual`. |
| `checkMinutes` | No | For `schedule`: the minutes between two checks of the branch, from 1 to 1440. The default is 5. |
| `buildCommands` | No | A list of a maximum of 10 commands. |
| `migrationCommand` | No | One command. An empty text or `null` means no migration command. |

- The panel saves the deploy settings. It does not start a deploy. Start the first deploy on
  the tab **Deploys** of the website, or push to the branch with the trigger `webhook`.
- For an SSH repository, add the deploy key of the website to the Git host before the first
  deploy. The tab **Deploys** shows the key.
- A stack cannot connect a GitHub account ([docs/github-app.md](github-app.md)). A website
  that deploys with a GitHub account keeps the account. For this website, `repository` must be
  the HTTPS address of a repository of that account, for example
  `https://github.com/example/shop.git`.
- In a second apply, a field that the file does not have keeps its current value.
- If the file has no `git`, the website keeps its deploy settings. A stack never disconnects a
  repository. To disconnect it, use the tab **Deploys** or `DELETE /v1/websites/{id}/deploy`.

### A database server

| Field | Necessary | Rules | A second apply |
| --- | --- | --- | --- |
| `engine` | Yes | `mariadb`, `postgresql`, `valkey`, or the engine of a database pack. `GET /v1/database-engines` gives the list. | Cannot change. |
| `version` | No | Only for the engine of a database pack, for example `8.4`. | Cannot change. |
| `plan` | No | The name of a plan, as for a website. | Changes the plan of the database server. |

- The panel puts a new database server on the server of the first website of the file that
  can operate the engine. If no website server can operate it, the panel uses the rule of
  `POST /v1/database-servers`.
- The customer cannot have a database server with the same name that the stack did not make.
  The panel never adds such a database server to a stack. Use a different name.

### The network

- With `network`, each member of the file is in that network. Each new member is also in the
  network `default` of the customer.
- If the customer has no network with this name, the apply makes it. Your plan must permit one
  more named network.
- If the customer has a network with this name that a person made, the members join it. The
  stack never removes this network.
- Without `network`, the stack puts the members in no named network. A new member is only in
  the network `default`.
- Refer to [private-networks.md](private-networks.md) for the networks.

## Refer to a different member

The value of an environment variable can have a reference to a different member of the stack:

| Reference | Value after the apply |
| --- | --- |
| `${NAME.host}` | The network name of the member, for example `shop-db.internal` or `catalogu-k3p9.internal`. |
| `${NAME.port}` | The port of the member: the usual port of the engine of a database server, for example 3306 for MariaDB, or 80 for a website. |

- Use a reference only in the value of an environment variable. The panel does not change the
  other fields. For example, a command keeps `${HOME}` for the shell of the container.
- A value can have more than one reference, for example
  `mysql://${shop-db.host}:${shop-db.port}/shop`.
- To write the text `${`, write `$${`. A `$` that is not before `{` is text.
- Each other `${` is an error. The panel does not use the environment of the panel, a file or a
  command in a value.
- The member must be a website or a database server of the same file. A reference to a member
  of a different stack, or to a database server that a person made, is an error.
- A worker serves no HTTP. You cannot refer to a worker.
- A website cannot refer to itself.
- The website and the member must be in one network after the apply. With `network` in the
  file, this is always true. Without `network`, both must be in the network `default`.
- The panel gives an error at the path of the variable, for example
  `websites.storefront.environment.DB_HOST`. The error does not show the value.
- The panel puts in the value of the reference when it applies the file. A value of `null`
  keeps the current value: the panel does not put in the reference again. For a new network
  name, apply the file with the value again.

## The project and the environment

- The request gives the name of the project. The panel finds the project of the customer with
  this name. If the customer has no such project, the apply makes it.
- The request can give the name of an environment. If it gives no environment, the panel uses
  the environment of most members of the stack. For a new stack, it uses `production`.
- If the project has no environment with this name, the apply adds it. A project has a maximum
  of 20 environments. The environment `preview` is for the previews of pull requests, so a
  stack cannot use it.
- Each member of the file goes to this environment. A website gets the shared variables of the
  project and of the environment. Refer to [projects.md](projects.md#the-order-of-the-variables).
- To apply the same file to a different environment, use a different project, for example
  `Shop staging`. A second apply to the same project with a different environment moves all
  members to that environment.
- The previews of pull requests of a website follow the website. Refer to
  [projects.md](projects.md#a-preview-follows-its-website).

## The preview

A preview shows what an apply does. It changes nothing. It gives one row for each member:

| Action | Web panel | What the apply does |
| --- | --- | --- |
| `add` | Add | Makes the member. |
| `change` | Change | Changes the member. The row gives the changed fields. |
| `unchanged` | No change | Nothing. |
| `retry` | Make again | Makes again a member that the panel could not make. |
| `remove` | Remove | Removes a member that the stack made. Only with `prune`. |
| `keep` | Keep | Nothing. The file does not have the member, and `prune` is false. |

- Each row has a reason in one sentence.
- For a website, the row gives the names of the variables that the apply sets, keeps and
  removes. It never gives a value. A variable with a value in the file is in **set**, also when
  the value does not change.
- `restart` is true when the website gets a new container.
- The preview also shows if the apply makes the project and the environment.
- The errors of the file are in the preview, by path. The apply refuses a file with errors.
- The apply does the checks again under the locks of the customer. Thus the apply can find an
  error that the preview did not find, for example when a different person made a website in
  the meantime.

## Apply the file again

A second apply finds each member by its name. It adds the new members and changes the members
that exist.

- A field that the file does not have keeps its current value.
- You cannot change the kind of a website, the domain of a public website, the runtime or the
  image of a website, or the engine and the version of a database server with a stack.
- To change the runtime or the image of a website, change it on the website
  (`PUT /v1/websites/{id}/runtime`). Then change the file.
- For the other fields, give the member a different name, and apply the file with `prune`.
  The panel then makes a new member and removes the old member. A new public website needs a
  new domain: the old website keeps its domain until the panel removes it.
- A change of the variables or of a command gives the website a new container with no stop.
  The job is `SetRuntime` with the title "Apply stack".
- A change of the plan of a website or a database server uses the jobs of a plan change.
- A change of the deploy settings or of the application gives no job.
- If you remove a member by hand, the stack loses it. The next apply makes a new member with
  that name.

### The variables in a second apply

- A variable with a value gets that value.
- A variable with the value `null` keeps its current value. The website must have the
  variable. For a new website, or a variable that the website does not have, give a value.
- The panel removes a variable when the previous file had it and the new file does not have it.
- A variable that you set on the website by hand, and that no file had, stays.
- While the storage of the website is on, a variable cannot have the name of a storage
  variable, for example `AWS_BUCKET`. Refer to [storage.md](storage.md#the-variables).

The stored file has `null` for each value. Thus you can apply the stored file again with no
change of a value. Refer to
[The values of the environment variables](#the-values-of-the-environment-variables).

### Remove members with prune

- Without `prune`, the apply never removes a member. A member that is not in the file gets the
  action `keep`.
- With `prune`, the apply removes each member that the stack made and that the file does not
  have. This includes the network of the stack, when the file does not name it.
- A website or a database server that a person made is never in the stack. Thus `prune` never
  removes it, also when it is in the same project and environment.
- A website that goes to a different customer leaves the stack, with its database servers
  ([transfer](installation.md#transfer-a-website-to-a-different-customer)). Thus `prune` never
  removes it. The next apply makes a new member for its name in the file.
- The members of the stack leave the network of the previous file when the file names a
  different network or none. If a person made that network, it stays.
- The panel refuses `prune` for the network of the stack when the network has members that the
  stack did not make. For example, a person added a website to the network, or a different
  stack names the network. Remove these members from the network first, or apply the file
  without `prune`.
- If a person renames the network of the stack, the network stays in the stack with its new
  name. If the file names the old name, the apply makes a new network with that name. The
  members of the stack go to the new network.
- The panel refuses `prune` for a database server that has databases or database users.
  Remove them first, or keep the member in the file.
- The panel refuses `prune` for a database server with a job that is not complete. For
  example, directly after the first apply, the job that makes the database server can be in
  the queue. Try again when the job is complete.

### A member that the panel could not make

Each member has its own status. If a job fails on the agent, the other members stay. The stack
of the project shows the status and the last job of each member. To make a failed member
again, apply the file again. The member gets the action `retry`. The other members do not
change.

### When the panel refuses an apply

- A member moves to a different server, or the panel removes it now. Try again when the move or
  the removal is complete.
- The customer is suspended, and the apply makes a member or starts a new container. Lift the
  suspension first. The preview shows this error at `customerId`.
- The members of the stack changed while the panel checked the file. Apply the file again.

## The values of the environment variables

The values of the variables are secrets. The panel keeps them only where it keeps the values of
the variables of a website.

- The panel keeps each value only in the website, encrypted.
- The panel keeps the file in the project with `null` in place of each value. It does not keep
  an encrypted copy of the file. Thus the values are in one place only, and the stored file can
  show in the API, the web panel and the CLI.
- The preview, the apply and the stack of the project give only the names of the variables.
- A job in the database has no value. The panel adds the values to a job when it sends the job
  to the agent.
- The audit log has the names of the members, never a value.
- An error does not show a value.

## Databases and database users

A stack makes the database servers, not the databases and not the database users. The panel
makes the password of a database user. Thus do these steps after the first apply:

1. Open the website.
2. Make the database and the database user. The panel shows the password one time.
3. Add `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` to the variables of the website.

You can add the variables to the file and apply it again. You can also set them on the website.
A second apply keeps a variable that you set on the website.

## Who can use stacks

- An administrator can apply a stack for each customer. A reseller can apply a stack for its
  own account and for its customers. A website owner can apply a stack for its own account.
- A stack makes and changes only the members of the selected customer. A name in the file
  never finds a project, a network, a website, a database server or a container image of a
  different customer.
- The token needs `websites:write`. To read the stack of a project, it needs `websites:read`.
- A file with database servers or a network also needs `databases:write`. A `prune` that
  removes a database server or a network also needs it.
- An apply that takes members out of a network also needs `databases:write`, as
  `PATCH /v1/networks/{id}` does. For example, a file with no network takes the members out of
  the network of the previous file.
- A team member with a list of websites cannot use stacks. The API gives 403.

## Limits

- A file has a maximum of 20 websites and 10 database servers.
- A file has a maximum of 256 KiB. The body of a request has a maximum of 512 KiB.
- The panel counts all new members of the file against the limits of the plan: the websites,
  the database servers and the named networks. A member that the panel makes again does not
  count.
- A website has a maximum of 50 environment variables. The 50 variables include the shared
  variables of the project and of the environment. Refer to
  [projects.md](projects.md#the-limit-of-50-variables).
- The panel also counts the variables of the previews of pull requests of a website. A preview
  can get the variables of its website and the shared variables of the environment `preview`.
  The error is at the variables of the website, for example `websites.blog.environment`.
- A user can send 30 previews and 10 applies in one minute.

## What a stack does not do

- It does not make databases or database users.
- It does not start a deploy. It saves the deploy settings.
- It does not add a container image and does not read a repository. Add the image first. Refer
  to [container-images.md](container-images.md).
- It does not take a domain from a different website. This is also true when you can show that
  you control the domain. Remove the domain from the other website first, or make the website
  with `POST /v1/websites`.
- It does not read YAML or Docker Compose files.

## Make a stack in the web panel

1. Open **Projects**.
2. Select **New stack**.
3. If you are an administrator or a reseller, select the customer in **Customer**.
4. In **Project**, type the name of the project.
5. Optional: in **Environment**, type the name of the environment. The default is `production`.
6. In **Stack file**, paste the file.
7. Select **Preview**.
8. Examine the changes. Correct each error in the file, then select **Preview** again.
9. Select **Apply**.

The jobs show on the page **Jobs**. **Apply** is available only after a preview of the same
file with no errors. Each change of the form makes it necessary to select **Preview** again.

On the page **Projects**, a project from a stack shows "Made from a stack" and the date of the
last apply. Each member of the stack has the badge **Stack:** and its name in the file. If the
panel could not make a member, the project shows a message. Apply the stack again to make the
member again.

### Apply the stack of a project again

1. Open **Projects**.
2. Find the project.
3. Open the menu of the project.
4. Select **Apply stack**. The form shows the stored file.
5. Change the file. Keep the value `null` for each variable that does not change.
6. Optional: to remove the members that the file does not have, select **Remove the members
   that the file does not have**.
7. Select **Preview**.
8. Examine the changes.
9. If the preview removes members, select **I understand that the panel removes N members**.
10. Select **Apply**.

To read the stored file and the status of each member, select **Show stack file** in the menu
of the project.

## With the CLI

`cf stacks` reads a JSON file. A file name of `-` reads the standard input.

```sh
cf stacks preview -f stack.json --project Shop
cf stacks apply -f stack.json --project Shop --environment production
cf stacks apply -f stack.json --project Shop --prune
cf stacks get Shop
cf stacks get Shop --file-only > stack.json
```

- `cf stacks preview` shows the changes and the errors. It changes nothing. It exits with an
  error when the file has errors.
- `cf stacks apply` applies the file, then waits for the jobs. With `--no-wait`, it does not
  wait.
- An administrator or a reseller selects the customer with `--customer ID`.
- `cf stacks get` shows the status and the last job of each member, and the stored file. With
  `--file-only`, it shows only the stored file. Save the stored file, change it and apply it
  again.
- With `--json`, each command shows the answer of the API.

## With the API

| Route | Function |
| --- | --- |
| `POST /v1/stacks/preview` | Show what an apply does. Changes nothing. |
| `POST /v1/stacks` | Apply a stack file. |
| `GET /v1/projects/{id}/stack` | Read the stored file of the stack of a project and the status of each member. |

The body of `POST /v1/stacks/preview` and `POST /v1/stacks`:

```json
{
  "customerId": null,
  "project": "Shop",
  "environment": "production",
  "stack": { "databaseServers": { "shop-db": { "engine": "mariadb" } } },
  "prune": false
}
```

- `customerId` is the customer of the stack. The default is the customer of the user.
- `project` is necessary. `environment` and `prune` are optional.
- Send the body as JSON. The panel reads the file from the body as it is.

The answers:

- `POST /v1/stacks/preview` gives 200 and the plan: a row for each member, the counts and the
  errors. A file with errors gives 200 with `valid` false.
- `POST /v1/stacks` gives 202 with the project, the plan and the jobs. With no job, the status
  is 200.
- A file with errors gives 422. The key of each error is the path in the file, for example
  `websites.storefront.environment.DB_HOST`.
- `GET /v1/projects/{id}/stack` gives the stored file, the environment and the status and the
  last job of each member. For a project with no stack, `file` is `null`.
- The answer of a project has `stack`, and each website and database server has `stackMember`:
  its name in the stack file, or `null`.

Refer to [openapi.yaml](../openapi/openapi.yaml).
