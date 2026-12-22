// The PHP settings of a website: the php.ini settings that a website can change (the table phpIni
// of schema/input-rules.json), and the change of the php.ini values. The page loads the settings
// when it opens, so they are not in the state of the store.

import * as live from "./live";
import { ApiError, track } from "./store";

export interface PhpIniSetting {
  key: string;
  type: "bool" | "enum" | "int" | "size" | "timezone";
  description: string;
  /** A valid value, for example "256M". */
  example: string;
  /** The range of an int (in its unit) or of a size (in bytes). */
  min: number | null;
  max: number | null;
  unit: "bytes" | "megabytes" | "seconds" | null;
  /** The values of an enum, or On and Off for a bool. */
  values: string[] | null;
  /** The value cannot be more than the memory limit of the website. */
  memoryBound: boolean;
}

async function call<T>(fn: () => Promise<T>): Promise<T> {
  try {
    return await fn();
  } catch (e) {
    if (e instanceof live.LiveError) throw new ApiError(e.message, e.fields, e.status);
    throw e;
  }
}

export const listPhpIniSettings = () =>
  call(() => live.request<{ data: PhpIniSetting[] }>("GET", "/php-ini-settings")).then((r) => r.data);

/** Changes the PHP extensions of a website: only the extensions of its plan. */
export const setPhpExtensions = (websiteId: string, extensions: string[]) =>
  call(() => live.request<{ job: live.ApiJob | null }>("PUT", `/websites/${encodeURIComponent(websiteId)}/runtime`, { extensions })).then((r) => track(r.job));

/** Changes the php.ini values of a website. The agent starts a new container with them. */
export const setPhpIni = (websiteId: string, phpIni: Record<string, string>) =>
  call(() => live.request<{ job: live.ApiJob | null }>("PUT", `/websites/${encodeURIComponent(websiteId)}/runtime`, { phpIni })).then((r) => track(r.job));

/** Changes the number of PHP workers of a website. Null gives it the limit of its plan. */
export const setPhpWorkers = (websiteId: string, phpWorkers: number | null) =>
  call(() => live.request<{ job: live.ApiJob | null }>("PUT", `/websites/${encodeURIComponent(websiteId)}/runtime`, { phpWorkers })).then((r) => track(r.job));

/** The text of the editor for the values of a website: one "key = value" line for each value. */
export const phpIniText = (values: Record<string, string>) =>
  Object.entries(values).map(([k, v]) => `${k} = ${v}`).join("\n");

export interface ParsedPhpIni {
  values: Record<string, string>;
  /** The line number (from 1) of each key. */
  lines: Record<string, number>;
  /** The errors of lines that are not "key = value", or that repeat a key. */
  errors: { line: number; message: string }[];
}

/**
 * Reads the text of the editor. An empty line and a line that starts with ";" (a comment) are
 * not values. Quotes around a value are not necessary: the agent writes them.
 */
export function parsePhpIni(text: string): ParsedPhpIni {
  const out: ParsedPhpIni = { values: {}, lines: {}, errors: [] };
  text.split("\n").forEach((raw, i) => {
    const line = raw.trim();
    if (!line || line.startsWith(";")) return;
    const at = line.indexOf("=");
    const key = at < 0 ? "" : line.slice(0, at).trim();
    if (!key) {
      out.errors.push({ line: i + 1, message: "Write the setting as key = value, for example memory_limit = 256M." });
      return;
    }
    if (Object.hasOwn(out.lines, key)) {
      out.errors.push({ line: i + 1, message: `${key} is also on line ${out.lines[key]}. Remove one of the two lines.` });
      return;
    }
    let value = line.slice(at + 1).trim();
    if (value.length >= 2 && value.startsWith('"') && value.endsWith('"')) value = value.slice(1, -1);
    out.values[key] = value;
    out.lines[key] = i + 1;
  });
  return out;
}

/** A size for a person: "16M" for 16777216. */
function iniSize(bytes: number): string {
  for (const [suffix, scale] of [["G", 1024 ** 3], ["M", 1024 ** 2], ["K", 1024]] as const) {
    if (bytes >= scale && bytes % scale === 0) return `${bytes / scale}${suffix}`;
  }
  return String(bytes);
}

/** The permitted values of a setting for a website with this memory limit, for example "1 to 3600 seconds". */
export function iniRange(s: PhpIniSetting, memoryBytes: number): string {
  switch (s.type) {
    case "bool":
      return "On or Off";
    case "enum":
      return (s.values ?? []).join(" · ");
    case "timezone":
      return "A time zone";
    case "size": {
      const max = s.memoryBound ? Math.min(s.max ?? memoryBytes, memoryBytes) : (s.max ?? 0);
      return `${iniSize(s.min ?? 0)} to ${iniSize(max)}`;
    }
    case "int": {
      const max = s.memoryBound && s.unit === "megabytes" ? Math.max(s.min ?? 0, Math.min(s.max ?? 0, Math.floor(memoryBytes / 1024 ** 2))) : (s.max ?? 0);
      return `${s.min} to ${max}${s.unit ? ` ${s.unit}` : ""}`;
    }
  }
}
