import { ArrowUpRight, Plus } from "lucide-react";
import { useState } from "react";
import { readMaintenance } from "../../api/edge";
import { useAction, useLoad, useStore } from "../../api/hooks";
import { ApiError, readSecurity } from "../../api/store";
import type { Job, WordPressItem, WordPressSite, Website } from "../../api/types";
import {
  FIXED_STATUSES,
  deleteItem,
  installItem,
  isPackageUrl,
  readUsers,
  setAdminAllow,
  setDebug,
  setItemActive,
  setUserPassword,
  signIn,
  type WordPressItemKind,
  type WordPressSignIn,
} from "../../api/wordpress";
import { Card, ConfirmButton, Field, FormError, JobRow, Live, Modal, Status, TableWrap, Toggle } from "../../components/ui";
import { relativeTime } from "../../lib/format";
import { addressInList } from "../../lib/ip";
import { jobActive } from "../../lib/labels";
import { CopyField } from "./AccessTab";
import { JOB_TITLE as SECURITY_JOB_TITLE } from "./SecurityTab";

// The WordPress tools on the WordPress tab (docs/wordpress.md). Each change is a job that runs
// WP-CLI in the container of the website. The tab loads WordPress again when a job ends.

/** An action that waits for its job. A job that fails stays on the card with its error. */
export function useJob<A extends unknown[]>(fn: (...args: A) => Promise<Job>) {
  const [failed, setFailed] = useState<Job | null>(null);
  const action = useAction(async (...args: A) => {
    setFailed(null);
    const job = await fn(...args);
    if (job.state === "failed") setFailed(job);
    return job;
  });
  return { ...action, failed };
}

export function FailedJob({ job }: { job: Job | null }) {
  return job ? <ul className="job-list" style={{ margin: "12px 0" }}><JobRow job={job} /></ul> : null;
}

/** A change that failed: the job with its error, or the error of the wait for the job. */
export type Failure = Job | ApiError;

/** The last change of a card that failed. */
export function FailureNotice({ failure }: { failure: Failure | null }) {
  if (!failure) return null;
  return <div className="card-body">{failure instanceof ApiError ? <FormError error={failure} /> : <ul className="job-list"><JobRow job={failure} /></ul>}</div>;
}

const isActive = (item: WordPressItem) => item.status === "active";

/** The active theme and the parent of the active child theme. The panel does not delete them. */
const inUse = (item: WordPressItem) => item.status === "active" || item.status === "parent";

/**
 * The button that opens wp-admin with a one-time sign-in link, with no password. The link
 * works when its job is complete, so the button opens a dialog with the link.
 */
export function SignInButton({ website, userId, label = "Open WordPress admin", ariaLabel, className = "btn btn-primary btn-sm", disabled }: {
  website: Website;
  userId?: number;
  label?: string;
  /** The name for screen readers, when the label is the same in each row. */
  ariaLabel?: string;
  className?: string;
  disabled?: boolean;
}) {
  const [link, setLink] = useState<WordPressSignIn | null>(null);
  const [job, setJob] = useState<Job | null>(null);
  const start = useAction(async () => {
    setJob(null);
    const l = await signIn(website.id, userId);
    setLink(l);
    setJob(await l.job);
  });
  const close = () => { setLink(null); setJob(null); };
  return (
    <>
      <button type="button" className={className} aria-label={ariaLabel} disabled={disabled || start.busy} onClick={() => void start.run()}>
        {start.busy && !link ? "Starting…" : label}
      </button>
      {start.error && !link && <FormError error={start.error} />}
      {link && (
        <Modal title="Sign in to WordPress" onClose={close} footer={<button type="button" className="btn" onClick={close}>Close</button>}>
          {!job ? (
            start.error
              ? <FormError error={start.error} />
              : <p aria-busy="true">The panel adds a sign-in link for <code>{link.user.login}</code> to the site. <Live /></p>
          ) : job.state === "succeeded" ? (
            <>
              <p>The sign-in link for <code>{link.user.login}</code> is ready. It works one time, for {minutes(link.expiresInSeconds)}.</p>
              <p style={{ marginTop: 14 }}>
                <a className="btn btn-primary" href={link.url} target="_blank" rel="noreferrer" onClick={() => setTimeout(close, 0)}>
                  Open WordPress admin <ArrowUpRight size={14} aria-hidden="true" /><span className="visually-hidden">(opens in a new tab)</span>
                </a>
              </p>
              <p className="muted small" style={{ marginTop: 12 }}>The link does not need a password. Do not give it to other people.</p>
            </>
          ) : (
            <>
              <p>The panel could not add the sign-in link.</p>
              <FailedJob job={job} />
            </>
          )}
        </Modal>
      )}
    </>
  );
}

const minutes = (seconds: number) => (Math.round(seconds / 60) === 1 ? "1 minute" : `${Math.round(seconds / 60)} minutes`);

/** The buttons of a plugin or a theme in the list: activate, deactivate and delete. */
export function ItemActions({ website, kind, item, disabled, onFailed }: {
  website: Website;
  kind: WordPressItemKind;
  item: WordPressItem;
  disabled: boolean;
  onFailed: (failure: Failure | null) => void;
}) {
  const change = useAction(async (fn: () => Promise<Job>) => {
    onFailed(null);
    const job = await fn();
    if (job.state === "failed") onFailed(job);
  });
  if (FIXED_STATUSES.includes(item.status)) return <span className="muted small">{item.status === "active-network" ? "Network" : "Fixed"}</span>;
  const off = disabled || change.busy;
  const active = isActive(item);
  return (
    <div className="btn-group" style={{ justifyContent: "flex-end", flexWrap: "nowrap" }}>
      {kind === "plugin" && active && (
        <button type="button" className="btn btn-sm" aria-label={`Deactivate ${item.title}`} disabled={off} onClick={() => void change.run(() => setItemActive(website.id, kind, item.name, false))}>
          Deactivate
        </button>
      )}
      {!active && (
        <button type="button" className="btn btn-sm" aria-label={`Activate ${item.title}`} disabled={off} onClick={() => void change.run(() => setItemActive(website.id, kind, item.name, true))}>
          Activate
        </button>
      )}
      {!(kind === "theme" && inUse(item)) && (
        <ConfirmButton
          className="btn btn-sm btn-danger"
          label={`Delete ${item.title}`}
          disabled={off}
          title={`Delete ${item.title}?`}
          confirm="Delete"
          onConfirm={() => change.run(() => deleteItem(website.id, kind, item.name))}
          message={kind === "plugin"
            ? <p>WordPress deactivates the plugin and runs its uninstall code. <strong>The plugin can delete its settings and its data.</strong> Then WordPress deletes its files.</p>
            : <p>WordPress deletes the files of the theme. A child theme of this theme stops working.</p>}
        >
          Delete
        </ConfirmButton>
      )}
      {change.error && <FormError error={change.error} />}
    </div>
  );
}

/** The button and the dialog that install a plugin or a theme. */
export function AddItemButton({ website, kind, disabled, onFailed }: {
  website: Website;
  kind: WordPressItemKind;
  disabled: boolean;
  onFailed: (failure: Failure | null) => void;
}) {
  const [open, setOpen] = useState(false);
  const [source, setSource] = useState("");
  const [activate, setActivate] = useState(true);
  const url = isPackageUrl(source);
  const install = useAction(async () => {
    onFailed(null);
    // The dialog stays open with the error when the API refuses the request. It closes when the
    // API accepts the job, and the card shows a job that fails.
    const { job } = await installItem(website.id, kind, source, activate && !url);
    setOpen(false);
    setSource("");
    void job.then(
      (done) => done.state === "failed" && onFailed(done),
      (e: unknown) => onFailed(e instanceof ApiError ? e : new ApiError(e instanceof Error ? e.message : String(e))),
    );
  });
  const errors = install.error?.fields ?? {};
  const noun = kind === "plugin" ? "plugin" : "theme";
  return (
    <>
      <button type="button" className="btn btn-sm" disabled={disabled} onClick={() => setOpen(true)}>
        <Plus size={14} aria-hidden="true" /> Add {noun}
      </button>
      {open && (
        <Modal
          title={`Add a ${noun}`}
          onClose={() => setOpen(false)}
          footer={<>
            <button type="button" className="btn" onClick={() => setOpen(false)}>Cancel</button>
            <button type="submit" form={`add-${kind}`} className="btn btn-primary" disabled={install.busy || !source.trim()}>{install.busy ? "Starting…" : `Install ${noun}`}</button>
          </>}
        >
          <form id={`add-${kind}`} noValidate onSubmit={(e) => { e.preventDefault(); void install.run(); }}>
            <FormError error={install.error} shown={["source", "activate"]} />
            <Field
              label={kind === "plugin" ? "Plugin" : "Theme"}
              hint={<>The slug from WordPress.org, for example <code>{kind === "plugin" ? "contact-form-7" : "astra"}</code>, or the <code>https://</code> address of a ZIP file.</>}
              error={errors.source}
            >
              {(p) => <input {...p} className="input mono" value={source} onChange={(e) => setSource(e.target.value)} autoComplete="off" autoCapitalize="none" spellCheck={false} />}
            </Field>
            <label className="check" style={{ display: "flex", gap: 8, alignItems: "center", marginTop: 14 }}>
              <input type="checkbox" checked={activate && !url} disabled={url} onChange={(e) => setActivate(e.target.checked)} style={{ width: 18, height: 18, accentColor: "var(--primary)" }} />
              <span>Activate after the install</span>
            </label>
            <p className="muted small" style={{ marginTop: 10 }}>
              {url
                ? `A ${noun} from an address installs inactive. Activate it in the list after the install.`
                : `After the activation, the agent loads WordPress. If WordPress does not load, the agent ${kind === "plugin" ? "deactivates the plugin again" : "activates the previous theme again"}.`}
            </p>
          </form>
        </Modal>
      )}
    </>
  );
}

/** The users of the site from the last check, with a sign-in link and a new password for each one. */
export function UsersCard({ website, site, disabled }: { website: Website; site: WordPressSite; disabled: boolean }) {
  const load = useLoad(() => readUsers(website.id), [website.id, site.checkedAt]);
  const [password, setPassword] = useState<{ login: string; password: string } | null>(null);
  const reset = useJob(async (id: number, login: string) => {
    const r = await setUserPassword(website.id, id);
    setPassword({ login, password: r.password });
    return r.job;
  });
  const users = load.data?.data ?? [];
  return (
    <Card title="Users" actions={users.length > 0 && <span className="muted small">{users.length === 1 ? "1 user" : `${users.length} users`}</span>}>
      {!load.data ? (
        <div className="card-body">{load.error ? <FormError error={load.error} /> : <p className="muted">Loading…</p>}</div>
      ) : load.data.checkedAt === null ? (
        <div className="card-body"><p className="muted">The panel reads the users when it checks WordPress. Select Check for updates.</p></div>
      ) : (
        <>
          {(reset.error || reset.failed) && <div className="card-body"><FormError error={reset.error} /><FailedJob job={reset.failed} /></div>}
          <TableWrap>
            <table>
              <thead><tr><th scope="col">User</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
              <tbody>
                {users.map((u) => (
                  <tr key={u.id}>
                    <td><strong style={{ fontWeight: 500 }}>{u.displayName || u.login}</strong><span className="cell-sub"><code>{u.login}</code> · ID {u.id}</span></td>
                    <td style={{ wordBreak: "break-all" }}>{u.email}</td>
                    <td>{u.roles.map(roleName).join(", ") || <span className="muted">None</span>}</td>
                    <td className="cell-actions">
                      <div className="btn-group" style={{ justifyContent: "flex-end", flexWrap: "nowrap" }}>
                        <SignInButton website={website} userId={u.id} className="btn btn-sm" label="Sign in" ariaLabel={`Sign in as ${u.login}`} disabled={disabled} />
                        <ConfirmButton
                          className="btn btn-sm"
                          label={`New password for ${u.login}`}
                          danger={false}
                          disabled={disabled || reset.busy}
                          title={`Set a new password for ${u.login}?`}
                          confirm="Set new password"
                          onConfirm={() => reset.run(u.id, u.login)}
                          message={<p>The panel makes a new password and shows it one time. The old password stops working. WordPress does not send an email to the user.</p>}
                        >
                          New password
                        </ConfirmButton>
                      </div>
                    </td>
                  </tr>
                ))}
                {users.length === 0 && <tr><td colSpan={4} className="muted">No users.</td></tr>}
              </tbody>
            </table>
          </TableWrap>
          <div className="card-body"><p className="muted small">The list is from the last check, {relativeTime(load.data.checkedAt)}. The panel shows the first 500 users.</p></div>
        </>
      )}
      {password && (
        <Modal title="New password" onClose={() => setPassword(null)} footer={<button type="button" className="btn btn-primary" onClick={() => setPassword(null)}>Done</button>}>
          <p>The agent sets the new password for <code>{password.login}</code> now. <strong>Copy the password now.</strong> The panel shows it only once.</p>
          <p className="small" style={{ marginTop: 12 }}>Password</p>
          <CopyField value={password.password} label={`New password of ${password.login}`} />
        </Modal>
      )}
    </Card>
  );
}

const ROLES: Record<string, string> = {
  administrator: "Administrator",
  author: "Author",
  contributor: "Contributor",
  customer: "Customer",
  editor: "Editor",
  shop_manager: "Shop manager",
  subscriber: "Subscriber",
};

const roleName = (role: string) => ROLES[role] ?? role;

/** The debug mode of WordPress: WP_DEBUG in wp-config.php. */
export function DebugCard({ website, site, disabled }: { website: Website; site: WordPressSite; disabled: boolean }) {
  const change = useJob((on: boolean) => setDebug(website.id, on));
  const on = site.debug === true;
  return (
    <Card title="Debug mode" actions={site.debug === null ? <Status tone="neutral">Not known</Status> : on ? <Status tone="warning">On</Status> : <Status tone="neutral">Off</Status>}>
      <div className="card-body">
        <FormError error={change.error} />
        <FailedJob job={change.failed} />
        <div className="row" style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 12 }}>
          <span>Report all PHP errors</span>
          <Toggle checked={on} disabled={disabled || change.busy} label="Debug mode of WordPress" onChange={(v) => void change.run(v)} />
        </div>
        <p className="muted small" style={{ marginTop: 12 }}>
          With debug mode on, WordPress sends all PHP errors, warnings and notices to the log of the website. The visitors do not see them. Turn debug mode off when you are done, because the log gets large.
        </p>
      </div>
    </Card>
  );
}

/** The values in a text field: one on each line, or with commas or spaces between them. */
const valuesOf = (text: string) => text.split(/[\s,]+/).filter(Boolean);

/** The message of the API for the list of addresses. A message for one value starts with that value. */
function allowError(error: ApiError | null, values: string[]): string | undefined {
  const key = Object.keys(error?.fields ?? {}).find((k) => k.startsWith("wordpressAdmin"));
  if (!error || !key) return undefined;
  const value = values[Number(key.split(".")[2])];
  return value !== undefined ? `${value}: ${error.fields[key]}` : error.fields[key];
}

/** The IP addresses that open wp-admin and wp-login.php (the protection of the website in the edge proxy). */
export function AdminAccessCard({ website }: { website: Website }) {
  const load = useLoad(async () => {
    const [security, maintenance] = await Promise.all([readSecurity(website.id), readMaintenance(website.id)]);
    return { allow: security.wordpressAdmin.allow, yourAddress: maintenance.yourAddress };
  }, [website.id]);
  if (!load.data) {
    return (
      <Card title="WordPress admin access">
        <div className="card-body">{load.error ? <FormError error={load.error} /> : <p className="muted">Loading…</p>}</div>
      </Card>
    );
  }
  return <AdminAccessForm key={load.data.allow.join(",")} website={website} allow={load.data.allow} yourAddress={load.data.yourAddress} onSaved={(allow) => load.set({ ...load.data!, allow })} />;
}

function AdminAccessForm({ website, allow, yourAddress, onSaved }: { website: Website; allow: string[]; yourAddress: string; onSaved: (allow: string[]) => void }) {
  const [text, setText] = useState(allow.join("\n"));
  const values = valuesOf(text);
  const save = useAction((list: string[]) => setAdminAllow(website.id, list).then((s) => onSaved(s.wordpressAdmin.allow)));
  const mine = addressInList(values, yourAddress);
  // The panel saves the list at once, and a job applies it to the edge proxy. The card shows
  // that job while it runs, and its error when it fails, as the Security tab does.
  const last = useStore().jobs.find((j) => j.websiteId === website.id && j.title === SECURITY_JOB_TITLE);
  return (
    <Card title="WordPress admin access" actions={allow.length ? <Status tone="success">{allow.length === 1 ? "1 address" : `${allow.length} addresses`}</Status> : <Status tone="neutral">All addresses</Status>}>
      <form className="card-body" noValidate onSubmit={(e) => { e.preventDefault(); void save.run(values); }}>
        {last && (jobActive(last) || last.state === "failed") && <ul className="job-list" style={{ marginBottom: 12 }}><JobRow job={last} /></ul>}
        <FormError error={save.error} shown={Object.keys(save.error?.fields ?? {}).filter((k) => k.startsWith("wordpressAdmin"))} />
        <Field
          label="Allowed addresses"
          hint={<>Only these addresses open <code>/wp-admin</code> and <code>/wp-login.php</code>. One on each line, for example 203.0.113.7 or 203.0.113.0/24. Leave it empty for all addresses. {!mine && yourAddress && <button type="button" className="btn-link" style={{ padding: 0, minHeight: 0 }} onClick={() => setText([...values, yourAddress].join("\n"))}>Allow my address ({yourAddress})</button>}</>}
          error={allowError(save.error, values)}
        >
          {(p) => <textarea {...p} className="textarea" rows={3} value={text} onChange={(e) => setText(e.target.value)} spellCheck={false} autoCapitalize="none" />}
        </Field>
        <p className="muted small" style={{ marginTop: 10 }}>
          The edge proxy gives the status 403 to the other addresses. The pages of the site still use admin-ajax.php and admin-post.php. The sign-in links of the panel also need an allowed address. The visitors from other addresses cannot open the posts that have a password, because WordPress checks the password in wp-login.php.
        </p>
        {values.length > 0 && !mine && <p className="small" style={{ marginTop: 8 }}><Status tone="warning">Your address {yourAddress} is not in the list</Status></p>}
        <div className="btn-group" style={{ marginTop: 14 }}>
          <button type="submit" className="btn btn-primary" disabled={save.busy}>{save.busy ? "Saving…" : "Save"}</button>
          {allow.length > 0 && <button type="button" className="btn" disabled={save.busy} onClick={() => void save.run([])}>Allow all addresses</button>}
        </div>
      </form>
    </Card>
  );
}
