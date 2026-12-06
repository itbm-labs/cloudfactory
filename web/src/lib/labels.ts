import type { BuiltInDatabaseEngine, CertificateOrderStage, CertificateSource, CustomerCertificate, DatabaseEngine, DatabaseEngineInfo, DatabaseServerStatus, DnsDelegation, DnsRecordType, DnsZoneStatus, Domain, HostUpdatePolicy, JobState, MailStatus, PackRuntime, RuntimeImage, RuntimeKind, ServerRole, ServerState, UpdatePolicy, WebsiteKind, WebsiteStatus } from "../api/types";
import type { Tone } from "../components/ui";
import { daysUntil, longDate, relativeTime } from "./format";

export const WEBSITE_STATUS: Record<WebsiteStatus, { label: string; tone: Tone }> = {
  running: { label: "Running", tone: "success" },
  stopped: { label: "Stopped", tone: "neutral" },
  starting: { label: "Starting", tone: "info" },
  stopping: { label: "Stopping", tone: "info" },
  failed: { label: "Failed", tone: "danger" },
  moving: { label: "Moving", tone: "info" },
};

export const JOB_STATE: Record<JobState, { label: string; tone: Tone }> = {
  queued: { label: "Queued", tone: "neutral" },
  running: { label: "In progress", tone: "info" },
  succeeded: { label: "Done", tone: "success" },
  failed: { label: "Failed", tone: "danger" },
};

/** A job that waits for the server, or that the server does now. The panel shows the two as work in progress. */
export const jobActive = (job: { state: JobState }): boolean => job.state === "queued" || job.state === "running";

export const SERVER_STATE: Record<ServerState, { label: string; tone: Tone }> = {
  healthy: { label: "Healthy", tone: "success" },
  updating: { label: "Updating", tone: "info" },
  agent_update: { label: "Agent update ready", tone: "warning" },
  rebooting: { label: "Rebooting", tone: "info" },
  joining: { label: "Joining", tone: "info" },
  degraded: { label: "Degraded", tone: "warning" },
  offline: { label: "Offline", tone: "danger" },
  lost: { label: "Lost", tone: "neutral" },
};

export const SERVER_ROLE: Record<ServerRole, string> = {
  web: "web",
  database: "database",
  email: "email",
  dns: "DNS",
  backup: "backups",
  storage: "storage",
};

export function roleList(roles: ServerRole[]): string {
  const text = roles.map((r) => SERVER_ROLE[r]).join(", ");
  return text.charAt(0).toUpperCase() + text.slice(1);
}

export const RUNTIME_KIND: Record<RuntimeKind, string> = {
  frankenphp: "FrankenPHP",
  "apache-php-fpm": "Apache + PHP-FPM",
  node: "Node.js",
  python: "Python",
  oci: "OCI image",
  static: "Static files",
  app: "Runtime",
};

/** The built-in PHP runtimes. A PHP pack (cf-php/1) adds versions of PHP to one of them. */
export const PHP_FAMILIES: RuntimeImage["family"][] = ["frankenphp", "apache-php-fpm"];

/** True for a pack that adds versions of PHP to a built-in PHP runtime (cf-php/1), not a runtime of its own. */
export const isPhpPack = (runtime: PackRuntime) => runtime.contract === "cf-php/1";

/** The name of a built-in PHP runtime, for example "Apache + PHP-FPM". */
export const phpFamilyName = (family: string) => (family === "frankenphp" || family === "apache-php-fpm" ? RUNTIME_KIND[family] : family);

/**
 * True when a public certificate authority gives certificates for the name. The API and the
 * agent have the same rule (PanelCertificate::publicName, caddy.PublicName). For a different
 * name, for example shop.test, the CA of the panel signs the certificate.
 */
export function publicName(name: string): boolean {
  const n = name.toLowerCase().replace(/\.$/, "");
  if (!n.includes(".") || /^[\d.]+$/.test(n) || n.includes(":")) return false;
  return ![".localhost", ".local", ".internal", ".home.arpa", ".test", ".example", ".invalid"].some((suffix) => n.endsWith(suffix));
}

/** Audit item U12: the text for a valid certificate that the CA of the panel signed. */
export const PANEL_CA_NOTE = "panel CA, not trusted by browsers";

type CertificateOf = Pick<Domain, "certificate" | "dnsPointsHere"> & { name?: string };

/** True when the CA of the panel signed the certificate of the domain. */
const fromPanelCa = (d: CertificateOf) => d.name !== undefined && !publicName(d.name);

/** Short certificate text for the website list. */
/** The words for a website with no public address. */
export const WEBSITE_KIND: Record<WebsiteKind, string> = { public: "Website", private: "Private website", worker: "Background worker" };

export function certificateText(d: CertificateOf): string {
  const c = d.certificate;
  switch (c.state) {
    case "valid":
      if (fromPanelCa(d)) return `Valid (${PANEL_CA_NOTE})`;
      return c.expiresAt ? `Valid · renews in ${daysUntil(c.expiresAt)} days` : "Valid";
    case "renewed":
      return c.renewedAt ? `Renewed ${relativeTime(c.renewedAt)}` : "Renewed";
    case "pending":
      // The DNS is correct: the edge proxy gets the certificate now. This takes some minutes at most.
      return d.dnsPointsHere ? "Getting the certificate" : "Waiting for DNS";
    case "failed":
      return "No certificate: the request failed";
    case "not_needed":
      return "Not needed while stopped";
  }
}

export function certificateUntil(d: CertificateOf, websiteFailed = false): string {
  const c = d.certificate;
  // The panel could not make the website, so the edge proxy does not know the domain. Before,
  // the text was "certificate waits for DNS", which sent the user to the DNS.
  if (websiteFailed && c.state === "pending") return "no certificate yet";
  if ((c.state === "valid" || c.state === "renewed") && fromPanelCa(d)) return `certificate valid (${PANEL_CA_NOTE})`;
  if (c.state === "valid" || c.state === "renewed") return c.expiresAt ? `certificate valid until ${longDate(c.expiresAt)}` : "certificate valid";
  // Before, this text was "certificate waits for DNS" also when the DNS was correct.
  if (c.state === "pending") return d.dnsPointsHere ? "the edge proxy gets the certificate" : "certificate waits for DNS";
  if (c.state === "failed") return "the edge proxy could not get a certificate";
  return "no certificate";
}


export const POLICY_LABEL: Record<UpdatePolicy, string> = {
  automatic: "Automatic",
  security_automatic: "Security fixes: automatic, in the window",
  manual: "Manual",
};

export const HOST_POLICY_LABEL: Record<HostUpdatePolicy, string> = {
  security: "Security updates only",
  all: "All updates",
  manual: "Manual",
};

/** The name of each built-in database engine. */
export const ENGINE_NAME = { mariadb: "MariaDB", postgresql: "PostgreSQL", valkey: "Valkey" } as const;

/**
 * The built-in engines and their features. The panel uses them until it has the list from the
 * API, and with a panel API of an earlier release.
 */
export const BUILT_IN_ENGINES: DatabaseEngineInfo[] = [
  { engine: "mariadb", name: "MariaDB", port: 3306, pack: null, versions: [], users: true, moves: true, adminer: true, anywhere: true },
  { engine: "postgresql", name: "PostgreSQL", port: 5432, pack: null, versions: [], users: true, moves: true, adminer: true, anywhere: false },
  { engine: "valkey", name: "Valkey", port: 6379, pack: null, versions: [], users: false, moves: true, adminer: false, anywhere: false },
];

const isBuiltIn = (engine: DatabaseEngine): engine is BuiltInDatabaseEngine => engine in ENGINE_NAME;

/** The features of an engine. An engine that the panel does not know (a removed pack) has no features. */
export function engineInfo(engines: DatabaseEngineInfo[], engine: DatabaseEngine): DatabaseEngineInfo {
  return engines.find((e) => e.engine === engine) ?? BUILT_IN_ENGINES.find((e) => e.engine === engine)
    ?? { engine, name: engine, port: 0, pack: null, versions: [], users: false, moves: false, adminer: false, anywhere: false };
}

/** The name of an engine for people: "MariaDB", or the name of its database pack, for example "MySQL". */
export function engineName(engines: DatabaseEngineInfo[], engine: DatabaseEngine): string {
  return isBuiltIn(engine) ? ENGINE_NAME[engine] : engineInfo(engines, engine).name;
}

/** The host name of a built-in engine on the server of a website. A pack engine has none: the websites use the network name. */
export function engineHost(engine: DatabaseEngine): string | undefined {
  return isBuiltIn(engine) ? DATABASE_HOST[engine] : undefined;
}

/** The host name that a website container connects to, for each database engine. */
export const DATABASE_HOST = { mariadb: "mariadb.internal", postgresql: "postgres.internal", valkey: "valkey.internal" } as const;

/** The port of the first database server of an engine. A second database server of the engine gets the next port. */
export const DATABASE_PORT = { mariadb: 3306, postgresql: 5432, valkey: 6379 } as const;

/** The status of a mail domain, a mailbox, an alias or a forwarder. */
/**
 * FR-603: the panel shows a warning when a mailbox is 90% full. At 98%, the warning is
 * critical. The panel API has the same values (Mailbox::FULL_WARNING_PERCENT).
 */
export const MAILBOX_WARNING_PERCENT = 90;
export const MAILBOX_CRITICAL_PERCENT = 98;

/**
 * The panel shows a warning when a mailbox or a mail domain sent 80% of its sending limit in
 * the current hour. The panel API opens an alert at the same value (MailLimits::WARNING_PERCENT).
 */
export const SENDING_WARNING_PERCENT = 80;

export const MAIL_STATUS: Record<MailStatus, { label: string; tone: Tone }> = {
  pending: { label: "Setting up", tone: "info" },
  active: { label: "Active", tone: "success" },
  failed: { label: "Failed", tone: "danger" },
  removing: { label: "Removing", tone: "info" },
};

export const DATABASE_SERVER_STATUS: Record<DatabaseServerStatus, { label: string; tone: Tone }> = {
  starting: { label: "Starting", tone: "info" },
  running: { label: "Running", tone: "success" },
  stopped: { label: "Stopped", tone: "neutral" },
  failed: { label: "Failed", tone: "danger" },
  moving: { label: "Moving", tone: "info" },
  removing: { label: "Removing", tone: "info" },
};

export const DNS_ZONE_STATUS: Record<DnsZoneStatus, { label: string; tone: Tone }> = {
  active: { label: "Active", tone: "success" },
  updating: { label: "Updating", tone: "info" },
  failed: { label: "Failed", tone: "danger" },
  removing: { label: "Removing", tone: "info" },
};

/** What the registrar of the domain says about the name servers of a zone. */
export const DNS_DELEGATION: Record<DnsDelegation, { label: string; tone: Tone }> = {
  here: { label: "Uses these name servers", tone: "success" },
  elsewhere: { label: "Uses other name servers", tone: "warning" },
  none: { label: "No name servers found", tone: "warning" },
  unknown: { label: "Not checked", tone: "neutral" },
};

export const DNS_RECORD_TYPES: DnsRecordType[] = ["A", "AAAA", "CNAME", "HTTPS", "SVCB", "MX", "TXT", "SRV", "CAA", "TLSA", "NS", "DS"];

/** The record types with a priority. For HTTPS and SVCB, it is the SvcPriority (RFC 9460). */
export const DNS_PRIORITY_TYPES: DnsRecordType[] = ["MX", "SRV", "HTTPS", "SVCB"];

/** "1 hour" for 3600. A value that is not a full unit stays in seconds. */
export function ttlText(seconds: number): string {
  const units: [number, string][] = [[86400, "day"], [3600, "hour"], [60, "minute"]];
  for (const [size, name] of units) {
    if (seconds >= size && seconds % size === 0) return `${seconds / size} ${name}${seconds === size ? "" : "s"}`;
  }
  return `${seconds} seconds`;
}

/**
 * The text next to a limit that the server of the website does not apply now (audit item U4):
 * the disk, the disk speed, the disk operations or the files. The agent reports these limits
 * for each website (Website.limitsNotApplied, docs/plans.md).
 */
export const DISK_LIMIT_NOT_APPLIED = "Not applied on this server";

/** The same text for a value that is the sum of all shown websites. */
export const DISK_LIMIT_NOT_APPLIED_ALL = "The limit is not applied";

/** The status of a certificate of a customer (docs/certificates.md). */
export function certificateStatus(c: Pick<CustomerCertificate, "state" | "expiresAt" | "source">): { label: string; tone: Tone } {
  switch (c.state) {
    case "issuing":
      return { label: "Getting the certificate", tone: "info" };
    case "renewing":
      return { label: "Renewing", tone: "info" };
    case "failed":
      return { label: "Failed", tone: "danger" };
    case "expired":
      return { label: "Expired", tone: "danger" };
    case "valid":
      return c.source === "upload" && c.expiresAt && daysUntil(c.expiresAt) <= 14 ? { label: "Expires soon", tone: "warning" } : { label: "Valid", tone: "success" };
  }
}

/** The stages of an order with DNS validation, in their sequence. */
export const CERTIFICATE_STAGES: CertificateOrderStage[] = ["new", "dns", "validating", "finalizing"];

export const CERTIFICATE_STAGE: Record<CertificateOrderStage, string> = {
  new: "Make the order and add the TXT records",
  dns: "Wait for the DNS servers",
  validating: "Let's Encrypt checks the records",
  finalizing: "Get the certificate",
};

/** Where the certificate of a domain comes from. */
export const CERTIFICATE_SOURCE: Record<CertificateSource, string> = {
  automatic: "From the edge proxy",
  upload: "Uploaded certificate",
  acme: "Certificate with DNS validation",
};
