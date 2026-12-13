import { Bell, ChevronsUpDown, Menu, Search } from "lucide-react";
import { createContext, useContext, useEffect, useRef, useState, type ReactNode } from "react";
import { Link, NavLink, Outlet, useLocation } from "react-router-dom";
import { useStore } from "../api/hooks";
import { markNotificationsRead, setContext } from "../api/store";
import type { AccountContext, Tone } from "../api/types";
import { ENGLISH, i18n, usePageLang, useT } from "../i18n";
import { relativeTime } from "../lib/format";
import { jobActive } from "../lib/labels";
import { HOME, NAVIGATION, ROLE_LABEL, TEAM_ROLE_LABEL, canOpen, pluginPagePath, type NavSection } from "../lib/roles";
import { BrandMark, useBrand } from "./Brand";
import { CommandPalette } from "./CommandPalette";
import { CopyStartedModal } from "./CopyStartedModal";
import { NAV_ICONS } from "./navIcons";
import { SecurityNotices } from "./SecurityNotices";
import { SupportSessionBanner } from "../features/SupportSession";
import { Status } from "./ui";
import { UserMenu } from "./UserMenu";

interface LayoutState {
  openSearch: (placeholder?: string) => void;
  toggleNav: () => void;
}

const LayoutContext = createContext<LayoutState>({ openSearch: () => {}, toggleNav: () => {} });

// The keys of the texts in the catalogue of this file. Topbar and the command palette translate them.
const DEFAULT_PLACEHOLDER = "Search websites, domains and jobs";
/** The placeholder that the pages of the administrator give to Topbar. */
export const PLATFORM_PLACEHOLDER = "Search servers, images, customers and jobs";

// The built-in logo is in Brand.tsx, with the brand of the reseller or the administrator.
export { Logo } from "./Brand";

function ContextSwitcher() {
  const state = useStore();
  const t = useT("Layout");
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  const shown = state.contexts.find((c) => c.id === state.session.contextId) ?? state.contexts[0];

  useEffect(() => {
    if (!open) return;
    const close = (e: MouseEvent) => !ref.current?.contains(e.target as Node) && setOpen(false);
    document.addEventListener("mousedown", close);
    return () => document.removeEventListener("mousedown", close);
  }, [open]);
  if (!shown) return null;

  const summary = (c: AccountContext) => {
    if (c.role === "administrator") return t("Administrator · {servers, plural, one {# server} other {# servers}}", { servers: state.servers.length });
    const customer = state.customers.find((x) => x.id === c.id);
    const plan = state.plans.find((p) => p.id === customer?.planId);
    const count = state.websites.filter((w) => w.customerId === c.id).length;
    if (c.role === "reseller") {
      // Batch 3, issue 2: a reseller also manages the websites of its customers.
      const customers = state.customers.filter((x) => x.resellerId === c.id).map((x) => x.id);
      const all = state.websites.filter((w) => w.customerId === c.id || customers.includes(w.customerId)).length;
      return t("Reseller · {websites, plural, one {# website} other {# websites}} · {customers, plural, one {# customer} other {# customers}}", { websites: all, customers: customers.length });
    }
    return t("Website owner · {count} of {total, plural, one {# website} other {# websites}}", { count, total: plan?.websites ?? count });
  };
  // The panel gives the name of the context of the whole platform. The other names are names of customers.
  const name = (c: AccountContext) => (c.id === "platform" ? t("All customers") : c.name);

  return (
    <div className="context-switcher" ref={ref}>
      <button
        type="button"
        className="context-button"
        aria-haspopup="menu"
        aria-expanded={open}
        onClick={() => setOpen((o) => !o)}
      >
        <span>
          <span className="context-name">{name(shown)}</span>
          <span className="context-summary">{summary(shown)}</span>
        </span>
        <ChevronsUpDown size={16} aria-hidden="true" />
      </button>
      {open && (
        <ul className="context-menu" role="menu">
          {state.contexts.map((c) => (
            <li key={c.id} role="none">
              <button
                type="button"
                role="menuitemradio"
                aria-checked={c.id === shown.id}
                onClick={() => {
                  setContext(c.id);
                  setOpen(false);
                }}
              >
                <span className="context-name">{name(c)}</span>
                <span className="context-summary">{summary(c)}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

function Notifications() {
  const state = useStore();
  const t = useT("Layout");
  const lang = usePageLang();
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  const unread = state.notifications.filter((n) => !n.read).length;

  useEffect(() => {
    if (!open) return;
    const close = (e: MouseEvent) => !ref.current?.contains(e.target as Node) && setOpen(false);
    const esc = (e: KeyboardEvent) => e.key === "Escape" && setOpen(false);
    document.addEventListener("mousedown", close);
    document.addEventListener("keydown", esc);
    return () => {
      document.removeEventListener("mousedown", close);
      document.removeEventListener("keydown", esc);
    };
  }, [open]);

  return (
    <div className="notifications" ref={ref} lang={lang}>
      <button
        type="button"
        className="btn btn-icon bell"
        aria-label={unread ? t("Notifications, {unread} unread", { unread }) : t("Notifications")}
        aria-expanded={open}
        onClick={() => setOpen((o) => !o)}
      >
        <Bell size={18} aria-hidden="true" />
        {unread > 0 && <span className="dot" aria-hidden="true" />}
      </button>
      {open && (
        <div className="notifications-panel" role="dialog" aria-label={t("Notifications")}>
          <header>
            <h2>{t("Notifications")}</h2>
            <button type="button" className="btn btn-sm" onClick={markNotificationsRead} disabled={!unread}>{t("Mark all as read")}</button>
          </header>
          <ul>
            {state.notifications.slice(0, 12).map((n) => (
              <li key={n.id} className={n.read ? "" : "unread"}>
                <Link to={n.href ?? "/jobs"} onClick={() => setOpen(false)}>
                  <Status tone={n.tone}>{n.read ? t(TONE_LABEL[n.tone]) : t("New · {label}", { label: t(TONE_LABEL[n.tone]) })}</Status>
                  <span style={{ display: "block", marginTop: 4 }} lang={ENGLISH}>{n.text}</span>
                  <time dateTime={n.at} lang={ENGLISH}>{relativeTime(n.at)}</time>
                </Link>
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  );
}

const TONE_LABEL: Record<Tone, string> = { success: "Done", info: "Information", warning: "Warning", danger: "Problem", neutral: "Note" };

/** A count or a mark at the end of a link, for example the number of open setup items. */
function NavMark({ to }: { to: string }) {
  const state = useStore();
  const t = useT("Layout");
  if (to === "/updates" && (state.rollout?.state === "running" || state.rollout?.state === "paused")) {
    return <span className="count">1<span className="visually-hidden"> {t("in progress")}</span></span>;
  }
  if (to === "/alerts" && state.usageAlerts.length > 0) {
    return <span className="count">{state.usageAlerts.length}<span className="visually-hidden"> {t("open")}</span></span>;
  }
  if (to === "/setup" && state.setup && state.setup.open > 0) {
    return <span className="count">{state.setup.open}<span className="visually-hidden"> {t("open")}</span></span>;
  }
  // A dot, not a word: with a word, the name of the page does not fit on one line.
  if (to === "/jobs" && state.jobs.some(jobActive)) {
    return <span className="live" title={t("A job is in progress")} style={{ marginLeft: "auto", color: "var(--nav-live)" }}><span className="visually-hidden">{t("A job is in progress")}</span></span>;
  }
  return null;
}

function NavGroup({ section, index }: { section: NavSection; index: number }) {
  // The menu of each role is in lib/roles.ts, so its texts are in the catalogue "roles".
  const t = useT("roles");
  const id = `nav-${index}`;
  // A plugin gives the title of its page. The panel does not translate it.
  const pluginPages = new Set(useStore().pluginPages.map((p) => pluginPagePath(p.pluginId, p.id)));
  return (
    <>
      {section.title && <h2 className="nav-section" id={id}>{t(section.title)}</h2>}
      <ul className="nav-list" aria-labelledby={section.title ? id : undefined}>
        {section.items.map((item) => (
          <li key={item.to}>
            <NavLink to={item.to} className={({ isActive }) => `nav-link${isActive ? " active" : ""}`}>
              <span aria-hidden="true">{NAV_ICONS[item.icon]}</span>
              {pluginPages.has(item.to) ? item.label : t(item.label)}
              <NavMark to={item.to} />
            </NavLink>
          </li>
        ))}
      </ul>
    </>
  );
}

/** The pages of the plugins, in their own part of the menu. The API gives only the pages for the role. */
function pluginSection(pages: { pluginId: string; id: string; title: string }[]): NavSection[] {
  if (pages.length === 0) return [];
  return [{ title: "Plugins", items: pages.map((p) => ({ to: pluginPagePath(p.pluginId, p.id), label: p.title, icon: "plugins" as const })) }];
}

export function Layout() {
  const [palette, setPalette] = useState<string | null>(null);
  const [navOpen, setNavOpen] = useState(false);
  const location = useLocation();

  useEffect(() => setNavOpen(false), [location.pathname]);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === "k") {
        e.preventDefault();
        setPalette((p) => (p === null ? DEFAULT_PLACEHOLDER : null));
      }
      if (e.key === "Escape") setNavOpen(false);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);

  const state = useStore();
  const t = useT("Layout");
  const tRoles = useT("roles");
  const lang = usePageLang();
  const user = state.session.user;
  const initials = user.name.split(" ").map((p) => p[0]).join("");
  const brand = useBrand();

  return (
    <LayoutContext.Provider
      value={{ openSearch: (p) => setPalette(p ?? DEFAULT_PLACEHOLDER), toggleNav: () => setNavOpen((o) => !o) }}
    >
      <a className="skip-link" href="#main" lang={lang}>{t("Skip to content")}</a>
      <div className="app">
        <nav className={`sidebar${navOpen ? " open" : ""}`} aria-label={t("Main")} lang={lang}>
          <NavLink to={HOME[user.role]} className="brand">
            <BrandMark brand={brand} />
            <span className="visually-hidden">{t("{name} home", { name: brand.name })}</span>
          </NavLink>
          <ContextSwitcher />
          {/* Each role has its own menu. A setup that is complete needs no link. */}
          {[...NAVIGATION[user.role], ...pluginSection(state.pluginPages)]
            .map((section) => ({ ...section, items: section.items.filter((item) => (item.to !== "/setup" || (state.setup ? !state.setup.complete : false)) && canOpen(user.role, item.to, user.scopes, user.limitedWebsites)) }))
            .filter((section) => section.items.length > 0)
            .map((section, i) => <NavGroup key={section.title ?? i} section={section} index={i} />)}
          {/* White label: the customers of a reseller ask the reseller for help. */}
          {user.role !== "administrator" && brand.supportEmail && (
            <a className="sidebar-help" href={`mailto:${brand.supportEmail}`} title={brand.supportEmail}>{t("Get help by email")}</a>
          )}
          <div className="sidebar-user">
            <span className="avatar" aria-hidden="true">{initials}</span>
            <span style={{ flex: 1 }}>
              <span className="name" style={{ display: "block" }}>{user.name}</span>
              <span className="role">{tRoles(ROLE_LABEL[user.role])}{user.teamRole !== "manager" && ` · ${tRoles(TEAM_ROLE_LABEL[user.teamRole])}`}</span>
            </span>
            <UserMenu />
          </div>
        </nav>
        <div className="main">
          {state.session.loadError && (
            <div className="alert alert-warning load-error" role="status" lang={lang}>
              <p><strong>{t("The panel could not load new data.")}</strong> <span lang={ENGLISH}>{state.session.loadError}</span> {t("The pages show the data of the last good load. The panel tries again each 15 seconds.")}</p>
            </div>
          )}
          {state.session.user.role === "administrator" && <SecurityNotices />}
          <SupportSessionBanner />
          <Outlet />
        </div>
      </div>
      <CopyStartedModal />
      <CommandPalette open={palette !== null} placeholder={palette === null ? "" : t(palette)} placeholderLang={palette !== null && i18n.exists(palette, { ns: "Layout" }) ? lang : ENGLISH} onClose={() => setPalette(null)} />
    </LayoutContext.Provider>
  );
}

const isMac = typeof navigator !== "undefined" && /Mac|iPhone|iPad/.test(navigator.platform);

/** The bar at the top of each page: search, status and page actions. */
export function Topbar({ placeholder = DEFAULT_PLACEHOLDER, children, primary }: {
  placeholder?: string;
  /** Status items before the notifications button. */
  children?: ReactNode;
  /** The main page action, after the notifications button. */
  primary?: ReactNode;
}) {
  const { openSearch, toggleNav } = useContext(LayoutContext);
  const t = useT("Layout");
  const lang = usePageLang();
  // A page can give its own text, in English. The catalogue of this file does not have it. Then
  // the search button is in English, also its shortcut.
  const label = t(placeholder);
  const translated = i18n.exists(placeholder, { ns: "Layout" });
  const labelLang = translated ? lang : ENGLISH;
  const shortcut = isMac ? "⌘K" : translated ? t("Ctrl+K") : "Ctrl+K";
  const key = isMac ? "⌘K" : translated ? t("Ctrl K") : "Ctrl K";
  return (
    <header className="topbar">
      <button type="button" className="btn btn-icon menu-button" aria-label={t("Open menu")} onClick={toggleNav} lang={lang}>
        <Menu size={20} aria-hidden="true" />
      </button>
      <button type="button" className="search-button" onClick={() => openSearch(placeholder)} aria-label={`${label} (${shortcut})`} lang={labelLang}>
        <Search size={18} aria-hidden="true" />
        <span className="label">{label}</span>
        <kbd aria-hidden="true">{key}</kbd>
      </button>
      <div className="topbar-actions">
        {children}
        <Notifications />
        {primary}
      </div>
    </header>
  );
}
