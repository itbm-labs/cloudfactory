// Projects (docs/projects.md). A project of a customer groups websites and database servers in
// environments, for example "production", "staging" and "preview". The project and each
// environment have shared environment variables. A website gets the variables of its project,
// then the variables of its environment, then its own variables. The API gives the names of the
// variables, never the values. The pages load this data when they open, so it is not in the
// state of the store.

import * as live from "./live";
import { ApiError, reload, track } from "./store";
import type { SecretRef } from "./secrets";
import type { DatabaseEngine, DatabaseServerStatus, WebsiteKind, WebsiteStatus } from "./types";

/** A website in an environment of a project. */
export interface ProjectWebsite {
  id: string;
  name: string;
  kind: WebsiteKind;
  status: WebsiteStatus;
  /** The name of the member in the stack file, when the stack of the project made the website. */
  stackMember: string | null;
}

/** A database server in an environment of a project. */
export interface ProjectDatabaseServer {
  id: string;
  name: string;
  engine: DatabaseEngine;
  status: DatabaseServerStatus;
  /** The name of the member in the stack file, when the stack of the project made the database server. */
  stackMember: string | null;
}

export interface ProjectEnvironment {
  id: string;
  /** For example "production". Lower-case letters, digits and hyphens. */
  name: string;
  /** The names of the shared variables of the environment. */
  environment: string[];
  /** The shared variables of the environment whose values are in a secret manager. */
  secretReferences: SecretRef[];
  websites: ProjectWebsite[];
  databaseServers: ProjectDatabaseServer[];
}

export interface Project {
  id: string;
  customerId: string;
  name: string;
  description: string;
  /** The names of the shared variables of the project. */
  environment: string[];
  /** The shared variables of the project whose values are in a secret manager. */
  secretReferences: SecretRef[];
  environments: ProjectEnvironment[];
  /** The stack that made the project (docs/stacks.md), or null. */
  stack: { appliedAt: string; members: number } | null;
  createdAt: string;
  updatedAt: string;
}

/** The project of a website, in the answer of the website. */
export interface WebsiteProject {
  id: string;
  name: string;
  environmentId: string;
  environmentName: string;
  /** The names of the variables that the website gets from the project and from the environment. */
  variables: string[];
}

/** The project of a database server, in the answer of the database server. */
export interface DatabaseServerProject {
  id: string;
  name: string;
  environmentId: string;
  environmentName: string;
}

/** The limits of the API (App\Models\Project and App\Models\ProjectEnvironment). */
export const PROJECT_LIMITS = {
  nameLength: 60,
  descriptionLength: 200,
  environments: 20,
  /** The largest number of variables of a website, with the variables of its project. */
  websiteVariables: 50,
} as const;

/** The environments of a new project when the user gives none. */
export const DEFAULT_ENVIRONMENTS = ["production"];

/** The changes of the variables: a value of null removes the variable. */
export type VariableChanges = Record<string, string | null>;

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields);
    throw e;
  }
}

type Answer = { project: Project; jobs: live.ApiJob[] };

const path = (id: string) => `/projects/${encodeURIComponent(id)}`;
const environmentPath = (id: string) => `/project-environments/${encodeURIComponent(id)}`;

/**
 * Follows the jobs: each website whose variables change starts a new container. With no job,
 * the panel loads its state again, because the variables of the websites can change. A load
 * that started before the change does not count: it can have the data from before the change.
 */
function follow(jobs: live.ApiJob[]) {
  if (jobs.length === 0) void reload();
  for (const job of jobs) void track(job);
}

const followAnswer = (r: Answer): Project => {
  follow(r.jobs);
  return r.project;
};

/**
 * Loads the state of the panel again after a new name, because the websites and the database
 * servers in the state show the names of their project and of their environment. A load that
 * started before the change does not count: it can have the old names.
 */
const reloadNames = (p: Project): Project => {
  void reload();
  return p;
};

export const listProjects = () =>
  call(() => live.request<{ data: Project[] }>("GET", "/projects")).then((r) => r.data);

export const readProject = (id: string) => call(() => live.request<Project>("GET", path(id)));

/** Makes a project. With no environments, the project has the environment "production". */
export const createProject = (input: { name: string; description?: string; customerId?: string; environments?: string[] }) =>
  call(() => live.request<Project>("POST", "/projects", input));

/** Changes the name and the description of the project. */
export const updateProject = (id: string, input: { name?: string; description?: string }) =>
  call(() => live.request<Project>("PATCH", path(id), input)).then(reloadNames);

/** Removes the project. Its websites and database servers stay, in no project. */
export const removeProject = (id: string) =>
  call(() => live.request<{ jobs: live.ApiJob[] }>("DELETE", path(id))).then((r) => { follow(r.jobs); });

/** Sets and removes the shared variables of the project. */
export const setProjectVariables = (id: string, variables: VariableChanges) =>
  call(() => live.request<Answer>("PATCH", `${path(id)}/environment`, { variables })).then(followAnswer);

export const addEnvironment = (projectId: string, name: string) =>
  call(() => live.request<Project>("POST", `${path(projectId)}/environments`, { name }));

export const renameEnvironment = (id: string, name: string) =>
  call(() => live.request<Project>("PATCH", environmentPath(id), { name })).then(reloadNames);

/** Removes an environment. Its websites and database servers stay, in no project. A project keeps one environment. */
export const removeEnvironment = (id: string) =>
  call(() => live.request<Answer>("DELETE", environmentPath(id))).then(followAnswer);

/** Sets and removes the shared variables of an environment. */
export const setEnvironmentVariables = (id: string, variables: VariableChanges) =>
  call(() => live.request<Answer>("PATCH", `${environmentPath(id)}/environment`, { variables })).then(followAnswer);

/** Puts a website in an environment of a project of its customer, or in no project (null). */
export const setWebsiteProject = (websiteId: string, environmentId: string | null) =>
  call(() => live.request<{ website: live.ApiWebsite; job: live.ApiJob | null }>("PUT", `/websites/${encodeURIComponent(websiteId)}/project`, { environmentId }))
    .then((r) => { void (r.job ? track(r.job) : reload()); return live.toWebsite(r.website); });

/** Puts a database server in an environment of a project of its customer, or in no project (null). */
export const setDatabaseServerProject = (id: string, environmentId: string | null) =>
  call(() => live.request<live.ApiDatabaseServer>("PUT", `/database-servers/${encodeURIComponent(id)}/project`, { environmentId }))
    .then((r) => { void reload(); return live.toDatabaseServer(r); });
