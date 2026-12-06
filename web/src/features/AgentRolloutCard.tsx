import { useEffect, useId, useState } from "react";
import {
  pauseAgentRollout,
  readAgentRollout,
  resumeAgentRollout,
  startAgentRollout,
  stopAgentRollout,
  type AgentRollout,
  type AgentRolloutServerState,
  type AgentRolloutState,
  type OutdatedServer,
} from "../api/agentRollout";
import { useAction, useLoad } from "../api/hooks";
import { Card, ConfirmButton, FormError, Modal, Status, type Tone } from "../components/ui";
import { relativeTime } from "../lib/format";
import { SERVER_STATE } from "../lib/labels";

const STAGE_STATE = { done: "done", in_progress: "in progress", waiting: "waiting" } as const;

const SERVER: Record<AgentRolloutServerState, { label: string; tone: Tone }> = {
  pending: { label: "Not started", tone: "neutral" },
  updating: { label: "Updating", tone: "info" },
  waiting: { label: "Waiting for the new agent", tone: "info" },
  done: { label: "Updated", tone: "success" },
  failed: { label: "Failed", tone: "danger" },
  skipped: { label: "Skipped", tone: "neutral" },
};

/** The card reads the update again at this interval while the update runs or is paused. */
const POLL_MS = 5000;

const servers = (n: number) => `${n} ${n === 1 ? "server" : "servers"}`;
const names = (items: string[]) => (items.length < 2 ? items[0] ?? "" : `${items.slice(0, -1).join(", ")} and ${items[items.length - 1]}`);

/**
 * G20: the agent version of the panel, and the update of the agents of all servers to it, in
 * stages. A server is complete when its new agent reports the new version. A failure pauses
 * the update. The panel server is not in the update: an update of the panel installs its agent.
 */
export function AgentRolloutCard({ canUpdate }: { canUpdate: boolean }) {
  const load = useLoad(readAgentRollout, []);
  const [last, setLast] = useState<AgentRolloutState>();
  const [confirming, setConfirming] = useState(false);
  useEffect(() => { if (load.data) setLast(load.data); }, [load.data]);
  // A failed read clears the data of useLoad. The card keeps the last data that it read.
  const a = load.data ?? last;
  const rollout = a?.rollout ?? null;
  const active = rollout?.state === "running" || rollout?.state === "paused";

  const reload = load.reload;
  useEffect(() => {
    if (!active) return;
    const timer = window.setInterval(reload, POLL_MS);
    return () => window.clearInterval(timer);
  }, [active, reload]);

  // The answer of a change has the new rollout. The next read gives the servers with an older
  // agent and the reason that blocks a start.
  const changed = (r: AgentRollout) => {
    if (a) load.set({ ...a, rollout: r });
    reload();
  };
  // After a refused change, the card reads the update again at once, for example when a
  // different administrator stopped it.
  const change = useAction(async (fn: () => Promise<AgentRollout>) => {
    changed(await fn().catch((e: unknown) => { reload(); throw e; }));
  });

  return (
    <Card title="Agents" className="mt">
      <div className="card-body">
        <FormError error={change.error ?? load.error} />
        {!a && !load.error && <p className="muted" role="status">The panel reads the agent versions…</p>}
        {a && (
          <>
            <p><strong>Agent version {a.version}</strong></p>
            {rollout && active
              ? <Progress rollout={rollout} canUpdate={canUpdate} busy={change.busy} onChange={(fn) => void change.run(fn)} />
              : <Outdated state={a} canUpdate={canUpdate} onStart={() => setConfirming(true)} />}
            {rollout && !active && <Ended rollout={rollout} />}
          </>
        )}
      </div>
      {confirming && a && (
        <StartDialog
          version={a.version}
          outdated={a.outdated}
          onClose={() => setConfirming(false)}
          onStarted={(r) => { setConfirming(false); changed(r); }}
          onRefused={reload}
        />
      )}
    </Card>
  );
}

/** The servers with an older agent, and the button that starts the update. */
function Outdated({ state, canUpdate, onStart }: { state: AgentRolloutState; canUpdate: boolean; onStart: () => void }) {
  const hint = useId();
  const count = state.outdated.length;
  if (count === 0) return <p className="muted">Each server has agent version {state.version}</p>;
  return (
    <>
      <p style={{ marginTop: 12 }}>{count === 1 ? "1 server has an older agent" : `${count} servers have an older agent`}</p>
      <ul className="list" aria-label="Servers with an older agent">
        {state.outdated.map((s) => (
          <li key={s.id}>
            <span>
              <strong style={{ fontWeight: 500 }}>{s.name}</strong>
              {!s.inRollout && <span className="cell-sub text-warning">The server is {(SERVER_STATE[s.state]?.label ?? s.state).toLowerCase()}. The update does not include it.</span>}
            </span>
            <span className="muted nowrap">Agent {s.agentVersion}</span>
          </li>
        ))}
      </ul>
      {canUpdate && (
        <div style={{ marginTop: 12 }}>
          <button type="button" className="btn btn-primary" disabled={!!state.blocked} aria-describedby={state.blocked ? hint : undefined} onClick={onStart}>Update all agents</button>
          {state.blocked && <p className="hint muted small" id={hint} style={{ marginTop: 6 }}>{state.blocked}</p>}
        </div>
      )}
    </>
  );
}

/** An update that runs or is paused: its stages, its servers and the buttons that change it. */
function Progress({ rollout, canUpdate, busy, onChange }: {
  rollout: AgentRollout;
  canUpdate: boolean;
  busy: boolean;
  onChange: (fn: () => Promise<AgentRollout>) => void;
}) {
  const running = rollout.state === "running";
  const failed = rollout.servers.filter((s) => s.state === "failed");
  return (
    <>
      <div aria-live="polite" style={{ marginTop: 12 }}>
        <p>
          <Status tone={running ? "info" : "warning"}>{running ? "Updating" : "Paused"}</Status>{" "}
          {running ? `The agents update to version ${rollout.toVersion}.` : `The next servers do not get version ${rollout.toVersion} until the update continues.`}
        </p>
        <p className="muted small">Started {relativeTime(rollout.startedAt)} · {rollout.updated} of {servers(rollout.servers.length)} updated</p>
      </div>
      {!running && failed.length > 0 && (
        <div className="alert alert-warning" role="alert" style={{ marginTop: 12 }}>
          <p>
            The update failed on {names(failed.map((s) => s.name))}. The panel paused the update.
            {canUpdate && ` Resume tries ${failed.length === 1 ? "this server" : "these servers"} again, and Stop ends the update.`}
          </p>
        </div>
      )}
      <ol className="stages" aria-label="Stages">
        {rollout.stages.map((s, i) => (
          <li key={s.name} className={`stage stage-${s.state}`} aria-current={s.state === "in_progress" ? "step" : undefined}>
            <span className="stage-state">Stage {i + 1} · {STAGE_STATE[s.state]}</span>
            <strong>{s.name}</strong>
            <span>{s.name === "Everyone" && s.servers !== 1 ? "All " : ""}{servers(s.servers)}</span>
          </li>
        ))}
      </ol>
      <ul className="list" aria-label="Servers">
        {rollout.servers.map((s) => (
          <li key={s.id}>
            <span style={{ minWidth: 0 }}>
              <strong style={{ fontWeight: 500 }}>{s.name}</strong>
              <span className="cell-sub">From version {s.fromVersion}</span>
              {s.state === "failed" && s.error && <span className="cell-sub text-danger" style={{ overflowWrap: "anywhere" }}>{s.error}</span>}
              {s.state === "skipped" && s.error && <span className="cell-sub" style={{ overflowWrap: "anywhere" }}>{s.error}</span>}
            </span>
            <Status tone={SERVER[s.state].tone}>{SERVER[s.state].label}</Status>
          </li>
        ))}
      </ul>
      {canUpdate && (
        <div className="btn-group" style={{ marginTop: 16 }}>
          {running
            ? <button type="button" className="btn" disabled={busy} onClick={() => onChange(pauseAgentRollout)}>Pause</button>
            : <button type="button" className="btn btn-primary" disabled={busy} onClick={() => onChange(resumeAgentRollout)}>Resume</button>}
          <ConfirmButton
            className="btn btn-danger"
            disabled={busy}
            title="Stop the update of the agents?"
            confirm="Stop the update"
            message={<p>The servers that update now complete their update. The panel does not update the other servers. You can start a new update later.</p>}
            onConfirm={() => onChange(stopAgentRollout)}
          >
            Stop
          </ConfirmButton>
        </div>
      )}
    </>
  );
}

/** The last update, when it is complete or stopped. */
function Ended({ rollout }: { rollout: AgentRollout }) {
  const when = relativeTime(rollout.finishedAt ?? rollout.startedAt);
  return (
    <p className="muted small" style={{ marginTop: 12 }}>
      {rollout.state === "done"
        ? `Updated ${servers(rollout.updated)} to agent version ${rollout.toVersion} · ${when}`
        : `The update of the agents to version ${rollout.toVersion} stopped after ${rollout.updated} of ${servers(rollout.servers.length)} · ${when}`}
    </p>
  );
}

function StartDialog({ version, outdated, onClose, onStarted, onRefused }: {
  version: string;
  outdated: OutdatedServer[];
  onClose: () => void;
  onStarted: (rollout: AgentRollout) => void;
  /** The panel refused the start, for example because a different update started. */
  onRefused: () => void;
}) {
  const start = useAction(startAgentRollout);
  const included = outdated.filter((s) => s.inRollout).length;
  const excluded = outdated.length - included;
  const run = async () => {
    const r = await start.run();
    if (r.ok) onStarted(r.value);
    else onRefused();
  };
  return (
    <Modal
      title={`Update the agents to version ${version}`}
      onClose={onClose}
      footer={
        <>
          <button type="button" className="btn" onClick={onClose}>Cancel</button>
          <button type="button" className="btn btn-primary" disabled={start.busy} onClick={() => void run()}>Update {servers(included)}</button>
        </>
      }
    >
      <p>The panel updates the agents in stages:</p>
      <ol>
        <li>One server: the server with the fewest websites.</li>
        <li>10% of the servers.</li>
        <li>50% of the servers.</li>
        <li>All servers.</li>
      </ol>
      <p>A stage starts when each server of the earlier stages is complete. A server is complete when its new agent reports version {version} to the panel. The panel waits 10 minutes at most for this report.</p>
      <p>If the update of a server fails, the panel pauses the update. You can then try that server again, or stop the update. If the new agent does not start, systemd puts back the previous agent on that server.</p>
      {excluded > 0 && (
        <div className="alert alert-warning" role="note">
          <p>{excluded === 1 ? "1 server with an older agent is not healthy or degraded. The update does not include it." : `${excluded} servers with an older agent are not healthy or degraded. The update does not include them.`}</p>
        </div>
      )}
      <p className="muted small">The update does not include the panel server. An update of the panel installs its agent.</p>
      <FormError error={start.error} />
    </Modal>
  );
}
