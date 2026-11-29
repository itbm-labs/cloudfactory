// The transfer of a website to a different customer
// (docs/installation.md#transfer-a-website-to-a-different-customer). Only an administrator, or
// a reseller with the two customers below it. "Move" is a move to a different server
// (moveWebsite in the store).

import * as live from "./live";
import { ApiError, refresh } from "./store";
import type { Domain, State, Website } from "./types";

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
