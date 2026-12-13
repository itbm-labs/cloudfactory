import { useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { useAction, useStore } from "../api/hooks";
import { suspendedBy, treeIds } from "../api/customerTree";
import { contextCustomers, inContext } from "../api/selectors";
import type { ApiError } from "../api/store";
import {
  createStorageBucket, removeStorageBucket, retryStorageBucket, setStorageBucketCors, STORAGE_LIMITS, storageJobRef,
  type StorageBucket, type StorageBucketStatus, type StorageInstance,
} from "../api/storage";
import type { Customer, Job, Plan, State } from "../api/types";
import { Card, Field, FormError, JobError, Modal, RowMenu, Status, TableWrap, type Tone } from "../components/ui";
import { ENGLISH } from "../i18n";
import { bytes } from "../lib/format";
import { jobActive } from "../lib/labels";
import { StorageBrowser } from "./StorageBrowser";

export const BUCKET_STATUS: Record<StorageBucketStatus, { label: string; tone: Tone }> = {
  creating: { label: "Creating", tone: "info" },
  ready: { label: "Ready", tone: "success" },
  failed: { label: "Failed", tone: "danger" },
  removing: { label: "Removing", tone: "info" },
};

/**
 * The S3 storage of the plan of a customer: the number of buckets (storage_buckets) and the
 * disk space of all its storage instances (storage_bytes). Undefined when the panel does not
 * have the plan.
 */
export function storagePlan(state: State, c: Customer): { plan: Plan; buckets: number; bytes?: number } | undefined {
  const plan = state.plans.find((p) => p.id === c.planId);
  const buckets = plan?.features.storage_buckets;
  if (!plan || typeof buckets !== "number") return undefined;
  const size = plan.features.storage_bytes;
  return { plan, buckets, bytes: typeof size === "number" ? size : undefined };
}

/**
 * The buckets that count for the plan of a customer. The plan of a reseller limits the total
 * of the reseller and all customers below it, at all depths.
 */
function planBuckets(state: State, buckets: StorageBucket[], c: Customer): number {
  const ids = new Set(c.role === "reseller" ? treeIds(state, c.id) : [c.id]);
  return buckets.filter((b) => ids.has(b.customerId)).length;
}

/** "Acme Ltd has 2 of 5 buckets." The text is empty when the panel does not have the plan. */
function bucketUse(state: State, buckets: StorageBucket[], c: Customer): { text: string; full: boolean } | undefined {
  const limit = storagePlan(state, c);
  if (!limit) return undefined;
  if (limit.buckets === 0) {
    const ask = state.session.user.role === "owner" ? " Ask your provider for a different plan." : "";
    return { text: `The ${limit.plan.name} plan of ${c.name} does not include S3 storage.${ask}`, full: true };
  }
  const used = planBuckets(state, buckets, c);
  const who = c.role === "reseller" ? `${c.name} and its customers have` : `${c.name} has`;
  const full = used >= limit.buckets;
  return { text: `${who} ${used} of ${limit.buckets} ${limit.buckets === 1 ? "bucket" : "buckets"}.${full ? " The plan allows no more." : ""}`, full };
}

/** The jobs of a bucket. They have the reference of the storage instance, and their titles name the bucket. */
const bucketJobs = (jobs: Job[], b: StorageBucket) =>
  jobs.filter((j) => j.ref === storageJobRef(b.storageInstanceId) && (j.action === "SetStorageBucket" || j.action === "DeleteStorageBucket") && j.title.endsWith(` bucket ${b.name}`));

/**
 * The S3 buckets of the customers. Each bucket is in the storage instance of its customer. The
 * websites get access to a bucket with a key (StorageKeysCard).
 */
export function StorageBucketsCard({ buckets, loading, error, onChange }: {
  /** All the buckets that the user can see. The card shows the buckets of the selected account. */
  buckets: StorageBucket[];
  loading: boolean;
  error: ApiError | null;
  onChange: () => void;
}) {
  const state = useStore();
  const [removing, setRemoving] = useState<StorageBucket | null>(null);
  const [cors, setCors] = useState<StorageBucket | null>(null);
  // A link to a bucket ("/storage?bucket=ID", from the Storage tab of a website) opens its objects.
  const [params] = useSearchParams();
  const [browsing, setBrowsing] = useState<string | null>(() => params.get("bucket"));
  const retry = useAction(retryStorageBucket);
  const remove = useAction(removeStorageBucket);
  const shown = buckets.filter((b) => inContext(state, b.customerId));
  const browsed = shown.find((b) => b.id === browsing && b.status === "ready");
  const websiteName = (id: string) => state.websites.find((w) => w.id === id)?.name;
  const customers = contextCustomers(state);
  const customer = (id: string) => state.customers.find((c) => c.id === id);
  const showCustomer = customers.length > 1 || shown.some((b) => b.customerId !== customers[0]?.id);
  // With one customer, the card tells how many buckets its plan allows.
  const use = customers.length === 1 ? bucketUse(state, buckets, customers[0]) : undefined;

  return (
    <>
      <Card title="Buckets">
        <div className="card-body" style={{ paddingBottom: 12 }}>
          <p className="muted">
            A bucket keeps the objects of websites: files such as images, uploads and backups. The names of the buckets are unique on all storage servers.
            {use && <> {use.text}</>}
          </p>
          <FormError error={retry.error ?? remove.error} />
        </div>
        <TableWrap>
          <table aria-busy={loading}>
            <thead>
              <tr>
                <th scope="col">Bucket</th>
                <th scope="col">URL</th>
                <th scope="col">Server</th>
                <th scope="col">Status</th>
                <th scope="col"><span className="visually-hidden">Actions</span></th>
              </tr>
            </thead>
            <tbody>
              {shown.map((b) => {
                const status = BUCKET_STATUS[b.status];
                const jobs = bucketJobs(state.jobs, b);
                const job = jobs.find(jobActive);
                // The error of the newest job, when that job failed. An older error is not the cause.
                const failed = b.status === "failed" && jobs[0]?.state === "failed" ? jobs[0] : undefined;
                return (
                  <tr key={b.id}>
                    <td>
                      <span className="cell-title">{b.name}</span>
                      {showCustomer && <span className="cell-sub">{customer(b.customerId)?.name ?? "Removed customer"}</span>}
                      {b.websiteId && <span className="cell-sub">{websiteName(b.websiteId) ? <>Storage of <Link to={`/websites/${b.websiteId}/storage`}>{websiteName(b.websiteId)}</Link></> : "Storage of a website"}</span>}
                      {b.corsOrigins.length > 0 && <span className="cell-sub">CORS: {b.corsOrigins.length === 1 ? b.corsOrigins[0] : `${b.corsOrigins.length} origins`}</span>}
                    </td>
                    <td>{b.url ? <code className="nowrap">{b.url}</code> : <span className="muted">No URL</span>}</td>
                    <td className="nowrap">{b.serverName ?? <span className="muted">No server</span>}</td>
                    <td style={{ minWidth: 120 }}>
                      <Status tone={status.tone}>{status.label}</Status>
                      {job && <span className="cell-sub">{job.steps[Math.min(job.step, job.steps.length - 1)]}…</span>}
                      {failed && <JobError job={failed} />}
                    </td>
                    <td className="cell-actions">
                      {/* The panel cannot remove a bucket that it makes. */}
                      {b.status !== "removing" && b.status !== "creating" && (
                        <RowMenu label={`Actions for the bucket ${b.name}`} actions={[
                          ...(b.status === "ready" ? [{ label: "Browse", onSelect: () => setBrowsing(b.id) }, { label: "CORS", onSelect: () => setCors(b) }] : []),
                          ...(b.status === "failed" ? [{ label: "Try again", onSelect: () => void retry.run(b.id).then(onChange) }] : []),
                          { label: "Remove", danger: true, onSelect: () => setRemoving(b) },
                        ]} />
                      )}
                    </td>
                  </tr>
                );
              })}
              {shown.length === 0 && <tr><td colSpan={5} className="muted">{loading ? "Loading…" : error ? "The panel could not load the buckets." : "No buckets."}</td></tr>}
            </tbody>
          </table>
        </TableWrap>
        <p className="card-body muted small" style={{ paddingTop: 12 }}>
          A bucket is private. Only a key with access to the bucket, a presigned link and the bucket browser of the panel can read or change its objects.
        </p>
        {removing && (removing.websiteId ? (
          <Modal
            title={`Remove the bucket ${removing.name}?`}
            onClose={() => setRemoving(null)}
            footer={<button type="button" className="btn btn-primary" onClick={() => setRemoving(null)}>Close</button>}
          >
            <p>The website {websiteName(removing.websiteId) ?? "of the customer"} uses this bucket. Turn off the storage of the website first, on the <Link to={`/websites/${removing.websiteId}/storage`}>Storage tab of the website</Link>. The bucket then stays as a bucket of the customer, and you can remove it.</p>
          </Modal>
        ) : (
          <Modal
            title={`Remove the bucket ${removing.name}?`}
            onClose={() => setRemoving(null)}
            footer={<><button type="button" className="btn" onClick={() => setRemoving(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" onClick={() => { const id = removing.id; setRemoving(null); void remove.run(id).then(onChange); }}>Remove bucket</button></>}
          >
            <p>The panel removes the bucket <code>{removing.name}</code> and all the objects in it. You cannot restore them. The keys lose their access to the bucket, and the websites that use it get errors.</p>
          </Modal>
        ))}
        {cors && <CorsDialog bucket={cors} onClose={(changed) => { setCors(null); if (changed) onChange(); }} />}
      </Card>
      {browsed && <StorageBrowser key={browsed.id} bucket={browsed} onClose={() => setBrowsing(null)} />}
    </>
  );
}

/** The fields of the errors of the origins, for FormError. */
const originFields = (origins: string[]) => origins.map((_, i) => `corsOrigins.${i}`);

/**
 * Changes the CORS origins of a bucket: the web pages that can send requests to the bucket from
 * a browser. The panel always gives its own origin access, for the bucket browser.
 */
function CorsDialog({ bucket, onClose }: { bucket: StorageBucket; onClose: (changed: boolean) => void }) {
  const [origins, setOrigins] = useState<string[]>(() => [...bucket.corsOrigins]);
  const save = useAction(setStorageBucketCors);
  const set = (i: number, value: string) => setOrigins(origins.map((o, n) => (n === i ? value : o)));
  const errors = save.error?.fields;

  return (
    <Modal
      wide
      title={`CORS origins of ${bucket.name}`}
      onClose={() => onClose(false)}
      footer={<><button type="button" className="btn" onClick={() => onClose(false)}>Cancel</button><button type="submit" form="bucket-cors" className="btn btn-primary" disabled={save.busy}>Save origins</button></>}
    >
      <form id="bucket-cors" noValidate onSubmit={async (e) => {
        e.preventDefault();
        // Empty rows do not go to the API. The rows that stay keep the numbers of the errors.
        const clean = origins.map((o) => o.trim().toLowerCase()).filter(Boolean);
        setOrigins(clean);
        const r = await save.run(bucket.id, clean);
        if (r.ok) onClose(true);
      }}>
        <FormError error={save.error} shown={originFields(origins)} />
        <p>A web page on one of these origins can send requests to the bucket from a browser, for example an upload with a presigned link. The request also needs a key or a presigned link.</p>
        <fieldset className="grant-list" style={{ marginTop: 14 }}>
          <legend>Origins</legend>
          {origins.length === 0 && <p className="muted small" style={{ marginBottom: 8 }}>The bucket has no origins. Only the bucket browser of the panel can send requests to it from a browser.</p>}
          {origins.map((o, i) => {
            const failure = errors?.[`corsOrigins.${i}`];
            return (
              <div key={i} style={{ marginBottom: 8 }}>
                <div style={{ display: "flex", flexWrap: "wrap", gap: 8, alignItems: "center" }}>
                  <input className="input" style={{ flex: "1 1 260px", minWidth: 0 }} aria-label={`Origin ${i + 1}`} aria-invalid={failure ? true : undefined} autoComplete="off" spellCheck={false} maxLength={253} value={o} placeholder="https://shop.example.com" onChange={(e) => set(i, e.target.value)} />
                  <button type="button" className="btn" aria-label={`Remove origin ${i + 1}`} onClick={() => setOrigins(origins.filter((_, n) => n !== i))}>Remove</button>
                </div>
                {failure && <p className="text-danger small" lang={ENGLISH} style={{ marginTop: 4 }}>{failure}</p>}
              </div>
            );
          })}
          <button type="button" className="btn btn-sm" onClick={() => setOrigins([...origins, ""])}>Add an origin</button>
        </fieldset>
        <p className="muted small" style={{ marginTop: 10 }}>
          Use an origin such as <code>https://shop.example.com</code> or <code>http://localhost:3000</code>, with no path. <code>https://*.example.com</code> agrees with all the subdomains of example.com, and <code>*</code> agrees with all origins. The panel also gives its own address access, for the bucket browser. The storage server applies the change with a job.
        </p>
      </form>
    </Modal>
  );
}

/**
 * Makes a bucket. The first bucket of a customer also makes its storage instance on a storage
 * server, with the free S3 storage of its plan.
 */
export function NewBucketDialog({ buckets, instances, onClose }: { buckets: StorageBucket[]; instances: StorageInstance[]; onClose: (made: boolean) => void }) {
  const state = useStore();
  const customers = contextCustomers(state).filter((c) => !suspendedBy(state, c));
  const [customerId, setCustomerId] = useState(() => customers.find((c) => c.id === state.session.contextId)?.id ?? customers[0]?.id ?? "");
  const [instanceId, setInstanceId] = useState("");
  const [name, setName] = useState("");
  const create = useAction(createStorageBucket);
  const customer = customers.find((c) => c.id === customerId);
  const use = customer && bucketUse(state, buckets, customer);
  const own = instances.filter((i) => i.customerId === customerId);
  const usable = own.filter((i) => i.status === "starting" || i.status === "running");
  const plan = customer && storagePlan(state, customer);

  return (
    <Modal
      title="New bucket"
      onClose={() => onClose(false)}
      footer={<><button type="button" className="btn" onClick={() => onClose(false)}>Cancel</button><button type="submit" form="new-bucket" className="btn btn-primary" disabled={create.busy || !customerId || use?.full}>Create bucket</button></>}
    >
      <form id="new-bucket" noValidate onSubmit={async (e) => {
        e.preventDefault();
        // The bucket goes in the storage instance that the dialog shows, also when an older
        // storage instance of the customer does not operate.
        const r = await create.run({ name: name.trim(), customerId, ...(usable.length > 0 ? { storageInstanceId: instanceId || usable[0].id } : {}) });
        if (r.ok) onClose(true);
      }}>
        <FormError error={create.error} shown={["name", ...(customers.length > 1 ? ["customerId"] : []), ...(usable.length > 1 ? ["storageInstanceId"] : [])]} />
        {customers.length > 1 && (
          <div style={{ marginBottom: 14 }}>
            <Field label="Customer" error={create.error?.fields.customerId}>
              {(p) => (
                <select {...p} className="select" value={customerId} onChange={(e) => { setCustomerId(e.target.value); setInstanceId(""); }}>
                  {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                </select>
              )}
            </Field>
          </div>
        )}
        {use && <p className={use.full ? "text-danger small" : "muted small"} style={{ margin: "0 0 14px" }}>{use.text}</p>}
        <Field
          label="Name"
          hint={<>Use 3 to 63 lower-case letters, digits and hyphens (-). Start and end with a letter or a digit. The names are unique on all storage servers, so put the name of the company in it, for example <code>acme-media</code>.</>}
          error={create.error?.fields.name}
        >
          {(p) => <input {...p} className="input" autoComplete="off" spellCheck={false} maxLength={63} value={name} onChange={(e) => setName(e.target.value)} placeholder="acme-media" />}
        </Field>
        {usable.length > 1 && (
          <div style={{ marginTop: 14 }}>
            <Field label="Storage server" error={create.error?.fields.storageInstanceId}>
              {(p) => (
                <select {...p} className="select" value={instanceId || usable[0].id} onChange={(e) => setInstanceId(e.target.value)}>
                  {usable.map((i) => <option key={i.id} value={i.id}>{i.serverName ?? "Storage server"}{i.endpoint && ` · ${i.endpoint}`}</option>)}
                </select>
              )}
            </Field>
          </div>
        )}
        {customer && own.length === 0 && !use?.full && (
          <p className="muted small" style={{ marginTop: 14 }}>
            This is the first bucket of {customer.name}. The panel also makes its storage instance on a storage server, with {STORAGE_LIMITS.defaults.vcpus} vCPU, {bytes(STORAGE_LIMITS.defaults.memoryBytes)} memory and {plan?.bytes !== undefined ? `${bytes(plan.bytes)} disk, the S3 storage of its plan` : "the S3 storage of its plan as disk"}.
          </p>
        )}
      </form>
    </Modal>
  );
}
