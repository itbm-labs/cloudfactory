// The theme and the language of the web panel that the user chooses (docs/interface.md). GET
// /me gives the choices of the user, and the store keeps them in "interface". A change in this
// browser applies at once, and the panel keeps it for the rest of the session: a load that
// started before the change cannot put back the old value.

import { useSyncExternalStore } from "react";
import type { ThemeChoice } from "../lib/theme";
import { useStore } from "./hooks";
import * as live from "./live";
import { ApiError, getState, subscribe as subscribeStore } from "./store";

/** The choices of the user. A null value means the default of the brand. */
export interface InterfacePreferences {
  theme: ThemeChoice | null;
  locale: string | null;
}

const NONE: InterfacePreferences = { theme: null, locale: null };

/** The choices that the user made in this browser, for the user who made them. */
let changed: { userId: string; prefs: InterfacePreferences } | null = null;
const listeners = new Set<() => void>();

function setChanged(next: typeof changed) {
  changed = next;
  listeners.forEach((l) => l());
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => { listeners.delete(listener); };
}

// A sign-out forgets the choices of the user.
subscribeStore(() => {
  if (changed && !getState().session.signedIn) setChanged(null);
});

/** The choices of the signed-in user. A user who is not signed in has no choices. */
export function useInterface(): InterfacePreferences {
  const state = useStore();
  const own = useSyncExternalStore(subscribe, () => changed, () => changed);
  if (!state.session.signedIn) return NONE;
  if (own && own.userId === state.session.user.id) return own.prefs;
  return state.interface ?? NONE;
}

/**
 * Changes the choices of the user. The page shows the change at once. When the API refuses it,
 * the page shows the earlier choices again and the promise gives the error. An answer that
 * comes after a sign-out does not change the page.
 */
export async function saveInterface(change: Partial<InterfacePreferences>): Promise<InterfacePreferences> {
  const state = getState();
  const userId = state.session.user.id;
  const before = changed && changed.userId === userId ? changed.prefs : state.interface ?? NONE;
  const keep = (prefs: InterfacePreferences) => {
    const now = getState().session;
    if (now.signedIn && now.user.id === userId) setChanged({ userId, prefs });
  };
  keep({ ...before, ...change });
  try {
    const saved = await live.request<InterfacePreferences>("PATCH", "/me/interface", change);
    keep(saved);
    return saved;
  } catch (e) {
    keep(before);
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}
