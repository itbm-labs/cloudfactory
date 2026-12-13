import { useState } from "react";
import { useAction } from "../api/hooks";
import { cloneWebsite, type StagingCopy } from "../api/store";
import type { Website } from "../api/types";
import { Field, FormError, Modal } from "./ui";

/**
 * Clones a website to a new domain. The clone is a new live website on the same server, with a
 * copy of the files, the databases, the variables and the cron jobs of the website.
 */
export function CloneWebsiteDialog({ website, onClose, onCloned }: { website: Website; onClose: () => void; onCloned: (clone: StagingCopy) => void }) {
  const [name, setName] = useState("");
  const clone = useAction(cloneWebsite);

  return (
    <Modal
      wide
      title={`Clone ${website.name}`}
      onClose={onClose}
      footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="clone-website" className="btn btn-primary" disabled={clone.busy || name.trim() === ""}>{clone.busy ? "Cloning…" : "Clone website"}</button></>}
    >
      <form id="clone-website" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await clone.run(website.id, name.trim().toLowerCase());
        if (r.ok) onCloned(r.value);
      }}>
        <FormError error={clone.error} shown={["name"]} />
        <p>The panel makes a new website with the new domain, on the same server. The clone gets a copy of the files, the databases, the variables and the cron jobs of {website.name}. The two websites then change separately.</p>
        <Field label="Domain of the clone" hint="For example shop.example.com. Point the DNS records of the domain to the server." error={clone.error?.fields.name}>
          {(p) => <input {...p} className="input" value={name} onChange={(e) => setName(e.target.value)} autoComplete="off" spellCheck={false} placeholder="shop.example.com" />}
        </Field>
        <div className="alert alert-info alert-stack" style={{ marginTop: 14 }}>
          <p><strong>Differences from the source</strong></p>
          <ul className="notice-list">
            <li>The cron jobs of the clone are off. Turn on each cron job that the clone needs.</li>
            <li>The clone does not get the other domains, the SFTP settings or the named networks of {website.name}. It is a member of the network <code>default</code>.</li>
            <li>The data of a Valkey database is not copied. The clone gets a new, empty Valkey database.</li>
            <li>The clone has new database users. The panel shows their passwords once.</li>
          </ul>
        </div>
      </form>
    </Modal>
  );
}
