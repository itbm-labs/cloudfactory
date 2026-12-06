import { useId, useMemo, useRef, useState } from "react";
import { useAction, useLoad } from "../../api/hooks";
import { iniRange, listPhpIniSettings, parsePhpIni, phpIniText, setPhpIni } from "../../api/php";
import type { Website } from "../../api/types";
import { Card, Field, FormError } from "../../components/ui";

/**
 * The php.ini editor of a PHP website. The panel and the agent check each value with the same
 * table (schema/input-rules.json). The card shows the error of each line, and lists the settings
 * that a website can change.
 */
export function PhpIniCard({ website }: { website: Website }) {
  const [text, setText] = useState(() => phpIniText(website.runtime.phpIni));
  const [local, setLocal] = useState<{ line: number; message: string }[]>([]);
  const settings = useLoad(listPhpIniSettings, []);
  const save = useAction(setPhpIni);
  const area = useRef<HTMLTextAreaElement>(null);
  const listId = useId();
  const parsed = useMemo(() => parsePhpIni(text), [text]);
  const memory = website.limits.memoryBytes;
  const added = (key: string) => Object.hasOwn(parsed.lines, key);

  // The errors of the API have the key "phpIni.KEY". The card shows each with its line. A change
  // of the text removes them, because the lines can then be different.
  const fields = Object.entries(save.error?.fields ?? {}).filter(([k]) => k.startsWith("phpIni."));
  const errors = local.length > 0 ? local : fields.map(([k, message]) => {
    const key = k.slice("phpIni.".length);
    const line = parsed.lines[key] ?? 0;
    return { line, message: line > 0 ? message : `${key}: ${message}` };
  }).sort((a, b) => a.line - b.line);

  function edit(next: string) {
    setText(next);
    setLocal([]);
    save.clear();
  }

  function add(key: string, example: string) {
    if (added(key)) return;
    edit(`${text.trimEnd()}${text.trim() ? "\n" : ""}${key} = ${example}`);
    area.current?.focus();
  }

  return (
    <Card title="php.ini">
      <form className="card-body" noValidate onSubmit={(e) => {
        e.preventDefault();
        const p = parsePhpIni(text);
        setLocal(p.errors);
        save.clear();
        if (p.errors.length === 0) void save.run(website.id, p.values);
      }}>
        <FormError error={save.error} shown={fields.map(([k]) => k)} />
        <Field label="php.ini values" hint="One setting on each line, for example memory_limit = 256M. A line that starts with ; is a comment." error={errors.length > 0 ? (errors.length === 1 ? "1 line has an error." : `${errors.length} lines have an error.`) : undefined}>
          {(p) => <textarea {...p} aria-describedby={[p["aria-describedby"], errors.length > 0 ? listId : ""].filter(Boolean).join(" ") || undefined} ref={area} className="textarea" value={text} onChange={(e) => edit(e.target.value)} rows={8} spellCheck={false} autoCapitalize="none" />}
        </Field>
        {/* A screen reader reads the errors when they come. */}
        <div id={listId} aria-live="polite">
          {errors.length > 0 && (
            <ul aria-label="Errors" style={{ margin: "8px 0 0", paddingLeft: 18, color: "var(--danger)", fontSize: 14 }}>
              {errors.map((e) => (
                <li key={`${e.line}-${e.message}`}>{e.line > 0 ? `Line ${e.line}: ` : ""}{e.message}</li>
              ))}
            </ul>
          )}
        </div>
        <button type="submit" className="btn btn-primary" style={{ marginTop: 14 }} disabled={save.busy}>{save.busy ? "Saving…" : "Save php.ini"}</button>
        {!settings.data && settings.error && (
          <p className="muted" style={{ marginTop: 16 }}>
            The list of settings did not load.{" "}
            <button type="button" className="btn btn-sm" onClick={settings.reload}>Try again</button>
          </p>
        )}
        {settings.data && (
          <details style={{ marginTop: 16 }}>
            <summary>Settings that you can change ({settings.data.length})</summary>
            <ul aria-label="Settings" style={{ listStyle: "none", padding: 0, margin: "8px 0 0" }}>
              {settings.data.map((s) => (
                <li key={s.key} style={{ display: "flex", alignItems: "flex-start", justifyContent: "space-between", gap: 12, padding: "8px 0", borderBottom: "1px solid var(--border)" }}>
                  <span style={{ minWidth: 0 }}>
                    <code>{s.key}</code> <span className="muted" style={{ fontSize: 13.5 }}>{iniRange(s, memory)}</span>
                    <span className="hint" style={{ display: "block", marginTop: 2 }}>{s.description}</span>
                  </span>
                  <button type="button" className="btn btn-sm" disabled={added(s.key)} onClick={() => add(s.key, s.example)} aria-label={`Add ${s.key}`}>
                    {added(s.key) ? "Added" : "Add"}
                  </button>
                </li>
              ))}
            </ul>
          </details>
        )}
      </form>
    </Card>
  );
}
