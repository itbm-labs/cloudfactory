import { useEffect, useRef, useState } from "react";
import { canImport, downloadDump, dumpActive, exportDatabase, importDump, readDumps, removeDump, useDumps, type DatabaseDump, type DumpStatus } from "../api/database-dumps";
import { useAction, useStore } from "../api/hooks";
import { ApiError } from "../api/store";
import type { Database, Tone } from "../api/types";
import { Field, FormError, Meter, Modal, Status, TableWrap } from "../components/ui";
import { bytes, relativeTime, shortDate } from "../lib/format";
import { engineName } from "../lib/labels";

const STATUS: Record<DumpStatus, { label: string; tone: Tone }> = {
  uploading: { label: "Uploading", tone: "info" },
  uploaded: { label: "Uploaded", tone: "info" },
  running: { label: "In progress", tone: "info" },
  ready: { label: "Ready", tone: "success" },
  imported: { label: "Imported", tone: "success" },
  failed: { label: "Failed", tone: "danger" },
  expired: { label: "Expired", tone: "neutral" },
};

/**
 * Exports a database as a dump file, and imports a dump file into a database
 * (docs/databases.md). The dialog shows the recent dumps of the database, with the state of
 * their jobs, and the download of each export that is ready.
 */
export function DumpsDialog({ database, onClose }: { database: Database; onClose: () => void }) {
  const state = useStore();
  const dumps = useDumps(database);
  const engine = engineName(state.databaseEngines, database.engine);
  const imports = canImport(database.engine);
  const [file, setFile] = useState<File | null>(null);
  // A new key empties the file chooser after an import, so that it does not show the old file.
  const [chooser, setChooser] = useState(0);
  const [mode, setMode] = useState<"replace" | "add" | null>(null);
  const [sent, setSent] = useState<number | null>(null);
  const [done, setDone] = useState<string | null>(null);
  // The import that this dialog sends or starts now. The user cannot remove it.
  const [current, setCurrent] = useState<string | null>(null);
  // An upload stops when the user closes the dialog.
  const closed = useRef(false);
  useEffect(() => {
    closed.current = false;
    return () => { closed.current = true; };
  }, []);

  const exporting = useAction(async () => {
    setDone(null);
    try {
      let id = "";
      await exportDatabase(database, (d) => { id = d.id; dumps.reload(); });
      // The job can succeed when the panel did not get all of the file: the dump then failed.
      const dump = (await readDumps(database)).find((d) => d.id === id);
      if (dump?.status !== "ready") throw new ApiError(dump?.error ?? "The export failed.");
      if (!closed.current) setDone("The export is ready. Download it in the list below.");
    } finally {
      if (!closed.current) dumps.reload();
    }
  });
  const importing = useAction(async () => {
    setDone(null);
    if (!file) throw new ApiError("Select the dump file.", { fileName: "Select the dump file." });
    if (!mode) throw new ApiError('Select "Replace" or "Add".', { replace: 'Select "Replace" or "Add".' });
    try {
      await importDump(database, {
        file,
        replace: mode === "replace",
        onProgress: setSent,
        onCreated: (d) => { setCurrent(d.id); dumps.reload(); },
        onStarted: () => { setSent(null); dumps.reload(); },
        stopped: () => closed.current,
      });
      if (closed.current) return;
      setDone(mode === "replace" ? `The dump replaced the data of ${database.name}.` : `The panel added the dump to ${database.name}.`);
      setFile(null);
      setChooser((k) => k + 1);
      setMode(null);
    } finally {
      setSent(null);
      setCurrent(null);
      if (!closed.current) dumps.reload();
    }
  });
  const download = useAction((id: string) => downloadDump(database, id));
  const remove = useAction(async (id: string) => {
    await removeDump(database, id);
    dumps.reload();
  });
  const busy = exporting.busy || importing.busy;
  const list = dumps.data ?? [];
  const jobStep = (d: DatabaseDump) => {
    const job = state.jobs.find((j) => j.id === d.jobId);
    return job && job.step < job.steps.length ? job.steps[job.step] : undefined;
  };
  const err = importing.error?.fields ?? {};

  return (
    <Modal
      wide
      title={`Export or import ${database.name}`}
      onClose={onClose}
      footer={<button type="button" className="btn" onClick={onClose}>{sent !== null ? "Stop the upload" : "Close"}</button>}
    >
      {done && <div className="alert alert-success" role="status" style={{ marginBottom: 12 }}><p>{done}</p></div>}
      <section aria-labelledby="dump-export">
        <h3 id="dump-export" className="section-title">Export</h3>
        <p className="muted small">The panel makes a dump of the database with gzip: {database.engine === "postgresql" ? "SQL from pg_dump" : database.engine === "mariadb" ? "SQL from mariadb-dump" : `the dump of the ${engine} pack`}. The dump has no owners and no permissions. You can download the file for 7 days.</p>
        <FormError error={exporting.error} />
        <button type="button" className="btn btn-primary" disabled={busy} onClick={() => void exporting.run()}>{exporting.busy ? "Exporting…" : "Export now"}</button>
      </section>

      <section aria-labelledby="dump-import">
        <h3 id="dump-import" className="section-title">Import</h3>
        {imports ? (
          <>
            <FormError error={importing.error} shown={["fileName", "sizeBytes", "replace"]} />
            <Field label="Dump file" hint={`SQL, or SQL with gzip, bzip2 or zstd. ${database.engine === "postgresql" ? "A PostgreSQL database also takes the custom format of pg_dump. The import leaves out the owners and the privileges of the dump. " : ""}The dump must not make or select a database.`} error={err.fileName ?? err.sizeBytes}>
              {(p) => <input {...p} key={chooser} type="file" accept=".sql,.gz,.bz2,.zst,.dump" disabled={busy} onChange={(e) => setFile(e.target.files?.[0] ?? null)} />}
            </Field>
            <fieldset className="radio-cards" style={{ marginTop: 14 }}>
              <legend>Existing data</legend>
              <label className="radio-card">
                <input type="radio" name="dump-mode" checked={mode === "replace"} disabled={busy} onChange={() => setMode("replace")} />
                <span><strong>Replace</strong><span>Remove all the data of the database first.</span></span>
              </label>
              <label className="radio-card">
                <input type="radio" name="dump-mode" checked={mode === "add"} disabled={busy} onChange={() => setMode("add")} />
                <span><strong>Add</strong><span>Keep the data, and add the dump to it.</span></span>
              </label>
            </fieldset>
            {err.replace && <p className="text-danger small" role="alert" style={{ marginTop: 6 }}>{err.replace}</p>}
            {mode === "replace" && (
              <div className="alert alert-warning" style={{ marginTop: 12 }}>
                <p><strong>All the data of {database.name} goes before the import.</strong> You cannot undo this. If the import fails, the data does not come back. If you are not sure, make a backup or an export first.</p>
                {database.engine === "postgresql" && <p>Before the import, turn on the extensions that the dump uses, for example postgis or vector. If you do not, the import fails.</p>}
              </div>
            )}
            {mode === "add" && (
              <p className="muted small" style={{ marginTop: 12 }}>
                {database.engine === "postgresql"
                  ? "The import is one transaction. When a statement of the dump fails, for example because a table exists, the database does not change."
                  : "A table of the dump with the name of a table in the database can replace that table. When a statement fails, the import stops, and the statements before it stay."}
              </p>
            )}
            {sent !== null && file && (
              <div role="status" style={{ marginTop: 12 }}>
                <Meter value={file.size ? sent / file.size : 1} label="Upload progress" />
                <p className="muted small">{bytes(sent)} of {bytes(file.size)} sent. Keep this window open until the upload is complete.</p>
              </div>
            )}
            <button type="button" className={`btn ${mode === "replace" ? "btn-danger-solid" : "btn-primary"}`} style={{ marginTop: 12 }} disabled={busy} onClick={() => void importing.run()}>
              {importing.busy ? (sent !== null ? "Uploading…" : "Importing…") : mode === "replace" ? "Replace the data" : "Upload and import"}
            </button>
          </>
        ) : (
          <p className="muted small">The panel imports a dump into a MariaDB or a PostgreSQL database only. To load a dump into this {engine} database, use the tools of {engine}.</p>
        )}
      </section>

      <section aria-labelledby="dump-list">
        <h3 id="dump-list" className="section-title">Recent dumps</h3>
        <FormError error={dumps.error ?? download.error ?? remove.error} />
        {dumps.loading && !dumps.data ? <p className="muted">Loading the dumps…</p> : (
          <TableWrap>
            <table>
              <thead>
                <tr><th scope="col">File</th><th scope="col">State</th><th scope="col">Size</th><th scope="col">Made</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr>
              </thead>
              <tbody>
                {list.map((d) => (
                  <tr key={d.id}>
                    <td>
                      <code>{d.fileName}</code>
                      <span className="cell-sub">{d.direction === "export" ? "Export" : d.replace === null ? "Import" : d.replace ? "Import (replace)" : "Import (add)"}</span>
                      {d.error && <span className="cell-sub text-danger">{d.error}</span>}
                    </td>
                    <td>
                      <Status tone={STATUS[d.status].tone}>{STATUS[d.status].label}</Status>
                      {dumpActive(d) && jobStep(d) && <span className="cell-sub">{jobStep(d)}…</span>}
                      {d.status === "ready" && d.expiresAt && <span className="cell-sub nowrap">Until {shortDate(d.expiresAt)}</span>}
                    </td>
                    <td className="nowrap">{d.sizeBytes === null ? "—" : bytes(d.sizeBytes)}</td>
                    <td><span className="nowrap">{relativeTime(d.createdAt)}</span>{d.createdBy && <span className="cell-sub">{d.createdBy}</span>}</td>
                    <td className="cell-actions">
                      <div className="cell-buttons">
                        {d.direction === "export" && d.status === "ready" && <button type="button" className="btn btn-sm btn-primary" disabled={download.busy} onClick={() => void download.run(d.id)}>Download</button>}
                        {!dumpActive(d) && d.id !== current && <button type="button" className="btn btn-sm btn-danger" disabled={remove.busy} onClick={() => void remove.run(d.id)} aria-label={`Remove ${d.fileName}`}>Remove</button>}
                      </div>
                    </td>
                  </tr>
                ))}
                {list.length === 0 && <tr><td colSpan={5} className="muted">No dumps.</td></tr>}
              </tbody>
            </table>
          </TableWrap>
        )}
        <p className="muted small" style={{ marginTop: 8 }}>The panel keeps the last 3 dumps of the database. A new dump removes the older dumps and their files, so they are not in this list. The panel keeps the file of an export for 7 days, then the export is expired. It removes the file of an import when the import ends, or when the import does not start and gets no part for 1 day. Remove removes the dump and its file, not the data of the database.</p>
      </section>
    </Modal>
  );
}
