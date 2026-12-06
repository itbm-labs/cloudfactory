import { useState } from "react";
import { Link } from "react-router-dom";
import { useAction } from "../api/hooks";
import { turnOnStorage } from "../api/storage";
import type { Server, ServerStorage } from "../api/types";
import { Card, Field, FormError, Status, type Tone } from "../components/ui";

const STORAGE_SERVER_STATUS: Record<ServerStorage["status"], { label: string; tone: Tone }> = {
  starting: { label: "Starting", tone: "info" },
  running: { label: "Running", tone: "success" },
  failed: { label: "Failed", tone: "danger" },
};

/**
 * S3-compatible storage on a server (docs/storage.md). An administrator turns it on with the
 * host name of the S3 endpoint: the server gets the storage role, and its edge proxy gets a
 * TLS certificate for the name and sends the S3 requests to the storage instances.
 */
export function StorageServerCard({ server, busy }: { server: Server; busy: boolean }) {
  const storage = server.storage;
  const [hostname, setHostname] = useState(storage?.hostname ?? "");
  const save = useAction(turnOnStorage);
  const on = server.roles.includes("storage");
  // A server without the role keeps the host name of an earlier setup, but storage is off.
  const active = on && storage ? storage : undefined;
  const status = active ? STORAGE_SERVER_STATUS[active.status] : undefined;
  const locked = !!active && active.instances > 0;
  const same = !!active && hostname.trim().toLowerCase() === active.hostname && active.status === "running";
  return (
    <Card title="Storage" actions={status && <Status tone={status.tone}>{status.label}</Status>}>
      <div className="card-body">
        {active
          ? <p>The S3 endpoint of this server is <code>https://{active.hostname}</code>. It has {active.instances} {active.instances === 1 ? "storage instance" : "storage instances"}. <Link to="/storage">Go to the storage instances</Link>.</p>
          : <p>{on ? "This server has the storage role, but no S3 endpoint." : "Storage is off on this server."} Turn it on to give the customers S3-compatible storage for their websites. Each customer then gets its own SeaweedFS process on this server, in its own sandbox and with its own limits.</p>}
        {active?.status === "failed" && <p className="text-danger" style={{ marginTop: 8 }}>The last job of the storage failed. Look at the jobs of the server, correct the cause, and save the host name again.</p>}
        <FormError error={save.error} shown={["hostname"]} />
        <form className="inline-form" style={{ marginTop: 14 }} noValidate onSubmit={(e) => { e.preventDefault(); void save.run(server, hostname); }}>
          <Field
            label="Host name of the S3 endpoint"
            hint={locked ? "The websites use this name. Remove the storage instances before you change it." : "The S3 clients connect to this name, and the server gets a TLS certificate for it. The name needs an A or AAAA record with the address of this server."}
            error={save.error?.fields.hostname}
          >
            {(p) => <input {...p} className="input" value={hostname} onChange={(e) => setHostname(e.target.value)} autoCapitalize="none" spellCheck={false} disabled={locked && active?.status === "running"} placeholder={`s3.${server.name}.example.net`} />}
          </Field>
          <div className="field"><span className="label" aria-hidden="true">&nbsp;</span><button type="submit" className="btn" disabled={busy || save.busy || !hostname.trim() || same}>{active ? "Save" : "Turn on storage"}</button></div>
        </form>
      </div>
    </Card>
  );
}
