import { Download, File, Folder, Upload, X } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { useAction, useLoad } from "../api/hooks";
import { ApiError } from "../api/store";
import {
  listStorageObjects, makeStorageLink, removeStorageObject, STORAGE_LINK_TIMES, uploadStorageObject,
  type StorageBucket, type StorageLink, type StorageObject, type StorageObjectPage,
} from "../api/storage";
import { Card, Field, FormError, Modal, RowMenu, TableWrap } from "../components/ui";
import { bytes, count, longDate, relativeTime } from "../lib/format";
import { CopyField } from "../pages/website/AccessTab";

/** The part of a key or of a folder after the folder that the browser shows. */
const nameIn = (prefix: string, key: string) => key.slice(prefix.length).replace(/\/$/, "");

/** The folder above a folder: "uploads/2026/" gives "uploads/". */
const parentOf = (prefix: string) => {
  const parts = prefix.split("/").filter(Boolean);
  return parts.length > 1 ? `${parts.slice(0, -1).join("/")}/` : "";
};

/** "1 file", "12 files". */
const plural = (n: number, one: string, many: string) => `${count(n)} ${n === 1 ? one : many}`;

type Dialog = { kind: "remove"; object: StorageObject } | { kind: "link"; object: StorageObject };

/**
 * The bucket browser (docs/storage.md#the-bucket-browser): the folders and the objects of a
 * bucket. The panel lists and removes the objects with the panel key of the storage instance.
 * A download or an upload uses a presigned link: the browser sends the file to the S3 endpoint,
 * not to the panel.
 */
export function StorageBrowser({ bucket, onClose }: { bucket: StorageBucket; onClose: () => void }) {
  const id = bucket.id;
  const [prefix, setPrefix] = useState("");
  // The answer keeps its folder: while the next folder loads, the browser does not show the
  // objects of the previous folder.
  const list = useLoad(() => listStorageObjects(id, prefix).then((page) => ({ prefix, page })), [id, prefix]);
  // The next pages of the folder. A page that comes for a different folder is not used.
  const [more, setMore] = useState<{ prefix: string; pages: StorageObjectPage[] }>({ prefix: "", pages: [] });
  const [dialog, setDialog] = useState<Dialog | null>(null);
  const [seconds, setSeconds] = useState(STORAGE_LINK_TIMES[0].seconds);
  const [link, setLink] = useState<StorageLink | null>(null);
  const [uploaded, setUploaded] = useState<string | null>(null);
  const picker = useRef<HTMLInputElement>(null);
  const cardId = `bucket-browser-${id}`;

  useEffect(() => {
    document.getElementById(cardId)?.scrollIntoView?.({ block: "start", behavior: "smooth" });
  }, [cardId]);

  const pages = list.data?.prefix === prefix ? [list.data.page, ...(more.prefix === prefix ? more.pages : [])] : [];
  const objects = pages.flatMap((p) => p.data);
  const folders = [...new Set(pages.flatMap((p) => p.prefixes))];
  const nextToken = pages.at(-1)?.nextToken ?? null;

  const reload = () => {
    setMore({ prefix, pages: [] });
    list.reload();
  };
  const openFolder = (p: string) => {
    setPrefix(p);
    setMore({ prefix: p, pages: [] });
    setUploaded(null);
  };

  const loadMore = useAction(async () => {
    if (!nextToken) return;
    const asked = prefix;
    const page = await listStorageObjects(id, asked, nextToken);
    setMore((m) => (m.prefix === asked ? { prefix: asked, pages: [...m.pages, page] } : m));
  });
  const remove = useAction(async (key: string) => {
    await removeStorageObject(id, key);
    reload();
  });
  // The window opens at the click, so that the browser does not block it. It goes to the link
  // when the panel has it.
  const download = useAction(async (o: StorageObject) => {
    const win = window.open("", "_blank");
    if (!win) throw new ApiError("Your browser blocked the new window. Let this panel open windows, and try again.");
    win.opener = null;
    try {
      const made = await makeStorageLink(id, o.key, "get");
      win.location.href = made.url;
    } catch (e) {
      win.close();
      throw e;
    }
  });
  const makeLink = useAction(async (o: StorageObject, expiresIn: number) => {
    setLink(await makeStorageLink(id, o.key, "get", expiresIn));
  });
  const upload = useAction(async (files: File[]) => {
    const folder = prefix;
    setUploaded(null);
    try {
      for (const f of files) await uploadStorageObject(id, folder + f.name, f);
      setUploaded(`Uploaded ${plural(files.length, "file", "files")} to ${folder ? folder : "the top folder"}.`);
    } finally {
      reload();
    }
  });

  const closeDialog = () => {
    setDialog(null);
    setLink(null);
    setSeconds(STORAGE_LINK_TIMES[0].seconds);
    makeLink.clear();
  };

  const parts = prefix.split("/").filter(Boolean);
  const error = list.error ?? loadMore.error ?? upload.error ?? remove.error ?? download.error;
  const empty = objects.length === 0 && folders.length === 0;

  return (
    <Card
      id={cardId}
      title={`Objects in ${bucket.name}`}
      actions={
        <div className="btn-group">
          <button type="button" className="btn btn-primary" disabled={upload.busy} onClick={() => picker.current?.click()}>
            <Upload size={16} aria-hidden="true" /> {upload.busy ? "Uploading…" : "Upload"}
          </button>
          <input
            ref={picker}
            type="file"
            multiple
            hidden
            aria-label="Upload files"
            onChange={(e) => {
              const files = Array.from(e.target.files ?? []);
              e.target.value = "";
              if (files.length) void upload.run(files);
            }}
          />
          <button type="button" className="btn btn-icon btn-ghost" aria-label={`Close the objects of ${bucket.name}`} title="Close" onClick={onClose}>
            <X size={18} aria-hidden="true" />
          </button>
        </div>
      }
    >
      <div className="card-body" style={{ paddingBottom: 8 }}>
        <FormError error={error} />
        {uploaded && <div className="alert alert-info" role="status"><p>{uploaded}</p></div>}
        <nav aria-label="Folder" className="file-path">
          <button type="button" className="btn btn-sm btn-ghost" aria-current={parts.length === 0 ? "location" : undefined} onClick={() => openFolder("")}>{bucket.name}</button>
          {parts.map((p, i) => {
            const path = `${parts.slice(0, i + 1).join("/")}/`;
            return (
              <span key={path}>
                <span aria-hidden="true">/ </span>
                <button type="button" className="btn btn-sm btn-ghost" aria-current={i === parts.length - 1 ? "location" : undefined} onClick={() => openFolder(path)}>{p}</button>
              </span>
            );
          })}
        </nav>
      </div>
      <TableWrap>
        <table aria-busy={list.loading} className="file-table">
          <thead>
            <tr><th scope="col">Name</th><th scope="col">Size</th><th scope="col">Changed</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr>
          </thead>
          <tbody>
            {prefix && (
              <tr>
                <td colSpan={4}>
                  <button type="button" className="btn btn-sm btn-ghost" onClick={() => openFolder(parentOf(prefix))}>.. (up one folder)</button>
                </td>
              </tr>
            )}
            {folders.map((f) => (
              <tr key={f}>
                <td>
                  <button type="button" className="btn btn-sm btn-ghost" aria-label={`Open the folder ${nameIn(prefix, f)}`} onClick={() => openFolder(f)}>
                    <Folder size={16} aria-hidden="true" /> {nameIn(prefix, f)}
                  </button>
                </td>
                <td>–</td>
                <td>–</td>
                <td />
              </tr>
            ))}
            {objects.map((o) => {
              const name = nameIn(prefix, o.key);
              return (
                <tr key={o.key}>
                  <td>
                    <span style={{ display: "inline-flex", gap: 8, alignItems: "center", paddingLeft: 12, overflowWrap: "anywhere" }}>
                      <File size={16} aria-hidden="true" /> {name}
                    </span>
                  </td>
                  <td className="nowrap">{bytes(o.size)}</td>
                  <td className="nowrap">{o.lastModified ? <span title={longDate(o.lastModified)}>{relativeTime(o.lastModified)}</span> : "–"}</td>
                  <td>
                    <div className="btn-group" style={{ justifyContent: "flex-end", flexWrap: "nowrap" }}>
                      <button type="button" className="btn btn-sm btn-icon" disabled={download.busy} aria-label={`Download ${name}`} title="Download" onClick={() => void download.run(o)}><Download size={16} aria-hidden="true" /></button>
                      <RowMenu
                        label={`More actions for ${name}`}
                        actions={[
                          { label: "Copy link", onSelect: () => { closeDialog(); setDialog({ kind: "link", object: o }); } },
                          { label: "Delete", danger: true, onSelect: () => { closeDialog(); setDialog({ kind: "remove", object: o }); } },
                        ]}
                      />
                    </div>
                  </td>
                </tr>
              );
            })}
            {empty && <tr><td colSpan={4} className="muted">{list.loading ? "Loading…" : list.error ? "The panel could not read this folder." : prefix ? "This folder is empty." : "This bucket is empty."}</td></tr>}
          </tbody>
        </table>
      </TableWrap>
      <div className="card-body" style={{ paddingTop: 12 }}>
        {nextToken && (
          <p style={{ marginBottom: 8 }}>
            <button type="button" className="btn btn-sm" disabled={loadMore.busy} onClick={() => void loadMore.run()}>{loadMore.busy ? "Loading…" : "Load more"}</button>
          </p>
        )}
        <p className="muted small">
          A folder is a part of the names of the objects, for example <code>uploads/</code>. An upload goes from your browser to the storage server with a link that is valid for 15 minutes, and replaces an object with the same name. A link to an object works for each person that has it, until it expires.
        </p>
      </div>

      {dialog?.kind === "remove" && (
        <Modal
          title={`Delete ${nameIn(prefix, dialog.object.key)}?`}
          onClose={closeDialog}
          footer={<><button type="button" className="btn" onClick={closeDialog}>Cancel</button><button type="button" className="btn btn-danger-solid" disabled={remove.busy} onClick={() => { const key = dialog.object.key; closeDialog(); void remove.run(key); }}>Delete object</button></>}
        >
          <p>The panel removes the object <code style={{ overflowWrap: "anywhere" }}>{dialog.object.key}</code> from the bucket {bucket.name}. You cannot restore it. The websites that use the object get errors.</p>
        </Modal>
      )}
      {dialog?.kind === "link" && (
        <Modal
          title={`Link to ${nameIn(prefix, dialog.object.key)}`}
          onClose={closeDialog}
          footer={link
            ? <button type="button" className="btn btn-primary" onClick={closeDialog}>Close</button>
            : <><button type="button" className="btn" onClick={closeDialog}>Cancel</button><button type="submit" form="storage-link" className="btn btn-primary" disabled={makeLink.busy}>Make link</button></>}
        >
          {link ? (
            <>
              <CopyField value={link.url} label="Link" />
              <p className="muted small" style={{ marginTop: 12 }}>The link downloads the object until {longDate(link.expiresAt)} ({relativeTime(link.expiresAt)}). Each person that has the link can download the object. You cannot cancel the link.</p>
            </>
          ) : (
            <form id="storage-link" noValidate onSubmit={(e) => { e.preventDefault(); void makeLink.run(dialog.object, seconds); }}>
              <FormError error={makeLink.error} />
              <Field label="Valid for" hint="A link can be valid for 7 days or less.">
                {(p) => (
                  <select {...p} className="select" value={seconds} onChange={(e) => setSeconds(Number(e.target.value))}>
                    {STORAGE_LINK_TIMES.map((t) => <option key={t.seconds} value={t.seconds}>{t.label}</option>)}
                  </select>
                )}
              </Field>
            </form>
          )}
        </Modal>
      )}
    </Card>
  );
}
