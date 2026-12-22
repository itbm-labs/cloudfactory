import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { type DeletedMailbox, type DeletedWebsite, listDeletedMailboxes, listDeletedWebsites, restoreDeletedMailbox, restoreDeletedWebsite, type RestoreStep } from "../api/deletedItems";
import { useAction, useLoad, useStore } from "../api/hooks";
import { inContext } from "../api/selectors";
import { LoadError } from "../components/NotLoaded";
import { Card, FormError, Modal, Status, TableWrap } from "../components/ui";
import { CopyField } from "../pages/website/AccessTab";
import { clockTime, longDate, relativeTime, shortDate } from "../lib/format";

/** The time between two reads of the list while a restore runs. */
const RESTORE_POLL_MS = 5000;

const STEP: Record<RestoreStep, string> = {
  website: "Making the website",
  databases: "Making the databases",
  users: "Making the database users",
  data: "Restoring the files and the databases",
  settings: "Restoring the cron jobs and SFTP access",
};

const STEPS = Object.keys(STEP) as RestoreStep[];

const STACK = { display: "grid", gap: 4, justifyItems: "start" } as const;

/** The user can see the backups. A team member with a list of websites cannot. */
function useAllowed() {
  const user = useStore().session.user;
  return !user.limitedWebsites && user.scopes.includes("backups:read");
}

const at = (iso: string) => `${shortDate(iso)} ${clockTime(iso)}`;

/** The text for a user who cannot restore: the plan of an owner does not include it. */
const NOT_ON_PLAN = "Your plan does not include restores. Ask your provider to restore it.";

/**
 * G15: the websites that the panel removed while their backups stay. A restore makes the
 * website again with its newest backup. The list loads again while a restore runs.
 */
export function DeletedWebsitesCard() {
  const state = useStore();
  const allowed = useAllowed();
  const load = useLoad(() => (allowed ? listDeletedWebsites() : Promise.resolve([])), [allowed]);
  const rows = (load.data ?? []).filter((d) => inContext(state, d.customerId));
  const running = rows.some((d) => d.restore && !d.restore.error);
  const { reload } = load;
  useEffect(() => {
    if (!running) return;
    const timer = setInterval(reload, RESTORE_POLL_MS);
    return () => clearInterval(timer);
  }, [running, reload]);
  const [open, setOpen] = useState<DeletedWebsite | null>(null);
  const retry = useAction(async (id: string) => {
    await restoreDeletedWebsite(id);
    reload();
  });
  // The dialog stays open when the restore is complete and the list is empty.
  if (rows.length === 0 && !open) return <LoadError what="the recently deleted websites" error={load.error} />;
  const admin = state.session.user.role !== "owner";
  return (
    <Card title="Recently deleted websites">
      <p className="card-body muted">The panel keeps the backups of a deleted website for a set time. Until then, you can restore the website with its newest backup.</p>
      <FormError error={retry.error} />
      <TableWrap>
        <table>
          <thead>
            <tr>
              <th scope="col">Website</th>
              <th scope="col">Deleted</th>
              <th scope="col">Newest backup</th>
              <th scope="col">Backups kept until</th>
              <th scope="col"><span className="visually-hidden">Actions</span></th>
            </tr>
          </thead>
          <tbody>
            {rows.map((d) => (
              <tr key={d.id}>
                <td>
                  <span className="cell-title">{d.name}</span>
                  <span className="cell-sub">
                    {admin && d.customerName ? `${d.customerName} · ` : ""}
                    {d.databases.length === 0 ? "No databases" : d.databases.length === 1 ? "1 database" : `${d.databases.length} databases`}
                  </span>
                </td>
                <td>{relativeTime(d.deletedAt)}</td>
                <td>{d.backupAt ? at(d.backupAt) : "None"}</td>
                <td>{longDate(d.removeAfter)}</td>
                <td className="cell-actions">
                  <WebsiteRestoreState deleted={d} busy={retry.busy} onRestore={() => setOpen(d)} onRetry={() => void retry.run(d.id)} />
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </TableWrap>
      {open && <RestoreWebsiteDialog deleted={open} onClose={() => setOpen(null)} onStarted={reload} />}
    </Card>
  );
}

function WebsiteRestoreState({ deleted: d, busy, onRestore, onRetry }: { deleted: DeletedWebsite; busy: boolean; onRestore: () => void; onRetry: () => void }) {
  if (d.restore?.error) {
    return (
      <div style={STACK}>
        <Status tone="danger">Restore failed</Status>
        <span className="cell-sub" style={{ overflowWrap: "anywhere" }}>{d.restore.error}</span>
        {d.canRestore && <button type="button" className="btn btn-sm" disabled={busy} onClick={onRetry}>Try again</button>}
      </div>
    );
  }
  if (d.restore) {
    return (
      <div style={STACK} role="status">
        <Status tone="info">Restoring</Status>
        <span className="cell-sub">Step {STEPS.indexOf(d.restore.step) + 1} of {STEPS.length}: {STEP[d.restore.step]}</span>
      </div>
    );
  }
  if (!d.canRestore) return <span className="cell-sub">{NOT_ON_PLAN}</span>;
  return <button type="button" className="btn btn-sm" aria-label={`Restore ${d.name}`} onClick={onRestore}>Restore…</button>;
}

function RestoreWebsiteDialog({ deleted: d, onClose, onStarted }: { deleted: DeletedWebsite; onClose: () => void; onStarted: () => void }) {
  const [done, setDone] = useState<{ websiteId: string; notes: string[] } | null>(null);
  const start = useAction(async () => {
    setDone(await restoreDeletedWebsite(d.id));
    onStarted();
  });
  return (
    <Modal
      title={`Restore ${d.name}`}
      onClose={onClose}
      footer={done
        ? <><button type="button" className="btn" onClick={onClose}>Close</button><Link className="btn btn-primary" to={`/websites/${done.websiteId}`}>Open the website</Link></>
        : <><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="button" className="btn btn-primary" disabled={start.busy} onClick={() => void start.run()}>Restore website</button></>}
    >
      <FormError error={start.error} />
      {done ? (
        <div role="status">
          <p><Status tone="success">The restore started</Status></p>
          <p style={{ marginTop: 8 }}>The website is in the list of websites again. The panel makes it on its server, then restores the files and the databases. The list below shows each step.</p>
          {done.notes.length > 0 && (
            <div className="alert alert-warning alert-stack" style={{ marginTop: 12 }}>
              {done.notes.map((n) => <p key={n}>{n}</p>)}
            </div>
          )}
        </div>
      ) : (
        <>
          <p>
            The panel makes the website again on its server, with its domains, databases, database users, cron jobs and SFTP access. The files and the databases come
            from the newest backup{d.backupAt ? `, from ${longDate(d.backupAt)} ${clockTime(d.backupAt)}` : ""}.
          </p>
          {d.databases.length > 0 && <p style={{ marginTop: 8 }}>Databases: {d.databases.join(", ")}.</p>}
          <p className="muted small" style={{ marginTop: 8 }}>The database users keep their passwords when the backup has them. The changes after the newest backup are not in the restore.</p>
        </>
      )}
    </Modal>
  );
}

/**
 * G15: the mailboxes that the panel removed while their backups stay. A restore makes the
 * mailbox again with a new password, and restores the messages of its newest backup.
 */
export function DeletedMailboxesCard({ domainId = "" }: { domainId?: string }) {
  const state = useStore();
  const allowed = useAllowed();
  const load = useLoad(() => (allowed ? listDeletedMailboxes() : Promise.resolve([])), [allowed]);
  const rows = (load.data ?? []).filter((d) => inContext(state, d.customerId) && (domainId === "" || d.domainId === domainId));
  const [open, setOpen] = useState<DeletedMailbox | null>(null);
  // The dialog stays open when the restore is complete and the list is empty.
  if (rows.length === 0 && !open) return <LoadError what="the recently deleted mailboxes" error={load.error} />;
  const admin = state.session.user.role !== "owner";
  return (
    <Card title="Recently deleted mailboxes">
      <p className="card-body muted">The panel keeps the backups of a deleted mailbox for a set time. Until then, you can restore the mailbox with the messages of its newest backup.</p>
      <TableWrap>
        <table>
          <thead>
            <tr>
              <th scope="col">Mailbox</th>
              <th scope="col">Deleted</th>
              <th scope="col">Newest backup</th>
              <th scope="col">Backups kept until</th>
              <th scope="col"><span className="visually-hidden">Actions</span></th>
            </tr>
          </thead>
          <tbody>
            {rows.map((d) => (
              <tr key={d.id}>
                <td>
                  <span className="cell-title">{d.address}</span>
                  {admin && d.customerName && <span className="cell-sub">{d.customerName}</span>}
                </td>
                <td>{relativeTime(d.deletedAt)}</td>
                <td>{d.backupAt ? <>{at(d.backupAt)}{d.messages !== null && <span className="cell-sub">{d.messages === 1 ? "1 message" : `${d.messages} messages`}</span>}</> : "None"}</td>
                <td>{longDate(d.removeAfter)}</td>
                <td className="cell-actions">
                  {d.canRestore ? <button type="button" className="btn btn-sm" aria-label={`Restore ${d.address}`} onClick={() => setOpen(d)}>Restore…</button> : <span className="cell-sub">{NOT_ON_PLAN}</span>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </TableWrap>
      {open && <RestoreMailboxDialog deleted={open} onClose={() => { setOpen(null); load.reload(); }} />}
    </Card>
  );
}

function RestoreMailboxDialog({ deleted: d, onClose }: { deleted: DeletedMailbox; onClose: () => void }) {
  const [password, setPassword] = useState("");
  const start = useAction(async () => setPassword((await restoreDeletedMailbox(d.id)).password));
  const messages = d.messages === null ? "" : d.messages === 1 ? ", with 1 message" : `, with ${d.messages} messages`;
  return (
    <Modal
      title={`Restore ${d.address}`}
      onClose={onClose}
      footer={password
        ? <button type="button" className="btn btn-primary" onClick={onClose}>I copied the password</button>
        : <><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="button" className="btn btn-primary" disabled={start.busy} onClick={() => void start.run()}>Restore mailbox</button></>}
    >
      <FormError error={start.error} />
      {password ? (
        <div role="status">
          <p><strong>The mail server makes the mailbox again, then restores the messages.</strong> The mailbox has a new password. Copy it now. The panel does not show it again.</p>
          <div style={{ marginTop: 12 }}><CopyField value={password} label="Password" /></div>
          {d.encrypted && <p className="muted small" style={{ marginTop: 12 }}>The private key of the mailbox keeps the password from before the removal. Use that password to open the encrypted mail.</p>}
        </div>
      ) : (
        <>
          <p>
            The panel makes the mailbox again with its size and its encryption, and restores the messages of the newest backup
            {d.backupAt ? ` from ${longDate(d.backupAt)} ${clockTime(d.backupAt)}` : ""}{messages}. The mailbox gets a new password.
          </p>
          <p className="muted small" style={{ marginTop: 8 }}>The aliases and the forwarders of the mailbox do not come back. Add them again after the restore.</p>
        </>
      )}
    </Modal>
  );
}
