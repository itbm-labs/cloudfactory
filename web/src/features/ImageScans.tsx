import { useState } from "react";
import { useAction, useLoad } from "../api/hooks";
import { SEVERITIES, type ImageScan, type ImageScanFinding, type ImageScanSeverity, type ImageScanSummary } from "../api/imageScans";
import type { Tone } from "../api/types";
import { FormError, Modal, Status, TableWrap } from "../components/ui";
import { count, relativeTime, shortDate } from "../lib/format";

/**
 * The vulnerability scans of the images (docs/image-scans.md): the result of the last scan of
 * a version in a list, and a dialog with the vulnerabilities. The pages of the custom images,
 * of the container images and of the deploys use them.
 */

const LABEL: Record<ImageScanSeverity, string> = {
  critical: "Critical",
  high: "High",
  medium: "Medium",
  low: "Low",
  negligible: "Negligible",
  unknown: "Unknown",
};

const BADGE: Record<ImageScanSeverity, string> = {
  critical: "badge-danger",
  high: "badge-warning",
  medium: "badge-info",
  low: "badge-neutral",
  negligible: "badge-neutral",
  unknown: "badge-neutral",
};

const plural = (n: number, one: string, many: string) => `${count(n)} ${n === 1 ? one : many}`;

/** The tone of a result: the most severe vulnerability. */
function tone(scan: ImageScanSummary): Tone {
  const c = scan.counts;
  if (!c) return scan.state === "failed" ? "warning" : "info";
  if (c.critical > 0 || scan.exploited > 0) return "danger";
  if (c.high > 0) return "warning";
  return scan.total > 0 ? "neutral" : "success";
}

/** The critical and high vulnerabilities as text, for example "2 critical, 4 high". */
function severe(scan: ImageScanSummary): string {
  const c = scan.counts;
  if (!c) return "";
  return [c.critical > 0 ? `${count(c.critical)} critical` : "", c.high > 0 ? `${count(c.high)} high` : ""].filter(Boolean).join(", ");
}

function SeverityBadge({ severity }: { severity: ImageScanSeverity }) {
  return <span className={`badge ${BADGE[severity]}`}>{LABEL[severity]}</span>;
}

/** The result of the last scan of a version, for a cell of a table. */
export function ImageScanResult({ scan }: { scan: ImageScanSummary | null | undefined }) {
  if (!scan) return <span className="muted">Not scanned</span>;
  const running = scan.state === "running";
  if (!scan.counts) {
    return running ? <Status tone="info">Scanning</Status> : <Status tone="warning">Scan failed</Status>;
  }
  const text = severe(scan);
  return (
    <>
      <Status tone={tone(scan)}>{scan.total === 0 ? "No vulnerabilities" : plural(scan.total, "vulnerability", "vulnerabilities")}</Status>
      {text && <span className="cell-sub">{text}</span>}
      {scan.exploited > 0 && <span className="cell-sub text-danger">{plural(scan.exploited, "is", "are")} known to be exploited</span>}
      <span className={`cell-sub${scan.state === "failed" ? " note-warning" : ""}`}>
        {running ? "Scanning now" : scan.state === "failed" ? "The last scan failed" : scan.scannedAt ? `Scanned ${relativeTime(scan.scannedAt)}` : ""}
      </span>
    </>
  );
}

/**
 * The result of the last scan, with a button for the details and a button that scans the
 * current version now. "scan" scans now, and gives the new result. A null "scan" shows no
 * button: for example, no website runs the version.
 */
export function ImageScanCell({ name, summary, load, scan, scanHint }: {
  name: string;
  summary: ImageScanSummary | null | undefined;
  load: (scanId: string) => Promise<ImageScan>;
  scan: (() => Promise<unknown>) | null;
  scanHint?: string;
}) {
  const [open, setOpen] = useState(false);
  const start = useAction(async () => { await scan?.(); });
  const running = summary?.state === "running";
  return (
    <>
      <ImageScanResult scan={summary} />
      <span className="cell-sub">
        {summary && <button type="button" className="btn-link small" onClick={() => setOpen(true)}>Details<span className="visually-hidden"> of the scan of {name}</span></button>}
        {summary && scan && " · "}
        {scan && (
          <button type="button" className="btn-link small" disabled={start.busy || running} title={scanHint} onClick={() => void start.run()}>
            {running || start.busy ? "Scanning…" : "Scan now"}<span className="visually-hidden"> {name}</span>
          </button>
        )}
      </span>
      <FormError error={start.error} />
      {open && summary && <ImageScanDialog title={`Vulnerabilities of ${name}`} load={() => load(summary.id)} onClose={() => setOpen(false)} />}
    </>
  );
}

type Filter = "all" | "fixable" | "exploited";

const keep: Record<Filter, (f: ImageScanFinding) => boolean> = {
  all: () => true,
  fixable: (f) => f.fixedIn !== null,
  exploited: (f) => f.exploited,
};

/** The result of a scan with its vulnerabilities, the most severe first. */
export function ImageScanDialog({ title, load, onClose }: { title: string; load: () => Promise<ImageScan>; onClose: () => void }) {
  const scan = useLoad(load, []);
  const [filter, setFilter] = useState<Filter>("all");
  const s = scan.data;
  const shown = s ? s.findings.filter(keep[filter]) : [];
  return (
    <Modal wide title={title} onClose={onClose} footer={<button type="button" className="btn" onClick={onClose}>Close</button>}>
      <FormError error={scan.error} />
      {!s && !scan.error && <p className="muted">Loading…</p>}
      {s && (
        <>
          <p className="muted small">
            {s.scannedAt ? <>Scanned <time dateTime={s.scannedAt} title={s.scannedAt}>{relativeTime(s.scannedAt)}</time></> : "No complete scan yet"}
            {s.scanner && <> with {s.scanner}</>}
            {s.databaseBuiltAt && <>, with the vulnerability database of {shortDate(s.databaseBuiltAt)}</>}.
            {s.distro && <> Operating system: {s.distro}.</>}
            {" "}Image <code title={s.digest}>{s.digest.replace(/^sha256:/, "").slice(0, 12)}</code>.
          </p>
          {s.state === "running" && <div className="alert alert-info"><p>A scan runs now. The result below is from the scan before it.</p></div>}
          {s.state === "failed" && (
            <div className="alert alert-warning">
              <p><strong>The last scan failed.</strong> {s.error}</p>
              {s.counts && <p>The result below is from the scan before it.</p>}
            </div>
          )}
          {s.counts && (
            <>
              <ul className="inline-list" aria-label="Vulnerabilities of each severity" style={{ display: "flex", flexWrap: "wrap", gap: 8, listStyle: "none", padding: 0, margin: "12px 0" }}>
                {SEVERITIES.map((sev) => <li key={sev}><span className={`badge ${s.counts![sev] > 0 ? BADGE[sev] : "badge-neutral"}`}>{LABEL[sev]} {count(s.counts![sev])}</span></li>)}
              </ul>
              {s.total === 0 ? <p>The scan found no known vulnerabilities in the packages of the image.</p> : (
                <p>
                  {plural(s.fixable, "vulnerability has", "vulnerabilities have")} a fixed version of the package.
                  {s.exploited > 0 && <> <strong className="text-danger">{plural(s.exploited, "vulnerability is", "vulnerabilities are")} known to be exploited.</strong></>}
                  {" "}To fix them, update the base image and the packages of the image, and then use the new version.
                </p>
              )}
            </>
          )}
          {s.findings.length > 0 && (
            <>
              <label className="field-inline" style={{ display: "inline-flex", alignItems: "center", gap: 8, margin: "8px 0" }}>
                <span className="small">Show</span>
                <select className="select" value={filter} onChange={(e) => setFilter(e.target.value as Filter)}>
                  <option value="all">All</option>
                  <option value="fixable">Only with a fixed version</option>
                  <option value="exploited">Only known exploited</option>
                </select>
              </label>
              <TableWrap>
                <table>
                  <thead><tr><th scope="col">Vulnerability</th><th scope="col">Severity</th><th scope="col">Package</th><th scope="col">Fixed in</th></tr></thead>
                  <tbody>
                    {/* The panel can cut two findings to the same texts: the index keeps each key unique. */}
                    {shown.map((f, i) => (
                      <tr key={`${i} ${f.id} ${f.package} ${f.version} ${f.path ?? ""}`}>
                        <td>
                          {f.url ? <a href={f.url} target="_blank" rel="noreferrer noopener"><code>{f.id}</code></a> : <code>{f.id}</code>}
                          {f.exploited && <span className="cell-sub text-danger">Known exploited</span>}
                          {f.title && <span className="cell-sub">{f.title}</span>}
                        </td>
                        <td><SeverityBadge severity={f.severity} /></td>
                        <td>
                          <code>{f.package}</code> <code>{f.version}</code>
                          <span className="cell-sub">{f.type}{f.path && <> · <code style={{ wordBreak: "break-all" }}>{f.path}</code></>}</span>
                        </td>
                        <td>{f.fixedIn ? <code>{f.fixedIn}</code> : <span className="muted">No fix</span>}</td>
                      </tr>
                    ))}
                    {shown.length === 0 && <tr><td colSpan={4} className="muted">No vulnerabilities of this kind.</td></tr>}
                  </tbody>
                </table>
              </TableWrap>
              {s.truncated && <p className="muted small" style={{ marginTop: 8 }}>The list has the {count(s.findings.length)} most severe of the {count(s.total)} vulnerabilities.</p>}
            </>
          )}
        </>
      )}
    </Modal>
  );
}
