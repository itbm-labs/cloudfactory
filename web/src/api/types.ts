// Types for the panel API. They follow the schemas in openapi/openapi.yaml.
// live.ts maps the answers of the API to these types.

import type { ThemeChoice } from "../lib/theme";
import type { WebsiteApp } from "./apps";
import type { GitSourceGitHub } from "./github";
import type { ImageScanSummary } from "./imageScans";
import type { InterfacePreferences } from "./interface";
import type { DatabaseServerProject, WebsiteProject } from "./projects";
import type { SecretRef } from "./secrets";

export type Role = "administrator" | "reseller" | "owner";

export interface User {
  id: string;
  name: string;
  email: string;
  role: Role;
  /** The role of the user in the team of its account. */
  teamRole: TeamRole;
  /** The scopes of the session. The panel shows only the pages of these scopes. */
  scopes: TokenScope[];
  /** The customer of a non-administrator user, when present on /me. */
  customerId?: string | null;
  /** The user sees only the websites of its list. The panel shows only the pages of websites. */
  limitedWebsites?: boolean;
  /** Sign in as a customer: a staff member uses the panel as this user. The panel shows a banner. */
  supportSession?: SupportSession | null;
}

/** A support session (docs/security.md#support-sessions). */
export interface SupportSession {
  /** The name of the staff member. */
  by: string;
  expiresAt: string | null;
}

/** The role of a user in the team of its account (api/app/Enums/TeamRole.php). */
export type TeamRole = "manager" | "support" | "operator" | "collaborator" | "viewer";

/** Audit finding B5: a user who can sign in, as an administrator or a reseller sees it. */
export interface ManagedUser {
  id: string;
  name: string;
  email: string;
  role: Role;
  teamRole: TeamRole;
  /** Not set for an administrator. */
  customerId?: string;
  totpEnabled: boolean;
  /** The user has a temporary password and must set a new one at the next sign-in. */
  mustChangePassword: boolean;
  createdAt: string;
}

export interface AccountContext {
  id: string;
  name: string;
  role: Role;
}

export interface Usage {
  used: number;
  limit: number;
}

/** "moving": the website goes to a different server. It accepts no change until the move is complete. */
export type WebsiteStatus = "running" | "stopped" | "starting" | "stopping" | "failed" | "moving";

/** "node" and "python": the container runs the start command of the website. */
/** "app" is a runtime from a manifest of the agent, for example Go. It runs the start command of the website. */
export type RuntimeKind = "frankenphp" | "apache-php-fpm" | "node" | "python" | "oci" | "static" | "app";

/** The version of PHP of an image, for example "8.5". A PHP pack adds older versions, for example "8.2" (docs/packs.md). */
export type PhpVersion = string;

export interface Runtime {
  kind: RuntimeKind;
  imageId: string;
  phpVersion?: PhpVersion;
  /** The version of Node.js or Python, for example "24" or "3.14". */
  version?: string;
  workerMode: boolean;
  extensions: string[];
  phpIni: Record<string, string>;
  /** The number of PHP workers of the website. Null means the limit of the plan (php_workers). */
  phpWorkers?: number | null;
  /** The PHP worker limit of the plan of the website. Null for a website that is not PHP and for a background worker. */
  phpWorkersLimit?: number | null;
  /** The previous image, kept so that the owner can go back in one action (FR-303). */
  previous?: { imageId: string; phpVersion?: PhpVersion; tag: string };
  /** The directory in /app that the web server serves. "." is /app. The default is "public". */
  documentRoot?: string;
  /** The digest of the image that the website runs. Empty when the panel knows the image by tag only. */
  digest?: string;
  /** The website runs a container image of its customer (docs/container-images.md). */
  ownImage?: boolean;
  /** The website runs an older version of its own container image: its last update failed, or it moved or deployed during the update. */
  behind?: boolean;
  /** The release whose image the website runs: a deploy built that image from a Dockerfile. */
  builtRelease?: string;
  signatureVerified?: boolean;
}

export type CertificateState = "valid" | "renewed" | "pending" | "failed" | "not_needed";

export interface Certificate {
  state: CertificateState;
  expiresAt?: string;
  renewedAt?: string;
  /** "automatic": the edge proxy gets the certificate. Otherwise a certificate of the customer from the panel. */
  source?: CertificateSource;
  /** The certificate of the customer that the domain uses (source "upload" or "acme"). */
  certificateId?: string;
}

/** Where the certificate of a domain comes from (docs/certificates.md). */
export type CertificateSource = "automatic" | "upload" | "acme";

/**
 * issuing: the first order runs. failed: the first order failed. renewing: an order for a new
 * certificate runs, and the current certificate stays in use.
 */
export type CustomerCertificateState = "issuing" | "failed" | "renewing" | "expired" | "valid";

/** The stage of an order with DNS validation. */
export type CertificateOrderStage = "new" | "dns" | "validating" | "finalizing";

/**
 * A certificate of a customer: a certificate that the customer uploaded, or a certificate that
 * the panel gets from Let's Encrypt with DNS validation ("acme"). Each domain of a website of the
 * customer uses the best certificate that is valid for it.
 */
export interface CustomerCertificate {
  id: string;
  customerId: string;
  source: "upload" | "acme";
  names: string[];
  state: CustomerCertificateState;
  issuer?: string;
  fingerprint?: string;
  notBefore?: string;
  expiresAt?: string;
  /** False when browsers do not trust the certificate, for example a self-signed certificate. */
  trusted?: boolean;
  /** Only for "acme": the time of the next renewal. */
  renewAt?: string;
  /** The order that runs, with the TXT records of the DNS validation. */
  order?: { stage: CertificateOrderStage; startedAt?: string; records: { name: string; value: string }[] };
  /** The error of the last order. */
  error?: string;
  /** The time of the next try of a renewal that failed. */
  nextTryAt?: string;
  /** The domains that use the certificate now, from the reports of the servers. */
  usedBy: { domain: string; websiteId?: string; websiteName?: string; serverName: string }[];
  createdAt: string;
  /** The certificate chain in PEM format, after the panel read the certificate. */
  certificatePem?: string;
}

export interface LastChange {
  at: string;
  summary: string;
  /** Git ref or image tag, shown in monospace. */
  ref?: string;
}

export type DomainKind = "primary" | "redirect" | "alias";

/** CF-03: the DNS record that proves that the customer controls the domain. */
export interface DomainVerification {
  type: "TXT";
  name: string;
  value: string;
}

export interface Domain {
  name: string;
  kind: DomainKind;
  certificate: Certificate;
  dnsPointsHere: boolean;
  /** Set while the domain is not verified. The edge proxy does not serve the domain yet. */
  verification?: DomainVerification;
}

export interface Limits {
  vcpus: number;
  memoryBytes: number;
  diskBytes: number;
  diskIoBytesPerSecond: number;
  /** The read and the write operations of each second on the disk (IOPS). 0 or none: no limit. */
  diskIops?: number;
  /** The files and directories of the website. 0 or none: 1 for each 4 KiB of the disk limit. */
  inodes?: number;
  processes: number;
  /** The traffic of a website in a calendar month. 0 or none: no limit. */
  bandwidthBytes?: number;
}

/** A limit that a server can fail to apply to a website. The agent reports it (docs/plans.md). */
export type UnappliedLimit = "diskBytes" | "diskIoBytesPerSecond" | "diskIops" | "inodes";

export interface ResourceUse {
  cpuPercent: number;
  memoryBytes: number;
  diskBytes: number;
  processes: number;
  diskIoBytesPerSecond: number;
}

export interface SftpAccess {
  enabled: boolean;
  /**
   * The SSH shell: a shell, commands such as rsync and Git, and SFTP run in the container of
   * the website. It has effect only when SFTP is on and the plan includes the SSH shell.
   */
  shell: boolean;
  host: string;
  port: number;
  username: string;
  /** OpenSSH public keys, one key in each item. */
  authorizedKeys: string[];
}

export type WebsiteKind = "public" | "private" | "worker";

export interface Website {
  id: string;
  name: string;
  application: string;
  /** The app of an app pack that the panel installed in the website (docs/apps.md). */
  app?: WebsiteApp;
  customerId: string;
  serverId: string;
  /** The server that receives the website, while the status is "moving". */
  movingToServerId?: string;
  unixUser: string;
  /** The name of the website for a different website in a network with it, for example "shop-a1b2.internal". Null for a worker. */
  networkHost: string | null;
  /** The port that the website answers on in its networks. Null for a worker. */
  networkPort: number | null;
  /**
   * "public": a website with domains. "private": a website with no domain, only for the
   * websites of its networks. "worker": a background worker that serves no HTTP.
   */
  kind: WebsiteKind;
  /** The start command of a worker, or of a Node.js or Python website. */
  command: string | null;
  /** The install command of a Node.js or Python website, or null for no install step. */
  installCommand: string | null;
  /** The names of the environment variables. The API never gives the values. */
  environment: string[];
  /** The project and the environment of the website, with the names of the variables that it gets from them. */
  project?: WebsiteProject | null;
  createdAt: string;
  status: WebsiteStatus;
  runtime: Runtime;
  planId: string;
  limits: Limits;
  /**
   * The limits that the server of the website does not apply now, from the last report of the
   * agent (docs/plans.md). Empty when the server applies all limits. No value when the server
   * did not report it.
   */
  limitsNotApplied?: UnappliedLimit[];
  use: ResourceUse;
  /** The traffic of the website in the current calendar month (UTC), in and out. */
  bandwidthBytes: number;
  /**
   * True when the website used its bandwidth limit for the current calendar month (UTC). The
   * edge proxy then gives a page to the visitors that says that the website is not available.
   */
  bandwidthBlocked: boolean;
  /** True when the edge proxy gives the maintenance page to the visitors (docs/edge.md). */
  maintenance: boolean;
  domains: Domain[];
  /** The SFTP access from the panel API. */
  sftp?: SftpAccess;
  lastChange: LastChange;
  /** A staging copy points to its source website (FR-205). */
  stagingOf?: string;
  /** A clone points to its source website. The source can be removed. */
  clonedFrom?: string;
  /** The panel could not make this staging copy or clone. It cannot try again. */
  copyFailed?: boolean;
  /** A preview website points to its pull request and to the website of the Git source. */
  previewOf?: PreviewOf;
  managedByTerraform: boolean;
  /** The image tag that the website uses. When it is not set, the website uses the running tag of its image. */
  imageTag?: string;
  /** The full image reference with its tag. */
  imageReference?: string;
}

export type JobState = "queued" | "running" | "succeeded" | "failed";

export interface Job {
  id: string;
  title: string;
  /** Inline code, for example a commit hash. */
  ref?: string;
  /** The action of the agent, for example CreateDatabase. */
  action?: string;
  state: JobState;
  steps: string[];
  step: number;
  error?: string;
  createdAt: string;
  finishedAt?: string;
  websiteId?: string;
  serverId?: string;
  /** The database server that the job makes, changes or removes. */
  databaseServerId?: string;
  /** The DNS zone that the job sends to a DNS server. */
  dnsZoneId?: string;
  /** The summary of an archive job that succeeded (MakeArchive and ExtractArchive). */
  result?: ArchiveSummary;
}

/** The summary of the agent for a new archive or for an extract. */
export interface ArchiveSummary {
  files: number;
  directories: number;
  links: number;
  /** The size of the new archive, or the size of the files that the extract wrote. */
  sizeBytes: number;
  /** The files that the extract did not replace, because they exist. */
  kept: number;
  /** The entries that the agent did not use, for example names that go out of the folder. */
  skipped: number;
  /** The first 20 skipped entries. */
  skippedNames: string[];
}

export interface ActivityItem {
  id: string;
  text: string;
  ref?: string;
  at: string;
}

export type Tone = "success" | "info" | "warning" | "danger" | "neutral";

export interface Notification {
  id: string;
  tone: Tone;
  text: string;
  at: string;
  read: boolean;
  href?: string;
}

export interface AttentionItem {
  id: string;
  tone: "warning" | "info";
  subject: string;
  text: string;
  action: string;
  href: string;
}

export type StageState = "done" | "in_progress" | "waiting";

export interface RolloutStage {
  name: string;
  websites: number;
  state: StageState;
  note?: string;
}

export interface Rollout {
  id: string;
  imageId: string;
  title: string;
  fromTag: string;
  toTag: string;
  severity: "security" | "feature";
  state: "running" | "paused" | "rolled_back" | "done";
  startedAt: string;
  /** The time when the rollout ended. A rollout in progress has none. */
  finishedAt?: string;
  window: string;
  websites: number;
  servers: number;
  stages: RolloutStage[];
  healthy: number;
  rolledBack: number;
  rollbacks: { website: string; reason: string }[];
  checks: { label: string; passed: boolean | null }[];
}

export type UpdatePolicy = "automatic" | "security_automatic" | "manual";

export interface RuntimeImage {
  id: string;
  name: string;
  /** A built-in family, or the name of a runtime from a manifest of the agent, for example "golang". */
  family: "frankenphp" | "apache-php-fpm" | "node" | "python" | "static" | "edge" | "mail" | "dns" | "database" | "custom" | (string & {});
  reference: string;
  running: string;
  available?: string;
  availableNote?: "rolling_out" | "queued";
  phpVersion?: PhpVersion;
  /** The version of Node.js or Python of an official image, for example "24". */
  version?: string;
  /** The usual start command and install command of an application image. */
  defaults?: { command: string; install: string };
  /**
   * The pack of an image of a runtime from a pack, for example Go (docs/packs.md). Its websites
   * run their start command, as Node.js websites do.
   */
  pack?: PackRef;
  supportEndsAt?: string;
  websites: string;
  policy: UpdatePolicy;
  policyNote?: string;
  /** The error of the last check of the registry for a new version. */
  checkError?: string;
  /** Images that an administrator added (FR-307). */
  custom: boolean;
  signatureVerified: boolean;
  digest: string;
  /** FR-307: the HTTP port and the start command of a custom image. */
  containerPort?: number;
  command?: string[];
  /** The last vulnerability scan of the current version of a custom image (docs/image-scans.md). */
  imageScan?: ImageScanSummary;
}

export type ServerRole = "web" | "database" | "email" | "dns" | "backup" | "storage";

/** "lost": an administrator recovered the server onto different servers (G04). Its agent cannot report again. */
export type ServerState = "healthy" | "updating" | "agent_update" | "degraded" | "offline" | "rebooting" | "joining" | "lost";

export type HostUpdatePolicy = "security" | "all" | "manual";

export interface PackageUpdate {
  name: string;
  from: string;
  to: string;
  security: boolean;
  /** A held container tool. Only the "Update container tools" action updates it (FR-1113). */
  containerTool?: boolean;
}

export interface ServerService {
  name: string;
  state: "running" | "stopped" | "failed";
  /** A part that the server can operate without, for example the disk quotas. */
  optional?: boolean;
  /** The reason that the service does not run, and what to do. */
  detail?: string | null;
}

export interface Server {
  id: string;
  name: string;
  location: string;
  /** The server group of the server (api/serverGroups.ts). Undefined: no group. */
  serverGroupId?: string;
  /** False: the panel puts no new website on the server. */
  acceptsWebsites: boolean;
  roles: ServerRole[];
  agentVersion: string;
  cpuPercent: number;
  memoryPercent: number;
  diskPercent: number;
  state: ServerState;
  stateDetail?: string;
  os: string;
  kernel: string;
  arch: "x86-64" | "arm64";
  podmanVersion: string;
  gvisorVersion: string;
  gvisorPlatform: "systrap" | "kvm";
  bareMetal: boolean;
  updatePolicy: HostUpdatePolicy;
  maintenanceWindow: string;
  pendingUpdates: PackageUpdate[];
  /** Empty when the server installed no updates yet. */
  lastUpdateAt: string;
  rebootRequired: boolean;
  /** The panel has a newer agent for this server. */
  agentUpdateAvailable: boolean;
  /** The mail server of this server. Undefined when email is off. */
  mail?: ServerMail;
  /** S3-compatible storage on this server (docs/storage.md). Undefined until an administrator sets it up. */
  storage?: ServerStorage;
  /** The host and the port that the panel uses to connect to the agent. */
  agentAddress?: string;
  /** The reason when the panel could not connect to the agent. The jobs of the server then fail. */
  connectionError?: string;
  /** This server has the panel. It cannot be removed. */
  panel?: boolean;
  /** The database engines that the agent of the server can operate. An agent of an earlier release has no Valkey. */
  databaseEngines?: DatabaseEngine[];
  services: ServerService[];
  /** The port of the SFTP container of the websites (spec section 10). */
  sftpPort: number;
  /** The host name of the server as a name server, for example ns1.example.com. */
  dnsName?: string;
  /** True when the agent of the server can operate the DNS server. */
  dns: boolean;
  /** The public IP addresses that the agent of the server reported. */
  addresses: string[];
}

export type DnsRecordType = "A" | "AAAA" | "CNAME" | "HTTPS" | "SVCB" | "MX" | "TXT" | "SRV" | "CAA" | "TLSA" | "NS" | "DS";

export interface DnsRecord {
  id: string;
  /** The name in the zone: "@" for the zone itself, "www", "*.shop". */
  name: string;
  type: DnsRecordType;
  value: string;
  /** In seconds. */
  ttl: number;
  /** Only a record of a type in DNS_PRIORITY_TYPES (lib/labels) has a priority. */
  priority?: number;
  /** The proxy of the DNS provider, for example Cloudflare. Only for an A, AAAA or CNAME record of a zone at a provider with a proxy. */
  proxied?: boolean;
  /** A record that the panel made: a name server of the zone, the address of a website, or a TXT record of the DNS validation of a certificate while the order runs. */
  managed?: "ns" | "website" | "acme";
}

/** updating: a DNS server does not have the last change yet. failed: a DNS server could not load the zone. */
export type DnsZoneStatus = "active" | "updating" | "failed" | "removing";

/**
 * What the public DNS says about the zone. here: the registrar sends the queries to the name
 * servers of the panel. elsewhere: to other name servers. none: the domain has no name servers.
 */
export type DnsDelegation = "here" | "elsewhere" | "none" | "unknown";

/** A DS record: the digest of a DNSSEC key, for the registry of the domain. */
export interface DsRecord { keyTag: number; algorithm: number; digestType: number; digest: string; record: string }

/**
 * The steps of a change of the DNSSEC key (a rollover with double signatures).
 * publish: the DNS servers publish the new key. submit: the customer gives the new DS record to
 * the registrar. retire: both keys sign the zone, then the old key goes.
 */
export type DnssecRolloverStep = "publish" | "submit" | "retire";

export interface DnssecRollover {
  step: DnssecRolloverStep;
  startedAt?: string;
  /** The time when the step can end. Undefined in the step "submit", and in the step "publish" until each DNS server has the new key. */
  until?: string;
  newDs: DsRecord;
  oldDs: DsRecord;
}

/**
 * ok: a DS record at the registry is for a key of the zone. none: the registry has no DS record,
 * and resolvers do not check the signatures. other: no DS record is for a key of the zone, and
 * resolvers that check DNSSEC refuse the answers. unknown: the lookup failed.
 */
export interface DnssecParent {
  state: "ok" | "none" | "other" | "unknown";
  /** The key tags of the keys of the zone that the registry has a DS record for. */
  keyTags: number[];
  /** The key tags of the other DS records at the registry. */
  otherKeyTags: number[];
  checkedAt?: string;
}

export interface DnsZone {
  id: string;
  name: string;
  customerId: string;
  status: DnsZoneStatus;
  serial: number;
  recordCount: number;
  nameServers: string[];
  delegation: { state: DnsDelegation; nameServers: string[]; checkedAt?: string };
  dnssec: {
    enabled: boolean;
    /** pending: the external DNS provider makes the key. The DS record comes after that. */
    state: "off" | "pending" | "active";
    /** The DS record that the customer gives to the registrar of the domain. During a change of the key, the DS record of the new key. */
    ds?: DsRecord;
    dnskey?: string;
    /** A change of the key on the DNS servers of the panel. Undefined when the key does not change. */
    rollover?: DnssecRollover;
    /** The DS records of the zone at the registry, from the public DNS. Undefined until the panel checks, and for a zone at an external DNS provider. */
    parent?: DnssecParent;
  };
  /** The state of the zone on each name server of the panel. */
  servers: { nameServer: string; state: "ok" | "pending" | "failed" | "removed" }[];
  /** The external DNS provider of the zone. Undefined for a zone on the DNS servers of the panel. */
  provider?: DnsZoneProvider;
  /** The zone transfers to the secondary DNS servers of the owner. Undefined for a zone at an external DNS provider. */
  transfers?: DnsTransfers;
  /** The number of websites of the customer with a domain in the zone. */
  websites: number;
  createdAt: string;
  /** Undefined until the panel has read the records of the zone. */
  records?: DnsRecord[];
}

export type TsigAlgorithm = "hmac-sha256" | "hmac-sha512";

/** A TSIG key that signs zone transfers. */
export interface TsigKey {
  name: string;
  algorithm: TsigAlgorithm;
  /** The secret in base64. Only the "secret" routes of the API give it. */
  secret?: string;
}

/** The zone transfers of one zone to the secondary DNS servers of its owner. */
export interface DnsTransfers {
  /** Empty when the zone has no transfers. */
  addresses: string[];
  notify: boolean;
  /** The host names of the secondaries. The zone has an NS record for each one. */
  nameServers: string[];
  tsig?: TsigKey;
  /** The addresses of the DNS servers of the panel. The secondaries copy the zone from these. */
  primaries: string[];
}

/** A secondary DNS server of the panel. It copies all zones. */
export interface DnsSecondary {
  id: string;
  name: string;
  addresses: string[];
  /** The host name of the secondary. Each zone has an NS record for it. */
  nameServer?: string;
  tsig?: TsigKey;
  notify: boolean;
  /** True when the secondary also copies the catalog zone. */
  catalog: boolean;
  createdAt: string;
}

/** The secondary DNS servers of the panel. Only an administrator has them. */
export interface DnsSecondaries {
  data: DnsSecondary[];
  catalogZone: string;
  /** The DNS servers of the panel, which the secondaries copy the zones from. */
  primaries: { nameServer: string; addresses: string[] }[];
  /** The state of the list on each DNS server of the panel. */
  servers: { server: string; state: "ok" | "pending" | "failed" }[];
}

/** The state of a zone at its external DNS provider. */
export interface DnsZoneProvider {
  accountId: string;
  accountName: string;
  /** The name of the provider, for example Cloudflare. */
  name: string;
  /** The record types that the provider takes. The zone can have only records of these types. */
  types: DnsRecordType[];
  /** True when the provider has a proxy for A, AAAA and CNAME records, for example Cloudflare. */
  proxy: boolean;
  /** The last change at the provider. */
  state: "ok" | "pending" | "failed";
  error?: string;
  /** True when the provider answers for the zone. Some providers wait until the registrar has their name servers. */
  active: boolean;
  syncedAt?: string;
  changes?: { added: number; changed: number; removed: number };
  /** The records that the panel copied from the provider when the zone came there. */
  imported?: { added: number; existing: number; skipped: { line: number; text: string; code: string; reason: string }[] };
  /** The DNS servers of the panel still answer for the zone that moved to the provider. */
  handover?: { endsAt?: string };
}

/** An external DNS provider that a plugin offers (contract cf-dns-provider/1). */
export interface DnsProvider {
  pluginId: string;
  pluginName: string;
  id: string;
  name: string;
  /** True when the provider can sign the zones. */
  dnssec: boolean;
  types: DnsRecordType[];
  /** True when the provider has a proxy for A, AAAA and CNAME records. */
  proxy: boolean;
  credentials: { id: string; label: string; secret: boolean; optional: boolean; hint: string }[];
}

/** An account at an external DNS provider. An account with no customer belongs to the panel. */
export interface DnsAccount {
  id: string;
  name: string;
  /** Undefined for an account of the panel. Each customer can use it. */
  customerId?: string;
  pluginId: string;
  provider: string;
  providerName: string;
  /** False when the plugin is off, or does not offer the provider now. */
  available: boolean;
  /** The name of the account at the provider. */
  account?: string;
  dnssec: boolean;
  types: DnsRecordType[];
  proxy: boolean;
  /** The values of the fields that are not secret. A secret field is null. */
  credentials: Record<string, string | null>;
  /** The zones that use the account. */
  zones: number;
  checkedAt?: string;
  createdAt: string;
}

/** The built-in database engines. */
export type BuiltInDatabaseEngine = "mariadb" | "postgresql" | "valkey";

/** A built-in engine, or the slug of a database pack (cf-database/1, docs/packs.md). */
export type DatabaseEngine = BuiltInDatabaseEngine | (string & {});

/**
 * A database engine of the panel, with its features. A database pack adds an engine: its
 * database servers get a version of the pack, and have no move, no Adminer and no access from
 * anywhere.
 */
export interface DatabaseEngineInfo {
  engine: DatabaseEngine;
  name: string;
  /** The port of the engine. A website connects to a database server of a pack on this port, by its network name. */
  port: number;
  /** The database pack of the engine. Null for a built-in engine. */
  pack: { id: string; slug: string; version: string; publisher: string } | null;
  /** The versions of a pack engine, newest first. A new database server gets the first one by default. Empty for a built-in engine. */
  versions: { version: string; supportEndsAt: string | null }[];
  /** True when the engine has users with access to more than one database (SQL). */
  users: boolean;
  moves: boolean;
  adminer: boolean;
  anywhere: boolean;
}

/** The limits of the container of a database server. */
export interface DatabaseLimits {
  vcpus: number;
  memoryBytes: number;
  diskBytes: number;
}

// Email
//
// A customer has mail domains. Each mail domain has mailboxes, and addresses that send their
// mail to other addresses: aliases and forwarders. The mail server of a server has the mail
// of all customers on that server.

export type MailStatus = "pending" | "active" | "failed" | "removing";

/** A DNS record that the owner of a mail domain adds. */
export interface MailRecord {
  type: string;
  name: string;
  value: string;
  /** "mx", "spf", "dkim" or "dmarc". */
  purpose: string;
  /** Null before the first check of the DNS. */
  found: boolean | null;
}

export interface MailDomain {
  id: string;
  name: string;
  customerId: string;
  serverId: string;
  status: MailStatus;
  /** Mail programs connect to this host name: IMAP on port 993, SMTP on port 465 or 587. */
  mailHost: string;
  records: MailRecord[];
  /** True when the last check found all records. */
  dnsReady: boolean;
  dnsCheckedAt?: string;
  mailboxes: number;
  aliases: number;
  /** The emails that all the mailboxes of the domain sent in this hour, and the limit of the domain. */
  sending: MailSending;
  /** The local part of the address that gets the mail for each address that does not exist, for example "info". Null: no catch-all address. */
  catchAll: string | null;
}

/**
 * The sending limit of a mailbox or a mail domain, from the plan of the customer, and the emails
 * that it sent in the current UTC hour. Each recipient counts as one email. The count comes from
 * the reports of the agents, so it can be some minutes old.
 */
export interface MailSending {
  sentThisHour: number;
  /** 0: no limit. */
  limitPerHour: number;
}

export interface Mailbox {
  id: string;
  address: string;
  localPart: string;
  domainId: string;
  customerId: string;
  status: MailStatus;
  quotaBytes: number;
  /** The size of the messages, from the last report of the server. */
  usedBytes: number;
  /** The emails that the mailbox sent in this hour, and the limit of each mailbox of the customer. */
  sending: MailSending;
  /** Not null: the mail server encrypts each new message with the OpenPGP key of the owner. */
  encryption?: MailEncryption | null;
  /**
   * Not null: the panel made the OpenPGP keys of the mailbox and has the private key, in a form
   * that only a password of the mailbox opens. "passwordCurrent" is false when the private key
   * has an older password.
   */
  privateKey?: { passwordCurrent: boolean } | null;
}

/**
 * The autoresponder of a mailbox. The mail server keeps it, and the webmail changes the same
 * autoresponder: the panel reads it each time.
 */
export interface Autoresponder {
  enabled: boolean;
  /** Null: the subject is "Auto:" and the subject of the message. */
  subject: string | null;
  text: string;
  /** RFC 3339 in UTC. Null: no start, or no end. */
  startsAt: string | null;
  endsAt: string | null;
  /** Not null: the filter rules (Sieve script) that stop while the autoresponder is on, for example the rules of a mail program. The filter rules of the webmail do not stop. */
  filterScript: string | null;
  /** True: the filter rules of filterScript start again when the panel turns off the autoresponder. */
  filterScriptRestarts: boolean;
}

export type AutoresponderInput = Omit<Autoresponder, "filterScript" | "filterScriptRestarts">;

/**
 * A backup of a mailbox: a restic snapshot of all folders and messages, in the repository of
 * the server of the mail domain.
 */
export interface MailboxBackup {
  id: string;
  /** scheduled: the nightly backup. */
  kind: "scheduled" | "manual";
  sizeBytes: number;
  messages: number;
  /** The server whose repository has the snapshot. */
  serverId: string;
  createdAt: string;
  /** The result of the last restore of this backup, or null. */
  lastRestore: MailboxRestore | null;
}

/** What a restore did. A restore adds only the messages that the mailbox does not have. */
export interface MailboxRestore {
  at: string | null;
  added: number;
  /** The messages that the mailbox has already. */
  present: number;
  /** The messages that are larger than the mail server accepts. */
  tooLarge: number;
  failed: number;
}

/** What the mail server found in the OpenPGP public key of a mailbox. */
export interface MailEncryption {
  fingerprints: string[];
  /** For example "OpenPGP v4: RSA-3072, X25519". */
  keyType: string;
  expiresAt: string | null;
  /** For example "expiresSoon", "weakRsa" or "addressMismatch". */
  warnings: string[];
}

export interface MailAlias {
  id: string;
  address: string;
  localPart: string;
  domainId: string;
  customerId: string;
  /** alias: the destinations are mailboxes of the customer. forwarder: they are other addresses. */
  kind: "alias" | "forwarder";
  destinations: string[];
  status: MailStatus;
}

/** The mail server of a server. An administrator turns it on. */
export interface ServerMail {
  hostname: string;
  status: "starting" | "running" | "failed";
  domains: number;
  /** Set when the server is a member of this mail cluster. The cluster controls its mail server. */
  clusterId?: string | null;
  /** The mail settings. A new mail server has the default settings. */
  settings: MailSettings;
}

/** The storage of a server with the storage role (docs/storage.md). */
export interface ServerStorage {
  /** The S3 clients connect to https://<hostname>. */
  hostname: string;
  status: "starting" | "running" | "failed";
  /** The number of storage instances on the server. */
  instances: number;
}

/** The mail settings of a mail server. An administrator sets them. */
export interface MailSettings {
  /** True: the mail server gives each new message a spam score. */
  spamFilter: boolean;
  /** A message with this score or more goes to the junk folder. */
  spamScore: number;
  /** The mail server refuses a message with this score or more. Null: no refusal for the score. */
  rejectScore: number | null;
  /** Null: the mail server sends each message to the mail server of the recipient (port 25). */
  relay: { host: string; port: number; username: string | null; hasPassword: boolean } | null;
  /** The emails each UTC hour from all the mailboxes of the server together. Each recipient counts as one email. 0: no limit. */
  sendsPerHour: number;
  /** True: ClamAV examines each message from the internet, and the mail server refuses a message with malware. */
  virusScan: boolean;
}

/**
 * The values that change the settings. The request replaces all the settings, so it has each
 * value. Leave out the password of the relay to keep it.
 */
export interface MailSettingsInput {
  spamFilter: boolean;
  spamScore: number;
  rejectScore: number | null;
  relay: { host: string; port: number; username: string | null; password?: string | null } | null;
  sendsPerHour: number;
  virusScan: boolean;
}

/** The step of a member in the setup of its mail cluster. */
export type MailClusterStep = "new" | "prepared" | "joined" | "running";

/**
 * A mail cluster: 3 or 5 servers with the email role. Each member has all the mail, so the
 * mail service continues when one server fails. Only an administrator sees the clusters.
 */
export interface MailCluster {
  id: string;
  name: string;
  /** The shared name. The MX records of the mail domains use it. */
  hostname: string;
  status: "setting_up" | "running" | "failed";
  phase: "prepare" | "bootstrap" | "join" | "first" | "rest" | "done";
  error: string | null;
  members: {
    serverId: string;
    serverName: string;
    serverState: string;
    number: number;
    hostname: string;
    endpoint: string;
    address: string;
    region: number;
    step: MailClusterStep;
  }[];
  records: { type: "A" | "AAAA"; name: string; value: string }[];
  domains: number;
  createdAt: string | null;
}

/**
 * starting: the panel makes the database server. failed: the panel could not make it.
 * removing: the panel removes it, and it gets no new database.
 */
export type DatabaseServerStatus = "starting" | "running" | "stopped" | "failed" | "moving" | "removing";

/**
 * A database server of a customer: one container with one engine and its own limits. All the
 * websites of the customer on the same server can connect to it.
 */
export interface DatabaseServer {
  id: string;
  name: string;
  engine: DatabaseEngine;
  /** The version of the engine of a database pack, for example "8.4". Null for a built-in engine. */
  engineVersion: string | null;
  customerId: string;
  /** The server that has the container. */
  serverId: string;
  /** The server that receives the database server, while its status is "moving". */
  movingToServerId?: string | null;
  /** The plan gives the limits and the number of databases. */
  planId: string;
  status: DatabaseServerStatus;
  /** The host name and the port that a website container on the same server connects to. */
  host: string;
  port: number;
  /**
   * The network name and its port, for example "shop-db.internal" and 3306. Each website in a
   * network with the database server connects to them, on the same server and on a different
   * server. Null for a database server with a name that an engine uses.
   */
  networkHost: string | null;
  networkPort: number;
  limits: DatabaseLimits;
  /** The last report of the server. diskSizeBytes is the size of the file system of the data. */
  usage?: { memoryBytes?: number; diskBytes?: number; diskSizeBytes?: number };
  databases: number;
  /** The number of databases that the plan of the database server allows. */
  maxDatabases: number;
  /** The project and the environment of the database server. */
  project?: DatabaseServerProject | null;
  createdAt: string;
}

export interface Database {
  id: string;
  name: string;
  engine: DatabaseEngine;
  websiteId: string;
  sizeBytes: number;
  serverId: string;
  /** The database server of the customer that has the database. */
  databaseServerId?: string;
  /** The host name and the port that the app of the website connects to. */
  host?: string;
  port?: number;
  /** PostgreSQL only: the extensions that the agent made in the database (docs/databases.md). */
  extensions?: string[];
  /** Valkey only: the database number that the app selects. It is not known until the job that makes the database is complete. */
  number?: number;
  /** Valkey only: the number of keys, from the last report of the server. */
  keys?: number;
}

export type DatabasePrivileges = "readonly" | "readwrite";

/** CF-01: the permission of one database user on one database of the same website. */
export interface DatabaseGrant {
  databaseId: string;
  database: string;
  privileges: DatabasePrivileges;
}

export interface DatabaseUser {
  id: string;
  name: string;
  engine: DatabaseEngine;
  websiteId: string;
  /** A user is in one database server. It can have access only to the databases in it. */
  databaseServerId?: string;
  grants: DatabaseGrant[];
  /** FR-502: by default only the website container can connect. */
  access: "website" | "anywhere";
}

export interface Snapshot {
  id: string;
  at: string;
  /** nightly: a scheduled backup ("scheduled" in the API). */
  kind: "nightly" | "manual";
  sizeBytes: number;
  websiteId: string;
  databases: string[];
  /**
   * website: the files and the databases on the server of the website.
   * databases: only the databases in the database servers on a different server. The backup
   * is in the repository of that server.
   */
  part: "website" | "databases";
  /** The server whose repository has the snapshot. */
  serverId?: string;
}

export interface BackupPolicy {
  daily: number;
  weekly: number;
  monthly: number;
  /** G18: the hours in which the panel keeps each scheduled backup of a website with more than one backup each day. */
  hourly?: number;
  time: string;
  target: string;
  /** The restic environment variables. The panel sends them and never reads them back. */
  credentials?: Record<string, string>;
  /** The names of the credentials that are set. */
  credentialNames?: string[];
  /** The number of manual backups that the panel keeps for each website. */
  manual?: number;
  /** Administrators only: each server that has a backup repository, and whether it has its own key. */
  servers?: ServerStorageKey[];
}

/**
 * Second audit, finding F08: the object storage key of one server. A server with no
 * credential names uses the shared key of the backup policy.
 */
export interface ServerStorageKey {
  serverId: string;
  /** The name of the server. */
  server: string;
  /** The restic repository of the server. The key of the server must have access to this path only. */
  repository: string | null;
  credentialNames: string[];
}

/** The certificate method of the panel domain. */
export type PanelCertificateMethod = "internal" | "letsencrypt";

/**
 * The TLS certificate of the panel domain. "internal": the CA of the panel signs it. A browser
 * trusts it after the user adds the root certificate of the CA. "letsencrypt": Let's Encrypt
 * gives it. The domain must be public.
 */
export interface PanelCertificate {
  domain: string;
  /** Null until the agent on the panel server reports. */
  method: PanelCertificateMethod | null;
  /** pending: the edge proxy does not have a certificate of the method yet. */
  state: "valid" | "pending" | "expired";
  expiresAt?: string;
  /** The root certificate of the panel CA in PEM format. */
  caCertificate?: string;
  caSha256?: string;
  reportedAt?: string;
  letsEncryptAvailable: boolean;
  /** The other servers that do not trust the panel CA yet. */
  serversWithoutCa: string[];
  /** The current or the last change of the method. */
  job?: Job;
}

export interface Plan {
  id: string;
  name: string;
  /** The reseller that made the plan. Only the customers below it can have the plan. Null: a plan of the provider. */
  resellerId?: string | null;
  /** The name of that reseller. */
  resellerName?: string | null;
  limits: Limits;
  websites: number;
  /** The number of mailboxes of a customer with the plan. */
  mailboxes: number;
  /** The total size of the mailboxes of a customer with the plan. */
  mailStorageBytes: number;
  /** The number of databases of each database server with the plan. */
  databases: number;
  phpExtensions: string[];
  /** The number of database servers of a customer with the plan. */
  databaseServers: number;
  /** The limits of each database server with the plan. */
  databaseLimits: DatabaseLimits;
  /** The number of DNS zones of a customer with the plan. */
  dnsZones: number;
  /**
   * The number of named private networks of a customer with the plan, in addition to the
   * network "default". 0: the customer has only the network "default". An earlier panel API
   * does not give it.
   */
  networks?: number;
  /**
   * The server group of the new websites of the plan (api/serverGroups.ts). Null: each server
   * that is not reserved. Always null for a user that is not an administrator.
   */
  serverGroupId?: string | null;
  /** The value of each feature of the plan (api/planFeatures.ts), by the key of the feature. */
  features: Record<string, boolean | number>;
  /** The plugins and the theme of each new WordPress site of the plan (docs/wordpress.md#defaults-of-a-plan). */
  wordpressDefaults?: PlanWordPressDefaults;
}

/** Slugs from WordPress.org. A null theme: the WordPress default theme. */
export interface PlanWordPressDefaults {
  plugins: string[];
  theme: string | null;
}

/**
 * A private network of a customer, like a VPC. Each website in the network connects to each
 * other member by its network name, on the same server and on a different server. Each
 * customer has the network "default".
 */
export interface PrivateNetwork {
  id: string;
  customerId: string;
  name: string;
  isDefault: boolean;
  websiteIds: string[];
  databaseServerIds: string[];
}

export interface Customer {
  id: string;
  name: string;
  email: string;
  planId: string;
  role: "reseller" | "owner";
  resellerId?: string;
  /** Only for a reseller: its own plan and the plans that its provider lets it give. */
  allowedPlanIds?: string[];
  createdAt: string;
  suspended: boolean;
  /** White label: the brand that a reseller set. Only a reseller has one. */
  branding?: ResellerBranding;
  brandStatus?: BrandStatus;
}

/**
 * White label: the brand that a person sees. The administrator sets the default brand. The
 * customers of a reseller see only the brand of the reseller.
 */
export interface Brand {
  name: string;
  /** The colour of the buttons and links. White text on it has a contrast of 4.5:1 or more. */
  colour: string;
  /** A data URL of a PNG, JPEG or WebP image, or null. */
  logo: string | null;
  supportEmail: string | null;
  /** The default theme of the users of the brand (docs/interface.md). */
  theme?: ThemeChoice;
  /** The default language of the users of the brand. Null: the language of the browser. */
  locale?: string | null;
  /** True when the panel has the built-in brand: the panel shows the built-in logo. */
  builtIn: boolean;
  source?: "panel" | "reseller";
  panelDomain?: string;
  nameServers?: string[];
  mailHost?: string | null;
}

/** The fields of a brand that a person sets. A missing field has the built-in value. */
export interface BrandFields {
  name?: string;
  colour?: string;
  logo?: string;
  supportEmail?: string;
  theme?: ThemeChoice;
  locale?: string;
}

export interface ResellerBranding extends BrandFields {
  panelDomain?: string;
  /** One host name for each name server of the panel, in the order of the panel host names. */
  nameServers?: string[];
  mailHost?: string;
}

export interface BrandCertificate {
  domain: string;
  method: "letsencrypt" | "internal";
  state: "valid" | "pending" | "expired";
  expiresAt: string | null;
  error: string | null;
  checkedAt: string | null;
}

export interface BrandStatus {
  /** The TLS certificate of the panel domain of the reseller. Null with no panel domain. */
  certificate: BrandCertificate | null;
  /** The domain of the panel. A CNAME record of the reseller panel domain can point to it. */
  panelDomain: string;
  /** The host names of the name servers of the panel. */
  panelNameServers: string[];
  /** The addresses of each name server of the panel. */
  nameServerAddresses: Record<string, string[]>;
}

export type TokenScope =
  | "audit:read"
  | "backups:read"
  | "backups:write"
  | "customers:read"
  | "customers:write"
  | "databases:read"
  | "databases:write"
  | "dns:read"
  | "dns:write"
  | "exports:read"
  | "exports:write"
  | "images:read"
  | "images:write"
  | "mail:read"
  | "mail:write"
  | "notifications:read"
  | "notifications:write"
  | "packs:read"
  | "packs:write"
  | "platform:read"
  | "platform:write"
  | "plugins:read"
  | "plugins:write"
  | "servers:read"
  | "servers:write"
  | "storage:read"
  | "storage:write"
  | "team:read"
  | "team:write"
  | "tokens:read"
  | "tokens:write"
  | "users:read"
  | "users:write"
  | "websites:read"
  | "websites:write";

/**
 * An account export (docs/account-export.md): an archive of the account of a customer with the
 * description of the account, the files of the websites, the dumps of the databases and the
 * DNS zones.
 */
export interface AccountExport {
  id: string;
  customerId: string;
  customerName: string | null;
  /** G18: the snapshot of the download of a backup, or null for an export of the account. */
  backup: { websiteId: string; websiteName: string | null; snapshotId: string; createdAt: string | null } | null;
  /** running: the servers send the parts. ready: the user can download the archive. */
  state: "running" | "ready" | "failed";
  files: boolean;
  databases: boolean;
  /** The progress: each part is the files of a website or the dump of a database. */
  parts: { complete: number; total: number };
  receivedBytes: number;
  sizeBytes: number | null;
  /** The items that are not in the archive, for example the data of a Valkey database. */
  warnings: { item: string; message: string }[];
  error: string | null;
  createdBy: string | null;
  createdAt: string;
  finishedAt: string | null;
  expiresAt: string | null;
}

export interface ApiToken {
  id: string;
  name: string;
  scopes: TokenScope[];
  createdAt: string;
  expiresAt: string;
  lastUsedAt?: string;
  prefix: string;
}

export interface AuditEntry {
  id: string;
  at: string;
  actor: string;
  ip: string;
  action: string;
  target: string;
}

export interface SearchResult {
  kind: "website" | "domain" | "job" | "server" | "image" | "customer";
  label: string;
  detail: string;
  href: string;
}

/** One item of the setup checklist of the panel (GET /setup). */
export interface SetupItem {
  id: "backups" | "totp" | "disk-limits" | "panel-certificate";
  title: string;
  /** not_applicable: the item does not apply to this panel. */
  state: "done" | "open" | "not_applicable";
  /** What occurs while the item is open. */
  effect: string;
  /** The current state, in words. */
  detail: string;
  action: { label: string; target: string };
}

export interface SetupChecklist {
  complete: boolean;
  open: number;
  items: SetupItem[];
}

/** The account of the signed-in user (GET /account). An administrator has no account. */
export interface Account {
  customer: { id: string; name: string; email: string; role: "reseller" | "owner"; suspended: boolean; createdAt: string };
  /** The reseller that gives the service. Undefined: the operator of the panel gives it. */
  provider?: { name: string; email: string };
  plan?: Plan;
  /**
   * For a reseller, websites, databaseServers, mailboxes, mailStorageBytes, dnsZones and networks
   * count the resources of all customers below it too. databases, diskBytes and bandwidthBytes
   * are of the websites of the customer itself.
   */
  usage: { websites: number; databaseServers: number; databases: number; diskBytes: number; customers?: number; dnsZones: number; networks: number; mailboxes: number; mailStorageBytes: number; bandwidthBytes: number };
  /** False when the panel has no object storage for backups. A backup then fails. */
  backupsAvailable: boolean;
  users: ManagedUser[];
}

/** Second audit, finding F09: a change to an administrator account that a different person made. */
export interface SecurityNotice {
  action: string;
  target: string;
  actor: string;
  at: string;
}

/** The password and the TOTP code of the signed-in user, to confirm a change to an administrator. */
export interface Confirmation {
  password: string;
  totp: string;
}

/** One server in the list of the mesh. */
export interface MeshServer {
  id: string;
  name: string;
  location: string | null;
  state: Server["state"];
  /** False for an agent of an earlier release: the server cannot have tunnels. */
  supported: boolean;
  /** False for an agent from before the networks: it cannot operate network members. */
  networks: boolean;
  publicKey: string | null;
  /** The address of the server in the mesh. A server gets it with its first tunnel. */
  address: string | null;
  /** The public IP address for the tunnel traffic. Null: the panel finds it. */
  tunnelAddress: string | null;
  tunnels: number;
  /** True when the server has the mesh state that the panel wants. */
  current: boolean;
}

/** What one server of a tunnel reported about the tunnel. */
export interface MeshTunnelSide {
  serverId: string;
  server: string | null;
  /** Null: the server did not report the tunnel in the last minutes. */
  reachable: boolean | null;
  handshakeAt: string | null;
  roundTripMs: number | null;
}

/** An encrypted tunnel between two servers. */
export interface MeshTunnel {
  id: string;
  state: "up" | "down" | "waiting";
  roundTripMs: number | null;
  /** True when an administrator made the tunnel. False when the panel made it for a network. */
  pinned: boolean;
  /** True when a website on one server uses a database server on the other. */
  inUse: boolean;
  sides: MeshTunnelSide[];
  createdAt: string | null;
}

/** The mesh: the encrypted tunnels between the servers of the panel. */
export interface Mesh {
  /** The address range of the mesh, for example "10.207.0.0/16". */
  range: string;
  /** The UDP port of the tunnels. */
  port: number;
  servers: MeshServer[];
  tunnels: MeshTunnel[];
}

/** A part of the state that the panel reads with its own request (load in live.ts). */
export type LoadPart =
  | "account"
  | "audit"
  | "backupPolicy"
  | "certificates"
  | "customers"
  | "databaseEngines"
  | "databaseServers"
  | "databases"
  | "dnsAccounts"
  | "dnsRecords"
  | "dnsSecondaries"
  | "dnsZones"
  | "exports"
  | "mailAliases"
  | "mailClusters"
  | "mailDomains"
  | "mailboxes"
  | "mesh"
  | "networks"
  | "panelCertificate"
  | "plans"
  | "pluginActions"
  | "pluginPages"
  | "runtimeImages"
  | "setup"
  | "snapshots"
  | "tokens"
  | "usageAlerts"
  | "users";

/** A request of the last load that failed. The other parts of the state are up to date. */
export interface LoadFailure {
  part: LoadPart;
  /** The website of the databases or the snapshots, or the DNS zone of the records. */
  id?: string;
  message: string;
  /** True when the state keeps the data of an earlier load. False when the panel has no data. */
  kept: boolean;
}

export interface State {
  // One field on each line, in alphabetical order, so that two pull requests that add fields do not conflict.
  /** The account of the user. An administrator has none. */
  account?: Account;
  activity: ActivityItem[];
  /** The thresholds of the usage alerts, in percent of each limit. */
  alertSettings: UsageAlertSettings;
  audit: AuditEntry[];
  backupPolicy: BackupPolicy;
  /** White label: the brand that the signed-in user sees. */
  brand?: Brand;
  /** The certificates of the customers that the user can see. */
  certificates: CustomerCertificate[];
  contexts: AccountContext[];
  customers: Customer[];
  /** The built-in database engines and the engines of the database packs. */
  databaseEngines: DatabaseEngineInfo[];
  databaseServers: DatabaseServer[];
  databaseUsers: DatabaseUser[];
  databases: Database[];
  /** The accounts at external DNS providers that the user can use. */
  dnsAccounts: DnsAccount[];
  /** The external DNS providers that the plugins that are on offer. */
  dnsProviders: DnsProvider[];
  /** The secondary DNS servers of the panel. Only an administrator has them. */
  dnsSecondaries?: DnsSecondaries;
  /** The number of records of the DNS template that a new zone of each customer gets, by the ID of the customer. A customer with no template is not in it. */
  dnsTemplateRecords: Record<string, number>;
  /** The DNS zones of the customers that the user can see. */
  dnsZones: DnsZone[];
  /** The account exports that the user can see. A token with no exports scope sees none. */
  exports: AccountExport[];
  images: RuntimeImage[];
  /** The theme and the language that the user chose (api/interface.ts). */
  interface?: InterfacePreferences;
  jobs: Job[];
  /** The requests of the last load that failed. */
  loadFailures: LoadFailure[];
  mailAliases: MailAlias[];
  mailClusters: MailCluster[];
  mailDomains: MailDomain[];
  mailboxes: Mailbox[];
  /** The mesh. Only an administrator has it. */
  mesh?: Mesh;
  /** The host names of the DNS servers of the panel. Empty: the panel has no DNS server. */
  nameServers: string[];
  /** The private networks of the customers that the user can see. */
  networks: PrivateNetwork[];
  notifications: Notification[];
  panelCertificate: PanelCertificate;
  /** The host name of the panel, for the join command and the DNS hints. */
  panelDomain: string;
  plans: Plan[];
  /** The actions of the plugins that are on, for the role of the user. */
  pluginActions: PluginAction[];
  /** The pages of the plugins that are on, for the role of the user. */
  pluginPages: PluginPage[];
  /**
   * For each website, the IDs of the database servers on a different server that the website
   * can use. The website connects to them by their network names.
   */
  remoteDatabaseServers: Record<string, string[]>;
  rollout?: Rollout;
  /** Changes that a different person made to the administrator accounts in the last 7 days. */
  securityNotices: SecurityNotice[];
  servers: Server[];
  session: {
    signedIn: boolean;
    /** The panel has a session but has not loaded the data yet. */
    loading?: boolean;
    /** The user has a temporary password. The panel shows only the form for a new password. */
    mustChangePassword?: boolean;
    /**
     * The user is an administrator or a reseller with no TOTP. The panel shows only the page
     * that sets up TOTP (second audit, finding F09).
     */
    totpSetupRequired?: boolean;
    user: User;
    contextId: string;
    /** The error of the last load from the API. The panel then shows the data of the load before it. */
    loadError?: string;
  };
  /** The setup checklist. Only an administrator has it. */
  setup?: SetupChecklist;
  snapshots: Snapshot[];
  tokens: ApiToken[];
  totpEnabled: boolean;
  /** The open usage alerts that the user can see. */
  usageAlerts: UsageAlert[];
  /** The users that the signed-in user can see (audit finding B5). */
  users: ManagedUser[];
  websites: Website[];
}

// Files, logs, cron jobs and deploys of a website. The panel reads them when the user opens
// their page. They are not in the state of the store.

/** A file or a directory in the files of a website. A path starts with "/", the website directory. */
export interface FileEntry {
  name: string;
  path: string;
  type: "file" | "directory" | "link" | "other";
  sizeBytes: number;
  modifiedAt: string;
  mode: string;
  /** The target of a link. */
  target?: string | null;
}

export interface FileList {
  path: string;
  entries: FileEntry[];
  /** True when the directory has more entries than the panel shows. */
  truncated: boolean;
}

export interface FileContent {
  file: FileEntry;
  encoding: "utf8" | "base64";
  content: string;
}

/** The sources of the logs: the access log of the edge proxy, and the output and the errors of the containers. */
export type LogSource = "access" | "output" | "error";

/** A request in the access log of the edge proxy. */
export interface AccessEntry {
  client: string;
  method: string;
  host: string;
  /** The path and the query. */
  uri: string;
  proto: string;
  status: number;
  sizeBytes: number;
  durationMs: number;
  userAgent: string;
  referer: string;
}

export interface LogEntry {
  at: string;
  source: LogSource;
  /** The line of a container. Empty for a request. */
  text: string;
  access: AccessEntry | null;
}

export interface LogCount {
  value: string;
  count: number;
}

/** The counts of all the entries that agree with a search, on all pages. */
export interface LogSummary {
  total: number;
  sources: Record<LogSource, number>;
  statuses: Record<"1xx" | "2xx" | "3xx" | "4xx" | "5xx", number>;
  topPaths: LogCount[];
  topClients: LogCount[];
  sizeBytes: number;
  /** The time of the oldest entry that the server keeps. */
  oldest: string | null;
}

export interface LogSearchResult {
  /** The newest entry first. */
  entries: LogEntry[];
  /** The cursor of the next page of older entries. */
  next: string | null;
  summary: LogSummary | null;
}

/** A search of the logs. An empty value is no filter. */
export interface LogQuery {
  sources?: LogSource[];
  q?: string;
  /** Status codes or classes, for example "404" or "5xx". */
  status?: string[];
  method?: string[];
  /** An IP address or a network, for example "203.0.113.0/24". */
  client?: string;
  from?: string;
  to?: string;
  cursor?: string;
  limit?: number;
  summary?: boolean;
}

export type FirewallMode = "off" | "detect" | "block";

/** The protection of a website in the edge proxy. The API never gives the passwords. */
export interface WebsiteSecurity {
  firewall: { mode: FirewallMode; excludedRules: number[]; skippedPaths: string[] };
  ipRules: { allow: string[]; block: string[] };
  protectedPaths: { path: string; users: { name: string }[] }[];
  signInLimit: { requestsPerMinute: number; paths: string[] };
  /** With addresses, only these addresses open /wp-admin and /wp-login.php. */
  wordpressAdmin: { allow: string[] };
}

/** A change of the protection. Each part replaces the part that the website has. */
export interface WebsiteSecurityChange {
  firewall?: { mode: FirewallMode; excludedRules?: number[]; skippedPaths?: string[] };
  ipRules?: { allow?: string[]; block?: string[] };
  /** A user with no password keeps the password that the same user of the same path has. */
  protectedPaths?: { path: string; users: { name: string; password?: string | null }[] }[];
  signInLimit?: { requestsPerMinute: number; paths?: string[] };
  wordpressAdmin?: { allow: string[] };
}

/** A request that the firewall blocked or detected. */
export interface FirewallEvent {
  at: string | null;
  clientIp: string;
  /** Only an event that the firewall blocked has the host. */
  host: string | null;
  uri: string;
  action: "blocked" | "detected";
  score: number;
  rules: { id: number; message: string; data: string }[];
}

export type MalwareScanState = "running" | "clean" | "infected" | "failed";

/** One malware scan of the files of a website (MalwareScans::forApi). */
export interface MalwareScan {
  id: string;
  trigger: "manual" | "scheduled";
  state: MalwareScanState;
  scannedFiles: number;
  infectedFiles: number;
  /** The number of files that ClamAV could not read. */
  errors: number;
  signatures: number;
  engine: string | null;
  /** The path is a path in the directory of the website, as in the file manager. */
  findings: { path: string; signature: string; removed: boolean }[];
  /** True when the scan found more files than the findings have. */
  truncated: boolean;
  error: string | null;
  jobId: string | null;
  startedAt: string;
  finishedAt: string | null;
}

export type MalwareScanSchedule = "weekly" | "off";

export interface MalwareScans {
  schedule: MalwareScanSchedule;
  nextScanAt: string | null;
  /** The newest first. */
  scans: MalwareScan[];
}

export interface CronJob {
  id: string;
  schedule: string;
  command: string;
  enabled: boolean;
  lastRunAt: string | null;
  lastResult: "ok" | "failed" | null;
  lastExitCode: number | null;
  lastOutput: string | null;
}

/** FR-206: a plugin or a theme of a WordPress site. */
export interface WordPressItem {
  name: string;
  title: string;
  status: string;
  version: string;
  /** The version of the available update, or null. */
  update: string | null;
}

/** The last update of a WordPress site. "rolledBack": the agent put back the restore point. */
export interface WordPressUpdate {
  jobId: string | null;
  at: string;
  automatic: boolean;
  core: "" | "minor" | "latest";
  plugins: string[];
  themes: string[];
  state: "succeeded" | "rolledBack" | "failed";
  from?: string | null;
  to?: string | null;
  error?: string | null;
}

export type WordPressCorePolicy = "off" | "minor" | "all";

export interface WordPressAutoUpdates {
  core: WordPressCorePolicy;
  plugins: boolean;
  themes: boolean;
}

/** WordPress in the document root of a website. */
export interface WordPressSite {
  /** copying: the panel makes the WordPress site of a new staging copy. */
  status: "installing" | "checking" | "copying" | "ready" | "failed";
  version: string | null;
  /** The newest version of the same major version, or null. */
  coreMinor: string | null;
  /** The newest version of WordPress, when it is a new major version. */
  coreLatest: string | null;
  siteUrl: string | null;
  adminUrl: string | null;
  adminUser: string | null;
  databaseId: string | null;
  plugins: WordPressItem[];
  themes: WordPressItem[];
  /** WP_DEBUG in wp-config.php at the last check, or null when the panel does not know it. */
  debug: boolean | null;
  /** The object cache: Redis Object Cache with a Valkey database of the website (docs/wordpress.md#object-cache). */
  objectCache: WordPressObjectCache;
  checkedAt: string | null;
  autoUpdates: WordPressAutoUpdates;
  lastUpdate: WordPressUpdate | null;
  /** The files with no uploads, and the database, from before the last update. */
  /** publishedFrom: the staging copy whose publish saved the restore point. */
  restorePoint: { at: string; version: string | null; database: boolean; publishedFrom?: string } | null;
  error: string | null;
}

/** The object cache of a WordPress site. The database is there from the request to turn it on until it is off. */
export interface WordPressObjectCache {
  on: boolean;
  databaseId: string | null;
  database: string | null;
}

/** One WP-CLI command that a user ran, with its output. */
export interface WpCliCommand {
  id: string;
  command: string;
  status: "running" | "done" | "failed";
  exitCode: number | null;
  output: string | null;
  ranAt: string | null;
  createdAt: string | null;
  user: string | null;
  jobId: string;
}

/** The first administrator of a new WordPress site. The API gives the password one time. */
export interface WordPressAdmin {
  user: string;
  password: string;
  loginUrl: string;
}

export interface WordPressState {
  wordpress: WordPressSite | null;
  commands: WpCliCommand[];
  /** The ID of the open WordPress job of the website, or null. */
  busy: string | null;
  /** The plugins and the theme that the plan of the website gives to a new install. */
  planDefaults?: PlanWordPressDefaults;
}

/** One entry of the command log of a website: a command that a user ran with "Run a command". */
export interface WebsiteCommand {
  id: string;
  websiteId: string;
  /**
   * "run": the action "Run a command". "terminal": a command that a user typed in the web
   * terminal. It has no exit code and no output: the recording of the session has the output.
   * "ssh": a command of an SSH session. It has no output. The first command of a session with
   * no shell gets the exit code of the session when the session ends.
   */
  source: "run" | "ssh" | "terminal";
  /** The session of the web terminal or of SSH of a command from a session. */
  sessionId: string | null;
  command: string;
  /** "done": the command ran. "failed": the command did not start. */
  state: "running" | "done" | "failed";
  exitCode: number | null;
  /** True when the server stopped the command at its time limit. */
  timedOut: boolean;
  timeoutSeconds: number | null;
  /** Who ran the command. A user who must not see the person gets a role name in its place. */
  actor: string;
  ip: string | null;
  jobId: string | null;
  createdAt: string;
  startedAt: string | null;
  finishedAt: string | null;
  /** The end of the output. Only the answer for one entry has it. */
  output?: string | null;
}

/** A page of the command log, the newest command first. */
/** A session of the web terminal or of the SSH shell of a website. */
export interface TerminalSession {
  id: string;
  websiteId: string;
  /** "web": the web terminal. "ssh": a session of the SSH shell. */
  kind: "web" | "ssh";
  /**
   * The kind of an SSH session: "shell" (a shell with a terminal), "command" (a command with a
   * terminal), "exec" (a command or a shell with no terminal) or "sftp". Null for the web terminal.
   */
  mode: "shell" | "command" | "exec" | "sftp" | null;
  /** "opening": the server connects. "failed": the terminal did not open. */
  state: "opening" | "open" | "ended" | "failed";
  /**
   * Who opened the terminal. A user who must not see the person gets a role name in its place.
   * An SSH session has "SSH key", the client address and no job.
   */
  actor: string;
  ip: string | null;
  jobId: string | null;
  /** The text that the browser showed at the end, for example "The shell ended.". */
  endReason: string | null;
  exitCode: number | null;
  commandCount: number;
  /** A session with no terminal ("exec" and "sftp") has no recording. */
  hasRecording: boolean;
  /** True when the recording stopped at its maximum size (1 MiB). */
  recordingCut: boolean;
  createdAt: string;
  startedAt: string | null;
  endedAt: string | null;
}

/** The answer when a user opens the terminal: the browser connects at once to the WebSocket. */
export interface TerminalOpening {
  session: TerminalSession;
  /** The path of the WebSocket on the panel domain, for example "/api/terminal/<id>/browser". */
  path: string;
  /** The ticket for the WebSocket. It is good for one connection and for 60 seconds. */
  ticket: string;
}

export interface TerminalSessionPage {
  data: TerminalSession[];
  meta: { currentPage: number; lastPage: number; total: number };
}

export interface CommandLogPage {
  data: WebsiteCommand[];
  meta: { currentPage: number; lastPage: number; total: number };
}

/** How a deploy starts: by hand, with a signed webhook, or with a check of the branch on a schedule. */
export type DeployTrigger = "manual" | "webhook" | "schedule";

/** "commands": a deploy runs the build commands. "dockerfile": a deploy builds the image of the website from a Dockerfile. */
export type BuildMode = "commands" | "dockerfile";

export interface GitSource {
  repository: string;
  /** The GitHub account and the repository of a source that deploys with the GitHub App, or null. */
  github: GitSourceGitHub | null;
  branch: string;
  /** The directory in the repository that the web server serves. */
  webDirectory: string;
  trigger: DeployTrigger;
  /** The interval of the branch check, for the trigger "schedule". */
  checkMinutes: number;
  /** The last branch check, and its error. */
  checkedAt: string | null;
  checkError: string | null;
  buildCommands: string[];
  /** A command that changes the database. It runs before the switch. */
  migrationCommand: string | null;
  buildMode: BuildMode;
  /** The path of the Dockerfile in the repository, for the build mode "dockerfile". */
  dockerfile: string;
  /** The directory of the repository that the build gets. "." is the top. */
  buildContext: string;
  /** The HTTP port of the image that the build makes. */
  containerPort: number;
  /** The public key that gives read access to the repository. Null for a source with a GitHub account. */
  deployKey: string | null;
  /** Only a token that can change websites gets the address and the secret. Null for a source with a GitHub account. */
  webhookUrl: string | null;
  webhookSecret: string | null;
  /** True when a push came during a deploy. The panel deploys it next. */
  deployQueued: boolean;
  /** The names of the secrets. The API does not give the values. */
  secrets: string[];
  /** The secrets whose values are in a secret manager. */
  secretReferences: SecretRef[];
}

export interface Release {
  id: string;
  branch: string;
  commit: string | null;
  message: string | null;
  state: "building" | "ready" | "failed" | "removed";
  live: boolean;
  trigger: DeployTrigger;
  /** True when the deploy ran the migration command. */
  migration: boolean;
  /** The failed health check after a migration. The website kept this release. */
  healthError: string | null;
  durationSeconds: number | null;
  /** The ID of the image that the deploy built from a Dockerfile. */
  imageId?: string | null;
  /** The last vulnerability scan of the built image (docs/image-scans.md). */
  imageScan?: ImageScanSummary | null;
  error: string | null;
  jobId: string | null;
  createdAt: string;
}

export interface Deploy {
  source: GitSource | null;
  releases: Release[];
  /** True when the website can build its image from a Dockerfile: it runs a container image, and its plan permits it. */
  canBuildImage?: boolean;
  /** True when the panel scans the images for vulnerabilities (docs/image-scans.md). */
  imageScansEnabled?: boolean;
}

/** The pull request of a preview website. The panel removes the preview when the pull request closes. */
export interface PreviewOf {
  /** The website of the Git source. */
  websiteId: string;
  number: number;
  branch: string;
  title: string;
  /** The page of the pull request on the Git host. */
  url: string | null;
}

export interface PreviewSettings {
  enabled: boolean;
  /** Each preview gets the name pr-<number>.<domain>. */
  domain: string | null;
  /** The largest number of previews at the same time. */
  limit: number;
  /** True: the previews get the environment variables and the build secrets of the website. */
  copyEnvironment: boolean;
}

export type PreviewState = "creating" | "deploying" | "live" | "failed" | "removing";

/** The preview website of one pull request. */
export interface Preview {
  number: number;
  title: string;
  /** The head branch of the pull request. */
  branch: string;
  url: string | null;
  /** The comment of the panel on the pull request on GitHub, or null. */
  commentUrl: string | null;
  /** The preview website. Null when the panel could not make it: "error" has the cause. */
  websiteId: string | null;
  name: string | null;
  state: PreviewState;
  /** The last deploy of the preview. */
  release: Release | null;
  error: string | null;
  createdAt: string;
  updatedAt: string;
}

export interface Previews {
  /** Null when the website has no Git source, or is a preview itself. */
  settings: PreviewSettings | null;
  suggestedDomain: string | null;
  maxLimit: number;
  previews: Preview[];
}

// Plugins: programs outside the panel with their own token (docs/plugins.md). The panel
// reads the list of plugins when an administrator opens the Plugins page.

export type PluginEvent =
  | "audit.recorded" | "job.finished"
  | "website.created" | "website.changed" | "website.removed"
  | "website.transferred"
  | "domain.added" | "domain.verified" | "domain.removed"
  | "database.created" | "database.removed"
  | "backup.started" | "restore.started" | "deploy.started"
  | "customer.created" | "customer.changed" | "user.created";

/** A before hook: the panel asks the plugin before the change, and the plugin can refuse it. */
export type PluginHookEvent =
  | "website.creating"
  | "website.removing"
  | "website.transferring"
  | "domain.adding"
  | "database.creating"
  | "customer.creating";

export interface PluginHook {
  event: PluginHookEvent;
  path: string;
  /** What the panel does when the plugin does not answer in 5 seconds. */
  onError: "allow" | "refuse";
}

export type PluginActionTarget = "website" | "server" | "customer";

/** A button of a plugin on the page of a website, a server or a customer. */
export interface PluginAction {
  pluginId: string;
  pluginName: string;
  id: string;
  title: string;
  target: PluginActionTarget;
  /** A question that the panel asks before it runs the action. */
  confirm: string | null;
  roles: Role[];
}

/** The answer of a plugin to an action. The URL is on the address of the plugin. */
export interface PluginActionResult {
  message: string;
  url: string | null;
}

/** A page of a plugin. The panel opens it in a frame with the origin of the plugin. */
export interface PluginPage {
  pluginId: string;
  pluginName: string;
  id: string;
  title: string;
  url: string;
  origin: string;
  roles: Role[];
}

/** A public key of a publisher that an administrator trusts for plugins and packs. */
export interface TrustedKey {
  id: string;
  name: string;
  fingerprint: string;
  publicKey: string;
  createdAt: string;
}

export interface PluginDelivery {
  id: string;
  event: PluginEvent | "plugin.test";
  state: "pending" | "delivered" | "failed";
  attempts: number;
  responseStatus: number | null;
  error: string | null;
  payload: { id: string; event: string; createdAt: string; data: Record<string, unknown> };
  createdAt: string;
  deliveredAt: string | null;
}

export interface PluginManifest {
  schema: 1;
  slug: string;
  name: string;
  version: string;
  publisher: string;
  description: string;
  scopes: string[];
  events: PluginEvent[];
  webhook: string | null;
  pages: { id: string; title: string; path: string; roles: Role[] }[];
  actions: { id: string; title: string; target: PluginActionTarget; path: string; roles: Role[]; confirm: string }[];
  hooks: PluginHook[];
  /** An image for the panel to run. The digest is in the signed manifest. */
  image: PluginImage | null;
  commands: { name: string; description: string }[];
}

export interface PluginImage {
  ref: string;
  digest: string;
  port: number;
}

/** Where to run a new plugin: on a host of the administrator, or in a container of the panel. */
export type PluginPlacement = { hosted: false; baseUrl: string } | { hosted: true; serverId: string | null; host: string };

export interface Plugin {
  id: string;
  slug: string;
  name: string;
  version: string;
  publisher: string;
  description: string;
  enabled: boolean;
  baseUrl: string;
  webhookUrl: string | null;
  scopes: string[];
  events: PluginEvent[];
  pages: PluginPage[];
  actions: PluginAction[];
  hooks: PluginHook[];
  image: PluginImage | null;
  /** The container of a plugin that the panel runs, or null for a plugin outside the panel. */
  hosting: { serverId: string | null; serverName: string | null; host: string; status: "starting" | "running" | "stopped" | "failed" | "removing" } | null;
  commands: { name: string; description: string }[];
  signedBy: TrustedKey | null;
  tokenExpiresAt: string | null;
  tokenLastUsedAt: string | null;
  deliveries: { delivered: number; pending: number; failed: number; last: PluginDelivery | null };
  createdAt: string;
  updatedAt: string;
}

/** The answer to an install or to new credentials. The panel shows the token and the secret one time. */
export interface PluginCredentials {
  plugin: Plugin;
  /** Null for a plugin that the panel runs: its container gets the values. */
  token: string | null;
  webhookSecret: string | null;
}

/** The token of a plugin page, for the user who opens it. */
export interface PluginPageSession {
  token: string;
  expiresAt: string;
  scopes: string[];
  page: PluginPage;
  user: { id: number; name: string; role: Role; customerId: string | null };
}

// Usage history and usage alerts. The panel reads the history when the user opens a graph.

export type UsageRange = "24h" | "7d" | "30d" | "90d" | "1y";
export type UsageSubject =
  | "database_server"
  | "mail_domain"
  | "mailbox"
  | "server"
  | "website";
export type UsageResource =
  | "bandwidth"
  | "cpu"
  | "disk"
  | "memory"
  | "processes"
  // The emails that a mailbox or a mail domain sent in one UTC hour, for its sending limit.
  | "sends"
  // The size of a mailbox (FR-603).
  | "storage";

/** One point of a graph. A value is null when no report is in the point. */
export interface UsagePoint {
  at: string;
  cpuPercent: number | null;
  cpuMaxPercent: number | null;
  memoryBytes?: number | null;
  memoryMaxBytes?: number | null;
  memoryPercent?: number | null;
  memoryMaxPercent?: number | null;
  diskBytes?: number | null;
  diskPercent?: number | null;
  processes?: number | null;
  bytesIn?: number | null;
  bytesOut?: number | null;
}

export interface UsageHistory {
  range: UsageRange;
  stepMinutes: number;
  from: string;
  to: string;
  points: UsagePoint[];
  limits?: Partial<Limits>;
  bandwidth?: { month: string; bytes: number; limitBytes: number };
  alerts: UsageAlert[];
}

export interface UsageAlert {
  id: string;
  subjectType: UsageSubject;
  subjectId: string;
  subjectName: string | null;
  customerId: string | null;
  serverId: string | null;
  resource: UsageResource;
  level: "warning" | "critical";
  used: number;
  limit: number;
  percent: number;
  usedText: string;
  limitText: string;
  openedAt: string;
  updatedAt: string;
  resolvedAt: string | null;
}

export interface UsageAlertSettings {
  warningPercent: number;
  criticalPercent: number;
}

// Packs (docs/packs.md): signed manifests from publishers that add a website runtime.

export interface PackRef { id: string; slug: string; name: string; version: string }

/**
 * The runtime contract of a pack. "cf-runtime/1" adds a runtime of the type "app", which runs
 * the start command of the website. "cf-php/1" adds versions of PHP to the built-in PHP runtime
 * in "family". The keys of the other contract are empty.
 */
export interface PackRuntime { contract: "cf-runtime/1" | "cf-php/1" | (string & {}); type: "app" | ""; defaultCommand: string; defaultInstall: string; family: string }

/** The key that signed a pack. "release" is true for the release key of Cloudfactory. */
export interface PackSigner { name: string; fingerprint: string | null; release: boolean }

export interface PackImage {
  /** Null for an image of a database pack: it is not a website image. */
  id: string | null;
  name: string;
  version: string;
  reference: string;
  tag: string;
  digest: string;
  /** A new digest from a new version of the pack. A website uses the image, so it waits for a rollout. */
  availableDigest: string | null;
  supportEndsAt: string | null;
  websites: number;
  /** The number of database servers with this version (database packs only). */
  databaseServers: number;
}

/**
 * The engine of a database pack (cf-database/1). Its database servers get the host ports from
 * firstPort to lastPort on the address of each customer.
 */
export interface PackDatabase { contract: string; port: number; dataDir: string; firstPort: number; lastPort: number; databaseServers: number }

/**
 * The app of an app pack (cf-pack/3, cf-app/1), with the defaults of the contract. The panel
 * installs the app in a new website with a built-in runtime. The first runtime, version and
 * database are the defaults.
 */
export interface PackApp {
  contract: string;
  version: string;
  runtimes: { runtime: "frankenphp" | "apache-php-fpm" | "node" | "python"; versions: string[] }[];
  /**
   * The engines that the customer can select, the first is the default. An engine is "mariadb",
   * "postgresql", "none" or the name of a database pack. [{ engine: "none" }] when the app has
   * no database.
   */
  databases: { engine: string; environment: Record<string, string> }[];
  fields: ("title" | "adminUser" | "adminEmail" | "locale" | "timezone")[];
  /** The names of more secrets. Each one gives the placeholder {secret.NAME}. */
  secrets: string[];
  /** The smallest memory limit and disk limit of the website in MiB. */
  minMemory: string | null;
  minDisk: string | null;
  /** Null for Node.js and Python. */
  documentRoot: string | null;
  phpExtensions: string[];
  archives: { url: string; sha256: string; path: string; strip: string }[];
  build: string[];
  /** The start command of a Node.js or Python website. Null for PHP. */
  start: string | null;
  /** The environment variables of the website. A value can have placeholders, for example {url}. */
  environment: Record<string, string>;
  setup: string[];
  cron: { schedule: string; command: string }[];
  /** The commands before each backup of the files, and after each restore of the files. */
  backup: string[];
  restore: string[];
  adminPath: string;
  health: string;
  /** A text that the answer of the health check must contain. */
  healthContains: string | null;
  /** The longest wait in seconds for the health check after a start. */
  startTimeout: string;
}

/** The state of a pack on a web server: the server loaded it, waits for it, or failed to load it. */
export interface PackServer { id: string; name: string; version: string | null; state: "installed" | "pending" | "failing" }

export interface Pack {
  id: string;
  slug: string;
  name: string;
  version: string;
  publisher: string;
  description: string | null;
  signed: boolean;
  signedBy: PackSigner | null;
  /** runtime: the pack adds a website runtime. database: the pack adds a database engine. app: the pack adds an app. */
  kind: "runtime" | "database" | "app";
  /** The keys are empty for a database pack and an app pack. */
  runtime: PackRuntime;
  /** Null for a runtime pack and an app pack. */
  database: PackDatabase | null;
  /** Null for a runtime pack and a database pack. */
  app: PackApp | null;
  /** An app pack has no images. */
  images: PackImage[];
  servers: PackServer[];
  installedBy: string | null;
  installedAt: string;
  updatedAt: string;
}

/** A manifest as the panel reads it, before an install. */
export interface PackManifest {
  contract: string;
  kind: "runtime" | "database" | "app";
  slug: string;
  name: string;
  version: string;
  publisher: string;
  description: string;
  runtime: PackRuntime;
  database: { contract: string; port: number; dataDir: string } | null;
  app: PackApp | null;
  images: { version: string; ref: string; repository: string; tag: string; digest: string; supportEndsAt: string | null }[];
}
