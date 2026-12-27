// The client for the panel API (openapi/openapi.yaml). store.ts calls these functions. Each function sends one request, and then
// loads the changed data again. A change that makes a job gives a promise that resolves when
// the agent has finished the job.

import { createPasskey, getPasskey } from "../lib/webauthn";
import type {
  Account,
  AccountExport,
  ApiToken,
  AuditEntry,
  BackupPolicy,
  Brand,
  BrandStatus,
  CertificateOrderStage,
  CertificateSource,
  Customer,
  CustomerCertificate,
  Database,
  DatabaseGrant,
  DatabaseEngineInfo,
  DatabaseServer,
  MailAlias,
  MailDomain,
  Mailbox,
  DatabaseUser,
  DnsRecord,
  DnsAccount,
  DnsProvider,
  DnsSecondaries,
  DnsZone,
  DnssecParent,
  DnssecRollover,
  DsRecord,
  DnsZoneProvider,
  DomainVerification,
  Job,
  Limits,
  LoadFailure,
  LoadPart,
  ManagedUser,
  Mesh,
  PanelCertificate,
  Plan,
  PluginAction,
  PluginPage,
  PrivateNetwork,
  ResellerBranding,
  Rollout,
  RuntimeImage,
  RuntimeKind,
  Server,
  SetupChecklist,
  Snapshot,
  State,
  TsigAlgorithm,
  UnappliedLimit,
  UsageAlert,
  UsageAlertSettings,
  User,
  Website,
  MailCluster,
} from "./types";
import { jobFailure, openFailures } from "../lib/jobFailure";
import type { InterfacePreferences } from "./interface";
import { degradedReason } from "./selectors";

/** The error of a request. store.ts makes an ApiError from it. */
export class LiveError extends Error {
  constructor(message: string, readonly fields: Record<string, string> = {}, readonly status = 0, /** The answer of the API. Some answers have more fields than the errors. */ readonly body?: unknown) {
    super(message);
    this.name = "LiveError";
  }
}

const TOKEN_KEY = "cloudfactory.token";
const BASE = "/api/v1";

function readToken(): string | null {
  try {
    return sessionStorage.getItem(TOKEN_KEY);
  } catch {
    return null;
  }
}

function writeToken(token: string | null) {
  try {
    if (token) sessionStorage.setItem(TOKEN_KEY, token);
    else sessionStorage.removeItem(TOKEN_KEY);
  } catch {
    // The browser does not keep the session. The user signs in again after a reload.
  }
}

let token = readToken();
export const hasSession = () => token !== null;

/**
 * Sign in as a customer: during a support session, the browser keeps the session of the staff
 * member here. The panel goes back to it when the support session ends.
 */
const RETURN_KEY = "cloudfactory.returnToken";

function takeReturnToken(): string | null {
  try {
    const saved = sessionStorage.getItem(RETURN_KEY);
    sessionStorage.removeItem(RETURN_KEY);
    return saved;
  } catch {
    return null;
  }
}

/** Starts to use the token of a support session, and keeps the session of the staff member. */
export function beginSupportSession(supportToken: string) {
  try {
    if (token) sessionStorage.setItem(RETURN_KEY, token);
  } catch {
    // The browser keeps no data. The staff member signs in again after the support session.
  }
  clearSessionCache();
  token = supportToken;
  writeToken(token);
}

/** Ends the support session, and goes back to the session of the staff member. */
export function endSupportSession() {
  logout(token);
  clearSessionCache();
  token = takeReturnToken();
  writeToken(token);
}

/** Deletes a token in the API. The panel does not wait for the answer. */
function logout(old: string | null) {
  if (old) {
    void fetch(`${BASE}/auth/logout`, { method: "POST", headers: { Accept: "application/json", Authorization: `Bearer ${old}` }, keepalive: true }).catch(() => {});
  }
}

/** Called when the session token is no longer valid. store.ts signs the user out. */
let onUnauthorised: () => void = () => {};
export function setUnauthorisedHandler(fn: () => void) {
  onUnauthorised = fn;
}

export async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
  return send<T>(method, path, body === undefined ? undefined : JSON.stringify(body), body === undefined ? undefined : "application/json");
}

/** Sends bytes, for example a part of the archive of an import (application/octet-stream). */
export async function sendBytes<T>(method: string, path: string, bytes: Blob): Promise<T> {
  return send<T>(method, path, bytes, "application/octet-stream");
}

function handleUnauthorised(sent: string | null) {
  // A 401 of a request that the panel sent with an earlier token does not change the token in use.
  if (token && token === sent) {
    clearSessionCache();
    // When a support session ends, the panel goes back to the session of the staff member.
    token = takeReturnToken();
    writeToken(token);
    onUnauthorised();
  }
}

async function send<T>(method: string, path: string, body: BodyInit | undefined, contentType: string | undefined): Promise<T> {
  const headers: Record<string, string> = { Accept: "application/json" };
  if (contentType) headers["Content-Type"] = contentType;
  const sent = token;
  if (sent) headers.Authorization = `Bearer ${sent}`;
  let res: Response;
  try {
    res = await fetch(BASE + path, { method, headers, body });
  } catch {
    throw new LiveError("The panel API does not answer. Check your connection and try again.");
  }
  if (res.status === 204) return undefined as T;
  const data = await res.json().catch(() => ({}));
  if (res.ok) return data as T;
  if (res.status === 401) handleUnauthorised(sent);
  const fields: Record<string, string> = {};
  for (const [key, messages] of Object.entries((data as { errors?: Record<string, string[]> }).errors ?? {})) {
    fields[key] = messages[0];
  }
  // With one error, the message says what to correct. Some forms do not show each field.
  const messages = Object.values(fields);
  const message = res.status === 422 ? (messages.length === 1 ? messages[0] : "Correct the errors and try again.") : (data as { message?: string }).message || `The panel API gave status ${res.status}.`;
  throw new LiveError(message, fields, res.status, data);
}

/** Reads a text that is not JSON, for example a recording of the terminal. */
export async function requestText(path: string): Promise<string> {
  const headers: Record<string, string> = { Accept: "*/*" };
  const sent = token;
  if (sent) headers.Authorization = `Bearer ${sent}`;
  let res: Response;
  try {
    res = await fetch(BASE + path, { method: "GET", headers });
  } catch {
    throw new LiveError("The panel API does not answer. Check your connection and try again.");
  }
  if (res.ok) return res.text();
  const data = await res.json().catch(() => ({}));
  if (res.status === 401) handleUnauthorised(sent);
  throw new LiveError((data as { message?: string }).message || `The panel API gave status ${res.status}.`, {}, res.status, data);
}

/** Reads all pages of a paginated list. Batch 1, finding 9: it reads each page, with no limit. */
async function all<T>(path: string): Promise<T[]> {
  const out: T[] = [];
  for (let page = 1; ; page++) {
    const sep = path.includes("?") ? "&" : "?";
    const res = await request<{ data: T[]; meta?: { last_page?: number; lastPage?: number } }>("GET", `${path}${sep}perPage=100&page=${page}`);
    out.push(...res.data);
    const last = res.meta?.last_page ?? res.meta?.lastPage ?? 1;
    if (page >= last || res.data.length === 0) return out;
  }
}

/**
 * Batch 1, finding 9: the databases and snapshots of each website need 2 requests. With up to
 * this number of websites, each load reads them for all websites. With more, the panel reads
 * them only for the websites that the user opened (showWebsite).
 */
export const DETAIL_LIMIT = 50;
const shown = new Set<string>();

/** Clears per-session caches of opened websites and DNS zones. */
export function clearSessionCache() {
  shown.clear();
  shownZones.clear();
}

// Shapes of the API (openapi/openapi.yaml, components/schemas).

interface ApiMe {
  id: number; name: string; email: string; role: User["role"]; teamRole: User["teamRole"]; scopes: User["scopes"]; limitedWebsites?: boolean; supportSession?: User["supportSession"]; customerId: string | null; totpEnabled: boolean; mustChangePassword?: boolean;
  totpSetupRequired?: boolean; securityNotices?: { action: string; target: string; actor: string; at: string | null }[];
  brand?: Brand;
  interface?: InterfacePreferences;
}
interface ApiUser { id: number; name: string; email: string; role: User["role"]; teamRole: User["teamRole"]; customerId: string | null; totpEnabled: boolean; mustChangePassword: boolean; createdAt: string | null }
interface ApiJob { id: string; title: string; ref: string | null; action?: string | null; state: Job["state"]; steps: string[]; step: number; error: string | null; result?: Job["result"] | null; websiteId: string | null; serverId: string | null; databaseServerId?: string | null; dnsZoneId?: string | null; createdAt: string; finishedAt: string | null }
interface ApiWebsite {
  id: string; name: string; application: string; app?: Website["app"] | null; customerId: string; serverId: string; movingToServerId?: string | null; planId: string; unixUser: string; networkHost?: string | null; networkPort?: number | null; kind?: Website["kind"]; command?: string | null; installCommand?: string | null; environment?: string[]; status: Website["status"];
  project?: Website["project"];
  runtime: { imageId: string; family: string; image: string; phpVersion: string | null; version?: string | null; workerMode: boolean; extensions: string[]; phpIni: Record<string, string>; phpWorkers?: number | null; phpWorkersLimit?: number | null; previousImageId: string | null; documentRoot?: string; digest?: string | null; ownImage?: boolean; behind?: boolean; builtRelease?: string | null; signatureVerified?: boolean };
  sftp?: { enabled: boolean; shell: boolean; host: string | null; port: number; username: string; authorizedKeys: string[] };
  maintenance?: boolean;
  limits: Limits; limitsNotApplied?: string[] | null; usage: Partial<Website["use"]> | null; bandwidthBytes?: number; bandwidthBlocked?: boolean;
  domains?: { name: string; kind: Website["domains"][number]["kind"]; dnsPointsHere: boolean; certificate: { state: Website["domains"][number]["certificate"]["state"]; expiresAt: string | null; source?: CertificateSource; certificateId?: string | null }; verified?: boolean; verification?: DomainVerification | null }[];
  stagingOf: string | null; clonedFrom?: string | null; copyFailed?: boolean; previewOf?: Website["previewOf"] | null; managedByTerraform: boolean; createdAt: string; updatedAt: string;
}
interface ApiServer {
  id: string; name: string; location: string; roles: Server["roles"]; state: Server["state"]; agentVersion: string | null; os: string | null; kernel: string | null; arch: string | null;
  serverGroupId: string | null; acceptsWebsites: boolean;
  podmanVersion: string | null; gvisorVersion: string | null; gvisorPlatform: Server["gvisorPlatform"]; bareMetal: boolean; updatePolicy: Server["updatePolicy"]; maintenanceWindow: string;
  pendingUpdates: Server["pendingUpdates"]; lastUpdateAt: string | null; rebootRequired: boolean; agentUpdateAvailable: boolean; agentAddress?: string | null; connectionError?: string | null; panel?: boolean; databaseEngines?: Database["engine"][]; services: Server["services"]; sftpPort: number; dnsName?: string | null; dns?: boolean; addresses?: string[]; mail?: Server["mail"] | null; storage?: Server["storage"] | null;
  usage: { cpuPercent?: number; memoryPercent?: number; diskPercent?: number } | null;
}
interface ApiImage {
  id: string; name: string; family: RuntimeImage["family"]; reference: string; tag: string; digest: string | null; availableTag: string | null; phpVersion: RuntimeImage["phpVersion"] | null; version?: string | null;
  supportEndsAt: string | null; policy: RuntimeImage["policy"]; custom: boolean; signatureVerified: boolean; websites: number | null; checkedAt?: string | null; checkError?: string | null;
  containerPort?: number; command?: string[] | null; pack?: RuntimeImage["pack"] | null; defaults?: RuntimeImage["defaults"] | null;
  imageScan?: RuntimeImage["imageScan"] | null;
}
interface ApiRuntimeImage {
  id: string; name: string; family: RuntimeImage["family"]; tag: string; phpVersion?: RuntimeImage["phpVersion"] | null; version?: string | null; custom: boolean; supportEndsAt: string | null;
  defaults?: RuntimeImage["defaults"] | null; pack?: RuntimeImage["pack"] | null;
}
interface ApiRollout {
  id: string; imageId: string; title: string; fromTag: string; toTag: string; severity: Rollout["severity"]; state: Rollout["state"]; stages: Rollout["stages"];
  websites: number; healthy: number; rolledBack: number; running: number; rollbacks: Rollout["rollbacks"]; startedAt: string; finishedAt?: string | null;
}
interface ApiCustomer { id: string; name: string; email: string; role: Customer["role"]; planId: string; resellerId: string | null; allowedPlanIds?: string[] | null; suspended: boolean; createdAt: string; branding?: ResellerBranding | [] | null; brandStatus?: BrandStatus | null }
interface ApiToken_ { id: number; name: string; scopes: string[]; createdAt: string; expiresAt: string | null; lastUsedAt: string | null }
interface ApiAudit { id: number; at: string; actor: string; ip: string | null; action: string; target: string }
interface ApiPanelCertificate {
  domain: string; method: PanelCertificate["method"]; state: PanelCertificate["state"]; expiresAt: string | null; caCertificate: string | null; caSha256: string | null;
  reportedAt: string | null; letsEncryptAvailable: boolean; serversWithoutCa: string[]; job: ApiJob | null;
}
interface ApiDatabaseServer extends Omit<DatabaseServer, "usage" | "createdAt" | "engineVersion"> { usage: DatabaseServer["usage"] | null; createdAt: string | null; engineVersion?: string | null }
interface ApiDnsRecord extends Omit<DnsRecord, "priority" | "proxied" | "managed"> { priority: number | null; proxied: boolean | null; managed: DnsRecord["managed"] | null }
interface ApiDnsZoneProvider extends Omit<DnsZoneProvider, "error" | "syncedAt" | "changes" | "imported" | "handover"> {
  error: string | null; syncedAt: string | null; changes: DnsZoneProvider["changes"] | null; imported: DnsZoneProvider["imported"] | null; handover: { endsAt: string | null } | null;
}
interface ApiTsig { name: string; algorithm: TsigAlgorithm }
export interface ApiDnsTransfers { addresses: string[]; notify: boolean; nameServers: string[]; tsig: ApiTsig | null; primaries: string[] }
export interface ApiDnsSecondary { id: string; name: string; addresses: string[]; nameServer: string | null; tsig: ApiTsig | null; notify: boolean; catalog: boolean; createdAt: string | null }
export interface ApiDnsSecondaries extends Omit<DnsSecondaries, "data"> { data: ApiDnsSecondary[] }
interface ApiDnsZone extends Omit<DnsZone, "delegation" | "dnssec" | "records" | "createdAt" | "provider" | "transfers"> {
  delegation: { state: DnsZone["delegation"]["state"]; nameServers: string[]; checkedAt: string | null };
  transfers?: ApiDnsTransfers | null;
  dnssec: {
    enabled: boolean; state: DnsZone["dnssec"]["state"]; ds: DsRecord | null; dnskey: string | null;
    rollover?: (Omit<DnssecRollover, "startedAt" | "until"> & { startedAt: string | null; until: string | null }) | null;
    parent?: (Omit<DnssecParent, "checkedAt"> & { checkedAt: string | null }) | null;
  };
  provider?: ApiDnsZoneProvider | null;
  createdAt: string | null;
  records?: ApiDnsRecord[];
}
interface ApiSnapshot { id: string; kind: "scheduled" | "manual"; sizeBytes: number; databases: string[]; part?: "website" | "databases"; serverId?: string; createdAt: string }

// Mapping from the API shapes to the state of the UI.

// A family that the panel does not have built in is a runtime from a manifest of the agent. The
// family of an own image is "custom".
const BUILT_IN_FAMILIES = ["frankenphp", "apache-php-fpm", "node", "python", "custom", "static", "edge", "mail", "dns", "database"];
const runtimeKind = (family: string): RuntimeKind =>
  family === "frankenphp" || family === "apache-php-fpm" || family === "node" || family === "python" ? family
    : family === "static" || family === "edge" ? "static" : BUILT_IN_FAMILIES.includes(family) ? "oci" : "app";

const tagOfReference = (ref: string) => {
  const at = ref.lastIndexOf(":");
  return at > ref.lastIndexOf("/") ? ref.slice(at + 1) : "";
};

export function toJob(j: ApiJob): Job {
  return {
    id: j.id, title: j.title, ref: j.ref ?? undefined, action: j.action ?? undefined, state: j.state, steps: j.steps ?? [], step: j.step ?? 0, error: j.error ?? undefined,
    createdAt: j.createdAt, finishedAt: j.finishedAt ?? undefined, websiteId: j.websiteId ?? undefined, serverId: j.serverId ?? undefined,
    databaseServerId: j.databaseServerId ?? undefined, dnsZoneId: j.dnsZoneId ?? undefined, result: j.result ?? undefined,
  };
}

interface ApiAccount {
  customer: Account["customer"] | null;
  provider: { name: string; email: string } | null;
  plan: Plan | null;
  usage: { websites: number; databaseServers: number; databases: number; diskBytes: number; customers: number | null; dnsZones?: number; networks?: number; mailboxes: number; mailStorageBytes: number; bandwidthBytes?: number } | null;
  backups?: { available: boolean };
  users: ApiUser[];
}

function toAccount(a: ApiAccount): Account {
  const usage = a.usage ?? { websites: 0, databaseServers: 0, databases: 0, diskBytes: 0, customers: null, mailboxes: 0, mailStorageBytes: 0 };
  return {
    customer: a.customer!, provider: a.provider ?? undefined, plan: a.plan ?? undefined,
    usage: {
      websites: usage.websites, databaseServers: usage.databaseServers, databases: usage.databases, diskBytes: usage.diskBytes, customers: usage.customers ?? undefined,
      dnsZones: usage.dnsZones ?? 0, networks: usage.networks ?? 0, mailboxes: usage.mailboxes, mailStorageBytes: usage.mailStorageBytes, bandwidthBytes: usage.bandwidthBytes ?? 0,
    },
    backupsAvailable: a.backups?.available ?? true,
    users: a.users.map(toUser),
  };
}

export function toPanelCertificate(c: ApiPanelCertificate): PanelCertificate {
  return {
    domain: c.domain, method: c.method, state: c.state, expiresAt: c.expiresAt ?? undefined, caCertificate: c.caCertificate ?? undefined, caSha256: c.caSha256 ?? undefined,
    reportedAt: c.reportedAt ?? undefined, letsEncryptAvailable: c.letsEncryptAvailable, serversWithoutCa: c.serversWithoutCa ?? [], job: c.job ? toJob(c.job) : undefined,
  };
}

const UNAPPLIED_LIMITS: readonly string[] = ["diskBytes", "diskIoBytesPerSecond", "diskIops", "inodes"] satisfies UnappliedLimit[];

/** The known names of the limits that the server does not apply. Null is no report yet. */
function unappliedLimits(names: string[] | null | undefined): UnappliedLimit[] | undefined {
  return names ? names.filter((n): n is UnappliedLimit => UNAPPLIED_LIMITS.includes(n)) : undefined;
}

export function toWebsite(w: ApiWebsite): Website {
  return {
    id: w.id, name: w.name, application: w.application || "Website", app: w.app ?? undefined, customerId: w.customerId, serverId: w.serverId, movingToServerId: w.movingToServerId ?? undefined, unixUser: w.unixUser,
    // An API from before the networks sends no name. The name comes from the Unix user.
    networkHost: w.kind === "worker" ? null : w.networkHost ?? `${w.unixUser.replaceAll("_", "-")}.internal`, networkPort: w.kind === "worker" ? null : w.networkPort ?? 80,
    kind: w.kind ?? "public", command: w.command ?? null, installCommand: w.installCommand ?? null, environment: w.environment ?? [],
    project: w.project ?? null,
    createdAt: w.createdAt, status: w.status, planId: w.planId, limits: w.limits, limitsNotApplied: unappliedLimits(w.limitsNotApplied),
    runtime: {
      kind: runtimeKind(w.runtime.family), imageId: w.runtime.imageId, phpVersion: (w.runtime.phpVersion ?? undefined) as Website["runtime"]["phpVersion"],
      version: w.runtime.version ?? undefined,
      workerMode: w.runtime.workerMode, extensions: w.runtime.extensions ?? [], phpIni: w.runtime.phpIni ?? {},
      phpWorkers: w.runtime.phpWorkers ?? null, phpWorkersLimit: w.runtime.phpWorkersLimit ?? null,
      previous: w.runtime.previousImageId ? { imageId: w.runtime.previousImageId, tag: "" } : undefined,
      documentRoot: w.runtime.documentRoot ?? (w.runtime.family === "node" || w.runtime.family === "python" || runtimeKind(w.runtime.family) === "app" ? "." : "public"),
      digest: w.runtime.digest ?? undefined, signatureVerified: w.runtime.signatureVerified ?? undefined,
      ownImage: w.runtime.ownImage ?? false, behind: w.runtime.behind ?? false, builtRelease: w.runtime.builtRelease ?? undefined,
    },
    use: { cpuPercent: 0, memoryBytes: 0, diskBytes: 0, processes: 0, diskIoBytesPerSecond: 0, ...(w.usage ?? {}) },
    bandwidthBytes: w.bandwidthBytes ?? 0,
    bandwidthBlocked: w.bandwidthBlocked ?? false,
    maintenance: w.maintenance ?? false,
    domains: (w.domains ?? []).map((d) => ({
      name: d.name, kind: d.kind, dnsPointsHere: d.dnsPointsHere,
      certificate: { state: d.certificate.state, expiresAt: d.certificate.expiresAt ?? undefined, source: d.certificate.source ?? "automatic", certificateId: d.certificate.certificateId ?? undefined },
      ...(d.verified === false && d.verification ? { verification: d.verification } : {}),
    })),
    sftp: w.sftp ? { ...w.sftp, host: w.sftp.host ?? location.host.replace(/:\d+$/, ""), authorizedKeys: w.sftp.authorizedKeys ?? [] } : undefined,
    lastChange: { at: w.updatedAt, summary: "" },
    stagingOf: w.stagingOf ?? undefined, clonedFrom: w.clonedFrom ?? undefined, copyFailed: w.copyFailed || undefined, previewOf: w.previewOf ?? undefined, managedByTerraform: w.managedByTerraform, imageTag: tagOfReference(w.runtime.image) || undefined, imageReference: w.runtime.image || undefined,
  };
}

export function toServer(s: ApiServer): Server {
  return {
    id: s.id, name: s.name, location: s.location ?? "", roles: s.roles, agentVersion: s.agentVersion ?? "", state: s.state,
    serverGroupId: s.serverGroupId ?? undefined, acceptsWebsites: s.acceptsWebsites,
    cpuPercent: s.usage?.cpuPercent ?? 0, memoryPercent: s.usage?.memoryPercent ?? 0, diskPercent: s.usage?.diskPercent ?? 0,
    os: s.os ?? "", kernel: s.kernel ?? "", arch: s.arch === "aarch64" || s.arch === "arm64" ? "arm64" : "x86-64",
    podmanVersion: s.podmanVersion ?? "", gvisorVersion: s.gvisorVersion ?? "", gvisorPlatform: s.gvisorPlatform, bareMetal: s.bareMetal,
    updatePolicy: s.updatePolicy, maintenanceWindow: s.maintenanceWindow, pendingUpdates: s.pendingUpdates ?? [], lastUpdateAt: s.lastUpdateAt ?? "",
    rebootRequired: s.rebootRequired, services: s.services ?? [], sftpPort: s.sftpPort,
    agentUpdateAvailable: s.agentUpdateAvailable,
    agentAddress: s.agentAddress ?? undefined, connectionError: s.connectionError ?? undefined, panel: s.panel ?? false,
    databaseEngines: s.databaseEngines ?? undefined,
    dnsName: s.dnsName ?? undefined, dns: s.dns ?? false, addresses: s.addresses ?? [],
    mail: s.mail ?? undefined,
    storage: s.storage ?? undefined,
    stateDetail: s.state === "degraded" ? (s.connectionError ? "Degraded: the panel cannot connect" : degradedReason(s.services ?? [])) : undefined,
  };
}

function toImage(i: ApiImage, rollouts: ApiRollout[]): RuntimeImage {
  const rolling = rollouts.some((r) => r.imageId === i.id && (r.state === "running" || r.state === "paused"));
  return {
    id: i.id, name: i.name, family: i.family, reference: i.reference, running: i.tag, available: i.availableTag ?? undefined,
    availableNote: i.availableTag && rolling ? "rolling_out" : undefined, phpVersion: i.phpVersion ?? undefined, version: i.version ?? undefined, supportEndsAt: i.supportEndsAt ?? undefined,
    websites: String(i.websites ?? 0), policy: i.policy, checkError: i.checkError ?? undefined,
    custom: i.custom, signatureVerified: i.signatureVerified, digest: i.digest ?? "", containerPort: i.containerPort, command: i.command ?? undefined,
    defaults: i.defaults ?? undefined, pack: i.pack ?? undefined, imageScan: i.imageScan ?? undefined,
  };
}

export function toRuntimeImage(i: ApiRuntimeImage): RuntimeImage {
  return {
    id: i.id, name: i.name, family: i.family, reference: "", running: i.tag, phpVersion: i.phpVersion ?? undefined, version: i.version ?? undefined,
    defaults: i.defaults ?? undefined, supportEndsAt: i.supportEndsAt ?? undefined,
    websites: "", policy: "manual", custom: i.custom, signatureVerified: !i.custom, digest: "", pack: i.pack ?? undefined,
  };
}

function toRollout(r: ApiRollout, servers: number): Rollout {
  return {
    id: r.id, imageId: r.imageId, title: r.title, fromTag: r.fromTag, toTag: r.toTag, severity: r.severity, state: r.state, startedAt: r.startedAt, finishedAt: r.finishedAt ?? undefined,
    window: "", websites: r.websites, servers, stages: r.stages, healthy: r.healthy, rolledBack: r.rolledBack, rollbacks: r.rollbacks,
    checks: [
      { label: "Signature verified", passed: true },
      { label: "Health checks pass", passed: r.rolledBack === 0 ? (r.state === "done" ? true : null) : false },
    ],
  };
}

interface ApiMailDomain extends Omit<MailDomain, "dnsCheckedAt"> { dnsCheckedAt: string | null }
interface ApiMailbox extends Omit<Mailbox, "usedBytes"> { usedBytes: number | null }
export const toMailDomain = (d: ApiMailDomain): MailDomain => ({ ...d, records: d.records ?? [], dnsCheckedAt: d.dnsCheckedAt ?? undefined });
export const toMailbox = (m: ApiMailbox): Mailbox => ({ ...m, usedBytes: m.usedBytes ?? 0 });
export const toDatabaseServer = (s: ApiDatabaseServer): DatabaseServer => ({ ...s, engineVersion: s.engineVersion ?? null, usage: s.usage ?? undefined, createdAt: s.createdAt ?? "" });

export const toDnsRecord = (r: ApiDnsRecord): DnsRecord => ({ id: r.id, name: r.name, type: r.type, value: r.value, ttl: r.ttl, priority: r.priority ?? undefined, proxied: r.proxied ?? undefined, managed: r.managed ?? undefined });

export interface ApiNetwork extends PrivateNetwork { createdAt?: string | null }

const toNetwork = (n: ApiNetwork): PrivateNetwork => ({ id: n.id, customerId: n.customerId, name: n.name, isDefault: n.isDefault, websiteIds: n.websiteIds ?? [], databaseServerIds: n.databaseServerIds ?? [] });

interface ApiDnsAccount extends Omit<DnsAccount, "customerId" | "account" | "checkedAt" | "createdAt" | "credentials"> {
  customerId: string | null; account: string | null; checkedAt: string | null; createdAt: string | null;
  // PHP gives an empty object as an empty list.
  credentials: Record<string, string | null> | [];
}

export const toDnsAccount = (a: ApiDnsAccount): DnsAccount => ({
  ...a,
  customerId: a.customerId ?? undefined,
  account: a.account ?? undefined,
  checkedAt: a.checkedAt ?? undefined,
  createdAt: a.createdAt ?? "",
  credentials: Array.isArray(a.credentials) ? {} : a.credentials,
});

const toDnsZoneProvider = (p: ApiDnsZoneProvider): DnsZoneProvider => ({
  ...p,
  error: p.error ?? undefined,
  syncedAt: p.syncedAt ?? undefined,
  changes: p.changes ?? undefined,
  imported: p.imported ?? undefined,
  handover: p.handover ? { endsAt: p.handover.endsAt ?? undefined } : undefined,
});

export const toDnsZone = (z: ApiDnsZone): DnsZone => ({
  ...z,
  delegation: { state: z.delegation.state, nameServers: z.delegation.nameServers ?? [], checkedAt: z.delegation.checkedAt ?? undefined },
  dnssec: {
    enabled: z.dnssec.enabled, state: z.dnssec.state ?? (z.dnssec.enabled ? "active" : "off"), ds: z.dnssec.ds ?? undefined, dnskey: z.dnssec.dnskey ?? undefined,
    rollover: z.dnssec.rollover ? { ...z.dnssec.rollover, startedAt: z.dnssec.rollover.startedAt ?? undefined, until: z.dnssec.rollover.until ?? undefined } : undefined,
    parent: z.dnssec.parent ? { ...z.dnssec.parent, checkedAt: z.dnssec.parent.checkedAt ?? undefined } : undefined,
  },
  provider: z.provider ? toDnsZoneProvider(z.provider) : undefined,
  transfers: z.transfers ? { ...z.transfers, tsig: z.transfers.tsig ?? undefined } : undefined,
  createdAt: z.createdAt ?? "",
  records: z.records?.map(toDnsRecord),
});

export const toDnsSecondaries = (s: ApiDnsSecondaries): DnsSecondaries => ({
  ...s,
  data: s.data.map((x) => ({ ...x, nameServer: x.nameServer ?? undefined, tsig: x.tsig ?? undefined, createdAt: x.createdAt ?? "" })),
});

/** The zones that the user opened. Each load reads their records again. */
const shownZones = new Set<string>();

interface ApiCertificate {
  id: string; customerId: string; source: CustomerCertificate["source"]; names: string[]; state: CustomerCertificate["state"];
  issuer: string | null; fingerprint: string | null; notBefore: string | null; expiresAt: string | null; trusted: boolean | null; renewAt: string | null;
  order: { stage: CertificateOrderStage; startedAt: string | null; records: { name: string; value: string }[] } | null;
  error: string | null; nextTryAt: string | null;
  usedBy: { domain: string; websiteId: string | null; websiteName: string | null; serverName: string }[];
  certificatePem?: string | null;
  createdAt: string;
}

export const toCertificate = (c: ApiCertificate): CustomerCertificate => ({
  id: c.id, customerId: c.customerId, source: c.source, names: c.names, state: c.state,
  issuer: c.issuer ?? undefined, fingerprint: c.fingerprint ?? undefined, notBefore: c.notBefore ?? undefined, expiresAt: c.expiresAt ?? undefined,
  trusted: c.trusted ?? undefined, renewAt: c.renewAt ?? undefined,
  order: c.order ? { stage: c.order.stage, startedAt: c.order.startedAt ?? undefined, records: c.order.records ?? [] } : undefined,
  error: c.error ?? undefined, nextTryAt: c.nextTryAt ?? undefined,
  usedBy: (c.usedBy ?? []).map((u) => ({ domain: u.domain, websiteId: u.websiteId ?? undefined, websiteName: u.websiteName ?? undefined, serverName: u.serverName })),
  certificatePem: c.certificatePem ?? undefined,
  createdAt: c.createdAt,
});

/** Reads one certificate with its chain. */
export async function certificate(id: string): Promise<CustomerCertificate> {
  return toCertificate(await request<ApiCertificate>("GET", `/certificates/${encodeURIComponent(id)}`));
}

/** Reads one zone with its records. The next loads also read the records of the zone. */
export async function dnsZone(id: string): Promise<DnsZone> {
  shownZones.add(id);
  return toDnsZone(await request<ApiDnsZone>("GET", `/dns-zones/${encodeURIComponent(id)}`));
}

const toCustomer = (c: ApiCustomer): Customer => ({
  id: c.id, name: c.name, email: c.email, planId: c.planId, role: c.role, resellerId: c.resellerId ?? undefined, allowedPlanIds: c.allowedPlanIds ?? undefined, createdAt: c.createdAt, suspended: c.suspended,
  // PHP gives an empty brand as an empty list.
  branding: c.branding && !Array.isArray(c.branding) ? c.branding : undefined,
  brandStatus: c.brandStatus ?? undefined,
});

const toUser = (u: ApiUser): ManagedUser => ({
  id: String(u.id), name: u.name, email: u.email, role: u.role, teamRole: u.teamRole, customerId: u.customerId ?? undefined, totpEnabled: u.totpEnabled, mustChangePassword: u.mustChangePassword, createdAt: u.createdAt ?? "",
});

const toToken = (t: ApiToken_): ApiToken => ({
  id: String(t.id), name: t.name, scopes: t.scopes as ApiToken["scopes"], createdAt: t.createdAt, expiresAt: t.expiresAt ?? "", lastUsedAt: t.lastUsedAt ?? undefined, prefix: `${t.id}|`,
});

const toAudit = (a: ApiAudit): AuditEntry => ({ id: String(a.id), at: a.at, actor: a.actor, ip: a.ip ?? "", action: a.action, target: a.target });

// Loading

/** White label: the brand of the sign-in page, for the domain that the browser opened. */
export async function signInBrand(): Promise<Brand> {
  return request<Brand>("GET", "/brand");
}

/** The ways to sign in that the sign-in page shows, for the domain that the browser opened. */
export interface SignInMethods {
  /** The panel can send an email with a link to set a new password. */
  passwordReset: boolean;
  /** Passkeys work on this domain (FR-103). */
  passkeys: boolean;
  /** The identity providers for single sign-on. The list is empty on a domain that is not the panel domain. */
  providers: { id: string; name: string }[];
}

export async function signInMethods(): Promise<SignInMethods> {
  return request<SignInMethods>("GET", "/auth/methods");
}

/** Asks for an email with a link to set a new password. The answer is the same for each email. */
export async function requestPasswordReset(email: string): Promise<string> {
  return (await request<{ message: string }>("POST", "/auth/password-reset", { email })).message;
}

/** Sets a new password with the code from the link in the email. */
export async function resetPassword(email: string, resetToken: string, password: string, confirmation: string): Promise<void> {
  await request<void>("POST", "/auth/password-reset/confirm", { email, token: resetToken, password, password_confirmation: confirmation });
}

/** Waits for each promise of an object, and gives an object with the same names and the values. */
async function allNamed<T extends object>(promises: T): Promise<{ [K in keyof T]: Awaited<T[K]> }> {
  const values = await Promise.all(Object.values(promises));
  return Object.fromEntries(Object.keys(promises).map((key, i) => [key, values[i]])) as { [K in keyof T]: Awaited<T[K]> };
}

/** The role or the token of the user does not have access: the panel shows no data and no error. */
export const noAccess = (e: unknown) => e instanceof LiveError && e.status === 403;
/** The item does not exist now, for example a website that a different user deleted. */
export const notFound = (e: unknown) => e instanceof LiveError && e.status === 404;
export const reason = (e: unknown) => (e instanceof Error && e.message ? e.message : "The panel API does not answer.");

/**
 * Makes the function for a request that can fail while the other data loads. When the user has
 * no access, it gives "none". For each other error, it adds the failure to the list, and gives
 * "before": the data of the load before it.
 */
function optionalOf(previous: State, failures: LoadFailure[]) {
  // A user who must first set a password or TOTP is known, but the panel has no data yet.
  const { user, mustChangePassword, totpSetupRequired } = previous.session;
  const loaded = user.id !== "" && !mustChangePassword && !totpSetupRequired;
  return <T>(part: LoadPart, p: Promise<T>, before: T, none: T = before, item?: { id: string; kept: boolean }): Promise<T> =>
    p.catch((e: unknown) => {
      if (noAccess(e) || (item && notFound(e))) return none;
      const kept = item ? item.kept : loaded && !previous.loadFailures.some((f) => f.part === part && !f.kept);
      failures.push({ part, ...(item ? { id: item.id } : {}), message: reason(e), kept });
      return before;
    });
}

/** Loads the full state for the signed-in user from the API. */
export async function load(previous: State): Promise<State> {
  const me = await request<ApiMe>("GET", "/me");
  const user: User = { id: String(me.id), name: me.name, email: me.email, role: me.role, teamRole: me.teamRole, scopes: me.scopes, customerId: me.customerId, limitedWebsites: me.limitedWebsites ?? false, supportSession: me.supportSession ?? null };
  // Audit finding B5: with a temporary password, the API refuses each other request. The
  // panel shows only the form for a new password.
  if (me.mustChangePassword) {
    return { ...previous, brand: me.brand ?? previous.brand, interface: me.interface, session: { signedIn: true, mustChangePassword: true, user, contextId: previous.session.contextId }, totpEnabled: me.totpEnabled };
  }
  // Second audit, finding F09: an administrator or a reseller must set up TOTP first. The API
  // refuses each other request until then.
  if (me.totpSetupRequired) {
    return { ...previous, brand: me.brand ?? previous.brand, interface: me.interface, session: { signedIn: true, totpSetupRequired: true, user, contextId: previous.session.contextId }, totpEnabled: false };
  }
  const admin = me.role === "administrator";
  const failures: LoadFailure[] = [];
  const optional = optionalOf(previous, failures);

  // The chain stays from the page of the certificate, while the certificate is the same.
  const withChain = (c: ApiCertificate): CustomerCertificate => {
    const next = toCertificate(c);
    const before = previous.certificates.find((x) => x.id === c.id && x.fingerprint === next.fingerprint);
    return before?.certificatePem ? { ...next, certificatePem: before.certificatePem } : next;
  };
  const withRecords = (z: ApiDnsZone): DnsZone => ({ ...toDnsZone(z), records: previous.dnsZones.find((x) => x.id === z.id && x.serial === z.serial)?.records });

  // One request on each line, in alphabetical order of the name, so that two pull requests that
  // add requests do not conflict.
  const {
    account,
    alerts,
    audit,
    certificate,
    certificates,
    customers,
    databaseEngines,
    databaseServers,
    dns,
    dnsAccounts,
    dnsSecondaries,
    exports,
    images,
    jobs,
    mailAliases,
    mailClusters,
    mailDomains,
    mailboxes,
    mesh,
    networks,
    plans,
    pluginActions,
    pluginPages,
    policy,
    rollouts,
    servers,
    setup,
    tokens,
    users,
    websites,
  } = await allNamed({
    account: admin ? Promise.resolve(undefined) : optional("account", request<ApiAccount>("GET", "/account").then((a) => (a.customer ? toAccount(a) : undefined)), previous.account, undefined),
    alerts: optional("usageAlerts", request<{ data: UsageAlert[]; settings: UsageAlertSettings }>("GET", "/usage-alerts"), { data: previous.usageAlerts, settings: previous.alertSettings }, { data: [], settings: previous.alertSettings }),
    audit: optional("audit", request<{ data: ApiAudit[] }>("GET", "/audit?perPage=100").then((r) => r.data.map(toAudit)), previous.audit, []),
    certificate: admin ? optional("panelCertificate", request<ApiPanelCertificate>("GET", "/panel-certificate").then(toPanelCertificate), previous.panelCertificate) : Promise.resolve(previous.panelCertificate),
    // The certificates of the customers. A token with no websites scope gives no list.
    certificates: optional("certificates", request<{ data: ApiCertificate[] }>("GET", "/certificates").then((r) => r.data.map(withChain)), previous.certificates, []),
    customers: optional("customers", request<{ data: ApiCustomer[] }>("GET", "/customers").then((r) => r.data.map(toCustomer)), previous.customers, []),
    // The database engines: the built-in engines and the engines of the database packs.
    databaseEngines: optional("databaseEngines", request<{ data: DatabaseEngineInfo[] }>("GET", "/database-engines").then((r) => r.data), previous.databaseEngines),
    // The database servers of the customers that the user can see.
    databaseServers: optional("databaseServers", request<{ data: ApiDatabaseServer[] }>("GET", "/database-servers").then((r) => r.data.map(toDatabaseServer)), previous.databaseServers, []),
    // The DNS zones, and the name servers that a customer gives to the registrar of a domain.
    dns: optional("dnsZones", request<{ data: ApiDnsZone[]; nameServers?: string[]; templateRecords?: Record<string, number> }>("GET", "/dns-zones").then((r) => ({ zones: r.data.map(withRecords), nameServers: r.nameServers ?? [], templateRecords: r.templateRecords ?? {} })),
      { zones: previous.dnsZones, nameServers: previous.nameServers, templateRecords: previous.dnsTemplateRecords }, { zones: [], nameServers: [], templateRecords: {} }),
    // The accounts at external DNS providers, and the providers of the plugins.
    dnsAccounts: optional("dnsAccounts", request<{ data: ApiDnsAccount[]; providers: DnsProvider[] }>("GET", "/dns-accounts").then((r) => ({ accounts: r.data.map(toDnsAccount), providers: r.providers })), { accounts: previous.dnsAccounts, providers: previous.dnsProviders }, { accounts: [], providers: [] }),
    // The secondary DNS servers of the panel, which copy all zones.
    dnsSecondaries: admin ? optional("dnsSecondaries", request<ApiDnsSecondaries>("GET", "/dns-secondaries").then(toDnsSecondaries), previous.dnsSecondaries, undefined) : Promise.resolve(undefined),
    // The account exports. A token with no exports scope gets none.
    exports: optional("exports", request<{ data: AccountExport[] }>("GET", "/exports").then((r) => r.data), previous.exports, []),
    images: admin ? request<{ data: ApiImage[] }>("GET", "/images").then((r) => r.data) : Promise.resolve([] as ApiImage[]),
    jobs: request<{ data: ApiJob[] }>("GET", "/jobs?perPage=50").then((r) => r.data),
    mailAliases: optional("mailAliases", request<{ data: MailAlias[] }>("GET", "/mail/aliases").then((r) => r.data), previous.mailAliases, []),
    mailClusters: admin ? optional("mailClusters", request<{ data: MailCluster[] }>("GET", "/mail-clusters").then((r) => r.data), previous.mailClusters, []) : Promise.resolve([] as MailCluster[]),
    // Email. A token with no mail scope gives no lists.
    mailDomains: optional("mailDomains", request<{ data: ApiMailDomain[] }>("GET", "/mail/domains").then((r) => r.data.map(toMailDomain)), previous.mailDomains, []),
    mailboxes: optional("mailboxes", request<{ data: ApiMailbox[] }>("GET", "/mail/mailboxes").then((r) => r.data.map(toMailbox)), previous.mailboxes, []),
    mesh: admin ? optional("mesh", request<Mesh>("GET", "/mesh"), previous.mesh, undefined) : Promise.resolve(undefined),
    networks: optional("networks", request<{ data: ApiNetwork[] }>("GET", "/networks").then((r) => r.data.map(toNetwork)), previous.networks, []),
    plans: optional("plans", request<{ data: Plan[] }>("GET", "/plans").then((r) => r.data), previous.plans, []),
    pluginActions: optional("pluginActions", request<{ data: PluginAction[] }>("GET", "/plugin-actions").then((r) => r.data), previous.pluginActions, []),
    // The pages of the plugins for the menu.
    pluginPages: optional("pluginPages", request<{ data: PluginPage[] }>("GET", "/plugin-pages").then((r) => r.data), previous.pluginPages, []),
    policy: optional("backupPolicy", request<BackupPolicy>("GET", "/backup-policy"), previous.backupPolicy),
    rollouts: admin ? request<{ data: ApiRollout[] }>("GET", "/rollouts").then((r) => r.data) : Promise.resolve([] as ApiRollout[]),
    servers: admin ? request<{ data: ApiServer[] }>("GET", "/servers").then((r) => r.data) : Promise.resolve([] as ApiServer[]),
    setup: admin ? optional("setup", request<SetupChecklist>("GET", "/setup"), previous.setup, undefined) : Promise.resolve(undefined),
    tokens: optional("tokens", request<{ data: ApiToken_[] }>("GET", "/tokens").then((r) => r.data.map(toToken)), previous.tokens, []),
    users: optional("users", request<{ data: ApiUser[] }>("GET", "/users").then((r) => r.data.map(toUser)), previous.users, []),
    websites: all<ApiWebsite>("/websites"),
  });
  // The list has no records. The panel reads the records of the zones that the user opened.
  const zoneDetails = new Map<string, DnsZone>();
  await Promise.all(dns.zones.filter((z) => shownZones.has(z.id)).map(async (z) => {
    const detail = await optional("dnsRecords", dnsZone(z.id), null, null, { id: z.id, kept: z.records !== undefined });
    if (detail) zoneDetails.set(z.id, detail);
  }));
  // A customer or a reseller cannot list all images. They get the images for a new website.
  const runtimes = admin ? images.map((i) => toImage(i, rollouts))
    : await optional("runtimeImages", request<{ data: ApiRuntimeImage[] }>("GET", "/runtime-images").then((r) => r.data.map(toRuntimeImage)), previous.images, []);

  // Databases and snapshots belong to each website.
  const all_ = websites.length <= DETAIL_LIMIT;
  const detailed = websites.filter((w) => all_ || shown.has(w.id));
  const perSite = await Promise.all(detailed.map((w) => websiteDetails(w, previous, failures)));
  // Keep the data of the other websites from the previous load.
  const fresh = new Set(all_ ? websites.map((w) => w.id) : [...shown]);
  const exists = new Set(websites.map((w) => w.id));
  const kept = <T extends { websiteId: string }>(rows: T[]) => all_ ? [] : rows.filter((r) => exists.has(r.websiteId) && !fresh.has(r.websiteId));

  const own = customers.find((c) => c.id === me.customerId);
  const contexts: State["contexts"] = admin
    ? [{ id: "platform", name: "All customers", role: "administrator" }, ...customers.filter((c) => c.role === "reseller").map((c) => ({ id: c.id, name: c.name, role: "reseller" as const }))]
    : own ? [{ id: own.id, name: own.name, role: own.role }]
      : me.customerId ? [{ id: me.customerId, name: me.name, role: me.role }] : [];
  const contextIds = new Set(contexts.map((c) => c.id));
  const contextId = contextIds.has(previous.session.contextId) ? previous.session.contextId : contexts[0]?.id ?? (admin ? "platform" : me.customerId ?? "");

  const mappedJobs = jobs.map(toJob);
  // Audit item U2: a failure that a later job resolved needs no notification.
  const failed = openFailures(mappedJobs).slice(0, 10);
  const done = mappedJobs.filter((j) => j.state === "succeeded").slice(0, 10);
  const current = rollouts.find((r) => r.state === "running" || r.state === "paused") ?? rollouts[0];

  return {
    ...previous,
    session: { signedIn: true, user, contextId },
    brand: me.brand ?? previous.brand,
    interface: me.interface,
    contexts,
    websites: websites.map(toWebsite),
    jobs: mappedJobs,
    loadFailures: failures,
    activity: done.map((j) => ({ id: `act_${j.id}`, text: j.title, ref: j.ref, at: j.finishedAt ?? j.createdAt })),
    notifications: failed.map((j) => {
      const known = previous.notifications.find((n) => n.id === `ntf_${j.id}`);
      return { id: `ntf_${j.id}`, tone: "danger" as const, text: `${j.title}${j.ref ? ` ${j.ref}` : ""} failed. ${jobFailure(j, me.role).text} Reference ${jobFailure(j, me.role).reference}.`, at: j.finishedAt ?? j.createdAt, read: known?.read ?? false, href: j.websiteId ? `/websites/${j.websiteId}` : j.dnsZoneId ? `/dns/${j.dnsZoneId}` : "/jobs" };
    }),
    servers: servers.map(toServer),
    images: runtimes,
    rollout: current ? toRollout(current, servers.length) : undefined,
    databaseServers,
    databaseEngines,
    dnsZones: dns.zones.map((z) => zoneDetails.get(z.id) ?? z),
    nameServers: dns.nameServers,
    dnsAccounts: dnsAccounts.accounts,
    dnsProviders: dnsAccounts.providers,
    dnsSecondaries,
    dnsTemplateRecords: dns.templateRecords,
    certificates,
    mesh,
    networks,
    pluginPages,
    pluginActions,
    usageAlerts: alerts.data,
    alertSettings: alerts.settings,
    mailDomains,
    mailboxes,
    mailAliases,
    mailClusters,
    databases: [...kept(previous.databases), ...perSite.flatMap((s) => s.databases)],
    databaseUsers: [...kept(previous.databaseUsers), ...perSite.flatMap((s) => s.users)],
    remoteDatabaseServers: { ...previous.remoteDatabaseServers, ...Object.fromEntries(perSite.map((s, i) => [detailed[i].id, s.remote])) },
    snapshots: [...kept(previous.snapshots), ...perSite.flatMap((s) => s.snapshots)].sort((a, b) => b.at.localeCompare(a.at)),
    backupPolicy: policy,
    exports,
    plans,
    customers,
    users,
    tokens,
    totpEnabled: me.totpEnabled,
    securityNotices: (me.securityNotices ?? []).map((n) => ({ ...n, at: n.at ?? "" })),
    audit,
    panelDomain: location.host,
    panelCertificate: certificate,
    setup,
    account,
  };
}

/** Reads the databases, database users and snapshots of one website. A failure keeps the data of the previous state. */
async function websiteDetails(w: { id: string; serverId: string }, previous: State, failures: LoadFailure[]) {
  const optional = optionalOf(previous, failures);
  const of = <T extends { websiteId: string }>(rows: T[]) => rows.filter((r) => r.websiteId === w.id);
  // The state has an entry in "remoteDatabaseServers" only after it had the databases of the website.
  const item = (part: LoadPart) => ({ id: w.id, kept: previous.remoteDatabaseServers[w.id] !== undefined && !previous.loadFailures.some((f) => f.part === part && f.id === w.id && !f.kept) });
  const [db, snapshots] = await Promise.all([
    optional("databases", request<{ databases: { id: string; engine: Database["engine"]; name: string; sizeBytes: number; number?: number | null; keys?: number | null; databaseServerId?: string | null; host?: string; port?: number; extensions?: string[] }[]; users: { id: string; engine: Database["engine"]; name: string; grants: DatabaseGrant[]; access: DatabaseUser["access"]; databaseServerId?: string | null }[]; servers?: { id: string; remote?: boolean }[] }>("GET", `/websites/${w.id}/databases`).then((db) => ({
      // The database servers on a different server that the website can use.
      remote: (db.servers ?? []).filter((x) => x.remote).map((x) => x.id),
      databases: db.databases.map((d): Database => ({ id: d.id, name: d.name, engine: d.engine, websiteId: w.id, sizeBytes: d.sizeBytes ?? 0, serverId: w.serverId, number: d.number ?? undefined, keys: d.keys ?? undefined, databaseServerId: d.databaseServerId ?? undefined, host: d.host, port: d.port, extensions: d.extensions ?? [] })),
      users: db.users.map((u): DatabaseUser => ({ id: u.id, name: u.name, engine: u.engine, websiteId: w.id, databaseServerId: u.databaseServerId ?? undefined, grants: u.grants ?? [], access: u.access })),
    })), { remote: previous.remoteDatabaseServers[w.id] ?? [], databases: of(previous.databases), users: of(previous.databaseUsers) }, { remote: [], databases: [], users: [] }, item("databases")),
    optional("snapshots", request<{ data: ApiSnapshot[] }>("GET", `/websites/${w.id}/snapshots`).then((r) => r.data.map((s): Snapshot => ({ id: s.id, at: s.createdAt, kind: s.kind === "manual" ? "manual" : "nightly", sizeBytes: s.sizeBytes ?? 0, websiteId: w.id, databases: s.databases ?? [], part: s.part ?? "website", serverId: s.serverId }))), of(previous.snapshots), [], item("snapshots")),
  ]);
  return { ...db, snapshots };
}

/**
 * The user opened a website. With many websites, the panel now also reads the databases and
 * snapshots of this website at each load. The function gives the new state, or null when the
 * last load already read them.
 */
export async function showWebsite(previous: State, websiteId: string): Promise<((s: State) => State) | null> {
  const w = previous.websites.find((x) => x.id === websiteId);
  if (!w || previous.websites.length <= DETAIL_LIMIT || shown.has(websiteId)) return null;
  shown.add(websiteId);
  const failures: LoadFailure[] = [];
  const d = await websiteDetails(w, previous, failures);
  return (s) => ({
    ...s,
    loadFailures: [...s.loadFailures.filter((f) => f.id !== websiteId), ...failures],
    databases: [...s.databases.filter((x) => x.websiteId !== websiteId), ...d.databases],
    databaseUsers: [...s.databaseUsers.filter((x) => x.websiteId !== websiteId), ...d.users],
    remoteDatabaseServers: { ...s.remoteDatabaseServers, [websiteId]: d.remote },
    snapshots: [...s.snapshots.filter((x) => x.websiteId !== websiteId), ...d.snapshots].sort((a, b) => b.at.localeCompare(a.at)),
  });
}

// Session

const DEVICE_KEY = "cloudfactory.device";

/**
 * A random ID of this browser. The panel sends an email to the user after a sign-in from a
 * browser that it does not know. The ID stays after a sign-out.
 */
function deviceId(): string | undefined {
  try {
    let id = localStorage.getItem(DEVICE_KEY);
    if (!id || !/^[A-Za-z0-9_-]{16,100}$/.test(id)) {
      id = crypto.randomUUID();
      localStorage.setItem(DEVICE_KEY, id);
    }
    return id;
  } catch {
    // The browser keeps no data. The panel then knows the browser by its user agent.
    return undefined;
  }
}

export async function signIn(email: string, password: string, totp: string): Promise<void> {
  const res = await request<{ token: string }>("POST", "/auth/login", { email, password, totp: totp || undefined, deviceId: deviceId() });
  takeReturnToken();
  clearSessionCache();
  token = res.token;
  writeToken(token);
}

// Passkeys (FR-103)

export interface Passkey {
  id: string;
  name: string;
  /** The panel domain of the passkey. The browser uses a passkey only on its own domain. */
  domain: string;
  /** The passkey is in a password manager or a cloud account, so it is on more than one device. */
  synced: boolean;
  createdAt: string;
  lastUsedAt: string | null;
}

type Ceremony = { ceremony: string; publicKey: Record<string, unknown> };

/** Signs in with a passkey of this domain. The browser shows the passkeys. */
export async function signInWithPasskey(): Promise<void> {
  const start = await request<Ceremony>("POST", "/auth/passkey/options");
  const credential = await getPasskey(start.publicKey);
  const res = await request<{ token: string }>("POST", "/auth/passkey", { ceremony: start.ceremony, credential, deviceId: deviceId() });
  takeReturnToken();
  clearSessionCache();
  token = res.token;
  writeToken(token);
}

export async function listPasskeys(): Promise<Passkey[]> {
  return (await request<{ data: Passkey[] }>("GET", "/me/passkeys")).data;
}

/** Adds a passkey. The panel asks for the password and, when TOTP is on, a code first. */
export async function addPasskey(name: string, password: string, totp: string): Promise<Passkey> {
  const start = await request<Ceremony>("POST", "/me/passkeys/options", { password, totp: totp || undefined });
  const credential = await createPasskey(start.publicKey);
  return request<Passkey>("POST", "/me/passkeys", { ceremony: start.ceremony, name, credential });
}

export async function renamePasskey(id: string, name: string): Promise<Passkey> {
  return request<Passkey>("PATCH", `/me/passkeys/${encodeURIComponent(id)}`, { name });
}

export async function removePasskey(id: string, password: string, totp: string): Promise<void> {
  await request<void>("DELETE", `/me/passkeys/${encodeURIComponent(id)}`, { password, totp: totp || undefined });
}

// Single sign-on with OpenID Connect and SAML

/** The address that starts a sign-in with a provider. The browser goes to it, so it is not a request of fetch. */
export const signOnUrl = (providerId: string) => `${BASE}/auth/sso/${encodeURIComponent(providerId)}`;

/**
 * Changes the ticket from the provider into a session. When TOTP is on for the user, the API
 * asks for a code, as for a sign-in with a password.
 */
export async function completeSignOn(ticket: string, totp: string): Promise<void> {
  const res = await request<{ token: string }>("POST", "/auth/sso/complete", { ticket, totp: totp || undefined, deviceId: deviceId() });
  takeReturnToken();
  clearSessionCache();
  token = res.token;
  writeToken(token);
}

/** A provider that the user can use, and the account of the user at the provider. */
export interface UserIdentity {
  providerId: string;
  name: string;
  protocol: "oidc" | "saml";
  connected: boolean;
  /** The email that the provider gave at the last sign-in. */
  email: string | null;
  connectedAt: string | null;
  lastUsedAt: string | null;
}

export async function listIdentities(): Promise<UserIdentity[]> {
  return (await request<{ data: UserIdentity[] }>("GET", "/me/identities")).data;
}

/** The first step to connect an account. The answer is the address for the browser. */
export async function connectIdentity(providerId: string, password: string, totp: string): Promise<string> {
  return (await request<{ url: string }>("POST", `/me/identities/${encodeURIComponent(providerId)}`, { password, totp: totp || undefined })).url;
}

export async function disconnectIdentity(providerId: string, password: string, totp: string): Promise<void> {
  await request<void>("DELETE", `/me/identities/${encodeURIComponent(providerId)}`, { password, totp: totp || undefined });
}

/** An identity provider that an administrator added. */
export interface IdentityProvider {
  id: string;
  name: string;
  protocol: "oidc" | "saml";
  enabled: boolean;
  issuer: string | null;
  clientId: string | null;
  /** The panel does not show the client secret again. */
  hasClientSecret: boolean;
  entityId: string | null;
  ssoUrl: string | null;
  certificate: string | null;
  certificateExpiresAt: string | null;
  /** The panel connects an account to the user with the same verified email. */
  linkByEmail: boolean;
  emailDomains: string[];
  /** The number of connected accounts. */
  users: number;
  createdAt: string;
}

export interface IdentityProviderInput {
  name: string;
  protocol?: "oidc" | "saml";
  enabled: boolean;
  issuer?: string;
  clientId?: string;
  /** Empty keeps the secret. */
  clientSecret?: string;
  entityId?: string;
  ssoUrl?: string;
  certificate?: string;
  linkByEmail: boolean;
  emailDomains: string[];
}

/** The values that the administrator gives to a provider. They are the same for all the providers. */
export interface ServiceProvider {
  /** OpenID Connect: the redirect URI. */
  redirectUri: string;
  /** SAML: the entity ID of the panel, which is also the address of its metadata. */
  entityId: string;
  /** SAML: the assertion consumer service. */
  acsUrl: string;
}

export async function listIdentityProviders(): Promise<{ providers: IdentityProvider[]; serviceProvider: ServiceProvider }> {
  const r = await request<{ data: IdentityProvider[]; serviceProvider: ServiceProvider }>("GET", "/identity-providers");
  return { providers: r.data, serviceProvider: r.serviceProvider };
}

/**
 * Audit finding S8: the API deletes the session token, so a copy of the token does not work
 * after the sign-out. The panel does not wait for the answer.
 */
export function signOut() {
  logout(token);
  // A sign-out in a support session also signs out the staff member.
  logout(takeReturnToken());
  clearSessionCache();
  token = null;
  writeToken(null);
}

// Jobs

/**
 * Waits until the agent finishes the job. It reads only the job from the API, each 1.5 seconds
 * for the first minute and then each 5 seconds. Batch 1, finding 9: it does not load all data
 * again while it waits. The wait stops when active() is false, for example after a sign-out.
 * Then the promise gives the job as the panel read it last.
 */
export async function waitForJob(job: ApiJob | Job, onChange: (job: Job) => void, active: () => boolean = () => true): Promise<Job> {
  let current = toJob(job as ApiJob);
  const started = Date.now();
  // A job can run for up to 3 hours (CheckJobsAndServers). Then the API marks it failed.
  while ((current.state === "queued" || current.state === "running") && Date.now() - started < 3.5 * 3600_000) {
    await new Promise((r) => setTimeout(r, Date.now() - started < 60_000 ? 1500 : 5000));
    if (!active()) return current;
    try {
      current = toJob((await request<{ data: ApiJob }>("GET", `/jobs/${current.id}`)).data);
    } catch (e) {
      // A short loss of the connection does not stop the wait.
      if (e instanceof LiveError && e.status !== 0) throw e;
      continue;
    }
    onChange(current);
  }
  return current;
}

export type { ApiCertificate, ApiDatabaseServer, ApiDnsAccount, ApiDnsRecord, ApiDnsZone, ApiMailDomain, ApiMailbox, ApiJob, ApiPanelCertificate, ApiUser, ApiWebsite };
