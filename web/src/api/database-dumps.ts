// The dumps of a database (docs/databases.md). A user exports a MariaDB, PostgreSQL or pack
// database as a dump file with gzip and downloads it. A user sends a dump file to the panel in
// parts and imports it into a MariaDB or PostgreSQL database: "Replace" removes the data of the
// database first, and "Add" keeps it. The panel keeps each file for some days. The dialog loads
// the dumps when it opens, so they are not in the state of the store.

import { jobFailure } from "../lib/jobFailure";
import { useLoad } from "./hooks";
import * as live from "./live";
import { ApiError, getState, track } from "./store";
import type { Database, DatabaseEngine, Job } from "./types";
import { uploadParts } from "./uploads";

export type DumpStatus = "uploading" | "uploaded" | "running" | "ready" | "imported" | "failed" | "expired";

export interface DatabaseDump {
  id: string;
  databaseId: string;
  direction: "export" | "import";
  status: DumpStatus;
  fileName: string;
  /** The size of the file: of an export when it is ready, of an import from the start. */
  sizeBytes: number | null;
  receivedBytes: number;
  /** Import only: true for "Replace", false for "Add", null before the start. */
  replace: boolean | null;
  jobId: string | null;
  error: string | null;
  createdBy: string | null;
  createdAt: string;
  /** The panel removes the file at this time. */
  expiresAt: string | null;
}

/** A dump whose job runs. The user cannot remove it. */
export const dumpActive = (d: Pick<DatabaseDump, "status">) => d.status === "running";

/** The panel exports a database of each engine with SQL or a database pack. Valkey has no dump. */
export const canExport = (engine: DatabaseEngine) => engine !== "valkey";

/** The panel imports a dump into a MariaDB or a PostgreSQL database only. */
export const canImport = (engine: DatabaseEngine) => engine === "mariadb" || engine === "postgresql";

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const q = (s: string) => encodeURIComponent(s);
const base = (d: Pick<Database, "id" | "websiteId">) => `/websites/${q(d.websiteId)}/databases/${q(d.id)}`;

/** The job ends. A failed job rejects with the reason for the user. */
async function finished(job: live.ApiJob | null): Promise<Job> {
  const done = await track(job);
  if (done.state === "failed") throw new ApiError(jobFailure(done, getState().session.user.role).text);
  return done;
}

export const readDumps = (database: Pick<Database, "id" | "websiteId">) =>
  call(() => live.request<{ data: DatabaseDump[] }>("GET", `${base(database)}/dumps`)).then((r) => r.data);

/** The recent dumps of a database, newest first. */
export const useDumps = (database: Pick<Database, "id" | "websiteId">) => useLoad(() => readDumps(database), [database.id]);

/**
 * Starts an export. onStarted gets the new dump at once. The promise resolves when the job of
 * the export ends.
 */
export async function exportDatabase(database: Database, onStarted: (dump: DatabaseDump) => void = () => {}): Promise<void> {
  const r = await call(() => live.request<{ dump: DatabaseDump; job: live.ApiJob }>("POST", `${base(database)}/dumps`));
  onStarted(r.dump);
  await finished(r.job);
}

/** Downloads the file of an export with a short link that has a signature. */
export async function downloadDump(database: Database, dumpId: string) {
  const link = await call(() => live.request<{ url: string; fileName: string }>("GET", `${base(database)}/dumps/${q(dumpId)}/download-link`));
  const a = document.createElement("a");
  a.href = link.url;
  a.download = link.fileName;
  a.rel = "noopener";
  document.body.appendChild(a);
  a.click();
  a.remove();
  return link;
}

export const removeDump = (database: Database, dumpId: string) => call(() => live.request<void>("DELETE", `${base(database)}/dumps/${q(dumpId)}`));

export interface DumpImport {
  file: File;
  replace: boolean;
  /** The number of bytes that the panel has, after each part. */
  onProgress: (sent: number) => void;
  /** The dump that the panel made for the file. */
  onCreated?: (dump: DatabaseDump) => void;
  /** The dump when its job starts. */
  onStarted?: (dump: DatabaseDump) => void;
  /** True stops the upload, for example when the user closes the dialog. */
  stopped?: () => boolean;
}

/**
 * Imports a dump file: the panel makes the import, the browser sends the file in parts, and
 * then the import starts. The promise resolves when the job of the import ends.
 */
export async function importDump(database: Database, { file, replace, onProgress, onCreated, onStarted, stopped = () => false }: DumpImport): Promise<void> {
  // The panel refuses a dump that does not fit with this choice before the upload.
  const made = await call(() => live.request<{ dump: DatabaseDump }>("POST", `${base(database)}/imports`, { fileName: file.name, sizeBytes: file.size, replace }));
  onCreated?.(made.dump);
  onProgress(0);
  await uploadParts(`${base(database)}/imports/${q(made.dump.id)}/parts`, file, 0, onProgress, stopped);
  if (stopped()) return;
  const r = await call(() => live.request<{ dump: DatabaseDump; job: live.ApiJob }>("POST", `${base(database)}/imports/${q(made.dump.id)}/start`, { replace }));
  onStarted?.(r.dump);
  await finished(r.job);
}
