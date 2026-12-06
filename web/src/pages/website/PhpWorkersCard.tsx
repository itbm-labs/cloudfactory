import { useState } from "react";
import { useAction } from "../../api/hooks";
import { setPhpWorkers } from "../../api/php";
import type { Plan, Website } from "../../api/types";
import { Card, Field, FormError } from "../../components/ui";

/** The default of the plan limit php_workers (App\Plans\Features\PhpWorkers). */
const DEFAULT_LIMIT = 10;

/**
 * The PHP worker limit of a PHP website: the PHP-FPM processes of Apache, or the PHP threads of
 * FrankenPHP. Each worker answers one request at a time. The plan gives the largest number, and
 * the website can use a smaller number (docs/php.md#php-workers).
 */
export function PhpWorkersCard({ website, plan }: { website: Website; plan?: Plan }) {
  // The API gives the limit of the plan of the website. An owner cannot always read that plan.
  const limit = website.runtime.phpWorkersLimit ?? DEFAULT_LIMIT;
  const own = website.runtime.phpWorkers ?? null;
  const used = Math.min(own ?? limit, limit);
  const [value, setValue] = useState(own === null ? "" : String(own));
  const save = useAction(setPhpWorkers);
  const text = value.trim();
  // An empty field gives the limit of the plan. Other text that is not a whole number is an error.
  const bad = text !== "" && !/^[1-9][0-9]{0,2}$/.test(text);
  const next = text === "" ? null : Number(text);
  const frankenWorker = website.runtime.kind === "frankenphp" && website.runtime.workerMode;

  return (
    <Card title="PHP workers">
      <form className="card-body" noValidate onSubmit={(e) => { e.preventDefault(); if (!bad) void save.run(website.id, next); }}>
        <FormError error={save.error} shown={["phpWorkers"]} />
        <p style={{ margin: "0 0 12px" }}>
          The website answers <strong>{used}</strong> PHP {used === 1 ? "request" : "requests"} at the same time. The {plan?.name ?? "website"} plan permits {limit}.
        </p>
        <Field label="Number of PHP workers" hint={<>Each worker answers one request at a time and uses memory. A smaller number keeps the website in its memory limit. Leave the field empty to use the limit of the plan.{frankenWorker ? " In worker mode, FrankenPHP has one more thread for the PHP files that are not the worker script." : ""}</>} error={bad ? `Enter a whole number from 1 to ${limit}, or leave the field empty.` : save.error?.fields.phpWorkers}>
          {(p) => <input {...p} className="input" type="text" inputMode="numeric" autoComplete="off" placeholder={String(limit)} style={{ maxWidth: 160 }} value={value} onChange={(e) => { setValue(e.target.value); save.clear(); }} />}
        </Field>
        <button type="submit" className="btn" style={{ marginTop: 12 }} disabled={save.busy || bad || next === own}>
          {save.busy ? "Saving…" : "Save PHP workers"}
        </button>
      </form>
    </Card>
  );
}
