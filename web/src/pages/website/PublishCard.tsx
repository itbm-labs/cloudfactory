import { useState } from "react";
import { Link } from "react-router-dom";
import { useStore } from "../../api/hooks";
import type { Website } from "../../api/types";
import { publishStagingCopy, type StagingPublish } from "../../api/wordpress";
import { Card, ConfirmButton, FormError, Status } from "../../components/ui";
import { jobActive } from "../../lib/labels";
import { FailedJob, useJob } from "./WordPressTools";

const check = { width: 18, height: 18, accentColor: "var(--primary)" } as const;

/**
 * The publish of a staging copy to its live site (docs/wordpress.md#publish-a-staging-copy). The
 * agent saves a restore point of the live site first. The job is a job of the live site, so the
 * card finds the last publish of this copy in the jobs of the live site, by its title.
 */
export function PublishCard({ website, disabled }: { website: Website; disabled: boolean }) {
  const state = useStore();
  const [parts, setParts] = useState<StagingPublish>({ files: true, uploads: false, database: false });
  const publish = useJob(() => publishStagingCopy(website.id, parts));
  const liveId = website.stagingOf;
  if (!liveId) return null;
  const live = state.websites.find((w) => w.id === liveId);
  const liveName = live?.name ?? "the live site";
  const publishes = state.jobs.filter((j) => j.websiteId === liveId && j.action === "PublishStagingCopy");
  // A live site can have more than one staging copy. A copy with the same name can be newer
  // than an old job.
  const last = publishes.find((j) => j.title.startsWith(`Publish ${website.name} to `) && Date.parse(j.createdAt) >= Date.parse(website.createdAt));
  // The panel publishes one copy at a time to a live site.
  const running = publishes.some(jobActive);
  const liveReady = live?.status === "running";
  const none = !parts.files && !parts.database;
  const set = (k: keyof StagingPublish) => (e: React.ChangeEvent<HTMLInputElement>) => {
    const next = { ...parts, [k]: e.target.checked };
    // The uploads go only with the files.
    setParts(k === "files" && !e.target.checked ? { ...next, uploads: false } : next);
  };
  const names = [parts.files && "files", parts.uploads && "uploads", parts.database && "database"].filter((n): n is string => !!n);
  const what = names.length > 1 ? `${names.slice(0, -1).join(", ")} and ${names.at(-1)}` : names[0] ?? "";

  return (
    <Card title="Publish to the live site" actions={running ? <Status tone="info">Publishing</Status> : undefined}>
      <div className="card-body">
        <p>
          The changes of this staging copy go to{" "}
          {live ? <Link to={`/websites/${encodeURIComponent(live.id)}/wordpress`}>{liveName}</Link> : liveName}.
          {" "}The panel saves a restore point of the live site first. When the publish or the health check after it fails, the panel puts back the restore point.
        </p>
        <FormError error={publish.error} />
        {publish.failed ? <FailedJob job={publish.failed} /> : last && (jobActive(last) || last.state === "failed") && <FailedJob job={last} />}
        {!live && <p className="muted small">The live site is not available to you, so you cannot publish this copy.</p>}
        {live && !liveReady && <p className="muted small">{liveName} does not run. Start it to publish this copy.</p>}
        <fieldset style={{ border: 0, padding: 0, margin: "14px 0" }}>
          <legend className="visually-hidden">What goes to the live site</legend>
          <label style={{ display: "flex", gap: 8, alignItems: "flex-start", marginBottom: 8 }}>
            <input type="checkbox" style={check} checked={parts.files} onChange={set("files")} />
            <span>Files<br /><span className="muted small">WordPress, the plugins and the themes. wp-config.php of the live site stays.</span></span>
          </label>
          <label style={{ display: "flex", gap: 8, alignItems: "flex-start", marginBottom: 8 }}>
            <input type="checkbox" style={check} checked={parts.uploads} disabled={!parts.files} onChange={set("uploads")} />
            <span>Uploads<br /><span className="muted small">The media of the copy. A file of the copy replaces the file of the live site with the same name. The other uploads of the live site stay.</span></span>
          </label>
          <label style={{ display: "flex", gap: 8, alignItems: "flex-start" }}>
            <input type="checkbox" style={check} checked={parts.database} onChange={set("database")} />
            <span>Database<br /><span className="muted small">The posts, the pages, the settings and the users of the copy.</span></span>
          </label>
        </fieldset>
        {parts.database && (
          <div className="alert alert-warning" role="status" style={{ marginBottom: 14 }}>
            <p><strong>The database of the copy replaces the database of {liveName}.</strong> The posts, comments, orders and users that the live site got after you made the copy go.</p>
          </div>
        )}
        <ConfirmButton
          className="btn btn-primary"
          disabled={disabled || none || publish.busy || running || !liveReady}
          title={`Publish to ${liveName}?`}
          confirm="Publish"
          onConfirm={() => publish.run()}
          message={<>
            <p>The {what} of this staging copy go to {liveName}.</p>
            <p>The restore point does not have the uploads. A roll back on the WordPress tab of the live site puts back the files and the database, and the uploads of the copy stay.</p>
          </>}
        >
          {publish.busy || running ? "Publishing…" : "Publish to live"}
        </ConfirmButton>
        {last?.state === "succeeded" && !publish.busy && (
          <p className="muted small" style={{ marginTop: 10 }}>The last publish is complete. To undo it, roll back on the WordPress tab of {liveName}.</p>
        )}
      </div>
    </Card>
  );
}
