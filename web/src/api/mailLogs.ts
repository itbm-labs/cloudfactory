// The delivery log of the mail servers: one entry for each step of a message. The agent reads
// it from the journal of the server. The pages load it when they open, so it is not in the
// state of the store.

import * as live from "./live";
import { ApiError } from "./store";

/** The state of a message after one step (InputRules::MAIL_LOG_STATUSES). */
export type MailLogStatus = "accepted" | "delivered" | "junk" | "deferred" | "bounced" | "refused";

/** The statuses in the order of the filters and of the documentation. */
export const MAIL_LOG_STATUSES: readonly MailLogStatus[] = ["accepted", "delivered", "junk", "deferred", "bounced", "refused"];

export interface MailLogEntry {
  at: string;
  status: MailLogStatus;
  /** The event of the mail server, for example "delivery.delivered". */
  event: string;
  queueId: string | null;
  /** "" for a bounce message: it has no sender. */
  sender: string;
  recipients: string[];
  /** The mailbox that sent or received the message. */
  account: string | null;
  /** The other mail server. */
  remote: string | null;
  /** The SMTP reply code. */
  code: number | null;
  detail: string;
  size: number | null;
}

export interface MailLogResult {
  /** The newest entry first. */
  entries: MailLogEntry[];
  /** The cursor of the older entries, or null when there are no more. */
  next: string | null;
  /** The search read the log back to this time. The next page reads further back. Null: the search read the log back to its start. */
  readBackTo: string | null;
  /** True when a member of a mail cluster did not answer. */
  partial: boolean;
}

export interface MailLogQuery {
  /** Only for a server: the mail domain to show. */
  domain?: string;
  address?: string;
  status?: MailLogStatus[];
  q?: string;
  from?: string;
  to?: string;
  cursor?: string;
  limit?: number;
}

export type MailLogTarget = { domainId: string } | { serverId: string };

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/** Searches the delivery log of a mail domain, or of the mail server of a server (administrators only). */
export function searchMailLogs(target: MailLogTarget, query: MailLogQuery): Promise<MailLogResult> {
  const params = new URLSearchParams();
  const server = "serverId" in target;
  if (server && query.domain?.trim()) params.set("domain", query.domain.trim());
  if (query.address?.trim()) params.set("address", query.address.trim());
  if (query.status?.length) params.set("status", query.status.join(","));
  if (query.q?.trim()) params.set("q", query.q.trim());
  if (query.from) params.set("from", query.from);
  if (query.to) params.set("to", query.to);
  if (query.cursor) params.set("cursor", query.cursor);
  if (query.limit) params.set("limit", String(query.limit));
  const base = server ? `/servers/${encodeURIComponent(target.serverId)}/mail/logs` : `/mail/domains/${encodeURIComponent(target.domainId)}/logs`;
  const search = params.toString();
  return call(() => live.request<MailLogResult>("GET", search ? `${base}?${search}` : base));
}
