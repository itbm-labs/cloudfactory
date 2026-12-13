import { useEffect, useSyncExternalStore } from "react";
import { useNavigate } from "react-router-dom";
import { useStore } from "../api/hooks";
import type { StagingCredential, StagingWordPress } from "../api/store";
import { engineName } from "../lib/labels";
import { CopyField } from "../pages/website/AccessTab";
import { Modal } from "./ui";

/** A new staging copy or clone, with the passwords of its database users. */
export interface CopyStarted {
  websiteId: string;
  name: string;
  /** The name of the source website. */
  source: string;
  credentials: StagingCredential[];
  wordpress?: StagingWordPress;
  clone?: boolean;
}

// The API shows the passwords once. The modal is outside the menu that made the copy, so
// that it stays open when the list of websites changes and the menu closes.
let current: CopyStarted | null = null;
const listeners = new Set<() => void>();

function notify() {
  listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** Shows the passwords of a new staging copy or clone. */
export function showCopyStarted(copy: CopyStarted | null) {
  // With no layout, for example after sign out, nobody can see the passwords: drop them.
  current = listeners.size > 0 ? copy : null;
  notify();
}

/** The modal with the passwords of a new staging copy or clone. The layout shows it once. */
export function CopyStartedModal() {
  const copy = useSyncExternalStore(subscribe, () => current);
  const state = useStore();
  const navigate = useNavigate();
  // The passwords go when the layout goes, for example at sign out.
  useEffect(() => () => {
    current = null;
  }, []);
  if (!copy) return null;
  const noun = copy.clone ? "clone" : "copy";
  return (
    <Modal
      title={copy.clone ? "The clone is starting" : "The staging copy is starting"}
      wide
      onClose={() => showCopyStarted(null)}
      footer={<button type="button" className="btn btn-primary" onClick={() => { showCopyStarted(null); navigate(`/websites/${copy.websiteId}`); }}>{copy.clone ? "Open the clone" : "Open the staging copy"}</button>}
    >
      <p>The {noun} has its own copies of the databases, in the database server of each source database. Each database server has a new database user with access to the copies.</p>
      {copy.wordpress ? (
        <div className="alert alert-info" role="status">
          {copy.clone
            ? <span>WordPress in the clone uses the database copy <code>{copy.wordpress.database}</code> with the user <code>{copy.wordpress.user}</code>: the panel writes them to <code>wp-config.php</code>. When the clone runs, the panel changes the site address to <code>https://{copy.name}</code>.</span>
            : <span>WordPress in the copy uses the database copy <code>{copy.wordpress.database}</code> with the user <code>{copy.wordpress.user}</code>: the panel writes them to <code>wp-config.php</code>. When the copy runs, the panel changes the site address to <code>https://{copy.name}</code> and asks search engines not to index the copy.</span>}
        </div>
      ) : (
        <p>Put these users in the configuration of the {copy.clone ? "clone, so that it does not change the data of " + copy.source : "copy, so that it does not change the live data"}.</p>
      )}
      {copy.credentials.some((c) => c.engine === "valkey") && <p>The data of a Valkey database is not copied. The {noun} gets a new, empty Valkey database with its own number. Find the number on the Databases page of the {noun}.</p>}
      <p><strong>Copy the passwords now.</strong> The panel shows them only once.</p>
      {copy.credentials.map((c) => (
        <div key={c.user} style={{ marginTop: 12 }}>
          <p className="small">{engineName(state.databaseEngines, c.engine)} user <code>{c.user}</code>{c.host && c.port && <> on <code>{c.host}:{c.port}</code></>} · {c.engine === "valkey" ? "new, empty database" : "databases"} {c.databases.map((d) => <code key={d} style={{ marginRight: 6 }}>{d}</code>)}</p>
          <CopyField value={c.password} label={`Password of ${c.user}`} />
        </div>
      ))}
    </Modal>
  );
}
