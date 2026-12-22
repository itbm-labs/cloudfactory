import type { ReactNode } from "react";
import { useStore } from "../api/hooks";
import type { ApiError } from "../api/store";
import type { LoadPart, State } from "../api/types";

// The messages for one list or one card. The pages are in English, so these texts are too.
// The message at the top of each page is in LoadFailures.tsx.

/** True when the panel has no data for a part, because its request failed. "id" is the website of the part. */
export const notLoaded = (state: State, part: LoadPart, id?: string) =>
  state.loadFailures.some((f) => f.part === part && !f.kept && (id === undefined || f.id === id));

/** The text of an empty list: the children, or a message when the request of the list failed. */
export function NoRows({ part, id, children }: { part: LoadPart; id?: string; children: ReactNode }) {
  return notLoaded(useStore(), part, id) ? <NotLoaded /> : <>{children}</>;
}

export function NotLoaded() {
  return <span className="text-danger">The panel could not load this list.</span>;
}

/**
 * The error of data that a card or a dialog loads itself, where the page has no other sign that
 * the data is missing. A user with no access to the data (status 403) gets no message.
 */
export function LoadError({ what, error }: { what: string; error: ApiError | null }) {
  if (!error || error.status === 403) return null;
  return (
    <div className="alert alert-danger mt" role="alert">
      <p><strong>The panel could not load {what}.</strong> {error.message}</p>
    </div>
  );
}
