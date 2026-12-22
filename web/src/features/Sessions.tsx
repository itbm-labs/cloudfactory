import { useAction, useLoad, useStore } from "../api/hooks";
import { listSessions, signOutOtherSessions, signOutSession } from "../api/sessions";
import { NotLoaded } from "../components/NotLoaded";
import { Card, ConfirmButton, FormError, TableWrap } from "../components/ui";
import { longDate, relativeTime } from "../lib/format";

/**
 * Session controls: the sign-in sessions of the user. Sign out a session that you do not know,
 * for example after the loss of a laptop.
 */
export function SessionsCard() {
  const sessions = useLoad(listSessions, []);
  const signOut = useAction(signOutSession);
  const others = useAction(signOutOtherSessions);
  const rows = sessions.data ?? [];
  // A support session cannot sign out the sessions of the user (docs/security.md#support-sessions).
  const support = Boolean(useStore().session.user.supportSession);
  return (
    <Card
      title="Sessions"
      actions={!support && rows.some((s) => !s.current) && (
        <ConfirmButton
          title="Sign out all other sessions?"
          message="The panel signs out all sessions except this one, and ends the support sessions that you started. Your API tokens stay."
          confirm="Sign out other sessions"
          onConfirm={async () => { if ((await others.run()).ok) sessions.reload(); }}
        >
          Sign out all other sessions
        </ConfirmButton>
      )}
    >
      <div className="card-body" style={{ paddingBottom: 12 }}>
        <p className="muted">Each sign-in makes a session. A session ends after 12 hours, or when you sign out. If you do not know a session, sign it out and change your password.</p>
        <FormError error={sessions.error ?? signOut.error ?? others.error} />
      </div>
      <TableWrap>
        <table aria-busy={sessions.loading}>
          <thead><tr><th scope="col">Device</th><th scope="col">Address</th><th scope="col">Signed in</th><th scope="col">Last used</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
            {rows.map((s) => (
              <tr key={s.id}>
                <td>{s.device}{s.support && <span className="cell-sub">Your provider signed in as you to help you.</span>}</td>
                <td className="mono">{s.ip ?? (s.support ? "Not shown" : "Unknown")}</td>
                <td>{longDate(s.createdAt)}</td>
                <td>{s.lastUsedAt ? relativeTime(s.lastUsedAt) : "Not used"}</td>
                <td className="cell-actions">
                  {s.current ? <span className="muted small nowrap">This session</span> : !support && (
                    <ConfirmButton
                      title={s.support ? "End this support session?" : "Sign out this session?"}
                      message={s.support ? "The panel ends the support session of your provider." : `The panel signs out ${s.device}${s.ip ? ` at ${s.ip}` : ""}.`}
                      confirm="Sign out"
                      onConfirm={async () => { if ((await signOut.run(s.id)).ok) sessions.reload(); }}
                    >
                      Sign out
                    </ConfirmButton>
                  )}
                </td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan={5} className="muted">{sessions.loading ? "Loading…" : sessions.error ? <NotLoaded /> : "No sessions."}</td></tr>}
          </tbody>
        </table>
      </TableWrap>
    </Card>
  );
}
