// The panel has one console for each role: an administrator console, a reseller console and
// an owner console. Each console has its own menu, its own first page, and only its own pages.

import type { Role, TeamRole, TokenScope } from "../api/types";
import type { NavIcon } from "../components/navIcons";

/** The first page of each console. */
export const HOME: Record<Role, string> = {
  administrator: "/overview",
  reseller: "/customers",
  owner: "/websites",
};

export const ROLE_LABEL: Record<Role, string> = {
  administrator: "Administrator",
  reseller: "Reseller",
  owner: "Website owner",
};

/** The team roles (docs/security.md#team-roles). The team page gives a description of each. */
export const TEAM_ROLE_LABEL: Record<TeamRole, string> = {
  collaborator: "Collaborator",
  manager: "Manager",
  operator: "Operator",
  support: "Support",
  viewer: "Viewer",
};

export interface NavEntry {
  to: string;
  label: string;
  /** The name of the icon (components/navIcons.tsx). */
  icon: NavIcon;
  /**
   * The area of the scopes of the page, for example "servers". A user opens the page only with
   * the read or the write scope of the area. No area: each user of the console opens it.
   */
  scope?: string;
}

export interface NavSection {
  /** No title: the links come first, with no heading. */
  title?: string;
  items: NavEntry[];
}

const hosting = (websites: string, jobs: string): NavEntry[] => [
  { to: "/websites", label: websites, icon: "websites", scope: "websites" },
  { to: "/projects", label: "Projects", icon: "projects", scope: "websites" },
  { to: "/files", label: "Files", icon: "files", scope: "websites" },
  { to: "/databases", label: "Databases", icon: "databases", scope: "databases" },
  { to: "/storage", label: "Storage", icon: "storage", scope: "storage" },
  { to: "/email", label: "Email", icon: "email", scope: "mail" },
  { to: "/dns", label: "DNS", icon: "dns", scope: "dns" },
  { to: "/certificates", label: "Certificates", icon: "certificates", scope: "websites" },
  { to: "/networks", label: "Private networks", icon: "networks", scope: "databases" },
  { to: "/backups", label: "Backups", icon: "backups", scope: "backups" },
  { to: "/apps", label: "Apps", icon: "apps", scope: "websites" },
  { to: "/container-images", label: "Container images", icon: "containerImages", scope: "websites" },
  { to: "/jobs", label: jobs, icon: "jobs" },
  { to: "/alerts", label: "Usage alerts", icon: "alerts", scope: "websites" },
  { to: "/uptime", label: "Uptime checks", icon: "uptime", scope: "websites" },
];

const account: NavSection = {
  title: "Account",
  items: [
    { to: "/account", label: "My account", icon: "account", scope: "customers" },
    { to: "/team", label: "Team", icon: "team", scope: "team" },
    { to: "/settings", label: "Settings", icon: "settings" },
  ],
};

/**
 * The menu of each console. Put one link on each line. A role can open a page only when the
 * page is in the menu of that role, or when the menus of all roles have it (canOpen).
 */
export const NAVIGATION: Record<Role, NavSection[]> = {
  administrator: [
    {
      items: [
        { to: "/overview", label: "Overview", icon: "overview" },
        { to: "/setup", label: "Finish setup", icon: "setup", scope: "servers" },
      ],
    },
    {
      title: "Platform",
      items: [
        { to: "/servers", label: "Servers", icon: "servers", scope: "servers" },
        { to: "/server-groups", label: "Server groups", icon: "serverGroups", scope: "servers" },
        { to: "/server-providers", label: "Server providers", icon: "serverProviders", scope: "servers" },
        { to: "/network", label: "Network", icon: "network", scope: "servers" },
        { to: "/updates", label: "Images and updates", icon: "updates", scope: "images" },
      ],
    },
    {
      title: "Customers",
      items: [
        { to: "/customers", label: "Customers", icon: "customers", scope: "customers" },
        { to: "/plans", label: "Plans", icon: "plans", scope: "customers" },
        { to: "/imports", label: "Imports", icon: "imports", scope: "websites" },
      ],
    },
    { title: "Hosting", items: hosting("Websites", "Jobs and activity") },
    {
      title: "Panel",
      items: [
        { to: "/packs", label: "Packs", icon: "packs", scope: "packs" },
        { to: "/plugins", label: "Plugins", icon: "plugins", scope: "plugins" },
        { to: "/team", label: "Team", icon: "team", scope: "team" },
        { to: "/settings", label: "Settings", icon: "settings" },
      ],
    },
  ],
  reseller: [
    {
      title: "Customers",
      items: [
        { to: "/customers", label: "Customers", icon: "customers", scope: "customers" },
        { to: "/plans", label: "Plans", icon: "plans", scope: "customers" },
        // White label: a reseller sets its brand. The administrator sets the default brand in Settings.
        { to: "/brand", label: "Brand", icon: "brand", scope: "customers" },
      ],
    },
    { title: "Hosting", items: hosting("Websites", "Jobs and activity") },
    account,
  ],
  owner: [
    { title: "Hosting", items: hosting("My websites", "Activity") },
    account,
  ],
};

const ROLES = Object.keys(NAVIGATION) as Role[];

/**
 * The pages that only some roles can open: each page that is not in the menus of all roles.
 * A page that is not in the list is for all roles.
 */
const ONLY: [prefix: string, roles: Role[]][] = (() => {
  const roles = new Map<string, Role[]>();
  for (const role of ROLES) {
    for (const section of NAVIGATION[role]) {
      for (const item of section.items) {
        const list = roles.get(item.to) ?? [];
        if (!list.includes(role)) roles.set(item.to, [...list, role]);
      }
    }
  }
  return [...roles].filter(([, list]) => list.length < ROLES.length);
})();

/** The address of a plugin page in the web panel. Each role can open it, when the plugin gives it the page. */
export const pluginPagePath = (pluginId: string, pageId: string) => `/plugin/${pluginId}/${pageId}`;

/**
 * True when a user with the role can open the page. With the scopes of the session, the page
 * also needs the scope of its menu link.
 */
/**
 * The pages of a member with a list of websites (users.limited_websites). The member cannot add
 * a website or see the pages of the whole account (EnsureWebsiteList in the API).
 */
const WEBSITE_LIST_PAGES = ["/backups", "/databases", "/files", "/jobs", "/alerts", "/settings", "/uptime", "/websites"];

export function canOpen(role: Role, path: string, scopes?: readonly TokenScope[], limitedWebsites = false): boolean {
  // Adversarial review, finding W1-03: the router ignores the case of the letters and reads
  // "%73" as "s". The check uses the same form of the path.
  let clean = path;
  try {
    clean = decodeURIComponent(path);
  } catch {
    // The path stays as it is.
  }
  clean = clean.toLowerCase().replace(/\/+$/, "") || "/";
  const under = (prefix: string) => clean === prefix || clean.startsWith(`${prefix}/`);
  const rule = ONLY.find(([prefix]) => under(prefix));
  if (rule && !rule[1].includes(role)) return false;
  if (limitedWebsites && (!WEBSITE_LIST_PAGES.some(under) || under("/websites/new"))) return false;
  const area = NAVIGATION[role].flatMap((section) => section.items).find((item) => under(item.to))?.scope;
  return !scopes || !area || scopes.includes(`${area}:read` as TokenScope) || scopes.includes(`${area}:write` as TokenScope);
}
