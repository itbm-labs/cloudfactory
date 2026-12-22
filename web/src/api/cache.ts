// The page cache of a website in the edge proxy (docs/edge.md#page-cache). The tab loads this
// data when it opens, so it is not in the state of the store.

import * as live from "./live";
import { ApiError, track } from "./store";

/** The page cache of a website. */
export interface WebsiteCache {
  enabled: boolean;
  /** The time that the edge proxy keeps a page. */
  ttlSeconds: number;
  /** The paths that the cache does not keep. A path that ends with "/" is the directory. */
  exclude: string[];
}

export interface CacheAnswer {
  cache: WebsiteCache;
  /** True when the plan of the website permits a page cache. */
  planAllows: boolean;
  /** True when only panel users can open the website. Such a website has no page cache. */
  panelOnly: boolean;
}

export type CacheChange = Partial<WebsiteCache>;

/** The times that the form offers. The API accepts each value from 60 to 86400 seconds. */
export const CACHE_TIMES: [number, string][] = [
  [60, "1 minute"],
  [300, "5 minutes"],
  [600, "10 minutes"],
  [1800, "30 minutes"],
  [3600, "1 hour"],
  [21600, "6 hours"],
  [86400, "24 hours"],
];

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const base = (websiteId: string) => `/websites/${encodeURIComponent(websiteId)}/cache`;

export const readCache = (websiteId: string) => call(() => live.request<CacheAnswer>("GET", base(websiteId)));

/** Changes the page cache. The panel saves the change at once, and a job applies it to the edge proxy. */
export const setCache = (websiteId: string, change: CacheChange) =>
  call(() => live.request<CacheAnswer & { job: live.ApiJob | null }>("PATCH", base(websiteId), change)).then((r) => {
    void track(r.job);
    return { cache: r.cache, planAllows: r.planAllows, panelOnly: r.panelOnly };
  });

/** Removes the pages of the website from the cache. A job removes them. */
export const purgeCache = (websiteId: string) =>
  call(() => live.request<{ job: live.ApiJob }>("POST", `${base(websiteId)}/purge`)).then((r) => {
    void track(r.job);
  });
