// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import type { MailLogEntry, MailLogResult } from "../api/mailLogs";
import { getState } from "../api/store";
import type { MailDomain, Role } from "../api/types";
import { logTime } from "../features/LogSearch";
import { fixture, reset, signedIn, type PanelApi } from "../test/panelApi";
import { EmailPage } from "./EmailPage";
import { MAIL_LOG_STATUS } from "./MailLogs";
import { ServersPage } from "./ServersPage";

afterEach(() => {
  cleanup();
  reset();
});

// The owner of the sample data is a user of Acme Ltd. Acme has the mail domain acme.example.com.
const domain = (name: string) => getState().mailDomains.find((d) => d.name === name)!;
const tab = (name: RegExp) => fireEvent.click(screen.getByRole("button", { name }));
const list = () => screen.getByRole("list", { name: "Entries of the delivery log" });
const rows = () => within(list()).getAllByRole("listitem");

const delivered: MailLogEntry = {
  at: "2026-11-14T09:59:29.000123Z", status: "delivered", event: "delivery.delivered", queueId: "343233253429217280",
  sender: "info@acme.example.com", recipients: ["ok@partner.example.net"], account: "info@acme.example.com", remote: "mx.partner.example.net",
  code: 250, detail: "250 2.0.0 Ok: queued as 4F2A1", size: 2310,
};
const bounce: MailLogEntry = {
  at: "2026-11-14T09:40:00Z", status: "bounced", event: "delivery.dsn-perm-fail", queueId: null,
  sender: "", recipients: ["olu@acme.example.com"], account: null, remote: null, code: null, detail: "Mailbox does not exist", size: null,
};
const page = (over: Partial<MailLogResult> = {}): MailLogResult => ({ entries: [delivered, bounce], next: null, readBackTo: null, partial: false, ...over });

/** Signs in, answers the searches of the delivery log, and opens the Email page. */
async function open(role: Role, answer: (path: string) => unknown = () => page()): Promise<{ api: PanelApi; paths: string[] }> {
  const api = await signedIn(role);
  const paths: string[] = [];
  api.on("GET /mail/domains/*/logs?*", (_body, path) => { paths.push(path); return answer(path); });
  render(<MemoryRouter><EmailPage /></MemoryRouter>);
  return { api, paths };
}

// The first page of the delivery log of the owner, from the demo delivery log of the API.
const ownerDomain = fixture<{ data: MailDomain[] }>("owner", "GET /mail/domains").body.data[0];
const FIRST_PAGE = `GET /mail/domains/${ownerDomain.id}/logs?limit=50`;

describe("the delivery log of a mail domain", () => {
  it("shows the first page of the demo delivery log", async () => {
    await signedIn("owner");
    const first = fixture<MailLogResult>("owner", FIRST_PAGE).body;
    expect(first.entries.length).toBeGreaterThan(0);
    render(<MemoryRouter><EmailPage /></MemoryRouter>);
    tab(/^Delivery log/);
    await waitFor(() => expect(rows()).toHaveLength(first.entries.length));
    const [entry] = first.entries;
    const summary = rows()[0].querySelector("summary")!.textContent;
    expect(summary).toContain(logTime(entry.at));
    expect(summary).toContain(MAIL_LOG_STATUS[entry.status].label);
    expect(summary).toContain(`${entry.sender || "Bounce message"} → ${entry.recipients[0]}`);
    expect(screen.queryByRole("button", { name: "Load older entries" }) !== null).toBe(first.next !== null);
  });

  it("loads only when the tab is open, and shows each entry with its details", async () => {
    const { paths } = await open("owner");
    expect(paths).toEqual([]);
    tab(/^Delivery log/);
    await waitFor(() => expect(rows()).toHaveLength(2));
    expect(paths).toEqual([`/mail/domains/${domain("acme.example.com").id}/logs?limit=50`]);
    // The owner has one mail domain: the page has no select for the domain.
    expect(screen.queryByRole("combobox", { name: "Mail domain" })).toBeNull();

    const [first, second] = rows();
    const summary = first.querySelector("summary")!;
    expect(summary.textContent).toContain(logTime(delivered.at));
    expect(within(summary).getByText("Delivered").className).toContain("status-success");
    expect(summary.textContent).toContain("info@acme.example.com → ok@partner.example.net");
    expect(summary.textContent).toContain("250 2.0.0 Ok: queued as 4F2A1");
    const details = first.querySelector("dl")!.textContent;
    expect(details).toContain("Queue ID343233253429217280");
    expect(details).toContain("Mailboxinfo@acme.example.com");
    expect(details).toContain("Other servermx.partner.example.net");
    // The reply has the code only one time.
    expect(details).toContain("Reply250 2.0.0 Ok: queued as 4F2A1");
    expect(details).toContain("Size2.3 KB");

    // A bounce message has no sender.
    expect(second.querySelector("summary")!.textContent).toContain("Bounce message → olu@acme.example.com");
    expect(within(second.querySelector("summary")!).getByText("Bounced").className).toContain("status-danger");
    expect(second.querySelector("dl")!.textContent).toContain("SenderNone. This is a bounce message.");
    expect(second.querySelector("dl")!.textContent).not.toContain("Queue ID");
    expect(screen.queryByRole("button", { name: "Load older entries" })).toBeNull();
    expect(screen.getByText(/keeps the log for as long as the journal of the server keeps it/)).toBeTruthy();
  });

  it("sends the filters to the API, and loads older entries with the cursor", async () => {
    const { paths } = await open("owner", (path) => (path.includes("cursor=") ? page({ entries: [bounce] }) : page({ entries: [delivered], next: "page-2" })));
    tab(/^Delivery log/);
    await screen.findByRole("button", { name: "Load older entries" });
    const base = `/mail/domains/${domain("acme.example.com").id}/logs`;

    fireEvent.change(screen.getByLabelText("Address"), { target: { value: " Info@Acme.example.com " } });
    fireEvent.click(screen.getByRole("button", { name: "Search" }));
    await waitFor(() => expect(paths.at(-1)).toBe(`${base}?address=info%40acme.example.com&limit=50`));
    // The statuses go to the API in their own order, not in the order of the clicks.
    const statuses = screen.getByRole("group", { name: "Statuses" });
    fireEvent.click(within(statuses).getByRole("button", { name: "Refused" }));
    fireEvent.click(within(statuses).getByRole("button", { name: "Bounced" }));
    expect(within(statuses).getByRole("button", { name: "Bounced" }).getAttribute("aria-pressed")).toBe("true");
    expect(within(statuses).getByRole("button", { name: "Delivered" }).getAttribute("aria-pressed")).toBe("false");
    await waitFor(() => expect(paths.at(-1)).toBe(`${base}?address=info%40acme.example.com&status=bounced%2Crefused&limit=50`));
    fireEvent.change(screen.getByLabelText("Search the delivery log"), { target: { value: ' "does not exist" ' } });
    fireEvent.click(screen.getByRole("button", { name: "Search" }));
    const filtered = `${base}?address=info%40acme.example.com&status=bounced%2Crefused&q=%22does+not+exist%22`;
    await waitFor(() => expect(paths.at(-1)).toBe(`${filtered}&limit=50`));

    await waitFor(() => expect(rows()).toHaveLength(1));
    fireEvent.click(screen.getByRole("button", { name: "Load older entries" }));
    await waitFor(() => expect(rows()).toHaveLength(2));
    expect(paths.at(-1)).toBe(`${filtered}&cursor=page-2&limit=50`);
    expect(screen.queryByRole("button", { name: "Load older entries" })).toBeNull();

    // A time range sends the start of the range.
    fireEvent.change(screen.getByLabelText("Time"), { target: { value: "24h" } });
    await waitFor(() => expect(paths.at(-1)).toMatch(new RegExp(`^${base.replace(/[/]/g, "\\/")}\\?address=[^&]+&status=[^&]+&q=[^&]+&from=[^&]+&limit=50$`)));
    const from = new URLSearchParams(paths.at(-1)!.split("?")[1]).get("from")!;
    expect(Math.abs(Date.now() - 24 * 3600_000 - Date.parse(from))).toBeLessThan(60_000);

    fireEvent.click(screen.getByRole("button", { name: "Clear filters" }));
    await waitFor(() => expect(paths.at(-1)).toBe(`${base}?limit=50`));
    expect((screen.getByLabelText("Address") as HTMLInputElement).value).toBe("");
  });

  it("shows the error of the API", async () => {
    const { api } = await open("owner");
    tab(/^Delivery log/);
    await waitFor(() => expect(rows()).toHaveLength(2));
    const message = "Enter a mail address in lower-case letters, for example sales@example.com.";
    api.on("GET /mail/domains/*/logs?*", () => [422, { message, errors: { address: [message] } }]);
    fireEvent.change(screen.getByLabelText("Address"), { target: { value: "info@" } });
    fireEvent.click(screen.getByRole("button", { name: "Search" }));
    expect((await screen.findByRole("alert")).textContent).toContain(message);
    expect(screen.getByLabelText("Address").getAttribute("aria-invalid")).toBe("true");
    // The entries of the earlier search are not shown with the error.
    expect(screen.queryByRole("list", { name: "Entries of the delivery log" })).toBeNull();
  });

  it("warns when a mail server of the cluster did not answer", async () => {
    await open("owner", () => page({ partial: true }));
    tab(/^Delivery log/);
    await waitFor(() => expect(rows()).toHaveLength(2));
    expect(screen.getByText("Some mail servers of the cluster did not answer. The list can be incomplete.").closest(".alert")!.className).toContain("alert-warning");
  });

  it("says why the list is empty", async () => {
    const readBackTo = "2026-11-13T10:00:00.000000Z";
    let answer = page({ entries: [], next: "page-2", readBackTo });
    await open("owner", () => answer);
    tab(/^Delivery log/);
    expect(await screen.findByText(`No entries since ${logTime(readBackTo)}. Load older entries to search further.`)).toBeTruthy();
    expect(screen.getByRole("button", { name: "Load older entries" })).toBeTruthy();

    answer = page({ entries: [] });
    fireEvent.click(screen.getByRole("button", { name: "Refresh" }));
    expect(await screen.findByText("There are no entries in the delivery log yet.")).toBeTruthy();
    fireEvent.click(within(screen.getByRole("group", { name: "Statuses" })).getByRole("button", { name: "Junk" }));
    expect(await screen.findByText("No entries agree with the search.")).toBeTruthy();
  });

  it("searches one domain at a time, and opens the log of a domain from its row", async () => {
    const { paths } = await open("reseller");
    tab(/^Delivery log/);
    const select = screen.getByRole("combobox", { name: "Mail domain" }) as HTMLSelectElement;
    const names = Array.from(select.options).map((o) => o.textContent);
    // One domain is necessary: the select has no option for all domains.
    expect(names).not.toContain("All domains");
    expect(names[0]).toBe("cornerbakery.example.org");
    await waitFor(() => expect(paths).toEqual([`/mail/domains/${domain("cornerbakery.example.org").id}/logs?limit=50`]));
    fireEvent.change(select, { target: { value: domain("northwind.example.com").id } });
    await waitFor(() => expect(paths.at(-1)).toBe(`/mail/domains/${domain("northwind.example.com").id}/logs?limit=50`));

    tab(/^Domains/);
    const row = screen.getAllByRole("row").find((r) => r.querySelector("strong")?.textContent === "harbourbooks.example.net")!;
    fireEvent.click(within(row).getByRole("button", { name: /^Actions for/ }));
    fireEvent.click(within(row).getByRole("menuitem", { name: "Show the delivery log" }));
    await waitFor(() => expect(paths.at(-1)).toBe(`/mail/domains/${domain("harbourbooks.example.net").id}/logs?limit=50`));
    expect((screen.getByRole("combobox", { name: "Mail domain" }) as HTMLSelectElement).value).toBe(domain("harbourbooks.example.net").id);
  });
});

describe("the delivery log of a mail server", () => {
  const openServer = async (name: string) => {
    const api = await signedIn("administrator");
    const id = getState().servers.find((s) => s.name === name)!.id;
    const paths: string[] = [];
    api.on(`GET /servers/${id}/mail/logs?*`, (_body, path) => { paths.push(path); return page(); });
    render(<MemoryRouter initialEntries={[`/servers/${id}`]}><Routes><Route path="servers/:id" element={<ServersPage />} /></Routes></MemoryRouter>);
    return { id, paths };
  };

  it("loads only when the administrator opens it, and filters by a domain", async () => {
    const { id, paths } = await openServer("mail-1");
    expect(screen.getByRole("heading", { name: "Delivery log" })).toBeTruthy();
    expect(paths).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "Show the delivery log" }));
    await waitFor(() => expect(rows()).toHaveLength(2));
    expect(paths).toEqual([`/servers/${id}/mail/logs?limit=50`]);

    fireEvent.change(screen.getByLabelText("Domain"), { target: { value: " Acme.Example.com " } });
    fireEvent.change(screen.getByLabelText("Address"), { target: { value: "info@acme.example.com" } });
    fireEvent.click(screen.getByRole("button", { name: "Search" }));
    await waitFor(() => expect(paths.at(-1)).toBe(`/servers/${id}/mail/logs?domain=acme.example.com&address=info%40acme.example.com&limit=50`));
  });

  it("is not on a server without email", async () => {
    await openServer("web-2");
    expect(screen.queryByRole("heading", { name: "Delivery log" })).toBeNull();
  });
});
