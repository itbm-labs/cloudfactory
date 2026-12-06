// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from "vitest";
import themeScript from "../../public/theme.js?raw";
import css from "../styles/app.css?raw";
import { BUILT_IN, brandColours } from "../components/Brand";
import { BRAND_THEME_KEY, DARK, THEME_KEY, contrast, resolveScheme, themeChoice, tintFor } from "./theme";

afterEach(() => {
  localStorage.clear();
  document.documentElement.removeAttribute("data-theme");
  vi.unstubAllGlobals();
});

const LIGHT_BLOCK = ':root,\n[data-theme="light"] {';
const DARK_BLOCK = '[data-theme="dark"] {';

/** The text of the block that starts with the selector. */
function block(selector: string): string {
  const start = css.indexOf(selector);
  expect(start, `app.css has no block ${selector}`).toBeGreaterThanOrEqual(0);
  return css.slice(start, css.indexOf("\n}", start) + 2);
}

/** The value of each token in a block. */
function tokens(selector: string): Record<string, string> {
  return Object.fromEntries([...block(selector).matchAll(/(--[\w-]+):\s*([^;]+);/g)].map((m) => [m[1], m[2].trim()]));
}

/** The colours of the panel that pass the check of the API: white text on them has 4.5:1 or more. */
function brandColourSamples(): string[] {
  const steps = ["00", "33", "66", "99", "cc", "ff"];
  const all = steps.flatMap((r) => steps.flatMap((g) => steps.map((b) => `#${r}${g}${b}`)));
  return [...all, BUILT_IN.colour, "#0f766e", "#7c2d12", "#0f1b33", "#6d28d9", "#b91c1c"].filter((c) => contrast(c, "#ffffff") >= 4.5);
}

function runThemeScript() {
  new Function(themeScript)();
  return document.documentElement.dataset.theme;
}

function deviceDark(dark: boolean) {
  vi.stubGlobal("matchMedia", (query: string) => ({ matches: dark && query === "(prefers-color-scheme: dark)" }));
}

describe("the stylesheet", () => {
  it("has colours only in the blocks of the two themes", () => {
    const rest = css.replace(block(LIGHT_BLOCK), "").replace(block(DARK_BLOCK), "").replace(/\/\*[\s\S]*?\*\//g, "");
    const colours = rest.match(/#[0-9a-fA-F]{3,8}\b|\b(rgba?|hsla?)\(/g) ?? [];
    expect(colours, "Put each colour in a token of the two theme blocks of app.css").toEqual([]);
  });

  it("gives each colour token of the dark theme a value in the light theme", () => {
    const light = tokens(LIGHT_BLOCK);
    expect(Object.keys(tokens(DARK_BLOCK)).filter((t) => !(t in light))).toEqual([]);
  });

  it("has the dark surfaces of lib/theme.ts", () => {
    const dark = tokens(DARK_BLOCK);
    expect({ bg: dark["--bg"], surface: dark["--surface"], surfaceMuted: dark["--surface-muted"] }).toEqual(DARK);
  });

  it("has placeholder text that is easy to read in the two themes", () => {
    expect(css).toContain("::placeholder { color: var(--text-subtle); opacity: 1; }");
    for (const t of [tokens(LIGHT_BLOCK), tokens(DARK_BLOCK)]) {
      expect(contrast(t["--text-subtle"], t["--surface"])).toBeGreaterThanOrEqual(4.5);
    }
  });

  it("has field borders that are easy to see in the two themes (WCAG 1.4.11)", () => {
    for (const t of [tokens(LIGHT_BLOCK), tokens(DARK_BLOCK)]) {
      for (const bg of ["--surface", "--surface-muted", "--bg"]) {
        expect(contrast(t["--field-border"], t[bg]), `--field-border on ${bg}`).toBeGreaterThanOrEqual(3);
      }
    }
    expect(block(".input, .textarea, .field select {")).toContain("border: 1px solid var(--field-border);");
  });

  it("has the colours of the built-in brand in the two themes", () => {
    const pick = (t: Record<string, string>) => Object.fromEntries(Object.keys(brandColours(BUILT_IN.colour)).map((k) => [k, t[k]]));
    expect(pick(tokens(DARK_BLOCK))).toEqual(brandColours(BUILT_IN.colour, "dark"));
    expect(tokens(LIGHT_BLOCK)["--primary"]).toBe(BUILT_IN.colour);
  });
});

describe("the theme", () => {
  it("uses the first value that is a theme, else System", () => {
    expect(themeChoice(null, "dark")).toBe("dark");
    expect(themeChoice("light", "dark")).toBe("light");
    expect(themeChoice(undefined, "blue", null)).toBe("system");
  });

  it("follows the device for System", () => {
    expect(resolveScheme("system", true)).toBe("dark");
    expect(resolveScheme("system", false)).toBe("light");
    expect(resolveScheme("light", true)).toBe("light");
    expect(resolveScheme("dark", false)).toBe("dark");
  });

  it("shows the theme of the last visit before the page loads (public/theme.js)", () => {
    deviceDark(false);
    localStorage.setItem(THEME_KEY, "dark");
    expect(runThemeScript()).toBe("dark");
    localStorage.setItem(THEME_KEY, "light");
    deviceDark(true);
    expect(runThemeScript()).toBe("light");
    // System, or no value: the setting of the device.
    localStorage.setItem(THEME_KEY, "system");
    expect(runThemeScript()).toBe("dark");
    localStorage.removeItem(THEME_KEY);
    deviceDark(false);
    expect(runThemeScript()).toBe("light");
    // No choice in this browser: the copy of the default of the brand of the domain.
    localStorage.setItem(BRAND_THEME_KEY, "dark");
    expect(runThemeScript()).toBe("dark");
    // The choice System of the last user wins over the default of the brand.
    localStorage.setItem(THEME_KEY, "system");
    expect(runThemeScript()).toBe("light");
  });

  it("shows light when the browser has no setting and keeps no data", () => {
    vi.stubGlobal("matchMedia", undefined);
    vi.spyOn(Storage.prototype, "getItem").mockImplementation(() => { throw new Error("blocked"); });
    expect(runThemeScript()).toBe("light");
    vi.restoreAllMocks();
  });
});

describe("the colours of a brand in the dark theme", () => {
  it.each(brandColourSamples())("keep %s easy to read", (colour) => {
    const c = brandColours(colour, "dark");
    // Buttons: easy to see on the surface, with white text that is easy to read.
    expect(contrast(c["--primary"], DARK.surface)).toBeGreaterThanOrEqual(3);
    expect(contrast(c["--primary"], "#ffffff")).toBeGreaterThanOrEqual(4.5);
    // Links and text: easy to read on the surfaces and on the soft background of the brand.
    for (const bg of [DARK.bg, DARK.surface, DARK.surfaceMuted, c["--primary-soft"]]) {
      expect(contrast(c["--primary-text"], bg)).toBeGreaterThanOrEqual(4.5);
    }
  });

  it("does not change the colour in the light theme", () => {
    expect(brandColours("#0f766e")["--primary"]).toBe("#0f766e");
    expect(brandColours("#0f766e")["--primary-text"]).toBe("#0f766e");
  });

  it("stops at the last tint that the condition accepts", () => {
    expect(tintFor("#000000", ["#000000"], 21, (t) => t !== "#0a0a0a")).toBe("#050505");
  });
});
