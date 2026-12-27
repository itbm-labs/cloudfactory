import { useEffect, useState } from "react";
import { listBackupDownloads, startBackupDownload } from "../api/backupDownloads";
import { useAction, useLoad, useStore } from "../api/hooks";
import { downloadExport } from "../api/store";
import type { AccountExport, Snapshot } from "../api/types";
import { FormError, Modal, Status } from "../components/ui";
import { bytes, clockTime, longDate, relativeTime } from "../lib/format";

/** The time between two reads of the downloads while the panel prepares one. */
const DOWNLOAD_POLL_MS = 2000;

/**
 * G18: the downloads of the backups of a website. The list loads again while the panel
 * prepares a download. Null: the user cannot download a backup.
 */
export function useBackupDownloads(websiteId: string | null) {
  const user = useStore().session.user;
  // The archive has the environment variables: a download needs the scope of the exports. A
  // team member with a list of websites cannot download a backup.
  const allowed = websiteId !== null && !user.limitedWebsites && user.scopes.includes("exports:write");
  const load = useLoad(() => (allowed ? listBackupDownloads(websiteId) : Promise.resolve([])), [websiteId, allowed]);
  const running = (load.data ?? []).some((d) => d.state === "running");
  const { reload } = load;
  useEffect(() => {
    if (!running) return;
    const timer = setInterval(reload, DOWNLOAD_POLL_MS);
    return () => clearInterval(timer);
  }, [running, reload]);
  if (!allowed) return null;
  return {
    websiteId,
    /** The newest download of the snapshot. */
    of: (snapshotId: string) => (load.data ?? []).find((d) => d.backup?.snapshotId === snapshotId),
    /** The error of the list of the downloads. */
    error: load.error,
    reload,
  };
}

export type BackupDownloads = NonNullable<ReturnType<typeof useBackupDownloads>>;

/** The state of the download of a snapshot, for the row of the snapshot. */
export function DownloadState({ download }: { download?: AccountExport }) {
  if (download?.state === "running") return <span className="cell-sub">Preparing the download</span>;
  if (download?.state === "ready") return <span className="cell-sub">Ready to download</span>;
  return null;
}

/** "the files and the dumps of its 2 databases" for the text of the dialog. */
function contents(snapshot: Snapshot) {
  const sql = snapshot.databases.filter((d) => /^(mariadb|postgresql):/.test(d)).length;
  const dumps = sql === 1 ? "the dump of its database" : `the dumps of its ${sql} databases`;
  if (snapshot.part === "databases") return dumps;
  return sql ? `the files and ${dumps}` : "the files";
}

/**
 * G18: the dialog of the download of a backup. The panel prepares an archive of the snapshot in
 * the format of an account export, then the user downloads it. The download continues when
 * the dialog closes.
 */
export function DownloadDialog({ snapshot, downloads, onClose }: { snapshot: Snapshot; downloads: BackupDownloads; onClose: () => void }) {
  const current = downloads.of(snapshot.id);
  const [started, setStarted] = useState<AccountExport | null>(null);
  // The list can be older than the answer of the start, e.g. still showing a prior failed download.
  const d = started && current?.id !== started.id ? started : current ?? started ?? undefined;
  const start = useAction(async () => {
    setStarted(await startBackupDownload(downloads.websiteId, snapshot.id));
    downloads.reload();
  });
  const save = useAction(downloadExport);
  const failed = d?.state === "failed";
  const button = d?.state === "ready"
    ? <button type="button" className="btn btn-primary" disabled={save.busy} onClick={() => void save.run(d.id)}>Download{d.sizeBytes !== null ? ` (${bytes(d.sizeBytes)})` : ""}</button>
    : d?.state === "running"
      ? <button type="button" className="btn btn-primary" disabled>Preparing…</button>
      : <button type="button" className="btn btn-primary" disabled={start.busy} onClick={() => void start.run()}>{failed ? "Try again" : "Prepare download"}</button>;
  return (
    <Modal
      title={`Download the backup from ${longDate(snapshot.at)} ${clockTime(snapshot.at)}`}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Close</button>{button}</>}
    >
      <FormError error={start.error ?? save.error} />
      <p>
        The panel makes an archive with {contents(snapshot)} from this backup, and the settings that the website has now. The archive has the format of an account
        export. An administrator can load it into this panel or into a different Cloudfactory panel with an import.
      </p>
      <div role="status" style={{ margin: "12px 0" }}>
        {d?.state === "running" && (
          <><Status tone="info">Preparing</Status> <span className="muted small">{d.parts.complete} of {d.parts.total} parts complete, {bytes(d.receivedBytes)}. You can close this dialog: the panel continues.</span></>
        )}
        {d?.state === "ready" && (
          <><Status tone="success">Ready</Status>{d.expiresAt && <span className="muted small"> The panel removes the archive {relativeTime(d.expiresAt)}.</span>}</>
        )}
        {failed && <><Status tone="danger">Failed</Status> <span className="muted small" style={{ overflowWrap: "anywhere" }}>{d.error}</span></>}
      </div>
      <p className="muted small">
        The archive has the environment variables of the website, which often have passwords and keys. Keep it safe. The panel keeps each archive for 7 days.
      </p>
    </Modal>
  );
}
