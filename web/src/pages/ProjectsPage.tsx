import { useState } from "react";
import { Link } from "react-router-dom";
import { useAction, useLoad, useStore } from "../api/hooks";
import { contextCustomers, inContext } from "../api/selectors";
import {
  addEnvironment, createProject, DEFAULT_ENVIRONMENTS, listProjects, PROJECT_LIMITS, removeEnvironment, removeProject, renameEnvironment,
  setDatabaseServerProject, setEnvironmentVariables, setProjectVariables, setWebsiteProject, updateProject,
  type Project, type ProjectEnvironment, type VariableChanges,
} from "../api/projects";
import { setEnvironmentSecretRefs, setProjectSecretRefs, type SecretRef, type SecretRefChanges, type SecretRefInput } from "../api/secrets";
import { Topbar } from "../components/Layout";
import { Card, Empty, Field, FormError, Modal, PageHeader, RowMenu, Status } from "../components/ui";
import { canChangeSecretRefs, EMPTY_REF, mergeRefs, refChange, refComplete, refErrors, SecretRefFields, SecretRefName, SourceChoice, type ValueSource } from "../features/SecretReferences";
import { longDate } from "../lib/format";
import { DATABASE_SERVER_STATUS, engineName, jobActive, WEBSITE_KIND, WEBSITE_STATUS } from "../lib/labels";
import { SecretManagersCard } from "./SecretManagers";
import { StackFileDialog, StackForm } from "./StackForm";

type Dialog =
  | { kind: "create" }
  | { kind: "edit"; project: Project }
  | { kind: "remove"; project: Project }
  | { kind: "environment"; project: Project; environment?: ProjectEnvironment }
  | { kind: "remove-environment"; project: Project; environment: ProjectEnvironment }
  | { kind: "stack"; project?: Project; initial?: string; environment?: string }
  | { kind: "stack-file"; project: Project };

/** The names of the environments in the text of the form: one on each line, or with commas. */
const environmentNames = (text: string) => text.split(/[\s,]+/).map((n) => n.trim()).filter(Boolean);

/** The first error of the fields that start with the prefix, for example "variables.APP_ENV". */
const fieldError = (fields: Record<string, string> | undefined, prefix: string) =>
  Object.entries(fields ?? {}).find(([k]) => k === prefix || k.startsWith(`${prefix}.`))?.[1];

/**
 * The projects of the customers. A project groups the websites and the database servers of a
 * customer in environments. The project and each environment have shared environment
 * variables, and the panel never shows their values.
 */
export function ProjectsPage() {
  const state = useStore();
  const write = state.session.user.scopes.includes("websites:write");
  // A member with a list of websites cannot use stacks (docs/stacks.md).
  const stacks = write && !state.session.user.limitedWebsites;
  const list = useLoad(listProjects, [state.session.contextId]);
  const projects = (list.data ?? []).filter((p) => inContext(state, p.customerId));
  const customers = contextCustomers(state);
  const customer = (id: string) => state.customers.find((c) => c.id === id);
  const showCustomer = customers.length > 1 || projects.some((p) => p.customerId !== customers[0]?.id);
  const [dialog, setDialog] = useState<Dialog | null>(null);
  const remove = useAction(removeProject);
  const removeEnv = useAction(removeEnvironment);
  // The page shows the error of its last removal, until a later change succeeds.
  const clearErrors = () => {
    remove.clear();
    removeEnv.clear();
  };
  const reload = list.reload;
  const changed = () => {
    clearErrors();
    reload();
  };
  const close = (made: boolean) => {
    setDialog(null);
    if (made) changed();
  };

  return (
    <>
      <Topbar />
      <main id="main" className="content content-wide">
        <PageHeader
          title="Projects"
          description="A project groups the websites and the database servers of a customer in environments, for example production, staging and preview. The project and each environment have shared environment variables. A website gets the variables of its project, then the variables of its environment, then its own variables. A later value replaces an earlier value with the same name."
          actions={write && customers.length > 0 && (
            <>
              {stacks && <button type="button" className="btn" onClick={() => setDialog({ kind: "stack" })}>New stack</button>}
              <button type="button" className="btn btn-primary" onClick={() => setDialog({ kind: "create" })}>New project</button>
            </>
          )}
        />
        <FormError error={list.error ?? remove.error ?? removeEnv.error} />
        {list.loading && !list.data ? (
          <p className="muted" role="status">Loading…</p>
        ) : list.error && !list.data ? (
          <p className="muted">The panel could not load the projects.</p>
        ) : projects.length === 0 ? (
          <Empty title="No projects">
            <p>Make a project to give shared environment variables to a group of websites, for example to the websites of a shop in production and in staging.</p>
          </Empty>
        ) : (
          <div className="stack">
            {projects.map((p) => (
              <ProjectSection key={p.id} project={p} customerName={showCustomer ? customer(p.customerId)?.name ?? "Removed customer" : undefined} write={write} stacks={stacks} open={setDialog} onChanged={changed} />
            ))}
          </div>
        )}
        {/* An administrator has no account page, so the card of the secret manager accounts is here. */}
        {state.session.user.role === "administrator" && <div className="mt"><SecretManagersCard /></div>}
      </main>
      {dialog?.kind === "create" && <CreateDialog onClose={close} />}
      {dialog?.kind === "edit" && <EditDialog project={dialog.project} onClose={close} />}
      {dialog?.kind === "environment" && <EnvironmentDialog project={dialog.project} environment={dialog.environment} onClose={close} />}
      {dialog?.kind === "stack" && <StackForm project={dialog.project} initial={dialog.initial} environment={dialog.environment} onClose={close} />}
      {dialog?.kind === "stack-file" && (
        <StackFileDialog project={dialog.project} write={stacks} onClose={() => setDialog(null)} onApply={(initial, environment) => setDialog({ kind: "stack", project: dialog.project, initial, environment })} />
      )}
      {dialog?.kind === "remove" && (
        <Modal
          title={`Remove project ${dialog.project.name}?`}
          onClose={() => setDialog(null)}
          footer={<><button type="button" className="btn" onClick={() => setDialog(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" onClick={() => { const id = dialog.project.id; setDialog(null); clearErrors(); void remove.run(id).then(() => reload()); }}>Remove project</button></>}
        >
          <p>The panel removes the project and its environments. The websites and the database servers of the project stay. They are then in no project.</p>
          <p style={{ marginTop: 10 }}>The websites lose the shared variables of the project and of its environments. Each website whose variables change starts a new container, with no stop.</p>
        </Modal>
      )}
      {dialog?.kind === "remove-environment" && (
        <Modal
          title={`Remove environment ${dialog.environment.name}?`}
          onClose={() => setDialog(null)}
          footer={<><button type="button" className="btn" onClick={() => setDialog(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" onClick={() => { const id = dialog.environment.id; setDialog(null); clearErrors(); void removeEnv.run(id).then(() => reload()); }}>Remove environment</button></>}
        >
          <p>The websites and the database servers of the environment {dialog.environment.name} stay. They are then in no project.</p>
          <p style={{ marginTop: 10 }}>The websites lose the shared variables of the project {dialog.project.name} and of the environment. Each website whose variables change starts a new container, with no stop.</p>
        </Modal>
      )}
    </>
  );
}

function ProjectSection({ project, customerName, write, stacks, open, onChanged }: { project: Project; customerName?: string; write: boolean; stacks: boolean; open: (d: Dialog) => void; onChanged: () => void }) {
  const state = useStore();
  const full = project.environments.length >= PROJECT_LIMITS.environments;
  const variables = useVariables((v) => setProjectVariables(project.id, v), (r) => setProjectSecretRefs(project.id, r));
  // The name for the buttons, the lists and the forms. Two customers can have a project with the
  // same name, so the name includes the customer when the page shows the customer.
  const name = customerName ? `${project.name} of ${customerName}` : project.name;
  // The members of the stack that the panel could not make. The state of the panel has the
  // latest status.
  const failed = project.stack ? project.environments.flatMap((e) => [
    ...e.websites.filter((w) => w.stackMember && (state.websites.find((x) => x.id === w.id)?.status ?? w.status) === "failed"),
    ...e.databaseServers.filter((d) => d.stackMember && (state.databaseServers.find((x) => x.id === d.id)?.status ?? d.status) === "failed"),
  ]).length : 0;
  return (
    <Card
      title={project.name}
      actions={write && (
        <RowMenu label={`Actions for the project ${name}`} actions={[
          { label: "Change name and description", onSelect: () => open({ kind: "edit", project }) },
          { label: "Add environment", disabled: full, onSelect: () => open({ kind: "environment", project }) },
          ...(project.stack && stacks ? [
            { label: "Show stack file", onSelect: () => open({ kind: "stack-file", project }) },
            { label: "Apply stack", onSelect: () => open({ kind: "stack", project }) },
          ] : []),
          { label: "Remove project", danger: true, onSelect: () => open({ kind: "remove", project }) },
        ]} />
      )}
    >
      <div className="card-body">
        {customerName && <p className="muted small">{customerName}</p>}
        {project.description && <p style={{ marginTop: customerName ? 4 : 0 }}>{project.description}</p>}
        {project.stack && (
          <p className="muted small" style={{ marginTop: 4 }}>
            Made from a stack. Applied on {longDate(project.stack.appliedAt)}.
            {!stacks && <> <button type="button" className="btn btn-sm btn-ghost" onClick={() => open({ kind: "stack-file", project })}>Show stack file</button></>}
          </p>
        )}
        {failed > 0 && (
          <div className="alert alert-warning" role="status" style={{ marginTop: 10 }}>
            <p>The panel could not make {failed === 1 ? "1 member" : `${failed} members`} of the stack. Apply the stack again to make {failed === 1 ? "it" : "them"} again.</p>
          </div>
        )}
        <h3 className="section-title">Variables of the project</h3>
        <p className="hint">Each website of the project gets these variables. The panel keeps the values encrypted and does not show them again.</p>
        <SharedVariables names={project.environment} refs={project.secretReferences} customerId={project.customerId} of={`the project ${name}`} write={write} actions={variables} clearErrors={variables.clear} onSaved={onChanged} />
        <div className="grid-2" style={{ marginTop: 20 }}>
          {project.environments.map((e) => (
            <EnvironmentSection key={e.id} project={project} projectName={name} environment={e} write={write} open={open} onChanged={onChanged} />
          ))}
        </div>
      </div>
    </Card>
  );
}

function EnvironmentSection({ project, projectName, environment, write, open, onChanged }: { project: Project; projectName: string; environment: ProjectEnvironment; write: boolean; open: (d: Dialog) => void; onChanged: () => void }) {
  const state = useStore();
  const databases = state.session.user.scopes.includes("databases:write");
  const [websiteId, setWebsiteId] = useState("");
  const [serverId, setServerId] = useState("");
  const addWebsite = useAction(setWebsiteProject);
  const removeWebsite = useAction(setWebsiteProject);
  const addServer = useAction(setDatabaseServerProject);
  const removeServer = useAction(setDatabaseServerProject);
  const variables = useVariables((v) => setEnvironmentVariables(environment.id, v), (r) => setEnvironmentSecretRefs(environment.id, r));
  // The card shows the error of its last action only. The variables of the card have their own
  // error banner, and an action of the card also clears it.
  const clearErrors = () => {
    addWebsite.clear();
    removeWebsite.clear();
    addServer.clear();
    removeServer.clear();
    variables.clear();
  };
  const error = removeWebsite.error ?? removeServer.error ?? addWebsite.error ?? addServer.error;
  // The forms show the error of the environment next to their select.
  const shown = error && (error === addWebsite.error || error === addServer.error) ? ["environmentId"] : undefined;
  const label = `${projectName} (${environment.name})`;
  // The websites and the database servers of the same customer that are not in this environment.
  // A preview follows the project of its website, so it is not in the list.
  const websites = state.websites.filter((w) => w.customerId === project.customerId && !w.previewOf && !environment.websites.some((x) => x.id === w.id));
  const servers = state.databaseServers.filter((d) => d.customerId === project.customerId && d.status !== "removing" && !environment.databaseServers.some((x) => x.id === d.id));
  const changed = (r: { ok: boolean }) => { if (r.ok) onChanged(); };

  return (
    <Card
      headingLevel={3}
      title={environment.name}
      actions={write && (
        <RowMenu label={`Actions for the environment ${environment.name} of ${projectName}`} actions={[
          { label: "Rename environment", onSelect: () => open({ kind: "environment", project, environment }) },
          // A project keeps at least one environment.
          ...(project.environments.length > 1 ? [{ label: "Remove environment", danger: true, onSelect: () => open({ kind: "remove-environment", project, environment }) }] : []),
        ]} />
      )}
    >
      <div className="card-body">
        <FormError error={error} shown={shown} />
        <h4 className="section-title" style={{ marginTop: 0 }}>Variables of the environment</h4>
        <p className="hint">Each website of this environment gets these variables after the variables of the project.</p>
        <SharedVariables names={environment.environment} refs={environment.secretReferences} customerId={project.customerId} of={`the environment ${label}`} write={write} actions={variables} clearErrors={clearErrors} onSaved={onChanged} />

        <h4 className="section-title">Websites</h4>
        {environment.websites.length > 0 ? (
          <ul className="list" aria-label={`Websites of ${label}`}>
            {environment.websites.map((w) => {
              const status = WEBSITE_STATUS[state.websites.find((x) => x.id === w.id)?.status ?? w.status];
              const job = state.jobs.find((j) => j.websiteId === w.id && jobActive(j));
              return (
                <li key={w.id}>
                  <span>
                    <Link to={`/websites/${w.id}`}>{w.name}</Link>
                    {w.stackMember && <> <StackBadge name={w.stackMember} /></>}
                    <span className="cell-sub">{WEBSITE_KIND[w.kind]} · <Status tone={status.tone}>{status.label}</Status></span>
                    {job && <span className="cell-sub">{job.title}…</span>}
                  </span>
                  {write && <button type="button" className="btn btn-sm" disabled={removeWebsite.busy} aria-label={`Remove ${w.name} from the project`} onClick={() => { clearErrors(); void removeWebsite.run(w.id, null).then(changed); }}>Remove</button>}
                </li>
              );
            })}
          </ul>
        ) : (
          <p className="muted">No websites.</p>
        )}
        {write && websites.length > 0 && (
          <form className="inline-form" style={{ marginTop: 10 }} noValidate aria-label={`Add a website to ${label}`} onSubmit={async (e) => {
            e.preventDefault();
            if (!websiteId) return;
            clearErrors();
            const r = await addWebsite.run(websiteId, environment.id);
            if (r.ok) setWebsiteId("");
            changed(r);
          }}>
            <Field label="Website" error={addWebsite.error?.fields.environmentId}>
              {(p) => (
                <select {...p} className="select" value={websiteId} onChange={(e) => setWebsiteId(e.target.value)}>
                  <option value="">Select a website</option>
                  {websites.map((w) => <option key={w.id} value={w.id}>{w.name}{w.project ? ` (now in ${w.project.name}, ${w.project.environmentName})` : ""}</option>)}
                </select>
              )}
            </Field>
            <div className="field"><span className="label" aria-hidden="true">&nbsp;</span><button type="submit" className="btn" disabled={addWebsite.busy || !websiteId}>Add website</button></div>
          </form>
        )}

        <h4 className="section-title">Database servers</h4>
        {environment.databaseServers.length > 0 ? (
          <ul className="list" aria-label={`Database servers of ${label}`}>
            {environment.databaseServers.map((d) => {
              const status = DATABASE_SERVER_STATUS[state.databaseServers.find((x) => x.id === d.id)?.status ?? d.status];
              return (
                <li key={d.id}>
                  <span>
                    <strong>{d.name}</strong>
                    {d.stackMember && <> <StackBadge name={d.stackMember} /></>}
                    <span className="cell-sub">{engineName(state.databaseEngines, d.engine)} · <Status tone={status.tone}>{status.label}</Status></span>
                  </span>
                  {write && databases && <button type="button" className="btn btn-sm" disabled={removeServer.busy} aria-label={`Remove ${d.name} from the project`} onClick={() => { clearErrors(); void removeServer.run(d.id, null).then(changed); }}>Remove</button>}
                </li>
              );
            })}
          </ul>
        ) : (
          <p className="muted">No database servers.</p>
        )}
        {write && databases && servers.length > 0 && (
          <form className="inline-form" style={{ marginTop: 10 }} noValidate aria-label={`Add a database server to ${label}`} onSubmit={async (e) => {
            e.preventDefault();
            if (!serverId) return;
            clearErrors();
            const r = await addServer.run(serverId, environment.id);
            if (r.ok) setServerId("");
            changed(r);
          }}>
            <Field label="Database server" error={addServer.error?.fields.environmentId}>
              {(p) => (
                <select {...p} className="select" value={serverId} onChange={(e) => setServerId(e.target.value)}>
                  <option value="">Select a database server</option>
                  {servers.map((d) => <option key={d.id} value={d.id}>{d.name} · {engineName(state.databaseEngines, d.engine)}{d.project ? ` (now in ${d.project.name}, ${d.project.environmentName})` : ""}</option>)}
                </select>
              )}
            </Field>
            <div className="field"><span className="label" aria-hidden="true">&nbsp;</span><button type="submit" className="btn" disabled={addServer.busy || !serverId}>Add database server</button></div>
          </form>
        )}
      </div>
    </Card>
  );
}

/** The name of a member in the stack file of the project. */
function StackBadge({ name }: { name: string }) {
  return <span className="badge badge-neutral" title="Made by the stack of this project">Stack: {name}</span>;
}

/**
 * The actions of the shared variables of a project or of an environment, and of their
 * references to secret managers. The card of the variables keeps them, so that an action of
 * the card can clear their errors.
 */
function useVariables(save: (v: VariableChanges) => Promise<unknown>, saveRefs: (r: SecretRefChanges) => Promise<unknown>) {
  const set = useAction(save);
  const remove = useAction(save);
  const setRef = useAction(saveRefs);
  const removeRef = useAction(saveRefs);
  return { set, remove, setRef, removeRef, clear: () => { set.clear(); remove.clear(); setRef.clear(); removeRef.clear(); } };
}

/**
 * The shared variables of a project or of an environment: the names only, and where the value
 * of each reference is. A change starts a new container for each website whose variables
 * change, with no stop. Before each action, the list and the form call clearErrors, which
 * clears the errors of the variables and of the card. Thus the card shows the error of its last
 * action only.
 */
function SharedVariables({ names, refs, customerId, of, write, actions, clearErrors, onSaved }: { names: string[]; refs: SecretRef[]; customerId: string; of: string; write: boolean; actions: ReturnType<typeof useVariables>; clearErrors: () => void; onSaved: () => void }) {
  const state = useStore();
  const [name, setName] = useState("");
  const [value, setValue] = useState("");
  const [source, setSource] = useState<ValueSource>("value");
  const [ref, setRef] = useState<SecretRefInput>(EMPTY_REF);
  const { set, remove, setRef: saveRef, removeRef } = actions;
  const items = mergeRefs(names, refs);
  const exists = items.some((i) => i.name === name.trim());
  const secret = write && canChangeSecretRefs(state) && source === "secret";
  const errors = refErrors(saveRef.error);
  return (
    <>
      <FormError error={remove.error ?? removeRef.error ?? set.error} shown={set.error ? Object.keys(set.error.fields).filter((k) => k === "variables" || k.startsWith("variables.")) : undefined} />
      <FormError error={saveRef.error} shown={errors.shown} />
      {items.length > 0 ? (
        <ul className="list" aria-label={`Variables of ${of}`}>
          {items.map(({ name: n, secretRef }) => (
            <li key={n}>
              {secretRef ? <SecretRefName secretRef={secretRef} /> : <span><code>{n}</code> <span className="muted">= ••••••</span></span>}
              {write && (secretRef
                ? <button type="button" className="btn btn-sm" disabled={removeRef.busy} aria-label={`Remove ${n} from ${of}`} onClick={async () => { clearErrors(); if ((await removeRef.run({ [n]: null })).ok) onSaved(); }}>Remove</button>
                : <button type="button" className="btn btn-sm" disabled={remove.busy} aria-label={`Remove ${n} from ${of}`} onClick={async () => { clearErrors(); if ((await remove.run({ [n]: null })).ok) onSaved(); }}>Remove</button>)}
            </li>
          ))}
        </ul>
      ) : (
        <p className="muted">No variables.</p>
      )}
      {write && (
        <form style={{ marginTop: 10 }} noValidate aria-label={`Set a variable of ${of}`} onSubmit={async (e) => {
          e.preventDefault();
          const n = name.trim();
          if (secret) {
            if (!n || !refComplete(ref)) return;
            clearErrors();
            if ((await saveRef.run(refChange(n, ref))).ok) {
              setName("");
              setRef({ ...ref, path: "", key: "" });
              onSaved();
            }
            return;
          }
          // The API reads an empty value as "remove the variable".
          if (!n || value === "") return;
          clearErrors();
          if ((await set.run({ [n]: value })).ok) {
            setName("");
            setValue("");
            onSaved();
          }
        }}>
          {canChangeSecretRefs(state) && <SourceChoice source={source} onChange={(s) => { setSource(s); clearErrors(); }} />}
          <div className="inline-form">
            <Field label="Name" error={secret ? errors.name : fieldError(set.error?.fields, "variables")}>
              {(p) => <input {...p} className="input mono" value={name} onChange={(e) => setName(e.target.value)} placeholder="APP_ENV" spellCheck={false} autoCapitalize="none" autoComplete="off" />}
            </Field>
            {!secret && (
              <>
                <Field label="Value">
                  {(p) => <input {...p} className="input mono" value={value} onChange={(e) => setValue(e.target.value)} spellCheck={false} autoCapitalize="none" autoComplete="off" />}
                </Field>
                <div className="field"><span className="label" aria-hidden="true">&nbsp;</span><button type="submit" className="btn" disabled={set.busy || !name.trim() || value === ""}>{exists ? "Replace value" : "Add variable"}</button></div>
              </>
            )}
          </div>
          {secret && (
            <>
              <SecretRefFields customerId={customerId} value={ref} onChange={setRef} error={saveRef.error} />
              <button type="submit" className="btn" style={{ marginTop: 12 }} disabled={saveRef.busy || !name.trim() || !refComplete(ref)}>{exists ? "Replace with the reference" : "Add reference"}</button>
            </>
          )}
        </form>
      )}
    </>
  );
}

function CreateDialog({ onClose }: { onClose: (made: boolean) => void }) {
  const state = useStore();
  const customers = contextCustomers(state);
  const [customerId, setCustomerId] = useState(() => customers.find((c) => c.id === state.session.contextId)?.id ?? customers[0]?.id ?? "");
  const [name, setName] = useState("");
  const [description, setDescription] = useState("");
  const [environments, setEnvironments] = useState(DEFAULT_ENVIRONMENTS.join("\n"));
  const create = useAction(createProject);
  const fields = create.error?.fields ?? {};

  return (
    <Modal
      title="New project"
      onClose={() => onClose(false)}
      footer={<><button type="button" className="btn" onClick={() => onClose(false)}>Cancel</button><button type="submit" form="new-project" className="btn btn-primary" disabled={create.busy}>Create project</button></>}
    >
      <form id="new-project" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const names = environmentNames(environments);
        const r = await create.run({ name: name.trim(), description: description.trim(), customerId: customerId || undefined, environments: names.length > 0 ? names : DEFAULT_ENVIRONMENTS });
        if (r.ok) onClose(true);
      }}>
        <FormError error={create.error} shown={["name", "description", "customerId", ...Object.keys(fields).filter((k) => k === "environments" || k.startsWith("environments."))]} />
        {customers.length > 1 && (
          <Field label="Customer" error={fields.customerId}>
            {(p) => (
              <select {...p} className="select" value={customerId} onChange={(e) => setCustomerId(e.target.value)}>
                {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            )}
          </Field>
        )}
        <Field label="Name" error={fields.name}>
          {(p) => <input {...p} className="input" value={name} onChange={(e) => setName(e.target.value)} maxLength={PROJECT_LIMITS.nameLength} placeholder="Shop" />}
        </Field>
        <Field label="Description" hint="Optional." error={fields.description}>
          {(p) => <input {...p} className="input" value={description} onChange={(e) => setDescription(e.target.value)} maxLength={PROJECT_LIMITS.descriptionLength} />}
        </Field>
        <Field label="Environments" hint="Put each name on its own line, or separate the names with commas. Use lower-case letters, digits and hyphens, for example production, staging and preview." error={fieldError(fields, "environments")}>
          {(p) => <textarea {...p} className="textarea" rows={3} value={environments} onChange={(e) => setEnvironments(e.target.value)} spellCheck={false} autoCapitalize="none" />}
        </Field>
        <p className="muted small" style={{ marginTop: 10 }}>A staging copy of a website goes to the environment staging, and a preview of a pull request goes to the environment preview, when the project has them.</p>
      </form>
    </Modal>
  );
}

function EditDialog({ project, onClose }: { project: Project; onClose: (changed: boolean) => void }) {
  const [name, setName] = useState(project.name);
  const [description, setDescription] = useState(project.description);
  const save = useAction(updateProject);
  return (
    <Modal
      title={`Change project ${project.name}`}
      onClose={() => onClose(false)}
      footer={<><button type="button" className="btn" onClick={() => onClose(false)}>Cancel</button><button type="submit" form="edit-project" className="btn btn-primary" disabled={save.busy}>Save project</button></>}
    >
      <form id="edit-project" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await save.run(project.id, { name: name.trim(), description: description.trim() });
        if (r.ok) onClose(true);
      }}>
        <FormError error={save.error} shown={["name", "description"]} />
        <Field label="Name" error={save.error?.fields.name}>
          {(p) => <input {...p} className="input" value={name} onChange={(e) => setName(e.target.value)} maxLength={PROJECT_LIMITS.nameLength} />}
        </Field>
        <Field label="Description" hint="Optional." error={save.error?.fields.description}>
          {(p) => <input {...p} className="input" value={description} onChange={(e) => setDescription(e.target.value)} maxLength={PROJECT_LIMITS.descriptionLength} />}
        </Field>
      </form>
    </Modal>
  );
}

/** Adds an environment to a project, or renames an environment. */
function EnvironmentDialog({ project, environment, onClose }: { project: Project; environment?: ProjectEnvironment; onClose: (changed: boolean) => void }) {
  const [name, setName] = useState(environment?.name ?? "");
  const add = useAction(addEnvironment);
  const rename = useAction(renameEnvironment);
  const error = add.error ?? rename.error;
  return (
    <Modal
      title={environment ? `Rename environment ${environment.name}` : `Add an environment to ${project.name}`}
      onClose={() => onClose(false)}
      footer={<><button type="button" className="btn" onClick={() => onClose(false)}>Cancel</button><button type="submit" form="project-environment" className="btn btn-primary" disabled={add.busy || rename.busy}>{environment ? "Rename environment" : "Add environment"}</button></>}
    >
      <form id="project-environment" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = environment ? await rename.run(environment.id, name.trim()) : await add.run(project.id, name.trim());
        if (r.ok) onClose(true);
      }}>
        <FormError error={error} shown={["name"]} />
        <Field label="Name" hint="Use 1 to 40 lower-case letters, digits and hyphens, for example staging. A staging copy of a website goes to the environment staging, and a preview of a pull request goes to the environment preview." error={error?.fields.name}>
          {(p) => <input {...p} className="input" value={name} onChange={(e) => setName(e.target.value)} maxLength={40} placeholder="staging" spellCheck={false} autoCapitalize="none" />}
        </Field>
      </form>
    </Modal>
  );
}
