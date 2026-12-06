import { useState } from "react";
import { Link } from "react-router-dom";
import { useAction, useLoad, useStore } from "../api/hooks";
import { addServerGroup, listServerGroups, PLACEMENT, readPlacement, removeServerGroup, setPlacement, setServerGroup, type PlacementPolicy, type ServerGroup } from "../api/serverGroups";
import { Topbar } from "../components/Layout";
import { Card, ConfirmButton, Empty, Field, FormError, Modal, PageHeader, TableWrap } from "../components/ui";

const POLICIES = Object.keys(PLACEMENT) as PlacementPolicy[];

/** "1 server" or "3 servers" */
const count = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

/**
 * Server groups (docs/server-groups.md). A plan with a group puts its new websites only on the
 * servers of the group. The policy of the group selects the server. A plan with no group uses
 * each server that is not in a reserved group, with the default policy of the panel.
 */
export function ServerGroupsPage() {
  const state = useStore();
  const groups = useLoad(listServerGroups, []);
  const placement = useLoad(readPlacement, []);
  const [editing, setEditing] = useState<ServerGroup | "new" | null>(null);
  const setPlacementData = placement.set;
  const policy = useAction(async (value: PlacementPolicy) => setPlacementData(await setPlacement(value)));
  const reloadGroups = groups.reload;
  const remove = useAction(async (id: string) => { await removeServerGroup(id); reloadGroups(); });
  const rows = groups.data ?? [];
  const outside = state.servers.filter((s) => !s.serverGroupId && s.roles.includes("web"));
  const current = placement.data;
  return (
    <>
      <Topbar placeholder="Search servers, images, customers and jobs" />
      <main id="main" className="content content-wide">
        <PageHeader
          title="Server groups"
          description="A plan with a server group puts its new websites only on the servers of that group. Only the plans with a reserved group can use the servers of that group. The panel puts no new website on a server that does not accept new websites."
          actions={<button type="button" className="btn btn-primary" onClick={() => setEditing("new")}>New group</button>}
        />
        <FormError error={groups.error ?? placement.error ?? policy.error ?? remove.error} />
        <div className="stack">
          <Card title="Placement of new websites">
            <div className="card-body">
              <Field label="Policy for the plans with no group" hint={current ? `${PLACEMENT[current].description} A server that the panel can connect to, and a healthy server, always come first. Each group has its own policy.` : undefined}>
                {(p) => (
                  <select {...p} className="select" value={current ?? ""} disabled={!current || policy.busy} onChange={(e) => void policy.run(e.target.value as PlacementPolicy)}>
                    {!current && <option value="">Loading…</option>}
                    {POLICIES.map((k) => <option key={k} value={k}>{PLACEMENT[k].label}</option>)}
                  </select>
                )}
              </Field>
              <p className="muted small" style={{ marginTop: 12 }}>
                {outside.length === 0
                  ? "Each server with the web role is in a group."
                  : `${count(outside.length, "server with the web role is", "servers with the web role are")} in no group: ${outside.map((s) => s.name).join(", ")}. The plans with no group use them.`}
              </p>
            </div>
          </Card>
          <Card title="Groups">
            {groups.loading && !groups.data && <div className="card-body"><p className="muted">Loading the server groups…</p></div>}
            {groups.data && rows.length === 0 && (
              <div className="card-body">
                <Empty title="No server groups">
                  <p>Each plan uses each server. To keep the websites of some plans on some servers, select <strong>New group</strong>. Then select the group on the page of each server and in each plan.</p>
                </Empty>
              </div>
            )}
            {rows.length > 0 && (
              <TableWrap>
                <table>
                  <thead><tr><th scope="col">Group</th><th scope="col">Placement</th><th scope="col">Servers</th><th scope="col">Plans</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
                  <tbody>
                    {rows.map((g) => {
                      const servers = state.servers.filter((s) => s.serverGroupId === g.id);
                      const plans = state.plans.filter((p) => p.serverGroupId === g.id);
                      return (
                        <tr key={g.id}>
                          <td>
                            <strong>{g.name}</strong>
                            {g.reserved && <span className="badge badge-info" style={{ marginLeft: 8 }}>Reserved</span>}
                            {g.description && <span className="cell-sub">{g.description}</span>}
                          </td>
                          <td>{PLACEMENT[g.placement].label}</td>
                          <td>
                            {count(g.servers, "server", "servers")}
                            {servers.length > 0 && (
                              <span className="cell-sub">
                                {servers.map((s, i) => (
                                  <span key={s.id}>{i > 0 && ", "}<Link className="mono" to={`/servers/${s.id}`}>{s.name}</Link>{!s.acceptsWebsites && " (no new websites)"}</span>
                                ))}
                              </span>
                            )}
                          </td>
                          <td>{count(g.plans, "plan", "plans")}{plans.length > 0 && <span className="cell-sub">{plans.map((p) => p.name).join(", ")}</span>}</td>
                          <td className="cell-actions" style={{ width: 180 }}>
                            <div className="btn-group">
                              <button type="button" className="btn btn-sm" onClick={() => setEditing(g)}>Edit<span className="visually-hidden"> {g.name}</span></button>
                              <ConfirmButton
                                className="btn btn-sm"
                                disabled={g.servers > 0 || g.plans > 0 || remove.busy}
                                title={`Remove ${g.name}?`}
                                confirm="Remove group"
                                message={<p>The panel removes the server group <strong>{g.name}</strong>. It has no servers and no plans.</p>}
                                onConfirm={() => remove.run(g.id)}
                              >
                                Remove<span className="visually-hidden"> {g.name}</span>
                              </ConfirmButton>
                            </div>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </TableWrap>
            )}
            {rows.length > 0 && <div className="card-body"><p className="muted small">To remove a group, move its servers to a different group and select a different group for its plans first.</p></div>}
          </Card>
        </div>
      </main>
      {editing && <GroupDialog group={editing === "new" ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); reloadGroups(); }} />}
    </>
  );
}

function GroupDialog({ group, onClose, onSaved }: { group: ServerGroup | null; onClose: () => void; onSaved: () => void }) {
  const [name, setName] = useState(group?.name ?? "");
  const [description, setDescription] = useState(group?.description ?? "");
  const [placement, setPlacementValue] = useState<PlacementPolicy>(group?.placement ?? "fewest-websites");
  const [reserved, setReserved] = useState(group?.reserved ?? false);
  const save = useAction(async () => {
    const input = { name: name.trim(), description: description.trim() || null, placement, reserved };
    return group ? setServerGroup(group.id, input) : addServerGroup(input);
  });
  return (
    <Modal
      title={group ? `Edit ${group.name}` : "New server group"}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="server-group" className="btn btn-primary" disabled={save.busy}>Save group</button></>}
    >
      <form id="server-group" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await save.run();
        if (r.ok) onSaved();
      }}>
        <FormError error={save.error} shown={["name", "description", "placement"]} />
        <Field label="Name" error={save.error?.fields.name}>{(p) => <input {...p} className="input" value={name} maxLength={100} onChange={(e) => setName(e.target.value)} placeholder="Europe" />}</Field>
        <Field label="Description" hint="Optional. Only the administrators see it." error={save.error?.fields.description}>
          {(p) => <input {...p} className="input" value={description} maxLength={500} onChange={(e) => setDescription(e.target.value)} placeholder="The servers in Frankfurt" />}
        </Field>
        <fieldset className="radio-cards" style={{ marginTop: 14 }}>
          <legend>Placement of new websites</legend>
          {POLICIES.map((k) => (
            <label key={k} className="radio-card">
              <input type="radio" name="placement" value={k} checked={placement === k} onChange={() => setPlacementValue(k)} />
              <span>
                <strong>{PLACEMENT[k].label}</strong>
                <span>{PLACEMENT[k].description}</span>
              </span>
            </label>
          ))}
        </fieldset>
        {save.error?.fields.placement && <p className="field-error" role="alert">{save.error.fields.placement}</p>}
        <label className="check" style={{ marginTop: 14 }}>
          <input type="checkbox" checked={reserved} onChange={(e) => setReserved(e.target.checked)} />
          <span><strong>Reserved</strong><span className="cell-sub">Only the plans with this group can use its servers. The plans with no group do not use them.</span></span>
        </label>
      </form>
    </Modal>
  );
}
