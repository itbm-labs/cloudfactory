// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { Project } from "../api/projects";
import { stackText, type StackPlan, type StackPlanMember, type StackState } from "../api/stacks";
import { getState, signIn } from "../api/store";
import type { Role } from "../api/types";
import { longDate } from "../lib/format";
import { apiJob, EMAIL, fixture, panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={["/projects"]}><App /></MemoryRouter>);
  return api;
}

const main = () => screen.getByRole("main");
const projects = (role: Role) => fixture<{ data: Project[] }>(role, "GET /projects").body.data;
const project = (role: Role, name: string) => projects(role).find((p) => p.name === name)!;
const stored = (role: Role, name: string) => fixture<StackState>(role, `GET /projects/${project(role, name).id}/stack`).body;
const card = async (name: string) => (await within(main()).findByRole("heading", { name, level: 2 })).closest("section")!;
const changes = (api: PanelApi) => api.changes.filter((c) => !c.path.startsWith("/auth")).map((c) => [c.method, c.path, c.body]);
const customerId = (name: string) => getState().customers.find((c) => c.name === name)!.id;

/** A secret value of the file. The pages never show it outside the text box. */
const SECRET = "s3cret-Value-1";

/** A new stack: a public website, a worker and a database server in the network blog. */
const FILE = {
  network: "blog",
  websites: {
    blog: {
      kind: "public",
      domain: "blog.acme.example.com",
      runtime: { family: "frankenphp", version: "8.4" },
      environment: { APP_KEY: "base64:YmxvZy1rZXk=", DB_HOST: "${blog-db.host}", DB_PASSWORD: SECRET },
    },
    worker: { kind: "worker", image: "blog-worker", command: "php artisan queue:work", environment: { DB_PASSWORD: SECRET } },
  },
  databaseServers: { "blog-db": { engine: "mariadb" } },
};
const TEXT = JSON.stringify(FILE, null, 2);

const row = (type: StackPlanMember["type"], name: string, action: StackPlanMember["action"], reason: string, over: Partial<StackPlanMember> = {}): StackPlanMember => ({
  type, name, action, reason, changes: [], environment: null, restart: false, resource: null, ...over,
});

/** The plan of the new stack, as POST /stacks/preview gives it. */
const plan = (over: Partial<StackPlan> = {}): StackPlan => ({
  valid: true,
  project: { id: null, name: "Blog", action: "add" },
  environment: { id: null, name: "production", action: "add" },
  prune: false,
  members: [
    row("network", "blog", "add", "The customer has no network blog. The apply makes it."),
    row("databaseServer", "blog-db", "add", "The stack has no member blog-db. The apply makes a MariaDB database server."),
    row("website", "blog", "add", "The stack has no member blog. The apply makes a website.", { environment: { set: ["APP_KEY", "DB_HOST", "DB_PASSWORD"], keep: [], remove: [] } }),
    row("website", "worker", "add", "The stack has no member worker. The apply makes a worker.", { environment: { set: ["DB_PASSWORD"], keep: [], remove: [] } }),
  ],
  counts: { add: 4, change: 0, unchanged: 0, retry: 0, remove: 0, keep: 0 },
  errors: {},
  ...over,
});

/** Opens the form of a new stack and fills it. */
function fill(name: string, text: string) {
  fireEvent.click(within(main()).getByRole("button", { name: "New stack" }));
  const dialog = screen.getByRole("dialog", { name: "New stack" });
  fireEvent.change(within(dialog).getByLabelText("Project"), { target: { value: name } });
  fireEvent.change(within(dialog).getByLabelText("Stack file"), { target: { value: text } });
  return dialog;
}

const button = (dialog: HTMLElement, name: string) => within(dialog).getByRole("button", { name }) as HTMLButtonElement;

describe("stacks on the projects page", () => {
  it("shows an owner the project that a stack made, and the member name of each website and database server", async () => {
    await open("owner");
    const shop = await card("Shop");
    expect(shop.textContent).toContain(`Made from a stack. Applied on ${longDate(project("owner", "Shop").stack!.appliedAt)}.`);
    const websites = within(shop).getByRole("list", { name: "Websites of Shop (production)" });
    const badges = (list: HTMLElement) => within(list).getAllByRole("listitem").map((li) => [li.querySelector("a, strong")?.textContent, li.querySelector(".badge")?.textContent ?? null]);
    expect(badges(websites)).toEqual([
      ["api.acme.example.com", null],
      ["orders-1c16.internal", "Stack: orders"],
      ["queue-00b1.internal", "Stack: queue"],
      ["shop.acme.example.com", "Stack: web"],
    ]);
    expect(badges(within(shop).getByRole("list", { name: "Database servers of Shop (production)" }))).toEqual([["mariadb-1", "Stack: mariadb-1"], ["valkey-1", "Stack: valkey-1"]]);
    expect(within(shop).getAllByText(/^Stack: /)[0].getAttribute("title")).toBe("Made by the stack of this project");
    // A project that no stack made has no line and no stack actions.
    const dashboard = await card("Dashboard");
    expect(dashboard.textContent).not.toContain("Made from a stack");
    fireEvent.click(within(dashboard).getByRole("button", { name: "Actions for the project Dashboard" }));
    expect(screen.queryByRole("menuitem", { name: "Show stack file" })).toBeNull();
    expect(screen.queryByRole("menuitem", { name: "Apply stack" })).toBeNull();
  });

  it("previews a new stack: the rows, their actions and the names of the variables, never the values", async () => {
    const api = await open("owner");
    await card("Shop");
    api.on("POST /stacks/preview", () => plan());
    const dialog = fill("Blog", TEXT);
    // An owner has one customer: the form has no field for it.
    expect(within(dialog).queryByLabelText("Customer")).toBeNull();
    expect((within(dialog).getByLabelText("Environment") as HTMLInputElement).value).toBe("production");
    expect(button(dialog, "Apply").disabled).toBe(true);
    fireEvent.click(button(dialog, "Preview"));

    const table = await within(dialog).findByRole("table", { name: "Changes of the stack" });
    expect(changes(api)).toEqual([["POST", "/stacks/preview", { customerId: customerId("Acme Ltd"), project: "Blog", environment: "production", stack: FILE, prune: false }]]);
    expect(dialog.textContent).toContain("The panel makes the project Blog. The panel adds the environment production to the project.");
    const rows = within(table).getAllByRole("row").slice(1).map((tr) => [...tr.querySelectorAll("td")].slice(0, 3).map((td) => td.textContent));
    expect(rows).toEqual([
      ["blog", "Network", "Add"],
      ["blog-db", "Database server · MariaDB", "Add"],
      ["blog", "Website", "Add"],
      ["worker", "Background worker", "Add"],
    ]);
    expect(table.textContent).toContain("The stack has no member blog. The apply makes a website.");
    expect(table.textContent).toContain("Variables: Set: APP_KEY, DB_HOST, DB_PASSWORD.");
    expect(table.textContent).not.toContain(SECRET);
    expect(table.textContent).not.toContain("blog-db.host");
    expect(button(dialog, "Apply").disabled).toBe(false);
  });

  it("shows the errors of the file at their paths and under their rows, and keeps Apply off", async () => {
    const api = await open("owner");
    await card("Shop");
    const errors = {
      "websites.blog.environment.DB_HOST": ["The value refers to the member nope. The stack has no website or database server with this name."],
      websites: ["The plan Starter allows 5 websites."],
    };
    api.on("POST /stacks/preview", () => plan({ valid: false, errors }));
    const dialog = fill("Blog", TEXT);
    fireEvent.click(button(dialog, "Preview"));

    const list = await within(dialog).findByRole("list", { name: "Errors of the stack file" });
    expect(list.closest("[role=alert]")?.textContent).toContain("2 errors in the stack. The panel makes nothing until you correct them.");
    expect(within(list).getAllByRole("listitem").map((li) => [li.querySelector("code")?.textContent, li.querySelector(".error")?.textContent])).toEqual([
      ["websites.blog.environment.DB_HOST", errors["websites.blog.environment.DB_HOST"][0]],
      ["websites", errors.websites[0]],
    ]);
    // The error of a member also shows under its row.
    const blog = within(within(dialog).getByRole("table", { name: "Changes of the stack" })).getAllByRole("row").find((tr) => tr.textContent?.startsWith("blogWebsite"))!;
    expect(within(blog).getByRole("list", { name: "Errors of blog" }).textContent).toContain("websites.blog.environment.DB_HOST");
    expect(button(dialog, "Apply").disabled).toBe(true);
  });

  it("shows an error of a body field next to its field", async () => {
    const api = await open("owner");
    await card("Shop");
    api.on("POST /stacks/preview", () => [422, { message: "The environment is not valid.", errors: { environment: ["The environment preview is for the previews of pull requests. Select a different environment."] } }]);
    const dialog = fill("Blog", TEXT);
    fireEvent.change(within(dialog).getByLabelText("Environment"), { target: { value: "preview" } });
    fireEvent.click(button(dialog, "Preview"));
    await waitFor(() => expect(within(dialog).getByLabelText("Environment").getAttribute("aria-invalid")).toBe("true"));
    expect(dialog.textContent).toContain("The environment preview is for the previews of pull requests.");
    expect(within(dialog).queryByRole("list", { name: "Errors of the stack file" })).toBeNull();
    expect(within(dialog).queryByRole("alert")).toBeNull();
    expect(button(dialog, "Apply").disabled).toBe(true);
  });

  it("sends nothing when the text is not a JSON object", async () => {
    const api = await open("owner");
    await card("Shop");
    const dialog = fill("Blog", "{ \"websites\": ");
    fireEvent.click(button(dialog, "Preview"));
    await waitFor(() => expect(within(dialog).getByLabelText("Stack file").getAttribute("aria-invalid")).toBe("true"));
    expect(dialog.textContent).toContain("The file is not valid JSON:");
    fireEvent.change(within(dialog).getByLabelText("Stack file"), { target: { value: "[]" } });
    fireEvent.click(button(dialog, "Preview"));
    await waitFor(() => expect(dialog.textContent).toContain("The stack file must be a JSON object."));
    expect(changes(api)).toEqual([]);
  });

  it("turns Apply off after an edit, until the next preview", async () => {
    const api = await open("owner");
    await card("Shop");
    api.on("POST /stacks/preview", () => plan());
    const dialog = fill("Blog", TEXT);
    fireEvent.click(button(dialog, "Preview"));
    await within(dialog).findByRole("table", { name: "Changes of the stack" });
    expect(button(dialog, "Apply").disabled).toBe(false);

    fireEvent.change(within(dialog).getByLabelText("Stack file"), { target: { value: TEXT.replace("blog-worker", "blog-worker-2") } });
    expect(button(dialog, "Apply").disabled).toBe(true);
    expect(within(dialog).getByRole("status").textContent).toBe("Preview the file again.");
    fireEvent.click(button(dialog, "Preview"));
    await waitFor(() => expect(button(dialog, "Apply").disabled).toBe(false));
    // The checkbox prune is part of the preview too.
    fireEvent.click(within(dialog).getByLabelText("Remove the members that the file does not have"));
    expect(button(dialog, "Apply").disabled).toBe(true);
    expect(changes(api)).toHaveLength(2);
  });

  it("applies the stack, closes the form, loads the projects again and follows the jobs", async () => {
    const api = panelApi("owner");
    let loads = 0;
    api.on("GET /projects", () => { loads++; return fixture("owner", "GET /projects").body; });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/projects"]}><App /></MemoryRouter>);
    await card("Shop");
    expect(loads).toBe(1);
    const job = apiJob({ id: "job-stack", title: "Create website blog.acme.example.com", action: "CreateWebsite", state: "running" });
    api.on("POST /stacks/preview", () => plan());
    api.on("POST /stacks", () => [202, { project: project("owner", "Shop"), plan: plan(), jobs: [job] }]);
    api.on(`GET /jobs/${job.id}`, () => ({ data: job }));
    api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => { body.data.unshift(job); });

    const dialog = fill("Blog", TEXT);
    fireEvent.click(button(dialog, "Preview"));
    await waitFor(() => expect(button(dialog, "Apply").disabled).toBe(false));
    fireEvent.click(button(dialog, "Apply"));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api).at(-1)).toEqual(["POST", "/stacks", { customerId: customerId("Acme Ltd"), project: "Blog", environment: "production", stack: FILE, prune: false }]);
    await waitFor(() => expect(loads).toBe(2));
    expect(getState().jobs.some((j) => j.id === job.id)).toBe(true);
  });

  it("shows the errors of a refused apply, and keeps the form open", async () => {
    const api = await open("owner");
    await card("Shop");
    api.on("POST /stacks/preview", () => plan());
    api.on("POST /stacks", () => [422, { message: "The stack file has 1 error.", errors: { "websites.blog.domain": ["This domain is in use."] } }]);
    const dialog = fill("Blog", TEXT);
    fireEvent.click(button(dialog, "Preview"));
    await waitFor(() => expect(button(dialog, "Apply").disabled).toBe(false));
    fireEvent.click(button(dialog, "Apply"));
    const list = await within(dialog).findByRole("list", { name: "Errors of the stack file" });
    expect(list.textContent).toBe("websites.blog.domainThis domain is in use.");
    expect(within(dialog).getByRole("list", { name: "Errors of blog" }).textContent).toContain("This domain is in use.");
    expect(button(dialog, "Apply").disabled).toBe(true);
    expect(within(dialog).getByRole("status").textContent).toBe("Preview the file again.");
  });

  it("shows the stored file with null values, and applies it again with prune only after a confirmation", async () => {
    const api = await open("owner");
    const shop = await card("Shop");
    const state = stored("owner", "Shop");
    fireEvent.click(within(shop).getByRole("button", { name: "Actions for the project Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Show stack file" }));
    const file = await screen.findByRole("dialog", { name: "Stack of Shop" });
    await within(file).findByRole("table", { name: "Members of the stack" });
    expect(file.textContent).toContain(`Applied on ${longDate(state.appliedAt!)} to the environment production.`);
    const members = within(within(file).getByRole("table", { name: "Members of the stack" })).getAllByRole("row").slice(1);
    expect(members.map((tr) => [...tr.querySelectorAll("td")].slice(0, 4).map((td) => td.textContent))).toEqual([
      ["web", "Website", "shop.acme.example.com", "Running"],
      ["orders", "Private website", "orders-1c16.internal", "Running"],
      ["queue", "Background worker", "queue-00b1.internal", "Running"],
      ["mariadb-1", "Database server · MariaDB", "mariadb-1", "Running"],
      ["valkey-1", "Database server · Valkey", "valkey-1", "Running"],
      ["shop", "Network", "shop", "–"],
    ]);
    expect(within(members[0]).getByRole("link", { name: "shop.acme.example.com" }).getAttribute("href")).toBe(`/websites/${website("shop.acme.example.com").id}`);
    const pre = within(file).getByLabelText("Stack file");
    expect(pre.textContent).toBe(stackText(state.file!));
    expect(pre.textContent).toContain("\"DB_HOST\": null");
    // A recorded answer has an empty list for an empty object. The text has the object again.
    expect(JSON.parse(pre.textContent!).websites.web.environment).toEqual({});
    expect(file.textContent).toContain("The panel does not keep the values of the environment variables. Each value is null. A value of null keeps the current value when you apply the file again.");

    fireEvent.click(within(file).getByRole("button", { name: "Apply stack" }));
    const form = screen.getByRole("dialog", { name: "Apply stack to Shop" });
    const name = within(form).getByLabelText("Project") as HTMLInputElement;
    expect([name.value, name.readOnly]).toEqual(["Shop", true]);
    expect((within(form).getByLabelText("Environment") as HTMLInputElement).value).toBe("production");
    expect((within(form).getByLabelText("Stack file") as HTMLTextAreaElement).value).toBe(stackText(state.file!));
    expect(form.textContent).toContain("A value of null keeps the current value of the variable.");

    const removal = plan({
      project: { id: project("owner", "Shop").id, name: "Shop", action: "unchanged" },
      environment: { id: project("owner", "Shop").environments[0].id, name: "production", action: "unchanged" },
      prune: true,
      members: [
        row("website", "web", "unchanged", "The file does not change this website.", { resource: { id: website("shop.acme.example.com").id, name: "shop.acme.example.com", status: "running" } }),
        row("website", "orders", "remove", "The file has no member orders. prune is true, so the apply removes it.", { resource: { id: website("orders-1c16.internal").id, name: "orders-1c16.internal", status: "running" } }),
      ],
    });
    api.on("POST /stacks/preview", () => removal);
    fireEvent.click(within(form).getByLabelText("Remove the members that the file does not have"));
    fireEvent.click(button(form, "Preview"));
    const table = await within(form).findByRole("table", { name: "Changes of the stack" });
    expect(changes(api)).toEqual([["POST", "/stacks/preview", { customerId: customerId("Acme Ltd"), project: "Shop", environment: "production", stack: JSON.parse(stackText(state.file!)), prune: true }]]);
    expect(form.textContent).toContain("The stack goes to the project Shop. The members go to the environment production.");
    // The kind of a member that the file does not have comes from the state of the panel.
    expect(within(table).getAllByRole("row")[2].textContent).toContain("ordersorders-1c16.internalPrivate websiteRemove");
    expect(button(form, "Apply").disabled).toBe(true);
    fireEvent.click(within(form).getByLabelText("I understand that the panel removes 1 member."));
    expect(button(form, "Apply").disabled).toBe(false);
  });

  it("loads the stored file when the user applies the stack from the menu", async () => {
    await open("owner");
    const shop = await card("Shop");
    fireEvent.click(within(shop).getByRole("button", { name: "Actions for the project Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Apply stack" }));
    const form = screen.getByRole("dialog", { name: "Apply stack to Shop" });
    await waitFor(() => expect((within(form).getByLabelText("Stack file") as HTMLTextAreaElement).value).toBe(stackText(stored("owner", "Shop").file!)));
    expect((within(form).getByLabelText("Environment") as HTMLInputElement).value).toBe("production");
  });

  it("says which members of the stack the panel could not make", async () => {
    const api = panelApi("owner");
    const id = project("owner", "Shop").id;
    api.change<{ data: Project[] }>("/projects", (body) => { body.data.find((p) => p.id === id)!.environments[0].websites.find((w) => w.stackMember === "orders")!.status = "failed"; });
    api.change<{ data: { name: string; status: string }[] }>("/websites?perPage=100&page=1", (body) => { body.data.find((w) => w.name === "orders-1c16.internal")!.status = "failed"; });
    api.change<StackState>(`/projects/${id}/stack`, (body) => { body.members.find((m) => m.name === "orders")!.status = "failed"; });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/projects"]}><App /></MemoryRouter>);
    const shop = await card("Shop");
    expect(within(shop).getByRole("status").textContent).toBe("The panel could not make 1 member of the stack. Apply the stack again to make it again.");
    fireEvent.click(within(shop).getByRole("button", { name: "Actions for the project Shop" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Show stack file" }));
    const file = await screen.findByRole("dialog", { name: "Stack of Shop" });
    await waitFor(() => expect(within(file).getByRole("status").textContent).toBe("The panel could not make orders. Select Apply stack to make it again."));
  });

  it("lets an administrator select the customer of a new stack", async () => {
    const api = await open("administrator");
    expect((await card("Shop")).textContent).toContain("Made from a stack.");
    api.on("POST /stacks/preview", () => plan({ project: { id: null, name: "Events", action: "add" } }));
    const dialog = fill("Events", TEXT);
    fireEvent.change(within(dialog).getByLabelText("Customer"), { target: { value: customerId("Harbour Books") } });
    fireEvent.click(button(dialog, "Preview"));
    await within(dialog).findByRole("table", { name: "Changes of the stack" });
    expect(changes(api)).toEqual([["POST", "/stacks/preview", { customerId: customerId("Harbour Books"), project: "Events", environment: "production", stack: FILE, prune: false }]]);
    // A change of the customer needs a new preview.
    fireEvent.change(within(dialog).getByLabelText("Customer"), { target: { value: customerId("Acme Ltd") } });
    expect(button(dialog, "Apply").disabled).toBe(true);
  });

  it("shows a user without websites:write the stored file, with no New stack and no Apply stack", async () => {
    const api = panelApi("owner");
    api.change<{ scopes: string[] }>("/me", (body) => { body.scopes = body.scopes.filter((s) => s !== "websites:write"); });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/projects"]}><App /></MemoryRouter>);
    const shop = await card("Shop");
    expect(within(main()).queryByRole("button", { name: "New stack" })).toBeNull();
    fireEvent.click(within(shop).getByRole("button", { name: "Show stack file" }));
    const file = await screen.findByRole("dialog", { name: "Stack of Shop" });
    await within(file).findByRole("table", { name: "Members of the stack" });
    expect(within(file).queryByRole("button", { name: "Apply stack" })).toBeNull();
  });

  it("is not for a member with a list of websites", async () => {
    const api = panelApi("owner");
    api.change<{ limitedWebsites?: boolean }>("/me", (body) => { body.limitedWebsites = true; });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/projects"]}><App /></MemoryRouter>);
    await screen.findByRole("heading", { level: 1 });
    expect(screen.queryByRole("heading", { name: "Projects", level: 1 })).toBeNull();
    expect(screen.queryByRole("button", { name: "New stack" })).toBeNull();
  });
});
