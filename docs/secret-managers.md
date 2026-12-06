# Secret managers

A secret manager keeps the secrets of a team in one location, for example the passwords of
the databases and the keys of a payment service. An environment variable of a website can get
its value from a secret manager. The panel then keeps no copy of the value. It reads the value
each time that it sends a job that starts a container of the website. Thus you keep and
rotate each secret in one location.

> Not tested on a real HashiCorp Vault, OpenBao, Infisical or Doppler. The tests of the panel
> use fake answers of their APIs (`api/tests/Feature/SecretManagerTest.php`).

## Overview

- A **secret manager account** has the address of the secret manager, the credentials and the
  settings. The settings are not secret: for example the mount of Vault, or the project and
  the environment of Infisical.
- Each account belongs to one customer. The panel never uses the account for a different
  customer, because the credentials can read each secret that they permit.
- A **secret reference** is an environment variable with the account, the path and the key of
  its value. These items can have references:
  - A website.
  - A project, for all its websites.
  - An environment of a project, for the websites of that environment.
  - The Git source of a website, for the secrets of its build commands (the build secrets).
- The API, the web panel and the CLI show where each value is: the account, the path and the
  key. They never show a value, and they never show a credential.

## The kinds of secret managers

The panel can read from these secret managers:

| Kind | Sign-in | Path | Key |
|---|---|---|---|
| `vault`: HashiCorp Vault or OpenBao, with the KV secrets engine version 2 | A token, or the role ID and the secret ID of an AppRole | The path of the secret under the mount, for example `shop/production` | A key in the secret, for example `password` |
| `infisical`: Infisical, in the cloud or on your server | The client ID and the client secret of a machine identity (universal auth) | The folder of the secret, for example `/` or `/shop` | The name of the secret |
| `doppler`: Doppler | A service token, or the token of a service account | `PROJECT/CONFIG`, for example `shop/prd`. Empty for the project and the config of a service token | The name of the secret |

`GET /v1/secret-accounts` also gives the kinds with their fields. The web panel makes its form
from this list.

### HashiCorp Vault and OpenBao

OpenBao has the same API as Vault. Use the kind `vault` for OpenBao too. The panel reads only
the KV secrets engine version 2.

| Field | Necessary | Function |
|---|---|---|
| `address` | Yes | The address of the server, for example `https://vault.example.com:8200`. |
| Setting `auth` | Yes | The sign-in: `token` or `approle`. The default is `token`. |
| Setting `mount` | Yes | The mount of the KV secrets engine. The default is `secret`. |
| Setting `authMount` | Yes | The mount of the AppRole sign-in. The default is `approle`. |
| Setting `namespace` | No | The namespace, for Vault Enterprise and HCP Vault. |
| Credential `token` | With `auth` `token` | The token. |
| Credential `roleId` | With `auth` `approle` | The role ID of the AppRole. |
| Credential `secretId` | With `auth` `approle` | The secret ID of the AppRole. |

The panel keeps only the credentials of the sign-in that the account uses. For example, when
you change the sign-in from `token` to `approle`, the panel removes the token.

The panel uses these requests:

- With `approle`, it signs in with `POST /v1/auth/{authMount}/login`. It uses the token of
  the answer only for the requests of that job.
- It checks the token with `GET /v1/auth/token/lookup-self`. The `default` policy of Vault
  permits this request.
- It reads a secret with `GET /v1/{mount}/data/{path}`. The key is a field of the secret.

Give the token or the AppRole a policy that permits only `read` on the paths that the websites
need. For example:

```hcl
path "secret/data/shop/*" {
  capabilities = ["read"]
}
```

### Infisical

| Field | Necessary | Function |
|---|---|---|
| `address` | No | The address of Infisical. The default is `https://app.infisical.com`. For Infisical on your server, type its address. |
| Setting `projectId` | Yes | The ID of the project. |
| Setting `environment` | Yes | The slug of the environment, for example `prod`. |
| Credential `clientId` | Yes | The client ID of the machine identity. |
| Credential `clientSecret` | Yes | The client secret of the machine identity. |

The panel signs in with `POST /api/v1/auth/universal-auth/login`. It reads the secrets of a
folder with `GET /api/v3/secrets/raw`, with the project, the environment and the folder of the
reference. The answer has the secrets of the folder and the secrets that the folder imports.
Infisical replaces the references to other secrets in the values. A secret of the folder
replaces an imported secret with the same name. Give the machine identity only read access to
the folders that the websites need.

### Doppler

| Field | Necessary | Function |
|---|---|---|
| `address` | No | Always `https://api.doppler.com`. The panel ignores a different address. |
| Credential `token` | Yes | A service token, or the token of a service account. |

A service token can read one config of one project. For a reference with a service token, keep
the path empty. A token of a service account can read many projects. For a reference with such
a token, give `PROJECT/CONFIG` in the path.

The panel checks the token with `GET /v3/me`. It reads the secrets of a config with
`GET /v3/configs/config/secrets`. It uses the computed value of each secret: Doppler replaces
the references to other secrets in it.

## The rules of an account

- The name has 1 to 60 characters on one line. The name is unique for the customer.
- A customer can have 20 secret manager accounts.
- A credential has 1 to 4096 printable ASCII characters, with no spaces.
- A setting has a maximum of 200 characters. The form of each kind gives the permitted
  characters.
- The panel signs in with the credentials before it keeps the account. If the sign-in fails,
  the panel does not keep the account. The message gives the cause, for example the HTTP
  status of the secret manager.
- In a change of an account, an empty credential keeps its current value. A change of the
  address, of the settings or of the credentials makes the panel sign in again. A change of
  the name only does not.
- A new address needs the credentials of the sign-in again. The panel does not send the
  credentials that it keeps to a different address. Thus a person who changes the address
  cannot get a credential that a different person gave, for example the token of a Vault
  server of the provider. The API gives 422 with the credential that is necessary, and sends
  no request to the new address.
- The panel keeps the scheme and the host name of the address in lower case.
- The kind of an account does not change. To use a different kind, add an account.
- **Check** signs in again with the account. The panel records the time and the result. The
  panel does not check the accounts on a schedule.
- You cannot remove an account that references use. The message gives the names of the
  references, and their websites, projects and environments. Remove the references first.
- The copies of the references on the previews do not count. They go with the account. Refer
  to [Staging copies and previews](#staging-copies-and-previews).

## The rules of a reference

- The name of a reference of a website, a project or an environment has the rules of the name
  of an environment variable. Refer to [architecture.md](architecture.md#environment-variables).
- The name of a reference of a build secret has the rules of the name of a build secret: 1 to
  64 capital letters, digits and underscores. It does not start with a digit.
- The account must belong to the customer of the website, the project or the environment.
- The key has 1 to 255 characters on one line, with no `/`.
- The path has these rules:
  - Vault: necessary. Names of letters, digits, `.`, `_` and `-`, with `/` between them. The
    path does not start or end with `/`. The names `.` and `..` are not permitted.
  - Infisical: `/`, or a folder such as `/shop` or `/shop/production`. The folder names have
    letters, digits, `.`, `_` and `-`. An empty path is `/`.
  - Doppler: `PROJECT/CONFIG`, with lower-case letters, digits, `_` and `-`. An empty path is
    the project and the config of a service token.

In one website, one project, one environment or one Git source, a name has a value or a
reference:

- A new reference replaces the value with the same name.
- A new value replaces the reference with the same name.

One request can set or remove a maximum of 50 references.

## How a website gets the values

1. A job that starts a container of the website goes to the queue. The job in the database
   (`agent_jobs.payload`) has no variables and no values.
2. When the panel sends the job to the agent, it gets the variables of the project, then of
   the environment, then of the website. A later variable replaces an earlier variable with
   the same name, also when one of them is a reference. Refer to [projects.md](projects.md).
3. The panel reads the value of each reference from its secret manager. It uses only an
   account of the customer of the website. It connects through the rules of
   [The addresses that the panel connects to](#the-addresses-that-the-panel-connects-to).
4. The panel checks each value. A value must be a valid value of an environment variable: on
   one line, with a maximum of 4096 characters. It can be empty.
5. The agent gets the values in the request. The panel does not write them in its database
   or in its log.

The panel reads each path of each account one time, also for many keys. With an AppRole or
with Infisical, the panel signs in one time for each job. It uses the token of the sign-in only
for that job.

The panel has 20 seconds for all reads of one job, with the variables and the build secrets
together. Each request gets the time that is left, with a maximum of 10 seconds. When the
time is over, the panel starts no more requests, and the job fails. Thus a slow secret manager
does not stop the jobs of the other websites.

The agent writes the variables to the file `env` of the website on the server, as for each
variable. Refer to [architecture.md](architecture.md#environment-variables).

## The limit of 50 variables

The agent accepts a maximum of 50 environment variables for each website. A reference counts as
one variable in this total. The total includes the variables and the references of the
project, of the environment and of the website. Refer to
[projects.md](projects.md#the-limit-of-50-variables).

The panel refuses a change of the references that gives a website more than 50 variables. The
message gives the name of the website and its new total.

## Secrets of the build commands

The build commands and the migration command of a deploy get the build secrets of the Git
source of the website. A build secret can also get its value from a secret manager:

- The panel reads the value when it sends the deploy job, as for the environment variables.
- A value must be on one line, with 1 to 4096 characters.
- A new reference replaces the build secret with the same name. A new build secret replaces
  the reference with the same name.
- A Git source can have a maximum of 50 build secrets. The references count in this total. A
  build secret with the name of a reference replaces the reference, so it does not add to the
  total.
- The next deploy gets a change of a reference. A change does not start a deploy.

## When the references change

- A change of the references of a website starts a new container of the website, with no
  stop. The job is `SetRuntime` with the title "Apply secret references".
- A change of the references of a project or of an environment starts a new container of each
  website whose variables change. A website with its own value or reference with the same name
  does not change.
- The same reference again changes nothing. The panel then starts no job, and the API gives
  the status 200.
- A change of the references of the build secrets starts no job.
- A change of an account, for example new credentials, starts no job. The next job uses the
  new credentials.

The panel refuses a change of the references in these conditions:

- A website whose variables change moves to a different server. Try again when the move is
  complete. The API gives 409.
- The customer is suspended, and the variables of a website change. Lift the suspension
  first. The API gives 409.
- The panel could not make the website, and you change the references of that website or of
  its build secrets. Use **Try again** on the website first. The API gives 422.

## Change a value in the secret manager

The panel does not know when a value changes in the secret manager. After you change a value:

1. Open the website.
2. Open the tab **Runtime**.
3. In the card **Environment variables**, select **Apply secrets**.

The website gets a new container with the new values, with no stop. The job is `SetRuntime`
with the title "Apply secrets". The next deploy gets the new values of the build secrets.

**Apply secrets** connects to the secret managers. It has the limit of the checks of the
accounts: 20 in one minute for each customer. Refer to
[The addresses that the panel connects to](#the-addresses-that-the-panel-connects-to).

## When a secret manager does not answer

These jobs need the values, so they need the secret managers of their references:

- A change of the environment variables or of the references.
- A deploy, and the install command.
- A return to a different release of a deploy.
- A change of the runtime of the website, for example a new PHP version.
- An update of the image of the website, and a change of its limits.
- **Apply secrets**.
- A new website, a staging copy and a preview.
- A move of the website to a different server.

If the panel cannot read a value, the job fails immediately. The agent does not get the job,
and the queue does not try again. This also applies when the time of the reads is over, when
a value is not valid, or when the account of a reference belongs to a different customer. The
message of the job starts with "The panel could not read a secret". It gives the account, the
path, the key, the name of the variable and the HTTP status. It never gives a value, and never
the text of the answer of the secret manager. For example:

```text
The panel could not read a secret: The value of the variable DATABASE_PASSWORD (the key password in Acme Vault) is not a valid value of an environment variable: it must be on one line, with up to 4096 characters.
The panel could not read a secret: The secret managers did not give the values in 20 seconds.
The panel could not read a secret: The answer of Acme Vault stopped before its end (HTTP status 403).
```

When such a job fails, the website continues:

- A change of the variables: the old container continues with the old values. The panel keeps
  the change. The next job that starts a container applies it, for example **Apply secrets**.
- A change of the runtime: the old container continues. The panel goes back to the previous
  runtime, as after a failed health check.
- A deploy, or a return to a different release: the live release continues.
- A new website or a staging copy: the panel cannot make the website. Correct the cause, then
  use **Try again** on the website.
- A preview: the panel cannot make the preview. The next commit of the pull request makes it
  again.

The start, the stop and the restart of a website do not read the secret managers. The agent
starts the container with the values that it has.

Thus, when your secret manager is not available, deploys and changes fail. Keep the secret
manager available for each website that uses it. Do not use a secret manager for a value that
a website must get when that secret manager is not available.

## Staging copies and previews

- A staging copy gets the references of its source website. A staging copy has no Git source,
  so it has no build secrets.
- A staging copy in a project also gets the references of the project and of its
  environment, as for the values. A reference of the copy replaces a reference or a value of
  the environment with the same name.
- A preview of a pull request gets the references of its website only with the setting **Give
  the environment variables and the build secrets of this website to the previews** in the
  card **Previews**. The panel copies the references again before each deploy of the preview.
  With this setting, the build secrets of the preview also get the references of the build
  secrets of the website.
- With this setting on, you cannot change the references of a preview. The API gives 422.
  Change the references of the website. The preview gets the change at its next deploy.
- A reference that does not change keeps its copy on the preview. Thus a preview whose
  variables do not change gets no new container.
- The copies on the previews do not count for an account. When you remove an account, the
  panel also removes its copies on the previews.
- When you turn off the setting, the panel removes the references of the website from the
  previews. Then you can give references to a preview yourself. A new commit keeps them.
- You cannot change the references of the build secrets of a preview. The API gives 422.
- A preview in the environment `preview` of a project gets the references of the project and
  of the environment `preview`, also when the setting is off.

The code of a pull request can read the values of the references of its preview. Thus do not
give the live secrets to the previews. Refer to
[projects.md](projects.md#staging-copies-and-previews).

## Account exports

An account export has no secret manager accounts and no references, because a different panel
cannot read the secret managers. The variables of a website in the export have only the values
that the panel keeps. The warnings of the export give the names of the environment variables
with a reference. The list of the build secrets in the export gives only the build secrets with
a value. Add the references again on the new panel. Refer to
[account-export.md](account-export.md).

## Security

### What the panel keeps

- The panel keeps the credentials of an account encrypted with `APP_KEY`. The API gives only
  the names of the credentials that have a value, never the values.
- The panel keeps no value of a reference. The values are not in the database, not in a job
  in the database (`agent_jobs.payload`), not in the log, not in the audit log and not in an
  account export.
- The messages of the panel, of the jobs and of the account checks give the account, its
  address, the path, the key and the HTTP status. They never give a value or a credential.
- The audit log records each change of an account and of the references: the name of the
  account, its kind and the names of the variables.

Refer to [security.md](security.md#secrets-in-the-database).

### The addresses that the panel connects to

The panel connects to the address of an account when it checks the account and when it sends
a job. A customer gives this address, so these rules prevent a request to a service in the
network of the panel:

- The address starts with `https://`. It has a host name and an optional port, and no path,
  no user and no query.
- At each connection, the panel finds the addresses of the host name one time. It checks each
  address, and connects only to these addresses. It does not follow a redirect.
- The address of an account of a customer must be a public address. If one address of the host
  name is not public, the panel refuses the address.
- Only an administrator can set an address in a private network, for example a Vault server
  of the provider. Only an administrator can set an address with `http://`. If a customer
  changes this address, the new address must be public.
- No account connects to the loopback interface, to a link-local address or to an address that
  is not unicast. This also applies to an administrator.
- When a customer saves an account again with the same address, the panel keeps the
  permission that the administrator gave to the address.
- The panel keeps the scheme and the host name in lower case. Thus the port of the pin agrees
  with the scheme, and curl does not find the addresses of the host name again.
- A new address needs the credentials of the sign-in again. The panel never sends the
  credentials that it keeps to a different address.
- The panel waits a maximum of 5 seconds for the connection and 10 seconds for an answer. All
  reads of one job have 20 seconds together.
- An error after the status line of an answer is a failure of the secret manager. The message
  has the HTTP status only. The panel does not take it for an answer of the agent.
- Doppler accounts always connect to `https://api.doppler.com`.
- The panel accepts 20 additions, changes and checks of accounts and **Apply secrets** together
  in each minute for each customer. The API gives 429 for more. An administrator has no such
  limit.

### The access to the secrets

A reference can read each secret that the credentials of its account can read. Each person who
can change the references of a customer can thus put each such secret in a website, and read
it in the container. Obey these rules:

- Give the credentials of an account access only to the secrets that the websites of the
  customer need.
- Use a different account for each group of websites that must not share secrets.
- Each person with access to a website can read the values in its container. For example, a
  person who can deploy code, change the files or run a command in the website can print them.

### Who can use secret managers

- An administrator can see and change the accounts of each customer. A reseller can see and
  change the accounts of its own account and of its customers. A website owner can see and
  change the accounts of its own account.
- An account of a reseller is not available to the customers of the reseller. A website uses
  only an account of its own customer.
- A customer never sees, changes or uses the account or the references of a different
  customer. The API gives 404 for an account of a different customer, and refuses a reference
  to it with 422.
- The token scope of the secret manager accounts and of the references is `websites`. To read,
  a token needs `websites:read`. To change, a token needs `websites:write`.
- A team member with a list of websites can see the references of the websites of the list,
  and can select **Apply secrets**. The member cannot add, change or remove a reference, and
  cannot see the accounts. The API gives 403. A reference can read each secret that the account
  can read, so the member could otherwise read the secrets of the other websites.
- A value with the name of a reference replaces the reference. Thus the member also cannot set
  an environment variable or a build secret with the name of a reference. The API gives 403.
  The member can set the other variables and build secrets.

## Add an account in the web panel

1. Open **My account**. An administrator has no account page: open **Projects**.
2. In the card **Secret managers**, select **Add account**.
3. In **Kind**, select the secret manager.
4. In **Name**, type a name for the account.
5. In **Address**, type the address of the secret manager. Doppler has no address.
6. Type the settings of the kind. For example, for Vault, select the sign-in in **Sign-in**.
7. Type the credentials.
8. Select **Add account**.

The panel signs in with the credentials. If the sign-in fails, the form shows the cause.

Each account has an actions menu in the list:

- **Check** signs in again with the account.
- **Change** opens the form of the account. Leave a credential empty to keep its current
  value. A new address needs the credentials again.
- **Remove** removes the account. The panel refuses the removal while references use the
  account.

## Add a reference in the web panel

1. Open the website.
2. Open the tab **Runtime**.
3. In the card **Environment variables**, select **From a secret manager**.
4. In **Name**, type the name of the variable.
5. In **Account**, select the secret manager account.
6. In **Path**, type the path of the secret.
7. In **Key**, type the key of the secret.
8. Select **Add reference**. If the name has a value, the button is **Replace with the
   reference**.

The website gets a new container with no stop. The list of the variables shows where the value
of each reference is. To remove a reference, select **Remove** next to its name.

These forms also have the choice between **Type the value** and **From a secret manager**:

- The variables of a project and of an environment, on the page **Projects**.
- The card **Build secrets** in the tab **Deploys** of a website.

## With the CLI

`cf secret-managers` changes the accounts. A credential is never an argument, because the
shell history and the process list show the arguments. The CLI reads each credential from its
environment variable. If the variable is not set, the CLI reads the credential from the
standard input.

| Kind | Credential | Environment variable |
| --- | --- | --- |
| `vault` | `token` | `CF_VAULT_TOKEN` |
| `vault` | `roleId` | `CF_VAULT_ROLE_ID` |
| `vault` | `secretId` | `CF_VAULT_SECRET_ID` |
| `infisical` | `clientId` | `CF_INFISICAL_CLIENT_ID` |
| `infisical` | `clientSecret` | `CF_INFISICAL_CLIENT_SECRET` |
| `doppler` | `token` | `CF_DOPPLER_TOKEN` |

`--set SETTING=VALUE` gives a setting, for example `--set auth=approle`. Give `--set` one time
for each setting. An administrator or a reseller gives the customer with `--customer ID`.
`cf secret-managers list` shows the accounts, and the kinds with their fields.

```sh
cf secret-managers list
cf secret-managers add "Acme Vault" --kind vault --address https://vault.example.com:8200 --set auth=approle
cf secret-managers add "Acme Doppler" --kind doppler
cf secret-managers set "Acme Vault" --credentials
cf secret-managers set "Acme Vault" --name "Shop Vault"
cf secret-managers check "Shop Vault"
cf secret-managers remove "Shop Vault"
```

`set --credentials` sends the credentials in their environment variables. If no variable is
set, the CLI reads each credential of the sign-in from the standard input. The panel keeps the
current value of each credential that the CLI does not send. A new sign-in, for example
`--set auth=token`, also reads the credentials. A new address, for example `--address https://vault.example.net`,
needs all credentials of the sign-in: the CLI reads each credential from its environment
variable or from the standard input.

`cf env set` with `--from ACCOUNT:PATH#KEY` sets a reference in place of a value. `ACCOUNT` is
the name or the ID of the account:

```sh
cf env set shop.example.com DATABASE_PASSWORD --from "Acme Vault:shop/production#password"
cf env set --project Shop --environment production STRIPE_SECRET --from "Acme Doppler:shop/prd#STRIPE_SECRET_KEY"
cf env unset shop.example.com DATABASE_PASSWORD
```

For the project and the config of a Doppler service token, keep the path empty:
`--from "Acme Doppler:#STRIPE_SECRET_KEY"`.

`cf env list WEBSITE` shows the location of each reference after its name. `cf env unset`
removes a value or a reference. `cf env apply WEBSITE` reads the values again, as **Apply
secrets** does:

```sh
cf env list shop.example.com
cf env apply shop.example.com
```

`cf deploys secret set` with `--from ACCOUNT:PATH#KEY` sets a reference of a build secret. The
next deploy reads the value. `cf deploys secret remove` removes a build secret or a reference:

```sh
cf deploys secret set shop.example.com NPM_TOKEN --from "Acme Vault:shop/build#npm"
cf deploys secret remove shop.example.com NPM_TOKEN
```

A value is never an argument of `cf env set` or of `cf deploys secret set`. Without `--from`,
the CLI reads the value from `CF_VALUE` or `CF_SECRET`, or else from the standard input.

## With the API

| Route | Function |
| --- | --- |
| `GET /v1/secret-accounts` | List the accounts that you can see, and the kinds with their fields. The query `customerId` gives the accounts of one customer. |
| `POST /v1/secret-accounts` | Add an account. The panel signs in first. |
| `PATCH /v1/secret-accounts/{id}` | Change the name, the address, the settings or the credentials of an account. |
| `DELETE /v1/secret-accounts/{id}` | Remove an account that no reference uses. |
| `POST /v1/secret-accounts/{id}/check` | Sign in again, and record the result in `checkedAt` and `checkError`. The status is 200 also when the sign-in fails. |
| `GET /v1/websites/{websiteId}/secret-references` | List the references of a website. |
| `PATCH /v1/websites/{websiteId}/secret-references` | Set or remove references of a website. |
| `POST /v1/websites/{websiteId}/secret-references/apply` | Read the values again, and start a new container with no stop. |
| `PATCH /v1/projects/{id}/secret-references` | Set or remove references of a project. |
| `PATCH /v1/project-environments/{id}/secret-references` | Set or remove references of an environment of a project. |
| `PATCH /v1/websites/{websiteId}/deploy/secret-references` | Set or remove references of the build secrets of a website. |

Add an account:

```json
{
  "name": "Acme Vault",
  "kind": "vault",
  "address": "https://vault.example.com:8200",
  "settings": { "auth": "approle", "mount": "secret" },
  "credentials": { "roleId": "ROLE_ID", "secretId": "SECRET_ID" },
  "customerId": "CUSTOMER_ID"
}
```

An administrator or a reseller gives `customerId`. A website owner can leave it out. The answer
has the account, with the status 201. `credentials` is the list of the names of the credentials
that have a value.
`privateAddress` is true when an administrator set the address. `variables` is the number of
references that use the account. The copies on the previews do not count.

Set or remove references:

```json
{
  "references": {
    "DATABASE_PASSWORD": { "accountId": "ACCOUNT_ID", "path": "shop/production", "key": "password" },
    "OLD_PASSWORD": null
  }
}
```

A value of `null` removes a reference. Each reference in an answer has `name`, `accountId`,
`accountName`, `kind`, `path` and `key`, and no value.

- The references of a website: the answer has `data` and `job`. With a job, the status is 202.
  With no job, the status is 200.
- The references of a project or of an environment: the answer has `project` and `jobs`. The
  project has `secretReferences`, also in each environment.
- The references of the build secrets: the answer has `data`. `GET
  /v1/websites/{websiteId}/deploy` gives them in `source.secretReferences`.

Refer to [openapi.yaml](../openapi/openapi.yaml).
