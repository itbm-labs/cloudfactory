// The WordPress tools (docs/wordpress.md): the plugins, the themes, the users, the one-time
// sign-in links, the debug mode and the allow list of wp-admin. Each change is a job that runs
// WP-CLI in the container of the website. The WordPress tab loads this data when it opens, so
// it is not in the state of the store.

import * as live from "./live";
import { ApiError, setSecurity, track } from "./store";
import type { Job, WebsiteSecurity, WordPressSite } from "./types";

export type WordPressItemKind = "plugin" | "theme";

/** A WordPress user from the last check. */
export interface WordPressUser {
  id: number;
  login: string;
  email: string;
  displayName: string;
  roles: string[];
}

/**
 * A one-time sign-in link. It works when the job is complete, one time. The time starts when
 * the agent writes the link to the site.
 */
export interface WordPressSignIn {
  url: string;
  expiresInSeconds: number;
  user: { id: number | null; login: string };
  job: Promise<Job>;
}

/** The statuses of the plugins that WordPress loads from other directories. The panel does not change them. */
export const FIXED_STATUSES = ["must-use", "dropin", "active-network"];

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const base = (websiteId: string) => `/websites/${encodeURIComponent(websiteId)}/wordpress`;
const items = (websiteId: string, kind: WordPressItemKind) => `${base(websiteId)}/${kind}s`;

/** True when the source is the address of a ZIP file and not a slug from WordPress.org. */
export const isPackageUrl = (source: string) => source.trim().startsWith("https://");

/**
 * Installs a plugin or a theme from WordPress.org or from the https address of a ZIP file. The
 * promise resolves when the API accepts the job. Then job resolves when the job ends.
 */
export const installItem = (websiteId: string, kind: WordPressItemKind, source: string, activate: boolean) =>
  call(() => live.request<{ job: live.ApiJob }>("POST", items(websiteId, kind), { source: source.trim(), activate })).then((r) => ({ job: track(r.job) }));

/** Activates or deactivates a plugin, or activates a theme. */
export const setItemActive = (websiteId: string, kind: WordPressItemKind, name: string, active: boolean) =>
  call(() => live.request<{ job: live.ApiJob }>("PATCH", `${items(websiteId, kind)}/${encodeURIComponent(name)}`, { active })).then((r) => track(r.job));

/** Deletes a plugin or a theme. A plugin runs its uninstall code first. */
export const deleteItem = (websiteId: string, kind: WordPressItemKind, name: string) =>
  call(() => live.request<{ job: live.ApiJob }>("DELETE", `${items(websiteId, kind)}/${encodeURIComponent(name)}`)).then((r) => track(r.job));

/** The users of the last check. checkedAt is null when the panel does not know them. */
export const readUsers = (websiteId: string) =>
  call(() => live.request<{ data: WordPressUser[]; checkedAt: string | null }>("GET", `${base(websiteId)}/users`));

/** Gives a user a new password. The API gives the password one time. */
export const setUserPassword = (websiteId: string, userId: number) =>
  call(() => live.request<{ password: string; job: live.ApiJob }>("POST", `${base(websiteId)}/users/${userId}/password`))
    .then((r) => ({ password: r.password, job: track(r.job) }));

/** Makes a one-time sign-in link. With no user, the link is for the first administrator. */
export const signIn = (websiteId: string, userId?: number): Promise<WordPressSignIn> =>
  call(() => live.request<Omit<WordPressSignIn, "job"> & { job: live.ApiJob }>("POST", `${base(websiteId)}/sign-in`, userId ? { userId } : {}))
    .then((r) => ({ ...r, job: track(r.job) }));

/** Turns the debug mode of WordPress on or off. A job changes wp-config.php. */
export const setDebug = (websiteId: string, debug: boolean) =>
  call(() => live.request<{ wordpress: WordPressSite; job: live.ApiJob | null }>("PATCH", base(websiteId), { debug })).then((r) => track(r.job));

/**
 * Turns the object cache on or off. The job also makes or removes the Valkey database of the
 * object cache (docs/wordpress.md#object-cache).
 */
export const setObjectCache = (websiteId: string, objectCache: boolean) =>
  call(() => live.request<{ wordpress: WordPressSite; job: live.ApiJob }>("PATCH", base(websiteId), { objectCache })).then((r) => track(r.job));

/** The parts of a staging copy that go to its live site. The uploads go only with the files. */
export interface StagingPublish {
  files: boolean;
  uploads: boolean;
  database: boolean;
}

/**
 * Publishes the WordPress site of a staging copy to its live site, after a restore point of the
 * live site (docs/wordpress.md#publish-a-staging-copy). The job is a job of the live site.
 */
export const publishStagingCopy = (websiteId: string, input: StagingPublish) =>
  call(() => live.request<{ job: live.ApiJob; liveWebsiteId: string }>("POST", `${base(websiteId)}/publish`, input)).then((r) => track(r.job));

/** The IP addresses and ranges that open wp-admin. An empty list opens it to all addresses. */
export const setAdminAllow = (websiteId: string, allow: string[]): Promise<WebsiteSecurity> =>
  setSecurity(websiteId, { wordpressAdmin: { allow } });
