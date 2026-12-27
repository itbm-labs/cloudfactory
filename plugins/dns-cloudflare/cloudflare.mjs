// The Cloudflare side of the plugin: the four operations of the contract cf-dns-provider/1.
// It has no dependencies. Refer to docs/plugins.md#dns-providers.
//
// The panel keeps the records. "sync" makes the records at Cloudflare the same as the records
// of the panel, for the types that the panel manages. Records of other types stay, and so do
// the NS records of the zone itself and the HTTPS and SVCB records with a SvcParam that the
// panel does not take. The panel is also the source of the proxy setting of each A, AAAA and
// CNAME record ("proxied").

/**
 * The record types that the plugin manages: the "types" of the provider in plugin.json. The plugin
 * does not change records of other types.
 */
export const TYPES = ["A", "AAAA", "CNAME", "HTTPS", "SVCB", "MX", "TXT", "SRV", "CAA", "TLSA", "NS", "DS"];

/** The record types that can go through the proxy of Cloudflare. */
export const PROXY_TYPES = ["A", "AAAA", "CNAME"];

/** The TTL of Cloudflare for "automatic" (1). Cloudflare uses 300 seconds for it. */
const AUTO_TTL = 300;

/** The largest TTL that Cloudflare accepts. */
const MAX_TTL = 86400;

/** An error that the panel shows to the user. "status" is the HTTP status of the answer to the panel. */
export class ProviderError extends Error {
  constructor(message, status = 502) {
    super(message);
    this.status = status;
  }
}

/** A client of the Cloudflare API v4, with an API token. */
export class Cloudflare {
  constructor({ token, base = "https://api.cloudflare.com/client/v4", timeout = 20000, fetch: fetcher = globalThis.fetch } = {}) {
    this.token = token;
    this.base = base.replace(/\/$/, "");
    this.timeout = timeout;
    this.fetch = fetcher;
  }

  async call(method, path, body) {
    let r;
    try {
      r = await this.fetch(`${this.base}${path}`, {
        method,
        headers: { Authorization: `Bearer ${this.token}`, "Content-Type": "application/json", Accept: "application/json" },
        body: body === undefined ? undefined : JSON.stringify(body),
        signal: AbortSignal.timeout(this.timeout),
      });
    } catch (error) {
      throw new ProviderError(`Cloudflare did not answer: ${error.message}`);
    }
    const text = await r.text();
    let data;
    try {
      data = text ? JSON.parse(text) : {};
    } catch {
      data = null;
    }
    if (data === null || typeof data !== "object") {
      throw new ProviderError(`Cloudflare did not answer correctly (HTTP status ${r.status}).`, 502);
    }
    if (!r.ok || data.success === false) {
      const first = (data.errors ?? [])[0];
      const detail = first ? `${first.message}${first.code ? ` (code ${first.code})` : ""}` : `HTTP status ${r.status}`;
      // A 4xx answer of Cloudflare (other than 429 rate limit) is a problem of the token or of the request.
      const retry = r.status >= 500 || r.status === 429;
      throw new ProviderError(`Cloudflare refused the request: ${detail}`, retry ? 502 : 422);
    }
    return data;
  }

  /** All the pages of a list. */
  async all(path) {
    const out = [];
    for (let page = 1; page <= 100; page++) {
      const sep = path.includes("?") ? "&" : "?";
      const data = await this.call("GET", `${path}${sep}page=${page}&per_page=1000`);
      out.push(...(data.result ?? []));
      const pages = data.result_info?.total_pages ?? 1;
      if (page >= pages || (data.result ?? []).length === 0) return out;
    }
    return out;
  }
}

/** The zone at Cloudflare, or null. */
async function findZone(cf, name, accountId) {
  const query = `/zones?name=${encodeURIComponent(name)}${accountId ? `&account.id=${encodeURIComponent(accountId)}` : ""}`;
  const data = await cf.call("GET", query);
  return (data.result ?? []).find((z) => String(z.name ?? "").toLowerCase() === name) ?? null;
}

/** The full name of a record. */
const absolute = (zone, name) => (name === "@" ? zone : `${name}.${zone}`);

/** The name of a record in the zone: "@" or, for example, "www". */
function relative(zone, name) {
  const n = name.toLowerCase().replace(/\.$/, "");
  return n === zone ? "@" : n.endsWith(`.${zone}`) ? n.slice(0, -zone.length - 1) : n;
}

/** The text of a TXT record in quotation marks, in parts of 255 characters, as Cloudflare wants it. */
export function quoteTxt(text) {
  const parts = [];
  for (let i = 0; i < text.length; i += 255) parts.push(text.slice(i, i + 255));
  return parts.map((p) => `"${p.replace(/\\/g, "\\\\").replace(/"/g, '\\"')}"`).join(" ");
}

/** The text of a TXT record of Cloudflare, with no quotation marks. Parts are joined. */
export function unquoteTxt(content) {
  const s = String(content ?? "").trim();
  if (!s.startsWith('"')) return s;
  let out = "";
  for (let i = 0; i < s.length; i++) {
    if (s[i] !== '"') continue;
    for (i++; i < s.length && s[i] !== '"'; i++) {
      if (s[i] === "\\" && i + 1 < s.length) i++;
      out += s[i];
    }
  }
  return out;
}

/** The SvcParam keys of the panel, in the order of their numbers (RFC 9460). */
const SVC_KEYS = ["mandatory", "alpn", "no-default-alpn", "port", "ipv4hint", "ech", "ipv6hint"];

/** The place of a SvcParam key in the order of the panel. A key that the panel does not have comes last. */
const svcOrder = (key) => (SVC_KEYS.includes(key) ? SVC_KEYS.indexOf(key) : SVC_KEYS.length);

/**
 * True when an HTTPS or SVCB record in the form of the panel has a SvcParam key that the panel
 * does not take, for example dohpath (RFC 9461). The panel cannot keep such a record, thus the
 * plugin does not change it.
 */
export const otherParams = (r) => ["HTTPS", "SVCB"].includes(r.type) && r.value.split(" ").slice(1).some((p) => !SVC_KEYS.includes(p.split("=")[0]));

/**
 * SvcParams in the form of the panel: no quotation marks, and the keys and the list of
 * "mandatory" in the order of their numbers.
 */
export function svcParams(text) {
  return [...String(text ?? "").matchAll(/([^\s=]+)(?:=(?:"([^"]*)"|(\S*)))?/g)]
    .map(([, key, quoted, plain]) => {
      let value = quoted ?? plain;
      if (key === "mandatory" && value !== undefined) value = value.split(",").sort((a, b) => svcOrder(a) - svcOrder(b)).join(",");
      if (key === "ipv6hint" && value !== undefined) value = value.toLowerCase();
      return { key, value };
    })
    .sort((a, b) => svcOrder(a.key) - svcOrder(b.key))
    .map(({ key, value }) => (value === undefined ? key : `${key}=${value}`))
    .join(" ");
}

/** SvcParams of the panel in the form that Cloudflare shows: each value in quotation marks. */
const quoteParams = (params) => params.map((p) => p.replace(/^([^=]+)=(.*)$/, '$1="$2"')).join(" ");

/** A record of Cloudflare in the form of the panel, or null for a record that the panel does not take. */
export function toPanel(zone, r) {
  const name = relative(zone, r.name);
  const ttl = r.ttl === 1 ? AUTO_TTL : r.ttl;
  const host = (v) => String(v ?? "").toLowerCase().replace(/\.$/, "");
  switch (r.type) {
    case "A":
      return { name, type: r.type, ttl, value: r.content, priority: null, proxied: r.proxied === true };
    case "AAAA":
      return { name, type: r.type, ttl, value: String(r.content).toLowerCase(), priority: null, proxied: r.proxied === true };
    case "CNAME":
      return { name, type: r.type, ttl, value: host(r.content), priority: null, proxied: r.proxied === true };
    case "NS":
      return { name, type: r.type, ttl, value: host(r.content), priority: null };
    case "MX":
      return { name, type: r.type, ttl, value: host(r.content), priority: r.priority ?? 0 };
    case "TXT":
      return { name, type: r.type, ttl, value: unquoteTxt(r.content), priority: null };
    case "SRV": {
      const d = r.data ?? {};
      if (d.target === undefined) {
        // An older answer has only "content": "weight port target".
        const [weight, port, target] = String(r.content ?? "").split(/\s+/);
        return { name, type: r.type, ttl, value: `${weight} ${port} ${host(target)}`, priority: r.priority ?? 0 };
      }
      return { name, type: r.type, ttl, value: `${d.weight} ${d.port} ${host(d.target)}`, priority: d.priority ?? r.priority ?? 0 };
    }
    case "CAA": {
      const d = r.data;
      return { name, type: r.type, ttl, value: d && d.tag !== undefined && d.value !== undefined ? `${d.flags ?? 0} ${String(d.tag).toLowerCase()} "${d.value}"` : String(r.content ?? ""), priority: null };
    }
    case "HTTPS":
    case "SVCB": {
      // The data, or the content "priority target params". The target "." is the name of the record itself.
      const parts = String(r.content ?? "").trim().split(/\s+/);
      const d = r.data && r.data.target !== undefined ? r.data : { priority: parts[0], target: parts[1], value: String(r.content ?? "").trim().replace(/^\S+\s+\S+/, "") };
      const target = d.target === "." ? "." : host(d.target);
      const params = svcParams(d.value);
      return { name, type: r.type, ttl, value: params ? `${target} ${params}` : target, priority: Number(d.priority) };
    }
    case "DS": {
      const d = r.data ?? {};
      const [tag, algorithm, digestType, ...digest] = String(r.content ?? "").trim().split(/\s+/);
      const value = d.digest === undefined ? `${tag} ${algorithm} ${digestType} ${digest.join("")}` : `${d.key_tag} ${d.algorithm} ${d.digest_type} ${d.digest}`;
      return { name, type: r.type, ttl, value: value.replace(/\S+$/, (x) => x.toUpperCase()), priority: null };
    }
    case "TLSA": {
      const d = r.data ?? {};
      const [usage, selector, matchingType, ...data] = String(r.content ?? "").trim().split(/\s+/);
      const value = d.certificate === undefined ? `${usage} ${selector} ${matchingType} ${data.join("")}` : `${d.usage} ${d.selector} ${d.matching_type} ${d.certificate}`;
      return { name, type: r.type, ttl, value: value.toLowerCase(), priority: null };
    }
    default:
      // The panel does not have this type. The panel shows it as a skipped record.
      return { name, type: r.type, ttl, value: String(r.content ?? ""), priority: null };
  }
}

/** True when a record of the panel uses the proxy. A record with no "proxied" does not use it. */
const proxied = (r) => PROXY_TYPES.includes(r.type) && r.proxied === true;

/**
 * The TTL of a record of the panel at Cloudflare. A proxied record has the automatic TTL (1): the
 * panel keeps its own TTL for the time when the proxy is off.
 */
const ttlOf = (r) => (proxied(r) ? 1 : Math.min(MAX_TTL, Math.max(60, r.ttl)));

/**
 * A record of the panel in the form of the Cloudflare API, with no "id". An A, AAAA or CNAME
 * record also has "proxied".
 */
export function toCloudflare(zone, r) {
  const out = { type: r.type, name: absolute(zone, r.name), ttl: ttlOf(r), ...(PROXY_TYPES.includes(r.type) ? { proxied: proxied(r) } : {}) };
  switch (r.type) {
    case "MX":
      return { ...out, content: r.value, priority: r.priority };
    case "TXT":
      return { ...out, content: quoteTxt(r.value) };
    case "SRV": {
      const [weight, port, target] = r.value.split(" ");
      return { ...out, data: { priority: r.priority, weight: Number(weight), port: Number(port), target } };
    }
    case "CAA": {
      const m = /^(\d+) (\S+) "(.*)"$/.exec(r.value);
      return { ...out, data: { flags: Number(m?.[1] ?? 0), tag: m?.[2] ?? "issue", value: m?.[3] ?? "" } };
    }
    case "HTTPS":
    case "SVCB": {
      const [target, ...params] = r.value.split(" ");
      return { ...out, data: { priority: r.priority, target, value: quoteParams(params) } };
    }
    case "DS": {
      const [tag, algorithm, digestType, digest] = r.value.split(" ");
      return { ...out, data: { key_tag: Number(tag), algorithm: Number(algorithm), digest_type: Number(digestType), digest } };
    }
    case "TLSA": {
      const [usage, selector, matchingType, certificate] = r.value.split(" ");
      return { ...out, data: { usage: Number(usage), selector: Number(selector), matching_type: Number(matchingType), certificate } };
    }
    default:
      return { ...out, content: r.value };
  }
}

/**
 * The key of a record for the compare: the type, the name, the value and the priority. The text of
 * TXT and the SvcParams (for example ech) keep their case.
 */
const key = (r) => `${r.type} ${r.name} ${["TXT", "HTTPS", "SVCB"].includes(r.type) ? r.value : r.value.toLowerCase()} ${r.priority ?? ""}`;

/**
 * The changes that make the records of Cloudflare the same as the records of the panel. A
 * record with the same key gets the TTL and the proxy setting of the panel. A record of the
 * panel with no record of the same key at Cloudflare changes a record of the same name and
 * type, when there is one, so that the record keeps its comment. The other records of
 * Cloudflare go.
 */
export function plan(zone, desired, existing) {
  // An HTTPS or SVCB record with a SvcParam that the panel does not take stays.
  const managed = existing.filter((r) => TYPES.includes(r.type) && !(r.type === "NS" && relative(zone, r.name) === "@") && !otherParams(toPanel(zone, r)));
  const have = new Map();
  for (const r of managed) {
    const k = key(toPanel(zone, r));
    if (!have.has(k)) have.set(k, []);
    have.get(k).push(r);
  }
  const posts = [];
  const patches = [];
  const unmatched = [];
  for (const want of desired) {
    const list = have.get(key(want));
    const found = list?.shift();
    if (!found) {
      unmatched.push(want);
      continue;
    }
    // A proxied record has the automatic TTL at Cloudflare, and the TTL of the panel in the panel.
    const patch = {};
    if (found.ttl !== ttlOf(want)) patch.ttl = ttlOf(want);
    if (PROXY_TYPES.includes(want.type) && (found.proxied === true) !== proxied(want)) patch.proxied = proxied(want);
    if (Object.keys(patch).length > 0) patches.push({ id: found.id, ...patch });
  }
  const left = [...have.values()].flat();
  for (const want of unmatched) {
    const i = left.findIndex((r) => r.type === want.type && relative(zone, r.name) === want.name);
    if (i >= 0) {
      const [old] = left.splice(i, 1);
      patches.push({ id: old.id, ...toCloudflare(zone, want) });
    } else {
      posts.push(toCloudflare(zone, want));
    }
  }
  const deletes = left.map((r) => ({ id: r.id }));
  return { deletes, patches, posts };
}

/** Sends the changes with the batch endpoint, in parts of "size" changes. Each part is one transaction at Cloudflare. */
async function apply(cf, zoneId, changes, size) {
  const step = Number.isInteger(size) && size >= 1 ? size : 200;
  const queue = [...changes.deletes.map((d) => ["deletes", d]), ...changes.patches.map((p) => ["patches", p]), ...changes.posts.map((p) => ["posts", p])];
  for (let i = 0; i < queue.length; i += step) {
    const batch = {};
    for (const [kind, item] of queue.slice(i, i + step)) (batch[kind] ??= []).push(item);
    await cf.call("POST", `/zones/${zoneId}/dns_records/batch`, batch);
  }
}

/** The state of DNSSEC at Cloudflare, in the form of the contract. */
function dnssecState(d) {
  const state = d.status === "active" ? "active" : d.status === "pending" ? "pending" : "off";
  const ds = state !== "off" && d.digest ? [{ keyTag: Number(d.key_tag), algorithm: Number(d.algorithm), digestType: Number(d.digest_type), digest: String(d.digest) }] : [];
  return { state, ds };
}

/**
 * Runs one operation of the contract. "request" is the body from the panel. The answer is the
 * body of the answer to the panel.
 */
export async function handle(request, { base, batchSize = 200, fetch: fetcher } = {}) {
  const { operation, credentials = {}, zone } = request;
  const token = String(credentials.apiToken ?? "").trim();
  const accountId = String(credentials.accountId ?? "").trim();
  if (!token) throw new ProviderError("Enter the API token of Cloudflare.", 422);
  const cf = new Cloudflare({ token, base, fetch: fetcher });

  if (operation === "verify") {
    // An account token has its own endpoint to check it. Do not swallow upstream 5xx/network errors as 422.
    let verified;
    try {
      verified = await cf.call("GET", "/user/tokens/verify");
    } catch (error) {
      if (!(error instanceof ProviderError) || error.status !== 422) throw error;
      if (accountId) {
        verified = await cf.call("GET", `/accounts/${encodeURIComponent(accountId)}/tokens/verify`);
      } else {
        throw new ProviderError("Cloudflare refused the API token. Make a token with the permissions Zone: Read and DNS: Edit.", 422);
      }
    }
    if (verified.result?.status && verified.result.status !== "active") {
      throw new ProviderError(`The Cloudflare API token is not active (${verified.result.status}).`, 422);
    }
    if (!accountId) return { account: null };
    const account = await cf.call("GET", `/accounts/${encodeURIComponent(accountId)}`).catch(() => null);
    return { account: account?.result?.name ?? null };
  }

  const name = String(zone?.name ?? "").toLowerCase();
  if (!name) throw new ProviderError("The request has no zone.", 422);
  const found = await findZone(cf, name, accountId);

  if (operation === "records") {
    if (!found) return { exists: false, records: [], nameServers: [] };
    const records = await cf.all(`/zones/${found.id}/dns_records`);
    return {
      exists: true,
      records: records.filter((r) => !(r.type === "NS" && relative(name, r.name) === "@")).map((r) => toPanel(name, r)),
      nameServers: found.name_servers ?? [],
    };
  }

  if (operation === "remove") {
    if (found) await cf.call("DELETE", `/zones/${found.id}`);
    return {};
  }

  if (operation !== "sync") throw new ProviderError(`The operation "${operation}" is not known.`, 400);
  let z = found;
  if (!z) {
    if (!accountId) throw new ProviderError(`The zone ${name} is not in the Cloudflare account. Add the zone at Cloudflare, or give the account ID so that the plugin can add it.`, 422);
    z = (await cf.call("POST", "/zones", { name, account: { id: accountId }, type: "full" })).result;
  }
  const existing = await cf.all(`/zones/${z.id}/dns_records`);
  const changes = plan(name, (zone.records ?? []).filter((r) => TYPES.includes(r.type)), existing);
  await apply(cf, z.id, changes, batchSize);

  let dnssec = (await cf.call("GET", `/zones/${z.id}/dnssec`)).result ?? {};
  const on = dnssec.status === "active" || dnssec.status === "pending";
  if (zone.dnssec && !on) dnssec = (await cf.call("PATCH", `/zones/${z.id}/dnssec`, { status: "active" })).result ?? {};
  if (!zone.dnssec && on) dnssec = (await cf.call("PATCH", `/zones/${z.id}/dnssec`, { status: "disabled" })).result ?? {};

  return {
    nameServers: z.name_servers ?? [],
    active: z.status === "active",
    dnssec: dnssecState(dnssec),
    changes: { added: changes.posts.length, changed: changes.patches.length, removed: changes.deletes.length },
  };
}
