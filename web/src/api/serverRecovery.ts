// G04: the recovery of a lost server onto different servers (ServerRecoveryController). The
// server page loads the recovery when the server is offline or lost, so it is not in the state
// of the store.

import * as live from "./live";
import { ApiError, refresh } from "./store";

/** The steps of a recovery, in order (ServerRecoveries::STEPS). */
export type RecoveryStep = "databaseServers" | "websites" | "storage" | "databases" | "users" | "data" | "settings" | "mailDomains" | "mailboxes" | "messages";

export interface RecoveryPlan {
  serverId: string;
  websites: { id: string; name: string; customerId: string; backupAt: string | null }[];
  databaseServers: { id: string; name: string; engine: string; customerId: string; databases: number }[];
  mailDomains: { id: string; name: string; customerId: string; mailboxes: number }[];
  /** A member of a mail cluster: its mail stays on the other members. */
  mailCluster: boolean;
  /** The buckets come back with no objects. */
  storageInstances: { id: string; customerId: string; customerName: string | null; buckets: number }[];
  /** The storage servers that can get the storage instances: healthy, ready, and with no storage instance of the same customers. */
  storageServers: { id: string; name: string; hostname: string }[];
}

export interface ServerRecovery {
  id: string;
  serverId: string;
  serverName: string;
  targetServerId: string | null;
  targetServerName: string | null;
  mailServerId: string | null;
  mailServerName: string | null;
  storageServerId: string | null;
  storageServerName: string | null;
  state: "running" | "failed" | "complete";
  step: RecoveryStep | null;
  steps: RecoveryStep[];
  error: string | null;
  notes: string[];
  websites: number;
  databaseServers: number;
  mailDomains: number;
  mailboxes: number;
  storageInstances: number;
  createdAt: string;
  finishedAt: string | null;
}

export interface MailboxPassword {
  address: string;
  password: string;
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/** The plan before a recovery, or the recovery when it started. */
export const getServerRecovery = (serverId: string) =>
  call(() => live.request<{ plan: RecoveryPlan | null; recovery: ServerRecovery | null }>("GET", `/servers/${serverId}/recovery`));

/** The servers that get the parts of the lost server. Only the servers that the lost server needs. */
export interface RecoveryTargets {
  serverId: string | null;
  mailServerId: string | null;
  storageServerId: string | null;
}

/**
 * Fences the lost server and starts the recovery. The answer has the new password of each
 * mailbox one time. The websites and the servers in the store change after the answer.
 */
export async function recoverServer(serverId: string, targets: RecoveryTargets): Promise<{ recovery: ServerRecovery; mailboxPasswords: MailboxPassword[] }> {
  const body = Object.fromEntries(Object.entries(targets).filter(([, id]) => id));
  const r = await call(() => live.request<{ recovery: ServerRecovery; mailboxPasswords: MailboxPassword[] }>("POST", `/servers/${serverId}/recovery`, body));
  await refresh();
  return r;
}

/** Sends again the jobs of the step that failed. */
export async function retryServerRecovery(serverId: string): Promise<ServerRecovery> {
  const r = await call(() => live.request<{ recovery: ServerRecovery }>("POST", `/servers/${serverId}/recovery/retry`));
  await refresh();
  return r.recovery;
}
