import { useId, useState } from "react";
import { MAX_TEMPLATE_RECORDS, readDnsTemplate, saveDnsTemplate, type DnsTemplate, type DnsTemplateRecord, type DnsTemplateScope } from "../api/dnsTemplates";
import { useAction, useLoad } from "../api/hooks";
import type { DnsRecordType } from "../api/types";
import { Card, Field, FormError, Modal, RowMenu, TableWrap } from "../components/ui";
import { DNS_PRIORITY_TYPES, DNS_RECORD_TYPES, ttlText } from "../lib/labels";
import { firstPriority, priorityText, PROXY_TYPES, TTLS, VALUE_HELP } from "./DnsPage";

/** The examples in the value field of a type that usually has a variable. */
const PLACEHOLDERS: Partial<Record<DnsRecordType, string>> = { A: "{ipv4}", AAAA: "{ipv6}", CNAME: "{domain}", MX: "{mailHost}" };

/**
 * The DNS template of a brand: the records that the panel adds to each new DNS zone. An
 * administrator changes the default template in Settings. A reseller changes the template of its
 * brand on the Brand page. The user changes the list, and then saves the whole list.
 */
export function DnsTemplateCard({ scope }: { scope: DnsTemplateScope }) {
  const load = useLoad(() => readDnsTemplate(scope), [scope]);
  const [done, setDone] = useState(false);
  if (!load.data) {
    return (
      <Card title="DNS template">
        <div className="card-body">{load.error ? <FormError error={load.error} /> : <p className="muted">Loading…</p>}</div>
      </Card>
    );
  }
  // The form starts again with the saved records after each save.
  return <TemplateForm key={load.data.updatedAt ?? "none"} scope={scope} saved={load.data} done={done} onSaved={(t) => { setDone(true); load.set(t); }} />;
}

function TemplateForm({ scope, saved, done, onSaved }: { scope: DnsTemplateScope; saved: DnsTemplate; done: boolean; onSaved: (t: DnsTemplate) => void }) {
  const [records, setRecords] = useState<DnsTemplateRecord[]>(saved.records);
  const [editing, setEditing] = useState<number | "new" | null>(null);
  const save = useAction(async () => onSaved(await saveDnsTemplate(scope, records)));
  const changed = JSON.stringify(records) !== JSON.stringify(saved.records);
  // The API gives the index of the record in each field, for example records.3.value.
  const errors = save.error?.fields ?? {};
  const rowErrors = (i: number) => Object.entries(errors).filter(([k]) => k.startsWith(`records.${i}.`)).map(([, m]) => m);
  const change = (next: DnsTemplateRecord[]) => { save.clear(); setRecords(next); };
  const mailHost = saved.variables.mailHost;
  const full = records.length >= MAX_TEMPLATE_RECORDS;

  return (
    <Card title="DNS template" actions={<button type="button" className="btn btn-sm" disabled={full} onClick={() => setEditing("new")}>Add record</button>}>
      <div className="card-body" style={{ paddingBottom: 12 }}>
        <p className="muted">
          {scope === "default"
            ? "The panel adds these records to each new DNS zone, for example the mail records of your brand. A reseller can set its own template: its zones and the zones of its customers then get that template."
            : "The panel adds these records to each new DNS zone of you and your customers, for example your MX and SPF records."}
          {" "}The customer can change or remove the records later. When the customer copies the records of a DNS provider to a new zone, the zone does not get the template.
        </p>
        {scope === "reseller" && records.length === 0 && !!saved.fallbackRecords && (
          <p className="muted" style={{ marginTop: 8 }}>You have no template. New zones get the {saved.fallbackRecords} {saved.fallbackRecords === 1 ? "record" : "records"} of the template of your provider.</p>
        )}
        <FormError error={save.error} shown={Object.keys(errors).filter((k) => /^records\.\d+\./.test(k))} />
      </div>
      <TableWrap>
        <table>
          <caption className="visually-hidden">Records of the DNS template</caption>
          <thead><tr><th scope="col">#</th><th scope="col">Name</th><th scope="col">Type</th><th scope="col">Value</th><th scope="col">TTL</th><th scope="col">Proxy</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
            {records.map((r, i) => (
              <tr key={`${i}-${r.type}-${r.name}-${r.value}`}>
                {/* The messages of the panel give the number of a record, from 1. */}
                <td className="muted nowrap">{i + 1}</td>
                <td><code>{r.name}</code></td>
                <td><span className="tag">{r.type}</span></td>
                <td style={{ maxWidth: 440, overflowWrap: "anywhere" }}>
                  <code>{r.value}</code>
                  {r.priority !== null && <span className="cell-sub">{priorityText({ type: r.type, priority: r.priority })}</span>}
                  {rowErrors(i).map((m) => <span key={m} className="cell-sub text-danger" role="alert">{m}</span>)}
                </td>
                <td className="nowrap">{ttlText(r.ttl)}</td>
                <td>{PROXY_TYPES.includes(r.type) ? (r.proxied ? "On" : "Off") : "–"}</td>
                <td className="cell-actions">
                  <RowMenu label={`Actions for the ${r.type} record ${r.name}`} actions={[
                    { label: "Change", onSelect: () => setEditing(i) },
                    { label: "Remove", danger: true, onSelect: () => change(records.filter((_, j) => j !== i)) },
                  ]} />
                </td>
              </tr>
            ))}
            {records.length === 0 && <tr><td colSpan={7} className="muted">No records.</td></tr>}
          </tbody>
        </table>
      </TableWrap>
      <div className="card-body">
        <h3 className="small" style={{ marginBottom: 6 }}>Variables</h3>
        <p className="muted small">The name and the value of a record can have these variables. The panel puts the values of the new zone in their place.</p>
        <ul className="muted small" style={{ margin: "6px 0 0 20px" }}>
          <li><code>{"{domain}"}</code>: the name of the zone, for example <code>example.com</code>.</li>
          <li>
            <code>{"{ipv4}"}</code> and <code>{"{ipv6}"}</code>: the public addresses of the server of the first website with a domain in the zone. The zone gets one record for each address.
            Thus do not use them in an SPF record, because a domain can have only one SPF record. Use the mechanism <code>a</code> or <code>mx</code> in the SPF record.
          </li>
          <li>
            <code>{"{mailHost}"}</code>: the mail host name of the brand of the customer, else the host name of the mail server.
            {mailHost && <> Now: <code>{mailHost}</code>.</>}
          </li>
        </ul>
        <p className="muted small" style={{ marginTop: 8 }}>
          For example, the record <code>@ MX 10 {"{mailHost}"}</code> gives <code>example.com. MX 10 {mailHost ?? "mail.example.net"}.</code> in the zone <code>example.com</code>.
          The zone does not get a record with a variable that has no value, or a record that it cannot take, for example a CNAME record for the name of a website. The panel shows these records when it makes the zone.
        </p>
        <div className="btn-group" style={{ marginTop: 14, alignItems: "center" }}>
          <button type="button" className="btn btn-primary" disabled={save.busy || !changed} onClick={() => void save.run()}>{save.busy ? "Saving…" : "Save template"}</button>
          {changed && <span className="muted">You have changes that are not saved.</span>}
          {done && !changed && <span role="status" className="muted">Saved.</span>}
        </div>
      </div>
      {editing !== null && (
        <TemplateRecordDialog
          record={editing === "new" ? undefined : records[editing]}
          onClose={() => setEditing(null)}
          onSave={(r) => {
            change(editing === "new" ? [...records, r] : records.map((x, j) => (j === editing ? r : x)));
            setEditing(null);
          }}
        />
      )}
    </Card>
  );
}

/** Adds a record to the list, or changes a record of the list. The panel checks the records when the user saves the template. */
function TemplateRecordDialog({ record, onClose, onSave }: { record?: DnsTemplateRecord; onClose: () => void; onSave: (r: DnsTemplateRecord) => void }) {
  const [type, setType] = useState<DnsRecordType>(record?.type ?? "A");
  const [name, setName] = useState(record?.name ?? "");
  const [value, setValue] = useState(record?.value ?? "");
  const [ttl, setTtl] = useState(record?.ttl ?? 3600);
  const [priority, setPriority] = useState(record?.priority != null ? String(record.priority) : firstPriority(record?.type ?? "A"));
  const [proxied, setProxied] = useState(record?.proxied ?? false);
  const [error, setError] = useState<string | null>(null);
  const [priorityError, setPriorityError] = useState<string | null>(null);
  const help = VALUE_HELP[type];
  const withPriority = DNS_PRIORITY_TYPES.includes(type);
  const proxy = PROXY_TYPES.includes(type);
  const ttls = TTLS.includes(ttl) ? TTLS : [...TTLS, ttl].sort((a, b) => a - b);
  const proxyHint = useId();

  return (
    <Modal
      wide
      title={record ? `Change the ${record.type} record ${record.name}` : "Add a record to the template"}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="dns-template-record" className="btn btn-primary">{record ? "Change record" : "Add record"}</button></>}
    >
      <form id="dns-template-record" noValidate onSubmit={(e) => {
        e.preventDefault();
        if (value.trim() === "") {
          setError("Enter a value.");
          return;
        }
        const prioText = priority.trim();
        if (withPriority && (!/^[0-9]{1,5}$/.test(prioText) || Number(prioText) > 65535)) {
          setPriorityError("Enter a whole number from 0 to 65535.");
          return;
        }
        onSave({ name: name.trim() || "@", type, ttl, value: value.trim(), priority: withPriority ? Number(prioText) : null, proxied: proxy && proxied ? true : null });
      }}>
        <p className="muted" style={{ marginBottom: 12 }}>The panel checks the record when you save the template.</p>
        <div className="form-row">
          <Field label="Type">
            {(p) => (
              <select {...p} className="select" value={type} onChange={(e) => {
                const next = e.target.value as DnsRecordType;
                if (priority === firstPriority(type)) setPriority(firstPriority(next));
                setPriorityError(null);
                setType(next);
              }}>
                {DNS_RECORD_TYPES.map((t) => <option key={t} value={t}>{t}</option>)}
              </select>
            )}
          </Field>
          <Field label="Name" hint={<>Empty or <code>@</code> for the domain itself. For example <code>www</code>.</>}>
            {(p) => <input {...p} className="input mono" value={name} onChange={(e) => setName(e.target.value)} placeholder="@" autoCapitalize="none" spellCheck={false} />}
          </Field>
        </div>
        <div style={{ marginTop: 14 }}>
          <Field label={help.label} hint={`${help.hint} The value can have the variables {domain}, {ipv4}, {ipv6} and {mailHost}.`} error={error ?? undefined}>
            {(p) => type === "TXT"
              ? <textarea {...p} className="input mono" rows={3} value={value} onChange={(e) => { setError(null); setValue(e.target.value); }} placeholder={help.placeholder} spellCheck={false} />
              : <input {...p} className="input mono" value={value} onChange={(e) => { setError(null); setValue(e.target.value); }} placeholder={PLACEHOLDERS[type] ?? help.placeholder} autoCapitalize="none" spellCheck={false} />}
          </Field>
        </div>
        <div className="form-row" style={{ marginTop: 14 }}>
          {withPriority && (
            <Field label="Priority" hint="A lower number comes first." error={priorityError ?? undefined}>
              {(p) => <input {...p} className="input" type="number" min={0} max={65535} value={priority} onChange={(e) => { setPriorityError(null); setPriority(e.target.value); }} />}
            </Field>
          )}
          <Field label="TTL" hint="The time that a resolver keeps the record.">
            {(p) => (
              <select {...p} className="select" value={ttl} onChange={(e) => setTtl(+e.target.value)}>
                {ttls.map((t) => <option key={t} value={t}>{ttlText(t)}</option>)}
              </select>
            )}
          </Field>
        </div>
        {proxy && (
          <>
            <label className="check" style={{ marginTop: 14 }}><input type="checkbox" aria-describedby={proxyHint} checked={proxied} onChange={(e) => setProxied(e.target.checked)} />Use the proxy of the DNS provider</label>
            <p id={proxyHint} className="muted small" style={{ marginTop: 0 }}>Only for a zone at a DNS provider with a proxy, for example Cloudflare. A zone on the name servers of the panel does not use this setting.</p>
          </>
        )}
      </form>
    </Modal>
  );
}
