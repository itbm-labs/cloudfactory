// The panel-only mode of a website in the edge proxy (docs/edge.md#panel-users-only). The card
// loads this data when it opens, so it is not in the state of the store.

import * as live from "./live";
import { ApiError, track } from "./store";

/** Who can open a website. */
export interface WebsiteAccess {
  /** True when only the users of the panel who can see the website can open it. */
  panelOnly: boolean;
}

/** The titles of the jobs that apply a change (AccessController). */
export const ACCESS_JOB_TITLES = ["Allow only panel users", "Allow all visitors", "Sign out all users of the website"];

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const base = (websiteId: string) => `/websites/${encodeURIComponent(websiteId)}/access`;

export const readAccess = (websiteId: string) => call(() => live.request<{ access: WebsiteAccess }>("GET", base(websiteId))).then((r) => r.access);

/** Changes who can open the website. The panel saves the change at once, and a job applies it to the edge proxy. */
export const setPanelOnly = (websiteId: string, panelOnly: boolean) =>
  call(() => live.request<{ access: WebsiteAccess; job: live.ApiJob | null }>("PATCH", base(websiteId), { panelOnly })).then((r) => {
    void track(r.job);
    return r.access;
  });

/** Makes a new access key. Each user must open the website from the panel again. */
export const signOutAllUsers = (websiteId: string) =>
  call(() => live.request<{ job: live.ApiJob }>("POST", `${base(websiteId)}/sign-out`)).then((r) => {
    void track(r.job);
  });

/**
 * The address that signs the user in to the website, with a one-time ticket for 60 seconds.
 * "to" is the https address on the website to open after the sign-in.
 */
export const openTicket = (websiteId: string, to?: string | null) =>
  call(() => live.request<{ url: string }>("POST", `${base(websiteId)}/ticket`, { to: to ?? null })).then((r) => r.url);
