import { useCallback, useEffect, useRef, useState } from "react";
import { Link } from "react-router-dom";
import { useAction, useLoad, useStore } from "../api/hooks";
import { suspendedBy } from "../api/customerTree";
import { contextCustomers, inContext } from "../api/selectors";
import {
  createStorageInstance, listStorageBuckets, listStorageInstances, listStorageKeys, removeStorageInstance, retryStorageInstance, setStorageInstanceLimits, STORAGE_LIMITS, storageJobRef,
  type StorageInstance, type StorageInstanceStatus, type StorageLimits,
} from "../api/storage";
import type { Server } from "../api/types";
import { Topbar } from "../components/Layout";
import { Card, Empty, Field, FormError, JobError, Modal, PageHeader, RowMenu, Status, TableWrap, type Tone } from "../components/ui";
import { NewBucketDialog, StorageBucketsCard, storagePlan } from "../features/StorageBucketsCard";
import { NewKeyDialog, StorageKeysCard } from "../features/StorageKeysCard";
import { bytes, GB, MB } from "../lib/format";
import { jobActive } from "../lib/labels";

/** While a storage instance, a bucket or a key changes, the page loads the lists again after this time. */
const RELOAD_MS = 5_000;

export const STORAGE_STATUS: Record<StorageInstanceStatus, { label: string; tone: Tone }> = {
  starting: { label: "Starting", tone: "info" },
  running: { label: "Running", tone: "success" },
  failed: { label: "Failed", tone: "danger" },
  removing: { label: "Removing", tone: "info" },
};

/**
 * A storage server that can get a storage instance (StorageServers::ready): storage runs on it,
 * and it answers.
 */
const storageReady = (s: Server) =>
  s.roles.includes("storage") && s.storage?.status === "running" && s.state !== "offline" && s.state !== "lost";

/** "1 vCPU · 512 MB memory · 10 GB disk" */
export const storageLimitsText = (l: StorageLimits) => `${l.vcpus} vCPU · ${bytes(l.memoryBytes)} memory · ${bytes(l.diskBytes)} disk`;

/**
 * The S3 storage of the customers: the buckets, the keys and the storage instances. Each
 * customer has one storage instance on a storage server: one SeaweedFS process with its own
 * limits, and an S3 endpoint for its websites. The first bucket of a customer makes it.
 */
export function StoragePage() {
  const state = useStore();
  const admin = state.session.user.role === "administrator";
  const list = useLoad(listStorageInstances, [state.session.contextId]);
  const buckets = useLoad(listStorageBuckets, [state.session.contextId]);
  const keys = useLoad(listStorageKeys, [state.session.contextId]);
  const [creating, setCreating] = useState<"bucket" | "key" | "instance" | null>(null);
  const [editing, setEditing] = useState<StorageInstance | null>(null);
  const [removing, setRemoving] = useState<StorageInstance | null>(null);
  const retry = useAction(retryStorageInstance);
  const remove = useAction(removeStorageInstance);
  const instances = (list.data ?? []).filter((i) => inContext(state, i.customerId));
  const customers = contextCustomers(state);
  const customer = (id: string) => state.customers.find((c) => c.id === id);
  const showCustomer = customers.length > 1 || instances.some((i) => i.customerId !== customers[0]?.id);
  const storageServers = state.servers.filter((s) => s.roles.includes("storage"));
  const ready = storageServers.filter(storageReady);
  const busy = instances.some((i) => i.status === "starting" || i.status === "removing")
    || (buckets.data ?? []).some((b) => b.status === "creating" || b.status === "removing")
    || (keys.data ?? []).some((k) => k.status === "pending" || k.status === "removing");
  const activeJobs = state.jobs.filter((j) => j.ref?.startsWith("storage-instance:") && jobActive(j)).length;
  const [reloadInstances, reloadBuckets, reloadKeys] = [list.reload, buckets.reload, keys.reload];
  const reload = useCallback(() => { reloadInstances(); reloadBuckets(); reloadKeys(); }, [reloadInstances, reloadBuckets, reloadKeys]);
  useEffect(() => {
    if (!busy && activeJobs === 0) return;
    const timer = window.setInterval(reload, RELOAD_MS);
    return () => window.clearInterval(timer);
  }, [busy, activeJobs, reload]);
  // A job that ends changes the status of its storage instance, bucket or key. useLoad loads
  // the lists when the page opens, so the page loads them again only after a change of the
  // number of jobs.
  const lastJobs = useRef(activeJobs);
  useEffect(() => {
    if (lastJobs.current === activeJobs) return;
    lastJobs.current = activeJobs;
    reload();
  }, [activeJobs, reload]);
  const done = () => { reload(); };
  // The customers that can get a bucket or a key. A plan with 0 buckets has no S3 storage.
  const active = customers.filter((c) => !suspendedBy(state, c));
  const only = customers.length === 1 ? storagePlan(state, customers[0]) : undefined;
  const noStorage = only?.buckets === 0;
  const canBucket = active.length > 0 && !noStorage;
  // With no storage instance, the customers have no buckets and no keys.
  const none = !list.loading && !list.error && instances.length === 0;
  const canKey = instances.some((i) => active.some((c) => c.id === i.customerId) && (i.status === "starting" || i.status === "running"));

  return (
    <>
      <Topbar />
      <main id="main" className="content content-wide">
        <PageHeader
          title="Storage"
          description="S3-compatible object storage for websites. A bucket keeps the files, and a key gives a website access to buckets. Each customer has its own storage instance on a storage server, with its own limits for CPU, memory and disk space. The websites connect to the S3 endpoint of the storage server."
          actions={(canBucket || canKey || admin) && (
            <>
              {canBucket && <button type="button" className="btn btn-primary" onClick={() => setCreating("bucket")}>New bucket</button>}
              {canKey && <button type="button" className="btn" onClick={() => setCreating("key")}>New key</button>}
              {admin && <button type="button" className="btn" disabled={ready.length === 0} onClick={() => setCreating("instance")}>New storage instance</button>}
            </>
          )}
        />
        <FormError error={list.error ?? retry.error ?? remove.error} />
        {admin && ready.length === 0 && (
          <div className="alert alert-info alert-stack" role="status">
            <p><strong>No storage server is ready.</strong> Open a server on the <Link to="/servers">Servers</Link> page, and turn on storage in its card Storage with the host name of the S3 endpoint. The server gets a TLS certificate for the name.</p>
            {storageServers.length > 0 && <p>Servers with the storage role: {storageServers.map((s, n) => <span key={s.id}>{n > 0 && ", "}<Link to={`/servers/${s.id}`}>{s.name}</Link></span>)}.</p>}
          </div>
        )}
        {!none && (
          <>
            <StorageBucketsCard buckets={buckets.data ?? []} loading={buckets.loading} error={buckets.error} onChange={done} />
            <StorageKeysCard keys={keys.data ?? []} buckets={buckets.data ?? []} loading={keys.loading} error={keys.error} onChange={done} />
          </>
        )}
        {none ? (
          <Empty title="No S3 storage yet">
            {admin
              ? <p>Make a bucket for a customer. The first bucket of a customer also makes its storage instance on a storage server, with {STORAGE_LIMITS.defaults.vcpus} vCPU, {bytes(STORAGE_LIMITS.defaults.memoryBytes)} memory and the free S3 storage of its plan as disk. To set different limits, make the storage instance first.</p>
              : noStorage && only
                ? <p>The {only.plan.name} plan of {customers[0].name} does not include S3 storage. Ask your provider for a different plan.</p>
                : <p>Make a bucket for the files of your websites. The first bucket also sets up the S3 storage of {customers.length > 1 ? "the customer" : "your account"} on a storage server.</p>}
          </Empty>
        ) : (
          <Card title="Storage instances">
            <TableWrap>
              <table aria-busy={list.loading}>
                <thead>
                  <tr>
                    <th scope="col">Endpoint</th>
                    <th scope="col">CPU</th>
                    <th scope="col">Memory and disk</th>
                    <th scope="col">Status</th>
                    <th scope="col"><span className="visually-hidden">Actions</span></th>
                  </tr>
                </thead>
                <tbody>
                  {instances.map((i) => {
                    const status = STORAGE_STATUS[i.status];
                    const jobs = state.jobs.filter((j) => j.ref === storageJobRef(i.id));
                    const job = jobs.find(jobActive);
                    const failed = i.status === "failed" ? jobs.find((j) => j.state === "failed") : undefined;
                    return (
                      <tr key={i.id}>
                        <td>
                          {i.endpoint ? <code className="nowrap">{i.endpoint}</code> : <span className="muted">No endpoint</span>}
                          {showCustomer && <span className="cell-sub">{customer(i.customerId)?.name ?? "Removed customer"}</span>}
                          {i.serverName && <span className="cell-sub">On the server {i.serverName}</span>}
                        </td>
                        <td className="nowrap">{i.limits.vcpus} vCPU</td>
                        <td>
                          <span className="nowrap" style={{ display: "block" }}>{bytes(i.limits.memoryBytes)} memory</span>
                          <span className="nowrap" style={{ display: "block" }}>{bytes(i.limits.diskBytes)} disk</span>
                        </td>
                        <td style={{ minWidth: 120 }}>
                          <Status tone={status.tone}>{status.label}</Status>
                          {job && <span className="cell-sub">{job.steps[Math.min(job.step, job.steps.length - 1)]}…</span>}
                          {failed && <JobError job={failed} />}
                        </td>
                        <td className="cell-actions">
                          {admin && i.status !== "removing" && (
                            <RowMenu label={`Actions for the storage instance of ${customer(i.customerId)?.name ?? "the customer"} on ${i.serverName ?? "its server"}`} actions={[
                              ...(i.status === "failed" ? [{ label: "Try again", onSelect: () => void retry.run(i.id).then(done) }] : []),
                              { label: "Change limits", onSelect: () => setEditing(i) },
                              { label: "Remove", danger: true, onSelect: () => setRemoving(i) },
                            ]} />
                          )}
                        </td>
                      </tr>
                    );
                  })}
                  {instances.length === 0 && <tr><td colSpan={5} className="muted">{list.loading ? "Loading…" : "The panel could not load the storage instances."}</td></tr>}
                </tbody>
              </table>
            </TableWrap>
            <p className="card-body muted small" style={{ paddingTop: 12 }}>
              The S3 clients use path-style addresses: <code>https://&lt;endpoint&gt;/&lt;bucket&gt;/&lt;key&gt;</code>. Only the S3 API of a storage instance is open, and only through the edge proxy of the server. Each storage instance refuses each request with no key.
            </p>
          </Card>
        )}
      </main>
      {creating === "bucket" && <NewBucketDialog buckets={buckets.data ?? []} instances={list.data ?? []} onClose={(made) => { setCreating(null); if (made) done(); }} />}
      {creating === "key" && <NewKeyDialog buckets={buckets.data ?? []} instances={list.data ?? []} onClose={(made) => { setCreating(null); if (made) done(); }} />}
      {creating === "instance" && <CreateDialog instances={list.data ?? []} onClose={(made) => { setCreating(null); if (made) done(); }} />}
      {editing && <LimitsDialog instance={editing} onClose={(changed) => { setEditing(null); if (changed) done(); }} />}
      {removing && (
        <Modal
          title="Remove the storage instance?"
          onClose={() => setRemoving(null)}
          footer={<><button type="button" className="btn" onClick={() => setRemoving(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" onClick={() => { const id = removing.id; setRemoving(null); void remove.run(id).then(done); }}>Remove storage instance</button></>}
        >
          <p>The panel stops SeaweedFS on {removing.serverName ?? "its server"} and removes all the buckets and files of {customer(removing.customerId)?.name ?? "the customer"} on that server. You cannot restore them. The websites of the customer then get an error from the S3 endpoint.</p>
        </Modal>
      )}
    </>
  );
}

type LimitForm = { vcpus: string; memory: string; disk: string };
const toForm = (l: StorageLimits): LimitForm => ({ vcpus: String(l.vcpus), memory: String(Math.round(l.memoryBytes / MB)), disk: String(+(l.diskBytes / GB).toFixed(2)) });
const fromForm = (f: LimitForm): StorageLimits => ({ vcpus: +f.vcpus, memoryBytes: Math.round(+f.memory * MB), diskBytes: Math.round(+f.disk * GB) });

const LIMIT_FIELDS = ["limits.vcpus", "limits.memoryBytes", "limits.diskBytes"];

function LimitFields({ value, onChange, errors }: { value: LimitForm; onChange: (v: LimitForm) => void; errors?: Record<string, string> }) {
  return (
    <div className="form-row" style={{ marginTop: 10 }}>
      <Field label="CPU (vCPU)" error={errors?.["limits.vcpus"]}>{(p) => <input {...p} className="input" type="number" min={0.1} step="any" value={value.vcpus} onChange={(e) => onChange({ ...value, vcpus: e.target.value })} />}</Field>
      <Field label="Memory (MB)" hint={`${STORAGE_LIMITS.minMemoryBytes / MB} MB or more.`} error={errors?.["limits.memoryBytes"]}>{(p) => <input {...p} className="input" type="number" min={STORAGE_LIMITS.minMemoryBytes / MB} step="any" value={value.memory} onChange={(e) => onChange({ ...value, memory: e.target.value })} />}</Field>
      <Field label="Disk (GB)" hint={`${STORAGE_LIMITS.minDiskBytes / GB} GB or more.`} error={errors?.["limits.diskBytes"]}>{(p) => <input {...p} className="input" type="number" min={STORAGE_LIMITS.minDiskBytes / GB} step="any" value={value.disk} onChange={(e) => onChange({ ...value, disk: e.target.value })} />}</Field>
    </div>
  );
}

function CreateDialog({ instances, onClose }: { instances: StorageInstance[]; onClose: (made: boolean) => void }) {
  const state = useStore();
  // A customer has one storage instance on each storage server.
  const customers = contextCustomers(state).filter((c) => !suspendedBy(state, c));
  const [customerId, setCustomerId] = useState(customers.find((c) => !instances.some((i) => i.customerId === c.id))?.id ?? customers[0]?.id ?? "");
  const [serverId, setServerId] = useState("");
  const [limits, setLimits] = useState<LimitForm>(() => toForm(STORAGE_LIMITS.defaults));
  const create = useAction(createStorageInstance);
  const used = new Set(instances.filter((i) => i.customerId === customerId).map((i) => i.serverId));
  const servers = state.servers.filter((s) => storageReady(s) && !used.has(s.id));

  return (
    <Modal
      wide
      title="New storage instance"
      onClose={() => onClose(false)}
      footer={<><button type="button" className="btn" onClick={() => onClose(false)}>Cancel</button><button type="submit" form="new-storage" className="btn btn-primary" disabled={create.busy || !customerId}>Create storage instance</button></>}
    >
      <form id="new-storage" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await create.run({ customerId, serverId: serverId || undefined, limits: fromForm(limits) });
        if (r.ok) onClose(true);
      }}>
        <FormError error={create.error} shown={["customerId", "serverId", ...LIMIT_FIELDS]} />
        <Field label="Customer" error={create.error?.fields.customerId}>
          {(p) => (
            <select {...p} className="select" value={customerId} onChange={(e) => { setCustomerId(e.target.value); setServerId(""); }}>
              {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          )}
        </Field>
        <div style={{ marginTop: 14 }}>
          <Field label="Storage server" hint="The server runs SeaweedFS for the customer, in its own sandbox." error={create.error?.fields.serverId}>
            {(p) => (
              <select {...p} className="select" value={serverId} onChange={(e) => setServerId(e.target.value)}>
                <option value="">Automatic: the storage server with the smallest total disk limit of its storage instances</option>
                {servers.map((s) => <option key={s.id} value={s.id}>{s.name} · {s.storage?.hostname}</option>)}
              </select>
            )}
          </Field>
        </div>
        <LimitFields value={limits} onChange={setLimits} errors={create.error?.fields} />
        <p className="muted small" style={{ marginTop: 10 }}>The disk limit is the space for all the buckets of the customer. SeaweedFS keeps one copy of each file.</p>
      </form>
    </Modal>
  );
}

function LimitsDialog({ instance, onClose }: { instance: StorageInstance; onClose: (changed: boolean) => void }) {
  const [limits, setLimits] = useState<LimitForm>(() => toForm(instance.limits));
  const save = useAction(setStorageInstanceLimits);
  return (
    <Modal
      title="Change the limits"
      onClose={() => onClose(false)}
      footer={<><button type="button" className="btn" onClick={() => onClose(false)}>Cancel</button><button type="submit" form="storage-limits" className="btn btn-primary" disabled={save.busy}>Save limits</button></>}
    >
      <form id="storage-limits" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await save.run(instance.id, fromForm(limits));
        if (r.ok) onClose(true);
      }}>
        <FormError error={save.error} shown={LIMIT_FIELDS} />
        <p>SeaweedFS starts again with the new limits. The S3 endpoint does not answer for some seconds.</p>
        <LimitFields value={limits} onChange={setLimits} errors={save.error?.fields} />
      </form>
    </Modal>
  );
}
