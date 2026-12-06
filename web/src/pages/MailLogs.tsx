import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import { ChevronRight } from "lucide-react";
import { MAIL_LOG_STATUSES, searchMailLogs, type MailLogEntry, type MailLogQuery, type MailLogResult, type MailLogStatus, type MailLogTarget } from "../api/mailLogs";
import { ApiError } from "../api/store";
import type { MailDomain, Server, Tone } from "../api/types";
import { Card, FormError, Status } from "../components/ui";
import { logTime } from "../features/LogSearch";
import { bytes, count } from "../lib/format";

/** The number of entries on each page. The web fixtures have the first page of each mail domain. */
export const MAIL_LOG_PAGE = 50;

export const MAIL_LOG_STATUS: Record<MailLogStatus, { label: string; tone: Tone }> = {
  accepted: { label: "Accepted", tone: "info" },
  delivered: { label: "Delivered", tone: "success" },
  junk: { label: "Junk", tone: "warning" },
  deferred: { label: "Deferred", tone: "warning" },
  bounced: { label: "Bounced", tone: "danger" },
  refused: { label: "Refused", tone: "danger" },
};

const RANGES = [
  { id: "all", label: "Any time", minutes: 0 },
  { id: "1h", label: "Last hour", minutes: 60 },
  { id: "24h", label: "Last 24 hours", minutes: 24 * 60 },
  { id: "7d", label: "Last 7 days", minutes: 7 * 24 * 60 },
] as const;

const NO_WORDS = { domain: "", address: "", q: "" };

/** The recipients in one short line: "a@example.com and 3 more". */
function recipientsText(list: string[]): string {
  if (list.length === 0) return "–";
  if (list.length <= 2) return list.join(", ");
  return `${list[0]} and ${list.length - 1} more`;
}

/** The reply of the other mail server: the code and the text, without the code two times. */
function replyText(e: MailLogEntry): string {
  if (!e.code) return e.detail;
  return e.detail.startsWith(String(e.code)) ? e.detail : `${e.code} ${e.detail}`.trim();
}

/**
 * The delivery log of the mail domains on the Email page. The search needs one domain. The
 * default is the domain of the filter of the page, else the first domain.
 */
export function MailLogsCard({ domains, domainId, onDomain }: { domains: MailDomain[]; domainId: string; onDomain: (id: string) => void }) {
  const domain = domains.find((d) => d.id === domainId) ?? domains[0];
  return (
    <Card
      title="Delivery log"
      actions={domains.length > 1 && domain && (
        <select className="select" aria-label="Mail domain" value={domain.id} onChange={(e) => onDomain(e.target.value)}>
          {domains.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
        </select>
      )}
    >
      <div className="card-body">
        {domain ? (
          <>
            <p className="muted" style={{ marginBottom: 14 }}>Each entry is one step of a message on the mail server. Use the log to find out why a message did not arrive. Click an entry to see its details.</p>
            <MailLogSearch target={{ domainId: domain.id }} />
          </>
        ) : (
          <p className="muted">There are no mail domains. Add a mail domain. Then the delivery log shows its mail.</p>
        )}
      </div>
    </Card>
  );
}

/**
 * The delivery log of the mail server of a server, for all its mail domains. It loads only
 * when the administrator opens it.
 */
export function ServerMailLog({ server }: { server: Server }) {
  const [open, setOpen] = useState(false);
  return (
    <Card
      title="Delivery log"
      className="server-mail-log"
      actions={<button type="button" className="btn btn-sm" aria-expanded={open} aria-controls="server-mail-log" onClick={() => setOpen(!open)}>{open ? "Hide the delivery log" : "Show the delivery log"}</button>}
    >
      <div className="card-body" id="server-mail-log">
        {open ? <MailLogSearch target={{ serverId: server.id }} /> : (
          <p className="muted">The steps of each message on the mail server of this server, for all its mail domains. Enter a domain to see only the mail of that domain.</p>
        )}
      </div>
    </Card>
  );
}

/**
 * The search of the delivery log. The newest entry comes first, and "Load older entries" reads
 * the next page of the same search.
 */
function MailLogSearch({ target }: { target: MailLogTarget }) {
  const server = "serverId" in target;
  const targetKey = server ? `s:${target.serverId}` : `d:${target.domainId}`;
  const [draft, setDraft] = useState(NO_WORDS);
  const [words, setWords] = useState(NO_WORDS);
  const [statuses, setStatuses] = useState<MailLogStatus[]>([]);
  const [range, setRange] = useState<(typeof RANGES)[number]["id"]>("all");
  // The time of the search. "Refresh" sets a new time, so that a relative range moves on.
  const [at, setAt] = useState(() => Date.now());
  const [result, setResult] = useState<MailLogResult | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [loading, setLoading] = useState<"first" | "more" | null>("first");
  // Each new search has a new number. An answer for an earlier search is not shown.
  const generation = useRef(0);
  // The entries of a different domain or server are not shown while the new search runs.
  const shownTarget = useRef(targetKey);

  const minutes = RANGES.find((r) => r.id === range)?.minutes ?? 0;
  const query: MailLogQuery = {
    domain: server ? words.domain : undefined,
    address: words.address,
    status: MAIL_LOG_STATUSES.filter((s) => statuses.includes(s)),
    q: words.q,
    from: minutes ? new Date(at - minutes * 60_000).toISOString() : undefined,
  };
  const queryKey = JSON.stringify(query);

  const fail = (e: unknown) => setError(e instanceof ApiError ? e : new ApiError((e as Error).message));

  useEffect(() => {
    const turn = ++generation.current;
    if (shownTarget.current !== targetKey) {
      shownTarget.current = targetKey;
      setResult(null);
    }
    setLoading("first");
    searchMailLogs(target, { ...query, limit: MAIL_LOG_PAGE }).then(
      (r) => { if (turn === generation.current) { setResult(r); setError(null); setLoading(null); } },
      (e: unknown) => { if (turn === generation.current) { setResult(null); fail(e); setLoading(null); } },
    );
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [targetKey, queryKey, at]);

  const more = useCallback(() => {
    if (!result?.next) return;
    const turn = generation.current;
    setLoading("more");
    searchMailLogs(target, { ...query, cursor: result.next, limit: MAIL_LOG_PAGE }).then(
      (r) => {
        if (turn !== generation.current) return;
        setResult({ entries: [...result.entries, ...r.entries], next: r.next, readBackTo: r.readBackTo, partial: result.partial || r.partial });
        setError(null);
        setLoading(null);
      },
      (e: unknown) => { if (turn === generation.current) { fail(e); setLoading(null); } },
    );
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [result, targetKey, queryKey]);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    setWords({ domain: draft.domain.trim().toLowerCase(), address: draft.address.trim().toLowerCase(), q: draft.q.trim() });
    setAt(Date.now());
  };
  const toggle = (s: MailLogStatus) => setStatuses(statuses.includes(s) ? statuses.filter((v) => v !== s) : [...statuses, s]);
  const clear = () => {
    setDraft(NO_WORDS);
    setWords(NO_WORDS);
    setStatuses([]);
    setRange("all");
  };

  const invalid = (key: string) => (error?.fields[key] ? true : undefined);
  const entries = result?.entries ?? [];
  const filtered = words.domain !== "" || words.address !== "" || words.q !== "" || statuses.length > 0 || range !== "all";
  const empty = loading === "first" ? "Loading…"
    : result?.readBackTo && result.next ? `No entries since ${logTime(result.readBackTo)}. Load older entries to search further.`
    : filtered ? "No entries agree with the search."
    : "There are no entries in the delivery log yet.";

  return (
    <div className="mail-log-search">
      <form className="log-toolbar" role="search" onSubmit={submit}>
        {server && (
          <>
            <label className="visually-hidden" htmlFor="mail-log-domain">Domain</label>
            <input id="mail-log-domain" className="input mail-log-domain" placeholder="All domains" value={draft.domain} onChange={(e) => setDraft({ ...draft, domain: e.target.value })} aria-invalid={invalid("domain")} maxLength={253} autoCapitalize="none" spellCheck={false} />
          </>
        )}
        <label className="visually-hidden" htmlFor="mail-log-address">Address</label>
        <input id="mail-log-address" className="input mail-log-address" placeholder="Address, for example info@example.com" value={draft.address} onChange={(e) => setDraft({ ...draft, address: e.target.value })} aria-invalid={invalid("address")} maxLength={254} autoCapitalize="none" spellCheck={false} />
        <label className="visually-hidden" htmlFor="mail-log-q">Search the delivery log</label>
        <input id="mail-log-q" className="input log-q" placeholder={'Search, for example "does not exist"'} value={draft.q} onChange={(e) => setDraft({ ...draft, q: e.target.value })} aria-invalid={invalid("q")} maxLength={200} />
        <label className="visually-hidden" htmlFor="mail-log-range">Time</label>
        <select id="mail-log-range" className="select log-range" value={range} onChange={(e) => { setRange(e.target.value as typeof range); setAt(Date.now()); }}>
          {RANGES.map((r) => <option key={r.id} value={r.id}>{r.label}</option>)}
        </select>
        <button type="submit" className="btn btn-primary">Search</button>
      </form>

      <div className="log-filters">
        <div className="filters" role="group" aria-label="Statuses">
          {MAIL_LOG_STATUSES.map((s) => (
            <button key={s} type="button" className={`chip chip-sm chip-mail-${s}`} aria-pressed={statuses.includes(s)} onClick={() => toggle(s)}>{MAIL_LOG_STATUS[s].label}</button>
          ))}
        </div>
        <span className="log-actions">
          {filtered && <button type="button" className="btn btn-sm btn-link" onClick={clear}>Clear filters</button>}
          <button type="button" className="btn btn-sm" disabled={loading !== null} onClick={() => setAt(Date.now())}>{loading === "first" ? "Loading…" : "Refresh"}</button>
        </span>
      </div>

      <FormError error={error} />
      {result?.partial && (
        <div className="alert alert-warning" role="status"><p>Some mail servers of the cluster did not answer. The list can be incomplete.</p></div>
      )}

      {entries.length > 0 ? (
        <ul className="mail-log" aria-label="Entries of the delivery log" aria-busy={loading !== null}>
          {entries.map((e, i) => <MailLogRow key={`${e.at}-${i}`} entry={e} />)}
        </ul>
      ) : (
        !(error && loading === null) && <p className="mail-log-empty muted" role="status">{empty}</p>
      )}
      {result?.next && (
        <div className="log-more">
          <button type="button" className="btn btn-sm" disabled={loading !== null} onClick={more}>{loading === "more" ? "Loading…" : "Load older entries"}</button>
          <span className="muted small">{count(entries.length)} {entries.length === 1 ? "entry" : "entries"} shown</span>
        </div>
      )}
      <p className="muted small" style={{ marginTop: 12 }}>The mail server keeps the log for as long as the journal of the server keeps it. Times are in your time zone.</p>
    </div>
  );
}

function MailLogRow({ entry }: { entry: MailLogEntry }) {
  const status = MAIL_LOG_STATUS[entry.status] ?? { label: entry.status, tone: "neutral" as Tone };
  const reply = replyText(entry);
  return (
    <li>
      <details className="mail-log-row">
        <summary>
          <ChevronRight size={16} aria-hidden="true" className="mail-log-chevron" />
          <time dateTime={entry.at} className="mail-log-time">{logTime(entry.at)}</time>
          <Status tone={status.tone}>{status.label}</Status>
          <span className="mail-log-route">{entry.sender || "Bounce message"} → {recipientsText(entry.recipients)}</span>
          {entry.detail && <span className="mail-log-detail">{entry.detail}</span>}
        </summary>
        <dl>
          {entry.event && <><dt>Event</dt><dd><code>{entry.event}</code></dd></>}
          {entry.queueId && <><dt>Queue ID</dt><dd><code>{entry.queueId}</code></dd></>}
          <dt>Sender</dt><dd>{entry.sender || "None. This is a bounce message."}</dd>
          <dt>Recipients</dt><dd>{entry.recipients.length ? entry.recipients.join(", ") : "–"}</dd>
          {entry.account && <><dt>Mailbox</dt><dd>{entry.account}</dd></>}
          {entry.remote && <><dt>Other server</dt><dd>{entry.remote}</dd></>}
          {reply && <><dt>Reply</dt><dd>{reply}</dd></>}
          {entry.size ? <><dt>Size</dt><dd>{bytes(entry.size)}</dd></> : null}
        </dl>
      </details>
    </li>
  );
}
