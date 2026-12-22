// G05: the encrypted backups of the panel (PanelBackupController). The Backups page loads them
// when it opens, so they are not in the state of the store.

import * as live from "./live";
import { ApiError, track } from "./store";
import type { Job } from "./types";

/** "update": the backup that the installer makes before an update of the panel. */
export type PanelBackupKind = "scheduled" | "manual" | "update";

export interface PanelBackup {
  id: string;
  kind: PanelBackupKind;
  /** The ID of the restic snapshot, for "cf-agent panel restore --snapshot". */
  resticId: string;
  sizeBytes: number;
  target: string;
  createdAt: string;
}

export interface PanelBackups {
  data: PanelBackup[];
  /** The restic repository of the panel backups. Null when no backup target is set. */
  repository: string | null;
  /** Why the panel cannot make a backup now, or null. */
  unavailable: string | null;
  /** True when a backup of the panel is queued or runs. */
  running: boolean;
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/** Reads the backups of the panel, the newest first. */
export const listPanelBackups = () => call(() => live.request<PanelBackups>("GET", "/panel-backups"));

/** Starts a backup of the panel. The job ends when the backup is in the backup storage. */
export const backUpPanel = (): Promise<{ job: Promise<Job> }> =>
  call(() => live.request<{ job: live.ApiJob | null }>("POST", "/panel-backups")).then((r) => ({ job: track(r.job) }));
