import { useState } from "react";
import { useAction, useLoad, useStore } from "../api/hooks";
import { backUpPanel, listPanelBackups, type PanelBackupKind } from "../api/panelBackups";
import type { Job } from "../api/types";
import { Card, FormError, JobRow, TableWrap } from "../components/ui";
import { bytes, clockTime, longDate } from "../lib/format";

const KIND: Record<PanelBackupKind, string> = { scheduled: "Nightly", manual: "Manual", update: "Before an update" };

/** The number of backups that the card shows before "Show all". */
const FIRST = 8;

/**
 * G05: the encrypted backups of the panel. The agent of the panel server makes them with the
 * recovery key of that server, which the panel does not have. Only root on the panel server
 * can restore one (cf-agent panel restore).
 */
export function PanelBackupsCard() {
  const state = useStore();
  const load = useLoad(listPanelBackups, []);
  const backup = useAction(backUpPanel);
  const [all, setAll] = useState(false);
  const jobs = state.jobs.filter((j) => j.action === "BackupPanel").slice(0, 2);
  const open = (j: Job) => j.state === "queued" || j.state === "running";
  const p = load.data;
  const busy = !!p?.running || jobs.some(open);
  const backups = p?.data ?? [];
  const shown = all ? backups : backups.slice(0, FIRST);
  const start = async () => {
    const r = await backup.run();
    load.reload();
    if (r.ok) void r.value.job.then(load.reload, load.reload);
  };
  return (
    <Card
      title="Panel backups"
      actions={p && !p.unavailable && <button type="button" className="btn btn-sm" disabled={busy || backup.busy} onClick={() => void start()}>Back up now</button>}
    >
      <div className="card-body">
        <p className="hint" style={{ marginTop: 0 }}>
          Each night, the panel server makes an encrypted backup of the panel: the panel database, the settings, the certificates and the identity of its agent.
          The recovery key of the panel server encrypts the backups. The panel does not have the key, so a person who gets a copy of the panel database or the storage key cannot read them.
        </p>
        <div className="alert alert-info" role="note">
          <p>
            <strong>Keep a copy of the recovery key in a safe place, away from the panel server.</strong> Without the key, nobody can restore the panel.
            To show the key, run <code>sudo cf-agent panel recovery-key</code> on the panel server.
          </p>
        </div>
        <FormError error={backup.error ?? load.error} />
        {p?.unavailable && <div className="alert alert-warning" role="note" style={{ marginTop: 12 }}><p>The panel makes no backups of itself. {p.unavailable}</p></div>}
        {p?.repository && <p className="hint">restic repository: <code style={{ overflowWrap: "anywhere" }}>{p.repository}</code></p>}
        {jobs.length > 0 && <ul className="job-list" style={{ marginTop: 12 }}>{jobs.map((j) => <JobRow key={j.id} job={j} />)}</ul>}
        {!p && !load.error && <p className="muted" role="status">The panel reads the backups…</p>}
      </div>
      {p && (
        <TableWrap>
          <table>
            <thead><tr><th scope="col">Backup</th><th scope="col">Type</th><th scope="col">Size</th><th scope="col">Snapshot</th></tr></thead>
            <tbody>
              {shown.map((b) => (
                <tr key={b.id}>
                  <td>{longDate(b.createdAt)} <span className="cell-sub">{clockTime(b.createdAt)}</span></td>
                  <td>{KIND[b.kind]}</td>
                  <td className="nowrap">{bytes(b.sizeBytes)}</td>
                  <td><code title={b.resticId}>{b.resticId.slice(0, 8)}</code></td>
                </tr>
              ))}
              {backups.length === 0 && <tr><td colSpan={4} className="muted">No backups of the panel yet.{p.unavailable ? "" : " The panel makes the first backup tonight."}</td></tr>}
            </tbody>
          </table>
        </TableWrap>
      )}
      <div className="card-body">
        {backups.length > FIRST && (
          <button type="button" className="btn btn-sm" onClick={() => setAll(!all)}>{all ? "Show fewer" : `Show all ${backups.length} backups`}</button>
        )}
        <p className="muted small" style={{ marginTop: 12 }}>
          The panel keeps the nightly backups with the retention policy, and the newest {state.backupPolicy.manual ?? 10} manual backups and backups before an update.
          To restore a backup, run <code>sudo cf-agent panel restore</code> on the panel server, or on a new server with a new panel of the same domain. Refer to the installation guide.
        </p>
      </div>
    </Card>
  );
}
