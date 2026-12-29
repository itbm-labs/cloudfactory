import { useEffect, useRef, useState } from "react";
import { useAction, useStore } from "../api/hooks";
import { ApiError, setBackupPolicy, setServerStorageKey } from "../api/store";
import type { ServerStorageKey } from "../api/types";
import { Topbar } from "../components/Layout";
import { notLoaded } from "../components/NotLoaded";
import { Card, ConfirmButton, Field, FormError, Modal, PageHeader, Status, TableWrap } from "../components/ui";
import { BackupsPanel } from "../features/BackupsPanel";
import { PanelBackupsCard } from "../features/PanelBackupsCard";

export function BackupsPage() {
  const state = useStore();
  const isAdmin = state.session.user.role === "administrator";
  return (
    <>
      <Topbar />
      <main id="main" className="content">
        <PageHeader title="Backups" description="Each night, the panel backs up files and databases to storage on a different server. You can restore a full website, one database or one file." />
        <div className="stack">
          {isAdmin && <PolicyCard />}
          {isAdmin && <ServerKeysCard />}
          {isAdmin && <PanelBackupsCard />}
          <BackupsPanel />
        </div>
      </main>
    </>
  );
}

type StorageType = "s3" | "b2" | "azure" | "gs" | "sftp" | "rest";

/** A credential of a backup target. A multi-line value (an SSH key) has a text area. */
type Credential = { name: string; label: string; secret?: boolean; optional?: boolean; multiline?: boolean; hint?: string };

/**
 * The types of backup storage, with the credentials of each one
 * (BackupController::CREDENTIAL_NAMES). The repository of restic is "type:location".
 */
const STORAGE: Record<StorageType, { label: string; location: string; placeholder: string; hint: string; credentials: Credential[] }> = {
  s3: {
    label: "Amazon S3 or S3-compatible storage",
    location: "Endpoint, bucket and path",
    placeholder: "s3.amazonaws.com/bucket/path",
    hint: "The host name of the storage service, then the bucket and an optional path. For a service that is not Amazon S3, use the host name that the service gives you.",
    credentials: [{ name: "AWS_ACCESS_KEY_ID", label: "Access key ID" }, { name: "AWS_SECRET_ACCESS_KEY", label: "Secret access key", secret: true }, { name: "AWS_DEFAULT_REGION", label: "Region", optional: true }],
  },
  b2: {
    label: "Backblaze B2",
    location: "Bucket and path",
    placeholder: "bucket:path",
    hint: "The bucket, a colon and the path in the bucket.",
    credentials: [{ name: "B2_ACCOUNT_ID", label: "Account ID" }, { name: "B2_ACCOUNT_KEY", label: "Application key", secret: true }],
  },
  azure: {
    label: "Azure Blob Storage",
    location: "Container and path",
    placeholder: "container:/path",
    hint: "The container, a colon and the path in the container.",
    credentials: [{ name: "AZURE_ACCOUNT_NAME", label: "Account name" }, { name: "AZURE_ACCOUNT_KEY", label: "Account key", secret: true }],
  },
  gs: {
    label: "Google Cloud Storage",
    location: "Bucket and path",
    placeholder: "bucket:/path",
    hint: "The bucket, a colon and the path in the bucket.",
    credentials: [{ name: "GOOGLE_PROJECT_ID", label: "Project ID" }, { name: "GOOGLE_ACCESS_TOKEN", label: "Access token", secret: true }],
  },
  sftp: {
    label: "SFTP server, for example a storage box",
    location: "User, host and path",
    placeholder: "user@backup.example.com:/backups",
    hint: "The user on the SFTP server, the host and the path. For a port that is not 22, type //user@host:PORT//path.",
    credentials: [
      { name: "SFTP_PRIVATE_KEY", label: "Private SSH key", secret: true, multiline: true, hint: "A key with no passphrase. Add its public key to the SFTP server." },
      { name: "SFTP_KNOWN_HOSTS", label: "Host keys of the SFTP server", multiline: true, hint: "The output of ssh-keyscan -p PORT HOST. Compare the keys with the keys that your provider shows." },
    ],
  },
  rest: {
    label: "restic REST server",
    location: "Address and path",
    placeholder: "https://backup.example.com:8000/cloudfactory",
    hint: "The address of the REST server and an optional path. Use HTTPS, because the server gets the password with each request.",
    credentials: [{ name: "RESTIC_REST_USERNAME", label: "User", optional: true }, { name: "RESTIC_REST_PASSWORD", label: "Password", secret: true, optional: true }],
  },
};

/** The pattern of a full restic repository that the user can paste in the location field. */
const REPOSITORY = /^(s3|b2|azure|gs|sftp|rest):/;

/** The input of one credential: a text area for a key, a password field for a secret. */
function CredentialInput({ credential: c, value, set, placeholder, field }: { credential: Credential; value: string; set: (v: string) => void; placeholder?: string; field: { id: string; "aria-describedby"?: string; "aria-invalid"?: boolean } }) {
  if (c.multiline) {
    return <textarea {...field} className="input mono" rows={c.secret ? 6 : 3} autoComplete="off" spellCheck={false} value={value} placeholder={placeholder} onChange={(e) => set(e.target.value)} />;
  }
  return <input {...field} className="input mono" type={c.secret ? "password" : "text"} autoComplete="off" spellCheck={false} value={value} placeholder={placeholder} onChange={(e) => set(e.target.value)} />;
}

/** Divides a restic repository into its type and its location. An unknown type gives S3. */
export function parseTarget(target: string): { type: StorageType; location: string } {
  const [type, ...rest] = target.trim().split(":");
  if (rest.length > 0 && type in STORAGE) return { type: type as StorageType, location: rest.join(":") };
  return { type: "s3", location: target.trim() };
}

/** FR-902: the retention policy. The default keeps 7 daily, 4 weekly and 6 monthly snapshots. */
function PolicyCard() {
  const state = useStore();
  const p = state.backupPolicy;
  const missing = notLoaded(state, "backupPolicy");
  const toForm = () => ({ daily: String(p.daily), weekly: String(p.weekly), monthly: String(p.monthly), hourly: String(p.hourly ?? 24), time: p.time, ...parseTarget(p.target) });
  const [form, setForm] = useState(toForm);
  const synced = useRef(!missing);
  useEffect(() => {
    if (!missing && !synced.current) {
      synced.current = true;
      setForm({ daily: String(p.daily), weekly: String(p.weekly), monthly: String(p.monthly), hourly: String(p.hourly ?? 24), time: p.time, ...parseTarget(p.target) });
    }
  }, [missing, p]);
  const [secrets, setSecrets] = useState<Record<string, string>>({});
  const [saved, setSaved] = useState(false);
  const storage = STORAGE[form.type];
  const fields = storage.credentials;
  const target = form.location.trim() ? `${form.type}:${form.location.trim()}` : "";
  const set = new Set(p.credentialNames ?? []);
  // The credentials in the panel are for a different type of storage: the user must type new ones.
  const otherType = set.size > 0 && !fields.some((f) => set.has(f.name));
  const save = useAction(async (remove?: boolean) => {
    if (missing) return;
    const typed = Object.fromEntries(fields.filter((f) => secrets[f.name]?.trim()).map((f) => [f.name, secrets[f.name].trim()]));
    // The API replaces all credentials, so the user types each one again to change them.
    const missingCreds = fields.filter((f) => !f.optional && !typed[f.name]);
    if (!remove && Object.keys(typed).length && missingCreds.length) {
      throw new ApiError("Type each credential of the backup storage.", Object.fromEntries(missingCreds.map((f) => [`credentials.${f.name}`, `Type the ${f.label.charAt(0).toLowerCase()}${f.label.slice(1)}.`])));
    }
    // Batch 2, finding 10: wait for the API, so that an error shows and "Saved" does not.
    await setBackupPolicy({
      daily: Number(form.daily), weekly: Number(form.weekly), monthly: Number(form.monthly), hourly: Number(form.hourly), time: form.time, target,
      ...(remove ? { credentials: {} } : Object.keys(typed).length ? { credentials: typed } : {}),
    });
    setSecrets({});
    setSaved(true);
  });
  const err = save.error?.fields ?? {};
  // A full repository in the location field (for example from the documentation of restic) sets the type also.
  const setLocation = (value: string) => {
    const pasted = REPOSITORY.test(value.trim()) ? parseTarget(value) : null;
    setForm({ ...form, ...(pasted ?? { location: value }) });
  };
  return (
    <Card title="Backup policy">
      <form className="card-body" noValidate onSubmit={(e) => { e.preventDefault(); if (missing) return; setSaved(false); void save.run(); }}>
        <FormError error={save.error} />
        {missing && <div className="alert alert-danger" role="alert"><p>The panel could not load the backup policy. Try again before changing it.</p></div>}
        {!missing && !p.target && <div className="alert alert-warning" role="note"><p>No backup storage is set, so the panel makes no backups. Select the storage, type its location and its credentials, and save the policy.</p></div>}
        <div className="form-row" style={{ marginTop: missing || !p.target ? 14 : 0, alignItems: "end" }}>
          <Field label="Daily snapshots" error={err.daily}>{(f) => <input {...f} className="input" type="number" min={0} disabled={missing} value={form.daily} onChange={(e) => setForm({ ...form, daily: e.target.value })} />}</Field>
          <Field label="Weekly snapshots" error={err.weekly}>{(f) => <input {...f} className="input" type="number" min={0} disabled={missing} value={form.weekly} onChange={(e) => setForm({ ...form, weekly: e.target.value })} />}</Field>
          <Field label="Monthly snapshots" error={err.monthly}>{(f) => <input {...f} className="input" type="number" min={0} disabled={missing} value={form.monthly} onChange={(e) => setForm({ ...form, monthly: e.target.value })} />}</Field>
          {/* G18: a plan can have more than one backup of each website each day. */}
          <Field label="Keep hourly backups (hours)" error={err.hourly}>
            {(f) => <input {...f} className="input" type="number" min={0} max={168} disabled={missing} value={form.hourly} onChange={(e) => setForm({ ...form, hourly: e.target.value })} />}
          </Field>
          <Field label="Start time (UTC)" error={err.time}>{(f) => <input {...f} className="input" type="time" disabled={missing} value={form.time} onChange={(e) => setForm({ ...form, time: e.target.value })} />}</Field>
        </div>
        <p className="muted small" style={{ margin: "8px 0 0" }}>
          A plan can have more than one backup of each website each day. The panel keeps all these backups for the hours that you set, and then the daily, weekly and monthly snapshots. 0 keeps only the daily, weekly and monthly snapshots.
        </p>
        <fieldset className="form-section" disabled={missing}>
          <legend>Backup storage</legend>
          <p className="hint">The backups go to storage on a different server from the websites. restic encrypts each snapshot before it leaves the server.</p>
          <div className="form-row">
            <Field label="Storage type">
              {(f) => (
                <select {...f} className="select" value={form.type} onChange={(e) => { setForm({ ...form, type: e.target.value as StorageType }); setSecrets({}); }}>
                  {Object.entries(STORAGE).map(([id, s]) => <option key={id} value={id}>{s.label}</option>)}
                </select>
              )}
            </Field>
            <Field label={storage.location} hint={storage.hint} error={err.target}>
              {(f) => <input {...f} className="input mono" value={form.location} onChange={(e) => setLocation(e.target.value)} spellCheck={false} placeholder={storage.placeholder} />}
            </Field>
          </div>
          {target && <p className="hint">restic repository: <code>{target}</code></p>}
        </fieldset>
        <fieldset className="form-section" disabled={missing}>
          <legend>Credentials of the backup storage</legend>
          <p className="hint">
            {otherType ? "The credentials in the panel are for a different type of storage. Type the credentials of this storage."
              : set.size ? <>Set: {[...set].map((n) => <code key={n} style={{ marginRight: 6 }}>{n}</code>)}. Leave the fields empty to keep them. To change them, type all of them again.</>
                : "No credentials are set. The panel keeps them encrypted and does not show them again."}
          </p>
          <div className="form-row">
            {fields.map((c) => (
              <Field key={c.name} label={`${c.label}${c.optional ? " (optional)" : ""}`} hint={c.hint} error={err[`credentials.${c.name}`]}>
                {(f) => <CredentialInput field={f} credential={c} value={secrets[c.name] ?? ""} placeholder={set.has(c.name) ? "Set" : ""} set={(v) => setSecrets({ ...secrets, [c.name]: v })} />}
              </Field>
            ))}
          </div>
        </fieldset>
        <div className="btn-group" style={{ marginTop: 14, alignItems: "center" }}>
          <button type="submit" className="btn btn-primary" disabled={save.busy || missing}>Save policy</button>
          {set.size > 0 && (
            <ConfirmButton
              className="btn"
              disabled={save.busy || missing}
              title="Remove backup storage credentials?"
              confirm="Remove credentials"
              message={<p>The panel removes the stored backup storage credentials. Backups fail until you save credentials again.</p>}
              onConfirm={() => { setSaved(false); void save.run(true); }}
            >
              Remove credentials
            </ConfirmButton>
          )}
          {saved && !save.error && <span className="text-success" role="status">Saved.</span>}
        </div>
      </form>
    </Card>
  );
}

/** The restic repository with no storage type and no host: the bucket and the path that a key must have access to. */
export function storagePath(repository: string): string {
  const { type, location } = parseTarget(repository);
  // S3 has "host/bucket/path", with an optional "https://" before the host. A REST server has
  // "https://host:port/path".
  if (type === "s3" || type === "rest") return location.replace(/^https?:\/\//, "").split("/").slice(1).join("/");
  // An SFTP server has "user@host:path" or "//user@host:port//path".
  if (type === "sftp") return location.startsWith("//") ? location.replace(/^\/\/[^/]*\//, "") : location.slice(location.indexOf(":") + 1);
  return location;
}

/**
 * Second audit, finding F08: each server can have its own key for the object storage. The
 * storage provider limits the key to the path of the server, and the panel sends it to that
 * server only. This card shows the servers that still use the shared key.
 */
function ServerKeysCard() {
  const p = useStore().backupPolicy;
  const [editing, setEditing] = useState<ServerStorageKey | null>(null);
  const remove = useAction((serverId: string) => setServerStorageKey(serverId, null));
  const servers = p.servers ?? [];
  if (!p.target || servers.length === 0) return null;
  const type = parseTarget(p.target).type;
  const fields = STORAGE[type].credentials;
  // An SFTP server and a REST server cannot limit a key to the path of one server.
  const onePath = type !== "sftp" && type !== "rest";
  const hasShared = (p.credentialNames ?? []).length > 0;
  const own = (s: ServerStorageKey) => s.credentialNames.length > 0;
  // A key from before a change of the storage type cannot open the storage of the new type.
  const otherType = (s: ServerStorageKey) => own(s) && !fields.some((f) => s.credentialNames.includes(f.name));
  const shared = servers.filter((s) => !own(s));
  return (
    <Card title="Storage key of each server">
      <div className="card-body">
        <FormError error={remove.error} />
        {onePath ? (
          <p className="hint" style={{ marginTop: 0 }}>
            At the storage provider, make one key for each server. Give the key access to the path of that server only. The panel sends each key to its server only.
            A person who has root access to one server can then not delete or change the backups of the other servers.
          </p>
        ) : (
          <p className="hint" style={{ marginTop: 0 }}>
            {type === "sftp" ? "An SFTP server" : "A REST server"} cannot limit a key to the path of one server. You can give each server its own key, so that you can remove the key of one server.
            Each key has access to the backups of all servers. To protect the backups from a person with root access to a server, keep a copy that the servers cannot change, for example snapshots of the storage.
          </p>
        )}
        {onePath && shared.length > 0 && servers.length > 1 && hasShared && (
          <div className="alert alert-warning" role="note" style={{ marginTop: 12 }}>
            <p>
              <strong>{shared.length === servers.length ? "All servers use" : shared.length === 1 ? "1 server uses" : `${shared.length} servers use`} the shared key.</strong>{" "}
              A person who has root access to one of {shared.length === 1 ? "the servers with the shared key" : "these servers"} can delete or change the backups of all servers. Set a key for each server.
            </p>
          </div>
        )}
      </div>
      <TableWrap>
        <table>
          <thead><tr><th scope="col">Server</th><th scope="col">Path of the server</th><th scope="col">Key</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
            {servers.map((s) => (
              <tr key={s.serverId}>
                <td style={{ whiteSpace: "nowrap" }}><span className="cell-title mono">{s.server}</span></td>
                <td><code style={{ overflowWrap: "anywhere" }}>{s.repository ? storagePath(s.repository) : "–"}</code></td>
                <td>
                  {otherType(s) ? <Status tone="warning">Own key, for a different storage type</Status>
                    : own(s) ? <Status tone="success">Own key</Status>
                      : hasShared ? <Status tone={onePath && servers.length > 1 ? "warning" : "neutral"}>Shared key</Status>
                        : <Status tone="danger">No key</Status>}
                </td>
                <td style={{ textAlign: "right" }}>
                  <div className="btn-group" style={{ justifyContent: "flex-end" }}>
                    <button type="button" className="btn btn-sm" onClick={() => setEditing(s)}>{own(s) ? "Change key" : "Set key"}<span className="visually-hidden"> of {s.server}</span></button>
                    {own(s) && (
                      <ConfirmButton
                        className="btn btn-sm"
                        title={`Remove the key of ${s.server}?`}
                        message={<p>{hasShared ? `The server ${s.server} then uses the shared key, which has access to the backups of all servers.` : `No shared key is set, so the backups of the websites on ${s.server} fail until you set a key.`} Delete the key at the storage provider also.</p>}
                        confirm="Remove key"
                        onConfirm={() => void remove.run(s.serverId)}
                        disabled={remove.busy}
                      >
                        Remove key<span className="visually-hidden"> of {s.server}</span>
                      </ConfirmButton>
                    )}
                  </div>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </TableWrap>
      {editing && <ServerKeyDialog server={editing} onClose={() => setEditing(null)} />}
    </Card>
  );
}

function ServerKeyDialog({ server, onClose }: { server: ServerStorageKey; onClose: () => void }) {
  const p = useStore().backupPolicy;
  const fields = STORAGE[parseTarget(p.target).type].credentials;
  const [secrets, setSecrets] = useState<Record<string, string>>({});
  const save = useAction(async () => {
    const typed = Object.fromEntries(fields.filter((f) => secrets[f.name]?.trim()).map((f) => [f.name, secrets[f.name].trim()]));
    const missing = fields.filter((f) => !f.optional && !typed[f.name]);
    if (missing.length) {
      throw new ApiError("Type each credential of the key.", Object.fromEntries(missing.map((f) => [`credentials.${f.name}`, `Type the ${f.label.charAt(0).toLowerCase()}${f.label.slice(1)}.`])));
    }
    await setServerStorageKey(server.serverId, typed);
  });
  const err = save.error?.fields ?? {};
  return (
    <Modal
      title={`Storage key of ${server.server}`}
      onClose={onClose}
      wide
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="server-key" className="btn btn-primary" disabled={save.busy}>Save key</button></>}
    >
      <form id="server-key" noValidate onSubmit={async (e) => { e.preventDefault(); if ((await save.run()).ok) onClose(); }}>
        <FormError error={save.error} shown={fields.map((f) => `credentials.${f.name}`)} />
        <p>{parseTarget(p.target).type === "sftp" ? "Add the public key of a new SSH key to the SFTP server. The repository of the server is in this path:" : parseTarget(p.target).type === "rest" ? "Add a user to the REST server. The repository of the server is in this path:" : "Make a key at the storage provider that can read, write, list and delete only below this path:"}</p>
        <p style={{ marginTop: 8 }}><code style={{ overflowWrap: "anywhere" }}>{server.repository ? storagePath(server.repository) : ""}</code></p>
        <p className="hint">
          The panel keeps the key encrypted, does not show it again, and sends it to {server.server} only.
          {server.credentialNames.length > 0 && " The new key replaces the key that the server has."}
        </p>
        <div className="form-row" style={{ marginTop: 14 }}>
          {fields.map((c) => (
            <Field key={c.name} label={`${c.label}${c.optional ? " (optional)" : ""}`} hint={c.hint} error={err[`credentials.${c.name}`]}>
              {(f) => <CredentialInput field={f} credential={c} value={secrets[c.name] ?? ""} set={(v) => setSecrets({ ...secrets, [c.name]: v })} />}
            </Field>
          ))}
        </div>
      </form>
    </Modal>
  );
}
