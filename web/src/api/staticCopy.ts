// The static copy of a WordPress site (docs/edge.md#static-copy). The card loads this data when
// it opens, so it is not in the state of the store.

import * as live from "./live";
import { ApiError, track } from "./store";

/** The static copy of a WordPress site. */
export interface StaticCopy {
  /** True when the edge proxy gives the copy to the visitors. */
  serving: boolean;
  /** The end of the last publication, or null when there is no copy. */
  publishedAt: string | null;
  /** The number of files of the copy. */
  files: number | null;
  /** The address of the copy: the primary domain with https. */
  destinationUrl: string;
}

export interface StaticCopyAnswer {
  staticCopy: StaticCopy;
  /** True when the website has a WordPress site that is ready. */
  wordpress: boolean;
  /** True when only panel users can open the website. The visitors then do not get the copy. */
  panelOnly: boolean;
}

/** The titles of the jobs of the static copy (StaticCopyController). */
export const STATIC_JOB_TITLES = ["Publish static copy", "Serve static copy", "Serve WordPress"];

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const base = (websiteId: string) => `/websites/${encodeURIComponent(websiteId)}/static-copy`;

export const readStaticCopy = (websiteId: string) => call(() => live.request<StaticCopyAnswer>("GET", base(websiteId)));

/** Gives the copy to the visitors, or WordPress again. A job applies the change to the edge proxy. */
export const setServing = (websiteId: string, serving: boolean) =>
  call(() => live.request<StaticCopyAnswer & { job: live.ApiJob | null }>("PATCH", base(websiteId), { serving })).then(({ job, ...answer }) => {
    void track(job);
    return answer;
  });

/** Makes the copy again with Staatic. */
export const publishStaticCopy = (websiteId: string) =>
  call(() => live.request<{ job: live.ApiJob }>("POST", `${base(websiteId)}/publish`)).then((r) => {
    void track(r.job);
  });
