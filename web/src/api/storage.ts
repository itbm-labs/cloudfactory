// S3-compatible storage (docs/storage.md). A server with the storage role runs one storage
// instance for each customer: one SeaweedFS process with its own limits. The pages load this
// data when they open, so it is not in the state of the store.

import * as live from "./live";
import { ApiError, refresh, setServer, track } from "./store";
import type { Server } from "./types";

export type StorageInstanceStatus = "starting" | "running" | "failed" | "removing";

export interface StorageLimits {
  vcpus: number;
  memoryBytes: number;
  diskBytes: number;
}

export interface StorageInstance {
  id: string;
  customerId: string;
  serverId: string;
  serverName: string | null;
  /** The S3 endpoint, for example "https://s3.example.net". The S3 clients use path-style addresses. */
  endpoint: string | null;
  /** The port on the private service address of the server. Only the edge proxy connects to it. */
  port: number;
  status: StorageInstanceStatus;
  limits: StorageLimits;
  createdAt: string;
}

/** The limits of the API (App\Models\StorageInstance and App\Services\Storage\StorageInstances). */
export const STORAGE_LIMITS = {
  minMemoryBytes: 256 * 1024 ** 2,
  minDiskBytes: 1024 ** 3,
  defaults: { vcpus: 1, memoryBytes: 512 * 1024 ** 2, diskBytes: 10 * 1024 ** 3 },
} as const;

/** The reference of the jobs of a storage instance (App\Services\Storage\StorageOutcome::REF). */
export const storageJobRef = (id: string) => `storage-instance:${id}`;

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields);
    throw e;
  }
}

type Answer = { storageInstance: StorageInstance; job: live.ApiJob | null };

const path = (id: string) => `/storage-instances/${encodeURIComponent(id)}`;

/** Follows the job, and gives the storage instance at once. */
function follow(r: Answer): StorageInstance {
  void track(r.job);
  return r.storageInstance;
}

export const listStorageInstances = () =>
  call(() => live.request<{ data: StorageInstance[] }>("GET", "/storage-instances")).then((r) => r.data);

/** Makes the storage instance of a customer. With no server, the panel selects one. */
export const createStorageInstance = (input: { customerId: string; serverId?: string; limits?: StorageLimits }) =>
  call(() => live.request<Answer>("POST", "/storage-instances", input)).then(follow);

export const setStorageInstanceLimits = (id: string, limits: StorageLimits) =>
  call(() => live.request<Answer>("PATCH", path(id), { limits })).then(follow);

export const retryStorageInstance = (id: string) =>
  call(() => live.request<Answer>("POST", `${path(id)}/retry`)).then(follow);

export const removeStorageInstance = (id: string) =>
  call(() => live.request<{ job: live.ApiJob }>("DELETE", path(id))).then((r) => { void track(r.job); });

/**
 * Turns on storage on a server: gives the server the storage role if it does not have it, and
 * sets the host name of its S3 endpoint.
 */
export async function turnOnStorage(server: Server, hostname: string) {
  if (!server.roles.includes("storage")) await setServer(server.id, { roles: [...server.roles, "storage"] });
  await setServerStorage(server.id, hostname);
}

/** Sets up storage on a server with the storage role: the host name of its S3 endpoint. */
export const setServerStorage = (serverId: string, hostname: string) =>
  call(() => live.request<{ job: live.ApiJob }>("PUT", `/servers/${encodeURIComponent(serverId)}/storage`, { hostname: hostname.trim().toLowerCase() }))
    .then((r) => track(r.job))
    .then(() => refresh());
