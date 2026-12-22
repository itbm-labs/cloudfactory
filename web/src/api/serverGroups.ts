// Server groups and the placement of new websites (docs/server-groups.md). A plan with a group
// puts its new websites only on the servers of the group. The pages load this data when they
// open, so it is not in the state of the store.

import * as live from "./live";
import { ApiError } from "./store";

/** The rule that selects the server of a new website (App\Services\Placement). */
export type PlacementPolicy = "fewest-websites" | "least-load" | "random";

export interface ServerGroup {
  id: string;
  name: string;
  description: string | null;
  placement: PlacementPolicy;
  /** True: only the plans with this group can use its servers. */
  reserved: boolean;
  /** The number of servers in the group. */
  servers: number;
  /** The number of plans that use the group. */
  plans: number;
  createdAt: string | null;
}

export interface ServerGroupInput {
  name: string;
  description: string | null;
  placement: PlacementPolicy;
  reserved: boolean;
}

/** The policies, in the order of the API, with a label and a description. */
export const PLACEMENT: Record<PlacementPolicy, { label: string; description: string }> = {
  "fewest-websites": { label: "Fewest websites", description: "The server with the fewest websites gets the new website." },
  "least-load": { label: "Least load", description: "The server with the lowest CPU or memory use in the last 30 minutes gets the new website. A server with no use data comes last." },
  random: { label: "Random", description: "A random server gets the new website." },
};

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const one = (id: string) => `/server-groups/${encodeURIComponent(id)}`;

export const listServerGroups = () =>
  call(() => live.request<{ data: ServerGroup[] }>("GET", "/server-groups")).then((r) => r.data);

export const addServerGroup = (input: ServerGroupInput) =>
  call(() => live.request<ServerGroup>("POST", "/server-groups", input));

export const setServerGroup = (id: string, input: Partial<ServerGroupInput>) =>
  call(() => live.request<ServerGroup>("PATCH", one(id), input));

export const removeServerGroup = (id: string) =>
  call(() => live.request<void>("DELETE", one(id)));

/** The policy of the plans with no server group. */
export const readPlacement = () =>
  call(() => live.request<{ policy: PlacementPolicy }>("GET", "/server-groups/placement")).then((r) => r.policy);

export const setPlacement = (policy: PlacementPolicy) =>
  call(() => live.request<{ policy: PlacementPolicy }>("PUT", "/server-groups/placement", { policy })).then((r) => r.policy);
