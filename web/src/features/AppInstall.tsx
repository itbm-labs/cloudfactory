// The apps of the app packs (docs/apps.md): the tiles of the Apps page, the fields of a new app
// website, the one-time password of its administrator and the app card of a website.

import { ArrowUpRight } from "lucide-react";
import { useEffect, type ChangeEvent } from "react";
import { Link } from "react-router-dom";
import { appEngine, type AppAdmin, type AppCatalogue, type AppEntry, type AppValues, type WebsiteApp } from "../api/apps";
import { useStore } from "../api/hooks";
import { followJob, refresh } from "../api/store";
import type { Role, Tone, Website } from "../api/types";
import { appLimitsText, appRuntimeText, orList } from "../components/AppPack";
import { Card, Field, Live, Modal, Status } from "../components/ui";
import { engineName, jobActive } from "../lib/labels";
import { CopyField } from "../pages/website/AccessTab";
import { LOCALES } from "../pages/website/WordPressTab";

/** The value of the Application field of the New website page for an app of a pack. */
export const PACK_APP = "pack:";

/** The time between two reads of the state while an app installs, the website has no active job and the tab is visible. */
const APP_POLL_MS = 5000;

const STATUS: Record<WebsiteApp["status"], { tone: Tone; label: string }> = {
  installing: { tone: "info", label: "Installing" },
  ready: { tone: "success", label: "Ready" },
  failed: { tone: "danger", label: "Failed" },
};

/** The runtimes of an app of the catalogue in words, for example "FrankenPHP with PHP 8.5 or 8.4". */
const runtimesText = (app: AppEntry) => appRuntimeText({ runtimes: app.runtimes.map((r) => ({ runtime: r.runtime, versions: r.versions.map((v) => v.version) })) });

/** The database engines of an app of the catalogue in words, for example "MariaDB or PostgreSQL, or no database". */
function databasesText(app: AppEntry): string {
  const names = app.databases.filter((d) => d.engine !== "none").map((d) => d.name);
  if (names.length === 0) return "No database";
  return app.databases.some((d) => d.engine === "none") ? `${orList(names)}, or no database` : orList(names);
}

/** The plan limit of the apps for people, or null for an administrator with no customer. */
function planText(catalogue: AppCatalogue, role: Role): string | null {
  const { limit, used } = catalogue;
  if (limit === null || used === null) return null;
  const ask = role === "owner" ? " Ask your provider for a different plan." : "";
  if (limit === 0) return `Your plan does not include websites with an app from a pack.${ask}`;
  return `Websites with an app from a pack: ${used} of ${limit} in your plan.${used >= limit ? ask : ""}`;
}

/** The plan line of the Apps page. WordPress does not count. */
export function AppPlanLine({ catalogue }: { catalogue: AppCatalogue }) {
  const role = useStore().session.user.role;
  const text = planText(catalogue, role);
  if (catalogue.apps.length === 0 || text === null) return null;
  const full = catalogue.limit !== null && catalogue.used !== null && catalogue.used >= catalogue.limit;
  return <p className={full ? "note-warning" : "muted"} style={{ marginBottom: 16 }}>{text}</p>;
}

/** The tile of an app of a pack on the Apps page. */
export function AppTile({ app }: { app: AppEntry }) {
  const limits = appLimitsText(app);
  return (
    <section className="card app-tile" aria-labelledby={`app-pack-${app.slug}`}>
      <h2 id={`app-pack-${app.slug}`}>{app.name}</h2>
      <span className="tag" style={{ alignSelf: "flex-start" }}>{app.name} {app.version}</span>
      <p>
        The panel installs {app.name} in a new website and sets it up.
        {app.runtimes.length > 0 && <span className="cell-sub">Runtime: {runtimesText(app)}</span>}
        <span className="cell-sub">Database: {databasesText(app)}</span>
        {limits && <span className="cell-sub">Plan: at least {limits}</span>}
      </p>
      {app.available
        ? <Link className="btn" to={`/websites/new?app=${encodeURIComponent(app.slug)}`}>New {app.name} website</Link>
        : <p className="muted small">Not available now: the panel has no runtime or no database engine for this app.</p>}
    </section>
  );
}

/** The settings of a new app website: the database engine and the fields of the app. */
export function AppInstallCard({ app, value, onChange, errors }: {
  app: AppEntry;
  value: AppValues;
  onChange: (v: AppValues) => void;
  errors: Record<string, string>;
}) {
  const set = (k: keyof AppValues) => (e: ChangeEvent<HTMLInputElement | HTMLSelectElement>) => onChange({ ...value, [k]: e.target.value });
  const has = (field: AppEntry["fields"][number]) => app.fields.includes(field);
  const engine = appEngine(app, value.engine);
  const limits = appLimitsText(app);
  return (
    <Card title={app.name}>
      <div className="card-body">
        {app.description && <p style={{ marginBottom: 8 }}>{app.description}</p>}
        <p className="hint" style={{ marginBottom: 14 }}>
          The panel makes the website{engine === "none" ? "" : " and a database"}, then installs {app.name} {app.version} from the pack of {app.publisher}. Visitors see the maintenance page until the install is complete. This can take some minutes.
        </p>
        {errors.app && <p className="field-error" role="alert">{errors.app}</p>}
        <Field label="Database" error={errors["app.engine"]}>
          {(p) => (
            <select {...p} className="select" value={engine} onChange={set("engine")}>
              {app.databases.map((d) => <option key={d.engine} value={d.engine}>{d.name}</option>)}
            </select>
          )}
        </Field>
        {has("title") && (
          <Field label="Site title" hint="1 to 100 characters on one line." error={errors["app.title"]}>
            {(p) => <input {...p} className="input" value={value.title} onChange={set("title")} placeholder="Acme Ltd" autoComplete="off" />}
          </Field>
        )}
        {(has("adminUser") || has("adminEmail")) && (
          <div className="form-row" style={{ margin: "14px 0" }}>
            {has("adminUser") && (
              <Field label="Administrator user name" hint={<>3 to 60 letters, digits and <code>. _ -</code>. Do not use admin or administrator.</>} error={errors["app.adminUser"]}>
                {(p) => <input {...p} className="input" value={value.adminUser} onChange={set("adminUser")} autoComplete="off" autoCapitalize="none" spellCheck={false} />}
              </Field>
            )}
            {has("adminEmail") && (
              <Field label="Administrator email" error={errors["app.adminEmail"]}>
                {(p) => <input {...p} className="input" type="email" value={value.adminEmail} onChange={set("adminEmail")} autoComplete="off" />}
              </Field>
            )}
          </div>
        )}
        {has("locale") && (
          <Field label="Language" error={errors["app.locale"]}>
            {(p) => (
              <select {...p} className="select" value={value.locale} onChange={set("locale")}>
                {LOCALES.map(([id, name]) => <option key={id} value={id}>{name}</option>)}
              </select>
            )}
          </Field>
        )}
        {has("timezone") && (
          <Field label="Time zone" hint="A name of the time zone database, for example Europe/London or UTC." error={errors["app.timezone"]}>
            {(p) => <input {...p} className="input" value={value.timezone} onChange={set("timezone")} placeholder="Europe/London" autoComplete="off" autoCapitalize="none" spellCheck={false} />}
          </Field>
        )}
        {(limits || app.phpExtensions.length > 0) && (
          <p className="hint" style={{ marginTop: 14 }}>
            {limits && <>The plan must give at least {limits}. </>}
            {app.phpExtensions.length > 0 && <>The website gets the PHP extensions {app.phpExtensions.join(", ")}. The plan must include them.</>}
          </p>
        )}
      </div>
    </Card>
  );
}

/** The sign-in of the first administrator of a new app. The API gives the password one time. */
export function AppAdminCredentials({ name, admin, onClose }: { name: string; admin: AppAdmin; onClose: () => void }) {
  return (
    <Modal title={`${name} is being installed`} onClose={onClose} footer={<button type="button" className="btn btn-primary" onClick={onClose}>Open the website</button>}>
      <p>The panel installs {name} now. This can take some minutes. Then sign in at <a href={admin.url} target="_blank" rel="noreferrer">{admin.url}<span className="visually-hidden"> (opens in a new tab)</span></a>.</p>
      <p><strong>Copy the password now.</strong> The panel shows it only once. You can change it in {name}.</p>
      {admin.user && <><p className="small" style={{ marginTop: 12 }}>User name</p><CopyField value={admin.user} label="Administrator user name" /></>}
      {admin.email && <><p className="small" style={{ marginTop: 12 }}>Email</p><CopyField value={admin.email} label="Administrator email" /></>}
      <p className="small" style={{ marginTop: 12 }}>Password</p>
      <CopyField value={admin.password} label="Administrator password" />
    </Modal>
  );
}

/**
 * The app of a website: the version, the state of the install and the administration page.
 * While the app installs, the card follows the jobs of the website, so that it shows the end of
 * the install.
 */
export function AppCard({ website, app }: { website: Website; app: WebsiteApp }) {
  const state = useStore();
  const installing = app.status === "installing";
  const job = state.jobs.find((j) => j.websiteId === website.id && jobActive(j));
  useEffect(() => {
    if (installing && job) followJob(job);
  }, [installing, job]);
  // The panel sends the next job of the install when a job ends. Until the state has that job,
  // the card reads the state again. A load reads all the data, so the card does not read while
  // the tab is hidden.
  const waiting = installing && !job;
  const many = state.websites.length > 500;
  useEffect(() => {
    if (!waiting) return;
    // A panel with many websites reads less often, as the poll of the store does.
    const timer = setInterval(() => { if (document.visibilityState === "visible") void refresh(); }, many ? 60000 : APP_POLL_MS);
    return () => clearInterval(timer);
  }, [waiting, many]);
  const status = STATUS[app.status];
  return (
    <Card title="App" actions={installing ? <Live /> : app.status === "ready" && (
      <a href={app.adminUrl} target="_blank" rel="noreferrer">Open {app.name} admin <ArrowUpRight size={14} aria-hidden="true" /><span className="visually-hidden">(opens in a new tab)</span></a>
    )}>
      <div className="card-body">
        <table className="kv">
          <tbody>
            <tr><th scope="row">App</th><td>{app.name} {app.version}<span className="cell-sub">From the pack {app.slug} {app.packVersion}</span></td></tr>
            <tr><th scope="row">Status</th><td><Status tone={status.tone}>{status.label}</Status></td></tr>
            <tr><th scope="row">Database</th><td>{app.engine === "none" ? "No database" : engineName(state.databaseEngines, app.engine)}</td></tr>
            {app.adminUser && <tr><th scope="row">Administrator</th><td><code>{app.adminUser}</code></td></tr>}
            <tr><th scope="row">Admin page</th><td><code>{app.adminUrl}</code></td></tr>
          </tbody>
        </table>
        {installing && <p className="muted" style={{ marginTop: 12 }}>The panel installs {app.name} now. Visitors see the maintenance page until the install is complete.</p>}
        {app.status === "failed" && (
          <div className="alert alert-danger alert-stack mt" role="alert">
            <p><strong>The install of {app.name} failed.</strong> Visitors see the maintenance page.</p>
            {app.error && <p className="cause"><span className="visually-hidden">Cause: </span>{app.error}</p>}
            {app.canContinue
              ? <p>The panel could not make the website. Correct the cause, then click <strong>Try again</strong>: the panel makes the website and continues the install.</p>
              : <p>To try again, remove the website and install the app again in a new website.</p>}
          </div>
        )}
      </div>
    </Card>
  );
}
