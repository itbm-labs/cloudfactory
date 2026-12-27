import { useEffect, useId } from "react";
import { Link } from "react-router-dom";
import { useLoad, useStore } from "../api/hooks";
import { listSecretAccounts, type SecretManagerKind, type SecretRef, type SecretRefInput } from "../api/secrets";
import type { ApiError } from "../api/store";
import type { State } from "../api/types";
import { Field, FormError } from "../components/ui";

/**
 * The parts of the forms that add an environment variable or a build secret whose value is in
 * a secret manager (docs/secret-managers.md): the Runtime tab and the Deploys tab of a website,
 * and the shared variables of the projects. The API gives where each value is, never a value.
 */

/** The names of the kinds of secret managers, for the lists. */
export const SECRET_KIND_NAMES: Record<SecretManagerKind, string> = {
  doppler: "Doppler",
  infisical: "Infisical",
  vault: "HashiCorp Vault",
};

/** The source of the value in a form: a value that the user types, or a secret manager. */
export type ValueSource = "value" | "secret";

export const EMPTY_REF: SecretRefInput = { accountId: "", path: "", key: "" };

/**
 * True when the user can add and remove references. A member with a list of websites cannot,
 * because a reference can read each secret that its account can read.
 */
export function canChangeSecretRefs(state: State): boolean {
  const user = state.session.user;
  return !user.limitedWebsites && user.scopes.includes("websites:write");
}

/** Where the value of a reference is: the account, the path and the key. An empty path is the default of the account. */
function refLocation(ref: SecretRef): string {
  return [ref.accountName ?? "a removed account", ref.path ? `path ${ref.path}` : "", `key ${ref.key}`].filter(Boolean).join(", ");
}

/** The name of a reference and where its value is. */
export function SecretRefName({ secretRef }: { secretRef: SecretRef }) {
  return (
    <span>
      <code>{secretRef.name}</code> <span className="muted">from {refLocation(secretRef)}</span>
    </span>
  );
}

/**
 * The variables and the references of one owner in one list, in the order of the names. A name
 * has a value or a reference. Until both lists load again after a change, the reference shows.
 */
export function mergeRefs(names: string[], refs: SecretRef[]): { name: string; secretRef?: SecretRef }[] {
  const referenced = new Set(refs.map((r) => r.name));
  return [...names.filter((n) => !referenced.has(n)).map((name) => ({ name })), ...refs.map((r) => ({ name: r.name, secretRef: r }))]
    .sort((a, b) => (a.name < b.name ? -1 : a.name > b.name ? 1 : 0));
}

/** The changes for the API: a reference with the path and the key with no spaces at the ends. */
export function refChange(name: string, ref: SecretRefInput): Record<string, SecretRefInput> {
  return { [name]: { accountId: ref.accountId, path: ref.path.trim(), key: ref.key.trim() } };
}

/** True when the form has all the parts of a reference. Some kinds accept an empty path. */
export const refComplete = (ref: SecretRefInput) => ref.accountId !== "" && ref.key.trim() !== "";

/**
 * The messages of a change of references for the fields of the form. "name" also has the
 * message of the total of the variables.
 */
export function refErrors(error: ApiError | null) {
  const entries = Object.entries(error?.fields ?? {}).filter(([k]) => k === "references" || k.startsWith("references."));
  const part = (end: string) => entries.find(([k]) => k.endsWith(`.${end}`))?.[1];
  return {
    name: entries.find(([k]) => !/\.(accountId|path|key)$/.test(k))?.[1],
    accountId: part("accountId"),
    path: part("path"),
    key: part("key"),
    /** The fields that the form shows next to their inputs. */
    shown: entries.map(([k]) => k),
  };
}

/** The choice between a value that the user types and a secret manager. */
export function SourceChoice({ source, onChange }: { source: ValueSource; onChange: (source: ValueSource) => void }) {
  const group = useId();
  return (
    <fieldset className="checkbox-list" style={{ marginBottom: 6 }}>
      <legend>Source of the value</legend>
      <label className="check"><input type="radio" name={group} checked={source === "value"} onChange={() => onChange("value")} />Type the value</label>
      <label className="check"><input type="radio" name={group} checked={source === "secret"} onChange={() => onChange("secret")} />From a secret manager</label>
    </fieldset>
  );
}

/**
 * The account, the path and the key of a reference. The list has only the accounts of the
 * customer: a website uses only an account of its own customer.
 */
export function SecretRefFields({ customerId, value, onChange, error }: { customerId: string; value: SecretRefInput; onChange: (value: SecretRefInput) => void; error: ApiError | null }) {
  const state = useStore();
  const list = useLoad(listSecretAccounts, []);
  const accounts = (list.data?.accounts ?? []).filter((a) => a.customerId === customerId);
  const accountId = accounts.some((a) => a.id === value.accountId) ? value.accountId : accounts[0]?.id ?? "";
  // The form starts with the first account of the customer.
  useEffect(() => {
    if (!list.data) return;
    if (accountId !== value.accountId) onChange({ ...value, accountId });
  });
  const kind = list.data?.kinds.find((k) => k.id === accounts.find((a) => a.id === accountId)?.kind);
  const errors = refErrors(error);

  if (!list.data) {
    return list.error ? <FormError error={list.error} /> : <p className="muted" role="status">Loading the secret manager accounts…</p>;
  }
  if (accounts.length === 0) {
    // An administrator has no account page: the card of the accounts is on the projects page.
    const admin = state.session.user.role === "administrator";
    return <p className="hint" style={{ marginTop: 10 }}>The customer has no secret manager account. Add an account in the card Secret managers on the <Link to={admin ? "/projects" : "/account"}>{admin ? "Projects" : "My account"}</Link> page.</p>;
  }
  return (
    <div className="form-row" style={{ marginTop: 10 }}>
      <Field label="Account" error={errors.accountId}>
        {(p) => (
          <select {...p} className="select" style={{ minWidth: 0 }} value={accountId} onChange={(e) => onChange({ ...value, accountId: e.target.value })}>
            {accounts.map((a) => <option key={a.id} value={a.id}>{a.name} ({SECRET_KIND_NAMES[a.kind]})</option>)}
          </select>
        )}
      </Field>
      <Field label="Path" hint={kind?.path} error={errors.path}>
        {(p) => <input {...p} className="input mono" value={value.path} onChange={(e) => onChange({ ...value, path: e.target.value })} spellCheck={false} autoCapitalize="none" autoComplete="off" />}
      </Field>
      <Field label="Key" hint={kind?.key} error={errors.key}>
        {(p) => <input {...p} className="input mono" value={value.key} onChange={(e) => onChange({ ...value, key: e.target.value })} spellCheck={false} autoCapitalize="none" autoComplete="off" />}
      </Field>
    </div>
  );
}
