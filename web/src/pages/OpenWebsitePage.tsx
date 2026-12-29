import { useEffect, useRef, useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { useStore } from "../api/hooks";
import { openTicket } from "../api/panelOnly";
import type { ApiError } from "../api/store";
import { Topbar } from "../components/Layout";
import { Empty, FormError } from "../components/ui";

/** Sends the browser to the website. The tests replace it, because jsdom cannot leave the page. */
export const leave = { to: (url: string) => window.location.replace(url) };

/**
 * The sign-in page of a website for panel users only (docs/edge.md#panel-users-only). The edge
 * proxy sends a visitor with no access cookie here, with the address of the request in "to".
 * The panel gives a one-time ticket, and the browser goes back to the website at once.
 */
export function OpenWebsitePage() {
  const { id = "" } = useParams();
  const [search] = useSearchParams();
  const to = search.get("to");
  const website = useStore().websites.find((w) => w.id === id);
  const [error, setError] = useState<ApiError | null>(null);
  // Each ticket is for one time only: a second render of the same target does not ask for a second ticket.
  const asked = useRef<string | null>(null);

  useEffect(() => {
    const key = `${id}\0${to ?? ""}`;
    if (asked.current === key) return;
    asked.current = key;
    setError(null);
    let gone = false;
    openTicket(id, to).then(
      (url) => { if (!gone) leave.to(url); },
      (e: ApiError) => { if (!gone) setError(e); },
    );
    return () => { gone = true; };
  }, [id, to]);

  const name = website?.name ?? "the website";
  return (
    <>
      <Topbar />
      <main id="main" className="content" style={{ maxWidth: 640 }}>
        {!error ? (
          <Empty title={`Opening ${name}`}>
            <p className="muted" role="status">The panel signs you in to the website. The website opens in a moment.</p>
          </Empty>
        ) : (
          <Empty title={`You cannot open ${name}`}>
            <FormError error={error} />
            <p className="muted" style={{ marginTop: 12 }}>Your account must be able to see the website in the panel. Ask the owner of the website for access.</p>
            {website && <p style={{ marginTop: 8 }}><Link to={`/websites/${encodeURIComponent(id)}`}>Go to the website in the panel</Link></p>}
          </Empty>
        )}
      </main>
    </>
  );
}
