// G18: the download of a backup (BackupDownloadController). The panel prepares an archive of
// one snapshot in the format of an account export. The backups of a website load the list when
// they open, so it is not in the state of the store.

import * as live from "./live";
import { ApiError } from "./store";
import type { AccountExport } from "./types";

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/** The downloads of the backups of a website, the newest first. */
export const listBackupDownloads = (websiteId: string) =>
  call(() => live.request<{ data: AccountExport[] }>("GET", `/websites/${websiteId}/backup-downloads`).then((r) => r.data));

/** Starts the download of a snapshot. A second start of the same snapshot gives the same download. */
export const startBackupDownload = (websiteId: string, snapshotId: string) =>
  call(() => live.request<AccountExport>("POST", `/websites/${websiteId}/snapshots/${snapshotId}/download`));
