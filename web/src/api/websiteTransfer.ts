// The transfer of a website to a different customer
// (docs/installation.md#transfer-a-website-to-a-different-customer). Only an administrator, or
// a reseller with the two customers below it. "Move" is a move to a different server
// (moveWebsite in the store).

import { givablePlans } from "./customerTree";
import * as live from "./live";
import { plansUnder } from "./resellerPlans";
import { ApiError, refresh } from "./store";
import type { Customer, Domain, Plan, State, Website } from "./types";

/** A database server that went with the website. The name and the port can be new. */
export interface TransferredDatabaseServer {
  id: string;
  name: string;
  port: number;
  previousName: string;
  previousPort: number;
}

/** What went with the website. */
export interface TransferResult {
  websites: string[];
  databaseServers: TransferredDatabaseServer[];
  mailDomains: string[];
  dnsZones: string[];
}

/**
 * Gives the website to a different customer. With no plan, the website keeps its plan when the
 * new customer can have it, and gets the plan of the new customer when it cannot. The panel
 * reads all data again, because the website, its database servers, its mail and its DNS zones
 * have a new customer.
 */
export async function transferWebsite(websiteId: string, customerId: string, planId?: string): Promise<TransferResult> {
  try {
    const r = await live.request<{ website: live.ApiWebsite; moved: TransferResult; jobs: live.ApiJob[] }>(
      "POST", `/websites/${encodeURIComponent(websiteId)}/transfer`, { customerId, ...(planId ? { planId } : {}) });
    await refresh();
    return r.moved;
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields);
    throw e;
  }
}

/**
 * The customers that can get the website: not its customer, not a suspended customer, and not
 * the account of the reseller. A customer below a suspended reseller is suspended too
 * (Customer::isSuspended in the API). A reseller transfers only between the customers below it.
 */
export function transferTargets(state: State, website: Website): Customer[] {
  const byId = new Map(state.customers.map((c) => [c.id, c]));
  const suspended = (c: Customer) => {
    const seen = new Set<string>();
    for (let x: Customer | undefined = c; x && !seen.has(x.id); x = x.resellerId ? byId.get(x.resellerId) : undefined) {
      if (x.suspended) return true;
      seen.add(x.id);
    }
    return false;
  };
  const own = state.session.user.role === "reseller" ? state.session.contextId : undefined;
  return state.customers.filter((c) => c.id !== website.customerId && c.id !== own && !suspended(c)).sort((a, b) => a.name.localeCompare(b.name));
}

/**
 * The plans that the user can give with a transfer to a customer. An administrator gives each
 * plan that the customer can have. A reseller selects a different plan only for a customer
 * directly below it, and only a plan that it can give or the plan of the customer
 * (WebsiteTransfer::prepare). For a customer deeper down, it can select only the plan of the
 * customer. With no plan, the website keeps its plan only when the provider of the customer can
 * give it (docs/resellers.md#transfer).
 */
export function transferPlans(state: State, to: Customer | undefined): Plan[] {
  if (state.session.user.role === "administrator") return plansUnder(state, to?.resellerId, to?.planId);
  if (to && to.resellerId === state.session.contextId) return givablePlans(state, to.planId);
  return state.plans.filter((p) => p.id === to?.planId);
}

const within = (name: string, domains: Domain[]) => domains.some((d) => name === d.name || name.endsWith(`.${d.name}`));

/**
 * What the panel gives to the new customer with the website, as far as the web panel knows:
 * the staging copies and the previews, the database servers of the databases, and the mail
 * domains and the DNS zones with the name of a domain or a name below one. The API decides.
 */
export function transferContents(state: State, website: Website) {
  const ids = new Set([website.id]);
  for (let size = 0; size !== ids.size;) {
    size = ids.size;
    for (const w of state.websites) {
      if (w.customerId === website.customerId && ((w.stagingOf && ids.has(w.stagingOf)) || (w.previewOf && ids.has(w.previewOf.websiteId)))) ids.add(w.id);
    }
  }
  const websites = state.websites.filter((w) => ids.has(w.id));
  const domains = websites.flatMap((w) => w.domains);
  const serverIds = new Set(state.databases.filter((d) => ids.has(d.websiteId) && d.databaseServerId).map((d) => d.databaseServerId));
  const byName = <T extends { name: string; customerId: string }>(items: T[]) =>
    items.filter((i) => i.customerId === website.customerId && within(i.name, domains)).sort((a, b) => a.name.localeCompare(b.name));
  return {
    copies: websites.filter((w) => w.id !== website.id).sort((a, b) => a.name.localeCompare(b.name)),
    databaseServers: state.databaseServers.filter((s) => serverIds.has(s.id)).sort((a, b) => a.name.localeCompare(b.name)),
    mailDomains: byName(state.mailDomains),
    dnsZones: byName(state.dnsZones),
  };
}
