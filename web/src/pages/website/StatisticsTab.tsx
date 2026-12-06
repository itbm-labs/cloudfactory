import { useEffect, useState, type ReactNode } from "react";
import { useAction, useLoad, useStore } from "../../api/hooks";
import { ApiError } from "../../api/store";
import type { UsageHistory, UsageRange, Website } from "../../api/types";
import { readVisitorStats, setVisitorStats, type VisitorStats, type VisitorStatsCount } from "../../api/visitorStats";
import { UsageChart } from "../../components/UsageCharts";
import { Card, Empty, FormError, Meter, Modal, TableWrap, Tabs } from "../../components/ui";
import { bytes, count, percent } from "../../lib/format";

/** The ranges of the tab. "30" is the default range of the API, so it needs no dates. */
const RANGES: { id: string; label: string; days: number; chart: UsageRange }[] = [
  { id: "7", label: "7 days", days: 7, chart: "7d" },
  { id: "30", label: "30 days", days: 30, chart: "30d" },
  { id: "90", label: "90 days", days: 90, chart: "90d" },
  { id: "365", label: "12 months", days: 365, chart: "1y" },
];

/** The rows of a table before "Show all". */
const SHORT = 10;

const minusDays = (date: string, n: number) => new Date(Date.parse(`${date}T00:00:00Z`) - n * 86_400_000).toISOString().slice(0, 10);
const number = (v: number) => count(Math.round(v));
const share = (part: number, total: number) => (total > 0 ? (part / total) * 100 : 0);

const REGIONS = (() => {
  try {
    return new Intl.DisplayNames(["en-GB"], { type: "region" });
  } catch {
    return null;
  }
})();

/** The English name of a country code, for example "GB" gives "United Kingdom". */
export function countryName(code: string): string {
  if (code === "unknown") return "Unknown";
  try {
    return REGIONS?.of(code) ?? code;
  } catch {
    return code;
  }
}

/** The range of an answer, by its number of days. */
function rangeOf(data: VisitorStats): { label: string; chart: UsageRange } {
  const days = Math.round((Date.parse(`${data.to}T00:00:00Z`) - Date.parse(`${data.from}T00:00:00Z`)) / 86_400_000) + 1;
  return RANGES.find((x) => x.days === days) ?? { label: `${days} days`, chart: RANGES.find((x) => x.days >= days)?.chart ?? "1y" };
}

/**
 * The visitor statistics of a website (docs/visitor-statistics.md): the agent of its server
 * counts the requests of the edge proxy for each day in UTC while the statistics are on.
 */
export function StatisticsTab({ website }: { website: Website }) {
  const state = useStore();
  const canChange = state.session.user.scopes.includes("websites:write");
  const owner = state.session.user.role === "owner";
  const [range, setRange] = useState("30");
  // The last day of the first answer: the other ranges end on the same day.
  const [today, setToday] = useState<string | null>(null);
  const r = RANGES.find((x) => x.id === range)!;
  const stats = useLoad(
    () => readVisitorStats(website.id, range === "30" || today === null ? undefined : { from: minusDays(today, r.days - 1), to: today }),
    [website.id, range],
  );
  const data = stats.data;
  // When a read fails, statistics that were on keep the "Turn off" action.
  const [wasOn, setWasOn] = useState(false);
  useEffect(() => {
    if (!data) return;
    setWasOn(data.enabled);
    if (today === null) setToday(data.to);
  }, [data, today]);
  const [confirmOff, setConfirmOff] = useState(false);
  const toggle = useAction(async (enabled: boolean) => {
    const job = await setVisitorStats(website.id, enabled);
    if (job.state === "failed") throw new ApiError(job.error || "The server could not change the statistics.");
    setConfirmOff(false);
    stats.reload();
  });

  if (!data && !stats.error) {
    return (
      <Card title="Visitor statistics">
        <div className="card-body">
          <p className="muted" aria-busy="true">Loading the statistics…</p>
        </div>
      </Card>
    );
  }

  if (data && !data.enabled) {
    const planText = owner
      ? "The plan does not include visitor statistics. Ask your provider for a different plan."
      : "The plan of this website or of its reseller does not include visitor statistics.";
    return (
      <Card title="Visitor statistics">
        <div className="card-body">
          <Empty title="Visitor statistics are off">
            <p>The server can count the requests to the domains of this website: page views, unique visitors, pages, referrers, countries, browsers, status codes and robots, for each day.</p>
            <ul className="muted small" style={{ textAlign: "left", maxWidth: 620, margin: "14px auto 0", paddingLeft: 20 }}>
              <li>The server keeps no IP address and no full user agent. It keeps the pages without the query string, and the referrers as a host name only.</li>
              <li>To count unique visitors, the server uses a random key that it deletes at the end of each day (UTC). Thus a visitor on two days counts once on each day.</li>
              <li>The server keeps the statistics for 400 days. When you turn them off, the server deletes them.</li>
            </ul>
            <FormError error={toggle.error} />
            {canChange && !data.allowed && <p className="muted small" style={{ marginTop: 14 }}>{planText}</p>}
            {canChange && (
              <div className="btn-group" style={{ justifyContent: "center", marginTop: 14 }}>
                <button type="button" className="btn btn-primary" disabled={!data.allowed || toggle.busy} onClick={() => void toggle.run(true)}>
                  {toggle.busy ? "Turning on…" : "Turn on statistics"}
                </button>
              </div>
            )}
          </Empty>
        </div>
      </Card>
    );
  }

  // The statistics are on, or the read failed. While a different range loads, the old answer
  // stays, dimmed, with its own range in the labels.
  const on = data ? data.enabled : wasOn;
  const shown = data && rangeOf(data);
  const dim = stats.loading ? { opacity: 0.5 } : undefined;
  // The dialog is not in the stack: the stack puts a margin above each item after the first.
  return (
    <>
      <div className="stack" aria-busy={stats.loading}>
        <Card title="Visitor statistics" actions={<Tabs label="Time range" current={range} onSelect={setRange} items={RANGES} />}>
          <div className="card-body">
            <FormError error={stats.error ?? toggle.error} />
            {!data || !shown ? (
              <div className="btn-group">
                <button type="button" className="btn" disabled={stats.loading} onClick={stats.reload}>{stats.loading ? "Trying again…" : "Try again"}</button>
              </div>
            ) : (
              <>
                {stats.loading && <p className="muted small" role="status">Loading the statistics of {r.label}…</p>}
                <div style={dim}>
                  {data.totals.requests === 0 ? (
                    <Empty title="No requests in this range">
                      <p>The server counts the requests to the domains of this website from the time that the statistics are on. New requests show here within a minute.</p>
                    </Empty>
                  ) : (
                    <Overview data={data} label={shown.label} chart={shown.chart} />
                  )}
                </div>
              </>
            )}
            <div style={{ display: "flex", alignItems: "center", gap: 12, flexWrap: "wrap", marginTop: 16 }}>
              <p className="muted small" style={{ flex: 1, minWidth: 240 }}>
                Unique visitors are the sum of the unique visitors of each day: a visitor on two days counts on each day. Robots are not in the page views, the visitors, the pages, the referrers, the countries and the browsers. Days are in UTC.
              </p>
              {canChange && on && <button type="button" className="btn" onClick={() => setConfirmOff(true)}>Turn off statistics</button>}
            </div>
          </div>
        </Card>
        {data && data.totals.requests > 0 && (
          <div className="grid-2" style={dim}>
            <TopTable title="Pages" column="Page" unit="Views" items={data.pages} total={data.totals.pageViews} code />
            <TopTable title="Referrers" column="Host" unit="Views" items={data.referrers} total={data.totals.pageViews}
              empty="No page view came from a link on a different website." />
            <TopTable title="Countries" column="Country" unit="Views" items={data.countries} total={data.totals.pageViews} name={countryName}
              footer={data.countryAttribution
                ? <>Country data: <a href={data.countryAttribution.url} target="_blank" rel="noreferrer">{data.countryAttribution.text}</a> ({data.countryAttribution.license}).</>
                : !data.countryDatabase && "The server has no country database, so the countries are unknown."} />
            <TopTable title="Browsers" column="Browser" unit="Views" items={data.browsers} total={data.totals.pageViews} />
            <TopTable title="Status codes" column="Status" unit="Requests" items={data.statusCodes} total={data.totals.requests} />
            <TopTable title="Robots" column="Robot" unit="Requests" items={data.bots} total={data.totals.botRequests}
              empty="No robot sent a request." />
          </div>
        )}
      </div>
      {confirmOff && (
        <Modal
          title="Turn off visitor statistics?"
          onClose={() => setConfirmOff(false)}
          footer={<>
            <button type="button" className="btn" onClick={() => setConfirmOff(false)}>Cancel</button>
            <button type="button" className="btn btn-danger-solid" disabled={toggle.busy} onClick={() => void toggle.run(false)}>{toggle.busy ? "Turning off…" : "Turn off and delete"}</button>
          </>}
        >
          <p>The server stops counting the requests of <strong>{website.name}</strong>, and deletes all its statistics. You cannot get them back.</p>
          <FormError error={toggle.error} />
        </Modal>
      )}
    </>
  );
}

/** The tiles, the daily graphs and the table of the days. */
function Overview({ data, label, chart }: { data: VisitorStats; label: string; chart: UsageRange }) {
  const t = data.totals;
  const history: UsageHistory = {
    range: chart, stepMinutes: 1440, from: data.from, to: data.to, alerts: [],
    points: data.days.map((d) => ({ at: `${d.date}T00:00:00Z`, cpuPercent: null, cpuMaxPercent: null })),
  };
  const tiles: [string, string, string?][] = [
    ["Page views", count(t.pageViews)],
    ["Unique visitors", count(t.visitors), "sum of the days"],
    ["Requests", count(t.requests)],
    ["Data sent", bytes(t.bytes)],
    ["Errors", `${percent(share(t.clientErrors, t.requests))} · ${percent(share(t.serverErrors, t.requests))}`, "4xx · 5xx"],
    ["Robot requests", count(t.botRequests), `${percent(share(t.botRequests, t.requests))} of requests`],
  ];
  return (
    <>
      <dl className="log-stats" aria-label={`Totals of ${label}`}>
        {tiles.map(([name, value, note]) => (
          <div key={name}><dt>{name}</dt><dd>{value}{note && <small>{note}</small>}</dd></div>
        ))}
      </dl>
      <div className="usage-grid-charts">
        <UsageChart title="Page views" history={history} kind="bars" series={{ values: data.days.map((d) => d.pageViews) }} format={number}
          summary={`${count(t.pageViews)} in ${label}`} />
        <UsageChart title="Unique visitors" history={history} kind="bars" series={{ values: data.days.map((d) => d.visitors) }} format={number}
          summary={`${count(t.visitors)} in ${label}`} />
      </div>
      <details className="usage-table">
        <summary>Show the days as a table</summary>
        <div className="table-wrap" style={{ maxHeight: 320, overflow: "auto", marginTop: 8 }}>
          <table className="table">
            <thead>
              <tr><th scope="col">Day (UTC)</th><th scope="col">Page views</th><th scope="col">Unique visitors</th><th scope="col">Requests</th><th scope="col">Data sent</th><th scope="col">Robot requests</th></tr>
            </thead>
            <tbody>
              {data.days.slice().reverse().map((d) => (
                <tr key={d.date}>
                  <td>{d.date}</td><td>{count(d.pageViews)}</td><td>{count(d.visitors)}</td><td>{count(d.requests)}</td><td>{bytes(d.bytes)}</td><td>{count(d.botRequests)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </details>
    </>
  );
}

/** A list of the agent as a table: the name, the count and the share of the total. */
function TopTable({ title, column, unit, items, total, name = (n) => n, code = false, empty = "No data in this range.", footer }: {
  title: string;
  column: string;
  unit: string;
  items: VisitorStatsCount[];
  total: number;
  name?: (n: string) => string;
  code?: boolean;
  empty?: string;
  footer?: ReactNode;
}) {
  const [all, setAll] = useState(false);
  const shown = all ? items : items.slice(0, SHORT);
  return (
    <Card title={title}>
      {items.length === 0 ? <p className="card-body muted">{empty}</p> : (
        <TableWrap>
          <table>
            <thead><tr><th scope="col">{column}</th><th scope="col">{unit}</th><th scope="col">Share</th></tr></thead>
            <tbody>
              {shown.map((i) => {
                const pct = share(i.count, total);
                return (
                  <tr key={i.name}>
                    <td style={{ wordBreak: "break-all" }}>{code ? <code>{name(i.name)}</code> : name(i.name)}</td>
                    <td className="nowrap">{count(i.count)}</td>
                    <td className="nowrap"><Meter value={pct / 100} label={`${name(i.name)}: ${percent(pct)}`} inline />{percent(pct)}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </TableWrap>
      )}
      {(items.length > SHORT || footer) && (
        <div className="card-body" style={{ paddingTop: 12 }}>
          {items.length > SHORT && (
            <button type="button" className="btn btn-sm" onClick={() => setAll(!all)}>{all ? "Show fewer" : `Show all ${items.length}`}</button>
          )}
          {footer && <p className="muted small" style={{ marginTop: items.length > SHORT ? 12 : 0 }}>{footer}</p>}
        </div>
      )}
    </Card>
  );
}
