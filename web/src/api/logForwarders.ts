// Log forwarding (docs/log-forwarding.md): the agent of the server of a website sends the access
// log, the output and the errors of the website to a syslog server, Grafana Loki or an HTTP log
// intake. The Logs tab loads this data when it opens, so it is not in the state of the store.

import * as live from "./live";
import { ApiError, track } from "./store";

export type LogForwarderKind = "syslog" | "loki" | "http";
export type LogSource = "access" | "output" | "error";

export const LOG_SOURCES: LogSource[] = ["access", "output", "error"];

/** The state from the agent since its last start. */
export interface LogForwarderState {
  sent: number;
  dropped: number;
  lastError: string | null;
  lastSentAt: string | null;
}

export interface LogForwarder {
  id: string;
  kind: LogForwarderKind;
  name: string;
  url: string;
  sources: LogSource[];
  enabled: boolean;
  /** The API never gives the credentials. */
  hasCredentials: boolean;
  createdAt: string;
  /** Null when the agent did not answer, or when the forwarder is off. */
  state: LogForwarderState | null;
}

export interface LogForwarderCredentials {
  username?: string;
  password?: string;
  token?: string;
  tenant?: string;
  headerName?: string;
  headerValue?: string;
}

export interface LogForwarderInput {
  kind: LogForwarderKind;
  name: string;
  url: string;
  sources: LogSource[];
  enabled: boolean;
  /** Not given: a change keeps the credentials. Null: no credentials. */
  credentials?: LogForwarderCredentials | null;
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const base = (websiteId: string) => `/websites/${encodeURIComponent(websiteId)}/log-forwarders`;
const one = (websiteId: string, id: string) => `${base(websiteId)}/${encodeURIComponent(id)}`;

/** The forwarders of a website, and the number that its plan permits. */
export const listLogForwarders = (websiteId: string) =>
  call(() => live.request<{ data: LogForwarder[]; limit: number }>("GET", base(websiteId))).then((r) => ({ forwarders: r.data, limit: r.limit }));

export const addLogForwarder = (websiteId: string, input: LogForwarderInput) =>
  call(() => live.request<{ logForwarder: LogForwarder; job: live.ApiJob }>("POST", base(websiteId), input)).then((r) => {
    void track(r.job);
    return r.logForwarder;
  });

export const setLogForwarder = (websiteId: string, id: string, input: Partial<LogForwarderInput>) =>
  call(() => live.request<{ logForwarder: LogForwarder; job: live.ApiJob }>("PATCH", one(websiteId, id), input)).then((r) => {
    void track(r.job);
    return r.logForwarder;
  });

export const removeLogForwarder = (websiteId: string, id: string) =>
  call(() => live.request<{ job: live.ApiJob }>("DELETE", one(websiteId, id))).then((r) => { void track(r.job); });

/** Sends one test entry now. An error of the destination is an ApiError with its text. */
export const testLogForwarder = (websiteId: string, id: string) =>
  call(() => live.request<{ ok: boolean }>("POST", `${one(websiteId, id)}/test`)).then(() => undefined);

/** The host of the address, for the list. */
export function forwarderHost(url: string): string {
  const m = /^[a-z+]+:\/\/(\[[^\]]+\]|[^/:?]+)(:\d+)?/i.exec(url);
  return m ? m[1] + (m[2] ?? "") : url;
}
