import { UsagePanel } from "../components/UsageCharts";
import { useState } from "react";
import { Link, useNavigate, useParams, useSearchParams } from "react-router-dom";
import { useAction, useLoad, useStore } from "../api/hooks";
import { failedServices } from "../api/selectors";
import { listServerGroups } from "../api/serverGroups";
import { useProviderServer } from "../api/serverProviders";
import { checkConnection, installUpdates, loopbackName, newJoinToken, rebootServer, refresh, removeServer, setServer, setServerMail, updateAgent } from "../api/store";
import type { HostUpdatePolicy, Server, ServerRole } from "../api/types";
import { PLATFORM_PLACEHOLDER, Topbar } from "../components/Layout";
import { CopyField } from "./website/AccessTab";
import { MailClustersCard } from "./MailClusters";
import { ServerMailLog } from "./MailLogs";
import { MailSettingsPanel } from "./MailSettings";
import { CreateServerDialog, ProviderServerCard, ProviderServersCard, RemoveAtProviderButton } from "./ProviderServers";
import { Card, ConfirmButton, Empty, Field, FormError, JobRow, Meter, Modal, PageHeader, Status, TableWrap, Toggle } from "../components/ui";
import { relativeTime } from "../lib/format";
import { HOST_POLICY_LABEL, jobActive, roleList, SERVER_ROLE, SERVER_STATE } from "../lib/labels";
import { PluginActionsCard } from "../components/PluginActions";
import { LogSearch } from "../features/LogSearch";
import { ServerRecoveryCard } from "../features/ServerRecovery";
import { StorageServerCard } from "../features/StorageServerCard";

/** The command that shows why a service does not run. The edge proxy and the panel are services of their own users. */
function serviceCommand(name: string): string {
  return name === "cf-edge.service" ? "journalctl _SYSTEMD_USER_UNIT=cf-edge.service -n 50" : `systemctl status ${name}`;
}

function serverStatus(s: Server) {
  const st = SERVER_STATE[s.state];
  return <Status tone={st.tone}>{s.stateDetail && s.state !== "healthy" ? s.stateDetail : st.label}</Status>;
}

export function ServersTable() {
  const state = useStore();
  const groups = useLoad(listServerGroups, []);
  const groupName = (id?: string) => groups.data?.find((g) => g.id === id)?.name;
  return (
    <TableWrap>
      <table>
        <thead><tr><th scope="col">Server</th><th scope="col">Location</th><th scope="col">Roles</th><th scope="col">Agent</th><th scope="col">CPU</th><th scope="col">OS updates</th><th scope="col">Status</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
          {state.servers.map((s) => (
            <tr key={s.id}>
              <td><Link className="cell-title mono" to={`/servers/${s.id}`}>{s.name}</Link>{!s.acceptsWebsites && <span className="cell-sub">No new websites</span>}</td>
              <td>{s.location || "–"}{groupName(s.serverGroupId) && <span className="cell-sub">Group {groupName(s.serverGroupId)}</span>}</td>
              <td>{roleList(s.roles)}</td>
              <td><code>{s.agentVersion}</code></td>
              <td>{s.cpuPercent}%</td>
              <td className="nowrap">{s.pendingUpdates.length > 0 ? <Link to={`/servers/${s.id}`}>{s.pendingUpdates.length} pending</Link> : "None"}</td>
              <td>{serverStatus(s)}</td>
              {/* The name is also a link, but a button shows more clearly that the server has its own page. */}
              <td style={{ textAlign: "right" }}><Link className="btn btn-sm" to={`/servers/${s.id}`}>Manage<span className="visually-hidden"> {s.name}</span></Link></td>
            </tr>
          ))}
        </tbody>
      </table>
    </TableWrap>
  );
}

/** R-14: the signed installation script from GitHub Releases, as in the README. */
const INSTALL_URL = "https://github.com/itbm-labs/cloudfactory/releases/latest/download/install.sh";

/**
 * The command that adds a new server to the real panel. The panel gives the installation script
 * of its own release. The new server trusts the panel CA by the fingerprint of its root certificate.
 */
export function joinCommand(p: { installUrl?: string; token: string; panelHost: string; caSha256?: string; name: string; roles: string[] }): string {
  // Adversarial review, finding W2-14: the administrator puts this line in a root shell. Each
  // value has quotation marks, and a name has only the characters of a host name.
  const name = p.name.replace(/[^a-z0-9.-]/g, "");
  return `curl -fsSL ${quote(p.installUrl ?? INSTALL_URL)} | sh -s -- --join ${quote(p.token)} --panel ${quote(`https://${p.panelHost}`)}${p.caSha256 ? ` --panel-ca-sha256 ${quote(p.caSha256)}` : ""}${name ? ` --name ${quote(name)}` : ""} --roles ${quote(p.roles.join(",") || "web")}`;
}

/** A value for a shell. A value with only safe characters stays as it is. */
function quote(value: string): string {
  return /^[A-Za-z0-9_.,:/@=+-]+$/.test(value) ? value : `'${value.replace(/'/g, `'\\''`)}'`;
}

const ROLES: ServerRole[] = ["web", "database", "email", "dns", "backup", "storage"];

function AddServerDialog({ onClose }: { onClose: () => void }) {
  const navigate = useNavigate();
  const [name, setName] = useState("");
  const [roles, setRoles] = useState<ServerRole[]>(["web"]);
  // The token gives the new server its group and its location. A change makes a new token.
  const groups = useLoad(listServerGroups, []);
  const [groupId, setGroupId] = useState("");
  const [location, setLocation] = useState("");
  const [tokenFor, setTokenFor] = useState({ groupId: "", location: "" });
  // Each dialog gets a new token, because the panel shows a token only once. useLoad keeps only
  // the answer to the last request, so the command has the token of the group and the location
  // that the dialog shows.
  const token = useLoad(() => newJoinToken({ serverGroupId: tokenFor.groupId || null, location: tokenFor.location }), [tokenFor]);
  const ready = token.data && !token.loading && !token.error ? token.data : null;
  const renew = (next: { groupId: string; location: string }) => {
    if (next.groupId !== tokenFor.groupId || next.location !== tokenFor.location) setTokenFor(next);
  };
  const name_ = name.trim().toLowerCase();
  const cmd = ready ? joinCommand({ installUrl: ready.installUrl, token: ready.token, panelHost: window.location.host, caSha256: ready.caSha256, name: name_, roles }) : "";
  // A different server cannot connect to a name such as panel.localhost.
  const local = loopbackName(window.location.hostname);
  return (
    <Modal
      title="Add server"
      wide
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="srv" className="btn btn-primary">Wait for the server</button></>}
    >
      {/* The server joins when the installation script runs on it. The panel then shows it. */}
      <form id="srv" noValidate onSubmit={(e) => {
        e.preventDefault();
        void refresh();
        onClose();
        navigate("/servers");
      }}>
        <p>1. Get a new server with Debian 13 or Ubuntu 26.04 LTS, on x86-64 or ARM64.</p>
        <p>2. Give the server a name and roles, and optionally a location and a server group. The command below changes to match.</p>
        <p>3. Sign in to the server as root and run this command. The script checks the system first. It does not change the system until all checks pass.</p>
        {local && (
          <div className="alert alert-warning" role="status">
            <p><strong>A different server cannot connect to <code>{window.location.hostname}</code>.</strong> This name is only for the computer of the panel, so the command below fails on a new server. To add servers, install the panel with a domain or an address that the new server can reach.</p>
          </div>
        )}
        {/* The panel shows a token only once. Before the token comes, there is no command to copy. */}
        {!ready
          ? <p className="muted" role="status">{token.loading ? "The panel makes a token…" : "The panel could not make a token."}</p>
          : <CopyField value={cmd} label="Join command" />}
        {(tokenFor.groupId || tokenFor.location) && ready && (
          <p className="muted small">The new server gets {[
            tokenFor.groupId && `the server group ${groups.data?.find((g) => g.id === tokenFor.groupId)?.name ?? ""}`,
            tokenFor.location && `the location ${tokenFor.location}`,
          ].filter(Boolean).join(" and ")}.</p>
        )}
        <p className="muted small">The token is for one server and expires in 24 hours. <button type="button" className="btn-link" disabled={token.loading} onClick={token.reload}>Make a new token</button></p>
        <p className="muted small">The panel must also connect to the new server, on port 7443. If the new server is behind NAT, add <code>--address</code> with its public IP address to the command.</p>
        <FormError error={token.error} shown={["location", "serverGroupId"]} />
        <div className="form-row">
          <Field label="Name">{(p) => <input {...p} className="input mono" value={name} onChange={(e) => setName(e.target.value)} placeholder="web-03" autoCapitalize="none" />}</Field>
          <Field label="Location" hint="Optional. For example Frankfurt." error={token.error?.fields.location}>
            {(p) => <input {...p} className="input" value={location} maxLength={100} onChange={(e) => setLocation(e.target.value)} onBlur={() => renew({ groupId, location: location.trim() })} />}
          </Field>
          <Field label="Server group" hint="Optional. Refer to Server groups." error={token.error?.fields.serverGroupId}>
            {(p) => (
              <select {...p} className="select" value={groupId} onChange={(e) => { setGroupId(e.target.value); renew({ groupId: e.target.value, location: location.trim() }); }}>
                <option value="">No group</option>
                {(groups.data ?? []).map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}
              </select>
            )}
          </Field>
        </div>
        <fieldset className="checkbox-list">
          <legend>Roles</legend>
          {ROLES.map((r) => (
            <label key={r} className="check">
              <input type="checkbox" checked={roles.includes(r)} onChange={(e) => setRoles(e.target.checked ? [...roles, r] : roles.filter((x) => x !== r))} />
              {SERVER_ROLE[r].charAt(0).toUpperCase() + SERVER_ROLE[r].slice(1)}
            </label>
          ))}
        </fieldset>
      </form>
    </Modal>
  );
}

export function ServersPage() {
  const { id } = useParams();
  const [params, setParams] = useSearchParams();
  const state = useStore();
  // A new server at a provider loads the card of the new servers again.
  const [created, setCreated] = useState(0);
  if (id) return <ServerDetail key={id} id={id} />;
  const updates = state.servers.reduce((n, s) => n + s.pendingUpdates.length, 0);
  const reboots = state.servers.filter((s) => s.rebootRequired).length;
  return (
    <>
      <Topbar placeholder={PLATFORM_PLACEHOLDER} />
      <main id="main" className="content content-wide">
        <PageHeader
          title="Servers"
          description="One panel controls all servers. Each server has one or more roles. Only the operating system, systemd, Podman, gVisor and the agent operate directly on the host."
          actions={<><button type="button" className="btn" onClick={() => setParams({ create: "1" })}>Create at a provider</button><button type="button" className="btn btn-primary" onClick={() => setParams({ add: "1" })}>Add server</button></>}
        />
        <div className="stats">
          <section className="card stat"><h2 className="stat-label">Servers</h2><p className="stat-value">{state.servers.length}</p></section>
          <section className="card stat"><h2 className="stat-label">Healthy</h2><p className="stat-value">{state.servers.filter((s) => s.state === "healthy").length}</p></section>
          <section className="card stat"><h2 className="stat-label">Pending OS updates</h2><p className="stat-value">{updates}</p></section>
          <section className="card stat"><h2 className="stat-label">Need a reboot</h2><p className="stat-value">{reboots}</p></section>
        </div>
        <ProviderServersCard key={created} />
        <Card title="All servers"><ServersTable /></Card>
        <MailClustersCard />
      </main>
      {params.get("add") && <AddServerDialog onClose={() => setParams({})} />}
      {params.get("create") && <CreateServerDialog onClose={() => setParams({})} onCreated={() => { setCreated((n) => n + 1); setParams({}); }} />}
    </>
  );
}

/**
 * The server group of the server, and the switch "Accept new websites" (docs/server-groups.md).
 * A server that does not accept new websites keeps its websites.
 */
function NewWebsitesCard({ server }: { server: Server }) {
  const groups = useLoad(listServerGroups, []);
  const save = useAction(setServer);
  return (
    <Card title="New websites" actions={<Link to="/server-groups">Server groups</Link>}>
      <div className="card-body">
        <FormError error={groups.error ?? save.error} />
        <Field label="Server group" hint="A plan with a server group puts its new websites only on the servers of that group.">
          {(p) => (
            <select {...p} className="select" value={server.serverGroupId ?? ""} disabled={save.busy || !groups.data} onChange={(e) => void save.run(server.id, { serverGroupId: e.target.value || null })}>
              <option value="">No group</option>
              {(groups.data ?? []).map((g) => <option key={g.id} value={g.id}>{g.name}{g.reserved ? " (reserved)" : ""}</option>)}
            </select>
          )}
        </Field>
        <div style={{ marginTop: 14 }}>
          <Toggle checked={server.acceptsWebsites} label="Accept new websites" disabled={save.busy} onChange={(value) => void save.run(server.id, { acceptsWebsites: value })}>
            <span>
              <strong>Accept new websites</strong>
              <span className="cell-sub">
                {server.acceptsWebsites
                  ? "The panel can put new websites, database servers and mail domains on this server."
                  : "The panel puts no new website, database server or mail domain on this server. The current websites stay. An administrator can still select this server for a new website."}
              </span>
            </span>
          </Toggle>
        </div>
      </div>
    </Card>
  );
}

/**
 * The DNS server of the server. A server answers DNS queries when it has the role DNS and a
 * name server host name. The customers give the host name to the registrar of each domain.
 */
function DnsCard({ server }: { server: Server }) {
  const state = useStore();
  const save = useAction(setServer);
  const on = server.roles.includes("dns");
  const [name, setName] = useState(server.dnsName ?? "");
  const zones = state.dnsZones.length;
  const others = state.servers.filter((s) => s.id !== server.id && s.roles.includes("dns") && s.dnsName).length;
  return (
    <Card title="DNS server" id="dns">
      <div className="card-body">
        <FormError error={save.error} shown={["dnsName", "roles"]} />
        {!server.dns && <p className="muted" style={{ marginBottom: 12 }}>The agent of this server cannot operate a DNS server. Update the agent first.</p>}
        <form className="inline-form" noValidate onSubmit={(e) => {
          e.preventDefault();
          const dnsName = name.trim().toLowerCase().replace(/\.$/, "");
          void save.run(server.id, { roles: on || !dnsName ? server.roles : [...server.roles, "dns"], dnsName: dnsName || null });
        }}>
          <Field label="Name server host name" hint={<>For example <code>ns1.example.net</code>. The host name must have an A record{server.addresses.length > 1 ? " and an AAAA record" : ""} for this server at the DNS provider of its own domain.</>} error={save.error?.fields.dnsName}>
            {(p) => <input {...p} className="input mono" value={name} onChange={(e) => setName(e.target.value)} placeholder="ns1.example.net" autoCapitalize="none" spellCheck={false} disabled={!server.dns} />}
          </Field>
          <div className="field"><span className="label" aria-hidden="true">&nbsp;</span><button type="submit" className="btn" disabled={!server.dns || save.busy || !name.trim()}>{on ? "Save" : "Turn on DNS"}</button></div>
        </form>
        <table className="kv" style={{ marginTop: 14 }}>
          <tbody>
            <tr>
              <th scope="row">State</th>
              <td>
                {on && server.dnsName
                  ? <Status tone="success">Answers DNS queries</Status>
                  : on ? <Status tone="warning">Needs a name server host name</Status> : <Status tone="neutral">Off</Status>}
                {on && server.dnsName && <span className="cell-sub">{zones} {zones === 1 ? "zone" : "zones"} on port 53, UDP and TCP.{others === 0 && " Most registrars want two name servers: give the role DNS to a second server."}</span>}
              </td>
            </tr>
            <tr><th scope="row">Addresses</th><td>{server.addresses.length ? server.addresses.map((a) => <code key={a} style={{ display: "block" }}>{a}</code>) : <span className="muted">The agent reported no public address.</span>}</td></tr>
          </tbody>
        </table>
        {on && (
          <p style={{ marginTop: 14 }}>
            <ConfirmButton
              className="btn btn-danger"
              disabled={save.busy || server.roles.length < 2}
              title={`Turn off DNS on ${server.name}?`}
              confirm="Turn off DNS"
              message={<p>The panel removes all zones from this server, and removes its host name from the name servers of each zone. First remove <code>{server.dnsName ?? "the host name"}</code> from the name servers at the registrar of each domain. If the registrar still has it, a part of the DNS queries for the domains fails.</p>}
              onConfirm={() => void save.run(server.id, { roles: server.roles.filter((r) => r !== "dns") })}
            >
              Turn off DNS
            </ConfirmButton>
            {server.roles.length < 2 && <span className="muted small"> A server has one role or more. DNS is the only role of this server.</span>}
          </p>
        )}
      </div>
    </Card>
  );
}

/** The number of packages that the server page shows before the user asks for all. */
const PACKAGE_ROWS = 8;

const MAIL_SERVER_STATUS: Record<NonNullable<Server["mail"]>["status"], { label: string; tone: "info" | "success" | "danger" }> = {
  starting: { label: "Starting", tone: "info" },
  running: { label: "Running", tone: "success" },
  failed: { label: "Failed", tone: "danger" },
};

/**
 * Email on a server. An administrator turns it on with a host name. The server then has one
 * mail server for the mail domains of the customers.
 */
function MailCard({ server, busy }: { server: Server; busy: boolean }) {
  const mail = server.mail;
  const [hostname, setHostname] = useState(mail?.hostname ?? "");
  const save = useAction(setServerMail);
  const status = mail?.status ? MAIL_SERVER_STATUS[mail.status] : undefined;
  const cluster = useStore().mailClusters.find((c) => c.id === mail?.clusterId);
  if (cluster) {
    return (
      <Card title="Email" actions={status && <Status tone={status.tone}>{status.label}</Status>}>
        <div className="card-body">
          <p>This server is a member of the mail cluster <Link to={`/servers?cluster=${cluster.id}`}>{cluster.name}</Link>. Its mail server has the host name <code>{mail?.hostname}</code>, and has the same mail as the other members. The cluster controls the mail server of this server.</p>
        </div>
      </Card>
    );
  }
  return (
    <Card title="Email" actions={status && <Status tone={status.tone}>{status.label}</Status>}>
      <div className="card-body">
        {mail
          ? <p>The mail server of this server has the host name <code>{mail.hostname}</code> and {mail.domains} {mail.domains === 1 ? "mail domain" : "mail domains"}. It listens on the ports 25, 465, 587 and 993.</p>
          : <p>Email is off on this server. Turn it on to give the customers mailboxes on their own domains. The server then runs one mail server (Stalwart) in its own container, and opens the ports 25, 465, 587 and 993.</p>}
        {mail?.status === "failed" && <p className="text-danger" style={{ marginTop: 8 }}>The last job of the mail server failed. Look at the jobs of the server, correct the cause, and save the host name again.</p>}
        <FormError error={save.error} shown={["hostname"]} />
        <form className="inline-form" style={{ marginTop: 14 }} noValidate onSubmit={(e) => { e.preventDefault(); void save.run(server.id, hostname); }}>
          <Field label="Host name of the mail server" hint="Mail programs connect to this name, and the server gets a TLS certificate for it. The name needs an A or AAAA record with the address of this server. The reverse DNS of the address must give the same name." error={save.error?.fields.hostname}>
            {(p) => <input {...p} className="input" value={hostname} onChange={(e) => setHostname(e.target.value)} autoCapitalize="none" spellCheck={false} placeholder={`mail.${server.name}.example.net`} />}
          </Field>
          <div className="field"><span className="label" aria-hidden="true">&nbsp;</span><button type="submit" className="btn" disabled={busy || save.busy || !hostname.trim() || (hostname.trim().toLowerCase() === mail?.hostname && mail?.status === "running")}>{mail ? "Save" : "Turn on email"}</button></div>
        </form>
        {mail && mail.domains > 0 && <p className="muted small" style={{ marginTop: 10 }}>A new host name changes the MX and SPF records that each mail domain needs. The customers must change their DNS records.</p>}
        {mail && <MailSettingsPanel server={server} busy={busy || mail.status === "starting"} />}
      </div>
    </Card>
  );
}

function ServerDetail({ id }: { id: string }) {
  const state = useStore();
  const server = state.servers.find((s) => s.id === id);
  const install = useAction(installUpdates);
  const reboot = useAction(rebootServer);
  const settings = useAction(setServer);
  const agent = useAction(updateAgent);
  const connection = useAction(checkConnection);
  const remove = useAction(removeServer);
  const navigate = useNavigate();
  const [windowText, setWindowText] = useState(server?.maintenanceWindow ?? "");
  const [allPackages, setAllPackages] = useState(false);
  const provider = useProviderServer(id);
  if (!server) {
    return <><Topbar /><main id="main" className="content"><Empty title="This server does not exist"><p><Link to="/servers">Go to all servers</Link></p></Empty></main></>;
  }
  const jobs = state.jobs.filter((j) => j.serverId === server.id).slice(0, 5);
  const busy = jobs.some(jobActive);
  const sites = state.websites.filter((w) => w.serverId === server.id);
  // FR-1113: the container tools are held. The normal updates do not install them.
  const osUpdates = server.pendingUpdates.filter((p) => !p.containerTool);
  const toolUpdates = server.pendingUpdates.filter((p) => p.containerTool);
  // The security updates come first. A long list shows only its first rows until the user asks for all.
  const packages = [...osUpdates].sort((a, b) => Number(b.security) - Number(a.security));
  const securityCount = osUpdates.filter((p) => p.security).length;
  const otherCount = osUpdates.length - securityCount;
  const allPolicy = server.updatePolicy === "all";
  const failed = failedServices(server.services);
  // G04: a lost server does not come back. It gets no jobs.
  const lost = server.state === "lost";
  return (
    <>
      <Topbar placeholder={PLATFORM_PLACEHOLDER} />
      <main id="main" className="content content-wide">
        <ol className="breadcrumbs"><li><Link to="/servers">Servers</Link></li><li aria-current="page">{server.name}</li></ol>
        <div className="detail-header">
          <div>
            <div className="detail-title"><h1 className="mono">{server.name}</h1>{serverStatus(server)}</div>
            <p className="detail-meta">{[server.location, roleList(server.roles), server.os, server.arch].filter(Boolean).join(" · ")} · agent {server.agentVersion}</p>
          </div>
          {!lost && <div className="btn-group">
            {server.agentUpdateAvailable && <button type="button" className="btn" disabled={busy || agent.busy} onClick={() => void agent.run(server.id)}>Update agent</button>}
            <ConfirmButton className="btn" danger={false} title={`Reboot ${server.name}?`} confirm="Reboot now" message={<p>The websites on this server stop for less than 3 minutes. The panel reboots only one server of each role at a time. To reboot in the maintenance window ({server.maintenanceWindow}), wait for the planned reboot.</p>} onConfirm={() => void reboot.run(server.id)}>
              Reboot now
            </ConfirmButton>
          </div>}
        </div>
        <FormError error={reboot.error ?? install.error ?? settings.error ?? agent.error ?? connection.error ?? remove.error} />
        {server.connectionError && (
          <div className="alert alert-danger alert-stack mt" role="alert">
            <p><strong>The panel cannot connect to this server.</strong> The agent of the server sends its reports, but the panel cannot connect to the agent at <code>{server.agentAddress ?? server.name}</code>: {server.connectionError}. Each job for this server fails until the connection works.</p>
            <ul style={{ paddingLeft: 20 }}>
              <li>Make sure that the panel server can find this address in the DNS, and that port 7443 of the server is open for the panel. Then select <strong>Test the connection</strong>.</li>
              <li>If the address is wrong, remove the server from the panel. Then, on the server, delete <code>/etc/cloudfactory/agent.json</code> and run the join command again with <code>--address</code> and the IP address of the server.</li>
            </ul>
            <p><button type="button" className="btn" disabled={connection.busy} onClick={() => void connection.run(server.id)}>{connection.busy ? "Testing…" : "Test the connection"}</button></p>
          </div>
        )}
        {server.state === "degraded" && !server.connectionError && (
          <div className="alert alert-warning alert-stack mt" role="status">
            <p><strong>This server is degraded.</strong>{" "}
              {failed.length
                ? <>{failed.length === 1 ? "A necessary service does not run." : "Some necessary services do not run."} The websites on the server can be in operation, but a part of the server does not do its work.</>
                : "The last job of this server failed. Look at the jobs of the server."}
            </p>
            {failed.length > 0 && (
              <ul style={{ paddingLeft: 20 }}>
                {failed.map((s) => <li key={s.name}><code>{s.name}</code> is {s.state}.{s.detail ? ` ${s.detail}` : ` To see the cause, run on the server: ${serviceCommand(s.name)}`}</li>)}
              </ul>
            )}
          </div>
        )}
        {server.state === "offline" && (
          <div className="alert alert-danger mt" role="status">
            <p><strong>This server is offline.</strong> The agent sent no report in the last 5 minutes. Make sure that the server is on and that <code>cf-agent</code> runs: <code>systemctl status cf-agent</code>.</p>
          </div>
        )}
        {server.state === "lost" && (
          <div className="alert alert-info mt" role="status">
            <p><strong>This server is lost.</strong> Its parts are on different servers. Its agent cannot report again.</p>
          </div>
        )}
        {(server.state === "offline" || server.state === "lost") && !server.panel && <div className="mt"><ServerRecoveryCard server={server} /></div>}
        <div className="detail-grid mt">
          <div className="stack">
            <Card
              title="Operating system updates"
              actions={osUpdates.length > 0 && !lost && (
                <div className="btn-group">
                  {/* With the policy "all", one action installs all packages. With the other policies, the server installs only the security updates unless the administrator asks for all. */}
                  {!allPolicy && otherCount > 0 && <button type="button" className={securityCount > 0 ? "btn" : "btn btn-primary"} disabled={busy} onClick={() => void install.run(server.id, "all")}>Install all updates</button>}
                  {allPolicy && <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void install.run(server.id, "all")}>Install updates now</button>}
                  {!allPolicy && securityCount > 0 && <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void install.run(server.id, "security")}>Install security updates</button>}
                </div>
              )}
            >
              <div className="card-body">
                <table className="kv">
                  <tbody>
                    <tr><th scope="row">Pending</th><td>{osUpdates.length} ({securityCount} security){!allPolicy && otherCount > 0 && <span className="cell-sub">The update policy of this server installs only security updates. The other {otherCount === 1 ? "package stays" : `${otherCount} packages stay`} until you select Install all updates.</span>}</td></tr>
                    <tr><th scope="row">Last update</th><td>{server.lastUpdateAt ? relativeTime(server.lastUpdateAt) : "Never"}</td></tr>
                    <tr><th scope="row">Reboot</th><td>{server.rebootRequired ? <Status tone="warning">Needed. Planned in the maintenance window.</Status> : <Status tone="success">Not needed</Status>}</td></tr>
                    <tr><th scope="row">Kernel</th><td><code>{server.kernel}</code></td></tr>
                  </tbody>
                </table>
              </div>
              {osUpdates.length > 0 && (
                <TableWrap>
                  <table>
                    <thead><tr><th scope="col">Package</th><th scope="col">New version</th><th scope="col">Type</th></tr></thead>
                    <tbody>
                      {(allPackages ? packages : packages.slice(0, PACKAGE_ROWS)).map((p) => (
                        <tr key={p.name}>
                          <td><code>{p.name}</code></td>
                          <td><code>{p.to}</code>{p.from && <span className="cell-sub">from <code>{p.from}</code></span>}</td>
                          <td>{p.security ? <span className="badge badge-warning">Security</span> : "Other"}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </TableWrap>
              )}
              {packages.length > PACKAGE_ROWS && (
                <div className="card-body">
                  <button type="button" className="btn btn-sm" aria-expanded={allPackages} onClick={() => setAllPackages(!allPackages)}>
                    {allPackages ? "Show fewer packages" : `Show all ${packages.length} packages`}
                  </button>
                </div>
              )}
            </Card>
            <MailCard server={server} busy={busy} />
            <StorageServerCard key={server.id} server={server} busy={busy} />
            <Card title="Update policy">
              <div className="card-body">
                <Field label="Host updates" hint="Security updates install each day, in less than 24 hours after their release.">
                  {(p) => (
                    <select {...p} className="select" value={server.updatePolicy} onChange={(e) => void settings.run(server.id, { updatePolicy: e.target.value as HostUpdatePolicy })}>
                      {Object.entries(HOST_POLICY_LABEL).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </select>
                  )}
                </Field>
                <form className="inline-form" style={{ marginTop: 14 }} onSubmit={(e) => { e.preventDefault(); void settings.run(server.id, { maintenanceWindow: windowText }); }}>
                  <Field label="Maintenance window" hint="The agent reboots and restarts services only in this window.">
                    {(p) => <input {...p} className="input" value={windowText} onChange={(e) => setWindowText(e.target.value)} />}
                  </Field>
                  <div className="field"><span className="label" aria-hidden="true">&nbsp;</span><button type="submit" className="btn">Save</button></div>
                </form>
              </div>
            </Card>
            <NewWebsitesCard server={server} />
            <DnsCard server={server} />
            <PluginActionsCard target="server" targetId={server.id} targetName={server.name} />
            {provider && <ProviderServerCard provider={provider} />}
            {!server.panel && (
              <Card title="Remove this server">
                <div className="card-body">
                  <p className="muted">
                    {sites.length > 0
                      ? `This server has ${sites.length} ${sites.length === 1 ? "website" : "websites"}. Delete the websites before you remove the server.`
                      : provider
                        ? `The panel removes the server and its jobs from its lists. It can also delete the server at ${provider.providerName ?? "the provider"}.`
                        : "The panel removes the server and its jobs from its lists. It does not change the server itself."}
                  </p>
                  <p style={{ marginTop: 12 }}>
                    {provider ? <RemoveAtProviderButton server={server} provider={provider} disabled={sites.length > 0 || busy} /> : (
                      <ConfirmButton
                        className="btn btn-danger"
                        disabled={sites.length > 0 || busy || remove.busy}
                        title={`Remove ${server.name}?`}
                        confirm="Remove server"
                        message={<p>The panel removes <code>{server.name}</code> and its jobs. The agent on the server continues to run, but the panel does not accept its reports. To add the server again, delete <code>/etc/cloudfactory/agent.json</code> on the server and run a new join command.</p>}
                        onConfirm={async () => {
                          const r = await remove.run(server.id);
                          if (r.ok) navigate("/servers");
                        }}
                      >
                        Remove server
                      </ConfirmButton>
                    )}
                  </p>
                </div>
              </Card>
            )}
          </div>
          <div className="stack">
            <Card title="Jobs">
              <div className="card-body">{jobs.length ? <ul className="job-list">{jobs.map((j) => <JobRow key={j.id} job={j} />)}</ul> : <p className="muted">No jobs yet.</p>}</div>
            </Card>
            <Card title="Use" actions={<a href="#usage-graphs">See graphs</a>}>
              <div className="card-body">
                {([["CPU", server.cpuPercent], ["Memory", server.memoryPercent], ["Disk", server.diskPercent]] as const).map(([l, v]) => (
                  <div className="resource" key={l}><div className="row"><span>{l}</span><span>{v}%</span></div><Meter value={v / 100} label={`${l} ${v}%`} tone={v >= 90 ? "danger" : v >= 75 ? "warning" : undefined} /></div>
                ))}
                <p className="muted small" style={{ marginTop: 14 }}>{sites.length} {sites.length === 1 ? "website" : "websites"} on this server.</p>
              </div>
            </Card>
            <Card title="Container tools" actions={toolUpdates.length > 0 && (
              <ConfirmButton className="btn" danger={false} title={`Update the container tools of ${server.name}?`} confirm="Update container tools" message={<p>The agent installs {toolUpdates.map((p) => p.name).join(", ")} and holds them again. It restarts the website containers one at a time. Do this in the maintenance window.</p>} onConfirm={() => void install.run(server.id, "tools")}>
                Update container tools
              </ConfirmButton>
            )}>
              <div className="card-body">
                <table className="kv">
                  <tbody>
                    <tr><th scope="row">Podman</th><td><code>{server.podmanVersion}</code> <span className="muted small">held with apt-mark</span></td></tr>
                    <tr><th scope="row">gVisor</th><td><code>{server.gvisorVersion}</code> <span className="muted small">SHA-512 checked. The agent installs a new version when it updates.</span></td></tr>
                    {toolUpdates.map((p) => <tr key={p.name}><th scope="row">{p.name}</th><td><code>{p.from}</code> → <code>{p.to}</code> <span className="badge badge-info">Update ready</span></td></tr>)}
                    <tr>
                      <th scope="row">Platform</th>
                      <td>
                        <label className="visually-hidden" htmlFor="platform">gVisor platform</label>
                        <select id="platform" className="select" value={server.gvisorPlatform} onChange={(e) => void settings.run(server.id, { gvisorPlatform: e.target.value as "systrap" | "kvm" })}>
                          <option value="systrap">systrap (default)</option>
                          <option value="kvm" disabled={!server.bareMetal}>KVM (bare metal only)</option>
                        </select>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </Card>
            <Card title="Services">
              <div className="card-body">
                <ul className="list">
                  {server.services.map((s) => (
                    <li key={s.name}>
                      <span>{s.name}{s.optional && <span className="muted small"> (optional)</span>}{s.state !== "running" && s.detail && <span className="cell-sub">{s.detail}</span>}</span>
                      {s.state === "running" ? <Status tone="success">Running</Status> : s.optional ? <Status tone="neutral">Off</Status> : <Status tone="danger">{s.state === "stopped" ? "Stopped" : "Failed"}</Status>}
                    </li>
                  ))}
                </ul>
                <p className="muted small" style={{ marginTop: 14 }}>
                  {server.sftpPort === 22
                    ? "Website SFTP uses the SSH service of this server on port 22. Update the agent to move SFTP to its own container."
                    : <>Website SFTP: port <code>{server.sftpPort}</code>, in its own gVisor container. Port 22 is only for the administrators.</>}
                </p>
              </div>
            </Card>
          </div>
        </div>
        <div style={{ marginTop: 20 }}>
          <span id="usage-graphs" />
          <UsagePanel key={server.id} subject="server" id={server.id} />
        </div>
        <ServerAccessLog key={`log-${server.id}`} server={server} />
        {server.mail && <ServerMailLog key={`mail-log-${server.id}`} server={server} />}
      </main>
    </>
  );
}

/**
 * The access log of the edge proxy for the requests that are not for a website: the panel, the
 * webmail and the host names with no website. It loads only when the administrator opens it.
 */
function ServerAccessLog({ server }: { server: Server }) {
  const [open, setOpen] = useState(false);
  return (
    <Card
      title="Access log"
      className="server-access-log"
      actions={<button type="button" className="btn btn-sm" aria-expanded={open} aria-controls="server-access-log" onClick={() => setOpen(!open)}>{open ? "Hide the access log" : "Show the access log"}</button>}
    >
      <div className="card-body" id="server-access-log">
        {open ? <LogSearch target={{ serverId: server.id }} name={`${server.name}-access`} /> : (
          <p className="muted">The requests to this server that are not for a website: the panel, the webmail and the host names that have no website. The logs of a website are on the Logs tab of the website.</p>
        )}
      </div>
    </Card>
  );
}
