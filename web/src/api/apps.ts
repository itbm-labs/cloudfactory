// The apps of the app packs (docs/apps.md, cf-app/1). The panel installs an app, for example
// Joomla, in a new website. The pages load the catalogue when they open, so it is not in the
// state of the store.

import * as live from "./live";
import { ApiError } from "./store";

/** A value that the customer types for an app. The app gives the list ("fields"). */
export type AppField = "title" | "adminUser" | "adminEmail" | "locale" | "timezone";

/** A runtime of an app, with the versions that the panel has as an image. */
export interface AppRuntime {
  runtime: "frankenphp" | "apache-php-fpm" | "node" | "python";
  /** The name for people, for example "Apache + PHP-FPM". */
  label: string;
  /** The versions in the order of the manifest, each with the image of a new website. */
  versions: { version: string; imageId: string }[];
}

/**
 * An app of the catalogue (GET /v1/apps). The first runtime, the first version and the first
 * database are the defaults of the app.
 */
export interface AppEntry {
  slug: string;
  name: string;
  description: string | null;
  publisher: string;
  packVersion: string;
  /** The version of the app, for example "6.2.1". */
  version: string;
  /** Only the runtimes that have a version on this panel. */
  runtimes: AppRuntime[];
  /** The engines that the panel can make, and "none" ("No database"). */
  databases: { engine: string; name: string }[];
  fields: AppField[];
  /** The smallest memory limit and disk limit of the plan, in MiB. */
  minMemory: string | null;
  minDisk: string | null;
  /** The PHP extensions that the plan must include. */
  phpExtensions: string[];
  /** The path of the administration page of the app, for example "/administrator/". */
  adminPath: string;
  /** False when the panel has no version of a runtime of the app, or no engine of the app. */
  available: boolean;
}

export interface AppCatalogue {
  apps: AppEntry[];
  /**
   * The plan limit "apps" of the customer, and its websites with an app. Null for an
   * administrator with no customer.
   */
  limit: number | null;
  used: number | null;
}

/** The input "app" of a new website. Only the fields of the app have a value. */
export type AppInstall = { pack: string; engine: string } & Partial<Record<AppField, string>>;

/** The values of the form for a new app website. */
export type AppValues = { engine: string } & Record<AppField, string>;

/** The first administrator of a new app. The API gives the password one time. */
export interface AppAdmin {
  user: string | null;
  email: string | null;
  password: string;
  /** The administration page, for example "https://example.com/administrator/". */
  url: string;
}

/** The app of a website. */
export interface WebsiteApp {
  slug: string;
  name: string;
  /** The version of the app that the panel installed. */
  version: string;
  packVersion: string;
  /** "mariadb", "postgresql", "none" or the name of a database pack. */
  engine: string;
  /** "failed": the install stopped. The error has the cause. */
  status: "installing" | "ready" | "failed";
  error: string | null;
  /** True when the panel could not make the website, and Try again continues the install. */
  canContinue: boolean;
  adminUser: string | null;
  adminUrl: string;
}

/**
 * The catalogue of the apps and the plan values of a customer. With no customer, the API uses
 * the customer of the user.
 */
export async function listApps(customerId?: string): Promise<AppCatalogue> {
  try {
    const path = customerId ? `/apps?customerId=${encodeURIComponent(customerId)}` : "/apps";
    const r = await live.request<{ data: AppEntry[]; meta: { appsLimit: number | null; appsUsed: number | null } }>("GET", path);
    return { apps: r.data, limit: r.meta.appsLimit, used: r.meta.appsUsed };
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/** The time zone of the browser, or UTC. */
function browserTimeZone(): string {
  try {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC";
  } catch {
    return "UTC";
  }
}

export const emptyAppValues = (): AppValues => ({ engine: "", title: "", adminUser: "", adminEmail: "", locale: "en_GB", timezone: browserTimeZone() });

/** The selected engine, or the default engine of the app when the app does not have it. */
export const appEngine = (app: AppEntry, engine: string) => (app.databases.some((d) => d.engine === engine) ? engine : app.databases[0]?.engine ?? "none");

/** The IDs of the images of the app. The first is the default. */
export const appImageIds = (app: AppEntry) => app.runtimes.flatMap((r) => r.versions.map((v) => v.imageId));

/** The input "app" of a new website: the pack, the engine and the values of the fields of the app. */
export function appInstallInput(app: AppEntry, values: AppValues): AppInstall {
  const input: AppInstall = { pack: app.slug, engine: appEngine(app, values.engine) };
  for (const field of app.fields) input[field] = values[field].trim();
  return input;
}
