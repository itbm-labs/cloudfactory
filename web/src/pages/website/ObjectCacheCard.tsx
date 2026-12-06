import { useStore } from "../../api/hooks";
import type { WordPressSite, Website } from "../../api/types";
import { setObjectCache } from "../../api/wordpress";
import { Card, FormError, Status, Toggle } from "../../components/ui";
import { jobActive } from "../../lib/labels";
import { FailedJob, useJob } from "./WordPressTools";

/**
 * The object cache of WordPress: the plugin Redis Object Cache with a Valkey database of the
 * website (docs/wordpress.md#object-cache). The job of the switch also makes or removes the
 * database. The card shows the last job of the switch while it runs, or when it failed.
 */
export function ObjectCacheCard({ website, site, disabled }: { website: Website; site: WordPressSite; disabled: boolean }) {
  const change = useJob((on: boolean) => setObjectCache(website.id, on));
  const last = useStore().jobs.find((j) => j.websiteId === website.id && j.action === "SetWordPressObjectCache");
  const { on, database } = site.objectCache;
  const running = !!last && jobActive(last);
  return (
    <Card title="Object cache" actions={running ? <Status tone="info">Changing</Status> : on ? <Status tone="success">On</Status> : <Status tone="neutral">Off</Status>}>
      <div className="card-body">
        <FormError error={change.error} />
        {change.failed ? <FailedJob job={change.failed} /> : last && (running || last.state === "failed") && <FailedJob job={last} />}
        <div className="row" style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 12 }}>
          <span>Use Valkey for the object cache</span>
          <Toggle checked={on} disabled={disabled || change.busy || running} label="Use Valkey for the object cache" onChange={(v) => void change.run(v)} />
        </div>
        <p className="muted small" style={{ marginTop: 12 }}>
          {on && database
            ? <>WordPress keeps the results of its database queries in the Valkey database <code>{database}</code>. </>
            : <>The plugin Redis Object Cache keeps the results of the database queries of WordPress in a Valkey database of the website. </>}
          Pages that WordPress cannot cache, for example wp-admin and the cart of a shop, get faster. The panel makes the database, and removes it when you turn the object cache off.
        </p>
      </div>
    </Card>
  );
}
