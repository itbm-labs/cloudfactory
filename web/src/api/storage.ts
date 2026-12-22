// S3-compatible storage (docs/storage.md). A server with the storage role runs one storage
// instance for each customer: one SeaweedFS process with its own limits. A storage instance has
// the buckets and the keys of the customer. The pages load this data when they open, so it is
// not in the state of the store.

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
  /** The region for the S3 clients, for example "us-east-1". */
  region: string;
  status: StorageInstanceStatus;
  limits: StorageLimits;
  createdAt: string;
}

export type StorageBucketStatus = "creating" | "ready" | "failed" | "removing";

/** An S3 bucket of a customer, in a storage instance. The names are unique on all storage servers. */
export interface StorageBucket {
  id: string;
  name: string;
  customerId: string;
  storageInstanceId: string;
  serverName: string | null;
  /** The path-style address of the bucket, for example "https://s3.example.net/acme-media". */
  url: string | null;
  status: StorageBucketStatus;
  /**
   * The origins that can send requests to the bucket from a browser (CORS), for example
   * "https://shop.example.com". The panel also gives its own origin access, for the bucket
   * browser. That origin is not in the list.
   */
  corsOrigins: string[];
  /** The website that uses the bucket (the storage of a website), or null. */
  websiteId: string | null;
  createdAt: string;
}

/**
 * The access of a key to a bucket. "read" gives the S3 actions Read, List and ReadAcp. "write"
 * also gives Tagging, Write and WriteAcp. Each bucket has a public access block, so a key can
 * set only ACLs that are not public. No key gets Admin: a key cannot make or remove buckets.
 */
export type StorageAccess = "read" | "write";

export interface StorageGrant {
  bucketId: string;
  bucketName: string;
  access: StorageAccess;
}

export type StorageKeyStatus = "pending" | "active" | "failed" | "removing";

/** An S3 key of a customer, in one storage instance. It can use only the buckets of its grants. */
export interface StorageKey {
  id: string;
  name: string;
  customerId: string;
  storageInstanceId: string;
  /** The S3 endpoint of the storage instance, for example "https://s3.example.net". */
  endpoint: string | null;
  region: string;
  /** The access key ID. The API gives the secret key only in the answer to a new key. */
  accessKey: string;
  status: StorageKeyStatus;
  /** The website that uses the key (the storage of a website), or null. The panel manages this key. */
  websiteId: string | null;
  grants: StorageGrant[];
  createdAt: string;
}

/** A grant in a request: the bucket and the access. */
export type StorageGrantInput = Pick<StorageGrant, "bucketId" | "access">;

/** An object of a bucket, in the bucket browser. The key is the full name, with its folders. */
export interface StorageObject {
  key: string;
  size: number;
  lastModified: string | null;
  etag: string | null;
}

/**
 * One page of a folder of a bucket: the objects, and the folders in it ("uploads/"). With more
 * objects, nextToken gets the next page.
 */
export interface StorageObjectPage {
  data: StorageObject[];
  prefixes: string[];
  nextToken: string | null;
}

export type StorageLinkMethod = "get" | "put";

/** A presigned link that downloads ("get") or uploads ("put") one object until it expires. */
export interface StorageLink {
  url: string;
  method: StorageLinkMethod;
  expiresAt: string;
}

/** The times that a link is valid, in seconds (60 to 604800 in the API). */
export const STORAGE_LINK_TIMES: readonly { seconds: number; label: string }[] = [
  { seconds: 900, label: "15 minutes" },
  { seconds: 3600, label: "1 hour" },
  { seconds: 86400, label: "1 day" },
  { seconds: 604800, label: "7 days" },
];

/**
 * The storage of a website: a bucket, and a key that can read and write only that bucket.
 * While the key is active, the website gets the variables. The API never gives their values.
 */
export interface WebsiteStorage {
  bucket: StorageBucket | null;
  key: StorageKey | null;
  endpoint: string | null;
  region: string;
  /** The names of the environment variables of the storage. Empty when the storage is off. */
  variables: string[];
}

/** The limits of the API (App\Models\StorageInstance and App\Services\Storage\StorageInstances). */
export const STORAGE_LIMITS = {
  minMemoryBytes: 256 * 1024 ** 2,
  minDiskBytes: 1024 ** 3,
  /**
   * The values of the form of a new storage instance. A request with no limits gets 1 vCPU and
   * 512 MB memory (StorageInstances::DEFAULT_LIMITS), and the free S3 storage of the plan of
   * the customer as its disk limit (StorageLimits::freeDisk). The first bucket of a customer
   * makes a storage instance with these limits.
   */
  defaults: { vcpus: 1, memoryBytes: 512 * 1024 ** 2, diskBytes: 10 * 1024 ** 3 },
} as const;

/**
 * The reference of the jobs of a storage instance (App\Services\Storage\StorageOutcome::REF).
 * The jobs of its buckets and keys have the same reference.
 */
export const storageJobRef = (id: string) => `storage-instance:${id}`;

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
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

const bucketPath = (id: string) => `/storage-buckets/${encodeURIComponent(id)}`;
const keyPath = (id: string) => `/storage-keys/${encodeURIComponent(id)}`;

export const listStorageBuckets = () =>
  call(() => live.request<{ data: StorageBucket[] }>("GET", "/storage-buckets")).then((r) => r.data);

/**
 * Makes a bucket. With no storage instance, the bucket goes in the storage instance of the
 * customer. The first bucket of a customer also makes its storage instance (instanceJob).
 */
export const createStorageBucket = (input: { name: string; customerId?: string; storageInstanceId?: string }) =>
  call(() => live.request<{ storageBucket: StorageBucket; storageInstance: StorageInstance | null; job: live.ApiJob; instanceJob: live.ApiJob | null }>("POST", "/storage-buckets", input))
    .then((r) => {
      if (r.instanceJob) void track(r.instanceJob);
      void track(r.job);
      return r.storageBucket;
    });

export const retryStorageBucket = (id: string) =>
  call(() => live.request<{ storageBucket: StorageBucket; job: live.ApiJob }>("POST", `${bucketPath(id)}/retry`)).then((r) => { void track(r.job); return r.storageBucket; });

/** Removes a bucket and all its objects. */
export const removeStorageBucket = (id: string) =>
  call(() => live.request<{ job: live.ApiJob }>("DELETE", bucketPath(id))).then((r) => { void track(r.job); });

/**
 * Gives a bucket new CORS origins. The job sets them in SeaweedFS. When nothing changes, the API
 * makes no job. When the job fails, the bucket gets its old origins again.
 */
export const setStorageBucketCors = (id: string, corsOrigins: string[]) =>
  call(() => live.request<{ storageBucket: StorageBucket; job: live.ApiJob | null }>("PATCH", bucketPath(id), { corsOrigins })).then((r) => { void track(r.job); return r.storageBucket; });

/** One page of the objects and the folders in a folder of a bucket. The prefix of a folder ends with "/". */
export function listStorageObjects(bucketId: string, prefix = "", token: string | null = null) {
  const query = [prefix ? `prefix=${encodeURIComponent(prefix)}` : "", token ? `token=${encodeURIComponent(token)}` : ""].filter(Boolean).join("&");
  return call(() => live.request<StorageObjectPage>("GET", `${bucketPath(bucketId)}/objects${query ? `?${query}` : ""}`));
}

export const removeStorageObject = (bucketId: string, key: string) =>
  call(() => live.request<void>("DELETE", `${bucketPath(bucketId)}/objects`, { key }));

/** A presigned link for one object. With no time, the link is valid for 15 minutes. */
export const makeStorageLink = (bucketId: string, key: string, method: StorageLinkMethod, expiresIn?: number) =>
  call(() => live.request<StorageLink>("POST", `${bucketPath(bucketId)}/links`, { key, method, ...(expiresIn ? { expiresIn } : {}) }));

/** The code of an S3 error answer, for example "AccessDenied". */
const s3Code = (text: string) => /<Code>([^<]+)<\/Code>/.exec(text)?.[1];

/**
 * Uploads a file to a bucket: the panel makes a presigned upload link, and the browser sends the
 * file to the S3 endpoint with it. The request has no other headers, because the signature
 * covers only the host. The bucket must accept the origin of the panel (CORS).
 */
export async function uploadStorageObject(bucketId: string, key: string, file: Blob) {
  const link = await makeStorageLink(bucketId, key, "put");
  let res: Response;
  try {
    res = await fetch(link.url, { method: "PUT", body: file });
  } catch {
    throw new ApiError(`The browser could not send ${key} to the storage server. Check your connection. The storage server must also accept requests from the address of this panel (CORS).`);
  }
  if (!res.ok) {
    const code = s3Code(await res.text().catch(() => ""));
    throw new ApiError(`The storage server refused ${key}${code ? `: ${code}` : ""} (status ${res.status}).`);
  }
}

export const listStorageKeys = () =>
  call(() => live.request<{ data: StorageKey[] }>("GET", "/storage-keys")).then((r) => r.data);

/**
 * Makes a key in the storage instance of its buckets. The answer has the secret key. The API
 * gives it in this answer only.
 */
export const createStorageKey = (input: { name: string; grants: StorageGrantInput[]; customerId?: string; storageInstanceId?: string }) =>
  call(() => live.request<{ storageKey: StorageKey; secretKey: string; job: live.ApiJob }>("POST", "/storage-keys", input))
    .then((r) => { void track(r.job); return { key: r.storageKey, secretKey: r.secretKey }; });

/** Gives a key a new name or new grants. When only the name changes, the API makes no job. */
export const setStorageKey = (id: string, input: { name?: string; grants?: StorageGrantInput[] }) =>
  call(() => live.request<{ storageKey: StorageKey; job: live.ApiJob | null }>("PATCH", keyPath(id), input)).then((r) => { void track(r.job); return r.storageKey; });

/** Writes the keys of the storage instance again, for a key with the status "failed". */
export const retryStorageKey = (id: string) =>
  call(() => live.request<{ storageKey: StorageKey; job: live.ApiJob }>("POST", `${keyPath(id)}/retry`)).then((r) => { void track(r.job); return r.storageKey; });

export const removeStorageKey = (id: string) =>
  call(() => live.request<{ job: live.ApiJob }>("DELETE", keyPath(id))).then((r) => { void track(r.job); });

const websitePath = (websiteId: string) => `/websites/${encodeURIComponent(websiteId)}/storage`;

/**
 * Follows the jobs of the storage of a website. A member with a list of websites cannot read
 * the jobs of a storage instance, so a failed wait is not an error.
 */
const followAll = (jobs: live.ApiJob[]) => { for (const j of jobs) track(j).catch(() => undefined); };

export const readWebsiteStorage = (websiteId: string) =>
  call(() => live.request<{ storage: WebsiteStorage }>("GET", websitePath(websiteId))).then((r) => r.storage);

/**
 * Turns on the storage of a website: with a bucket of the customer that no website uses, or
 * with a new bucket. With no name, the panel makes a name from the website.
 */
export const turnOnWebsiteStorage = (websiteId: string, input: { bucketId: string } | { name?: string }) =>
  call(() => live.request<{ storage: WebsiteStorage; jobs: live.ApiJob[] }>("POST", websitePath(websiteId), input)).then((r) => { followAll(r.jobs); return r.storage; });

/** Turns off the storage of a website. The key goes. The bucket and its objects stay. */
export const turnOffWebsiteStorage = (websiteId: string) =>
  call(() => live.request<{ jobs: live.ApiJob[] }>("DELETE", websitePath(websiteId))).then((r) => { followAll(r.jobs); });

/**
 * Turns on storage on a server: gives the server the storage role if it does not have it, and
 * sets the host name of its S3 endpoint.
 */
export async function turnOnStorage(server: Server, hostname: string) {
  if (!server.roles.includes("storage")) await setServer(server.id, { roles: [...server.roles, "storage"] });
  await setServerStorage(server.id, hostname);
}

/** Sets up storage on a server with the storage role: the host name of its S3 endpoint. */
const setServerStorage = (serverId: string, hostname: string) =>
  call(() => live.request<{ job: live.ApiJob }>("PUT", `/servers/${encodeURIComponent(serverId)}/storage`, { hostname: hostname.trim().toLowerCase() }))
    .then((r) => track(r.job))
    .then(() => refresh());
