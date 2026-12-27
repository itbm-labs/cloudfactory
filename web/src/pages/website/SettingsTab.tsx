import { type ReactNode, useState } from "react";
import { isProviderOf, plansToGive, providerName } from "../../api/customerTree";
import { useAction, useStore } from "../../api/hooks";
import { limitNotApplied } from "../../api/selectors";
import { setLimits, setWebsitePlan } from "../../api/store";
import type { Customer, Limits, State, UnappliedLimit, Website } from "../../api/types";
import { Card, Field, FormError } from "../../components/ui";
import { GB, MB } from "../../lib/format";
import { DISK_LIMIT_NOT_APPLIED } from "../../lib/labels";
import { MaintenanceCard } from "./MaintenanceCard";
import { ProjectCard } from "./ProjectCard";
import { TransferDialog } from "./TransferDialog";

/**
 * True when the user selects the plan of a website of the customer: an administrator, or the
 * direct reseller of the customer (WebsiteController::canChoosePlan).
 */
export function canChoosePlan(state: State, customer: Customer | undefined): boolean {
  return state.session.user.role === "administrator" || (!!customer && isProviderOf(state, customer));
}

/** Who can change the plan of a website of the customer, for a user who cannot (docs/resellers.md#rights). */
export function planChangeNote(state: State, customer: Customer | undefined): string {
  if (state.session.user.role === "owner") return "Only your provider can change the plan.";
  const provider = customer && providerName(state, customer);
  return provider ? `Only an administrator or ${provider} can change the plan.` : "Only an administrator can change the plan.";
}

/** What the user can do when a website needs more of a limit of its plan, for example bandwidth. */
export function largerPlanAdvice(state: State, customer: Customer | undefined): string {
  if (canChoosePlan(state, customer)) return "To give more, change the plan on the Settings tab.";
  if (state.session.user.role === "owner") return "To get more, ask your provider for a larger plan.";
  return planChangeNote(state, customer);
}

/** Resource limits of the website (FR-202). Only administrators can change them. */
export function SettingsTab({ website }: { website: Website }) {
  const state = useStore();
  const isAdmin = state.session.user.role === "administrator";
  const customer = state.customers.find((c) => c.id === website.customerId);
  const choosePlan = canChoosePlan(state, customer);
  const provider = customer && providerName(state, customer);
  const [transferring, setTransferring] = useState(false);
  const [form, setForm] = useState({
    vcpus: String(website.limits.vcpus),
    memory: String(website.limits.memoryBytes / MB),
    disk: String(website.limits.diskBytes / GB),
    io: String(website.limits.diskIoBytesPerSecond / MB),
    iops: String(website.limits.diskIops ?? 0),
    inodes: String(website.limits.inodes ?? 0),
    processes: String(website.limits.processes),
  });
  const save = useAction(async () => {
    const limits: Limits = {
      vcpus: Number(form.vcpus),
      memoryBytes: Math.round(Number(form.memory) * MB),
      diskBytes: Math.round(Number(form.disk) * GB),
      diskIoBytesPerSecond: Math.round(Number(form.io) * MB),
      diskIops: Math.round(Number(form.iops)),
      inodes: Math.round(Number(form.inodes)),
      processes: Math.round(Number(form.processes)),
      // The form has no field for the bandwidth: the website keeps the limit of its plan.
      ...(website.limits.bandwidthBytes ? { bandwidthBytes: website.limits.bandwidthBytes } : {}),
    };
    return setLimits(website.id, limits);
  });
  const changePlan = useAction(setWebsitePlan);
  // Audit item U4: the field of a limit that the server does not apply says so.
  const hint = (limit: UnappliedLimit) => (limitNotApplied(website, limit) ? <span className="note-warning">{DISK_LIMIT_NOT_APPLIED}</span> : undefined);
  const fields: [keyof typeof form, string, ReactNode?][] = [
    ["vcpus", "CPU (vCPU)"],
    ["memory", "Memory (MB)"],
    ["disk", "Disk (GB)", hint("diskBytes")],
    ["io", "Disk I/O (MB/s)", hint("diskIoBytesPerSecond")],
    ["iops", "Disk operations (IOPS, 0 is no limit)", hint("diskIops")],
    ["inodes", "Files (0 is from the disk limit)", hint("inodes")],
    ["processes", "Processes"],
  ];
  return (
    <div className="grid-2">
      <Card title="Resource limits">
        <form className="card-body" noValidate onSubmit={(e) => { e.preventDefault(); void save.run(); }}>
          <FormError error={save.error} />
          <p className="muted" style={{ marginBottom: 14 }}>{isAdmin
            ? "The kernel limits the CPU, the memory, the processes and the disk speed. A user quota or the disk image limits the disk space and the files. The edge proxy blocks the website after it uses its bandwidth for the month. The plan sets the default values."
            : state.session.user.role === "owner"
              ? "The server applies these limits to the website. They come from the plan. Only your provider can change them."
              : choosePlan
                ? "The server applies these limits to the website. They come from the plan. To change them, select a different plan."
                : `The server applies these limits to the website. They come from the plan. Only an administrator${provider ? ` or ${provider}` : ""} can change them.`}</p>
          <div className="form-row">
            {fields.map(([k, label, hint]) => (
              <Field key={k} label={label} hint={hint}>
                {(p) => <input {...p} className="input" type="number" min={0} step="any" disabled={!isAdmin} value={form[k]} onChange={(e) => setForm({ ...form, [k]: e.target.value })} />}
              </Field>
            ))}
          </div>
          {isAdmin && <button type="submit" className="btn btn-primary" style={{ marginTop: 14 }} disabled={save.busy}>Save limits</button>}
        </form>
      </Card>
      <div className="stack">
      <Card title="Plan">
        <div className="card-body">
          <FormError error={changePlan.error} />
          {/* CF-07: only an administrator or the direct reseller of the customer selects the plan. The API refuses it for other users. */}
          {!choosePlan ? (
            <p>Plan: <strong>{state.plans.find((p) => p.id === website.planId)?.name ?? "The plan of your account"}</strong>. <span className="muted">{planChangeNote(state, customer)}</span></p>
          ) : (
          <Field label="Plan" hint="A new plan also sets new resource limits.">
            {(p) => (
              <select {...p} className="select" value={website.planId} disabled={changePlan.busy} onChange={async (e) => {
                const nextId = e.target.value;
                const r = await changePlan.run(website.id, nextId);
                const plan = state.plans.find((x) => x.id === nextId);
                if (r.ok && plan) {
                  setForm({ vcpus: String(plan.limits.vcpus), memory: String(plan.limits.memoryBytes / MB), disk: String(plan.limits.diskBytes / GB), io: String(plan.limits.diskIoBytesPerSecond / MB), iops: String(plan.limits.diskIops ?? 0), inodes: String(plan.limits.inodes ?? 0), processes: String(plan.limits.processes) });
                }
              }}>
                {plansToGive(state, customer?.resellerId, website.planId).map((plan) => <option key={plan.id} value={plan.id}>{plan.name}</option>)}
              </select>
            )}
          </Field>
          )}
        </div>
      </Card>
      <MaintenanceCard website={website} />
      {/* A preview follows the project of its website (docs/projects.md). */}
      {!state.session.user.limitedWebsites && !website.previewOf && <ProjectCard website={website} />}
      {/* G33: an administrator, or a reseller, gives the website to a different customer. A
          reseller transfers only the websites of the customers below it. */}
      {(isAdmin || (state.session.user.role === "reseller" && website.customerId !== state.session.contextId)) && (
        <Card title="Customer">
          <div className="card-body">
            <p>This website is a website of <strong>{customer?.name ?? "a customer"}</strong>.</p>
            {website.stagingOf || website.previewOf
              ? <p className="muted small" style={{ marginTop: 10 }}>A staging copy and a preview go to a different customer with their website.</p>
              : <button type="button" className="btn" style={{ marginTop: 10 }} disabled={website.status !== "running" && website.status !== "stopped"} onClick={() => setTransferring(true)}>Transfer to a different customer</button>}
          </div>
        </Card>
      )}
      <Card title="Isolation">
        <div className="card-body">
          <table className="kv">
            <tbody>
              <tr><th scope="row">Unix user</th><td><code>{website.unixUser}</code></td></tr>
              <tr><th scope="row">Sandbox</th><td>gVisor (runsc), rootless Podman</td></tr>
              {/* Audit item U3: this text agrees with the unit that the agent writes (agent/internal/quadlet). */}
              <tr><th scope="row">Network</th><td>Own network namespace (pasta). No host networking. The website cannot connect to the containers of a different customer.</td></tr>
              {website.networkHost === null
                ? <tr><th scope="row">Network name</th><td>None<span className="cell-sub">A background worker serves no HTTP, so no website can connect to it. The worker can connect to the websites and the databases of this customer by their network names.</span></td></tr>
                : <tr><th scope="row">Network name</th><td><code className="nowrap">{website.networkHost}:{website.networkPort}</code><span className="cell-sub">A different website of this customer in a network with this website can connect to this name with HTTP. The connection is private: no other website and no address on the internet can connect to the name.</span></td></tr>}
              <tr><th scope="row">Security</th><td>No new privileges, no Linux capabilities, read-only image, own user namespace</td></tr>
              <tr><th scope="row">Files</th><td>The container of the website serves all files, also static files. It can write only to the directory of the website and to <code>/tmp</code>.</td></tr>
            </tbody>
          </table>
        </div>
      </Card>
      </div>
      {transferring && <TransferDialog website={website} onClose={() => setTransferring(false)} />}
    </div>
  );
}
