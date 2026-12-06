import { useEffect, useState } from "react";
import { useAction, useLoad, useStore } from "../api/hooks";
import {
  addLogForwarder, forwarderHost, listLogForwarders, LOG_SOURCES, removeLogForwarder, setLogForwarder, testLogForwarder,
  type LogForwarder, type LogForwarderCredentials, type LogForwarderInput, type LogForwarderKind, type LogSource,
} from "../api/logForwarders";
import type { Website } from "../api/types";
import { Card, Empty, Field, FormError, Modal, RowMenu, Status, TableWrap, Toggle } from "../components/ui";
import { count, relativeTime } from "../lib/format";

export const KIND: Record<LogForwarderKind, { label: string; help: string; placeholder: string }> = {
  syslog: {
    label: "Syslog over TLS",
    help: "A syslog server that receives RFC 5424 messages over TLS (RFC 5425), for example Papertrail. Enter the host and the port. The agent uses no client certificate.",
    placeholder: "syslog+tls://logs.example.com:6514",
  },
  loki: {
    label: "Grafana Loki",
    help: "The push API of Grafana Loki or Grafana Cloud Logs. Each entry has the labels website, source and server.",
    placeholder: "https://logs-prod-012.grafana.net/loki/api/v1/push",
  },
  http: {
    label: "HTTP (NDJSON)",
    help: "An HTTPS address that accepts one JSON object on each line with POST, for example Axiom or Better Stack. The credential is one header.",
    placeholder: "https://api.axiom.co/v1/datasets/web/ingest",
  },
};

export const SOURCE: Record<LogSource, string> = {
  access: "Requests",
  output: "Output",
  error: "Errors",
};

type LokiAuth = "basic" | "token" | "none";

/** The panel loads the forwarders again after this time, so the state from the agent stays current. */
const RELOAD_MS = 30_000;

/** The state of a forwarder: on or off, and what the agent sent since its last start. */
function StateCell({ f }: { f: LogForwarder }) {
  if (!f.enabled) return <Status tone="neutral">Off</Status>;
  if (!f.state) return <><Status tone="info">On</Status><span className="cell-sub">The server did not give the state.</span></>;
  return (
    <>
      <Status tone={f.state.lastError ? "warning" : "success"}>{f.state.lastError ? "Failing" : "On"}</Status>
      <span className="cell-sub">{count(f.state.sent)} sent{f.state.dropped > 0 ? ` · ${count(f.state.dropped)} dropped` : ""}</span>
      {f.state.lastError && <span className="cell-sub text-danger">{f.state.lastError}</span>}
    </>
  );
}

/** The form to add a forwarder or to change a forwarder. */
function ForwarderForm({ website, forwarder, onClose, onSaved }: { website: Website; forwarder: LogForwarder | null; onClose: () => void; onSaved: () => void }) {
  const [kind, setKind] = useState<LogForwarderKind>(forwarder?.kind ?? "loki");
  const [name, setName] = useState(forwarder?.name ?? "");
  const [url, setUrl] = useState(forwarder?.url ?? "");
  const [sources, setSources] = useState<LogSource[]>(forwarder?.sources ?? ["access", "output", "error"]);
  const [enabled, setEnabled] = useState(forwarder?.enabled ?? true);
  // A change keeps the credentials, unless the user changes them, the kind or the host. The
  // panel does not send the credentials to a different host: the user enters them again.
  const [changeCredentials, setChangeCredentials] = useState(!forwarder?.hasCredentials);
  const [auth, setAuth] = useState<LokiAuth>("basic");
  const [c, setC] = useState<LogForwarderCredentials>({});
  const setCred = (key: keyof LogForwarderCredentials, value: string) => setC((x) => ({ ...x, [key]: value }));
  const newHost = !!forwarder?.hasCredentials && kind === forwarder.kind && forwarderHost(url.trim()).toLowerCase() !== forwarderHost(forwarder.url).toLowerCase();
  const credentialsChange = changeCredentials || kind !== forwarder?.kind || newHost;

  const save = useAction(async () => {
    const credentials: LogForwarderCredentials = {};
    if (kind === "loki" && auth === "basic") Object.assign(credentials, { username: c.username, password: c.password });
    if (kind === "loki" && auth === "token") credentials.token = c.token;
    if (kind === "loki" && c.tenant?.trim()) credentials.tenant = c.tenant.trim();
    if (kind === "http" && (c.headerName?.trim() || c.headerValue)) Object.assign(credentials, { headerName: c.headerName?.trim(), headerValue: c.headerValue });
    const body: LogForwarderInput = { kind, name: name.trim(), url: url.trim(), sources, enabled };
    if (credentialsChange) body.credentials = Object.values(credentials).some((v) => v) ? credentials : null;
    if (forwarder) await setLogForwarder(website.id, forwarder.id, body);
    else await addLogForwarder(website.id, body);
    onSaved();
  });
  const f = save.error?.fields ?? {};
  const credentialError = f.credentials ?? f["credentials.username"] ?? f["credentials.password"] ?? f["credentials.token"] ?? f["credentials.tenant"] ?? f["credentials.headerName"] ?? f["credentials.headerValue"];
  const FIELDS = ["kind", "name", "url", "sources", "sources.0", "sources.1", "sources.2", "credentials", "credentials.username", "credentials.password", "credentials.token", "credentials.tenant", "credentials.headerName", "credentials.headerValue"];
  const secret = { className: "input mono", type: "password", autoComplete: "new-password", spellCheck: false, autoCapitalize: "none" } as const;
  return (
    <Modal
      wide
      title={forwarder ? "Change the log forwarder" : "Add a log forwarder"}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="log-forwarder" className="btn btn-primary" disabled={save.busy}>{save.busy ? "Saving…" : forwarder ? "Save" : "Add forwarder"}</button></>}
    >
      <form id="log-forwarder" noValidate onSubmit={(e) => { e.preventDefault(); void save.run(); }}>
        <FormError error={save.error} shown={FIELDS} />
        <div className="form-grid">
          <Field label="Kind" hint={KIND[kind].help} error={f.kind}>
            {(p) => (
              <select {...p} className="select" value={kind} onChange={(e) => setKind(e.target.value as LogForwarderKind)}>
                {(Object.keys(KIND) as LogForwarderKind[]).map((k) => <option key={k} value={k}>{KIND[k].label}</option>)}
              </select>
            )}
          </Field>
          <Field label="Name" hint="A name for you, for example the name of the service." error={f.name}>
            {(p) => <input {...p} className="input" value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />}
          </Field>
        </div>
        <div style={{ marginTop: 14 }}>
          <Field label="Address" hint="The host is a DNS name or a public IP address. The agent connects only to public addresses." error={f.url}>
            {(p) => <input {...p} className="input mono" value={url} maxLength={500} placeholder={KIND[kind].placeholder} onChange={(e) => setUrl(e.target.value)} spellCheck={false} autoCapitalize="none" />}
          </Field>
        </div>
        {kind !== "syslog" && (
          <fieldset className="form-section">
            <legend>Credentials</legend>
            {newHost && <p className="hint">The address has a different host. Enter the credentials for the new host.</p>}
            {forwarder?.hasCredentials && kind === forwarder.kind && !newHost && (
              <label className="check" style={{ marginBottom: credentialsChange ? 12 : 0 }}>
                <input type="checkbox" checked={changeCredentials} onChange={(e) => setChangeCredentials(e.target.checked)} />
                Change the credentials. The panel does not show the credentials that it has.
              </label>
            )}
            {credentialsChange && kind === "loki" && (
              <div className="form-grid">
                <Field label="Authentication">
                  {(p) => (
                    <select {...p} className="select" value={auth} onChange={(e) => setAuth(e.target.value as LokiAuth)}>
                      <option value="basic">User name and password</option>
                      <option value="token">Bearer token</option>
                      <option value="none">None</option>
                    </select>
                  )}
                </Field>
                {auth === "basic" && (
                  <>
                    <Field label="User name" hint="For Grafana Cloud, the user number of the Loki instance." error={f["credentials.username"]}>
                      {(p) => <input {...p} className="input mono" value={c.username ?? ""} onChange={(e) => setCred("username", e.target.value)} autoComplete="off" spellCheck={false} autoCapitalize="none" />}
                    </Field>
                    <Field label="Password" hint="For Grafana Cloud, an access policy token with the scope logs:write." error={f["credentials.password"]}>
                      {(p) => <input {...p} {...secret} value={c.password ?? ""} onChange={(e) => setCred("password", e.target.value)} />}
                    </Field>
                  </>
                )}
                {auth === "token" && (
                  <Field label="Token" error={f["credentials.token"]}>
                    {(p) => <input {...p} {...secret} value={c.token ?? ""} onChange={(e) => setCred("token", e.target.value)} />}
                  </Field>
                )}
                <Field label="Tenant" hint="Optional. The agent sends it in the header X-Scope-OrgID." error={f["credentials.tenant"]}>
                  {(p) => <input {...p} className="input mono" value={c.tenant ?? ""} onChange={(e) => setCred("tenant", e.target.value)} spellCheck={false} autoCapitalize="none" />}
                </Field>
              </div>
            )}
            {credentialsChange && kind === "http" && (
              <div className="form-grid">
                <Field label="Header name" hint="Optional. For example Authorization." error={f["credentials.headerName"]}>
                  {(p) => <input {...p} className="input mono" value={c.headerName ?? ""} maxLength={64} onChange={(e) => setCred("headerName", e.target.value)} spellCheck={false} autoCapitalize="none" />}
                </Field>
                <Field label="Header value" hint="For example Bearer and the token of the service." error={f["credentials.headerValue"]}>
                  {(p) => <input {...p} {...secret} value={c.headerValue ?? ""} onChange={(e) => setCred("headerValue", e.target.value)} />}
                </Field>
              </div>
            )}
            {credentialError && !f["credentials.username"] && !f["credentials.password"] && !f["credentials.token"] && !f["credentials.tenant"] && !f["credentials.headerName"] && !f["credentials.headerValue"] && (
              <p className="text-danger small" role="alert" style={{ marginTop: 8 }}>{credentialError}</p>
            )}
          </fieldset>
        )}
        {kind === "syslog" && f.credentials && <p className="text-danger small" role="alert" style={{ marginTop: 14 }}>{f.credentials}</p>}
        <fieldset className="checkbox-list" style={{ marginTop: 14 }}>
          <legend>Logs to send</legend>
          {LOG_SOURCES.map((s) => (
            <label className="check" key={s}>
              <input type="checkbox" checked={sources.includes(s)} onChange={(e) => setSources(e.target.checked ? LOG_SOURCES.filter((x) => x === s || sources.includes(x)) : sources.filter((x) => x !== s))} />
              {SOURCE[s]}
            </label>
          ))}
          {(f.sources ?? f["sources.0"]) && <p className="text-danger small" role="alert" style={{ gridColumn: "1 / -1" }}>{f.sources ?? f["sources.0"]}</p>}
        </fieldset>
        <div style={{ marginTop: 16 }}>
          <Toggle checked={enabled} label="The forwarder is on" onChange={setEnabled}>The forwarder is on</Toggle>
        </div>
      </form>
    </Modal>
  );
}

/**
 * Log forwarding: the agent sends the requests, the output and the errors of the website to a
 * service of the customer. Users that can only read see the forwarders with no actions.
 */
export function LogForwarders({ website }: { website: Website }) {
  const id = website.id;
  const canChange = useStore().session.user.scopes.includes("websites:write");
  const list = useLoad(() => listLogForwarders(id), [id]);
  const forwarders = list.data?.forwarders ?? [];
  const sending = forwarders.some((f) => f.enabled);
  const reload = list.reload;
  useEffect(() => {
    if (!sending) return;
    const timer = window.setInterval(reload, RELOAD_MS);
    return () => window.clearInterval(timer);
  }, [reload, sending]);
  const limit = list.data?.limit ?? 0;
  const [form, setForm] = useState<{ forwarder: LogForwarder | null } | null>(null);
  const [removing, setRemoving] = useState<LogForwarder | null>(null);
  const [tested, setTested] = useState<{ name: string; error: string | null } | null>(null);

  const test = useAction(async (f: LogForwarder) => {
    setTested(null);
    try {
      await testLogForwarder(id, f.id);
      setTested({ name: f.name, error: null });
    } catch (e) {
      setTested({ name: f.name, error: (e as Error).message });
    }
  });
  const toggle = useAction((f: LogForwarder) => setLogForwarder(id, f.id, { enabled: !f.enabled }).then(list.reload));
  const remove = useAction(async (f: LogForwarder) => {
    await removeLogForwarder(id, f.id);
    setRemoving(null);
    list.reload();
  });
  const full = list.data !== undefined && forwarders.length >= limit;
  const limitText = limit === 0
    ? "The plan of this website does not include log forwarding."
    : `The plan of this website permits ${limit} log ${limit === 1 ? "forwarder" : "forwarders"}. Remove one to add a different one.`;
  const add = canChange && <button type="button" className="btn" disabled={full} onClick={() => setForm({ forwarder: null })}>Add forwarder</button>;
  const error = list.error ?? toggle.error ?? remove.error;

  return (
    <Card title="Forwarding" actions={forwarders.length > 0 ? add : undefined}>
      {list.data !== undefined && forwarders.length === 0 ? (
        <div className="card-body">
          <Empty title="No log forwarders">
            <p>The server can send the requests, the output and the errors of this website to your syslog server, to Grafana Loki or to an HTTP log intake.</p>
            <FormError error={list.error} />
            {full && <p className="muted small">{limitText}</p>}
            {add && <div className="btn-group" style={{ justifyContent: "center", marginTop: 14 }}>{add}</div>}
          </Empty>
        </div>
      ) : (
        <>
          {(error || tested) && (
            <div className="card-body stack" style={{ paddingBottom: 0 }}>
              <FormError error={error} />
              {tested && (
                <div className={`alert ${tested.error ? "alert-danger" : "alert-success"}`} role="status">
                  <p>{tested.error ? tested.error : <>The destination of {tested.name} accepted the test entry.</>}</p>
                  <button type="button" className="btn btn-sm" onClick={() => setTested(null)}>Close</button>
                </div>
              )}
            </div>
          )}
          <TableWrap>
            <table aria-busy={list.loading}>
              <thead><tr><th scope="col">Destination</th><th scope="col">Logs</th><th scope="col">State</th><th scope="col">Last sent</th>{canChange && <th scope="col"><span className="visually-hidden">Actions</span></th>}</tr></thead>
              <tbody>
                {forwarders.map((f) => (
                  <tr key={f.id}>
                    <td>{f.name}<span className="cell-sub">{KIND[f.kind].label} · <span className="mono">{forwarderHost(f.url)}</span></span></td>
                    <td>{f.sources.map((s) => SOURCE[s]).join(", ")}</td>
                    <td><StateCell f={f} /></td>
                    <td className="nowrap">{!f.state ? <span className="muted">—</span> : f.state.lastSentAt ? relativeTime(f.state.lastSentAt) : <span className="muted">Not yet</span>}</td>
                    {canChange && (
                      <td>
                        <RowMenu label={`Actions for ${f.name}`} actions={[
                          { label: test.busy ? "Sending…" : "Send test entry", disabled: test.busy, onSelect: () => void test.run(f) },
                          { label: "Edit", onSelect: () => setForm({ forwarder: f }) },
                          { label: f.enabled ? "Turn off" : "Turn on", disabled: toggle.busy, onSelect: () => void toggle.run(f) },
                          { label: "Remove", danger: true, onSelect: () => setRemoving(f) },
                        ]} />
                      </td>
                    )}
                  </tr>
                ))}
                {forwarders.length === 0 && <tr><td colSpan={canChange ? 5 : 4} className="muted">{list.loading ? "Loading…" : "The panel cannot load the log forwarders."}</td></tr>}
              </tbody>
            </table>
          </TableWrap>
          <p className="card-body muted small" style={{ paddingTop: 12 }}>
            The server sends new entries within a few seconds. When a destination is slow or does not answer, the server keeps up to 10,000 entries (4 MiB) for it and tries again. Then it drops the new entries and counts them. The counts start again when the agent of the server starts.{full ? ` ${limitText}` : ""}
          </p>
        </>
      )}
      {form && <ForwarderForm website={website} forwarder={form.forwarder} onClose={() => setForm(null)} onSaved={() => { setForm(null); list.reload(); }} />}
      {removing && (
        <Modal
          title="Remove this log forwarder?"
          onClose={() => setRemoving(null)}
          footer={<><button type="button" className="btn" onClick={() => setRemoving(null)}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={remove.busy} onClick={() => void remove.run(removing)}>Remove</button></>}
        >
          <p>The server stops sending the logs of this website to <strong>{removing.name}</strong> (<code>{forwarderHost(removing.url)}</code>). The entries that the destination has stay there.</p>
          <FormError error={remove.error} />
        </Modal>
      )}
    </Card>
  );
}
