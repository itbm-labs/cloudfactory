import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { useAction, useLoad, useStore } from "../../api/hooks";
import {
  listStorageBuckets, readWebsiteStorage, turnOffWebsiteStorage, turnOnWebsiteStorage,
  type StorageBucket, type WebsiteStorage,
} from "../../api/storage";
import type { Website } from "../../api/types";
import { LoadError } from "../../components/NotLoaded";
import { Card, Field, FormError, Modal, Status } from "../../components/ui";
import { BUCKET_STATUS, storagePlan } from "../../features/StorageBucketsCard";
import { KEY_STATUS } from "../../features/StorageKeysCard";
import { canOpen } from "../../lib/roles";

/** While the bucket or the key of the website changes, the tab loads the storage again after this time. */
const RELOAD_MS = 5_000;

/**
 * A free name for the bucket of a website, as the API makes it (StorageWebsites::bucketName):
 * the name of the website with "-" in place of the dots, and "-" and 4 random lower-case letters
 * and digits. The user can change it.
 */
export function suggestBucketName(website: Pick<Website, "name">): string {
  let base = website.name.toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "").slice(0, 58).replace(/-+$/, "");
  if (!base || /^(xn--|sthree-)/.test(base)) base = "website";
  const chars = "abcdefghijklmnopqrstuvwxyz0123456789";
  const random = Array.from(crypto.getRandomValues(new Uint8Array(4)), (n) => chars[n % chars.length]).join("");
  return `${base}-${random}`;
}

/** True when the website has a bucket or a key. */
const isOn = (s: WebsiteStorage | undefined) => !!(s && (s.bucket || s.key));

/**
 * The S3 storage of a website (docs/storage.md#website-storage): a bucket, and a key that can
 * read and write only that bucket. While the key is active, the panel adds the endpoint, the
 * bucket, the region and the key to the environment variables of the website.
 */
export function StorageTab({ website }: { website: Website }) {
  const state = useStore();
  const user = state.session.user;
  const storage = useLoad(() => readWebsiteStorage(website.id), [website.id]);
  const [turningOn, setTurningOn] = useState(false);
  const [turningOff, setTurningOff] = useState(false);
  const off = useAction(async () => {
    await turnOffWebsiteStorage(website.id);
    storage.reload();
  });
  const s = storage.data;
  const on = isOn(s);
  const waits = s?.bucket?.status === "creating" || s?.key?.status === "pending" || s?.key?.status === "removing";
  const reload = storage.reload;
  useEffect(() => {
    if (!waits) return;
    const timer = window.setInterval(reload, RELOAD_MS);
    return () => window.clearInterval(timer);
  }, [waits, reload]);

  const isStatic = website.runtime.kind === "static";
  const customer = state.customers.find((c) => c.id === website.customerId);
  const plan = customer && storagePlan(state, customer);
  const noPlan = plan?.buckets === 0;
  const storagePage = canOpen(user.role, "/storage", user.scopes, user.limitedWebsites);
  // A change makes or removes a bucket and a key of the customer, so it needs the storage scope
  // too. A member with a list of websites cannot change the storage of the account.
  const canChange = !user.limitedWebsites && user.scopes.includes("websites:write") && user.scopes.includes("storage:write");
  const noChange = <p className="muted small" style={{ marginTop: 14 }}>Only a member who can change the websites and the storage can turn the storage of a website on or off.</p>;

  if (!s) {
    return (
      <Card title="Storage">
        <div className="card-body">
          <FormError error={storage.error} />
          {!storage.error && <p className="muted">Loading…</p>}
        </div>
      </Card>
    );
  }

  if (!on) {
    return (
      <Card title="Storage">
        <div className="card-body">
          <FormError error={storage.error ?? off.error} />
          {isStatic ? (
            <p>A static website has no environment variables, so it cannot get S3 storage. To keep files in S3, make a bucket and a key on the Storage page, and use them from a website with a runtime.</p>
          ) : (
            <>
              <p>With storage, the panel makes a bucket and a key for this website. The key can read and write only that bucket. While the key is active, the website gets the S3 endpoint, the bucket, the region and the key in its environment variables, for S3 libraries and the <code>s3</code> disk of Laravel.</p>
              {noPlan && plan && customer && (
                <p className="text-danger small" style={{ marginTop: 10 }}>The {plan.plan.name} plan of {customer.name} does not include S3 storage.{user.role === "owner" ? " Ask your provider for a different plan." : ""}</p>
              )}
              {canChange ? (
                <div className="btn-group" style={{ marginTop: 14 }}>
                  <button type="button" className="btn btn-primary" disabled={noPlan} onClick={() => setTurningOn(true)}>Turn on storage</button>
                </div>
              ) : noChange}
            </>
          )}
        </div>
        {turningOn && <TurnOnDialog website={website} onClose={(made) => { setTurningOn(false); if (made) storage.set(made); }} />}
      </Card>
    );
  }

  const bucket = s.bucket;
  const key = s.key;
  const bucketStatus = bucket && BUCKET_STATUS[bucket.status];
  const keyStatus = key && KEY_STATUS[key.status];

  return (
    <Card title="Storage">
      <div className="card-body">
        <FormError error={storage.error ?? off.error} />
        {key?.status === "pending" && (
          <div className="alert alert-info" role="status" style={{ marginBottom: 14 }}>
            <p>The storage server writes the key now. When the key is active, the website starts again with the storage variables.</p>
          </div>
        )}
        {(key?.status === "failed" || bucket?.status === "failed") && (
          <div className="alert alert-danger" role="alert" style={{ marginBottom: 14 }}>
            <p>The panel could not make the {bucket?.status === "failed" ? "bucket" : "key"} of this website. {storagePage ? <>Try again on the <Link to="/storage">Storage</Link> page.</> : "Ask the owner of the account to try again on the Storage page."}</p>
          </div>
        )}
        <table className="kv">
          <tbody>
            <tr>
              <th scope="row">Bucket</th>
              <td>
                {bucket ? (
                  <>
                    <code>{bucket.name}</code> {bucketStatus && <Status tone={bucketStatus.tone}>{bucketStatus.label}</Status>}
                    {storagePage && <span className="cell-sub"><Link to={`/storage?bucket=${encodeURIComponent(bucket.id)}`}>Open the bucket on the Storage page</Link></span>}
                  </>
                ) : <span className="muted">No bucket</span>}
              </td>
            </tr>
            <tr>
              <th scope="row">Key</th>
              <td>
                {key ? (
                  <>
                    {key.name} {keyStatus && <Status tone={keyStatus.tone}>{keyStatus.label}</Status>}
                    <span className="cell-sub">Access key <code>{key.accessKey}</code></span>
                  </>
                ) : <span className="muted">No key</span>}
              </td>
            </tr>
            <tr><th scope="row">Endpoint</th><td>{s.endpoint ? <code>{s.endpoint}</code> : <span className="muted">No endpoint</span>}</td></tr>
            <tr><th scope="row">Region</th><td><code>{s.region}</code></td></tr>
            <tr>
              <th scope="row">Variables</th>
              <td>{s.variables.map((v) => <code key={v} style={{ display: "block" }}>{v}</code>)}</td>
            </tr>
          </tbody>
        </table>
        <p className="muted small" style={{ marginTop: 12 }}>
          While the key is active, the panel adds these environment variables each time that it starts the website. They are not in the variables on the Runtime tab, and the panel does not show the secret key. A variable of the website cannot have one of these names. In Laravel, set the variable <code>FILESYSTEM_DISK</code> to <code>s3</code> to keep the files in the bucket.
        </p>
        {canChange ? (
          <div className="btn-group" style={{ marginTop: 14 }}>
            <button type="button" className="btn btn-danger" disabled={off.busy} onClick={() => setTurningOff(true)}>Turn off storage</button>
          </div>
        ) : noChange}
      </div>
      {turningOff && (
        <Modal
          title="Turn off the storage of this website?"
          onClose={() => setTurningOff(false)}
          footer={<><button type="button" className="btn" onClick={() => setTurningOff(false)}>Cancel</button><button type="button" className="btn btn-danger-solid" onClick={() => { setTurningOff(false); void off.run(); }}>Turn off storage</button></>}
        >
          <p>The panel removes the key of the website, and the website starts again with no storage variables.{bucket && <> The bucket <code>{bucket.name}</code> and its objects stay. It is then a bucket of the customer on the Storage page, and you can remove it there.</>}</p>
        </Modal>
      )}
    </Card>
  );
}

/**
 * Turns on the storage of a website: with a new bucket, or with a bucket of the customer that no
 * website uses. A member who cannot read the buckets gets only a new bucket.
 */
function TurnOnDialog({ website, onClose }: { website: Website; onClose: (made: WebsiteStorage | null) => void }) {
  const buckets = useLoad(listStorageBuckets, []);
  const free = (buckets.data ?? []).filter((b: StorageBucket) => b.customerId === website.customerId && !b.websiteId && (b.status === "ready" || b.status === "creating"));
  const [choice, setChoice] = useState<"new" | "free">("new");
  const [name, setName] = useState(() => suggestBucketName(website));
  const [bucketId, setBucketId] = useState("");
  const turnOn = useAction(turnOnWebsiteStorage);
  const useFree = choice === "free" && free.length > 0;

  return (
    <Modal
      title="Turn on storage"
      onClose={() => onClose(null)}
      footer={<><button type="button" className="btn" onClick={() => onClose(null)}>Cancel</button><button type="submit" form="website-storage" className="btn btn-primary" disabled={turnOn.busy}>Turn on storage</button></>}
    >
      <form id="website-storage" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const input = useFree ? { bucketId: bucketId || free[0].id } : name.trim() ? { name: name.trim() } : {};
        const r = await turnOn.run(website.id, input);
        if (r.ok) onClose(r.value);
      }}>
        <FormError error={turnOn.error} shown={useFree ? ["bucketId"] : ["name"]} />
        <LoadError what="the buckets that no website uses" error={buckets.error} />
        {free.length > 0 && (
          <fieldset className="radio-cards" style={{ marginBottom: 14 }}>
            <legend>Bucket</legend>
            <label className="radio-card">
              <input type="radio" name="storage-bucket" checked={!useFree} onChange={() => setChoice("new")} />
              <span><strong>A new bucket</strong><span>The panel makes it for this website.</span></span>
            </label>
            <label className="radio-card">
              <input type="radio" name="storage-bucket" checked={useFree} onChange={() => setChoice("free")} />
              <span><strong>A bucket that no website uses</strong><span>A bucket of the customer, with its objects.</span></span>
            </label>
          </fieldset>
        )}
        {useFree ? (
          <Field label="Bucket of the customer" hint="The website can read, change and remove all the objects in the bucket." error={turnOn.error?.fields.bucketId}>
            {(p) => (
              <select {...p} className="select" value={bucketId || free[0].id} onChange={(e) => setBucketId(e.target.value)}>
                {free.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </select>
            )}
          </Field>
        ) : (
          <Field
            label="Name of the new bucket"
            hint={<>Use 3 to 63 lower-case letters, digits and hyphens (-). The names are unique on all storage servers. With no name, the panel makes a name from the name of the website. A new bucket counts in the plan.</>}
            error={turnOn.error?.fields.name}
          >
            {(p) => <input {...p} className="input" autoComplete="off" spellCheck={false} maxLength={63} value={name} onChange={(e) => setName(e.target.value)} />}
          </Field>
        )}
        <p className="muted small" style={{ marginTop: 14 }}>The panel also makes the key "Website {website.name}". When the storage server has the key, the website starts again with the storage variables.</p>
      </form>
    </Modal>
  );
}
