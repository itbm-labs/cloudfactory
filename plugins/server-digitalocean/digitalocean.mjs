// The DigitalOcean side of the plugin: the five operations of the contract cf-server-provider/1,
// with the Droplets of the DigitalOcean API (api.digitalocean.com/v2). It has no dependencies.
// Refer to README.md and to docs/plugins.md#server-providers.
//
// "create" makes a Droplet with the user data of the panel. The user data has a join token: the
// plugin sends it to DigitalOcean and to no other place. It does not log it and does not keep it.

/** The tag of each Droplet that the plugin makes. */
export const TAG = "cloudfactory";

/** The start of the tag that keeps the reference of the panel on each Droplet that the plugin makes. */
export const REFERENCE = "cloudfactory-reference:";

/** The largest user data that DigitalOcean accepts, in bytes (64 KiB). */
export const MAX_USER_DATA = 65536;

/** The scopes of a token with custom scopes. */
export const SCOPES = "droplet:create, droplet:read, droplet:delete, regions:read, sizes:read, image:read, ssh_key:read, tag:create and tag:read";

/**
 * The longest time of one call to DigitalOcean, in milliseconds. The panel waits 30 seconds for
 * "create", and "create" sends three requests one after the other.
 */
const TIMEOUT = 8000;

/** At most 10 pages of 200 entries for each list. 200 is the maximum of DigitalOcean. */
const PER_PAGE = 200;
const MAX_PAGES = 10;

const MIB = 1024 ** 2;
const GIB = 1024 ** 3;

/** The states of a Droplet, and their names in the contract. Other states are "unknown". */
const STATES = {
  new: "starting",
  active: "running",
  off: "off",
  archive: "removing",
};

/**
 * The countries of the regions. DigitalOcean gives no country, so the plugin uses the letters at
 * the start of the slug of the region, for example "fra" in "fra1". A region with different
 * letters has no country.
 */
const COUNTRIES = {
  ams: "NL",
  atl: "US",
  blr: "IN",
  fra: "DE",
  lon: "GB",
  nyc: "US",
  sfo: "US",
  sgp: "SG",
  syd: "AU",
  tor: "CA",
};

/**
 * A reference of the panel in a tag. A tag has letters, digits, ":", "-" and "_", with up to 255
 * characters. The reference has no ":", so that the tag of one reference is not the start of a
 * different tag.
 */
const REFERENCE_VALUE = /^[A-Za-z0-9_-]{1,100}$/;

/** A DigitalOcean ID of a Droplet or an SSH key. */
const NUMERIC_ID = /^[0-9]{1,20}$/;

/** The slug of a distribution image for x86-64, for example "ubuntu-26-04-x64". The group is the version. */
const IMAGE_SLUG = /^[a-z]+(?:-[a-z]+)*-([0-9]+(?:-[0-9]+)*)-x64$/;

/** The message of DigitalOcean for a tag that exists already. */
const TAG_EXISTS = /\bexists\b/i;

/** The messages of DigitalOcean for a size, a region or an image that it cannot use now. */
const UNAVAILABLE = /not available|unavailable|invalid|capacity/i;

const TOKEN_REFUSED = "DigitalOcean refused the API token. The token is not correct, or it is expired. Make a new personal access token in API > Tokens in the control panel of DigitalOcean.";

/**
 * An error that the panel shows to the user. "status" is the HTTP status of the answer to the
 * panel. For "create", 422 means that DigitalOcean made no Droplet, and 502 means that the plugin
 * does not know. "code" is the error ID of DigitalOcean, "digitalocean" the HTTP status of
 * DigitalOcean, and "detail" the message of DigitalOcean.
 */
export class ProviderError extends Error {
  constructor(message, status = 502, code = "") {
    super(message);
    this.status = status;
    this.code = code;
    this.digitalocean = 0;
    this.detail = "";
  }
}

/** A client of the DigitalOcean API v2, with a personal access token. */
export class DigitalOcean {
  constructor({ token, base = "https://api.digitalocean.com/v2", timeout = TIMEOUT, fetch: fetcher = globalThis.fetch } = {}) {
    this.token = token;
    this.base = base.replace(/\/$/, "");
    this.timeout = timeout;
    this.fetch = fetcher;
  }

  /** The body of the answer, or null for 404 when "missing" is true. An answer with no body (204) is {}. */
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
      throw new ProviderError(`DigitalOcean did not answer: ${error.message}`);
    }
    let data;
    try {
      data = text ? JSON.parse(text) : {};
    } catch {
      data = null;
    }
    if (data === null || typeof data !== "object") throw new ProviderError(`DigitalOcean did not answer correctly (HTTP status ${r.status}).`);
    if (!r.ok) {
      const code = typeof data.id === "string" ? data.id.slice(0, 40) : "";
      // Most errors are {"id", "message"}. A refused tag is {"error", "messages", "root_causes"}.
      // server.mjs cuts the text after it hides the secrets.
      const text = [data.message, data.error].find((t) => typeof t === "string" && t.trim());
      const detail = text ? text.trim() : `HTTP status ${r.status}`;
      const error = r.status >= 500
        ? new ProviderError(`DigitalOcean did not answer: ${detail}${code ? ` (${code})` : ""}`, 502, code)
        : new ProviderError(`DigitalOcean refused the request: ${detail}${code ? ` (${code})` : ""}`, 422, code);
      error.digitalocean = r.status;
      error.detail = detail;
      throw error;
    }
    return data;
  }

  /** All the entries of a list, from all pages. A 404 is an empty list when "missing" is true. */
  async all(path, field, { missing = false } = {}) {
    const out = [];
    for (let page = 1; page <= MAX_PAGES; page++) {
      const sep = path.includes("?") ? "&" : "?";
      const data = await this.call("GET", `${path}${sep}page=${page}&per_page=${PER_PAGE}`, undefined, { missing });
      const list = Array.isArray(data?.[field]) ? data[field] : [];
      out.push(...list);
      if (!data?.links?.pages?.next || list.length === 0) break;
    }
    return out;
  }
}

/** A number from a price of DigitalOcean (a number such as 0.00743999984115362), rounded to "digits" decimals, or null. */
function amount(value, digits) {
  const n = typeof value === "number" || (typeof value === "string" && value.trim() !== "") ? Number(value) : Number.NaN;
  if (!Number.isFinite(n) || n < 0) return null;
  const f = 10 ** digits;
  return Math.round(n * f) / f;
}

/** A region of DigitalOcean in the form of the contract. */
export function toLocation(r) {
  const prefix = /^[a-z]+/.exec(r.slug)?.[0] ?? "";
  return {
    id: r.slug,
    name: (typeof r.name === "string" && r.name.trim()) || r.slug,
    country: Object.hasOwn(COUNTRIES, prefix) ? COUNTRIES[prefix] : null,
  };
}

/**
 * A size of DigitalOcean in the form of the contract, or null for a size that DigitalOcean does
 * not offer now, or a GPU size. "regions" has the regions that are available, by their slug. A
 * size is in a region when the size and the region both give it: the two lists can differ.
 */
export function toServerType(s, regions) {
  if (!s || s.available !== true || typeof s.slug !== "string" || !s.slug) return null;
  if (Number(s.gpu_info?.count ?? 0) > 0) return null;
  const locations = (Array.isArray(s.regions) ? s.regions : []).filter((slug) => {
    const region = regions.get(slug);
    return region !== undefined && (!Array.isArray(region.sizes) || region.sizes.includes(s.slug));
  });
  // The prices are the same in all regions, in US dollars.
  const monthly = amount(s.price_monthly, 2);
  const description = typeof s.description === "string" ? s.description.trim() : "";
  return {
    id: s.slug,
    name: description ? `${s.slug} (${description})` : s.slug,
    cpus: s.vcpus,
    memoryBytes: Math.round(Number(s.memory) * MIB),
    diskBytes: Math.round(Number(s.disk) * GIB),
    architecture: "x86-64",
    locations: [...new Set(locations)],
    prices: monthly === null ? [] : [{ location: null, monthly, hourly: amount(s.price_hourly, 5) }],
  };
}

/**
 * A distribution image of DigitalOcean in the form of the contract, or null. The ID is the slug,
 * because "POST /droplets" takes the slug of a public image. The version comes from the slug:
 * "ubuntu-26-04-x64" is 26.04.
 */
export function toImage(i) {
  if (!i || i.status !== "available" || typeof i.slug !== "string") return null;
  const m = IMAGE_SLUG.exec(i.slug);
  if (!m) return null;
  const distribution = typeof i.distribution === "string" ? i.distribution.trim() : "";
  const name = typeof i.name === "string" ? i.name.trim() : "";
  return {
    id: i.slug,
    // DigitalOcean gives names such as "13 x64". The plugin adds the distribution.
    name: !name ? i.slug : distribution && !name.toLowerCase().startsWith(distribution.toLowerCase()) ? `${distribution} ${name}` : name,
    os: distribution.toLowerCase(),
    version: m[1].replaceAll("-", "."),
    architectures: ["x86-64"],
  };
}

/** A Droplet in the form of the contract. The addresses are the public IPv4 and IPv6 addresses. */
export function toServer(d) {
  const addresses = [];
  const networks = [d.networks?.v4, d.networks?.v6].flatMap((list) => (Array.isArray(list) ? list : []));
  for (const n of networks) {
    if (n?.type === "public" && typeof n.ip_address === "string" && n.ip_address && !addresses.includes(n.ip_address)) addresses.push(n.ip_address);
  }
  const id = String(d.id);
  return {
    id,
    state: STATES[d.status] ?? "unknown",
    addresses,
    consoleUrl: NUMERIC_ID.test(id) ? `https://cloud.digitalocean.com/droplets/${id}` : "https://cloud.digitalocean.com/droplets",
  };
}

/** True when the Droplet has the tag of the reference. */
function hasReference(d, reference) {
  return Array.isArray(d?.tags) && d.tags.includes(`${REFERENCE}${reference}`);
}

/** The Droplets that have the tag of the reference. DigitalOcean filters by the tag, and the plugin checks it again. */
async function byReference(api, reference) {
  // A 404 for a tag that does not exist yet is the same as no Droplet.
  const list = await api.all(`/droplets?tag_name=${encodeURIComponent(`${REFERENCE}${reference}`)}`, "droplets", { missing: true });
  return list.filter((d) => hasReference(d, reference) && NUMERIC_ID.test(String(d.id)));
}

/** The Droplet with the ID, or null when DigitalOcean does not have it. */
async function byId(api, id) {
  if (!NUMERIC_ID.test(id)) return null;
  return (await api.call("GET", `/droplets/${id}`, undefined, { missing: true }))?.droplet ?? null;
}

/**
 * Makes the tags of a new Droplet, at the same time. A tag that exists already is not an error.
 * DigitalOcean puts the tags on a Droplet after it made the Droplet. Thus a token with no scope
 * tag:create must fail here, before DigitalOcean makes a Droplet that the panel cannot find.
 */
async function makeTags(api, names) {
  await Promise.all(names.map(async (name) => {
    try {
      await api.call("POST", "/tags", { name });
    } catch (error) {
      if (error instanceof ProviderError && (error.digitalocean === 409 || error.digitalocean === 422) && TAG_EXISTS.test(error.detail)) return;
      throw error;
    }
  }));
}

/** A value of the request for an error text. */
const shown = (value) => String(value ?? "").slice(0, 100);

/**
 * The answer to the panel for an error of DigitalOcean. The plugin maps the message for the
 * Droplet limit first, then the HTTP status. DigitalOcean gives the Droplet limit with 403 or 422.
 */
export function explain(error, operation, server) {
  if (!(error instanceof ProviderError) || !error.digitalocean) return error;
  const create = operation === "create";
  const { code, digitalocean: status, detail } = error;
  const out = (message, to) => Object.assign(new ProviderError(message, to, code), { digitalocean: status, detail });
  if (/droplet limit/i.test(detail)) {
    return out("The DigitalOcean account has no room for a new Droplet. Ask DigitalOcean for a higher Droplet limit, or delete a Droplet.", 422);
  }
  if (status === 401) return out(TOKEN_REFUSED, 422);
  if (status === 403) return out(`The API token cannot do this. Give the token full access, or the custom scopes ${SCOPES}. DigitalOcean: ${detail}`, 422);
  if (status === 429) return out("DigitalOcean refused too many requests. Try again in a minute.", create ? 422 : 502);
  if (status >= 500) return out(`DigitalOcean did not answer: ${detail}${code ? ` (${code})` : ""}`, 502);
  if (create && status === 422 && UNAVAILABLE.test(detail)) {
    if (/\bimage\b/i.test(detail)) {
      return out(`DigitalOcean cannot make a Droplet with the image ${shown(server?.image)} in ${shown(server?.location)}. Select a different image or region. DigitalOcean: ${detail}`, 422);
    }
    if (/\b(size|region)\b/i.test(detail)) {
      return out(`DigitalOcean cannot make a Droplet of the size ${shown(server?.serverType)} in ${shown(server?.location)} now. Select a different region or size. DigitalOcean: ${detail}`, 422);
    }
  }
  return out(`DigitalOcean refused the request: ${detail}${code ? ` (${code})` : ""}`, 422);
}

/** Checks the values of "create" before the plugin sends them to DigitalOcean. */
function checkCreate(server) {
  for (const key of ["name", "location", "serverType", "image"]) {
    if (typeof server[key] !== "string" || !server[key]) throw new ProviderError(`The request has no ${key}.`, 422);
  }
  if (typeof server.userData !== "string") throw new ProviderError("The request has no user data.", 422);
  if (Buffer.byteLength(server.userData, "utf8") > MAX_USER_DATA) throw new ProviderError("The user data is larger than 64 KiB. DigitalOcean does not accept more.", 422);
  const keys = server.sshKeys ?? [];
  if (!Array.isArray(keys)) throw new ProviderError("The SSH keys are not a list.", 422);
  for (const key of keys) {
    if (!NUMERIC_ID.test(String(key))) throw new ProviderError(`DigitalOcean has no SSH key "${String(key).slice(0, 100)}".`, 422);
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

/** Runs one operation with the client of the account. Errors of DigitalOcean leave it as they are: "handle" explains them. */
async function run(api, operation, server) {
  if (operation === "verify") {
    // This checks the token and the scopes droplet:read and tag:read. A token that cannot create
    // Droplets passes this check. "create" then reports it. The plugin does not read the SSH keys
    // here, because DigitalOcean accepts only 10 requests for them in one minute.
    await api.call("GET", `/droplets?tag_name=${TAG}&per_page=1`, undefined, { missing: true });
    return { account: null };
  }

  if (operation === "catalogue") {
    // The calls run at the same time, because the panel waits 30 seconds for the answer.
    const [regions, sizes, images, keys] = await Promise.all([
      api.all("/regions", "regions"),
      api.all("/sizes", "sizes"),
      api.all("/images?type=distribution", "images"),
      api.all("/account/keys", "ssh_keys"),
    ]);
    const available = regions.filter((r) => r?.available === true && typeof r.slug === "string" && r.slug);
    const offered = new Map(available.map((r) => [r.slug, r]));
    return fitCatalogue({
      currency: "USD",
      locations: available.map(toLocation),
      serverTypes: sizes.map((s) => toServerType(s, offered)).filter(Boolean),
      images: images.map(toImage).filter(Boolean),
      sshKeys: keys
        .filter((k) => k?.id !== undefined && k?.id !== null)
        .map((k) => ({ id: String(k.id), name: String(k.name ?? k.id), fingerprint: typeof k.fingerprint === "string" ? k.fingerprint : null })),
    });
  }

  if (!["create", "status", "remove"].includes(operation)) throw new ProviderError(`The operation "${String(operation).slice(0, 40)}" is not known.`, 400);
  const reference = String(server?.reference ?? "");
  if (!REFERENCE_VALUE.test(reference)) throw new ProviderError("The request has no valid reference.", 422);
  const id = server.id === null || server.id === undefined ? null : String(server.id);

  if (operation === "create") {
    const sshKeys = checkCreate(server);
    // The panel sends "create" one time. A Droplet with the reference is the Droplet of an earlier
    // copy of the request. DigitalOcean permits two Droplets with the same name, so only the tag
    // finds it.
    const [found] = await byReference(api, reference);
    if (found) return { server: toServer(found) };
    const tags = [TAG, `${REFERENCE}${reference}`];
    await makeTags(api, tags);
    const made = await api.call("POST", "/droplets", {
      name: server.name,
      region: server.location,
      size: server.serverType,
      image: server.image,
      ssh_keys: sshKeys,
      user_data: server.userData,
      ipv6: true,
      monitoring: false,
      tags,
    });
    if (!made?.droplet || made.droplet.id === undefined || made.droplet.id === null) throw new ProviderError("DigitalOcean gave no Droplet in its answer.", 502);
    // "status" and "remove" do not accept a Droplet with no tag of the reference. With 502, the
    // panel does not keep the ID, and looks for the Droplet with the reference.
    if (Array.isArray(made.droplet.tags) && !hasReference(made.droplet, reference)) {
      throw new ProviderError(`DigitalOcean made the Droplet ${shown(made.droplet.id)}, but did not give it the tag of the reference. If the panel does not find the Droplet, delete it in the control panel of DigitalOcean.`, 502);
    }
    return { server: toServer(made.droplet) };
  }

  if (operation === "status") {
    const d = id === null ? (await byReference(api, reference))[0] : await byId(api, id);
    // A Droplet with no tag of the reference is not the server of the panel.
    return { server: d && hasReference(d, reference) ? toServer(d) : null };
  }

  // remove: the plugin does not wait until DigitalOcean deleted the Droplet.
  if (id === null) {
    for (const d of await byReference(api, reference)) await api.call("DELETE", `/droplets/${d.id}`, undefined, { missing: true });
    return {};
  }
  const d = await byId(api, id);
  if (!d) return {};
  if (!hasReference(d, reference)) {
    throw new ProviderError(`The Droplet ${id} at DigitalOcean is not a Droplet that this panel made. Delete it in the control panel of DigitalOcean.`, 422);
  }
  await api.call("DELETE", `/droplets/${id}`, undefined, { missing: true });
  return {};
}

/**
 * Runs one operation of the contract. "request" is the body from the panel. The answer is the
 * body of the answer to the panel. An error is a ProviderError.
 */
export async function handle(request, { base, fetch: fetcher, timeout } = {}) {
  const { operation, credentials = {}, server = null } = request;
  const token = String(credentials?.apiToken ?? "").trim();
  if (!token) throw new ProviderError("Enter the API token of DigitalOcean.", 422);
  const api = new DigitalOcean({ token, base, fetch: fetcher, timeout });
  try {
    return await run(api, operation, server ?? {});
  } catch (error) {
    throw explain(error, operation, server);
  }
}
