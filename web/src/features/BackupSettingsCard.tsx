import { useEffect, useState } from "react";
import { useAction, useLoad, useStore } from "../api/hooks";
import { showBackupSettings, updateBackupSettings } from "../api/backupSettings";
import { Card, Field, FormError } from "../components/ui";

/** The largest number of excluded paths (BackupSchedule::MAX_EXCLUDES). */
const MAX_EXCLUDES = 20;

/** "03:00 and 15:00", or "03:00, 09:00, 15:00 and 21:00". */
function listTimes(times: string[]) {
  return times.length > 1 ? `${times.slice(0, -1).join(", ")} and ${times[times.length - 1]}` : times[0] ?? "";
}

/**
 * G18: the backup settings of a website. The plan sets the number of scheduled backups each
 * day. The user sets the paths that the backups leave out. An administrator or a reseller
 * turns the scheduled backups of the website on or off.
 */
export function BackupSettingsCard({ websiteId }: { websiteId: string }) {
  const state = useStore();
  const role = state.session.user.role;
  const canSwitch = role === "administrator" || role === "reseller";
  const load = useLoad(() => showBackupSettings(websiteId), [websiteId]);
  const s = load.data;
  const [enabled, setEnabled] = useState(true);
  const [paths, setPaths] = useState("");
  const [saved, setSaved] = useState(false);
  useEffect(() => {
    if (!s) return;
    setEnabled(s.enabled);
    setPaths(s.excludes.join("\n"));
  }, [s]);
  const excludes = paths.split("\n").map((p) => p.trim()).filter(Boolean);
  const save = useAction(async () => {
    const next = await updateBackupSettings(websiteId, { excludes, ...(canSwitch ? { enabled } : {}) });
    load.set(next);
    setSaved(true);
  });
  // The API gives an error for each path, for example "excludes.2".
  const fields = save.error?.fields ?? {};
  const pathError = Object.entries(fields).filter(([k]) => k === "excludes" || k.startsWith("excludes.")).map(([k, m]) => {
    const n = Number(k.split(".")[1]);
    return Number.isInteger(n) && excludes[n] ? `${excludes[n]}: ${m}` : m;
  })[0];
  return (
    <Card title="Backup settings">
      <form className="card-body" noValidate onSubmit={(e) => { e.preventDefault(); setSaved(false); void save.run(); }}>
        <FormError error={save.error ?? load.error} shown={Object.keys(fields).filter((k) => k.startsWith("excludes"))} />
        {!s && !load.error && <p className="muted" role="status">The panel reads the backup settings…</p>}
        {s && (
          <>
            <p style={{ margin: "0 0 12px" }}>
              {s.enabled
                ? <>Scheduled backups: {s.backupsPerDay === 1 ? "1 each day" : `${s.backupsPerDay} each day`}, at {listTimes(s.times)} UTC. The plan of the website sets the number of backups.</>
                : "The panel makes no scheduled backups of this website."}
            </p>
            {!s.enabled && !canSwitch && (
              <div className="alert alert-warning" role="note" style={{ marginBottom: 14 }}>
                <p>Your provider turned off the scheduled backups of this website. To make a backup, use Back up now.</p>
              </div>
            )}
            {canSwitch && (
              <label className="check" style={{ marginBottom: 8 }}>
                <input type="checkbox" checked={enabled} onChange={(e) => { setEnabled(e.target.checked); setSaved(false); }} />
                Make scheduled backups of this website
              </label>
            )}
            {canSwitch && s.enabled && !enabled && (
              <div className="alert alert-warning" role="note" style={{ marginBottom: 14 }}>
                <p>Without scheduled backups, the website has only the backups that a user makes. The retention policy removes the scheduled backups that the website has.</p>
              </div>
            )}
            <Field
              label="Paths to leave out of the backups"
              hint={`One path in the website on each line, for example /public/wp-content/cache. A path includes all its files and folders. Up to ${MAX_EXCLUDES} paths.`}
              error={pathError}
            >
              {(f) => <textarea {...f} className="textarea mono" rows={4} value={paths} onChange={(e) => { setPaths(e.target.value); setSaved(false); }} spellCheck={false} placeholder="/public/wp-content/cache" />}
            </Field>
            <div className="btn-group" style={{ marginTop: 14, alignItems: "center" }}>
              <button type="submit" className="btn btn-primary" disabled={save.busy}>Save settings</button>
              {saved && !save.error && <span className="text-success" role="status">Saved.</span>}
            </div>
          </>
        )}
      </form>
    </Card>
  );
}
