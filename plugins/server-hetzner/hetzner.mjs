// The Hetzner side of the plugin: the five operations of the contract cf-server-provider/1, with
// the servers of the Hetzner Cloud API (api.hetzner.cloud/v1). It has no dependencies. Refer to
// README.md and to docs/plugins.md#server-providers.
//
// "create" makes a server with the user data of the panel. The user data has a join token: the
// plugin sends it to Hetzner and to no other place. It does not log it and does not keep it.

/** The label that keeps the reference of the panel on each server that the plugin makes. */
export const REFERENCE = "cloudfactory-reference";

/** The longest user data that Hetzner accepts, in characters. */
export const MAX_USER_DATA = 32768;

/** The longest time of one call to Hetzner, in milliseconds. The panel waits 30 seconds for "create". */
const TIMEOUT = 10000;

/** At most 20 pages of 50 entries for each list. */
const MAX_PAGES = 20;

const GIB = 1024 ** 3;

/** The architectures of Hetzner, and their names in the contract. */
const ARCHITECTURES = { x86: "x86-64", arm: "arm64" };

/** The states of a Hetzner server, and their names in the contract. Other states are "unknown". */
const STATES = {
  initializing: "starting",
  starting: "starting",
  rebuilding: "starting",
  migrating: "starting",
  running: "running",
  stopping: "off",
  off: "off",
  deleting: "removing",
};

/** A label value of Hetzner: up to 63 letters, digits, ".", "_" and "-", with a letter or a digit at the two ends. */
const LABEL_VALUE = /^[A-Za-z0-9](?:[A-Za-z0-9._-]{0,61}[A-Za-z0-9])?$/;

/** A Hetzner ID of a server or an SSH key. */
const NUMERIC_ID = /^[0-9]{1,20}$/;

const TOKEN_REFUSED = "Hetzner refused the API token. Make a token with the permission Read & Write in the project of the new servers.";

/**
 * An error that the panel shows to the user. "status" is the HTTP status of the answer to the
 * panel. For "create", 422 means that Hetzner made no server, and 502 means that the plugin does
 * not know. "code" is the error code of Hetzner, "hetzner" the HTTP status of Hetzner, and
 * "detail" the message of Hetzner.
 */
export class ProviderError extends Error {
  constructor(message, status = 502, code = "") {
    super(message);
    this.status = status;
    this.code = code;
    this.hetzner = 0;
    this.detail = "";
  }
}

/** A client of the Hetzner Cloud API, with an API token of a project. */
export class Hetzner {
  constructor({ token, base = "https://api.hetzner.cloud/v1", timeout = TIMEOUT, fetch: fetcher = globalThis.fetch } = {}) {
    this.token = token;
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
        headers: { Authorization: `Bearer ${this.token}`, "Content-Type": "application/json", Accept: "application/json" },
        body: body === undefined ? undefined : JSON.stringify(body),
        signal: AbortSignal.timeout(this.timeout),
      });
      if (missing && r.status === 404) {
        await r.body?.cancel().catch(() => {});
        return null;
      }
      text = await r.text();
    } catch (error) {
      throw new ProviderError(`Hetzner did not answer: ${error.message}`);
    }
    let data;
    try {
      data = text ? JSON.parse(text) : {};
    } catch {
      data = null;
    }
    if (data === null || typeof data !== "object") throw new ProviderError(`Hetzner did not answer correctly (HTTP status ${r.status}).`);
    if (!r.ok) {
      const e = data.error ?? {};
      const code = typeof e.code === "string" ? e.code : "";
      // server.mjs cuts the text after it hides the secrets.
      const detail = typeof e.message === "string" && e.message ? e.message : `HTTP status ${r.status}`;
      const error = r.status >= 500
        ? new ProviderError(`Hetzner did not answer: ${detail}${code ? ` (${code})` : ""}`, 502, code)
        : new ProviderError(`Hetzner refused the request: ${detail}${code ? ` (${code})` : ""}`, 422, code);
      error.hetzner = r.status;
      error.detail = detail;
      throw error;
    }
    return data;
  }

  /** All the entries of a list, from all pages. */
  async all(path, field) {
    const out = [];
    for (let page = 1; page <= MAX_PAGES; page++) {
      const sep = path.includes("?") ? "&" : "?";
      const data = await this.call("GET", `${path}${sep}page=${page}&per_page=50`);
      out.push(...(Array.isArray(data[field]) ? data[field] : []));
      if (!data.meta?.pagination?.next_page) break;
    }
    return out;
  }
}

/** A number from a price of Hetzner (a string such as "6.8000000000"), or null. */
function amount(value) {
  const n = Number(value);
  return value !== null && value !== undefined && value !== "" && Number.isFinite(n) ? n : null;
}

/** A server type of Hetzner in the form of the contract, or null for a deprecated type or an unknown architecture. */
export function toServerType(t) {
  const architecture = ARCHITECTURES[t?.architecture];
  if (!t || t.deprecated === true || t.deprecation || !architecture || typeof t.name !== "string") return null;
  const prices = (Array.isArray(t.prices) ? t.prices : [])
    .map((p) => ({ location: p?.location, monthly: amount(p?.price_monthly?.net), hourly: amount(p?.price_hourly?.net) }))
    .filter((p) => typeof p.location === "string" && p.monthly !== null);
  // The newer answers have the locations of the type. The older answers have only the prices.
  const locations = Array.isArray(t.locations)
    ? t.locations.filter((l) => !l?.deprecation && typeof l?.name === "string").map((l) => l.name)
    : prices.map((p) => p.location);
  return {
    id: t.name,
    name: (typeof t.description === "string" && t.description.trim()) || t.name.toUpperCase(),
    cpus: t.cores,
    memoryBytes: Math.round(Number(t.memory) * GIB),
    diskBytes: Math.round(Number(t.disk) * GIB),
    architecture,
    locations: [...new Set(locations)],
    prices,
  };
}

/**
 * The system images of Hetzner in the form of the contract: one entry for each image name, with
 * all its architectures. Hetzner has one image for each architecture, and "POST /servers" takes
 * the name and selects the image for the architecture of the server type.
 */
export function toImages(list) {
  const byName = new Map();
  for (const i of list) {
    const architecture = ARCHITECTURES[i?.architecture];
    if (!architecture || i.deprecated || typeof i.name !== "string" || !i.name) continue;
    const image = byName.get(i.name) ?? {
      id: i.name,
      name: (typeof i.description === "string" && i.description.trim()) || i.name,
      os: String(i.os_flavor ?? ""),
      version: String(i.os_version ?? ""),
      architectures: [],
    };
    if (!image.architectures.includes(architecture)) image.architectures.push(architecture);
    byName.set(i.name, image);
  }
  return [...byName.values()];
}

/** A server of Hetzner in the form of the contract. The plugin never gives the root password. */
export function toServer(s, projectId = "") {
  const addresses = [];
  const v4 = s.public_net?.ipv4?.ip;
  if (typeof v4 === "string" && v4) addresses.push(v4);
  // Hetzner gives the IPv6 network of the server, for example 2001:db8:1::/64. The server has the address ::1 of it.
  const v6 = /^([0-9a-f:]+)::\/\d{1,3}$/i.exec(String(s.public_net?.ipv6?.ip ?? ""));
  if (v6) addresses.push(`${v6[1]}::1`);
  const id = String(s.id);
  const project = String(projectId ?? "").trim();
  return {
    id,
    state: STATES[s.status] ?? "unknown",
    addresses,
    consoleUrl: /^[0-9]{1,12}$/.test(project) && NUMERIC_ID.test(id) ? `https://console.hetzner.com/projects/${project}/servers/${id}/overview` : "https://console.hetzner.com/projects",
  };
}

/** The servers that have the reference of the panel in their label. */
async function byReference(api, reference) {
  const selector = encodeURIComponent(`${REFERENCE}==${reference}`);
  const list = await api.all(`/servers?label_selector=${selector}`, "servers");
  return list.filter((s) => s?.labels?.[REFERENCE] === reference);
}

/** The server with the ID, or null when Hetzner does not have it. */
async function byId(api, id) {
  if (!NUMERIC_ID.test(id)) return null;
  return (await api.call("GET", `/servers/${id}`, undefined, { missing: true }))?.server ?? null;
}

/** The answer to the panel for an error of Hetzner. The plugin maps the error code first, then the HTTP status. */
export function explain(error, operation, server) {
  if (!(error instanceof ProviderError) || !error.hetzner) return error;
  const create = operation === "create";
  const { code, hetzner: status, detail } = error;
  const out = (message, to) => Object.assign(new ProviderError(message, to, code), { hetzner: status, detail });
  const tooMany = () => out("Hetzner refused too many requests. Try again in a minute.", create ? 422 : 502);
  switch (code) {
    case "unauthorized":
      return out(TOKEN_REFUSED, 422);
    case "forbidden":
    case "token_readonly":
      return out("The API token can only read. Make a token with the permission Read & Write.", 422);
    case "rate_limit_exceeded":
      return tooMany();
    case "resource_limit_exceeded":
      return out("The Hetzner project has no room for a new server. Ask Hetzner for a higher limit, or delete a server.", 422);
    case "placement_error":
    case "resource_unavailable":
      if (create) return out(`Hetzner has no free server of the type ${server?.serverType} in ${server?.location} now. Select a different location or server type.`, 422);
      break;
    case "locked":
      return out("Hetzner runs an action on the server now. Try again in a minute.", create ? 422 : 502);
    case "protected":
      return out("Hetzner protects the server against deletion. Turn off the protection in the console of Hetzner, and try again.", 422);
  }
  if (status === 401) return out(TOKEN_REFUSED, 422);
  if (status === 429) return tooMany();
  if (status >= 500) return out(`Hetzner did not answer: ${detail}${code ? ` (${code})` : ""}`, 502);
  return out(`Hetzner refused the request: ${detail}${code ? ` (${code})` : ""}`, 422);
}

/** Checks the values of "create" before the plugin sends them to Hetzner. */
function checkCreate(server) {
  for (const key of ["name", "location", "serverType", "image"]) {
    if (typeof server[key] !== "string" || !server[key]) throw new ProviderError(`The request has no ${key}.`, 422);
  }
  if (typeof server.userData !== "string") throw new ProviderError("The request has no user data.", 422);
  if (Buffer.byteLength(server.userData, "utf8") > MAX_USER_DATA) throw new ProviderError(`The user data has more than ${MAX_USER_DATA} bytes. Hetzner accepts no more.`, 422);
  const keys = server.sshKeys ?? [];
  if (!Array.isArray(keys)) throw new ProviderError("The SSH keys are not a list.", 422);
  for (const key of keys) {
    if (!NUMERIC_ID.test(String(key))) throw new ProviderError(`Hetzner has no SSH key "${String(key).slice(0, 100)}".`, 422);
  }
  return keys.map(Number);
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

/** Runs one operation with the client of the account. Errors of Hetzner leave it as they are: "handle" explains them. */
async function run(api, operation, server, projectId) {
  if (operation === "verify") {
    // A read-only token passes this check. "create" then reports it.
    await api.call("GET", "/ssh_keys?per_page=1");
    return { account: null };
  }

  if (operation === "catalogue") {
    // The calls run at the same time, because the panel waits 30 seconds for the answer.
    const [pricing, locations, types, images, keys] = await Promise.all([
      api.call("GET", "/pricing"),
      api.all("/locations", "locations"),
      api.all("/server_types", "server_types"),
      api.all("/images?type=system&status=available", "images"),
      api.all("/ssh_keys", "ssh_keys"),
    ]);
    return fitCatalogue({
      currency: typeof pricing.pricing?.currency === "string" ? pricing.pricing.currency : null,
      locations: locations.filter((l) => typeof l?.name === "string").map((l) => ({ id: l.name, name: l.city || l.description || l.name, country: l.country ?? null })),
      serverTypes: types.map(toServerType).filter(Boolean),
      images: toImages(images),
      sshKeys: keys.filter((k) => k?.id !== undefined).map((k) => ({ id: String(k.id), name: String(k.name ?? k.id), fingerprint: k.fingerprint ?? null })),
    });
  }

  if (!["create", "status", "remove"].includes(operation)) throw new ProviderError(`The operation "${String(operation).slice(0, 40)}" is not known.`, 400);
  const reference = String(server?.reference ?? "");
  if (!LABEL_VALUE.test(reference)) throw new ProviderError("The request has no valid reference.", 422);
  const id = server.id === null || server.id === undefined ? null : String(server.id);

  if (operation === "create") {
    const sshKeys = checkCreate(server);
    // The panel sends "create" one time. A server with the reference is the server of an earlier copy of the request.
    const [found] = await byReference(api, reference);
    if (found) return { server: toServer(found, projectId) };
    let made;
    try {
      made = await api.call("POST", "/servers", {
        name: server.name,
        server_type: server.serverType,
        location: server.location,
        image: server.image,
        ssh_keys: sshKeys,
        user_data: server.userData,
        labels: { "managed-by": "cloudfactory", [REFERENCE]: reference },
        start_after_create: true,
        public_net: { enable_ipv4: true, enable_ipv6: true },
      });
    } catch (error) {
      if (error.code !== "uniqueness_error") throw error;
      const named = await api.call("GET", `/servers?name=${encodeURIComponent(server.name)}`);
      const same = (Array.isArray(named.servers) ? named.servers : []).find((s) => s?.name === server.name);
      if (same?.labels?.[REFERENCE] === reference) return { server: toServer(same, projectId) };
      throw new ProviderError(`Hetzner has a different server with the name ${server.name} in this project. Select a different name.`, 422, error.code);
    }
    // The answer also has "root_password" when the server has no SSH key. The plugin drops it.
    if (!made?.server || made.server.id === undefined) throw new ProviderError("Hetzner gave no server in its answer.", 502);
    return { server: toServer(made.server, projectId) };
  }

  if (operation === "status") {
    const s = id === null ? (await byReference(api, reference))[0] : await byId(api, id);
    // A server with a different reference is not the server of the panel.
    return { server: s && s.labels?.[REFERENCE] === reference ? toServer(s, projectId) : null };
  }

  // remove: the plugin does not wait for the action of Hetzner.
  if (id === null) {
    for (const s of await byReference(api, reference)) await api.call("DELETE", `/servers/${s.id}`, undefined, { missing: true });
    return {};
  }
  const s = await byId(api, id);
  if (!s) return {};
  if (s.labels?.[REFERENCE] !== reference) {
    throw new ProviderError(`The server ${id} at Hetzner is not a server that this panel made. Delete it in the console of Hetzner.`, 422);
  }
  await api.call("DELETE", `/servers/${id}`, undefined, { missing: true });
  return {};
}

/**
 * Runs one operation of the contract. "request" is the body from the panel. The answer is the
 * body of the answer to the panel. An error is a ProviderError.
 */
export async function handle(request, { base, fetch: fetcher, timeout } = {}) {
  const { operation, credentials = {}, server = null } = request;
  const token = String(credentials?.apiToken ?? "").trim();
  if (!token) throw new ProviderError("Enter the API token of the Hetzner project.", 422);
  const api = new Hetzner({ token, base, fetch: fetcher, timeout });
  try {
    return await run(api, operation, server ?? {}, credentials?.projectId);
  } catch (error) {
    throw explain(error, operation, server);
  }
}
