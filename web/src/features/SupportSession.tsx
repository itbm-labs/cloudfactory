import { useState } from "react";
import { useNavigate } from "react-router-dom";
import { useAction, useStore } from "../api/hooks";
import { endSupportSession, signInAs } from "../api/store";
import type { ManagedUser } from "../api/types";
import { ConfirmIdentityFields, NO_CONFIRMATION } from "../components/ConfirmIdentity";
import { Field, FormError, Modal } from "../components/ui";
import { clockTime } from "../lib/format";

/**
 * Sign in as a customer (docs/security.md#support-sessions): the staff member gives a reason,
 * the password and a code. The panel then shows what the user sees, for 60 minutes.
 */
export function SupportSessionDialog({ user, onClose }: { user: ManagedUser; onClose: () => void }) {
  const navigate = useNavigate();
  const [reason, setReason] = useState("");
  const [confirm, setConfirm] = useState(NO_CONFIRMATION);
  const start = useAction(signInAs);
  return (
    <Modal
      title={`Sign in as ${user.name}?`}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="support-session" className="btn btn-primary" disabled={start.busy}>Sign in as user</button></>}
    >
      <form id="support-session" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if ((await start.run(user.id, reason, confirm)).ok) navigate("/");
      }}>
        <FormError error={start.error} shown={["reason", "password", "totp"]} />
        <p>You see the panel as {user.email} for 60 minutes. You can change what this user can change, but not the password, the sign-in settings or the API tokens of the user.</p>
        <p className="muted small" style={{ marginTop: 8 }}>The user gets an email with your reason, and can end the session. The audit log of the customer shows each change.</p>
        <Field label="Reason" hint="The user sees this reason in the email." error={start.error?.fields.reason}>
          {(p) => <textarea {...p} className="input" rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />}
        </Field>
        <ConfirmIdentityFields value={confirm} onChange={setConfirm} error={start.error} reason="You will use the panel as a different user." />
      </form>
    </Modal>
  );
}

/** The banner of a support session, with the button to go back to the own account. */
export function SupportSessionBanner() {
  const navigate = useNavigate();
  const { user } = useStore().session;
  if (!user.supportSession) return null;
  return (
    <div className="alert alert-info support-banner" role="status">
      <p>
        <strong>Support session.</strong> You see the panel as {user.name} ({user.email}). The audit log of the customer shows each change.
        {user.supportSession.expiresAt && ` The session ends at ${clockTime(user.supportSession.expiresAt)}.`}
      </p>
      <button type="button" className="btn" onClick={() => { void endSupportSession(); navigate("/customers/users"); }}>Back to your account</button>
    </div>
  );
}
