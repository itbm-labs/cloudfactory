import { useState } from "react";
import { useAction, useLoad, useStore } from "../api/hooks";
import { listPlanFeatures } from "../api/planFeatures";
import { parentPlan } from "../api/resellerPlans";
import { listServerGroups } from "../api/serverGroups";
import { deletePlan, savePlan } from "../api/store";
import type { Plan } from "../api/types";
import { PLATFORM_PLACEHOLDER, Topbar } from "../components/Layout";
import { LoadError, NoRows } from "../components/NotLoaded";
import { Card, Field, FormError, Modal, PageHeader, TableWrap } from "../components/ui";
import { limitsText } from "../features/DatabaseServersPanel";
import { PlanFeatureFields } from "../features/PlanFeatureFields";
import { PlanWordPressFields, pluginsText, wordPressDefaults, wordPressDefaultsErrorKeys } from "../features/PlanWordPressFields";
import { bytes, GB, MB } from "../lib/format";

const EMPTY_PLAN: Plan = {
  id: "",
  name: "",
  limits: { vcpus: 1, memoryBytes: 1 * GB, diskBytes: 10 * GB, diskIoBytesPerSecond: 30 * MB, processes: 75 },
  websites: 5,
  mailboxes: 10,
  mailStorageBytes: 10 * GB,
  databases: 10,
  phpExtensions: ["opcache", "intl", "gd", "zip"],
  databaseServers: 3,
  databaseLimits: { vcpus: 1, memoryBytes: 512 * MB, diskBytes: 5 * GB },
  dnsZones: 5,
  networks: 0,
  features: {},
};
const ALL_EXTENSIONS = [
  "opcache",
  "ioncube",
  "intl",
  "gd",
  "imagick",
  "redis",
  "sodium",
  "zip",
  "bcmath",
  "soap",
  "xdebug",
  "pgsql",
  "mysqli",
  "pdo_mysql",
  "pdo_pgsql",
  "exif",
  "apcu",
];

/**
 * The plans. An administrator makes and changes all plans. A reseller sees the plans that it can
 * give, and makes and changes plans for its customers (docs/plans.md#plans-of-a-reseller).
 */
export function PlansPage() {
  const state = useStore();
  const [editing, setEditing] = useState<Plan | null>(null);
  const [deleting, setDeleting] = useState<Plan | null>(null);
  const remove = useAction(deletePlan);
  const admin = state.session.user.role === "administrator";
  const reseller = state.session.user.role === "reseller";
  const me = state.session.contextId;
  const ownPlan = reseller ? parentPlan(state, { resellerId: me }) : undefined;
  // The API needs both scopes to make, change and delete a plan. A Support or Viewer member has no platform:write.
  const scopes = state.session.user.scopes;
  const canWrite = (admin || reseller) && scopes.includes("customers:write") && scopes.includes("platform:write");
  const canEdit = (p: Plan) => canWrite && (admin || p.resellerId === me);
  // A new plan of a reseller starts with the values of its own plan, so that it fits.
  const newPlan = (): Plan => ownPlan ? { ...ownPlan, id: "", name: "", resellerId: me, resellerName: null } : { ...EMPTY_PLAN, resellerId: reseller ? me : null };
  // For a reseller: a plan of a reseller below it has the name of that reseller. Each other plan is from its provider.
  const below = (id: string | null | undefined) => !!id && id !== me && state.customers.some((c) => c.id === id);
  const fromProvider = state.account?.provider ? `From ${state.account.provider.name}` : "From your provider";
  const madeBy = (p: Plan) => (admin || below(p.resellerId)) ? p.resellerId && `Made by ${p.resellerName ?? "a reseller"}` : reseller && (p.resellerId === me ? "Your plan" : fromProvider);
  const customers = (id: string) => state.customers.filter((c) => c.planId === id).length;
  // A plan of a reseller must fit in the plan of the reseller.
  const fitHint = (p: Plan) => {
    if (!p.resellerId) return undefined;
    const parent = parentPlan(state, p)?.name;
    return reseller && p.resellerId === me
      ? `Each value must fit in your own plan${parent ? `, ${parent}` : ""}.`
      : `${p.resellerName ?? "A reseller"} made this plan. Each value must fit in the ${parent ? `${parent} plan` : "plan"} of the reseller.`;
  };
  return (
    <>
      <Topbar placeholder={admin ? PLATFORM_PLACEHOLDER : undefined} />
      <main id="main" className="content content-wide">
        <PageHeader
          title="Plans"
          description={admin
            ? "A plan sets how many websites, database servers, mailboxes, DNS zones and named networks a customer can have, and the limits of each website and each database server."
            : `The plans that you can give to your customers, and the plans that the customers below you have or that the resellers below you made. A plan sets how many websites, database servers, mailboxes, DNS zones and named networks a customer can have, and the limits of each website and each database server.${canWrite ? ` You can make plans for your customers. Each plan that you make must fit in your own plan${ownPlan ? `, ${ownPlan.name}` : ""}.` : ""}`}
        />
    <Card title="Plans" actions={canWrite && <button type="button" className="btn btn-primary" onClick={() => setEditing(newPlan())}>New plan</button>}>
      <TableWrap>
        <table>
          <thead><tr><th scope="col">Plan</th><th scope="col">Customers</th><th scope="col">Websites</th><th scope="col">Limits of each website</th><th scope="col">Database servers</th><th scope="col">Limits of each database server</th><th scope="col">Email</th><th scope="col">DNS zones</th><th scope="col">Named networks</th>{canWrite && <th scope="col"><span className="visually-hidden">Actions</span></th>}</tr></thead>
          <tbody>
            {state.plans.length === 0 && <tr><td colSpan={canWrite ? 10 : 9} className="muted"><NoRows part="plans">No plans.</NoRows></td></tr>}
            {state.plans.map((p) => (
              <tr key={p.id}>
                <td><strong>{p.name}</strong>{madeBy(p) && <span className="cell-sub">{madeBy(p)}</span>}<span className="cell-sub">{p.phpExtensions.length} PHP extensions</span></td>
                <td>{customers(p.id)}</td>
                <td>{p.websites}</td>
                <td>{p.limits.vcpus} vCPU · {bytes(p.limits.memoryBytes)} memory · {bytes(p.limits.diskBytes)} disk<span className="cell-sub">{bytes(p.limits.diskIoBytesPerSecond)}/s disk I/O{p.limits.diskIops ? ` · ${p.limits.diskIops} IOPS` : ""}{p.limits.inodes ? ` · ${p.limits.inodes.toLocaleString("en-GB")} files` : ""} · {p.limits.processes} processes · {p.limits.bandwidthBytes ? `${bytes(p.limits.bandwidthBytes)} bandwidth a month` : "no bandwidth limit"}</span></td>
                <td>{p.databaseServers}</td>
                <td>{limitsText(p.databaseLimits)}<span className="cell-sub">{p.databases} {p.databases === 1 ? "database" : "databases"} in each one</span></td>
                <td>{p.mailboxes} {p.mailboxes === 1 ? "mailbox" : "mailboxes"}<span className="cell-sub">{bytes(p.mailStorageBytes)} of mail storage</span></td>
                <td>{p.dnsZones}</td>
                <td>{p.networks ? p.networks : <span className="muted">Off</span>}</td>
                {canWrite && <td className="cell-actions" style={{ width: 100 }}>{canEdit(p) && <button type="button" className="btn btn-sm" onClick={() => setEditing(p)}>Edit</button>}</td>}
              </tr>
            ))}
          </tbody>
        </table>
      </TableWrap>
      {editing && <PlanDialog plan={editing} fit={fitHint(editing)} serverGroups={admin && !editing.resellerId} onClose={() => setEditing(null)} onDelete={() => { setEditing(null); remove.clear(); setDeleting(editing); }} />}
      {deleting && (
        <Modal
          title={`Delete the ${deleting.name} plan?`}
          onClose={() => setDeleting(null)}
          footer={<><button type="button" className="btn" onClick={() => setDeleting(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={remove.busy} onClick={async () => { if ((await remove.run(deleting.id)).ok) setDeleting(null); }}>Delete plan</button></>}
        >
          <FormError error={remove.error} />
          <p>The panel deletes a plan only when no customer, website or database server has it, and no reseller has it in its allowed plans.</p>
        </Modal>
      )}
    </Card>
      </main>
    </>
  );
}

// serverGroups: an administrator selects the server group of a plan of the provider. A plan of a
// reseller uses the group of the plan of the reseller, and the resellers do not see the groups.
function PlanDialog({ plan, fit, serverGroups, onClose, onDelete }: { plan: Plan; fit?: string; serverGroups: boolean; onClose: () => void; onDelete: () => void }) {
  const [f, setF] = useState({
    name: plan.name, websites: String(plan.websites), databases: String(plan.databases), mailboxes: String(plan.mailboxes), mailStorage: String(+((plan.mailStorageBytes ?? 0) / GB).toFixed(2)),
    vcpus: String(plan.limits.vcpus), memory: String(plan.limits.memoryBytes / MB), disk: String(plan.limits.diskBytes / GB), io: String(plan.limits.diskIoBytesPerSecond / MB), processes: String(plan.limits.processes), bandwidth: String((plan.limits.bandwidthBytes ?? 0) / GB),
    iops: String(plan.limits.diskIops ?? 0),
    inodes: String(plan.limits.inodes ?? 0),
    databaseServers: String(plan.databaseServers), dbVcpus: String(plan.databaseLimits.vcpus), dbMemory: String(plan.databaseLimits.memoryBytes / MB), dbDisk: String(plan.databaseLimits.diskBytes / GB),
    dnsZones: String(plan.dnsZones),
    networks: String(plan.networks ?? 0),
    ext: plan.phpExtensions,
  });
  const features = useLoad(listPlanFeatures, []);
  const [featureValues, setFeatureValues] = useState(plan.features);
  // The server group of the new websites of the plan (docs/server-groups.md).
  const groups = useLoad(() => (serverGroups ? listServerGroups() : Promise.resolve([])), [serverGroups]);
  const [groupId, setGroupId] = useState(plan.serverGroupId ?? "");
  const [wordpress, setWordpress] = useState({ plugins: pluginsText(plan.wordpressDefaults), theme: plan.wordpressDefaults?.theme ?? "" });
  const save = useAction((p: Plan) => savePlan({ ...(serverGroups ? { ...p, serverGroupId: groupId || null } : p), wordpressDefaults: wordPressDefaults(wordpress.plugins, wordpress.theme) }));
  // The third value is the field of the API, for its error.
  type Row = [Exclude<keyof typeof f, "name" | "ext">, string, string];
  const websiteFields: Row[] = [["websites", "Websites", "websites"], ["vcpus", "CPU (vCPU)", "limits.vcpus"], ["memory", "Memory (MB)", "limits.memoryBytes"], ["disk", "Disk (GB)", "limits.diskBytes"], ["io", "Disk I/O (MB/s)", "limits.diskIoBytesPerSecond"], ["iops", "Disk operations (IOPS, 0 is no limit)", "limits.diskIops"], ["inodes", "Files (0 is from the disk limit)", "limits.inodes"], ["processes", "Processes", "limits.processes"], ["bandwidth", "Bandwidth a month (GB, 0 is no limit)", "limits.bandwidthBytes"]];
  const databaseFields: Row[] = [["databaseServers", "Database servers", "databaseServers"], ["databases", "Databases in each one", "databases"], ["dbVcpus", "CPU (vCPU)", "databaseLimits.vcpus"], ["dbMemory", "Memory (MB)", "databaseLimits.memoryBytes"], ["dbDisk", "Disk (GB)", "databaseLimits.diskBytes"]];
  const mailFields: Row[] = [["mailboxes", "Mailboxes", "mailboxes"], ["mailStorage", "Mail storage (GB)", "mailStorageBytes"]];
  const dnsFields: Row[] = [["dnsZones", "DNS zones", "dnsZones"]];
  const networkFields: Row[] = [["networks", "Named networks", "networks"]];
  const fields = (rows: Row[]) => rows.map(([k, label, api]) => (
    <Field key={k} label={label} error={save.error?.fields[api]}>{(p) => <input {...p} className="input" type="number" min={0} step="any" value={f[k]} onChange={(e) => setF({ ...f, [k]: e.target.value })} />}</Field>
  ));
  return (
    <Modal wide title={plan.id ? `Edit ${plan.name}` : "New plan"} onClose={onClose} footer={<>{plan.id && <button type="button" className="btn btn-danger" style={{ marginRight: "auto" }} onClick={onDelete}>Delete</button>}<button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="plan" className="btn btn-primary" disabled={save.busy}>Save plan</button></>}>
      <form id="plan" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await save.run({ id: plan.id, name: f.name, websites: Math.round(+f.websites), mailboxes: Math.round(+f.mailboxes), mailStorageBytes: Math.round(+f.mailStorage * GB), databases: Math.round(+f.databases), phpExtensions: f.ext, limits: { vcpus: +f.vcpus, memoryBytes: Math.round(+f.memory * MB), diskBytes: Math.round(+f.disk * GB), diskIoBytesPerSecond: Math.round(+f.io * MB), diskIops: Math.round(+f.iops), inodes: Math.round(+f.inodes), processes: Math.round(+f.processes), bandwidthBytes: Math.round(+f.bandwidth * GB) }, databaseServers: Math.round(+f.databaseServers), databaseLimits: { vcpus: +f.dbVcpus, memoryBytes: Math.round(+f.dbMemory * MB), diskBytes: Math.round(+f.dbDisk * GB) }, dnsZones: Math.round(+f.dnsZones), networks: Math.round(+f.networks), features: featureValues });
        if (r.ok) onClose();
      }}>
        <FormError error={save.error} shown={["name", "serverGroupId", ...websiteFields.map((x) => x[2]), ...databaseFields.map((x) => x[2]), ...mailFields.map((x) => x[2]), "dnsZones", "networks", "phpExtensions", ...(features.data ?? []).map((x) => `features.${x.key}`), ...wordPressDefaultsErrorKeys(save.error?.fields)]} />
        <LoadError what="the features of the plans" error={features.error} />
        <LoadError what="the server groups" error={groups.error} />
        {fit && <p className="hint" style={{ marginBottom: 12 }}>{fit}</p>}
        {plan.id && <p className="muted" style={{ marginBottom: 12 }}>The websites of this plan get the new limits and extensions. A website with its own limits keeps them.</p>}
        <Field label="Name" error={save.error?.fields.name}>{(p) => <input {...p} className="input" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} />}</Field>
        {serverGroups && <Field label="Server group" hint="The new websites of the plan go only to the servers of this group. The current websites stay on their servers." error={save.error?.fields.serverGroupId}>
          {(p) => <select {...p} className="select" value={groupId} onChange={(e) => setGroupId(e.target.value)}><option value="">No group: each server that is not reserved</option>{(groups.data ?? []).map((g) => <option key={g.id} value={g.id}>{g.name}{g.reserved ? " (reserved)" : ""}</option>)}</select>}
        </Field>}
        <fieldset className="form-section">
          <legend>Websites</legend>
          <p className="hint">The number of websites of a customer with the plan, and the limits of each website.</p>
          <div className="form-row">{fields(websiteFields)}</div>
        </fieldset>
        <fieldset className="form-section">
          <legend>Database servers</legend>
          <p className="hint">The number of database servers of a customer with the plan, and the limits of each database server. A database server is one container with MariaDB, PostgreSQL or Valkey.</p>
          <div className="form-row">{fields(databaseFields)}</div>
          {plan.id && <p className="hint">When you change the CPU, the memory or the disk, the panel restarts the database servers that have the limits of this plan.</p>}
        </fieldset>
        <fieldset className="form-section">
          <legend>Email</legend>
          <p className="hint">The number of mailboxes of a customer with the plan, and the total size of these mailboxes. With 0 mailboxes, the customer has no email.</p>
          <div className="form-row">{fields(mailFields)}</div>
        </fieldset>
        <fieldset className="form-section">
          <legend>DNS</legend>
          <p className="hint">The number of DNS zones of a customer with the plan. A zone has the records of one domain. With 0, the customer cannot make a zone.</p>
          <div className="form-row">{fields(dnsFields)}</div>
        </fieldset>
        <fieldset className="form-section">
          <legend>Private networks</legend>
          <p className="hint">Each customer has the network "default". This is the number of named networks that a customer with the plan can make in addition to it. With 0, the customer has only the network "default".</p>
          <div className="form-row">{fields(networkFields)}</div>
        </fieldset>
        <PlanFeatureFields features={features.data ?? []} values={featureValues} errors={save.error?.fields} onChange={setFeatureValues} />
        <PlanWordPressFields plugins={wordpress.plugins} theme={wordpress.theme} errors={save.error?.fields} onChange={(plugins, theme) => setWordpress({ plugins, theme })} />
        <fieldset className="checkbox-list" style={{ marginTop: 14 }}>
          <legend>PHP extensions that owners can turn on</legend>
          {ALL_EXTENSIONS.map((x) => (
            <label key={x} className="check"><input type="checkbox" checked={f.ext.includes(x)} onChange={(e) => setF({ ...f, ext: e.target.checked ? [...f.ext, x] : f.ext.filter((y) => y !== x) })} /><code>{x}</code></label>
          ))}
          {save.error?.fields.phpExtensions && <div className="field field-error"><p className="error" role="alert">{save.error.fields.phpExtensions}</p></div>}
        </fieldset>
      </form>
    </Modal>
  );
}
