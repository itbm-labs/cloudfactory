# Cloudfactory

Cloudfactory is an open source control panel for web hosting. Each website runs in its own
rootless Podman container in a gVisor sandbox. The panel sends typed jobs to an agent on each
server. All updates are signed, and each update has a health check and an automatic rollback.

This repository holds release 0.1 (Foundation). Refer to [docs/status.md](docs/status.md) for the
items that are complete and the items that are not complete.

![The Websites page of the panel. It shows each website with its runtime, status, certificate, and CPU and memory use.](docs/screenshots/readme/websites.png)

## Screenshots

These screenshots show the web panel of release 0.1 on the panel API in demonstration mode, with sample data. Click a
screenshot to see it at full size.

<table>
  <tr>
    <td width="50%" valign="top">
      <a href="docs/screenshots/readme/website-overview.png"><img src="docs/screenshots/readme/website-overview.png" alt="The overview page of a website" width="100%"></a>
      <p>Each website has a page with its runtime, resource limits, domains, SFTP access and backups.</p>
    </td>
    <td width="50%" valign="top">
      <a href="docs/screenshots/readme/new-website.png"><img src="docs/screenshots/readme/new-website.png" alt="The New website form" width="100%"></a>
      <p>To make a website, select the domain, the application, the runtime and the plan.</p>
    </td>
  </tr>
  <tr>
    <td width="50%" valign="top">
      <a href="docs/screenshots/readme/updates.png"><img src="docs/screenshots/readme/updates.png" alt="The Images and updates page with the runtime images and the servers" width="100%"></a>
      <p>Each runtime is a signed container image. A rollout updates the websites in stages and rolls back a website if its health check fails.</p>
    </td>
    <td width="50%" valign="top">
      <a href="docs/screenshots/readme/server.png"><img src="docs/screenshots/readme/server.png" alt="The page of a server" width="100%"></a>
      <p>Each server has a page with its operating system updates, update policy, resource use and container tools.</p>
    </td>
  </tr>
</table>

Refer to [docs/screenshots](docs/screenshots/README.md) for screenshots of all pages.

## Components

| Directory              | Component                                                                 |
| ---------------------- | ------------------------------------------------------------------------- |
| [`web/`](web)          | The web panel. React 19, TypeScript and Vite.                             |
| [`api/`](api)          | The panel API. Laravel 13 and PHP 8.4 or later.                           |
| [`openapi/`](openapi)  | The OpenAPI 3.1 document of the panel API.                                |
| [`agent/`](agent)      | The agent `cf-agent`. Go. A worker with few rights and a root helper on each server. |
| [`schema/`](schema)    | The input rules that the panel API and the agent share, their examples, and the test cases of the pack contract. |
| [`cli/`](cli)          | The command line tool `cf`. Go. It uses only the public API.              |
| [`install/`](install)  | The installation script and its tests.                                    |
| [`plugins/`](plugins)  | An example plugin, the DNS provider plugins (Cloudflare, Route 53, PowerDNS, Hetzner and DigitalOcean), the servers plugins ([DigitalOcean](plugins/server-digitalocean/README.md), [Hetzner Cloud](plugins/server-hetzner/README.md) and [Vultr](plugins/server-vultr/README.md)) and an example pack. Refer to [docs/plugins.md](docs/plugins.md) and [docs/packs.md](docs/packs.md). |
| [`images/`](images)    | The Containerfiles of the runtime, edge, panel, database, DNS and Adminer images. |
| [`.github/workflows/`](.github/workflows) | CI, image scans, releases and the daily image rebuild. |
| [`docs/`](docs)        | The documentation.                                                        |

## Install

Use a new server with Debian 13 or Ubuntu 26.04. Run this command as root:

```sh
curl -fsSL https://github.com/itbm-labs/cloudfactory/releases/latest/download/install.sh | sh -s -- --domain panel.example.com
```

GitHub has the address `releases/latest` only for a release that is not a pre-release. If the
command gives `error: 404`, each release is a pre-release. Then put the version of the release in
the address, for example
`https://github.com/itbm-labs/cloudfactory/releases/download/v0.1.9/install.sh`.

The script does all checks before it changes the system. The panel gets a TLS certificate from
its own certificate authority, so any domain works, also `panel.localhost`. Add the root
certificate to your browser, or change to Let's Encrypt in **Settings > Panel certificate** when
the domain is public.

To add a second server, copy the join command in the panel (**Servers > Add server**). The
command uses the installation script of the release of the panel. It looks like this:

```sh
curl -fsSL https://github.com/itbm-labs/cloudfactory/releases/download/v0.1.9/install.sh | sh -s -- --join TOKEN --panel https://panel.example.com --panel-ca-sha256 FINGERPRINT
```

The new server must be able to connect to the panel. Thus a panel on `panel.localhost` cannot
have a second server.

Refer to [docs/installation.md](docs/installation.md) for all options and for the steps to verify
the script before you run it.

## Documentation

- [Architecture](docs/architecture.md)
- [Theme and language of the web panel](docs/interface.md)
- [Translations of the web panel](docs/translations.md)
- [Security model](docs/security.md)
- [AI tools: the MCP server `cf mcp`](docs/mcp.md)
- [Packs: runtimes from publishers](docs/packs.md)
- [Apps: install an app from an app pack](docs/apps.md)
- [PHP settings of a website](docs/php.md)
- [Clone a website to a new domain](docs/clones.md)
- [Installation](docs/installation.md)
- [Databases and PostgreSQL extensions](docs/databases.md)
- [Server groups and the placement of new websites](docs/server-groups.md)
- [Private networks: a guide for customers](docs/private-networks.md)
- [Projects: environments and shared variables](docs/projects.md)
- [Secret managers: variables from Vault, Infisical and Doppler](docs/secret-managers.md)
- [Stacks: multi-service apps in one step](docs/stacks.md)
- [Container images of the customers](docs/container-images.md)
- [Vulnerability scans of images](docs/image-scans.md)
- [The GitHub App: deploys from GitHub and feedback on pull requests](docs/github-app.md)
- [Import an account from a different panel](docs/imports.md)
- [Email notifications](docs/email-notifications.md)
- [Account export](docs/account-export.md)
- [Plans: counts, limits and features](docs/plans.md)
- [Resellers and sub-resellers](docs/resellers.md)
- [Certificates: uploads and wildcard certificates](docs/certificates.md)
- [DNS zones and their records](docs/dns.md)
- [Development](docs/development.md)
- [Releases and signing keys](docs/releasing.md)
- [Decisions about the open questions](docs/decisions.md)
- [Status of release 0.1](docs/status.md)

## Licence

The panel, the agent, the CLI and the image build files use the
[GNU Affero General Public License 3.0](LICENSE).
