// Stacks (docs/stacks.md). A stack file makes or changes the websites, the database servers and
// the network of one project of one customer in one step. The preview shows what an apply would
// add, change and remove, and makes nothing. The panel keeps the file with each value of an
// environment variable replaced by null: the API never gives a value back.

import type { Project } from "./projects";
import * as live from "./live";
import { ApiError, reload, track } from "./store";
import type { DatabaseServerStatus, JobState, WebsiteStatus } from "./types";

/** What an apply does with a member. */
export type StackAction = "add" | "change" | "unchanged" | "retry" | "remove" | "keep";

export type StackMemberType = "website" | "databaseServer" | "network";

/** A field that an apply changes. The API gives no value for a secret field, for example the environment. */
export interface StackChange {
  field: string;
  from: string | number | boolean | null;
  to: string | number | boolean | null;
}

/** A row of the plan: a website, a database server or a network. */
export interface StackPlanMember {
  type: StackMemberType;
  /** The name of the member in the file. */
  name: string;
  action: StackAction;
  /** One sentence that tells why. */
  reason: string;
  changes: StackChange[];
  /** The names of the variables of a website, never the values. */
  environment: { set: string[]; keep: string[]; remove: string[] } | null;
  /** The website starts a new container. */
  restart: boolean;
  /** The website, the database server or the network of the row. Null for a new member. */
  resource: { id: string; name: string; status: WebsiteStatus | DatabaseServerStatus | null } | null;
}

/** The errors of a stack: the path in the file (or a body field) and its messages. */
export type StackErrors = Record<string, string[]>;

export interface StackPlan {
  valid: boolean;
  project: { id: string | null; name: string; action: "add" | "unchanged" };
  environment: { id: string | null; name: string; action: "add" | "unchanged" };
  prune: boolean;
  members: StackPlanMember[];
  counts: Record<StackAction, number>;
  /** An empty object when the plan is valid. A recorded answer can have an empty list. */
  errors: StackErrors | [];
}

/** A member of the stack of a project, after an apply. */
export interface StackStateMember {
  type: StackMemberType;
  name: string;
  /** The website, the database server or the network. Null when a person removed it. */
  id: string | null;
  resourceName: string | null;
  status: WebsiteStatus | DatabaseServerStatus | null;
  /** The last job of the member. */
  job: { id: string; title: string; state: JobState; error: string | null } | null;
}

/** The stored file of the stack of a project, and the state of each member. */
export interface StackState {
  projectId: string;
  /** Null when no stack made the project. */
  appliedAt: string | null;
  environment: string | null;
  /** The stored file: each value of an environment variable is null. */
  file: Record<string, unknown> | null;
  members: StackStateMember[];
}

export interface StackInput {
  customerId?: string;
  /** The name of the project. The panel makes the project when the customer has no project with this name. */
  project: string;
  environment?: string;
  /** The stack file as a JSON object. */
  stack: unknown;
  /** Remove the members that the stack made and that the file does not have. */
  prune: boolean;
}

export interface StackApplied {
  project: Project;
  plan: StackPlan;
  jobs: live.ApiJob[];
}

/** An error of a stack request, with all messages of each path. */
export class StackError extends ApiError {
  constructor(message: string, fields: Record<string, string>, readonly errors: StackErrors, status = 0) {
    super(message, fields, status);
    this.name = "StackError";
  }
}

/** The errors of a plan or of an answer. A recorded answer has an empty list for no errors. */
export const stackErrors = (errors: StackErrors | [] | undefined | null): StackErrors =>
  errors && !Array.isArray(errors) ? errors : {};

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) {
      const errors = stackErrors((e.body as { errors?: StackErrors } | undefined)?.errors);
      throw new StackError(e.message, e.fields, errors, e.status);
    }
    throw e;
  }
}

/**
 * Follows the jobs of an apply. With no job, the panel loads its state again, because the apply
 * can change members with no job, for example the deploy settings.
 */
function follow(jobs: live.ApiJob[]) {
  if (jobs.length === 0) void reload();
  for (const job of jobs) void track(job);
}

/** What an apply of the file would do. Changes nothing. The errors of the file are in the plan. */
export const previewStack = (input: StackInput) =>
  call(() => live.request<StackPlan>("POST", "/stacks/preview", input));

/** Makes and changes the members of the stack. Nothing is made when one check fails. */
export const applyStack = (input: StackInput) =>
  call(() => live.request<StackApplied>("POST", "/stacks", input)).then((r) => { follow(r.jobs); return r; });

/** The stored file of the stack of a project, with no values, and the state of each member. */
export const readStack = (projectId: string) =>
  call(() => live.request<StackState>("GET", `/projects/${encodeURIComponent(projectId)}/stack`));

/** The sections of the file that are JSON objects. A recorded answer can have an empty list in their place. */
const OBJECT_SECTIONS = ["environment", "git", "runtime"];

/**
 * The stored file as text to read and to apply again, formatted with 2 spaces. An empty list in
 * the place of an object (a recorded answer) becomes an empty object again.
 */
export function stackText(file: Record<string, unknown>): string {
  const object = (v: unknown) => (Array.isArray(v) && v.length === 0 ? {} : v);
  const members = (section: unknown, fields: string[]) => {
    const all = object(section);
    if (!all || typeof all !== "object" || Array.isArray(all)) return all;
    return Object.fromEntries(Object.entries(all as Record<string, unknown>).map(([name, member]) => {
      if (!member || typeof member !== "object" || Array.isArray(member)) return [name, member];
      return [name, Object.fromEntries(Object.entries(member as Record<string, unknown>).map(([k, v]) => [k, fields.includes(k) ? object(v) : v]))];
    }));
  };
  const out: Record<string, unknown> = { ...file };
  if ("websites" in out) out.websites = members(out.websites, OBJECT_SECTIONS);
  if ("databaseServers" in out) out.databaseServers = members(out.databaseServers, []);
  return JSON.stringify(out, null, 2);
}
