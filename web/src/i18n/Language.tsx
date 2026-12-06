// The language that the person sees (docs/interface.md). App.tsx shows <PanelLanguage />.

import { useEffect } from "react";
import { useStore } from "../api/hooks";
import { useInterface } from "../api/interface";
import { useBrand } from "../components/Brand";
import { browserLanguage, isLanguage, languageOf, setLanguage } from "./index";

/** The key of the copy of the language in the browser, for the sign-in page. */
export const LANGUAGE_KEY = "cloudfactory.locale";

function readStoredLanguage(): string | null {
  try {
    const value = window.localStorage.getItem(LANGUAGE_KEY);
    return isLanguage(value) ? value : null;
  } catch {
    return null;
  }
}

function storeLanguage(tag: string): void {
  try {
    window.localStorage.setItem(LANGUAGE_KEY, tag);
  } catch {
    // The browser keeps no data. The sign-in page then uses the default of the brand.
  }
}

/** The default language of the brand: the language of the brand, else of the browser, else English. */
export function useDefaultLanguage(): string {
  return languageOf(useBrand().locale, browserLanguage());
}

/**
 * The language that the person sees. After the sign-in: the choice of the user, else the default.
 * Before the panel has the data of the user: the language that this browser keeps, else the
 * default of the brand of the domain.
 */
export function useLanguage(): { tag: string; known: boolean } {
  const state = useStore();
  const prefs = useInterface();
  const fallback = useDefaultLanguage();
  const known = state.session.signedIn && state.brand !== undefined;
  return { tag: languageOf(known ? prefs.locale : readStoredLanguage(), fallback), known };
}

/** Shows the panel in the language of the person. */
export function PanelLanguage() {
  const { tag, known } = useLanguage();
  useEffect(() => {
    void setLanguage(tag);
    if (known) storeLanguage(tag);
  }, [tag, known]);
  return null;
}
