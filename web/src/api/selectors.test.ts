import { describe, expect, it } from "vitest";
import { limitNotApplied } from "./selectors";
import type { Limits } from "./types";

const limits: Limits = { vcpus: 1, memoryBytes: 1 << 30, diskBytes: 10 << 30, diskIoBytesPerSecond: 50 << 20, diskIops: 0, inodes: 0, processes: 100 };

describe("the limits that the server does not apply", () => {
  it("gives a note only for a limit above 0 in the list of the report", () => {
    const w = { limits, limitsNotApplied: ["diskIoBytesPerSecond" as const, "diskIops" as const] };
    expect(limitNotApplied(w, "diskIoBytesPerSecond")).toBe(true);
    // A limit of 0 is no limit: it has no note, also when the list has it.
    expect(limitNotApplied(w, "diskIops")).toBe(false);
    expect(limitNotApplied(w, "diskBytes")).toBe(false);
  });

  it("gives a note for a files limit of 0 when the website has a disk limit", () => {
    expect(limitNotApplied({ limits, limitsNotApplied: ["inodes"] }, "inodes")).toBe(true);
    expect(limitNotApplied({ limits: { ...limits, diskBytes: 0 }, limitsNotApplied: ["inodes"] }, "inodes")).toBe(false);
    expect(limitNotApplied({ limits: { ...limits, diskBytes: 0, inodes: 1000 }, limitsNotApplied: ["inodes"] }, "inodes")).toBe(true);
  });

  it("gives no note before the first report", () => {
    expect(limitNotApplied({ limits }, "diskBytes")).toBe(false);
  });
});
