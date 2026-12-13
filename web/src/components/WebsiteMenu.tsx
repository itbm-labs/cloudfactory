import { MoreHorizontal } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { useNavigate } from "react-router-dom";
import { useStore } from "../api/hooks";
import { createStagingCopy, deleteWebsite, setPower, type StagingCopy } from "../api/store";
import type { Website } from "../api/types";
import { CloneWebsiteDialog } from "./CloneWebsiteDialog";
import { showCopyStarted } from "./CopyStartedModal";
import { MoveWebsiteDialog } from "./MoveWebsiteDialog";
import { Modal } from "./ui";

/** The actions menu of a website (FR-204, FR-205). */
export function WebsiteMenu({ website, bordered = false }: { website: Website; bordered?: boolean }) {
  const [open, setOpen] = useState(false);
  const [confirm, setConfirm] = useState<null | "stop" | "delete" | "move" | "clone">(null);
  const admin = useStore().session.user.role === "administrator";
  // A member with a list of websites cannot add websites, also not a staging copy or a clone (EnsureWebsiteList).
  const limited = useStore().session.user.limitedWebsites ?? false;
  const [typed, setTyped] = useState("");
  const [error, setError] = useState<{ title: string; text: string } | null>(null);
  // Batch 2, finding 11: show the error of each action.
  const attempt = (title: string, fn: () => unknown) => {
    void (async () => {
      try {
        await fn();
      } catch (e) {
        setError({ title, text: (e as Error).message });
      }
    })();
  };
  const ref = useRef<HTMLDivElement>(null);
  const navigate = useNavigate();

  useEffect(() => {
    if (!open) return;
    const close = (e: MouseEvent) => !ref.current?.contains(e.target as Node) && setOpen(false);
    const esc = (e: KeyboardEvent) => e.key === "Escape" && setOpen(false);
    document.addEventListener("mousedown", close);
    document.addEventListener("keydown", esc);
    return () => {
      document.removeEventListener("mousedown", close);
      document.removeEventListener("keydown", esc);
    };
  }, [open]);

  const item = (label: string, action: () => void, disabled = false, danger = false) => (
    <li role="none">
      <button
        type="button"
        role="menuitem"
        disabled={disabled}
        className={danger ? "text-danger" : ""}
        onClick={() => {
          setOpen(false);
          action();
        }}
      >
        {label}
      </button>
    </li>
  );

  const running = website.status === "running";
  // A website that moves accepts no change until the move is complete.
  const moving = website.status === "moving";
  const busy = website.status === "starting" || website.status === "stopping" || moving;
  // The panel copies a website only when it runs or is stopped (WebsiteCopy::check).
  const notReady = moving || website.status === "starting" || website.status === "failed";

  return (
    <div className="menu" ref={ref}>
      <button
        type="button"
        className={`btn btn-icon${bordered ? "" : " btn-ghost"}`}
        aria-label={`More actions for ${website.name}`}
        aria-haspopup="menu"
        aria-expanded={open}
        onClick={() => setOpen((o) => !o)}
      >
        <MoreHorizontal size={18} aria-hidden="true" />
      </button>
      {open && (
        <ul className="context-menu menu-list" role="menu">
          {item("Open", () => navigate(`/websites/${website.id}`))}
          {running
            ? item("Stop", () => setConfirm("stop"), busy)
            : item("Start", () => attempt("Cannot start the website", () => setPower(website.id, "start")), busy)}
          {item("Restart", () => attempt("Cannot restart the website", () => setPower(website.id, "restart")), !running || moving)}
          {!limited && item("Make staging copy", () => attempt("Cannot make a staging copy", async () => {
            const { websiteId, name, credentials, wordpress } = await createStagingCopy(website.id);
            // The API shows the passwords of the new database users once.
            if (credentials?.length) showCopyStarted({ websiteId, name, source: website.name, credentials, wordpress });
            else navigate(`/websites/${websiteId}`);
          }), !!website.stagingOf || !!website.previewOf || notReady)}
          {!limited && website.kind === "public" && item("Clone website", () => setConfirm("clone"), !!website.stagingOf || !!website.previewOf || notReady)}
          {admin && item("Move to a different server", () => setConfirm("move"), website.status !== "running" && website.status !== "stopped")}
          {item("Remove website", () => setConfirm("delete"), moving, true)}
        </ul>
      )}
      {error && (
        <Modal title={error.title} onClose={() => setError(null)} footer={<button type="button" className="btn" onClick={() => setError(null)}>Close</button>}>
          <p>{error.text}</p>
        </Modal>
      )}
      {confirm === "move" && <MoveWebsiteDialog website={website} onClose={() => setConfirm(null)} />}
      {confirm === "clone" && <CloneWebsiteDialog website={website} onClose={() => setConfirm(null)} onCloned={(c: StagingCopy) => {
        setConfirm(null);
        // The API shows the passwords of the new database users once.
        if (c.credentials?.length) showCopyStarted({ websiteId: c.websiteId, name: c.name, source: website.name, credentials: c.credentials, wordpress: c.wordpress, clone: true });
        else navigate(`/websites/${c.websiteId}`);
      }} />}
      {confirm === "stop" && (
        <Modal
          title={`Stop ${website.name}?`}
          onClose={() => setConfirm(null)}
          footer={
            <>
              <button type="button" className="btn" onClick={() => setConfirm(null)}>Cancel</button>
              <button type="button" className="btn btn-danger-solid" onClick={() => { setConfirm(null); attempt("Cannot stop the website", () => setPower(website.id, "stop")); }}>Stop website</button>
            </>
          }
        >
          <p>Visitors see an error page until you start the website again. The files and the databases stay.</p>
        </Modal>
      )}
      {confirm === "delete" && (
        <Modal
          title={`Remove ${website.name}?`}
          onClose={() => { setConfirm(null); setTyped(""); }}
          footer={
            <>
              <button type="button" className="btn" onClick={() => { setConfirm(null); setTyped(""); }}>Cancel</button>
              <button
                type="button"
                className="btn btn-danger-solid"
                disabled={typed !== website.name}
                onClick={() => {
                  setConfirm(null);
                  // A failed job shows in the notifications. A refusal shows here, so the page
                  // changes only after the panel accepts the removal.
                  attempt("Cannot remove the website", async () => {
                    const { job } = await deleteWebsite(website.id);
                    void job.catch(() => {});
                    navigate("/websites");
                  });
                }}
              >
                Remove website
              </button>
            </>
          }
        >
          <p>This removes the container, the files and the databases of the website. The backups stay for the retention period.</p>
          <div className="field">
            <label htmlFor="confirm-name">Type <strong>{website.name}</strong> to confirm</label>
            <input id="confirm-name" className="input" value={typed} onChange={(e) => setTyped(e.target.value)} autoComplete="off" />
          </div>
        </Modal>
      )}
    </div>
  );
}
