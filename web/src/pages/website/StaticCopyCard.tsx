import { useEffect, useRef } from "react";
import { Link } from "react-router-dom";
import { useAction, useLoad, useStore } from "../../api/hooks";
import { publishStaticCopy, readStaticCopy, setServing, STATIC_JOB_TITLES } from "../../api/staticCopy";
import type { Website } from "../../api/types";
import { Card, ConfirmButton, FormError, JobRow, Status } from "../../components/ui";
import { relativeTime } from "../../lib/format";
import { jobActive } from "../../lib/labels";

/**
 * The static copy of a WordPress site (docs/edge.md#static-copy). Staatic makes the copy in the
 * container of the website. The edge proxy gives the copy to the visitors with no PHP, and a user
 * of the panel opens WordPress from the panel.
 */
export function StaticCopyCard({ website }: { website: Website }) {
  const state = useStore();
  const id = website.id;
  const load = useLoad(() => readStaticCopy(id), [id]);
  const serve = useAction((serving: boolean) => setServing(id, serving).then(load.set));
  const publish = useAction(() => publishStaticCopy(id));
  const last = state.jobs.find((j) => j.websiteId === id && STATIC_JOB_TITLES.includes(j.title));
  // A publication that is complete gives a new copy: read the copy again.
  const published = last?.title === "Publish static copy" && last.state === "succeeded" ? last.id : null;
  const seen = useRef(published);
  const { reload } = load;
  useEffect(() => {
    if (published && published !== seen.current) reload();
    seen.current = published;
  }, [published, reload]);
  if (website.kind !== "public") return null;
  if (!load.data) {
    return (
      <Card title="Static copy">
        <div className="card-body">{load.error ? <FormError error={load.error} /> : <p className="muted">Loading…</p>}</div>
      </Card>
    );
  }
  const { staticCopy, panelOnly } = load.data;
  const on = staticCopy.serving && !panelOnly && staticCopy.publishedAt !== null;
  const suspended = state.customers.find((c) => c.id === website.customerId)?.suspended ?? false;
  const publishing = !!last && last.title === "Publish static copy" && jobActive(last);
  const busy = serve.busy || publish.busy || publishing || suspended;
  const admin = `/websites/${encodeURIComponent(id)}/open?to=${encodeURIComponent(new URL("wp-admin/", staticCopy.destinationUrl).href)}`;

  return (
    <Card title="Static copy" actions={on ? <Status tone="success">Visitors get the copy</Status> : <Status tone="neutral">Off</Status>}>
      <div className="card-body">
        <FormError error={serve.error ?? publish.error} />
        <p className="muted" style={{ marginBottom: 10 }}>
          {on
            ? "The edge proxy gives the static copy to the visitors, with no PHP and from the page cache. Open WordPress from the panel to change the content."
            : "Staatic makes a static HTML copy of the website. The edge proxy can give the copy to the visitors with no PHP, so the website is faster and has fewer points of attack. Only the users of the panel then get WordPress."}
        </p>
        {panelOnly && (
          <div className="alert alert-info" role="status" style={{ marginBottom: 14 }}>
            <p>Only panel users can open this website, so the visitors do not get the copy. Allow all visitors on the Security tab first.</p>
          </div>
        )}
        <div className="alert alert-warning alert-stack" style={{ marginBottom: 14 }}>
          <p><strong>A static copy cannot do these things:</strong></p>
          <ul className="plain-list">
            <li>The comments of WordPress. Use a comment service that works in the browser.</li>
            <li>Forms that send to WordPress, for example contact forms. Use a form service.</li>
            <li>The search of WordPress. Use a search that works in the browser.</li>
            <li>Carts, accounts and other pages that are not the same for each visitor.</li>
          </ul>
          <p>The copy does not change when you change the content. Publish it again after each change.</p>
        </div>
        <p className="small" style={{ marginBottom: 10 }}>
          {staticCopy.publishedAt
            ? <>Last publication {relativeTime(staticCopy.publishedAt)}, with {staticCopy.files ?? 0} files. The links of the copy go to <code>{staticCopy.destinationUrl}</code>.</>
            : <>There is no copy yet. A publication can take some minutes for a large website.</>}
        </p>
        {last && (jobActive(last) || last.state === "failed") && <ul className="job-list" style={{ marginTop: 12 }}><JobRow job={last} /></ul>}
        <div style={{ display: "flex", flexWrap: "wrap", gap: 8, marginTop: 14 }}>
          <button className={on || !staticCopy.publishedAt ? "btn btn-primary" : "btn"} type="button" disabled={busy || website.status !== "running"} onClick={() => void publish.run()}>
            {publish.busy || publishing ? "Publishing…" : staticCopy.publishedAt ? "Publish again" : "Publish"}
          </button>
          {on ? (
            <>
              <Link className="btn" to={admin} target="_blank" rel="noopener">Open WordPress</Link>
              <ConfirmButton
                title="Serve WordPress"
                message={<>The visitors of <strong>{website.name}</strong> get WordPress again. The copy stays, and you can serve it again later.</>}
                confirm="Serve WordPress"
                disabled={busy}
                onConfirm={() => serve.run(false)}
              >
                Serve WordPress
              </ConfirmButton>
            </>
          ) : (
            <ConfirmButton
              className="btn btn-primary"
              danger={false}
              title="Serve the static copy"
              message={<>The visitors of <strong>{website.name}</strong> get the copy. Comments, forms and the search of WordPress stop for them. You open WordPress from the panel.</>}
              confirm="Serve the copy"
              disabled={busy || !staticCopy.publishedAt || panelOnly}
              onConfirm={() => serve.run(true)}
            >
              {serve.busy ? "Saving…" : "Serve the copy"}
            </ConfirmButton>
          )}
        </div>
        {website.status !== "running" && <p className="muted small" style={{ marginTop: 10 }}>The website does not run. Start it before you publish the copy.</p>}
        {suspended && <p className="muted small" style={{ marginTop: 10 }}>The customer is suspended. Lift the suspension before you change the static copy.</p>}
      </div>
    </Card>
  );
}
