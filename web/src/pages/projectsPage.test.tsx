// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import type { Project } from "../api/projects";
import { getState, signIn } from "../api/store";
import type { Role } from "../api/types";
import { apiJob, EMAIL, fixture, panelApi, refresh, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, path: string | (() => string) = "/projects"): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={[typeof path === "string" ? path : path()]}><App /></MemoryRouter>);
  return api;
}

/** A preview of a pull request in the sample data. */
const PREVIEW = "pr-42.preview.acme.example.com";
const main = () => screen.getByRole("main");
const projects = (role: Role) => fixture<{ data: Project[] }>(role, "GET /projects").body.data;
const project = (role: Role, name: string) => projects(role).find((p) => p.name === name)!;
const environment = (role: Role, name: string, env: string) => project(role, name).environments.find((e) => e.name === env)!;
/** The card of a project (level 2) or of an environment (level 3). */
const card = async (name: string, level: 2 | 3 = 2) => (await within(main()).findByRole("heading", { name, level })).closest("section")!;
const environmentCard = async (projectName: string, env: string) => within(await card(projectName)).getByRole("heading", { name: env, level: 3 }).closest("section")!;
const changes = (api: PanelApi) => api.changes.filter((c) => !c.path.startsWith("/auth")).map((c) => [c.method, c.path, c.body]);

describe("the projects page", () => {
  it("shows an owner the projects, their variables, environments, websites and database servers", async () => {
    await open("owner");
    const shop = await card("Shop");
    expect(screen.getByRole("heading", { name: "Projects", level: 1 })).toBeTruthy();
    expect(main().textContent).toContain("A website gets the variables of its project, then the variables of its environment, then its own variables. A later value replaces an earlier value with the same name.");
    expect(shop.textContent).toContain("The online shop, its API and its workers.");
    // The panel shows the names of the variables, never the values.
    const shared = within(shop).getByRole("list", { name: "Variables of the project Shop" });
    expect(within(shared).getAllByRole("listitem").map((li) => li.querySelector("code")?.textContent)).toEqual(["MAIL_FROM_ADDRESS", "SENTRY_DSN"]);
    expect(shared.textContent).toContain("= ••••••");
    expect(within(shop).getAllByRole("heading", { level: 3 }).map((h) => h.textContent)).toEqual(["Variables of the project", "production", "staging", "preview"]);

    const production = await environmentCard("Shop", "production");
    // A reference to a secret manager is in the list too, with where its value is.
    const variables = within(production).getByRole("list", { name: "Variables of the environment Shop (production)" });
    expect(within(variables).getAllByRole("listitem").map((li) => li.querySelector("code")?.textContent)).toEqual(["APP_ENV", "LOG_LEVEL", "STRIPE_SECRET"]);
    expect(variables.textContent).toContain("STRIPE_SECRET from Acme Doppler, path shop/prd, key STRIPE_SECRET_KEY");
    const websites = within(production).getByRole("list", { name: "Websites of Shop (production)" });
    expect(within(websites).getAllByRole("link").map((a) => [a.textContent, a.getAttribute("href")])).toEqual([
      ["api.acme.example.com", `/websites/${website("api.acme.example.com").id}`],
      ["orders-1c16.internal", `/websites/${website("orders-1c16.internal").id}`],
      ["queue-00b1.internal", `/websites/${website("queue-00b1.internal").id}`],
      ["shop.acme.example.com", `/websites/${website("shop.acme.example.com").id}`],
    ]);
    expect(websites.textContent).toContain("Background worker · Running");
    const servers = within(production).getByRole("list", { name: "Database servers of Shop (production)" });
    expect(within(servers).getAllByRole("listitem").map((li) => li.querySelector("strong")?.textContent)).toEqual(["mariadb-1", "valkey-1"]);
    expect((await environmentCard("Shop", "preview")).textContent).toContain("No websites.");

    const dashboard = await card("Dashboard");
    expect(dashboard.textContent).toContain("dashboard.acme.example.com");
    // With one customer, the page does not name the customer.
    expect(main().textContent).not.toContain("Acme Ltd");
    // The page of an owner has no words for administrators.
    expect(document.body.textContent).not.toMatch(/administrator|undefined|cgroup|(?<!database )servers|Finish setup/i);
    expect(screen.getByRole("link", { name: "Projects" }).getAttribute("href")).toBe("/projects");
  });

  it("sets and removes a shared variable, and follows the jobs of the websites", async () => {
    const api = panelApi("owner");
    let loads = 0;
    api.on("GET /projects", () => { loads++; return fixture("owner", "GET /projects").body; });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/projects"]}><App /></MemoryRouter>);
    const shop = await card("Shop");
    expect(loads).toBe(1);
    const shopId = project("owner", "Shop").id;
    const shopSite = website("shop.acme.example.com").id;
    const job = apiJob({ title: "Apply project variables", action: "SetRuntime", state: "running", websiteId: shopSite });
    api.on(`PATCH /projects/${shopId}/environment`, () => [202, { project: project("owner", "Shop"), jobs: [job] }]);
    api.on(`GET /jobs/${job.id}`, () => ({ data: job }));
    // The panel loads its state again after the change: the API then lists the new job.
    api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => { body.data.unshift(job); });

    const form = within(shop).getByRole("form", { name: "Set a variable of the project Shop" });
    expect((within(form).getByRole("button", { name: "Add variable" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(within(form).getByLabelText("Name"), { target: { value: " STRIPE_KEY " } });
    fireEvent.change(within(form).getByLabelText("Value"), { target: { value: "sk_test_1" } });
    fireEvent.click(within(form).getByRole("button", { name: "Add variable" }));
    await waitFor(() => expect(loads).toBe(2));
    expect(changes(api)).toEqual([["PATCH", `/projects/${shopId}/environment`, { variables: { STRIPE_KEY: "sk_test_1" } }]]);
    expect((within(form).getByLabelText("Name") as HTMLInputElement).value).toBe("");
    // The page shows the job of each website that starts a new container.
    expect(getState().jobs.some((j) => j.title === "Apply project variables" && j.websiteId === shopSite)).toBe(true);
    await waitFor(() => expect(within(main()).getByRole("list", { name: "Websites of Shop (production)" }).textContent).toContain("Apply project variables…"));

    // A name of the project gets a new value.
    fireEvent.change(within(form).getByLabelText("Name"), { target: { value: "SENTRY_DSN" } });
    fireEvent.change(within(form).getByLabelText("Value"), { target: { value: "https://key@sentry.example/1" } });
    expect(within(form).getByRole("button", { name: "Replace value" })).toBeTruthy();

    const production = environment("owner", "Shop", "production");
    api.on(`PATCH /project-environments/${production.id}/environment`, () => ({ project: project("owner", "Shop"), jobs: [] }));
    fireEvent.click(within(await environmentCard("Shop", "production")).getByRole("button", { name: "Remove LOG_LEVEL from the environment Shop (production)" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["PATCH", `/project-environments/${production.id}/environment`, { variables: { LOG_LEVEL: null } }]));
    await waitFor(() => expect(loads).toBe(3));
  });

  it("shows the error of a variable next to its name", async () => {
    const api = await open("owner");
    const shop = await card("Shop");
    api.on("PATCH /projects/*/environment", () => [422, { message: "The name is not valid.", errors: { "variables.1BAD": ["Use letters, digits and underscores."] } }]);
    const form = within(shop).getByRole("form", { name: "Set a variable of the project Shop" });
    fireEvent.change(within(form).getByLabelText("Name"), { target: { value: "1BAD" } });
    fireEvent.change(within(form).getByLabelText("Value"), { target: { value: "x" } });
    fireEvent.click(within(form).getByRole("button", { name: "Add variable" }));
    await waitFor(() => expect(within(form).getByLabelText("Name").getAttribute("aria-invalid")).toBe("true"));
    expect(form.textContent).toContain("Use letters, digits and underscores.");
  });

  it("removes a project and an environment only after a confirmation", async () => {
    const api = await open("owner");
    const shop = await card("Shop");
    const shopId = project("owner", "Shop").id;
    api.on(`DELETE /projects/${shopId}`, () => ({ jobs: [apiJob({ title: "Apply environment variables", action: "SetRuntime", websiteId: website("api.acme.example.com").id })] }));
    fireEvent.click(within(shop).getByRole("button", { name: "Actions for the project Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove project" }));
    const confirm = screen.getByRole("dialog", { name: "Remove project Shop?" });
    expect(confirm.textContent).toContain("The websites and the database servers of the project stay. They are then in no project.");
    expect(confirm.textContent).toContain("The websites lose the shared variables of the project and of its environments. Each website whose variables change starts a new container, with no stop.");
    expect(changes(api)).toEqual([]);
    fireEvent.click(within(confirm).getByRole("button", { name: "Remove project" }));
    await waitFor(() => expect(changes(api)).toEqual([["DELETE", `/projects/${shopId}`, undefined]]));
    expect(screen.queryByRole("dialog")).toBeNull();

    // A project keeps at least one environment.
    fireEvent.click(within(await environmentCard("Dashboard", "production")).getByRole("button", { name: "Actions for the environment production of Dashboard" }));
    expect(screen.queryByRole("menuitem", { name: "Remove environment" })).toBeNull();
    fireEvent.keyDown(document, { key: "Escape" });

    const staging = environment("owner", "Shop", "staging");
    api.on(`DELETE /project-environments/${staging.id}`, () => ({ project: project("owner", "Shop"), jobs: [] }));
    fireEvent.click(within(await environmentCard("Shop", "staging")).getByRole("button", { name: "Actions for the environment staging of Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove environment" }));
    const confirmEnv = screen.getByRole("dialog", { name: "Remove environment staging?" });
    expect(confirmEnv.textContent).toContain("The websites and the database servers of the environment staging stay.");
    fireEvent.click(within(confirmEnv).getByRole("button", { name: "Remove environment" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["DELETE", `/project-environments/${staging.id}`, undefined]));
  });

  it("renames a project and an environment, and adds an environment", async () => {
    const api = await open("owner");
    const shop = await card("Shop");
    const shopId = project("owner", "Shop").id;
    api.on(`PATCH /projects/${shopId}`, (body) => ({ ...project("owner", "Shop"), ...(body as object) }));
    fireEvent.click(within(shop).getByRole("button", { name: "Actions for the project Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change name and description" }));
    const edit = screen.getByRole("dialog", { name: "Change project Shop" });
    fireEvent.change(within(edit).getByLabelText("Name"), { target: { value: "Web shop" } });
    fireEvent.change(within(edit).getByLabelText(/^Description/), { target: { value: "The shop." } });
    fireEvent.click(within(edit).getByRole("button", { name: "Save project" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api).at(-1)).toEqual(["PATCH", `/projects/${shopId}`, { name: "Web shop", description: "The shop." }]);

    const preview = environment("owner", "Shop", "preview");
    api.on(`PATCH /project-environments/${preview.id}`, () => [422, { message: "The project has an environment with this name.", errors: { name: ["The project has an environment with this name."] } }]);
    fireEvent.click(within(await environmentCard("Shop", "preview")).getByRole("button", { name: "Actions for the environment preview of Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Rename environment" }));
    const rename = screen.getByRole("dialog", { name: "Rename environment preview" });
    fireEvent.change(within(rename).getByLabelText(/^Name/), { target: { value: "staging" } });
    fireEvent.click(within(rename).getByRole("button", { name: "Rename environment" }));
    await waitFor(() => expect(rename.textContent).toContain("The project has an environment with this name."));
    expect(within(rename).getByLabelText(/^Name/).getAttribute("aria-invalid")).toBe("true");
    fireEvent.click(within(rename).getByRole("button", { name: "Cancel" }));

    api.on(`POST /projects/${shopId}/environments`, () => [201, project("owner", "Shop")]);
    fireEvent.click(within(shop).getByRole("button", { name: "Actions for the project Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Add environment" }));
    const add = screen.getByRole("dialog", { name: "Add an environment to Shop" });
    fireEvent.change(within(add).getByLabelText(/^Name/), { target: { value: " qa " } });
    fireEvent.click(within(add).getByRole("button", { name: "Add environment" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api).at(-1)).toEqual(["POST", `/projects/${shopId}/environments`, { name: "qa" }]);
  });

  it("loads the state again after a new name, so that the websites and the database servers show the new names", async () => {
    const api = await open("owner");
    const shopId = project("owner", "Shop").id;
    const production = environment("owner", "Shop", "production");
    type Member = { project?: { id: string; name: string; environmentId: string; environmentName: string } | null };
    // The API gives the new names in the answers of the projects, the websites and the database servers.
    const rename = (change: (p: NonNullable<Member["project"]>) => void) => {
      for (const path of ["/websites?perPage=100&page=1", "/database-servers"]) {
        api.change<{ data: Member[] }>(path, (body) => { for (const m of body.data) if (m.project) change(m.project); });
      }
    };
    api.on(`PATCH /projects/${shopId}`, (body) => {
      const name = (body as { name: string }).name;
      api.change<{ data: Project[] }>("/projects", (b) => { b.data.find((p) => p.id === shopId)!.name = name; });
      rename((p) => { if (p.id === shopId) p.name = name; });
      return { ...project("owner", "Shop"), name };
    });
    api.on(`PATCH /project-environments/${production.id}`, (body) => {
      const name = (body as { name: string }).name;
      api.change<{ data: Project[] }>("/projects", (b) => { b.data.find((p) => p.id === shopId)!.environments.find((e) => e.id === production.id)!.name = name; });
      rename((p) => { if (p.environmentId === production.id) p.environmentName = name; });
      return project("owner", "Shop");
    });
    // The options of the selects of the environment staging.
    const options = async (projectName: string) => within(await environmentCard(projectName, "staging")).getAllByRole("option").map((o) => o.textContent);
    expect(await options("Shop")).toContain("shop.acme.example.com (now in Shop, production)");

    fireEvent.click(within(await card("Shop")).getByRole("button", { name: "Actions for the project Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change name and description" }));
    const edit = screen.getByRole("dialog", { name: "Change project Shop" });
    fireEvent.change(within(edit).getByLabelText("Name"), { target: { value: "Web shop" } });
    fireEvent.click(within(edit).getByRole("button", { name: "Save project" }));
    await waitFor(() => expect(website("shop.acme.example.com").project?.name).toBe("Web shop"));
    expect(await options("Web shop")).toContain("shop.acme.example.com (now in Web shop, production)");

    fireEvent.click(within(await environmentCard("Web shop", "production")).getByRole("button", { name: "Actions for the environment production of Web shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Rename environment" }));
    const dialog = screen.getByRole("dialog", { name: "Rename environment production" });
    fireEvent.change(within(dialog).getByLabelText(/^Name/), { target: { value: "prod" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Rename environment" }));
    // The selects of the other environments say where each website and each database server is now.
    await waitFor(async () => expect(await options("Web shop")).toContain("shop.acme.example.com (now in Web shop, prod)"));
    expect(await options("Web shop")).toContain("mariadb-1 · MariaDB (now in Web shop, prod)");
    expect(changes(api)).toEqual([["PATCH", `/projects/${shopId}`, { name: "Web shop", description: "The online shop, its API and its workers." }], ["PATCH", `/project-environments/${production.id}`, { name: "prod" }]]);
  });

  it("does not take the old names from a load that started before the new name", async () => {
    const api = await open("owner");
    const shopId = project("owner", "Shop").id;
    api.on(`PATCH /projects/${shopId}`, (body) => {
      const name = (body as { name: string }).name;
      api.change<{ data: Project[] }>("/projects", (b) => { b.data.find((p) => p.id === shopId)!.name = name; });
      api.change<{ data: { project?: { id: string; name: string } | null }[] }>("/websites?perPage=100&page=1", (b) => { for (const w of b.data) if (w.project?.id === shopId) w.project.name = name; });
      return { ...project("owner", "Shop"), name };
    });
    await card("Shop");
    // A load starts before the change and reads the websites with the old names. The load ends
    // after the change.
    const fetch = globalThis.fetch;
    let release = () => {};
    const held = new Promise<void>((r) => { release = r; });
    let read = false;
    vi.stubGlobal("fetch", async (url: string, init?: RequestInit) => {
      const answer = fetch(url, init);
      if (url.endsWith("/websites?perPage=100&page=1")) read = true;
      if (url.endsWith("/jobs?perPage=50")) await held;
      return answer;
    });
    void refresh();
    await waitFor(() => expect(read).toBe(true));

    fireEvent.click(within(await card("Shop")).getByRole("button", { name: "Actions for the project Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change name and description" }));
    const edit = screen.getByRole("dialog", { name: "Change project Shop" });
    fireEvent.change(within(edit).getByLabelText("Name"), { target: { value: "Web shop" } });
    fireEvent.click(within(edit).getByRole("button", { name: "Save project" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    release();
    // The panel loads its state again after the load that started before the change.
    await waitFor(() => expect(website("shop.acme.example.com").project?.name).toBe("Web shop"));
  });

  it("puts a website and a database server of the same customer in an environment, and takes them out", async () => {
    const api = await open("owner");
    const staging = environment("owner", "Shop", "staging");
    const stagingCard = await environmentCard("Shop", "staging");
    const form = within(stagingCard).getByRole("form", { name: "Add a website to Shop (staging)" });
    const options = within(form).getAllByRole("option").map((o) => o.textContent);
    // The websites of the customer that are not in the environment, with their project.
    expect(options).toContain("acme.example.com");
    expect(options).toContain("shop.acme.example.com (now in Shop, production)");
    expect(options).not.toContain("storefront.acme.example.com");
    // A preview follows the project of its website.
    expect(options).not.toContain(PREVIEW);
    const site = website("acme.example.com").id;
    api.on(`PUT /websites/${site}/project`, () => [422, { message: "The website would have too many variables.", errors: { environmentId: ["The website acme.example.com would have 51 environment variables with the variables of its project. A website can have 50. Remove some variables first."] } }]);
    fireEvent.change(within(form).getByLabelText("Website"), { target: { value: site } });
    fireEvent.click(within(form).getByRole("button", { name: "Add website" }));
    await waitFor(() => expect(within(form).getByLabelText("Website").getAttribute("aria-invalid")).toBe("true"));
    // The form shows the message once, next to the select.
    expect(stagingCard.textContent?.match(/would have 51 environment variables/g)).toHaveLength(1);
    api.on(`PUT /websites/${site}/project`, () => [202, { website: fixture<{ data: unknown[] }>("owner", "GET /websites?perPage=100&page=1").body.data[0], job: apiJob({ title: "Apply environment variables", action: "SetRuntime", websiteId: site }) }]);
    fireEvent.click(within(form).getByRole("button", { name: "Add website" }));
    await waitFor(() => expect(changes(api)).toEqual([["PUT", `/websites/${site}/project`, { environmentId: staging.id }], ["PUT", `/websites/${site}/project`, { environmentId: staging.id }]]));

    const storefront = website("storefront.acme.example.com").id;
    api.on(`PUT /websites/${storefront}/project`, () => ({ website: fixture<{ data: unknown[] }>("owner", "GET /websites?perPage=100&page=1").body.data[0], job: null }));
    fireEvent.click(within(stagingCard).getByRole("button", { name: "Remove storefront.acme.example.com from the project" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["PUT", `/websites/${storefront}/project`, { environmentId: null }]));

    const server = getState().databaseServers.find((d) => d.name === "postgresql-1")!;
    const answer = fixture<{ data: Record<string, unknown>[] }>("owner", "GET /database-servers").body.data.find((d) => d.id === server.id);
    api.on(`PUT /database-servers/${server.id}/project`, () => ({ ...answer, project: { id: project("owner", "Shop").id, name: "Shop", environmentId: staging.id, environmentName: "staging" } }));
    const servers = within(stagingCard).getByRole("form", { name: "Add a database server to Shop (staging)" });
    expect(within(servers).getAllByRole("option").map((o) => o.textContent)).toContain("mariadb-1 · MariaDB (now in Shop, production)");
    fireEvent.change(within(servers).getByLabelText("Database server"), { target: { value: server.id } });
    fireEvent.click(within(servers).getByRole("button", { name: "Add database server" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["PUT", `/database-servers/${server.id}/project`, { environmentId: staging.id }]));
  });

  it("shows the error of the last action only", async () => {
    const api = await open("owner");
    const staging = await environmentCard("Shop", "staging");
    const storefront = website("storefront.acme.example.com").id;
    const site = website("acme.example.com").id;
    const suspended = [409, { message: "This customer is suspended." }];
    const answer = { website: fixture<{ data: unknown[] }>("owner", "GET /websites?perPage=100&page=1").body.data[0], job: null };
    api.on(`PUT /websites/${storefront}/project`, () => suspended);
    fireEvent.click(within(staging).getByRole("button", { name: "Remove storefront.acme.example.com from the project" }));
    await waitFor(() => expect(within(staging).getByRole("alert").textContent).toBe("This customer is suspended."));

    // A later change that succeeds removes the old error.
    api.on(`PUT /websites/${site}/project`, () => answer);
    const form = within(staging).getByRole("form", { name: "Add a website to Shop (staging)" });
    fireEvent.change(within(form).getByLabelText("Website"), { target: { value: site } });
    fireEvent.click(within(form).getByRole("button", { name: "Add website" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["PUT", `/websites/${site}/project`, { environmentId: environment("owner", "Shop", "staging").id }]));
    await waitFor(() => expect(within(staging).queryByRole("alert")).toBeNull());

    // A later change that fails shows its own error, not the old error.
    fireEvent.click(within(staging).getByRole("button", { name: "Remove storefront.acme.example.com from the project" }));
    await waitFor(() => expect(within(staging).getByRole("alert").textContent).toBe("This customer is suspended."));
    api.on(`PUT /websites/${site}/project`, () => [422, { message: "The website would have too many variables.", errors: { environmentId: ["The website acme.example.com would have 51 environment variables."] } }]);
    fireEvent.change(within(form).getByLabelText("Website"), { target: { value: site } });
    fireEvent.click(within(form).getByRole("button", { name: "Add website" }));
    await waitFor(() => expect(within(form).getByLabelText("Website").getAttribute("aria-invalid")).toBe("true"));
    expect(within(staging).queryByRole("alert")).toBeNull();
    expect(staging.textContent).not.toContain("This customer is suspended.");

    // The list and the form of the variables also show the error of their last action only.
    const production = await environmentCard("Shop", "production");
    api.on("PATCH /project-environments/*/environment", (body) => ((body as { variables: Record<string, unknown> }).variables.LOG_LEVEL === null ? suspended : { project: project("owner", "Shop"), jobs: [] }));
    fireEvent.click(within(production).getByRole("button", { name: "Remove LOG_LEVEL from the environment Shop (production)" }));
    await waitFor(() => expect(within(production).getByRole("alert").textContent).toBe("This customer is suspended."));
    const variables = within(production).getByRole("form", { name: "Set a variable of the environment Shop (production)" });
    fireEvent.change(within(variables).getByLabelText("Name"), { target: { value: "QUEUE" } });
    fireEvent.change(within(variables).getByLabelText("Value"), { target: { value: "redis" } });
    fireEvent.click(within(variables).getByRole("button", { name: "Add variable" }));
    await waitFor(() => expect((within(variables).getByLabelText("Name") as HTMLInputElement).value).toBe(""));
    expect(within(production).queryByRole("alert")).toBeNull();

    // The banner of the page shows the error of the last removal, until a later change succeeds.
    const shopId = project("owner", "Shop").id;
    api.on(`DELETE /projects/${shopId}`, () => suspended);
    fireEvent.click(within(await card("Shop")).getByRole("button", { name: "Actions for the project Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove project" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Remove project Shop?" })).getByRole("button", { name: "Remove project" }));
    const banner = () => within(main()).queryAllByRole("alert").filter((a) => !a.closest("section"));
    await waitFor(() => expect(banner().map((a) => a.textContent)).toEqual(["This customer is suspended."]));
    const preview = environment("owner", "Shop", "preview");
    api.on(`DELETE /project-environments/${preview.id}`, () => ({ project: project("owner", "Shop"), jobs: [] }));
    fireEvent.click(within(await environmentCard("Shop", "preview")).getByRole("button", { name: "Actions for the environment preview of Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove environment" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Remove environment preview?" })).getByRole("button", { name: "Remove environment" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["DELETE", `/project-environments/${preview.id}`, undefined]));
    await waitFor(() => expect(banner()).toEqual([]));

    fireEvent.click(within(await card("Shop")).getByRole("button", { name: "Actions for the project Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove project" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Remove project Shop?" })).getByRole("button", { name: "Remove project" }));
    await waitFor(() => expect(banner().map((a) => a.textContent)).toEqual(["This customer is suspended."]));
    api.on(`PUT /websites/${storefront}/project`, () => answer);
    fireEvent.click(within(staging).getByRole("button", { name: "Remove storefront.acme.example.com from the project" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["PUT", `/websites/${storefront}/project`, { environmentId: null }]));
    await waitFor(() => expect(banner()).toEqual([]));
  });

  it("clears the error of the variables of an environment after a later action of its card, and the other way round", async () => {
    const api = await open("owner");
    const staging = await environmentCard("Shop", "staging");
    const storefront = website("storefront.acme.example.com").id;
    const site = website("acme.example.com").id;
    const suspended = [409, { message: "This customer is suspended." }];
    api.on(`PUT /websites/${storefront}/project`, () => suspended);
    api.on(`PUT /websites/${site}/project`, () => ({ website: fixture<{ data: unknown[] }>("owner", "GET /websites?perPage=100&page=1").body.data[0], job: null }));
    api.on("PATCH /project-environments/*/environment", (body) => ((body as { variables: Record<string, unknown> }).variables.APP_ENV === null ? suspended : { project: project("owner", "Shop"), jobs: [] }));

    // An error of a website, then a change of the variables that succeeds.
    fireEvent.click(within(staging).getByRole("button", { name: "Remove storefront.acme.example.com from the project" }));
    await waitFor(() => expect(within(staging).getByRole("alert").textContent).toBe("This customer is suspended."));
    const variables = within(staging).getByRole("form", { name: "Set a variable of the environment Shop (staging)" });
    fireEvent.change(within(variables).getByLabelText("Name"), { target: { value: "QUEUE" } });
    fireEvent.change(within(variables).getByLabelText("Value"), { target: { value: "redis" } });
    fireEvent.click(within(variables).getByRole("button", { name: "Add variable" }));
    await waitFor(() => expect((within(variables).getByLabelText("Name") as HTMLInputElement).value).toBe(""));
    expect(within(staging).queryByRole("alert")).toBeNull();

    // An error of a variable, then a change of the websites that succeeds.
    fireEvent.click(within(staging).getByRole("button", { name: "Remove APP_ENV from the environment Shop (staging)" }));
    await waitFor(() => expect(within(staging).getByRole("alert").textContent).toBe("This customer is suspended."));
    const form = within(staging).getByRole("form", { name: "Add a website to Shop (staging)" });
    fireEvent.change(within(form).getByLabelText("Website"), { target: { value: site } });
    fireEvent.click(within(form).getByRole("button", { name: "Add website" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["PUT", `/websites/${site}/project`, { environmentId: environment("owner", "Shop", "staging").id }]));
    await waitFor(() => expect(within(staging).queryByRole("alert")).toBeNull());
  });

  it("shows a reseller the projects of its customers, and makes a project for a customer", async () => {
    const api = await open("reseller");
    const books = await card("Bookshop");
    // A reseller has many customers: the page names the customer of each project.
    expect(books.textContent).toContain("Harbour Books");
    // The names of the lists, the forms and the buttons also name the customer.
    expect(within(books).getByRole("list", { name: "Variables of the project Bookshop of Harbour Books" }).textContent).toContain("SHOP_CURRENCY");
    expect(within(main()).queryByRole("heading", { name: "Shop", level: 2 })).toBeNull();

    const customer = getState().customers.find((c) => c.name === "Corner Bakery")!;
    api.on("POST /projects", (body) => [201, { ...project("reseller", "Bookshop"), id: "01new", ...(body as object) }]);
    fireEvent.click(within(main()).getByRole("button", { name: "New project" }));
    const dialog = screen.getByRole("dialog", { name: "New project" });
    expect((within(dialog).getByLabelText(/^Environments/) as HTMLTextAreaElement).value).toBe("production");
    fireEvent.change(within(dialog).getByLabelText("Customer"), { target: { value: customer.id } });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Bakery" } });
    fireEvent.change(within(dialog).getByLabelText(/^Description/), { target: { value: "The bakery and its orders." } });
    fireEvent.change(within(dialog).getByLabelText(/^Environments/), { target: { value: "production, staging\npreview" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create project" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api)).toEqual([["POST", "/projects", { name: "Bakery", description: "The bakery and its orders.", customerId: customer.id, environments: ["production", "staging", "preview"] }]]);
  });

  it("shows the error of an environment name in the new project", async () => {
    const api = await open("owner");
    await card("Shop");
    api.on("POST /projects", () => [422, { message: "The name is not valid.", errors: { "environments.1": ["Use 1 to 40 lower-case letters, digits and hyphens."] } }]);
    fireEvent.click(within(main()).getByRole("button", { name: "New project" }));
    const dialog = screen.getByRole("dialog", { name: "New project" });
    // An owner has one customer: the dialog has no field for it.
    expect(within(dialog).queryByLabelText("Customer")).toBeNull();
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Blog" } });
    fireEvent.change(within(dialog).getByLabelText(/^Environments/), { target: { value: "production\nStaging" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create project" }));
    await waitFor(() => expect(within(dialog).getByLabelText(/^Environments/).getAttribute("aria-invalid")).toBe("true"));
    expect(dialog.textContent).toContain("Use 1 to 40 lower-case letters, digits and hyphens.");
    expect(changes(api).at(-1)?.[2]).toEqual({ name: "Blog", description: "", customerId: getState().customers.find((c) => c.name === "Acme Ltd")!.id, environments: ["production", "Staging"] });
  });

  it("shows an administrator the projects of all customers", async () => {
    await open("administrator");
    const books = await card("Bookshop");
    // An administrator has no account page, so the card of the secret manager accounts is on this page.
    expect(within(main()).getAllByRole("heading", { level: 2 }).map((h) => h.textContent)).toEqual(["Bookshop", "Dashboard", "Shop", "Secret managers"]);
    expect(books.textContent).toContain("Harbour Books");
    expect((await card("Shop")).textContent).toContain("Acme Ltd");
    // The websites to add are of the customer of the project.
    const options = within(await environmentCard("Bookshop", "production")).getAllByRole("option").map((o) => o.textContent);
    expect(options).toContain("events.harbourbooks.example.net");
    expect(options).not.toContain("acme.example.com");
  });

  it("names the customer in the buttons, the lists and the forms, because two customers can have a project with the same name", async () => {
    const api = await signedIn("administrator");
    api.change<{ data: Project[] }>("/projects", (body) => { body.data.find((p) => p.name === "Bookshop")!.name = "Shop"; });
    render(<MemoryRouter initialEntries={["/projects"]}><App /></MemoryRouter>);
    await waitFor(() => expect(within(main()).getAllByRole("heading", { name: "Shop", level: 2 })).toHaveLength(2));
    for (const customer of ["Acme Ltd", "Harbour Books"]) {
      const name = `Shop of ${customer}`;
      expect(within(main()).getByRole("button", { name: `Actions for the project ${name}` })).toBeTruthy();
      expect(within(main()).getByRole("list", { name: `Variables of the project ${name}` })).toBeTruthy();
      expect(within(main()).getByRole("form", { name: `Set a variable of the project ${name}` })).toBeTruthy();
      expect(within(main()).getByRole("button", { name: `Actions for the environment production of ${name}` })).toBeTruthy();
      expect(within(main()).getByRole("list", { name: `Websites of ${name} (production)` })).toBeTruthy();
      expect(within(main()).getByRole("form", { name: `Set a variable of the environment ${name} (production)` })).toBeTruthy();
    }
    expect(within(main()).getByRole("button", { name: "Remove SHOP_CURRENCY from the project Shop of Harbour Books" })).toBeTruthy();
    expect(within(main()).getByRole("form", { name: "Add a website to Shop of Harbour Books (production)" })).toBeTruthy();
  });

  it("says when the panel cannot load the projects, and when there are none", async () => {
    const api = await signedIn("owner");
    api.on("GET /projects", () => [500, { message: "The server has an error." }]);
    render(<MemoryRouter initialEntries={["/projects"]}><App /></MemoryRouter>);
    await waitFor(() => expect(main().textContent).toContain("The panel could not load the projects."));
    cleanup();
    api.on("GET /projects", () => ({ data: [] }));
    render(<MemoryRouter initialEntries={["/projects"]}><App /></MemoryRouter>);
    await waitFor(() => expect(main().textContent).toContain("No projects"));
  });
});

describe("the project of a website", () => {
  it("selects the environment of a project of the same customer, or no project", async () => {
    const api = await open("owner", () => `/websites/${website("shop.acme.example.com").id}/settings`);
    const id = website("shop.acme.example.com").id;
    const section = (await screen.findByRole("heading", { name: "Project", level: 2 })).closest("section")!;
    const select = within(section).getByLabelText(/^Project and environment/) as HTMLSelectElement;
    await waitFor(() => expect(within(select).getAllByRole("option").map((o) => o.textContent)).toEqual(["No project", "Dashboard (production)", "Shop (production)", "Shop (staging)", "Shop (preview)"]));
    expect(select.value).toBe(environment("owner", "Shop", "production").id);
    expect((within(section).getByRole("button", { name: "Save project" }) as HTMLButtonElement).disabled).toBe(true);

    const answer = fixture<{ data: { id: string }[] }>("owner", "GET /websites?perPage=100&page=1").body.data.find((w) => w.id === id);
    api.on(`PUT /websites/${id}/project`, () => [202, { website: answer, job: apiJob({ title: "Apply environment variables", action: "SetRuntime", websiteId: id }) }]);
    fireEvent.change(select, { target: { value: environment("owner", "Shop", "staging").id } });
    fireEvent.click(within(section).getByRole("button", { name: "Save project" }));
    await waitFor(() => expect(changes(api)).toEqual([["PUT", `/websites/${id}/project`, { environmentId: environment("owner", "Shop", "staging").id }]]));

    api.on(`PUT /websites/${id}/project`, () => [422, { message: "The website would have too many variables.", errors: { environmentId: ["The website shop.acme.example.com would have 51 environment variables with the variables of its project. A website can have 50. Remove some variables first."] } }]);
    fireEvent.change(select, { target: { value: "" } });
    fireEvent.click(within(section).getByRole("button", { name: "Save project" }));
    await waitFor(() => expect(section.textContent).toContain("would have 51 environment variables"));
    expect(changes(api).at(-1)).toEqual(["PUT", `/websites/${id}/project`, { environmentId: null }]);
  });

  it("is not in the settings of a member with a list of websites", async () => {
    const api = panelApi("owner");
    api.change<{ limitedWebsites?: boolean }>("/me", (body) => { body.limitedWebsites = true; });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={[`/websites/${website("shop.acme.example.com").id}/settings`]}><App /></MemoryRouter>);
    await screen.findByRole("heading", { name: "Isolation", level: 2 });
    expect(screen.queryByRole("heading", { name: "Project", level: 2 })).toBeNull();
    // The member cannot open the projects page, and the menu has no link to it.
    expect(screen.queryByRole("link", { name: "Projects" })).toBeNull();
  });

  it("is not in the settings of a preview, which follows the project of its website", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={[`/websites/${website(PREVIEW).id}/settings`]}><App /></MemoryRouter>);
    await screen.findByRole("heading", { name: "Isolation", level: 2 });
    expect(screen.queryByRole("heading", { name: "Project", level: 2 })).toBeNull();
  });

  it("lists the variables that a website gets from its project, and the names that the website replaces", async () => {
    const api = await signedIn("owner");
    api.change<{ data: { name: string; environment: string[] }[] }>("/websites?perPage=100&page=1", (body) => { body.data.find((w) => w.name === "shop.acme.example.com")!.environment = ["LOG_LEVEL"]; });
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("shop.acme.example.com").id}/runtime`]}><App /></MemoryRouter>);
    const section = (await screen.findByRole("heading", { name: "Environment variables", level: 2 })).closest("section")!;
    expect(within(section).getByRole("heading", { name: "From the project Shop (production)" })).toBeTruthy();
    const items = within(within(section).getByRole("list", { name: "Variables from the project" })).getAllByRole("listitem");
    expect(items.map((li) => li.querySelector("code")?.textContent)).toEqual(["APP_ENV", "LOG_LEVEL", "MAIL_FROM_ADDRESS", "SENTRY_DSN", "STRIPE_SECRET"]);
    expect(items[1].textContent).toContain("Replaced by the value of the website");
    expect(items[0].textContent).not.toContain("Replaced");
    expect(within(section).getByRole("link", { name: "Projects" }).getAttribute("href")).toBe("/projects");
    cleanup();

    // A website in no project has no list.
    render(<MemoryRouter initialEntries={[`/websites/${website("acme.example.com").id}/runtime`]}><App /></MemoryRouter>);
    const other = (await screen.findByRole("heading", { name: "Environment variables", level: 2 })).closest("section")!;
    expect(other.textContent).not.toContain("From the project");
  });
});

describe("the project filter of the websites", () => {
  it("shows only the websites of a project", async () => {
    await open("owner", "/websites");
    const filter = screen.getByLabelText("Project") as HTMLSelectElement;
    expect(within(filter).getAllByRole("option").map((o) => o.textContent)).toEqual(["All projects", "Dashboard", "Shop"]);
    fireEvent.change(filter, { target: { value: project("owner", "Shop").id } });
    expect(screen.getByText("Showing 5 of 5 websites")).toBeTruthy();
    fireEvent.change(filter, { target: { value: "all" } });
    expect(screen.getByText("Showing 7 of 9 websites")).toBeTruthy();
  });

  it("names the customer of each project when the list has the websites of more than one customer", async () => {
    const api = await signedIn("administrator");
    // Two customers can have a project with the same name.
    api.change<{ data: { project?: { name: string } | null }[] }>("/websites?perPage=100&page=1", (body) => { for (const w of body.data) if (w.project?.name === "Bookshop") w.project.name = "Shop"; });
    await refresh();
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    const filter = screen.getByLabelText("Project") as HTMLSelectElement;
    expect(within(filter).getAllByRole("option").map((o) => o.textContent)).toEqual(["All projects", "Dashboard of Acme Ltd", "Shop of Acme Ltd", "Shop of Harbour Books"]);
    fireEvent.change(filter, { target: { value: project("administrator", "Bookshop").id } });
    expect(screen.getByText("Showing 1 of 1 websites")).toBeTruthy();
  });

  it("shows all websites again when no website of the project of the filter is in the list", async () => {
    const api = await open("owner", "/websites");
    type Item = { name: string; project?: unknown };
    const path = "/websites?perPage=100&page=1";
    const filter = screen.getByLabelText("Project") as HTMLSelectElement;
    fireEvent.change(filter, { target: { value: project("owner", "Dashboard").id } });
    expect(screen.getByText("Showing 1 of 1 websites")).toBeTruthy();

    // The only website of the project goes, for example after its removal.
    let removed: Item | undefined;
    api.change<{ data: Item[] }>(path, (body) => {
      removed = body.data.find((w) => w.name === "dashboard.acme.example.com");
      body.data = body.data.filter((w) => w !== removed);
    });
    await act(() => refresh());
    expect(screen.getByText("Showing 7 of 8 websites")).toBeTruthy();
    expect(filter.value).toBe("all");
    expect(within(filter).getAllByRole("option").map((o) => o.textContent)).toEqual(["All projects", "Shop"]);
    // The filter does not come back when the project gets a website again.
    api.change<{ data: Item[] }>(path, (body) => { body.data.push(removed!); });
    await act(() => refresh());
    expect(screen.getByText("Showing 7 of 9 websites")).toBeTruthy();
    expect(filter.value).toBe("all");

    // With no project in the list, the page has no project filter, and it shows all websites.
    fireEvent.change(filter, { target: { value: project("owner", "Shop").id } });
    expect(screen.getByText("Showing 5 of 5 websites")).toBeTruthy();
    api.change<{ data: Item[] }>(path, (body) => { for (const w of body.data) w.project = null; });
    await act(() => refresh());
    expect(screen.queryByLabelText("Project")).toBeNull();
    expect(screen.getByText("Showing 7 of 9 websites")).toBeTruthy();
  });
});
