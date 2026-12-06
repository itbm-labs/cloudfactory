import { Toggle } from "../components/ui";
import { count } from "../lib/format";
import { LIVE_MAX, type LiveLogs } from "./useLiveLogs";

/** The switch of the live view, in the actions of the log search. */
export function LiveSwitch({ on, onChange }: { on: boolean; onChange: (on: boolean) => void }) {
  return <Toggle checked={on} onChange={onChange} label="Live view">Live</Toggle>;
}

const entries = (n: number, kind: string) => `${count(n)} ${kind} ${n === 1 ? "entry" : "entries"}`;

/**
 * The text of the live region. While the view runs, the number of new entries changes only when
 * new entries come, so a screen reader reads it only then.
 */
function stateText(live: LiveLogs): string {
  if (live.halted) return "The live view stopped. Correct the search to start it again.";
  if (live.loading) return "Loading the newest entries…";
  if (live.paused === "hidden") return "Paused. The page is not visible.";
  if (live.paused) {
    const reason = live.paused === "scroll" ? "Paused because you scrolled down." : "Paused.";
    if (live.waitingMore) return `${reason} More than ${entries(live.waiting, "new")}.`;
    return live.waiting > 0 ? `${reason} ${entries(live.waiting, "new")}.` : reason;
  }
  if (live.retrySeconds !== null) return `The panel tries again in ${live.retrySeconds} seconds.`;
  return live.added > 0 ? `Live. ${entries(live.added, "new")}.` : "Live. New entries come in at the top.";
}

/**
 * The state of the live view above the list. Only the short state text is a live region, not
 * the new rows.
 */
export function LiveLogBar({ live }: { live: LiveLogs }) {
  const tone = live.paused ? " log-live-paused" : live.halted || live.retrySeconds !== null ? " log-live-error" : "";
  return (
    <div className={`log-live${tone}`}>
      <span className="log-live-state" aria-live="polite">{stateText(live)}</span>
      {!live.halted && live.paused !== "hidden" && (live.paused
        ? <button type="button" className="btn btn-sm btn-primary" onClick={live.resume}>Resume</button>
        : <button type="button" className="btn btn-sm" onClick={live.pause}>Pause</button>)}
      {live.dropped > 0 && (
        <p className="muted small">The live view keeps only the newest {count(LIVE_MAX)} entries. It removed {entries(live.dropped, "older")}.</p>
      )}
      {live.skipped && (
        <p className="muted small">More than {count(LIVE_MAX)} new entries came between two requests. The live view did not get the older of them. Turn off Live to search all the entries.</p>
      )}
    </div>
  );
}
