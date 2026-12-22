// The features of a plan (api/app/Plans/Features). A feature is a switch or a limit, for
// example "Staging websites" or "Storage buckets". The plans page loads the list when it opens,
// so the list is not in the state of the store.

import * as live from "./live";
import { ApiError } from "./store";

export interface PlanFeature {
  key: string;
  kind: "switch" | "limit";
  label: string;
  description: string;
  /** The value of a plan that does not set the feature. */
  default: boolean | number;
  /** A limit only: the unit and the largest value. */
  unit?: "count" | "bytes" | "per-second";
  max?: number;
}

/** The value of each feature of a plan, by the key of the feature. */
export type PlanFeatureValues = Record<string, boolean | number>;

export async function listPlanFeatures(): Promise<PlanFeature[]> {
  try {
    return (await live.request<{ data: PlanFeature[] }>("GET", "/plan-features")).data;
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}
