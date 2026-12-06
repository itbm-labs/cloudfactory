import { useEffect, useState } from "react";
import { useAction, useLoad } from "../api/hooks";
import { EDGE_PAGE_NAMES, MAX_MESSAGE, MAX_TITLE, previewEdgePage, readEdgePages, saveEdgePages, type EdgePageName, type EdgePages, type EdgePageText } from "../api/edge";
import { Card, Empty, Field, FormError, Modal } from "../components/ui";

const PAGE_LABELS: Record<EdgePageName, [string, string]> = {
  maintenance: ["Maintenance", "A website in maintenance mode. The owner of the website can replace the message."],
  suspended: ["Suspended", "A website of a suspended customer. The page has a link to sign in to the panel, and the support email."],
  stopped: ["Stopped", "A website that its owner stopped. The page has a link to sign in to the panel, and the support email."],
  newWebsite: ["New website", "The first page of a new PHP website, until the owner uploads the files."],
};

/**
 * A page that the visitors see, in a frame with no scripts and no access to the panel. The page
 * comes from the API, which escapes each text.
 */
export function PagePreview({ title, load, onClose }: { title: string; load: () => Promise<string>; onClose: () => void }) {
  const [html, setHtml] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    let current = true;
    load().then((h) => { if (current) setHtml(h); }, (e: Error) => { if (current) setError(e.message); });
    return () => { current = false; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  return (
    <Modal title={title} onClose={onClose} wide footer={<button type="button" className="btn" onClick={onClose}>Close</button>}>
      {error ? <div className="alert alert-warning"><p>{error}</p></div> : html === null ? <Empty title="Loading the preview" /> : (
        <iframe title={`Preview of the ${title.toLowerCase()}`} sandbox="" srcDoc={html} style={{ display: "block", width: "100%", height: 440, border: "1px solid var(--border)", borderRadius: 8, background: "#f5f6f8" }} />
      )}
    </Modal>
  );
}

/**
 * The texts of the pages that the visitors of a website see in place of the website. An
 * administrator changes the pages of the default brand. A reseller changes the pages of its own
 * brand. Each page also has the name, the colour and the support email of the brand.
 */
export function EdgePagesCard() {
  const load = useLoad(readEdgePages, []);
  // The form starts again with the saved texts. The page that the user changed stays open.
  const [page, setPage] = useState<EdgePageName>("maintenance");
  const [sent, setSent] = useState<number | null>(null);
  if (!load.data) {
    return (
      <Card title="Website pages">
        <div className="card-body">{load.error ? <FormError error={load.error} /> : <p className="muted">Loading…</p>}</div>
      </Card>
    );
  }
  return <EdgePagesForm key={JSON.stringify(load.data.pages)} saved={load.data} page={page} setPage={setPage} sent={sent} onSaved={(r) => { setSent(r.jobs); load.set(r); }} />;
}

function EdgePagesForm({ saved, page, setPage, sent, onSaved }: {
  saved: EdgePages;
  page: EdgePageName;
  setPage: (p: EdgePageName) => void;
  sent: number | null;
  onSaved: (p: EdgePages & { jobs: number }) => void;
}) {
  const [texts, setTexts] = useState<Record<EdgePageName, { title: string; message: string }>>(() =>
    Object.fromEntries(EDGE_PAGE_NAMES.map((p) => [p, { title: saved.pages[p].title ?? "", message: saved.pages[p].message ?? "" }])) as Record<EdgePageName, { title: string; message: string }>);
  const [preview, setPreview] = useState(false);
  const toText = (p: EdgePageName): EdgePageText => ({ title: texts[p].title.trim() || null, message: texts[p].message.trim() || null });
  const save = useAction(async () => {
    onSaved(await saveEdgePages(Object.fromEntries(EDGE_PAGE_NAMES.map((p) => [p, toText(p)]))));
  });
  const text = texts[page];
  const defaults = saved.defaults[page];
  const set = (field: "title" | "message", value: string) => setTexts({ ...texts, [page]: { ...text, [field]: value } });
  const errors = save.error?.fields ?? {};

  return (
    <Card title="Website pages">
      <form className="card-body" noValidate onSubmit={(e) => { e.preventDefault(); void save.run(); }}>
        <FormError error={save.error} shown={Object.keys(errors).filter((k) => k.startsWith(`pages.${page}.`))} />
        <p className="muted" style={{ marginBottom: 14 }}>
          The visitors of a website see these pages in place of the website. Each page has the name and the colour of the brand. The texts are plain text. An empty field uses the text in grey.
        </p>
        <fieldset className="radio-cards" style={{ gridTemplateColumns: "repeat(auto-fit, minmax(150px, 1fr))" }}>
          <legend>Page</legend>
          {EDGE_PAGE_NAMES.map((p) => (
            <label key={p} className="radio-card">
              <input type="radio" name="edge-page" checked={page === p} onChange={() => setPage(p)} />
              <span><strong>{PAGE_LABELS[p][0]}</strong>{(texts[p].title || texts[p].message) && <span>Own text</span>}</span>
            </label>
          ))}
        </fieldset>
        <p className="muted small" style={{ margin: "12px 0" }}>{PAGE_LABELS[page][1]}</p>
        <Field label="Title" error={errors[`pages.${page}.title`]}>
          {(p) => <input {...p} className="input" maxLength={MAX_TITLE} value={text.title} placeholder={defaults.title} onChange={(e) => set("title", e.target.value)} />}
        </Field>
        <Field label="Message" hint="An empty line starts a new paragraph." error={errors[`pages.${page}.message`]}>
          {(p) => <textarea {...p} className="textarea" rows={4} maxLength={MAX_MESSAGE} value={text.message} placeholder={defaults.message} onChange={(e) => set("message", e.target.value)} />}
        </Field>
        {sent !== null && !save.busy && !save.error && (
          <p className="muted small" role="status" style={{ marginTop: 12 }}>
            Saved. {sent > 0 ? `${sent} ${sent === 1 ? "website that shows a page now gets" : "websites that show a page now get"} the new page.` : "The websites get the new pages with their next change."}
          </p>
        )}
        <div style={{ display: "flex", flexWrap: "wrap", gap: 8, marginTop: 14 }}>
          <button type="submit" className="btn btn-primary" disabled={save.busy}>{save.busy ? "Saving…" : "Save pages"}</button>
          <button type="button" className="btn" onClick={() => setPreview(true)}>Preview {PAGE_LABELS[page][0].toLowerCase()} page</button>
        </div>
      </form>
      {preview && <PagePreview title={`${PAGE_LABELS[page][0]} page`} load={() => previewEdgePage(page, toText(page))} onClose={() => setPreview(false)} />}
    </Card>
  );
}
