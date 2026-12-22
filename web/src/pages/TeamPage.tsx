import { useState } from "react";
import { useAction, useLoad, useStore } from "../api/hooks";
import type { NewAccess } from "../api/store";
import { addMember, changeMember, listTeam, removeMember, signOutMember, type TeamMember, type TeamRoleOption } from "../api/team";
import type { TeamRole } from "../api/types";
import { ConfirmIdentityFields, NO_CONFIRMATION } from "../components/ConfirmIdentity";
import { Topbar } from "../components/Layout";
import { NotLoaded } from "../components/NotLoaded";
import { Card, Field, FormError, Modal, PageHeader, RowMenu, Status, TableWrap } from "../components/ui";
import { shortDate } from "../lib/format";
import { TEAM_ROLE_LABEL } from "../lib/roles";
import { AccessDialog } from "./CustomersPage";

/**
 * The team of the own account: the other administrators of the provider, or the other users of
 * the same reseller or website owner. A manager adds members and gives each member a team role
 * (docs/security.md#team-roles).
 */
export function TeamPage() {
  const state = useStore();
  const me = state.session.user;
  const administrator = me.role === "administrator";
  // Team roles: a collaborator or a viewer of a website owner can have a list of websites.
  const owner = me.role === "owner";
  const websiteName = (id: string) => state.websites.find((w) => w.id === id)?.name ?? "Removed website";
  const websitesText = (ids: string[] | null) => ids === null ? "All" : ids.length === 0 ? "None" : ids.length <= 2 ? ids.map(websiteName).join(", ") : `${ids.length} websites`;
  const team = useLoad(listTeam, []);
  const [adding, setAdding] = useState(false);
  const [changing, setChanging] = useState<TeamMember | null>(null);
  const [removing, setRemoving] = useState<TeamMember | null>(null);
  const [signingOut, setSigningOut] = useState<TeamMember | null>(null);
  const signOut = useAction(signOutMember);
  const [access, setAccess] = useState<NewAccess | null>(null);
  const members = team.data?.members ?? [];
  const roles = team.data?.roles ?? [];
  const manager = me.scopes.includes("team:write");

  return (
    <>
      <Topbar />
      <main id="main" className="content">
        <PageHeader
          title="Team"
          description={administrator
            ? "The administrators of the panel. The team role of each administrator gives what the administrator can see and change."
            : "The users of your account. The team role of each user gives what the user can see and change."}
          actions={manager && <button type="button" className="btn btn-primary" onClick={() => setAdding(true)}>Add member</button>}
        />
        <FormError error={team.error} />
        <div className="stack">
          <Card title="Members">
            {members.length > 0 && (
              <div className="card-body" style={{ paddingBottom: 0 }}>
                {/* Session controls: who uses TOTP. */}
                <p className="muted">{members.filter((m) => m.totpEnabled).length} of {members.length} members use TOTP. A member without TOTP signs in with a password only.</p>
                <FormError error={signOut.error} />
              </div>
            )}
            <TableWrap>
              <table aria-busy={team.loading}>
                <thead><tr><th scope="col">Member</th><th scope="col">Team role</th>{owner && <th scope="col">Websites</th>}<th scope="col">Sign-in</th><th scope="col">Since</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
                <tbody>
                  {members.map((m) => (
                    <tr key={m.id}>
                      <td><strong>{m.name}</strong><span className="cell-sub">{m.email}</span></td>
                      <td>{TEAM_ROLE_LABEL[m.teamRole]}</td>
                      {owner && <td>{websitesText(m.websiteIds)}</td>}
                      <td>
                        {m.mustChangePassword ? <Status tone="warning">Temporary password</Status> : m.totpEnabled ? <Status tone="success">Password and TOTP</Status> : <Status tone="neutral">Password only</Status>}
                      </td>
                      <td>{m.createdAt ? shortDate(m.createdAt) : ""}</td>
                      <td className="cell-actions">
                        {m.id === me.id ? <span className="muted small nowrap">You</span> : manager && (
                          <RowMenu label={`Actions for ${m.email}`} actions={[
                            { label: "Change access…", onSelect: () => setChanging(m) },
                            { label: "Sign out everywhere…", onSelect: () => setSigningOut(m) },
                            { label: "Remove from the team…", onSelect: () => setRemoving(m), danger: true },
                          ]} />
                        )}
                      </td>
                    </tr>
                  ))}
                  {members.length === 0 && <tr><td colSpan={owner ? 6 : 5} className="muted">{team.loading ? "Loading…" : team.error ? <NotLoaded /> : "No members."}</td></tr>}
                </tbody>
              </table>
            </TableWrap>
          </Card>
          {roles.length > 0 && (
            <Card title="Team roles">
              <TableWrap>
                <table>
                  <thead><tr><th scope="col">Role</th><th scope="col">What the member can do</th></tr></thead>
                  <tbody>
                    {roles.map((r) => (
                      <tr key={r.value}>
                        <th scope="row" className="nowrap">{r.label}</th>
                        <td>{r.description}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </TableWrap>
            </Card>
          )}
        </div>
        {adding && <AddDialog roles={roles} administrator={administrator} owner={owner} onClose={() => setAdding(false)} onDone={(a) => { setAdding(false); setAccess(a); team.reload(); }} />}
        {changing && <ChangeDialog member={changing} roles={roles} administrator={administrator} owner={owner} onClose={() => setChanging(null)} onDone={() => { setChanging(null); team.reload(); }} />}
        {removing && <RemoveDialog member={removing} administrator={administrator} onClose={() => setRemoving(null)} onDone={() => { setRemoving(null); team.reload(); }} />}
        {access && <AccessDialog access={access} onClose={() => setAccess(null)} />}
        {signingOut && (
          <Modal
            title={`Sign out ${signingOut.name} everywhere?`}
            onClose={() => setSigningOut(null)}
            footer={<><button type="button" className="btn" onClick={() => setSigningOut(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={signOut.busy} onClick={async () => { await signOut.run(signingOut.id); setSigningOut(null); }}>Sign out</button></>}
          >
            <p>The panel signs out all sessions of {signingOut.name}. The API tokens of the member stay. Use this when a member lost a device. To stop all access, remove the member.</p>
          </Modal>
        )}
      </main>
    </>
  );
}

function RoleField({ roles, value, onChange, error }: { roles: TeamRoleOption[]; value: TeamRole; onChange: (role: TeamRole) => void; error?: string }) {
  const chosen = roles.find((r) => r.value === value);
  return (
    <Field label="Team role" hint={chosen?.description} error={error}>
      {(p) => (
        <select {...p} className="select" value={value} onChange={(e) => onChange(e.target.value as TeamRole)}>
          {roles.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
        </select>
      )}
    </Field>
  );
}

/** The roles that can have a list of websites (TeamController::websiteList). */
const LIMITED_ROLES: TeamRole[] = ["collaborator", "viewer"];

/** All websites of the account (null), or a list of chosen websites. */
function WebsitesField({ value, onChange, error }: { value: string[] | null; onChange: (value: string[] | null) => void; error?: string }) {
  const websites = useStore().websites;
  return (
    <div className="field">
      <fieldset className="radio-cards">
        <legend>Websites</legend>
        {([
          [false, "All websites", "The member sees all websites of the account, also new websites, and the DNS and the email."],
          [true, "Only chosen websites", "The member sees only these websites, with their databases and backups. The member cannot add a website or see the DNS, the email or the account."],
        ] as const).map(([chosen, label, hint]) => (
          <label key={label} className="radio-card">
            <input type="radio" name="website-access" checked={(value !== null) === chosen} onChange={() => onChange(chosen ? [] : null)} />
            <span><strong>{label}</strong><span>{hint}</span></span>
          </label>
        ))}
      </fieldset>
      {value !== null && (
        <div className="checkbox-list checkbox-list-wide" role="group" aria-label="Chosen websites" style={{ marginTop: 8 }}>
          {websites.map((w) => (
            <label key={w.id} className="check">
              <input type="checkbox" checked={value.includes(w.id)} onChange={(e) => onChange(e.target.checked ? [...value, w.id] : value.filter((id) => id !== w.id))} />
              {w.name}
            </label>
          ))}
        </div>
      )}
      {error && <p className="error" role="alert">{error}</p>}
    </div>
  );
}

function AddDialog({ roles, administrator, owner, onClose, onDone }: { roles: TeamRoleOption[]; administrator: boolean; owner: boolean; onClose: () => void; onDone: (access: NewAccess) => void }) {
  const [form, setForm] = useState<{ name: string; email: string; teamRole: TeamRole; websiteIds: string[] | null }>({ name: "", email: "", teamRole: (roles.find((r) => r.value === "viewer") ?? roles[0])?.value ?? "viewer", websiteIds: null });
  const limited = owner && LIMITED_ROLES.includes(form.teamRole);
  // Second audit, finding F09: a new administrator needs the password and a code.
  const [confirm, setConfirm] = useState(NO_CONFIRMATION);
  const add = useAction(addMember);
  return (
    <Modal title="Add member" onClose={onClose} footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="add-member" className="btn btn-primary" disabled={add.busy}>Add member</button></>}>
      <form id="add-member" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await add.run({ ...form, websiteIds: limited ? form.websiteIds : null }, administrator ? confirm : undefined);
        if (r.ok) onDone(r.value);
      }}>
        <FormError error={add.error} shown={["name", "email", "teamRole", "websiteIds", "password", "totp"]} />
        <p className="muted">The panel sends no email. The new member gets a temporary password, which you give to the member. The member must set a new password at the first sign-in.</p>
        <Field label="Name" error={add.error?.fields.name}>{(p) => <input {...p} className="input" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />}</Field>
        <Field label="Email" hint="The member signs in with this address." error={add.error?.fields.email}>{(p) => <input {...p} className="input" type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} />}</Field>
        <RoleField roles={roles} value={form.teamRole} onChange={(teamRole) => setForm({ ...form, teamRole })} error={add.error?.fields.teamRole} />
        {limited && <WebsitesField value={form.websiteIds} onChange={(websiteIds) => setForm({ ...form, websiteIds })} error={add.error?.fields.websiteIds} />}
        {administrator && <ConfirmIdentityFields value={confirm} onChange={setConfirm} error={add.error} />}
      </form>
    </Modal>
  );
}

function ChangeDialog({ member, roles, administrator, owner, onClose, onDone }: { member: TeamMember; roles: TeamRoleOption[]; administrator: boolean; owner: boolean; onClose: () => void; onDone: () => void }) {
  const [role, setRole] = useState<TeamRole>(member.teamRole);
  const [websiteIds, setWebsiteIds] = useState<string[] | null>(member.websiteIds);
  const limited = owner && LIMITED_ROLES.includes(role);
  const list = limited ? websiteIds : null;
  const same = role === member.teamRole && JSON.stringify([...list ?? []].sort()) === JSON.stringify([...member.websiteIds ?? []].sort()) && (list === null) === (member.websiteIds === null);
  const [confirm, setConfirm] = useState(NO_CONFIRMATION);
  const change = useAction(changeMember);
  return (
    <Modal title={`Change the access of ${member.name}`} onClose={onClose} footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="change-member" className="btn btn-primary" disabled={change.busy || same}>Save access</button></>}>
      <form id="change-member" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if ((await change.run(member.id, { teamRole: role, ...(owner ? { websiteIds: list } : {}) }, administrator ? confirm : undefined)).ok) onDone();
      }}>
        <FormError error={change.error} shown={["teamRole", "websiteIds", "password", "totp"]} />
        <RoleField roles={roles} value={role} onChange={setRole} error={change.error?.fields.teamRole} />
        {limited && <WebsitesField value={websiteIds} onChange={setWebsiteIds} error={change.error?.fields.websiteIds} />}
        <p className="muted small">A new role signs {member.name} out and deletes the API tokens of the member, because the tokens have the scopes of the old role.</p>
        {administrator && <ConfirmIdentityFields value={confirm} onChange={setConfirm} error={change.error} />}
      </form>
    </Modal>
  );
}

function RemoveDialog({ member, administrator, onClose, onDone }: { member: TeamMember; administrator: boolean; onClose: () => void; onDone: () => void }) {
  const [confirm, setConfirm] = useState(NO_CONFIRMATION);
  const remove = useAction(removeMember);
  return (
    <Modal title={`Remove ${member.email} from the team?`} onClose={onClose} footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="remove-member" className="btn btn-danger-solid" disabled={remove.busy}>Remove member</button></>}>
      <form id="remove-member" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if ((await remove.run(member.id, administrator ? confirm : undefined)).ok) onDone();
      }}>
        <FormError error={remove.error} shown={["password", "totp"]} />
        <p>{member.name} can no longer sign in. The panel deletes the user, the sessions and the API tokens of the member.</p>
        {administrator && <ConfirmIdentityFields value={confirm} onChange={setConfirm} error={remove.error} />}
      </form>
    </Modal>
  );
}
