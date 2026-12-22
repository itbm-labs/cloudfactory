// G18: the backup settings of a website (BackupSettingsController). The backups tab of a
// website loads them when it opens, so they are not in the state of the store.

import * as live from "./live";
import { ApiError } from "./store";

export interface BackupSettings {
  /** False when the panel makes no scheduled backups of the website. A user can still make a backup. */
  enabled: boolean;
  /** The paths in the website that the backups leave out, for example "/public/wp-content/cache". */
  excludes: string[];
  /** The number of scheduled backups each day: the plan limit backupsPerDay. */
  backupsPerDay: number;
  /** The times of the scheduled backups, in UTC, for example ["03:00", "15:00"]. */
  times: string[];
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

export const showBackupSettings = (websiteId: string) => call(() => live.request<BackupSettings>("GET", `/websites/${websiteId}/backup-settings`));

/** Only an administrator or a reseller can change "enabled". */
export const updateBackupSettings = (websiteId: string, settings: Partial<Pick<BackupSettings, "enabled" | "excludes">>) =>
  call(() => live.request<BackupSettings>("PUT", `/websites/${websiteId}/backup-settings`, settings));
