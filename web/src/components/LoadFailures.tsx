import { useAction, useStore } from "../api/hooks";
import { retryLoad } from "../api/store";
import type { LoadPart } from "../api/types";
import { ENGLISH, usePageLang, useT } from "../i18n";

// The names of the parts in the message. They are keys of the catalogue of this file.
const PART: Record<LoadPart, string> = {
  account: "Account",
  audit: "Audit log",
  backupPolicy: "Backup policy",
  certificates: "Certificates",
  customers: "Customers",
  databaseEngines: "Database engines",
  databaseServers: "Database servers",
  databases: "Databases",
  dnsAccounts: "DNS accounts",
  dnsRecords: "DNS records",
  dnsSecondaries: "Secondary DNS servers",
  dnsZones: "DNS zones",
  exports: "Account exports",
  mailAliases: "Forwarders",
  mailClusters: "Mail clusters",
  mailDomains: "Mail domains",
  mailboxes: "Mailboxes",
  mesh: "Server network",
  networks: "Private networks",
  panelCertificate: "Panel certificate",
  plans: "Plans",
  pluginActions: "Plugin actions",
  pluginPages: "Plugin pages",
  runtimeImages: "Runtimes",
  setup: "Setup checklist",
  snapshots: "Backups",
  tokens: "API tokens",
  usageAlerts: "Usage alerts",
  users: "Users",
};

/**
 * The message at the top of each page when some requests of the last load failed. It names the
 * parts with no data, and the parts that show the data of an earlier load.
 */
export function LoadFailures() {
  const { loadFailures, session } = useStore();
  const t = useT("LoadFailures");
  const lang = usePageLang();
  const again = useAction(retryLoad);
  // When the full load failed, Layout shows the error of the full load.
  if (loadFailures.length === 0 || session.loadError) return null;
  const names = (kept: boolean) => [...new Set(loadFailures.filter((f) => f.kept === kept).map((f) => t(PART[f.part])))].sort((a, b) => a.localeCompare(b, lang)).join(", ");
  const missing = names(false);
  const old = names(true);
  const reasons = [...new Set(loadFailures.map((f) => f.message))].slice(0, 3);
  return (
    <div className={`alert ${missing ? "alert-danger" : "alert-warning"} alert-stack load-error`} role="status" lang={lang}>
      <p><strong>{t("The panel could not load some data.")}</strong> <span lang={ENGLISH}>{reasons.join(" ")}</span></p>
      {missing && <p>{t("Not loaded: {parts}.", { parts: missing })}</p>}
      {old && <p>{t("Not up to date: {parts}.", { parts: old })}</p>}
      <p>{t("The panel tries again automatically.")}</p>
      <div className="btn-group">
        <button type="button" className="btn btn-sm" disabled={again.busy} onClick={() => void again.run()}>{t("Try again")}</button>
      </div>
    </div>
  );
}
