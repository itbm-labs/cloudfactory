// G15: the deleted websites and mailboxes that a user can restore while their backups stay
// (DeletedWebsiteController, DeletedMailboxController). The pages load the lists when they
// open, so they are not in the state of the store.

import * as live from "./live";
import { ApiError, refresh } from "./store";
import type { WebsiteKind } from "./types";

/** The steps of the restore of a deleted website, in order (WebsiteRebuild::STEPS). */
export type RestoreStep = "website" | "databases" | "users" | "data" | "settings";

export interface DeletedWebsite {
  id: string;
  name: string;
  kind: WebsiteKind;
  customerId: string;
  customerName: string | null;
  serverId: string;
  domains: string[];
  databases: string[];
  /** The time of the newest backup of the files. */
  backupAt: string | null;
  deletedAt: string;
  /** After this time, the panel removes the backups. */
  removeAfter: string;
  /** The restore that runs or that failed. */
  restore: { step: RestoreStep; error: string | null } | null;
  canRestore: boolean;
}

export interface DeletedMailbox {
  id: string;
  address: string;
  domainId: string;
  customerId: string;
  customerName: string | null;
  quotaBytes: number;
  encrypted: boolean;
  backupAt: string | null;
  messages: number | null;
  deletedAt: string;
  removeAfter: string;
  canRestore: boolean;
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/** The deleted websites, the newest removal first. */
export const listDeletedWebsites = () =>
  call(() => live.request<{ data: DeletedWebsite[] }>("GET", "/deleted-websites").then((r) => r.data));

/** The deleted mailboxes, the newest removal first. */
export const listDeletedMailboxes = () =>
  call(() => live.request<{ data: DeletedMailbox[] }>("GET", "/deleted-mailboxes").then((r) => r.data));

/**
 * Starts the restore of a deleted website, or starts the jobs that failed again. The website
 * is in the store again after the answer.
 */
export async function restoreDeletedWebsite(id: string): Promise<{ websiteId: string; notes: string[] }> {
  const r = await call(() => live.request<{ website: { id: string }; notes: string[] }>("POST", `/deleted-websites/${id}/restore`));
  await refresh();
  return { websiteId: r.website.id, notes: r.notes };
}

/** Makes a deleted mailbox again. The answer has its new password one time. */
export async function restoreDeletedMailbox(id: string): Promise<{ mailboxId: string; password: string }> {
  const r = await call(() => live.request<{ mailbox: { id: string }; password: string }>("POST", `/deleted-mailboxes/${id}/restore`));
  await refresh();
  return { mailboxId: r.mailbox.id, password: r.password };
}
