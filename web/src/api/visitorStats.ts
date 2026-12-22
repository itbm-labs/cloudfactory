// Visitor statistics (docs/visitor-statistics.md): the agent of the server of a website counts
// the requests of the edge proxy for each day in UTC while the statistics are on. The Statistics
// tab loads this data when it opens, so it is not in the state of the store.

import * as live from "./live";
import { ApiError, track } from "./store";
import type { Job } from "./types";

export interface VisitorStatsDay {
  /** A day in UTC, for example "2026-11-14". */
  date: string;
  requests: number;
  pageViews: number;
  /** The unique visitors of the day. */
  visitors: number;
  bytes: number;
  botRequests: number;
}

export interface VisitorStatsCount {
  name: string;
  count: number;
}

export interface VisitorStats {
  enabled: boolean;
  /** False when the plan of the website does not include visitor statistics. */
  allowed: boolean;
  from: string;
  to: string;
  /** Each day of the range. Empty when the statistics are off. */
  days: VisitorStatsDay[];
  /** The sums of the days. The visitors are the sum of the daily unique visitors. */
  totals: Omit<VisitorStatsDay, "date"> & { clientErrors: number; serverErrors: number };
  pages: VisitorStatsCount[];
  referrers: VisitorStatsCount[];
  countries: VisitorStatsCount[];
  browsers: VisitorStatsCount[];
  bots: VisitorStatsCount[];
  statusCodes: VisitorStatsCount[];
  /** The attribution that the license of the country database asks for. */
  countryAttribution: { text: string; url: string; license: string } | null;
  /** False when the server has no country database: each country is "unknown". */
  countryDatabase: boolean;
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const base = (websiteId: string) => `/websites/${encodeURIComponent(websiteId)}/visitor-stats`;

/** The statistics of a range of days. With no range, the API gives the last 30 days. */
export const readVisitorStats = (websiteId: string, range?: { from: string; to: string }) =>
  call(() => live.request<VisitorStats>("GET", range ? `${base(websiteId)}?from=${range.from}&to=${range.to}` : base(websiteId)));

/** Turns the statistics on or off, and waits for the end of the job. */
export const setVisitorStats = (websiteId: string, enabled: boolean): Promise<Job> =>
  call(() => live.request<{ enabled: boolean; job: live.ApiJob }>("PUT", base(websiteId), { enabled })).then((r) => track(r.job));
