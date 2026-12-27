// The Cloudflare DNS plugin for Cloudfactory. It has no dependencies. Run it with Node.js 22:
//
//   CF_WEBHOOK_SECRET=whsec_... PORT=8080 node server.mjs
//
// The panel sends each operation of the contract cf-dns-provider/1 to /dns/cloudflare, with a
// signature. The plugin then calls the Cloudflare API with the API token of the DNS account.
// The plugin keeps no data. Refer to README.md and to docs/plugins.md#dns-providers.
import { createHmac, timingSafeEqual } from "node:crypto";
import { createServer } from "node:http";
import { handle, ProviderError } from "./cloudflare.mjs";

const secret = process.env.CF_WEBHOOK_SECRET ?? "";
const base = process.env.CLOUDFLARE_API ?? "https://api.cloudflare.com/client/v4";
// The free plan of Cloudflare accepts 200 changes in one batch. A paid plan accepts more.
const parsedBatchSize = Number(process.env.CLOUDFLARE_BATCH_SIZE ?? 200);
const batchSize = Number.isInteger(parsedBatchSize) && parsedBatchSize >= 1 && parsedBatchSize <= 1000 ? parsedBatchSize : 200;
// A zone of the panel has up to 1000 records. Each TXT record can have 2048 characters.
const MAX_BODY = 4 * 1024 * 1024;
const MAX_SEEN = 10000;
const SEEN_TTL_MS = 310_000;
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

/** Removes credentials from an error message before logging or returning to the panel. */
export function redact(text, request) {
  let out = String(text);
  for (const val of Object.values(request?.credentials ?? {})) {
    if (typeof val === "string") {
      const s = val.trim();
      if (s.length >= 8) out = out.split(s).join("[hidden]");
    }
  }
  return out;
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

function json(res, status, value) {
  res.writeHead(status, { "Content-Type": "application/json" });
  res.end(JSON.stringify(value));
}

export function server(options = {}) {
  const key = options.secret ?? secret;
  return createServer((req, res) => {
    if (req.method === "GET" && req.url === "/health") return json(res, 200, { ok: true });
    if (req.method !== "POST" || req.url !== "/dns/cloudflare") {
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
        if (request === null || typeof request !== "object" || typeof request.id !== "string" || !request.id) {
          return json(res, 400, { error: "The body is not a request of the panel." });
        }
        if (request.contract !== "cf-dns-provider/1") return json(res, 400, { error: `The plugin does not know the contract ${String(request.contract).slice(0, 40)}.` });
        // The panel sends each request one time. A copy of a request is not from the panel.
        const state = remember(request.id);
        if (state === "duplicate") return json(res, 409, { error: "The plugin got this request before." });
        if (state === "full") return json(res, 503, { error: "The plugin is busy. Try again shortly." });
        try {
          json(res, 200, await handle(request, { base: options.base ?? base, batchSize: options.batchSize ?? batchSize, fetch: options.fetch }));
        } catch (error) {
          if (error instanceof ProviderError) return json(res, error.status, { error: redact(error.message, request).slice(0, MAX_ERROR) });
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
