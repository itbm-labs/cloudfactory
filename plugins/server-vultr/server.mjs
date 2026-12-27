// The Vultr servers plugin for Cloudfactory. It has no dependencies. Run it with Node.js 22:
//
//   CF_WEBHOOK_SECRET=whsec_... PORT=8080 node server.mjs
//
// The panel sends each operation of the contract cf-server-provider/1 to /servers/vultr, with a
// signature. The plugin then calls the Vultr API v2 with the API key of the account. The plugin
// keeps no data. Refer to README.md and to docs/plugins.md#server-providers.
import { createHmac, timingSafeEqual } from "node:crypto";
import { createServer } from "node:http";
import { handle, ProviderError } from "./vultr.mjs";

const secret = process.env.CF_WEBHOOK_SECRET ?? "";
const base = process.env.VULTR_API ?? "https://api.vultr.com/v2";
const CONTRACT = "cf-server-provider/1";
// The user data of a server has up to 64 KiB, and JSON can make it longer.
const MAX_BODY = 512 * 1024;
const MAX_SEEN = 10000;
const SEEN_TTL_MS = 310_000;
// The longest error text for the panel. The plugin cuts it after it hides the secrets, so that no
// part of a secret stays.
const MAX_ERROR = 300;
const seen = new Map();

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
export function verify(key, header, body, now = Date.now()) {
  const parts = Object.fromEntries(String(header ?? "").split(",").map((p) => p.split("=")));
  const t = Number(parts.t);
  if (!key || !parts.v1 || !Number.isFinite(t) || Math.abs(now / 1000 - t) > 300) return false;
  const want = Buffer.from(createHmac("sha256", key).update(`${t}.${body}`).digest("hex"));
  const got = Buffer.from(parts.v1);
  return want.length === got.length && timingSafeEqual(want, got);
}

/**
 * Removes the API key, the user data and each join token from a text for the log or for the
 * panel. The plugin never writes them in a text, but an error of Vultr or of Node.js can have a
 * part of a request. The plugin sends the user data to Vultr in Base64, thus it also removes the
 * Base64 text and each long part of it.
 */
export function redact(text, request) {
  let out = String(text);
  const key = request?.credentials?.apiKey;
  const userData = request?.server?.userData;
  const encoded = typeof userData === "string" ? Buffer.from(userData, "utf8").toString("base64") : null;
  // The trimmed key is also in each copy of the key with spaces. The user data can also be in a JSON text.
  const secrets = [typeof key === "string" ? key.trim() : null, userData, typeof userData === "string" ? JSON.stringify(userData).slice(1, -1) : null, encoded];
  for (const s of secrets) if (typeof s === "string" && s.length >= 8) out = out.split(s).join("[hidden]");
  // A provider can give the user data back with changed spaces or line ends. Each line of it
  // stays a secret, the longest first.
  const lines = typeof userData === "string" ? userData.split("\n").map((l) => l.trim()).filter((l) => l.length >= 12) : [];
  for (const line of lines.sort((a, b) => b.length - a.length)) out = out.split(line).join("[hidden]");
  if (encoded && encoded.length >= 24) out = out.replace(/[A-Za-z0-9+/]{24,}={0,2}/g, (run) => (encoded.includes(run.replace(/=+$/, "")) ? "[hidden]" : run));
  return out.replace(/cfj_[A-Za-z0-9]+/g, "cfj_[hidden]");
}

function json(res, status, value) {
  res.writeHead(status, { "Content-Type": "application/json" });
  res.end(JSON.stringify(value));
}

export function server(options = {}) {
  const key = options.secret ?? secret;
  return createServer((req, res) => {
    if (req.method === "GET" && req.url === "/health") return json(res, 200, { ok: true });
    if (req.method !== "POST" || req.url !== "/servers/vultr") {
      res.writeHead(404);
      return res.end();
    }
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
    req.on("end", async () => {
      if (aborted) return;
      try {
        const body = Buffer.concat(chunks).toString("utf8");
        if (!verify(key, req.headers["cloudfactory-signature"], body)) return json(res, 401, { error: "The signature is not correct." });
        let request;
        try {
          request = JSON.parse(body);
        } catch {
          return json(res, 400, { error: "The body is not JSON." });
        }
        if (request === null || typeof request !== "object" || typeof request.id !== "string" || !request.id) return json(res, 400, { error: "The body is not a request of the panel." });
        if (request.contract !== CONTRACT) return json(res, 400, { error: `The plugin does not know the contract ${String(request.contract).slice(0, 40)}.` });
        // The panel sends each request one time. A copy of a request is not from the panel.
        const state = remember(request.id);
        if (state === "duplicate") return json(res, 409, { error: "The plugin got this request before." });
        if (state === "full") return json(res, 503, { error: "The plugin is busy. Try again shortly." });
        try {
          json(res, 200, await handle(request, { base: options.base ?? base, fetch: options.fetch, timeout: options.timeout }));
        } catch (error) {
          if (error instanceof ProviderError) return json(res, error.status, { error: redact(error.message, request).slice(0, MAX_ERROR) });
          // Only the message: the error object and the request can have the key or the user data.
          console.error(`The plugin had an error: ${redact(error?.message ?? error, request)}`);
          json(res, 500, { error: "The plugin had an error. Look at its log." });
        }
      } catch (error) {
        console.error(`The plugin had an error: ${error?.message ?? error}`);
        if (!res.headersSent) json(res, 500, { error: "The plugin had an error. Look at its log." });
      }
    });
  });
}

if (import.meta.url === `file://${process.argv[1]}`) {
  if (!secret) {
    console.error("Set CF_WEBHOOK_SECRET to the webhook secret that the panel gave at the install.");
    process.exit(1);
  }
  const srv = server().listen(Number(process.env.PORT ?? 8080));
  const shutdown = () => {
    srv.close(() => process.exit(0));
    setTimeout(() => process.exit(0), 5000).unref();
  };
  process.on("SIGTERM", shutdown);
  process.on("SIGINT", shutdown);
}
