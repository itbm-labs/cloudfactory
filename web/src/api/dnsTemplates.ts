// DNS zone templates: the records that the panel adds to each new zone (docs/dns.md#zone-templates).
// The administrator changes the default template. A reseller changes the template of its brand.
// The cards load this data when they open, so it is not in the state of the store.

import * as live from "./live";
import { ApiError } from "./store";
import type { DnsRecordType } from "./types";

/** A record of a template. The name and the value can have variables, for example {domain}. */
export interface DnsTemplateRecord {
  name: string;
  type: DnsRecordType;
  ttl: number;
  value: string;
  priority: number | null;
  /** Only for A, AAAA and CNAME records: the proxy at a DNS provider with a proxy, for example Cloudflare. */
  proxied: boolean | null;
}

export interface DnsTemplate {
  /** Empty: the brand has no template. */
  records: DnsTemplateRecord[];
  /** The values of the variables that do not change with the zone. Null: each zone gives the value. */
  variables: { domain: string | null; ipv4: string | null; ipv6: string | null; mailHost: string | null };
  /** A reseller: the number of records that its zones get when it has no template. Null for the default template. */
  fallbackRecords: number | null;
  updatedAt: string | null;
}

/** The records of the template in a new zone: the records that the panel added, and the records that it skipped. */
export interface DnsTemplateResult {
  added: { line: number; name: string; type: DnsRecordType; value: string; ttl: number; priority: number | null; proxied: boolean | null }[];
  skipped: { line: number; text: string; code: "variable" | "website" | "invalid"; reason: string }[];
}

/** "default": the default template of the panel (an administrator). "reseller": the template of the reseller of the user. */
export type DnsTemplateScope = "default" | "reseller";

/** The most records of a template (Templates::MAX_RECORDS). */
export const MAX_TEMPLATE_RECORDS = 50;

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const path = (scope: DnsTemplateScope) => (scope === "default" ? "/brand/default/dns-template" : "/brand/dns-template");

export const readDnsTemplate = (scope: DnsTemplateScope) => call(() => live.request<DnsTemplate>("GET", path(scope)));

/** Saves the records. An empty list removes the template. */
export const saveDnsTemplate = (scope: DnsTemplateScope, records: DnsTemplateRecord[]) =>
  call(() => live.request<DnsTemplate>("PUT", path(scope), { records }));
