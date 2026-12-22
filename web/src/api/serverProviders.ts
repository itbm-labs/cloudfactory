// Servers at cloud providers (docs/plugins.md#server-providers). A plugin offers each provider,
// for example Hetzner. An administrator adds an account with the credentials of the provider,
// and the panel creates new servers there with cloud-init. The pages load this data when they
// open, so it is not in the state of the store.

import { useLoad } from "./hooks";
import * as live from "./live";
import { ApiError, refresh } from "./store";
import type { ServerRole } from "./types";
import { bytes } from "../lib/format";

/** A field of the credentials of a provider, from the manifest of the plugin. */
export interface CredentialField {
  id: string;
  label: string;
  secret: boolean;
  optional: boolean;
  hint: string;
}

/** A provider that a plugin that is on offers now. */
export interface ServerProvider {
  pluginId: string;
  pluginName: string;
  id: string;
  name: string;
  credentials: CredentialField[];
}

export interface ServerProviderAccount {
  id: string;
  name: string;
  pluginId: string;
  provider: string;
  providerName: string;
  /** False when the plugin is off, or does not offer the provider now. */
  available: boolean;
  /** The name of the account at the provider, when the plugin gives it. */
  account: string | null;
  /** The values of the fields that are not secret. A secret field is null. */
  credentials: Record<string, string | null>;
  /** The servers that the panel made with the account, in all states. */
  servers: number;
  checkedAt: string | null;
  createdAt: string | null;
}

export interface AccountInput {
  name: string;
  pluginId: string;
  provider: string;
  credentials: Record<string, string>;
}

export type ServerArchitecture = "x86-64" | "arm64";

/** The operating systems that install.sh supports (JoinController::OPERATING_SYSTEMS). */
export type ServerImageOs = "debian-13" | "ubuntu-26.04";
export const OPERATING_SYSTEMS: readonly ServerImageOs[] = ["debian-13", "ubuntu-26.04"];

/** A price of a server type. A null location: all locations. */
export interface CataloguePrice {
  location: string | null;
  monthly: number;
  hourly: number | null;
}

export interface CatalogueServerType {
  id: string;
  name: string;
  cpus: number;
  memoryBytes: number;
  /** 0 when the provider does not give it. */
  diskBytes: number;
  architecture: ServerArchitecture;
  /** The IDs of the locations that offer the type. */
  locations: string[];
  prices: CataloguePrice[];
}

/** The choices of an account. The API keeps only the server types and images that Cloudfactory can use. */
export interface ServerCatalogue {
  currency: string | null;
  locations: { id: string; name: string; country: string | null }[];
  /** The lowest monthly price first. */
  serverTypes: CatalogueServerType[];
  images: { id: string; name: string; os: ServerImageOs; architectures: ServerArchitecture[] }[];
  sshKeys: { id: string; name: string; fingerprint: string | null }[];
}

export type ProviderServerState = "creating" | "joining" | "joined" | "failed";

/** The state of the machine at the provider. */
export type ProviderMachineState = "starting" | "running" | "off" | "removing" | "unknown";

export interface ServerPrice {
  monthly: number;
  hourly: number | null;
  currency: string | null;
}

/** A server that the panel made at a provider. The API never gives its join token or its user data. */
export interface ProviderServer {
  /** Also the reference of the server at the provider. */
  id: string;
  name: string;
  accountId: string;
  accountName: string | null;
  provider: string | null;
  providerName: string | null;
  /** True when the plugin of the account is on, so that the panel can delete the server at the provider. */
  available: boolean;
  location: string;
  locationName: string;
  serverType: string;
  serverTypeName: string;
  cpus: number | null;
  memoryBytes: number | null;
  diskBytes: number | null;
  architecture: ServerArchitecture | null;
  price: ServerPrice | null;
  image: string;
  imageName: string;
  roles: ServerRole[];
  serverGroupId: string | null;
  state: ProviderServerState;
  providerId: string | null;
  providerState: ProviderMachineState | null;
  addresses: string[];
  consoleUrl: string | null;
  error: string | null;
  /** The server of the panel after the join. */
  serverId: string | null;
  expiresAt: string | null;
  checkedAt: string | null;
  joinedAt: string | null;
  createdAt: string | null;
}

export interface ProviderServerInput {
  accountId: string;
  name: string;
  location: string;
  serverType: string;
  image: string;
  roles: ServerRole[];
  serverGroupId: string | null;
  sshKeys: string[];
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const account = (id: string) => `/server-provider-accounts/${encodeURIComponent(id)}`;

export const listServerProviderAccounts = () =>
  call(() => live.request<{ data: ServerProviderAccount[]; providers: ServerProvider[] }>("GET", "/server-provider-accounts"));

export const addServerProviderAccount = (input: AccountInput) =>
  call(() => live.request<ServerProviderAccount>("POST", "/server-provider-accounts", input));

/** Changes the name or the credentials. New credentials go to the plugin for a check. */
export const changeServerProviderAccount = (id: string, input: { name?: string; credentials?: Record<string, string> }) =>
  call(() => live.request<ServerProviderAccount>("PATCH", account(id), input));

export const removeServerProviderAccount = (id: string) =>
  call(() => live.request<void>("DELETE", account(id)));

/** The locations, server types, images and SSH keys of the account. "fresh" asks the plugin again. */
export const readCatalogue = (accountId: string, fresh = false) =>
  call(() => live.request<ServerCatalogue>("GET", `${account(accountId)}/catalogue${fresh ? "?fresh=1" : ""}`));

/** The servers that the panel made at providers, newest first, in all states. */
export const listProviderServers = () =>
  call(() => live.request<{ data: ProviderServer[] }>("GET", "/provider-servers")).then((r) => r.data);

export const createProviderServer = (input: ProviderServerInput) =>
  call(() => live.request<ProviderServer>("POST", "/provider-servers", input));

/** Removes a server that did not join. With atProvider, the provider deletes it first. */
export const removeProviderServer = (id: string, atProvider: boolean) =>
  call(() => live.request<void>("DELETE", `/provider-servers/${encodeURIComponent(id)}${atProvider ? "?atProvider=1" : ""}`));

/** Deletes a joined server at its provider, and then removes it from the panel. */
export const removeServerAtProvider = (serverId: string) =>
  call(() => live.request<void>("DELETE", `/servers/${encodeURIComponent(serverId)}?atProvider=1`)).then(() => refresh());

/** A server that waits for its join: the provider makes it, or it installs Cloudfactory. */
export const waiting = (p: Pick<ProviderServer, "state">) => p.state === "creating" || p.state === "joining";

/** "€6.80 a month". With no currency, only the number. */
export function priceText(price: { monthly: number; currency: string | null }): string {
  let amount = price.monthly.toFixed(2);
  if (price.currency) {
    try {
      amount = new Intl.NumberFormat("en-GB", { style: "currency", currency: price.currency }).format(price.monthly);
    } catch {
      // A currency that the browser does not know: the number and the code.
      amount = `${amount} ${price.currency}`;
    }
  }
  return `${amount} a month`;
}

/** The price of a server type in a location, or the price for all locations. */
export function priceIn(type: CatalogueServerType, location: string, currency: string | null): ServerPrice | null {
  const p = type.prices.find((x) => x.location === location) ?? type.prices.find((x) => x.location === null);
  return p ? { monthly: p.monthly, hourly: p.hourly, currency } : null;
}

/** "4 CPUs · 8 GB memory · 80 GB disk". A size that the provider does not give is not in it. */
export function sizesText(t: { cpus: number | null; memoryBytes: number | null; diskBytes: number | null; architecture: ServerArchitecture | null }): string {
  return [
    t.cpus ? `${t.cpus} ${t.cpus === 1 ? "CPU" : "CPUs"}` : "",
    t.memoryBytes ? `${bytes(t.memoryBytes)} memory` : "",
    t.diskBytes ? `${bytes(t.diskBytes)} disk` : "",
    t.architecture === "arm64" ? "ARM64" : "",
  ].filter(Boolean).join(" · ");
}

/** "CX32 · 4 CPUs · 8 GB memory · 80 GB disk · €6.80 a month". An ARM type also has "ARM64". */
export function serverTypeText(t: CatalogueServerType, price: ServerPrice | null): string {
  return [t.name, sizesText(t), price ? priceText(price) : ""].filter(Boolean).join(" · ");
}

/** The server at a provider of a server of the panel, or undefined for a server that joined with a join command. */
export function useProviderServer(serverId: string): ProviderServer | undefined {
  const list = useLoad(listProviderServers, []);
  return list.data?.find((p) => p.serverId === serverId);
}
