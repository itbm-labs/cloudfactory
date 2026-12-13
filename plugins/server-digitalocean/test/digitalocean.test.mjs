// Tests of the DigitalOcean servers plugin, with a fake DigitalOcean API. Run: node --test test/*.test.mjs
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { readFile } from "node:fs/promises";
import { test } from "node:test";
import { DigitalOcean, handle, MAX_USER_DATA, ProviderError, REFERENCE, TAG, toImage, toServer, toServerType } from "../digitalocean.mjs";
import { redact, server } from "../server.mjs";

const MIB = 1024 ** 2;
const GIB = 1024 ** 3;
const JOIN = "cfj_AbCdEfGhIjKlMnOpQrStUvWxYz012345";
const USER_DATA = `#!/bin/sh\nset -eu\nCF_JOIN_TOKEN='${JOIN}' sh /root/cloudfactory-install.sh --join - --panel 'https://panel.example.com' --name 'web-04' --roles 'web'\n`;
const REF = "01jdx7k2d6c5w4m0b7r2n9q3ta";
const TOKEN = "dop_v1_" + "0123456789abcdef".repeat(4);
const READ_TOKEN = "dop_v1_readonly0123456789abcdef0123456789abcdef0123456789abcdef01234";

/** A fake of the parts of the DigitalOcean API that the plugin uses. Each list has 2 entries on each page. */
class FakeDigitalOcean {
  constructor() {
    this.droplets = new Map();
    // The names of the tags of the account.
    this.tags = new Set();
    this.requests = [];
    this.next = 489217301;
    this.delay = 0;
    this.active = 0;
    this.maxActive = 0;
    // A function (method, path, url) that gives an answer instead of the fake, for errors.
    this.fault = null;
    this.regions = [
      { slug: "nyc3", name: "New York 3", available: true, features: ["ipv6", "metadata"], sizes: ["s-1vcpu-2gb", "s-2vcpu-4gb", "g-2vcpu-8gb"] },
      { slug: "fra1", name: "Frankfurt 1", available: true, features: ["ipv6", "metadata"], sizes: ["s-1vcpu-2gb", "s-2vcpu-4gb"] },
      // A region that is new to the plugin: no country.
      { slug: "mel1", name: "Melbourne 1", available: true, features: ["ipv6", "metadata"], sizes: ["s-1vcpu-2gb"] },
      { slug: "sfo1", name: "San Francisco 1", available: false, features: [], sizes: [] },
    ];
    this.sizes = [
      { slug: "s-1vcpu-2gb", memory: 2048, vcpus: 1, disk: 50, transfer: 2, price_monthly: 12, price_hourly: 0.01786000043153763, regions: ["fra1", "mel1", "nyc3", "sfo1"], available: true, description: "Basic" },
      // ams3 is not in the list of the regions.
      { slug: "s-2vcpu-4gb", memory: 4096, vcpus: 2, disk: 80, transfer: 4, price_monthly: 24, price_hourly: 0.03571000136435032, regions: ["ams3", "fra1", "nyc3"], available: true, description: "Basic" },
      // fra1 does not give this size in its own list.
      { slug: "g-2vcpu-8gb", memory: 8192, vcpus: 2, disk: 25, transfer: 4, price_monthly: 63, price_hourly: 0.09375, regions: ["fra1", "nyc3"], available: true, description: "General Purpose" },
      { slug: "s-1vcpu-1gb-old", memory: 1024, vcpus: 1, disk: 25, transfer: 1, price_monthly: 5, price_hourly: 0.00744, regions: ["nyc3"], available: false, description: "Basic" },
      { slug: "gpu-h100x1-80gb", memory: 245760, vcpus: 20, disk: 720, transfer: 15, price_monthly: 2531.52, price_hourly: 3.39, regions: ["nyc3"], available: true, description: "GPU", gpu_info: { count: 1, model: "nvidia_h100" } },
    ];
    this.images = [
      { id: 191457505, kind: "distribution", slug: "debian-13-x64", distribution: "Debian", name: "13 x64", status: "available", type: "base", regions: ["fra1", "nyc3"] },
      { id: 201234567, kind: "distribution", slug: "ubuntu-26-04-x64", distribution: "Ubuntu", name: "26.04 (LTS) x64", status: "available", type: "base", regions: ["fra1", "nyc3"] },
      { id: 101, kind: "distribution", slug: null, distribution: "Ubuntu", name: "A snapshot", status: "available", type: "snapshot", regions: ["nyc3"] },
      { id: 102, kind: "distribution", slug: "fedora-42-x64", distribution: "Fedora", name: "42 x64", status: "retired", type: "base", regions: ["nyc3"] },
      { id: 103, kind: "distribution", slug: "centos-stream-9-x64", distribution: "CentOS", name: "CentOS Stream 9 x64", status: "available", type: "base", regions: ["nyc3"] },
      { id: 104, kind: "application", slug: "docker-20-04", distribution: "Ubuntu", name: "Docker on Ubuntu 20.04", status: "available", type: "base", regions: ["nyc3"] },
    ];
    this.sshKeys = [
      { id: 4711001, name: "Admin laptop", fingerprint: "b7:2f:4e:91:0c:5a:66:d3:18:a2:7b:e0:39:c4:f1:85", public_key: "ssh-ed25519 AAAA admin" },
      { id: 4711002, name: "Operations", fingerprint: "3c:a8:17:5d:e2:90:4b:6f:c1:08:d7:52:9e:af:21:74", public_key: "ssh-ed25519 AAAA ops" },
      { id: 4711003, name: "Backup", fingerprint: "00:11:22:33:44:55:66:77:88:99:aa:bb:cc:dd:ee:ff", public_key: "ssh-ed25519 AAAA backup" },
    ];
    this.fetch = this.fetch.bind(this);
  }

  addDroplet(fields = {}) {
    const id = this.next++;
    const d = {
      id,
      name: `droplet-${id}`,
      status: "active",
      memory: 2048,
      vcpus: 1,
      disk: 50,
      locked: false,
      networks: {
        v4: [{ ip_address: "10.110.0.2", netmask: "255.255.240.0", gateway: "", type: "private" }, { ip_address: "203.0.113.44", netmask: "255.255.240.0", gateway: "203.0.113.1", type: "public" }],
        v6: [{ ip_address: "2001:db8:44::1a:2001", netmask: 64, gateway: "2001:db8:44::1", type: "public" }],
      },
      region: { slug: "nyc3" },
      size_slug: "s-1vcpu-2gb",
      tags: [],
      ...fields,
    };
    this.droplets.set(id, d);
    return d;
  }

  page(u, field, list) {
    const page = Number(u.searchParams.get("page") ?? 1);
    const last = page * 2 >= list.length;
    const links = last ? {} : { pages: { next: `https://api.test/v2${u.pathname.replace(/^\/v2/, "")}?page=${page + 1}&per_page=2`, last: "https://api.test/v2/x?page=9" } };
    return { [field]: list.slice((page - 1) * 2, page * 2), links, meta: { total: list.length } };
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
    const fail = (status, id, message) => new Response(JSON.stringify({ id, message }), { status });
    const auth = init.headers.Authorization;
    if (auth !== `Bearer ${TOKEN}` && auth !== `Bearer ${READ_TOKEN}`) return fail(401, "unauthorized", "Unable to authenticate you.");
    if (auth === `Bearer ${READ_TOKEN}` && method !== "GET") return fail(403, "forbidden", "You do not have access for the attempted action.");
    const faulty = this.fault?.(method, path, u);
    if (faulty) return faulty;
    let m;
    if (path === "/regions") return ok(this.page(u, "regions", this.regions));
    if (path === "/sizes") return ok(this.page(u, "sizes", this.sizes));
    if (path === "/images") return ok(this.page(u, "images", this.images.filter((i) => i.kind === u.searchParams.get("type"))));
    if (path === "/account/keys") return ok(this.page(u, "ssh_keys", this.sshKeys));
    if (path === "/droplets" && method === "GET") {
      const tag = u.searchParams.get("tag_name");
      const list = [...this.droplets.values()].filter((d) => !tag || d.tags.includes(tag));
      return ok(this.page(u, "droplets", list));
    }
    if (path === "/tags" && method === "POST") {
      this.tags.add(body.name);
      return ok({ tag: { name: body.name, resources: { count: 0, droplets: { count: 0 } } } }, 201);
    }
    if (path === "/droplets" && method === "POST") {
      // DigitalOcean permits two Droplets with the same name.
      const d = this.addDroplet({ name: body.name, status: "new", networks: { v4: [], v6: [] }, region: { slug: body.region }, size_slug: body.size, tags: body.tags ?? [] });
      return ok({ droplet: d, links: { actions: [{ id: 7515, rel: "create", href: "https://api.test/v2/actions/7515" }] } }, 202);
    }
    if ((m = /^\/droplets\/(\d+)$/.exec(path))) {
      const d = this.droplets.get(Number(m[1]));
      if (!d) return fail(404, "not_found", "The resource you requested could not be found.");
      if (method === "DELETE") {
        this.droplets.delete(d.id);
        return new Response(null, { status: 204 });
      }
      return ok({ droplet: d });
    }
    return fail(404, "not_found", `No route ${method} ${path}`);
  }

  /** The requests that change something at DigitalOcean. */
  writes() {
    return this.requests.filter((r) => r.method !== "GET").map((r) => `${r.method} ${r.path}`);
  }
}

const credentials = { apiToken: TOKEN };
const options = (api, more = {}) => ({ base: "https://api.test/v2", fetch: api.fetch, ...more });
const call = (api, operation, srv = null, creds = credentials) => handle({ operation, credentials: creds, server: srv }, options(api));
const newServer = (more = {}) => ({ reference: REF, name: "web-04", location: "nyc3", serverType: "s-1vcpu-2gb", image: "debian-13-x64", sshKeys: ["4711001"], userData: USER_DATA, ...more });
const refused = (status, pattern) => (e) => e instanceof ProviderError && e.status === status && pattern.test(e.message);
const doError = (status, id, message) => () => new Response(JSON.stringify({ id, message }), { status });
const tagged = (reference = REF) => [TAG, `${REFERENCE}${reference}`];
const lookup = (reference = REF) => `GET /droplets?tag_name=${encodeURIComponent(`${REFERENCE}${reference}`)}&page=1&per_page=200`;
/** The requests that "create" sends to make a new Droplet, after the lookup. */
const making = ["POST /tags", "POST /tags", "POST /droplets"];
/** The body of the request that makes the Droplet. */
const madeBody = (api) => api.requests.find((r) => r.method === "POST" && r.path === "/droplets").body;

test("verify checks the token, and a read-only token passes", async () => {
  const api = new FakeDigitalOcean();
  assert.deepEqual(await call(api, "verify"), { account: null });
  assert.deepEqual(api.requests.map((r) => r.path), ["/droplets?tag_name=cloudfactory&per_page=1"]);
  assert.deepEqual(await call(api, "verify", null, { apiToken: READ_TOKEN }), { account: null });
  await assert.rejects(call(api, "verify", null, { apiToken: "bad" }), refused(422, /^DigitalOcean refused the API token\. The token is not correct, or it is expired\./));
  await assert.rejects(call(api, "verify", null, {}), refused(422, /Enter the API token/));
  await assert.rejects(call(api, "explode", null), refused(400, /operation "explode" is not known/));
  // A token with custom scopes and no tag:read.
  api.fault = doError(403, "forbidden", "You are not authorized to perform this operation");
  await assert.rejects(call(api, "verify"), refused(422, /^The API token cannot do this\. Give the token full access, or the custom scopes droplet:create, .* and tag:read\. DigitalOcean: You are not authorized to perform this operation$/));
});

test("catalogue gives the regions, the sizes, the images and the SSH keys in the form of the contract", async () => {
  const api = new FakeDigitalOcean();
  const out = await call(api, "catalogue");
  assert.equal(out.currency, "USD");
  // No region that is not available. The country comes from the slug.
  assert.deepEqual(out.locations, [
    { id: "nyc3", name: "New York 3", country: "US" },
    { id: "fra1", name: "Frankfurt 1", country: "DE" },
    { id: "mel1", name: "Melbourne 1", country: null },
  ]);
  // No size that is not available, and no GPU size. The prices are for all regions.
  assert.deepEqual(out.serverTypes, [
    {
      id: "s-1vcpu-2gb", name: "s-1vcpu-2gb (Basic)", cpus: 1, memoryBytes: 2048 * MIB, diskBytes: 50 * GIB, architecture: "x86-64",
      locations: ["fra1", "mel1", "nyc3"],
      prices: [{ location: null, monthly: 12, hourly: 0.01786 }],
    },
    {
      id: "s-2vcpu-4gb", name: "s-2vcpu-4gb (Basic)", cpus: 2, memoryBytes: 4 * GIB, diskBytes: 80 * GIB, architecture: "x86-64",
      locations: ["fra1", "nyc3"],
      prices: [{ location: null, monthly: 24, hourly: 0.03571 }],
    },
    {
      id: "g-2vcpu-8gb", name: "g-2vcpu-8gb (General Purpose)", cpus: 2, memoryBytes: 8 * GIB, diskBytes: 25 * GIB, architecture: "x86-64",
      locations: ["nyc3"],
      prices: [{ location: null, monthly: 63, hourly: 0.09375 }],
    },
  ]);
  // Only available distribution images with a slug. The panel ignores CentOS.
  assert.deepEqual(out.images, [
    { id: "debian-13-x64", name: "Debian 13 x64", os: "debian", version: "13", architectures: ["x86-64"] },
    { id: "ubuntu-26-04-x64", name: "Ubuntu 26.04 (LTS) x64", os: "ubuntu", version: "26.04", architectures: ["x86-64"] },
    { id: "centos-stream-9-x64", name: "CentOS Stream 9 x64", os: "centos", version: "9", architectures: ["x86-64"] },
  ]);
  // The SSH keys come from two pages. The public keys are not in the catalogue.
  assert.deepEqual(out.sshKeys, [
    { id: "4711001", name: "Admin laptop", fingerprint: "b7:2f:4e:91:0c:5a:66:d3:18:a2:7b:e0:39:c4:f1:85" },
    { id: "4711002", name: "Operations", fingerprint: "3c:a8:17:5d:e2:90:4b:6f:c1:08:d7:52:9e:af:21:74" },
    { id: "4711003", name: "Backup", fingerprint: "00:11:22:33:44:55:66:77:88:99:aa:bb:cc:dd:ee:ff" },
  ]);
  const paths = api.requests.map((r) => r.path);
  assert.ok(paths.includes("/images?type=distribution&page=1&per_page=200"));
  assert.ok(paths.includes("/sizes?page=3&per_page=200"));
  assert.ok(paths.includes("/account/keys?page=2&per_page=200"));
  assert.equal(paths.filter((p) => p.startsWith("/account/keys")).length, 2);
  assert.deepEqual(api.writes(), []);
});

test("catalogue asks DigitalOcean for the four lists at the same time", async () => {
  const api = new FakeDigitalOcean();
  api.delay = 20;
  await call(api, "catalogue");
  assert.equal(api.maxActive, 4);
});

test("toServerType, toImage and toServer map the forms of DigitalOcean", () => {
  const regions = new Map([["nyc3", { slug: "nyc3" }]]);
  // A region with no list of sizes accepts each size that names it.
  assert.deepEqual(toServerType({ slug: "c-2", memory: 4096, vcpus: 2, disk: 25, price_monthly: "42.00", price_hourly: null, regions: ["nyc3"], available: true }, regions), {
    id: "c-2", name: "c-2", cpus: 2, memoryBytes: 4 * GIB, diskBytes: 25 * GIB, architecture: "x86-64", locations: ["nyc3"], prices: [{ location: null, monthly: 42, hourly: null }],
  });
  assert.deepEqual(toServerType({ slug: "c-2", memory: 4096, vcpus: 2, disk: 25, regions: [], available: true }, regions).prices, []);
  assert.equal(toServerType(null, regions), null);
  assert.equal(toServerType({ slug: "c-2", available: "true" }, regions), null);

  assert.deepEqual(toImage({ slug: "ubuntu-26-04-x64", distribution: "Ubuntu", name: "", status: "available" }), { id: "ubuntu-26-04-x64", name: "ubuntu-26-04-x64", os: "ubuntu", version: "26.04", architectures: ["x86-64"] });
  assert.equal(toImage({ slug: "debian-13-x32", distribution: "Debian", name: "13 x32", status: "available" }), null);
  assert.equal(toImage({ slug: "debian-13-x64", distribution: "Debian", name: "13 x64", status: "NEW" }), null);
  assert.equal(toImage({ slug: "rancheros", distribution: "RancherOS", name: "v1.5", status: "available" }), null);
  assert.equal(toImage(null), null);

  const states = ["new", "active", "off", "archive", "locked", undefined];
  assert.deepEqual(states.map((status) => toServer({ id: 1, status }).state), ["starting", "running", "off", "removing", "unknown", "unknown"]);
  // Only the public addresses, each one time. A Droplet in creation has no address yet.
  assert.deepEqual(toServer({ id: 7, status: "active", networks: { v4: [{ ip_address: "10.0.0.7", type: "private" }, { ip_address: "198.51.100.7", type: "public" }, { ip_address: "198.51.100.7", type: "public" }], v6: [{ ip_address: "2001:db8::7", type: "public" }] } }), {
    id: "7", state: "running", addresses: ["198.51.100.7", "2001:db8::7"], consoleUrl: "https://cloud.digitalocean.com/droplets/7",
  });
  assert.deepEqual(toServer({ id: 8, status: "new", networks: { v4: [], v6: [] } }).addresses, []);
  assert.deepEqual(toServer({ id: 9, status: "new" }).addresses, []);
  assert.equal(toServer({ id: "../evil" }).consoleUrl, "https://cloud.digitalocean.com/droplets");
});

test("create makes the Droplet with the user data and the tag of the reference", async () => {
  const api = new FakeDigitalOcean();
  const out = await call(api, "create", newServer());
  assert.deepEqual(out, {
    server: { id: "489217301", state: "starting", addresses: [], consoleUrl: "https://cloud.digitalocean.com/droplets/489217301" },
  });
  assert.deepEqual(api.requests.map((r) => `${r.method} ${r.path}`), [lookup(), ...making]);
  assert.deepEqual(api.requests.slice(1, 3).map((r) => r.body), [{ name: "cloudfactory" }, { name: `cloudfactory-reference:${REF}` }]);
  assert.deepEqual(madeBody(api), {
    name: "web-04",
    region: "nyc3",
    size: "s-1vcpu-2gb",
    image: "debian-13-x64",
    ssh_keys: [4711001],
    user_data: USER_DATA,
    ipv6: true,
    monitoring: false,
    tags: ["cloudfactory", `cloudfactory-reference:${REF}`],
  });

  // With no SSH key, the list is empty. The Droplet gets its addresses later: "status" gives them.
  const other = new FakeDigitalOcean();
  const bare = await call(other, "create", newServer({ sshKeys: [] }));
  assert.deepEqual(madeBody(other).ssh_keys, []);
  other.droplets.get(Number(bare.server.id)).networks = new FakeDigitalOcean().addDroplet().networks;
  other.droplets.get(Number(bare.server.id)).status = "active";
  assert.deepEqual((await call(other, "status", { reference: REF, id: bare.server.id })).server.addresses, ["203.0.113.44", "2001:db8:44::1a:2001"]);
});

test("create gives the Droplet that has the reference already, with no second POST", async () => {
  const api = new FakeDigitalOcean();
  api.addDroplet({ name: "web-04", status: "new", tags: tagged() });
  const out = await call(api, "create", newServer());
  assert.equal(out.server.id, "489217301");
  assert.equal(out.server.state, "starting");
  assert.deepEqual(api.writes(), []);

  // A Droplet with the same name and a different reference is a different Droplet. DigitalOcean permits the same name.
  const named = new FakeDigitalOcean();
  named.addDroplet({ name: "web-04", tags: tagged("01otherreference00000000000") });
  assert.equal((await call(named, "create", newServer())).server.id, "489217302");
  assert.deepEqual(named.writes(), making);

  // A 404 for the tag of the reference (the tag does not exist yet) is the same as no Droplet.
  const fresh = new FakeDigitalOcean();
  fresh.fault = (method, path, u) => (method === "GET" && u.searchParams.get("tag_name") ? doError(404, "not_found", "The resource you requested could not be found.")() : null);
  assert.equal((await call(fresh, "create", newServer())).server.state, "starting");
  assert.deepEqual(fresh.writes(), making);
});

test("create gives 422 when DigitalOcean made no Droplet, and 502 when the plugin does not know", async () => {
  const cases = [
    // [the answer of DigitalOcean to the POST, the status to the panel, the message]
    [doError(403, "forbidden", "You do not have access for the attempted action."), 422, /^The API token cannot do this\. Give the token full access, or the custom scopes droplet:create, droplet:read, droplet:delete, regions:read, sizes:read, image:read, ssh_key:read, tag:create and tag:read\. DigitalOcean: You do not have access for the attempted action\.$/],
    [doError(403, "forbidden", "You have reached your droplet limit."), 422, /^The DigitalOcean account has no room for a new Droplet\. Ask DigitalOcean for a higher Droplet limit, or delete a Droplet\.$/],
    [doError(422, "unprocessable_entity", "creating this/these droplet(s) will exceed your droplet limit"), 422, /^The DigitalOcean account has no room for a new Droplet\./],
    [doError(422, "unprocessable_entity", "Size is not available in this region."), 422, /^DigitalOcean cannot make a Droplet of the size s-1vcpu-2gb in nyc3 now\. Select a different region or size\. DigitalOcean: Size is not available in this region\.$/],
    [doError(422, "unprocessable_entity", "You specified an invalid region for Droplet creation."), 422, /the size s-1vcpu-2gb in nyc3 now/],
    [doError(422, "unprocessable_entity", "You specified an invalid image for Droplet creation."), 422, /^DigitalOcean cannot make a Droplet with the image debian-13-x64 in nyc3\. Select a different image or region\. DigitalOcean: You specified an invalid image for Droplet creation\.$/],
    [doError(422, "unprocessable_entity", "Private networking is not supported for this configuration, please try a different region or distribution."), 422, /^DigitalOcean refused the request: Private networking is not supported for this configuration, please try a different region or distribution\. \(unprocessable_entity\)$/],
    [doError(429, "too_many_requests", "API Rate limit exceeded."), 422, /^DigitalOcean refused too many requests\. Try again in a minute\.$/],
    [doError(400, "bad_request", "error parsing request body"), 422, /^DigitalOcean refused the request: error parsing request body \(bad_request\)$/],
    // With no message, the plugin gives the HTTP status.
    [() => new Response("{}", { status: 404 }), 422, /^DigitalOcean refused the request: HTTP status 404$/],
    [() => new Response("{}", { status: 503 }), 502, /^DigitalOcean did not answer: HTTP status 503$/],
    [doError(500, "server_error", "Unexpected server-side error"), 502, /^DigitalOcean did not answer: Unexpected server-side error \(server_error\)$/],
    [() => new Response("<html>Bad gateway</html>", { status: 502 }), 502, /^DigitalOcean did not answer correctly \(HTTP status 502\)\.$/],
    [() => new Response("not json", { status: 202 }), 502, /^DigitalOcean did not answer correctly \(HTTP status 202\)\.$/],
    [() => new Response(JSON.stringify({ links: {} }), { status: 202 }), 502, /^DigitalOcean gave no Droplet in its answer\.$/],
  ];
  for (const [answer, status, message] of cases) {
    const api = new FakeDigitalOcean();
    api.fault = (method, path) => (method === "POST" && path === "/droplets" ? answer() : null);
    await assert.rejects(call(api, "create", newServer()), refused(status, message), String(message));
  }

  // A read-only token passes verify, and fails at the first create, before the POST of the Droplet.
  const readOnly = new FakeDigitalOcean();
  await assert.rejects(call(readOnly, "create", newServer(), { apiToken: READ_TOKEN }), refused(422, /^The API token cannot do this\./));
  assert.deepEqual(readOnly.writes(), ["POST /tags", "POST /tags"]);
  // A refused token, also at the lookup before the POST, means no Droplet.
  await assert.rejects(call(readOnly, "create", newServer(), { apiToken: "bad" }), refused(422, /refused the API token/));
  assert.equal(readOnly.droplets.size, 0);
});

test("create gives 502 when DigitalOcean does not answer in time", async () => {
  // The timer of AbortSignal.timeout does not keep Node.js running. The test keeps it running until the abort.
  const slow = (url, init) => new Promise((resolve, reject) => {
    const alive = setTimeout(() => reject(new Error("no abort")), 5000);
    init.signal.addEventListener("abort", () => {
      clearTimeout(alive);
      reject(init.signal.reason);
    });
  });
  await assert.rejects(handle({ operation: "create", credentials, server: newServer() }, { base: "https://api.test/v2", fetch: slow, timeout: 20 }), refused(502, /^DigitalOcean did not answer: /));
  const down = () => Promise.reject(new TypeError("fetch failed"));
  await assert.rejects(handle({ operation: "create", credentials, server: newServer() }, { base: "https://api.test/v2", fetch: down }), refused(502, /^DigitalOcean did not answer: fetch failed$/));
});

test("create makes the tags before the Droplet, so that a token with no scope tag:create makes no Droplet", async () => {
  const onTags = (answer) => (method, path) => (method === "POST" && path === "/tags" ? answer() : null);
  // A token with custom scopes and no tag:create.
  const api = new FakeDigitalOcean();
  api.fault = onTags(doError(403, "forbidden", "You are not authorized to perform this operation"));
  await assert.rejects(call(api, "create", newServer()), refused(422, /^The API token cannot do this\. Give the token full access, or the custom scopes droplet:create, .* tag:create and tag:read\. DigitalOcean: You are not authorized to perform this operation$/));
  assert.deepEqual(api.writes(), ["POST /tags", "POST /tags"]);
  assert.equal(api.droplets.size, 0);

  // A tag that exists already is not an error.
  for (const answer of [doError(409, "conflict", "tag already exists"), doError(422, "unprocessable_entity", "A tag with this name exists")]) {
    const existing = new FakeDigitalOcean();
    existing.fault = onTags(answer);
    assert.equal((await call(existing, "create", newServer())).server.state, "starting");
    assert.deepEqual(existing.writes(), making);
  }

  // A different error at the tags: no POST of the Droplet. 422 when DigitalOcean refused, 502 when it did not answer.
  const cases = [
    [doError(422, "unprocessable_entity", "tag name is too long"), 422, /^DigitalOcean refused the request: tag name is too long \(unprocessable_entity\)$/],
    [doError(429, "too_many_requests", "API Rate limit exceeded."), 422, /^DigitalOcean refused too many requests\./],
    [doError(500, "server_error", "Unexpected server-side error"), 502, /^DigitalOcean did not answer: Unexpected server-side error \(server_error\)$/],
  ];
  for (const [answer, status, message] of cases) {
    const failed = new FakeDigitalOcean();
    failed.fault = onTags(answer);
    await assert.rejects(call(failed, "create", newServer()), refused(status, message), String(message));
    assert.deepEqual(failed.writes(), ["POST /tags", "POST /tags"]);
  }
});

test("create gives 502 when DigitalOcean gives the new Droplet with no tag of the reference", async () => {
  // "tags" are the tags of the Droplet in the answer to the POST, or no list when it is undefined.
  const answer = (api, tags) => (method, path) => {
    if (method !== "POST" || path !== "/droplets") return null;
    const droplet = { ...api.addDroplet({ name: "web-04", status: "new", networks: { v4: [], v6: [] } }), tags };
    return new Response(JSON.stringify({ droplet }), { status: 202 });
  };
  for (const tags of [[], [TAG], ["cloudfactory-reference:01otherreference00000000000"]]) {
    const api = new FakeDigitalOcean();
    api.fault = answer(api, tags);
    await assert.rejects(
      call(api, "create", newServer()),
      refused(502, /^DigitalOcean made the Droplet 489217301, but did not give it the tag of the reference\. If the panel does not find the Droplet, delete it in the control panel of DigitalOcean\.$/),
      JSON.stringify(tags),
    );
  }
  // An answer with no list of tags tells nothing about the tags. "status" checks them later.
  const api = new FakeDigitalOcean();
  api.fault = answer(api, undefined);
  assert.equal((await call(api, "create", newServer())).server.id, "489217301");
});

test("create sends the two tags at the same time, so that its three steps fit in the 30 seconds of the panel", async () => {
  const api = new FakeDigitalOcean();
  api.delay = 20;
  await call(api, "create", newServer());
  assert.equal(api.maxActive, 2);
  assert.ok(3 * new DigitalOcean({ token: TOKEN }).timeout < 30000);
});

test("create refuses values that are not valid before it calls DigitalOcean", async () => {
  const api = new FakeDigitalOcean();
  // 64 KiB is the limit in bytes, not in characters.
  await assert.rejects(call(api, "create", newServer({ userData: "é".repeat(MAX_USER_DATA / 2 + 1) })), refused(422, /^The user data is larger than 64 KiB\. DigitalOcean does not accept more\.$/));
  await assert.rejects(call(api, "create", newServer({ sshKeys: ["admin key"] })), refused(422, /^DigitalOcean has no SSH key "admin key"\.$/));
  await assert.rejects(call(api, "create", newServer({ sshKeys: "4711001" })), refused(422, /SSH keys are not a list/));
  await assert.rejects(call(api, "create", newServer({ serverType: 22 })), refused(422, /no serverType/));
  await assert.rejects(call(api, "create", newServer({ userData: null })), refused(422, /no user data/));
  // A reference with ":" or "," is not a valid reference.
  await assert.rejects(call(api, "create", newServer({ reference: "x:cloudfactory" })), refused(422, /no valid reference/));
  await assert.rejects(call(api, "create", newServer({ reference: "x,y" })), refused(422, /no valid reference/));
  await assert.rejects(call(api, "status", { reference: "", id: null }), refused(422, /no valid reference/));
  assert.deepEqual(api.requests, []);

  // User data of exactly 64 KiB goes to DigitalOcean.
  await call(api, "create", newServer({ userData: "x".repeat(MAX_USER_DATA) }));
  assert.equal(madeBody(api).user_data.length, MAX_USER_DATA);
});

test("status finds the Droplet by its ID or by the reference, and a Droplet with a different reference is not found", async () => {
  const api = new FakeDigitalOcean();
  const d = api.addDroplet({ status: "active", tags: ["web", ...tagged()] });
  const other = api.addDroplet({ tags: tagged("01otherreference00000000000") });
  const want = { server: { id: String(d.id), state: "running", addresses: ["203.0.113.44", "2001:db8:44::1a:2001"], consoleUrl: `https://cloud.digitalocean.com/droplets/${d.id}` } };
  assert.deepEqual(await call(api, "status", { reference: REF, id: String(d.id) }), want);
  assert.deepEqual(await call(api, "status", { reference: REF, id: null }), want);
  assert.deepEqual(await call(api, "status", { reference: REF, id: String(other.id) }), { server: null });
  assert.deepEqual(await call(api, "status", { reference: REF, id: "999" }), { server: null });
  assert.deepEqual(await call(api, "status", { reference: REF, id: "not-a-number" }), { server: null });
  assert.deepEqual(await call(api, "status", { reference: "01missing000000000000000000", id: null }), { server: null });
  d.status = "off";
  assert.equal((await call(api, "status", { reference: REF, id: String(d.id) })).server.state, "off");
  d.status = "archive";
  assert.equal((await call(api, "status", { reference: REF, id: String(d.id) })).server.state, "removing");
  assert.deepEqual(api.writes(), []);

  // A rate limit is not a refusal of a server here: the panel asks again later.
  api.fault = doError(429, "too_many_requests", "API Rate limit exceeded.");
  await assert.rejects(call(api, "status", { reference: REF, id: String(d.id) }), refused(502, /too many requests/));
  api.fault = doError(401, "unauthorized", "Unable to authenticate you.");
  await assert.rejects(call(api, "status", { reference: REF, id: null }), refused(422, /refused the API token/));
});

test("remove deletes only a Droplet with the reference of the panel, and a Droplet that is not there is not an error", async () => {
  const api = new FakeDigitalOcean();
  const d = api.addDroplet({ tags: tagged() });
  assert.deepEqual(await call(api, "remove", { reference: REF, id: String(d.id) }), {});
  assert.deepEqual(api.writes(), [`DELETE /droplets/${d.id}`]);
  assert.equal(api.droplets.size, 0);

  // The Droplet is not there (any more): success, with no DELETE.
  api.requests = [];
  assert.deepEqual(await call(api, "remove", { reference: REF, id: String(d.id) }), {});
  assert.deepEqual(await call(api, "remove", { reference: REF, id: null }), {});
  assert.deepEqual(api.writes(), []);

  // A Droplet at the ID with a different reference, or with no tag, stays.
  const other = api.addDroplet({ tags: tagged("01otherreference00000000000") });
  const untagged = api.addDroplet();
  await assert.rejects(call(api, "remove", { reference: REF, id: String(other.id) }), refused(422, new RegExp(`^The Droplet ${other.id} at DigitalOcean is not a Droplet that this panel made\\. Delete it in the control panel of DigitalOcean\\.$`)));
  await assert.rejects(call(api, "remove", { reference: REF, id: String(untagged.id) }), refused(422, /not a Droplet that this panel made/));
  assert.deepEqual(api.writes(), []);

  // With no ID, the plugin deletes each Droplet with the reference.
  const first = api.addDroplet({ tags: tagged() });
  const second = api.addDroplet({ tags: tagged() });
  assert.deepEqual(await call(api, "remove", { reference: REF, id: null }), {});
  assert.deepEqual(api.writes(), [`DELETE /droplets/${first.id}`, `DELETE /droplets/${second.id}`]);
  assert.deepEqual([...api.droplets.keys()], [other.id, untagged.id]);

  // DigitalOcean deleted the Droplet between the GET and the DELETE: success.
  const gone = api.addDroplet({ tags: tagged() });
  api.fault = (method) => (method === "DELETE" ? doError(404, "not_found", "The resource you requested could not be found.")() : null);
  assert.deepEqual(await call(api, "remove", { reference: REF, id: String(gone.id) }), {});
});

test("the plugin checks the tag again when DigitalOcean gives a Droplet with a different tag", async () => {
  const api = new FakeDigitalOcean();
  const other = api.addDroplet({ name: "web-04", tags: tagged("01otherreference00000000000") });
  api.addDroplet({ id: "x/../1", tags: tagged() });
  // The filter of DigitalOcean does not work: the list has all the Droplets.
  api.fault = (method, path, u) => (method === "GET" && path === "/droplets" && u.searchParams.get("tag_name")
    ? new Response(JSON.stringify({ droplets: [...api.droplets.values()], links: {}, meta: { total: api.droplets.size } }))
    : null);
  assert.deepEqual(await call(api, "status", { reference: REF, id: null }), { server: null });
  assert.deepEqual(await call(api, "remove", { reference: REF, id: null }), {});
  assert.deepEqual(api.writes(), []);
  const made = await call(api, "create", newServer());
  assert.notEqual(made.server.id, String(other.id));
  assert.deepEqual(api.writes(), making);
});

test("remove explains the errors of DigitalOcean", async () => {
  const api = new FakeDigitalOcean();
  const d = api.addDroplet({ tags: tagged() });
  const onDelete = (answer) => (method) => (method === "DELETE" ? answer() : null);
  api.fault = onDelete(doError(429, "too_many_requests", "API Rate limit exceeded."));
  await assert.rejects(call(api, "remove", { reference: REF, id: String(d.id) }), refused(502, /^DigitalOcean refused too many requests\. Try again in a minute\.$/));
  api.fault = onDelete(doError(500, "server_error", "Unexpected server-side error"));
  await assert.rejects(call(api, "remove", { reference: REF, id: String(d.id) }), refused(502, /^DigitalOcean did not answer: Unexpected server-side error \(server_error\)$/));
  await assert.rejects(call(api, "remove", { reference: REF, id: String(d.id) }, { apiToken: READ_TOKEN }), refused(422, /^The API token cannot do this\./));
  assert.equal(api.droplets.size, 1);
});

/** Starts the plugin server, and gives a function that sends a signed request. */
async function start(api, more = {}) {
  const app = server({ secret: "whsec_test", ...options(api), ...more }).listen(0);
  await new Promise((resolve) => app.once("listening", resolve));
  const url = `http://127.0.0.1:${app.address().port}`;
  const send = (payload, { key = "whsec_test", path = "/servers/digitalocean", raw } = {}) => {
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
  provider: "digitalocean",
  operation,
  credentials: creds,
  server: srv,
  createdAt: "2026-12-06T10:42:07+00:00",
});

test("the server refuses a request with no correct signature, a copy, a wrong contract and an unknown path", async () => {
  const api = new FakeDigitalOcean();
  const { app, url, send } = await start(api);
  try {
    assert.equal((await fetch(`${url}/health`)).status, 200);
    const verify = request("verify");
    assert.equal((await send(verify, { key: "wrong" })).status, 401);
    const r = await send(verify);
    assert.equal(r.status, 200);
    assert.deepEqual(await r.json(), { account: null });
    assert.equal((await send(verify)).status, 409);
    assert.equal((await send({ ...request("verify"), contract: "cf-dns-provider/1" })).status, 400);
    assert.equal((await send(null, { raw: "{not json" })).status, 400);
    assert.equal((await send(null, { raw: "null" })).status, 400);
    assert.equal((await send(request("verify"), { path: "/servers/hetzner" })).status, 404);
    const bad = await send(request("verify", null, { apiToken: "bad" }));
    assert.equal(bad.status, 422);
    assert.match((await bad.json()).error, /DigitalOcean refused the API token/);
    const made = await send(request("create", newServer()));
    assert.equal(made.status, 200);
    assert.equal((await made.json()).server.state, "starting");
  } finally {
    app.close();
  }
});

test("the plugin never writes the token or the user data to the log or in an answer", async () => {
  const api = new FakeDigitalOcean();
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
    // Errors of DigitalOcean, a refused token, and a request that is not valid.
    api.fault = (method, path) => (method === "POST" && path === "/droplets" ? new Response(JSON.stringify({ id: "unprocessable_entity", message: `invalid user_data ${USER_DATA}` }), { status: 422 }) : null);
    await keep(await send(request("create", newServer({ name: "web-05", reference: "01second00000000000000000000" }))));
    api.fault = doError(500, "server_error", `internal error with ${TOKEN}`);
    await keep(await send(request("create", newServer({ name: "web-06", reference: "01third000000000000000000000" }))));
    api.fault = doError(403, "forbidden", "token dop_v1_ffffffffffffffffffffffffffffffff has no scope");
    await keep(await send(request("create", newServer({ name: "web-07", reference: "01fifth000000000000000000000" }))));
    api.fault = null;
    await keep(await send(request("create", newServer({ userData: USER_DATA.repeat(600) }))));
    await keep(await send(request("verify", null, { apiToken: "bad-token-value" })));
    assert.deepEqual(logged, []);
  } finally {
    app.close();
    Object.assign(console, saved);
  }
  assert.equal(madeBody(api).user_data, USER_DATA);
  for (const text of answers) {
    assert.equal(text.includes(JOIN), false, text);
    assert.equal(text.includes(TOKEN), false, text);
    assert.equal(text.includes("dop_v1_ffff"), false, text);
  }

  // An unexpected error writes only its message to the log, with no token and no user data.
  // The POST of "create" gives an error with the request in its message.
  const broken = (url, init) => Promise.resolve({
    status: 200,
    get ok() {
      if (init.method !== "POST" || !url.endsWith("/droplets")) return true;
      throw new Error(`broken ${init.headers.Authorization} ${init.body}`);
    },
    text: async () => "{}",
  });
  const second = await start(api, { fetch: broken });
  console.error = (...args) => logged.push(args.map(String).join(" "));
  try {
    const r = await second.send(request("create", newServer({ name: "web-08", reference: "01fourth00000000000000000000" })));
    assert.equal(r.status, 500);
    assert.deepEqual(await r.json(), { error: "The plugin had an error. Look at its log." });
  } finally {
    second.app.close();
    console.error = saved.error;
  }
  assert.equal(logged.length, 1);
  assert.match(logged[0], /^The plugin had an error: broken Bearer \[hidden\] \{"name":"web-08".*"user_data":"\[hidden\]"/);
  assert.equal(logged[0].includes(TOKEN), false);
  assert.equal(logged[0].includes(JOIN), false);
  assert.equal(logged[0].includes("cloudfactory-install.sh"), false);
});

test("redact hides the token, the user data, each join token and each DigitalOcean token", () => {
  const req = { credentials: { apiToken: " good-token-123 " }, server: { userData: USER_DATA } };
  assert.equal(redact(`a good-token-123 b ${USER_DATA} c ${JOIN}`, req), "a [hidden] b [hidden] c cfj_[hidden]");
  assert.equal(redact(JSON.stringify({ user_data: USER_DATA }), req), '{"user_data":"[hidden]"}');
  assert.equal(redact("x dop_v1_abc123 doo_v1_def456 dor_v1_0a0a y", null), "x dop_v1_[hidden] doo_v1_[hidden] dor_v1_[hidden] y");
  assert.equal(redact("nothing secret", null), "nothing secret");
});

test("the README gives a separate team as the instruction, lists what is not confirmed, and gives the timeout of the code", async () => {
  const text = (await readFile(new URL("../README.md", import.meta.url), "utf8")).replace(/\s+/g, " ");
  const section = (title) => text.split(`## ${title} `)[1].split(" ## ")[0];
  const security = section("Security");
  assert.match(security, /Use a team only for the servers of the panel\. -/);
  assert.match(security, /the token can still create and delete each Droplet of its team/);
  assert.doesNotMatch(security, /or give the token only the custom scopes/);
  const unconfirmed = section("Tests").split("not confirmed:")[1];
  assert.match(unconfirmed, /- The country of each region\. DigitalOcean gives no country\. The plugin uses the letters at the start of the slug\./);
  assert.match(unconfirmed, /- That each region accepts a Droplet with IPv6\./);
  assert.match(unconfirmed, /- The answer to `POST \/v2\/tags` for a tag that exists\./);
  assert.doesNotMatch(text, /It gets an IPv4 address and an IPv6 address/);
  const seconds = new DigitalOcean({ token: TOKEN }).timeout / 1000;
  assert.match(section("Errors"), new RegExp(`The plugin stops each request to DigitalOcean after ${seconds} seconds\\.`));
});

test("an error text has no part of the user data or of the token, also after the cut", async () => {
  const api = new FakeDigitalOcean();
  const { app, send } = await start(api);
  // The user data of the panel has about 1 KB. A cut copy of it is also a secret.
  const userData = `${USER_DATA}# ${"x".repeat(300)}\nCF_PANEL='https://panel.example.com'\n`;
  const secret = TOKEN;
  const messages = [`invalid user_data: ${userData}`, ...[0, 150, 170, 190, 230, 270, 290].map((n) => `${"y".repeat(n)} ${secret} refused`)];
  const answers = [];
  try {
    for (const message of messages) {
      api.fault = (method, path) => (method === "POST" && path === "/droplets" ? doError(422, "unprocessable_entity", message)() : null);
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

test("an error in the form {error, messages, root_causes} keeps its text", async () => {
  const api = new FakeDigitalOcean();
  api.fault = (method, path) => (method === "POST" && path === "/tags"
    ? new Response(JSON.stringify({ error: "tag names may only contain letters, numbers, colons, dashes and underscores", messages: null, root_causes: ["InvalidCharacters"] }), { status: 400 })
    : null);
  await assert.rejects(call(api, "create", newServer()), (e) => e.status === 422 && /DigitalOcean refused the request: tag names may only contain letters/.test(e.message));
  assert.equal(api.requests.some((r) => r.method === "POST" && r.path === "/droplets"), false);
});
