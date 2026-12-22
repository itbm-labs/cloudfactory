import { ArrowUpRight } from "lucide-react";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import {
  finishGitHubConnection,
  finishGitHubManifest,
  isGitHubUrl,
  readGitHubApp,
  readGitHubBranches,
  readGitHubInstallations,
  readGitHubRepositories,
  removeGitHubApp,
  removeGitHubInstallation,
  setGitHubApp,
  startGitHubConnection,
  startGitHubManifest,
} from "../api/github";
import type { GitHubAppAnswer, GitHubAppKeys, GitHubInstallation, GitHubInstallationState, GitHubManifest, GitHubPermissions, GitHubSetup } from "../api/github";
import { useAction, useLoad, useStore } from "../api/hooks";
import { ApiError } from "../api/store";
import { Topbar } from "../components/Layout";
import { LoadError, NotLoaded } from "../components/NotLoaded";
import { Card, ConfirmButton, Field, FormError, Modal, PageHeader, Status, TableWrap } from "../components/ui";
import { HOME, canOpen } from "../lib/roles";
import { CopyField } from "../pages/website/AccessTab";

// The GitHub App in the web panel (docs/github-app.md): the card of the administrator in
// Settings, the page that GitHub sends the browser back to after a connection, the account and
// repository fields of a Git source, and the GitHub accounts of a customer.

/** The page that the browser goes back to after a connection on GitHub, in sessionStorage. */
export const RETURN_KEY = "cf-github-return";

/** The browser leaves the web panel for an address on GitHub. The tests replace it. */
export const toGitHub = { go: (url: string) => window.location.assign(url) };

/** The account and the repository of a Git source with the GitHub App (DeploysTab). */
export interface GitHubChoice {
  /** The ID of the GitHub account in the panel (GitHubInstallation.id). */
  installationId: string;
  /** "owner/name", or empty when the user did not select a repository. */
  repository: string;
}

/** The account that the panel connected, for the message on the page that the browser goes back to. */
export interface ConnectedAccount {
  id: string;
  account: string;
}

const PERMISSIONS: Record<string, string> = {
  contents: "Contents",
  deployments: "Deployments",
  metadata: "Metadata",
  pull_requests: "Pull requests",
  statuses: "Commit statuses",
};

const EVENTS: Record<string, string> = {
  push: "Push",
  pull_request: "Pull request",
};

/** For example "Contents: read, Deployments: write". */
const permissionsText = (permissions: GitHubPermissions) =>
  Object.entries(permissions).map(([name, access]) => `${PERMISSIONS[name] ?? name.replace(/_/g, " ")}: ${access}`).join(", ");

/** For example "Push, Pull request": the events of the list first, in its order. */
const eventsText = (events: string[]) => {
  const order = Object.keys(EVENTS);
  const rank = (e: string) => (order.includes(e) ? order.indexOf(e) : order.length);
  return [...events].sort((a, b) => rank(a) - rank(b)).map((e) => EVENTS[e] ?? e.replace(/_/g, " ")).join(", ");
};

/** For example "acme-example (organisation)". */
const accountLabel = (i: Pick<GitHubInstallation, "account" | "accountType">) => `${i.account} (${i.accountType === "Organization" ? "organisation" : "user"})`;

/** The text for an account that cannot deploy, or null for an active account. */
export function accountProblem(state: GitHubInstallationState, account: string): string | null {
  if (state === "suspended") return `The GitHub App is suspended on the GitHub account ${account}. Unsuspend it on GitHub.`;
  if (state === "removed") return `The GitHub App is not installed on the GitHub account ${account} now. Connect the account again.`;
  return null;
}

function AccountState({ state }: { state: GitHubInstallationState }) {
  if (state === "active") return <Status tone="success">Active</Status>;
  if (state === "suspended") return <Status tone="warning">Suspended</Status>;
  return <Status tone="danger">Not installed</Status>;
}

/** A link to GitHub that opens in a new tab. */
export function GitHubLink({ href, children }: { href: string; children: ReactNode }) {
  return (
    <a href={href} target="_blank" rel="noreferrer">
      {children} <ArrowUpRight size={14} aria-hidden="true" />
      <span className="visually-hidden"> (opens in a new tab)</span>
    </a>
  );
}

/**
 * Each state value of a callback is for one use. React can run an effect two times, so the
 * page sends each callback once and shares its answer.
 */
const callbacks = new Map<string, Promise<unknown>>();

function once<T>(key: string, send: () => Promise<T>): Promise<T> {
  const sent = callbacks.get(key) as Promise<T> | undefined;
  if (sent) return sent;
  const answer = send();
  callbacks.set(key, answer);
  void answer.then(() => callbacks.delete(key), () => callbacks.delete(key));
  return answer;
}

const notOnGitHub = () => new ApiError("The panel API gave an address that is not on GitHub. Speak to your provider.");

/** Starts a connection: the browser goes to GitHub, and then back to the page "returnTo". */
async function connectAccount(customerId: string, returnTo: string): Promise<void> {
  const url = await startGitHubConnection(customerId);
  if (!isGitHubUrl(url)) throw notOnGitHub();
  try {
    sessionStorage.setItem(RETURN_KEY, returnTo);
  } catch {
    // The browser keeps no session data. The panel then goes back to the default page.
  }
  toGitHub.go(url);
}

/** The saved page of the web panel, or the fallback. Only a path in the panel: it starts with one "/". */
function returnPath(fallback: string): string {
  let saved: string | null = null;
  try {
    saved = sessionStorage.getItem(RETURN_KEY);
  } catch {
    // No session data.
  }
  return saved && /^\/(?![/\\])/.test(saved) ? saved : fallback;
}

function forgetReturnPath() {
  try {
    sessionStorage.removeItem(RETURN_KEY);
  } catch {
    // No session data.
  }
}

/**
 * The account that the panel connected just before the browser came to this page, or null.
 * The message shows once: the page removes the value from the history entry.
 */
export function useGitHubConnected(): ConnectedAccount | null {
  const location = useLocation();
  const navigate = useNavigate();
  const [connected] = useState<ConnectedAccount | null>(() => {
    const value = (location.state as { githubConnected?: ConnectedAccount } | null)?.githubConnected;
    return value && typeof value.id === "string" && typeof value.account === "string" ? value : null;
  });
  useEffect(() => {
    if (connected) void navigate({ pathname: location.pathname, search: location.search }, { replace: true, state: null });
    // The value of the first render only.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [connected]);
  return connected;
}

export function GitHubConnectedNotice({ connected }: { connected: ConnectedAccount | null }) {
  if (!connected) return null;
  return <p role="status" style={{ marginBottom: 12 }}><Status tone="success">Connected</Status> The panel connected the GitHub account {connected.account}.</p>;
}

/**
 * Settings > GitHub App, for an administrator. The administrator makes the app with the app
 * manifest of GitHub: the browser posts the manifest to GitHub, GitHub makes the app and sends
 * the browser back to "/settings/github?code=…&state=…", and the panel converts the code.
 */
export function GitHubAppSettings() {
  const location = useLocation();
  const navigate = useNavigate();
  const [back] = useState(() => {
    const query = new URLSearchParams(location.search);
    const code = query.get("code");
    const state = query.get("state");
    return code && state ? { code, state } : null;
  });
  const [saved, setSaved] = useState<string | null>(null);
  const [backError, setBackError] = useState<ApiError | null>(null);
  const answer = useLoad<GitHubAppAnswer>(async () => {
    if (!back) return readGitHubApp();
    try {
      const made = await once(`manifest:${back.state}`, () => finishGitHubManifest(back.code, back.state));
      setSaved(made.app?.name ?? null);
      return made;
    } catch (e) {
      setBackError(e instanceof ApiError ? e : new ApiError((e as Error).message));
      return readGitHubApp();
    }
  }, []);
  useEffect(() => {
    // The code and the state are for one use: the address does not keep them.
    if (back) void navigate({ pathname: location.pathname }, { replace: true });
    // The address of the first render only.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  if (!answer.data) {
    return (
      <Card title="GitHub App">
        <div className="card-body">
          {answer.error ? <FormError error={answer.error} /> : <p className="muted" role="status">{back ? "Saving the GitHub App…" : "Loading…"}</p>}
        </div>
      </Card>
    );
  }
  return (
    <div className="stack">
      {answer.data.app
        ? <GitHubAppCard answer={answer.data} saved={saved} onChange={answer.set} />
        : <NewGitHubApp answer={answer.data} error={backError} />}
    </div>
  );
}

/** The panel has no app: the form that starts the manifest flow. */
function NewGitHubApp({ answer, error }: { answer: GitHubAppAnswer; error: ApiError | null }) {
  const [name, setName] = useState("Cloudfactory");
  const [owner, setOwner] = useState<"user" | "organisation">("user");
  const [organisation, setOrganisation] = useState("");
  const [post, setPost] = useState<GitHubManifest | null>(null);
  const form = useRef<HTMLFormElement>(null);
  const start = useAction(async () => {
    const manifest = await startGitHubManifest({ name, organization: owner === "organisation" ? organisation : null });
    if (!isGitHubUrl(manifest.url)) throw notOnGitHub();
    setPost(manifest);
  });
  // GitHub needs a POST of the browser with the manifest.
  useEffect(() => {
    if (post) form.current?.submit();
  }, [post]);
  let panel = "";
  try {
    panel = new URL(answer.webhookUrl).origin;
  } catch {
    panel = answer.webhookUrl;
  }

  return (
    <Card title="GitHub App">
      <div className="card-body">
        <FormError error={error} />
        <p className="muted">
          With a GitHub App, your customers connect their GitHub accounts and select a repository. Each deploy gets a token that can read only that repository, for one hour.
          The panel shows the state of each deploy on GitHub, and the address of each preview on the pull request. Without an app, customers use a deploy key and a webhook.
        </p>
        <div className="alert alert-info" role="note" style={{ margin: "14px 0" }}>
          <p>GitHub must reach the panel at <code>{panel}</code>. Make sure that this address is public.</p>
        </div>
        <form noValidate onSubmit={(e) => { e.preventDefault(); void start.run(); }}>
          <FormError error={start.error} shown={["name", "organization"]} />
          <Field label="Name of the app" hint="GitHub shows this name. It must be unique on GitHub, and have at most 34 characters." error={start.error?.fields.name}>
            {(p) => <input {...p} className="input" maxLength={34} value={name} onChange={(e) => setName(e.target.value)} />}
          </Field>
          <fieldset className="radio-cards" style={{ marginTop: 14 }}>
            <legend>Owner of the app</legend>
            <label className="radio-card">
              <input type="radio" name="github-app-owner" checked={owner === "user"} onChange={() => setOwner("user")} />
              <span><strong>My GitHub user</strong><span>The app belongs to the GitHub user that is signed in to GitHub in this browser.</span></span>
            </label>
            <label className="radio-card">
              <input type="radio" name="github-app-owner" checked={owner === "organisation"} onChange={() => setOwner("organisation")} />
              <span><strong>A GitHub organisation</strong><span>You must be an owner of the organisation.</span></span>
            </label>
          </fieldset>
          {owner === "organisation" && (
            <div style={{ marginTop: 14 }}>
              <Field label="Organisation" error={start.error?.fields.organization}>
                {(p) => <input {...p} className="input mono" value={organisation} onChange={(e) => setOrganisation(e.target.value)} spellCheck={false} autoCapitalize="none" />}
              </Field>
            </div>
          )}
          <div className="btn-group" style={{ marginTop: 14 }}>
            <button type="submit" className="btn btn-primary" disabled={start.busy || post !== null || !name.trim() || (owner === "organisation" && !organisation.trim())}>Make the GitHub App</button>
          </div>
        </form>
        {post && (
          <form ref={form} method="post" action={post.url} hidden>
            <input type="hidden" name="manifest" value={post.manifest} />
          </form>
        )}
      </div>
    </Card>
  );
}

const NO_KEYS: Required<GitHubAppKeys> = { privateKey: "", clientSecret: "", webhookSecret: "" };

/** The app of the panel: its values, the connected accounts, new keys and the removal. */
function GitHubAppCard({ answer, saved, onChange }: { answer: GitHubAppAnswer; saved: string | null; onChange: (a: GitHubAppAnswer) => void }) {
  const app = answer.app!;
  const accounts = useLoad(readGitHubInstallations, [app.appId]);
  const [keys, setKeys] = useState<Required<GitHubAppKeys> | null>(null);
  const [keysSaved, setKeysSaved] = useState(false);
  const save = useAction(async (input: GitHubAppKeys) => {
    onChange(await setGitHubApp(input));
    setKeys(null);
    setKeysSaved(true);
  });
  const remove = useAction(async () => {
    await removeGitHubApp();
    onChange({ ...answer, app: null });
  });
  const closeKeys = () => { setKeys(null); save.clear(); };
  const rows = accounts.data?.data ?? [];

  return (
    <>
      <Card
        title="GitHub App"
        actions={(
          <div className="btn-group">
            <button type="button" className="btn" onClick={() => { setKeysSaved(false); setKeys(NO_KEYS); }}>Change the keys</button>
            <ConfirmButton
              className="btn btn-danger"
              title="Remove the GitHub App?"
              confirm="Remove"
              disabled={remove.busy}
              message={(
                <p>
                  The panel forgets the app and its keys. Customers cannot connect GitHub accounts. Then delete the app on GitHub: open the <GitHubLink href={app.settingsUrl}>settings of the app</GitHubLink>, and select <strong>Delete GitHub App</strong>.
                </p>
              )}
              onConfirm={() => void remove.run()}
            >
              Remove
            </ConfirmButton>
          </div>
        )}
      >
        <div className="card-body">
          {saved && <p role="status" style={{ marginBottom: 12 }}><Status tone="success">Saved</Status> The panel saved the GitHub App {saved}.</p>}
          {keysSaved && <p role="status" style={{ marginBottom: 12 }}><Status tone="success">Saved</Status> The panel saved the new keys.</p>}
          <FormError error={remove.error} />
          <table className="kv">
            <tbody>
              <tr><th scope="row">Name</th><td><GitHubLink href={app.htmlUrl}>{app.name}</GitHubLink></td></tr>
              <tr><th scope="row">App ID</th><td><code>{app.appId}</code></td></tr>
              <tr><th scope="row">Owner</th><td>{app.owner}<span className="cell-sub">{app.ownerType === "Organization" ? "GitHub organisation" : "GitHub user"}</span></td></tr>
              <tr><th scope="row">Installation address</th><td><CopyField value={app.installUrl} label="Installation address" /></td></tr>
              <tr><th scope="row">Webhook address</th><td><CopyField value={answer.webhookUrl} label="Webhook address" /></td></tr>
              <tr><th scope="row">Permissions</th><td>{permissionsText(app.permissions)}</td></tr>
              <tr><th scope="row">Events</th><td>{eventsText(app.events)}</td></tr>
              <tr><th scope="row">Keys</th><td>The private key, the client secret and the webhook secret are encrypted. The panel does not show them.</td></tr>
            </tbody>
          </table>
        </div>
      </Card>
      <Card title="Connected GitHub accounts">
        {accounts.error && <div className="card-body"><FormError error={accounts.error} /></div>}
        <TableWrap>
          <table>
            <thead><tr><th scope="col">Customer</th><th scope="col">Account</th><th scope="col">State</th><th scope="col">Websites</th></tr></thead>
            <tbody>
              {rows.map((i) => (
                <tr key={i.id}>
                  <td>{i.customerName ?? i.customerId}</td>
                  <td><GitHubLink href={i.settingsUrl}>{i.account}</GitHubLink><span className="cell-sub">{i.repositorySelection === "all" ? "All repositories" : "Selected repositories"}</span></td>
                  <td><AccountState state={i.state} /></td>
                  <td>{i.websites}</td>
                </tr>
              ))}
              {rows.length === 0 && <tr><td colSpan={4} className="muted">{accounts.data ? "No customer has connected a GitHub account." : accounts.error ? <NotLoaded /> : "Loading…"}</td></tr>}
            </tbody>
          </table>
        </TableWrap>
      </Card>
      {keys && (
        <Modal
          title="Change the keys of the GitHub App"
          onClose={closeKeys}
          footer={(
            <>
              <button type="button" className="btn" onClick={closeKeys}>Cancel</button>
              <button type="submit" form="github-app-keys" className="btn btn-primary" disabled={save.busy || !Object.values(keys).some((v) => v.trim())}>Save keys</button>
            </>
          )}
        >
          <form id="github-app-keys" noValidate onSubmit={(e) => { e.preventDefault(); void save.run(keys); }}>
            <FormError error={save.error} shown={["privateKey", "clientSecret", "webhookSecret"]} />
            <p className="muted" style={{ marginBottom: 14 }}>An empty field keeps its current value.</p>
            <Field label="Private key" hint="Paste the .pem file that GitHub gave." error={save.error?.fields.privateKey}>
              {(p) => <textarea {...p} className="textarea mono" rows={6} autoComplete="off" spellCheck={false} value={keys.privateKey} onChange={(e) => setKeys({ ...keys, privateKey: e.target.value })} />}
            </Field>
            <div style={{ marginTop: 14 }}>
              <Field label="Client secret" error={save.error?.fields.clientSecret}>
                {(p) => <input {...p} className="input" type="password" autoComplete="off" value={keys.clientSecret} onChange={(e) => setKeys({ ...keys, clientSecret: e.target.value })} />}
              </Field>
            </div>
            <div style={{ marginTop: 14 }}>
              <Field label="Webhook secret" error={save.error?.fields.webhookSecret}>
                {(p) => <input {...p} className="input" type="password" autoComplete="off" value={keys.webhookSecret} onChange={(e) => setKeys({ ...keys, webhookSecret: e.target.value })} />}
              </Field>
            </div>
          </form>
        </Modal>
      )}
    </>
  );
}

/**
 * GitHub sends the browser to "/github/connected?code=…&installation_id=…&setup_action=…&state=…"
 * after an installation. The page sends the values to the panel API, which keeps the account
 * only when the GitHub user of the code controls it. Then the browser goes back to the page
 * where the user started the connection.
 */
export function GitHubConnectedPage() {
  const location = useLocation();
  const navigate = useNavigate();
  const { role, scopes, limitedWebsites } = useStore().session.user;
  const [setup] = useState<GitHubSetup | null>(() => {
    const query = new URLSearchParams(location.search);
    const state = query.get("state");
    // GitHub sends no state after a change of the repositories on GitHub (setup_action "update").
    return state ? { state, installationId: Number(query.get("installation_id")), setupAction: query.get("setup_action") ?? "", code: query.get("code") } : null;
  });
  const [back] = useState(() => returnPath(canOpen(role, "/account", scopes, limitedWebsites) ? "/account" : HOME[role]));
  const [result, setResult] = useState<{ requested: boolean; error: ApiError | null } | null>(null);
  useEffect(() => {
    if (!setup) return;
    once(`install:${setup.state}`, () => finishGitHubConnection(setup)).then(
      (answer) => {
        if (answer.status === "requested") {
          setResult({ requested: true, error: null });
          return;
        }
        forgetReturnPath();
        void navigate(back, { replace: true, state: { githubConnected: { id: answer.installation.id, account: answer.installation.account } } });
      },
      (e: unknown) => setResult({ requested: false, error: e instanceof ApiError ? e : new ApiError((e as Error).message) }),
    );
  }, [setup, back, navigate]);

  return (
    <>
      <Topbar />
      <main id="main" className="content" style={{ maxWidth: 720 }}>
        <PageHeader title="Connect a GitHub account" />
        <Card>
          <div className="card-body">
            {!setup ? (
              <p>GitHub saved the change. The panel gets the change from GitHub.</p>
            ) : result?.requested ? (
              <div className="alert alert-info" role="status"><p>An owner of the GitHub organisation must approve the app. Then select Connect a GitHub account again, as a GitHub user with admin access to each repository of the app.</p></div>
            ) : result?.error ? (
              <FormError error={result.error} />
            ) : (
              <p className="muted" role="status">Connecting the GitHub account…</p>
            )}
            {(!setup || result) && <p style={{ marginTop: 14 }}><Link to={back}>Back to the panel</Link></p>}
          </div>
        </Card>
      </main>
    </>
  );
}

/** Starts a connection for a customer, and keeps its error for the page. */
function useGitHubConnect(customerId: string, returnTo: string) {
  return useAction(() => connectAccount(customerId, returnTo));
}

/**
 * The GitHub account and the repository of a Git source, in the form of the Deploys tab. The
 * branch field of the form uses the list "branchList" with the branches of the repository.
 */
export function GitHubSourceFields({ accounts, choice, onChange, errors, customerId, returnTo, fixed, branchList }: {
  /** The active GitHub accounts of the customer of the website. */
  accounts: GitHubInstallation[];
  choice: GitHubChoice;
  /** "defaultBranch" is the default branch of a repository that the user selected. */
  onChange: (choice: GitHubChoice, defaultBranch?: string) => void;
  errors: Record<string, string>;
  customerId: string;
  returnTo: string;
  /** A member with a list of websites keeps the account and the repository of the source. */
  fixed: boolean;
  branchList: string;
}) {
  if (fixed) {
    return (
      <Field label="Repository" hint="Your access is limited to some websites of the account. Ask a manager of the account to change the GitHub repository." error={errors.repository}>
        {(p) => <input {...p} className="input mono" value={choice.repository} readOnly />}
      </Field>
    );
  }
  return <GitHubPicker accounts={accounts} choice={choice} onChange={onChange} errors={errors} customerId={customerId} returnTo={returnTo} branchList={branchList} />;
}

function GitHubPicker({ accounts, choice, onChange, errors, customerId, returnTo, branchList }: Omit<Parameters<typeof GitHubSourceFields>[0], "fixed">) {
  const connect = useGitHubConnect(customerId, returnTo);
  const installation = accounts.find((a) => a.id === choice.installationId) ?? null;
  const repositories = useLoad(() => (installation ? readGitHubRepositories(installation.id) : Promise.resolve(null)), [installation?.id]);
  const [search, setSearch] = useState("");
  const list = repositories.data?.data ?? [];
  const selected = list.find((r) => r.fullName.toLowerCase() === choice.repository.toLowerCase()) ?? null;
  const branches = useLoad(
    () => (installation && selected ? readGitHubBranches(installation.id, selected.fullName) : Promise.resolve(null)),
    [installation?.id, selected?.fullName],
  );
  const term = search.trim().toLowerCase();
  const shown = term ? list.filter((r) => r.fullName.toLowerCase().includes(term) || r === selected) : list;

  return (
    <>
      {accounts.length > 0 ? (
        <Field label="GitHub account" error={errors.githubInstallationId}>
          {(p) => (
            <select {...p} className="select" value={choice.installationId} onChange={(e) => { setSearch(""); onChange({ installationId: e.target.value, repository: "" }); }}>
              {!installation && <option value="">Select an account</option>}
              {accounts.map((a) => <option key={a.id} value={a.id}>{accountLabel(a)}</option>)}
            </select>
          )}
        </Field>
      ) : (
        <p className="muted">No GitHub account is connected to the customer of this website.</p>
      )}
      {errors.githubInstallationId && accounts.length === 0 && <p className="error">{errors.githubInstallationId}</p>}
      <div style={{ marginTop: 10 }}>
        <button type="button" className="btn btn-sm" disabled={connect.busy} onClick={() => void connect.run()}>Connect a GitHub account</button>
        <p className="hint">GitHub asks you to select the account and the repositories. The panel can read only the repositories that you select.</p>
        <FormError error={connect.error} />
      </div>
      {installation && (
        <div style={{ marginTop: 14 }}>
          {repositories.error ? (
            <FormError error={repositories.error} />
          ) : repositories.loading || !repositories.data ? (
            <p className="muted" role="status">Loading the repositories…</p>
          ) : list.length === 0 && !choice.repository ? (
            <p className="muted">
              The app has access to no repository of this account. Select repositories on GitHub. <GitHubLink href={installation.settingsUrl}>Configure on GitHub</GitHubLink>
            </p>
          ) : (
            <>
              {(list.length > 20 || repositories.data.truncated) && (
                <div style={{ marginBottom: 10 }}>
                  <Field label="Find a repository">
                    {(p) => (
                      <input
                        {...p}
                        type="search"
                        className="input"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        // Enter does not send the form of the Git source.
                        onKeyDown={(e) => { if (e.key === "Enter") e.preventDefault(); }}
                        spellCheck={false}
                        autoCapitalize="none"
                      />
                    )}
                  </Field>
                </div>
              )}
              <Field
                label="Repository"
                hint={<>The repositories that the app can read. To add a repository, <GitHubLink href={installation.settingsUrl}>configure the app on GitHub</GitHubLink>.</>}
                error={errors.repository}
              >
                {(p) => (
                  <select
                    {...p}
                    className="select"
                    value={selected?.fullName ?? choice.repository}
                    onChange={(e) => onChange({ ...choice, repository: e.target.value }, list.find((r) => r.fullName === e.target.value)?.defaultBranch)}
                  >
                    <option value="">Select a repository</option>
                    {choice.repository && !selected && <option value={choice.repository}>{choice.repository}</option>}
                    {shown.map((r) => <option key={r.id} value={r.fullName}>{r.fullName}{r.private ? " (private)" : ""}</option>)}
                  </select>
                )}
              </Field>
              {repositories.data.truncated && (
                <p className="hint">The list shows the first 500 repositories of the account. To use a different repository, select fewer repositories for the app on GitHub.</p>
              )}
            </>
          )}
        </div>
      )}
      <LoadError what="the branches of the repository" error={branches.error} />
      <datalist id={branchList}>
        {(branches.data?.data ?? []).map((b) => <option key={b.name} value={b.name} />)}
      </datalist>
    </>
  );
}

/**
 * The GitHub accounts of a customer, on the account page: the repositories that the app can
 * read, the websites that deploy from each account, and the removal. The card shows only when
 * the panel has a GitHub App.
 */
export function GitHubAccountsCard({ customerId }: { customerId: string }) {
  const list = useLoad(readGitHubInstallations, []);
  const connected = useGitHubConnected();
  const connect = useGitHubConnect(customerId, "/account");
  const remove = useAction(async (id: string) => {
    await removeGitHubInstallation(id);
    list.reload();
  });
  if (list.error) return <LoadError what="the GitHub accounts" error={list.error} />;
  if (!list.data?.app) return null;
  const accounts = list.data.data.filter((i) => i.customerId === customerId);

  return (
    <Card
      title="GitHub accounts"
      className="mt"
      actions={<button type="button" className="btn" disabled={connect.busy} onClick={() => void connect.run()}>Connect a GitHub account</button>}
    >
      <div className="card-body">
        <GitHubConnectedNotice connected={connected} />
        <FormError error={connect.error ?? remove.error} />
        <p className="muted small">
          Websites deploy from the repositories of these accounts with the GitHub App, with no deploy key and no webhook. Select the repository on the Deploys tab of a website.
        </p>
      </div>
      <TableWrap>
        <table>
          <thead><tr><th scope="col">Account</th><th scope="col">Repositories</th><th scope="col">Websites</th><th scope="col">State</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
            {accounts.map((i) => {
              const problem = accountProblem(i.state, i.account);
              return (
                <tr key={i.id}>
                  <td><strong>{i.account}</strong><span className="cell-sub">{i.accountType === "Organization" ? "GitHub organisation" : "GitHub user"}</span></td>
                  <td>{i.repositorySelection === "all" ? "All repositories" : "Selected repositories"}<span className="cell-sub"><GitHubLink href={i.settingsUrl}>Configure on GitHub</GitHubLink></span></td>
                  <td>{i.websites}</td>
                  <td><AccountState state={i.state} />{problem && <span className="cell-sub text-danger">{problem}</span>}</td>
                  <td className="cell-actions" style={{ width: 150 }}>
                    <ConfirmButton
                      className="btn btn-sm"
                      title={`Remove the GitHub account ${i.account}?`}
                      confirm="Remove"
                      disabled={remove.busy || i.websites > 0}
                      message={<p>Websites cannot use this account to deploy. The app stays on GitHub: remove it there also.</p>}
                      onConfirm={() => void remove.run(i.id)}
                    >
                      Remove<span className="visually-hidden"> {i.account}</span>
                    </ConfirmButton>
                    {i.websites > 0 && <span className="cell-sub">Websites deploy from this account.</span>}
                  </td>
                </tr>
              );
            })}
            {accounts.length === 0 && <tr><td colSpan={5} className="muted">No GitHub accounts.</td></tr>}
          </tbody>
        </table>
      </TableWrap>
    </Card>
  );
}
