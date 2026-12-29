// Tests of the Hetzner Cloud servers plugin, with a fake Hetzner Cloud API. Run: node --test test/*.test.mjs
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { test } from "node:test";
import { handle, MAX_USER_DATA, ProviderError, REFERENCE, toImages, toServer } from "../hetzner.mjs";
import { redact, server } from "../server.mjs";

const GIB = 1024 ** 3;
const JOIN = "cfj_AbCdEfGhIjKlMnOpQrStUvWxYz012345";
const USER_DATA = `#!/bin/sh\nset -eu\nCF_JOIN_TOKEN='${JOIN}' sh /root/cloudfactory-install.sh --join - --panel 'https://panel.example.com' --name 'web-04' --roles 'web'\n`;
const REF = "01jdx7k2d6c5w4m0b7r2n9q3ta";

const price = (location, monthly, hourly) => ({
  location,
  price_hourly: { net: hourly, gross: String(Number(hourly) * 1.19) },
  price_monthly: { net: monthly, gross: String(Number(monthly) * 1.19) },
});

/** A fake of the parts of the Hetzner Cloud API that the plugin uses. Each list has 2 entries on each page. */
class FakeHetzner {
  constructor() {
    this.servers = new Map();
    this.requests = [];
    this.next = 61822743;
    this.delay = 0;
    this.active = 0;
    this.maxActive = 0;
    // A function (method, path) that gives an answer instead of the fake, for errors.
    this.fault = null;
    this.locations = [
      { id: 1, name: "fsn1", description: "Falkenstein DC Park 1", city: "Falkenstein", country: "DE", network_zone: "eu-central" },
      { id: 2, name: "nbg1", description: "Nuremberg DC Park 1", city: "Nuremberg", country: "DE", network_zone: "eu-central" },
      { id: 3, name: "hel1", description: "Helsinki DC Park 1", city: "Helsinki", country: "FI", network_zone: "eu-central" },
    ];
    this.serverTypes = [
      {
        id: 22, name: "cx22", description: "CX22", cores: 2, memory: 4.0, disk: 40, architecture: "x86", deprecated: false, deprecation: null,
        locations: [{ id: 1, name: "fsn1", deprecation: null }, { id: 2, name: "nbg1", deprecation: null }, { id: 3, name: "hel1", deprecation: { announced: "2026-10-01T00:00:00+00:00", unavailable_after: "2027-01-01T00:00:00+00:00" } }],
        prices: [price("fsn1", "3.7900000000", "0.0060000000"), price("nbg1", "3.7900000000", "0.0060000000"), price("hel1", "3.7900000000", "0.0060000000")],
      },
      // An older answer with no "locations": the locations come from the prices.
      { id: 45, name: "cax21", description: "", cores: 4, memory: 8.0, disk: 80, architecture: "arm", deprecated: false, deprecation: null, prices: [price("fsn1", "6.4900000000", "0.0104000000"), price("hel1", "6.4900000000", "0.0104000000")] },
      { id: 1, name: "cx11", description: "CX11", cores: 1, memory: 2.0, disk: 20, architecture: "x86", deprecated: true, deprecation: null, prices: [price("fsn1", "3.2900000000", "0.0050000000")] },
      { id: 2, name: "cpx11", description: "CPX11", cores: 2, memory: 2.0, disk: 40, architecture: "x86", deprecated: false, deprecation: { announced: "2026-01-01T00:00:00+00:00", unavailable_after: "2026-04-01T00:00:00+00:00" }, prices: [price("fsn1", "4.3500000000", "0.0070000000")] },
      { id: 99, name: "rv11", description: "RV11", cores: 2, memory: 4.0, disk: 40, architecture: "riscv", deprecated: false, deprecation: null, prices: [price("fsn1", "1.0000000000", "0.0010000000")] },
    ];
    this.images = [
      { id: 114690387, type: "system", status: "available", name: "debian-13", description: "Debian 13", os_flavor: "debian", os_version: "13", architecture: "x86", deprecated: null },
      { id: 114690389, type: "system", status: "available", name: "debian-13", description: "Debian 13", os_flavor: "debian", os_version: "13", architecture: "arm", deprecated: null },
      { id: 161547269, type: "system", status: "available", name: "ubuntu-26.04", description: "Ubuntu 26.04", os_flavor: "ubuntu", os_version: "26.04", architecture: "x86", deprecated: null },
      { id: 161547270, type: "system", status: "available", name: "ubuntu-26.04", description: "Ubuntu 26.04", os_flavor: "ubuntu", os_version: "26.04", architecture: "arm", deprecated: null },
      { id: 59752342, type: "system", status: "available", name: "centos-stream-8", description: "CentOS Stream 8", os_flavor: "centos", os_version: "8", architecture: "x86", deprecated: "2024-06-01T00:00:00+00:00" },
    ];
    this.sshKeys = [
      { id: 4711001, name: "Admin laptop", fingerprint: "b7:2f:4e:91:0c:5a:66:d3:18:a2:7b:e0:39:c4:f1:85", public_key: "ssh-ed25519 AAAA admin" },
      { id: 4711002, name: "Operations", fingerprint: "3c:a8:17:5d:e2:90:4b:6f:c1:08:d7:52:9e:af:21:74", public_key: "ssh-ed25519 AAAA ops" },
      { id: 4711003, name: "Backup", fingerprint: "00:11:22:33:44:55:66:77:88:99:aa:bb:cc:dd:ee:ff", public_key: "ssh-ed25519 AAAA backup" },
    ];
    this.fetch = this.fetch.bind(this);
  }

  addServer(fields = {}) {
    const id = this.next++;
    const s = {
      id,
      name: `server-${id}`,
      status: "running",
      public_net: { ipv4: { id: 1, ip: "203.0.113.44", blocked: false }, ipv6: { id: 2, ip: "2001:db8:44::/64", blocked: false }, floating_ips: [], firewalls: [] },
      server_type: { name: "cx22" },
      datacenter: { name: "nbg1-dc3", location: { name: "nbg1" } },
      labels: {},
      ...fields,
    };
    this.servers.set(id, s);
    return s;
  }

  page(u, field, list) {
    const page = Number(u.searchParams.get("page") ?? 1);
    const last = page * 2 >= list.length;
    return { [field]: list.slice((page - 1) * 2, page * 2), meta: { pagination: { page, per_page: 2, next_page: last ? null : page + 1 } } };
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
    const path = u.pathname.replace(/^\/v1/, "");
    const method = init.method ?? "GET";
    const body = init.body ? JSON.parse(init.body) : undefined;
    this.requests.push({ method, path: `${path}${u.search}`, body });
    const ok = (value, status = 200) => new Response(JSON.stringify(value), { status });
    const fail = (status, code, message) => new Response(JSON.stringify({ error: { code, message, details: {} } }), { status });
    const auth = init.headers.Authorization;
    if (auth !== "Bearer good-token" && auth !== "Bearer read-token") return fail(401, "unauthorized", "unable to authenticate");
    if (auth === "Bearer read-token" && method !== "GET") return fail(403, "token_readonly", "The token is only allowed to perform GET requests");
    const faulty = this.fault?.(method, path, u);
    if (faulty) return faulty;
    let m;
    if (path === "/pricing") return ok({ pricing: { currency: "EUR", vat_rate: "19.000000" } });
    if (path === "/locations") return ok(this.page(u, "locations", this.locations));
    if (path === "/server_types") return ok(this.page(u, "server_types", this.serverTypes));
    if (path === "/images") {
      const list = this.images.filter((i) => i.type === u.searchParams.get("type") && i.status === u.searchParams.get("status"));
      return ok(this.page(u, "images", list));
    }
    if (path === "/ssh_keys") return ok(this.page(u, "ssh_keys", this.sshKeys));
    if (path === "/servers" && method === "GET") {
      let list = [...this.servers.values()];
      const selector = u.searchParams.get("label_selector");
      if (selector) {
        const [key, value] = selector.split("==");
        list = list.filter((s) => s.labels[key] === value);
      }
      const name = u.searchParams.get("name");
      if (name) list = list.filter((s) => s.name === name);
      return ok({ servers: list, meta: { pagination: { page: 1, next_page: null } } });
    }
    if (path === "/servers" && method === "POST") {
      if ([...this.servers.values()].some((s) => s.name === body.name)) return fail(409, "uniqueness_error", "server name is already used");
      const s = this.addServer({ name: body.name, status: "initializing", labels: body.labels, server_type: { name: body.server_type }, datacenter: { location: { name: body.location } } });
      return ok({ server: s, action: { id: 1, command: "create_server", status: "running" }, next_actions: [], root_password: body.ssh_keys.length ? null : "RootPassword-Do-Not-Show" }, 201);
    }
    if ((m = /^\/servers\/(\d+)$/.exec(path))) {
      const s = this.servers.get(Number(m[1]));
      if (!s) return fail(404, "not_found", "server not found");
      if (method === "DELETE") {
        this.servers.delete(s.id);
        return ok({ action: { id: 2, command: "delete_server", status: "running" } });
      }
      return ok({ server: s });
    }
    return fail(404, "not_found", `No route ${method} ${path}`);
  }

  /** The requests that change something at Hetzner. */
  writes() {
    return this.requests.filter((r) => r.method !== "GET").map((r) => `${r.method} ${r.path}`);
  }
}

const credentials = { apiToken: "good-token", projectId: "1234567" };
const options = (api, more = {}) => ({ base: "https://api.test/v1", fetch: api.fetch, ...more });
const call = (api, operation, srv = null, creds = credentials) => handle({ operation, credentials: creds, server: srv }, options(api));
const newServer = (more = {}) => ({ reference: REF, name: "web-04", location: "nbg1", serverType: "cx22", image: "debian-13", sshKeys: ["4711001"], userData: USER_DATA, ...more });
const refused = (status, pattern) => (e) => e instanceof ProviderError && e.status === status && pattern.test(e.message);
const hetznerError = (status, code, message) => () => new Response(JSON.stringify({ error: { code, message } }), { status });

test("verify checks the token, and a read-only token passes", async () => {
  const api = new FakeHetzner();
  assert.deepEqual(await call(api, "verify"), { account: null });
  assert.deepEqual(api.requests.map((r) => r.path), ["/ssh_keys?per_page=1"]);
  assert.deepEqual(await call(api, "verify", null, { apiToken: "read-token" }), { account: null });
  await assert.rejects(call(api, "verify", null, { apiToken: "bad" }), refused(422, /^Hetzner refused the API token\. Make a token with the permission Read & Write/));
  await assert.rejects(call(api, "verify", null, {}), refused(422, /Enter the API token/));
  await assert.rejects(call(api, "explode", null), refused(400, /operation "explode" is not known/));
});

test("catalogue gives the locations, the server types, the images and the SSH keys in the form of the contract", async () => {
  const api = new FakeHetzner();
  const out = await call(api, "catalogue");
  assert.equal(out.currency, "EUR");
  assert.deepEqual(out.locations, [
    { id: "fsn1", name: "Falkenstein", country: "DE" },
    { id: "nbg1", name: "Nuremberg", country: "DE" },
    { id: "hel1", name: "Helsinki", country: "FI" },
  ]);
  // The deprecated types and the type with an unknown architecture are not in the catalogue.
  assert.deepEqual(out.serverTypes, [
    {
      id: "cx22", name: "CX22", cpus: 2, memoryBytes: 4 * GIB, diskBytes: 40 * GIB, architecture: "x86-64",
      // A location with a deprecation does not offer the type now.
      locations: ["fsn1", "nbg1"],
      prices: [
        { location: "fsn1", monthly: 3.79, hourly: 0.006 },
        { location: "nbg1", monthly: 3.79, hourly: 0.006 },
        { location: "hel1", monthly: 3.79, hourly: 0.006 },
      ],
    },
    {
      id: "cax21", name: "CAX21", cpus: 4, memoryBytes: 8 * GIB, diskBytes: 80 * GIB, architecture: "arm64",
      locations: ["fsn1", "hel1"],
      prices: [{ location: "fsn1", monthly: 6.49, hourly: 0.0104 }, { location: "hel1", monthly: 6.49, hourly: 0.0104 }],
    },
  ]);
  // One entry for each image name, with the two architectures. No deprecated image.
  assert.deepEqual(out.images, [
    { id: "debian-13", name: "Debian 13", os: "debian", version: "13", architectures: ["x86-64", "arm64"] },
    { id: "ubuntu-26.04", name: "Ubuntu 26.04", os: "ubuntu", version: "26.04", architectures: ["x86-64", "arm64"] },
  ]);
  // The SSH keys come from two pages. The public keys are not in the catalogue.
  assert.deepEqual(out.sshKeys, [
    { id: "4711001", name: "Admin laptop", fingerprint: "b7:2f:4e:91:0c:5a:66:d3:18:a2:7b:e0:39:c4:f1:85" },
    { id: "4711002", name: "Operations", fingerprint: "3c:a8:17:5d:e2:90:4b:6f:c1:08:d7:52:9e:af:21:74" },
    { id: "4711003", name: "Backup", fingerprint: "00:11:22:33:44:55:66:77:88:99:aa:bb:cc:dd:ee:ff" },
  ]);
  assert.ok(api.requests.some((r) => r.path === "/images?type=system&status=available&page=1&per_page=50"));
  assert.ok(api.requests.some((r) => r.path === "/ssh_keys?page=2&per_page=50"));
  assert.deepEqual(api.writes(), []);
});

test("catalogue asks Hetzner for the five lists at the same time", async () => {
  const api = new FakeHetzner();
  api.delay = 20;
  await call(api, "catalogue");
  assert.equal(api.maxActive, 5);
});

test("toImages and toServer map the forms of Hetzner", () => {
  assert.deepEqual(toImages([{ name: "debian-13", description: "Debian 13", os_flavor: "debian", os_version: "13", architecture: "arm" }, null, { name: "x", architecture: "mips" }]), [
    { id: "debian-13", name: "Debian 13", os: "debian", version: "13", architectures: ["arm64"] },
  ]);
  const states = ["initializing", "starting", "rebuilding", "migrating", "running", "stopping", "off", "deleting", "unknown", "new"];
  assert.deepEqual(states.map((status) => toServer({ id: 1, status }).state), ["starting", "starting", "starting", "starting", "running", "off", "off", "removing", "unknown", "unknown"]);
  assert.deepEqual(toServer({ id: 7, status: "off", public_net: { ipv4: null, ipv6: { ip: "2a01:4f8:c17:abcd::/64" } } }, "12"), {
    id: "7", state: "off", addresses: ["2a01:4f8:c17:abcd::1"], consoleUrl: "https://console.hetzner.com/projects/12/servers/7/overview",
  });
  // A project ID that is not a number gives the list of the projects.
  assert.equal(toServer({ id: 7 }, "../evil").consoleUrl, "https://console.hetzner.com/projects");
});

test("create makes the server with the user data and the reference label, and gives no root password", async () => {
  const api = new FakeHetzner();
  const out = await call(api, "create", newServer());
  assert.deepEqual(out, {
    server: {
      id: "61822743",
      state: "starting",
      addresses: ["203.0.113.44", "2001:db8:44::1"],
      consoleUrl: "https://console.hetzner.com/projects/1234567/servers/61822743/overview",
    },
  });
  assert.deepEqual(api.requests.map((r) => `${r.method} ${r.path}`), [
    `GET /servers?label_selector=${encodeURIComponent(`${REFERENCE}==${REF}`)}&page=1&per_page=50`,
    "POST /servers",
  ]);
  assert.deepEqual(api.requests[1].body, {
    name: "web-04",
    server_type: "cx22",
    location: "nbg1",
    image: "debian-13",
    ssh_keys: [4711001],
    user_data: USER_DATA,
    labels: { "managed-by": "cloudfactory", "cloudfactory-reference": REF },
    start_after_create: true,
    public_net: { enable_ipv4: true, enable_ipv6: true },
  });

  // With no SSH key, Hetzner gives a root password. The plugin drops it. With no project ID, the link goes to the projects.
  const other = new FakeHetzner();
  const bare = await call(other, "create", newServer({ sshKeys: [] }), { apiToken: "good-token" });
  assert.equal(JSON.stringify(bare).includes("RootPassword"), false);
  assert.equal(bare.server.consoleUrl, "https://console.hetzner.com/projects");
  assert.deepEqual(other.requests[1].body.ssh_keys, []);
});

test("create gives the server that has the reference already, with no second POST", async () => {
  const api = new FakeHetzner();
  api.addServer({ name: "web-04", status: "starting", labels: { [REFERENCE]: REF } });
  const out = await call(api, "create", newServer());
  assert.equal(out.server.id, "61822743");
  assert.equal(out.server.state, "starting");
  assert.deepEqual(api.writes(), []);
});

test("create with a name that Hetzner has gives the server only when it has the reference", async () => {
  const api = new FakeHetzner();
  api.addServer({ name: "web-04", labels: { [REFERENCE]: "01otherreference00000000000" } });
  await assert.rejects(call(api, "create", newServer()), refused(422, /^Hetzner has a different server with the name web-04 in this project\. Select a different name\.$/));

  // The lookup by reference found nothing, but the POST meets a server with the reference (an earlier copy of the request).
  const late = new FakeHetzner();
  const mine = late.addServer({ name: "web-04", labels: { [REFERENCE]: REF } });
  late.fault = (method, path, u) => (method === "GET" && path === "/servers" && u.searchParams.get("label_selector") ? new Response(JSON.stringify({ servers: [] })) : null);
  const out = await call(late, "create", newServer());
  assert.equal(out.server.id, String(mine.id));
  assert.deepEqual(late.requests.map((r) => `${r.method} ${r.path}`).slice(1), ["POST /servers", "GET /servers?name=web-04"]);
});

test("create gives 422 when Hetzner made no server, and 502 when the plugin does not know", async () => {
  const cases = [
    // [the answer of Hetzner to the POST, the status to the panel, the message]
    [hetznerError(403, "token_readonly", "The token is only allowed to perform GET requests"), 422, /^The API token can only read\. Make a token with the permission Read & Write\.$/],
    [hetznerError(403, "forbidden", "insufficient permissions"), 422, /can only read/],
    [hetznerError(429, "rate_limit_exceeded", "limit of 3600 requests per hour reached"), 422, /^Hetzner refused too many requests\. Try again in a minute\.$/],
    [hetznerError(403, "resource_limit_exceeded", "server limit exceeded"), 422, /^The Hetzner project has no room for a new server\. Ask Hetzner for a higher limit, or delete a server\.$/],
    [hetznerError(412, "placement_error", "error during placement"), 422, /^Hetzner has no free server of the type cx22 in nbg1 now\. Select a different location or server type\.$/],
    [hetznerError(503, "resource_unavailable", "server type not available"), 422, /no free server of the type cx22 in nbg1/],
    [hetznerError(400, "invalid_input", "invalid input in field 'name'"), 422, /^Hetzner refused the request: invalid input in field 'name' \(invalid_input\)$/],
    [hetznerError(409, "conflict", "resource has changed"), 422, /^Hetzner refused the request: resource has changed \(conflict\)$/],
    // With no error code, the plugin maps the HTTP status.
    [() => new Response("{}", { status: 429 }), 422, /too many requests/],
    [() => new Response("{}", { status: 404 }), 422, /^Hetzner refused the request: HTTP status 404$/],
    [() => new Response("{}", { status: 503 }), 502, /^Hetzner did not answer: HTTP status 503$/],
    [hetznerError(503, "unavailable", "service unavailable"), 502, /^Hetzner did not answer: service unavailable \(unavailable\)$/],
    [hetznerError(500, "server_error", "internal error"), 502, /^Hetzner did not answer: internal error \(server_error\)$/],
    [() => new Response("<html>Bad gateway</html>", { status: 502 }), 502, /^Hetzner did not answer correctly \(HTTP status 502\)\.$/],
    [() => new Response("not json", { status: 201 }), 502, /^Hetzner did not answer correctly \(HTTP status 201\)\.$/],
    [() => new Response(JSON.stringify({ action: {} }), { status: 201 }), 502, /^Hetzner gave no server in its answer\.$/],
  ];
  for (const [answer, status, message] of cases) {
    const api = new FakeHetzner();
    api.fault = (method, path) => (method === "POST" && path === "/servers" ? answer() : null);
    await assert.rejects(call(api, "create", newServer()), refused(status, message), String(message));
  }

  // A read-only token passes verify, and fails at the first create.
  const readOnly = new FakeHetzner();
  await assert.rejects(call(readOnly, "create", newServer(), { apiToken: "read-token" }), refused(422, /can only read/));
  // A refused token, also at the lookup before the POST, means no server.
  await assert.rejects(call(readOnly, "create", newServer(), { apiToken: "bad" }), refused(422, /refused the API token/));
});

test("create gives 502 when Hetzner does not answer in time", async () => {
  // The timer of AbortSignal.timeout does not keep Node.js running. The test keeps it running until the abort.
  const slow = (url, init) => new Promise((resolve, reject) => {
    const alive = setTimeout(() => reject(new Error("no abort")), 5000);
    init.signal.addEventListener("abort", () => {
      clearTimeout(alive);
      reject(init.signal.reason);
    });
  });
  await assert.rejects(handle({ operation: "create", credentials, server: newServer() }, { base: "https://api.test/v1", fetch: slow, timeout: 20 }), refused(502, /^Hetzner did not answer: /));
  const down = () => Promise.reject(new TypeError("fetch failed"));
  await assert.rejects(handle({ operation: "create", credentials, server: newServer() }, { base: "https://api.test/v1", fetch: down }), refused(502, /^Hetzner did not answer: fetch failed$/));
});

test("create refuses values that are not valid before it calls Hetzner", async () => {
  const api = new FakeHetzner();
  await assert.rejects(call(api, "create", newServer({ userData: "x".repeat(MAX_USER_DATA + 1) })), refused(422, /user data has more than 32768 bytes/));
  await assert.rejects(call(api, "create", newServer({ userData: "é".repeat(MAX_USER_DATA / 2 + 1) })), refused(422, /user data has more than 32768 bytes/));
  await assert.rejects(call(api, "create", newServer({ sshKeys: ["admin key"] })), refused(422, /^Hetzner has no SSH key "admin key"\.$/));
  await assert.rejects(call(api, "create", newServer({ serverType: 22 })), refused(422, /no serverType/));
  await assert.rejects(call(api, "create", newServer({ userData: null })), refused(422, /no user data/));
  // A reference is a label value. A label selector in it would find other servers.
  await assert.rejects(call(api, "create", newServer({ reference: "x,managed-by" })), refused(422, /no valid reference/));
  await assert.rejects(call(api, "status", { reference: "", id: null }), refused(422, /no valid reference/));
  assert.deepEqual(api.requests, []);
});

test("status finds the server by its ID or by the reference, and a server with a different reference is not found", async () => {
  const api = new FakeHetzner();
  const s = api.addServer({ status: "running", labels: { [REFERENCE]: REF } });
  const other = api.addServer({ labels: { [REFERENCE]: "01otherreference00000000000" } });
  const want = { server: { id: String(s.id), state: "running", addresses: ["203.0.113.44", "2001:db8:44::1"], consoleUrl: `https://console.hetzner.com/projects/1234567/servers/${s.id}/overview` } };
  assert.deepEqual(await call(api, "status", { reference: REF, id: String(s.id) }), want);
  assert.deepEqual(await call(api, "status", { reference: REF, id: null }), want);
  assert.deepEqual(await call(api, "status", { reference: REF, id: String(other.id) }), { server: null });
  assert.deepEqual(await call(api, "status", { reference: REF, id: "999" }), { server: null });
  assert.deepEqual(await call(api, "status", { reference: REF, id: "not-a-number" }), { server: null });
  assert.deepEqual(await call(api, "status", { reference: "01missing000000000000000000", id: null }), { server: null });
  s.status = "deleting";
  assert.equal((await call(api, "status", { reference: REF, id: String(s.id) })).server.state, "removing");
  assert.deepEqual(api.writes(), []);

  // A rate limit is not a refusal of a server here: the panel asks again later.
  api.fault = hetznerError(429, "rate_limit_exceeded", "limit reached");
  await assert.rejects(call(api, "status", { reference: REF, id: String(s.id) }), refused(502, /too many requests/));
  api.fault = hetznerError(401, "unauthorized", "unable to authenticate");
  await assert.rejects(call(api, "status", { reference: REF, id: null }), refused(422, /refused the API token/));
});

test("remove deletes only a server with the reference of the panel, and a server that is not there is not an error", async () => {
  const api = new FakeHetzner();
  const s = api.addServer({ labels: { [REFERENCE]: REF } });
  assert.deepEqual(await call(api, "remove", { reference: REF, id: String(s.id) }), {});
  assert.deepEqual(api.writes(), [`DELETE /servers/${s.id}`]);
  assert.equal(api.servers.size, 0);

  // The server is not there (any more): success, with no DELETE.
  api.requests = [];
  assert.deepEqual(await call(api, "remove", { reference: REF, id: String(s.id) }), {});
  assert.deepEqual(await call(api, "remove", { reference: REF, id: null }), {});
  assert.deepEqual(api.writes(), []);

  // A server at the ID with a different reference stays.
  const other = api.addServer({ labels: { [REFERENCE]: "01otherreference00000000000" } });
  const unlabelled = api.addServer();
  await assert.rejects(call(api, "remove", { reference: REF, id: String(other.id) }), refused(422, new RegExp(`^The server ${other.id} at Hetzner is not a server that this panel made\\. Delete it in the console of Hetzner\\.$`)));
  await assert.rejects(call(api, "remove", { reference: REF, id: String(unlabelled.id) }), refused(422, /not a server that this panel made/));
  assert.deepEqual(api.writes(), []);

  // With no ID, the plugin deletes the servers with the reference.
  const mine = api.addServer({ labels: { [REFERENCE]: REF } });
  assert.deepEqual(await call(api, "remove", { reference: REF, id: null }), {});
  assert.deepEqual(api.writes(), [`DELETE /servers/${mine.id}`]);
  assert.deepEqual([...api.servers.keys()], [other.id, unlabelled.id]);
});

test("remove explains a server that Hetzner locks or protects", async () => {
  const api = new FakeHetzner();
  const s = api.addServer({ labels: { [REFERENCE]: REF } });
  api.fault = (method) => (method === "DELETE" ? new Response(JSON.stringify({ error: { code: "locked", message: "server is locked" } }), { status: 423 }) : null);
  await assert.rejects(call(api, "remove", { reference: REF, id: String(s.id) }), refused(502, /^Hetzner runs an action on the server now\. Try again in a minute\.$/));
  api.fault = (method) => (method === "DELETE" ? new Response(JSON.stringify({ error: { code: "protected", message: "server is protected" } }), { status: 423 }) : null);
  await assert.rejects(call(api, "remove", { reference: REF, id: String(s.id) }), refused(422, /protects the server against deletion/));
  assert.equal(api.servers.size, 1);
});

/** Starts the plugin server, and gives a function that sends a signed request. */
async function start(api, more = {}) {
  const app = server({ secret: "whsec_test", ...options(api), ...more }).listen(0);
  await new Promise((resolve) => app.once("listening", resolve));
  const url = `http://127.0.0.1:${app.address().port}`;
  const send = (payload, { key = "whsec_test", path = "/servers/hetzner", raw } = {}) => {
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
  provider: "hetzner",
  operation,
  credentials: creds,
  server: srv,
  createdAt: "2026-12-06T10:42:07+00:00",
});

test("the server refuses a request with no correct signature, a copy, a wrong contract and an unknown path", async () => {
  const api = new FakeHetzner();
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
    assert.equal((await send(request("verify"), { path: "/dns/hetzner" })).status, 404);
    const bad = await send(request("verify", null, { apiToken: "bad" }));
    assert.equal(bad.status, 422);
    assert.match((await bad.json()).error, /Hetzner refused the API token/);
    const made = await send(request("create", newServer()));
    assert.equal(made.status, 200);
    assert.equal((await made.json()).server.state, "starting");
  } finally {
    app.close();
  }
});

test("the plugin never writes the token or the user data to the log or in an answer", async () => {
  const api = new FakeHetzner();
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
    // Errors of Hetzner, a refused token, and a request that is not valid.
    api.fault = (method) => (method === "POST" ? new Response(JSON.stringify({ error: { code: "invalid_input", message: `invalid user_data ${USER_DATA}` } }), { status: 400 }) : null);
    await keep(await send(request("create", newServer({ name: "web-05", reference: "01second00000000000000000000" }))));
    api.fault = hetznerError(500, "server_error", "internal error with good-token");
    await keep(await send(request("create", newServer({ name: "web-06", reference: "01third000000000000000000000" }))));
    api.fault = null;
    await keep(await send(request("create", newServer({ userData: USER_DATA.repeat(400) }))));
    await keep(await send(request("verify", null, { apiToken: "bad-token-value" })));
    assert.deepEqual(logged, []);
  } finally {
    app.close();
    Object.assign(console, saved);
  }
  assert.equal(api.requests.filter((r) => r.method === "POST")[0].body.user_data, USER_DATA);
  for (const text of answers) {
    assert.equal(text.includes(JOIN), false, text);
    assert.equal(text.includes("good-token"), false, text);
    assert.equal(text.includes("RootPassword"), false, text);
  }

  // An unexpected error writes only its message to the log, with no token and no user data.
  // The POST of "create" gives an error with the request in its message.
  const broken = (url, init) => Promise.resolve({
    status: 200,
    get ok() {
      if (init.method !== "POST") return true;
      throw new Error(`broken ${init.headers.Authorization} ${init.body}`);
    },
    text: async () => "{}",
  });
  const second = await start(api, { fetch: broken });
  console.error = (...args) => logged.push(args.map(String).join(" "));
  try {
    const r = await second.send(request("create", newServer({ name: "web-07", reference: "01fourth00000000000000000000" })));
    assert.equal(r.status, 500);
    assert.deepEqual(await r.json(), { error: "The plugin had an error. Look at its log." });
  } finally {
    second.app.close();
    console.error = saved.error;
  }
  assert.equal(logged.length, 1);
  assert.match(logged[0], /^The plugin had an error: broken Bearer \[hidden\] \{"name":"web-07".*"user_data":"\[hidden\]"/);
  assert.equal(logged[0].includes("good-token"), false);
  assert.equal(logged[0].includes(JOIN), false);
  assert.equal(logged[0].includes("cloudfactory-install.sh"), false);
});

test("redact hides the token, the user data and each join token", () => {
  const req = { credentials: { apiToken: " good-token-123 " }, server: { userData: USER_DATA } };
  assert.equal(redact(`a good-token-123 b ${USER_DATA} c ${JOIN}`, req), "a [hidden] b [hidden] c cfj_[hidden]");
  assert.equal(redact(JSON.stringify({ user_data: USER_DATA }), req), '{"user_data":"[hidden]"}');
  assert.equal(redact("nothing secret", null), "nothing secret");
});

test("an error text has no part of the user data or of the token, also after the cut", async () => {
  const api = new FakeHetzner();
  const { app, send } = await start(api);
  // The user data of the panel has about 1 KB. A cut copy of it is also a secret.
  const userData = `${USER_DATA}# ${"x".repeat(300)}\nCF_PANEL='https://panel.example.com'\n`;
  const secret = credentials.apiToken;
  const messages = [`invalid user_data: ${userData}`, ...[0, 150, 170, 190, 230, 270, 290].map((n) => `${"y".repeat(n)} ${secret} refused`)];
  const answers = [];
  try {
    for (const message of messages) {
      api.fault = (method, path) => (method === "POST" && path === "/servers" ? hetznerError(422, "invalid_input", message)() : null);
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
