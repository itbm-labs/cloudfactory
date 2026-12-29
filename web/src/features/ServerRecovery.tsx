import { useEffect, useState } from "react";
import { useAction, useLoad, useStore } from "../api/hooks";
import { getServerRecovery, type MailboxPassword, type RecoveryPlan, recoverServer, type RecoveryStep, retryServerRecovery, type ServerRecovery } from "../api/serverRecovery";
import type { Server } from "../api/types";
import { Card, Field, FormError, Modal, Status, TableWrap } from "../components/ui";
import { CopyField } from "../pages/website/AccessTab";
import { clockTime, shortDate } from "../lib/format";

/** The time between two reads of the recovery while it runs. */
const RECOVERY_POLL_MS = 5000;

const STEP: Record<RecoveryStep, string> = {
  databaseServers: "Making the database servers",
  websites: "Making the websites",
  databases: "Making the databases",
  users: "Making the database users",
  data: "Restoring the files and the databases",
  settings: "Restoring the cron jobs and SFTP access",
  mailDomains: "Making the mail domains",
  mailboxes: "Making the mailboxes and the aliases",
  messages: "Restoring the messages",
};

const at = (iso: string) => `${shortDate(iso)} ${clockTime(iso)}`;
const count = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

/** The parts of a plan, for example "6 websites, 3 database servers". A part with none is not in the text. */
const parts = (plan: RecoveryPlan) =>
  [count(plan.websites.length, "website", "websites"), count(plan.databaseServers.length, "database server", "database servers"), count(plan.mailDomains.length, "mail domain", "mail domains")]
    .filter((t) => !t.startsWith("0 ")).join(", ") || "no websites, database servers or mail domains";

/**
 * G04: an administrator recovers a server that is offline and does not come back. The panel
 * makes its websites, database servers and mail domains again on different servers, from the
 * newest backups. The card shows each step while the recovery runs.
 */
export function ServerRecoveryCard({ server }: { server: Server }) {
  const load = useLoad(() => getServerRecovery(server.id), [server.id, server.state]);
  const { reload, set } = load;
  const recovery = load.data?.recovery ?? null;
  const plan = load.data?.plan ?? null;
  const running = recovery?.state === "running";
  useEffect(() => {
    if (!running) return;
    const timer = setInterval(reload, RECOVERY_POLL_MS);
    return () => clearInterval(timer);
  }, [running, reload]);
  // The dialog keeps the plan: it shows the passwords after the start.
  const [open, setOpen] = useState<RecoveryPlan | null>(null);
  const retry = useAction(async () => set({ plan: null, recovery: await retryServerRecovery(server.id) }));
  const dialog = open && <RecoverDialog server={server} plan={open} onClose={() => setOpen(null)} onStarted={(r) => set({ plan: null, recovery: r })} />;
  if (!load.data) {
    return (
      <>
        {load.error ? <FormError error={load.error} /> : null}
        {dialog}
      </>
    );
  }
  return (
    <Card title="Recover this server">
      <div className="card-body stack-tight">
        <FormError error={retry.error ?? load.error} />
        {recovery ? <RecoveryState recovery={recovery} busy={retry.busy} onRetry={() => void retry.run()} /> : plan && (
          <>
            <p>
              If this server does not come back, recover it onto different servers. The panel makes its parts again from their newest backups:{" "}
              {parts(plan)}.
              The changes after the newest backups are lost.
            </p>
            <p><button type="button" className="btn btn-danger" onClick={() => setOpen(plan)}>Recover the server…</button></p>
          </>
        )}
      </div>
      {dialog}
    </Card>
  );
}

function RecoveryState({ recovery: r, busy, onRetry }: { recovery: ServerRecovery; busy: boolean; onRetry: () => void }) {
  const where = [r.targetServerName && `the websites and the database servers are on ${r.targetServerName}`, r.mailServerName && `the mail domains are on ${r.mailServerName}`].filter(Boolean).join(", and ");
  return (
    <>
      {r.state === "running" && r.step && (
        <div role="status">
          <p><Status tone="info">Recovering</Status></p>
          <p style={{ marginTop: 8 }}>Step {r.steps.indexOf(r.step) + 1} of {r.steps.length}: {STEP[r.step]}. Now {where}.</p>
        </div>
      )}
      {r.state === "failed" && (
        <div role="alert">
          <p><Status tone="danger">Recovery failed</Status></p>
          <p style={{ marginTop: 8, overflowWrap: "anywhere" }}>{r.step ? `${STEP[r.step]}: ` : ""}{r.error}</p>
          <p style={{ marginTop: 8 }}><button type="button" className="btn" disabled={busy} onClick={onRetry}>Try again</button></p>
        </div>
      )}
      {r.state === "complete" && (
        <div role="status">
          <p><Status tone="success">Recovered</Status></p>
          <p style={{ marginTop: 8 }}>
            The recovery is complete{r.finishedAt ? ` (${at(r.finishedAt)})` : ""}: {where}. Make sure that the DNS records of each domain at other DNS providers have the
            addresses of the new servers. When the new servers have backups of all parts, you can remove this server.
          </p>
        </div>
      )}
      {r.notes.length > 0 && (
        <div className="alert alert-warning alert-stack">
          {r.notes.map((n) => <p key={n}>{n}</p>)}
        </div>
      )}
    </>
  );
}

function RecoverDialog({ server, plan, onClose, onStarted }: { server: Server; plan: RecoveryPlan; onClose: () => void; onStarted: (r: ServerRecovery) => void }) {
  const servers = useStore().servers.filter((s) => s.id !== server.id && s.state === "healthy");
  const targets = servers.filter((s) => s.roles.includes("web"));
  const mailServers = servers.filter((s) => s.mail?.status === "running");
  const needsMail = plan.mailDomains.length > 0 && !plan.mailCluster;
  const [targetId, setTargetId] = useState(targets[0]?.id ?? "");
  const [mailId, setMailId] = useState(mailServers[0]?.id ?? "");
  const [sure, setSure] = useState(false);
  const [passwords, setPasswords] = useState<MailboxPassword[] | null>(null);
  const start = useAction(async () => {
    const r = await recoverServer(server.id, targetId, needsMail ? mailId : null);
    setPasswords(r.mailboxPasswords);
    onStarted(r.recovery);
  });
  const missing = plan.websites.filter((w) => !w.backupAt);
  return (
    <Modal
      title={`Recover ${server.name}`}
      onClose={onClose}
      wide
      footer={passwords
        ? <button type="button" className="btn btn-primary" onClick={onClose}>{passwords.length > 0 ? "I copied the passwords" : "Close"}</button>
        : <><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={!sure || !targetId || (needsMail && !mailId) || start.busy} onClick={() => void start.run()}>Recover server</button></>}
    >
      {passwords ? (
        <div role="status" className="stack-tight">
          <p><Status tone="success">The recovery started</Status></p>
          <p>The card on the server page shows each step. The panel makes the parts of the server again in this sequence: the database servers, the websites, the data, and then the mail.</p>
          {passwords.length > 0 && (
            <>
              <p><strong>Each mailbox has a new password.</strong> The panel shows the passwords only now. Copy them and give them to the users of the mailboxes.</p>
              <TableWrap>
                <table>
                  <thead><tr><th scope="col">Mailbox</th><th scope="col">New password</th></tr></thead>
                  <tbody>
                    {passwords.map((p) => <tr key={p.address}><td>{p.address}</td><td><CopyField value={p.password} label={`Password of ${p.address}`} /></td></tr>)}
                  </tbody>
                </table>
              </TableWrap>
            </>
          )}
        </div>
      ) : (
        <div className="stack-tight">
          <p>
            The panel moves the parts of {server.name} to the servers that you select, and makes them again from the newest backups in the repository of {server.name}.
            The changes after the newest backups are lost.
          </p>
          <Field label="Server for the websites and the database servers" hint="A healthy server with the web role.">
            {(p) => (
              <select {...p} className="select" value={targetId} onChange={(e) => setTargetId(e.target.value)}>
                {targets.length === 0 && <option value="">No server is available</option>}
                {targets.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
              </select>
            )}
          </Field>
          {needsMail && (
            <Field label="Server for the mail domains" hint="A healthy server with email. Each mailbox gets a new password.">
              {(p) => (
                <select {...p} className="select" value={mailId} onChange={(e) => setMailId(e.target.value)}>
                  {mailServers.length === 0 && <option value="">No server is available</option>}
                  {mailServers.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                </select>
              )}
            </Field>
          )}
          {plan.mailCluster && <p className="muted">This server is a member of a mail cluster. Its mail stays on the other members of the cluster.</p>}
          {plan.websites.length > 0 && (
            <TableWrap>
              <table>
                <thead><tr><th scope="col">Website</th><th scope="col">Newest backup</th></tr></thead>
                <tbody>
                  {plan.websites.map((w) => <tr key={w.id}><td>{w.name}</td><td>{w.backupAt ? at(w.backupAt) : <Status tone="warning">No backup</Status>}</td></tr>)}
                </tbody>
              </table>
            </TableWrap>
          )}
          {missing.length > 0 && <p className="muted">A website with no backup comes back with no files.</p>}
          <div className="alert alert-warning alert-stack">
            <p>
              <strong>The recovery cannot be undone.</strong> First the panel fences {server.name}: its agent cannot report again, and its open jobs fail. If the server comes
              back, it does not serve the old data. To use it again, install it again and join it as a new server.
            </p>
          </div>
          <label className="check">
            <input type="checkbox" checked={sure} onChange={(e) => setSure(e.target.checked)} />
            <span>{server.name} does not come back. Recover it onto the servers that I selected.</span>
          </label>
          {/* The error is next to the button: a long dialog shows its end. */}
          <FormError error={start.error} />
        </div>
      )}
    </Modal>
  );
}
