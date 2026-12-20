# Security model

This document describes how Cloudfactory release 0.1 protects the servers and the websites.
The product specification, section 6.4, gives the requirements.

## Isolation of websites

- Each website has its own Unix user and its own rootless container.
- Each container runs in the gVisor sandbox. gVisor uses its own network stack
  (`network=sandbox`). On a server with KVM, the agent uses the KVM platform. On other servers,
  it uses the `systrap` platform.
- The container has no capabilities, cannot get new privileges and has a read-only root file
  system.
- Each container has its own network namespace (`pasta`). A container cannot connect to a
  different container directly. The SFTP container is the only container that root runs. It
  uses the bridge network of Podman, and the firewall drops its traffic to the private
  service address.
- Each container port is open only on the private service address `169.254.77.1`. An
  nftables rule lets only root and the edge proxy open a website port there, so a website
  cannot connect to a different website. All websites can reach the database ports.
- Each website user has a UID and a GID from 20000 to 59999. The firewall limits each new
  connection of these users. A website cannot connect to the other services of the server
  (for example SSH and the agent port), to private networks, to link-local addresses (for
  example the metadata service of a cloud provider) or to port 25 of other servers. Refer to
  [Firewall](#firewall).
- The home directory of each website user has mode `0700`. The edge proxy does not read the
  files of a website. The website container serves its static files.
- The shared runtime images in `/var/lib/cloudfactory-images` are read-only for the website
  users. Root owns the stores, and the directory has mode `0750` with the group `cf-sites`, so
  only the website users can read them. A website user writes only its own container layer in
  its own home directory. A custom image stays in the storage of its website user.
- SFTP runs in its own container (`cf-sftp`) in gVisor, not in the SSH service of the host.
  Refer to [SFTP](#sftp).
- The agent writes restored files and staging copies as the website user. A symbolic link in
  a backup cannot make the agent write outside the home directory of the website.
- Root owns the directory of a website (`/srv/cloudfactory/sites/<user>`). The website user
  owns only the directory `app` in it. As root, the agent makes and changes only these two
  directories, and it stops if one of them is not a directory. The website user makes the
  directory `app/public`. Thus a symbolic link that a website puts in its own files cannot
  make root change the files of a different website.
- The server applies the disk limit of a website with a user quota. On a file system with no
  user quotas, a new website with a disk limit has its own file system: a disk image, which
  the server mounts on the directory of the website with the options `nodev` and `nosuid`.
  Thus a website that fills its disk cannot fill the disk of the server. Only root can open
  the directory of the disk images (`/srv/cloudfactory/disks`). Refer to
  [architecture.md](architecture.md#disk-limit-of-a-website).

## SFTP

- One SFTP container on each server serves all websites, on port 2200 by default. Port 22 is
  only for the administrators.
- The container runs OpenSSH in gVisor. Root in the container starts sshd, because each session
  must change to the Unix user of its website. The container has only the capabilities
  `CHOWN`, `SYS_CHROOT`, `SETUID`, `SETGID` and `KILL`, cannot get new privileges, and has a
  read-only root file system. sshd needs `CHOWN` to give the terminal of an SSH shell session
  to the website user. Refer to [The SSH shell](#the-ssh-shell).
- After the sign-in, the session runs as the website user, locked in the directory of the
  website (`ChrootDirectory`). The kernel of gVisor checks the file permissions, so a session
  cannot read the files of a different website. A bug in sshd after the sign-in has only the
  permissions of the website user. A user with the SSH shell is locked in a different
  directory, `/srv/cf-shell`. Refer to [The SSH shell](#the-ssh-shell).
- The container sees only the website directories in `/srv/cloudfactory/sites`, and the
  sockets of the SSH shell (read-only). It does not see the home directories, with the Podman
  storage of each user, or the disk image files.
  It gets the mounts of the host below `/srv/cloudfactory/sites` (`rslave`), and it cannot
  give a mount to the host.
- SFTP accepts SSH keys only. A key of a website with no SSH shell cannot open a shell, a
  terminal or a forwarded port. Refer to [The SSH shell](#the-ssh-shell).
- Only a website user with at least one key is in the user list of the container. The agent
  never puts a user with a UID or GID below 1000 in the list.
- The keys and the user list are read-only in the container. Root owns them.
- The container has its own SSH host keys. A problem in the container does not give the host
  keys of the server.
- When SFTP goes off for a website, or the last key is removed, the agent stops the open SFTP
  sessions of that website user. A session does not stay open after the access is removed.
- When a customer is suspended, the panel turns off SFTP for the websites of the customer and
  keeps the keys and the setting **SSH shell**. When the suspension ends, the panel turns SFTP
  on again for these websites. A website gets its SSH shell again only when the plans and the
  image still permit it. The panel refuses to turn on SFTP for a suspended customer and for a
  website in the state `failed`.

## Files, logs, cron jobs, commands and deploys

- The agent does each file operation, each read of the logs, each cron command and each
  build as the Unix user of the website. The root helper has no new command and no new
  operation for these functions.
- The file manager opens the directory of the website as a root directory (`os.Root` in
  Go). The kernel refuses a path that goes out of it, also through a symbolic link. The API
  and the agent check each path with the same rule (`filePath` in `schema/input-rules.json`).
- An extract writes in an `os.Root` of the destination directory. An entry with `..` or an
  absolute name, or a link that goes out of the destination, thus cannot change a file out
  of that directory (zip slip). The agent skips these entries and shows their names in the
  summary of the job.
- An extract does not use the owner or the group of an entry. It removes the bits setuid,
  setgid and sticky, and the write permission for the group and the others. It does not make
  devices, FIFOs or sockets. It refuses an encrypted zip entry.
- An extract stops at 1,000,000 entries or at 64 GiB of file content, also for a small
  archive with a very large content. The disk limit of the website applies too.
- A new archive does not go through a symbolic link: it keeps the link as a link. It does
  not put the owner of a file in the archive.
- A change of permissions does not change a symbolic link and does not go through a link,
  also when it is recursive. The bits setuid, setgid and sticky are not possible. All files
  belong to the website user, and the other websites have other Unix users. Thus the group
  and other permissions do not give another website access to the files.
- A cron command runs in the gVisor container of the website. A build runs in a second
  gVisor container with all capabilities dropped, a read-only root file system and the
  limits of a website. The firewall rules for the website user apply to both.
- A customer controls the commands of its cron jobs and its builds. This gives the customer
  no new rights: the customer can run the same code in its website.
- **Run a command** runs a command in the gVisor container of the website as the website
  user, the same as a cron command. The command has no standard input and a time limit of
  1 hour at most. A website can have 2 commands that run at the same time.
- The panel records each command in the command log of the website before it sends the job:
  the command, the user or the token, the IP address and the time. The result completes the
  entry. The panel also records each command in the audit log. A customer cannot change or
  remove an entry of the command log.
- The command log keeps the last 64 KiB of the output. The output can contain secrets of the
  customer, for example when a command prints an environment variable. Only the users who
  can see the website can read the command log. When a command does not start, the entry
  has the short error for customers, not the error of the server.
- The agent keeps a limited quantity of the output of each command: the first 8 MiB of the
  standard output, and the start and the end of the error output. It discards the remainder
  while the command runs. A command of a customer thus cannot use all the memory of the
  agent with its output. A cron job keeps only the last 16 KiB of its output.
- The panel encrypts the private deploy key, the webhook secret and the build secrets in its
  database. It keeps only the SHA-256 hash of the webhook token. The API gives the names of
  the secrets, not their values. The private key and the secrets are in a job only when the
  panel sends it to the agent. Only a token with the scope to change websites gets the
  webhook address and the webhook secret.
- The address of a webhook has a random token. The panel also checks the signature of each
  request with the webhook secret of the website: HMAC-SHA256 of the body for GitHub, Gitea,
  Forgejo, Gogs and Bitbucket, and the secret token for GitLab. It compares in constant
  time, and refuses a request with no correct signature. Thus a person who knows only the
  address cannot start a deploy. A correct request can start a deploy of the branch, but
  cannot change what the deploy does. The route accepts 30 requests each minute. The panel
  does not start a second deploy while one is in progress: it deploys the last push after
  the deploy. **New address and secret** changes both at once.
- A check of the branch for a deploy on a schedule runs `git ls-remote` in the build
  container of the website, as the website user, with the deploy key of the website. The
  host of the agent runs no Git command. The agent removes the key after the check.
- The website can write in a new release while the step "Get the code" writes the files. The
  Git directory of that step is thus not in the release. It is in the home directory of the
  website user, which the website and SFTP cannot open, and only the build container mounts
  it. Git runs no hook. Thus the website cannot give Git a hook or a configuration file that
  reads the deploy key.
- The migration command runs in the build container, before the switch, with the build
  secrets. A customer controls this command, as it controls the build commands.
- A deploy that builds the image of a website from a Dockerfile runs Buildah in the builder
  image, in the build container of the website: gVisor, the Unix user of the website and the
  limits of the website. Buildah is root only in the user namespace of the website user. The
  container has only the capabilities that Buildah needs for the files of the image (`CHOWN`,
  `DAC_OVERRIDE`, `FOWNER`, `FSETID`, `SETFCAP`, `SETGID`, `SETUID` and `SYS_CHROOT`), cannot
  get new privileges, and sees the release read-only. The build gets no build secrets and no
  deploy key. gVisor keeps the changes of the root file system of the build container, with
  the storage of Buildah, in a file with no name in the directory of the website. Thus the disk
  limit of the website applies to the build: the user quota or the disk image. The built image
  stays in the storage of the website user, as an image of the customer, with no layer of the
  shared image store. Refer to
  [container-images.md](container-images.md#builds-from-a-dockerfile).
- A move to a different server sends a built image only for a website that runs one. The new
  server refuses an archive without the image of the website, and an image part that is larger
  than 64 GiB and than the disk limit of the website. It does not load an image part for a
  website that runs no built image.
- A preview of a pull request clones the branch from the repository of the Git source, not
  from the fork of the pull request. The panel ignores a pull request from a fork. A pull
  request event needs the same signature as a push. Thus a preview gets only the code of a
  branch that a person with push access wrote.
- A preview does not get the environment variables and the build secrets of the website,
  unless the user turns on this setting. The code of a pull request can read them, so the
  hint in the panel tells the user to keep live credentials out of the previews. A preview
  does not run the migration command. A preview in the environment `preview` of a project gets
  the shared variables of the project and of that environment, also when this setting is off
  (refer to [projects.md](projects.md#staging-copies-and-previews)).
- The domain of the previews must be in a verified domain of the customer, or in a DNS zone
  of the customer in the panel. A customer thus cannot take a name of a different customer
  with a preview.
- A preview is a website of the plan of the customer. The website limit of the plan, the
  limits of a website and the limit of the previews (at most 10) apply.
- A user needs the token scope for websites to use these routes. An owner sees only its own
  websites. For a suspended customer, the panel refuses each change of a file, a cron job and
  a Git source, each deploy and each new preview.
- The panel records each change of a file, a cron job and a Git source, and each command
  that a user runs, in the audit log.
  It does not record the content of a file.
- The access log of the edge proxy goes to the agent on `169.254.77.1:19514`. The firewall
  lets only root and the user `cf-edge` connect to the private service address, so a website
  cannot send entries. The agent, not the website, sets the website ID of each route, so a
  request cannot put an entry in the log of a different website.
- The access log has the client addresses, the URIs with their queries, the user agents and
  the referrers of the visitors. It does not have the cookies, the `Authorization` header or
  the other headers. The agent keeps it for 30 days at most. A user reads only the logs of
  the websites that the user can see. Only an administrator reads the server log, which has
  the requests to the panel and the webmail.
- The search of the container log runs as the website user, with the same limits as the file
  manager. The agent removes the control characters from each entry (finding G5-09), and the
  CLI removes them again before it writes to a terminal.
- The visitor statistics are off by default. When they are on, the agent keeps no IP address
  and no full user agent: it keeps the path with no query, the host of the referrer, the
  country, the family of the browser and the name of a robot. The hash of a visitor uses a
  random salt of the day. The salt is in a file of mode `0600`, and the agent deletes it at
  the end of the day. The agent deletes the statistics of a website when they go off or when
  the website goes. Refer to [visitor-statistics.md](visitor-statistics.md#privacy).

## The GitHub App

The GitHub App is optional. With no app, the panel makes no request to GitHub. Refer to
[github-app.md](github-app.md).

- The private key, the client secret and the webhook secret of the app are encrypted with
  `APP_KEY` in the database. No answer of the API, no job, no log line and no error message has
  these secrets, an installation token or a GitHub user token.
- Only an administrator with `platform:write` makes, changes or removes the app. The state value
  of the manifest flow is random (43 characters). It is for one use, for 10 minutes, and for the
  administrator who started the flow. The panel converts the code from GitHub with
  `POST https://api.github.com/app-manifests/{code}/conversions`.
- A new private key must be an RSA key of 2048 bits or more, and GitHub must accept it for the
  same app (`GET https://api.github.com/app`). An error message never has a part of the key.
- A customer can use a GitHub account only after the panel verified that the GitHub user who
  connected it controls the account. The app asks for the user authorisation during the
  installation, so GitHub gives a user authorisation code with the installation. The panel gets
  a user token with the code, and does these checks:
  - The installation is in `GET https://api.github.com/user/installations` of the user. GitHub
    lists an installation when the user can access one of its repositories, so this check is
    not sufficient.
  - A user account: the GitHub user is the account (`GET https://api.github.com/user`).
  - An organisation: the user has admin access to each repository of the installation. The
    list `GET https://api.github.com/user/installations/{id}/repositories` must have each
    repository of the installation (the total of
    `GET https://api.github.com/installation/repositories`), and each repository must have
    `admin`. The panel does not connect a suspended installation of an organisation, or one with
    more than 1000 repositories.

  Then the panel revokes the user token. It does not keep the token. Thus a forged
  `installation_id` in the setup callback gives no access to the repositories of a different
  GitHub account. A collaborator on one repository of an organisation cannot connect the other
  repositories of the organisation.
- The state value of a connection is random (43 characters). It is for one use, for 10 minutes,
  for the user who started the connection, and for the customer. The panel examines again that
  the user can see the customer and that the customer is not suspended.
- One GitHub account belongs to one customer in the panel (`github_installations.installation_id`
  is unique). A customer never sees or uses a GitHub account or a repository of a different
  customer: the routes give 404, and a Git source accepts only a GitHub account of the customer
  of the website. A token of a deploy, a branch check or the feedback is also refused when the
  GitHub account and the website have different customers. A team member with a list of
  websites cannot use the routes of the GitHub accounts, and cannot set or change the GitHub
  account or the repository of a Git source.
- The panel gets a new installation token for a deploy when it sends the job to the agent, not
  when it makes the job. The token can only read the contents of the one repository
  (`contents: read`), and stops after one hour. The job in the database and the job in the queue
  do not have it. The panel examines each token that GitHub gives, and does not use a token with
  more permissions or more repositories than it asked for.
- The agent gives the token to Git in a read-only file in the build container of the step "Get
  the code", not in the address, the command line or the environment. The agent removes the file
  after the fetch. The build commands and the migration command never get the token.
- The tokens of the commit status, the deployment and the comment are limited to the one
  repository and to `statuses: write`, `deployments: write` or `pull_requests: write`. The panel
  keeps them encrypted with `APP_KEY` in the cache, for a maximum of 55 minutes. A queued job of
  the feedback has only IDs.
- The webhook of the app accepts only a correct `X-Hub-Signature-256` of the webhook secret of
  the app. The panel compares in constant time (`hash_equals`). It finds the Git sources by the
  installation, the full name of the repository and the ID of the repository, never only by a
  name. It ignores the events of an installation that no customer connected, and it never makes
  an installation from an event. The events "deleted" and "suspend" of `installation` turn off
  the installation. The panel ignores a delivery that it got already. If an error stops an
  event, the panel forgets its delivery, so that **Redeliver** on GitHub can send the event
  again.
- The panel calls only `https://api.github.com` and `https://github.com`, with a time limit of
  10 seconds, and follows no redirect. It never calls an address from an answer of GitHub. It
  encodes each value in a path.
- A log line about GitHub has the path template, the status and the request ID of GitHub. It
  does not have a body, a header, a token, a key, a JWT or a code.
- The comment on a pull request has only values of the panel, not the title or the branch name
  of the pull request.
- The demonstration mode makes no request to GitHub.

## WordPress

- The agent runs WP-CLI in the gVisor container of the website, as the website user. WP-CLI
  thus has the same rights as the code of the website. The root helper has no new command and
  no new operation for WordPress.
- No shell is between the panel and WP-CLI. The agent gives each argument to `podman exec`
  as it is. The API and the agent refuse control characters in an argument
  (`wpCliArgument` in `schema/input-rules.json`) and more than 40 arguments.
- The passwords of a new site go to WP-CLI on standard input (`--prompt`), not in the
  arguments of a process. The panel encrypts the install request and the payload of the job
  in its database. It removes the install request when it sends the job, and removes the
  passwords and the WP-CLI arguments from the job when the job ends. The API gives the
  password of the first administrator one time.
- The history of the WP-CLI commands and the audit log have each command with `***` in place
  of the value of a password option, for example `--user_pass`. The command `wp eval` and
  other commands can still have a secret in a different argument. The history is visible to
  the users of the customer.
- A user with access to the website can run each WP-CLI command, for example `wp eval` or
  `wp plugin install`. This gives the user no new rights: the user can upload the same code
  with SFTP.
- The restore point is in the home directory of the website user, outside the directory of
  the website. The website, its cron jobs and SFTP see only the directory of the website,
  so they cannot read or change the restore point. It has a dump of the database with the
  data of the site: the files have the mode `0600`.
- A staging copy of a WordPress site never connects to the live database. The agent sets the
  database copy and its own user in `wp-config.php` of the copy before the container of the
  copy starts. When it cannot, the job fails and the copy does not start. The website user
  of the copy reads and writes the file (CF-05), so a symbolic link to a file of the live
  site gives an error, not a change of the live site. The password goes on standard input.
- A staging copy of a WordPress site asks search engines not to index it (`blog_public` is
  0), and its automatic updates are off.
- WordPress does not update itself: the panel writes `AUTOMATIC_UPDATER_DISABLED` to
  `wp-config.php`. The panel does each update with a restore point and a health check, in
  the maintenance window of the server or when a user starts it.
- A sign-in link of WordPress works one time, for 5 minutes from when the agent writes it.
  The link always uses `https`, and the host is the name or a verified domain of the
  website. The panel does not keep the token of the link. The site keeps only the SHA-256
  hash of the token, and the must-use plugin `cloudfactory-sign-in.php` removes it at the
  first sign-in. The job of the link is not in
  the history of WP-CLI commands. A user with access to the website can sign in as each user
  of the site. This gives the user no new rights: the user can change the code of the site.
- A new password of a WordPress user goes to WP-CLI on standard input. The API gives it one
  time, and the panel removes it from the job when the job ends.
- The debug mode never sets `WP_DEBUG_LOG` to `true`, because each visitor can read
  `wp-content/debug.log`. It sets `WP_DEBUG_DISPLAY` and `WP_DEBUG_LOG` to `false` before
  `WP_DEBUG`, so the visitors never see the errors.
- The access list of wp-admin is a rule of the edge proxy, not of WordPress. Thus a plugin
  with an error cannot open wp-admin. The rule also covers the paths after a PHP file, for
  example `/wp-login.php/x`, because PHP runs the first PHP file in the path. Refer to
  [wordpress.md](wordpress.md#access-to-wp-admin).
- The sign-in limit and the password-protected paths also cover the paths after a PHP file
  in the list, for example `/xmlrpc.php/x`.
- A token needs the scope `websites:write` for WordPress, and also `databases:write` to
  install WordPress, because the install makes a database. For a suspended customer, the
  panel refuses each WordPress change.
- The panel records each install, check, update, roll back, change of the settings and
  WP-CLI command in the audit log.

## The web terminal

- The shell of the web terminal runs in the gVisor container of the website as the website
  user, the same as **Run a command**. It has the limits of the website. The root helper
  starts it in a PTY with `runuser -u <user> -- podman exec -it`. The worker cannot start a
  terminal as root or as a different user.
- The panel records each terminal session: the user or the token, the IP address, the times,
  the reason of the end and the exit code. The panel also records each session in the audit
  log. The command log of the website keeps each command line of the session, with the user
  and the IP address of the session. A customer cannot change or remove a session or its
  commands.
- The agent finds the command lines in the output of the terminal, not in the keys. Thus the
  command log does not have a password that the shell does not show. These limits apply:
  - The command log has the line that the terminal showed when the user pressed Enter. When
    a program in the shell shows its own prompt, for example a database client, the command
    log can also have the lines that the user typed there.
  - The agent follows at most 4 lines that the user ended with Enter and that the output did
    not show yet. The browser sends a paste in one message, and the agent reads no output
    between the lines of one message. Thus the command log gets at most 4 commands from a
    paste of many lines. The recording has the output of the other commands.
  - A full-screen program, for example an editor, gives no commands. The recording has its
    output.
  - A user can hide a command from the command log, for example with a script that does not
    show its input. The recording of the output and the time of the session stay.
- The recording has the output of the terminal, to 1 MiB. It does not have the keys. The
  output can contain secrets of the customer, for example when a command prints a
  configuration file. Only the users who can see the website can read the recording.
- When the panel does not get the commands for 2 minutes, the agent closes the terminal. Thus
  a user cannot continue to type commands that the command log does not keep.
- The agent reports each open terminal to the panel each 30 seconds, also when it has no new
  command. The panel checks the plan switch, the suspension of the customer and the state of
  the website again at each report. When the panel refuses the terminal, the agent closes it.
  When the panel does not answer for 5 minutes, the agent closes it too.
- When the connection closes, the agent sends `SIGHUP` to the process group of the shell, and
  `SIGKILL` after 5 seconds, because `podman exec` does not stop the process in the container.
  A program that leaves the process group, for example with `setsid`, can continue to run, the
  same as in the container of the website.
- The terminal relay (`cf-panel-terminal`) is a separate container on the panel server. It has
  no capabilities and a read-only root file system. It reads only `APP_KEY`, and it has no
  connection to the database. It copies the messages between the browser and the agent and
  does not keep them.
- Each side connects to the relay with a ticket. A ticket is the HMAC of the role, the
  session and the time limit, with a key that the API and the relay make from `APP_KEY`. A
  ticket is good for one connection. The browser ticket is in the address of the WebSocket,
  because a browser cannot add a header to a WebSocket. It is good for 60 seconds, so a copy
  of it in a log cannot open a terminal later. The agent ticket is in a header, and it is good
  for 5 minutes. The database of the panel does not keep the agent ticket.
- The agent connects to the relay address that the panel gives in the job, with the TLS
  settings of its connection to the panel. The agent on the panel server connects to the
  relay port on the private service address through the root helper. The agent refuses a
  relay address with a path, a user name or a query, and an `http` address that is not the
  relay port on the private service address.
- A website can have 2 open terminals. The shell closes after 30 minutes with no input, and a
  session closes after 12 hours. The API accepts 30 new terminals each minute from one user.

## The SSH shell

The owner of a website can use SSH with the SFTP key of the website: a shell, a command such as
rsync, Git, Composer or WP-CLI, and SFTP. The session runs in the container of the website.
The command log keeps the command line of each SSH session and the commands typed in a
terminal. These rules apply:

- The SSH shell is off by default. The plan of the website must have the switch `ssh_shell`
  (off in a new plan), SFTP must be on, and the owner must turn on **SSH shell** for the
  website. For a customer of a reseller, the plan of the reseller must also have the switch.
  Only a website with a built-in image of Cloudfactory can have the shell. A pack image and a
  custom image cannot have it.
- When the website gets a plan with the switch off, when its plan loses the switch, or when
  the website gets a pack image or a custom image, the panel turns off the SSH shell of the
  website. When SFTP goes on again and the plans or the image do not permit the shell, the
  panel turns off the shell too.
- These cases do not turn off the setting **SSH shell** of a website:
  - The plan of the reseller does not have the switch. The panel then refuses the sessions of
    the website. When the website gets a different plan with the switch, it keeps the
    setting. When SFTP of the website goes on again, the panel turns off the shell.
  - A suspension of the customer turns off SFTP. The website keeps the setting.
  - The website moves to a different server. The new server gets the setting. When the plan
    or the image of the website changes during the move and does not permit the shell, the
    panel then turns off the shell on the new server.
- The SSH service is sshd in `cf-sftp`. sshd gives the shell only to the members of the group
  `cf-shell`. The agent puts a website user in this group only when the panel turned the shell
  on. Each other user keeps the global settings of `images/sftp/sshd_config`: SFTP only, in the
  directory of the website.
- sshd locks a member of `cf-shell` in the chroot `/srv/cf-shell` and runs the forced command
  `/cf-ssh`. The chroot has only this program and the mount point of the sockets. Root owns
  them, and only root can change them. The login shell of the user in the container is
  `/cf-ssh` too.
- `/cf-ssh` is a small static program with no logic for the session. It sends the facts of the
  session to the agent: the command, the terminal and its size, and the client address. Then
  it copies the bytes. The agent decides what runs. `/cf-ssh` refuses a UID that is not in the
  range of the website users.
- The root helper makes the directory `/run/cloudfactory-ssh/<uid>` for each website user with
  the shell. The worker of the agent owns it, its group is the group of that website user, and
  its mode is `0750`. The worker binds the socket `ssh.sock` in it. The parent directory has
  the mode `0711`, so a user cannot list the directories of other websites.
- `cf-sftp` mounts `/run/cloudfactory-ssh` read-only at `/srv/cf-shell/sock`. gVisor runs with
  `host-uds=open`: a process in the sandbox can connect to a socket of the host, but it cannot
  make one. The SSH sockets are the only sockets of the host in the mounts of `cf-sftp`.
- The agent identifies the website user of a session in three ways:
  - By the path. `/cf-ssh` runs as the website user, and it can connect only to the socket in
    the directory of its own group. The sentry of gVisor and the kernel of the host check the
    permissions with the UID and the GID of the session.
  - By the credentials of the peer (`SO_PEERCRED`). The UID and the GID must be the UID and
    the GID of the website. The agent refuses the UID 0, so it refuses all sessions when gVisor
    does not give the credentials of the session.
  - By the panel, which approves each session.

  The agent takes the website from the socket that accepted the connection, never from the
  message of `/cf-ssh`.
- Each session runs in the gVisor container of the website, as the website user, with the
  limits of the website: `runuser -u <user> -- podman exec`, the same as the web terminal. The
  firewall rules of the website user apply. The session sees the same files as the website, and
  starts in `/app`. sshd and `/cf-ssh` do not run the command.
- The SFTP of a member of `cf-shell` also runs in the container of the website: the SFTP server
  of OpenSSH in the image, in `/app`, with the umask `0027`. Thus it needs the website, the
  agent and the panel. When the website is stopped, or the agent or the panel is not available,
  the user cannot use SFTP. When the shell goes off, the user gets the SFTP of the chroot again.
- `podman exec` runs with no detach keys (`--detach-keys=`). Thus binary data from rsync, Git
  or SFTP cannot detach the session.
- The agent asks the panel before each session (`POST /api/agent/v1/ssh-sessions`). The panel
  checks the SSH shell and SFTP of the website, the image, the plan switch, the suspension of
  the customer, and that the website runs. The plan switch does not apply to SFTP. When the
  panel refuses, or does not answer in 15 seconds, nothing runs, and `/cf-ssh` writes the
  reason to stderr. sshd does not send stderr to an SFTP client, so an SFTP client sees only
  that the connection closed.
- The agent reports each open session to the panel each 30 seconds, also when it has no new
  command. The panel checks the session again at each report. When the panel refuses the
  session (409) or does not know it (404), the agent closes the session with the reason of the
  panel. When the panel refuses the commands with a different status from 400 to 499, for
  example 422, the agent closes the session at once. When the status is 422 or 413, the panel
  does not keep the commands of that report. The agent writes their number to its log, and it
  sends the end report without them. When the panel refuses the commands of the end report in
  the same way, the agent sends the end report again with no commands. Thus the panel gets the
  end of the session and the recording. A status 429 is not a refusal: the agent sends the
  report again. When the panel does not answer for 5 minutes, the agent closes the session.
  Thus a change of the plan, a change of the plan of the reseller, a suspension or a stop
  closes the open sessions in 30 seconds. The web terminal has the same reports.
- The panel records each SSH session: the actor `SSH key`, the client address, the mode, the
  times, the reason of the end and the exit code. It adds the command to the command log of
  the website, with the source `ssh`, before the command starts. A customer cannot change or
  remove a session or its commands. The panel records the change of the SSH shell of a website
  in the audit log, not each session.
- The command log shows a control character in a command as an escape, for example `\n`. It
  shows a backslash as `\\`. Thus a new line and the text `\n` give different lines. The
  agent refuses a command that has more than 8000 characters in the command log, with the
  escapes (`sshCommandChars` in `schema/input-rules.json`). It also refuses a command that is
  not valid UTF-8 or that has a NUL character. Thus the command log does not cut a command line.
- The panel removes the spaces and the invisible characters, for example U+2800, at the start
  and at the end of each command in a report. It does not keep a command that is then empty,
  and it keeps the other commands of the report.
- These limits of the command log apply:
  - A command with no terminal, for example `rsync --server …` or `git-upload-pack`, gives
    only its command line. The command log does not have its input or its output.
  - `ssh host sh < script` gives only `sh`. The command log does not have the script.
  - A shell with no terminal (`ssh -T host < script`) gives the fixed line
    `(shell with no terminal: its input is not in the log)`.
  - With a terminal, the agent follows at most 4 lines that the client ended with Enter and
    that the output did not show yet. `/cf-ssh` sends the input of each read to the agent in
    one frame of at most 32 KiB. The agent reads no output between the lines of one frame.
    Thus the command log gets at most 4 commands from each frame, for example from a paste of
    many lines or from the input of `ssh -tt host < script`. A script of more than 32 KiB, or
    a script that arrives in parts while the output comes back, gives more frames, and thus
    it can give more commands. The other commands are only in the recording, which stops at
    1 MiB.
  - SFTP has no entry for each file operation. The panel records the session with the mode
    `sftp`, and no command.
  - Only the journal of `cf-sftp` has the fingerprint of the key of a session
    (`Accepted publickey`).
- With a terminal, the agent finds the command lines in the output, the same as in the web
  terminal, and records the output to 1 MiB. A session with no terminal has no recording.
- The keys of a member of `cf-shell` have the options `restrict,pty`: `restrict` turns off all
  forwarding and `~/.ssh/rc`, and `pty` permits a terminal again. The keys of the other users
  have `restrict`. sshd also has `DisableForwarding yes`, `PermitUserRC no` and
  `PermitUserEnvironment no` for all users, and no `AcceptEnv`. Thus a client cannot forward a
  port, a socket or the agent, and cannot set an environment variable, for example
  `LD_PRELOAD`. The session gets the variables of the website, `HOME=/tmp`, and `TERM` when it
  has a terminal. The agent checks `TERM` with the rule `terminalType`.
- These limits apply to the sessions:
  - A website can have 4 SSH sessions at the same time, in addition to its 2 web terminals. A
    server can have 32 SSH sessions.
  - A website user can have 4 connections that did not start yet, and a server 64. `/cf-ssh`
    must send the facts of the session in 10 seconds.
  - A session with a terminal closes after 30 minutes with no input. A session with no
    terminal closes after 60 minutes with no data in the two directions. Each session closes
    after 12 hours.
  - The agent accepts 120 new SSH sessions each minute for one website, with a burst of 30.
    When a website opens more, `/cf-ssh` writes
    `Too many SSH sessions opened for this website. Wait a minute.`
  - The panel accepts 150 new SSH sessions each minute for one website, and 1200 each minute
    from one server. Thus one website can use at most 150 of the 1200 sessions of its server
    in one minute. When the panel refuses a session for these limits, `/cf-ssh` writes the
    reason of the panel. The agent does not ask the panel again.
  - The panel counts a request for these limits only after the agent check (the token and the
    client certificate). Thus a leaked token alone cannot use up the limits of a server.
  - These limits count each session, also each SFTP session of a website with the shell.
    Thus the agent or the panel can refuse a tool that opens many sessions, for example
    Ansible with no pipelining, which opens some sessions for each task. Turn on pipelining
    in Ansible.
- These events close the SSH sessions of a website:
  - The SSH shell or SFTP goes off, or a key goes away. The agent stops the sessions of the
    user in `cf-sftp` (`pkill`). When the shell goes off, the root helper also removes the
    directory of the socket, and the worker closes the socket.
  - The website stops, or the panel removes it.
  - The panel refuses a report of the session.
  - A time limit ends.
  - The agent stops or restarts.
- When a session closes, the agent sends `SIGHUP` to the process group of the session in the
  container, and `SIGKILL` after 5 seconds. A process that leaves the process group, for
  example with `setsid` or a double fork, does not get these signals. It can run until the
  container of the website starts again. This is the same as a process that the code of the
  website starts.
- A restart or an update of the agent closes all SSH sessions of the server, also a long rsync.
- When an update changes the unit of `cf-sftp`, for example to a new image, the agent starts
  `cf-sftp` again. This closes all SFTP sessions of the server. The update to the first
  release with the SSH shell always does this, because the unit gets the mount of the sockets.
- The exit codes 125, 126 and 127 of Podman look like the exit codes of the command.
- A session with no terminal sends the exit code after the end of its output, as sshd does.
  Thus a program that continues in the background and keeps stdout open also keeps the
  session open. The session then closes when the client closes it or when a time limit ends.
- With a terminal, the agent continues to read the output of the terminal after the command
  ends, until no output comes for 2 seconds. While the client is slow to read the output, the
  agent waits for it. Thus a slow client gets all the output, for example of
  `ssh -t host cat big-file`. A program that continues in the background and writes to the
  terminal each 2 seconds or more frequently also keeps the session open. The session then
  closes when the client closes it or when a time limit ends.
- When the command ends, the agent waits for a slow client to read the last output and the
  exit code. It waits for the idle time of the session at most: 30 minutes with a terminal, 60
  minutes with no terminal. When the agent closes a session, it waits for 5 seconds at most.
  The end report does not wait for the client: the agent sends the reason of the end, the
  exit code, the last commands and the recording to the panel during this wait. The session
  counts for the limits of the sessions until the client has the exit code or the wait ends.
- stdout and stderr of a session go through one connection. A client that stops reading
  stderr thus also stops stdout. OpenSSH always reads the two.
- Root in `cf-sftp` can change to each website user, and it can read and write the files of all
  websites. With `CHOWN`, it can also change the owner of these files. With the SSH shell, root
  in `cf-sftp` can also connect to the socket of each website that has the shell, as its
  website user. Thus it can run commands in the container of that website, with the
  environment variables (secrets) and the network address of the website. These items limit
  this: only the websites with the shell have a socket, the panel checks each session, and the
  worker of the agent writes the command log. The only full correction is one sshd for each
  website.

## Databases

- Each customer has its own database servers on a server. A database server is one
  container with one engine: MariaDB, PostgreSQL or Valkey. Each container is its own gVisor
  sandbox with its own data, superuser password and limits for the CPU, the memory and the
  disk space. A customer thus cannot read the data of a different customer through a fault
  of a database engine, and cannot use the CPU time, the memory, the disk space or the
  connections of the database server of a different customer.
- The disk limit of a database server is a user quota of its Unix user. On a file system
  with no user quotas, it is a file system with the size of the limit (a disk image on a
  loop device). A database server that fills its disk cannot fill the disk of the server.
  Refer to [architecture.md](architecture.md#disk-limit).
- The firewall lets a website connect only to the database address of its customer, on the
  ports of the database servers of its customer (refer to [Firewall](#firewall)). A website
  cannot open a connection to the database servers of a different customer, also when it
  knows a user name and a password.
- The websites of one customer on a server can connect to all database servers of the
  customer there. The database users and their permissions keep these websites apart. A
  customer that needs more separation for one website makes a second database server for
  it: the websites then do not use the same memory, disk space or connections.
- Each database user has a limit for its connections at the same time: 100 for MariaDB and
  80 for PostgreSQL. The application of one website thus cannot use all connections of a
  database server.
- A PostgreSQL user cannot connect to the databases `postgres` and `template1`.
- The plan of a customer limits the number of its database servers. The plan of a database
  server limits the number of its databases. Only an administrator sets limits that are
  different from the plan.
- The name of each database and each database user starts with the Unix user of the website,
  for example `u1a2b3c_shop`. Two accounts cannot use the same name. The agent refuses a name
  without this prefix and the system names, for example `mysql` and `postgres`.
- A database user can have access to more than one database of the same website. Each pair of
  user and database has its own permission: `readonly` or `readwrite`. For example, a sync user
  can have `readonly` access to the production database and `readwrite` access to the staging
  database.
- The agent refuses to make a database that exists. It does not give access to a database of a
  different website.
- A MariaDB user with the access "website" connects only from `169.254.80.1`, the address
  that a database server of a customer sees for a website container. A user with access from
  all hosts must use TLS.
- A backup keeps the SHA-256 sum of each database dump. Before a restore, the agent compares the
  dump with this sum. If they are different, the agent stops. The restore uses a temporary
  database user with the permissions of the website only.
- A Valkey database is a database number and a user with the name of the database. The access
  rules of Valkey keep the user in its database number: the user cannot select, move, copy to,
  swap or empty a different database. The user gets no command of an administrator (for
  example `CONFIG`, `ACL`, `MONITOR`, `CLIENT LIST` and `CLIENT KILL`), no function, and no
  list of the channels. It can use only the channels with a name that starts with the prefix
  of the website. Each connection needs a user and a password: Valkey has no user with no
  password.
- The Valkey users are not limited to a client address in Valkey, because each connection of
  a website comes from the same address. The firewall lets only the websites of the customer
  connect to a Valkey database server, and each connection needs the password. A Valkey user
  cannot have the access "anywhere".
- `INFO` shows numbers of the Valkey server to each Valkey user, for example the number of
  keys of each database number and the memory in use. It shows no keys and no values.
- All the Valkey databases of one database server use the memory of that database server. A
  website that fills the memory makes Valkey remove keys of the other websites that use the
  same database server. It cannot remove keys of a different database server or of a
  different customer. Thus Valkey is for data that an application can make again.
- Each database is in a database server of the customer of its website. Cloudfactory has no
  database container that the websites of different customers share. The agent refuses a
  request for a database or a database user that has no database server, and a database
  server of a different customer.

## Storage

> Not tested on a real server. The requests to the S3 API of SeaweedFS (the public access
> block, the CORS rule, and the requests of the panel) have tests with a fake S3 server only.
> The route of the edge proxy that refuses the requests with no signature has a test of its
> configuration only. The ACL rules come from the source of SeaweedFS 4.55.

- Each customer has its own storage instance on a storage server: one SeaweedFS process in
  its own gVisor sandbox, with its own Unix user and its own limits for the CPU, the memory
  and the disk space. A fault of SeaweedFS that gives access to the data of a different
  identity, for example CVE-2026-54917 or CVE-2026-58372, thus gives access only to the data
  of the same customer. Refer to [storage.md](storage.md#why-one-process-for-each-customer).
- The disk limit of a storage instance is a user quota of its Unix user, or a disk image on
  a file system with no user quotas. The bucket quota of SeaweedFS is soft, so Cloudfactory
  does not use it as the limit.
- The container publishes only the S3 API, on a port from 18000 to 18999 of the private
  service address. Only root and the edge proxy can connect to it. The master, the volume
  server and the filer listen only on `127.0.0.1` in the container. The IAM API, the
  embedded IAM API on the S3 port, WebDAV, SFTP, the Iceberg endpoint and the Lance endpoint
  are off.
- The first identity file of a new storage instance has only the identity `cf-agent`, and no
  key of a customer. SeaweedFS refuses each request that has no key of the identity file
  `s3.json`, with two exceptions. It answers the preflight request of a browser (`OPTIONS`)
  with the CORS rule of the bucket. It lets a request with no signature read an object with a
  public ACL, but the public access block of each bucket stops this. Root owns the identity
  file and its directory. Only the group of the Unix user of the storage instance can read
  them, so SeaweedFS can read the keys but cannot change them.
- The panel keeps each secret key of an S3 key encrypted with `APP_KEY`. It shows the secret
  key one time only: in the answer to the request that makes the key. The list and the details
  of a key show only the access key ID.
- The job that the panel keeps does not have the secret keys. The panel adds the current keys
  only when it sends the job to the agent.
- The worker of the agent gives the keys and the panel key to the root helper on its socket,
  not on a command line. The root helper examines each key, each grant and the panel key, and
  writes `s3.json` itself. The commands of `weed shell` go on its standard input.
- No key has the S3 action `Admin` or `DeleteBucket`. A key cannot make or remove a bucket,
  and it cannot change the public access block, the policy or the CORS rule of a bucket. Each
  action of a key applies only to the buckets of its grants. The IAM API is off, so a key
  cannot make keys.
- A key with the access `write` has the S3 actions `WriteAcp` and `ReadAcp`, and a key with
  the access `read` has `ReadAcp`. SeaweedFS examines `WriteAcp` for each upload with an ACL
  header, also `x-amz-acl: private`, and Laravel (Flysystem) sends an ACL with each upload.
  Each bucket has a public access block with its four values true.
  SeaweedFS then refuses each public ACL (a grant to `AllUsers` or `AuthenticatedUsers`, for
  example `public-read`) with the status 403, and ignores the public ACLs when it reads an
  object. Thus a key can set only ACLs that are not public, and it cannot make an object or a
  bucket public. Refer to [storage.md](storage.md#acls).
- The agent sets the public access block in the step **Configure bucket** of the job of the
  bucket. This step comes before the step that gives the bucket its route in the edge proxy.
- The edge proxy refuses each request for a bucket with no signature, with the status 403:
  a request with no `Authorization` header that SeaweedFS examines (it starts with `AWS` or
  `Bearer`) and with no query parameter that makes SeaweedFS examine a presigned link
  (`X-Amz-Credential` or `AWSAccessKeyId`). SeaweedFS reads a request with only
  `X-Amz-Signature` or `Signature` as a request with no signature, so the edge proxy refuses it
  too. SeaweedFS also reads an unsigned streaming upload with a different `Authorization`
  header as a request with no signature. The query parser of Go reads no parameter of a query
  with more than 10000 parameters, so the edge proxy also refuses a request with a query of
  1000 parameters or more and no such header. `OPTIONS` and the form of a browser upload (a
  `POST` with `multipart/form-data` and no query) go to SeaweedFS: a preflight request has no
  signature, and a form upload has its signature in the body. This check does not depend on
  the access control of SeaweedFS. The edge proxy removes the `Connection` header
  before it sends a request, so that the proxy cannot remove the `Authorization` header that
  the check found. The edge proxy does not examine the signature: SeaweedFS does. The edge
  proxy does not change the `Host` header or the path, because the signature includes them.
  Refer to [storage.md](storage.md#requests-with-no-signature).
- Each storage instance has the identity `cf-agent` with the S3 action `Admin` for all its
  buckets. Only the root helper uses it, to set the public access block and the CORS rule of
  a bucket. The root helper makes its key one time with `crypto/rand`, and keeps it in
  `config/cf-agent.json` (mode 0600, owner root). The worker of the agent and the panel never
  get the secret key. The worker gives only the ID of the storage instance, the port, the
  bucket and the CORS origins (`storage.bucket.config`), and the root helper examines them
  again. The root helper sends the requests only to the private service address. SeaweedFS
  also reads the key in `s3.json`, and the key also operates through the edge proxy. A person
  who reads `s3.json` or `cf-agent.json` thus controls all the buckets of that storage
  instance.
- Each storage instance has a panel key, the identity `cf-panel`, with the S3 actions `List`,
  `Read`, `Tagging` and `Write` for all its buckets. The panel uses it for the bucket browser
  and the presigned links. The panel keeps its secret key encrypted with `APP_KEY`, and no API
  answer has it. The panel sends it only to the storage server of the storage instance, in the
  jobs that write the keys. The panel key has no `Admin`, `DeleteBucket`, `ReadAcp` or
  `WriteAcp` action. A storage instance has the buckets of one customer only, so the panel key
  gives access only to the data of that customer. Refer to
  [storage.md](storage.md#the-panel-key).
- A presigned link of the panel is valid for 1 minute to 7 days. Anyone with the link can
  download that object, or upload it with a link for `put`, until the link expires. The panel
  cannot cancel a link. The audit log records each link and each removal of an object.
- The panel refuses an object key with a control character, a `/` at the start, `//`, or a
  part `.` or `..`. The edge proxy cleans such a path, and could send the request to a
  different bucket.
- SeaweedFS starts with `-s3.allowedOrigins=` with no value. A bucket with no CORS rule thus
  gives no access to a browser on a different origin. The default of SeaweedFS is all origins.
  Each bucket gets a CORS rule with the origins of the panel and the origins of the customer.
  A CORS rule gives no access alone: each request also needs a key or a presigned link.
- The storage variables of a website are not in `websites.environment`, in the jobs in the
  database, in the exports, in the previews or in the staging copies. The panel adds them only
  when it sends a job with the website, and only while the key of the website is active. The
  key of a website has a write grant for the bucket of the website only. The panel never shows
  its secret key. Refer to [storage.md](storage.md#website-storage).
- A user who turns the storage of a website on or off needs write access to the websites and
  to the storage (`websites:write` and `storage:write`). Of the team roles, only Manager has
  the two scopes. A user who can change a website can
  read its environment variables, for example in the web terminal. Without the second scope, a
  Collaborator could attach a bucket of the customer to a website and read a write key for it.
  A team member with a list of websites cannot turn the storage on or off.
- Each removal of a website removes the key of the website, also the removal of a preview.
  The panel refuses to turn on the storage of a website while its removal runs, and removes a
  key of the website again when the agent has removed the website.
- The panel accepts a grant only for a bucket in the storage instance of the key.
- The automatic creation of buckets is off (`-s3.autoCreateBucket=false`). An upload to a
  bucket that does not exist does not make the bucket. Only the panel makes buckets, so each
  bucket name is unique on all storage servers.
- The route of the edge proxy sends each request to a storage instance by its path only. The
  route does not keep the customers apart. The storage instance keeps them apart: it has only
  the keys of its own customer. Thus a request with a key of a different customer gets the
  status 403. Refer to [storage.md](storage.md#the-edge-proxy).
- The Unix user of a storage instance has a UID from 10000 to 19999. The firewall refuses each
  new connection of these users, so SeaweedFS cannot open a connection to the internet, to a
  private network or to a service of the server.
- The container has no capabilities, `NoNewPrivileges` and a read-only root file system.

## Email

- One mail server (Stalwart) on a server has the mail of all customers of that server. The
  panel permits a change of a mail domain, a mailbox or an address only to a user of its
  customer, to the reseller of that customer and to an administrator.
- The container `cf-mail` runs in gVisor as the Unix user `cf-mail`, not as root. It has no
  capabilities, cannot get new privileges, and has a read-only root file system.
- The management API of the mail server has all rights on the mail. It is a part of the JMAP
  API, on the private service address `169.254.77.1:19025`, which the firewall keeps for root
  and the edge proxy. Each request also needs the password of the administrator. The worker of
  the agent connects through the root helper.
- The worker cannot run a program as `cf-mail`, and cannot run a program in the container.
  The root helper lets it only pull the image of this agent version, and start and stop the
  service.
- The root helper makes the unit, the settings and the firewall rules from its own settings.
  The worker sends only the host name, and the root helper examines it.
- The root helper copies the certificate of the mail host name from the storage of the edge
  proxy. The user `cf-edge` owns that storage, so the root helper reads the files with no
  symbolic links, and accepts only a certificate for the host name with its own key.
- The panel sends the bcrypt hash of a mailbox password to the agent. The panel does not keep
  the password, and the job record has no hash after the job. An import from a different
  panel keeps the hash of the old server (SHA-512-crypt, SHA-256-crypt or MD5-crypt), so that
  the mailbox keeps its password. The mail server can check these hashes.
- A customer adds a domain that a different customer could own only after a DNS TXT record
  shows that the customer controls the domain, as for a website domain.
- The mail server opens connections only to the DNS and to the ports 25, 465, 587 and 2525 of
  public addresses. The ports 465, 587 and 2525 are for an outbound relay. It cannot connect
  to a service of the server, to a private network or to the metadata service of a cloud
  provider. The one exception is its virus scanner on `169.254.77.1:19028`, while the virus
  scan is on.
- The panel keeps the password of an outbound relay encrypted with the key of the
  application. The job record does not have it: the panel adds it each time that it sends the
  job. The API never shows it again.
- The mail server refuses mail for a domain that it does not have (no open relay). A mail
  program must sign in to send mail.
- The sending limits apply only to the mail that a signed-in user sends through the mail
  server of the panel. A website that sends mail directly to port 25 of other servers (the
  option `--allow-website-smtp`), or through an external SMTP server, for example on port 587,
  has no sending limit. The panel does not count this mail. Refer to
  [architecture.md](architecture.md#sending-limits).
- The delivery log of a mail server has the mail of all its customers. The panel always sends
  the domains of the user to the agent, and the agent gives only the entries of those
  domains. An entry from a mailbox of a different customer has only the recipients in the
  domains, with no mailbox and no address of the client. The sender does not see the
  destinations of an alias or a forwarder of a different customer. The search of a domain
  starts when the panel added the domain, so a new owner of a domain name does not see the
  mail of the earlier owner. Only an administrator searches a full mail server. The root helper reads the journal only for the user `cf-mail` and the unit
  `cf-mail.service`, and takes only numbers from the worker. The agent removes the control
  characters from the texts of the senders and of the other mail servers.
- A private key that the panel makes is protected with the password of the mailbox, and the
  panel keeps it encrypted with the key of the application. Only the customer of the mailbox,
  its reseller and an administrator can download it, and each download is an audit event.
  Somebody with the database of the panel and the key of the application still needs the
  password of the mailbox to use the private key.
- The webmail runs as the Unix user `cf-webmail`, not as `cf-mail`. It cannot read the data
  store of the mail server. It has no capabilities, cannot get new privileges, and has a
  read-only root file system. The worker cannot run a program as `cf-webmail` or in its
  container.
- The virus scanner of the mail runs as the Unix user `cf-mail-scan`, not as `cf-mail` or
  `cf-scan`. clamd reads hostile mail, so it runs in gVisor. It has no capabilities, cannot
  get new privileges, and has a read-only root file system. It cannot read the data store of
  the mail server.
- The scanner mounts the signatures read-only. Only `cf-scan` can change them. Thus a message
  that attacks clamd cannot change the signatures of the malware scan of the websites.
- The scanner opens no connection: the firewall refuses each new connection of
  `cf-mail-scan`. The firewall keeps the port of the scanner (`169.254.77.1:19028`) for root
  and the mail server (the set `service_access`). The edge proxy cannot connect to it.
- When the agent brings a new scan image, the root helper stops the scanner and removes the
  rules of the scanner from the firewall. Then it pulls the image as `cf-mail-scan`, and puts
  the rules back. During this time, the mail from the internet gets a 451.
- The worker cannot run a program as `cf-mail-scan` or in its container. The root helper lets
  it only pull the scan image of this agent version, and start and stop the service.
- The virus scan examines only the mail from the internet. The mail that a user of the server
  sends is not scanned. When the scanner does not operate, the mail server asks the senders
  to send again later (451). It does not accept mail while the scanner does not answer. A
  mail cluster has no virus scan. Refer to
  [architecture.md](architecture.md#virus-scan-of-incoming-mail).
- ClamAV does not examine the content after its size limits or the content of an encrypted
  archive. It marks such a message as clean. A clean result does not prove that a message
  has no malware.
- The scanner keeps the messages that it examines, and the files that it unpacks from them,
  in a tmpfs of at most 512 MiB. The tmpfs is in the memory limit of the unit (3 GiB). When
  the tmpfs is full, the message gets a 451, and the scanner continues to operate. Thus
  large messages from the internet do not stop the scanner.
- The edge proxy sends only the JMAP and DAV paths of the mail host name to the mail server.
  The JMAP path is also the path of the management API. Thus the edge proxy refuses a
  request that signs in as the administrator of the mail server (`admin`), with status 403.
  The administrator can sign in only on the private service address.
- The admin dashboard of the webmail has a random password of 64 characters, which no person
  knows. Only the start script of the image uses it, on the address of the container, to
  install the PGP plugin. The edge proxy refuses the paths of the dashboard and of the setup,
  except `GET` requests for the paths that users need. The account of the administrator of
  the mail server does not open the dashboard.
- The PGP plugin is a pinned release. The build of the image stops when the package does not
  have the expected SHA-256 hash. Users cannot upload plugins. The plugin runs in the
  privileged sandbox of Bulwark: it has the same origin as the webmail. The build adds
  `images/webmail/pgp-plugin/provision.js` to the plugin, and the image has no other change
  to the plugin.
- The files of each mailbox on the mail server have the private keys that the panel made,
  each protected with the password of the mailbox. Only the owner of the mailbox and the
  administrator of the mail server can read the file. A person who gets the data of the mail
  server also needs the password to use the keys. The keys are not in the job records: the
  panel adds them each time that it sends the job.
- The plugin reads the key file with the password of the mailbox. It does not keep the
  password. It keeps the keys in the browser, encrypted with that password.
- In a mail cluster, the database and the cluster store listen only on the private network of
  the cluster. Only the members can connect to it, and only root and `cf-mail` can connect to
  the cluster ports on a member. The secrets of the cluster are encrypted in the database of
  the panel, and are not in the job records.
### Adminer

- Each customer has its own Adminer container, in gVisor, with its own Unix user and limits.
  No two customers share an Adminer process.
- The container is a member of the networks of its customer only. The firewall lets it
  connect to the MariaDB and PostgreSQL database servers of that customer, and to nothing
  else in the private networks.
- Adminer opens only MariaDB and PostgreSQL, and only a server name that ends in `.internal`.
  It refuses other names before it connects. This is a second check: the firewall is the
  first.
- The user types no password. The panel makes a temporary database user with access to one
  database only, and gives the password to the browser one time. The panel does not keep the
  password. The user is removed after 60 minutes, or when its database is removed.
- A user who can manage the databases of a website (the scope `databases`) can open them in
  Adminer. The panel refuses this for a suspended customer, and writes an audit event for each
  sign-in.
- Adminer has no permanent login, sends `Cache-Control: no-store`, and refuses frames from
  other sites (`frame-ancestors 'none'` and `X-Frame-Options: DENY`).
- Adminer does not ask `adminer.org` for a new version, and its content security policy lets
  the browser connect only to Adminer (`connect-src 'self'`) and refuses workers
  (`worker-src 'none'`).
- Each sign-in has its own random address, which Adminer does not show on a different
  sign-in. Adminer keeps its session cookie on that address only. The address stops working
  when the temporary user expires.

## Domains

- The edge proxy serves a domain only after the customer verifies it. To verify a domain, the
  customer adds a DNS TXT record at `_cloudfactory-challenge.<domain>`. A sub-domain of a
  verified domain of the same customer does not need a new record.
- A customer cannot add the domain of the panel, a reseller panel domain or the domain of an
  agent.
- A domain that is not verified does not stop the real owner. The owner can add it and verify it.
- The panel moves a domain away from the website of a different customer only after the new
  owner proves control with the DNS TXT record.
- A website has 50 domains at most (`CF_DOMAINS_PER_WEBSITE`), because each domain starts a
  certificate order. A customer can add 30 domains in one hour and start 10 domain checks in
  one minute. An administrator has no such limit.

## Certificates of the customers

- The panel keeps the private key of each certificate encrypted with the application key. The
  API never gives a private key, also not to an administrator. Refer to
  [certificates.md](certificates.md#security).
- The agent gets the private keys only in the `SetCertificates` job. `AgentClient` adds them
  when it sends the job, so the job record has no keys.
- The panel refuses a certificate that is valid for a host name of the panel, of a server, of
  a plugin, of Adminer or of a mail server, or for the panel domain of a reseller.
- The panel does not send a certificate to a server when it is valid for a domain on that
  server that does not use a certificate from the panel. Thus the edge proxy cannot send the
  certificate of one customer for the domain of a different customer.
- A customer can have 20 certificates (`CF_CERTIFICATES_PER_CUSTOMER`), and can make 20
  uploads, replacements, orders and renewals in one hour. The DNS validation adds TXT records
  only in the zones of the customer.

## DNS zones

- A zone belongs to one customer. A user can see and change only the zones of the customers
  that the user controls, and each DNS request needs the token scope `dns`.
- A customer proves control of a domain before the customer makes a zone for it. The proof is
  a DNS TXT record at `_cloudfactory-challenge.<domain>`, as for the domain of a website. The
  value of the record is a keyed hash of the customer and the name, so the record of one
  customer is not a proof for a different customer. An administrator needs no proof.
- A customer needs no new record for a name in a zone that the customer has already, or for
  a verified domain of a website of the customer and the names below it.
- All customers use the same name servers. Thus name servers that point to the panel are not
  a proof for a new zone, and a zone of one customer does not let a different customer make
  a zone below it or above it. For a name that is the same as, above or below a zone of a
  different customer, the TXT record is the proof.
- A domain that uses the name servers of the panel and has no zone cannot show a TXT record.
  An administrator makes the zone for such a domain.
- A customer cannot make a zone for the domain of the panel, the host name of a server or a
  name server host name.
- The plan of a customer gives the number of its zones. A zone has 1000 records at most. A
  customer can make 60 DNS changes in one minute.
- The panel and the root helper check each record with the same rules
  (`schema/input-rules.json`): the type, the name, the TTL, and the value for the type. The
  root helper writes the zone file from the checked records. A record cannot have a new line,
  a `$` directive or an open quotation mark.
- The container `cf-dns` runs in gVisor with a Unix user that has no other work. It can read
  the zone files and cannot change them. It can write only its keys and signatures.
- The private DNSSEC key of a zone is encrypted in the panel database. On a DNS server, only
  the user `cf-dns` and root can read it. During a change of the key, the same is true for
  the new key. The DNS servers remove the old key after the change.
- The panel asks the public DNS for the DS records of each zone with DNSSEC each day. The page
  of the zone shows a DS record for a different key, which stops the domain for the
  resolvers that check DNSSEC.
- The DNS server answers only for its zones. It has no recursion, and it limits the rate of
  the answers to one network.

### Zones at an external DNS provider

- The panel keeps the credentials of a DNS account encrypted. The API never gives a secret
  back. A customer cannot see the credentials of an account of the panel. Only the plugin of
  the provider gets the credentials, in a signed request.
- The name servers of a provider are not a proof of control, because the provider gives the
  same name servers to many accounts. The plugin also gives the name servers from data of the
  customer. The panel sends a TXT record `_cloudfactory-challenge` with the claim token of the
  customer with the zone. The domain counts as delegated to the zone only when the public DNS
  gives the name servers of the provider and this token. Only then does the panel verify the
  domains of the websites in the zone with no other TXT record.
- The panel reads each answer of a plugin only as data. It keeps only valid host names and DS
  records. It shows up to 300 characters of the error of a plugin, and it writes the error of
  the connection, which has the address of the plugin, only to its log.
- A credential can be an address, for example the API address of the PowerDNS plugin. Thus a
  user can make the plugin send requests to that address. The PowerDNS plugin does not connect
  to an address on its host or in a private network, unless the operator permits it in
  `POWERDNS_ALLOW`. It checks each address of the host name, connects to the address that it
  checked, does not follow redirects, and needs HTTPS. Do the same in a plugin that connects to
  an address from a user.

### Zone transfers to secondary DNS servers

- A DNS server of the panel gives a zone transfer only to an address in the list of the
  secondaries of the zone. A TSIG key signs the transfer and the NOTIFY messages, unless the
  user turns off the key. Without a key, only the address limits the transfers.
- The owner of a zone can give only public addresses for the transfers of the zone. The panel
  and the agent refuse private, loopback, link-local, multicast and other special addresses,
  and IPv4 addresses in IPv6 form. Thus a user cannot let a container or a different server
  in a private network copy a zone. Only an administrator can give a private address, for a
  secondary of the panel.
- The panel keeps each TSIG secret encrypted. The secrets are not in the jobs table: the panel
  adds them when it sends the job to the agent. On a DNS server, the secrets are in
  `keys.conf`, which only root and the user `cf-dns` can read.
- The API gives a secret only through the routes `GET /v1/dns-secondaries/{id}/secret` and
  `GET /v1/dns-zones/{id}/transfers/secret`. Each user can call them 10 times in one minute,
  and the audit log records each call. The other answers give only the name and the algorithm
  of the key.
- The panel makes each secret from random bytes: 32 bytes for HMAC-SHA256 and 64 bytes for
  HMAC-SHA512. A user can give the secret of a secondary DNS service. It must have 16 to 64
  bytes in base64.
- The TSIG key of the transfers of one zone has the name `transfer.<zone>`. A secondary of the
  panel cannot have a key name that starts with `transfer.`, so a key of one zone cannot open
  the transfers of all zones.
- Only an administrator can see and change the secondaries of the panel, because they copy
  the zones of all customers.

## Account imports

An administrator can import the backup of an account from cPanel, DirectAdmin, Plesk,
HestiaCP or a different Cloudfactory panel ([imports.md](imports.md)). The backup can come from the customer, so the agent does
not trust it:

- Only an administrator can import an account. The import makes each record with the API, as
  that administrator, so each record has the checks and the plan limits of the API.
- The worker of the agent downloads and reads the archive as a stream. It never extracts the
  archive, and root never opens it. The worker refuses each name that goes out of the archive.
- The worker reads the XML files of a Plesk backup with the Go decoder, which does not read
  external entities. A file has 4 MiB, 64 levels and 500,000 elements at most.
- A Plesk backup can have a mailbox password as text. The agent makes a SHA-512-crypt hash of
  it, and only the hash goes to the panel.
- The Unix user of the website extracts the files of the website. The database client in the
  container of the database server loads a dump, as a temporary user for the one database.
- A download from a URL connects only to public addresses, also after a redirect, and uses no
  proxy. Thus a URL cannot reach a service of the server or of a private network.
- Each server that downloads an upload from the panel uses the agent API with its client
  certificate. The panel gives the archive only to a server that has a download job of the
  import. Each server checks the SHA-256 hash of the archive.
- The panel and each server delete the archive when the import ends. The panel keeps the
  description of the account encrypted, because it has the mailbox password hashes.

## The edge proxy

- The admin API of Caddy listens on a Unix socket, not on a TCP port. Only the user `cf-edge`
  and `root` can open the socket.
- The panel route is always the first route. A website route cannot replace it.
- For a stopped website, the route gives a fixed page with the status 503 ("This website is
  not available"). The proxy does not connect to the port of the stopped website, and the
  page shows no data of the server.
- The edge proxy can protect a website with a firewall, IP address rules, password-protected
  paths, a sign-in limit and an access list of wp-admin. Refer to
  [architecture.md](architecture.md#protection-of-a-website).
- The API never gives the password hashes of the protected paths. The audit log records each
  change of the protection with the parts that changed, but not the addresses or the
  passwords.
- The root helper reads the firewall log of the edge proxy only as a regular file of the user
  `cf-edge`, with no symbolic links. The worker gives only the ID of a website that the agent
  knows, and gets only the events of that website.
- The page cache never keeps a page for a request with a sign-in, cart or comment cookie of
  WordPress or WooCommerce, a request with `Authorization`, or an answer with `Set-Cookie`.
  Thus the cache does not give the page of one visitor to a different visitor. The firewall
  and the other protection examine each request before the cache. Refer to
  [edge.md](edge.md#page-cache).
- The purge path of a website goes to the agent on `169.254.77.1:19515`. The edge route sets
  the ID of the website, and replaces the ID that the request gives. The agent purges only
  with the token of that website: an HMAC-SHA256 of the ID with a secret of the agent in
  `<dataDir>/edgehooks/key` (mode `0600`). Thus a website can purge only its own pages. The
  agent purges at most one time each second for each website.
- A website for panel users only lets a request through only with a valid access cookie. The
  agent checks the cookie for each request, with the key of the website. The panel gives a
  ticket only to a user who can see the website, and records each ticket in the audit log. A
  ticket lasts 60 seconds, the agent accepts 2 minutes at most, and it works one time only.
  The cookie lasts 12 hours, and it is `Secure`, `HttpOnly`, `SameSite=Lax` and for the host
  only (`__Host-`). The agent sends the browser only to a path on the same host after the
  sign-in. The panel keeps the key encrypted and never gives it in the API. A new key signs out
  all users. Refer to [edge.md](edge.md#panel-users-only).
- The static copy of a WordPress site has no PHP. The edge proxy alone sets the header that
  selects the copy, and gives an empty value to each other request, so a visitor cannot select
  the copy or WordPress. The web servers of the images give no `.php` file from the copy. A
  user of the panel opens WordPress with the access cookie of the panel-only mode. Refer to
  [edge.md](edge.md#static-copy).

## Malware scan

- The malware scan runs as the Unix user of the website, in a gVisor container with no
  network. The website and the signatures are read-only. Refer to
  [architecture.md](architecture.md#malware-scan).
- The service user `cf-scan` updates the signatures. The worker can run only `podman image
  exists` and `podman pull` with the scan image as `cf-scan`, and start or reload its units.
  It cannot run a program of its choice as `cf-scan`.
- The virus scanner of the mail (`cf-mail-scan`) also uses the signatures. It reads them, and
  cannot change them. Refer to [Email](#email).
- A scan changes no file. The owner of the website deletes a file that the scan found.
- A scan does not find all malware. It finds only the malware of the ClamAV signatures. A
  clean scan does not prove that a website is safe.

## Vulnerability scan of images

- The scan runs as the Unix user of the website that runs the image, in a gVisor container
  with no network. It reads only an image that the website user has. Thus a hostile image that
  attacks Grype gets only the rights of its own website. Refer to
  [image-scans.md](image-scans.md#how-a-scan-works).
- The service user `cf-vulnscan` updates the vulnerability database. The worker can run only
  `podman image exists` and `podman pull` with the scanner image as `cf-vulnscan`, and start
  or reload its units. It cannot run a program of its choice as `cf-vulnscan`.
- The scan mounts the database read-only. Thus a scan cannot change the database of the other
  scans.
- Only the administrators see the scans of their custom images. A user sees the scans of the
  images of the customers that the user sees.
- A scan finds only known vulnerabilities. A scan with no vulnerabilities does not prove that
  an image is safe.

## The agent

- The agent accepts only the typed actions in `agent.proto`. It checks each value, for example
  user names, domains and image references, before it uses the value.
- The agent listens on port 7443 with TLS 1.3 only.
- The agent requires a client certificate. It accepts only the panel certificate with the
  SHA-256 fingerprint that it got when it joined.
- The installation script can limit port 7443 to the IP address of the panel (`--panel-ip`).
- The agent installs only gVisor archives with a SHA-512 sum that is in the agent or in the
  `--sha512` option. It does not download the sum from the archive server.
- The agent refuses to update to an older version. An administrator can allow it for one
  update: make the file `/etc/cloudfactory/allow-agent-downgrade` on the server as root, and
  then start the update with `allowDowngrade` (`cf servers update-agent --allow-downgrade`).
  The root helper removes the file when it uses it. The option of the panel alone is not
  sufficient, because the worker of the agent sends it, and the root helper does not trust
  the worker. Each agent release has a signed manifest that names the version, the file
  and the SHA-256 hash of the binary. The agent and the installation script refuse a binary
  that does not agree with the manifest of the version that they asked for.
- The agent checks the panel certificate on each connection, also for a resumed TLS session.
- An agent trusts a certificate of the panel domain from a public CA, or from the panel CA with
  the SHA-256 fingerprint in `agent.json`. It does not trust the panel CA for other names. It
  gets a new fingerprint only from the panel, on a connection that it checked.
- `cf-agent join` accepts only an `https://` panel address, except a loopback address.
- The agent writes the php.ini of each website in `/etc/cloudfactory/websites/<user>/`, which
  only root can change, not in the home directory of the website user. It does not follow a
  symbolic link when it writes a file.
- The agent sends its status report apart from the domain checks. It does some checks at the
  same time and gives the full set a time limit. Thus a slow DNS server of a customer cannot
  make the server show as offline.
- The agent accepts a website user only with a UID from 20000 to 59999, the range that the
  firewall limits.

## The root helper of the agent

The agent service has two processes:

- The **root helper** (`cf-agent serve`) runs as root. systemd starts it. It does not listen
  on the network, and it does not connect to the panel.
- The **worker** (`cf-agent work`) runs as the Unix user `cf-agent`. It has the agent port,
  the connection to the panel, the jobs and the state of the websites. It has no
  capabilities, and a setuid program cannot give it new rights (`no_new_privs`). The user
  has no home directory, no shell and no containers.

The worker has most of the code of the agent. It reads the data that comes from the network,
and it starts the work in the directories that the customers control. A fault in that code
gives an attacker the rights of `cf-agent`, not the rights of root.

The worker asks the root helper for each step that needs root. The two processes use the
Unix socket `/run/cloudfactory-agent/gate.sock`. Only root and the group `cf-agent` can open the
socket, and the root helper accepts only a process with the UID of the worker. The root
helper does only the work of three lists:

| List | What the worker can ask for |
| --- | --- |
| Commands | A program as the Unix user of a website (`runuser -u <user>`), also in a PTY for the web terminal and the SSH shell, or with separate pipes and an exit code for an SSH command. A command of a fixed form as the Unix user of a database server or as `cf-edge`, for example a database client in the container of that database server. Some root commands with fixed arguments: the commands of the status report, the updates of the operating system, the reboot, and restic with paths that the root helper examines. |
| Operations | Root work that has a name, for example `user.ensure`, `unit.write`, `user.quota`, `site.resize` and `db.prepare`. Each operation has typed values, and the root helper examines each value. |
| Connections | The admin socket of the edge proxy, and some ports on the private service address and on the database network. One of these ports is the management API of the mail server. A different one is the virus scanner of the mail: the worker only checks that it answers. |

These rules apply to the three lists:

- The worker gives names, not paths: a Unix user, the ID of a database server, the ID of a
  job. The root helper makes each path from its own settings.
- All work in the files of a website runs as the Unix user of that website. Root opens a
  file in a directory of a different user only in these places: the home directory of a
  website user, the files of a restore and the records of the jobs. There, the root helper
  uses `openat2` with the flags `RESOLVE_BENEATH` and `RESOLVE_NO_SYMLINKS`. Thus a symbolic
  link cannot send root to a different file.
- The worker cannot give the text of a unit of a database server or of `cf-edge`, and it
  cannot run a program of its choice as these users. The root helper makes
  these units from its own settings.
- The root helper makes, mounts and changes the disk image of a website and of a database
  server. The worker gives only the Unix user of the website or the ID of the database
  server, and the disk limit. The root helper makes the path of the image file, the mount
  point and the mount unit from its own settings, and it runs `mkfs.ext4`, `resize2fs` and
  `e2fsck` only on that image file. The worker cannot mount a file of its choice.
- The root helper makes the Unix user of a database server (`db-<id>`) from the ID of the
  database server. It uses such a user only when the UID of the user is in the range from
  10000 to 19999. As that user, the worker can run only a database client in the container
  of that database server. It cannot use the container of a different database server.
- Root owns the directories that lead to the data directory of a database server. In the
  data directory, which the Unix user of the database server owns, the root helper writes
  only the user file of Valkey, with `openat2` and no symbolic links.
- The root helper makes the Unix user, the files and the unit of a storage instance
  (`s3-<id>`) from the ID, the customer, the port and the limits of the storage instance. The
  worker cannot give a path, the text of the unit or the identity file. Refer to
  [Storage](#storage).
- For the buckets and the keys of a storage instance, the worker gives the ID of the storage
  instance, a bucket name, the CORS origins and the keys (`storage.bucket`,
  `storage.bucket.config` and `storage.keys`). The root helper examines the bucket name, the
  origins, each key and each grant. It makes the commands of `weed shell`, the identity file
  and the signed requests of the bucket configuration itself. It runs `weed shell` only as the
  Unix user of the storage instance, in its own container. Only the root helper has the key of
  the identity `cf-agent`.
- The root helper examines the signature and the version of a new agent release again. It
  installs a release only when the signed manifest has the line `rootHelper=1`. Thus the
  worker cannot install a release that has no root helper.
- On the panel server, the root helper updates the panel only to the version of its own agent
  release (G20). The worker gives only the version, the ID of the job and a flag to put back
  the previous agent binary. The root helper makes the image names from the registry of its
  settings, and the signature policy of Podman refuses an image that the release key did not
  sign. Before it stops the panel, it compares the migrations of the release again, because
  the worker can skip that step. It writes the units of the panel from its own settings, and
  it keeps the copy of the panel database in its data directory. The worker cannot give the
  text of a unit, a path or a database command.
- The root helper puts back the previous agent binary for a failed update of the panel only
  when the panel has a different version from the agent, and the previous binary is there.
  This is the same binary that systemd puts back when the agent stops five times. It does not
  start to put back a copy of the panel database that is older than 3 hours. It continues a
  rollback that stopped, for example with the agent, only in the first hour after the start of
  the rollback. A worker thus cannot stop a rollback and continue it much later.
- The service goes back to the previous agent binary when the agent stops five times in
  five minutes. After the update from a release with no root helper, the root helper
  removes that previous binary when the worker has operated for 10 minutes. Thus a person
  who can stop the worker again and again cannot make the service go back to an agent that
  is one root process.
- The root helper makes the directory of the SSH socket of each website user with the SSH
  shell, from the keys file of that user. The worker gives only the Unix user, the state of
  SFTP and of the shell, and the keys. The worker binds the socket in that directory. Refer to
  [The SSH shell](#the-ssh-shell).
- The root helper connects the worker to the port of a website, to the HTTPS port of the edge
  proxy, to the SFTP port, to the agent port of the panel and to the terminal relay of the
  panel on the private service address.
  It also connects the worker to a Valkey database server. It refuses the database of the
  panel and all other addresses. Thus the firewall has no rule for the user `cf-agent`.
- The root helper writes to the log of the service each command and each connection that it
  refuses, and each operation that is not in its list (`journalctl -u cf-agent`). The lines
  start with `root helper: refused`.

The worker can read these files of the agent:

- `/etc/cloudfactory/agent.json` (mode `0640`, group `cf-agent`), which has the token of the
  agent.
- The TLS key of the agent in `/var/lib/cloudfactory/pki/` (mode `0640`, group `cf-agent`).
- The records of the jobs in `/var/lib/cloudfactory/jobs/`. The worker owns this directory.
- The archives and the progress files of the app installs in `/var/lib/cloudfactory/apps/`.
  The worker owns this directory (mode `0700`).

A person who controls the worker cannot do these things:

- Run a program of their choice as root, as the Unix user of a database server, or as
  `cf-edge` or `cf-panel`.
- Read or change a file of root, for example `/etc/shadow`, an SSH key or a unit of the
  system.
- On the panel server: read the files of the panel, for example `APP_KEY` and the private
  key of the panel, or connect to the database of the panel.
- Change the firewall. The exceptions are the elements of the set `database_access`, the
  database addresses and the elements of the sets of the mesh and of the networks, which the
  root helper examines.
- Read the private tunnel key of the server, or the pre-shared keys after the root helper has
  them. The worker sees a pre-shared key only in the job that brings it from the panel.
- Install an agent binary that the release key did not sign.

The boundary does not make the worker safe to lose. A person who controls the worker can
still do these things, because they are the function of the agent:

- Run a program as the Unix user of each website on the server.
- Use the administrator account of each database server, through the database client in its
  container.
- Change the configuration of the edge proxy through its admin API. That includes the routes
  of all websites and, on the panel server, the route of the panel. It also includes the
  files that the edge proxy can read: the TLS keys of the websites and the private key of the
  panel CA.
- Start a backup or a restore, install the updates of the operating system and reboot the
  server.
- Use the token and the TLS key of the agent to send reports and job events to the panel.
- Install an earlier agent release that has a root helper and a valid signature.

If the root helper cannot start the worker, the agent operates as one root process, as in
release 0.1.9. The websites then continue to operate, the root helper writes the cause to the
log, and the panel shows `agent-root-helper` as an optional part of the server that is off.
The setting `CF_AGENT_ONE_PROCESS=1` has the same effect. Refer to
[installation.md](installation.md#the-two-processes-of-the-agent).

## The panel

- The panel keeps the certificate of each agent from the join. For each request to an agent,
  it trusts only that certificate. It does not use a public certificate authority.
- A join token is good for one use only. It expires after a short time.
- When an agent sends an event to the panel, it sends its token and its client certificate.
  The fingerprint of the certificate must agree with the fingerprint of the server. Thus a
  token alone is not sufficient. The request comes through the edge proxy. Only the agent on
  the panel server connects directly, to the HTTPS port of the API on the private service
  address. That agent accepts only the certificate of the panel.
- All connections between an agent and the panel use TLS. `CF_AGENT_DIRECT_ADDRESSES` is for
  development only: it lets an agent from the given addresses report with no certificate.
  Keep it empty on a server.
- The panel keeps its data in PostgreSQL. The database listens only on the private service
  address. Each connection needs a password, and the firewall lets only root and the user
  `cf-panel` connect.
- The API accepts browser requests only from the panel domain (`CF_PANEL_DOMAIN`) and the
  origins in `CF_CORS_ORIGINS`.
- A new panel has a certificate from its own CA (the panel CA). Caddy keeps the private key of
  the CA in the data directory of the edge proxy, `/var/lib/cloudfactory/caddy`. Caddy does not
  add the root certificate to the trust store of the server. A person who adds the root
  certificate to a browser lets the CA sign certificates for all names in that browser. Keep the
  data directory of the edge proxy safe, or use Let's Encrypt for a public panel domain.
- The panel changes to Let's Encrypt only after the edge proxy serves a certificate that a
  public CA signed. If the certificate does not come, the agent sets the previous method again.
  Thus a failed ACME order does not lock out the administrator.
- The panel keeps job data encrypted in the database. When a job is complete, the panel
  removes passwords from the job data.

## Secrets in the database

The panel does not keep a secret as plain text in its database. The test
`api/tests/Feature/SecretsAtRestTest.php` makes each kind of secret, then looks for it in
each row of each table.

| Secret | How the panel keeps it |
| --- | --- |
| Credentials of the backup storage, for example the S3 keys: the shared key, and the key of each server | Encrypted with `APP_KEY`. The API does not show them again. The panel sends the key of a server only to that server. |
| Private key, client secret and webhook secret of the GitHub App | Encrypted with `APP_KEY`. The API does not show them. |
| Installation tokens of the GitHub App | A token of a deploy goes only into the request to the agent. The other tokens are encrypted with `APP_KEY` in the cache (the table `cache` by default), for a maximum of 55 minutes. |
| GitHub user tokens of a connection | Not kept. The panel revokes the token after the check. |
| Credentials of server provider accounts | Encrypted with `APP_KEY`. The API never gives a secret back. Only the plugin of the provider gets them, in a signed request. |
| restic repository passwords, one for each server | Encrypted with `APP_KEY`. The panel sends a password only to its server. Only an administrator can show the passwords, and the audit log records each view. |
| TOTP secret of a user | Encrypted with `APP_KEY`. A secret that is not set up yet is encrypted in the cache. |
| Job data, which can hold database passwords for the agent | Encrypted with `APP_KEY`. The panel removes the passwords when the job is complete. |
| The secrets of an app, and the passwords of an install until the panel sends the install job | Encrypted with `APP_KEY`. |
| Sessions, if the panel keeps one | Encrypted with `APP_KEY` (`SESSION_ENCRYPT`). |
| User passwords | Bcrypt hash. |
| Sign-in and API tokens | SHA-256 hash. The panel shows a token one time only. |
| Agent tokens and join tokens | SHA-256 hash. |
| Database passwords | Not kept. The panel shows a new password one time only. |
| Secret keys of the S3 keys of the customers | Encrypted with `APP_KEY`. The panel shows a secret key one time only. It sends it to the storage server of the key, and the key of a website also to the server of the website, as an environment variable. |
| Secret keys of the panel keys of the storage instances | Encrypted with `APP_KEY`. The panel uses them for its bucket browser, and sends them only to the storage server of the storage instance. |
| SFTP | No passwords. SFTP accepts SSH keys only. The panel keeps the public keys. The SFTP container keeps its own host keys in `/var/lib/cloudfactory/sftp-host-keys` (mode `0700`). |

The shared variables of a project and of its environments are encrypted with `APP_KEY`, as the
environment variables of a website are. The API gives their names only, never the values. A job
in the database does not have them: the panel adds the variables of the project, of the
environment and of the website to the job when it sends the job to the agent. Each person with
access to a website of the project can read the shared variables in its container, so a team
member with a list of websites cannot use projects. Refer to [projects.md](projects.md).

The credentials of a secret manager account are encrypted with `APP_KEY`. The API gives only
the names of the credentials, never the values (`api/tests/Feature/SecretManagerTest.php`). The
panel keeps no value of a variable that comes from a secret manager. It reads the value when
it sends a job to the agent, so the value is not in the database, not in `agent_jobs.payload`,
not in the log, not in the audit log and not in an account export. The panel connects only to
a public address of a secret manager, with no redirects and a time limit. Only an
administrator can set an address in a private network. A new address needs the credentials
again, so the panel never sends the credentials that it keeps to a different host. Refer to
[secret-managers.md](secret-managers.md#security).

These secrets are files, not rows in the database. Each file has mode 0600 or is in a
directory with mode 0700:

- `APP_KEY` in `/var/lib/cloudfactory/panel/panel.env`. Anyone with this key can decrypt the
  secrets above. Keep a copy of this file in a safe place. If you lose it, you must enter
  the backup credentials again, users must set up TOTP again, and the customers must remove
  their S3 keys and make new keys. The panel keys of the storage instances also stop working,
  and the panel cannot make new panel keys yet.
- The private key of the panel for mutual TLS, in `/var/lib/cloudfactory/panel/pki/panel.key`.
- The private key of the panel CA, in `/var/lib/cloudfactory/caddy/caddy/pki/authorities/cloudfactory/`.

## Users and API tokens

- Users sign in with a password and a TOTP code, with a passkey, or with a single sign-on
  provider. An administrator and a
  reseller must have TOTP. A website owner can turn it on. A TOTP code works only one
  time. The panel examines the password first, and asks for the code only when the password is
  correct and TOTP is on for the user. Thus a user with no TOTP does not see the code step, and
  a wrong password gives its error immediately. The request for the code shows that the
  password is correct. This is the same as for most services. The sign-in limits protect the
  password: a wrong password and a wrong code are failed attempts. A suspended account with no
  TOTP gets the same answer for a correct and an incorrect password.
- An administrator or a reseller makes a user, and the panel shows a temporary password of
  20 characters one time. The first administrator from the installation script has a temporary
  password also. With a temporary password, the API accepts only the password change, the
  account data and the sign-out. The web panel shows only the form **Set a new password**.
- A user who does not know the password can ask for an email with a link (**Forgot your
  password?** on the sign-in page). The sign-in page shows the link only when an SMTP server
  can send the email. Obey these rules:
  - The answer is the same for each email, also for an email with no user. The panel checks a
    password hash also for an unknown email, so the response time does not show which accounts
    exist.
  - The link goes to the panel domain of the brand of the user, not to the domain of the
    request. A request with a different `Host` header cannot send the link to a different site.
  - The code of the link is after `#`. The browser does not send it to a server, so no access
    log has it. The panel keeps only a bcrypt hash of the code.
  - A link works one time only, for 60 minutes. A new link stops the earlier link. The panel
    sends one link in each minute for one user, and accepts 5 requests in each minute from one
    address.
  - The panel keeps a copy of each email in **Sent notifications**, and an administrator or
    the reseller of the user can read it. The copy has a placeholder in the place of the link. The
    queue has the link encrypted with `APP_KEY`. Thus nobody can send the email again: the
    user asks for a new link.
  - A new password signs out all sessions of the user, deletes the API tokens of the user, and
    removes the sign-in lock for the network of the request. It does not turn off TOTP: the user
    still needs a code to sign in. A user who lost the authenticator app asks an administrator
    or the reseller.
  - The template of the email must have the link (`{{resetUrl}}`) in the text, and not in the
    subject. A user cannot turn off this email.
- A user can add passkeys in **Settings** and then sign in with a passkey, in place of the
  password and the TOTP code (FR-103). The panel uses WebAuthn. Obey these rules:
  - Each passkey must verify the user, with a fingerprint, a face or a PIN. Thus a passkey is
    a sign-in with two factors: the device and the person. The panel refuses a passkey that
    only shows that a person is present.
  - A passkey works only on the panel domain where the user added it: the panel domain or
    the panel domain of a reseller brand. The panel examines each answer against the domain
    of the passkey, not against the `Host` header, and accepts only the exact HTTPS origin of
    that domain. A different domain or a subdomain cannot use the passkey. Thus a fake site
    cannot get a sign-in from a passkey.
  - Passkeys do not work on the address of a website or on an IP address. The sign-in page
    shows the passkey button only on a panel domain.
  - To add or remove a passkey, the user gives the password and, when TOTP is on, a code. Only
    a sign-in session can add, rename or remove a passkey, not an API token. A stolen session
    alone cannot add a passkey. After 5 incorrect attempts, the panel refuses these changes
    for 15 minutes.
  - A challenge works one time only, for 5 minutes. The panel asks for no attestation, so it
    does not know the make of the device. The panel keeps only the public key of a passkey, not a secret.
  - At the start of a sign-in, the browser shows the passkeys of the domain. The panel does
    not ask for an email, so the answer shows no data of a user.
  - A passkey is in a password manager or in a cloud account when **Synced** shows next to
    it. Then it is on more than one device.
  - A user can have 20 passkeys. Each sign-in with a passkey is an audit event, and a new
    device gets the email **Sign-in from a new device**.
  - A suspended user cannot sign in with a passkey. A reset of the password by an
    administrator or a reseller removes all passkeys of the user. A reset by email does not:
    the user can still sign in with a passkey.
  - An administrator or a reseller must still set up TOTP. A passkey does not replace this
    rule, because the panel asks for TOTP to confirm changes to administrators.
- An administrator can add OpenID Connect and SAML 2.0 identity providers in **Settings >
  Single sign-on**. Then the sign-in page shows the button **Sign in with NAME** for each
  provider that is on. Obey these rules:
  - The panel signs in only a user who connected the account of the provider in **Settings**.
    The panel does not make users: an administrator or a reseller makes the user first.
  - An administrator can let the panel connect the user with the same email at the first
    sign-in (**Connect users by email**). Then the panel accepts only an email that the
    provider verified (`email_verified` in OpenID Connect), and only for the email domains in
    the list of the provider. A SAML answer has no verified flag, so the panel trusts the
    emails of a SAML provider when this setting is on. Turn it on only when the provider
    controls all the email addresses of these domains. Otherwise, a person who gets an email
    address of the domain at the provider can sign in as the user with that email.
  - To connect or disconnect an account, the user gives the password and, when TOTP is on, a
    code. Only a sign-in session can do this, not an API token. One account of a provider
    connects to one user only.
  - A sign-in with a provider does not replace TOTP. When TOTP is on for the user, the panel
    asks for a code after the provider signs the user in. After 5 wrong codes, the sign-in
    stops. The wrong codes count for the sign-in lock of the account.
  - Single sign-on works only on the panel domain. It does not work on the panel domain of a
    reseller brand, on the address of a website or on an IP address. The provider sends the
    browser back only to the addresses that the administrator registered.
  - OpenID Connect: the panel uses the authorization code flow with PKCE (`S256`), a state
    and a nonce. It reads the discovery document of the issuer, and the issuer in the
    document must be the same. The panel verifies the signature of the ID token with the
    keys of the provider, and examines the issuer, the audience, the expiry time and the
    nonce. It accepts only `RS256`, `RS384`, `RS512`, `PS256`, `PS384`, `PS512`, `ES256`,
    `ES384` and `EdDSA`. It refuses `HS256` and `none`. Each address of the provider must
    use HTTPS.
  - SAML: the panel sends the request with the HTTP-Redirect binding, and the provider posts
    the answer. The answer or its assertion must have a valid signature of the certificate
    of the provider. The panel examines the issuer, the destination, the audience, the time
    and the ID of the request (`InResponseTo`). It refuses an answer that it did not ask for
    (a sign-in that starts at the provider), an encrypted assertion and a transient NameID.
    The panel does not sign its requests.
  - The panel addresses for the providers are the same for all providers. The state of the
    sign-in identifies the provider. The state works one time only, for 10 minutes. A cookie
    (`HttpOnly`, path `/api/v1/auth/sso`) binds the state to the browser that started the
    sign-in. Thus a person cannot sign a different browser in to an account of that person.
  - After the sign-in, the browser gets a ticket after `#` in the address. The browser does
    not send it to a server, so no access log has it. The ticket works one time only, for
    5 minutes.
  - The panel keeps the client secret encrypted with `APP_KEY`, and does not show it again.
  - Each sign-in, each connection and each change of a provider is an audit event. A new
    device gets the email **Sign-in from a new device**.
  - A suspended user cannot sign in with a provider. A password reset by an administrator or
    a reseller disconnects all accounts of the user. A removal of a provider disconnects all
    its accounts. **Sign out** signs the user out of the panel, not out of the provider.
- An administrator or a reseller with no TOTP can sign in, but the API then accepts only the
  account data, the password change, the TOTP setup and the sign-out (the answer has the code
  `totp_setup_required`). The web panel shows only the page **Set up an authenticator app**.
  This rule is for sign-in sessions. An API token continues to work: it has scopes and an
  expiry date, and it cannot make, reset or delete an administrator. For a development
  installation, `CF_REQUIRE_TOTP=false` in the environment of the panel API turns the rule
  off. Do not use this setting on a server with customers.
- To make, reset or delete an administrator, the signed-in administrator must give the
  password again and a TOTP code. A stolen session alone cannot take the other administrator
  accounts. After 5 incorrect attempts, the panel refuses these changes for 15 minutes.
- For 7 days after such a change, the web panel shows a notice to each other administrator:
  who made, reset or deleted which administrator, and when.
- An administrator can make, reset and delete all users. A reseller can do this only for the
  users of the customers directly below it. An owner sees the list of its users only. Only a sign-in session
  of an administrator can make, reset or delete an administrator. An API token cannot. A user
  cannot reset or delete its own account in this way. A password reset signs the user out,
  deletes the API tokens and the passkeys of the user, disconnects the single sign-on
  accounts of the user, and removes a sign-in lock. Each of these changes is an audit event.
- On the panel server, root can run `cf-agent panel reset-password EMAIL` and
  `cf-agent panel unlock EMAIL`. This is the procedure when no administrator can sign in.
- In **Settings**, a user changes the password, turns TOTP on or off, adds or removes
  passkeys, and connects or disconnects single sign-on accounts. Each change needs the
  current password and, when TOTP is on, a code. Only a sign-in session can do this, not an API
  token. A password change signs out the other sessions of the user and deletes the API
  tokens of the user. A new password has 12 or more characters.
- **Sign out** deletes the session token in the panel, so a copy of the token stops. A session
  token expires after 12 hours.
- After 5 failed sign-in attempts from one network, the panel locks the account for that
  network for 30 seconds. Each new failure doubles the time, to a maximum of 1 hour. A network
  is one IPv4 address or one IPv6 `/64` prefix. Somebody who knows an email address cannot
  lock the real user out from a different network.
- After 100 failures in one hour from all networks, the panel locks the account with the same
  times, but only for the networks from which the user did not sign in during the last
  30 days. Thus an attacker with many addresses cannot keep an administrator out of the panel.
  Each lock is an audit event. The panel checks a password hash also for an unknown email address,
  so the response time does not show which accounts exist.
- Each API token has scopes, for example `websites:read` or `websites:write`. A write scope
  also gives the read scope. A token can have an expiry date. A token with the scope
  `users:write` can make users and reset passwords for customers, and can thus get the access
  of those users. Give this scope only to a tool that needs it.
- To make a token, the user must give the password and, if set, a TOTP code. A token needs the
  `tokens:write` scope to make a token. A new token cannot have a scope that the current token
  does not have.
- An owner sees only the websites of the owner. A reseller sees only the websites of its own
  account and of the customers below it, at all depths. Only an administrator can change servers
  and images.
- Only an administrator or the direct reseller of the customer can change the plan of a website.
  The panel checks the website limit of the plan in a database transaction, also for staging
  copies.
- A reseller can give its customers only its own plan, the plans that its provider sets for it
  (`allowedPlanIds`) and the plans that it made. A reseller can allow only the plans that it can
  give itself. For a sub-reseller, an allowed plan counts only while each reseller above can
  still give it (refer to [resellers.md](resellers.md#plans)). A plan of a reseller must fit in the
  plan of the reseller, and only the customers below that reseller can have it. The websites,
  database servers, mailboxes, mail storage, DNS zones and named networks of all customers
  below a reseller also count against the plan of the reseller. To make, change or delete its
  own plans, a reseller needs the scopes `customers:write` and `platform:write`.
- Only an administrator or the direct reseller of a customer can change the plan or the
  suspension of the customer. A reseller further up suspends the reseller between them. Thus a
  reseller below cannot lift a suspension that a reseller above set.
- A change of a plan sends the new limits to each website of the plan. Thus the panel limits a
  reseller to 60 plan changes in one hour. A website owner gets the status 403 for each plan ID,
  so the answer does not tell which plans exist. A customer does not see the name of a reseller
  above its own provider, also not in a refusal (refer to
  [resellers.md](resellers.md#messages-about-a-total)).
- A customer cannot be below itself, and only a reseller can have customers. The reads of the
  customer tree stop at a loop in bad data.
- When an administrator suspends a customer, the panel deletes the API tokens of the customer.
  A suspended user cannot use the API. Only an administrator can lift a suspension that an
  administrator set. No request starts a website while its customer, or a reseller above its
  customer, is suspended.
- A customer or a reseller does not see the address of the backup storage, the name and the
  client address of an administrator in the audit log, or the command line and the output of
  a failed job. For these users, the audit log shows "Administrator". A failed job shows only
  the name of the step when the error has a command, a path of the server, a socket or a
  network address.
- Only an administrator selects a custom image, for a new website and for a runtime change. The
  owner can go back to the previous image.
- A container image of a customer is only for the websites of that customer, also for an
  administrator. The plan switch `container_images` permits it. The panel connects only to a
  public address of the registry of the customer, and it follows no redirect. Refer to
  [container-images.md](container-images.md#security).
- Only a reseller has a brand. Only the reseller itself or an administrator can change it, not a
  reseller above it. The panel domain of the brand cannot be a reserved domain. A
  reseller must prove that it controls the panel domain, with a verified domain of its own or a
  DNS TXT record. The brand reserves only that exact name, not the names below it.
- A website that has not verified its primary domain does not block the real owner of the
  domain. When the real owner proves control with a DNS TXT record, the panel gives the other
  website an internal name (`parked-<id>.invalid`) and records an audit event.
- The panel checks each PHP setting of a runtime separately. It refuses `-1` (no limit) and a
  memory limit above the memory of the website.
- The panel writes an audit event for each change.

### Team roles

Each user has a team role in its account. The kind of the account (administrator, reseller or
owner) gives the console. The team role gives the scopes of the sign-in session in that
console (`api/app/Enums/TeamRole.php`):

- **Manager**: all scopes. Each user that the panel made before team roles is a manager.
- **Support** (administrator and reseller accounts): the customers, their users, websites,
  databases, mail, DNS and backups. It can read the audit log, the servers, the storage and the
  images. It cannot change the settings of the panel, the staff, the plugins or the packs.
- **Operator** (administrator accounts): the servers, the storage and the images. It can read
  the websites, the databases, the backups, the customers, the packs and the audit log.
- **Collaborator** (owner accounts): the websites, the databases and the backups. It can read
  DNS, mail and the storage.
- **Viewer**: all read scopes, except the account exports.

Each role can also make and remove its own API tokens. A new token cannot have scopes that the
token of the request does not have, so a role cannot make a token with more access.

Obey these rules:

- Only a token of the kind `session` is a sign-in session. An API token with all scopes is not
  a sign-in session. It cannot change the password, TOTP or the passkeys. With the scope
  `tokens:write`, it can make API tokens with its own scopes only, and it can delete each API
  token of the user.
- The token of a page or an action of a plugin has only the scopes of the plugin that the
  session of the user also has. A plugin does not give a member more access than its team
  role.
- The settings that apply to all customers need the scope `platform`: the plans, the default
  brand and its DNS template, the backup policy, the secondary DNS servers and the single
  sign-on providers.
- A request that shows a secret needs the write scope, also when the request is a `GET`: the
  password of the backup repository (`platform:write`), the TSIG key of a secondary DNS server
  (`platform:write`) and the TSIG key of the zone transfers (`dns:write`).
- The members of an own account need the scope `team`. A plugin cannot get the scope `team`.
- `GET /v1/me` gives the team role and the scopes of the token. The web panel shows only the
  pages of these scopes. The API checks the scopes on each request.

#### Team members

A manager changes the team of its own account on the **Team** page, with `cf team` or with
`/v1/team` (`api/app/Http/Controllers/Api/TeamController.php`). For an administrator, the team
is the administrators of the panel. For a reseller or a website owner, the team is the users of
the same customer. The new member gets a temporary password. The panel sends no email.

Obey these rules:

- A user cannot give a role with a scope that its token does not have. A user also cannot
  change a member whose role has such a scope.
- A user cannot change its own role and cannot remove its own user.
- Each account keeps at least one manager. The API refuses a change that removes the last
  manager with the status 409.
- A new role deletes the sessions and the API tokens of the member, because they have the
  scopes of the old role.
- A change to the administrators needs a sign-in session, the password and, when TOTP is on,
  a code (audit finding F09). The other administrators see the change in the notices of the
  panel.
- On the **Users** tab of the customers page, only a manager can make, reset or delete an
  administrator. Support staff change only the users of the customers.

#### Members with a list of websites

A manager of a website owner can give a collaborator or a viewer a list of websites, for
example a freelancer who works on one website. The column `users.limited_websites` turns the
list on. The table `user_websites` keeps the websites. When a website is deleted, it leaves the
list. An empty list gives no website.

Such a member:

- Gets only the scopes of the websites, the databases, the backups and the tokens.
- Uses only the routes of its own user (`me`, `auth`, `tokens`), its personal notification
  channels (`notification-channels`) and the routes of its websites (`websites/{id}/...`). The
  API gives 404 for a different website. The member does not see the channels of the account.
- Reads only these lists: the websites, the jobs, the uptime checks, the uptime incidents and
  the usage alerts of its websites, the runtime images, the database engines and the database
  servers.
- Cannot add websites. The API also refuses a staging copy and a preview of a website in the
  list, because they are new websites. The member cannot turn on the previews or change their
  settings. When a manager turns on the previews of a website, a pull request in the repository
  still makes a preview.
- Gets 403 for all other routes, also for the routes that a later change adds
  (`api/app/Http/Middleware/EnsureWebsiteList.php`). The rule applies to the API tokens of the
  member too.
- Gets only the emails and the channel messages about its websites (`Notifier::usersOf`).

A change between all websites and a list deletes the sessions and the API tokens of the member,
because the scopes change. A change of the websites in the list applies at the next request.

### Session controls

Each user sees its sign-in sessions in **Settings > Sessions** (`GET /v1/me/sessions`). Each
session shows the device and the client address of the sign-in. The user can sign out one
session, or all sessions except the current session. A sign-out of all other sessions also
ends the support sessions that the user started. A manager can sign out all sessions of a team
member on the **Team** page. Each of these sign-outs also deletes the tokens of the plugin pages
and actions of the user. An open plugin page gets a new token at the next renewal (each 12
minutes), or when the user opens the page again. The API tokens stay. `GET /v1/tokens` lists only the API tokens.

An administrator sets the session controls of the panel in **Settings > Session controls**
(`/v1/security-policy`, scope `platform`):

- **Administrator networks**: IP addresses and networks in CIDR form. When the list is not
  empty, an administrator can sign in and use the panel only from these networks. The rule
  applies to each request, with a session or an API token. It does not apply to the users of
  plugins, resellers or website owners. It also does not apply to the 15-minute token of a
  page or an action of a plugin: the administrator made it from an allowed network, and the
  plugin server uses it from its own address. These tokens cannot make the requests that no
  plugin can make (`AuthController::refusePlugin`).
- **Blocked domain names**: nobody can add these names, or their sub-domains, as a website
  domain, a DNS zone or a mail domain (`DomainPolicy::isBlocked`). The rule applies to
  administrators too. A zone above a blocked name stays possible. The domains and the
  certificates that customers have now stay.

Obey these rules:

- The list of networks must contain the address of the request, so that the administrator
  cannot lock out the panel.
- A change to the networks needs a sign-in session, the password and, when TOTP is on, a code.
- When no administrator can sign in, run this command on the panel server as root. It adds the
  address to the list:

  ```sh
  cf-agent panel unlock admin@example.com --address 203.0.113.9
  ```

- The panel records a refused sign-in in the audit log.

The **Team** page and the **Users** tab show which users use TOTP.

### Support sessions

A member of the support staff can sign in as a user of a customer, and see the panel as that
user sees it. This is a support session (`POST /v1/users/{id}/support-session`). To start one,
open **Customers > Users**, open the menu of the user, and select **Sign in as this user**.

- An administrator signs in as a user of a customer or of a reseller. A reseller signs in as a
  user of each customer below it, at all depths.
- Nobody signs in as an administrator, or as a user of the own account.
- The staff member needs a sign-in session with the scope `users:write`. An API token cannot
  start a support session.
- The staff member gives a reason, the password and, when TOTP is on, a code.
- The panel refuses a user of a suspended customer, and a user with a temporary password.

A support session has these limits:

- It ends after 60 minutes. The staff member cannot make it longer.
- It has the scopes of the user that the session of the staff member also has. It never has
  `tokens:write`, so it cannot make API tokens or sign out the sessions of the user.
- It cannot change the password, TOTP, passkeys or single sign-on accounts of the user.
- It cannot change the theme or the language of the user.
- The rules for the staff member apply to each request: the administrator networks, and the
  suspension of a reseller.
- A new team role, a sign-out of the staff member everywhere, a sign-out of its other
  sessions, a new password and a password reset of the staff member end its support sessions.
  A support session also stops when the team role of the staff member no longer has the scope
  `users:write`.
- The command logs of WordPress and the account exports show "Administrator" or "Your
  provider" to the customer, as the audit log does.

The panel tells the customer:

- The user gets the email "Support session" (`signin.support`) with the reason. The user cannot
  turn off this email.
- The user sees the support session in **Settings > Sessions**, with no device and no address,
  and can end it.
- The audit log of the customer records the start, each change and the end of the session. The
  customer sees "Administrator" or "Your provider" as the person who made the change. The audit
  log of the provider shows the name of the staff member.

The panel shows a banner during a support session. Select **Back to your account** to end the
session and go back to your own session.

## Signed software

- The release pipeline signs each image with cosign. It also attaches an SBOM and scans each
  image with Trivy.
- Podman on each server accepts only images with a valid signature from the release key. It
  refuses all other images, except from a registry that the administrator gave with
  `--allow-unsigned`. The file `/etc/containers/policy.json` sets this rule. The rule does not
  check the tag of an image (refer to [Known limits](#known-limits)).
- A container image of a customer has no signature. The agent pulls it by its digest, as the
  website user, with the policy `/etc/cloudfactory/container-images-policy.json`, which root
  owns. The image never goes into the shared image store. Refer to
  [container-images.md](container-images.md#security).
- An image that a deploy builds from a Dockerfile has no signature. The agent loads it from an
  OCI archive in the home directory of the website user, as the website user, with the same
  policy. That policy accepts the transport `oci-archive` for this load. The image stays in the
  storage of the website user.
- The release pipeline signs the agent binary, the CLI and the installation script. Each
  release has a `.sig` file and a `.sha256` file for each file.
- The agent and the CLI build with the Go release in the `toolchain` line of `go.mod`. CI runs
  `govulncheck`, `composer audit` and `npm audit` on each pull request.
- The edge and panel-web images build Caddy from source with a patched Go release, in place of
  the binary in the upstream Caddy image. The Debian and Ubuntu based images install the
  security updates of the operating system at build time. The daily rebuild reads the list of
  base images from the Containerfiles.
- The PHP runtime images have an ImageMagick policy that turns off coders that websites rarely
  need (EXR, PostScript, PDF, MSVG, URL) and all external programs.
- Each GitHub workflow uses actions at a fixed commit SHA. Each job has only the permissions
  that it needs. Dependabot proposes updates to the actions, the Composer, npm and Go
  packages, and the base images of the containers.
- The edge proxy starts again when a new release changes its unit. An update of the panel
  server changes the panel containers to the images of the new release (refer to
  [installation.md](installation.md#update-to-a-new-release)).

## Web panel

- The panel and its edge route send `Strict-Transport-Security`, a Content Security Policy,
  `X-Content-Type-Options` and `Referrer-Policy`.
- The "Add server" command downloads the signed installation script of the release of the
  panel from GitHub Releases. `CF_INSTALL_URL` gives a different address, for example a mirror.
- The CSV export of the audit log puts a single quotation mark before a cell that starts with
  `=`, `+`, `-`, `@`, a tab or a carriage return. A spreadsheet program then does not read the
  cell as a formula.

## The `cf` CLI

- The CLI refuses a panel address that does not start with `https://`, because the token
  would go over the network with no encryption. An `http://` address is permitted only for
  the same computer (`localhost` or a loopback address).
- `cf logout` deletes the session in the panel, then removes the token from the computer.
- `cf mcp` gives the API to an AI tool. It offers only the tools of the scopes of the token,
  and only read tools without `--allow-writes`. A path argument must be an ID, so that a model
  cannot change the route of a request. The model does not get the webhook address and the
  webhook secret of the deploys. Content that the model reads can contain prompt injection, so
  use a token with only read scopes. Refer to [mcp.md](mcp.md#safety).
- `cf NAME` runs `cf-NAME` from the `PATH` only when `cf` has no command `NAME`, so a plugin
  cannot replace a command of `cf`. The program gets the token of your sign-in.

## Chat and webhook channels

Each user, each account and the panel can send the notifications to Slack, Microsoft Teams,
Discord, Telegram or a webhook ([notification-channels.md](notification-channels.md)). Owners
and resellers give the addresses, so the panel uses a strict outbound mode for each channel,
also for a channel of the panel:

- **Allowed hosts.** Slack accepts only `hooks.slack.com`, Teams only the Workflows hosts
  (`*.logic.azure.com` and `*.api.powerplatform.com`), and Discord only its own hosts. The
  panel makes the Telegram address on `api.telegram.org` from the bot token. A webhook needs a
  public host name or a public IP address. The panel refuses names such as `localhost`,
  `*.local` and `*.internal`. The address needs HTTPS and has no user name or password.
- **Checked and pinned addresses.** The panel resolves the host one time for each message. It
  refuses the message when one address is not public: private, loopback, link-local (with
  `169.254.77.1` and the cloud metadata service), shared (100.64.0.0/10), unique local
  (fc00::/7), multicast, reserved, or an IPv4 address in an IPv6 form. It connects only to the
  checked address (`CURLOPT_RESOLVE`), so a DNS answer that changes has no effect.
- **No redirects, short requests.** The panel uses HTTPS only, does not follow a redirect,
  stops after 10 seconds and reads 16 KB of the answer at most.
- **Secrets.** The URL, the bot token and the webhook secret are encrypted at rest
  (`encrypted:array`). The API shows only a hint of the address, for example
  `hooks.slack.com/…/a1B2`, and the webhook secret one time only. An error, the audit log and
  the logs have the host name at most, never the path or the token.
- **No DNS oracle.** An error about an address that is not public has the host name only, not
  the address that the host resolves to. Thus an owner cannot find the addresses of the
  internal hosts of the panel network.
- **Events.** No channel gets `password.reset`. Only a personal channel gets the sign-in
  events, because they are about the sign-in of one user. Only that user and the
  administrators see a `signin.new_device` message, because it has the IP address of the
  sign-in. A channel of an account gets only the events of the users of that account. A member
  with a list of websites has only personal channels.
- **No disguised links.** A customer sets some values of a message, for example the keyword of
  an uptime check. Slack gets the text with `&`, `<` and `>` escaped. Discord gets the
  Markdown characters escaped, except in an address. Teams gets a zero-width space between `]`
  and `(`. Thus a value cannot make a link with a different text in a channel of the panel or
  of a reseller.
- **Signature.** A webhook has an HMAC-SHA256 signature with a secret of 40 random characters
  and a time, as the webhooks of the plugins.
- **Limits.** Each user, each account and the panel can have 10 channels. Each channel gets 20
  messages of one event in one hour at most. A support session cannot change a personal
  channel.
- **Own queue.** The owner of a channel chooses the address, and an address can answer slowly.
  The messages use the queue `notifications`. The queue worker takes a message from it only
  when the queue `default` is empty, so the jobs to the agents and the emails do not wait for
  a channel. After 5 failed messages in a row, the panel stops the messages to the channel
  until a test message succeeds.

## Plugins

A plugin is a program with its own token ([plugins.md](plugins.md)). The boundary is the
public API. The panel process never runs the code of a plugin, and no plugin path leads to an
agent or to the root helper.

- **Token.** Each plugin has its own user and token. The token has only the scopes of the
  manifest. A manifest cannot ask for `tokens:*`, `users:write` or `plugins:*`, so a plugin
  cannot make tokens, reset a password or change its own access. Nobody can sign in as the
  user of a plugin.
- **Approval.** Only an administrator installs a plugin, adds a trusted key, makes new
  credentials, changes the address of a plugin or turns on the developer mode. Each of these
  needs the password and the TOTP code (audit finding F09). The review shows each scope in
  plain words, and an update shows the scopes that it adds.
- **Signature.** The panel installs only a manifest that a trusted ECDSA P-256 key signed. The
  signature covers the exact bytes of the manifest, with the scopes. Only the developer mode
  accepts no signature.
- **Off means off.** A plugin that is off, or removed, gets status 403 for its token and its
  page tokens, and gets no events.
- **Webhooks.** Each delivery has an HMAC-SHA256 signature with a secret of 40 random
  characters and a time. The panel resolves the host one time and connects to the checked
  address, so a DNS answer that changes has no effect. It refuses the loopback interface, the
  link-local range (with `169.254.77.1` and the cloud metadata service), and multicast
  addresses. It does not follow redirects. The secret is encrypted at rest.
- **Pages.** A page has the origin of the plugin. The panel refuses an address with the host
  name of the panel, so the frame always separates the page from the panel. The page gets a
  token of the user who opens it, for 15 minutes, only after it asks, and only to its own
  origin. The rights of the user still apply. A page token cannot make a token. The frame has
  no permission to change the top window. The Content Security Policy of the web panel
  permits frames from `https:` only.
- **Actions.** An action is a button of a plugin on a website, a server or a customer. Only a
  sign-in session runs an action, and only on a target that the user can see. The plugin gets
  a token of that user for 15 minutes, with only the scopes of the plugin that the team role of
  the user also has, so the rights of the user still apply. The token of an action cannot make a token or run an action. The web panel shows
  a link from the answer only when the link is on the address of the plugin.
- **Before hooks.** A before hook lets a plugin refuse a change. It cannot change the request.
  The panel waits 5 seconds or less for each plugin. The panel does not ask a plugin about its
  own changes, so a plugin cannot block itself in a loop.
- **Containers.** The panel runs a plugin only from the image of a signed manifest. The
  signature covers the digest, and the agent pulls the image by its digest. The container is a
  website with the runtime `custom`: its own Unix user, rootless Podman, gVisor and fixed
  limits. Its database instance is the plugin, so the firewall lets it connect to no database
  server. It gets no files of a customer, no socket of the agent and no root helper. The token
  and the webhook secret go only to the container, as environment variables in a file that
  only its Unix user can read (mode 0600, `EnvironmentFile=` in the unit). The job payload with them is encrypted at rest,
  and the panel removes the environment from the payload when the job is complete. The host
  name is on its own domain (`plugins.` and the panel domain by default), and the panel refuses
  a host name that a website, a domain or a plugin has.
- **Server providers.** A plugin of a server provider gets the credentials of the account at
  the provider, and the cloud-init user data of each new server with its join token. The token
  works one time, for 60 minutes. The panel keeps the credentials encrypted, and keeps only the
  hash of the token. It never writes the token or the user data to its log, and the API never
  gives them. The token of a plugin cannot create a server. Refer to
  [plugins.md](plugins.md#security-of-a-server-provider).
- **CORS.** The API accepts browser calls from the origins of the plugins with pages. The API
  sends no cookies (`supports_credentials` is false), so a call needs a token.

What the boundary does not protect:

- A plugin can do all that its scopes permit, for all customers. A plugin with
  `websites:write` can delete each website. Approve only the scopes that the plugin needs.
- A page can do all that its scopes permit, as the user who opens it, for 15 minutes.
- The host of the plugin keeps the token. A person who gets access to that host gets the
  token. Turn off the plugin, or make new credentials, at once. For a plugin in the panel,
  root on its server can read the token.
- A container of a plugin can connect to the internet and to the public API, like a website.
- A plugin can show false data on its page. The panel shows the origin of the page above the
  frame.
- A plugin with a before hook can stop the changes of its hook, for all users. A plugin that is
  slow makes each of these changes up to 5 seconds slower. A hook with `"onError": "refuse"`
  stops the changes while the plugin is down. Turn off the plugin to remove its hooks.
- A plugin of a server provider can use the join token of a new server until the agent of the
  server uses it. Thus the plugin can join a different machine in place of the server. It can
  also do all that the API token of the account at the provider permits. Install such a plugin
  only from a publisher that you trust.

## Packs

A pack adds a website runtime, a database engine or an app ([packs.md](packs.md)). A pack is
data: names, usual commands, a port, a data directory, images with digests, and for an app,
archives with hashes and commands. The panel and the agent never run a program of a manifest on
the host. They run the commands of an app only in the containers of the website.

- **Approval.** Only an administrator installs, updates or removes a pack, adds a trusted key
  or turns on the developer mode for packs. An install, an update and the developer mode need
  the password and the TOTP code. The audit log records each change. A token needs the scope
  `packs:write`, and a plugin cannot get the scopes `packs:read` and `packs:write`.
- **Signature.** The panel installs a pack only when a trusted key or the release key signed
  the exact bytes of the manifest. The panel keeps these bytes. It does not trim them, so the
  signature stays correct.
- **Checks in three places.** The panel, the worker of the agent and the root helper each
  check the manifest and the signature. The panel and the agent use the same rules and the
  same test cases (`schema/pack-vectors.json`). A key that the contract does not have is an
  error, so an agent never ignores a key of a later contract.
- **Images.** The signature of the manifest covers the digest of each image, and the agent
  pulls only that digest. The agent adds a rule to the Podman signature policy for each
  repository of a signed pack: Podman pulls an image of the repository only with a signature
  of the key of the pack. The agent never changes a rule of the installer, and adds no rule
  for a repository that a rule of the installer covers. Thus a pack cannot make the policy
  of the release registry weaker.
- **One repository, one pack.** An image repository can be in one pack only, and not in an
  own image of the panel. Two packs with different keys cannot share a policy rule.
- **Names.** The name of a pack cannot be the name of a built-in runtime, an image family or
  a database engine. A pack cannot replace a built-in runtime.
- **Isolation.** A website of a pack runtime has the same unit and the same isolation as each
  other website: gVisor, a read-only root file system, no capabilities and its own network
  namespace.
- **Database engines.** A database server of a pack engine has the same unit and the same
  isolation as a built-in database server: gVisor, the user 999, a read-only root file
  system, no capabilities and the limits of its plan. The root helper makes the unit from the
  pack that it checked: the worker of the agent sends only the version. The agent runs only
  `/cf/manage` of the image, with `podman exec` in that container. It puts in the input only
  names and passwords that it checked. The password of the administrator of the engine is in
  a file that only root and the Unix user of the database server can read.
- **Apps.** The agent takes the app from the pack that it checked. It refuses an install job
  when the hash of the manifest is different. It downloads an archive only from a public
  address with HTTPS, with no proxy, and checks the SHA-256 hash that the signature covers. The
  worker keeps the archives in `/var/lib/cloudfactory/apps/`, which the website user cannot
  open. The Unix user of the website unpacks the archives, in a unit with the limits of the
  website. The unpack writes no more than the disk limit of the website, also on a server with
  no disk quotas. The commands of the app run in a build container or in the container of the
  website, with the isolation of each website. The passwords and the secrets of the install go
  to the commands in a file of mode `0600`, not on a command line. The panel keeps them
  encrypted, and removes the passwords from the job when the job ends. Refer to
  [The app contract cf-app/1](packs.md#the-app-contract-cf-app1).
- **Ports.** Each database pack gets its own block of host ports. The agent publishes a port
  only on the private address of the customer, and the host firewall lets only the websites
  of the customer connect to it.
- **Removal.** The panel refuses to remove a pack that websites or database servers use, and
  refuses to remove a trusted key that signed an installed pack. The agent also refuses to
  remove a pack whose runtime a website of its server uses, or whose engine a database server
  of its server uses.

Known limits:

- The image of a pack runs the code of each website of its runtime, so it can do all that
  such a website can do.
- The image of a database pack has all the data of its database servers. A publisher that you
  do not trust can read or change that data. Install only the database packs of publishers
  that you trust.
- The commands of an app have the rights of the website. They can connect to the internet and
  to the database servers of the customer, and can download code that the signature does not
  cover. Install only the app packs of publishers that you trust.
- A person who gets the private key of a publisher can sign a new version of its packs. Do
  not install a new version until the publisher has a new key. To stop trusting the old key,
  remove its packs, then remove the key.
- The developer mode accepts packs with no signature. A pack with no signature gets no policy
  rule, so its images must pass the policy of the installer. Do not use the developer mode on
  a production panel.

## Backups

- Each server with the role `web` or `email` has its own restic repository and its own
  repository password. The panel sends a password only to its server, with each backup job. A person who
  has root access to one server cannot read the backups of the other servers.
- The agent does not keep the repository password or the credentials of the object storage
  in a file. It gets them with each job and gives them to restic in the environment, not in
  the command line.
- Each server with the role `web` or `email` can have its own key for the object storage. The storage
  provider limits the key to the repository of that server. The panel sends the key only to
  that server, with each backup job. A person who has root access to one server can then not
  read, delete or change the backups of the other servers. Refer to
  [installation.md](installation.md#one-storage-key-for-each-server).
- A server that has no key of its own gets the shared key of the backup policy. The shared
  key has access to the repositories of all servers. The **Backups** page shows the servers
  that use the shared key. Refer to [Known limits](#known-limits).
- A server must delete old data from its own repository. Thus a person who has root access
  to a server can delete the backups of that server. Versioning or an object lock in the
  bucket keeps deleted data for a set time.
- A backup keeps the SHA-256 sum of each database dump (refer to [Databases](#databases)).
- restic reads the files of a website as root while the website operates, and the owner of
  the website can replace a directory with a symbolic link at any time. Thus the agent runs
  each `restic backup` in a jail (`cf-agent jail`): a mount namespace whose root is an empty
  file system in memory. The jail has only the system programs (`/usr`), the CA
  certificates, the files that find a host name, four devices, the paths of the backup
  (read-only) and a temporary directory. It has no `/proc`, no `/root`, no `/etc/shadow`, no
  `/etc/cloudfactory` and no files of a different website. A link in the files of a website
  then points to a file of the same backup or to nothing. The agent opens each path of the
  jail without symbolic links, and the root helper refuses a `restic backup` that is not in
  a jail with exactly the paths of the backup.
- The backup of a database is in the repository of the server of its database server. For a
  website with a database on a different server, the agent of that server makes the dump
  and keeps it in its own repository. No dump and no repository password goes to a
  different server, and no database user for backups is open to the network.

## Account exports

- An archive has the environment variables of the websites, which often have passwords and
  keys. Only a token with the scope `exports:read` or `exports:write` can see, start or
  download an export, and a plugin cannot have these scopes. An owner exports only its own
  account, and a reseller exports only its own account and the accounts of its customers.
- The archive has no passwords, no password hashes and no private keys. The panel does not
  keep the passwords of the database users and of the mailboxes, and the description does not
  have the private key of a deploy, the DNSSEC key or the values of the build secrets.
- The panel keeps the description encrypted in its database. The parts are files on the disk
  of the panel, in a directory that only the panel can read (mode 0700). The panel removes
  them after 7 days, and when a user removes the export.
- A download link has a signature with the application key of the panel, and is valid for
  10 minutes. The link is the only credential, so the browser downloads the archive with no
  token. The audit log records each link with the user who asked for it.
- The agent makes the parts with no new root work. `cf-agent site-archive` runs as the Unix
  user of the website, so it cannot read a file that the website cannot read, and it does not
  follow symbolic links. The agent accepts a job only for a website in its state, with the
  Unix user of that website, and only for the databases of that Unix user.
- A part of a server goes only to the parts of that server: the panel answers 404 when the
  agent of a different server sends a piece of it.
- The panel refuses a piece when its disk has less free space than the reserve (2 GiB or 5%
  of the disk). An export thus cannot fill the disk of the panel.

## The mesh between servers

The mesh is the set of encrypted tunnels between the servers of one panel (refer to
[architecture.md](architecture.md#the-mesh-between-servers)). The traffic of a tunnel goes
through the internet, so the design assumes that a person can read and change each packet.

- **Encryption.** Each tunnel is a WireGuard tunnel. WireGuard encrypts each packet and
  accepts a packet only from the key of the other server.
- **Private keys.** The root helper of each server makes the key pair of the server. The
  private key stays in a file of root on the server. The panel, the worker of the agent and
  the other servers do not get it.
- **Pre-shared keys.** Each tunnel also has a pre-shared key, which the panel makes. A person
  who records the traffic now and breaks the key exchange later, for example with a quantum
  computer, also needs this key. The panel keeps it encrypted in its database.
- **The panel is the directory.** A server gets the public key of a different server only
  from the panel, through the agent connection with mutual TLS. A person who controls the
  panel can thus add a server to the mesh. That person can already run jobs on all servers.
- **The addresses of each key.** A server accepts from a tunnel only the packets that have
  the mesh address of the other server as their source, or the address of a network member
  on the other server (`AllowedIPs`). A network member opens no connection, so a packet from
  a member address is an answer. Thus the source address of a new connection identifies the
  server that has the key. An address is the address of one server or of one member of one
  server: the agent refuses a state that gives one address to two servers.
- **The tunnel port.** The firewall accepts the UDP port of the tunnels only from the tunnel
  addresses of the other servers of its tunnels. For all other addresses, the port is closed.
- **Traffic that comes out of a tunnel.** The firewall has a chain for it. The chain accepts
  an ICMP echo request, with a rate limit, and drops all other traffic. Thus a tunnel does not
  open SSH, the agent port, a database or a website of a server to the other servers. The
  one exception is a network member: refer to
  [The networks of the customers](#the-networks-of-the-customers).
- **Traffic into a tunnel.** Only root, and a website for the members of its networks, can
  open a connection to an address of the mesh range. Each other website user, the worker of
  the agent and the service users get a refusal. A server does not forward packets from or to
  the interface of the mesh.
- **Named networks.** A customer can separate its own websites and database servers with
  named networks. The firewall then refuses a connection from a website to a member address
  that is in none of its networks. This is a separation between the applications of one
  customer. It does not replace the separation between customers, which does not depend on
  the networks. The names of the engines stay open between a website and the database
  servers of its customer on the same server.
- **The move of a database server.** The data of a database server that moves goes through
  the tunnel between its old server and its new server, never through the panel. Only the
  root helpers send and receive it: the worker cannot connect to the mesh range and cannot
  read the data. The new server opens TCP port 7445 on its mesh address only for the mesh
  address of the old server, and only for the time of the move. It accepts a connection only
  with the token of the move: 32 random bytes from the panel, which the panel removes from
  the jobs when they end. The root helper refuses a peer that is not in its mesh state, a
  path outside the data directory, a hard link, a device file and a secret that is not of
  the engine. It writes each file with the owner of the database server, and it applies the
  disk limit of the database server.
- **The move of a website.** The files of a website that moves use the same tunnel, port and
  token. The root helpers never read or write the files as root (CF-05): `tar` runs as the
  website user on the two servers, and the new server does not take the owners from the
  stream. Thus a file of the stream cannot go outside the directories of the website user,
  and the disk limit of the website applies. The new server accepts the files only for a
  website that its state records as stopped and with the same Unix user. The old website
  stays stopped, with no SFTP access, while its files move. A website never operates on the
  two servers at the same time.
- **Checks of the state.** The worker and the root helper examine each value of the state
  from the panel: the range is a private IPv4 network, each mesh address is in the range,
  each tunnel address is a public IP address, and each key has the correct form. The root
  helper refuses a state with an older version, so a recorded job cannot bring an old key
  back.
- **A server that an attacker controls.** That server has its own private key and the
  pre-shared keys of its tunnels. It can send packets with its own mesh address into its
  tunnels, and the other servers drop all of them except the echo requests. It cannot read
  the traffic of a tunnel between two other servers. Make a new key on the server after you
  repair it, or remove the server from the panel. The panel then removes its key from the
  other servers.

## The networks of the customers

A website connects to a database server of its networks by a name such as
`shop-db.internal` (refer to
[architecture.md](architecture.md#the-networks-of-the-customers)). The database server can be
on a different server. A website also connects to a different website of its networks, by a
name such as `shop-a1b2.internal` on port 80. These are the controls:

- **The firewall decides, not the name.** The hosts file of a website has only the names of
  the members of its networks. A website that writes an address in its own configuration gets
  the same answer from the firewall as with a name.
- **On the server of the website.** The firewall lets a connection to a member address pass
  only for the Unix user of a website that is in a network with the member, and only on the
  port of the member. pasta opens each connection of a container as the Unix user of the
  container. Thus a website of a different customer on the same server gets a refusal.
- **On the server of the member.** The firewall accepts a connection from a tunnel only when
  three values agree: the mesh address of the server that sent it, the member address, and
  the port of the member. The server that sent it must have a website in a network with the
  member. The firewall compares the address and the port from before the address change, so
  the port of the container on the server gives no access. All other traffic from a tunnel is
  dropped, as before.
- **What a server can do to a member of a different server.** A server whose root is in the
  hands of an attacker can connect to each member that one of its websites can connect to. It
  cannot connect to a member of a customer that has no website on it. Each connection also
  needs the password of a database user. Put the websites of customers that must not share
  this limit on different servers.
- **The same client address.** A database server sees `169.254.80.1` as the client for each
  website container, on its own server and on a different server. Thus a database user with
  the access `website` can connect from each website that the firewall lets through, and from
  no other address. A database server cannot find from the address which website connects. As
  before, the password of the database user is the control between the websites of one
  customer.
- **A website that is a member has no password.** A database server asks for the password
  of a database user. A website on port 80 does not: each website that is in a network with
  it can send it requests, and the website sees the same client address for each of them.
  Thus the members of one network trust each other. An application that must know which
  website sent a request needs its own control, for example a token in the request. A server
  whose root is in the hands of an attacker can send requests to each website member that
  one of its websites can connect to.
- **A website member and the edge proxy.** A connection to the network name does not go
  through the edge proxy. It has no TLS, no access log of the edge and no stop page. Between
  two servers, the WireGuard tunnel encrypts it. The port of the container on the private
  service address stays closed for each website: the firewall accepts a connection of a
  website only when the connection was to the member address and port 80 before the address
  change, and the Unix user of the website has that member in its networks.
- **A private website.** It has no route in the edge proxy, so no address on the internet
  can send it a request. The port of its container on the private service address is closed
  for each website, as for a public website. The only path is the member address on port 80.
- **A worker with a command of the customer.** The command is one line with no control
  characters (the rule `commandLine`, as for a cron job), and the agent checks each argument.
  It runs only in the container of the worker: in the gVisor sandbox, as the Unix user of
  the website, with no Linux capabilities, with a read-only image, and with the CPU, memory
  and process limits of the plan. The firewall rules for the connections that a website
  opens also apply. Thus the command can do what the PHP code of a website of the same
  customer can do, and no more. A worker counts as a website of the plan, so a customer
  cannot make more containers than the plan allows.
- **Checks of the root helper.** The worker of the agent makes the rules, and the root helper
  examines each one. A rule can open only an address of the mesh range that is not the
  address of a server, only for a UID of a website user, and only on the usual port of an
  engine or on port 80. The address change of a member can go only to a port of a database
  server on the database network, or, for port 80, to a port of a website container on the
  private service address (20000 to 29999). A name must end in `.internal`, and it can point only to an address of
  the mesh range. Thus a worker that an attacker controls cannot use these operations to
  open SSH, the agent port or a public address, or to give a website a false address for a
  public name. It can give a website of its server access to a network member, as it can
  give a website access to a database server of a different customer on its server. Each
  connection also needs the password of a database user.
- **The hosts file.** Root owns the file and its directory. The website container has the
  file as a read-only mount.
- **Database jobs for a website of a different server.** The agent of the server of a
  database server runs the jobs for its databases and its database users. For a website of
  a different server, the agent has no record of the website, so the job has the ID of the
  customer. The agent does the job only when the database server is a database server of
  that customer. For a website of its own server, the agent uses its record of the website:
  a job with a different customer is refused. As before, each name of a database and of a
  database user starts with the Unix user of the website, and the panel gives each website
  a different Unix user.
- **Tunnels that the panel makes.** The panel makes a tunnel between two servers only when a
  website on one server is in a network with a database server on the other. It removes the
  tunnel when this is no longer true.

## Firewall

The installation script sets an nftables table. The table blocks all incoming traffic except
SSH, SFTP (port 2200 by default), HTTP, HTTPS and the agent port. The agent changes only the
SFTP rule, which has the comment `# cloudfactory-sftp`, and the rules of the DNS server,
which have the comment `# cloudfactory-dns`. The DNS rules open port 53 (UDP and TCP) on a
server that has DNS zones.

The table also limits the outgoing connections:

- Only root and the edge proxy can connect to a website port or a panel port on the private
  service address. Only root and the user `cf-panel` can connect to the database of the panel.
  The worker of the agent (the user `cf-agent`) has no rule. It gets a connection only from
  the root helper (refer to [The root helper of the agent](#the-root-helper-of-the-agent)).
- Each element of the set `service_access` is a Unix user and a port on the private service
  address that the user can also connect to. The agent writes the elements in its files.
  With the virus scan of the mail, the file `mail.nft` adds the user `cf-mail` and the port
  of its virus scanner (19028). The file also refuses the edge proxy for this port. Thus
  only root and the mail server can connect to the scanner.
- Each customer has one address of the database network `169.254.80.0/20` on a server for
  its database servers. Only root and the website users can connect to this network. The
  set `database_access` has one element for each website and each database server of its
  customer: the UID of the website, the address of its customer and the port of the database
  server. The agent writes the elements, and nftables loads them from
  `/etc/cloudfactory/firewall/database-access.nft`.
- Each database server and each storage instance has its own Unix user, with a UID from 10000
  to 19999. The table refuses each new connection of these users. A database server or a
  storage instance answers its clients, and opens no connection itself. Thus a person who controls a database server cannot connect
  from it to the internet, to a private network or to a service of the server.
- The chain `websites` gets each new connection of a user with a UID from 20000 to 59999,
  thus each connection that a website opens. It permits the database ports on the address of
  the customer of the website, DNS, and the HTTP and HTTPS ports of the server. It refuses all other addresses of the server, the
  private networks (`10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `100.64.0.0/10`), the
  link-local addresses (`169.254.0.0/16`, `fe80::/10`), the unique local addresses
  (`fc00::/7`), multicast, and port 25 of other servers.
- On a server with email, the agent adds the file `/etc/cloudfactory/firewall/mail.nft`. It
  opens the mail ports 25, 465, 587 and 993 and redirects them to the ports of the mail
  container. The chain `mail` gets each new connection of the user `cf-mail`. It permits DNS
  and the ports 25, 465, 587 and 2525 of public addresses, and refuses all other connections.
  With the virus scan, the file also refuses each new connection of the user `cf-mail-scan`.
  The root helper removes the rules of the scanner while it pulls a new scan image. Refer to
  [Email](#email).
- The chain `webmail` gets each new connection of the user `cf-webmail`. It permits DNS, the
  edge proxy of the server (port 443, which the firewall sends to 8443) and port 443 of public
  addresses. It refuses all other addresses of the server and the private networks.
- On a member of a mail cluster, the file also accepts the private network (UDP port 51877)
  from the other members, and the cluster ports on the interface `cf-mail`.
- The mesh has four sets: `mesh_port`, `mesh_range`, `mesh_endpoints4` and `mesh_endpoints6`.
  The table accepts the UDP port in `mesh_port` only from the addresses in the two sets of
  tunnel addresses. The chain `mesh_input` gets all traffic that comes out of a tunnel. It
  accepts an ICMP echo request and drops the rest. Only root can open a connection to an
  address in `mesh_range`. The chain `mesh_forward` drops each packet that a server would
  forward from or to the interface `cf-mesh`. The agent writes the elements of the sets, and
  nftables loads them from `/etc/cloudfactory/firewall/mesh.nft`. On a server from an earlier
  release, the agent adds the sets and the rules to the file of the installer with the first
  tunnel. Refer to [The mesh between servers](#the-mesh-between-servers).
- The networks have two sets and one map: `network_access` (the UID of a website, a member
  address and a port), `mesh_access` (the mesh address of a server, a member address and a
  port) and `mesh_members` (a member address and a port give the address and the port of the
  container). The NAT chains change the destination of a connection to a member of the
  server, from a tunnel and from a website of the server. They also set the source address
  `169.254.80.1` for such a connection. The agent writes the elements, and nftables loads
  them from `/etc/cloudfactory/firewall/network.nft`. Refer to
  [The networks of the customers](#the-networks-of-the-customers).
- The options `--allow-website-smtp` and `--allow-website-network` of the installation script
  open port 25 or a private network for the websites. Refer to
  [installation.md](installation.md#connections-from-the-websites).

## Known limits

These items stay open in release 0.1:

- **Zones from before the TXT proof was mandatory.** The panel asks for the TXT proof when a
  customer makes a zone. It does not examine the zones that customers made before this rule.
  An administrator examines these zones on the **DNS** page and removes a zone that its
  customer does not control.
- **One origin for Adminer.** All customers use the same Adminer domain, so the browser puts
  the Adminer pages of all customers in one origin. Each sign-in has its own random address,
  `/<tool>/<random key>/`, and the session cookie of Adminer has this path only. Adminer
  serves no other path, and keeps nothing in the storage of the browser. Thus a script on the
  Adminer page of one sign-in does not get the cookie of a different sign-in, and cannot find
  its address. The separation is the cookie path and a random address, not a separate origin.
  Use one browser profile for each customer when you manage the databases of different
  customers. A domain for each customer gives a separate origin.
- **A server that had the role `dns`.** When you turn off DNS on a server, the panel removes
  the zones from the server. The empty container `cf-dns` and the firewall rules for port 53
  stay until you remove them.

- **Image tags.** The signature policy accepts a signed image for each tag of its repository
  (`matchRepository`). A person who can write to the registry can thus give an old signed
  image a new tag. That person cannot add an image with no signature. The correction is to
  pull each image by its digest from the signed release manifest.
- **Service images between releases.** The edge, SFTP, database and panel images get security
  fixes only with a new release. The daily rebuild of the images is off (refer to
  [releasing.md](releasing.md#daily-image-rebuild)), and the rebuild tags are only for the
  runtime images of the websites.
- **Credentials of the object storage.** The panel does not make the keys of the servers,
  and it does not examine their permissions. An administrator makes each key at the storage
  provider and sets it on the **Backups** page. Until each server has its own key, a person
  who has root access to a server with the shared key can delete the backup data of all
  servers, but cannot read it. An SFTP server and a restic REST server cannot limit a key to
  the path of one server, so each key of such a target has access to the backups of all
  servers. Do these steps at the storage provider:
  - Use a bucket that has only the Cloudfactory backups.
  - Give each server its own key, with access to its own path only.
  - Turn on versioning or an object lock for the bucket, with a retention time that is longer
    than the longest backup retention. Deleted data then stays until that time ends.
  - Give no key the permission to change the bucket settings (versioning, lifecycle, policy)
    or to delete object versions.
- **Custom registry.** An administrator can set a custom registry address. The panel server
  then sends requests to that address.
- **Join token.** The person who has a join token gives the agent address that the panel
  calls. Give a join token only to a person whom you trust with a server.
- **Shared database containers of release 0.1.9.** A server from release 0.1.9 or an earlier
  release has one shared MariaDB container and one shared PostgreSQL container, which run as
  the Unix user `cf-db`. This release does not operate them, and the update does not remove
  them. Until an administrator removes them, the containers run with their data, and the
  firewall of the earlier release lets each website of the server connect to them. Remove
  them after the update, and run the installer again (refer to
  [installation.md](installation.md#a-server-from-release-019)).
- **Firewall rule of the database servers on a server from an earlier release.** The
  installer writes the rule that refuses the connections of the Unix users of the database
  servers. A server that you installed with an earlier release gets the rule when you run
  the installer again.
- **Client addresses behind a CDN.** The IP address rules and the sign-in limit use the
  address that connects to the edge proxy. When a website is behind a CDN or a proxy, for
  example Cloudflare, all requests come from the addresses of the CDN. The edge proxy does
  not read `X-Forwarded-For`, because each client can set it.
- **IPv6 addresses for the sign-in limit.** The sign-in limit counts the requests of each
  address. A client with an IPv6 network can use many addresses, and gets the limit for each
  address. Add the network to the block list to stop it.
- **The firewall is not complete protection.** The firewall uses paranoia level 1, examines
  only the first 1 MiB of a request body and does not examine the responses. It cannot see an
  attack in a part that it does not examine. Keep the software of each website up to date.
- **Rights of the worker of the agent.** The worker is not root, but it can act as each
  website user, it manages each database server, and it has the full admin API of the edge
  proxy. Refer to [The root helper of the agent](#the-root-helper-of-the-agent). A possible
  correction for the edge proxy is a root helper that accepts only the route changes of a
  fixed form.
- **Servers with no disk limits.** A server with no user quotas and no loop devices (for
  example a container of an LXC host with a file system that is not ext4 or XFS) cannot apply
  the disk limit of a website or of a database server. On such a server, a customer that
  fills the disk of the server stops the websites and the database servers of all customers.
  The panel shows `disk-quotas` and `database-disk-limits` as parts of the server that are
  off.
- **Websites and database servers from before the disk images.** On a file system with no
  user quotas, a website or a database server that has a directory keeps it, and has no disk
  limit. Only a new website or a new database server gets a disk image. The panel shows
  `disk-quotas` or `database-disk-limits` as a part of the server that is off, with the
  number of these websites or database servers. To give them a limit, turn on the user
  quotas.
- **Servers with no disk I/O limits.** When the agent does not find the disk of the websites,
  for example on ZFS, a website with a directory gets no disk I/O and disk operations limits.
  Such a website can use all of the disk speed of the server, and the other websites become
  slow. The panel shows `disk-io-limits` as a part of the server that is off.
- **Home directory of a website with a disk image.** The disk image limits the files of the
  website. It does not limit the home directory of the website user, which has the files of
  Podman, the log file of the website (10 MB at most) and, for a custom image, the copy of
  the image. A customer with a custom image can thus use disk space of the server with the
  size of that image. The images of the releases that deploys built from a Dockerfile are
  there too. Between two deploys, there are at most 6 images: the images of the 4 releases
  that the panel keeps, of the new release, and of the release that was live before the
  deploy. During a deploy, the image of that deploy is there too, so there are at most 7
  images. The last step of each deploy removes the other built images. A build on a server
  with disk limits makes an image that is smaller than the disk limit of the website. But a
  moved image can be larger, up to 64 GiB. An image from before a change of the plan can be as
  large as the disk limit of the old plan. During a vulnerability scan, the archive of the
  image and the temporary files of the scan are there too. A scan starts only when the disk
  has free space of 3 times the size of the image. Refer to
  [image-scans.md](image-scans.md#how-a-scan-works). A user quota counts these files.
- **Sum of the disk limits.** A user quota and a disk image use only the disk space that
  the website or the database server uses, and the sum of the disk limits can be more than
  the disk of the server. Monitor the free disk space of the server.
- **Base images.** The Containerfiles name the base images by tag, not by digest.
