import { useState } from "react";
import { CACHE_TIMES, purgeCache, readCache, setCache, type CacheAnswer, type CacheChange } from "../../api/cache";
import { useAction, useLoad, useStore } from "../../api/hooks";
import type { ApiError } from "../../api/store";
import type { Website } from "../../api/types";
import { Card, Empty, Field, FormError, JobRow, Status } from "../../components/ui";
import { jobActive, WEBSITE_KIND } from "../../lib/labels";

/** The titles of the jobs of the page cache (CacheController). */
const JOB_TITLES = ["Set page cache", "Turn off page cache", "Purge the page cache"];

/** The values in a text field: one on each line, or with commas or spaces between them. */
const valuesOf = (text: string) => text.split(/[\s,]+/).filter(Boolean);

/** The message of the API for the list of paths. A message for one path starts with that path. */
function excludeError(error: ApiError | null, values: string[]): string | undefined {
  const hit = Object.keys(error?.fields ?? {}).find((k) => k === "exclude" || k.startsWith("exclude."));
  if (!error || !hit) return undefined;
  const value = values[Number(hit.slice(8))];
  return hit !== "exclude" && value !== undefined ? `${value}: ${error.fields[hit]}` : error.fields[hit];
}

/** A time in words, for a time that the form does not offer. */
const timeLabel = (seconds: number) => CACHE_TIMES.find(([s]) => s === seconds)?.[1] ?? `${seconds} seconds`;

/**
 * The page cache of a website in the edge proxy. The edge proxy keeps the pages for visitors who
 * did not sign in, in the memory of the server. Only a public website has a page cache.
 */
export function CacheTab({ website }: { website: Website }) {
  const id = website.id;
  const load = useLoad(() => readCache(id), [id]);
  if (website.kind !== "public") {
    return (
      <Empty title="No page cache">
        <p>A {WEBSITE_KIND[website.kind].toLowerCase()} gets no requests from the internet, so the edge proxy does not keep its pages.</p>
      </Empty>
    );
  }
  if (!load.data) {
    return (
      <Card title="Page cache">
        <div className="card-body">{load.error ? <FormError error={load.error} /> : <p className="muted">Loading…</p>}</div>
      </Card>
    );
  }
  return (
    <div className="stack">
      <CacheForm key={JSON.stringify(load.data)} website={website} answer={load.data} onSaved={load.set} />
      <div className="grid-2">
        <BypassCard />
        <PurgeInfoCard />
      </div>
    </div>
  );
}

function CacheForm({ website, answer, onSaved }: { website: Website; answer: CacheAnswer; onSaved: (a: CacheAnswer) => void }) {
  const state = useStore();
  const id = website.id;
  const { cache, planAllows, panelOnly } = answer;
  const [ttl, setTtl] = useState(String(cache.ttlSeconds));
  const [exclude, setExclude] = useState(cache.exclude.join("\n"));
  const excludeValues = valuesOf(exclude);
  const save = useAction((change: CacheChange) => setCache(id, { ttlSeconds: Number(ttl), exclude: excludeValues, ...change }).then(onSaved));
  const purge = useAction(() => purgeCache(id));
  const last = state.jobs.find((j) => j.websiteId === id && JOB_TITLES.includes(j.title));
  const suspended = state.customers.find((c) => c.id === website.customerId)?.suspended ?? false;
  const enabled = cache.enabled && planAllows;
  const on = enabled && !panelOnly;
  const times = CACHE_TIMES.some(([s]) => s === cache.ttlSeconds) ? CACHE_TIMES : [...CACHE_TIMES, [cache.ttlSeconds, timeLabel(cache.ttlSeconds)] as [number, string]];
  const busy = save.busy || purge.busy || suspended;

  return (
    <Card title="Page cache" actions={on ? <Status tone="success">On</Status> : <Status tone="neutral">Off</Status>}>
      <form className="card-body" noValidate onSubmit={(e) => { e.preventDefault(); void save.run({}); }}>
        <FormError error={save.error ?? purge.error} shown={Object.keys(save.error?.fields ?? {}).filter((k) => k === "ttlSeconds" || k === "exclude" || k.startsWith("exclude."))} />
        <p className="muted" style={{ marginBottom: 14 }}>
          The edge proxy keeps the pages of the website in the memory of the server, and gives them to the visitors who did not sign in. The pages open faster, and the website does less work. The website does not restart.
        </p>
        {panelOnly && (
          <div className="alert alert-info" role="status" style={{ marginBottom: 14 }}>
            <p>Only panel users can open this website, so the edge proxy keeps no pages. The settings apply again when all visitors can open the website.</p>
          </div>
        )}
        {!planAllows && (
          <div className="alert alert-info" role="status" style={{ marginBottom: 14 }}>
            <p>The plan of this website has no page cache. {cache.enabled ? "The edge proxy does not keep the pages now." : "Ask your provider for a plan with a page cache."}</p>
          </div>
        )}
        <div className="form-row" style={{ gridTemplateColumns: "repeat(auto-fit, minmax(240px, 1fr))" }}>
          <Field label="Time in the cache" hint="After this time, the next visitor gets a new page from the website." error={save.error?.fields.ttlSeconds}>
            {(p) => (
              <select {...p} className="select" value={ttl} onChange={(e) => setTtl(e.target.value)}>
                {times.map(([s, label]) => <option key={s} value={s}>{label}</option>)}
              </select>
            )}
          </Field>
          <Field label="Paths that the cache does not keep" hint="One on each line, for example /members/. A path that ends with / includes all paths in it." error={excludeError(save.error, excludeValues)}>
            {(p) => <textarea {...p} className="textarea" rows={3} value={exclude} onChange={(e) => setExclude(e.target.value)} spellCheck={false} autoCapitalize="none" />}
          </Field>
        </div>
        {last && (jobActive(last) || last.state === "failed") && <ul className="job-list" style={{ marginTop: 12 }}><JobRow job={last} /></ul>}
        <div style={{ display: "flex", flexWrap: "wrap", gap: 8, marginTop: 14 }}>
          {enabled ? (
            <>
              <button type="submit" className="btn btn-primary" disabled={busy}>{save.busy ? "Saving…" : "Save changes"}</button>
              {on && <button type="button" className="btn" disabled={busy} onClick={() => void purge.run()}>{purge.busy ? "Purging…" : "Purge the cache"}</button>}
              <button type="button" className="btn" disabled={busy} onClick={() => void save.run({ enabled: false })}>Turn off page cache</button>
            </>
          ) : (
            <button type="button" className="btn btn-primary" disabled={busy || !planAllows} onClick={() => void save.run({ enabled: true })}>{save.busy ? "Saving…" : "Turn on page cache"}</button>
          )}
        </div>
        {suspended && <p className="muted small" style={{ marginTop: 10 }}>The customer is suspended. Lift the suspension before you change the page cache.</p>}
      </form>
    </Card>
  );
}

/** The requests that always go to the website (caddy.cacheHandler). */
function BypassCard() {
  return (
    <Card title="What the cache does not keep">
      <div className="card-body">
        <p className="muted" style={{ marginBottom: 10 }}>These requests always go to the website:</p>
        <ul className="list">
          <li>Requests that are not GET or HEAD, for example a form that a visitor sends.</li>
          <li>Visitors who signed in to WordPress, who have products in a WooCommerce cart, or who wrote a comment.</li>
          <li>The administration and the sign-in pages, the REST API, and the cart, checkout and account pages of WooCommerce.</li>
          <li>Requests with a password, for example to a password-protected path.</li>
          <li>Files that are not pages, for example images, style sheets and scripts.</li>
          <li>Answers that set a cookie or that forbid a cache, and answers larger than 512 KB.</li>
        </ul>
        <p className="muted small" style={{ marginTop: 12 }}>
          All visitors who did not sign in get the same page. If the website changes a page for each visitor, it must set a cookie or send the header Cache-Control: private. The header Cache-Status of each answer shows if the page came from the cache.
        </p>
      </div>
    </Card>
  );
}

/** When the edge proxy removes the pages of the website. */
function PurgeInfoCard() {
  return (
    <Card title="When the cache empties">
      <div className="card-body">
        <p className="muted" style={{ marginBottom: 10 }}>The edge proxy removes the pages of the website:</p>
        <ul className="list">
          <li>After each deploy, restore, import, WordPress update and WP-CLI command.</li>
          <li>In WordPress, when you publish or change a post, a page, a comment, a menu, the theme or a plugin. A must-use plugin of Cloudfactory sends the purge: wp-content/mu-plugins/cloudfactory-cache.php.</li>
          <li>When you change the settings of the cache, and at the start and the end of maintenance mode.</li>
          <li>When you click Purge the cache.</li>
        </ul>
        <p className="muted small" style={{ marginTop: 12 }}>
          The cache of the server uses at most one sixteenth of its memory, from 64 MB to 2 GB. When the cache is full, it removes the pages that the visitors use least. A CDN in front of the website keeps its own copies: purge the CDN too.
        </p>
      </div>
    </Card>
  );
}
