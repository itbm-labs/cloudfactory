import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { useAction, useStore } from "../api/hooks";
import { backupsReady } from "../api/selectors";
import { backupNow, partialDetails, restore, showWebsite, type RestoreScope, type SkippedDatabase } from "../api/store";
import type { Snapshot } from "../api/types";
import { LoadError, NoRows } from "../components/NotLoaded";
import { Card, Field, FormError, JobRow, Modal, TableWrap } from "../components/ui";
import { bytes, clockTime, longDate } from "../lib/format";
import { DownloadDialog, DownloadState, useBackupDownloads } from "./BackupDownloads";

/** Snapshots and restore (FR-901, FR-903). With websiteId, it shows one website only. */
export function BackupsPanel({ websiteId }: { websiteId?: string }) {
  const state = useStore();
  const admin = state.session.user.role === "administrator";
  const [site, setSite] = useState(websiteId ?? "all");
  const shownSite = websiteId ?? site;
  const snaps = state.snapshots.filter((s) => shownSite === "all" || s.websiteId === shownSite).slice(0, websiteId ? 20 : 30);
  const [restoring, setRestoring] = useState<Snapshot | null>(null);
  // G18: the download of a backup, for the snapshots of one website.
  const downloads = useBackupDownloads(shownSite === "all" ? null : shownSite);
  const [downloading, setDownloading] = useState<Snapshot | null>(null);
  const backup = useAction(backupNow);
  const jobs = state.jobs.filter((j) => (j.title.startsWith("Back up") || j.title.startsWith("Restore")) && (!websiteId || j.websiteId === websiteId)).slice(0, 4);
  const siteName = (id: string) => state.websites.find((w) => w.id === id)?.name ?? "Removed website";
  // A backup of a website with a database on a different server has a second snapshot, with
  // only the databases on that server.
  const contents = (s: Snapshot) => {
    const count = `${s.databases.length} database${s.databases.length === 1 ? "" : "s"}`;
    if (s.part !== "databases") return `Files${s.databases.length ? `, ${count}` : ""}`;
    const server = state.servers.find((x) => x.id === s.serverId)?.name;
    return `${count} on ${server ? `the server ${server}` : "a different server"}`;
  };
  useEffect(() => {
    if (shownSite !== "all") showWebsite(shownSite);
  }, [shownSite]);

  return (
    <div className="stack">
      {jobs.length > 0 && (
        <Card title="Backup jobs">
          <div className="card-body"><ul className="job-list">{jobs.map((j) => <JobRow key={j.id} job={j} />)}</ul></div>
        </Card>
      )}
      <LoadError what="the downloads of the backups" error={downloads?.error ?? null} />
      <Card
        title="Snapshots"
        actions={
          <div className="btn-group">
            {!websiteId && (
              <>
                <label className="visually-hidden" htmlFor="snap-site">Website</label>
                <select id="snap-site" className="select" value={site} onChange={(e) => setSite(e.target.value)}>
                  <option value="all">All websites</option>
                  {state.websites.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
                </select>
              </>
            )}
            {shownSite !== "all" && backupsReady(state) && <button type="button" className="btn btn-primary" disabled={backup.busy} onClick={() => void backup.run(shownSite)}>Back up now</button>}
          </div>
        }
      >
        {backup.error && <div className="card-body"><FormError error={backup.error} /></div>}
        <TableWrap>
          <table>
            <thead><tr><th scope="col">Snapshot</th>{!websiteId && <th scope="col">Website</th>}<th scope="col">Type</th><th scope="col">Size</th><th scope="col">Contents</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
              {snaps.map((s) => (
                <tr key={s.id}>
                  <td>{longDate(s.at)} <span className="cell-sub">{clockTime(s.at)}</span></td>
                  {!websiteId && <td><Link to={`/websites/${s.websiteId}/backups`}>{siteName(s.websiteId)}</Link></td>}
                  <td>{s.kind === "nightly" ? "Scheduled" : "Manual"}</td>
                  <td>{bytes(s.sizeBytes)}</td>
                  <td className="small muted">{contents(s)}{downloads && <DownloadState download={downloads.of(s.id)} />}</td>
                  <td className="cell-actions" style={{ width: "1%", whiteSpace: "nowrap" }}>
                    <div className="btn-group" style={{ justifyContent: "flex-end", flexWrap: "nowrap" }}>
                      {downloads && <button type="button" className="btn btn-sm" onClick={() => setDownloading(s)}>Download…</button>}
                      <button type="button" className="btn btn-sm" onClick={() => setRestoring(s)}>Restore…</button>
                    </div>
                  </td>
                </tr>
              ))}
              {snaps.length === 0 && <tr><td colSpan={6} className="muted"><NoRows part="snapshots" id={shownSite === "all" ? undefined : shownSite}>No snapshots.</NoRows></td></tr>}
            </tbody>
          </table>
        </TableWrap>
        {shownSite === "all" && partialDetails() && <p className="card-body muted small">There are many websites, so this list shows only the websites that you opened. Select a website to see its snapshots.</p>}
        <p className="card-body muted small" style={{ paddingTop: 12 }}>
          {/* Audit finding R8: the retention policy does not remove manual backups. */}
          The panel keeps the newest {state.backupPolicy.manual ?? 10} manual backups of each website. The retention policy applies to the scheduled backups only.{" "}
          {!backupsReady(state)
            ? (admin ? "No backup storage is set, so the panel makes no backups. Set it in the backup policy on this page." : "Your provider has not set up backups on this panel, so the panel makes no backups.")
            : admin ? <>Snapshots are encrypted with restic and kept in storage on a different server: <code>{state.backupPolicy.target}</code>.</> : "Snapshots are encrypted and kept in backup storage, not on the server of the website."}
        </p>
      </Card>
      {restoring && <RestoreDialog snapshot={restoring} onClose={() => setRestoring(null)} />}
      {downloading && downloads && <DownloadDialog snapshot={downloading} downloads={downloads} onClose={() => setDownloading(null)} />}
    </div>
  );
}

/** What the agent of this release does for each restore (agent/internal/actions/data.go). */
const RESTORE_NOTE: Record<RestoreScope["kind"], string> = {
  website: "The panel puts the files from the backup into the website, and then starts the website again. Make a backup first if you want to keep the current version.",
  database: "The panel replaces the database with the dump from the backup. Make a backup first if you want to keep the current version.",
  file: "The panel replaces the file or the folder with the version from the backup. Make a backup first if you want to keep the current version.",
};

function RestoreDialog({ snapshot, onClose }: { snapshot: Snapshot; onClose: () => void }) {
  // A snapshot with only databases has no files to restore.
  const only = snapshot.part === "databases";
  const [kind, setKind] = useState<RestoreScope["kind"]>(only ? "database" : "website");
  const [item, setItem] = useState("");
  const [removeNewFiles, setRemoveNewFiles] = useState(false);
  // G18: a full restore also restores the databases of the snapshot.
  const [includeDatabases, setIncludeDatabases] = useState(true);
  // The databases that the full restore did not include. The dialog then shows them.
  const [skipped, setSkipped] = useState<SkippedDatabase[] | null>(null);
  const action = useAction(restore);
  const scope = (): RestoreScope => (kind === "website" ? { kind } : kind === "file" ? { kind, path: item } : { kind, name: item });
  const options = kind === "database" ? snapshot.databases : [];
  const databases = snapshot.databases.length;

  if (skipped) {
    return (
      <Modal title="The restore started" onClose={onClose} footer={<button type="button" className="btn btn-primary" onClick={onClose}>Close</button>}>
        <p>The restore does not include these databases of the backup:</p>
        <ul className="plain-list">
          {skipped.map((s) => (
            <li key={s.database}><code>{s.database}</code><span className="muted small" style={{ display: "block" }}>{s.reason}</span></li>
          ))}
        </ul>
      </Modal>
    );
  }

  return (
    <Modal
      title={`Restore from ${longDate(snapshot.at)} ${clockTime(snapshot.at)}`}
      onClose={onClose}
      footer={
        <>
          <button type="button" className="btn" onClick={onClose}>Cancel</button>
          <button
            type="button"
            className="btn btn-primary"
            disabled={action.busy || (kind !== "website" && !item)}
            onClick={async () => {
              const result = await action.run(snapshot.id, scope(), { removeNewFiles: kind === "website" && removeNewFiles, includeDatabases });
              if (!result.ok) return;
              if (result.value.skipped.length) setSkipped(result.value.skipped);
              else onClose();
            }}
          >
            {action.busy ? "Restoring…" : "Restore"}
          </button>
        </>
      }
    >
      <FormError error={action.error} />
      <fieldset className="radio-cards">
        <legend>What to restore</legend>
        {([
          ["website", "Full website", databases ? `All files and ${databases} ${databases === 1 ? "database" : "databases"}.` : "All files of the website."],
          ["database", "One database", `${databases} in this snapshot.`],
          ["file", "One file or folder", "Type the path."],
        ] as const).filter(([k]) => !only || k === "database").map(([k, label, hint]) => (
          <label key={k} className="radio-card">
            <input type="radio" name="scope" checked={kind === k} disabled={k === "database" && !databases} onChange={() => { setKind(k); setItem(""); }} />
            <span><strong>{label}</strong><span>{hint}</span></span>
          </label>
        ))}
      </fieldset>
      {kind === "database" && (
        <Field label="Database">
          {(p) => (
            <select {...p} className="select" value={item} onChange={(e) => setItem(e.target.value)}>
              <option value="">Select…</option>
              {options.map((o) => <option key={o}>{o}</option>)}
            </select>
          )}
        </Field>
      )}
      {kind === "file" && (
        <Field label="Path" hint="For example /public/wp-config.php">
          {(p) => <input {...p} className="input" value={item} onChange={(e) => setItem(e.target.value)} spellCheck={false} />}
        </Field>
      )}
      {kind === "website" && (
        <>
          {databases > 0 && (
            <>
              <label className="check" style={{ marginTop: 12 }}><input type="checkbox" checked={includeDatabases} onChange={(e) => setIncludeDatabases(e.target.checked)} />Restore the databases</label>
              <p className="muted small">
                {includeDatabases
                  ? <>The panel replaces each database with the dump from the backup: {snapshot.databases.map((d, i) => <span key={d}>{i > 0 && ", "}<code>{d}</code></span>)}. It checks each dump before it changes the website.</>
                  : "The databases do not change."}
              </p>
            </>
          )}
          {/* Audit finding R8: without this option, a file that an attacker added stays after the restore. */}
          <label className="check" style={{ marginTop: 12 }}><input type="checkbox" checked={removeNewFiles} onChange={(e) => setRemoveNewFiles(e.target.checked)} />Remove files that are not in the backup</label>
          <p className="muted small">{removeNewFiles ? "The panel deletes each file of the website that the backup does not have. This cannot be undone. Use it after an attack." : "Files that were added after the backup stay."}</p>
        </>
      )}
      <p className="muted small" style={{ marginTop: 12 }}>{RESTORE_NOTE[kind]}</p>
    </Modal>
  );
}
