// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState } from "../api/store";
import type { Role } from "../api/types";
import { nextMonthUtc } from "../lib/format";
import { DISK_LIMIT_NOT_APPLIED } from "../lib/labels";
import { canOpen, NAVIGATION } from "../lib/roles";
import { reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

/** Signs in as the sample user of the role, and opens the panel at the path. */
async function open(role: Role, path: string | (() => string)): Promise<PanelApi> {
  const api = await signedIn(role);
  // A path with the ID of a website is known only after the sign-in.
  render(<MemoryRouter initialEntries={[typeof path === "string" ? path : path()]}><App /></MemoryRouter>);
  return api;
}
const heading = () => screen.getByRole("heading", { level: 1 }).textContent;
const menu = () => within(screen.getByRole("navigation", { name: "Main" })).getAllByRole("link").map((a) => a.textContent?.replace(/\d+ open$/, "").trim()).slice(1);
const ADMIN_PAGES = ["/overview", "/setup", "/servers", "/updates", "/plugins"];

describe("the console of each role", () => {
  // The menus have one link on each line, so that two pull requests that add links do not
  // conflict.
  it("gives each role its own first page and its own menu", async () => {
    await open("administrator", "/");
    expect(heading()).toBe("Overview");
    expect(menu()).toEqual([
      "Overview",
      "Finish setup",
      "Servers",
      "Server groups",
      "Server providers",
      "Network",
      "Images and updates",
      "Customers",
      "Plans",
      "Imports",
      "Websites",
      "Projects",
      "Files",
      "Databases",
      "Storage",
      "Email",
      "DNS",
      "Certificates",
      "Private networks",
      "Backups",
      "Apps",
      "Container images",
      "Jobs and activity",
      "Usage alerts",
      "Uptime checks",
      "Packs",
      "Plugins",
      "Team",
      "Settings",
      "Uptime",
    ]);
    cleanup();
    reset();

    await open("reseller", "/");
    expect(heading()).toBe("Customers");
    // The sample reseller has a brand with a support email: the menu links to it.
    expect(menu()).toEqual([
      "Customers",
      "Plans",
      "Brand",
      "Websites",
      "Projects",
      "Files",
      "Databases",
      "Storage",
      "Email",
      "DNS",
      "Certificates",
      "Private networks",
      "Backups",
      "Apps",
      "Container images",
      "Jobs and activity",
      "Usage alerts",
      "Uptime checks",
      "My account",
      "Team",
      "Settings",
      "Uptime",
      "Get help by email",
    ]);
    cleanup();
    reset();

    await open("owner", "/");
    expect(heading()).toBe("My websites");
    expect(menu()).toEqual([
      "My websites",
      "Projects",
      "Files",
      "Databases",
      "Storage",
      "Email",
      "DNS",
      "Certificates",
      "Private networks",
      "Backups",
      "Apps",
      "Container images",
      "Activity",
      "Usage alerts",
      "Uptime checks",
      "My account",
      "Team",
      "Settings",
      "Uptime",
    ]);
  });

  it("has no link from the menu of an owner or a reseller to a page that the role cannot open", () => {
    for (const role of ["administrator", "reseller", "owner"] as const) {
      for (const item of NAVIGATION[role].flatMap((s) => s.items)) expect(canOpen(role, item.to), `${role} ${item.to}`).toBe(true);
    }
    for (const path of [...ADMIN_PAGES, "/servers/abc"]) {
      expect(canOpen("owner", path)).toBe(false);
      expect(canOpen("reseller", path)).toBe(false);
    }
    expect(canOpen("owner", "/customers")).toBe(false);
    expect(canOpen("owner", "/plans")).toBe(false);
    expect(canOpen("administrator", "/account")).toBe(false);
  });

  it("sends an owner who opens an administrator page to the websites (audit item U1)", async () => {
    for (const path of [...ADMIN_PAGES, "/customers", "/plans", "/customers/users"]) {
      await open("owner", path);
      expect(heading(), path).toBe("My websites");
      cleanup();
      reset();
    }
    await open("reseller", "/servers");
    expect(heading()).toBe("Customers");
  });

  it("shows no administrator word on the pages of an owner", async () => {
    for (const path of ["/websites", "/files", `/websites/SITE/files`, `/websites/SITE/cron`, `/websites/SITE/deploys`, `/websites/SITE/logs`, "/databases", "/backups", "/apps", "/jobs", "/alerts", "/uptime", `/websites/SITE/uptime`, `/websites/SITE/usage`, "/account", "/settings", `/websites/SITE`, `/websites/SITE/settings`, `/websites/SITE/backups`]) {
      await open("owner", "/");
      cleanup();
      render(<MemoryRouter initialEntries={[path.replace("SITE", website("shop.acme.example.com").id)]}><App /></MemoryRouter>);
      const text = document.body.textContent ?? "";
      expect(text, path).not.toMatch(/administrator|undefined|cgroup|(?<!database )servers|Finish setup/i);
      cleanup();
      reset();
    }
  }, 15_000);
});

describe("the account page (audit item U1)", () => {
  it("shows an owner the plan, the use of the plan, the provider and the users", async () => {
    await open("owner", "/account");
    expect(heading()).toBe("My account");
    const main = screen.getByRole("main");
    expect(main.textContent).toContain("Plan: Business");
    // The preview of a pull request is a website of the plan too.
    expect(main.textContent).toContain("9 of 10");
    expect(main.textContent).toContain("The operator of this panel");
    expect(within(main).getByText("owner@example.com")).toBeTruthy();
    expect(main.textContent).not.toContain("undefined");
  });

  it("shows a reseller its own account, with the number of its customers", async () => {
    await open("reseller", "/account");
    expect(screen.getByRole("main").textContent).toContain("You have 4 customers.");
  });
});

describe("the setup checklist", () => {
  it("shows each open item with its effect and a link to the page that completes it", async () => {
    await open("administrator", "/setup");
    const main = screen.getByRole("main");
    expect(main.textContent).toContain("2 of 5 items are done.");
    const items = within(main).getAllByRole("listitem");
    expect(items.map((i) => within(i).getByRole("heading").textContent)).toEqual([
      "Turn on two-step sign-in for each administrator Open",
      "Turn on disk limits on each server Open",
      "Use a certificate that browsers trust for the panel Open",
      "Set the backup storage Done",
      "Set up the SMTP server for email notifications Done",
    ]);
    expect(items[1].textContent).toContain("While this is open: A server applies the disk limit of a plan with a user quota, or with a disk image for each new website.");
    expect(within(items[1]).getByRole("link").getAttribute("href")).toBe(`/servers/${getState().servers.find((s) => s.name === "web-1")!.id}`);
    // A done item has no effect text and no action.
    expect(items[3].textContent).not.toContain("While this is open");
    expect(within(items[3]).queryByRole("link")).toBeNull();
  });

  it("opens the section of the settings that an item names", async () => {
    await open("administrator", "/settings/panel");
    expect(screen.getByRole("link", { current: "page", name: "Settings" })).toBeTruthy();
    expect(screen.getByRole("button", { current: "page" }).textContent).toBe("Panel certificate");
  });

  it("has no link in the menu when the setup is complete", async () => {
    const api = await signedIn("administrator");
    api.change<{ complete: boolean; open: number }>("/setup", (body) => { body.complete = true; body.open = 0; });
    const { refresh } = await import("../api/store");
    await refresh();
    render(<MemoryRouter initialEntries={["/overview"]}><App /></MemoryRouter>);
    expect(menu()).not.toContain("Finish setup");
    expect(screen.getByRole("main").textContent).not.toContain("setup items are open");
  });
});

describe("the overview of the administrator", () => {
  it("shows the servers, what needs attention and the failed jobs that are not resolved", async () => {
    await open("administrator", "/overview");
    const main = screen.getByRole("main");
    expect(main.textContent).toContain("3 setup items are open");
    expect(within(main).getByRole("link", { name: "Servers: 4. 1 needs attention" })).toBeTruthy();
    expect(within(main).getByRole("link", { name: "Failed jobs: 2. Not resolved" })).toBeTruthy();
    expect(main.textContent).toContain("web-3 is degraded: cf-sftp failed.");
    expect(main.textContent).toContain("Node.js app could not be checked for updates.");
    // The failure of the database job has a later successful job, so it is not in the list.
    const jobs = within(main).getByRole("heading", { name: "Jobs" }).closest("section")!;
    expect(within(jobs).getAllByRole("listitem")).toHaveLength(2);
    expect(jobs.textContent).toContain("Create website events.harbourbooks.example.net");
    // One DNS server could not load a zone. The job of the other DNS server does not resolve it.
    expect(jobs.textContent).toContain("Add TXT record to harbourbooks.example.net");
    expect(jobs.textContent).toContain("Details for administrators");
  });
});

describe("the UI items of the audit", () => {
  it("shows an owner no command of the server for a failed job (U2)", async () => {
    await open("owner", () => `/websites/${website("shop.acme.example.com").id}`);
    const jobs = screen.getByRole("heading", { name: "Jobs" }).closest("section")!;
    expect(jobs.textContent).toContain("A later try was successful. No action is necessary.");
    expect(jobs.textContent).toContain("Failed, then done");
    expect(jobs.textContent).toMatch(/Reference J-[0-9A-Z]{8}/);
    expect(document.body.textContent).not.toMatch(/podman|runuser|\.sock/);
  });

  it("changes the plan of a customer only after a dialog with the effect (U11)", async () => {
    const api = await open("administrator", "/customers");
    const customer = getState().customers.find((c) => c.name === "Corner Bakery")!;
    const business = getState().plans.find((p) => p.name === "Business")!;
    api.on(`PATCH /customers/${customer.id}`, () => ({}));
    const row = screen.getByText("Corner Bakery").closest("tr")!;
    expect(within(row).queryByRole("combobox")).toBeNull();
    fireEvent.click(within(row).getByRole("button", { name: "Actions for Corner Bakery" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change plan…" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByRole("combobox"), { target: { value: business.id } });
    expect(dialog.textContent).toContain("New websites of Corner Bakery get the limits of the Business plan.");
    expect(dialog.textContent).toContain("The website that Corner Bakery has now keeps its plan and limits.");
    // Nothing is sent before the administrator confirms.
    expect(api.changes.filter((c) => c.method === "PATCH")).toEqual([]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Change to Business" }));
    await waitFor(() => expect(api.changes.filter((c) => c.method === "PATCH")).toEqual([{ method: "PATCH", path: `/customers/${customer.id}`, body: { planId: business.id } }]));
  });

  it("refuses a plan that is too small for the websites of the customer (U11)", async () => {
    await open("administrator", "/customers");
    const starter = getState().plans.find((p) => p.name === "Starter")!;
    fireEvent.click(screen.getByRole("button", { name: "Actions for Acme Ltd" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change plan…" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByRole("combobox"), { target: { value: starter.id } });
    expect(dialog.textContent).toContain("This plan is too small.");
    expect((within(dialog).getByRole("button", { name: "Change to Starter" }) as HTMLButtonElement).disabled).toBe(true);
  });

  it("shows the email limits of each plan", async () => {
    // Audit item U13 removed the mailbox words when the panel had no email. Now it has email.
    await open("administrator", "/plans");
    expect(screen.getByRole("main").textContent).toContain("100 mailboxes25 GB of mail storage");
  });

  it("does not show Up to date after a failed check of an image (U9)", async () => {
    await open("administrator", "/updates");
    const row = screen.getByText("Node.js app").closest("tr")!;
    expect(row.textContent).toContain("Unknown: the last check failed");
    expect(row.textContent).not.toContain("Up to date");
  });

  it("names a certificate of the panel CA (U12)", async () => {
    await open("owner", () => `/websites/${website("api.acme.example.com").id}/domains`);
    expect(screen.getByText("api.acme.test").closest("tr")!.textContent).toContain("Certificate valid (panel CA, not trusted by browsers)");
    expect(screen.getAllByText("api.acme.example.com").at(-1)!.closest("tr")!.textContent).toContain("Certificate valid until");
  });

  it("shows the true isolation of a website (U3)", async () => {
    await open("administrator", () => `/websites/${website("shop.acme.example.com").id}/settings`);
    const text = screen.getByRole("main").textContent ?? "";
    expect(text).toContain("Own network namespace (pasta)");
    expect(text).toContain("The container of the website serves all files");
    expect(text).not.toMatch(/net-shopacme|edge proxy serves/);
  });

  it("says what applies the resource limits of a website", async () => {
    await open("administrator", () => `/websites/${website("shop.acme.example.com").id}/settings`);
    const card = screen.getByRole("heading", { name: "Resource limits" }).closest("section")!.textContent;
    expect(card).toContain("The kernel limits the CPU, the memory, the processes and the disk speed.");
    expect(card).toContain("A user quota or the disk image limits the disk space and the files.");
    expect(card).toContain("The edge proxy blocks the website after it uses its bandwidth for the month.");
    expect(card).not.toContain("cgroup");
    cleanup();
    reset();

    await open("owner", () => `/websites/${website("shop.acme.example.com").id}/settings`);
    expect(screen.getByRole("heading", { name: "Resource limits" }).closest("section")!.textContent).toContain("The server applies these limits to the website. They come from the plan. Only your provider can change them.");
  });

  it("says where the server does not apply a limit (U4)", async () => {
    // 6 of the 9 websites of the owner are on web-1, which has no user quotas.
    await open("owner", "/");
    expect(screen.getByRole("region", { name: "Disk" }).textContent).toContain("The limit is not applied for 6 of 9 websites");
    expect(screen.getByRole("region", { name: "Memory" }).textContent).not.toContain("not applied");
    cleanup();
    reset();

    // The server of shop.acme.example.com does not apply its disk limit and its files limit.
    const resources = () => screen.getByRole("heading", { name: "Resources" }).closest("section")!;
    const row = (label: string) => within(resources()).getByText(label).closest(".resource")!.textContent;
    await open("administrator", () => `/websites/${website("shop.acme.example.com").id}`);
    expect(row("Disk")).toContain(DISK_LIMIT_NOT_APPLIED);
    expect(row("Files")).toContain(DISK_LIMIT_NOT_APPLIED);
    for (const label of ["CPU", "Memory", "Disk I/O", "Disk operations"]) expect(row(label)).not.toContain(DISK_LIMIT_NOT_APPLIED);
    // One link for all notes.
    expect(within(resources()).getByRole("link", { name: "See the server" }).getAttribute("href")).toBe(`/servers/${website("shop.acme.example.com").serverId}`);
    cleanup();
    reset();

    // An owner cannot open the page of a server, thus the card has no link.
    await open("owner", () => `/websites/${website("shop.acme.example.com").id}`);
    expect(row("Disk")).toContain(DISK_LIMIT_NOT_APPLIED);
    expect(within(resources()).queryByRole("link", { name: "See the server" })).toBeNull();
    cleanup();
    reset();

    await open("administrator", () => `/websites/${website("shop.acme.example.com").id}/settings`);
    expect(screen.getByRole("spinbutton", { name: "Disk (GB)", description: DISK_LIMIT_NOT_APPLIED })).toBeTruthy();
    expect(screen.getByRole("spinbutton", { name: "Files (0 is from the disk limit)", description: DISK_LIMIT_NOT_APPLIED })).toBeTruthy();
    expect(screen.getByRole("spinbutton", { name: "Disk I/O (MB/s)" }).getAttribute("aria-describedby")).toBeNull();
    cleanup();
    reset();

    // web-2 has user quotas, and its file system of the websites is not on a block device.
    // storefront.acme.example.com has a directory: web-2 applies its disk and files limits,
    // but not its disk speed limit. Its plan has no disk operations limit.
    await open("administrator", () => `/websites/${website("storefront.acme.example.com").id}`);
    expect(row("Disk")).not.toContain(DISK_LIMIT_NOT_APPLIED);
    expect(row("Disk I/O")).toContain(DISK_LIMIT_NOT_APPLIED);
    expect(row("Disk operations")).toContain("No limit");
    expect(row("Disk operations")).not.toContain(DISK_LIMIT_NOT_APPLIED);
    expect(row("Files")).not.toContain(DISK_LIMIT_NOT_APPLIED);
    cleanup();
    reset();
    await open("administrator", () => `/websites/${website("storefront.acme.example.com").id}/settings`);
    expect(screen.getByRole("spinbutton", { name: "Disk (GB)" }).getAttribute("aria-describedby")).toBeNull();
    expect(screen.getByRole("spinbutton", { name: "Disk I/O (MB/s)", description: DISK_LIMIT_NOT_APPLIED })).toBeTruthy();
    expect(screen.getByRole("spinbutton", { name: "Disk operations (IOPS, 0 is no limit)" }).getAttribute("aria-describedby")).toBeNull();
    expect(screen.getByRole("spinbutton", { name: "Files (0 is from the disk limit)" }).getAttribute("aria-describedby")).toBeNull();
    cleanup();
    reset();

    // The server of northwind.example.com applies all limits.
    await open("administrator", () => `/websites/${website("northwind.example.com").id}`);
    expect(resources().textContent).not.toContain(DISK_LIMIT_NOT_APPLIED);
    expect(within(resources()).queryByRole("link", { name: "See the server" })).toBeNull();
  });

  it("shows a website that used its bandwidth for this month", async () => {
    // dashboard.acme.example.com used more than its 500 GB in the sample data.
    await open("owner", "/");
    const listRow = screen.getAllByText("dashboard.acme.example.com").map((e) => e.closest("tr")).find((tr) => tr)!;
    expect(listRow.textContent).toContain("Traffic blocked");
    // The list of the phone layout also has the state.
    const card = screen.getAllByText("dashboard.acme.example.com").map((e) => e.closest(".site-cards li")).find((li) => li)!;
    expect(card.textContent).toContain("Traffic blocked");
    // On a phone, the badge makes the name wrap: the name breaks only after a dot.
    expect(card.querySelector(".cell-title")!.innerHTML).toBe("dashboard.<wbr>acme.<wbr>example.<wbr>com");
    expect(screen.getAllByText("api.acme.example.com").map((e) => e.closest("tr")).find((tr) => tr)!.textContent).not.toContain("Traffic blocked");
    expect(screen.getByRole("heading", { name: "Needs attention" }).closest("section")!.textContent).toContain("dashboard.acme.example.com used its bandwidth for this month.");
    cleanup();

    const notice = () => screen.getByText("This website has used its bandwidth for this month.").closest<HTMLElement>(".alert")!;
    render(<MemoryRouter initialEntries={[`/websites/${website("dashboard.acme.example.com").id}`]}><App /></MemoryRouter>);
    expect(notice().textContent).toContain(`The block ends on ${nextMonthUtc()} (UTC), or when the bandwidth limit becomes larger.`);
    // The date does not break across lines.
    expect(notice().textContent).toMatch(/ends on \d+\u00a0[A-Z][a-z]+\u00a0\d{4} \(UTC\)/);
    expect(notice().textContent).toContain("ask your provider for a larger plan");
    expect(within(notice()).queryByRole("link")).toBeNull();
    expect(screen.getByRole("heading", { level: 1 }).closest(".detail-title")!.textContent).toContain("Traffic blocked");
    cleanup();

    // The usage tab also says when the block ends.
    render(<MemoryRouter initialEntries={[`/websites/${website("dashboard.acme.example.com").id}/usage`]}><App /></MemoryRouter>);
    await waitFor(() => expect(screen.getByRole("main").textContent).toContain(`The edge proxy blocks the visitors of the website until ${nextMonthUtc()} (UTC).`));
    expect(screen.getByRole("main").textContent).toMatch(/until \d+\u00a0[A-Z][a-z]+\u00a0\d{4} \(UTC\)/);
    cleanup();

    render(<MemoryRouter initialEntries={[`/websites/${website("shop.acme.example.com").id}`]}><App /></MemoryRouter>);
    expect(screen.queryByText("This website has used its bandwidth for this month.")).toBeNull();
    cleanup();
    reset();

    // An administrator can select a plan with a larger limit.
    await open("administrator", () => `/websites/${website("dashboard.acme.example.com").id}`);
    expect(within(notice()).getByRole("link", { name: "select a plan" }).getAttribute("href")).toBe(`/websites/${website("dashboard.acme.example.com").id}/settings`);
  });

  it("shows that backups are not set up, with no button that can only fail (U5)", async () => {
    const api = await signedIn("owner");
    api.change<{ backups: { available: boolean } }>("/account", (body) => { body.backups.available = false; });
    const { refresh } = await import("../api/store");
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("shop.acme.example.com").id}`]}><App /></MemoryRouter>);
    const card = screen.getByRole("heading", { name: "Backups" }).closest("section")!;
    expect(card.textContent).toContain("Backups are not set up");
    expect(within(card).queryByRole("button")).toBeNull();
  });

  it("shows the digest of the image, or that the image has none (U8)", async () => {
    await open("owner", () => `/websites/${website("shop.acme.example.com").id}`);
    expect(screen.getByRole("heading", { name: "Runtime" }).closest("section")!.textContent).toMatch(/sha256:[0-9a-f]{64}/);
    cleanup();
    reset();
    const api = await signedIn("owner");
    api.change<{ data: { name: string; runtime: { digest: string | null } }[] }>("/websites?perPage=100&page=1", (body) => { body.data.find((w) => w.name === "shop.acme.example.com")!.runtime.digest = null; });
    const { refresh } = await import("../api/store");
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("shop.acme.example.com").id}`]}><App /></MemoryRouter>);
    expect(screen.getByRole("heading", { name: "Runtime" }).closest("section")!.textContent).toContain("No digest (tag only)");
  });
});
