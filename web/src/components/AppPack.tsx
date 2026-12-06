import type { ReactNode } from "react";
import type { PackApp } from "../api/types";
import { ENGINE_NAME, RUNTIME_KIND } from "../lib/labels";
import { TableWrap } from "./ui";

/** A list in words with "or", for example "24 or 22". */
export const orList = (items: string[]) => (items.length < 2 ? items[0] ?? "" : `${items.slice(0, -1).join(", ")} or ${items[items.length - 1]}`);

/** The runtimes of an app in words, for example "Node.js 24 or 22" or "FrankenPHP with PHP 8.5 or 8.4". */
export function appRuntimeText(app: Pick<PackApp, "runtimes">): string {
  return app.runtimes.map((r) => (r.runtime === "node" || r.runtime === "python"
    ? `${RUNTIME_KIND[r.runtime]} ${orList(r.versions)}`
    : `${RUNTIME_KIND[r.runtime]} with PHP ${orList(r.versions)}`)).join("; ");
}

/** The name of a database engine of an app: a built-in engine, or the name of a database pack. */
export const appEngineName = (engine: string) => (engine in ENGINE_NAME ? ENGINE_NAME[engine as keyof typeof ENGINE_NAME] : engine);

/** True when the customer can select a database engine for the app. */
export const appHasDatabase = (app: PackApp) => app.databases.some((d) => d.engine !== "none");

/** The database engines of an app in words, for example "PostgreSQL, or no database". */
export function appDatabaseText(app: PackApp): string {
  const engines = app.databases.filter((d) => d.engine !== "none").map((d) => appEngineName(d.engine));
  if (engines.length === 0) return "None: the app keeps its data in its files";
  return app.databases.some((d) => d.engine === "none") ? `${orList(engines)}, or no database` : orList(engines);
}

/** The smallest limits of the plan for the app, for example "512 MiB of memory and 1024 MiB of disk space". */
export function appLimitsText(app: Pick<PackApp, "minMemory" | "minDisk">): string | null {
  const parts = [app.minMemory && `${app.minMemory} MiB of memory`, app.minDisk && `${app.minDisk} MiB of disk space`].filter(Boolean);
  return parts.length === 0 ? null : parts.join(" and ");
}

/** The first 12 digits of a hash, enough to compare two hashes. */
const shortHash = (hash: string) => hash.slice(0, 12);

/** The files and the commands of an app pack, so that the administrator sees what the agent does. */
export function AppSteps({ app }: { app: PackApp }) {
  const rows: { step: string; what: ReactNode; where: string }[] = [
    ...app.archives.map((a) => ({
      step: "Download",
      what: <><code>{a.url}</code><span className="cell-sub">SHA-256 <code title={a.sha256}>{shortHash(a.sha256)}</code>{a.strip !== "0" && <>, without {a.strip === "1" ? "the first directory" : `the first ${a.strip} directories`}</>}</span></>,
      where: a.path === "." ? "/app" : `/app/${a.path}`,
    })),
    ...app.build.map((c) => ({ step: "Build", what: <code>{c}</code>, where: "Build container" })),
    ...(app.start ? [{ step: "Start", what: <code>{app.start}</code>, where: "Website container" }] : []),
    ...app.setup.map((c) => ({ step: "Set up", what: <code>{c}</code>, where: "Website container" })),
    ...app.cron.map((c) => ({ step: "Cron job", what: <><code>{c.command}</code><span className="cell-sub"><code>{c.schedule}</code></span></>, where: "Website container" })),
    ...app.backup.map((c) => ({ step: "Backup", what: <><code>{c}</code><span className="cell-sub">Before each backup of the files</span></>, where: "Website container" })),
    ...app.restore.map((c) => ({ step: "Restore", what: <><code>{c}</code><span className="cell-sub">After each restore of the files</span></>, where: "Website container" })),
  ];
  if (rows.length === 0) return <p className="muted">The pack has no files and no commands.</p>;
  return (
    <TableWrap>
      <table className="app-steps">
        <thead><tr><th scope="col">Step</th><th scope="col">File or command</th><th scope="col">Where</th></tr></thead>
        <tbody>
          {rows.map((r, i) => <tr key={i}><td><strong>{r.step}</strong></td><td>{r.what}</td><td>{r.where}</td></tr>)}
        </tbody>
      </table>
    </TableWrap>
  );
}

/**
 * The environment variables that a website of the app gets, with their values before the panel
 * replaces the placeholders. The variables of an engine are only for a website with that engine.
 */
export function AppEnvironment({ app }: { app: PackApp }) {
  const rows = [
    ...Object.entries(app.environment).map(([name, value]) => ({ name, value, engine: "All" })),
    ...app.databases.flatMap((d) => Object.entries(d.environment).map(([name, value]) => ({
      name, value, engine: d.engine === "none" ? "No database" : appEngineName(d.engine),
    }))),
  ];
  if (rows.length === 0) return null;
  return (
    <TableWrap>
      <table className="app-steps">
        <thead><tr><th scope="col">Variable</th><th scope="col">Value</th><th scope="col">Database</th></tr></thead>
        <tbody>
          {rows.map((r, i) => <tr key={i}><td className="nowrap"><code>{r.name}</code></td><td><code>{r.value === "" ? '""' : r.value}</code></td><td className="nowrap">{r.engine}</td></tr>)}
        </tbody>
      </table>
    </TableWrap>
  );
}
