import type { PlanWordPressDefaults } from "../api/types";
import { Field } from "../components/ui";

/** The text of the plugins field: the slugs with a space between them. */
export function pluginsText(defaults: PlanWordPressDefaults | undefined): string {
  return (defaults?.plugins ?? []).join(" ");
}

/** The defaults from the two fields. Spaces and commas separate the plugins. */
export function wordPressDefaults(plugins: string, theme: string): PlanWordPressDefaults {
  return { plugins: plugins.split(/[\s,]+/).filter(Boolean), theme: theme.trim() || null };
}

/**
 * The sentence for an install of WordPress, or "" when the plan has no defaults: "The plan also
 * installs the plugins wordfence and redis-cache, and the theme astra."
 */
export function planDefaultsText(defaults: PlanWordPressDefaults | undefined): string {
  const plugins = defaults?.plugins ?? [];
  const parts = [
    plugins.length > 0 ? `the ${plugins.length === 1 ? "plugin" : "plugins"} ${new Intl.ListFormat("en-GB").format(plugins)}` : "",
    defaults?.theme ? `the theme ${defaults.theme}` : "",
  ].filter(Boolean);
  return parts.length > 0 ? `The plan also installs ${parts.join(", and ")}.` : "";
}

/** The error of a field of the defaults: "wordpressDefaults.plugins.N", "wordpressDefaults.theme". */
function firstError(errors: Record<string, string> | undefined, prefix: string): string | undefined {
  const key = Object.keys(errors ?? {}).find((k) => k === prefix || k.startsWith(`${prefix}.`));
  return key ? errors![key] : undefined;
}

/** The keys of the errors that these fields show, for FormError. */
export function wordPressDefaultsErrorKeys(errors: Record<string, string> | undefined): string[] {
  return Object.keys(errors ?? {}).filter((k) => k === "wordpressDefaults" || k.startsWith("wordpressDefaults."));
}

/**
 * The plugins and the theme that the panel installs in each new WordPress site of a plan
 * (docs/wordpress.md#defaults-of-a-plan).
 */
export function PlanWordPressFields({ plugins, theme, errors, onChange }: {
  plugins: string;
  theme: string;
  errors?: Record<string, string>;
  onChange: (plugins: string, theme: string) => void;
}) {
  const themeError = firstError(errors, "wordpressDefaults.theme");
  const pluginsError = firstError(errors, "wordpressDefaults.plugins") ?? errors?.wordpressDefaults;
  return (
    <fieldset className="form-section">
      <legend>New WordPress sites</legend>
      <p className="hint">The plugins and the theme that the panel installs in each new WordPress site of the plan. The current sites do not change.</p>
      <div className="form-row">
        <Field label="Plugins" hint="Up to 10 names from WordPress.org, for example wordfence redis-cache. They install before the plugins that the owner selects." error={pluginsError}>
          {(p) => <input {...p} className="input" value={plugins} spellCheck={false} autoCapitalize="off" onChange={(e) => onChange(e.target.value, theme)} />}
        </Field>
        <Field label="Theme" hint="A name from WordPress.org, for example astra. The panel activates it. Empty: the WordPress default theme." error={themeError}>
          {(p) => <input {...p} className="input" value={theme} spellCheck={false} autoCapitalize="off" onChange={(e) => onChange(plugins, e.target.value)} />}
        </Field>
      </div>
    </fieldset>
  );
}
