// The live view of the log search. The panel has no stream of the logs: every 3 seconds the
// view sends the same search again, with "from" at the time of the newest entry that it has,
// and puts the new entries at the top of the list.

import { useEffect, useRef, useState, type RefObject } from "react";
import { ApiError, searchLogs } from "../api/store";
import type { LogEntry, LogQuery } from "../api/types";

/** The time between two requests. */
export const LIVE_INTERVAL_MS = 3000;
/** The longest time between two requests after failed requests. */
export const LIVE_MAX_WAIT_MS = 30_000;
/** The live view keeps the newest entries only, at most this number. */
export const LIVE_MAX = 500;
/** The first page of the live view, as large as a page of the search. */
const FIRST_PAGE = 50;
/**
 * A request also asks for the last second before the newest entry, because an entry of the
 * same time can come late. The view removes the duplicates.
 */
const OVERLAP_MS = 1000;
/** The list is at its newest end when it is at most this number of pixels from the top. */
const TOP_PX = 24;

export type LogTarget = { websiteId: string } | { serverId: string };

/** Why the view does not add new entries to the list. */
export type LivePause = "hidden" | "scroll" | "manual";

export interface LiveLogs {
  /** The newest entry first. */
  entries: LogEntry[];
  /** True until the first page loads. */
  loading: boolean;
  /** Null when the view adds new entries. */
  paused: LivePause | null;
  /** The new entries that came while the view was paused. Resume adds them to the list. */
  waiting: number;
  /** True when more new entries came while the view was paused than "waiting" counts. */
  waitingMore: boolean;
  /** The new entries that the view added to the list since it started. */
  added: number;
  /** The old entries that the view removed from the list, to keep LIVE_MAX entries. */
  dropped: number;
  /** True when a request found more than LIVE_MAX new entries. The view did not get the older of them. */
  skipped: boolean;
  /** The error of the last request. The view keeps its entries. */
  error: ApiError | null;
  /** The seconds until the next try after a failed request. */
  retrySeconds: number | null;
  /** True after an error that a new try cannot correct, for example an invalid filter. A change of the search starts again. */
  halted: boolean;
  pause(): void;
  /** Adds the waiting entries and goes to the top of the list. */
  resume(): void;
  /** The element that shows the entries. The view pauses when it scrolls away from the top. */
  viewRef: RefObject<HTMLDivElement | null>;
}

type View = Omit<LiveLogs, "pause" | "resume" | "viewRef">;

const START: View = {
  entries: [], loading: true, paused: null, waiting: 0, waitingMore: false, added: 0, dropped: 0, skipped: false, error: null, retrySeconds: null, halted: false,
};

/** The same time, source and text, or the same request, is the same entry. */
export function entryKey(e: LogEntry): string {
  return JSON.stringify([e.at, e.source, e.text, e.access]);
}

/** The time in milliseconds. The agent gives nanoseconds, and some browsers read only three digits. */
function time(at: string): number {
  return Date.parse(at.replace(/(\.\d{3})\d+/, "$1")) || 0;
}

const newestFirst = (a: LogEntry, b: LogEntry) => time(b.at) - time(a.at);

/**
 * The live view of a search. When "on" is true, the hook loads the first page of the search
 * and then asks for new entries. A change of the target or of the query starts again. The
 * query has no "from": the view starts from the newest entry.
 */
export function useLiveLogs(target: LogTarget, query: LogQuery, on: boolean): LiveLogs {
  const targetKey = "websiteId" in target ? `w:${target.websiteId}` : `s:${target.serverId}`;
  const queryKey = JSON.stringify(query);
  const viewRef = useRef<HTMLDivElement>(null);
  const [view, setView] = useState<View>(START);
  const control = useRef<{ pause(): void; resume(): void } | null>(null);

  useEffect(() => {
    if (!on) return;
    const run = startLive(target, query, viewRef, setView);
    control.current = run;
    return () => {
      run.stop();
      control.current = null;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [on, targetKey, queryKey]);

  return { ...view, pause: () => control.current?.pause(), resume: () => control.current?.resume(), viewRef };
}

/** One run of the live view, from the start to a change of the search or the unmount. */
function startLive(target: LogTarget, query: LogQuery, viewRef: RefObject<HTMLDivElement | null>, publish: (v: View) => void) {
  let stopped = false;
  let busy = false;
  let timer: ReturnType<typeof setTimeout> | undefined;
  let failures = 0;
  // The time of the next try after a failed request.
  let retryAt = 0;
  let halted = false;
  let loading = true;
  let rows: LogEntry[] = [];
  // The new entries while the view is paused, at most LIVE_MAX, and the number of all of them.
  let waiting: LogEntry[] = [];
  let waitingCount = 0;
  let waitingMore = false;
  let added = 0;
  let dropped = 0;
  let skipped = false;
  let keys = new Set<string>();
  let error: ApiError | null = null;
  let retrySeconds: number | null = null;
  let manual = false;
  let scrolled = false;
  let hidden = document.visibilityState === "hidden";

  const show = () => publish({
    entries: rows, loading: loading && !error, paused: hidden ? "hidden" : manual ? "manual" : scrolled ? "scroll" : null,
    waiting: waitingCount, waitingMore, added, dropped, skipped, error, retrySeconds, halted,
  });

  const newest = (): number | null => {
    const times = [rows[0], waiting[0]].filter((e) => e !== undefined).map((e) => time(e.at));
    return times.length ? Math.max(...times) : null;
  };

  /**
   * Adds the entries that the view does not have. "more" is true when the answer did not have
   * all the new entries. Gives false when all of them are duplicates.
   */
  const add = (entries: LogEntry[], first: boolean, more: boolean): boolean => {
    const fresh: LogEntry[] = [];
    for (const e of entries) {
      const k = entryKey(e);
      if (!keys.has(k)) {
        keys.add(k);
        fresh.push(e);
      }
    }
    if (more) skipped = true;
    if (fresh.length === 0) return more;
    if (!first && (manual || scrolled)) {
      waitingCount += fresh.length;
      waitingMore ||= more;
      waiting = [...fresh, ...waiting].sort(newestFirst);
      if (waiting.length > LIVE_MAX) {
        waiting = waiting.slice(0, LIVE_MAX);
        keys = new Set([...rows, ...waiting].map(entryKey));
      }
      return true;
    }
    if (!first) added += fresh.length;
    const all = [...fresh, ...rows].sort(newestFirst);
    rows = all.slice(0, LIVE_MAX);
    if (all.length > rows.length) {
      dropped += all.length - rows.length;
      keys = new Set([...rows, ...waiting].map(entryKey));
    }
    return true;
  };

  /** Puts the waiting entries in the list. */
  const merge = () => {
    if (waitingCount === 0) return;
    const all = [...waiting, ...rows].sort(newestFirst);
    rows = all.slice(0, LIVE_MAX);
    dropped += all.length - rows.length + waitingCount - waiting.length;
    added += waitingCount;
    waiting = [];
    waitingCount = 0;
    waitingMore = false;
    keys = new Set(rows.map(entryKey));
  };

  const schedule = (ms: number) => {
    clearTimeout(timer);
    if (!stopped && !hidden) timer = setTimeout(poll, ms);
  };

  function poll() {
    if (stopped || halted || hidden || busy) return;
    busy = true;
    const from = newest();
    const request: LogQuery = loading || from === null
      ? { ...query, limit: FIRST_PAGE }
      : { ...query, from: new Date(from - OVERLAP_MS).toISOString(), limit: LIVE_MAX };
    searchLogs(target, request).then(
      (r) => {
        busy = false;
        if (stopped) return;
        const first = loading;
        // A next page after "from": more than LIVE_MAX new entries came, and the answer has the newest of them.
        const more = request.from !== undefined && Boolean(r.next);
        const changed = add(r.entries, first, more) || first || error !== null;
        loading = false;
        failures = 0;
        error = null;
        retrySeconds = null;
        if (changed) show();
        schedule(LIVE_INTERVAL_MS);
      },
      (e: unknown) => {
        busy = false;
        if (stopped) return;
        error = e instanceof ApiError ? e : new ApiError((e as Error).message);
        // A new try of an invalid search gets the same answer.
        if (Object.keys(error.fields).length > 0) {
          halted = true;
          retrySeconds = null;
          show();
          return;
        }
        failures++;
        // 3, 6, 12 and 24 seconds, then 30 seconds. A 429 waits in the same way.
        const wait = Math.min(LIVE_INTERVAL_MS * 2 ** (failures - 1), LIVE_MAX_WAIT_MS);
        retryAt = Date.now() + wait;
        retrySeconds = wait / 1000;
        show();
        schedule(wait);
      },
    );
  }

  const onScroll = () => {
    const away = (viewRef.current?.scrollTop ?? 0) > TOP_PX;
    if (away === scrolled) return;
    scrolled = away;
    if (!away && !manual) merge();
    show();
  };

  const onVisibility = () => {
    const now = document.visibilityState === "hidden";
    if (now === hidden) return;
    hidden = now;
    clearTimeout(timer);
    if (!hidden) {
      // When the page is visible again, the view asks for the new entries at once. After a
      // failed request, it waits until the time of the next try.
      const wait = failures > 0 ? retryAt - Date.now() : 0;
      if (wait > 0) {
        retrySeconds = Math.ceil(wait / 1000);
        schedule(wait);
      } else {
        poll();
      }
    }
    show();
  };

  const element = viewRef.current;
  element?.addEventListener("scroll", onScroll, { passive: true });
  document.addEventListener("visibilitychange", onVisibility);
  if (element) element.scrollTop = 0;
  show();
  poll();

  return {
    pause() {
      if (manual) return;
      manual = true;
      show();
    },
    resume() {
      manual = false;
      scrolled = false;
      merge();
      if (viewRef.current) viewRef.current.scrollTop = 0;
      show();
    },
    stop() {
      stopped = true;
      clearTimeout(timer);
      element?.removeEventListener("scroll", onScroll);
      document.removeEventListener("visibilitychange", onVisibility);
    },
  };
}
