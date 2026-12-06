// The plans that resellers make (docs/plans.md#plans-of-a-reseller).

import type { Plan, State } from "./types";

/**
 * The plans that a customer below the reseller `resellerId` can have, and its websites and
 * database servers: the plans of the provider, and the plans of that reseller and of each
 * reseller above it. A plan of a reseller is only for the customers below that reseller. Give
 * null for a customer of the provider. `keep` stays in the list, for the current plan.
 */
export function plansUnder(state: State, resellerId: string | null | undefined, keep?: string): Plan[] {
  const above = new Set<string>();
  for (let id = resellerId; id && !above.has(id); id = state.customers.find((c) => c.id === id)?.resellerId) above.add(id);
  return state.plans.filter((p) => !p.resellerId || above.has(p.resellerId) || p.id === keep);
}

/** The plan of the reseller that made a plan: a plan of a reseller must fit in it. */
export function parentPlan(state: State, plan: Pick<Plan, "resellerId">): Plan | undefined {
  const reseller = state.customers.find((c) => c.id === plan.resellerId);
  return reseller && state.plans.find((p) => p.id === reseller.planId);
}
