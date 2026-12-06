// White label: the brand that each person sees. The administrator sets the default brand.
// The customers of a reseller see only the brand of the reseller: its name, logo and colour.
// Before sign-in, the panel shows the brand of the domain that the browser opened.

import { useEffect, useSyncExternalStore } from "react";
import { useStore } from "../api/hooks";
import { useInterface } from "../api/interface";
import { signInBrand } from "../api/live";
import type { Brand } from "../api/types";
import { BRAND_THEME_KEY, DARK, applyScheme, blend, contrast, isThemeChoice, onSystemSchemeChange, readStoredTheme, resolveScheme, storeTheme, systemPrefersDark, themeChoice, tintFor, type Scheme } from "../lib/theme";

export function Logo() {
  return (
    <svg width="28" height="28" viewBox="0 0 32 32" aria-hidden="true">
      <path d="M8 19a5 5 0 0 1 1.2-9.8A6.5 6.5 0 0 1 21.6 9.6 4.8 4.8 0 0 1 24 19Z" fill="#fff" />
      <path d="M5 21h22v6H5z" fill="#5b8def" />
      <path d="M8 23h3v2H8zm5 0h3v2h-3zm5 0h3v2h-3z" fill="#0f1b33" />
    </svg>
  );
}

/** The built-in brand. The panel shows it until the API answers. */
export const BUILT_IN: Brand = { name: "Cloudfactory", colour: "#1d5fd6", logo: null, supportEmail: null, builtIn: true };

// The brand of the sign-in page. The panel reads it one time.
let publicBrand: Brand | null = null;
let asked = false;
const listeners = new Set<() => void>();

function readPublicBrand() {
  if (asked) return;
  asked = true;
  signInBrand()
    .then((b) => { publicBrand = b; })
    .catch(() => { asked = false; })
    .finally(() => listeners.forEach((l) => l()));
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => { listeners.delete(listener); };
}

/** The brand that the person sees: the brand of the user after sign-in, else the brand of the domain. */
export function useBrand(): Brand {
  const state = useStore();
  const shown = useSyncExternalStore(subscribe, () => publicBrand, () => publicBrand);
  const signedIn = state.session.signedIn && state.brand;
  useEffect(() => { if (!signedIn) readPublicBrand(); }, [signedIn]);
  return (signedIn ? state.brand : shown) ?? BUILT_IN;
}

/** Mixes a colour with white (amount 0 to 1) or, with a negative amount, with black. */
export function mix(hex: string, amount: number): string {
  const n = parseInt(hex.slice(1), 16);
  const target = amount >= 0 ? 255 : 0;
  const a = Math.abs(amount);
  const channel = (c: number) => Math.round(c + (target - c) * a).toString(16).padStart(2, "0");
  return `#${channel((n >> 16) & 255)}${channel((n >> 8) & 255)}${channel(n & 255)}`;
}

/**
 * The colours of the panel for a brand colour (the --primary tokens of styles/app.css).
 *
 * - Light: the colour of the brand. White text on it has a contrast of 4.5:1 or more (the API
 *   checks it), so the colour also has that contrast on a white page.
 * - Dark: the buttons get the first tint of the colour that has a contrast of 3:1 with the dark
 *   surface, and white text on the tint keeps 4.5:1. The links and the lines get the first tint
 *   that has 4.5:1 with the dark surfaces. Thus a dark brand colour stays easy to see.
 */
export function brandColours(colour: string, scheme: Scheme = "light"): Record<string, string> {
  if (scheme === "light") {
    return {
      "--primary": colour,
      "--primary-hover": mix(colour, -0.15),
      "--primary-text": colour,
      "--primary-text-hover": mix(colour, -0.15),
      "--primary-soft": mix(colour, 0.9),
      "--primary-border": mix(colour, 0.65),
    };
  }
  const fill = tintFor(colour, [DARK.surface], 3, (tint) => contrast(tint, "#ffffff") >= 4.5);
  const soft = blend(colour, DARK.surface, 0.82);
  const text = tintFor(colour, [DARK.surfaceMuted, soft], 4.5);
  return {
    "--primary": fill,
    "--primary-hover": mix(fill, -0.15),
    "--primary-text": text,
    "--primary-text-hover": blend(text, "#ffffff", 0.3),
    "--primary-soft": soft,
    "--primary-border": blend(colour, DARK.surface, 0.55),
  };
}

/** The setting of the device, light or dark. The value changes when the setting changes. */
function useSystemDark(): boolean {
  return useSyncExternalStore(onSystemSchemeChange, systemPrefersDark, () => false);
}

/**
 * The colours that the person sees (docs/interface.md). After the sign-in: the choice of the
 * user, else the default of the brand. Before the panel has the data of the user: the choice
 * that this browser keeps, else the default of the brand of the domain, else the copy of that
 * default.
 */
export function useScheme(): Scheme {
  const state = useStore();
  const brand = useBrand();
  const prefs = useInterface();
  const systemDark = useSystemDark();
  const known = state.session.signedIn && state.brand !== undefined;
  // Until GET /brand answers, the copy of the default of the brand of the domain.
  const choice = known ? themeChoice(prefs.theme, brand.theme) : themeChoice(readStoredTheme(), brand.theme, readStoredTheme(BRAND_THEME_KEY));
  useEffect(() => {
    if (known) storeTheme(choice);
    // The brand of the domain, after GET /brand: the built-in brand has no theme.
    else if (isThemeChoice(brand.theme)) storeTheme(brand.theme, BRAND_THEME_KEY);
  }, [known, choice, brand.theme]);
  return resolveScheme(choice, systemDark);
}

/** Applies the brand to the page: the theme, the colours, the title of the browser tab and the icon. */
export function BrandTheme() {
  const brand = useBrand();
  const scheme = useScheme();
  useEffect(() => {
    applyScheme(scheme);
    const root = document.documentElement;
    for (const [name, value] of Object.entries(brandColours(brand.colour, scheme))) root.style.setProperty(name, value);
  }, [brand.colour, scheme]);
  useEffect(() => {
    document.title = brand.name;
    const icon = document.querySelector<HTMLLinkElement>("link[rel='icon']");
    if (icon) {
      icon.href = brand.logo ?? "/favicon.svg";
      icon.type = brand.logo ? brand.logo.slice(5, brand.logo.indexOf(";")) : "image/svg+xml";
    }
  }, [brand.name, brand.logo]);
  return null;
}

/**
 * The logo and the name of the brand. "nav" is for the dark menu, "light" for a surface such as
 * the card of the sign-in page.
 */
export function BrandMark({ brand, tone = "nav" }: { brand: Brand; tone?: "nav" | "light" }) {
  if (brand.builtIn) {
    return (
      <>
        {tone === "nav" ? <Logo /> : <span style={{ background: "var(--nav-bg)", borderRadius: 8, padding: 4, display: "inline-flex" }}><Logo /></span>}
        <span aria-hidden="true" style={{ color: tone === "nav" ? "var(--nav-strong)" : "var(--text)" }}>cloudfactory<span>.io</span></span>
      </>
    );
  }
  return (
    <>
      {brand.logo
        ? <img className="brand-logo" src={brand.logo} alt="" />
        : <span className="brand-initial" aria-hidden="true" style={{ background: brand.colour }}>{brand.name.trim().charAt(0).toUpperCase() || "?"}</span>}
      <span className="brand-name" aria-hidden="true" style={{ color: tone === "nav" ? "var(--nav-strong)" : "var(--text)" }}>{brand.name}</span>
    </>
  );
}
