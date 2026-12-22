// The GitHub App of the panel and the GitHub accounts of the customers (docs/github-app.md).
// An administrator makes one GitHub App for the panel. A customer connects a GitHub account (an
// installation of the app), and a Git source deploys a repository of that account with a
// short-lived token and no deploy key. The API never gives a key, a secret or a token. The
// pages load this data when they open, so it is not in the state of the store.

import * as live from "./live";
import { ApiError } from "./store";

/** The permissions that GitHub gave to the app, for example { contents: "read" }. */
export type GitHubPermissions = Record<string, "read" | "write" | "admin">;

/** The app of the panel. The answer has no private key, no client secret and no webhook secret. */
export interface GitHubAppInfo {
  appId: number;
  slug: string;
  name: string;
  /** The GitHub user or organisation that owns the app. */
  owner: string;
  ownerType: "User" | "Organization";
  htmlUrl: string;
  /** The settings page of the app on GitHub. */
  settingsUrl: string;
  /** The page on GitHub where a customer installs the app. */
  installUrl: string;
  clientId: string;
  permissions: GitHubPermissions;
  events: string[];
  /** The number of connected GitHub accounts. */
  installations: number;
  /** The number of websites that deploy with the app. */
  websites: number;
  createdAt: string | null;
}

export interface GitHubAppAnswer {
  /** Null when the panel has no app. */
  app: GitHubAppInfo | null;
  /** The address of the webhook of the app. GitHub must reach it. */
  webhookUrl: string;
  /** GitHub sends the browser of the administrator to this address after it made the app. */
  redirectUrl: string;
  /** GitHub sends the browser of a customer to this address after an installation. */
  callbackUrl: string;
}

/** The start of the manifest flow: the browser posts the manifest to the address on GitHub. */
export interface GitHubManifest {
  url: string;
  manifest: string;
}

/** New keys of the app. An empty or missing field keeps its current value. */
export interface GitHubAppKeys {
  privateKey?: string;
  clientSecret?: string;
  webhookSecret?: string;
}

/** "suspended" and "removed" come from the events of GitHub. Only an active account can deploy. */
export type GitHubInstallationState = "active" | "suspended" | "removed";

/** A GitHub account of a customer: an installation of the app on a GitHub user or organisation. */
export interface GitHubInstallation {
  /** The ID of the panel. */
  id: string;
  customerId: string;
  customerName: string | null;
  /** The ID of GitHub. */
  installationId: number;
  account: string;
  accountType: "User" | "Organization";
  /** "all": the app can read all repositories of the account. "selected": only some. */
  repositorySelection: "all" | "selected";
  state: GitHubInstallationState;
  /** The page on GitHub where the account selects the repositories of the app. */
  settingsUrl: string;
  /** The number of websites that deploy from the account. */
  websites: number;
  createdAt: string | null;
}

export interface GitHubInstallations {
  /** Null when the panel has no app: the panel then shows no GitHub choice. */
  app: { name: string; slug: string } | null;
  data: GitHubInstallation[];
}

export interface GitHubRepository {
  id: number;
  /** "owner/name". */
  fullName: string;
  private: boolean;
  defaultBranch: string;
  htmlUrl: string;
}

export interface GitHubRepositories {
  data: GitHubRepository[];
  repositorySelection: "all" | "selected";
  /** True when the account has more than the 500 repositories of the list. */
  truncated: boolean;
}

export interface GitHubBranch {
  name: string;
  protected: boolean;
}

export interface GitHubBranches {
  data: GitHubBranch[];
  defaultBranch: string;
  truncated: boolean;
}

/** The GitHub account and the repository of a Git source that deploys with the app. */
export interface GitSourceGitHub {
  /** The ID of the GitHub account in the panel (GitHubInstallation.id). */
  installationId: string;
  account: string;
  /** "owner/name". */
  repository: string;
  repositoryUrl: string;
  state: GitHubInstallationState;
}

/** The answer of the setup callback: the connected account, or a request to the owner of the organisation. */
export type GitHubConnection =
  | { status: "connected"; installation: GitHubInstallation }
  | { status: "requested"; message: string };

/** The values that GitHub gives in the address of the setup callback. */
export interface GitHubSetup {
  state: string;
  installationId: number;
  setupAction: string;
  code: string | null;
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/** True for an address on github.com. The browser goes only to such an address. */
export const isGitHubUrl = (url: string) => url.startsWith("https://github.com/");

const installationPath = (id: string) => `/github/installations/${encodeURIComponent(id)}`;

// The app of the panel. Only an administrator.

export const readGitHubApp = () => call(() => live.request<GitHubAppAnswer>("GET", "/github/app"));

/** Starts the manifest flow. Null organisation: the app belongs to the GitHub user of the administrator. */
export const startGitHubManifest = (input: { name: string; organization: string | null }) =>
  call(() => live.request<GitHubManifest>("POST", "/github/app/manifest", { name: input.name.trim(), organization: input.organization?.trim() || null }));

/** GitHub made the app and sent the browser back with a code: the panel converts the code. */
export const finishGitHubManifest = (code: string, state: string) =>
  call(() => live.request<GitHubAppAnswer>("POST", "/github/app/callback", { code, state }));

/** Sends only the keys that have a value. */
export const setGitHubApp = (keys: GitHubAppKeys) => {
  const body = Object.fromEntries(Object.entries(keys).filter(([, v]) => typeof v === "string" && v.trim() !== ""));
  return call(() => live.request<GitHubAppAnswer>("PATCH", "/github/app", body));
};

/** Forgets the app and its keys. The administrator deletes the app on GitHub also. */
export const removeGitHubApp = () => call(() => live.request<void>("DELETE", "/github/app"));

// The GitHub accounts of the customers.

/**
 * The GitHub accounts of the customers that the user can see. Null when the user cannot read
 * them (status 403, for example a member with a list of websites): no GitHub choice.
 */
export async function readGitHubInstallations(): Promise<GitHubInstallations | null> {
  try {
    return await live.request<GitHubInstallations>("GET", "/github/installations");
  } catch (e) {
    if (e instanceof live.LiveError && e.status === 403) return null;
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/** Starts a connection: gives the address on GitHub where the user installs the app. */
export const startGitHubConnection = (customerId: string) =>
  call(() => live.request<{ url: string }>("POST", "/github/installations/connect", { customerId })).then((r) => r.url);

/** GitHub sent the browser back after the installation: the panel checks the account and keeps it. */
export async function finishGitHubConnection(setup: GitHubSetup): Promise<GitHubConnection> {
  const answer = await call(() => live.request<GitHubInstallation | { status: "requested"; message: string }>("POST", "/github/installations/callback", setup));
  return "status" in answer && answer.status === "requested" ? answer : { status: "connected", installation: answer as GitHubInstallation };
}

/** Removes a GitHub account from the panel. The app stays on GitHub. */
export const removeGitHubInstallation = (id: string) => call(() => live.request<void>("DELETE", installationPath(id)));

export const readGitHubRepositories = (installationId: string) =>
  call(() => live.request<GitHubRepositories>("GET", `${installationPath(installationId)}/repositories`));

/** The first 100 branches of a repository ("owner/name") of the account. */
export const readGitHubBranches = (installationId: string, repository: string) =>
  call(() => live.request<GitHubBranches>("GET", `${installationPath(installationId)}/branches?repository=${encodeURIComponent(repository)}`));
