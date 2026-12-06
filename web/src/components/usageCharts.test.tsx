// @vitest-environment jsdom
import { cleanup, render } from "@testing-library/react";
import { afterEach, describe, expect, it } from "vitest";
import type { UsageHistory } from "../api/types";
import { UsageChart } from "./UsageCharts";

afterEach(cleanup);

/** A history of n days, as the Statistics tab of a website makes it. */
function days(n: number): UsageHistory {
  const at = (i: number) => new Date(Date.UTC(2026, 10, 1 + i)).toISOString();
  return {
    range: "7d", stepMinutes: 1440, from: at(0), to: at(n - 1), alerts: [],
    points: Array.from({ length: n }, (_, i) => ({ at: at(i), cpuPercent: null, cpuMaxPercent: null })),
  };
}

describe("the usage chart", () => {
  it("keeps a few wide bars inside the plot", () => {
    const { container } = render(
      <UsageChart title="Page views" history={days(7)} kind="bars" series={{ values: [5, 8, 6, 9, 7, 3, 1] }} format={String} />,
    );
    const svg = container.querySelector("svg")!;
    const width = Number(svg.getAttribute("viewBox")!.split(" ")[2]);
    const bars = [...container.querySelectorAll("rect.usage-bar")].map((r) => [Number(r.getAttribute("x")), Number(r.getAttribute("width"))]);
    expect(bars).toHaveLength(7);
    // The labels of the values are left of the plot (64 px), and the plot ends 12 px before the edge.
    for (const [x, w] of bars) {
      expect(x).toBeGreaterThanOrEqual(64);
      expect(x + w).toBeLessThanOrEqual(width - 12);
    }
  });
});
