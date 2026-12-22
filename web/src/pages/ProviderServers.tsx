import { useEffect, useRef, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { useAction, useLoad } from "../api/hooks";
import { listServerGroups } from "../api/serverGroups";
import {
  createProviderServer,
  listProviderServers,
  listServerProviderAccounts,
  OPERATING_SYSTEMS,
  priceIn,
  priceText,
  readCatalogue,
  removeProviderServer,
  removeServerAtProvider,
  serverTypeText,
  sizesText,
  waiting,
  type ProviderServer,
} from "../api/serverProviders";
import { loopbackName, refresh, removeServer } from "../api/store";
import type { Server, ServerRole } from "../api/types";
import { LoadError } from "../components/NotLoaded";
import { Card, Empty, Field, FormError, Modal, Status, TableWrap } from "../components/ui";
import { relativeTime } from "../lib/format";
import { roleList, SERVER_ROLE } from "../lib/labels";

/**
 * New servers at cloud providers (docs/plugins.md#server-providers). The panel makes a join
 * token for one server, and asks the plugin of the provider to create the server with cloud-init.
 * The server installs Cloudfactory and joins the panel with the token.
 */

/** The card asks for the state of the waiting servers this often. */
const RELOAD_MS = 10_000;
/** The panel does not remove a server with no ID at the provider in its first minutes (ProviderServers::NOT_FOUND_GRACE_MINUTES). */
const GRACE_MS = 5 * 60_000;
/** The roles in the order of the API, with the same labels as the dialog Add server. */
const ROLES = Object.keys(SERVER_ROLE) as ServerRole[];

const roleLabel = (r: ServerRole) => SERVER_ROLE[r].charAt(0).toUpperCase() + SERVER_ROLE[r].slice(1);

/** True while the panel waits for the first answer of the provider, so it cannot remove the server yet. */
function waitsForProvider(p: ProviderServer, now = Date.now()): boolean {
  return p.state === "creating" && !p.providerId && p.createdAt !== null && now - Date.parse(p.createdAt) < GRACE_MS;
}

/** The message of a field, also for the fields of a list: "sshKeys" also gives the message of "sshKeys.1". */
function fieldError(fields: Record<string, string> | undefined, name: string): string | undefined {
  if (!fields) return undefined;
  return fields[name] ?? Object.entries(fields).find(([k]) => k.startsWith(`${name}.`))?.[1];
}

/** Creates a server at a provider, from the choices of the catalogue of the account. */
export function CreateServerDialog({ onClose, onCreated }: { onClose: () => void; onCreated: (server: ProviderServer) => void }) {
  const accounts = useLoad(listServerProviderAccounts, []);
  const groups = useLoad(listServerGroups, []);
  const usable = (accounts.data?.data ?? []).filter((a) => a.available);
  const [accountChoice, setAccountChoice] = useState("");
  const account = usable.find((a) => a.id === accountChoice) ?? usable[0];
  const accountId = account?.id ?? "";
  // Each "Try again" asks the plugin again, also after a second error.
  const [attempt, setAttempt] = useState(0);
  const catalogue = useLoad(() => (accountId ? readCatalogue(accountId, attempt > 0) : Promise.resolve(null)), [accountId, attempt]);
  // The catalogue of a different account stays in useLoad while the new one loads.
  const cat = catalogue.loading ? null : catalogue.data ?? null;
  const p = account?.providerName ?? "the provider";

  const [choice, setChoice] = useState({ location: "", serverType: "", image: "" });
  const [name, setName] = useState("");
  const [roles, setRoles] = useState<ServerRole[]>(["web"]);
  const [groupId, setGroupId] = useState("");
  const [sshKeys, setSshKeys] = useState<string[]>([]);
  // Each list shows only the valid choices: the types of the location, and the images of the type.
  const types = cat?.serverTypes ?? [];
  const locations = (cat?.locations ?? []).filter((l) => types.some((t) => t.locations.includes(l.id)));
  const location = locations.find((l) => l.id === choice.location) ?? locations[0];
  const typesHere = types.filter((t) => location && t.locations.includes(location.id));
  const type = typesHere.find((t) => t.id === choice.serverType) ?? typesHere[0];
  const images = (cat?.images ?? []).filter((i) => OPERATING_SYSTEMS.includes(i.os) && type && i.architectures.includes(type.architecture));
  const image = images.find((i) => i.id === choice.image) ?? images[0];
  const keys = cat?.sshKeys ?? [];
  const price = type && location ? priceIn(type, location.id, cat?.currency ?? null) : null;

  const create = useAction(createProviderServer);
  // A different server cannot connect to a name such as panel.localhost.
  const local = loopbackName(window.location.hostname);
  const errors = create.error?.fields;
  const shown = ["accountId", "name", "location", "serverType", "image", "roles", "serverGroupId", "sshKeys", ...Object.keys(errors ?? {}).filter((k) => /^(roles|sshKeys)\.\d+$/.test(k))];
  const ready = Boolean(account && location && type && image);

  return (
    <Modal
      title="Create a server at a provider"
      wide
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="provider-server" className="btn btn-primary" disabled={!ready || local || create.busy}>{create.busy ? "Creating…" : "Create server"}</button></>}
    >
      <form id="provider-server" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if (!account || !location || !type || !image) return;
        const r = await create.run({
          accountId: account.id,
          name: name.trim().toLowerCase(),
          location: location.id,
          serverType: type.id,
          image: image.id,
          roles: ROLES.filter((x) => roles.includes(x)),
          serverGroupId: groupId || null,
          sshKeys: keys.filter((k) => sshKeys.includes(k.id)).map((k) => k.id),
        });
        if (r.ok) onCreated(r.value);
      }}>
        <FormError error={accounts.error ?? create.error} shown={shown} />
        {local && (
          <div className="alert alert-warning" role="status">
            <p><strong>A different server cannot connect to <code>{window.location.hostname}</code>.</strong> This name is only for the computer of the panel, so a new server cannot join. To add servers, install the panel with a domain or an address that the new server can reach.</p>
          </div>
        )}
        {accounts.loading && !accounts.data && <p className="muted" role="status">Loading the server provider accounts…</p>}
        {accounts.data && !account && (
          <Empty title="No server provider account">
            {accounts.data.data.length > 0
              ? <p>The plugins of the server provider accounts are off. Turn a plugin on, on the <Link to="/plugins">Plugins</Link> page.</p>
              : <p>Add an account of a cloud provider on the <Link to="/server-providers">Server providers</Link> page first.</p>}
          </Empty>
        )}
        {account && (
          <>
            <div className="form-grid">
              <Field label="Account" error={errors?.accountId}>
                {(f) => (
                  <select {...f} className="select" value={account.id} onChange={(e) => { setAccountChoice(e.target.value); setAttempt(0); setChoice({ location: "", serverType: "", image: "" }); setSshKeys([]); }}>
                    {usable.map((a) => <option key={a.id} value={a.id}>{a.name} ({a.providerName})</option>)}
                  </select>
                )}
              </Field>
              {cat && (
                <Field label="Location" error={errors?.location}>
                  {(f) => (
                    <select {...f} className="select" value={location?.id ?? ""} onChange={(e) => setChoice({ ...choice, location: e.target.value })}>
                      {locations.map((l) => <option key={l.id} value={l.id}>{l.country ? `${l.name} (${l.country})` : l.name}</option>)}
                    </select>
                  )}
                </Field>
              )}
            </div>
            {catalogue.loading && <p className="muted" role="status" style={{ marginTop: 14 }}>The panel asks {p} for its locations, server types and images…</p>}
            {catalogue.error && !catalogue.loading && (
              <div style={{ marginTop: 14 }}>
                <FormError error={catalogue.error} />
                <p><button type="button" className="btn-link" onClick={() => setAttempt((n) => n + 1)}>Try again</button></p>
              </div>
            )}
            {cat && locations.length === 0 && <p className="muted" style={{ marginTop: 14 }}>{p} offers no server type with 1 GB of memory and 20 GB of disk or more for this account.</p>}
            {cat && location && (
              <>
                <Field label="Server type" hint={`The server types that ${p} offers in ${location.name}. A server needs 1 GB of memory and 20 GB of disk or more.`} error={errors?.serverType}>
                  {(f) => (
                    <select {...f} className="select" value={type?.id ?? ""} onChange={(e) => setChoice({ ...choice, serverType: e.target.value })}>
                      {typesHere.map((t) => <option key={t.id} value={t.id}>{serverTypeText(t, priceIn(t, location.id, cat.currency))}</option>)}
                    </select>
                  )}
                </Field>
                <div className="form-grid" style={{ marginTop: 14 }}>
                  <Field
                    label="Image"
                    hint={images.length > 0 ? "Cloudfactory operates on Debian 13 and Ubuntu 26.04 LTS." : `${p} has no Debian 13 or Ubuntu 26.04 LTS image for this server type. Select a different server type.`}
                    error={errors?.image}
                  >
                    {(f) => (
                      <select {...f} className="select" value={image?.id ?? ""} disabled={images.length === 0} onChange={(e) => setChoice({ ...choice, image: e.target.value })}>
                        {images.map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}
                      </select>
                    )}
                  </Field>
                  <Field label="Name" hint={`The name of the server in the panel and at ${p}. Use lower-case letters, digits and -.`} error={errors?.name}>
                    {(f) => <input {...f} className="input mono" value={name} maxLength={31} onChange={(e) => setName(e.target.value)} placeholder="web-04" autoCapitalize="none" spellCheck={false} />}
                  </Field>
                </div>
                <fieldset className="checkbox-list" style={{ marginTop: 14 }}>
                  <legend>Roles</legend>
                  {ROLES.map((r) => (
                    <label key={r} className="check">
                      <input type="checkbox" checked={roles.includes(r)} onChange={(e) => setRoles(e.target.checked ? [...roles, r] : roles.filter((x) => x !== r))} />
                      {roleLabel(r)}
                    </label>
                  ))}
                </fieldset>
                {fieldError(errors, "roles") && <p className="text-danger small" role="alert">{fieldError(errors, "roles")}</p>}
                <LoadError what="the server groups" error={groups.error} />
                <Field label="Server group" hint="Optional. Refer to Server groups." error={errors?.serverGroupId}>
                  {(f) => (
                    <select {...f} className="select" value={groupId} onChange={(e) => setGroupId(e.target.value)}>
                      <option value="">No group</option>
                      {(groups.data ?? []).map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}
                    </select>
                  )}
                </Field>
                {keys.length > 0 ? (
                  // One key on each line: a fingerprint is longer than a column of a phone.
                  <fieldset className="checkbox-list" style={{ gridTemplateColumns: "minmax(0, 1fr)" }} aria-describedby="provider-server-keys">
                    <legend>SSH keys</legend>
                    <p className="muted small" id="provider-server-keys" style={{ margin: "0 0 4px" }}>Optional. These keys can sign in as root. With no key, use the console of {p} to sign in.</p>
                    {keys.map((k) => (
                      <label key={k.id} className="check">
                        <input type="checkbox" checked={sshKeys.includes(k.id)} onChange={(e) => setSshKeys(e.target.checked ? [...sshKeys, k.id] : sshKeys.filter((x) => x !== k.id))} />
                        <span style={{ minWidth: 0 }}>{k.name}{k.fingerprint && <span className="cell-sub mono" style={{ overflowWrap: "anywhere" }}>{k.fingerprint}</span>}</span>
                      </label>
                    ))}
                  </fieldset>
                ) : (
                  <p className="muted small" style={{ marginTop: 14 }}>{p} has no SSH keys in this account. With no key, use the console of {p} to sign in.</p>
                )}
                {fieldError(errors, "sshKeys") && <p className="text-danger small" role="alert">{fieldError(errors, "sshKeys")}</p>}
                <p className="muted small" style={{ marginTop: 14 }}>The panel makes a join token for this server. The token works one time, for 60 minutes. The new server installs Cloudfactory with cloud-init and joins the panel. This usually takes less than 15 minutes.</p>
                <p className="muted small" style={{ marginTop: 8 }}>
                  {p} charges for the server from now, also when it does not join. The price{price ? ` (${priceText(price)})` : ""} is for the server type. {p} can charge more, for example for the IPv4 address.
                </p>
              </>
            )}
          </>
        )}
      </form>
    </Modal>
  );
}

/** The state of a waiting or failed server in the list. */
function StateCell({ server: s }: { server: ProviderServer }) {
  const p = s.providerName ?? "the provider";
  if (s.state === "failed") {
    return (
      <>
        <Status tone="danger">Did not join</Status>
        {s.error && <span className="cell-sub text-danger">{s.error}</span>}
        {s.consoleUrl && <span className="cell-sub"><a href={s.consoleUrl} target="_blank" rel="noopener noreferrer">Open the console of {p}</a></span>}
      </>
    );
  }
  const step = !s.providerId
    ? `${p} makes the server.`
    : s.providerState === "starting" ? "The server starts."
      : s.providerState === "running" ? "The server installs Cloudfactory."
        : s.providerState === "off" ? `The server is off at ${p}.`
          : s.providerState === "removing" ? `${p} deletes the server.` : "";
  return (
    <>
      <Status tone="info">Creating at {p}</Status>
      {step && <span className="cell-sub">{step}</span>}
      {s.expiresAt && <span className="cell-sub">The join token expires {relativeTime(s.expiresAt)}.</span>}
      {s.addresses[0] && <span className="cell-sub mono">{s.addresses[0]}</span>}
      {s.error && <span className="cell-sub text-warning">{s.error}</span>}
    </>
  );
}

/**
 * The servers at providers that did not join yet, on the Servers page. The list loads again
 * while a server waits. When a server joins, the panel loads all servers again.
 */
export function ProviderServersCard() {
  const list = useLoad(listProviderServers, []);
  const reload = list.reload;
  const [removing, setRemoving] = useState<ProviderServer | null>(null);
  // useLoad drops the data on an error. The card keeps the last list, so that the rows stay and
  // the card continues to load while a server waits.
  const [lastGood, setLastGood] = useState<ProviderServer[] | undefined>(undefined);
  useEffect(() => { if (list.data) setLastGood(list.data); }, [list.data]);
  const rows = (list.data ?? lastGood ?? []).filter((s) => s.state !== "joined");
  const anyWaiting = rows.some(waiting);

  useEffect(() => {
    if (!anyWaiting) return;
    const visible = () => document.visibilityState === "visible";
    const timer = window.setInterval(() => { if (visible()) reload(); }, RELOAD_MS);
    // The browser slows the timers of a hidden tab. A tab that shows again loads at once.
    const onShow = () => { if (visible()) reload(); };
    document.addEventListener("visibilitychange", onShow);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener("visibilitychange", onShow);
    };
  }, [anyWaiting, reload]);

  // A server that joined is in "All servers" after the next load of the panel.
  const waited = useRef(new Set<string>());
  useEffect(() => {
    if (!list.data) return;
    const joined = list.data.some((s) => s.state === "joined" && waited.current.has(s.id));
    waited.current = new Set(list.data.filter(waiting).map((s) => s.id));
    if (joined) void refresh();
  }, [list.data]);

  if (rows.length === 0 && !list.error) return null;
  return (
    <Card title="New servers at providers">
      {list.error && <div className="card-body"><FormError error={list.error} /></div>}
      {rows.length > 0 && (
        <TableWrap>
          <table>
            <thead><tr><th scope="col">Server</th><th scope="col">Provider</th><th scope="col">Location</th><th scope="col">Roles</th><th scope="col">Status</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
              {rows.map((s) => {
                const young = waitsForProvider(s);
                return (
                  <tr key={s.id}>
                    <td><span className="cell-title mono">{s.name}</span><span className="cell-sub">{s.serverTypeName} · {s.imageName}</span></td>
                    <td>{s.providerName}{s.accountName && <span className="cell-sub">{s.accountName}</span>}</td>
                    <td>{s.locationName}</td>
                    <td>{roleList(s.roles)}</td>
                    <td><StateCell server={s} /></td>
                    <td style={{ textAlign: "right" }}>
                      <button type="button" className="btn btn-sm" disabled={young} onClick={() => setRemoving(s)}>Remove<span className="visually-hidden"> {s.name}</span></button>
                      {young && <span className="cell-sub">{s.providerName ?? "The provider"} has not answered yet. Wait a few minutes.</span>}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </TableWrap>
      )}
      {rows.some((s) => s.state === "failed") && (
        <div className="card-body">
          <p className="muted small">A server that did not join still runs at its provider, and the provider charges for it. Remove it, and select Also delete the server.</p>
        </div>
      )}
      {removing && <RemoveProviderServerDialog server={removing} onClose={() => setRemoving(null)} onRemoved={() => { setRemoving(null); reload(); }} />}
    </Card>
  );
}

/** Removes a server that did not join from the panel, and by default also deletes it at its provider. */
function RemoveProviderServerDialog({ server: s, onClose, onRemoved }: { server: ProviderServer; onClose: () => void; onRemoved: () => void }) {
  const p = s.providerName ?? "the provider";
  const [atProvider, setAtProvider] = useState(s.available);
  const remove = useAction(removeProviderServer);
  return (
    <Modal
      title={`Remove ${s.name}?`}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={remove.busy} onClick={async () => { const r = await remove.run(s.id, atProvider); if (r.ok) onRemoved(); }}>{remove.busy ? "Removing…" : "Remove server"}</button></>}
    >
      <FormError error={remove.error} />
      <label className="check">
        <input type="checkbox" checked={atProvider} disabled={!s.available} onChange={(e) => setAtProvider(e.target.checked)} />
        Also delete the server at {p}
      </label>
      {!s.available && <p className="muted small">The plugin of this account is off. Delete the server in the console of {p}.</p>}
      <p style={{ marginTop: 10 }}>
        {atProvider
          ? `${p} deletes the server and its disks. You cannot undo this.`
          : `The server continues to run at ${p}, and ${p} continues to charge for it. Its join token stops working, so it cannot join the panel.`}
      </p>
    </Modal>
  );
}

/** The card Provider on the page of a server that the panel made at a provider. */
export function ProviderServerCard({ provider: s }: { provider: ProviderServer }) {
  const p = s.providerName ?? "the provider";
  const sizes = [sizesText(s), s.price ? priceText(s.price) : ""].filter(Boolean).join(" · ");
  return (
    <Card title="Provider" actions={s.consoleUrl && <a href={s.consoleUrl} target="_blank" rel="noopener noreferrer">Open in the console of {p}</a>}>
      <div className="card-body">
        <table className="kv kv-fixed">
          <tbody>
            <tr><th scope="row">Provider</th><td>{p}{s.accountName && <span className="cell-sub">Account: {s.accountName}</span>}</td></tr>
            <tr><th scope="row">Server type</th><td>{s.serverTypeName}{sizes && <span className="cell-sub">{sizes}</span>}</td></tr>
            <tr><th scope="row">Image</th><td>{s.imageName}</td></tr>
            <tr><th scope="row">Location</th><td>{s.locationName}</td></tr>
            <tr><th scope="row">ID at {p}</th><td>{s.providerId ? <code>{s.providerId}</code> : <span className="muted">Unknown</span>}</td></tr>
            {s.createdAt && <tr><th scope="row">Created</th><td>{relativeTime(s.createdAt)}{s.joinedAt && <span className="cell-sub">Joined {relativeTime(s.joinedAt)}</span>}</td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  );
}

/**
 * The button "Remove server" of a server that the panel made at a provider. The provider can
 * also delete the machine. That is off by default, because nobody can undo it.
 */
export function RemoveAtProviderButton({ server, provider, disabled }: { server: Server; provider: ProviderServer; disabled: boolean }) {
  const navigate = useNavigate();
  const p = provider.providerName ?? "the provider";
  const [open, setOpen] = useState(false);
  const [atProvider, setAtProvider] = useState(false);
  const remove = useAction((also: boolean) => (also ? removeServerAtProvider(server.id) : removeServer(server.id)));
  return (
    <>
      <button type="button" className="btn btn-danger" disabled={disabled || remove.busy} onClick={() => { setAtProvider(false); remove.clear(); setOpen(true); }}>Remove server</button>
      {open && (
        <Modal
          title={`Remove ${server.name}?`}
          onClose={() => setOpen(false)}
          footer={<><button type="button" className="btn" onClick={() => setOpen(false)}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={remove.busy} onClick={async () => { const r = await remove.run(atProvider); if (r.ok) navigate("/servers"); }}>{remove.busy ? "Removing…" : "Remove server"}</button></>}
        >
          <FormError error={remove.error} />
          <label className="check">
            <input type="checkbox" checked={atProvider} disabled={!provider.available} onChange={(e) => setAtProvider(e.target.checked)} />
            Also delete the server at {p}
          </label>
          {!provider.available && <p className="muted small">The plugin of this account is off. Delete the server in the console of {p}.</p>}
          {atProvider
            ? <p style={{ marginTop: 10 }}>{p} deletes the server and its disks. You cannot undo this. Then the panel removes <code>{server.name}</code> and its jobs.</p>
            : <p style={{ marginTop: 10 }}>The panel removes <code>{server.name}</code> and its jobs. The agent on the server continues to run, but the panel does not accept its reports. To add the server again, delete <code>/etc/cloudfactory/agent.json</code> on the server and run a new join command.</p>}
        </Modal>
      )}
    </>
  );
}
