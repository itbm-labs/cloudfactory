// The vulnerability scans of the images (docs/image-scans.md). The agent scans an image with
// Grype, as the Unix user of a website that runs it. The panel scans the custom images, the
// container images of the customers and the images that the deploys build. The pages load
// this data when they open, so it is not in the state of the store.

import * as live from "./live";
import { ApiError } from "./store";

export type ImageScanSeverity = "critical" | "high" | "medium" | "low" | "negligible" | "unknown";

/** The severities, from the most severe. */
export const SEVERITIES: ImageScanSeverity[] = ["critical", "high", "medium", "low", "negligible", "unknown"];

/** The last scan of one version of an image, for a list. */
export interface ImageScanSummary {
  id: string;
  /** A failed scan keeps the result of the scan before it. */
  state: "running" | "done" | "failed";
  /** Null before the first complete scan. */
  counts: Record<ImageScanSeverity, number> | null;
  total: number;
  /** The vulnerabilities with a fixed version of the package. */
  fixable: number;
  /** The vulnerabilities in the CISA catalogue of known exploited vulnerabilities. */
  exploited: number;
  /** The end of the last complete scan. */
  scannedAt: string | null;
  startedAt: string | null;
}

export interface ImageScanFinding {
  id: string;
  severity: ImageScanSeverity;
  package: string;
  version: string;
  type: string;
  fixedIn: string | null;
  path: string | null;
  exploited: boolean;
  url: string | null;
  title: string | null;
}

export interface ImageScan extends ImageScanSummary {
  trigger: "manual" | "scheduled";
  /** The digest of the image, or the ID of a built image. */
  digest: string;
  distro: string | null;
  scanner: string | null;
  databaseBuiltAt: string | null;
  /** The most severe vulnerabilities, at most 500. */
  findings: ImageScanFinding[];
  truncated: boolean;
  error: string | null;
  jobId: string | null;
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

const id = (value: string) => encodeURIComponent(value);
const releasePath = (websiteId: string, releaseId: string) => `/websites/${id(websiteId)}/deploy/releases/${id(releaseId)}/scan`;

export const readImageScan = (scanId: string) => call(() => live.request<ImageScan>("GET", `/image-scans/${id(scanId)}`));

export const readReleaseScan = (websiteId: string, releaseId: string) => call(() => live.request<ImageScan>("GET", releasePath(websiteId, releaseId)));

/** A scan that started, and its job: store.track follows the job. */
type Started = { scan: ImageScan; job: live.ApiJob };

/** Scans the current version of a custom image of the administrators now. */
export const scanImage = (imageId: string) => call(() => live.request<Started>("POST", `/images/${id(imageId)}/scan`));

/** Scans the current version of a container image of a customer now. */
export const scanContainerImage = (imageId: string) => call(() => live.request<Started>("POST", `/container-images/${id(imageId)}/scan`));

/** Scans the image that a deploy built for a release now. */
export const scanRelease = (websiteId: string, releaseId: string) => call(() => live.request<Started>("POST", releasePath(websiteId, releaseId)));

export const readImageScanSettings = () => call(() => live.request<{ enabled: boolean }>("GET", "/image-scans/settings"));

export const setImageScanSettings = (enabled: boolean) => call(() => live.request<{ enabled: boolean }>("PUT", "/image-scans/settings", { enabled }));
