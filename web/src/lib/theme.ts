// The theme of the web panel (docs/interface.md). Each user chooses System, Light or Dark. The
// brand gives the default. Before the sign-in, the panel uses the choice that this browser
// keeps, else the default of the brand of the domain.

export type ThemeChoice = "system" | "light" | "dark";

/** The colours that the panel shows. "system" becomes one of them. */
export type Scheme = "light" | "dark";

export const THEME_CHOICES: readonly ThemeChoice[] = ["system", "light", "dark"];

/**
 * The key of the copy of the choice in the browser. public/theme.js reads it before the page
 * shows, so that a dark page does not show light first.
 */
export const THEME_KEY = "cloudfactory.theme";

/**
 * The key of the copy of the default theme of the brand of the domain. public/theme.js uses it
 * when the browser has no copy of the choice, for example before the first sign-in.
 */
export const BRAND_THEME_KEY = "cloudfactory.brand-theme";

/**
 * The surfaces of the dark theme in styles/app.css. The colours of a brand in the dark theme
 * must be easy to read on them (Brand.tsx). A test checks that the values agree with app.css.
 */
export const DARK = { bg: "#0e131b", surface: "#161c26", surfaceMuted: "#1e2532" } as const;

export function isThemeChoice(value: unknown): value is ThemeChoice {
  return typeof value === "string" && (THEME_CHOICES as readonly string[]).includes(value);
}

/** The choice that the panel uses: the first value that is a theme, else System. */
export function themeChoice(...values: unknown[]): ThemeChoice {
  return values.find(isThemeChoice) ?? "system";
}

export function resolveScheme(choice: ThemeChoice, systemDark: boolean): Scheme {
  if (choice === "system") return systemDark ? "dark" : "light";
  return choice;
}

const QUERY = "(prefers-color-scheme: dark)";

/** The setting of the device. A browser with no setting gives light. */
export function systemPrefersDark(): boolean {
  try {
    return typeof window.matchMedia === "function" && window.matchMedia(QUERY).matches;
  } catch {
    return false;
  }
}

/** Calls the function when the setting of the device changes. Gives the function that stops it. */
export function onSystemSchemeChange(listener: () => void): () => void {
  if (typeof window.matchMedia !== "function") return () => {};
  const query = window.matchMedia(QUERY);
  query.addEventListener?.("change", listener);
  return () => query.removeEventListener?.("change", listener);
}

/** The choice that this browser keeps, or null. The browser can refuse to keep data. */
export function readStoredTheme(key = THEME_KEY): ThemeChoice | null {
  try {
    const value = window.localStorage.getItem(key);
    return isThemeChoice(value) ? value : null;
  } catch {
    return null;
  }
}

export function storeTheme(choice: ThemeChoice, key = THEME_KEY): void {
  try {
    window.localStorage.setItem(key, choice);
  } catch {
    // The browser keeps no data. The page can then show light for a moment before it loads.
  }
}

/** Shows the page in the colours of the scheme (the block [data-theme="dark"] of app.css). */
export function applyScheme(scheme: Scheme): void {
  document.documentElement.dataset.theme = scheme;
}

// Colours. The formulas are those of WCAG 2.2.

function channels(hex: string): [number, number, number] {
  const n = parseInt(hex.slice(1), 16);
  return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
}

/** The relative luminance of a colour #rrggbb. */
export function luminance(hex: string): number {
  const [r, g, b] = channels(hex).map((c) => {
    const v = c / 255;
    return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** The contrast ratio of two colours, from 1 to 21. */
export function contrast(a: string, b: string): number {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (hi + 0.05) / (lo + 0.05);
}

/** Mixes two colours. An amount of 0 gives "from", and 1 gives "to". */
export function blend(from: string, to: string, amount: number): string {
  const a = channels(from);
  const b = channels(to);
  const hex = a.map((c, i) => Math.round(c + (b[i] - c) * amount).toString(16).padStart(2, "0"));
  return `#${hex.join("")}`;
}

/**
 * The first tint of the colour, from the colour to white, that has the contrast ratio with each
 * background. "keep" can stop the search: the last tint that "keep" accepts is the result.
 */
export function tintFor(colour: string, backgrounds: string[], ratio: number, keep: (tint: string) => boolean = () => true): string {
  let last = colour;
  for (let step = 0; step <= 50; step++) {
    const tint = blend(colour, "#ffffff", step / 50);
    if (!keep(tint)) return last;
    if (backgrounds.every((bg) => contrast(tint, bg) >= ratio)) return tint;
    last = tint;
  }
  return last;
}
