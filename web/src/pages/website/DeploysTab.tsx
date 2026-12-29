import { useId, useState } from "react";
import { shortDigest } from "../../api/containerImages";
import { readGitHubInstallations } from "../../api/github";
import { useAction, useLoad, useStore } from "../../api/hooks";
import { readReleaseScan, scanRelease } from "../../api/imageScans";
import { setDeploySecretRefs, type SecretRefInput } from "../../api/secrets";
import { activateRelease, newWebhook, readDeploy, removeDeploySecret, removeGitSource, setDeploySecret, setGitSource, startDeploy, track } from "../../api/store";
import type { GitSourceInput } from "../../api/store";
import type { BuildMode, DeployTrigger, GitSource, Release, Website } from "../../api/types";
import { LoadError } from "../../components/NotLoaded";
import { Card, ConfirmButton, Field, FormError, JobRow, Status, TableWrap } from "../../components/ui";
import { GitHubConnectedNotice, GitHubLink, GitHubSourceFields, accountProblem, useGitHubConnected, type GitHubChoice } from "../../features/GitHubApp";
import { ImageScanCell } from "../../features/ImageScans";
import { canChangeSecretRefs, EMPTY_REF, refChange, refComplete, refErrors, SecretRefFields, SecretRefName, SourceChoice, type ValueSource } from "../../features/SecretReferences";
import { relativeTime } from "../../lib/format";
import { jobActive } from "../../lib/labels";
import { CopyField } from "./AccessTab";
import { PreviewOfNotice, PreviewsCard } from "./PreviewsCard";

const EMPTY: GitSourceInput = {
  repository: "", branch: "main", webDirectory: "public", trigger: "manual", checkMinutes: 5, buildCommands: [], migrationCommand: "",
  buildMode: "commands", dockerfile: "Dockerfile", buildContext: ".", containerPort: "",
};
/** A website that runs a container image builds its image from a Dockerfile. The port of its image is the default. */
const EMPTY_IMAGE: GitSourceInput = { ...EMPTY, webDirectory: ".", buildMode: "dockerfile" };
const DEPLOY_ACTIONS = ["Deploy", "ActivateRelease"];
/** The intervals of the branch check that the form offers, in minutes. */
const INTERVALS = [1, 5, 15, 30, 60];
/** The start of the error of a deploy whose health check failed after the switch. */
const WENT_BACK = "the health check failed after the switch";

const formOf = (s: GitSource): GitSourceInput => ({
  repository: s.github ? "" : s.repository,
  branch: s.branch,
  webDirectory: s.webDirectory,
  trigger: s.trigger,
  checkMinutes: s.checkMinutes,
  buildCommands: s.buildCommands,
  migrationCommand: s.migrationCommand ?? "",
  buildMode: s.buildMode ?? "commands",
  dockerfile: s.dockerfile ?? "Dockerfile",
  buildContext: s.buildContext ?? ".",
  containerPort: s.containerPort ? String(s.containerPort) : "",
});

const minutes = (n: number) => (n === 1 ? "minute" : `${n} minutes`);

const STARTED_BY: Record<DeployTrigger, string> = { manual: "started by hand", webhook: "started by a push", schedule: "started by a branch check" };

function ReleaseState({ release }: { release: Release }) {
  if (release.live) return <Status tone="success">Live</Status>;
  if (release.state === "building") return <Status tone="info">Deploying</Status>;
  if (release.state === "failed") return release.error?.startsWith(WENT_BACK) ? <Status tone="warning">Went back</Status> : <Status tone="danger">Failed</Status>;
  if (release.state === "removed") return <Status tone="neutral">Removed</Status>;
  return <Status tone="neutral">Kept</Status>;
}

/** How deploys start, for the summary of the source. */
function TriggerText({ source }: { source: GitSource }) {
  if (source.trigger === "webhook") {
    return <>On each push to the branch, {source.github ? "through the GitHub App" : "with a signed webhook"}. You can also start a deploy here.{source.deployQueued && <span className="cell-sub">A push came during the current deploy. The panel deploys it next.</span>}</>;
  }
  if (source.trigger === "schedule") {
    return (
      <>
        The panel checks the branch{source.github ? " on GitHub" : ""} every {minutes(source.checkMinutes)}, and deploys each new commit.
        {source.checkError ? (
          <span className="cell-sub text-danger">The last check failed{source.checkedAt ? ` ${relativeTime(source.checkedAt)}` : ""}: {source.checkError}</span>
        ) : (
          <span className="cell-sub">{source.checkedAt ? `Last check ${relativeTime(source.checkedAt)}.` : "The first check is in the next minute."}</span>
        )}
      </>
    );
  }
  return <>Only when you select Deploy now.</>;
}

/** Deploys from a Git repository. Each deploy makes a release, and the server keeps the last releases. */
export function DeploysTab({ website }: { website: Website }) {
  const state = useStore();
  const id = website.id;
  const jobs = state.jobs.filter((j) => j.websiteId === id && DEPLOY_ACTIONS.includes(j.action ?? "")).slice(0, 3);
  const running = jobs.some(jobActive);
  // A job that ends changes the releases, so the data loads again.
  const deploy = useLoad(() => readDeploy(id), [id, jobs.map((j) => `${j.id}:${j.state}`).join()]);
  const source = deploy.data?.source ?? null;
  const releases = deploy.data?.releases ?? [];
  const [form, setForm] = useState<GitSourceInput | null>(null);
  // The GitHub account and the repository of the form. Null: a different Git host. Undefined:
  // the default of the source.
  const [github, setGitHub] = useState<GitHubChoice | null | undefined>(undefined);
  const [commands, setCommands] = useState("");
  const [secret, setSecret] = useState({ name: "", value: "" });
  const [secretSource, setSecretSource] = useState<ValueSource>("value");
  const [secretRef, setSecretRef] = useState<SecretRefInput>(EMPTY_REF);
  // A member with a list of websites cannot read the GitHub accounts (EnsureWebsiteList).
  const limited = Boolean(state.session.user.limitedWebsites);
  const installations = useLoad(() => (limited ? Promise.resolve(null) : readGitHubInstallations()), [limited]);
  const connected = useGitHubConnected();
  const branchList = useId();

  const edit = (from: GitSourceInput) => {
    setForm(from);
    setGitHub(undefined);
    setCommands(from.buildCommands.join("\n"));
  };
  const close = () => {
    setForm(null);
    setGitHub(undefined);
  };
  const save = useAction(async (input: GitSourceInput) => {
    deploy.set(await setGitSource(id, { ...input, buildCommands: commands.split("\n") }));
    close();
  });
  const disconnect = useAction(async () => {
    await removeGitSource(id);
    close();
    deploy.reload();
  });
  const start = useAction((websiteId: string) => startDeploy(websiteId).then(deploy.reload));
  const activate = useAction((releaseId: string) => activateRelease(id, releaseId).then(deploy.reload));
  const rotate = useAction(async () => deploy.set(await newWebhook(id)));
  const addSecret = useAction(async () => {
    deploy.set(await setDeploySecret(id, secret.name, secret.value));
    setSecret({ name: "", value: "" });
  });
  const dropSecret = useAction(async (name: string) => deploy.set(await removeDeploySecret(id, name)));
  // A reference replaces the build secret with the same name, so the source loads again.
  const addSecretRef = useAction(async () => {
    await setDeploySecretRefs(id, refChange(secret.name.trim(), secretRef));
    setSecret({ name: "", value: "" });
    setSecretRef({ ...secretRef, path: "", key: "" });
    deploy.reload();
  });
  const dropSecretRef = useAction(async (name: string) => {
    await setDeploySecretRefs(id, { [name]: null });
    deploy.reload();
  });

  if (!deploy.data) {
    return deploy.error ? <FormError error={deploy.error} /> : <p className="muted" role="status">Loading…</p>;
  }
  const canBuild = deploy.data.canBuildImage ?? false;
  if (website.runtime.kind === "oci" && !source && !canBuild) {
    return (
      <p className="muted">
        A website with a container image has its code in the image. To deploy a new version, change the image on the Runtime tab.
        With a plan that includes own container images, the website can also build its image from a Dockerfile in a Git repository.
      </p>
    );
  }
  const editing = form ?? (source ? null : website.runtime.kind === "oci" ? EMPTY_IMAGE : EMPTY);
  const field = (key: keyof GitSourceInput) => save.error?.fields[key];
  // The active GitHub accounts of the customer. With no app, the form has no GitHub choice.
  const githubOn = Boolean(installations.data?.app);
  const accounts = (installations.data?.data ?? []).filter((i) => i.customerId === website.customerId && i.state === "active");
  const newAccount = connected && accounts.some((a) => a.id === connected.id) ? connected.id : null;
  // The default: the account of the source, a GitHub account that the user connected just now,
  // or for a new source the first account of the customer.
  const defaultChoice: GitHubChoice | null = source?.github
    ? { installationId: source.github.installationId, repository: source.github.repository }
    : githubOn && (newAccount || (!source && accounts.length > 0)) ? { installationId: newAccount ?? accounts[0].id, repository: "" } : null;
  const choice = github === undefined ? defaultChoice : github;
  // The text for a GitHub account that cannot deploy now, for the summary.
  const problem = source?.github ? accountProblem(source.github.state, source.github.account) : null;
  const inputOf = (from: GitSourceInput): GitSourceInput => {
    if (choice && limited) return { ...from, repository: choice.repository };
    if (choice) return { ...from, repository: choice.repository, githubInstallationId: choice.installationId };
    // The body of a source with no GitHub account does not change, unless the source has one now.
    return source?.github ? { ...from, githubInstallationId: null } : from;
  };
  const ready = editing && (choice ? Boolean(choice.installationId && choice.repository.trim() && editing.branch.trim()) : Boolean(editing.repository.trim()));
  const host = (value: "github" | "other", title: string, text: string) => (
    <label className="radio-card">
      <input
        type="radio"
        name="git-host"
        checked={(choice !== null) === (value === "github")}
        onChange={() => setGitHub(value === "github" ? (defaultChoice ?? { installationId: accounts[0]?.id ?? "", repository: "" }) : null)}
      />
      <span><strong>{title}</strong><span>{text}</span></span>
    </label>
  );
  const build = (value: BuildMode, title: string, text: string) => (
    <label className="radio-card">
      <input type="radio" name="build-mode" checked={editing!.buildMode === value} onChange={() => setForm({ ...editing!, buildMode: value })} />
      <span><strong>{title}</strong><span>{text}</span></span>
    </label>
  );
  const trigger = (value: DeployTrigger, title: string, text: string) => (
    <label className="radio-card">
      <input type="radio" name="trigger" checked={editing!.trigger === value} onChange={() => setForm({ ...editing!, trigger: value })} />
      <span><strong>{title}</strong><span>{text}</span></span>
    </label>
  );
  const intervals = editing && !INTERVALS.includes(editing.checkMinutes) ? [...INTERVALS, editing.checkMinutes].sort((a, b) => a - b) : INTERVALS;
  const attention = releases.find((r) => r.live && r.healthError);
  // A preview takes its deploy settings from the website of the pull request.
  const preview = Boolean(website.previewOf);
  // A member with a list of websites cannot use secret managers.
  const references = canChangeSecretRefs(state);
  const fromSecretManager = references && secretSource === "secret";
  // A value replaces the reference with the same name, so a user who cannot change the
  // references cannot set it (the API gives 403).
  const lockedRef = !references && (source?.secretReferences ?? []).some((r) => r.name === secret.name.trim());
  const refFields = refErrors(addSecretRef.error);

  return (
    <div className="stack">
      <div className="grid-2">
        <div className="stack">
          <PreviewOfNotice website={website} />
          <GitHubConnectedNotice connected={connected} />
          <Card
            title="Git repository"
            actions={source && !editing && (
              <div className="btn-group">
                {!preview && <button type="button" className="btn" onClick={() => edit(formOf(source))}>Change</button>}
                <button type="button" className="btn btn-primary" disabled={running || start.busy || website.status === "failed"} onClick={() => void start.run(id)}>{running ? "Deploying…" : "Deploy now"}</button>
              </div>
            )}
          >
            <div className="card-body">
              <FormError error={start.error ?? activate.error ?? disconnect.error} />
              {source && !editing ? (
                <table className="kv">
                  <tbody>
                    {source.github ? (
                      <tr>
                        <th scope="row">Repository</th>
                        <td>
                          <GitHubLink href={source.github.repositoryUrl}><code>{source.github.repository}</code></GitHubLink>
                          {problem
                            ? <span className="cell-sub text-danger">{problem}</span>
                            : <span className="cell-sub">From the GitHub account {source.github.account}, with the GitHub App.</span>}
                        </td>
                      </tr>
                    ) : (
                      <tr><th scope="row">Repository</th><td><code style={{ wordBreak: "break-all" }}>{source.repository}</code></td></tr>
                    )}
                    <tr><th scope="row">Branch</th><td><code>{source.branch}</code></td></tr>
                    <tr><th scope="row">Web directory</th><td><code>{source.webDirectory}</code><span className="cell-sub">The directory in the repository that the web server serves.</span></td></tr>
                    <tr><th scope="row">Start</th><td><TriggerText source={source} /></td></tr>
                    <tr>
                      <th scope="row">Build</th>
                      {source.buildMode === "dockerfile" ? (
                        <td>
                          The image from <code>{source.dockerfile}</code>, {source.buildContext === "." ? "with all the files of the repository" : <>with the directory <code>{source.buildContext}</code></>}.
                          <span className="cell-sub">Each release gets its own image. The website runs the image of its live release, on port <code>{source.containerPort}</code>.</span>
                          {!canBuild && <span className="cell-sub text-danger">The plan of the website does not include own container images, so a deploy cannot build the image. Select build commands, or ask your provider for a different plan.</span>}
                        </td>
                      ) : (
                        <td>
                          {source.buildCommands.length ? source.buildCommands.map((c, i) => <div key={i}><code>{c}</code></div>) : "No build commands."}
                          <span className="cell-sub">Runs in a separate build container, not in the live container.</span>
                        </td>
                      )}
                    </tr>
                    <tr>
                      <th scope="row">Migration</th>
                      <td>
                        {source.migrationCommand ? <code>{source.migrationCommand}</code> : "No migration command."}
                        <span className="cell-sub">Runs after the build, before the switch. After a migration, the panel does not go back automatically. It sends you an email instead.</span>
                      </td>
                    </tr>
                    <tr>
                      <th scope="row">Health check</th>
                      <td>For 5 minutes after the switch.<span className="cell-sub">If the website gives server errors, it goes back to the previous release.</span></td>
                    </tr>
                  </tbody>
                </table>
              ) : installations.loading ? (
                <p className="muted" role="status">Loading…</p>
              ) : (
                <form noValidate onSubmit={(e) => { e.preventDefault(); void save.run(inputOf(editing!)); }}>
                  <FormError
                    error={save.error}
                    shown={[
                      ...(choice ? ["githubInstallationId", "repository"] : ["repository"]),
                      "branch", "webDirectory", "buildMode", "plan",
                      ...(editing!.trigger === "schedule" ? ["checkMinutes"] : []),
                      ...(editing!.buildMode === "dockerfile" ? ["dockerfile", "buildContext", "containerPort"] : ["buildCommands"]),
                      "migrationCommand",
                    ]}
                  />
                  {!source && <p className="muted" style={{ marginBottom: 14 }}>Connect a Git repository, and the panel gets the code, builds it, and puts it live with no downtime.</p>}
                  <LoadError what="the GitHub accounts" error={installations.error} />
                  {githubOn && !limited && (
                    <fieldset className="radio-cards" style={{ marginBottom: 14 }}>
                      <legend>Where is the repository?</legend>
                      {host("github", "GitHub, with the GitHub App", "Select a repository of a connected GitHub account. No deploy key and no webhook are necessary.")}
                      {host("other", "A different Git host", "An SSH or HTTPS address, with a deploy key and a webhook.")}
                    </fieldset>
                  )}
                  {choice ? (
                    <GitHubSourceFields
                      accounts={accounts}
                      choice={choice}
                      onChange={(next, defaultBranch) => {
                        setGitHub(next);
                        if (defaultBranch) setForm({ ...editing!, branch: defaultBranch });
                      }}
                      errors={save.error?.fields ?? {}}
                      customerId={website.customerId}
                      returnTo={`/websites/${id}/deploys`}
                      fixed={limited}
                      branchList={branchList}
                    />
                  ) : (
                    <Field label="Repository" hint="An SSH address or an HTTPS address. Use the SSH address for a private repository." error={field("repository")}>
                      {(p) => <input {...p} className="input mono" value={editing!.repository} onChange={(e) => setForm({ ...editing!, repository: e.target.value })} placeholder="git@github.com:acme/shop.git" spellCheck={false} autoCapitalize="none" />}
                    </Field>
                  )}
                  <div className="inline-form" style={{ marginTop: 14 }}>
                    <Field label="Branch" error={field("branch")}>
                      {(p) => <input {...p} className="input mono" list={choice && !limited ? branchList : undefined} value={editing!.branch} onChange={(e) => setForm({ ...editing!, branch: e.target.value })} spellCheck={false} autoCapitalize="none" />}
                    </Field>
                    <Field label="Web directory" hint={<>For example <code>public</code>. Type <code>.</code> for the top directory.</>} error={field("webDirectory")}>
                      {(p) => <input {...p} className="input mono" value={editing!.webDirectory} onChange={(e) => setForm({ ...editing!, webDirectory: e.target.value })} spellCheck={false} autoCapitalize="none" />}
                    </Field>
                  </div>
                  <fieldset className="radio-cards" style={{ marginTop: 14 }}>
                    <legend>Start a deploy</legend>
                    {trigger("manual", "By hand", "Only when you select Deploy now.")}
                    {choice
                      ? trigger("webhook", "Webhook", "GitHub sends each push to the panel through the GitHub App. No setup on GitHub.")
                      : trigger("webhook", "Webhook", "The Git host calls the panel on each push to the branch.")}
                    {choice
                      ? trigger("schedule", "Schedule", "The panel checks the branch on GitHub for new commits.")
                      : trigger("schedule", "Schedule", "The panel checks the branch for new commits. No setup on the Git host.")}
                  </fieldset>
                  {editing!.trigger === "schedule" && (
                    <div style={{ marginTop: 14 }}>
                      <Field label="Check the branch every" error={field("checkMinutes")}>
                        {(p) => (
                          <select {...p} className="select" value={editing!.checkMinutes} onChange={(e) => setForm({ ...editing!, checkMinutes: Number(e.target.value) })}>
                            {intervals.map((n) => <option key={n} value={n}>{minutes(n)}</option>)}
                          </select>
                        )}
                      </Field>
                    </div>
                  )}
                  {(canBuild || editing!.buildMode === "dockerfile") && (
                    <fieldset className="radio-cards" style={{ marginTop: 14 }}>
                      <legend>Build</legend>
                      {build("dockerfile", "Dockerfile", "Build the image of the website from a Dockerfile in the repository. Each release gets its own image.")}
                      {build("commands", "Build commands", "Run commands in the current image of the website.")}
                    </fieldset>
                  )}
                  {(field("buildMode") ?? save.error?.fields.plan) && <div className="alert alert-danger" role="alert" style={{ marginTop: 10 }}><p>{field("buildMode") ?? save.error?.fields.plan}</p></div>}
                  {editing!.buildMode === "dockerfile" ? (
                    <>
                      <div className="inline-form" style={{ marginTop: 14 }}>
                        <Field label="Dockerfile" hint={<>The path in the repository, for example <code>Dockerfile</code>.</>} error={field("dockerfile")}>
                          {(p) => <input {...p} className="input mono" value={editing!.dockerfile} onChange={(e) => setForm({ ...editing!, dockerfile: e.target.value })} spellCheck={false} autoCapitalize="none" />}
                        </Field>
                        <Field label="Build directory" hint={<>The files that the build gets. Type <code>.</code> for the top directory.</>} error={field("buildContext")}>
                          {(p) => <input {...p} className="input mono" value={editing!.buildContext} onChange={(e) => setForm({ ...editing!, buildContext: e.target.value })} spellCheck={false} autoCapitalize="none" />}
                        </Field>
                      </div>
                      <div style={{ marginTop: 14 }}>
                        <Field label="HTTP port" hint="The port that the web server in the image listens on. Leave it empty for the port of the current image." error={field("containerPort")}>
                          {(p) => <input {...p} className="input mono" inputMode="numeric" style={{ maxWidth: 140 }} value={editing!.containerPort} onChange={(e) => setForm({ ...editing!, containerPort: e.target.value.replace(/\D/g, "") })} />}
                        </Field>
                      </div>
                      <p className="muted small" style={{ marginTop: 8 }}>
                        When the image runs, <code>/app</code> has the files of the website, and it hides the <code>/app</code> directory of the image. Put the files of the image in a different directory, for example <code>/srv/app</code>.
                      </p>
                    </>
                  ) : (
                    <div style={{ marginTop: 14 }}>
                      <Field label="Build commands" hint="One command on each line, for example composer install --no-dev or npm ci. Up to 10 commands." error={save.error ? Object.entries(save.error.fields).find(([k]) => k.startsWith("buildCommands"))?.[1] : undefined}>
                        {(p) => <textarea {...p} className="textarea mono" rows={3} value={commands} onChange={(e) => setCommands(e.target.value)} spellCheck={false} />}
                      </Field>
                    </div>
                  )}
                  <div style={{ marginTop: 14 }}>
                    <Field label="Migration command" hint={editing!.buildMode === "dockerfile"
                      ? <>Optional. It runs with <code>sh</code> in the new image, in the directory of the release, after the build and before the switch. For example <code>cd /srv/app &amp;&amp; php artisan migrate --force</code>. After a migration, the panel does not go back automatically when the health check fails.</>
                      : <>Optional. For example <code>php artisan migrate --force</code>. It runs after the build, before the switch. After a migration, the panel does not go back automatically when the health check fails.</>} error={field("migrationCommand")}>
                      {(p) => <input {...p} className="input mono" value={editing!.migrationCommand} onChange={(e) => setForm({ ...editing!, migrationCommand: e.target.value })} spellCheck={false} autoCapitalize="none" />}
                    </Field>
                  </div>
                  <div className="btn-group" style={{ marginTop: 14 }}>
                    <button type="submit" className="btn btn-primary" disabled={save.busy || !ready}>{source ? "Save" : "Connect repository"}</button>
                    {source && <button type="button" className="btn" onClick={() => { close(); save.clear(); }}>Cancel</button>}
                    {source && (
                      <ConfirmButton className="btn btn-danger" title="Disconnect the repository?" confirm="Disconnect" disabled={running} message={<p>The website keeps its live release. The panel removes the deploy key and the secrets. A push does not start a deploy.</p>} onConfirm={() => void disconnect.run()}>
                        Disconnect
                      </ConfirmButton>
                    )}
                  </div>
                </form>
              )}
            </div>
          </Card>
          {source?.github && (
            <Card title="Access to the repository">
              <div className="card-body">
                <p className="muted">Each deploy gets a token from the GitHub App. The token can only read this repository, and it stops after one hour. No deploy key and no webhook are necessary.</p>
                <p className="muted" style={{ marginTop: 10 }}>GitHub shows the state of each deploy on the commit and in the deployments of the repository, with the name Cloudfactory.</p>
              </div>
            </Card>
          )}
          {source && !source.github && (
            <Card title="Access to the repository">
              <div className="card-body">
                <p className="muted" style={{ marginBottom: 10 }}>For a private repository, add this deploy key to the repository on your Git host. Give it read access only.</p>
                {source.deployKey && <CopyField value={source.deployKey} label="Deploy key" />}
                {source.trigger === "webhook" && source.webhookUrl && source.webhookSecret && (
                  <>
                    <p className="muted" style={{ margin: "16px 0 10px" }}>
                      Add a webhook for push events on your Git host, with this address and secret. Select the content type <code>application/json</code>. On GitLab, type the secret in <strong>Secret token</strong>.
                      The panel refuses a request with no correct signature.
                    </p>
                    <div className="label-like" aria-hidden="true">Address</div>
                    <CopyField value={source.webhookUrl} label="Webhook address" />
                    <div className="label-like" aria-hidden="true" style={{ marginTop: 12 }}>Secret</div>
                    <CopyField value={source.webhookSecret} label="Webhook secret" />
                    <FormError error={rotate.error} />
                    <div style={{ marginTop: 10 }}>
                      <ConfirmButton
                        className="btn btn-sm"
                        title="Make a new webhook address?"
                        confirm="Make new address"
                        disabled={rotate.busy}
                        message={<p>The old address and secret stop at once. Give the new address and secret to your Git host.</p>}
                        onConfirm={() => void rotate.run()}
                      >
                        New address and secret
                      </ConfirmButton>
                    </div>
                  </>
                )}
              </div>
            </Card>
          )}
          {source && !preview && (
            <Card title="Build secrets">
              <div className="card-body">
                <p className="muted">
                  {source.buildMode === "dockerfile"
                    ? "The panel keeps each secret encrypted, and gives it to the migration command as an environment variable. The build of the image does not get the secrets. The panel does not show a value again."
                    : "The panel keeps each secret encrypted, and gives it to the build commands and the migration command as an environment variable. The panel does not show a value again."}
                </p>
                <FormError error={dropSecret.error ?? dropSecretRef.error ?? (addSecret.error && !addSecret.error.fields.name && !addSecret.error.fields.value ? addSecret.error : null)} />
                <FormError error={addSecretRef.error} shown={refFields.shown} />
                {(source.secrets.length > 0 || source.secretReferences.length === 0) && (
                <ul className="tag-list" style={{ margin: "12px 0" }}>
                  {source.secrets.map((s) => (
                    <li key={s}>
                      <span className="tag"><code>{s}</code></span>{" "}
                      <button type="button" className="btn-link" disabled={dropSecret.busy} onClick={() => void dropSecret.run(s)}>Remove<span className="visually-hidden"> {s}</span></button>
                    </li>
                  ))}
                  {source.secrets.length === 0 && <li className="muted">No secrets.</li>}
                </ul>
                )}
                {source.secretReferences.length > 0 && (
                  <ul className="list" style={{ margin: "12px 0" }} aria-label="Build secrets from a secret manager">
                    {source.secretReferences.map((r) => (
                      <li key={r.name}>
                        <SecretRefName secretRef={r} />
                        {references && <button type="button" className="btn btn-sm" disabled={dropSecretRef.busy} aria-label={`Remove ${r.name}`} onClick={() => void dropSecretRef.run(r.name)}>Remove</button>}
                      </li>
                    ))}
                  </ul>
                )}
                {source.secretReferences.length > 0 && <p className="hint" style={{ marginBottom: 10 }}>The panel reads the values from the secret managers each time that it starts a deploy. The next deploy gets a new value.</p>}
                <form noValidate aria-label="Add a build secret" onSubmit={(e) => {
                  e.preventDefault();
                  if (fromSecretManager) {
                    if (secret.name.trim() && refComplete(secretRef)) void addSecretRef.run();
                    return;
                  }
                  void addSecret.run();
                }}>
                  {references && <SourceChoice source={secretSource} onChange={(v) => { setSecretSource(v); addSecret.clear(); addSecretRef.clear(); }} />}
                  <div className="inline-form">
                    <Field label="Name" hint={lockedRef ? "This secret gets its value from a secret manager. Ask a manager of the account to change it." : undefined} error={fromSecretManager ? refFields.name : addSecret.error?.fields.name}>
                      {(p) => <input {...p} className="input mono" value={secret.name} onChange={(e) => setSecret({ ...secret, name: e.target.value.toUpperCase() })} placeholder="NPM_TOKEN" spellCheck={false} autoCapitalize="characters" />}
                    </Field>
                    {!fromSecretManager && (
                      <>
                        <Field label="Value" error={addSecret.error?.fields.value}>
                          {(p) => <input {...p} className="input" type="password" autoComplete="off" value={secret.value} onChange={(e) => setSecret({ ...secret, value: e.target.value })} />}
                        </Field>
                        <div className="field"><span className="label" aria-hidden="true">&nbsp;</span><button type="submit" className="btn" disabled={addSecret.busy || !secret.name.trim() || !secret.value || lockedRef}>Set secret</button></div>
                      </>
                    )}
                  </div>
                  {fromSecretManager && (
                    <>
                      <SecretRefFields customerId={website.customerId} value={secretRef} onChange={setSecretRef} error={addSecretRef.error} />
                      <button type="submit" className="btn" style={{ marginTop: 12 }} disabled={addSecretRef.busy || !secret.name.trim() || !refComplete(secretRef)}>Add reference</button>
                    </>
                  )}
                </form>
              </div>
            </Card>
          )}
        </div>
        <div className="stack">
          {attention && (
            <div className="alert alert-warning alert-stack" role="alert">
              <p><strong>The live release failed its health check after a migration.</strong></p>
              <p>The panel did not go back to the previous release, because the previous release possibly does not operate with the changed database. Examine the logs of the website, and push a correction. To go back, first restore the database from a backup.</p>
              <p className="cause">{attention.healthError}</p>
            </div>
          )}
          {jobs.length > 0 && (
            <Card title="Deploy jobs">
              <div className="card-body"><ul className="job-list">{jobs.map((j) => <JobRow key={j.id} job={j} />)}</ul></div>
            </Card>
          )}
          <Card title="Releases">
            <div className="card-body">
              <p className="muted small">
                Each deploy goes into a new release directory. The server starts the release on a copy of the website, does a health check, and then switches. Then it checks the website for 5 minutes.
                If a step or this check fails, the website goes back to the live release. The server keeps the live release and the last 4 releases before it, so that you can go back.
              </p>
            </div>
            <TableWrap>
              <table>
                <thead><tr><th scope="col">Release</th><th scope="col">Result</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
                <tbody>
                  {releases.map((r) => (
                    <tr key={r.id}>
                      <td>
                        {r.commit ? <code>{r.commit.slice(0, 7)}</code> : <code>{r.branch}</code>} {r.message}
                        <span className="cell-sub">
                          {relativeTime(r.createdAt)}{r.durationSeconds !== null ? ` · ${r.durationSeconds} s` : ""} · {STARTED_BY[r.trigger] ?? STARTED_BY.manual}{r.migration ? " · ran the migration" : ""}
                          {r.imageId && <> · image <code title={r.imageId}>{shortDigest(r.imageId)}</code></>}
                        </span>
                        {r.state === "failed" && r.error && <span className="cell-sub text-danger">{r.error}</span>}
                        {r.healthError && <span className="cell-sub text-warning">{r.healthError} The website kept this release because of the migration.</span>}
                      </td>
                      <td>
                        <ReleaseState release={r} />
                        {r.healthError && <div style={{ marginTop: 4 }}><Status tone="warning">Check failed</Status></div>}
                        {/* The vulnerability scan of the image that the deploy built (docs/image-scans.md). */}
                        {r.imageId && r.state === "ready" && (
                          <div style={{ marginTop: 6 }}>
                            <ImageScanCell
                              name={r.commit ? r.commit.slice(0, 7) : "this release"}
                              summary={r.imageScan}
                              load={() => readReleaseScan(id, r.id)}
                              scan={website.status === "failed" || !deploy.data?.imageScansEnabled ? null : async () => {
                                const started = await scanRelease(id, r.id);
                                deploy.reload();
                                void track(started.job).then(deploy.reload).catch(() => undefined);
                              }}
                            />
                          </div>
                        )}
                      </td>
                      <td className="cell-actions" style={{ width: 130 }}>
                        {!r.live && r.state === "ready" && (
                          <ConfirmButton
                            className="btn btn-sm"
                            danger={false}
                            disabled={running || activate.busy || website.status === "failed"}
                            title={`Go back to ${r.commit ? r.commit.slice(0, 7) : "this release"}?`}
                            confirm="Go back"
                            message={<p>The server starts this release on a copy of the website, does a health check, and then switches. The panel does not change the databases. Make sure that the code of this release works with the current databases.</p>}
                            onConfirm={() => void activate.run(r.id)}
                          >
                            Go back<span className="visually-hidden"> to {r.commit ? r.commit.slice(0, 7) : r.id}</span>
                          </ConfirmButton>
                        )}
                      </td>
                    </tr>
                  ))}
                  {releases.length === 0 && <tr><td colSpan={3} className="muted">No releases yet.{source ? " Select Deploy now to make the first release." : ""}</td></tr>}
                </tbody>
              </table>
            </TableWrap>
          </Card>
        </div>
      </div>
      {/* The table of the previews needs the full width. */}
      {/* A member with a list of websites cannot add websites, also not a preview (EnsureWebsiteList). */}
      {source && !preview && !state.session.user.limitedWebsites && <PreviewsCard website={website} source={source} />}
    </div>
  );
}
