import { Fragment, useEffect, useRef, useState } from "react";
import { extensionsError, extensionsJobRef, POSTGRES_EXTENSIONS, setDatabaseExtensions } from "../api/database-extensions";
import { useAction, useStore } from "../api/hooks";
import type { Database } from "../api/types";
import { FormError, JobError, Modal } from "../components/ui";
import { jobActive } from "../lib/labels";

/** A check box and a short text for each extension that a user can turn on (docs/databases.md). */
export function ExtensionChecks({ value, onChange, error }: { value: string[]; onChange: (extensions: string[]) => void; error?: string }) {
  return (
    <fieldset className="checkbox-list checkbox-list-wide" style={{ marginTop: 14 }}>
      <legend>Extensions</legend>
      {POSTGRES_EXTENSIONS.map((x) => (
        <label key={x.name} className="check">
          <input type="checkbox" checked={value.includes(x.name)} onChange={(e) => onChange(e.target.checked ? [...value, x.name].sort() : value.filter((n) => n !== x.name))} />
          <span><code>{x.name}</code> <span className="muted small">{x.text}</span></span>
        </label>
      ))}
      {error && <p className="text-danger small" role="alert">{error}</p>}
    </fieldset>
  );
}

/** The extensions of a PostgreSQL database on its row, and the state of the last change. */
export function ExtensionsInfo({ database }: { database: Database }) {
  const jobs = useStore().jobs.filter((j) => j.ref === extensionsJobRef(database.id)).sort((a, b) => b.createdAt.localeCompare(a.createdAt));
  const extensions = database.extensions ?? [];
  return (
    <>
      <span className="cell-sub">
        {extensions.length ? <>Extensions: {extensions.map((n, i) => <Fragment key={n}>{i > 0 && ", "}<code>{n}</code></Fragment>)}</> : "No extensions"}
      </span>
      {jobs[0] && jobActive(jobs[0]) && <span className="cell-sub">Changing the extensions…</span>}
      {jobs[0]?.state === "failed" && <JobError job={jobs[0]} />}
    </>
  );
}

/**
 * Changes the extensions of a PostgreSQL database. The dialog stays open until the agent made
 * the change, so that it can show why a change failed.
 */
export function ExtensionsDialog({ database, onClose }: { database: Database; onClose: () => void }) {
  const [extensions, setExtensions] = useState(database.extensions ?? []);
  const save = useAction(setDatabaseExtensions);
  // A save that ends after the user closed this dialog does not close the next dialog.
  const open = useRef(true);
  useEffect(() => {
    open.current = true;
    return () => {
      open.current = false;
    };
  }, []);
  return (
    <Modal
      wide
      title={`Extensions of ${database.name}`}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>{save.busy ? "Close" : "Cancel"}</button><button type="submit" form="database-extensions" className="btn btn-primary" disabled={save.busy}>{save.busy ? "Saving…" : "Save extensions"}</button></>}
    >
      <form id="database-extensions" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if ((await save.run(database.id, extensions)).ok && open.current) onClose();
      }}>
        <FormError error={save.error} />
        <p>An extension adds data types, functions and indexes to PostgreSQL. The server makes the extensions that you select. It removes only the extensions that you clear: an extension that the app of the website made itself stays.</p>
        <ExtensionChecks value={extensions} onChange={setExtensions} error={extensionsError(save.error?.fields)} />
        <p className="muted small" style={{ marginTop: 12 }}>To turn off an extension, first remove the columns, indexes and functions that use it. If objects use the extension, the database keeps all its extensions, and the panel tells you which objects use it.</p>
        {save.busy && <p className="muted small" role="status" style={{ marginTop: 12 }}>The server changes the extensions now. You can close this window: the list of databases shows the extensions when the change is complete.</p>}
      </form>
    </Modal>
  );
}
