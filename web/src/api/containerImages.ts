// The container images of the customers (docs/container-images.md). A customer adds an image
// from a registry, and the panel pins the digest of its tag. The websites of the customer can
// then run the image. The pages load this data when they open, so it is not in the state of
// the store.

import type { ImageScanSummary } from "./imageScans";
import * as live from "./live";
import { ApiError, refresh } from "./store";

export interface ContainerImage {
  id: string;
  customerId: string;
  customerName: string | null;
  name: string;
  /** With the host name of the registry and no tag, for example "ghcr.io/acme/shop". */
  reference: string;
  tag: string;
  /** The digest that the panel pinned. The agent pulls this digest only. */
  digest: string;
  containerPort: number;
  /** The start command. Empty for the command of the image. */
  command: string[];
  /** The user name for a private registry. Null for a public image. The API never gives the password. */
  registryUsername: string | null;
  /** The time that the panel got the digest. */
  checkedAt: string | null;
  websites: number;
  /** The last vulnerability scan of the current version (docs/image-scans.md). */
  imageScan?: ImageScanSummary | null;
}

export interface ContainerImageInput {
  customerId?: string;
  name: string;
  reference: string;
  tag: string;
  containerPort: number;
  command: string[];
  registryUsername: string | null;
  /** Only when the sign-in changes. No value keeps the password. */
  registryPassword?: string;
}

/** The images, and true when the user can add an image (the plan switch "container_images"). */
export interface ContainerImageList {
  images: ContainerImage[];
  canAdd: boolean;
  /** True when the panel scans the images for vulnerabilities (docs/image-scans.md). */
  imageScansEnabled: boolean;
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const path = (id: string) => `/container-images/${encodeURIComponent(id)}`;

export const listContainerImages = () =>
  call(() => live.request<{ data: ContainerImage[]; canAdd: boolean; imageScansEnabled: boolean }>("GET", "/container-images"))
    .then((r): ContainerImageList => ({ images: r.data, canAdd: r.canAdd, imageScansEnabled: r.imageScansEnabled }));

export const addContainerImage = (input: ContainerImageInput) =>
  call(() => live.request<ContainerImage>("POST", "/container-images", input));

/**
 * Changes an image. With the tag (also the same tag) or a new sign-in, the panel gets the
 * digest from the registry again. A new digest, port or start command goes to each website of
 * the image: the store then loads the new jobs.
 */
export async function changeContainerImage(id: string, input: Partial<ContainerImageInput>): Promise<{ image: ContainerImage; jobs: number }> {
  const r = await call(() => live.request<{ image: ContainerImage; jobs: unknown[] }>("PATCH", path(id), input));
  if (r.jobs.length > 0) void refresh();
  return { image: r.image, jobs: r.jobs.length };
}

export const removeContainerImage = (id: string) => call(() => live.request<void>("DELETE", path(id)));

/** The first 12 digits of a digest, as Podman shows it. */
export const shortDigest = (digest: string) => digest.replace(/^sha256:/, "").slice(0, 12);
