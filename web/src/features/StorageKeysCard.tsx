import { useState } from "react";
import { Link } from "react-router-dom";
import { useAction, useStore } from "../api/hooks";
import { suspendedBy } from "../api/customerTree";
import { contextCustomers, inContext } from "../api/selectors";
import type { ApiError } from "../api/store";
import {
  createStorageKey, removeStorageKey, retryStorageKey, setStorageKey, storageJobRef,
  type StorageAccess, type StorageBucket, type StorageGrantInput, type StorageInstance, type StorageKey, type StorageKeyStatus,
} from "../api/storage";
import type { Job } from "../api/types";
import { Card, Field, FormError, JobError, Modal, RowMenu, Status, TableWrap, type Tone } from "../components/ui";
import { ENGLISH } from "../i18n";
import { jobActive } from "../lib/labels";
import { CopyField } from "../pages/website/AccessTab";

export const KEY_STATUS: Record<StorageKeyStatus, { label: string; tone: Tone }> = {
  pending: { label: "Pending", tone: "info" },
  active: { label: "Active", tone: "success" },
  failed: { label: "Failed", tone: "danger" },
  removing: { label: "Removing", tone: "info" },
};

const ACCESS: Record<StorageAccess, string> = {
  read: "Read",
  write: "Read and write",
};

/**
 * The jobs of a key, newest first. They have the reference of the storage instance. Their titles
 * name the key, or they write all the keys of the storage instance again (StorageKeys::writeAgain).
 */
const keyJobs = (jobs: Job[], k: StorageKey) =>
  jobs.filter((j) => j.ref === storageJobRef(k.storageInstanceId) && j.action === "SetStorageKeys"
    && (j.title.endsWith(` key ${k.name}`) || j.title.startsWith("Give the keys the grants of bucket ") || j.title.startsWith("Write the keys of the storage instance ")));

/** The buckets that a key in the storage instance can get. */
const bucketsOf = (buckets: StorageBucket[], instanceId: string | undefined) =>
  buckets.filter((b) => b.storageInstanceId === instanceId && b.status !== "removing");

/**
 * The S3 keys of the customers. A key is in one storage instance, and can use only the buckets
 * of its grants. The panel shows the secret key only when it makes the key.
 */
export function StorageKeysCard({ keys, buckets, loading, error, onChange }: {
  /** All the keys that the user can see. The card shows the keys of the selected account. */
  keys: StorageKey[];
  buckets: StorageBucket[];
  loading: boolean;
  error: ApiError | null;
  onChange: () => void;
}) {
  const state = useStore();
  const [editing, setEditing] = useState<StorageKey | null>(null);
  const [removing, setRemoving] = useState<StorageKey | null>(null);
  const remove = useAction(removeStorageKey);
  const retry = useAction(retryStorageKey);
  const shown = keys.filter((k) => inContext(state, k.customerId));
  const customers = contextCustomers(state);
  const customer = (id: string) => state.customers.find((c) => c.id === id);
  const websiteName = (id: string) => state.websites.find((w) => w.id === id)?.name;
  const showCustomer = customers.length > 1 || shown.some((k) => k.customerId !== customers[0]?.id);

  return (
    <Card title="Keys">
      <div className="card-body" style={{ paddingBottom: 12 }}>
        <p className="muted">
          A key gives websites access to buckets. The S3 client of a website needs the endpoint, the region, the access key and the secret key. Read access lets the client read and list the objects. Read and write access also lets it add, change, tag and remove objects. A key cannot make or remove buckets, and it cannot make objects public.
        </p>
        <FormError error={remove.error ?? retry.error} />
      </div>
      <TableWrap>
        <table aria-busy={loading}>
          <thead>
            <tr>
              <th scope="col">Key</th>
              <th scope="col">Access key</th>
              <th scope="col">Buckets</th>
              <th scope="col">Status</th>
              <th scope="col"><span className="visually-hidden">Actions</span></th>
            </tr>
          </thead>
          <tbody>
            {shown.map((k) => {
              const status = KEY_STATUS[k.status];
              const jobs = keyJobs(state.jobs, k);
              const waits = k.status === "pending" || k.status === "removing";
              const job = waits ? jobs.find(jobActive) : undefined;
              // A removal that failed leaves the key "removing", and the key still operates. The
              // user removes it again. The list of the jobs has only the newest jobs, so the
              // action does not depend on the failed job.
              const removeAgain = k.status === "removing" && !job;
              // The error of the newest job, when that job failed. An older error is not the cause.
              const failed = (k.status === "failed" || removeAgain) && jobs[0]?.state === "failed" ? jobs[0] : undefined;
              return (
                <tr key={k.id}>
                  <td>
                    <span className="cell-title">{k.name}</span>
                    {showCustomer && <span className="cell-sub">{customer(k.customerId)?.name ?? "Removed customer"}</span>}
                    {k.websiteId && <span className="cell-sub">{websiteName(k.websiteId) ? <>Key of <Link to={`/websites/${k.websiteId}/storage`}>{websiteName(k.websiteId)}</Link></> : "Key of a website"}</span>}
                  </td>
                  <td><code className="nowrap">{k.accessKey}</code></td>
                  <td>
                    {k.grants.length === 0
                      ? <span className="muted">No buckets</span>
                      : k.grants.map((g) => <span key={g.bucketId} className="nowrap" style={{ display: "block" }}>{g.bucketName}: {g.access}</span>)}
                  </td>
                  <td style={{ minWidth: 120 }}>
                    <Status tone={status.tone}>{status.label}</Status>
                    {job && <span className="cell-sub">{job.steps[Math.min(job.step, job.steps.length - 1)]}…</span>}
                    {failed && <JobError job={failed} />}
                  </td>
                  <td className="cell-actions">
                    {/* The Storage tab of its website changes and removes the key of a website. */}
                    {(k.status !== "removing" || removeAgain) && (!k.websiteId || k.status === "failed") && (
                      <RowMenu label={`Actions for the key ${k.name}`} actions={[
                        ...(k.status === "failed" ? [{ label: "Try again", onSelect: () => void retry.run(k.id).then(onChange) }] : []),
                        ...(k.status !== "removing" && !k.websiteId ? [{ label: "Change", onSelect: () => setEditing(k) }] : []),
                        ...(!k.websiteId ? [{ label: "Remove", danger: true, onSelect: () => setRemoving(k) }] : []),
                      ]} />
                    )}
                  </td>
                </tr>
              );
            })}
            {shown.length === 0 && <tr><td colSpan={5} className="muted">{loading ? "Loading…" : error ? "The panel could not load the keys." : "No keys."}</td></tr>}
          </tbody>
        </table>
      </TableWrap>
      {editing && <ChangeKeyDialog storageKey={editing} buckets={buckets} onClose={(changed) => { setEditing(null); if (changed) onChange(); }} />}
      {removing && (
        <Modal
          title={`Remove the key ${removing.name}?`}
          onClose={() => setRemoving(null)}
          footer={<><button type="button" className="btn" onClick={() => setRemoving(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" onClick={() => { const id = removing.id; setRemoving(null); void remove.run(id).then(onChange); }}>Remove key</button></>}
        >
          <p>The websites that use the access key <code>{removing.accessKey}</code> lose their access to the buckets of the key. You cannot get the key back. The buckets and their files stay.</p>
        </Modal>
      )}
    </Card>
  );
}

/** True when two lists have the same grants, in any order. */
const sameGrants = (a: StorageGrantInput[], b: StorageGrantInput[]) => {
  const text = (g: StorageGrantInput[]) => g.map((x) => `${x.bucketId}=${x.access}`).sort().join(",");
  return text(a) === text(b);
};

/** The fields of the grants errors, for FormError. */
const grantFields = (grants: StorageGrantInput[]) => grants.flatMap((_, i) => [`grants.${i}.bucketId`, `grants.${i}.access`]);

/**
 * One row for each bucket of the key: the bucket and the access. Each bucket can be in one row
 * only.
 */
function GrantsEditor({ buckets, grants, onChange, errors }: { buckets: StorageBucket[]; grants: StorageGrantInput[]; onChange: (g: StorageGrantInput[]) => void; errors?: Record<string, string> }) {
  const used = new Set(grants.map((g) => g.bucketId));
  const free = buckets.filter((b) => !used.has(b.id));
  const set = (i: number, change: Partial<StorageGrantInput>) => onChange(grants.map((g, n) => (n === i ? { ...g, ...change } : g)));
  const name = (id: string) => buckets.find((b) => b.id === id)?.name ?? "the bucket";
  return (
    <fieldset className="grant-list" style={{ marginTop: 14 }}>
      <legend>Buckets</legend>
      {grants.length === 0 && <p className="muted small" style={{ marginBottom: 8 }}>{buckets.length === 0 ? "This storage instance has no buckets." : "The key has no buckets."} A key with no buckets has no access.</p>}
      {grants.map((g, i) => {
        const failure = errors?.[`grants.${i}.bucketId`] ?? errors?.[`grants.${i}.access`];
        return (
          <div key={i} style={{ marginBottom: 8 }}>
            <div style={{ display: "flex", flexWrap: "wrap", gap: 8, alignItems: "center" }}>
              <select className="select" style={{ flex: "1 1 220px", minWidth: 0 }} aria-label={`Bucket ${i + 1}`} aria-invalid={failure ? true : undefined} value={g.bucketId} onChange={(e) => set(i, { bucketId: e.target.value })}>
                {buckets.filter((b) => b.id === g.bucketId || !used.has(b.id)).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </select>
              <select className="select" style={{ flex: "1 0 150px", maxWidth: 200, minWidth: 0 }} aria-label={`Access to bucket ${i + 1}`} value={g.access} onChange={(e) => set(i, { access: e.target.value as StorageAccess })}>
                {(Object.keys(ACCESS) as StorageAccess[]).map((a) => <option key={a} value={a}>{ACCESS[a]}</option>)}
              </select>
              <button type="button" className="btn" aria-label={`Remove ${name(g.bucketId)} from the key`} onClick={() => onChange(grants.filter((_, n) => n !== i))}>Remove</button>
            </div>
            {failure && <p className="text-danger small" lang={ENGLISH} style={{ marginTop: 4 }}>{failure}</p>}
          </div>
        );
      })}
      <button type="button" className="btn btn-sm" disabled={free.length === 0} onClick={() => onChange([...grants, { bucketId: free[0].id, access: "read" }])}>Add a bucket</button>
      <p className="muted small" style={{ marginTop: 8 }}>Read: the key can read and list the objects of the bucket. Read and write: the key can also add, change, tag and remove objects.</p>
    </fieldset>
  );
}

/**
 * Makes a key in a storage instance of a customer. After the key is made, the dialog shows the
 * secret key one time.
 */
export function NewKeyDialog({ buckets, instances, onClose }: { buckets: StorageBucket[]; instances: StorageInstance[]; onClose: (made: boolean) => void }) {
  const state = useStore();
  const usable = instances.filter((i) => i.status === "starting" || i.status === "running");
  const customers = contextCustomers(state).filter((c) => !suspendedBy(state, c));
  const first = (customerId: string) => usable.find((i) => i.customerId === customerId)?.id ?? "";
  // The customer of the context, when it has S3 storage. Else the first customer with S3 storage.
  const start = customers.find((c) => c.id === state.session.contextId && first(c.id)) ?? customers.find((c) => first(c.id)) ?? customers[0];
  const [customerId, setCustomerId] = useState(start?.id ?? "");
  const [instanceId, setInstanceId] = useState(() => first(customerId));
  const firstGrant = (id: string): StorageGrantInput[] => bucketsOf(buckets, id).slice(0, 1).map((b) => ({ bucketId: b.id, access: "read" }));
  const [grants, setGrants] = useState<StorageGrantInput[]>(() => firstGrant(instanceId));
  const [name, setName] = useState("");
  const [made, setMade] = useState<{ key: StorageKey; secretKey: string } | null>(null);
  const create = useAction(createStorageKey);
  const own = usable.filter((i) => i.customerId === customerId);
  const customer = customers.find((c) => c.id === customerId);

  if (made) return <SecretDialog storageKey={made.key} secretKey={made.secretKey} onClose={() => onClose(true)} />;

  return (
    <Modal
      wide
      title="New key"
      onClose={() => onClose(false)}
      footer={<><button type="button" className="btn" onClick={() => onClose(false)}>Cancel</button><button type="submit" form="new-key" className="btn btn-primary" disabled={create.busy || !instanceId}>Create key</button></>}
    >
      <form id="new-key" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await create.run({ name: name.trim(), storageInstanceId: instanceId, grants });
        if (r.ok) setMade(r.value);
      }}>
        <FormError error={create.error} shown={["name", ...(customers.length > 1 ? ["customerId"] : []), ...(own.length > 1 ? ["storageInstanceId"] : []), ...grantFields(grants)]} />
        {customers.length > 1 && (
          <div style={{ marginBottom: 14 }}>
            <Field label="Customer" error={create.error?.fields.customerId}>
              {(p) => (
                <select {...p} className="select" value={customerId} onChange={(e) => { const id = first(e.target.value); setCustomerId(e.target.value); setInstanceId(id); setGrants(firstGrant(id)); }}>
                  {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                </select>
              )}
            </Field>
          </div>
        )}
        {own.length === 0 && customer && <p className="text-danger small" style={{ margin: "0 0 14px" }}>{customer.name} has no S3 storage. Make a bucket first.</p>}
        {own.length > 1 && (
          <div style={{ marginBottom: 14 }}>
            <Field label="Storage server" hint="A key is in one storage instance. It can use only the buckets in it." error={create.error?.fields.storageInstanceId}>
              {(p) => (
                <select {...p} className="select" value={instanceId} onChange={(e) => { setInstanceId(e.target.value); setGrants(firstGrant(e.target.value)); }}>
                  {own.map((i) => <option key={i.id} value={i.id}>{i.serverName ?? "Storage server"}{i.endpoint && ` · ${i.endpoint}`}</option>)}
                </select>
              )}
            </Field>
          </div>
        )}
        <Field label="Name" hint="For example the name of the website that uses the key." error={create.error?.fields.name}>
          {(p) => <input {...p} className="input" autoComplete="off" maxLength={100} value={name} onChange={(e) => setName(e.target.value)} />}
        </Field>
        {instanceId && <GrantsEditor buckets={bucketsOf(buckets, instanceId)} grants={grants} onChange={setGrants} errors={create.error?.fields} />}
      </form>
    </Modal>
  );
}

/** The new key, with its secret key. The panel cannot show the secret key again. */
function SecretDialog({ storageKey, secretKey, onClose }: { storageKey: StorageKey; secretKey: string; onClose: () => void }) {
  const values: [string, string | null][] = [
    ["Endpoint", storageKey.endpoint],
    ["Region", storageKey.region],
    ["Access key", storageKey.accessKey],
    ["Secret key", secretKey],
  ];
  return (
    <Modal title="Copy the secret key" onClose={onClose} footer={<button type="button" className="btn btn-primary" onClick={onClose}>I copied the secret key</button>}>
      <p>The key <strong>{storageKey.name}</strong> is ready to use when the job of the storage server is complete.</p>
      <div className="alert alert-warning" role="note" style={{ marginTop: 12 }}><p>The panel shows the secret key only one time. Copy it now.</p></div>
      <div className="copy-fields copy-wrap" style={{ marginTop: 14 }}>
        {values.map(([label, value]) => value && (
          <div key={label}>
            <div className="label" aria-hidden="true">{label}</div>
            <CopyField value={value} label={label} />
          </div>
        ))}
      </div>
      <p className="muted small" style={{ marginTop: 12 }}>Set the S3 client to path-style addresses: <code>https://&lt;endpoint&gt;/&lt;bucket&gt;/&lt;key&gt;</code>.</p>
    </Modal>
  );
}

/** Gives a key a new name or different buckets. */
function ChangeKeyDialog({ storageKey, buckets, onClose }: { storageKey: StorageKey; buckets: StorageBucket[]; onClose: (changed: boolean) => void }) {
  const options = bucketsOf(buckets, storageKey.storageInstanceId);
  // The dialog does not show a bucket that the panel removes. The key keeps its grant for that
  // bucket until the removal is complete.
  const [initial] = useState<StorageGrantInput[]>(() => storageKey.grants.filter((g) => options.some((b) => b.id === g.bucketId)).map((g) => ({ bucketId: g.bucketId, access: g.access })));
  const [grants, setGrants] = useState(initial);
  const [name, setName] = useState(storageKey.name);
  const save = useAction(setStorageKey);

  return (
    <Modal
      wide
      title={`Change the key ${storageKey.name}`}
      onClose={() => onClose(false)}
      footer={<><button type="button" className="btn" onClick={() => onClose(false)}>Cancel</button><button type="submit" form="change-key" className="btn btn-primary" disabled={save.busy}>Save key</button></>}
    >
      <form id="change-key" noValidate onSubmit={async (e) => {
        e.preventDefault();
        // Grants that did not change do not start a job.
        const r = await save.run(storageKey.id, sameGrants(grants, initial) ? { name: name.trim() } : { name: name.trim(), grants });
        if (r.ok) onClose(true);
      }}>
        <FormError error={save.error} shown={["name", ...grantFields(grants)]} />
        <Field label="Name" error={save.error?.fields.name}>
          {(p) => <input {...p} className="input" autoComplete="off" maxLength={100} value={name} onChange={(e) => setName(e.target.value)} />}
        </Field>
        <GrantsEditor buckets={options} grants={grants} onChange={setGrants} errors={save.error?.fields} />
        <p className="muted small" style={{ marginTop: 10 }}>The access key and the secret key stay the same.</p>
      </form>
    </Modal>
  );
}
