import { useEffect, useState } from "react";
import { useAction, useLoad } from "../api/hooks";
import { getSecurityPolicy, saveSecurityPolicy } from "../api/sessions";
import { ConfirmIdentityFields, NO_CONFIRMATION } from "../components/ConfirmIdentity";
import { Card, Field, FormError, Status } from "../components/ui";

const lines = (text: string) => text.split(/[\n,]/).map((l) => l.trim()).filter(Boolean);

/**
 * Session controls of the panel: the networks that administrators use the panel from, and the
 * domain names that nobody can add (docs/security.md#session-controls).
 */
export function SecurityPolicySettings() {
  const policy = useLoad(getSecurityPolicy, []);
  const save = useAction(saveSecurityPolicy);
  const [networks, setNetworks] = useState("");
  const [domains, setDomains] = useState("");
  const [confirm, setConfirm] = useState(NO_CONFIRMATION);
  const [saved, setSaved] = useState(false);
  useEffect(() => {
    if (!policy.data) return;
    setNetworks(policy.data.administratorNetworks.join("\n"));
    setDomains(policy.data.blockedDomains.join("\n"));
  }, [policy.data]);
  const networksChanged = policy.data !== undefined && lines(networks).join("\n") !== policy.data.administratorNetworks.join("\n");
  const error = save.error ?? policy.error;
  const fieldError = (prefix: string) => Object.entries(error?.fields ?? {}).find(([k]) => k === prefix || k.startsWith(`${prefix}.`))?.[1];
  return (
    <Card title="Session controls">
      <form className="card-body" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if (!policy.data) return;
        setSaved(false);
        const r = await save.run({ administratorNetworks: lines(networks), blockedDomains: lines(domains) }, networksChanged ? confirm : undefined);
        if (!r.ok) return;
        policy.set(r.value);
        setConfirm(NO_CONFIRMATION);
        setSaved(true);
      }}>
        <FormError error={error} shown={["administratorNetworks", "blockedDomains", "password", "totp"]} />
        <Field
          label="Administrator networks"
          hint={<>One IP address or network on each line, for example 203.0.113.0/24. Administrators use the panel only from these networks, with a session or an API token. Leave it empty to allow all networks. Your address is <code>{policy.data?.yourAddress ?? "…"}</code>. If no administrator can sign in, run <code>cf-agent panel unlock EMAIL --address IP</code> on the panel server.</>}
          error={fieldError("administratorNetworks")}
        >
          {(p) => <textarea {...p} className="input mono" rows={4} disabled={!policy.data} value={networks} onChange={(e) => setNetworks(e.target.value)} />}
        </Field>
        <Field
          label="Blocked domain names"
          hint="One domain name on each line. Nobody, administrators included, can add these names or their sub-domains as a website domain, a DNS zone or a mail domain. The domains and the certificates that customers have now stay."
          error={fieldError("blockedDomains")}
        >
          {(p) => <textarea {...p} className="input mono" rows={4} disabled={!policy.data} value={domains} onChange={(e) => setDomains(e.target.value)} />}
        </Field>
        {networksChanged && <ConfirmIdentityFields value={confirm} onChange={setConfirm} error={save.error} reason="This changes where administrators can sign in from." />}
        <div style={{ display: "flex", alignItems: "center", gap: 12, marginTop: 12 }}>
          <button type="submit" className="btn btn-primary" disabled={save.busy || policy.loading || !policy.data}>Save</button>
          {saved && <span role="status"><Status tone="success">Saved</Status></span>}
        </div>
      </form>
    </Card>
  );
}
