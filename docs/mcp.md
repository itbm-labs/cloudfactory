# AI tools: the MCP server `cf mcp`

`cf mcp` connects an AI tool to the panel. Claude Desktop, Claude Code, Cursor and other AI
tools use the Model Context Protocol (MCP) to call tools of a server. `cf mcp` is such a
server. Each tool is one request to the public API of the panel, with the token of the CLI.

- The AI tool starts `cf mcp` on your computer. It sends JSON-RPC 2.0 messages on the standard
  input. `cf mcp` writes the answers on the standard output, one message on each line, and its
  log on the standard error.
- `cf mcp` uses the panel address and the token in `CF_PANEL` and `CF_TOKEN`. If these
  variables are not set, it uses the saved sign-in of `cf login` or `cf use`.
- `cf mcp` offers only the tools of the scopes of the token. It reads the role and the scopes
  from `GET /v1/me` when the AI tool asks for the tools for the first time.
- Without `--allow-writes`, `cf mcp` offers only the tools that read data.
- The panel does the same checks for each request as for the web panel and the CLI: the scope
  of the token, the role of the user and the input rules.

This release has only the local server on the standard input and output. A remote MCP endpoint
on the panel, with OAuth 2.1, is not part of this release. MCP resources and prompts are not
part of this release.

## The tools

A tool that the token cannot use is not in the list of tools. If the AI tool calls it, the
answer is an error that gives the reason.

The read tools:

| Tool | What it does | Scope |
| --- | --- | --- |
| `get_dns_zone` | Gets a DNS zone with its records. | `dns:read` |
| `get_job` | Gets the state of a job. | No scope. The panel shows only the jobs of the scopes of the token. |
| `get_server` | Gets a server. Only for an administrator. | `servers:read` |
| `get_website` | Gets a website. | `websites:read` |
| `get_website_usage` | Gets the resource use of a website for a time range. | `websites:read` |
| `get_wordpress` | Gets WordPress on a website, with its updates. | `websites:read` |
| `list_backups` | Lists the backups of a website. | `backups:read` |
| `list_databases` | Lists the databases and the database users of a website. | `databases:read` |
| `list_deploys` | Gets the Git repository and the releases of a website. | `websites:read` |
| `list_dns_zones` | Lists the DNS zones. | `dns:read` |
| `list_jobs` | Lists the jobs, the newest first. | No scope. The panel shows only the jobs of the scopes of the token. |
| `list_notifications` | Lists the emails that the panel sent. | `notifications:read` |
| `list_servers` | Lists the servers. Only for an administrator. | `servers:read` |
| `list_uptime_checks` | Lists the uptime checks. | `websites:read` |
| `list_usage_alerts` | Lists the usage alerts. | `websites:read` |
| `list_websites` | Lists the websites. | `websites:read` |
| `search_website_logs` | Searches the access log and the container output of a website. | `websites:read` |

The write tools. `cf mcp` offers them only with `--allow-writes`:

| Tool | What it does | Scope |
| --- | --- | --- |
| `create_dns_record` | Adds a record to a DNS zone. | `dns:write` |
| `delete_dns_record` | Removes a record from a DNS zone. | `dns:write` |
| `run_uptime_check` | Requests the address of an uptime check now. | `websites:write` |
| `set_website_power` | Starts, stops or restarts a website. | `websites:write` |
| `start_backup` | Makes a manual backup of a website. | `backups:write` |
| `start_deploy` | Deploys the Git branch of a website. | `websites:write` |
| `start_wordpress_updates` | Updates WordPress, plugins and themes, with a restore point. | `websites:write` |

A change gives one or more jobs. The answer has the jobs, and the AI tool can follow a job
with `get_job`.

No tool makes a website, removes a website or removes other data. The only tool that removes
data is `delete_dns_record`.

## Make a token with only read scopes

Make a token for the AI tool. Give it only the scopes that the AI tool needs, and a short
expiry date.

1. In the panel, open **Settings > API tokens**.
2. Select **New token**.
3. In **Name**, type a name, for example `AI assistant`.
4. In **Expires after (days)**, type a small number of days, for example 30.
5. In **Scopes**, select only read scopes, for example `websites:read`, `dns:read` and
   `backups:read`.
6. In **Your password**, type your password.
7. If your account has TOTP, type the code of your authenticator app in **6-digit code**.
8. Select **Create token**.
9. Copy the token. The panel shows it only one time.

You can also make the token with the CLI:

```sh
cf tokens create --name "AI assistant" --scope websites:read,dns:read,backups:read --days 30
```

To stop the access of the AI tool, revoke the token:

```sh
cf tokens revoke ID
```

## Set up Claude Desktop

1. Install `cf` on your computer. Make sure that the `PATH` has it.
2. Open the file `claude_desktop_config.json` of Claude Desktop. Use **Settings > Developer >
   Edit Config** in Claude Desktop.
3. Add the server `cloudfactory`:

   ```json
   {
     "mcpServers": {
       "cloudfactory": {
         "command": "cf",
         "args": ["mcp"],
         "env": {
           "CF_PANEL": "https://panel.example.com",
           "CF_TOKEN": "TOKEN"
         }
       }
     }
   }
   ```

4. Start Claude Desktop again.

To let the AI tool make changes, add `"--allow-writes"` after `"mcp"` in `args`.

## Set up Claude Code

Run this command:

```sh
claude mcp add cloudfactory -e CF_PANEL=https://panel.example.com -e CF_TOKEN=TOKEN -- cf mcp
```

To let the AI tool make changes, add `--allow-writes` after `cf mcp`.

## Other AI tools

Give the AI tool these values for a server with the transport `stdio`:

- The command: `cf`
- The arguments: `mcp`, and `--allow-writes` only when you need it
- The environment variables: `CF_PANEL` and `CF_TOKEN`

## Flags

- `--allow-writes`: Also offer the write tools. The token must also have the write scopes.
- `--tools NAME,NAME`: Offer only these tools. `cf mcp` stops with an error for a name that
  is not a tool. For example: `cf mcp --tools list_websites,get_website,search_website_logs`.

`cf mcp --help` shows the flags and the setup.

## Safety

- Use a token with only the scopes that the AI tool needs. Use read scopes when the AI tool
  only reads.
- Use `--allow-writes` only when you want the AI tool to make changes. Most AI tools ask you
  before each call of a tool. Read each call before you accept it.
- Do not use the session of `cf login` for an AI tool. A session has all the scopes of your
  team role. `cf mcp` writes a warning on the standard error when it uses a session.
- The model can act on the text that it reads. The logs, the files, the DNS records, the
  emails and the other content of a website can contain text from other persons. Such text
  can give instructions to the model (prompt injection). A read-only token limits what the
  model can do then.
- The answers go to the provider of the AI model. Do not give the AI tool access to data that
  must not go to that provider.
- `cf mcp` removes the webhook address and the webhook secret of the deploys from the answer
  of `list_deploys`. The API gives them to a token with `websites:write`. With these two
  values, a person can start a deploy without a token.
- The text of an answer has at most 100,000 bytes. For a larger answer, `cf mcp` keeps only
  the first items of the largest list, and a note gives the number of items. An answer with no
  list is cut. Use the filters and the page arguments of the tool to get a smaller answer.

## The protocol

- `cf mcp` supports the protocol versions `2025-11-25`, `2025-06-18`, `2025-03-26` and
  `2024-11-05`. It answers with the version that the client asks for. For a different version,
  it answers with `2025-11-25`.
- It has the methods `initialize`, `ping`, `tools/list` and `tools/call`. It gives no answer to
  a notification.
- A batch of messages is accepted only with the version `2025-03-26`.
- The result of a tool has the answer of the API as JSON text. With the version `2025-06-18`
  or newer, it also has the answer as `structuredContent` when the answer is a JSON object
  that is not cut.
- An error of the API, for example status 403 or 422, is a tool result with `isError`. The
  text has the message of the panel.
- A path argument must be an ID of letters, digits, `-` and `_`. Thus an argument cannot
  change the route of the request.
