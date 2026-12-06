// Stacks (docs/stacks.md): the form that previews and applies a stack file, and the dialog that
// shows the stored file of a project and the state of each member. The panel keeps the file with
// each value of an environment variable replaced by null, so the pages never show a value.

import { useEffect, useState, type ReactNode } from "react";
import { Link } from "react-router-dom";
import { useAction, useLoad, useStore } from "../api/hooks";
import { PROJECT_LIMITS, type Project } from "../api/projects";
import { contextCustomers } from "../api/selectors";
import {
  applyStack, previewStack, readStack, StackError, stackErrors, stackText,
  type StackAction, type StackErrors, type StackInput, type StackMemberType, type StackPlan, type StackPlanMember, type StackStateMember,
} from "../api/stacks";
import type { DatabaseEngine, DatabaseServerStatus, WebsiteKind, WebsiteStatus } from "../api/types";
import { Field, FormError, Modal, Status, TableWrap } from "../components/ui";
import { longDate } from "../lib/format";
import { DATABASE_SERVER_STATUS, engineName, JOB_STATE, WEBSITE_KIND, WEBSITE_STATUS } from "../lib/labels";

/** The environment of a new stack when the user gives none. */
const DEFAULT_ENVIRONMENT = "production";

const ACTION: Record<StackAction, string> = {
  add: "Add",
  change: "Change",
  keep: "Keep",
  remove: "Remove",
  retry: "Make again",
  unchanged: "No change",
};

/** The section of the file of each type of member, for the paths of the errors. */
const SECTION: Record<StackMemberType, string> = {
  databaseServer: "databaseServers",
  network: "network",
  website: "websites",
};

/** The body fields that the form shows next to their inputs. */
const BODY_FIELDS = ["customerId", "environment", "project"];

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? "" : "s"}`;

/** A field of a member of the file, when the file has it. */
function memberField(file: unknown, section: string, name: string, field: string): unknown {
  const all = (file as Record<string, unknown> | null)?.[section];
  if (!all || typeof all !== "object" || Array.isArray(all)) return undefined;
  const member = (all as Record<string, unknown>)[name];
  return member && typeof member === "object" ? (member as Record<string, unknown>)[field] : undefined;
}

const isKind = (v: unknown): v is WebsiteKind => v === "public" || v === "private" || v === "worker";

/** The type of a member for a person: the kind of a website, or the engine of a database server. */
function useTypeLabel(file: unknown) {
  const state = useStore();
  return (type: StackMemberType, name: string, id: string | null | undefined): string => {
    if (type === "network") return "Network";
    if (type === "databaseServer") {
      const engine = memberField(file, "databaseServers", name, "engine") ?? state.databaseServers.find((d) => d.id === id)?.engine;
      return typeof engine === "string" ? `Database server · ${engineName(state.databaseEngines, engine as DatabaseEngine)}` : "Database server";
    }
    const kind = memberField(file, "websites", name, "kind");
    const known = isKind(kind) ? kind : state.websites.find((w) => w.id === id)?.kind;
    return known ? WEBSITE_KIND[known] : "Website";
  };
}

/** The status of a website or a database server, with its label. */
function memberStatus(type: StackMemberType, status: WebsiteStatus | DatabaseServerStatus | null): ReactNode {
  if (status === null) return <span className="muted">–</span>;
  const label = type === "website" ? WEBSITE_STATUS[status as WebsiteStatus] : DATABASE_SERVER_STATUS[status as DatabaseServerStatus];
  return label ? <Status tone={label.tone}>{label.label}</Status> : status;
}

/** The names of the variables of a website: "Set: A, B. Keep: C. Remove: D." Never the values. */
function environmentText(env: NonNullable<StackPlanMember["environment"]>): string {
  return [["Set", env.set], ["Keep", env.keep], ["Remove", env.remove]]
    .filter(([, names]) => names.length > 0)
    .map(([label, names]) => `${label as string}: ${(names as string[]).join(", ")}.`)
    .join(" ");
}

/** The errors of a member: the paths in its part of the file. */
const errorsOf = (errors: StackErrors, row: { type: StackMemberType; name: string }) => {
  if (row.type === "network") return [];
  const path = `${SECTION[row.type]}.${row.name}`;
  return Object.entries(errors).filter(([k]) => k === path || k.startsWith(`${path}.`));
};

function ErrorList({ errors, label }: { errors: [string, string[]][]; label: string }) {
  return (
    <ul className="list" aria-label={label}>
      {errors.map(([path, messages]) => (
        <li key={path}>
          <span>
            <code>{path}</code>
            {messages.map((m, i) => <span key={i} className="cell-sub error">{m}</span>)}
          </span>
        </li>
      ))}
    </ul>
  );
}

/** The changes of a plan: the project, the environment and a row for each member. */
function PlanTable({ plan, file, errors }: { plan: StackPlan; file: unknown; errors: StackErrors }) {
  const typeLabel = useTypeLabel(file);
  return (
    <>
      <p style={{ marginTop: 16 }}>
        {plan.project.action === "add" ? `The panel makes the project ${plan.project.name}.` : `The stack goes to the project ${plan.project.name}.`}{" "}
        {plan.environment.action === "add" ? `The panel adds the environment ${plan.environment.name} to the project.` : `The members go to the environment ${plan.environment.name}.`}
      </p>
      {plan.members.length > 0 && (
        <TableWrap>
          <table aria-label="Changes of the stack">
            <thead>
              <tr>
                <th scope="col">Member</th>
                <th scope="col">Type</th>
                <th scope="col">Action</th>
                <th scope="col">Details</th>
              </tr>
            </thead>
            <tbody>
              {plan.members.map((row) => {
                const rowErrors = errorsOf(errors, row);
                const changes = row.changes.filter((c) => c.field !== "environment");
                return (
                  <tr key={`${row.type}:${row.name}`}>
                    <td>
                      <span className="cell-title">{row.name}</span>
                      {row.resource && row.resource.name !== row.name && <span className="cell-sub">{row.resource.name}</span>}
                    </td>
                    <td>{typeLabel(row.type, row.name, row.resource?.id)}</td>
                    <td><Status tone={row.action === "remove" ? "danger" : row.action === "add" || row.action === "change" || row.action === "retry" ? "info" : "neutral"}>{ACTION[row.action]}</Status></td>
                    <td>
                      <span>{row.reason}</span>
                      {changes.length > 0 && (
                        <span className="cell-sub">
                          Changes:{" "}
                          {changes.map((c, i) => (
                            <span key={c.field}>
                              {i > 0 && ", "}
                              <code>{c.field}</code>
                              {(c.from !== null || c.to !== null) && ` ${c.from ?? "none"} → ${c.to ?? "none"}`}
                            </span>
                          ))}
                          .
                        </span>
                      )}
                      {row.environment && environmentText(row.environment) && <span className="cell-sub">Variables: {environmentText(row.environment)}</span>}
                      {row.restart && <span className="cell-sub">Starts a new container, with no stop.</span>}
                      {rowErrors.length > 0 && <ErrorList errors={rowErrors} label={`Errors of ${row.name}`} />}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </TableWrap>
      )}
    </>
  );
}

/**
 * The form of a new stack, or of a new apply of the stack of a project. The preview shows what an
 * apply would do. Apply is on only after a valid preview of the same text and the same fields.
 * With a project that a stack made and no text, the form loads the stored file.
 */
export function StackForm({ project, initial, environment, onClose }: { project?: Project; initial?: string; environment?: string; onClose: (applied: boolean) => void }) {
  const state = useStore();
  const customers = contextCustomers(state);
  const [customerId, setCustomerId] = useState(() => project?.customerId ?? customers.find((c) => c.id === state.session.contextId)?.id ?? customers[0]?.id ?? "");
  const [name, setName] = useState(project?.name ?? "");
  const [env, setEnv] = useState(environment ?? DEFAULT_ENVIRONMENT);
  const [text, setText] = useState(initial ?? "");
  const [prune, setPrune] = useState(false);
  const [confirmed, setConfirmed] = useState(false);
  const [parseError, setParseError] = useState<string | null>(null);
  const [errors, setErrors] = useState<StackErrors>({});
  const [result, setResult] = useState<{ key: string; plan: StackPlan; stack: unknown } | null>(null);
  const preview = useAction(previewStack);
  const apply = useAction(applyStack);
  const load = !!project?.stack && initial === undefined;
  const stored = useLoad(() => (load && project ? readStack(project.id) : Promise.resolve(null)), [project?.id]);
  // The text box waits for the stored file. With a text, the form does not wait.
  const loading = load && stored.loading;
  useEffect(() => {
    if (!stored.data?.file) return;
    setText(stackText(stored.data.file));
    if (stored.data.environment && environment === undefined) setEnv(stored.data.environment);
  }, [stored.data, environment]);

  const showCustomer = !project && customers.length > 1;
  const key = JSON.stringify([customerId, name.trim(), env.trim(), text, prune]);
  const current = result !== null && result.key === key;
  const removals = current ? result.plan.members.filter((m) => m.action === "remove").length : 0;
  const canApply = current && result.plan.valid && (removals === 0 || confirmed) && !apply.busy && !preview.busy;
  const busy = preview.busy || apply.busy;
  const shownNext = BODY_FIELDS.filter((f) => f !== "customerId" || showCustomer);
  const listed = Object.entries(errors).filter(([k]) => !shownNext.includes(k));
  const fieldError = (field: string) => errors[field]?.join(" ");
  const error = apply.error ?? preview.error;

  /** The file as a JSON object, or null with the reason in the form. */
  const parse = (): object | null => {
    let stack: unknown;
    try {
      stack = JSON.parse(text);
    } catch (e) {
      setParseError(`The file is not valid JSON: ${(e as Error).message}`);
      return null;
    }
    if (!stack || typeof stack !== "object" || Array.isArray(stack)) {
      setParseError("The stack file must be a JSON object.");
      return null;
    }
    return stack;
  };
  const input = (stack: unknown): StackInput => ({ customerId: customerId || undefined, project: name.trim(), environment: env.trim() || undefined, stack, prune });
  const failed = (e: unknown) => setErrors(e instanceof StackError ? e.errors : {});

  const runPreview = async () => {
    setParseError(null);
    setErrors({});
    setConfirmed(false);
    apply.clear();
    const stack = parse();
    if (!stack) {
      setResult(null);
      preview.clear();
      return;
    }
    const sent = key;
    const r = await preview.run(input(stack));
    if (r.ok) {
      setResult({ key: sent, plan: r.value, stack });
      setErrors(stackErrors(r.value.errors));
    } else {
      setResult(null);
      failed(r.error);
    }
  };

  const runApply = async () => {
    if (!result || !canApply) return;
    const r = await apply.run(input(result.stack));
    if (r.ok) {
      onClose(true);
      return;
    }
    // A failed apply makes nothing. The user corrects the file and previews it again.
    failed(r.error);
    setResult({ ...result, key: "" });
  };

  return (
    <Modal
      title={project ? `Apply stack to ${project.name}` : "New stack"}
      wide
      onClose={() => onClose(false)}
      footer={(
        <>
          <button type="button" className="btn" onClick={() => onClose(false)}>Cancel</button>
          <button type="submit" form="stack-form" className="btn" disabled={busy || loading}>Preview</button>
          <button type="button" className="btn btn-primary" disabled={!canApply} onClick={() => void runApply()}>Apply</button>
        </>
      )}
    >
      <form id="stack-form" noValidate onSubmit={(e) => { e.preventDefault(); void runPreview(); }}>
        <FormError error={stored.error ?? error} shown={error ? Object.keys(errors) : undefined} />
        {showCustomer && (
          <Field label="Customer" error={fieldError("customerId")}>
            {(p) => (
              <select {...p} className="select" value={customerId} onChange={(e) => setCustomerId(e.target.value)}>
                {customers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </select>
            )}
          </Field>
        )}
        <Field label="Project" hint={project ? undefined : "The panel makes the project when the customer has no project with this name."} error={fieldError("project")}>
          {(p) => <input {...p} className="input" value={name} readOnly={!!project} onChange={(e) => setName(e.target.value)} maxLength={PROJECT_LIMITS.nameLength} placeholder="Shop" />}
        </Field>
        <Field label="Environment" hint="Use lower-case letters, digits and hyphens, for example production. Do not use preview: it is for the previews of pull requests." error={fieldError("environment")}>
          {(p) => <input {...p} className="input" value={env} onChange={(e) => setEnv(e.target.value)} maxLength={40} spellCheck={false} autoCapitalize="none" />}
        </Field>
        <Field
          label="Stack file"
          hint={<>Paste the stack file in JSON format. Refer to docs/stacks.md.{/:\s*null\b/.test(text) && " A value of null keeps the current value of the variable."}</>}
          error={parseError ?? undefined}
        >
          {(p) => <textarea {...p} className="textarea" rows={16} value={loading ? "" : text} disabled={loading} onChange={(e) => setText(e.target.value)} spellCheck={false} autoCapitalize="none" autoComplete="off" />}
        </Field>
        <label className="check">
          <input type="checkbox" checked={prune} onChange={(e) => setPrune(e.target.checked)} />
          Remove the members that the file does not have
        </label>
        <p className="hint">Only members that the stack made. A website or a database server that you made by hand stays.</p>
      </form>

      {listed.length > 0 && (
        <div className="alert alert-danger" role="alert" style={{ marginTop: 16 }}>
          <p>{plural(listed.length, "error")} in the stack. The panel makes nothing until you correct them.</p>
          <ErrorList errors={listed} label="Errors of the stack file" />
        </div>
      )}
      {result && <PlanTable plan={result.plan} file={result.stack} errors={errors} />}
      {current && result.plan.valid && removals > 0 && (
        <label className="check" style={{ marginTop: 12 }}>
          <input type="checkbox" checked={confirmed} onChange={(e) => setConfirmed(e.target.checked)} />
          I understand that the panel removes {plural(removals, "member")}.
        </label>
      )}
      {result && !current && <p className="muted" role="status" style={{ marginTop: 12 }}>Preview the file again.</p>}
      {current && result.plan.valid && <p className="muted" style={{ marginTop: 12 }}>The apply does not start a deploy. A website that deploys from Git gets its first release from Deploy on the page of the website, from its webhook or from its schedule.</p>}
    </Modal>
  );
}

/** A member of the stored state of the stack, with its resource and its last job. */
function StateRow({ member, file }: { member: StackStateMember; file: unknown }) {
  const typeLabel = useTypeLabel(file);
  const to = member.id && (member.type === "website" ? `/websites/${member.id}` : member.type === "databaseServer" ? "/databases" : "/networks");
  const job = member.job;
  return (
    <tr>
      <td><span className="cell-title">{member.name}</span></td>
      <td>{typeLabel(member.type, member.name, member.id)}</td>
      <td>{to ? <Link to={to}>{member.resourceName}</Link> : <span className="muted">Removed</span>}</td>
      <td>{memberStatus(member.type, member.status)}</td>
      <td>
        {job ? (
          <>
            <span>{job.title}</span>
            <span className="cell-sub"><Status tone={JOB_STATE[job.state].tone}>{JOB_STATE[job.state].label}</Status></span>
            {job.error && <span className="cell-sub">{job.error}</span>}
          </>
        ) : <span className="muted">–</span>}
      </td>
    </tr>
  );
}

/**
 * The stack of a project: when the stack was applied, the state of each member and the stored
 * file. The file has null in place of each value of a variable.
 */
export function StackFileDialog({ project, write, onClose, onApply }: { project: Project; write: boolean; onClose: () => void; onApply: (text: string, environment: string | undefined) => void }) {
  const stack = useLoad(() => readStack(project.id), [project.id]);
  const data = stack.data;
  const failed = (data?.members ?? []).filter((m) => m.status === "failed");
  return (
    <Modal
      title={`Stack of ${project.name}`}
      wide
      onClose={onClose}
      footer={(
        <>
          <button type="button" className="btn" onClick={onClose}>Close</button>
          {write && <button type="button" className="btn btn-primary" disabled={!data?.file} onClick={() => data?.file && onApply(stackText(data.file), data.environment ?? undefined)}>Apply stack</button>}
        </>
      )}
    >
      <FormError error={stack.error} />
      {stack.loading && !data ? (
        <p className="muted" role="status">Loading…</p>
      ) : !data ? null : !data.appliedAt || !data.file ? (
        <p className="muted">No stack made this project.</p>
      ) : (
        <>
          <p>Applied on {longDate(data.appliedAt)} to the environment {data.environment ?? DEFAULT_ENVIRONMENT}.</p>
          {failed.map((m) => (
            <p key={`${m.type}:${m.name}`} className="alert alert-warning" role="status" style={{ marginTop: 10 }}>The panel could not make {m.name}. Select Apply stack to make it again.</p>
          ))}
          <TableWrap>
            <table aria-label="Members of the stack" style={{ marginTop: 12 }}>
              <thead>
                <tr>
                  <th scope="col">Member</th>
                  <th scope="col">Type</th>
                  <th scope="col">Resource</th>
                  <th scope="col">Status</th>
                  <th scope="col">Last job</th>
                </tr>
              </thead>
              <tbody>
                {data.members.map((m) => <StateRow key={`${m.type}:${m.name}`} member={m} file={data.file} />)}
              </tbody>
            </table>
          </TableWrap>
          <h3 className="section-title">Stack file</h3>
          <p className="hint">The panel does not keep the values of the environment variables. Each value is null. A value of null keeps the current value when you apply the file again.</p>
          <pre className="log-view" tabIndex={0} aria-label="Stack file">{stackText(data.file)}</pre>
        </>
      )}
    </Modal>
  );
}
