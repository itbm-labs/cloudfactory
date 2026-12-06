// @vitest-environment jsdom
import { IntlMessageFormat } from "intl-messageformat";
import { afterEach, describe, expect, it, vi } from "vitest";
import migrated from "./migrated.txt?raw";
import { LANGUAGES, SOURCE, browserLanguage, i18n, languageOf, setLanguage } from "./index";

afterEach(async () => {
  await setLanguage(SOURCE);
  vi.unstubAllGlobals();
});

const SOURCES = import.meta.glob<string>(["../**/*.ts", "../**/*.tsx", "!../**/*.test.ts", "!../**/*.test.tsx"], { query: "?raw", import: "default", eager: true });
const CATALOGUES = import.meta.glob<Record<string, string>>("../locales/*/*.json", { import: "default", eager: true });

/** The source file of a catalogue: the file with the name of the catalogue. */
function sourceOf(ns: string): [string, string] | undefined {
  return Object.entries(SOURCES).find(([path]) => /([^/]+)\.tsx?$/.exec(path)?.[1] === ns);
}

/** The arguments and the tags of a text, for example ["argument:name", "plural:count", "tag:strong"]. */
function placeholders(text: string, lang: string): string[] {
  const kinds: Record<number, string> = { 1: "argument", 2: "number", 3: "date", 4: "time", 5: "select", 6: "plural", 8: "tag" };
  const found = new Set<string>();
  const walk = (elements: unknown[]) => {
    for (const e of elements as { type: number; value?: string; options?: Record<string, { value: unknown[] }>; children?: unknown[] }[]) {
      if (kinds[e.type]) found.add(`${kinds[e.type]}:${e.value}`);
      for (const option of Object.values(e.options ?? {})) walk(option.value);
      walk(e.children ?? []);
    }
  };
  walk(new IntlMessageFormat(text, lang).getAst());
  return [...found].sort();
}

const byKey = (a: string, b: string) => (a.toLowerCase() < b.toLowerCase() ? -1 : a.toLowerCase() > b.toLowerCase() ? 1 : 0);

describe("the catalogues", () => {
  for (const [path, texts] of Object.entries(CATALOGUES)) {
    const [, , lang, file] = path.split("/");
    const ns = file.replace(/\.json$/, "");

    it(`${lang}/${file} is a catalogue of a language and of a source file`, () => {
      expect(LANGUAGES.map((l) => l.tag).filter((t) => t !== SOURCE)).toContain(lang);
      expect(sourceOf(ns), `No source file has the name ${ns}`).toBeDefined();
    });

    it(`${lang}/${file} has only the texts of its source file, in alphabetical order`, () => {
      const source = sourceOf(ns)?.[1] ?? "";
      // The source has each text as a string, in double quotes.
      expect(Object.keys(texts).filter((key) => !source.includes(JSON.stringify(key)))).toEqual([]);
      expect(Object.keys(texts)).toEqual([...Object.keys(texts)].sort(byKey));
    });

    it(`${lang}/${file} keeps the arguments and the tags of each text`, () => {
      for (const [key, text] of Object.entries(texts)) {
        expect(placeholders(text, lang), `"${key}"`).toEqual(placeholders(key, SOURCE));
      }
    });
  }
});

describe("the files that use translations (migrated.txt)", () => {
  const files = migrated.trim().split("\n");

  it("are in alphabetical order, one on each line", () => {
    expect(files).toEqual([...files].sort());
  });

  it.each(files)("%s has no text that is not translated", (file) => {
    const source = SOURCES[`../${file.replace(/^src\//, "")}`];
    expect(source, `${file} does not exist`).toBeDefined();
    const problems = [
      // Text between two JSX tags, for example <p>Sign in</p>.
      ...(source.match(/(?<=[\w"'}/<]>)[ \t]*[A-Za-z][^<>{}\n]*[A-Za-z][^<>{}\n]*(?=<|\{)/g) ?? []),
      // A line of text in a JSX block.
      ...(source.match(/^[ \t]+[A-Z][a-z]+( [A-Za-z,.'’-]+)+[.?!:]?[ \t]*$/gm) ?? []),
      // A text in an attribute that the person reads.
      ...(source.match(/\b(aria-label|alt|hint|label|placeholder|title)="[^"]*[A-Za-z][^"]*"/g) ?? []),
    ];
    expect(problems.map((p) => p.trim()), "Use t() from web/src/i18n for each text").toEqual([]);
  });
});

describe("the language", () => {
  it("shows the English text when a catalogue does not have it, with the ICU format", () => {
    expect(i18n.t("{count, plural, one {# server} other {# servers}}", { ns: "Layout", count: 1 })).toBe("1 server");
    expect(i18n.t("{count, plural, one {# server} other {# servers}}", { ns: "Layout", count: 3 })).toBe("3 servers");
  });

  it("uses the last language that the panel asked for, also when the catalogues load later", async () => {
    await Promise.all([setLanguage("de"), setLanguage("en")]);
    expect(i18n.language).toBe("en");
  });

  it("loads the catalogues of a language", async () => {
    document.documentElement.lang = "en-GB";
    await setLanguage("de");
    expect(i18n.t("Settings", { ns: "roles" })).toBe("Einstellungen");
    expect(i18n.t("A text with no translation", { ns: "roles" })).toBe("A text with no translation");
    // Most pages are in English, so the page keeps its language. The translated parts have their
    // own lang attribute.
    expect(document.documentElement.lang).toBe("en-GB");
    await setLanguage("en");
    expect(i18n.t("Settings", { ns: "roles" })).toBe("Settings");
  });

  it("uses the first language of the browser that the panel has", () => {
    vi.stubGlobal("navigator", { languages: ["fr-FR", "de-AT", "en-GB"], language: "fr-FR" });
    expect(browserLanguage()).toBe("de");
    vi.stubGlobal("navigator", { languages: ["fr-FR"], language: "fr-FR" });
    expect(browserLanguage()).toBeNull();
    expect(languageOf(null, "xx", "de")).toBe("de");
    expect(languageOf(undefined)).toBe("en");
  });
});
