// Secret managers (docs/secret-managers.md). An environment variable or a build secret can get
// its value from a secret manager. The API gives where each value is: the account, the path and
// the key. It never gives a value or a credential. The pages load this data when they open, so
// it is not in the state of the store.

import * as live from "./live";
import type { Project } from "./projects";
import { ApiError, reload, track } from "./store";

export type SecretManagerKind = "doppler" | "infisical" | "vault";

/** An account at a secret manager. It belongs to one customer. */
export interface SecretAccount {
  id: string;
  customerId: string;
  kind: SecretManagerKind;
  name: string;
  address: string;
  /** True when an administrator set the address. Only then can it be in a private network. */
  privateAddress: boolean;
  /** The settings of the kind. They are not secret, for example the mount of Vault. */
  settings: Record<string, string>;
  /** The names of the credentials that have a value. The API never gives the values. */
  credentials: string[];
  /** The number of the references that use the account. The copies on the previews do not count. */
  variables: number;
  /** The last sign-in of the panel with the account, and its error. */
  checkedAt: string | null;
  checkError: string | null;
  createdAt: string | null;
}

/** A credential of a kind of secret manager. */
export interface SecretKindCredential {
  id: string;
  label: string;
  /** True: the form hides the value as a password. */
  secret: boolean;
  optional: boolean;
}

/** A setting of a kind of secret manager. A setting with options is a select. */
export interface SecretKindSetting {
  id: string;
  label: string;
  optional: boolean;
  pattern?: string;
  options?: string[];
  default?: string;
}

/** A kind of secret manager, with the fields of its form (App\Services\Secrets\Kinds). */
export interface SecretKind {
  id: SecretManagerKind;
  name: string;
  /** The default address. Empty: the user must give the address. */
  address: string;
  /** True: the panel always connects to the default address. */
  fixedAddress: boolean;
  credentials: SecretKindCredential[];
  settings: SecretKindSetting[];
  /** The hints of the path and of the key of a reference. */
  path: string;
  key: string;
}

/**
 * A new account, or a change. An empty credential keeps its current value. A new address needs
 * the credentials of the sign-in again.
 */
export interface SecretAccountInput {
  name: string;
  /** For a new account only. */
  kind?: SecretManagerKind;
  address?: string;
  settings?: Record<string, string>;
  credentials?: Record<string, string>;
  /** For a new account only. An administrator and a reseller select the customer. */
  customerId?: string;
}

/** An environment variable or a build secret whose value is in a secret manager. */
export interface SecretRef {
  name: string;
  accountId: string;
  /** Null when the account does not exist. */
  accountName: string | null;
  kind: SecretManagerKind | null;
  path: string;
  key: string;
}

/** Where the value of a reference is. */
export interface SecretRefInput {
  accountId: string;
  path: string;
  key: string;
}

/** The changes of the references: a value of null removes the reference. */
export type SecretRefChanges = Record<string, SecretRefInput | null>;

/** PHP gives an empty list for an account with no settings, for example of Doppler. */
interface ApiSecretAccount extends Omit<SecretAccount, "settings"> { settings: Record<string, string> | [] }

const toSecretAccount = (a: ApiSecretAccount): SecretAccount => ({ ...a, settings: Array.isArray(a.settings) ? {} : a.settings });
const accountPath = (id: string) => `/secret-accounts/${encodeURIComponent(id)}`;
const refsPath = (websiteId: string) => `/websites/${encodeURIComponent(websiteId)}/secret-references`;

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/**
 * Follows the jobs of a change of the variables. With no job, the panel loads its state again,
 * because a reference replaces the value with the same name.
 */
function follow(jobs: live.ApiJob[]) {
  if (jobs.length === 0) void reload();
  for (const job of jobs) void track(job);
}

/** The accounts that the user can see, and the kinds with the fields of their forms. */
export const listSecretAccounts = (): Promise<{ accounts: SecretAccount[]; kinds: SecretKind[] }> =>
  call(() => live.request<{ data: ApiSecretAccount[]; kinds: SecretKind[] }>("GET", "/secret-accounts"))
    .then((r) => ({ accounts: r.data.map(toSecretAccount), kinds: r.kinds }));

/** Adds an account. The panel signs in with the credentials before it keeps them. */
export const addSecretAccount = (input: SecretAccountInput) =>
  call(() => live.request<ApiSecretAccount>("POST", "/secret-accounts", input)).then(toSecretAccount);

/** Changes an account. A change of the address, of the settings or of the credentials makes the panel sign in again. */
export const changeSecretAccount = (id: string, input: SecretAccountInput) =>
  call(() => live.request<ApiSecretAccount>("PATCH", accountPath(id), input)).then(toSecretAccount);

/** Signs in again with the account. The answer has the result in checkedAt and checkError. */
export const checkSecretAccount = (id: string) =>
  call(() => live.request<ApiSecretAccount>("POST", `${accountPath(id)}/check`)).then(toSecretAccount);

/** Removes an account that no reference uses. */
export const removeSecretAccount = (id: string) => call(() => live.request<void>("DELETE", accountPath(id)));

export const listSecretRefs = (websiteId: string): Promise<SecretRef[]> =>
  call(() => live.request<{ data: SecretRef[] }>("GET", refsPath(websiteId))).then((r) => r.data);

/** Sets and removes references of a website. A job starts a new container when the variables change. */
export const setWebsiteSecretRefs = (websiteId: string, references: SecretRefChanges): Promise<SecretRef[]> =>
  call(() => live.request<{ data: SecretRef[]; job: live.ApiJob | null }>("PATCH", refsPath(websiteId), { references })).then((r) => {
    follow(r.job ? [r.job] : []);
    return r.data;
  });

/** Sets and removes references of a project. Each website whose variables change gets a job. */
export const setProjectSecretRefs = (projectId: string, references: SecretRefChanges): Promise<Project> =>
  call(() => live.request<{ project: Project; jobs: live.ApiJob[] }>("PATCH", `/projects/${encodeURIComponent(projectId)}/secret-references`, { references })).then((r) => {
    follow(r.jobs);
    return r.project;
  });

/** Sets and removes references of an environment of a project. Each website whose variables change gets a job. */
export const setEnvironmentSecretRefs = (environmentId: string, references: SecretRefChanges): Promise<Project> =>
  call(() => live.request<{ project: Project; jobs: live.ApiJob[] }>("PATCH", `/project-environments/${encodeURIComponent(environmentId)}/secret-references`, { references })).then((r) => {
    follow(r.jobs);
    return r.project;
  });

/** Sets and removes references of the build secrets. A reference replaces the build secret with the same name. The next deploy reads the values. */
export const setDeploySecretRefs = (websiteId: string, references: SecretRefChanges): Promise<SecretRef[]> =>
  call(() => live.request<{ data: SecretRef[] }>("PATCH", `/websites/${encodeURIComponent(websiteId)}/deploy/secret-references`, { references })).then((r) => r.data);

/** Reads the values again. The website gets a new container with no stop. */
export const applySecrets = (websiteId: string) =>
  call(() => live.request<{ job: live.ApiJob }>("POST", `${refsPath(websiteId)}/apply`)).then((r) => { void track(r.job); });
