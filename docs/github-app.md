# The GitHub App

An administrator can make one GitHub App for the panel. Then the customers can deploy from
GitHub with no deploy key and no webhook. The panel shows the result of each deploy on GitHub.
The app is optional. With no app, the panel operates as before.

> Not tested with a real GitHub App. The tests use fake answers of GitHub.

## Overview

- An administrator makes one GitHub App for the panel with the app manifest of GitHub.
- A customer connects a GitHub account. A GitHub account in the panel is an installation of
  the app on a GitHub user or on a GitHub organisation. The panel keeps an installation only
  after it verified that the GitHub user who connected it controls the account.
- The Git source of a website can use a GitHub account and a repository `OWNER/NAME`. The
  source uses the HTTPS address `https://github.com/OWNER/NAME.git` and no deploy key. Each
  deploy gets a short-lived token that can only read that one repository.
- The webhook of the app starts the deploys (`push`) and the previews (`pull_request`). It also
  keeps the GitHub accounts in the panel up to date (`installation` and
  `installation_repositories`).
- The panel sends feedback to GitHub: a commit status and a GitHub deployment for each deploy,
  and one comment on each pull request with a preview. The panel changes the comment after each
  deploy.
- The deploy key and the webhook of the website stay for an SSH repository, for GitLab, Gitea,
  Forgejo, Gogs and Bitbucket, and for GitHub without the app.

## Requirements

- github.com. The app does not operate with GitHub Enterprise Server. The panel calls only
  `https://api.github.com` and `https://github.com`.
- A public HTTPS address of the panel: the panel domain (`--domain` of the installation script,
  `CF_PANEL_DOMAIN` in the configuration of the panel). GitHub sends the browser back to the
  panel, and sends the events to the webhook of the app.
- A certificate that GitHub trusts on the panel domain, for example a certificate from Let's
  Encrypt. GitHub does not trust the panel CA, so it does not send events to a panel with a
  certificate of the panel CA. Refer to [installation.md](installation.md#use-lets-encrypt).
- An administrator with the token scope `platform:write`.

## Make the app

1. Sign in to the panel as an administrator.
2. Open **Settings > GitHub App**.
3. Type the name of the app. GitHub shows this name. It must be unique on GitHub, and have a
   maximum of 34 characters.
4. Select the owner of the app: **My GitHub user** or **A GitHub organisation**.
5. For an organisation, type the name of the organisation.
6. Select **Make the GitHub App**. The browser goes to GitHub.
7. On GitHub, select **Create GitHub App**.
8. Wait until the panel shows the app.

The panel keeps the private key, the client secret and the webhook secret encrypted. It does
not show them again.

To make the app for an organisation, you must have the permission to make GitHub Apps in that
organisation.

How the manifest flow operates:

- The panel gives GitHub the manifest of the app: the name, the address of the panel, the
  webhook address `https://<panel domain>/api/v1/hooks/github`, the redirect address
  `https://<panel domain>/settings/github`, the callback address
  `https://<panel domain>/github/connected`, the permissions and the events.
- The app is public, so that the customers can install it on their own GitHub accounts.
- The app has the setting "Request user authorization (OAuth) during installation". The panel
  needs this setting to verify each connection. Do not turn it off on GitHub.
- The state value of the flow is random. It is for one use, for 10 minutes, and for the
  administrator who started the flow. After 10 minutes, start again.
- GitHub sends the browser back with a code. The panel converts the code into the app and its
  keys with `POST https://api.github.com/app-manifests/{code}/conversions`. The code is for one
  use.
- The panel has a maximum of one app. To make a different app, remove the app first.

The `cf` CLI cannot make the app, because GitHub needs a browser for this step.
`cf github app create` shows where to make the app. `cf github app show` shows the app.

## Change the keys

Change a key if you lose it, or if it is possible that an unauthorised person has it.

To change the private key:

1. On GitHub, open the settings of the app. **Settings > GitHub App** in the panel has a link.
2. In **Private keys**, select **Generate a private key**. GitHub gives a `.pem` file.
3. In the panel, open **Settings > GitHub App**.
4. Select **Change the keys**.
5. In **Private key**, paste the content of the `.pem` file.
6. Select **Save keys**.
7. On GitHub, delete the old private key.

The panel examines a new private key before it saves it. The key must be an RSA key of 2048
bits or more. GitHub must accept the key for this app (`GET https://api.github.com/app`).

To change the client secret or the webhook secret, make the new value on GitHub first. Then
type it in **Client secret** or **Webhook secret**, and select **Save keys**. Each secret has
20 to 255 characters. An empty field keeps its current value. Between the two changes, the
panel refuses the events of GitHub (status 401). Send them again from the list of the recent
deliveries of the app on GitHub.

With the CLI, run `cf github app set --private-key-file FILE`. The CLI reads the secrets from
`CF_GITHUB_CLIENT_SECRET` and `CF_GITHUB_WEBHOOK_SECRET`, or from the standard input.

The audit log records each change with the names of the changed keys. It does not record the
values.

## Remove the app

1. Change the repository of each website that deploys with the app. The panel does not remove
   the app while a website uses it (status 409).
2. Open **Settings > GitHub App**.
3. Select **Remove**.
4. Confirm the removal.
5. On GitHub, open the settings of the app.
6. Select **Delete GitHub App**.

The panel forgets the app, its keys and the GitHub accounts of all customers. The panel cannot
delete the app on GitHub.

## Connect a GitHub account

A user who can change the websites of a customer connects a GitHub account to that customer.

1. Open the website.
2. Open the **Deploys** tab.
3. Select **Change**. A website with no Git source shows the form at once.
4. Select **GitHub, with the GitHub App**.
5. Select **Connect a GitHub account**. The browser goes to GitHub.
6. On GitHub, select the GitHub user or the organisation.
7. Select the repositories that the panel can read: all repositories, or only the repositories
   that you select.
8. Select **Install**. If the app is on the account already, select **Save**.
9. When GitHub asks, select **Authorize**.
10. Wait until the panel shows the GitHub account. The browser goes back to the website.

You can also select **Connect a GitHub account** in the card **GitHub accounts** of the
**Account** page.

Rules:

- An owner of a GitHub organisation must approve the app for the organisation. If you are not
  an owner, GitHub sends a request to the owners. After the approval, select **Connect a GitHub
  account** again. Your GitHub user must have admin access to each repository of the app. If
  not, an owner of the organisation must connect the account.
- The panel keeps the GitHub account only when your GitHub user controls the account. GitHub
  gives a user authorisation code with the installation. The panel gets a user token with this
  code, and does these checks:
  - The installation is in the installations of your user
    (`GET https://api.github.com/user/installations`).
  - A GitHub user account: your GitHub user is that account
    (`GET https://api.github.com/user`).
  - A GitHub organisation: your GitHub user has admin access to each repository of the app on
    the organisation (`GET https://api.github.com/user/installations/{id}/repositories`). An
    owner of the organisation has admin access to each repository. Access to only some of the
    repositories is not sufficient. The check is for the repositories of the app at the time
    of the connection. When an owner adds repositories to the app on GitHub later, the customer
    can use them too.

  Then the panel revokes the user token. The panel does not keep it.
- The panel does not connect a suspended installation of an organisation. Unsuspend the app on
  GitHub first.
- The panel can verify a maximum of 1000 repositories of an organisation. For a larger
  organisation, give the app access to fewer repositories.
- The connection is for one use, for 10 minutes, for your user and for the customer. After 10
  minutes, start again.
- One GitHub account belongs to one customer in the panel. To connect it to a different
  customer, remove it from the first customer.
- A customer can connect a maximum of 20 GitHub accounts.
- A suspended customer cannot connect a GitHub account.
- A team member with a list of websites cannot connect or remove a GitHub account. Ask a
  manager of the account.
- An administrator or a reseller selects the customer of the GitHub account.

To change the repositories that the panel can read, open the settings of the installation on
GitHub (**Configure on GitHub** in the panel). GitHub sends the change to the webhook of the
app. You do not have to connect the account again.

To remove a GitHub account:

1. Change the repository of each website that deploys from the account. The panel does not
   remove an account while a website uses it (status 409).
2. Open the **Account** page.
3. In the card **GitHub accounts**, select **Remove** for the account.
4. Confirm the removal.
5. On GitHub, uninstall the app from the account. The panel does not uninstall it.

With the CLI, use `cf github accounts list`, `cf github accounts connect` and
`cf github accounts remove ACCOUNT`. `cf github accounts connect` shows the address that
connects the account. Open it in the browser where you are signed in to the panel.
`cf github repositories ACCOUNT` and `cf github branches ACCOUNT OWNER/NAME` show the
repositories and the branches that the app can read.

## Deploy from a repository on GitHub

1. Open the website.
2. Open the **Deploys** tab.
3. Select **Change**. A website with no Git source shows the form at once.
4. Select **GitHub, with the GitHub App**.
5. Select the GitHub account.
6. Select the repository.
7. Select or type the branch.
8. Select how a deploy starts.
9. Select **Save**, or **Connect repository** for a new Git source.

Rules:

- The repository must belong to the GitHub account, and the app must have access to it. The
  branch must be in the repository. The panel examines both on GitHub before it saves the
  source.
- The source has the address `https://github.com/OWNER/NAME.git`. It has no deploy key and no
  webhook address of its own.
- **Webhook**: GitHub sends each push to the panel through the webhook of the app. You do not
  have to set up a webhook on GitHub.
- **Schedule**: the panel reads the head of the branch through the GitHub API. The agent does
  not run `git ls-remote` for this source. The panel checks the sources of the other Git hosts
  first. If GitHub does not answer, the panel stops the GitHub checks for that minute, and the
  sources that it did not check show the error.
- **By hand**: the same as for a different Git host.
- To use a deploy key and a different Git host again, select **A different Git host**.

With the API, send `PUT /api/v1/websites/{websiteId}/deploy` with `githubInstallationId` and
`repository`. `githubInstallationId` is the `id` of the GitHub account in the panel, not the
installation number of GitHub. `repository` is `OWNER/NAME`. `githubInstallationId: null`
removes the GitHub account from the source.

With the CLI, run
`cf deploys connect WEBSITE --github ACCOUNT --repository OWNER/NAME --branch BRANCH`.
`--no-github` removes the GitHub account from the source.

The token of a deploy:

- The panel gets a new installation token from GitHub when it sends the deploy job to the
  agent, not when it makes the job. A job that the panel sends again gets a new token.
- The token can only read the contents of the one repository (`contents: read`). It stops
  after one hour.
- The job in the database never has the token.
- The agent gives the token to Git in a read-only configuration file in the build container of
  the step "Get the code" (`/run/cf-git-config`, with `GIT_CONFIG_GLOBAL`). The token is not in
  the address, the command line or the environment. The agent removes the file after the fetch.
  The build commands and the migration command do not get the token.
- If the panel cannot get a token, the deploy fails. The error starts with "The panel cannot get
  access to the GitHub repository:" and gives the reason. After a temporary error of GitHub,
  the panel tries again.

A source with a GitHub account gets the pull request events from the webhook of the app. A
preview gets the GitHub account and the repository of the source. The panel ignores a pull
request from a fork. Refer to [architecture.md](architecture.md#previews-of-pull-requests).

## Feedback on GitHub

The panel sends the feedback with jobs in the queue. A job has only IDs, no token. After a
temporary error of GitHub, the queue tries again. It makes a maximum of 5 attempts. The panel
writes a different error to its log, with the reason only. An error of the feedback does not
stop a deploy.

### Commit status

The panel sets a commit status on the commit of each deploy:

| When | State | Description |
| --- | --- | --- |
| The deploy is in the queue | `pending` | The deploy to WEBSITE is in the queue. |
| The agent starts the deploy | `pending` | Cloudfactory deploys this commit to WEBSITE. |
| The deploy is complete | `success` | WEBSITE serves this commit. |
| The health check failed after the migration | `failure` | The health check failed after the migration. WEBSITE kept this release. |
| The deploy failed | `failure` | The deploy to WEBSITE failed. Open the deploys in the panel for the cause. |

- The context is `Cloudfactory` for a website, and `Cloudfactory preview` for a preview
  website. Thus the status of a preview does not replace the status of the website on the same
  commit.
- The link of the status opens the deploys of the website in the panel.
- The commit of the status `pending` is the commit of the push or of the branch check. For a
  deploy by hand, it is the head of the branch when the deploy starts.
- When the agent deploys a newer commit, the newer commit also gets the final state. The older
  commit gets the final state with the description "The deploy of the newer commit SHORT
  contains this commit."
- A late `pending` does not replace a final state.

### GitHub deployments

- The panel makes one GitHub deployment for each deploy, on the commit of the status
  `pending`.
- The environment is the name of the website, for example `shop.example.com`. For a preview
  website, the environment is `preview/pr-NUMBER`. GitHub shows the environment of a preview as
  transient.
- The environment is a production environment for a website in no project, and for a website
  in the environment `production` of a project. Refer to [projects.md](projects.md).
- The deployment has `auto_merge` false and no required contexts. Thus GitHub makes the
  deployment while the commit status is `pending`.
- The states of the deployment are `queued`, `in_progress`, and then `success` or `failure`.
  The final state has the address of the website (`https://<name of the website>`) and the link
  to the deploys in the panel. Each deployment status has `auto_inactive` true.
- When the panel removes a preview, the last deployment of the preview gets the state
  `inactive`. A deploy that runs while the panel removes the preview also ends with `inactive`,
  not with `success` or `failure`. The commit status gets the final state all the same.
- If an owner of a GitHub account did not accept the permission **Deployments**, the panel
  makes no deployment. The commit status and the comment continue.

### Comment on the pull request

For a preview, the panel writes one comment on the pull request:

```markdown
<!-- cloudfactory:preview -->
### Preview of this pull request

| | |
| --- | --- |
| Address | https://pr-42.preview.example.com |
| State | Live |
| Commit | `0f3a9c1` |
| Panel | [Deploys of the preview](https://panel.example.com/websites/01m7cqzs80.../deploys) |

Cloudfactory changes this comment after each deploy.
```

| State of the preview | Row "State" | Row "Address" |
| --- | --- | --- |
| The panel makes the preview website | The panel makes the preview website. | The address of the preview |
| A deploy runs | Deploying | The address of the preview |
| The deploy is complete | Live | The address of the preview |
| The deploy failed, or the panel could not make the preview website | The deploy failed. Open the deploys in the panel for the cause. | The address of the preview |
| The panel removed the preview | Removed. The pull request closed, or a user removed the preview. | The panel removed the preview website. |

- The panel makes the comment one time, and then changes it. When a user deletes the comment,
  the panel makes a new comment at the next change.
- Each value comes from the panel. The comment has no title, no branch name and no other text
  of the pull request.
- A removed preview has no rows "Commit" and "Panel". The panel makes no new comment only to
  show the removal.
- When a pull request closes while a deploy of its preview runs, the agent removes the preview
  website after the deploy. The comment stays "Removed": the end of the deploy does not change
  it to "Live" or to "The deploy failed".
- `GET /api/v1/websites/{websiteId}/previews` gives the address of the comment in
  `commentUrl`.

## The webhook of the app

The address is `https://<panel domain>/api/v1/hooks/github`. The manifest sets it on GitHub.
The route accepts 300 requests each minute from one address.

The panel does these checks in this sequence:

1. The panel has an app. If not, the status is 404.
2. The request has a correct `X-Hub-Signature-256`: the HMAC-SHA256 of the body with the
   webhook secret of the app. The panel compares in constant time. If not, the status is 401.
   The panel does not accept `X-Hub-Signature` or the headers of other Git hosts on this route.
3. `X-GitHub-Hook-Installation-Target-ID` is the ID of the app. If not, the panel ignores the
   event.
4. The panel did not get the same `X-GitHub-Delivery` in the last 24 hours. If not, it ignores
   the event. Thus a repeated request cannot start a second deploy. If an error of the panel
   stops the event (status 500), the panel forgets the delivery. Then **Redeliver** on GitHub
   sends the event again.
5. A customer connected the GitHub account of the event. If not, the panel ignores the event.
   The panel never makes a GitHub account from an event.

The events:

| `X-GitHub-Event` | `action` | What the panel does |
| --- | --- | --- |
| `ping` | | Gives `ok`. |
| `installation` | `deleted` | Sets the state `removed`. Forgets the tokens and the list of the repositories. Records the event in the audit log. |
| `installation` | `suspend` | Sets the state `suspended`. Forgets the tokens and the list of the repositories. Records the event in the audit log. |
| `installation` | `unsuspend` | Sets the state `active` again. A removed account stays removed. |
| `installation` | `created`, `new_permissions_accepted` | Changes the name, the type and the repository selection of the account. |
| `installation_repositories` | `added`, `removed` | Changes the repository selection. Forgets the tokens and the list of the repositories. Records a removed repository that websites use in the audit log. |
| `push` | | Starts a deploy of each Git source of the repository with the trigger `webhook` and the branch of the push (refer to [What starts a deploy](architecture.md#what-starts-a-deploy-fr-1004)). |
| `pull_request` | | Makes, deploys or removes the preview of each Git source with previews. |
| A different event | | Ignores the event. |

- The panel finds the Git sources of a `push` or a `pull_request` by the GitHub account (thus
  by the customer), the full name of the repository and the ID of the repository. A source of a
  different GitHub account with the same repository name never agrees. A repository that a user
  deleted and made again with the same name has a new ID, so it does not agree. The panel also
  ignores a website that moved to a different customer.
- The panel ignores a `push` and a `pull_request` of a GitHub account that is suspended or
  removed.
- The status is 200 (`ok` or `ignored`), or 202 when one or more websites started or queued a
  deploy, or made, deployed or removed a preview. A `pull_request` event with a value that is
  not correct gives 422.
- The answer has the result of each website. Only GitHub and the owner of the app see it, in
  the list of the recent deliveries of the app.

A website with a GitHub account ignores the requests to its own webhook address
(`/api/v1/hooks/deploy/<token>`, status 200 and `ignored`). Thus an old webhook in the
repository does not start a second deploy. Remove the old webhook from the repository.

## Permissions of the app

| Permission | Access | Why |
| --- | --- | --- |
| Contents | Read | Get the code of a deploy, and read the branches. |
| Deployments | Write | Make a GitHub deployment for each deploy, and set its state. |
| Metadata | Read | List the repositories. GitHub gives this permission to each app. |
| Pull requests | Write | Write the comment with the address of the preview. |
| Commit statuses | Write | Show the state of a deploy on the commit. |

The app gets the events `push` and `pull_request`. GitHub also sends the events `installation`
and `installation_repositories` to each app.

Each token of the panel has only the permission of its use:

| Use | Repositories | Permission | Kept in the cache |
| --- | --- | --- | --- |
| Deploy | The repository of the website | `contents: read` | No. A new token for each send of the job. |
| Branch check, list of the branches | One repository | `contents: read` | Yes |
| List of the repositories, check of a new Git source | All repositories of the account | `metadata: read` | Yes |
| Commit status | One repository | `statuses: write` | Yes |
| GitHub deployment | One repository | `deployments: write` | Yes |
| Comment on a pull request | One repository | `pull_requests: write` | Yes |

The panel keeps a token in the cache encrypted with `APP_KEY`. It uses a kept token only until
5 minutes before the token stops, for a maximum of about 55 minutes. The panel examines each
token that GitHub gives. It does not use a token with more permissions or more repositories
than it asked for.

## Security

- The private key, the client secret and the webhook secret of the app are encrypted in the
  database. No answer of the API, no job, no log line and no error message has them.
- Only an administrator makes, changes or removes the app.
- The panel keeps a GitHub account only after it verified that the GitHub user who connected
  it controls the account. One GitHub account belongs to one customer.
- Each token can only do what its use needs, in one repository. A deploy token goes only into
  the request to the agent.
- The webhook of the app accepts only a correct signature of the webhook secret of the app.
- The panel calls only `https://api.github.com` and `https://github.com`, with a time limit
  of 10 seconds. It follows no redirect.
- The demonstration mode makes no request to GitHub.

Refer to [security.md](security.md#the-github-app).

## Limits

- The app operates only with github.com, not with GitHub Enterprise Server.
- The panel needs a public HTTPS address, with a certificate that GitHub trusts, for the
  callbacks and the webhook of the app.
- After a rename or a transfer of a repository, change the repository of the website. Until
  then, the events of the repository start no deploy, and the branch check and the feedback
  fail.
- The panel sends commit statuses and GitHub deployments, but no check runs.
- The panel reads a maximum of 500 repositories of an account from GitHub, and keeps the list
  for 60 seconds. The search finds only the repositories in this list. With the API or the CLI,
  you can give a different repository of the account as `OWNER/NAME`.
- The list of the branches shows the first 100 branches of a repository. Type the name of a
  different branch.
- A deploy token stops after one hour. A deploy that waits more than one hour before the step
  "Get the code" fails with an error of Git. Start the deploy again.
- The demonstration mode has a sample GitHub App and one GitHub account of Acme Ltd with two
  repositories. It makes no request to GitHub, so it cannot make an app or connect an account.
- Nobody has tested the app with a real GitHub account yet. The tests use fake answers of
  GitHub. These items are not proven: GitHub accepts the environment name `preview/pr-NUMBER`,
  and GitHub gives the status 422 for a token with the permission **Deployments** that the
  owner of the account did not accept.

## Routes of the API

| Route | Who | What it does |
| --- | --- | --- |
| `GET /api/v1/github/app` | Administrator | Shows the app, or `app: null`. No key and no secret. |
| `PATCH /api/v1/github/app` | Administrator | Changes the private key, the client secret or the webhook secret. |
| `DELETE /api/v1/github/app` | Administrator | Forgets the app and its GitHub accounts. |
| `POST /api/v1/github/app/manifest` | Administrator | Starts the manifest flow. Gives the address of GitHub and the manifest. |
| `POST /api/v1/github/app/callback` | Administrator | Converts the code from GitHub into the app. |
| `GET /api/v1/github/installations` | Scope `websites:read` | Lists the GitHub accounts of the customers that you can see. |
| `POST /api/v1/github/installations/connect` | Scope `websites:write` | Starts a connection. Gives the address of GitHub. |
| `POST /api/v1/github/installations/callback` | Scope `websites:write` | Verifies and keeps the GitHub account. |
| `DELETE /api/v1/github/installations/{id}` | Scope `websites:write` | Removes a GitHub account from the panel. |
| `GET /api/v1/github/installations/{id}/repositories` | Scope `websites:read` | Lists the repositories that the app can read. |
| `GET /api/v1/github/installations/{id}/branches` | Scope `websites:read` | Lists the first 100 branches of a repository. |
| `POST /api/v1/hooks/github` | GitHub | The webhook of the app. |

The administrator routes need the scope `platform`. Refer to
[openapi.yaml](../openapi/openapi.yaml) for the fields and the status codes.

## Messages

| Message | Cause | What to do |
| --- | --- | --- |
| GitHub did not answer. Try again in a few minutes. | A connection error, a time limit, or a status 500 or more from GitHub. | Wait. The jobs of the panel try again. |
| GitHub refused the request because of its rate limit. Try again later. | The rate limit of GitHub. | Wait. The jobs of the panel try again. |
| The GitHub App of the panel does not operate. Speak to your provider. | GitHub refused the key of the app (status 401). | Administrator: change the private key of the app. |
| The GitHub App is suspended on the GitHub account ACCOUNT. Unsuspend it on GitHub. | An owner of the account suspended the app. | Unsuspend the app in the settings of the installation on GitHub. |
| The GitHub App is not installed on the GitHub account ACCOUNT now. Connect the account again. | An owner of the account uninstalled the app. | Connect the account again. The websites keep their repository. |
| The GitHub App has no access to the repository OWNER/NAME. Give the app access to it on GitHub. | The installation does not include the repository. | Add the repository in the settings of the installation on GitHub. |
| The branch BRANCH is not in the repository OWNER/NAME. | The branch does not exist on GitHub. | Type a branch of the repository. |
| Your GitHub user does not control this GitHub account. Sign in to GitHub as the user of the account, or as a user with admin access to each repository of the app. | The installation is not in the list of the installations of your GitHub user. Or your GitHub user is not the user account, or does not have admin access to each repository of the app on the organisation. | Sign in to GitHub as the user of the account or as an owner of the organisation, and connect again. |
| The GitHub App is suspended on the GitHub account ACCOUNT. Unsuspend it on GitHub, then connect the account again. | An owner of the organisation suspended the app before the connection. | Unsuspend the app in the settings of the installation on GitHub, and connect again. |
| The panel can verify at most 1000 repositories of an organisation. Give the app access to fewer repositories on GitHub. | The app can read more than 1000 repositories of the organisation. | Select fewer repositories in the settings of the installation on GitHub, and connect again. |
| The connection is too old, or it is not yours. Start again in the panel. | The state value is used, older than 10 minutes, or for a different user. | Select **Connect a GitHub account** again. |
| The request is too old, or it is not yours. Start again. | The state value of the manifest flow is used, older than 10 minutes, or for a different administrator. | Select **Make the GitHub App** again. |
| The code from GitHub is too old, or the panel used it already. | GitHub refused the code. | Start again. |
| GitHub gave no user authorisation. Speak to your provider. | The app does not have "Request user authorization (OAuth) during installation". | Administrator: turn on this setting in the settings of the app on GitHub. |
| This GitHub account is connected to a different customer in the panel. Remove it there first. | One GitHub account belongs to one customer. | Remove the account from the other customer. |
| The GitHub account of this website belongs to a different customer. Select a GitHub account of the customer of the website. | The website moved to a different customer. | Select a GitHub account of the new customer. |
| The panel has no GitHub App. Speak to your provider. | The administrator did not make the app, or removed it. | Administrator: make the app. |
| The demonstration mode makes no request to GitHub. | The panel is in the demonstration mode. | None. |
| GitHub gave an answer that the panel does not expect. Try again later. | A redirect, a different status, or a token with a different scope. | Try again later. The log of the panel has the status and the request ID of GitHub. |
