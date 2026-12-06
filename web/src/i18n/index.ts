// The translations of the web panel (docs/translations.md).
//
// - The key of a text is the English text, in the ICU message format: "Sign in with {name}",
//   "{count, plural, one {# server} other {# servers}}". English has no catalogue.
// - Each source file has its own catalogue in each language: web/src/locales/<language>/<file
//   name>.json. Thus two pull requests that translate two files do not change the same file.
// - A text that a catalogue does not have shows in English.

import i18n from "i18next";
import ICU from "i18next-icu";
import { initReactI18next, useTranslation } from "react-i18next";

export interface Language {
  /** The language tag (BCP 47), as the API keeps it. */
  tag: string;
  /** The name of the language, in the language. */
  name: string;
}

/** The languages of the panel. The API accepts the same tags (InterfacePreferences::LOCALES). */
export const LANGUAGES: readonly Language[] = [
  { tag: "de", name: "Deutsch" },
  { tag: "en", name: "English" },
];

/** The language of the keys. */
export const SOURCE = "en";

/** The language of the page for each tag. English is British English (NFR-09). */
const PAGE_LANG: Record<string, string> = { en: "en-GB" };

/** The lang attribute of an English text, for example a text that the API sends. */
export const ENGLISH = PAGE_LANG[SOURCE];

const CATALOGUES = import.meta.glob<Record<string, string>>("../locales/*/*.json", { import: "default" });

void i18n
  .use(ICU)
  .use(initReactI18next)
  .init({
    lng: SOURCE,
    fallbackLng: false,
    resources: {},
    initAsync: false,
    keySeparator: false,
    nsSeparator: false,
    // An empty text in a catalogue is not translated yet: the panel shows the English text.
    returnEmptyString: false,
    // React escapes the values.
    interpolation: { escapeValue: false },
    // The panel shows English until the catalogues load. It does not wait with a blank page.
    react: { useSuspense: false },
  });

export function isLanguage(tag: unknown): tag is string {
  return typeof tag === "string" && LANGUAGES.some((l) => l.tag === tag);
}

/** The first value that is a language of the panel, else English. */
export function languageOf(...values: unknown[]): string {
  return values.find(isLanguage) ?? SOURCE;
}

/** The first language of the browser that the panel has, or null. */
export function browserLanguage(): string | null {
  const tags = typeof navigator === "undefined" ? [] : navigator.languages?.length ? navigator.languages : [navigator.language];
  for (const tag of tags) {
    const primary = tag?.toLowerCase().split("-")[0];
    if (isLanguage(primary)) return primary;
  }
  return null;
}

const loaded = new Set<string>([SOURCE]);
let requested = 0;

/** Loads the catalogues of the language, and then shows the panel in the language. */
export async function setLanguage(tag: string): Promise<void> {
  const turn = ++requested;
  const lang = languageOf(tag);
  if (!loaded.has(lang)) {
    const files = Object.entries(CATALOGUES).filter(([path]) => path.split("/")[2] === lang);
    const bundles = await Promise.all(files.map(async ([path, load]) => [path.split("/")[3].replace(/\.json$/, ""), await load()] as const));
    for (const [ns, texts] of bundles) i18n.addResourceBundle(lang, ns, texts, true, true);
    loaded.add(lang);
  }
  // A later call wins, also when its catalogues loaded first.
  if (turn !== requested) return;
  await i18n.changeLanguage(lang);
}

/**
 * The lang attribute of a translated part of the page. <html> keeps lang="en-GB", because most
 * pages are not translated yet (docs/translations.md).
 */
export function usePageLang(): string {
  const { i18n: current } = useTranslation();
  return PAGE_LANG[current.language] ?? current.language;
}

/** The translate function of a source file. "ns" is the name of the file, for example "Layout". */
export function useT(ns: string) {
  return useTranslation(ns).t;
}

export { i18n };
export { Trans } from "react-i18next";
