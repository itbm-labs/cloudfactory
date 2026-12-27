import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { useAction, useStore } from "../../api/hooks";
import { setSftp } from "../../api/store";
import type { SftpAccess, Website } from "../../api/types";
import { Card, ConfirmButton, Field, FormError, TableWrap, Toggle } from "../../components/ui";
import { jobActive } from "../../lib/labels";

function sftpUrl(sftp: SftpAccess) {
  return `sftp://${sftp.username}@${sftp.host}${sftp.port === 22 ? "" : `:${sftp.port}`}`;
}

/** The command that opens the SSH shell, for example "ssh -p 2222 acme_x7k2@web-1.example". */
function sshCommand(sftp: SftpAccess) {
  return `ssh ${sftp.port === 22 ? "" : `-p ${sftp.port} `}${sftp.username}@${sftp.host}`;
}

export function CopyField({ value, label }: { value: string; label: string }) {
  const [copied, setCopied] = useState(false);
  return (
    <div className="copy-field">
      <code aria-label={label}>{value}</code>
      <button
        type="button"
        className="btn"
        onClick={() => {
          void navigator.clipboard?.writeText(value);
          setCopied(true);
          setTimeout(() => setCopied(false), 1500);
        }}
      >
        {copied ? "Copied" : "Copy"}
      </button>
    </div>
  );
}

/** The SFTP card on the overview. It also shows the SSH command when the SSH shell is on. */
export function SshCard({ website }: { website: Website }) {
  const sftp = website.sftp;
  if (!sftp) return null;
  return (
    <Card title={sftp.enabled && sftp.shell ? "SFTP and SSH" : "SFTP"}>
      <div className="card-body">
        {sftp.enabled ? (
          <div className="copy-fields">
            <CopyField value={sftpUrl(sftp)} label="SFTP address" />
            {sftp.shell && <CopyField value={sshCommand(sftp)} label="SSH command" />}
          </div>
        ) : <p>SFTP is off.</p>}
        <p className="muted small" style={{ marginTop: 14 }}>
          {sftp.authorizedKeys.length} SSH {sftp.authorizedKeys.length === 1 ? "key" : "keys"}. Sign in with an SSH key. Passwords are not accepted. <Link to={`/websites/${website.id}/access`}>Manage SFTP and SSH</Link>
        </p>
      </div>
    </Card>
  );
}

/** The type, the comment and the SHA-256 fingerprint of an OpenSSH public key, as ssh-keygen -l shows it. */
function useKeyInfo(key: string) {
  const [type, blob, ...comment] = key.split(" ");
  const [fingerprint, setFingerprint] = useState("");
  useEffect(() => {
    let live = true;
    try {
      const bytes = Uint8Array.from(atob(blob), (c) => c.charCodeAt(0));
      void crypto.subtle?.digest("SHA-256", bytes).then((d) => {
        if (live) setFingerprint(`SHA256:${btoa(String.fromCharCode(...new Uint8Array(d))).replace(/=+$/, "")}`);
      });
    } catch {
      setFingerprint("");
    }
    return () => { live = false; };
  }, [blob]);
  return { type, comment: comment.join(" "), fingerprint };
}

function KeyRow({ value, onRemove, busy }: { value: string; onRemove: () => void; busy: boolean }) {
  const info = useKeyInfo(value);
  return (
    <tr>
      <td>{info.comment || <span className="muted">No comment</span>}<span className="cell-sub">{info.type}</span></td>
      <td><code style={{ wordBreak: "break-all" }}>{info.fingerprint || "…"}</code></td>
      <td className="cell-actions" style={{ width: 120 }}>
        <ConfirmButton className="btn btn-sm btn-danger" title="Remove this key?" confirm="Remove key" message={<p>This key cannot sign in after you remove it.</p>} onConfirm={onRemove} disabled={busy}>Remove</ConfirmButton>
      </td>
    </tr>
  );
}

/**
 * Spec section 10: the owner signs in with SFTP as the Unix user of the website, with an SSH
 * key. The server refuses passwords. With no SSH shell, it allows only SFTP, in the directory of
 * the website. With the SSH shell, a shell, commands such as rsync and Git, and SFTP run in the
 * container of the website (docs/security.md#the-ssh-shell).
 */
function SftpTab({ website, sftp }: { website: Website; sftp: SftpAccess }) {
  const state = useStore();
  const [key, setKey] = useState("");
  // The panel saves a change when the agent has applied it. Until then, a second change would
  // start from the old state. A change of the plan or of the image can also turn off the shell.
  const applying = state.jobs.some((j) => j.websiteId === website.id && jobActive(j) && j.action === "SetSftp");
  // Only the switch of the shell sends the shell. Thus SFTP can go on again when the plan or the
  // image no longer permits the shell: the API then turns off the shell.
  const action = useAction((next: Partial<Parameters<typeof setSftp>[1]>) => setSftp(website.id, { enabled: sftp.enabled, authorizedKeys: sftp.authorizedKeys, ...next }));
  // SFTP accepts keys only. The last key cannot go while SFTP is on.
  const lastKey = sftp.enabled && sftp.authorizedKeys.length === 1;
  const change = { ...action, busy: action.busy || applying };
  const keyError = change.error?.fields.key ?? Object.entries(change.error?.fields ?? {}).find(([k]) => k === "authorizedKeys" || k.startsWith("authorizedKeys."))?.[1];
  const addKey = async (e: React.FormEvent) => {
    e.preventDefault();
    if ((await change.run({ authorizedKeys: [...sftp.authorizedKeys, key] })).ok) setKey("");
  };
  return (
    <div className="grid-2">
      <div className="stack">
        <Card title="Connection">
          <div className="card-body">
            <FormError error={change.error && !keyError ? change.error : null} />
            {applying && <p className="alert alert-info" role="status" style={{ marginBottom: 12 }}>The server is applying the change. This takes some seconds.</p>}
            <div className="copy-fields">
              <CopyField value={sftpUrl(sftp)} label="SFTP address" />
              {sftp.enabled && sftp.shell && <CopyField value={sshCommand(sftp)} label="SSH command" />}
            </div>
            <table className="kv" style={{ marginTop: 14 }}>
              <tbody>
                <tr><th scope="row">Host</th><td><code>{sftp.host}</code></td></tr>
                <tr><th scope="row">Port</th><td><code>{sftp.port}</code></td></tr>
                <tr><th scope="row">User name</th><td><code>{sftp.username}</code></td></tr>
                <tr><th scope="row">Directory</th><td>The files of the website. The web server serves <code>{website.runtime.documentRoot === "." ? "/" : `/${website.runtime.documentRoot ?? "public"}`}</code>.</td></tr>
              </tbody>
            </table>
            <div style={{ marginTop: 16 }} className="section-gap">
              <Toggle checked={sftp.enabled} label="SFTP" disabled={change.busy || (!sftp.enabled && sftp.authorizedKeys.length === 0)} onChange={(v) => void change.run({ enabled: v })}>
                SFTP: {sftp.enabled ? "on" : "off"}.{sftp.shell ? "" : " Only SFTP is allowed. There is no shell."}
              </Toggle>
              <p className="muted small" style={{ marginTop: 8 }}>{sftp.authorizedKeys.length === 0 ? "Add an SSH key, then turn on SFTP." : "Sign in with one of the SSH keys. The server does not accept passwords."}</p>
            </div>
            <div style={{ marginTop: 16 }}>
              {/* While SFTP is off, the user can turn off the shell, but not turn it on. */}
              <Toggle checked={sftp.shell} label="SSH shell" disabled={change.busy || (!sftp.enabled && !sftp.shell)} onChange={(v) => void change.run({ shell: v })}>
                SSH shell: {sftp.shell ? "on" : "off"}. A shell, commands such as rsync, Git, Composer and WP-CLI, and SFTP run in the container of the website. The command log keeps the command line of each SSH session and the commands typed in a terminal.
              </Toggle>
              <p className="muted small" style={{ marginTop: 8 }}>{shellHint(sftp)}</p>
            </div>
          </div>
        </Card>
      </div>
      <div className="stack">
        <Card title="SSH keys">
          <TableWrap>
            <table>
              <thead><tr><th scope="col">Key</th><th scope="col">Fingerprint</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
              <tbody>
                {sftp.authorizedKeys.map((k) => <KeyRow key={k} value={k} busy={change.busy || lastKey} onRemove={() => void change.run({ authorizedKeys: sftp.authorizedKeys.filter((x) => x !== k) })} />)}
                {sftp.authorizedKeys.length === 0 && <tr><td colSpan={3} className="muted">No SSH keys.</td></tr>}
              </tbody>
            </table>
          </TableWrap>
          <form className="card-body" style={{ paddingTop: 16 }} noValidate onSubmit={addKey}>
            {lastKey && <p className="muted small" style={{ marginBottom: 12 }}>To remove the last key, turn off SFTP first.</p>}
            <Field label="Public key" hint="Up to 20 keys. The comment at the end of the key names it in this list." error={keyError}>
              {(p) => <textarea {...p} className="textarea mono" rows={3} value={key} onChange={(e) => setKey(e.target.value)} placeholder="ssh-ed25519 AAAA… me@laptop" spellCheck={false} />}
            </Field>
            <button type="submit" className="btn btn-primary" style={{ marginTop: 12 }} disabled={change.busy || !key.trim() || sftp.authorizedKeys.length >= 20}>Add key</button>
          </form>
        </Card>
      </div>
    </div>
  );
}

/** The hint under the switch of the SSH shell. */
function shellHint(sftp: SftpAccess): string {
  if (sftp.enabled) return "The website must run for SSH, and for SFTP while the shell is on.";
  return sftp.shell ? "The SSH shell has no effect while SFTP is off." : "The SSH shell uses the SSH keys of SFTP. Turn on SFTP first.";
}

/** SFTP access (FR-801) and the SSH shell (docs/security.md#the-ssh-shell). */
export function AccessTab({ website }: { website: Website }) {
  if (!website.sftp) return <p className="muted">The server of this website does not report its SFTP access.</p>;
  return <SftpTab website={website} sftp={website.sftp} />;
}
