# Chat and webhook channels

The panel can send the notifications to a chat channel or to your own webhook, as well as by
email. This guide tells each user how to add a channel. It also tells developers how to
receive and check a webhook.

The panel has these types of channel:

| Type            | What the panel sends                                                               |
| --------------- | ---------------------------------------------------------------------------------- |
| Slack           | A message with a header and the text, to an incoming webhook.                      |
| Microsoft Teams | An Adaptive Card, to a webhook of a Teams workflow.                                |
| Discord         | An embed with the title, the text, the colour of the brand and the time.           |
| Telegram        | A text message from your bot, to a group, a channel or a user.                     |
| Webhook         | A signed `POST` request with a JSON body, to your HTTPS address.                   |

The text of a message comes from the email template of the event. The panel removes the
greeting line, for example "Hello Ann,". Refer to
[email-notifications.md](email-notifications.md#templates).

## Who gets what

Each channel has a scope:

| Scope    | Shown as | Who adds it                                         | The events that it gets                          |
| -------- | -------- | --------------------------------------------------- | ------------------------------------------------ |
| Personal | Only me  | Each user, for itself                               | The events that the user gets by email.          |
| Account  | Account  | A user of a customer with `notifications:write`     | The events that the users of the account get.    |
| Panel    | Panel    | An administrator with `notifications:write`         | The events that the administrators get.          |

The rules:

- A channel gets the same events as the email. Refer to
  [email-notifications.md](email-notifications.md#events). Select the events of each channel.
- A channel gets its events also when the users turned off the email of the event.
- A channel gets one message for each event, also when many users of the account get the
  email.
- The panel never sends `password.reset` to a channel, because the email has a secret link.
- Only a personal channel can get `signin.new_device` and `signin.support`. These events are
  about the sign-in of one user. The email of `signin.new_device` has the IP address of the
  sign-in.
- An account channel of a reseller gets the events of the reseller. These include the events
  of its customers that the reseller gets by email.
- A message to a channel of a customer of a reseller has the brand and the template of the
  reseller, as the email has.
- A support session cannot add, change or remove a personal channel.
- A member with a list of websites can use only personal channels. Such a member gets only
  the events of the websites in the list.

## Add a channel

1. Go to **Settings**, then **Notifications**.
2. In **Chat and webhooks**, select **Add channel**.
3. Select the type.
4. Type a name, for example the name of the chat channel.
5. In **Who gets it**, select the scope. The list shows only the scopes that you can change.
6. Type the webhook URL. For Telegram, type the bot token and the chat ID.
7. Select the events.
8. Select **Add channel**.
9. Open the menu of the channel.
10. Select **Send test message**. The panel sends the message at once and shows the answer of
    the service.

The panel keeps the address and the token encrypted. It does not show them again. The list
shows only a hint, for example `hooks.slack.com/…/a1B2`. To change the address, select
**Edit** and type the new address. An empty field keeps the saved value.

You can have 10 channels for each user, each account and the panel. When a scope has 10
channels, **Who gets it** does not show it.

### Slack

1. In Slack, make an app at <https://api.slack.com/apps>, or open an app that you have.
2. Select **Incoming Webhooks**.
3. Turn on the incoming webhooks.
4. Select **Add New Webhook to Workspace**.
5. Select the channel.
6. Select **Allow**.
7. Copy the webhook URL. It starts with `https://hooks.slack.com/services/`.

The panel escapes `&`, `<` and `>` in the text, so that a value cannot make a link or a
mention.

### Microsoft Teams

Teams retired the Office 365 connectors. The panel refuses an address on
`webhook.office.com`. Use a workflow:

1. In Teams, open the channel.
2. Select **More options** (…).
3. Select **Workflows**.
4. Select the template **Send webhook alerts to a channel**.
5. Type a name for the workflow.
6. Select **Next**.
7. Select the team and the channel.
8. Select **Add workflow**.
9. Copy the URL. Its host ends with `logic.azure.com` or with `api.powerplatform.com`.

The panel sends a message with one Adaptive Card (version 1.4). The workflow posts the card in
the channel. The title is a bold `TextBlock`. Each line of the text is a `TextBlock` with
`wrap`:

```json
{
  "type": "message",
  "attachments": [
    {
      "contentType": "application/vnd.microsoft.card.adaptive",
      "contentUrl": null,
      "content": {
        "$schema": "http://adaptivecards.io/schemas/adaptive-card.json",
        "type": "AdaptiveCard",
        "version": "1.4",
        "body": [
          { "type": "TextBlock", "text": "Failed: Create database", "weight": "Bolder", "size": "Medium", "wrap": true },
          { "type": "TextBlock", "text": "This job did not complete:", "wrap": true, "spacing": "Medium" },
          { "type": "TextBlock", "text": "Website: shop.example.com", "wrap": true, "spacing": "None" }
        ]
      }
    }
  ]
}
```

A `TextBlock` shows Markdown. The panel puts a zero-width space between `]` and `(`, so that a
value cannot make a link with a different text. An address alone stays a link.

### Discord

1. In Discord, open the settings of the channel.
2. Select **Integrations**, then **Webhooks**.
3. Select **New Webhook**.
4. Select **Copy Webhook URL**. It starts with `https://discord.com/api/webhooks/`.

The message has no mentions. The panel turns off `@everyone` and the other mentions. The
panel also escapes the Markdown characters of the text, except in an address. Thus a value
cannot make a link with a different text, a heading or a mention.

### Telegram

1. In Telegram, start a chat with `@BotFather`.
2. Send `/newbot`.
3. Do the steps that BotFather gives.
4. Copy the token of the bot, for example `123456789:AAH…`.
5. Add the bot to the group or to the channel. In a channel, the bot must be an administrator.
6. Get the chat ID. For a public channel, the chat ID is `@name`. For a group, do these steps:
   1. Send a message in the group.
   2. Open `https://api.telegram.org/bot<token>/getUpdates`.
   3. Find `"chat":{"id":…}`. The number is the chat ID, for example `-1001234567890`.
7. In the panel, type the token and the chat ID.

The panel never shows the token in the API, in an error or in a log. The list shows the chat
ID with its middle part hidden.

### Webhook

1. Type the HTTPS address of your service.
2. Select **Add channel**.
3. Copy the signing secret. The panel shows it one time only.
4. Keep the secret in the secret store of your service.

To make a new secret, do these steps:

1. Select **Edit**.
2. Select **Make a new signing secret**.
3. Select **Save**.
4. Copy the new secret. The old secret stops at once.

## The webhook request

The panel sends a `POST` request with these headers:

| Header                   | Value                                                                  |
| ------------------------ | ---------------------------------------------------------------------- |
| `Content-Type`           | `application/json`                                                     |
| `User-Agent`             | `Cloudfactory-Notifications/1`                                         |
| `Cloudfactory-Event`     | The event, for example `job.failed`. A test message has `test`.        |
| `Cloudfactory-Delivery`  | The ID of the message. A second try has the same ID.                   |
| `Cloudfactory-Signature` | `t=<Unix time>,v1=<HMAC-SHA256 in hexadecimal>`                        |

The body:

```json
{
  "event": "job.failed",
  "subject": "Failed: Create database",
  "body": "This job did not complete:\n\nCreate database\nWebsite: shop.example.com\n…",
  "values": {
    "brand": "Example Hosting",
    "error": "Disk full",
    "job": "Create database",
    "name": "Acme Ltd",
    "panelUrl": "https://panel.example.com",
    "server": "web-1",
    "time": "29 Nov 2026 10:00 UTC",
    "website": "shop.example.com"
  },
  "sentAt": "2026-11-29T10:00:00+00:00",
  "channel": { "id": "01jf…", "name": "Incident tool" }
}
```

`values` has the values of the template of the event. `{{name}}` is the name of the user for
a personal channel, the name of the account for an account channel, and the brand name for a
panel channel. `values` never has a secret value. Your service must accept new fields and new
events.

Your service must answer with a status from 200 to 299 in 10 seconds or less. Use the
`Cloudfactory-Delivery` header to find a message that you got before.

### Check the signature

The signature is the HMAC-SHA256 of the time, a full stop and the body, with the secret as the
key. Do these steps for each request:

1. Read the time `t` and the value `v1` from the header `Cloudfactory-Signature`.
2. Calculate the HMAC-SHA256 of `<t>.<body>` with the secret. Use the body exactly as you got
   it.
3. Compare the result with `v1`. Use a comparison in constant time.
4. Refuse the request when the time is more than 5 minutes from your clock.

In PHP:

```php
$secret = getenv('CLOUDFACTORY_SECRET');
$body = file_get_contents('php://input');
$header = $_SERVER['HTTP_CLOUDFACTORY_SIGNATURE'] ?? '';
if (! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m)
    || ! hash_equals(hash_hmac('sha256', $m[1].'.'.$body, $secret), $m[2])
    || abs(time() - (int) $m[1]) > 300) {
    http_response_code(401);
    exit;
}
$message = json_decode($body, true);
```

In a shell, with the body in `body.json` and the header in `HEADER`:

```sh
t=${HEADER#t=}; t=${t%%,*}
v1=${HEADER##*v1=}
hmac=$({ printf '%s.' "$t"; cat body.json; } | openssl dgst -sha256 -hmac "$CLOUDFACTORY_SECRET" | awk '{print $NF}')
[ "$hmac" = "$v1" ] && echo "The signature is correct."
```

## Safe connections

Owners and resellers give the addresses, so the panel must not connect to its own network for
them. The panel uses these rules for each channel, also for a channel of the panel:

- Each type accepts only the hosts of its service:
  - Slack: `hooks.slack.com`, with a path that starts with `/services/`.
  - Microsoft Teams: a sub-domain of `logic.azure.com` or of `api.powerplatform.com`.
  - Discord: `discord.com`, `discordapp.com`, `canary.discord.com` or `ptb.discord.com`, with
    the path `/api/webhooks/<id>/<token>`.
  - Telegram: the panel makes the address on `api.telegram.org` from the token.
  - Webhook: a public host name, or a public IP address.
- The address must use HTTPS. It cannot have a user name or a password.
- The panel finds the addresses of the host one time for each message. It refuses the message
  when one address is not public: private, loopback, link-local (with the metadata service of
  a cloud and the address `169.254.77.1`), shared (100.64.0.0/10), unique local (fc00::/7),
  multicast or reserved. It also refuses an IPv4 address in an IPv6 form.
- The panel connects only to the addresses that it checked. A DNS answer that changes after
  the check has no effect.
- The panel does not follow a redirect.
- The panel stops after 10 seconds. It reads 16 KB of the answer at most.
- The panel refuses a webhook host name such as `localhost`, or a name that ends with `.local`,
  `.internal`, `.lan` or `.home.arpa`. Outside the demonstration mode, it also refuses a
  webhook host that has no public address when you add the channel.

An error of a channel is a short text, for example `Slack answered with HTTP status 404.`. It
has the host name, but never the path of the address, the token or the IP address of the
host. Thus an error does not show the addresses of a private network.

To send to a service in a private network, use a [plugin](plugins.md) with the event webhooks.

## Limits and errors

- You can have 10 channels for each user, each account and the panel.
- Each channel gets 20 messages of one event in one hour at most. The panel does not send the
  other messages of that hour.
- The panel tries a message 3 times (after 1 minute and after 5 minutes). Then the message
  fails, and the list of channels shows the error in a warning colour.
- After 5 failed messages in a row, the panel stops the messages to the channel. The error of
  the channel tells you this. The panel starts the messages again after a test message that
  succeeds, or after you change the address or the token.
- The panel does not send a failed message to a channel again. To correct a channel, do these
  steps:
  1. Correct the address or the token of the channel.
  2. Send a test message.
- A channel that is off gets no messages.
- The messages to the channels have their own queue, `notifications`. The queue worker takes a
  message from this queue only when the queue `default` is empty. Thus a slow address does not
  stop the jobs to the agents or the emails.

**Settings**, **Notifications**, **Sent notifications** shows the messages to the channels
too. The column **Via** shows the type of the channel. Only the user and the administrators
see a `signin.new_device` message to a personal channel.

## Command line

```sh
cf notifications channels list
CF_CHANNEL_URL='https://hooks.slack.com/services/…' \
  cf notifications channels add --type slack --name '#alerts' --event job.failed --event uptime.down
CF_TELEGRAM_BOT_TOKEN='123456789:AAH…' \
  cf notifications channels add --type telegram --name 'On-call' --scope account --all-events --chat-id -1001234567890
cf notifications channels test ID
cf notifications channels remove ID
cf notifications list --via channel
```

The command reads the URL from `CF_CHANNEL_URL` and the bot token from
`CF_TELEGRAM_BOT_TOKEN`. When the variable is empty, the command asks for the value. Do not
give a secret as an argument, because the shell history keeps it. A new webhook shows its
signing secret one time.

## API

The routes are in [openapi/openapi.yaml](../openapi/openapi.yaml), with the tag
"Notifications":

| Route                                     | What it does                                            |
| ----------------------------------------- | ------------------------------------------------------- |
| `GET /v1/notification-channels`           | The channels that you can see, the scopes that you can change with their events, and the limit. |
| `POST /v1/notification-channels`          | Adds a channel. A webhook has its `secret` in the answer, one time only. |
| `PATCH /v1/notification-channels/{id}`    | Changes a channel. `newSecret: true` makes a new secret for a webhook. |
| `DELETE /v1/notification-channels/{id}`   | Removes a channel and the records of its messages.      |
| `POST /v1/notification-channels/{id}/test` | Sends a test message now. A failure gives status 422 with the reason in `message`. |

A personal channel needs the scope `notifications` or the scope `tokens` of the own account,
as the email preferences. An account channel or a panel channel needs `notifications:read`
to read it and `notifications:write` to change it.

`GET /v1/notifications` has the field `channel` (`{id, type, name}`, or null for an email) and
the filter `via=email` or `via=channel`.
