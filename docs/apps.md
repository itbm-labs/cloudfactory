# Apps

An app pack adds an app to the panel, for example Joomla. A customer installs the app in a new
website. The panel makes the website, the database and the first administrator of the app.
Then the agent downloads the files of the app and runs the install commands of the app. This
document tells customers, resellers and administrators how to install an app.

An administrator installs the app packs. Refer to [Install a pack](packs.md#install-a-pack).
The contract for the publishers of app packs is in
[The app contract cf-app/1](packs.md#the-app-contract-cf-app1).

WordPress is not an app pack. The panel installs WordPress with its own tools.

Cloudfactory has app packs for some apps, for example Joomla. Refer to
[The app packs of Cloudfactory](packs.md#the-app-packs-of-cloudfactory).

## The catalogue

The **Apps** page shows the apps of the installed app packs. For each app, it shows the name,
the version of the app, the runtimes and the database engines. It also shows how many websites
with an app the plan of the customer allows, and how many websites with an app the customer
has. For a reseller, this number includes the websites of its customers, as for the plan limit.

The catalogue shows only what the panel can make:

- Each runtime has only the versions that the panel has as images. For example, an app for
  PHP 8.5 and PHP 8.4 shows only PHP 8.5 on a panel with no PHP 8.4 image. A runtime with no
  version is not in the catalogue.
- The database engines are only the engines that the panel can make: MariaDB, PostgreSQL and
  the engines of the installed database packs. **No database** is in the list when the app can
  operate with no database.

When the panel has no runtime version of the app, or no engine of the app, the panel cannot
install the app. The catalogue then shows that the app is not available.

With the CLI:

```sh
cf apps list                  # the apps, and the plan values of your customer
cf apps list --customer ID    # the plan values of a different customer
```

The API request is `GET /v1/apps`. Each role can use it. A token needs the scope
`websites:read`. To get the plan values of a different customer, give `customerId`. You must
control the customer. An administrator with no customer gets no plan values.

## The plan limit

The plan limit **Websites with an app** (`apps`) sets the largest number of websites with an app
of a customer. The default is 0: the customer cannot install an app. An administrator sets the
limit for each plan on the **Plans** page. The largest value is 1000.

- Each website with an app counts. This includes a website whose install runs now or failed.
- WordPress does not count.
- The websites with an app of the customers of a reseller also count against the plan of the
  reseller.
- The panel checks the limit when it makes the website. When the limit becomes lower, the
  websites keep their apps.

To free a place, remove a website with an app. The removal of an app pack does not free a
place, because the websites keep their apps.

## What an app needs

The panel refuses the install, and tells you why, when:

- The plan of the customer has no space for one more website with an app.
- The plan of the website gives less memory or less disk space than the app needs. The **New
  website** page shows the smallest memory limit and the smallest disk limit of the app.
- The plan of the website does not have a PHP extension that the app needs.
- The website has no domain. An app needs a website with a domain (the kind `public`).
- The runtime or its version is not a runtime of the app.
- The agent on the server cannot install apps, or does not have the version of the app pack
  that the panel has. The panel selects a server that can install the app when it has one. An
  administrator can update the agent, wait until the server has the pack, or select a
  different server. A customer or a reseller asks the provider.

An app with a database gets a new database and a new database user on the server of the
website. The panel uses a database server of the customer with the selected engine on that
server, with space for one more database. When the customer has no such database server, the
panel makes one. The new database server counts against the plan of the customer. When the
server does not accept new websites, only an administrator can install an app that needs a new
database server there.

## Install an app

1. Open **Websites**, then select **New website**.
2. Type the **Primary domain** of the website.
3. Under **Application**, select the app.
4. Select the runtime and the version. The list has only the versions of the app.
5. Select the database engine.
6. Type the values that the app asks for. Refer to the next table.
7. Complete the form, then select **Create website**.
8. Copy the password of the first administrator to a safe place. The panel shows the user
   name, the password and the link to the administration page of the app one time only.

On the **Apps** page, the button of an app also opens the **New website** page with the app.

You do not have to verify the primary domain before the install. The install uses the name of
the website, for example in the address of the app. The edge proxy serves the domain only after
you verify it. Refer to [Domains](security.md#domains).

The panel asks only for the values that the app needs. The values have these rules:

| Value | Rule |
| --- | --- |
| Title of the site | 1 to 100 characters on one line. It has no control characters, no line separators and no bidirectional controls. It does not start with `-`. |
| User name of the first administrator | 3 to 60 letters, digits, `.`, `_` and `-`. The first character is a letter or a digit. It is not `admin` or `administrator`, because attackers try these names first. |
| Email address of the first administrator | A mail address. The panel keeps it in lower case. |
| Language | A language code and an optional country code, for example `en_GB` or `de`. |
| Time zone | A name of the time zone database, for example `Europe/London` or `UTC`. |

The panel makes the password of the first administrator: 24 letters and digits. The panel
keeps the password encrypted only until the install job ends, or until you remove the website.
The website does not keep it. To use a password of your own, change it in the app.

With the CLI:

```sh
cf websites create news.example.com --app joomla --plan PLAN_ID --engine mariadb \
  --title "Acme news" --admin-user olu --admin-email olu@example.com
```

With no `--image`, the website gets the first runtime version of the app that the panel has.
With no `--engine`, the app gets its first engine. Give a value only when the app asks for it:
`cf apps list --json` shows the fields of each app. The command shows the password of the
first administrator one time.

The API request is `POST /v1/websites` with the object `app`:

```json
{
  "name": "news.example.com",
  "imageId": "01JX0000000000000000000000",
  "app": {
    "pack": "joomla",
    "engine": "mariadb",
    "title": "Acme news",
    "adminUser": "olu",
    "adminEmail": "olu@example.com"
  }
}
```

- `pack` and `engine` are necessary. `engine` is an engine of `databases` in the catalogue.
- Give each value of `fields` of the app. The panel refuses a value that is not in `fields`.
- `app` does not go with `wordpress`, `command`, `installCommand` or `documentRoot`. The app
  gives the commands and the document root.
- For an app with a database, a token needs the scope `databases:write`.

The answer has `app.admin` with `user`, `email`, `password` and `url`. `admin` is null when
the app asks for no administrator.

## While the install runs

The panel makes the website in maintenance mode. The edge proxy gives the maintenance page with
the status 503 for each request to the website until the app is ready. Thus nobody can open the
app before the install makes the first administrator. Refer to
[Maintenance mode](edge.md#maintenance-mode).

The website page shows the app with the status **Installing**. The panel runs these jobs, one
after the other:

1. **Create website NAME**.
2. **Create database NAME**, when the app has a database.
3. **Install APP on NAME**. The agent downloads the files of the app, runs the build commands,
   starts the app, runs the setup commands and checks that the app answers.

The install has at most 120 minutes.

## After the install

When the install is complete, the website page shows the app with the status **Ready** and a
link to the administration page of the app. The panel turns off the maintenance mode, and the
edge proxy serves the app.

The website is a usual website of the customer:

- The cron jobs of the app are on the **Cron** tab of the website. You can change them as each
  other cron job.
- A Node.js or Python app has the start command of the app on the **Runtime** tab.
- The database and its user are on the **Databases** tab.
- A backup of the website has the files and the databases, as for each other website.

These rules apply to a website with an app:

- While the app pack is installed, you can change the runtime and the version only to a
  runtime and a version of the app.
- The panel does not make a staging copy of a website with an app.
- The panel does not install WordPress on a website with an app.
- The panel does not update the app. Use the updater of the app. A new version of the app pack
  is for the next installs only.

## When the install fails

The website page shows the app with the status **Failed** and the error. The error tells you
what failed:

- A download, for example `could not download the archive 1: the server answered with the
  status 404`. The panel does not show the address of the archive or the answer of the server.
- A command, for example `the build command 1 failed with the exit status 1:` and the end of
  the output of the command. The agent replaces each password and each secret of the install
  with `[hidden]`.
- The health check, for example `the app did not pass the health check of / in 300 seconds`.
- The time limit: the install took more than 120 minutes.

For each other error, the panel shows the first line, with at most 300 characters. When the
error shows the inside of the server, for example a path or an address, the panel shows only
the step that failed. An administrator sees the full error of the job on the **Jobs** page.

After a failure:

- The website stays in maintenance mode.
- When a step of the install job fails, the agent stops the website. When the agent refuses
  the install job before the job starts, the website continues to operate.
- The website counts against the plan limit until you remove it.

When the job **Create website NAME** fails, the website has the status **Failed**. To continue
the install:

1. Correct the cause.
2. On the page of the website, select **Try again**. With the CLI: `cf websites retry WEBSITE`.

The panel makes the website again. Then it continues the install with the same database and
the same password of the first administrator. When the administrator changed or removed the app
pack after the failure, the panel makes the website, but it does not continue the install.
Then remove the website and install the app again.

After a different failure, the panel does not try again. To try again:

1. Remove the website. The panel also removes its database, and the agent removes the files of
   the install.
2. Install the app in a new website.

When the error is a download or a command of the app, tell the administrator. The
administrator can ask the publisher of the app pack.

## Limits

- The panel installs an app only in a new website. It cannot install an app in a website that
  has files.
- After a change of the primary domain or of the password of the database user, the panel does
  not change the environment variables of the app. Change the variables on the **Runtime** tab,
  and change the settings of the app in the app.
- After a change of the runtime version, the agent does not run the build commands of the app
  again.
- The panel keeps the backup commands and the restore commands of an app, but does not run
  them yet. An app that keeps data in its files, for example in SQLite, can have a backup with
  data that changed during the backup.
