import { useState, type ReactNode } from "react";
import { Link } from "react-router-dom";
import { canExport } from "../api/database-dumps";
import { extensionsError, hasExtensions } from "../api/database-extensions";
import { useAction, useStore } from "../api/hooks";
import { visibleWebsites } from "../api/selectors";
import { createDatabase, createDatabaseUser, databaseServersFor, deleteDatabase, deleteDatabaseUser, openInAdminer, partialDetails, setDatabaseUser, type GrantInput } from "../api/store";
import type { Database, DatabaseEngine, DatabasePrivileges, DatabaseServer, DatabaseUser, Website } from "../api/types";
import { NoRows } from "../components/NotLoaded";
import { Card, ConfirmButton, Field, FormError, Modal, RowMenu, TableWrap } from "../components/ui";
import { bytes, count } from "../lib/format";
import { engineHost, engineInfo, engineName, jobActive } from "../lib/labels";
import { DumpsDialog } from "./DatabaseDumps";
import { ExtensionChecks, ExtensionsDialog, ExtensionsInfo } from "./DatabaseExtensions";

/** The release of a built-in engine comes with the agent. A database server of a pack engine has its own version. */
const ENGINE_RELEASE: Record<string, string> = { mariadb: "MariaDB 12.3", postgresql: "PostgreSQL 18", valkey: "Valkey 9.1" };
const PRIVILEGES: Record<DatabasePrivileges, string> = { readonly: "Read only", readwrite: "Read and write" };

/**
 * Databases and database users (FR-501, FR-502). With websiteId, it shows one website only.
 * CF-01: a user can have access to more than one database, with a permission for each database.
 */
export function DatabasesPanel({ websiteId }: { websiteId?: string }) {
  const state = useStore();
  const sites = websiteId ? state.websites : visibleWebsites(state);
  const visibleIds = new Set(sites.map((w) => w.id));
  const dbs = state.databases.filter((d) => (websiteId ? d.websiteId === websiteId : visibleIds.has(d.websiteId)));
  const users = state.databaseUsers.filter((u) => (websiteId ? u.websiteId === websiteId : visibleIds.has(u.websiteId)));
  const [dialog, setDialog] = useState<null | "db" | "user" | DatabaseUser>(null);
  const [engine, setEngine] = useState<DatabaseEngine>("mariadb");
  const [name, setName] = useState("");
  const [site, setSite] = useState(websiteId ?? sites[0]?.id ?? "");
  const activeSite = websiteId ?? (sites.some((w) => w.id === site) ? site : sites[0]?.id ?? "");
  const [withUser, setWithUser] = useState(true);
  // The database server of a new database or a new user. "" lets the panel select it.
  const [dbServer, setDbServer] = useState("");
  const [grants, setGrants] = useState<GrantInput[]>([]);
  // The PostgreSQL extensions of a new database, and the database whose extensions change.
  const [extensions, setExtensions] = useState<string[]>([]);
  const [extensionsOf, setExtensionsOf] = useState<Database | null>(null);
  // The database whose dumps the user exports or imports.
  const [dumpsOf, setDumpsOf] = useState<Database | null>(null);
  const [password, setPassword] = useState<{ user: string; value: string; valkey?: boolean } | null>(null);
  // The action of a database user that waits for a confirmation.
  const [asking, setAsking] = useState<{ user: DatabaseUser; action: "password" | "remove" } | null>(null);
  // The database that opens in Adminer now, or the error of the last attempt.
  const [adminer, setAdminer] = useState<{ id: string; error?: string } | null>(null);
  const engines = state.databaseEngines;
  const ENGINE = (e: DatabaseEngine) => engineName(engines, e);
  const allEngines = engines.map((e) => e.engine);
  // A database user has an engine with users: SQL, or a pack engine. The user of a Valkey database comes with the database.
  const userEngines = engines.filter((e) => e.users).map((e) => e.engine);
  const createDb = useAction(createDatabase);
  const createUser = useAction(createDatabaseUser);
  const changeUser = useAction(setDatabaseUser);
  const removeUser = useAction(deleteDatabaseUser);
  const siteName = (id: string) => sites.find((w) => w.id === id)?.name ?? state.websites.find((w) => w.id === id)?.name ?? "Removed website";
  const serverName = (id?: string) => state.databaseServers.find((x) => x.id === id)?.name;
  const versionOf = (id?: string) => state.databaseServers.find((x) => x.id === id)?.engineVersion;
  // The database servers that the selected website can use: those of its customer on its server,
  // and those on a different server that are in a network with the website.
  const website = sites.find((w) => w.id === activeSite);
  const usable = databaseServersFor(state, website, engine);
  // A database server on the server of the website shows its port. A database server on a
  // different server shows that server, when the user can see the servers.
  const where = (x: DatabaseServer) => {
    if (x.serverId === website?.serverId) return `port ${x.port}`;
    const server = state.servers.find((s) => s.id === x.serverId)?.name;
    return server ? `on the server ${server}` : "on a different server";
  };
  const prefix = (id: string) => `${sites.find((w) => w.id === id)?.unixUser ?? ""}_`;
  // The reason when a website cannot have a database of an engine: an agent of an earlier
  // release cannot operate Valkey, and a server that did not load a database pack cannot
  // operate its engine. When the panel does not know the server, the API makes the check.
  const unavailable = (id: string) => (e: DatabaseEngine) => {
    const website = sites.find((w) => w.id === id);
    const server = state.servers.find((s) => s.id === website?.serverId);
    if (!server?.databaseEngines || server.databaseEngines.includes(e) || (e !== "valkey" && !engineInfo(engines, e).pack)) return undefined;
    return engineInfo(engines, e).pack
      ? `The server ${server.name} did not load the pack of ${ENGINE(e)}. Update the agent of the server, or send the packs to the servers again.`
      : `The agent on the server ${server.name} cannot operate ${ENGINE(e)}. Update the agent of the server.`;
  };
  const pending = state.jobs.filter((j) => jobActive(j) && j.title.startsWith("Create ") && j.title.includes("database") && (websiteId ? j.websiteId === websiteId : !j.websiteId || visibleIds.has(j.websiteId)));

  const close = () => {
    setDialog(null);
    setEngine("mariadb");
    setName("");
    setDbServer("");
    setGrants([]);
    setExtensions([]);
    setWithUser(true);
    createDb.clear();
    createUser.clear();
    changeUser.clear();
  };
  // Single sign-on: the window opens at the click, so that the browser does not block it. The
  // panel then sends the sign-in form of Adminer to it.
  const openAdminer = (d: Database) => {
    const win = window.open("", "_blank");
    if (!win) {
      setAdminer({ id: d.id, error: "Your browser blocked the new window. Let this panel open windows, and try again." });
      return;
    }
    // Adminer cannot change the page of the panel.
    win.opener = null;
    win.document.title = "Opening Adminer";
    const note = win.document.createElement("p");
    note.style.cssText = "font-family: system-ui, sans-serif; margin: 2rem";
    note.textContent = `Opening ${d.name} in Adminer. The first time, the panel starts Adminer, which can take a minute.`;
    win.document.body.appendChild(note);
    setAdminer({ id: d.id });
    openInAdminer(d.id, win).then(() => setAdminer(null)).catch((e: unknown) => {
      win.close();
      setAdminer({ id: d.id, error: e instanceof Error ? e.message : String(e) });
    });
  };
  const edit = (u: DatabaseUser) => {
    setGrants(u.grants.map((g) => ({ databaseId: g.databaseId, privileges: g.privileges })));
    setDialog(u);
  };

  return (
    <div className="stack">
      <Card
        title="Databases"
        actions={<button type="button" className="btn btn-primary" onClick={() => setDialog("db")}>New database</button>}
      >
        <TableWrap>
          <table>
            <thead>
              <tr><th scope="col">Name</th><th scope="col">Engine</th>{!websiteId && <th scope="col">Website</th>}<th scope="col">Users</th><th scope="col">Size</th><th scope="col">Host</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr>
            </thead>
            <tbody>
              {dbs.map((d) => {
                const access = state.databaseUsers.flatMap((u) => u.grants.filter((g) => g.databaseId === d.id).map((g) => ({ user: u.name, privileges: g.privileges })));
                return (
                  <tr key={d.id}>
                    <td><code>{d.name}</code></td>
                    <td>{ENGINE(d.engine)}{versionOf(d.databaseServerId) && ` ${versionOf(d.databaseServerId)}`}{hasExtensions(d) && <ExtensionsInfo database={d} />}</td>
                    {!websiteId && <td><Link to={`/websites/${d.websiteId}/databases`}>{siteName(d.websiteId)}</Link></td>}
                    <td>
                      {access.length
                        ? access.map((a) => <span key={a.user} className="grant"><code>{a.user}</code> <span className={`badge ${a.privileges === "readonly" ? "badge-neutral" : "badge-info"}`}>{PRIVILEGES[a.privileges]}</span></span>)
                        : <span className="muted">No users</span>}
                    </td>
                    <td>{d.engine === "valkey" ? (d.keys === undefined ? <span className="muted">No report</span> : `${count(d.keys)} ${d.keys === 1 ? "key" : "keys"}`) : bytes(d.sizeBytes)}</td>
                    <td>
                      <code>{d.host ?? engineHost(d.engine)}:{d.port ?? engineInfo(engines, d.engine).port}</code>
                      <span className="cell-sub">{serverName(d.databaseServerId) ?? "Database server"}</span>
                      {d.engine === "valkey" && <span className="cell-sub">{d.number === undefined ? "The number comes when the job is complete" : <>Database number <strong>{d.number}</strong></>}</span>}
                    </td>
                    <td className="cell-actions" style={{ width: 260 }}>
                      <div className="cell-buttons">
                      {engineInfo(engines, d.engine).adminer && (
                        <button type="button" className="btn btn-sm" disabled={adminer?.id === d.id && !adminer.error} onClick={() => openAdminer(d)}>
                          {adminer?.id === d.id && !adminer.error ? "Opening…" : "Open in Adminer"}
                        </button>
                      )}
                      {hasExtensions(d) && <button type="button" className="btn btn-sm" onClick={() => setExtensionsOf(d)}>Extensions</button>}
                      {canExport(d.engine) && <button type="button" className="btn btn-sm" onClick={() => setDumpsOf(d)}>Export or import</button>}
                      <ConfirmButton className="btn btn-sm btn-danger" title={`Remove database ${d.name}?`} confirm="Remove database" message={d.engine === "valkey" ? <p>The data and the user of the database are removed now. A backup has no Valkey data, so you cannot restore it.</p> : <p>The data is removed now. The users of this database lose access to it. You can restore it from a backup for the retention period.</p>} onConfirm={() => deleteDatabase(d.id)}>Remove</ConfirmButton>
                      </div>
                    </td>
                  </tr>
                );
              })}
              {pending.map((j) => (
                <tr key={j.id}><td colSpan={7} className="muted">{j.title}: {j.steps[Math.min(j.step, j.steps.length - 1)]}…</td></tr>
              ))}
              {dbs.length === 0 && pending.length === 0 && <tr><td colSpan={7} className="muted"><NoRows part="databases" id={websiteId}>No databases.</NoRows></td></tr>}
            </tbody>
          </table>
        </TableWrap>
        {!websiteId && partialDetails() && <p className="card-body muted small">There are many websites, so this list shows only the websites that you opened. Open a website to see its databases.</p>}
        {dbs.some((d) => engineInfo(engines, d.engine).adminer) && (
          <p className="card-body muted small" style={{ paddingTop: 12 }}>
            <strong>Open in Adminer</strong> opens the database in Adminer, a web tool for databases, in a new window. The panel signs you in with a temporary database user for that one database, so you type no password. The user stops after 60 minutes: then open the database again.
          </p>
        )}
        {dbs.some((d) => d.engine === "valkey") && (
          <p className="card-body muted small" style={{ paddingTop: 12 }}>
            To connect to a Valkey database, an app uses the host name and the port in the Host column, the user name, the password and the database number. Valkey is compatible with Redis: for PHP, turn on the extension <code>redis</code> on the Runtime tab. All the databases of a Valkey database server share its memory: when the memory is full, Valkey removes the keys that were not used for the longest time. A backup has no Valkey data.
          </p>
        )}
      </Card>
      <Card title="Database users" actions={<button type="button" className="btn" onClick={() => setDialog("user")}>New user</button>}>
        <div className="card-body" style={{ paddingBottom: 0 }}>
          <FormError error={changeUser.error ?? removeUser.error} />
        </div>
        <TableWrap>
          <table>
            <thead>
              <tr><th scope="col">User</th><th scope="col">Engine</th><th scope="col">Permissions</th><th scope="col">Can connect from</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr>
            </thead>
            <tbody>
              {users.map((u) => (
                <tr key={u.id}>
                  <td><code>{u.name}</code>{!websiteId && <span className="cell-sub">{siteName(u.websiteId)}</span>}</td>
                  <td>{ENGINE(u.engine)}{u.databaseServerId && <span className="cell-sub">{serverName(u.databaseServerId) ?? "Database server"}</span>}</td>
                  <td>
                    {u.grants.length
                      ? u.grants.map((g) => <span key={g.databaseId} className="grant"><code>{g.database}</code> <span className={`badge ${g.privileges === "readonly" ? "badge-neutral" : "badge-info"}`}>{PRIVILEGES[g.privileges]}</span></span>)
                      : <span className="muted">No databases</span>}
                  </td>
                  <td>
                    {u.engine === "valkey" ? "Website container only" : (
                      <>
                        <label className="visually-hidden" htmlFor={`access-${u.id}`}>Can connect from</label>
                        <select id={`access-${u.id}`} className="select" style={{ maxWidth: 210 }} value={u.access} onChange={(e) => void changeUser.run(u.id, { access: e.target.value as "website" | "anywhere" })}>
                          <option value="website">Website container only</option>
                          {(engineInfo(engines, u.engine).anywhere || u.access === "anywhere") && <option value="anywhere">{u.engine === "mariadb" ? "Anywhere, with TLS" : "Anywhere"}</option>}
                        </select>
                      </>
                    )}
                  </td>
                  <td className="cell-actions">
                    {/* Audit item U7: three buttons were wider than the table, and the last one was cut. */}
                    <RowMenu label={`Actions for ${u.name}`} actions={[
                      ...(u.engine !== "valkey" ? [{ label: "Change permissions…", onSelect: () => edit(u) }] : []),
                      { label: "Make a new password…", onSelect: () => setAsking({ user: u, action: "password" }) },
                      ...(u.engine !== "valkey" ? [{ label: "Remove user…", onSelect: () => setAsking({ user: u, action: "remove" }), danger: true }] : []),
                    ]} />
                  </td>
                </tr>
              ))}
              {users.length === 0 && <tr><td colSpan={5} className="muted"><NoRows part="databases" id={websiteId}>No users.</NoRows></td></tr>}
            </tbody>
          </table>
        </TableWrap>
        <p className="card-body muted small" style={{ paddingTop: 12 }}>Each customer has its own database servers. By default, only the websites of the customer can connect to them, and each connection needs a user name and a password. A user is in one database server, and can have access only to the databases of its website in that database server.{users.some((u) => u.engine === "valkey") && " The user of a Valkey database has access to that database only. To remove the user, remove the database."}</p>
      </Card>

      {asking?.action === "password" && (
        <Modal
          title={`Make a new password for ${asking.user.name}?`}
          onClose={() => setAsking(null)}
          footer={<><button type="button" className="btn" onClick={() => setAsking(null)}>Cancel</button><button type="button" className="btn btn-primary" disabled={changeUser.busy} onClick={async () => {
            const u = asking.user;
            setAsking(null);
            const r = await changeUser.run(u.id, { resetPassword: true });
            if (r.ok && r.value) setPassword({ user: u.name, value: r.value });
          }}>Make new password</button></>}
        >
          <p>Apps that use the old password cannot connect.{asking.user.engine === "valkey" && " Valkey closes the connections that are open with the old password."}</p>
        </Modal>
      )}
      {asking?.action === "remove" && (
        <Modal
          title={`Remove user ${asking.user.name}?`}
          onClose={() => setAsking(null)}
          footer={<><button type="button" className="btn" onClick={() => setAsking(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={removeUser.busy} onClick={() => { const u = asking.user; setAsking(null); void removeUser.run(u.id); }}>Remove user</button></>}
        >
          <p>Apps that use this user cannot connect.</p>
        </Modal>
      )}
      {dialog === "db" && (
        <Modal
          title="New database"
          onClose={close}
          footer={<><button type="button" className="btn" onClick={close}>Cancel</button><button type="submit" form="new-db" className="btn btn-primary" disabled={createDb.busy}>Create database</button></>}
        >
          <form id="new-db" noValidate onSubmit={async (e) => {
            e.preventDefault();
            const full = prefix(activeSite) + name.trim();
            const result = await createDb.run(activeSite, engine, name, engine === "valkey" || withUser, dbServer || undefined, hasExtensions({ engine }) ? extensions : []);
            if (result.ok) {
              close();
              if (result.value) setPassword({ user: full, value: result.value, valkey: engine === "valkey" });
            }
          }}>
            <FormError error={createDb.error} />
            <DbFields sites={sites} engines={allEngines} unavailable={unavailable(activeSite)} engine={engine} setEngine={(e) => { setEngine(e); setDbServer(""); }} name={name} setName={setName} site={activeSite} setSite={(s) => { setSite(s); setDbServer(""); if (unavailable(s)(engine)) setEngine("mariadb"); }} showSite={!websiteId} prefix={prefix(activeSite)} error={createDb.error?.fields.name} engineError={createDb.error?.fields.engine}>
              <div style={{ marginTop: 14 }}>
                <Field
                  label="Database server"
                  hint={usable.length === 0
                    ? <>The website can use no {ENGINE(engine)} database server of its customer. The panel makes one on the server of the website, with the plan of the customer.</>
                    : <>The websites of the customer can connect to it. {websiteId ? <>To make more database servers, go to the <Link to="/databases">Databases</Link> page.</> : "To make more database servers, select New database server on this page."}</>}
                  error={createDb.error?.fields.databaseServerId}
                >
                  {(p) => (
                    <select {...p} className="select" value={dbServer} onChange={(e) => setDbServer(e.target.value)}>
                      <option value="">{usable.length === 0 ? `New ${ENGINE(engine)} database server` : "Automatic: the first database server with space"}</option>
                      {usable.map((x) => <option key={x.id} value={x.id} disabled={x.databases >= x.maxDatabases}>{x.name} · {where(x)} · {x.databases} of {x.maxDatabases} databases</option>)}
                    </select>
                  )}
                </Field>
              </div>
            </DbFields>
            {engine === "valkey" ? (
              <p className="muted small" style={{ marginTop: 12 }}>Valkey keeps keys and values in memory, for a cache, sessions and queues. It is compatible with Redis. The database gets a number, and a user with the same name as the database. An app connects with the user name, the password and the number.</p>
            ) : (
              <label className="check" style={{ marginTop: 12 }}>
                <input type="checkbox" checked={withUser} onChange={(e) => setWithUser(e.target.checked)} />
                Also make a user with the same name, with read and write access
              </label>
            )}
            {hasExtensions({ engine }) && (
              <>
                <ExtensionChecks value={extensions} onChange={setExtensions} error={extensionsError(createDb.error?.fields)} />
                <p className="hint" style={{ marginTop: 8 }}>Optional. The server makes the extensions in the new database. You can change them later.</p>
              </>
            )}
          </form>
        </Modal>
      )}
      {dialog === "user" && (
        <Modal
          title="New database user"
          onClose={close}
          footer={<><button type="button" className="btn" onClick={close}>Cancel</button><button type="submit" form="new-user" className="btn btn-primary" disabled={createUser.busy}>Create user</button></>}
        >
          <form id="new-user" noValidate onSubmit={async (e) => {
            e.preventDefault();
            const full = prefix(activeSite) + name.trim();
            const result = await createUser.run(activeSite, engine, name, grants, usable.length > 1 ? dbServer || usable[0].id : undefined);
            if (result.ok) { close(); setPassword({ user: full, value: result.value }); }
          }}>
            <FormError error={createUser.error} />
            <DbFields sites={sites} engines={userEngines} unavailable={unavailable(activeSite)} engine={engine} setEngine={(e) => { setEngine(e); setDbServer(""); setGrants([]); }} name={name} setName={setName} site={activeSite} setSite={(s) => { setSite(s); setDbServer(""); setGrants([]); }} showSite={!websiteId} prefix={prefix(activeSite)} error={createUser.error?.fields.name} engineError={createUser.error?.fields.engine}>
              {usable.length > 1 && (
                <div style={{ marginTop: 14 }}>
                  <Field label="Database server" hint="A user is in one database server. It can have access only to the databases in it." error={createUser.error?.fields.databaseServerId}>
                    {(p) => (
                      <select {...p} className="select" value={dbServer || usable[0].id} onChange={(e) => { setDbServer(e.target.value); setGrants([]); }}>
                        {usable.map((x) => <option key={x.id} value={x.id}>{x.name} · {where(x)}</option>)}
                      </select>
                    )}
                  </Field>
                </div>
              )}
            </DbFields>
            <GrantEditor websiteId={activeSite} engine={engine} databaseServerId={usable.length > 1 ? dbServer || usable[0].id : undefined} grants={grants} setGrants={setGrants} />
          </form>
        </Modal>
      )}
      {dialog && typeof dialog === "object" && (
        <Modal
          title={`Permissions of ${dialog.name}`}
          onClose={close}
          footer={<><button type="button" className="btn" onClick={close}>Cancel</button><button type="submit" form="edit-user" className="btn btn-primary" disabled={changeUser.busy}>Save permissions</button></>}
        >
          <form id="edit-user" noValidate onSubmit={async (e) => {
            e.preventDefault();
            if ((await changeUser.run(dialog.id, { grants })).ok) close();
          }}>
            <FormError error={changeUser.error} />
            <GrantEditor websiteId={dialog.websiteId} engine={dialog.engine} databaseServerId={dialog.databaseServerId} grants={grants} setGrants={setGrants} />
          </form>
        </Modal>
      )}
      {extensionsOf && <ExtensionsDialog database={extensionsOf} onClose={() => setExtensionsOf(null)} />}
      {dumpsOf && <DumpsDialog database={dumpsOf} onClose={() => setDumpsOf(null)} />}
      {adminer?.error && (
        <Modal title="Adminer did not open" onClose={() => setAdminer(null)} footer={<button type="button" className="btn btn-primary" onClick={() => setAdminer(null)}>Close</button>}>
          <p>{adminer.error}</p>
        </Modal>
      )}
      {password && (
        <Modal title="Copy the password" onClose={() => setPassword(null)} footer={<button type="button" className="btn btn-primary" onClick={() => setPassword(null)}>I copied the password</button>}>
          <p>The password of <code>{password.user}</code>. The panel shows it one time only.</p>
          <div className="copy-field">
            <code>{password.value}</code>
            <button type="button" className="btn" onClick={() => void navigator.clipboard?.writeText(password.value)}>Copy</button>
          </div>
          {password.valkey && <p className="muted small" style={{ marginTop: 12 }}>The user name is the name of the database. When the job is complete, the list of databases shows the database number.</p>}
        </Modal>
      )}
    </div>
  );
}

/**
 * One row for each database of the website with the same engine: no access, read only, or read
 * and write. With a database server, it shows only the databases in that database server.
 */
function GrantEditor({ websiteId, engine, databaseServerId, grants, setGrants }: { websiteId: string; engine: DatabaseEngine; databaseServerId?: string; grants: GrantInput[]; setGrants: (g: GrantInput[]) => void }) {
  const state = useStore();
  const pack = engineInfo(state.databaseEngines, engine).pack;
  const dbs = state.databases.filter((d) => d.websiteId === websiteId && d.engine === engine && (!databaseServerId || d.databaseServerId === databaseServerId));
  const set = (databaseId: string, value: DatabasePrivileges | "") => {
    const rest = grants.filter((g) => g.databaseId !== databaseId);
    setGrants(value ? [...rest, { databaseId, privileges: value }] : rest);
  };
  return (
    <fieldset className="grant-list" style={{ marginTop: 14 }}>
      <legend>Permissions</legend>
      {dbs.length === 0 && <p className="muted small">This website has no {engineName(state.databaseEngines, engine)} databases{databaseServerId ? " in this database server" : ""}.</p>}
      {dbs.map((d) => (
        <div key={d.id} className="grant-row">
          <label htmlFor={`grant-${d.id}`}><code>{d.name}</code></label>
          <select id={`grant-${d.id}`} className="select" value={grants.find((g) => g.databaseId === d.id)?.privileges ?? ""} onChange={(e) => set(d.id, e.target.value as DatabasePrivileges | "")}>
            <option value="">No access</option>
            <option value="readonly">{PRIVILEGES.readonly}</option>
            <option value="readwrite">{PRIVILEGES.readwrite}</option>
          </select>
        </div>
      ))}
      <p className="hint" style={{ marginTop: 8 }}>{pack ? <>Read only: the user can read the data. Read and write: the user can read and change the data. The pack of {engineName(state.databaseEngines, engine)} gives the permissions of each level.</> : "Read only: SELECT and SHOW VIEW. Read and write: all permissions on the database."}</p>
    </fieldset>
  );
}

/** The fields of a new database or a new user. The children come after the engine, before the name. */
function DbFields(props: { sites: Website[]; engines: DatabaseEngine[]; unavailable: (e: DatabaseEngine) => string | undefined; engine: DatabaseEngine; setEngine: (e: DatabaseEngine) => void; name: string; setName: (n: string) => void; site: string; setSite: (s: string) => void; showSite: boolean; prefix: string; error?: string; engineError?: string; children?: ReactNode }) {
  const state = useStore();
  return (
    <>
      {props.showSite && (
        <Field label="Website">
          {(p) => (
            <select {...p} className="select" value={props.site} onChange={(e) => props.setSite(e.target.value)}>
              {props.sites.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
            </select>
          )}
        </Field>
      )}
      <fieldset className="radio-cards" style={{ marginTop: 14, gridTemplateColumns: "repeat(auto-fit, minmax(140px, 1fr))" }}>
        <legend>Engine</legend>
        {props.engines.map((e) => {
          const disabled = !!props.unavailable(e);
          return (
            <label className={`radio-card${disabled ? " radio-card-disabled" : ""}`} key={e}>
              <input type="radio" name="engine" checked={props.engine === e} disabled={disabled} onChange={() => props.setEngine(e)} />
              <span><strong>{engineName(state.databaseEngines, e)}</strong><span>{ENGINE_RELEASE[e] ?? "From a pack"}</span></span>
            </label>
          );
        })}
      </fieldset>
      {props.engines.map((e) => props.unavailable(e)).filter(Boolean).map((text) => <p key={text} className="muted small" style={{ marginTop: 6 }}>{text}</p>)}
      {props.engineError && <p className="text-danger small" role="alert" style={{ marginTop: 6 }}>{props.engineError}</p>}
      {props.children}
      <div style={{ marginTop: 14 }}>
        <Field label="Name" hint={<>Each name starts with <code>{props.prefix}</code>, the Unix user of the website. Use lower-case letters, digits and underscores.</>} error={props.error}>
          {(p) => (
            <div className="input-prefix">
              <span aria-hidden="true">{props.prefix}</span>
              <input {...p} className="input" value={props.name} onChange={(e) => props.setName(e.target.value)} autoCapitalize="none" spellCheck={false} />
            </div>
          )}
        </Field>
      </div>
    </>
  );
}
