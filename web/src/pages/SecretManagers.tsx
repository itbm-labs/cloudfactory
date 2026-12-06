import { useState } from "react";
import { useAction, useLoad, useStore } from "../api/hooks";
import { contextCustomers, inContext } from "../api/selectors";
import { addSecretAccount, changeSecretAccount, checkSecretAccount, listSecretAccounts, removeSecretAccount, type SecretAccount, type SecretAccountInput, type SecretKind, type SecretManagerKind } from "../api/secrets";
import { Card, Field, FormError, Modal, RowMenu, Status, TableWrap } from "../components/ui";
import { SECRET_KIND_NAMES } from "../features/SecretReferences";
import { relativeTime } from "../lib/format";

/**
 * The accounts at secret managers (docs/secret-managers.md): HashiCorp Vault or OpenBao,
 * Infisical and Doppler. Each account belongs to one customer. An environment variable or a
 * build secret of that customer can get its value from the account. The API never gives a
 * credential back: it gives the names of the credentials that have a value.
 *
 * An owner and a reseller see this card on their account page. An administrator has no account
 * page, so the projects page shows the card to an administrator.
 */

/**
 * The credentials of each sign-in of Vault. The API keeps only the credentials of the sign-in
 * of the account (App\Services\Secrets\Kinds::credentials).
 */
const VAULT_SIGN_IN: Record<string, string[]> = { approle: ["roleId", "secretId"], token: ["token"] };

/** The credentials that the form of the kind shows with these settings. */
function credentialFields(kind: SecretKind, settings: Record<string, string>) {
  if (kind.id !== "vault") return kind.credentials;
  const shown = VAULT_SIGN_IN[settings.auth ?? "token"] ?? [];
  return kind.credentials.filter((c) => shown.includes(c.id)).map((c) => ({ ...c, optional: false }));
}

/** The values of the settings in the form: the value of the account, or the default of the kind. */
const settingsOf = (kind: SecretKind | undefined, account?: SecretAccount) =>
  Object.fromEntries((kind?.settings ?? []).map((s) => [s.id, account?.settings[s.id] ?? s.default ?? ""]));

/** The result of the last sign-in of the panel with the account. */
function CheckState({ account }: { account: SecretAccount }) {
  if (!account.checkedAt) return <span className="muted">Never</span>;
  if (account.checkError) {
    return (
      <>
        <Status tone="danger">Sign-in failed</Status>
        <span className="cell-sub">{relativeTime(account.checkedAt)}</span>
        <span className="cell-sub text-danger">{account.checkError}</span>
      </>
    );
  }
  return <><Status tone="success">Signed in</Status><span className="cell-sub">{relativeTime(account.checkedAt)}</span></>;
}

/** The card with the secret manager accounts that the user can see. */
export function SecretManagersCard() {
  const state = useStore();
  const user = state.session.user;
  const write = user.scopes.includes("websites:write");
  const list = useLoad(listSecretAccounts, [state.session.contextId]);
  const [editing, setEditing] = useState<SecretAccount | "new" | null>(null);
  const [removing, setRemoving] = useState<SecretAccount | null>(null);
  const replace = (account: SecretAccount) => {
    if (list.data) list.set({ ...list.data, accounts: list.data.accounts.map((a) => (a.id === account.id ? account : a)) });
  };
  const check = useAction(async (id: string) => replace(await checkSecretAccount(id)));
  const remove = useAction(async (id: string) => {
    await removeSecretAccount(id);
    list.reload();
  });
  // A member with a list of websites cannot use secret managers: the API refuses the list.
  if (user.limitedWebsites) return null;
  const accounts = (list.data?.accounts ?? []).filter((a) => inContext(state, a.customerId));
  const showCustomer = contextCustomers(state).length > 1;
  const customer = (id: string) => state.customers.find((c) => c.id === id)?.name ?? "Removed customer";
  const clear = () => {
    check.clear();
    remove.clear();
  };

  return (
    <Card title="Secret managers" actions={write && list.data && <button type="button" className="btn btn-sm" onClick={() => { clear(); setEditing("new"); }}>Add account</button>}>
      <div className="card-body" style={{ paddingBottom: 12 }}>
        <p className="muted">
          An environment variable or a build secret can get its value from a secret manager: HashiCorp Vault, OpenBao, Infisical or Doppler.
          The panel reads the value each time that it starts a container or a deploy, and keeps no copy. The panel keeps the credentials encrypted and does not show them again.
        </p>
        <FormError error={list.error ?? check.error ?? remove.error} />
        {list.loading && !list.data && <p className="muted" role="status">Loading…</p>}
        {list.data && accounts.length === 0 && <p className="muted" style={{ marginTop: 10 }}>No secret manager accounts.</p>}
      </div>
      {accounts.length > 0 && (
        <TableWrap>
          <table>
            <thead>
              <tr>
                <th scope="col">Account</th>
                <th scope="col">Address</th>
                {showCustomer && <th scope="col">Customer</th>}
                <th scope="col">Variables</th>
                <th scope="col">Last check</th>
                <th scope="col"><span className="visually-hidden">Actions</span></th>
              </tr>
            </thead>
            <tbody>
              {accounts.map((a) => (
                <tr key={a.id}>
                  <td><span className="cell-title">{a.name}</span><span className="cell-sub">{SECRET_KIND_NAMES[a.kind]}</span></td>
                  <td><code style={{ wordBreak: "break-all" }}>{a.address}</code>{a.privateAddress && <span className="cell-sub">Private network</span>}</td>
                  {showCustomer && <td>{customer(a.customerId)}</td>}
                  <td>{a.variables}</td>
                  <td><CheckState account={a} /></td>
                  <td className="cell-actions">
                    {write && (
                      <RowMenu label={`Actions for the secret manager account ${a.name}`} actions={[
                        { label: "Check", disabled: check.busy, onSelect: () => { clear(); void check.run(a.id); } },
                        { label: "Change", onSelect: () => { clear(); setEditing(a); } },
                        { label: "Remove", danger: true, onSelect: () => { clear(); setRemoving(a); } },
                      ]} />
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </TableWrap>
      )}
      {editing && list.data && (
        <AccountDialog
          account={editing === "new" ? undefined : editing}
          kinds={list.data.kinds}
          onClose={() => setEditing(null)}
          onSaved={(a) => { if (editing === "new") list.reload(); else replace(a); setEditing(null); }}
        />
      )}
      {removing && (
        <Modal
          title={`Remove the secret manager account ${removing.name}?`}
          onClose={() => setRemoving(null)}
          footer={<><button type="button" className="btn" onClick={() => setRemoving(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={removing.variables > 0} onClick={() => { const a = removing; setRemoving(null); void remove.run(a.id); }}>Remove account</button></>}
        >
          {removing.variables > 0
            ? <p>{removing.variables} {removing.variables === 1 ? "variable uses" : "variables use"} this account. Remove the references first.</p>
            : <p>The panel forgets the credentials of the account. The secrets in {SECRET_KIND_NAMES[removing.kind]} do not change.</p>}
        </Modal>
      )}
    </Card>
  );
}

/**
 * The same address for the API: the API keeps the scheme and the host in lower case, with no
 * "/" at the end. The other parts of a valid address are digits.
 */
const sameAddress = (a: string, b: string) => a.trim().replace(/\/+$/, "").toLowerCase() === b.toLowerCase();

/**
 * Adds an account, or changes it. The panel signs in with the credentials before it keeps them.
 * In a change, an empty credential keeps its current value, and a change of the name only does
 * not sign in again. A new address needs the credentials again: the panel does not send the
 * credentials that it keeps to a different host.
 */
function AccountDialog({ account, kinds, onClose, onSaved }: { account?: SecretAccount; kinds: SecretKind[]; onClose: () => void; onSaved: (a: SecretAccount) => void }) {
  const state = useStore();
  const admin = state.session.user.role === "administrator";
  const customers = contextCustomers(state);
  const [kindId, setKindId] = useState<SecretManagerKind | "">(account?.kind ?? kinds[0]?.id ?? "");
  const kind = kinds.find((k) => k.id === kindId);
  const [name, setName] = useState(account?.name ?? "");
  const [customerId, setCustomerId] = useState(() => customers.find((c) => c.id === state.session.contextId)?.id ?? (customers.length === 1 ? customers[0].id : ""));
  const [address, setAddress] = useState(account?.address ?? kind?.address ?? "");
  const [settings, setSettings] = useState<Record<string, string>>(() => settingsOf(kind, account));
  const [credentials, setCredentials] = useState<Record<string, string>>({});
  const save = useAction(async (input: SecretAccountInput) => onSaved(account ? await changeSecretAccount(account.id, input) : await addSecretAccount(input)));
  const fields = kind ? credentialFields(kind, settings) : [];
  const moved = Boolean(account && kind && !kind.fixedAddress && !sameAddress(address, account.address));
  // An administrator and a reseller select the customer. An owner adds an account for its own customer.
  const selectCustomer = !account && (admin || customers.length > 1);
  const changeKind = (id: SecretManagerKind) => {
    const next = kinds.find((k) => k.id === id);
    setKindId(id);
    setAddress(next?.address ?? "");
    setSettings(settingsOf(next));
    setCredentials({});
    save.clear();
  };

  return (
    <Modal
      title={account ? `Change the secret manager account ${account.name}` : "Add a secret manager account"}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="secret-account" className="btn btn-primary" disabled={save.busy || !kind || (selectCustomer && !customerId)}>{save.busy ? "Signing in…" : account ? "Save" : "Add account"}</button></>}
    >
      <form id="secret-account" noValidate onSubmit={(e) => {
        e.preventDefault();
        if (!kind) return;
        const typed = Object.fromEntries(fields.map((f) => [f.id, credentials[f.id] ?? ""]).filter(([, v]) => v !== ""));
        if (!account) {
          void save.run({ name: name.trim(), kind: kind.id, ...(kind.fixedAddress ? {} : { address: address.trim() }), settings, credentials: typed, ...(selectCustomer ? { customerId } : {}) });
          return;
        }
        // A change sends only the changed parts: a change of the name only does not sign in again.
        const before = settingsOf(kind, account);
        const changedSettings = Object.keys(settings).some((k) => settings[k] !== before[k]);
        void save.run({
          name: name.trim(),
          ...(moved ? { address: address.trim() } : {}),
          ...(changedSettings ? { settings } : {}),
          ...(Object.keys(typed).length > 0 || changedSettings || moved ? { credentials: typed } : {}),
        });
      }}>
        <FormError error={save.error} shown={["name", "kind", "address", "customerId", ...(kind?.settings ?? []).map((s) => `settings.${s.id}`), ...fields.map((f) => `credentials.${f.id}`)]} />
        {!account && (
          <Field label="Kind" error={save.error?.fields.kind}>
            {(p) => (
              <select {...p} className="select" value={kindId} onChange={(e) => changeKind(e.target.value as SecretManagerKind)}>
                {kinds.map((k) => <option key={k.id} value={k.id}>{k.name}</option>)}
              </select>
            )}
          </Field>
        )}
        <Field label="Name" hint="A name for you, for example Shop Vault." error={save.error?.fields.name}>
          {(p) => <input {...p} className="input" value={name} maxLength={60} onChange={(e) => setName(e.target.value)} />}
        </Field>
        {selectCustomer && (
          <Field label="Customer" hint="Only the websites and the projects of this customer can use the account." error={save.error?.fields.customerId}>
            {(p) => (
              <select {...p} className="select" value={customerId} onChange={(e) => setCustomerId(e.target.value)}>
                {!customerId && <option value="">Select a customer</option>}
                {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            )}
          </Field>
        )}
        {kind && (kind.fixedAddress ? (
          <p className="muted small" style={{ marginTop: 14 }}>The panel connects to <code>{kind.address}</code>.</p>
        ) : (
          <Field
            label="Address"
            hint={admin
              ? "For example https://vault.example.com:8200. As an administrator, you can also give an address in a private network, or an address with http://."
              : "For example https://vault.example.com:8200. The address must start with https:// and be public."}
            error={save.error?.fields.address}
          >
            {(p) => <input {...p} className="input mono" value={address} onChange={(e) => setAddress(e.target.value)} placeholder="https://" spellCheck={false} autoCapitalize="none" autoComplete="off" />}
          </Field>
        ))}
        {(kind?.settings ?? []).map((s) => (
          <Field key={s.id} label={s.optional ? `${s.label} (optional)` : s.label} error={save.error?.fields[`settings.${s.id}`]}>
            {(p) => s.options ? (
              <select {...p} className="select" value={settings[s.id] ?? ""} onChange={(e) => setSettings({ ...settings, [s.id]: e.target.value })}>
                {s.options.map((o) => <option key={o} value={o}>{o}</option>)}
              </select>
            ) : (
              <input {...p} className="input mono" value={settings[s.id] ?? ""} onChange={(e) => setSettings({ ...settings, [s.id]: e.target.value })} spellCheck={false} autoCapitalize="none" autoComplete="off" />
            )}
          </Field>
        ))}
        {fields.map((f) => {
          const kept = !moved && (account?.credentials.includes(f.id) ?? false);
          return (
            <Field key={f.id} label={f.optional ? `${f.label} (optional)` : f.label} hint={kept ? "Leave it empty to keep the current value." : undefined} error={save.error?.fields[`credentials.${f.id}`]}>
              {(p) => <input {...p} className="input mono" type={f.secret ? "password" : "text"} autoComplete="off" spellCheck={false} autoCapitalize="none" value={credentials[f.id] ?? ""} onChange={(e) => setCredentials({ ...credentials, [f.id]: e.target.value })} />}
            </Field>
          );
        })}
        {moved && <p className="hint" style={{ marginTop: 14 }}>A new address needs the credentials again. The panel does not send the current credentials to a different address.</p>}
        <p className="muted small" style={{ marginTop: 14 }}>The panel signs in with the credentials before it keeps them. Give the credentials read access only to the secrets that the websites need.</p>
      </form>
    </Modal>
  );
}
