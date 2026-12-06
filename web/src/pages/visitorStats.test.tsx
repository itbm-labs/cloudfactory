// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import { signIn } from "../api/store";
import type { VisitorStats } from "../api/visitorStats";
import { countryName } from "./website/StatisticsTab";
import { apiJob, EMAIL, fixture, panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
  vi.restoreAllMocks();
});

const ACME = "acme.example.com";
const OFF = "storefront.acme.example.com";
const main = () => screen.getByRole("main");
const card = (title: string) => within(main()).getByRole("heading", { name: title, level: 2 }).closest("section")!;
const path = (name: string) => `/websites/${website(name).id}/visitor-stats`;
/** The answer of the API for the last 30 days of a website of the sample data. */
const sample = (name: string) => structuredClone(fixture<VisitorStats>("owner", `GET ${path(name)}`).body);
/** The changes of the statistics, with no sign-in. */
const changes = (api: PanelApi) => api.changes.filter((c) => c.path.includes("/visitor-stats"));

function open(name: string) {
  render(<MemoryRouter initialEntries={[`/websites/${website(name).id}/statistics`]}><App /></MemoryRouter>);
}

/** The rows of a table of a card, with no heading row. */
async function rows(title: string) {
  await waitFor(() => expect(within(card(title)).getAllByRole("row").length).toBeGreaterThan(1));
  return within(card(title)).getAllByRole("row").slice(1);
}

describe("the visitor statistics of a website", () => {
  it("explains the statistics that are off, and offers to turn them on", async () => {
    await signedIn("owner");
    open(OFF);
    await waitFor(() => expect(screen.getByRole("heading", { name: "Visitor statistics are off" })).toBeTruthy());
    const text = card("Visitor statistics").textContent!;
    expect(text).toContain("The server keeps no IP address and no full user agent.");
    expect(text).toContain("a visitor on two days counts once on each day");
    expect(text).toContain("When you turn them off, the server deletes them.");
    const on = within(card("Visitor statistics")).getByRole("button", { name: "Turn on statistics" });
    expect(on.hasAttribute("disabled")).toBe(false);
    expect(within(screen.getByRole("navigation", { name: "Website sections" })).getByRole("link", { name: "Statistics" }).getAttribute("aria-current")).toBe("page");
  });

  it("shows the totals, the graphs and the tables of the statistics that are on", async () => {
    await signedIn("owner");
    open(ACME);
    const s = sample(ACME);
    await waitFor(() => expect(within(card("Visitor statistics")).getByRole("heading", { name: "Page views" })).toBeTruthy());
    const totals = within(card("Visitor statistics")).getByLabelText("Totals of 30 days");
    expect(totals.textContent).toContain(`Page views${s.totals.pageViews.toLocaleString("en-GB")}`);
    expect(totals.textContent).toContain(`Unique visitors${s.totals.visitors.toLocaleString("en-GB")}sum of the days`);
    expect(totals.textContent).toContain("Errors3% · <1%4xx · 5xx");
    expect(within(card("Visitor statistics")).getByRole("heading", { name: "Unique visitors" })).toBeTruthy();
    expect(card("Visitor statistics").textContent).toContain("Unique visitors are the sum of the unique visitors of each day");

    const pages = await rows("Pages");
    expect(pages).toHaveLength(10);
    expect(pages[0].textContent).toBe(`/${s.pages[0].count.toLocaleString("en-GB")}31%`);
    expect((await rows("Referrers"))[0].textContent).toContain("google.com");
    const countries = await rows("Countries");
    expect(countries[0].textContent).toContain("United Kingdom");
    expect(countries).toHaveLength(10);
    const attribution = within(card("Countries")).getByRole("link", { name: "IP geolocation by DB-IP" });
    expect(attribution.getAttribute("href")).toBe("https://db-ip.com");
    expect(card("Countries").textContent).toContain("(CC BY 4.0)");
    expect((await rows("Browsers"))[0].textContent).toContain("Chrome");
    expect((await rows("Status codes"))[0].textContent).toContain("200");
    expect((await rows("Robots"))[0].textContent).toContain("Googlebot");

    // A long list shows 10 rows first.
    fireEvent.click(within(card("Countries")).getByRole("button", { name: `Show all ${s.countries.length}` }));
    expect(within(card("Countries")).getAllByRole("row")).toHaveLength(s.countries.length + 1);
    expect(within(card("Countries")).getAllByRole("row").pop()!.textContent).toContain("Unknown");
  });

  it("loads a different range of days", async () => {
    const api = await signedIn("owner");
    const asked: string[] = [];
    api.on(`GET ${path(ACME)}?*`, (_body, p) => {
      asked.push(p);
      const s = sample(ACME);
      const days = p.includes("from=2026-11-08") ? 7 : 365;
      return { ...s, from: p.slice(p.indexOf("from=") + 5, p.indexOf("&")), days: s.days.slice(-Math.min(days, 30)), totals: { ...s.totals, pageViews: days * 1000 } };
    });
    open(ACME);
    const s = sample(ACME);
    const totals = (label: string) => within(card("Visitor statistics")).getByLabelText(`Totals of ${label}`).textContent;
    await waitFor(() => expect(totals("30 days")).toContain(`Page views${s.totals.pageViews.toLocaleString("en-GB")}`));
    fireEvent.click(within(card("Visitor statistics")).getByRole("button", { name: "7 days" }));
    // While the range loads, the old totals keep their own label.
    expect(within(card("Visitor statistics")).getByRole("status").textContent).toBe("Loading the statistics of 7 days…");
    expect(totals("30 days")).toContain(`Page views${s.totals.pageViews.toLocaleString("en-GB")}`);
    await waitFor(() => expect(totals("7 days")).toContain("Page views7,000"));
    expect(within(card("Visitor statistics")).queryByRole("status")).toBeNull();
    expect(asked).toEqual([`${path(ACME)}?from=2026-11-08&to=2026-11-14`]);
    fireEvent.click(within(card("Visitor statistics")).getByRole("button", { name: "12 months" }));
    await waitFor(() => expect(asked).toHaveLength(2));
    expect(asked[1]).toBe(`${path(ACME)}?from=2025-11-15&to=2026-11-14`);
    await waitFor(() => expect(totals("12 months")).toContain("Page views365,000"));
    // The default range needs no dates.
    fireEvent.click(within(card("Visitor statistics")).getByRole("button", { name: "30 days" }));
    await waitFor(() => expect(totals("30 days")).toContain(`Page views${s.totals.pageViews.toLocaleString("en-GB")}`));
    expect(asked).toHaveLength(2);
  });

  it("keeps the range and the actions when a read fails, and tries again", async () => {
    const api = await signedIn("owner");
    let fail = true;
    api.on(`GET ${path(ACME)}?*`, () => (fail ? [503, { message: "The server of this website does not answer." }] : sample(ACME)));
    open(ACME);
    await rows("Pages");
    fireEvent.click(within(card("Visitor statistics")).getByRole("button", { name: "90 days" }));
    await waitFor(() => expect(within(card("Visitor statistics")).getByRole("alert").textContent).toBe("The server of this website does not answer."));
    const statistics = within(card("Visitor statistics"));
    expect(statistics.getAllByRole("button", { name: /^(7 days|30 days|90 days|12 months)$/ })).toHaveLength(4);
    expect(statistics.getByRole("button", { name: "Turn off statistics" })).toBeTruthy();
    expect(within(main()).queryByRole("heading", { name: "Pages" })).toBeNull();
    fail = false;
    fireEvent.click(statistics.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(statistics.queryByRole("alert")).toBeNull());
    expect(await rows("Pages")).toHaveLength(10);
  });

  it("turns the statistics on, and shows an empty state before the first request", async () => {
    const api = await signedIn("owner");
    let on = false;
    const empty = { ...sample(ACME), totals: { requests: 0, pageViews: 0, visitors: 0, bytes: 0, botRequests: 0, clientErrors: 0, serverErrors: 0 } };
    empty.days = empty.days.map((d) => ({ date: d.date, requests: 0, pageViews: 0, visitors: 0, bytes: 0, botRequests: 0 }));
    api.on(`GET ${path(OFF)}`, () => (on ? { ...empty, pages: [], referrers: [], countries: [], browsers: [], bots: [], statusCodes: [] } : sample(OFF)));
    api.on(`PUT ${path(OFF)}`, () => {
      on = true;
      return [202, { enabled: false, job: apiJob({ action: "SetVisitorStats", title: `Turn on the visitor statistics of ${OFF}` }) }];
    });
    open(OFF);
    fireEvent.click(await screen.findByRole("button", { name: "Turn on statistics" }));
    await waitFor(() => expect(screen.getByRole("heading", { name: "No requests in this range" })).toBeTruthy());
    expect(changes(api)).toEqual([{ method: "PUT", path: path(OFF), body: { enabled: true } }]);
    expect(within(main()).queryByRole("heading", { name: "Pages" })).toBeNull();
    expect(within(card("Visitor statistics")).queryByRole("heading", { name: "Page views" })).toBeNull();
  });

  it("shows the error of a job that failed", async () => {
    const api = await signedIn("owner");
    api.on(`PUT ${path(OFF)}`, () => [202, { enabled: false, job: apiJob({ action: "SetVisitorStats", state: "failed", error: "this agent has no visitor statistics" }) }]);
    open(OFF);
    fireEvent.click(await screen.findByRole("button", { name: "Turn on statistics" }));
    await waitFor(() => expect(within(card("Visitor statistics")).getByRole("alert").textContent).toBe("this agent has no visitor statistics"));
  });

  it("turns the statistics off after a confirmation", async () => {
    const api = await signedIn("owner");
    let off = false;
    api.on(`GET ${path(ACME)}`, () => (off ? sample(OFF) : sample(ACME)));
    api.on(`PUT ${path(ACME)}`, () => {
      off = true;
      return [202, { enabled: true, job: apiJob({ action: "SetVisitorStats" }) }];
    });
    open(ACME);
    fireEvent.click(await within(main()).findByRole("button", { name: "Turn off statistics" }));
    const dialog = screen.getByRole("dialog", { name: "Turn off visitor statistics?" });
    expect(dialog.textContent).toContain("deletes all its statistics");
    // In a stack, the backdrop of the dialog gets the margin of the stack and leaves a gap.
    expect(dialog.closest(".stack")).toBeNull();
    fireEvent.click(within(dialog).getByRole("button", { name: "Turn off and delete" }));
    await waitFor(() => expect(changes(api)).toEqual([{ method: "PUT", path: path(ACME), body: { enabled: false } }]));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    await waitFor(() => expect(screen.getByRole("heading", { name: "Visitor statistics are off" })).toBeTruthy());
    expect(within(main()).queryByRole("heading", { name: "Pages" })).toBeNull();
  });

  it("explains a server with no country database, and a database with no known license", async () => {
    const api = await signedIn("owner");
    api.change<VisitorStats>(path(ACME), (b) => { b.countryAttribution = null; b.countryDatabase = false; });
    open(ACME);
    await rows("Countries");
    expect(card("Countries").textContent).toContain("The server has no country database, so the countries are unknown.");
    cleanup();
    api.change<VisitorStats>(path(ACME), (b) => { b.countryDatabase = true; });
    open(ACME);
    await rows("Countries");
    expect(card("Countries").textContent).not.toContain("country database");
    expect(within(card("Countries")).queryByRole("link")).toBeNull();
  });

  it("refuses the statistics when the plan does not include them", async () => {
    const api = await signedIn("owner");
    api.change<VisitorStats>(path(OFF), (b) => { b.allowed = false; });
    open(OFF);
    const on = await screen.findByRole("button", { name: "Turn on statistics" });
    expect(on.hasAttribute("disabled")).toBe(true);
    expect(card("Visitor statistics").textContent).toContain("The plan does not include visitor statistics. Ask your provider for a different plan.");
    // The plan of the website or the plan of its reseller can refuse the statistics.
    cleanup();
    reset();
    const admin = await signedIn("administrator");
    admin.change<VisitorStats>(path(OFF), (b) => { b.allowed = false; });
    open(OFF);
    expect((await screen.findByRole("button", { name: "Turn on statistics" })).hasAttribute("disabled")).toBe(true);
    expect(card("Visitor statistics").textContent).toContain("The plan of this website or of its reseller does not include visitor statistics.");
    expect(card("Visitor statistics").textContent).not.toContain("Settings tab");
  });

  it("shows the statistics with no actions to a user who can only read", async () => {
    const api = panelApi("owner");
    api.change<{ scopes: string[] }>("/me", (me) => { me.scopes = me.scopes.filter((s) => s !== "websites:write"); });
    await signIn(EMAIL.owner, "password");
    open(ACME);
    await rows("Pages");
    expect(within(main()).queryByRole("button", { name: "Turn off statistics" })).toBeNull();
    cleanup();
    open(OFF);
    await waitFor(() => expect(screen.getByRole("heading", { name: "Visitor statistics are off" })).toBeTruthy());
    expect(screen.queryByRole("button", { name: "Turn on statistics" })).toBeNull();
  });

  it("has no statistics tab for a worker", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={[`/websites/${website("queue-00b1.internal").id}`]}><App /></MemoryRouter>);
    const tabs = within(await screen.findByRole("navigation", { name: "Website sections" })).getAllByRole("link").map((a) => a.textContent);
    expect(tabs).not.toContain("Statistics");
  });

  it("gives the English name of a country", () => {
    expect(countryName("GB")).toBe("United Kingdom");
    expect(countryName("DE")).toBe("Germany");
    expect(countryName("unknown")).toBe("Unknown");
  });
});
