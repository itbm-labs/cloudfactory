// Tests of the Vultr servers plugin, with a fake Vultr API. Run: node --test test/*.test.mjs
import assert from "node:assert/strict";
import { createHash, createHmac } from "node:crypto";
import { test } from "node:test";
import { fingerprint, handle, MAX_USER_DATA, ProviderError, REFERENCE, toImage, toServer, toServerType, Vultr } from "../vultr.mjs";
import { redact, server } from "../server.mjs";

const GIB = 1024 ** 3;
const JOIN = "cfj_AbCdEfGhIjKlMnOpQrStUvWxYz012345";
const USER_DATA = `#!/bin/sh\nset -eu\nCF_JOIN_TOKEN='${JOIN}' sh /root/cloudfactory-install.sh --join - --panel 'https://panel.example.com' --name 'web-04' --roles 'web'\n`;
const ENCODED = Buffer.from(USER_DATA).toString("base64");
const REF = "01jdx7k2d6c5w4m0b7r2n9q3ta";
const OTHER = "01jdx7k2d6c5w4m0b7r2n9q3zz";
const TAG = `${REFERENCE}:${REF}`;
const KEY_1 = "3b8066a7-b438-455a-9688-44afc9a3597f";
const KEY_2 = "5c3d1a4e-9f2b-4c6d-8e7a-1b2c3d4e5f60";

/** An OpenSSH public key with a random body, and its MD5 fingerprint. */
function publicKey(type, seed) {
  const name = Buffer.from(type);
  const blob = Buffer.concat([Buffer.alloc(4), name, createHash("sha256").update(seed).digest()]);
  blob.writeUInt32BE(name.length, 0);
  const md5 = createHash("md5").update(blob).digest("hex").match(/../g).join(":");
  return { key: `${type} ${blob.toString("base64")} ${seed}@example`, md5 };
}

const ADMIN = publicKey("ssh-ed25519", "admin");
const OPS = publicKey("ssh-rsa", "ops");

const plan = (id, fields = {}) => ({
  id, vcpu_count: 1, ram: 1024, disk: 25, disk_type: "SSD", disk_count: 1, bandwidth: 1024, monthly_cost: 5, hourly_cost: 0.007,
  invoice_type: "monthly", type: "vc2", locations: ["ewr", "ams"], cpu_vendor: "Intel", storage_type: "local_storage",
  deploy_ondemand: true, deploy_preemptible: false, location_cost: {}, gpu_brand: "none", ...fields,
});

/** A fake of the parts of the Vultr API v2 that the plugin uses. Each list has 2 entries on each page. */
class FakeVultr {
  constructor() {
    this.instances = new Map();
    this.requests = [];
    this.next = 1;
    this.delay = 0;
    this.active = 0;
    this.maxActive = 0;
    // True when the tag filter of GET /instances does nothing.
    this.looseFilter = false;
    // A function (method, path, url) that gives an answer instead of the fake, for errors.
    this.fault = null;
    this.regions = [
      { id: "ewr", city: "New Jersey", country: "US", continent: "North America", options: ["ddos_protection"], connectivity: ["public_ip", "nat_gateway"] },
      { id: "ams", city: "Amsterdam", country: "NL", continent: "Europe", options: [], connectivity: ["public_ip"] },
      { id: "fra", city: "Frankfurt", country: "de", continent: "Europe", options: [] },
      // A region where an instance has no public IP address.
      { id: "nat", city: "Private", country: "US", continent: "North America", options: [], connectivity: ["nat_gateway"] },
    ];
    this.plans = [
      plan("vc2-1c-1gb", { location_cost: { ams: { monthly_cost: 7.5, hourly_cost: 0.01 }, sao: { monthly_cost: 9, hourly_cost: 0.012 } } }),
      plan("vhp-2c-4gb-amd", { vcpu_count: 2, ram: 4096, disk: 100, monthly_cost: 24, hourly_cost: 0.036, type: "vhp", cpu_vendor: "AMD", locations: ["ewr"] }),
      // An ARM plan, with no hourly price and two disks.
      plan("vc2-2c-4gb-arm", { vcpu_count: 2, ram: 4096, disk: 40, disk_count: 2, monthly_cost: 12, hourly_cost: undefined, cpu_vendor: "Ampere", locations: ["ams", "ams"] }),
      plan("vcg-l40s-16c-180g-48vram", { type: "vcg", locations: [] }),
      plan("vcg-b200-roce", { type: "vcg", deploy_ondemand: false }),
      plan("vc2-1c-0.5gb-v6", { ram: 512, disk: 10, monthly_cost: 2.5 }),
    ];
    this.os = [
      { id: 2625, name: "Debian 13 x64 (trixie)", arch: "x64", family: "debian" },
      { id: 2760, name: "Ubuntu 26.04 LTS x64", arch: "x64", family: "ubuntu" },
      { id: 2761, name: "Ubuntu 26.04 LTS arm64", arch: "arm64", family: "ubuntu" },
      { id: 448, name: "Rocky Linux x64", arch: "x64", family: "rockylinux" },
      { id: 159, name: "Custom", arch: "x64", family: "iso" },
      { id: 2999, name: "Debian 13 riscv64", arch: "riscv64", family: "debian" },
    ];
    this.sshKeys = [
      { id: KEY_1, date_created: "2026-01-01T00:00:00+00:00", name: "Admin laptop", ssh_key: ADMIN.key },
      { id: KEY_2, date_created: "2026-01-02T00:00:00+00:00", name: "Operations", ssh_key: OPS.key },
      { id: "9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d", date_created: "2026-01-03T00:00:00+00:00", name: "", ssh_key: "not a key" },
    ];
    this.fetch = this.fetch.bind(this);
  }

  addInstance(fields = {}) {
    const id = `cb676a46-66fd-4dfb-b839-${String(this.next++).padStart(12, "0")}`;
    const i = {
      id, os: "Debian 13 x64 (trixie)", ram: 1024, disk: 25, main_ip: "203.0.113.44", vcpu_count: 1, region: "ewr", plan: "vc2-1c-1gb",
      date_created: "2026-12-06T10:42:07+00:00", status: "active", power_status: "running", server_status: "ok",
      v6_main_ip: "2001:db8:44::1", v6_network: "2001:db8:44::", v6_network_size: 64, label: `server-${id.slice(-4)}`, hostname: "server",
      kvm: "https://my.vultr.com/subs/vps/novnc/api.php?data=secret-console-token", tags: [], os_id: 2625, default_password: "RootPassword-Do-Not-Show",
      ...fields,
    };
    this.instances.set(id, i);
    return i;
  }

  page(u, field, list) {
    const start = Number(Buffer.from(u.searchParams.get("cursor") ?? "", "base64").toString().replace("next__", "") || 0);
    const next = start + 2 < list.length ? Buffer.from(`next__${start + 2}`).toString("base64") : "";
    return { [field]: list.slice(start, start + 2), meta: { total: list.length, links: { next, prev: "" } } };
  }

  async fetch(url, init = {}) {
    this.active++;
    this.maxActive = Math.max(this.maxActive, this.active);
    try {
      if (this.delay) await new Promise((resolve) => setTimeout(resolve, this.delay));
      return this.answer(url, init);
    } finally {
      this.active--;
    }
  }

  answer(url, init) {
    const u = new URL(url);
    const path = u.pathname.replace(/^\/v2/, "");
    const method = init.method ?? "GET";
    const body = init.body ? JSON.parse(init.body) : undefined;
    this.requests.push({ method, path: `${path}${u.search}`, body });
    const ok = (value, status = 200) => new Response(JSON.stringify(value), { status });
    const fail = (status, error) => new Response(JSON.stringify({ error, status }), { status });
    const auth = init.headers.Authorization;
    if (auth === "Bearer blocked-key") return fail(401, "Unauthorized IP address: 198.51.100.7");
    if (auth !== "Bearer good-key") return fail(401, "Invalid API token.");
    const faulty = this.fault?.(method, path, u);
    if (faulty) return faulty;
    let m;
    if (path === "/account") return ok({ account: { name: "Example Ltd", email: "admin@example.com", acls: ["manage_servers"], balance: -10, pending_charges: 1.5 } });
    if (path === "/regions") return ok(this.page(u, "regions", this.regions));
    if (path === "/plans") return ok(this.page(u, "plans", u.searchParams.get("type") === "all" ? this.plans : []));
    if (path === "/os") return ok(this.page(u, "os", this.os));
    if (path === "/ssh-keys") return ok(this.page(u, "ssh_keys", this.sshKeys));
    if (path === "/instances" && method === "GET") {
      let list = [...this.instances.values()];
      const tag = u.searchParams.get("tag");
      if (tag && !this.looseFilter) list = list.filter((i) => i.tags.includes(tag));
      return ok({ instances: list.slice(0, Number(u.searchParams.get("per_page") ?? 100)), meta: { total: list.length, links: { next: "", prev: "" } } });
    }
    if (path === "/instances" && method === "POST") {
      const i = this.addInstance({
        label: body.label, hostname: body.hostname, region: body.region, plan: body.plan, os_id: body.os_id, tags: body.tags,
        status: "pending", power_status: "running", server_status: "none", main_ip: "0.0.0.0", v6_main_ip: "", v6_network: "",
      });
      return ok({ instance: i }, 202);
    }
    if ((m = /^\/instances\/([^/]+)$/.exec(path))) {
      const i = this.instances.get(m[1]);
      if (!i) return fail(404, "Instance not found.");
      if (method === "DELETE") {
        this.instances.delete(i.id);
        return new Response(null, { status: 204 });
      }
      return ok({ instance: i });
    }
    return fail(404, `No route ${method} ${path}`);
  }

  /** The requests that change something at Vultr. */
  writes() {
    return this.requests.filter((r) => r.method !== "GET").map((r) => `${r.method} ${r.path}`);
  }
}

const credentials = { apiKey: "good-key" };
const options = (api, more = {}) => ({ base: "https://api.test/v2", fetch: api.fetch, ...more });
const call = (api, operation, srv = null, creds = credentials) => handle({ operation, credentials: creds, server: srv }, options(api));
const newServer = (more = {}) => ({ reference: REF, name: "web-04", location: "ewr", serverType: "vc2-1c-1gb", image: "2625", sshKeys: [KEY_1], userData: USER_DATA, ...more });
const refused = (status, pattern) => (e) => e instanceof ProviderError && e.status === status && pattern.test(e.message);
const vultrError = (status, error) => () => new Response(JSON.stringify({ error, status }), { status });
const consoleUrl = (id) => `https://my.vultr.com/subs/?id=${id}`;

test("verify checks the key, gives the name of the account, and explains a refused IP address", async () => {
  const api = new FakeVultr();
  assert.deepEqual(await call(api, "verify"), { account: "Example Ltd" });
  assert.deepEqual(api.requests.map((r) => r.path).sort(), ["/account", "/instances?per_page=1"]);
  assert.deepEqual(api.writes(), []);

  // A user with no access to the account passes, with no name.
  api.fault = (method, path) => (path === "/account" ? vultrError(403, "Unauthorized")() : null);
  assert.deepEqual(await call(api, "verify"), { account: null });
  api.fault = null;

  await assert.rejects(call(api, "verify", null, { apiKey: "bad" }), refused(422, /^Vultr refused the API key\. Make sure that the key is correct and that its user can manage instances\. When the Access Control List in Manage User > API Access limits the addresses, add the IP address of the plugin to it\.$/));
  await assert.rejects(call(api, "verify", null, { apiKey: "blocked-key" }), refused(422, /^Vultr refused the IP address of the plugin\. Add the IP address of the plugin to the Access Control List in the Vultr Console, in Manage User > API Access\.$/));
  await assert.rejects(call(api, "verify", null, {}), refused(422, /Enter the API key of the Vultr account/));
  await assert.rejects(call(api, "explode", null), refused(400, /operation "explode" is not known/));
});

test("catalogue gives the locations, the server types, the images and the SSH keys in the form of the contract", async () => {
  const api = new FakeVultr();
  const out = await call(api, "catalogue");
  assert.equal(out.currency, "USD");
  // The region with no public IP address is not in the catalogue.
  assert.deepEqual(out.locations, [
    { id: "ewr", name: "New Jersey", country: "US" },
    { id: "ams", name: "Amsterdam", country: "NL" },
    { id: "fra", name: "Frankfurt", country: "DE" },
  ]);
  // No plan with no location, no plan that Vultr does not deploy on demand, and no IPv6-only plan.
  assert.deepEqual(out.serverTypes, [
    {
      id: "vc2-1c-1gb", name: "vc2-1c-1gb (1 vCPU, 1 GB memory, 25 GB disk)", cpus: 1, memoryBytes: GIB, diskBytes: 25 * GIB, architecture: "x86-64",
      locations: ["ewr", "ams"],
      // One price for all locations, and the price of Amsterdam. The price of a location that the plan does not have is not there.
      prices: [{ location: null, monthly: 5, hourly: 0.007 }, { location: "ams", monthly: 7.5, hourly: 0.01 }],
    },
    {
      id: "vhp-2c-4gb-amd", name: "vhp-2c-4gb-amd (2 vCPU, 4 GB memory, 100 GB disk)", cpus: 2, memoryBytes: 4 * GIB, diskBytes: 100 * GIB, architecture: "x86-64",
      locations: ["ewr"], prices: [{ location: null, monthly: 24, hourly: 0.036 }],
    },
    {
      id: "vc2-2c-4gb-arm", name: "vc2-2c-4gb-arm (2 vCPU, 4 GB memory, 2 x 40 GB disks)", cpus: 2, memoryBytes: 4 * GIB, diskBytes: 40 * GIB, architecture: "arm64",
      locations: ["ams"], prices: [{ location: null, monthly: 12, hourly: null }],
    },
  ]);
  // Only Debian and Ubuntu, with an architecture of the panel. The version comes from the name.
  assert.deepEqual(out.images, [
    { id: "2625", name: "Debian 13 x64 (trixie)", os: "debian", version: "13", architectures: ["x86-64"] },
    { id: "2760", name: "Ubuntu 26.04 LTS x64", os: "ubuntu", version: "26.04", architectures: ["x86-64"] },
    { id: "2761", name: "Ubuntu 26.04 LTS arm64", os: "ubuntu", version: "26.04", architectures: ["arm64"] },
  ]);
  // The SSH keys come from two pages. The plugin calculates the fingerprints. The public keys are not in the catalogue.
  assert.deepEqual(out.sshKeys, [
    { id: KEY_1, name: "Admin laptop", fingerprint: ADMIN.md5 },
    { id: KEY_2, name: "Operations", fingerprint: OPS.md5 },
    { id: "9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d", name: "9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d", fingerprint: null },
  ]);
  assert.ok(api.requests.some((r) => r.path === "/plans?type=all&per_page=500"));
  assert.ok(api.requests.some((r) => r.path === `/ssh-keys?per_page=500&cursor=${encodeURIComponent(Buffer.from("next__2").toString("base64"))}`));
  assert.equal(JSON.stringify(out).includes("ssh-ed25519"), false);
  assert.deepEqual(api.writes(), []);
});

test("catalogue asks Vultr for the four lists at the same time", async () => {
  const api = new FakeVultr();
  api.delay = 20;
  await call(api, "catalogue");
  assert.equal(api.maxActive, 4);
});

test("the client follows the cursor of Vultr, and stops after 20 pages", async () => {
  const paths = [];
  const endless = async (url) => {
    paths.push(new URL(url).search);
    return new Response(JSON.stringify({ os: [{ id: paths.length }], meta: { links: { next: "bmV4dA==", prev: "" } } }));
  };
  const api = new Vultr({ key: "good-key", base: "https://api.test/v2", fetch: endless });
  assert.equal((await api.all("/os", "os")).length, 20);
  assert.deepEqual(paths.slice(0, 2), ["?per_page=500", "?per_page=500&cursor=bmV4dA%3D%3D"]);
});

test("toServerType, toImage, fingerprint and toServer map the forms of Vultr", () => {
  // A plan with no "vcpu_count", no memory or no location is not a server type.
  assert.equal(toServerType(plan("x", { vcpu_count: undefined })), null);
  assert.equal(toServerType(plan("x", { ram: 0 })), null);
  assert.equal(toServerType(plan("x", { locations: "ewr" })), null);
  assert.equal(toServerType(null), null);
  assert.equal(toServerType(plan("vc2-1c-1gb", { cpu_vendor: "" })).architecture, "x86-64");
  assert.equal(toServerType(plan("voc-c-2c-4gb-arm64", { cpu_vendor: "" })).architecture, "arm64");
  assert.deepEqual(toServerType(plan("vc2-1c-1gb", { monthly_cost: "x", location_cost: [] })).prices, []);
  assert.equal(toServerType(plan("vc2-1c-0.5gb", { ram: 512 })).name, "vc2-1c-0.5gb (1 vCPU, 0.5 GB memory, 25 GB disk)");

  assert.equal(toImage({ id: 1, name: "Debian", arch: "x64", family: "debian" }), null);
  assert.equal(toImage({ id: "abc", name: "Debian 13", arch: "x64", family: "debian" }), null);
  assert.equal(toImage(null), null);
  assert.equal(toImage({ id: 1, name: "Debian 13", arch: "constructor", family: "debian" }), null);
  assert.equal(fingerprint("ssh-ed25519 bm90IGEga2V5"), null);
  assert.equal(fingerprint(`ssh-rsa ${ADMIN.key.split(" ")[1]}`), null);
  assert.equal(fingerprint(undefined), null);

  const states = [
    ["pending", "running", "none", "starting"],
    ["resizing", "running", "ok", "starting"],
    ["active", "running", "installingbooting", "starting"],
    ["active", "running", "ok", "running"],
    ["active", "running", "locked", "running"],
    ["active", "stopped", "ok", "off"],
    ["suspended", "stopped", "ok", "off"],
    ["active", "paused", "ok", "unknown"],
    ["closed", "stopped", "none", "unknown"],
  ];
  for (const [status, power_status, server_status, want] of states) assert.equal(toServer({ id: "x", status, power_status, server_status }).state, want, `${status} ${power_status} ${server_status}`);
  // A pending instance has no address yet.
  const id = "cb676a46-66fd-4dfb-b839-443f2e6c0b60";
  assert.deepEqual(toServer({ id, status: "pending", main_ip: "0.0.0.0", v6_main_ip: "", default_password: "secret", kvm: "https://example.net" }), {
    id, state: "starting", addresses: [], consoleUrl: consoleUrl(id),
  });
  assert.deepEqual(toServer({ id, status: "active", power_status: "running", main_ip: "198.51.100.7", v6_main_ip: "::" }).addresses, ["198.51.100.7"]);
  // An ID that is not a UUID gets no link.
  assert.equal(toServer({ id: "../evil" }).consoleUrl, null);
});

test("create makes the instance with the user data in Base64 and the reference tag, and gives no password", async () => {
  const api = new FakeVultr();
  const out = await call(api, "create", newServer());
  const id = "cb676a46-66fd-4dfb-b839-000000000001";
  assert.deepEqual(out, { server: { id, state: "starting", addresses: [], consoleUrl: consoleUrl(id) } });
  assert.deepEqual(api.requests.map((r) => `${r.method} ${r.path}`), [
    `GET /instances?tag=${encodeURIComponent(TAG)}&per_page=500`,
    "POST /instances",
  ]);
  assert.deepEqual(api.requests[1].body, {
    region: "ewr",
    plan: "vc2-1c-1gb",
    os_id: 2625,
    label: "web-04",
    hostname: "web-04",
    sshkey_id: [KEY_1],
    user_data: ENCODED,
    enable_ipv6: true,
    backups: "disabled",
    tags: ["cloudfactory", TAG],
  });
  assert.equal(Buffer.from(api.requests[1].body.user_data, "base64").toString(), USER_DATA);
  assert.equal(JSON.stringify(out).includes("RootPassword"), false);

  // With no SSH key, the request has no "sshkey_id".
  const other = new FakeVultr();
  await call(other, "create", newServer({ sshKeys: [] }));
  assert.equal("sshkey_id" in other.requests[1].body, false);
});

test("create gives the instance that has the reference tag already, with no second POST", async () => {
  const api = new FakeVultr();
  const mine = api.addInstance({ status: "pending", tags: ["cloudfactory", TAG] });
  const out = await call(api, "create", newServer());
  assert.deepEqual(out, { server: { id: mine.id, state: "starting", addresses: ["203.0.113.44", "2001:db8:44::1"], consoleUrl: consoleUrl(mine.id) } });
  assert.deepEqual(api.writes(), []);

  // A filter that does nothing gives all instances. The plugin checks the tags, and makes the instance.
  const loose = new FakeVultr();
  loose.looseFilter = true;
  loose.addInstance({ tags: ["cloudfactory", `${REFERENCE}:${OTHER}`] });
  loose.addInstance({ tags: [`${TAG}x`] });
  const made = await call(loose, "create", newServer());
  assert.equal(made.server.id, "cb676a46-66fd-4dfb-b839-000000000003");
  assert.deepEqual(loose.writes(), ["POST /instances"]);
});

test("create gives 422 when Vultr made no instance, and 502 when the plugin does not know", async () => {
  const cases = [
    // [the answer of Vultr to the POST, the status to the panel, the message]
    [vultrError(401, "Unauthorized IP address: 198.51.100.7"), 422, /^Vultr refused the IP address of the plugin\./],
    [vultrError(403, "Forbidden"), 422, /^Vultr refused the API key\./],
    [vultrError(429, "Too Many Requests"), 422, /^Vultr refused too many requests\. Try again in a minute\.$/],
    [vultrError(503, "Rate limit reached - please try your request again later.  Current rate limit: 30 requests/sec"), 422, /too many requests/],
    // A message that the plugin selects by words ends with the message of Vultr.
    [vultrError(400, "Server add failed: You have reached the maximum monthly fee limit for this account."), 422, /^The Vultr account has reached its limit of instances or of monthly cost\. Ask Vultr for a higher limit in Billing > Limits, or delete an instance\. Vultr: Server add failed: You have reached the maximum monthly fee limit for this account\.$/],
    [vultrError(400, "You have reached the maximum number of active instances for this account."), 422, /^The Vultr account has reached its limit of instances .* Vultr: You have reached the maximum number of active instances for this account\.$/],
    [vultrError(400, "Server add failed: Instance limit reached."), 422, /^The Vultr account has reached its limit of instances .* Vultr: Server add failed: Instance limit reached\.$/],
    [vultrError(400, "Plan is not available in the selected region."), 422, /^Vultr has no free instance of the plan vc2-1c-1gb in ewr now\. Select a different location or server type\. Vultr: Plan is not available in the selected region\.$/],
    [vultrError(412, "Insufficient resources in this location"), 422, /^Vultr has no free instance of the plan vc2-1c-1gb in ewr now\. .* Vultr: Insufficient resources in this location$/],
    [vultrError(400, "Server add failed: Insufficient capacity in ewr"), 422, /no free instance of the plan vc2-1c-1gb in ewr .* Vultr: Server add failed: Insufficient capacity in ewr$/],
    // A different limit is not the limit of the account, also after "Server add failed:". Funds that are not sufficient are not a full location.
    [vultrError(400, "Server add failed: user_data exceeds the size limit"), 422, /^Vultr refused the request: Server add failed: user_data exceeds the size limit$/],
    [vultrError(400, "Server add failed: Label exceeds the character limit"), 422, /^Vultr refused the request: Server add failed: Label exceeds the character limit$/],
    [vultrError(400, "Server add failed: Label exceeds the maximum length for an instance."), 422, /^Vultr refused the request: Server add failed: Label exceeds the maximum length for an instance\.$/],
    [vultrError(400, "Server add failed: Insufficient funds. Add a payment method."), 422, /^Vultr refused the request: Server add failed: Insufficient funds\. Add a payment method\.$/],
    [vultrError(400, "Invalid SSH key"), 422, /^Vultr refused the request: Invalid SSH key$/],
    [vultrError(422, "Invalid hostname"), 422, /^Vultr refused the request: Invalid hostname$/],
    [vultrError(404, "Invalid os_id"), 422, /^Vultr refused the request: Invalid os_id$/],
    // With no message, the plugin maps the HTTP status.
    [() => new Response("{}", { status: 429 }), 422, /too many requests/],
    [() => new Response("{}", { status: 400 }), 422, /^Vultr refused the request: HTTP status 400$/],
    [() => new Response("{}", { status: 503 }), 502, /^Vultr did not answer: HTTP status 503$/],
    [vultrError(500, "Internal server error"), 502, /^Vultr did not answer: Internal server error$/],
    [() => new Response("<html>Bad gateway</html>", { status: 502 }), 502, /^Vultr did not answer correctly \(HTTP status 502\)\.$/],
    [() => new Response("not json", { status: 202 }), 502, /^Vultr did not answer correctly \(HTTP status 202\)\.$/],
    [() => new Response(JSON.stringify({ instances: [] }), { status: 202 }), 502, /^Vultr gave no instance in its answer\.$/],
  ];
  for (const [answer, status, message] of cases) {
    const api = new FakeVultr();
    api.fault = (method, path) => (method === "POST" && path === "/instances" ? answer() : null);
    await assert.rejects(call(api, "create", newServer()), refused(status, message), String(message));
  }

  // A refused key, also at the lookup before the POST, means no instance.
  const api = new FakeVultr();
  await assert.rejects(call(api, "create", newServer(), { apiKey: "bad" }), refused(422, /refused the API key/));
  assert.deepEqual(api.writes(), []);
});

test("create gives 502 when Vultr does not answer in time", async () => {
  // The timer of AbortSignal.timeout does not keep Node.js running. The test keeps it running until the abort.
  const slow = (url, init) => new Promise((resolve, reject) => {
    const alive = setTimeout(() => reject(new Error("no abort")), 5000);
    init.signal.addEventListener("abort", () => {
      clearTimeout(alive);
      reject(init.signal.reason);
    });
  });
  await assert.rejects(handle({ operation: "create", credentials, server: newServer() }, { base: "https://api.test/v2", fetch: slow, timeout: 20 }), refused(502, /^Vultr did not answer: /));
  const down = () => Promise.reject(new TypeError("fetch failed"));
  await assert.rejects(handle({ operation: "create", credentials, server: newServer() }, { base: "https://api.test/v2", fetch: down }), refused(502, /^Vultr did not answer: fetch failed$/));
});

test("create refuses values that are not valid before it calls Vultr", async () => {
  const api = new FakeVultr();
  await assert.rejects(call(api, "create", newServer({ userData: "x".repeat(MAX_USER_DATA + 1) })), refused(422, /user data has more than 65536 bytes/));
  // The limit counts bytes, not characters.
  await assert.rejects(call(api, "create", newServer({ userData: "é".repeat(MAX_USER_DATA / 2 + 1) })), refused(422, /more than 65536 bytes/));
  await assert.rejects(call(api, "create", newServer({ sshKeys: ["admin key"] })), refused(422, /^Vultr has no SSH key "admin key"\.$/));
  await assert.rejects(call(api, "create", newServer({ sshKeys: KEY_1 })), refused(422, /SSH keys are not a list/));
  await assert.rejects(call(api, "create", newServer({ image: "debian-13" })), refused(422, /^Vultr has no operating system "debian-13"\.$/));
  await assert.rejects(call(api, "create", newServer({ serverType: 22 })), refused(422, /no serverType/));
  await assert.rejects(call(api, "create", newServer({ userData: null })), refused(422, /no user data/));
  // The reference goes in a tag and in a query. A ":" or a "&" in it would find other instances.
  await assert.rejects(call(api, "create", newServer({ reference: "x&tag=cloudfactory" })), refused(422, /no valid reference/));
  await assert.rejects(call(api, "status", { reference: "", id: null }), refused(422, /no valid reference/));
  assert.deepEqual(api.requests, []);
});

test("status finds the instance by its ID or by the reference, and an instance with a different reference is not found", async () => {
  const api = new FakeVultr();
  const i = api.addInstance({ tags: ["cloudfactory", TAG] });
  const other = api.addInstance({ tags: ["cloudfactory", `${REFERENCE}:${OTHER}`] });
  const want = { server: { id: i.id, state: "running", addresses: ["203.0.113.44", "2001:db8:44::1"], consoleUrl: consoleUrl(i.id) } };
  assert.deepEqual(await call(api, "status", { reference: REF, id: i.id }), want);
  assert.deepEqual(await call(api, "status", { reference: REF, id: null }), want);
  assert.deepEqual(await call(api, "status", { reference: REF, id: other.id }), { server: null });
  assert.deepEqual(await call(api, "status", { reference: REF, id: "cb676a46-66fd-4dfb-b839-999999999999" }), { server: null });
  assert.deepEqual(await call(api, "status", { reference: REF, id: "../../account" }), { server: null });
  assert.deepEqual(await call(api, "status", { reference: OTHER.replace("zz", "yy"), id: null }), { server: null });
  i.power_status = "stopped";
  assert.equal((await call(api, "status", { reference: REF, id: i.id })).server.state, "off");
  assert.deepEqual(api.writes(), []);
  // The request for the ID that is not a UUID did not go to Vultr.
  assert.equal(api.requests.some((r) => r.path.includes("account")), false);

  // A rate limit is not a refusal of a server here: the panel asks again later.
  api.fault = vultrError(429, "Too Many Requests");
  await assert.rejects(call(api, "status", { reference: REF, id: i.id }), refused(502, /too many requests/));
  api.fault = vultrError(500, "Internal server error");
  await assert.rejects(call(api, "status", { reference: REF, id: null }), refused(502, /^Vultr did not answer: Internal server error$/));
  api.fault = null;
  await assert.rejects(call(api, "status", { reference: REF, id: null }, { apiKey: "bad" }), refused(422, /refused the API key/));
});

test("remove deletes only an instance with the reference of the panel, and an instance that is not there is not an error", async () => {
  const api = new FakeVultr();
  const i = api.addInstance({ tags: ["cloudfactory", TAG] });
  assert.deepEqual(await call(api, "remove", { reference: REF, id: i.id }), {});
  assert.deepEqual(api.writes(), [`DELETE /instances/${i.id}`]);
  assert.equal(api.instances.size, 0);

  // The instance is not there (any more): success, with no DELETE.
  api.requests = [];
  assert.deepEqual(await call(api, "remove", { reference: REF, id: i.id }), {});
  assert.deepEqual(await call(api, "remove", { reference: REF, id: null }), {});
  assert.deepEqual(await call(api, "remove", { reference: REF, id: "not-a-uuid" }), {});
  assert.deepEqual(api.writes(), []);

  // An instance at the ID with a different reference stays.
  const other = api.addInstance({ tags: ["cloudfactory", `${REFERENCE}:${OTHER}`] });
  const untagged = api.addInstance();
  await assert.rejects(call(api, "remove", { reference: REF, id: other.id }), refused(422, new RegExp(`^The instance ${other.id} at Vultr is not a server that this panel made\\. Delete it in the Vultr Console\\.$`)));
  await assert.rejects(call(api, "remove", { reference: REF, id: untagged.id }), refused(422, /not a server that this panel made/));
  assert.deepEqual(api.writes(), []);

  // With no ID, the plugin deletes each instance with the reference, also with a filter that does nothing.
  const first = api.addInstance({ tags: [TAG] });
  const second = api.addInstance({ tags: ["cloudfactory", TAG] });
  api.looseFilter = true;
  assert.deepEqual(await call(api, "remove", { reference: REF, id: null }), {});
  assert.deepEqual(api.writes(), [`DELETE /instances/${first.id}`, `DELETE /instances/${second.id}`]);
  assert.deepEqual([...api.instances.keys()], [other.id, untagged.id]);
});

test("remove explains an error of Vultr, and a DELETE that meets no instance is not an error", async () => {
  const api = new FakeVultr();
  const i = api.addInstance({ tags: [TAG] });
  api.fault = (method) => (method === "DELETE" ? vultrError(400, "Unable to destroy server: Server is currently locked")() : null);
  await assert.rejects(call(api, "remove", { reference: REF, id: i.id }), refused(422, /^Vultr refused the request: Unable to destroy server: Server is currently locked$/));
  api.fault = (method) => (method === "DELETE" ? vultrError(503, "Rate limit reached")() : null);
  await assert.rejects(call(api, "remove", { reference: REF, id: i.id }), refused(502, /too many requests/));
  assert.equal(api.instances.size, 1);
  // Somebody deleted the instance between the GET and the DELETE.
  api.fault = (method) => (method === "DELETE" ? vultrError(404, "Instance not found.")() : null);
  assert.deepEqual(await call(api, "remove", { reference: REF, id: i.id }), {});
});

/** Starts the plugin server, and gives a function that sends a signed request. */
async function start(api, more = {}) {
  const app = server({ secret: "whsec_test", ...options(api), ...more }).listen(0);
  await new Promise((resolve) => app.once("listening", resolve));
  const url = `http://127.0.0.1:${app.address().port}`;
  const send = (payload, { key = "whsec_test", path = "/servers/vultr", raw } = {}) => {
    const body = raw ?? JSON.stringify(payload);
    const t = Math.floor(Date.now() / 1000);
    const v1 = createHmac("sha256", key).update(`${t}.${body}`).digest("hex");
    return fetch(`${url}${path}`, {
      method: "POST",
      body,
      headers: { "Content-Type": "application/json", "Cloudfactory-Event": "server.provider", "Cloudfactory-Delivery": payload?.id ?? "x", "Cloudfactory-Signature": `t=${t},v1=${v1}` },
    });
  };
  return { app, url, send };
}

let ids = 0;
const request = (operation, srv = null, creds = credentials) => ({
  id: `01req${String(++ids).padStart(21, "0")}`,
  contract: "cf-server-provider/1",
  provider: "vultr",
  operation,
  credentials: creds,
  server: srv,
  createdAt: "2026-12-06T10:42:07+00:00",
});

test("the server refuses a request with no correct signature, a copy, a wrong contract and an unknown path", async () => {
  const api = new FakeVultr();
  const { app, url, send } = await start(api);
  try {
    assert.equal((await fetch(`${url}/health`)).status, 200);
    const verify = request("verify");
    assert.equal((await send(verify, { key: "wrong" })).status, 401);
    const r = await send(verify);
    assert.equal(r.status, 200);
    assert.deepEqual(await r.json(), { account: "Example Ltd" });
    assert.equal((await send(verify)).status, 409);
    assert.equal((await send({ ...request("verify"), contract: "cf-dns-provider/1" })).status, 400);
    assert.equal((await send(null, { raw: "{not json" })).status, 400);
    assert.equal((await send(null, { raw: "null" })).status, 400);
    assert.equal((await send(request("verify"), { path: "/servers/hetzner" })).status, 404);
    const bad = await send(request("verify", null, { apiKey: "bad" }));
    assert.equal(bad.status, 422);
    assert.match((await bad.json()).error, /Vultr refused the API key/);
    const made = await send(request("create", newServer()));
    assert.equal(made.status, 200);
    assert.equal((await made.json()).server.state, "starting");
  } finally {
    app.close();
  }
});

test("the plugin never writes the key or the user data to the log or in an answer", async () => {
  const api = new FakeVultr();
  const { app, send } = await start(api);
  const logged = [];
  const saved = {};
  for (const level of ["log", "info", "warn", "error", "debug"]) {
    saved[level] = console[level];
    console[level] = (...args) => logged.push(args.map(String).join(" "));
  }
  const answers = [];
  const keep = async (r) => answers.push(`${r.status} ${await r.text()}`);
  try {
    await keep(await send(request("verify")));
    await keep(await send(request("catalogue")));
    await keep(await send(request("create", newServer({ sshKeys: [] }))));
    await keep(await send(request("status", { reference: REF, id: null })));
    // Errors of Vultr with the user data, its Base64 text, a part of it and the key in the message.
    api.fault = (method) => (method === "POST" ? vultrError(400, `Invalid user_data ${USER_DATA}`)() : null);
    await keep(await send(request("create", newServer({ name: "web-05", reference: "01second0000000000000000000" }))));
    api.fault = (method) => (method === "POST" ? vultrError(400, `Invalid user_data: ${ENCODED.slice(40, 200)}`)() : null);
    await keep(await send(request("create", newServer({ name: "web-06", reference: "01third00000000000000000000" }))));
    api.fault = vultrError(500, "internal error with good-key");
    await keep(await send(request("create", newServer({ name: "web-07", reference: "01fourth0000000000000000000" }))));
    api.fault = null;
    await keep(await send(request("create", newServer({ userData: USER_DATA.repeat(500) }))));
    await keep(await send(request("verify", null, { apiKey: "bad-key-value" })));
    assert.deepEqual(logged, []);
  } finally {
    app.close();
    Object.assign(console, saved);
  }
  assert.equal(api.requests.filter((r) => r.method === "POST")[0].body.user_data, ENCODED);
  for (const text of answers) {
    assert.equal(text.includes(JOIN), false, text);
    assert.equal(text.includes("good-key"), false, text);
    assert.equal(text.includes(ENCODED.slice(40, 200)), false, text);
    assert.equal(text.includes("RootPassword"), false, text);
    assert.equal(text.includes("secret-console-token"), false, text);
  }

  // An unexpected error writes only its message to the log, with no key and no user data.
  // The POST of "create" gives an error with the request in its message.
  const broken = (url, init) => Promise.resolve({
    status: 202,
    get ok() {
      if (init.method !== "POST") return true;
      throw new Error(`broken ${init.headers.Authorization} ${init.body}`);
    },
    text: async () => "{}",
  });
  const second = await start(api, { fetch: broken });
  console.error = (...args) => logged.push(args.map(String).join(" "));
  try {
    const r = await second.send(request("create", newServer({ name: "web-08", reference: "01fifth00000000000000000000" })));
    assert.equal(r.status, 500);
    assert.deepEqual(await r.json(), { error: "The plugin had an error. Look at its log." });
  } finally {
    second.app.close();
    console.error = saved.error;
  }
  assert.equal(logged.length, 1);
  assert.match(logged[0], /^The plugin had an error: broken Bearer \[hidden\] \{"region":"ewr".*"user_data":"\[hidden\]"/);
  assert.equal(logged[0].includes("good-key"), false);
  assert.equal(logged[0].includes(JOIN), false);
  assert.equal(logged[0].includes(ENCODED.slice(0, 40)), false);
});

test("redact hides the key, the user data, its Base64 text and each join token", () => {
  const req = { credentials: { apiKey: " good-key-123 " }, server: { userData: USER_DATA } };
  assert.equal(redact(`a good-key-123 b ${USER_DATA} c ${JOIN}`, req), "a [hidden] b [hidden] c cfj_[hidden]");
  assert.equal(redact(JSON.stringify({ user_data: USER_DATA }), req), '{"user_data":"[hidden]"}');
  assert.equal(redact(`{"user_data":"${ENCODED}"}`, req), '{"user_data":"[hidden]"}');
  // A part of the Base64 text, for example in a shortened message of Vultr.
  assert.equal(redact(`bad: ${ENCODED.slice(60, 120)}.`, req), "bad: [hidden].");
  // Other Base64 texts stay.
  const plain = Buffer.from("a different text of some length").toString("base64");
  assert.equal(redact(`ok ${plain}`, req), `ok ${plain}`);
  assert.equal(redact("nothing secret", null), "nothing secret");
});

test("an error text has no part of the user data or of the key, also after the cut", async () => {
  const api = new FakeVultr();
  const { app, send } = await start(api);
  // The user data of the panel has about 1 KB. A cut copy of it is also a secret.
  const userData = `${USER_DATA}# ${"x".repeat(300)}\nCF_PANEL='https://panel.example.com'\n`;
  const secret = credentials.apiKey;
  const messages = [`invalid user_data: ${userData}`, ...[0, 150, 170, 190, 230, 270, 290].map((n) => `${"y".repeat(n)} ${secret} refused`)];
  const answers = [];
  try {
    for (const message of messages) {
      api.fault = (method, path) => (method === "POST" && path === "/instances" ? vultrError(400, message)() : null);
      const r = await send(request("create", newServer({ userData })));
      assert.equal(r.status, 422);
      answers.push((await r.json()).error);
    }
  } finally {
    app.close();
  }
  for (const text of answers) {
    assert.ok(text.length <= 300, text);
    for (const part of ["/root/cloudfactory-install.sh", "xxxxxxxx", "CF_PANEL=", "cfj_A"]) assert.equal(text.includes(part), false, text);
    for (let i = 0; i + 6 <= secret.length; i++) assert.equal(text.includes(secret.slice(i, i + 6)), false, text);
  }
});
