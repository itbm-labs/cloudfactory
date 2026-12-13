import { useState } from "react";
import { Link } from "react-router-dom";
import { useAction, useLoad } from "../api/hooks";
import { addServerProviderAccount, changeServerProviderAccount, listServerProviderAccounts, removeServerProviderAccount, type ServerProvider, type ServerProviderAccount } from "../api/serverProviders";
import { Topbar } from "../components/Layout";
import { Card, Empty, Field, FormError, Modal, PageHeader, RowMenu, Status, TableWrap } from "../components/ui";
import { relativeTime } from "../lib/format";

/** "Hetzner", "Hetzner and Vultr", "DigitalOcean, Hetzner and Vultr" */
function names(list: string[]): string {
  return list.length < 2 ? list.join("") : `${list.slice(0, -1).join(", ")} and ${list[list.length - 1]}`;
}

const providerKey = (p: { pluginId: string; id: string }) => `${p.pluginId}/${p.id}`;

/**
 * The accounts at cloud providers for new servers (docs/plugins.md#server-providers). A plugin
 * offers each provider. The panel keeps the credentials encrypted, and never shows a secret
 * again. Only administrators open this page.
 */
export function ServerProvidersPage() {
  const accounts = useLoad(listServerProviderAccounts, []);
  const [editing, setEditing] = useState<ServerProviderAccount | "new" | null>(null);
  const [removing, setRemoving] = useState<ServerProviderAccount | null>(null);
  const reload = accounts.reload;
  const remove = useAction(async (id: string) => { await removeServerProviderAccount(id); reload(); });
  const rows = accounts.data?.data ?? [];
  const providers = accounts.data?.providers ?? [];
  const definition = (a: ServerProviderAccount) => providers.find((p) => p.pluginId === a.pluginId && p.id === a.provider);
  return (
    <>
      <Topbar placeholder="Search servers, images, customers and jobs" />
      <main id="main" className="content content-wide">
        <PageHeader
          title="Server providers"
          description="The panel can create new servers at a cloud provider, for example Hetzner. A plugin offers each provider. Add an account with an API token of the provider. Then select Create at a provider on the Servers page."
          actions={providers.length > 0 && <button type="button" className="btn btn-primary" onClick={() => setEditing("new")}>Add account</button>}
        />
        <FormError error={accounts.error ?? remove.error} />
        <Card title="Accounts">
          {accounts.loading && !accounts.data && <div className="card-body"><p className="muted" role="status">Loading the accounts…</p></div>}
          {accounts.data && rows.length === 0 && (
            <div className="card-body">
              {providers.length === 0 ? (
                <Empty title="No server provider">
                  <p>To offer a provider, install a plugin that has one, for example the Hetzner Cloud servers plugin, on the <Link to="/plugins">Plugins</Link> page.</p>
                </Empty>
              ) : (
                <Empty title="No accounts">
                  <p>Add an account to create servers at {names([...new Set(providers.map((p) => p.name))])}.</p>
                </Empty>
              )}
            </div>
          )}
          {rows.length > 0 && (
            <TableWrap>
              <table>
                <thead><tr><th scope="col">Account</th><th scope="col">Provider</th><th scope="col">Servers</th><th scope="col">Checked</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
                <tbody>
                  {rows.map((a) => (
                    <tr key={a.id}>
                      <td><span className="cell-title">{a.name}</span>{a.account && <span className="cell-sub">{a.account}</span>}</td>
                      <td>{a.providerName}{!a.available && <span className="cell-sub"><Status tone="warning">Plugin off</Status></span>}</td>
                      <td>{a.servers}</td>
                      <td className="muted nowrap">{a.checkedAt ? relativeTime(a.checkedAt) : "Never"}</td>
                      <td className="cell-actions">
                        <RowMenu label={`Actions for the account ${a.name}`} actions={[
                          ...(a.available && definition(a) ? [{ label: "Change", onSelect: () => setEditing(a) }] : []),
                          { label: "Remove", danger: true, onSelect: () => { remove.clear(); setRemoving(a); } },
                        ]} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </TableWrap>
          )}
          {accounts.data && (
            <div className="card-body">
              <p className="muted small">The panel keeps the credentials encrypted, and never shows a secret again. The servers that you create cost money at the provider.</p>
            </div>
          )}
        </Card>
      </main>
      {editing && (
        <AccountDialog
          account={editing === "new" ? undefined : editing}
          providers={editing === "new" ? providers : providers.filter((p) => p.pluginId === editing.pluginId && p.id === editing.provider)}
          onClose={() => setEditing(null)}
          onSaved={() => { setEditing(null); reload(); }}
        />
      )}
      {removing && (
        <Modal
          title={`Remove the account ${removing.name}?`}
          onClose={() => setRemoving(null)}
          footer={<><button type="button" className="btn" onClick={() => setRemoving(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={removing.servers > 0 || remove.busy} onClick={() => { const a = removing; setRemoving(null); void remove.run(a.id); }}>Remove account</button></>}
        >
          {removing.servers > 0
            ? <p>{removing.servers} {removing.servers === 1 ? "server that the panel made uses" : "servers that the panel made use"} this account. Remove the servers from the panel first.</p>
            : <p>The panel forgets the credentials of the account. The servers at {removing.providerName} do not change.</p>}
        </Modal>
      )}
    </>
  );
}

/** Adds an account at a server provider, or changes its name and its credentials. */
function AccountDialog({ account, providers, onClose, onSaved }: { account?: ServerProviderAccount; providers: ServerProvider[]; onClose: () => void; onSaved: () => void }) {
  const [key, setKey] = useState(() => (providers[0] ? providerKey(providers[0]) : ""));
  const provider = providers.find((p) => providerKey(p) === key);
  const [name, setName] = useState(account?.name ?? "");
  const [initial] = useState<Record<string, string>>(() => Object.fromEntries(Object.entries(account?.credentials ?? {}).map(([k, v]) => [k, v ?? ""])));
  const [values, setValues] = useState(initial);
  const fields = provider?.credentials ?? [];
  const ids = fields.map((f) => f.id);
  const save = useAction(async () => {
    if (!provider) return;
    const credentials = Object.fromEntries(ids.map((id) => [id, values[id] ?? ""]));
    if (!account) {
      await addServerProviderAccount({ name: name.trim(), pluginId: provider.pluginId, provider: provider.id, credentials });
      return;
    }
    // New credentials go to the plugin for a check. A new name alone does not.
    const changed = ids.some((id) => (values[id] ?? "") !== (initial[id] ?? ""));
    await changeServerProviderAccount(account.id, { name: name.trim(), ...(changed ? { credentials } : {}) });
  });
  // The error of the plugin shows under the last field of the credentials.
  const last = ids[ids.length - 1];
  return (
    <Modal
      title={account ? `Change the account ${account.name}` : "Add a server provider account"}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="server-provider-account" className="btn btn-primary" disabled={save.busy || !provider}>{save.busy ? "Checking…" : account ? "Save" : "Add account"}</button></>}
    >
      <form id="server-provider-account" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await save.run();
        if (r.ok) onSaved();
      }}>
        <FormError error={save.error} shown={["name", "provider", ...(last ? ["credentials"] : []), ...ids.map((id) => `credentials.${id}`)]} />
        {!account && (
          <Field label="Provider" error={save.error?.fields.provider}>
            {(p) => (
              <select {...p} className="select" value={key} onChange={(e) => setKey(e.target.value)}>
                {providers.map((d) => <option key={providerKey(d)} value={providerKey(d)}>{d.name} ({d.pluginName})</option>)}
              </select>
            )}
          </Field>
        )}
        <Field label="Name" hint="A name for you, for example Hetzner production." error={save.error?.fields.name}>
          {(p) => <input {...p} className="input" value={name} maxLength={60} onChange={(e) => setName(e.target.value)} />}
        </Field>
        {fields.map((f) => (
          <Field
            key={f.id}
            label={f.optional ? `${f.label} (optional)` : f.label}
            hint={[f.hint, account && f.secret ? "Leave it empty to keep the current value." : ""].filter(Boolean).join(" ") || undefined}
            error={save.error?.fields[`credentials.${f.id}`] ?? (f.id === last ? save.error?.fields.credentials : undefined)}
          >
            {(p) => <input {...p} className="input" type={f.secret ? "password" : "text"} autoComplete="off" spellCheck={false} value={values[f.id] ?? ""} onChange={(e) => setValues({ ...values, [f.id]: e.target.value })} />}
          </Field>
        ))}
        <p className="muted small" style={{ marginTop: 14 }}>The plugin of {provider?.name ?? "the provider"} checks the credentials before the panel keeps them. The panel keeps them encrypted, and never shows a secret again.</p>
      </form>
    </Modal>
  );
}
