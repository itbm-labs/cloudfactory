import { useState } from "react";
import { Link } from "react-router-dom";
import { useAction, useLoad, useStore } from "../../api/hooks";
import { listProjects, PROJECT_LIMITS, setWebsiteProject } from "../../api/projects";
import type { Website } from "../../api/types";
import { Card, Field, FormError } from "../../components/ui";

/**
 * The project of a website: an environment of a project of the same customer, or no project.
 * The website gets the shared variables of the project and of the environment. A member with a
 * list of websites cannot use projects, so the settings do not show this card to that member.
 */
export function ProjectCard({ website }: { website: Website }) {
  const list = useLoad(listProjects, [website.customerId]);
  const projects = (list.data ?? []).filter((p) => p.customerId === website.customerId);
  const current = website.project?.environmentId ?? "";
  const [environmentId, setEnvironmentId] = useState(current);
  const save = useAction(setWebsiteProject);
  const known = projects.some((p) => p.environments.some((e) => e.id === current));

  return (
    <Card title="Project">
      <form className="card-body" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if ((await save.run(website.id, environmentId || null)).ok) list.reload();
      }}>
        <FormError error={save.error ?? list.error} shown={save.error ? ["environmentId"] : undefined} />
        <p className="muted" style={{ marginBottom: 14 }}>The website gets the shared variables of its project, then the variables of its environment, then its own variables. A later value replaces an earlier value with the same name.</p>
        <Field label="Project and environment" hint="When the variables of the website change, the website starts a new container with no stop." error={save.error?.fields.environmentId}>
          {(p) => (
            <select {...p} className="select" value={environmentId} onChange={(e) => setEnvironmentId(e.target.value)}>
              <option value="">No project</option>
              {/* Before the list loads, the select shows the current environment. */}
              {current && !known && website.project && <option value={current}>{website.project.name} ({website.project.environmentName})</option>}
              {projects.map((project) => (
                <optgroup key={project.id} label={project.name}>
                  {project.environments.map((env) => <option key={env.id} value={env.id}>{project.name} ({env.name})</option>)}
                </optgroup>
              ))}
            </select>
          )}
        </Field>
        {list.data && projects.length === 0 && <p className="hint" style={{ marginTop: 8 }}>The customer has no projects. Make a project on the <Link to="/projects">Projects</Link> page.</p>}
        <button type="submit" className="btn btn-primary" style={{ marginTop: 14 }} disabled={save.busy || environmentId === current}>Save project</button>
      </form>
    </Card>
  );
}

/**
 * The variables that a website gets from its project and its environment: the names only. A
 * name that the website also has gets the value of the website.
 */
export function ProjectVariables({ website }: { website: Website }) {
  const limited = useStore().session.user.limitedWebsites ?? false;
  const project = website.project;
  if (!project) return null;
  const own = new Set(website.environment);
  return (
    <div style={{ marginTop: 14 }}>
      <h3 className="section-title">From the project {project.name} ({project.environmentName})</h3>
      {project.variables.length > 0 ? (
        <ul style={{ listStyle: "none", padding: 0 }} aria-label="Variables from the project">
          {project.variables.map((n) => (
            <li key={n} style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 12, padding: "6px 0", borderBottom: "1px solid var(--border)" }}>
              <span><code>{n}</code> <span className="muted">= ••••••</span></span>
              {own.has(n) && <span className="badge badge-neutral">Replaced by the value of the website</span>}
            </li>
          ))}
        </ul>
      ) : (
        <p className="muted">The project and the environment give no variables.</p>
      )}
      <p className="hint" style={{ marginTop: 8 }}>
        A variable of the website replaces a variable of the project with the same name. A website can have {PROJECT_LIMITS.websiteVariables} variables in total.
        {!limited && <> Change the shared variables on the <Link to="/projects">Projects</Link> page.</>}
      </p>
    </div>
  );
}
