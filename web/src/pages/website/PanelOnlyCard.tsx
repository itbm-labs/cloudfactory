import { Link } from "react-router-dom";
import { useAction, useLoad, useStore } from "../../api/hooks";
import { ACCESS_JOB_TITLES, readAccess, setPanelOnly, signOutAllUsers } from "../../api/panelOnly";
import type { Website } from "../../api/types";
import { Card, ConfirmButton, FormError, JobRow, Status } from "../../components/ui";
import { jobActive } from "../../lib/labels";

/**
 * The panel-only mode of a website (docs/edge.md#panel-users-only). The edge proxy lets a visitor
 * in only after a sign-in to the panel, for example for an intranet or a website that is not
 * ready. Only a public website has the mode.
 */
export function PanelOnlyCard({ website }: { website: Website }) {
  const state = useStore();
  const id = website.id;
  const load = useLoad(() => readAccess(id), [id]);
  const save = useAction((panelOnly: boolean) => setPanelOnly(id, panelOnly).then(load.set));
  const signOut = useAction(() => signOutAllUsers(id));
  if (website.kind !== "public") return null;
  if (!load.data) {
    return (
      <Card title="Panel users only">
        <div className="card-body">{load.error ? <FormError error={load.error} /> : <p className="muted">Loading…</p>}</div>
      </Card>
    );
  }
  const on = load.data.panelOnly;
  const last = state.jobs.find((j) => j.websiteId === id && ACCESS_JOB_TITLES.includes(j.title));
  const suspended = state.customers.find((c) => c.id === website.customerId)?.suspended ?? false;
  const busy = save.busy || signOut.busy || suspended;

  return (
    <Card title="Panel users only" actions={on ? <Status tone="warning">On</Status> : <Status tone="neutral">Off</Status>}>
      <div className="card-body">
        <FormError error={save.error ?? signOut.error} />
        <p className="muted" style={{ marginBottom: 10 }}>
          {on
            ? "Only the users of the panel who can see this website can open it. The edge proxy sends each other visitor to the sign-in page of the panel."
            : "Let only the users of the panel who can see this website open it, for example for an intranet or a website that is not ready. The website does not restart."}
        </p>
        <ul className="list muted small">
          <li>A user opens the website from the panel, and stays signed in to the website for 12 hours.</li>
          <li>The edge proxy keeps no pages of the website in the page cache.</li>
          <li>Search engines, uptime checks and other programs get a redirect to the panel (302).</li>
        </ul>
        {last && (jobActive(last) || last.state === "failed") && <ul className="job-list" style={{ marginTop: 12 }}><JobRow job={last} /></ul>}
        <div style={{ display: "flex", flexWrap: "wrap", gap: 8, marginTop: 14 }}>
          {on ? (
            <>
              <Link className="btn btn-primary" to={`/websites/${encodeURIComponent(id)}/open`} target="_blank" rel="noopener">Open the website</Link>
              <ConfirmButton
                title="Sign out all users"
                message="Each user must open the website from the panel again. The users stay signed in to the panel."
                confirm="Sign out all users"
                disabled={busy}
                onConfirm={() => signOut.run()}
              >
                {signOut.busy ? "Signing out…" : "Sign out all users"}
              </ConfirmButton>
              <ConfirmButton
                title="Allow all visitors"
                message={<>All visitors can open <strong>{website.name}</strong> again, with no sign-in to the panel.</>}
                confirm="Allow all visitors"
                disabled={busy}
                onConfirm={() => save.run(false)}
              >
                Allow all visitors
              </ConfirmButton>
            </>
          ) : (
            <ConfirmButton
              className="btn btn-primary"
              danger={false}
              title="Allow only panel users"
              message={<>Visitors of <strong>{website.name}</strong> must sign in to the panel first. Search engines and uptime checks cannot open the website.</>}
              confirm="Allow only panel users"
              disabled={busy}
              onConfirm={() => save.run(true)}
            >
              {save.busy ? "Saving…" : "Allow only panel users"}
            </ConfirmButton>
          )}
        </div>
        {suspended && <p className="muted small" style={{ marginTop: 10 }}>The customer is suspended. Lift the suspension before you change who can open the website.</p>}
      </div>
    </Card>
  );
}
