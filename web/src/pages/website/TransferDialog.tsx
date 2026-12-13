import { useState } from "react";
import { useAction, useStore } from "../../api/hooks";
import type { Website } from "../../api/types";
import { transferContents, transferPlans, transferTargets, transferWebsite, type TransferResult } from "../../api/websiteTransfer";
import { Field, FormError, Modal } from "../../components/ui";

/**
 * Gives a website to a different customer (a transfer, docs/installation.md). Only an
 * administrator, or a reseller with the two customers below it. The website stays on its
 * server. A move to a different server is MoveWebsiteDialog.
 */
export function TransferDialog({ website, onClose }: { website: Website; onClose: () => void }) {
  const state = useStore();
  const from = state.customers.find((c) => c.id === website.customerId);
  const targets = transferTargets(state, website);
  const [customerId, setCustomerId] = useState(targets[0]?.id ?? "");
  const [planId, setPlanId] = useState("");
  const [result, setResult] = useState<TransferResult | null>(null);
  const transfer = useAction(transferWebsite);
  const to = state.customers.find((c) => c.id === customerId);
  const plans = transferPlans(state, to);
  const plan = state.plans.find((p) => p.id === website.planId);
  const goes = transferContents(state, website);

  if (result) {
    const renamed = result.databaseServers.filter((s) => s.name !== s.previousName || s.port !== s.previousPort);
    return (
      <Modal wide title={`Transfer ${website.name}`} onClose={onClose} footer={<button type="button" className="btn btn-primary" onClick={onClose}>Done</button>}>
        <p role="status">The website is a website of {to?.name ?? "the new customer"} now. The agent changes the server in the background.</p>
        {result.websites.length + result.databaseServers.length + result.mailDomains.length + result.dnsZones.length > 1 && (
          <ul className="notice-list" style={{ marginTop: 10 }}>
            {result.websites.length > 1 && <li>Websites: {result.websites.join(", ")}</li>}
            {result.databaseServers.length > 0 && <li>Database servers: {result.databaseServers.map((s) => s.name).join(", ")}</li>}
            {result.mailDomains.length > 0 && <li>Mail domains: {result.mailDomains.join(", ")}</li>}
            {result.dnsZones.length > 0 && <li>DNS zones: {result.dnsZones.join(", ")}</li>}
          </ul>
        )}
        {renamed.length > 0 && (
          <div className="alert alert-warning alert-stack" style={{ marginTop: 14 }}>
            <p><strong>Change the database host of the application</strong></p>
            <ul className="notice-list">
              {renamed.map((s) => (
                <li key={s.id}>
                  The new customer used the name or the port of the database server {s.previousName}. It is <code className="nowrap">{s.name}</code> on port <code className="nowrap">{s.port}</code> now, not <code className="nowrap">{s.previousName}</code> on port <code className="nowrap">{s.previousPort}</code>.
                </li>
              ))}
            </ul>
          </div>
        )}
      </Modal>
    );
  }

  return (
    <Modal
      wide
      title={`Transfer ${website.name}`}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="transfer-website" className="btn btn-primary" disabled={transfer.busy || !customerId}>Transfer website</button></>}
    >
      <form id="transfer-website" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await transfer.run(website.id, customerId, planId || undefined);
        if (r.ok) setResult(r.value);
      }}>
        <FormError error={transfer.error} shown={["customerId", "planId"]} />
        <p>
          The panel gives the website of {from?.name ?? "its customer"} to a different customer. The website stays on its server. It keeps its domains, its databases, its backups, its cron jobs and its Git source.
        </p>
        <Field label="New customer" error={transfer.error?.fields.customerId}>
          {(p) => (
            <select {...p} className="select" value={customerId} onChange={(e) => { setCustomerId(e.target.value); setPlanId(""); }}>
              {targets.map((c) => <option key={c.id} value={c.id}>{c.name}{c.role === "reseller" ? " · reseller" : ""}</option>)}
            </select>
          )}
        </Field>
        {targets.length === 0 && <p className="muted small">There is no other customer that you control.</p>}
        <Field label="Plan" hint="The plan of the website, of its staging copies and of its previews. The website keeps its plan when the new customer can have it. If not, it gets the plan of the new customer." error={transfer.error?.fields.planId}>
          {(p) => (
            <select {...p} className="select" value={planId} onChange={(e) => setPlanId(e.target.value)}>
              <option value="">Keep the {plan?.name ?? "current"} plan</option>
              {plans.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
            </select>
          )}
        </Field>
        <div className="alert alert-warning alert-stack" style={{ marginTop: 14 }}>
          <p><strong>Before you transfer it</strong></p>
          <ul className="notice-list">
            {goes.copies.length > 0 && <li>These websites go with it: {goes.copies.map((w) => w.name).join(", ")}.</li>}
            {goes.databaseServers.length > 0 && (
              <li>
                {goes.databaseServers.length === 1 ? "The database server" : "The database servers"} {goes.databaseServers.map((s) => s.name).join(", ")} {goes.databaseServers.length === 1 ? "goes" : "go"} with it. No other website can use {goes.databaseServers.length === 1 ? "it" : "them"}. When the new customer uses the name or the port, the panel gives a new one. Then change the database host in the settings of the application.
              </li>
            )}
            {goes.mailDomains.length > 0 && <li>{goes.mailDomains.length === 1 ? "The mail domain goes with it, with its mailboxes and aliases" : "The mail domains go with it, with their mailboxes and aliases"}: {goes.mailDomains.map((d) => d.name).join(", ")}.</li>}
            {goes.dnsZones.length > 0 && <li>{goes.dnsZones.length === 1 ? "The DNS zone goes with it" : "The DNS zones go with it"}: {goes.dnsZones.map((z) => z.name).join(", ")}. A zone at a DNS account of the old customer cannot go.</li>}
            {website.sftp?.enabled && <li>The SFTP keys of the old customer go, and SFTP and the SSH shell go off. The new customer adds its keys.</li>}
            {website.project && <li>The website leaves the project {website.project.name} of the old customer, with its staging copies, its previews and its database servers. It loses the shared variables of the project.</li>}
            <li>The environment variables go with it. Remove the credentials of the old customer first, for example an S3 key. A website with storage, with a secret reference, or with a deploy from a GitHub account of the old customer, cannot go.</li>
            <li>A Git source gets a new webhook and a new deploy key. Give them to the Git host after the transfer. The log forwarders of the old customer go.</li>
            <li>The old customer cannot see the website, its backups or its jobs after the transfer.</li>
          </ul>
        </div>
      </form>
    </Modal>
  );
}
