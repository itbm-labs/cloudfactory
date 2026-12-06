import { useEffect, useRef, useState } from "react";
import { useAction, useLoad, useStore } from "../api/hooks";
import { checkPanelRelease, followPanelJob, page, readPanelUpdate, updatePanel, type PanelUpdateStage, type PanelUpdateState } from "../api/panelUpdate";
import { Card, FormError, JobRow, Modal, Status } from "../components/ui";
import { relativeTime } from "../lib/format";

const STAGE: Record<PanelUpdateStage, string> = {
  check: "Checking the release",
  backup: "Backing up the panel",
  agent: "Updating the agent of the panel server",
  wait_agent: "Waiting for the new agent",
  panel: "Updating the panel",
};

/** The card reads the update again at this interval while the update runs. */
const POLL_MS = 5000;

/**
 * G20: the version of the panel, and the update to a new release. The agent of the panel
 * server checks the release, makes a backup of the panel and installs its new agent. The new
 * agent then installs its own panel. During that stage, the API stops for a short time.
 */
export function PanelUpdateCard({ canUpdate }: { canUpdate: boolean }) {
  const jobs = useStore().jobs;
  const load = useLoad(readPanelUpdate, []);
  const check = useAction(checkPanelRelease);
  const [last, setLast] = useState<PanelUpdateState>();
  const [confirming, setConfirming] = useState(false);
  useEffect(() => { if (load.data) setLast(load.data); }, [load.data]);
  // A failed read clears the data of useLoad. The card keeps the last data that it read.
  const p = load.data ?? last;
  const update = p?.update ?? null;
  const running = update?.state === "running";
  // The stage "panel" can start between two reads, so an error in the stage "wait_agent" counts too.
  const restarting = running && (update.stage === "panel" || update.stage === "wait_agent") && !!load.error;
  const jobId = running ? update.jobId : null;
  const job = jobId ? jobs.find((j) => j.id === jobId) : undefined;

  // A card that opens while the panel restarts has no data yet. It reads again until the
  // panel answers.
  const poll = running || (!p && !!load.error);
  const reload = load.reload;
  useEffect(() => {
    if (!poll) return;
    const timer = window.setInterval(reload, POLL_MS);
    return () => window.clearInterval(timer);
  }, [poll, reload]);

  // The panel starts the job of each stage by itself. The store gets the job and its progress.
  // The card follows each job one time: a load of the store can replace the jobs again.
  const known = !!job;
  const followed = useRef<string | null>(null);
  useEffect(() => {
    if (!jobId || known || followed.current === jobId) return;
    followed.current = jobId;
    followPanelJob(jobId);
  }, [jobId, known]);

  // The panel of the new release has a new web panel. The page loads it when a read gives a
  // different version from the first read since the page loaded. A read can miss the short
  // restart, for example in a hidden tab whose timers the browser slows down, and the card can
  // close and open again during the update. A rollback keeps the version, so the page does not
  // reload.
  useEffect(() => {
    if (!load.data) return;
    if (page.version === undefined) page.version = load.data.currentVersion;
    else if (page.version !== load.data.currentVersion) page.reload();
  }, [load.data]);

  const checkNow = async () => {
    const r = await check.run();
    if (r.ok) load.set(r.value);
  };

  return (
    <Card
      title="Panel"
      className="mt"
      actions={p && canUpdate && <button type="button" className="btn btn-sm" disabled={check.busy || running} onClick={() => void checkNow()}>Check now</button>}
    >
      <div className="card-body">
        <FormError error={check.error ?? (restarting ? null : load.error)} />
        {!p && !load.error && <p className="muted" role="status">The panel reads its version…</p>}
        {p && (
          <>
            <p><strong>Version {p.currentVersion}</strong></p>
            {p.release.version
              ? <p>Version {p.release.version} is available</p>
              : !p.release.error && <p className="muted">Up to date</p>}
            {p.release.error && <p className="note-warning">The last check for a new release failed: {p.release.error}</p>}
            {p.release.checkedAt && <p className="muted small">Last checked {relativeTime(p.release.checkedAt)}</p>}
            {p.release.version && !running && canUpdate && (
              <div style={{ marginTop: 12 }}>
                <button type="button" className="btn btn-primary" disabled={!!p.blocked} onClick={() => setConfirming(true)}>Update panel</button>
                {p.blocked && <p className="hint">{p.blocked}</p>}
              </div>
            )}
          </>
        )}
        {update && running && (
          <div aria-live="polite" style={{ marginTop: 12 }}>
            <p><Status tone="info">{STAGE[update.stage]}</Status> The panel updates to version {update.toVersion}.</p>
            {restarting && <div className="alert alert-info" role="status"><p>The panel restarts. This page reloads when it is back.</p></div>}
            {job && <ul className="job-list" style={{ marginTop: 12 }}><JobRow job={job} /></ul>}
          </div>
        )}
        {update?.state === "failed" && (
          <div className="alert alert-danger" role="alert" style={{ marginTop: 12 }}>
            <p><strong>The update to version {update.toVersion} failed.</strong> {update.error}</p>
          </div>
        )}
        {update?.state === "done" && update.finishedAt && (
          <p className="muted small">Updated from {update.fromVersion} to {update.toVersion} {relativeTime(update.finishedAt)}</p>
        )}
      </div>
      {confirming && p?.release.version && (
        <UpdateDialog version={p.release.version} backupUnavailable={p.backupUnavailable} onClose={() => setConfirming(false)} onStarted={() => { setConfirming(false); reload(); }} />
      )}
    </Card>
  );
}

function UpdateDialog({ version, backupUnavailable, onClose, onStarted }: { version: string; backupUnavailable: string | null; onClose: () => void; onStarted: () => void }) {
  const start = useAction(updatePanel);
  const [noBackup, setNoBackup] = useState(false);
  const run = async () => {
    const r = await start.run(version, !!backupUnavailable && noBackup);
    if (r.ok) onStarted();
  };
  return (
    <Modal
      title={`Update the panel to version ${version}`}
      onClose={onClose}
      footer={
        <>
          <button type="button" className="btn" onClick={onClose}>Cancel</button>
          <button type="button" className="btn btn-primary" disabled={start.busy || (!!backupUnavailable && !noBackup)} onClick={() => void run()}>Update to {version}</button>
        </>
      }
    >
      <p>The agent of the panel server does these steps:</p>
      <ol>
        <li>It checks the signatures of the release and the changes to the panel database.</li>
        <li>{backupUnavailable ? "It makes no backup of the panel." : "It makes a backup of the panel."}</li>
        <li>It updates the agent of the panel server.</li>
        <li>The new agent restarts the panel with the new release.</li>
      </ol>
      <p>The panel is not available for a few minutes. If a step fails, the agent puts back the previous panel.</p>
      {backupUnavailable && (
        <>
          <div className="alert alert-warning" role="note"><p>The panel cannot make a backup before the update. {backupUnavailable}</p></div>
          <label className="check"><input type="checkbox" checked={noBackup} onChange={(e) => setNoBackup(e.target.checked)} />Update with no backup</label>
        </>
      )}
      <FormError error={start.error} />
    </Modal>
  );
}
