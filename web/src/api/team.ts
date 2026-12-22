// The team of the own account of the user: the other administrators of the provider, or the
// other users of the same reseller or website owner (docs/security.md#team-roles). The team page
// loads the list when it opens, so the list is not in the state of the store.

import * as live from "./live";
import { ApiError, type NewAccess } from "./store";
import type { Confirmation, TeamRole } from "./types";

export interface TeamMember {
  id: string;
  name: string;
  email: string;
  teamRole: TeamRole;
  /** A collaborator or a viewer of a website owner can see only these websites. Null: all websites. */
  websiteIds: string[] | null;
  totpEnabled: boolean;
  /** The member has a temporary password and must set a new one at the next sign-in. */
  mustChangePassword: boolean;
  createdAt: string;
}

/** A role that a member of this account can have. */
export interface TeamRoleOption {
  value: TeamRole;
  label: string;
  description: string;
}

export interface Team {
  members: TeamMember[];
  roles: TeamRoleOption[];
}

interface ApiMember {
  id: number;
  name: string;
  email: string;
  teamRole: TeamRole;
  websiteIds?: string[] | null;
  totpEnabled: boolean;
  mustChangePassword: boolean;
  createdAt: string | null;
}

const toMember = (m: ApiMember): TeamMember => ({
  id: String(m.id),
  name: m.name,
  email: m.email,
  teamRole: m.teamRole,
  websiteIds: m.websiteIds ?? null,
  totpEnabled: m.totpEnabled,
  mustChangePassword: m.mustChangePassword,
  createdAt: m.createdAt ?? "",
});

async function call<T>(run: () => Promise<T>): Promise<T> {
  try {
    return await run();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

/** A change to the administrators needs the password and, when TOTP is on, a code. */
function confirmation(confirm: Confirmation | undefined): { password?: string; totp?: string } {
  return confirm ? { password: confirm.password, totp: confirm.totp.trim() || undefined } : {};
}

export function listTeam(): Promise<Team> {
  return call(async () => {
    const r = await live.request<{ data: ApiMember[]; roles: TeamRoleOption[] }>("GET", "/team");
    return { members: r.data.map(toMember), roles: r.roles };
  });
}

/** Adds a member with a temporary password. The panel shows the password one time only. */
export function addMember(input: { name: string; email: string; teamRole: TeamRole; websiteIds?: string[] | null }, confirm?: Confirmation): Promise<NewAccess> {
  return call(async () => {
    const r = await live.request<ApiMember & { temporaryPassword: string }>("POST", "/team", { name: input.name.trim(), email: input.email.trim(), teamRole: input.teamRole, ...(input.websiteIds ? { websiteIds: input.websiteIds } : {}), ...confirmation(confirm) });
    return { email: r.email, temporaryPassword: r.temporaryPassword };
  });
}

/**
 * Gives the member a different role or a different list of websites (null: all websites). A new
 * role signs the member out.
 */
export function changeMember(id: string, change: { teamRole: TeamRole; websiteIds?: string[] | null }, confirm?: Confirmation): Promise<TeamMember> {
  return call(async () => toMember(await live.request<ApiMember>("PATCH", `/team/${id}`, { ...change, ...confirmation(confirm) })));
}

/** Session controls: signs out all sessions of the member. The API tokens of the member stay. */
export function signOutMember(id: string): Promise<number> {
  return call(async () => (await live.request<{ signedOut: number }>("POST", `/team/${id}/sign-out`)).signedOut);
}

export function removeMember(id: string, confirm?: Confirmation): Promise<void> {
  return call(async () => {
    await live.request("DELETE", `/team/${id}`, confirm ? confirmation(confirm) : undefined);
  });
}
