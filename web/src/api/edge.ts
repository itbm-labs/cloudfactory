// The maintenance mode of a website, and the pages that the visitors see in place of a website
// (docs/edge.md). The pages load this data when they open, so it is not in the state of the store.

import * as live from "./live";
import { ApiError, refresh, track } from "./store";

/** The maintenance mode of a website in the edge proxy. */
export interface WebsiteMaintenance {
  enabled: boolean;
  /** The IP addresses and ranges that see the website, for example 203.0.113.0/24. */
  allow: string[];
  /** The message of this website. Null is the message of the brand. */
  message: string | null;
  since: string | null;
}

export type MaintenanceChange = Partial<{ enabled: boolean; allow: string[]; message: string | null }>;

/** The pages that the edge proxy and a new website show in place of the website. */
export type EdgePageName = "maintenance" | "suspended" | "stopped" | "newWebsite";

export const EDGE_PAGE_NAMES: EdgePageName[] = ["maintenance", "suspended", "stopped", "newWebsite"];

export interface EdgePageText {
  title: string | null;
  message: string | null;
}

export interface EdgePages {
  /** The texts that the brand changed. Null is the built-in text. */
  pages: Record<EdgePageName, EdgePageText>;
  defaults: Record<EdgePageName, { title: string; message: string }>;
}

/** The largest lengths of the texts (InputRules). */
export const MAX_TITLE = 120;
export const MAX_MESSAGE = 1000;

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const base = (websiteId: string) => `/websites/${encodeURIComponent(websiteId)}/maintenance`;

/** The maintenance mode, and the IP address of the user for "Allow my address". */
export const readMaintenance = (websiteId: string) =>
  call(() => live.request<{ maintenance: WebsiteMaintenance; yourAddress: string }>("GET", base(websiteId)));

/** Changes the maintenance mode. The panel saves the change at once, and a job applies it to the edge proxy. */
export const setMaintenance = (websiteId: string, change: MaintenanceChange) =>
  call(() => live.request<{ maintenance: WebsiteMaintenance; job: live.ApiJob | null }>("PATCH", base(websiteId), change)).then((r) => {
    void track(r.job);
    return r.maintenance;
  });

/** The HTML of the maintenance page. A message that is not undefined replaces the saved message. */
export const readMaintenancePage = (websiteId: string, message?: string) =>
  call(() => live.request<{ html: string }>("GET", message === undefined ? `${base(websiteId)}/page` : `${base(websiteId)}/page?message=${encodeURIComponent(message)}`)).then((r) => r.html);

/** The texts of the pages of the brand of the user: the default brand, or the brand of the reseller. */
export const readEdgePages = () => call(() => live.request<EdgePages>("GET", "/edge-pages"));

/** Saves the texts. The websites that show a page now get the new page at once. */
export const saveEdgePages = (pages: Partial<Record<EdgePageName, EdgePageText>>) =>
  call(() => live.request<EdgePages & { jobs: number }>("PUT", "/edge-pages", { pages })).then((r) => {
    if (r.jobs > 0) void refresh();
    return r;
  });

/** The HTML of a page with texts that are not saved. */
export const previewEdgePage = (page: EdgePageName, text: EdgePageText) =>
  call(() => live.request<{ html: string }>("POST", "/edge-pages/preview", { page, ...text })).then((r) => r.html);
