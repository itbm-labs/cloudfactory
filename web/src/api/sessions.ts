// Session controls (docs/security.md#session-controls): the sign-in sessions of the user, and
// the security policy of the panel. The pages load the data when they open, so it is not in
// the state of the store.

import * as live from "./live";
import { ApiError } from "./store";
import type { Confirmation } from "./types";

export interface Session {
  id: string;
  /** For example "Firefox on Linux". */
  device: string;
  ip: string | null;
  createdAt: string;
  lastUsedAt: string | null;
  expiresAt: string | null;
  /** The session of this browser. */
  current: boolean;
  /** A support session of the provider (docs/security.md#support-sessions). */
  support?: boolean;
}

export interface SecurityPolicy {
  /** IP addresses and networks in CIDR form. Empty: all networks. */
  administratorNetworks: string[];
  /** Domain names that nobody can add, with all of their sub-domains. */
  blockedDomains: string[];
  /** The address of this browser, as the panel sees it. */
  yourAddress: string;
}

async function call<T>(run: () => Promise<T>): Promise<T> {
  try {
    return await run();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

export function listSessions(): Promise<Session[]> {
  return call(async () => (await live.request<{ data: (Omit<Session, "id"> & { id: number })[] }>("GET", "/me/sessions")).data.map((s) => ({ ...s, id: String(s.id) })));
}

export function signOutSession(id: string): Promise<void> {
  return call(async () => { await live.request("DELETE", `/me/sessions/${id}`); });
}

/** Signs out all sessions except the session of this browser. */
export function signOutOtherSessions(): Promise<number> {
  return call(async () => (await live.request<{ signedOut: number }>("DELETE", "/me/sessions")).signedOut);
}

export function getSecurityPolicy(): Promise<SecurityPolicy> {
  return call(() => live.request<SecurityPolicy>("GET", "/security-policy"));
}

/** A change to the networks needs the password and, when TOTP is on, a code. */
export function saveSecurityPolicy(change: Partial<Omit<SecurityPolicy, "yourAddress">>, confirm?: Confirmation): Promise<SecurityPolicy> {
  return call(() => live.request<SecurityPolicy>("PUT", "/security-policy", {
    ...change,
    ...(confirm ? { password: confirm.password, totp: confirm.totp.trim() || undefined } : {}),
  }));
}
