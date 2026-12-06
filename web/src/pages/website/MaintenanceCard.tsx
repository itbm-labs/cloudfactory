import { useState } from "react";
import { useAction, useLoad, useStore } from "../../api/hooks";
import { MAX_MESSAGE, readMaintenance, readMaintenancePage, setMaintenance, type MaintenanceChange, type WebsiteMaintenance } from "../../api/edge";
import type { ApiError } from "../../api/store";
import type { Website } from "../../api/types";
import { Card, Field, FormError, JobRow, Status } from "../../components/ui";
import { PagePreview } from "../../features/EdgePages";
import { relativeTime } from "../../lib/format";
import { jobActive } from "../../lib/labels";

/** The titles of the jobs that apply a change (MaintenanceController::update). */
const JOB_TITLES = ["Set maintenance mode", "Turn off maintenance mode", "Set the pages of the website"];

/** The values in a text field: one on each line, or with commas or spaces between them. */
const valuesOf = (text: string) => text.split(/[\s,]+/).filter(Boolean);

/** The message of the API for the list of addresses. A message for one value starts with that value. */
function allowError(error: ApiError | null, values: string[]): string | undefined {
  const hit = Object.keys(error?.fields ?? {}).find((k) => k === "allow" || k.startsWith("allow."));
  if (!error || !hit) return undefined;
  const value = values[Number(hit.slice(6))];
  return hit !== "allow" && value !== undefined ? `${value}: ${error.fields[hit]}` : error.fields[hit];
}

/**
 * The maintenance mode of a website. The edge proxy gives the maintenance page with the status
 * 503 to each visitor, and the allowed addresses see the website. The website does not restart.
 * Only a public website has a maintenance mode.
 */
export function MaintenanceCard({ website }: { website: Website }) {
  const id = website.id;
  const load = useLoad(() => readMaintenance(id), [id]);
  if (website.kind !== "public") return null;
  if (!load.data) {
    return (
      <Card title="Maintenance mode">
        <div className="card-body">{load.error ? <FormError error={load.error} /> : <p className="muted">Loading…</p>}</div>
      </Card>
    );
  }
  const { maintenance, yourAddress } = load.data;
  return <MaintenanceForm key={JSON.stringify(maintenance)} website={website} maintenance={maintenance} yourAddress={yourAddress} onSaved={(m) => load.set({ maintenance: m, yourAddress })} />;
}

function MaintenanceForm({ website, maintenance, yourAddress, onSaved }: {
  website: Website;
  maintenance: WebsiteMaintenance;
  yourAddress: string;
  onSaved: (m: WebsiteMaintenance) => void;
}) {
  const state = useStore();
  const id = website.id;
  const [allow, setAllow] = useState(maintenance.allow.join("\n"));
  const [message, setMessage] = useState(maintenance.message ?? "");
  const [preview, setPreview] = useState(false);
  const allowValues = valuesOf(allow);
  const save = useAction((change: MaintenanceChange) => setMaintenance(id, { allow: allowValues, message: message.trim() || null, ...change }).then(onSaved));
  const last = state.jobs.find((j) => j.websiteId === id && JOB_TITLES.includes(j.title));
  const suspended = state.customers.find((c) => c.id === website.customerId)?.suspended ?? false;
  const on = maintenance.enabled;
  const mine = allowValues.includes(yourAddress);

  return (
    <Card title="Maintenance mode" actions={on ? <Status tone="warning">On</Status> : <Status tone="neutral">Off</Status>}>
      <form className="card-body" noValidate onSubmit={(e) => { e.preventDefault(); void save.run({}); }}>
        <FormError error={save.error} shown={["allow", "message"].filter((k) => Object.keys(save.error?.fields ?? {}).some((f) => f === k || f.startsWith(`${k}.`)))} />
        <p className="muted" style={{ marginBottom: 14 }}>
          {on
            ? <>{maintenance.since && <>Maintenance mode started <time dateTime={maintenance.since} title={maintenance.since}>{relativeTime(maintenance.since)}</time>. </>}The visitors see the maintenance page, and the allowed addresses see the website.</>
            : "Show a maintenance page to the visitors while you change the website. The allowed addresses see the website. The website does not restart."}
        </p>
        <Field label="Allowed addresses" hint={<>One on each line, for example 203.0.113.7 or 203.0.113.0/24. {!mine && <button type="button" className="btn-link" style={{ padding: 0, minHeight: 0 }} onClick={() => setAllow([...allowValues, yourAddress].join("\n"))}>Allow my address ({yourAddress})</button>}</>} error={allowError(save.error, allowValues)}>
          {(p) => <textarea {...p} className="textarea" rows={3} value={allow} onChange={(e) => setAllow(e.target.value)} spellCheck={false} autoCapitalize="none" />}
        </Field>
        <Field label="Message" hint="Plain text. An empty line starts a new paragraph. Leave it empty to use the message of the brand." error={save.error?.fields.message}>
          {(p) => <textarea {...p} className="textarea" rows={3} maxLength={MAX_MESSAGE} value={message} onChange={(e) => setMessage(e.target.value)} />}
        </Field>
        <p className="muted small" style={{ marginTop: 12 }}>
          The edge proxy answers with the status 503 and the header Retry-After, so search engines keep the pages of the website. The protection of the website applies to the allowed addresses.
        </p>
        {last && (jobActive(last) || last.state === "failed") && <ul className="job-list" style={{ marginTop: 12 }}><JobRow job={last} /></ul>}
        <div style={{ display: "flex", flexWrap: "wrap", gap: 8, marginTop: 14 }}>
          {on ? (
            <>
              <button type="submit" className="btn btn-primary" disabled={save.busy || suspended}>{save.busy ? "Saving…" : "Save changes"}</button>
              <button type="button" className="btn" disabled={save.busy || suspended} onClick={() => void save.run({ enabled: false })}>Turn off maintenance mode</button>
            </>
          ) : (
            <button type="button" className="btn btn-primary" disabled={save.busy || suspended} onClick={() => void save.run({ enabled: true })}>{save.busy ? "Saving…" : "Turn on maintenance mode"}</button>
          )}
          <button type="button" className="btn" onClick={() => setPreview(true)}>Preview the page</button>
        </div>
        {suspended && <p className="muted small" style={{ marginTop: 10 }}>The customer is suspended. Lift the suspension before you change the maintenance mode.</p>}
      </form>
      {preview && <PagePreview title="Maintenance page" load={() => readMaintenancePage(id, message)} onClose={() => setPreview(false)} />}
    </Card>
  );
}
