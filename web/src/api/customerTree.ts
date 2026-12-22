// The tree of the customers below a reseller (docs/resellers.md). A customer of a reseller can
// be a reseller too, with no limit on the number of levels. The direct reseller of a customer is
// its provider. isBelow is in selectors.ts, because inContext uses it and live.ts imports the
// selectors.

import * as live from "./live";
import { plansUnder } from "./resellerPlans";
import { ApiError, refresh } from "./store";
import type { Customer, Plan, State } from "./types";

// The customers directly below each reseller, for each list of customers. The store makes a new
// list after each change.
const childrenOf = new WeakMap<Customer[], Map<string, string[]>>();

/** The customer and each customer below it, at all depths. */
export function treeIds(state: State, id: string): string[] {
  let children = childrenOf.get(state.customers);
  if (!children) {
    children = new Map();
    for (const c of state.customers) {
      if (!c.resellerId) continue;
      const list = children.get(c.resellerId);
      if (list) list.push(c.id);
      else children.set(c.resellerId, [c.id]);
    }
    childrenOf.set(state.customers, children);
  }
  // The walk stops at a loop in bad data.
  const ids = [id];
  const seen = new Set(ids);
  for (let i = 0; i < ids.length; i++) {
    for (const child of children.get(ids[i]) ?? []) {
      if (!seen.has(child)) {
        seen.add(child);
        ids.push(child);
      }
    }
  }
  return ids;
}

/**
 * The suspended customer that stops the customer: the customer itself, else the nearest
 * reseller above it with a suspension. A customer below a suspended reseller is suspended too
 * (Customer::isSuspended in the API). Undefined when nothing stops the customer.
 */
export function suspendedBy(state: State, c: Customer): Customer | undefined {
  const byId = new Map(state.customers.map((x) => [x.id, x]));
  const seen = new Set<string>();
  // The walk stops at a loop in bad data.
  for (let x: Customer | undefined = c; x && !seen.has(x.id); x = x.resellerId ? byId.get(x.resellerId) : undefined) {
    if (x.suspended) return x;
    seen.add(x.id);
  }
  return undefined;
}

/**
 * True when the user changes the plan, the allowed plans and the suspension of the customer,
 * and selects the plans of its websites and database servers: an administrator, or its direct
 * reseller.
 */
export function isProviderOf(state: State, c: Customer): boolean {
  const role = state.session.user.role;
  return role === "administrator" || (role === "reseller" && !!c.resellerId && c.resellerId === state.session.contextId);
}

/**
 * The plans that the reseller `id` can give to its customers: its own plan, the plans that its
 * provider lets it give (Customer.allowedPlanIds of its record) and the plans that it made.
 * `keep` stays in the list, for the current plan. The list keeps the order of the plans of the
 * state.
 */
export function plansOfReseller(state: State, id: string, keep?: string): Plan[] {
  const reseller = state.customers.find((c) => c.id === id);
  const allowed = new Set(reseller?.allowedPlanIds ?? (reseller ? [reseller.planId] : []));
  return state.plans.filter((p) => allowed.has(p.id) || (!!p.resellerId && p.resellerId === id) || p.id === keep);
}

/**
 * The plans that the reseller of the selected account can give to its customers
 * (plansOfReseller). A reseller can see more plans than it can give, for example the plans that
 * the resellers below it made.
 */
export function givablePlans(state: State, keep?: string): Plan[] {
  return plansOfReseller(state, state.session.contextId, keep);
}

/**
 * The plans that the user can give to a customer below the reseller `resellerId` (null or
 * undefined: a customer of the panel). An administrator gives each plan below that reseller
 * (plansUnder). A reseller gives only the plans that it can give (givablePlans).
 */
export function plansToGive(state: State, resellerId: string | null | undefined, keep?: string): Plan[] {
  return state.session.user.role === "administrator" ? plansUnder(state, resellerId, keep) : givablePlans(state, keep);
}

/**
 * The name of the provider of a customer: the provider of the account for the own account, and
 * the direct reseller for each other customer. Undefined for a customer of the panel.
 */
export function providerName(state: State, c: Customer): string | undefined {
  if (state.session.user.role !== "administrator" && c.id === state.session.contextId) return state.account?.provider?.name;
  return c.resellerId ? state.customers.find((x) => x.id === c.resellerId)?.name : undefined;
}

/**
 * Sets the plans that a reseller can give to its customers, in addition to its own plan and the
 * plans that it makes. Only an administrator or the direct reseller can set them. An empty list
 * removes all. The panel then reads the data again.
 */
export async function setAllowedPlans(customerId: string, planIds: string[]): Promise<void> {
  try {
    await live.request("PATCH", `/customers/${encodeURIComponent(customerId)}`, { allowedPlanIds: planIds });
    await refresh();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}
