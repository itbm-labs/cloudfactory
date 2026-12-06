// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import type { AppCatalogue, AppEntry, WebsiteApp } from "../api/apps";
import { apiJob, refresh, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

/** The sample data has the app pack "joomla": FrankenPHP and Apache + PHP-FPM with PHP 8.5 and 8.4, MariaDB or PostgreSQL. */
type ApiCatalogue = { data: AppEntry[]; meta: { appsLimit: AppCatalogue["limit"]; appsUsed: AppCatalogue["used"] } };
type ApiWebsites = { data: (Record<string, unknown> & { name: string; app: WebsiteApp | null })[] };

const WEBSITES = "/websites?perPage=100&page=1";
const FRANKENPHP_85 = "01m7cqzs80g1zfka0000000002";
const APACHE_85 = "01m7cqzs80g1zfka0000000004";
const NODE_24 = "01m7cqzs80g1zfka0000000006";

/** Adds a new website to the list of the API, from the Joomla website of the sample data, and gives it. */
function addWebsite(api: PanelApi, name: string, app: Partial<WebsiteApp> | null): Record<string, unknown> {
  let made: Record<string, unknown> = {};
  api.change<ApiWebsites>(WEBSITES, (body) => {
    const joomla = body.data.find((w) => w.name === "old.acme.example.com")!;
    made = { ...structuredClone(joomla), id: "new-app", name, status: "starting", app: app && { ...joomla.app!, ...app, adminUrl: `https://${name}/administrator/` } };
    body.data.push(made as ApiWebsites["data"][number]);
  });
  return made;
}

describe("the Apps page", () => {
  it("shows each app of a pack with its runtimes, its databases and the plan limit", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/apps"]}><App /></MemoryRouter>);
    const tile = (await screen.findByRole("heading", { name: "Joomla" })).closest("section")!;
    expect(tile.textContent).toContain("Joomla 6.2.2");
    expect(tile.textContent).toContain("Runtime: FrankenPHP with PHP 8.4 or 8.5; Apache + PHP-FPM with PHP 8.4 or 8.5");
    expect(tile.textContent).toContain("Database: MariaDB or PostgreSQL");
    expect(tile.textContent).toContain("Plan: at least 256 MiB of memory and 1024 MiB of disk space");
    expect(within(tile).getByRole("link", { name: "New Joomla website" }).getAttribute("href")).toBe("/websites/new?app=joomla");
    expect(screen.getByText("Websites with an app from a pack: 1 of 5 in your plan.")).toBeTruthy();
    // The built-in entries stay.
    expect(screen.getByRole("heading", { name: "WordPress" })).toBeTruthy();
  });

  it("says when the plan is full, and gives no link to an app that is not available", async () => {
    const api = await signedIn("owner");
    api.change<ApiCatalogue>("/apps", (body) => {
      body.meta.appsUsed = 5;
      body.data[0].available = false;
    });
    render(<MemoryRouter initialEntries={["/apps"]}><App /></MemoryRouter>);
    const tile = (await screen.findByRole("heading", { name: "Joomla" })).closest("section")!;
    expect(within(tile).queryByRole("link")).toBeNull();
    expect(tile.textContent).toContain("Not available now");
    expect(screen.getByText("Websites with an app from a pack: 5 of 5 in your plan. Ask your provider for a different plan.")).toBeTruthy();
  });

  it("shows an administrator with no customer the apps with no plan line", async () => {
    await signedIn("administrator");
    render(<MemoryRouter initialEntries={["/apps"]}><App /></MemoryRouter>);
    expect(await screen.findByRole("heading", { name: "Joomla" })).toBeTruthy();
    expect(screen.queryByText(/Websites with an app from a pack/)).toBeNull();
  });
});

describe("a new website with an app of a pack", () => {
  it("offers only the runtimes of the app, sends the app and shows the password of the administrator one time", async () => {
    const api = await signedIn("owner");
    render(<MemoryRouter initialEntries={["/websites/new?app=joomla"]}><App /></MemoryRouter>);
    expect(await screen.findByRole("heading", { name: "Joomla" })).toBeTruthy();
    expect((screen.getByLabelText("Application") as HTMLSelectElement).value).toBe("pack:joomla");

    // The runtimes and the versions of the app, and no other image. The first version of the app is the default.
    expect(screen.getByRole("radio", { name: "FrankenPHP · PHP 8.5" })).toMatchObject({ checked: true, value: FRANKENPHP_85 });
    expect(screen.queryByRole("radio", { name: "Node.js" })).toBeNull();
    expect(screen.queryByRole("radio", { name: "Go" })).toBeNull();
    fireEvent.click(screen.getByRole("radio", { name: "Apache + PHP-FPM" }));
    const versions = screen.getByRole("group", { name: "Version" });
    expect(within(versions).getAllByRole("radio").map((r) => r.closest("label")?.textContent)).toEqual(["PHP 8.4", "PHP 8.5"]);
    expect(screen.getByRole("radio", { name: "Apache + PHP-FPM · PHP 8.5" })).toHaveProperty("checked", true);

    // An app needs a public website. The app gives its commands, and the panel does not install WordPress.
    expect(screen.getByRole("radio", { name: /Private website/ })).toHaveProperty("disabled", true);
    expect(screen.queryByLabelText("Start command")).toBeNull();
    expect(screen.queryByText("Install WordPress")).toBeNull();
    expect(screen.queryByLabelText("Language")).toBeNull();
    expect(screen.queryByLabelText("Time zone")).toBeNull();
    expect(screen.getByText(/The plan must give at least 256 MiB of memory and 1024 MiB of disk space\./)).toBeTruthy();
    const database = screen.getByLabelText("Database") as HTMLSelectElement;
    expect([...database.options].map((o) => o.textContent)).toEqual(["MariaDB", "PostgreSQL"]);
    expect(database.value).toBe("mariadb");

    fireEvent.change(screen.getByLabelText("Primary domain"), { target: { value: "cms.acme.example.com" } });
    fireEvent.change(database, { target: { value: "postgresql" } });
    fireEvent.change(screen.getByLabelText("Site title"), { target: { value: " Acme CMS " } });
    fireEvent.change(screen.getByLabelText("Administrator user name"), { target: { value: "olu" } });
    fireEvent.change(screen.getByLabelText("Administrator email"), { target: { value: "olu@acme.example.com" } });
    const made = addWebsite(api, "cms.acme.example.com", { status: "installing" });
    api.on("POST /websites", () => [202, {
      website: made, job: apiJob({ id: "job-new", action: "CreateWebsite", websiteId: "new-app" }),
      app: { admin: { user: "olu", email: "olu@acme.example.com", password: "Kx7mPq2Lw9Zr4Tb8Nc3Vd6Hs", url: "https://cms.acme.example.com/administrator/" } },
    }]);
    fireEvent.click(screen.getByRole("button", { name: "Create website" }));

    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByRole("heading", { name: "Joomla is being installed" })).toBeTruthy();
    expect(within(dialog).getByLabelText("Administrator password").textContent).toBe("Kx7mPq2Lw9Zr4Tb8Nc3Vd6Hs");
    expect(within(dialog).getByLabelText("Administrator user name").textContent).toBe("olu");
    expect(within(dialog).getByRole("link", { name: /cms\.acme\.example\.com\/administrator/ }).getAttribute("href")).toBe("https://cms.acme.example.com/administrator/");
    const body = api.changes.find((c) => c.path === "/websites")!.body as Record<string, unknown>;
    expect(body).toMatchObject({ name: "cms.acme.example.com", application: "Joomla", imageId: APACHE_85 });
    expect(body.app).toEqual({ pack: "joomla", engine: "postgresql", title: "Acme CMS", adminUser: "olu", adminEmail: "olu@acme.example.com" });
    expect(body).not.toHaveProperty("wordpress");
    expect(body).not.toHaveProperty("command");
    expect(body).not.toHaveProperty("installCommand");
    expect(body).not.toHaveProperty("kind");

    fireEvent.click(within(dialog).getByRole("button", { name: "Open the website" }));
    expect(await screen.findByRole("heading", { name: "cms.acme.example.com" })).toBeTruthy();
    const card = screen.getByRole("heading", { name: "App" }).closest(".card") as HTMLElement;
    expect(within(card).getByText("Installing")).toBeTruthy();
    expect(card.textContent).toContain("Visitors see the maintenance page until the install is complete.");
  });

  it("uses a public website for the app of the address, also while the catalogue loads", async () => {
    const api = await signedIn("owner");
    // The catalogue answers when the test lets it.
    let answer = () => {};
    const loaded = new Promise<void>((resolve) => { answer = resolve; });
    const panelFetch = globalThis.fetch;
    vi.stubGlobal("fetch", async (url: string, init?: RequestInit) => {
      if (url === "/api/v1/apps") await loaded;
      return panelFetch(url, init);
    });
    render(<MemoryRouter initialEntries={["/websites/new?app=joomla"]}><App /></MemoryRouter>);
    const worker = await screen.findByRole("radio", { name: /Background worker/ });
    expect(screen.getByRole("option", { name: "Loading the apps…" })).toBeTruthy();
    expect(worker).toHaveProperty("disabled", true);
    expect(screen.getByRole("radio", { name: /Private website/ })).toHaveProperty("disabled", true);
    fireEvent.click(worker);
    expect(screen.getByRole("radio", { name: /Public website/ })).toHaveProperty("checked", true);
    expect(worker).toHaveProperty("checked", false);
    // The page sends no website before it has the app.
    const create = screen.getByRole("button", { name: "Create website" });
    expect(create).toHaveProperty("disabled", true);
    fireEvent.submit(create.closest("form")!);
    expect(api.changes.some((c) => c.path === "/websites")).toBe(false);

    answer();
    expect(await screen.findByRole("heading", { name: "Joomla" })).toBeTruthy();
    expect(screen.getByRole("radio", { name: /Public website/ })).toHaveProperty("checked", true);
    expect(screen.getByLabelText("Primary domain")).toBeTruthy();
    expect(screen.queryByLabelText("Start command")).toBeNull();
    fireEvent.change(screen.getByLabelText("Primary domain"), { target: { value: "cms.acme.example.com" } });
    api.on("POST /websites", () => [422, { message: "x", errors: {} }]);
    fireEvent.click(screen.getByRole("button", { name: "Create website" }));
    await waitFor(() => expect(api.changes.some((c) => c.path === "/websites")).toBe(true));
    const body = api.changes.find((c) => c.path === "/websites")!.body as Record<string, unknown>;
    expect(body).toMatchObject({ name: "cms.acme.example.com", app: { pack: "joomla" } });
    expect(body).not.toHaveProperty("kind");
    expect(body).not.toHaveProperty("command");
  });

  it("shows the errors of the API next to the fields of the app", async () => {
    const api = await signedIn("owner");
    render(<MemoryRouter initialEntries={["/websites/new?app=joomla"]}><App /></MemoryRouter>);
    fireEvent.change(await screen.findByLabelText("Site title"), { target: { value: "Acme" } });
    api.on("POST /websites", () => [422, { message: "x", errors: {
      "app.adminUser": ["Use 3 to 60 letters, digits, dots, underscores and hyphens. Start with a letter or a digit. Do not use admin or administrator."],
      app: ["The Business plan allows 5 websites with an app."],
      imageId: ["The app Joomla needs FrankenPHP or Apache + PHP-FPM with PHP 8.5 or 8.4."],
    } }]);
    fireEvent.click(screen.getByRole("button", { name: "Create website" }));
    await waitFor(() => expect(screen.getByLabelText("Administrator user name").getAttribute("aria-invalid")).toBe("true"));
    expect(screen.getByText("The Business plan allows 5 websites with an app.")).toBeTruthy();
    expect(screen.getByText("The app Joomla needs FrankenPHP or Apache + PHP-FPM with PHP 8.5 or 8.4.")).toBeTruthy();
  });

  it("sends the language, the time zone and no database for an app that asks for them, and opens the website with no password", async () => {
    const api = await signedIn("owner");
    api.change<ApiCatalogue>("/apps", (body) => {
      Object.assign(body.data[0], {
        fields: ["title", "locale", "timezone"],
        databases: [{ engine: "none", name: "No database" }],
        runtimes: [{ runtime: "node", label: "Node.js", versions: [{ version: "24", imageId: NODE_24 }] }],
        phpExtensions: [],
        minMemory: null,
        minDisk: null,
      });
    });
    render(<MemoryRouter initialEntries={["/websites/new"]}><App /></MemoryRouter>);
    fireEvent.change(await screen.findByLabelText("Primary domain"), { target: { value: "notes.acme.example.com" } });
    await waitFor(() => expect(screen.getByRole("option", { name: "Joomla" })).toBeTruthy());
    fireEvent.change(screen.getByLabelText("Application"), { target: { value: "pack:joomla" } });
    expect(screen.getByRole("radio", { name: "Node.js" })).toHaveProperty("checked", true);
    expect(screen.queryByRole("radio", { name: "FrankenPHP" })).toBeNull();
    expect(screen.queryByLabelText("Start command")).toBeNull();
    expect(screen.queryByLabelText("Administrator user name")).toBeNull();
    expect([...(screen.getByLabelText("Database") as HTMLSelectElement).options].map((o) => o.textContent)).toEqual(["No database"]);
    fireEvent.change(screen.getByLabelText("Site title"), { target: { value: "Notes" } });
    fireEvent.change(screen.getByLabelText("Language"), { target: { value: "de_DE" } });
    fireEvent.change(screen.getByLabelText("Time zone"), { target: { value: "Europe/Berlin" } });
    const made = addWebsite(api, "notes.acme.example.com", { status: "installing", engine: "none", adminUser: null });
    api.on("POST /websites", () => [202, { website: made, job: apiJob({ id: "job-new", action: "CreateWebsite", websiteId: "new-app" }), app: { admin: null } }]);
    fireEvent.click(screen.getByRole("button", { name: "Create website" }));

    expect(await screen.findByRole("heading", { name: "notes.acme.example.com" })).toBeTruthy();
    expect(screen.queryByRole("dialog")).toBeNull();
    const body = api.changes.find((c) => c.path === "/websites")!.body as Record<string, unknown>;
    expect(body).toMatchObject({ imageId: NODE_24, application: "Joomla" });
    expect(body.app).toEqual({ pack: "joomla", engine: "none", title: "Notes", locale: "de_DE", timezone: "Europe/Berlin" });
    expect(body).not.toHaveProperty("command");
    expect(body).not.toHaveProperty("installCommand");
    const card = screen.getByRole("heading", { name: "App" }).closest(".card") as HTMLElement;
    expect(within(card).getByText("No database")).toBeTruthy();
  });

  it("goes back to the usual runtimes for a different application", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/websites/new?app=joomla"]}><App /></MemoryRouter>);
    expect(await screen.findByRole("heading", { name: "Joomla" })).toBeTruthy();
    expect(screen.getByRole("radio", { name: "FrankenPHP · PHP 8.5" })).toHaveProperty("checked", true);
    fireEvent.change(screen.getByLabelText("Application"), { target: { value: "Express" } });
    expect(screen.queryByRole("heading", { name: "Joomla" })).toBeNull();
    expect(screen.getByRole("radio", { name: /Node\.js 26/ })).toHaveProperty("checked", true);
    expect(screen.getByLabelText("Start command")).toBeTruthy();
    expect(screen.getByRole("radio", { name: /Private website/ })).toHaveProperty("disabled", false);
  });

  it("uses WordPress for an app that the panel does not have", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/websites/new?app=nothing"]}><App /></MemoryRouter>);
    await waitFor(() => expect((screen.getByLabelText("Application") as HTMLSelectElement).value).toBe("WordPress"));
    expect(screen.getByText("Install WordPress")).toBeTruthy();
    expect(screen.getByRole("radio", { name: "Go" })).toBeTruthy();
  });
});

describe("the app of a website", () => {
  it("shows the app, its version, its state and the administration page", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={[`/websites/${website("old.acme.example.com").id}`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "App" })).closest(".card") as HTMLElement;
    expect(card.textContent).toContain("Joomla 6.2.2");
    expect(card.textContent).toContain("From the pack joomla 1.0.0");
    expect(within(card).getByText("Ready")).toBeTruthy();
    expect(within(card).getByText("PostgreSQL")).toBeTruthy();
    expect(within(card).getByText("olu")).toBeTruthy();
    expect(within(card).getByRole("link", { name: /Open Joomla admin/ }).getAttribute("href")).toBe("https://old.acme.example.com/administrator/");
    // WordPress does not go on an app website.
    expect(screen.queryByRole("link", { name: "WordPress" })).toBeNull();
  });

  it("shows the error of an install that failed", async () => {
    const api = await signedIn("owner");
    api.change<ApiWebsites>(WEBSITES, (body) => {
      Object.assign(body.data.find((w) => w.name === "old.acme.example.com")!.app!, { status: "failed", error: "the build command 1 failed with the exit status 1: composer: not found" });
    });
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("old.acme.example.com").id}`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "App" })).closest(".card") as HTMLElement;
    expect(within(card).getByText("Failed")).toBeTruthy();
    expect(within(card).getByRole("alert").textContent).toContain("the build command 1 failed with the exit status 1: composer: not found");
    expect(within(card).getByRole("alert").textContent).toContain("remove the website and install the app again");
    expect(within(card).queryByRole("link", { name: /Open Joomla admin/ })).toBeNull();
  });

  it("says that Try again continues the install when the panel could not make the website", async () => {
    const api = await signedIn("owner");
    api.change<ApiWebsites>(WEBSITES, (body) => {
      const w = body.data.find((x) => x.name === "old.acme.example.com")!;
      w.status = "failed";
      Object.assign(w.app!, { status: "failed", canContinue: true, error: "The step \"Create Unix user\" failed on the server. Your provider can see the details." });
    });
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("old.acme.example.com").id}`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "App" })).closest(".card") as HTMLElement;
    const alert = within(card).getByRole("alert").textContent ?? "";
    expect(alert).toContain("Correct the cause, then click Try again: the panel makes the website and continues the install.");
    expect(alert).not.toContain("remove the website");
  });

  it("says to remove the website when Try again cannot continue the install", async () => {
    const api = await signedIn("owner");
    api.change<ApiWebsites>(WEBSITES, (body) => {
      const w = body.data.find((x) => x.name === "old.acme.example.com")!;
      w.status = "failed";
      Object.assign(w.app!, { status: "failed", canContinue: false, error: "The app pack changed after the panel could not make the website. Remove the website, then install the app again." });
    });
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("old.acme.example.com").id}`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "App" })).closest(".card") as HTMLElement;
    const alert = within(card).getByRole("alert").textContent ?? "";
    expect(alert).toContain("To try again, remove the website and install the app again in a new website.");
    expect(alert).not.toContain("continues the install");
  });

  it("follows the job of an install and shows the app when the job ends", async () => {
    const api = await signedIn("owner");
    const id = website("old.acme.example.com").id;
    const job = (state: string) => apiJob({ id: "job-install", action: "InstallApp", title: "Install Joomla on old.acme.example.com", state, websiteId: id });
    const setStatus = (status: WebsiteApp["status"]) => api.change<ApiWebsites>(WEBSITES, (body) => { body.data.find((w) => w.name === "old.acme.example.com")!.app!.status = status; });
    setStatus("installing");
    api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => { body.data.unshift(job("running")); });
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${id}`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "App" })).closest(".card") as HTMLElement;
    expect(within(card).getByText("Installing")).toBeTruthy();

    // The agent completes the job. The card reads the job, then the state again.
    setStatus("ready");
    api.change<{ data: { id: string }[] }>("/jobs?perPage=50", (body) => { body.data[0] = job("succeeded"); });
    api.on("GET /jobs/job-install", () => ({ data: job("succeeded") }));
    expect(await within(card).findByText("Ready", undefined, { timeout: 5000 })).toBeTruthy();
    expect(within(card).getByRole("link", { name: /Open Joomla admin/ })).toBeTruthy();
  });

  it("reads the state again while the install has no job, only while the tab is visible", async () => {
    const api = await signedIn("owner");
    const id = website("old.acme.example.com").id;
    api.change<ApiWebsites>(WEBSITES, (body) => { body.data.find((w) => w.name === "old.acme.example.com")!.app!.status = "installing"; });
    await refresh();
    // The fixtures have no active job of the website: the card reads the state each 5 seconds.
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    render(<MemoryRouter initialEntries={[`/websites/${id}`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "App" })).closest(".card") as HTMLElement;
    expect(within(card).getByText("Installing")).toBeTruthy();
    // A load of the state starts with the request "GET /me", at once.
    await refresh();
    const loads = () => vi.mocked(fetch).mock.calls.filter(([url]) => url === "/api/v1/me").length;
    const before = loads();

    const visibility = vi.spyOn(document, "visibilityState", "get").mockReturnValue("hidden");
    vi.advanceTimersByTime(15000);
    expect(loads()).toBe(before);

    visibility.mockReturnValue("visible");
    vi.advanceTimersByTime(5000);
    expect(loads()).toBe(before + 1);
    await refresh();
  });

  it("shows no app card for a website with no app", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={[`/websites/${website("shop.acme.example.com").id}`]}><App /></MemoryRouter>);
    expect(await screen.findByRole("heading", { name: "Runtime" })).toBeTruthy();
    expect(screen.queryByRole("heading", { name: "App" })).toBeNull();
  });
});
