// An example plugin server for Cloudfactory. It has no dependencies. Run it with Node.js 22:
//
//   CF_WEBHOOK_SECRET=whsec_... PORT=8090 node server.mjs
//
// It serves the page of plugin.json, receives the events of the panel, runs the action
// "Check uptime now", and answers the before hook "website.removing". Refer to docs/plugins.md.
import { createHmac, timingSafeEqual } from "node:crypto";
import { lookup as dnsLookup } from "node:dns/promises";
import { readFileSync } from "node:fs";
import { createServer } from "node:http";
import { BlockList, isIP } from "node:net";

const secret = process.env.CF_WEBHOOK_SECRET ?? "";
const page = readFileSync(new URL("./page.html", import.meta.url));
const MAX_BODY = 65536;
const MAX_SEEN = 10000;
const SEEN_TTL_MS = 310_000;
const seen = new Map();

const PRIVATE = new BlockList();
for (const [net, prefix] of [
  ["0.0.0.0", 8], ["10.0.0.0", 8], ["100.64.0.0", 10], ["127.0.0.0", 8], ["169.254.0.0", 16],
  ["172.16.0.0", 12], ["192.0.0.0", 24], ["192.0.2.0", 24], ["192.168.0.0", 16], ["198.18.0.0", 15],
  ["198.51.100.0", 24], ["203.0.113.0", 24], ["224.0.0.0", 4], ["240.0.0.0", 4],
]) PRIVATE.addSubnet(net, prefix, "ipv4");
for (const [net, prefix] of [
  ["::", 96], ["::ffff:0:0:0", 96], ["64:ff9b::", 96], ["64:ff9b:1::", 48], ["100::", 64],
  ["2001::", 32], ["2001:db8::", 32], ["2002::", 16], ["fc00::", 7], ["fe80::", 10], ["fec0::", 10], ["ff00::", 8],
]) PRIVATE.addSubnet(net, prefix, "ipv6");

function remember(id, now = Date.now()) {
  for (const [k, exp] of seen) {
    if (exp <= now) seen.delete(k);
    else break;
  }
  if (seen.has(id)) return "duplicate";
  if (seen.size >= MAX_SEEN) return "full";
  seen.set(id, now + SEEN_TTL_MS);
  return "ok";
}

/** Checks the header "Cloudfactory-Signature": t=<Unix time>,v1=<HMAC-SHA256 of "<t>.<body>">. */
function verify(header, body) {
  const parts = Object.fromEntries(String(header ?? "").split(",").map((p) => p.split("=")));
  const t = Number(parts.t);
  if (!secret || !parts.v1 || !Number.isFinite(t) || Math.abs(Date.now() / 1000 - t) > 300) return false;
  const want = Buffer.from(createHmac("sha256", secret).update(`${t}.${body}`).digest("hex"));
  const got = Buffer.from(parts.v1);
  return want.length === got.length && timingSafeEqual(want, got);
}

/** Reads the body, checks signature and replay ID, and runs the handler safely. */
function signedBody(req, res, then) {
  const chunks = [];
  let size = 0;
  let aborted = false;
  req.on("data", (c) => {
    size += c.length;
    // The panel sends small bodies. A larger body is not from the panel.
    if (size > MAX_BODY) {
      aborted = true;
      return req.destroy();
    }
    chunks.push(c);
  });
  req.on("end", async () => {
    if (aborted) return;
    const body = Buffer.concat(chunks).toString("utf8");
    if (!verify(req.headers["cloudfactory-signature"], body)) {
      res.writeHead(401);
      return res.end();
    }
    let payload;
    try {
      payload = JSON.parse(body);
    } catch {
      res.writeHead(400);
      return res.end();
    }
    if (payload === null || typeof payload !== "object") {
      res.writeHead(400);
      return res.end();
    }
    const replayId = typeof req.headers["cloudfactory-delivery"] === "string" && req.headers["cloudfactory-delivery"]
      ? req.headers["cloudfactory-delivery"]
      : typeof payload.id === "string" && payload.id ? payload.id : null;
    if (replayId) {
      const state = remember(replayId);
      if (state === "duplicate") {
        res.writeHead(409);
        return res.end();
      }
      if (state === "full") {
        res.writeHead(503);
        return res.end();
      }
    }
    // An error in the handler must not stop the program.
    try {
      await then(payload, body);
    } catch (error) {
      console.error(error?.message ?? error);
      if (!res.headersSent) res.writeHead(500);
      res.end();
    }
  });
}

function json(res, value, status = 200) {
  res.writeHead(status, { "Content-Type": "application/json" });
  res.end(JSON.stringify(value));
}

function allowedApiBase(raw) {
  let u;
  try {
    u = new URL(String(raw ?? ""));
  } catch {
    return null;
  }
  if (!["http:", "https:"].includes(u.protocol) || u.username || u.password) return null;
  if (process.env.CF_PANEL) {
    try {
      if (u.origin !== new URL(process.env.CF_PANEL).origin) return null;
    } catch {
      return null;
    }
  } else if (u.protocol !== "https:") {
    return null;
  }
  return u.toString().replace(/\/+$/, "");
}

async function isPublicHost(hostname) {
  const host = String(hostname ?? "").trim().toLowerCase();
  if (!host || isIP(host) || !/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/.test(host)) {
    return false;
  }
  try {
    const addrs = await dnsLookup(host, { all: true });
    if (addrs.length === 0) return false;
    return addrs.every((a) => !PRIVATE.check(a.address, a.family === 6 ? "ipv6" : "ipv4"));
  } catch {
    return false;
  }
}

const srv = createServer((req, res) => {
  if (req.method === "GET" && req.url === "/health") {
    return json(res, { ok: true });
  }
  if (req.method === "POST" && req.url === "/actions/check") {
    // An action. The request has a token of the user for 15 minutes. Use it to call the API with
    // the rights of that user. Answer in 10 seconds.
    return signedBody(req, res, async (action) => {
      const apiBase = allowedApiBase(action.apiBase);
      const targetId = typeof action.target?.id === "string" ? action.target.id : "";
      if (!apiBase || !targetId) return json(res, { message: "The action request is not valid." });
      const r = await fetch(`${apiBase}/websites/${encodeURIComponent(targetId)}`, {
        headers: { Authorization: `Bearer ${action.token}`, Accept: "application/json" },
        redirect: "manual",
        signal: AbortSignal.timeout(5000),
      });
      if (!r.ok) return json(res, { message: `The panel answered ${r.status}. The website was not checked.` });
      const site = (await r.json())?.data;
      if (!site || !(await isPublicHost(site.name))) {
        return json(res, { message: "The website address is not a public host name." });
      }
      const started = Date.now();
      const answer = await fetch(`https://${site.name}/`, { method: "HEAD", redirect: "manual", signal: AbortSignal.timeout(5000) }).catch(() => null);
      json(res, { message: answer ? `${site.name} answered ${answer.status} in ${Date.now() - started} ms.` : `${site.name} did not answer in 5 seconds.` });
    });
  }
  if (req.method === "POST" && req.url === "/hooks/before") {
    // A before hook. Answer {"allow": true}, or {"allow": false, "message": "..."}, in 5 seconds.
    return signedBody(req, res, (hook) => {
      const protectedSites = (process.env.PROTECTED_WEBSITES ?? "").split(",").map((s) => s.trim()).filter(Boolean);
      if (hook.hook === "website.removing" && protectedSites.includes(hook.data?.name)) {
        return json(res, { allow: false, message: "This website is on the list of protected websites of the uptime monitor." });
      }
      json(res, { allow: true });
    });
  }
  if (req.method === "GET" && req.url === "/panel/status") {
    // Only the web panel can show the page in a frame. Put the address of your panel here.
    res.writeHead(200, { "Content-Type": "text/html; charset=utf-8", "Content-Security-Policy": `frame-ancestors ${process.env.CF_PANEL ?? "'none'"}` });
    return res.end(page);
  }
  if (req.method === "POST" && req.url === "/hooks/cloudfactory") {
    const chunks = [];
    let size = 0;
    let aborted = false;
    req.on("data", (c) => {
      size += c.length;
      if (size > MAX_BODY) {
        aborted = true;
        return req.destroy();
      }
      chunks.push(c);
    });
    req.on("end", () => {
      if (aborted) return;
      const body = Buffer.concat(chunks).toString("utf8");
      if (!verify(req.headers["cloudfactory-signature"], body)) {
        res.writeHead(401);
        return res.end();
      }
      const id = req.headers["cloudfactory-delivery"];
      if (typeof id !== "string" || !id) {
        res.writeHead(400);
        return res.end();
      }
      const state = remember(id);
      if (state === "full") {
        res.writeHead(503);
        return res.end();
      }
      let event;
      try {
        event = JSON.parse(body);
      } catch {
        res.writeHead(400);
        return res.end();
      }
      // Answer at once. Do slow work after the answer.
      res.writeHead(204);
      res.end();
      if (state === "duplicate") return; // The panel sent this event before.
      console.log(`${event?.createdAt} ${event?.event}`, JSON.stringify(event?.data));
    });
    return;
  }
  res.writeHead(404);
  res.end();
}).listen(Number(process.env.PORT ?? 8090));

const shutdown = () => {
  srv.close(() => process.exit(0));
  setTimeout(() => process.exit(0), 5000).unref();
};
process.on("SIGTERM", shutdown);
process.on("SIGINT", shutdown);
