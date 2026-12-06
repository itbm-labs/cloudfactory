import { useEffect, useId, useRef, useState } from "react";
import { useAction, useLoad, useStore } from "../api/hooks";
import { MAX_SENDERS_PER_REQUEST, addSenderRules, getSenderRules, mailDomainJobRef, removeSenderRule, setCatchAll, sortSenderRules, type MailSenderRule, type SenderAction } from "../api/mailPolicy";
import type { Job, MailAlias, MailDomain, Mailbox, Tone } from "../api/types";
import { Field, FormError, JobRow, Modal, Status, TableWrap } from "../components/ui";

const byAddress = (a: { address: string }, b: { address: string }) => a.address.localeCompare(b.address);

/**
 * The catch-all address of a mail domain. It must be an active mailbox or an active alias of
 * the domain. A forwarder cannot be the catch-all address: it would send spam to other mail
 * servers.
 */
export function CatchAllDialog({ domain, mailboxes, aliases, onClose }: { domain: MailDomain; mailboxes: Mailbox[]; aliases: MailAlias[]; onClose: () => void }) {
  const boxes = mailboxes.filter((m) => m.domainId === domain.id && m.status === "active").sort(byAddress);
  const own = aliases.filter((a) => a.domainId === domain.id && a.kind === "alias" && a.status === "active").sort(byAddress);
  const current = domain.catchAll ?? "";
  // The select also shows an address that is not active now, so that it shows the current value.
  const other = current !== "" && !boxes.some((m) => m.localPart === current) && !own.some((a) => a.localPart === current);
  const [choice, setChoice] = useState(current);
  const save = useAction(setCatchAll);
  return (
    <Modal
      title={`Catch-all address of ${domain.name}`}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="catch-all" className="btn btn-primary" disabled={save.busy}>Save</button></>}
    >
      <form id="catch-all" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if (choice === current) return onClose();
        const r = await save.run(domain.id, choice === "" ? null : choice);
        if (r.ok) onClose();
      }}>
        <p style={{ marginTop: 0 }}>The catch-all address gets the mail for each address of the domain that does not exist. It also gets more spam.</p>
        <FormError error={save.error} shown={["localPart"]} />
        <Field label="Catch-all address" hint="Choose a mailbox or an alias of this domain. Without a catch-all address, the mail server refuses the mail for an address that does not exist." error={save.error?.fields.localPart}>
          {(p) => (
            <select {...p} className="select" value={choice} onChange={(e) => setChoice(e.target.value)}>
              <option value="">No catch-all address</option>
              {other && <option value={current}>{current}@{domain.name}</option>}
              {boxes.length > 0 && (
                <optgroup label="Mailboxes">
                  {boxes.map((m) => <option key={m.id} value={m.localPart}>{m.address}</option>)}
                </optgroup>
              )}
              {own.length > 0 && (
                <optgroup label="Aliases">
                  {own.map((a) => <option key={a.id} value={a.localPart}>{a.address} (to {a.destinations.join(", ")})</option>)}
                </optgroup>
              )}
            </select>
          )}
        </Field>
      </form>
    </Modal>
  );
}

const ACTION: Record<SenderAction, { label: string; tone: Tone; verb: string }> = {
  block: { label: "Block", tone: "danger", verb: "blocks" },
  allow: { label: "Allow", tone: "success", verb: "allows" },
};

/** The senders of the text: one on each line, in lower case, each one time. */
export function parseSenders(text: string): string[] {
  return [...new Set(text.split(/[\s,;]+/).map((s) => s.trim().toLowerCase()).filter(Boolean))];
}

/** A job that sends the policy of the mail domain to the mail server. */
const ofDomain = (j: Job, domain: MailDomain) => j.action === "SetMailDomainPolicy" && j.ref === mailDomainJobRef(domain.id);
const open = (j: Job) => j.state === "queued" || j.state === "running";

/**
 * The sender rules of a mail domain, or of one mailbox of the domain. A rule blocks the mail of
 * a sender, or lets it pass the spam filter. A rule of a mailbox comes before a rule of the
 * domain. The dialog reads the rules from the API each time.
 */
export function SenderRulesDialog({ domain, mailbox, onClose }: { domain: MailDomain; mailbox?: Mailbox; onClose: () => void }) {
  const state = useStore();
  const load = useLoad(() => getSenderRules(domain.id), [domain.id]);
  const remove = useAction(removeSenderRule);
  const all = load.data ?? [];
  const rules = mailbox ? all.filter((r) => r.mailboxId === mailbox.id) : all;
  const domainRules = mailbox ? all.filter((r) => r.mailboxId === null) : [];
  // The jobs of the store are in order, the newest first. The API refuses a change while a job is open.
  const last = state.jobs.find((j) => ofDomain(j, domain));
  const busy = !!last && open(last);
  // When a job fails, the panel removes the new rules again and adds the removed rules again.
  // The list loads again when a job ends, so that it shows the rules of the mail server.
  const wasBusy = useRef(busy);
  const { reload } = load;
  useEffect(() => {
    if (wasBusy.current && !busy) reload();
    wasBusy.current = busy;
  }, [busy, reload]);
  const removeRule = async (r: MailSenderRule) => {
    const result = await remove.run(r.id);
    if (result.ok) load.set((load.data ?? []).filter((x) => x.id !== r.id));
  };
  return (
    <Modal title={`Sender rules of ${mailbox?.address ?? domain.name}`} onClose={onClose} wide footer={<button type="button" className="btn" onClick={onClose}>Close</button>}>
      <p style={{ marginTop: 0 }}>
        {mailbox
          ? <>A sender rule blocks the mail of a sender, or lets it pass the spam filter. A block rule is for the address {mailbox.address}, also with a tag, for example {mailbox.localPart}+news@{domain.name}. It is not for the mail to its aliases or to the catch-all address. An allow rule is also for the mail that comes to the mailbox through an alias or the catch-all address. A rule of the mailbox comes before a rule of the domain.</>
          : <>A sender rule blocks the mail of a sender, or lets it pass the spam filter. These rules are for all addresses of {domain.name}. A rule of a mailbox comes before a rule of the domain. To add a rule for one mailbox, open the sender rules of the mailbox.</>}
      </p>
      {last && (busy || last.state === "failed") && <ul className="job-list"><JobRow job={last} /></ul>}
      {busy && <p className="muted small" role="status">The mail server gets the change now. You can make the next change when it is complete.</p>}
      <FormError error={remove.error} />
      {load.error && <FormError error={load.error} />}
      {!load.data && !load.error && <p className="muted" role="status">The panel reads the sender rules…</p>}
      {load.data && (
        <TableWrap>
          <table aria-label={mailbox ? `Sender rules of ${mailbox.address}` : `Sender rules of ${domain.name}`}>
            <thead>
              <tr>
                <th scope="col">Sender</th>
                {!mailbox && <th scope="col">For</th>}
                <th scope="col">Action</th>
                <th scope="col"><span className="visually-hidden">Actions</span></th>
              </tr>
            </thead>
            <tbody>
              {rules.map((r) => (
                <tr key={r.id}>
                  <td><SenderText sender={r.sender} /></td>
                  {!mailbox && <td>{r.mailboxId === null ? "All addresses" : r.address}</td>}
                  <td><Status tone={ACTION[r.action].tone}>{ACTION[r.action].label}</Status></td>
                  <td className="cell-actions">
                    <button type="button" className="btn btn-sm btn-ghost" disabled={busy || remove.busy} onClick={() => void removeRule(r)}
                      aria-label={`Remove the rule that ${ACTION[r.action].verb} ${r.sender}${r.mailboxId === null ? "" : ` for ${r.address}`}`}>Remove</button>
                  </td>
                </tr>
              ))}
              {rules.length === 0 && <tr><td colSpan={mailbox ? 3 : 4} className="muted">{mailbox ? "This mailbox has no sender rules." : "This domain has no sender rules."}</td></tr>}
            </tbody>
          </table>
        </TableWrap>
      )}
      {mailbox && domainRules.length > 0 && (
        <section aria-label={`Sender rules of ${domain.name}`} style={{ marginTop: 14 }}>
          <p>
            {domainRules.length === 1 ? "1 rule" : `${domainRules.length} rules`} of the domain {domain.name} also {domainRules.length === 1 ? "applies" : "apply"} to this mailbox. Change them in the sender rules of the domain.
          </p>
          <ul className="plain-list">
            {domainRules.map((r) => <li key={r.id}><Status tone={ACTION[r.action].tone}>{ACTION[r.action].label}</Status> <SenderText sender={r.sender} /></li>)}
          </ul>
        </section>
      )}
      <AddRulesForm domain={domain} mailbox={mailbox} disabled={busy} onAdded={(added) => load.set(sortSenderRules([...(load.data ?? []), ...added]))} />
    </Modal>
  );
}

function SenderText({ sender }: { sender: string }) {
  return sender.startsWith("@")
    ? <><code>{sender}</code> <span className="muted small">all addresses of {sender.slice(1)}</span></>
    : <code>{sender}</code>;
}

function AddRulesForm({ domain, mailbox, disabled, onAdded }: { domain: MailDomain; mailbox?: Mailbox; disabled: boolean; onAdded: (rules: MailSenderRule[]) => void }) {
  const [text, setText] = useState("");
  const [action, setAction] = useState<SenderAction>("block");
  // The senders of the last request: an error of the API names a sender by its position.
  const [sent, setSent] = useState<string[]>([]);
  const add = useAction(addSenderRules);
  const name = useId();
  const senders = parseSenders(text);
  const fields = add.error?.fields ?? {};
  const keys = Object.keys(fields).filter((k) => k === "senders" || k.startsWith("senders."));
  const senderError = keys
    .sort((a, b) => (a === "senders" ? -1 : b === "senders" ? 1 : +a.slice(8) - +b.slice(8)))
    .map((k) => {
      const sender = k === "senders" ? undefined : sent[+k.slice(8)];
      // The message of a duplicate names the sender: "There is a rule for news@shop.example already."
      return sender && !fields[k].includes(`for ${sender} `) ? `${sender}: ${fields[k]}` : fields[k];
    })
    .join(" ");
  return (
    <form noValidate aria-label="Add sender rules" style={{ marginTop: 18 }} onSubmit={async (e) => {
      e.preventDefault();
      if (senders.length === 0) return;
      setSent(senders);
      const r = await add.run(domain.id, { senders, action, mailboxId: mailbox?.id ?? null });
      if (!r.ok) return;
      setText("");
      onAdded(r.value);
    }}>
      <h3 style={{ marginBottom: 10 }}>Add rules</h3>
      <FormError error={add.error} shown={keys} />
      <Field label="Senders" hint={<>One mail address on each line, for example <code>news@shop.example</code>. For all addresses of a domain, type @ and the domain, for example <code>@shop.example</code>. You can add {MAX_SENDERS_PER_REQUEST} senders in one step.</>} error={senderError || undefined}>
        {(p) => <textarea {...p} className="input" rows={3} value={text} onChange={(e) => setText(e.target.value)} autoCapitalize="none" spellCheck={false} placeholder="news@shop.example" />}
      </Field>
      <fieldset className="radio-cards" style={{ marginTop: 14 }}>
        <legend>Action</legend>
        <label className="radio-card">
          <input type="radio" name={name} checked={action === "block"} onChange={() => setAction("block")} />
          <span><strong>Block</strong><span>The mail server refuses the mail of these senders.</span></span>
        </label>
        <label className="radio-card">
          <input type="radio" name={name} checked={action === "allow"} onChange={() => setAction("allow")} />
          <span><strong>Allow</strong><span>The spam filter does not check the mail of these senders. It never goes to the junk folder.</span></span>
        </label>
      </fieldset>
      {action === "allow" && (
        <div className="alert alert-warning" role="note" style={{ marginTop: 12 }}>
          <p>Other mail servers can send a false sender address. Add an allow rule only for a sender that you trust.</p>
        </div>
      )}
      <button type="submit" className="btn btn-primary" style={{ marginTop: 14 }} disabled={disabled || add.busy || senders.length === 0}>Add rules</button>
    </form>
  );
}
