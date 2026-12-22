// G20: the update of the panel to a new release (PanelUpdateController). The page "Images and
// updates" loads it when it opens, so it is not in the state of the store.

import * as live from "./live";
import { ApiError, track } from "./store";
import type { Job } from "./types";

/** The stage "wait_agent" has no job: the panel waits for the report of the new agent. */
export type PanelUpdateStage = "check" | "backup" | "agent" | "wait_agent" | "panel";

export interface PanelUpdate {
  id: string;
  fromVersion: string;
  toVersion: string;
  state: "running" | "done" | "failed";
  /** The current stage, or the last stage of an update that ended. */
  stage: PanelUpdateStage;
  /** The job of the current stage. Null in the stage "wait_agent". */
  jobId: string | null;
  skipBackup: boolean;
  /** True when the update installed the agent of the release. */
  agentReplaced: boolean;
  error: string | null;
  startedAt: string;
  finishedAt: string | null;
}

export interface PanelUpdateState {
  /** The version of the panel that operates now, for example "0.4.0". */
  currentVersion: string;
  release: {
    /** The newest signed release that is newer than the panel, or null. */
    version: string | null;
    checkedAt: string | null;
    /** The error of the last check, or null. */
    error: string | null;
  };
  /** The last update, or null. */
  update: PanelUpdate | null;
  /** Why the panel cannot make a backup before the update, or null. */
  backupUnavailable: string | null;
  /** Why an update cannot start now, or null. */
  blocked: string | null;
}

/**
 * The page loads the web panel of the new release. version is the version of the panel at the
 * first read since the page loaded: it stays when the card closes and opens again. The tests
 * replace reload.
 */
export const page: { reload: () => void; version?: string } = { reload: () => window.location.reload() };

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/** Reads the release of the panel and the state of the last update. */
export const readPanelUpdate = () => call(() => live.request<PanelUpdateState>("GET", "/panel/update"));

/** Checks the registry for a new release now. */
export const checkPanelRelease = () => call(() => live.request<PanelUpdateState>("POST", "/panel/update/check"));

/** Starts the update to the available release. The job is the check of the release. */
export const updatePanel = (version: string, skipBackup: boolean): Promise<{ update: PanelUpdate; job: Promise<Job> }> =>
  call(() => live.request<{ update: PanelUpdate; job: live.ApiJob }>("POST", "/panel/update", { version, skipBackup }))
    .then((r) => ({ update: r.update, job: track(r.job) }));

/**
 * Follows the job of a stage that the panel started by itself, so that the store has the job
 * and its progress. An error does not matter: the next read of the update shows the state.
 */
export function followPanelJob(id: string): void {
  void live.request<{ data: live.ApiJob }>("GET", `/jobs/${id}`).then((r) => track(r.data)).catch(() => {});
}
