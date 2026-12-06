// The menu of the user at the bottom of the main menu (docs/interface.md).

import { Check, EllipsisVertical, LogOut, Monitor, Moon, Sun } from "lucide-react";
import { useEffect, useId, useRef, useState, type KeyboardEvent, type ReactNode } from "react";
import { useNavigate } from "react-router-dom";
import { useAction, useStore } from "../api/hooks";
import { saveInterface, useInterface } from "../api/interface";
import { signOut } from "../api/store";
import { ENGLISH, LANGUAGES, usePageLang, useT } from "../i18n";
import { useDefaultLanguage, useLanguage } from "../i18n/Language";
import { THEME_CHOICES, themeChoice, type ThemeChoice } from "../lib/theme";
import { useBrand } from "./Brand";

// The keys of the texts in the catalogue of this file.
const THEME_LABEL: Record<ThemeChoice, string> = { system: "System", light: "Light", dark: "Dark" };

const THEME_ICON: Record<ThemeChoice, ReactNode> = {
  system: <Monitor size={16} aria-hidden="true" />,
  light: <Sun size={16} aria-hidden="true" />,
  dark: <Moon size={16} aria-hidden="true" />,
};

/** Moves the focus between the items of the menu with the arrow keys, Home and End. */
function moveFocus(e: KeyboardEvent<HTMLDivElement>) {
  const items = [...e.currentTarget.querySelectorAll<HTMLElement>("[role^='menuitem']")];
  const at = items.indexOf(document.activeElement as HTMLElement);
  const next = { ArrowDown: at + 1, ArrowUp: at - 1, Home: 0, End: items.length - 1 }[e.key];
  if (next === undefined || items.length === 0) return;
  e.preventDefault();
  items[(next + items.length) % items.length].focus();
}

export function UserMenu() {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  const button = useRef<HTMLButtonElement>(null);
  const navigate = useNavigate();
  const brand = useBrand();
  const prefs = useInterface();
  const save = useAction(saveInterface);
  // A support session cannot change the choices of the user (docs/interface.md#api).
  const support = Boolean(useStore().session.user.supportSession);
  const t = useT("UserMenu");
  const lang = usePageLang();
  const themeId = useId();
  const languageId = useId();
  const brandTheme = themeChoice(brand.theme);
  const theme = themeChoice(prefs.theme, brandTheme);
  const defaultLanguage = useDefaultLanguage();
  const language = useLanguage().tag;

  useEffect(() => {
    if (!open) return;
    const close = (e: MouseEvent) => !ref.current?.contains(e.target as Node) && setOpen(false);
    document.addEventListener("mousedown", close);
    // The focus goes to the selected theme. A support session has no themes: the first item.
    (ref.current?.querySelector<HTMLElement>("[aria-checked='true']") ?? ref.current?.querySelector<HTMLElement>("[role^='menuitem']"))?.focus();
    return () => document.removeEventListener("mousedown", close);
  }, [open]);

  const close = () => {
    setOpen(false);
    button.current?.focus();
  };

  return (
    <div
      className="user-menu"
      ref={ref}
      lang={lang}
      // The menu closes when the focus goes out of it, for example with Tab. A click that gives
      // the focus to nothing (Safari) has no relatedTarget: the mousedown listener closes the menu.
      onBlur={(e) => { if (e.relatedTarget && !ref.current?.contains(e.relatedTarget)) setOpen(false); }}
    >
      <button
        ref={button}
        type="button"
        className="btn btn-icon btn-ghost"
        style={{ color: "var(--nav-muted)" }}
        aria-label={t("User menu")}
        aria-haspopup="menu"
        aria-expanded={open}
        onClick={() => { save.clear(); setOpen((o) => !o); }}
      >
        <EllipsisVertical size={18} aria-hidden="true" />
      </button>
      {open && (
        <div
          className="user-menu-list"
          role="menu"
          aria-label={t("User menu")}
          onKeyDown={(e) => {
            // Escape closes only this menu. On a phone, Layout closes the main menu on Escape.
            if (e.key === "Escape") { e.preventDefault(); e.stopPropagation(); close(); return; }
            moveFocus(e);
          }}
        >
          {support ? <p className="user-menu-info">{t("A support session uses the theme and the language of the user. It cannot change them.")}</p> : <>
          <div role="group" aria-labelledby={themeId}>
            <p className="user-menu-title" id={themeId}>{t("Theme")}</p>
            {THEME_CHOICES.map((c) => (
              <button
                key={c}
                type="button"
                role="menuitemradio"
                aria-checked={c === theme}
                // The default of the brand removes the choice, so that the user follows the brand again.
                onClick={() => { if (c !== theme && !save.busy) void save.run({ theme: c === brandTheme ? null : c }); }}
              >
                {THEME_ICON[c]}
                <span className="user-menu-label">
                  {t(THEME_LABEL[c])}
                  {c === brandTheme && <span className="user-menu-note"> {t("(default)")}</span>}
                </span>
                {c === theme && <Check size={16} aria-hidden="true" />}
              </button>
            ))}
          </div>
          <div role="group" aria-labelledby={languageId}>
            <p className="user-menu-title" id={languageId}>{t("Language")}</p>
            {LANGUAGES.map((l) => (
              <button
                key={l.tag}
                type="button"
                role="menuitemradio"
                aria-checked={l.tag === language}
                // The default removes the choice, as for the theme.
                onClick={() => { if (l.tag !== language && !save.busy) void save.run({ locale: l.tag === defaultLanguage ? null : l.tag }); }}
              >
                <span className="user-menu-tag" aria-hidden="true">{l.tag}</span>
                <span className="user-menu-label">
                  {/* The name of the language is in the language. */}
                  <span lang={l.tag}>{l.name}</span>
                  {l.tag === defaultLanguage && <span className="user-menu-note"> {t("(default)")}</span>}
                </span>
                {l.tag === language && <Check size={16} aria-hidden="true" />}
              </button>
            ))}
          </div>
          {save.error && <p className="user-menu-error" role="alert" lang={ENGLISH}>{save.error.message}</p>}
          </>}
          <hr />
          <button
            type="button"
            role="menuitem"
            onClick={() => {
              signOut();
              navigate("/login");
            }}
          >
            <LogOut size={16} aria-hidden="true" />
            <span className="user-menu-label">{t("Sign out")}</span>
          </button>
        </div>
      )}
    </div>
  );
}
