// The PostgreSQL extensions of a database (docs/databases.md). A user turns them on when it
// makes a PostgreSQL database, and changes them later. The agent makes them as the superuser of
// the database server. The list of a database is in the state of the store
// (Database.extensions): the panel changes it when the job of a change succeeds.

import { jobFailure } from "../lib/jobFailure";
import * as live from "./live";
import { ApiError, getState, track } from "./store";
import type { Database } from "./types";

/** The extension of the set postgresExtensions of schema/input-rules.json, with a short text for the user. */
export interface PostgresExtension {
  name: string;
  text: string;
}

/** The extensions that a user can turn on, in alphabetical order. The PostgreSQL image has each of them. */
export const POSTGRES_EXTENSIONS: readonly PostgresExtension[] = [
  { name: "btree_gin", text: "GIN indexes for the usual data types" },
  { name: "btree_gist", text: "GiST indexes for the usual data types, for exclusion constraints" },
  { name: "citext", text: "Text that compares with no difference between upper case and lower case" },
  { name: "fuzzystrmatch", text: "Text that sounds or looks almost the same: Levenshtein, Soundex and Metaphone" },
  { name: "hstore", text: "Pairs of keys and values in one value" },
  { name: "ltree", text: "Labels in a tree, for example categories" },
  { name: "pg_trgm", text: "Fast LIKE searches and text similarity, with trigrams" },
  { name: "pgcrypto", text: "Hash and encryption functions" },
  { name: "postgis", text: "PostGIS: geographic data and spatial queries" },
  { name: "unaccent", text: "Text search that ignores accents" },
  { name: "uuid-ossp", text: "Functions that make UUIDs" },
  { name: "vector", text: "pgvector: vectors and similarity search, for example for AI embeddings" },
];

/** Only a PostgreSQL database has extensions. */
export const hasExtensions = (database: Pick<Database, "engine">) => database.engine === "postgresql";

/** The reference of the jobs that change the extensions of a database (App\Services\DatabaseExtensions::ref). */
export const extensionsJobRef = (databaseId: string) => `database-extensions:${databaseId}`;

/** The error of the field "extensions" of a request, or of one item of it. */
export const extensionsError = (fields: Record<string, string> | undefined) =>
  Object.entries(fields ?? {}).find(([key]) => key === "extensions" || key.startsWith("extensions."))?.[1];

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/**
 * Gives a PostgreSQL database the extensions. The promise resolves when the agent made the
 * change. When the job fails, the database keeps all its extensions, and the promise rejects
 * with the reason: for example, a table uses an extension that the user turned off.
 */
export async function setDatabaseExtensions(databaseId: string, extensions: string[]): Promise<void> {
  const database = getState().databases.find((d) => d.id === databaseId);
  if (!database) throw new ApiError("The database does not exist.");
  if (!hasExtensions(database)) throw new ApiError("Only a PostgreSQL database can have extensions.");
  const r = await call(() => live.request<{ job: live.ApiJob }>("PATCH", `/websites/${database.websiteId}/databases/${databaseId}`, { extensions }));
  const done = await track(r.job);
  if (done.state === "failed") throw new ApiError(jobFailure(done, getState().session.user.role).text);
}
