// The Vultr side of the plugin: the five operations of the contract cf-server-provider/1, with
// the instances of the Vultr API v2 (api.vultr.com/v2). It has no dependencies. Refer to
// README.md and to docs/plugins.md#server-providers.
//
// "create" makes an instance with the user data of the panel. The user data has a join token: the
// plugin sends it to Vultr and to no other place. It does not log it and does not keep it.
import { createHash } from "node:crypto";
import { isIP } from "node:net";

/** The start of the tag that keeps the reference of the panel on each instance: "cloudfactory-reference:<reference>". */
export const REFERENCE = "cloudfactory-reference";

/** The tag that marks each instance that the plugin makes. */
export const MANAGED = "cloudfactory";

/** The longest user data that the plugin sends to Vultr, in bytes before Base64. Vultr documents no limit. */
export const MAX_USER_DATA = 65536;

/** The longest time of one call to Vultr, in milliseconds. The panel waits 30 seconds for "create". */
const TIMEOUT = 10000;

/** The largest page of Vultr. */
const PER_PAGE = 500;

/** At most 20 pages of 500 entries for each list. */
const MAX_PAGES = 20;


const MIB = 1024 ** 2;
const GIB = 1024 ** 3;

/** The architectures of the operating systems of Vultr, and their names in the contract. */
const ARCHITECTURES = { x64: "x86-64", arm64: "arm64" };

/** The families of the operating systems that the installation script of Cloudfactory supports. */
const FAMILIES = ["debian", "ubuntu"];

/** A Vultr ID of an instance or an SSH key. */
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/** A Vultr ID of an operating system. */
const OS_ID = /^[0-9]{1,10}$/;

/** A reference of the panel in a tag. Only letters and digits, so that the reference cannot change the tag. */
const REFERENCE_VALUE = /^[A-Za-z0-9]{1,64}$/;

const KEY_REFUSED = "Vultr refused the API key. Make sure that the key is correct and that its user can manage instances. When the Access Control List in Manage User > API Access limits the addresses, add the IP address of the plugin to it.";
const ADDRESS_REFUSED = "Vultr refused the IP address of the plugin. Add the IP address of the plugin to the Access Control List in the Vultr Console, in Manage User > API Access.";

/**
 * A reason of Vultr for the limit of instances or of monthly cost of the account: "You have
 * reached the maximum monthly fee limit", "Instance limit reached". A different limit, for
 * example "user_data exceeds the size limit", is not a limit of the account.
 */
const ACCOUNT_LIMIT = /\breached\b[^.]*\b(maximum|limit)\b[^.]*\b(instances?|servers?|fee|cost)\b|\b(instances?|servers?|fee|cost)\s+limit\b/i;

/** A reason of Vultr for a plan that has no free instance in the location. "Insufficient funds" is not one. */
const NO_CAPACITY = /not available|unavailable|out of stock|sold out|insufficient (resources|capacity)|no capacity/i;

/**
 * An error that the panel shows to the user. "status" is the HTTP status of the answer to the
 * panel. For "create", 422 means that Vultr made no instance, and 502 means that the plugin does
 * not know. "vultr" is the HTTP status of Vultr, and "detail" the message of Vultr.
 */
export class ProviderError extends Error {
  constructor(message, status = 502) {
    super(message);
    this.status = status;
    this.vultr = 0;
    this.detail = "";
  }
}

/** A client of the Vultr API v2, with an API key of an account. */
export class Vultr {
  constructor({ key, base = "https://api.vultr.com/v2", timeout = TIMEOUT, fetch: fetcher = globalThis.fetch } = {}) {
    this.key = key;
    this.base = base.replace(/\/$/, "");
    this.timeout = timeout;
    this.fetch = fetcher;
  }

  /** The body of the answer, or null for 404 when "missing" is true. */
  async call(method, path, body, { missing = false } = {}) {
    let r;
    let text;
    try {
      r = await this.fetch(`${this.base}${path}`, {
        method,
        headers: { Authorization: `Bearer ${this.key}`, "Content-Type": "application/json", Accept: "application/json" },
        body: body === undefined ? undefined : JSON.stringify(body),
        signal: AbortSignal.timeout(this.timeout),
      });
      if (missing && r.status === 404) {
        await r.body?.cancel().catch(() => {});
        return null;
      }
      text = await r.text();
    } catch (error) {
      throw new ProviderError(`Vultr did not answer: ${error.message}`);
    }
    let data;
    try {
      // DELETE gives 204 with no body.
      data = text ? JSON.parse(text) : {};
    } catch {
      data = null;
    }
    if (data === null || typeof data !== "object") throw new ProviderError(`Vultr did not answer correctly (HTTP status ${r.status}).`);
    if (!r.ok) {
      // Vultr gives {"error": "Invalid API token.", "status": 401}. Some answers have no "status".
      // server.mjs cuts the text after it hides the secrets.
      const detail = typeof data.error === "string" && data.error.trim() ? data.error.trim() : `HTTP status ${r.status}`;
      const error = r.status >= 500
        ? new ProviderError(`Vultr did not answer: ${detail}`, 502)
        : new ProviderError(`Vultr refused the request: ${detail}`, 422);
      error.vultr = r.status;
      error.detail = detail;
      throw error;
    }
    return data;
  }

  /** All the entries of a list, from all pages. Vultr gives the cursor of the next page in meta.links.next, or "". */
  async all(path, field) {
    const out = [];
    let cursor = "";
    for (let page = 1; page <= MAX_PAGES; page++) {
      const sep = path.includes("?") ? "&" : "?";
      const data = await this.call("GET", `${path}${sep}per_page=${PER_PAGE}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ""}`);
      out.push(...(Array.isArray(data[field]) ? data[field] : []));
      cursor = data.meta?.links?.next;
      if (typeof cursor !== "string" || !cursor) break;
    }
    return out;
  }
}

/** A price of Vultr (a number in USD), or null. */
function amount(value) {
  const n = typeof value === "string" && value.trim() ? Number(value) : value;
  return typeof n === "number" && Number.isFinite(n) && n >= 0 ? n : null;
}

/** A number for a name, with at most two decimals: 0.5, 1, 180. */
const short = (n) => String(Number(n.toFixed(2)));

/** True for a plan with ARM processors. Vultr gives the processor in "cpu_vendor". */
function isArm(p) {
  return /\b(arm|arm64|aarch64|ampere)\b/i.test(String(p.cpu_vendor ?? "")) || /(^|-)(arm|arm64|aarch64)(-|$)/i.test(`${p.type ?? ""}-${p.id}`);
}

/** True for a GPU plan. Cloudfactory only provisions CPU hosting servers. */
function isGpu(p) {
  const brand = typeof p.gpu_brand === "string" ? p.gpu_brand.trim().toLowerCase() : "";
  return p.type === "vcg" || /^vcg-/i.test(p.id) || (brand !== "" && brand !== "none") || Number(p.gpu_vram_gb ?? 0) > 0;
}

/**
 * A plan of Vultr in the form of the contract, or null for a plan that the plugin cannot make:
 * a plan with no location, a plan that Vultr does not deploy on demand, a GPU plan, or a plan
 * with only an IPv6 address (an id that ends with "-v6"). The new server must connect to the
 * panel, which can have only an IPv4 address.
 */
export function toServerType(p) {
  if (!p || typeof p.id !== "string" || !p.id || p.deploy_ondemand === false || /-v6$/.test(p.id) || isGpu(p)) return null;
  const locations = [...new Set((Array.isArray(p.locations) ? p.locations : []).filter((l) => typeof l === "string" && l))];
  const cpus = p.vcpu_count;
  const ram = Number(p.ram);
  const disk = Number(p.disk);
  if (!locations.length || !Number.isInteger(cpus) || cpus < 1 || !Number.isFinite(ram) || ram <= 0 || !Number.isFinite(disk) || disk < 0) return null;
  // The price of the plan is the same in all locations, except the locations in "location_cost".
  const prices = [];
  const monthly = amount(p.monthly_cost);
  if (monthly !== null) prices.push({ location: null, monthly, hourly: amount(p.hourly_cost) });
  const local = p.location_cost && typeof p.location_cost === "object" && !Array.isArray(p.location_cost) ? p.location_cost : {};
  for (const [location, cost] of Object.entries(local)) {
    const m = amount(cost?.monthly_cost);
    if (locations.includes(location) && m !== null) prices.push({ location, monthly: m, hourly: amount(cost?.hourly_cost) });
  }
  const disks = Number.isInteger(p.disk_count) && p.disk_count > 1 ? `${p.disk_count} x ${short(disk)} GB disks` : `${short(disk)} GB disk`;
  return {
    id: p.id,
    name: `${p.id} (${cpus} vCPU, ${short(ram / 1024)} GB memory, ${disks})`,
    cpus,
    memoryBytes: Math.round(ram * MIB),
    diskBytes: Math.round(disk * GIB),
    architecture: isArm(p) ? "arm64" : "x86-64",
    locations,
    prices,
  };
}

/**
 * An operating system of Vultr in the form of the contract, or null for a family that the
 * installation script does not support. Vultr has one operating system for each architecture,
 * and its name has the version: "Debian 13 x64 (trixie)", "Ubuntu 26.04 LTS x64".
 */
export function toImage(o) {
  const architecture = Object.hasOwn(ARCHITECTURES, String(o?.arch)) ? ARCHITECTURES[o.arch] : null;
  const id = String(o?.id ?? "");
  if (!architecture || !OS_ID.test(id) || !FAMILIES.includes(o.family) || typeof o.name !== "string") return null;
  const version = /\b(\d+(?:\.\d+)*)\b/.exec(o.name)?.[1];
  if (!version) return null;
  return { id, name: o.name.trim(), os: o.family, version, architectures: [architecture] };
}

/**
 * The MD5 fingerprint of an OpenSSH public key, for example "b7:2f:...:85", or null. Vultr
 * gives the public key but no fingerprint.
 */
export function fingerprint(publicKey) {
  const [type, blob] = String(publicKey ?? "").trim().split(/\s+/);
  if (!type || !blob || !/^[A-Za-z0-9+/]+={0,2}$/.test(blob)) return null;
  const bytes = Buffer.from(blob, "base64");
  // The key starts with the length and the name of its type, for example "ssh-ed25519".
  if (bytes.length < 4 + type.length || bytes.readUInt32BE(0) !== type.length || bytes.subarray(4, 4 + type.length).toString("latin1") !== type) return null;
  try {
    return createHash("md5").update(bytes).digest("hex").match(/../g).join(":");
  } catch {
    // A system in FIPS mode has no MD5.
    return null;
  }
}

/** The state of a Vultr instance in the contract. */
export function toState(i) {
  if (i?.status === "pending" || i?.status === "resizing") return "starting";
  if (i?.status === "suspended") return "off";
  if (i?.status === "active") {
    if (i.power_status === "stopped") return "off";
    if (i.power_status === "running") return i.server_status === "installingbooting" ? "starting" : "running";
  }
  return "unknown";
}

/** A Vultr instance in the form of the contract. The plugin never gives "default_password" or the "kvm" link. */
export function toServer(i) {
  const addresses = [];
  // Vultr gives 0.0.0.0 and "" while an instance is pending.
  for (const ip of [i.main_ip, i.v6_main_ip]) {
    if (typeof ip === "string" && isIP(ip) && ip !== "0.0.0.0" && ip !== "::" && !addresses.includes(ip)) addresses.push(ip);
  }
  const id = String(i.id);
  return {
    id,
    state: toState(i),
    addresses,
    consoleUrl: UUID.test(id) ? `https://my.vultr.com/subs/?id=${id}` : null,
  };
}

/** The tag of the reference of the panel. */
const tagOf = (reference) => `${REFERENCE}:${reference}`;

/** True when the instance has the tag of the reference. */
const hasReference = (i, reference) => Array.isArray(i?.tags) && i.tags.includes(tagOf(reference));

/** The instances that have the tag of the reference. The plugin checks the tags, because a filter of an API can be loose. */
async function byReference(api, reference) {
  const list = await api.all(`/instances?tag=${encodeURIComponent(tagOf(reference))}`, "instances");
  return list.filter((i) => i?.id !== undefined && hasReference(i, reference));
}

/** The instance with the ID, or null when Vultr does not have it. */
async function byId(api, id) {
  if (!UUID.test(id)) return null;
  return (await api.call("GET", `/instances/${id}`, undefined, { missing: true }))?.instance ?? null;
}

/** The answer to the panel for an error of Vultr. Vultr has no error codes: the plugin maps the HTTP status and the message. */
export function explain(error, operation, server) {
  if (!(error instanceof ProviderError) || !error.vultr) return error;
  const create = operation === "create";
  const { vultr: status, detail } = error;
  const out = (message, to) => Object.assign(new ProviderError(message, to), { vultr: status, detail });
  // Vultr refuses a request over its rate limit before it does the request.
  if (status === 429 || /rate limit|too many requests/i.test(detail)) return out("Vultr refused too many requests. Try again in a minute.", create ? 422 : 502);
  if (status === 401 || status === 403) return out(/\bIP\b/.test(detail) ? ADDRESS_REFUSED : KEY_REFUSED, 422);
  if (status >= 500) return out(`Vultr did not answer: ${detail}`, 502);
  // Vultr starts the errors of "create" with "Server add failed:". The words of the reason after it select the message.
  // A message that the plugin selects by words also has the message of Vultr, because the words can be wrong.
  const reason = detail.replace(/^server add failed:\s*/i, "");
  if (ACCOUNT_LIMIT.test(reason)) {
    return out(`The Vultr account has reached its limit of instances or of monthly cost. Ask Vultr for a higher limit in Billing > Limits, or delete an instance. Vultr: ${detail}`, 422);
  }
  if (create && NO_CAPACITY.test(reason)) {
    return out(`Vultr has no free instance of the plan ${server?.serverType} in ${server?.location} now. Select a different location or server type. Vultr: ${detail}`, 422);
  }
  return out(`Vultr refused the request: ${detail}`, 422);
}

/** Checks the values of "create" before the plugin sends them to Vultr. */
function checkCreate(server) {
  for (const key of ["name", "location", "serverType", "image"]) {
    if (typeof server[key] !== "string" || !server[key]) throw new ProviderError(`The request has no ${key}.`, 422);
  }
  if (!OS_ID.test(server.image)) throw new ProviderError(`Vultr has no operating system "${server.image.slice(0, 100)}".`, 422);
  if (typeof server.userData !== "string") throw new ProviderError("The request has no user data.", 422);
  if (Buffer.byteLength(server.userData, "utf8") > MAX_USER_DATA) throw new ProviderError(`The user data has more than ${MAX_USER_DATA} bytes. The plugin sends no more to Vultr.`, 422);
  const keys = server.sshKeys ?? [];
  if (!Array.isArray(keys)) throw new ProviderError("The SSH keys are not a list.", 422);
  for (const key of keys) {
    if (!UUID.test(String(key))) throw new ProviderError(`Vultr has no SSH key "${String(key).slice(0, 100)}".`, 422);
  }
  return keys.map(String);
}

/** Trims oversized catalogue lists so the JSON response stays within the panel's 256 KiB limit. */
function fitCatalogue(out, maxBytes = 240 * 1024) {
  for (const field of ["sshKeys", "images", "serverTypes", "locations"]) {
    while (out[field].length > 0 && Buffer.byteLength(JSON.stringify(out), "utf8") > maxBytes) {
      out[field] = out[field].slice(0, Math.floor(out[field].length * 0.75));
    }
  }
  return out;
}

/** Runs one operation with the client of the account. Errors of Vultr leave it as they are: "handle" explains them. */
async function run(api, operation, server) {
  if (operation === "verify") {
    // The key must read the instances. The name of the account is optional: a user with no access to the account passes.
    const [, account] = await Promise.all([
      api.call("GET", "/instances?per_page=1"),
      api.call("GET", "/account").catch(() => null),
    ]);
    const name = account?.account?.name;
    return { account: typeof name === "string" && name.trim() ? name.trim() : null };
  }

  if (operation === "catalogue") {
    // The calls run at the same time, because the panel waits 30 seconds for the answer.
    const [regions, plans, systems, keys] = await Promise.all([
      api.all("/regions", "regions"),
      api.all("/plans?type=all", "plans"),
      api.all("/os", "os"),
      api.all("/ssh-keys", "ssh_keys"),
    ]);
    return fitCatalogue({
      // Vultr charges in US dollars.
      currency: "USD",
      locations: regions
        // A region with no public IP address cannot give the new server an address.
        .filter((r) => typeof r?.id === "string" && r.id && (!Array.isArray(r.connectivity) || r.connectivity.includes("public_ip")))
        .map((r) => ({ id: r.id, name: (typeof r.city === "string" && r.city.trim()) || r.id, country: typeof r.country === "string" && /^[A-Za-z]{2}$/.test(r.country) ? r.country.toUpperCase() : null })),
      serverTypes: plans.map(toServerType).filter(Boolean),
      images: systems.map(toImage).filter(Boolean),
      sshKeys: keys.filter((k) => typeof k?.id === "string" && k.id).map((k) => ({ id: k.id, name: String(k.name || k.id), fingerprint: fingerprint(k.ssh_key) })),
    });
  }

  if (!["create", "status", "remove"].includes(operation)) throw new ProviderError(`The operation "${String(operation).slice(0, 40)}" is not known.`, 400);
  const reference = String(server?.reference ?? "");
  if (!REFERENCE_VALUE.test(reference)) throw new ProviderError("The request has no valid reference.", 422);
  const id = server.id === null || server.id === undefined ? null : String(server.id);

  if (operation === "create") {
    const sshKeys = checkCreate(server);
    // The panel sends "create" one time. An instance with the reference is the instance of an earlier copy of the request.
    const [found] = await byReference(api, reference);
    if (found) return { server: toServer(found) };
    const made = await api.call("POST", "/instances", {
      region: server.location,
      plan: server.serverType,
      os_id: Number(server.image),
      label: server.name,
      hostname: server.name,
      ...(sshKeys.length ? { sshkey_id: sshKeys } : {}),
      user_data: Buffer.from(server.userData, "utf8").toString("base64"),
      enable_ipv6: true,
      backups: "disabled",
      tags: [MANAGED, tagOf(reference)],
    });
    // The answer also has "default_password", the root password of the instance. The plugin drops it.
    if (!made?.instance || made.instance.id === undefined) throw new ProviderError("Vultr gave no instance in its answer.", 502);
    if (Array.isArray(made.instance.tags) && !hasReference(made.instance, reference)) {
      throw new ProviderError(`Vultr made the instance ${String(made.instance.id).slice(0, 100)}, but did not give it the tag of the reference. If the panel does not find the instance, delete it in the Vultr Console.`, 502);
    }
    return { server: toServer(made.instance) };
  }

  if (operation === "status") {
    const i = id === null ? (await byReference(api, reference))[0] : await byId(api, id);
    // An instance with a different reference is not the server of the panel.
    return { server: i && hasReference(i, reference) ? toServer(i) : null };
  }

  // remove: the plugin does not wait until Vultr has deleted the instance.
  if (id === null) {
    for (const i of await byReference(api, reference)) await api.call("DELETE", `/instances/${encodeURIComponent(i.id)}`, undefined, { missing: true });
    return {};
  }
  const i = await byId(api, id);
  if (!i) return {};
  if (!hasReference(i, reference)) {
    throw new ProviderError(`The instance ${id} at Vultr is not a server that this panel made. Delete it in the Vultr Console.`, 422);
  }
  await api.call("DELETE", `/instances/${id}`, undefined, { missing: true });
  return {};
}

/**
 * Runs one operation of the contract. "request" is the body from the panel. The answer is the
 * body of the answer to the panel. An error is a ProviderError.
 */
export async function handle(request, { base, fetch: fetcher, timeout } = {}) {
  const { operation, credentials = {}, server = null } = request;
  const key = String(credentials?.apiKey ?? "").trim();
  if (!key) throw new ProviderError("Enter the API key of the Vultr account.", 422);
  const api = new Vultr({ key, base, fetch: fetcher, timeout });
  try {
    return await run(api, operation, server ?? {});
  } catch (error) {
    throw explain(error, operation, server);
  }
}
