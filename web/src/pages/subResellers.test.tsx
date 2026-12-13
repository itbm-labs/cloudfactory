// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState, setContext, signIn } from "../api/store";
import type { Role } from "../api/types";
import { GB } from "../lib/format";
import { EMAIL, panelApi, reset, signedIn, usageHistory, website, type PanelApi } from "../test/panelApi";

type Rows<T> = { data: T[] };

// The sample data has two levels of resellers: Fjord Web Studio is a reseller below Northwind
// Agency, and Birch Florist is a website owner below Fjord Web Studio (docs/resellers.md).

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, path: string): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={[path]}><App /></MemoryRouter>);
  return api;
}

const main = () => screen.getByRole("main");
const row = (name: string) => within(main()).getByText(name).closest("tr")!;
const customer = (name: string) => getState().customers.find((c) => c.name === name)!;
const plan = (name: string) => getState().plans.find((p) => p.name === name)!;
const options = (select: HTMLElement) => within(select).getAllByRole("option").map((o) => o.textContent ?? "");
/** The labels of the actions in the row menu with the label `label`. */
function menu(label: string): string[] {
  fireEvent.click(screen.getByRole("button", { name: label }));
  const items = screen.getAllByRole("menuitem").map((i) => i.textContent ?? "");
  fireEvent.keyDown(document.activeElement ?? document.body, { key: "Escape" });
  return items;
}

describe("sub-resellers", () => {
  it("shows a reseller the whole tree below it, and the actions only for its direct customers", async () => {
    await open("reseller", "/customers");
    expect(main().textContent).toContain("The resellers and the website owners below you.");
    expect(within(row("Fjord Web Studio")).getByText("Reseller")).toBeTruthy();
    expect(within(row("Harbour Books")).getByText("Website owner")).toBeTruthy();
    // A customer that is not directly below the reseller names its own reseller.
    expect(row("Birch Florist").textContent).toContain("customer of Fjord Web Studio");
    expect(row("Harbour Books").textContent).not.toContain("customer of");
    // The plan of a reseller counts the websites of all customers below it: Birch Florist has one.
    expect(row("Fjord Web Studio").textContent).toContain("1 of 5");

    // Only the direct reseller changes the plan, the allowed plans and the suspension.
    expect(menu("Actions for Fjord Web Studio")).toEqual(expect.arrayContaining(["Change plan…", "Allowed plans…", "Suspend…", "Export account…"]));
    const birch = menu("Actions for Birch Florist");
    expect(birch).toContain("Export account…");
    expect(birch).not.toContain("Change plan…");
    expect(birch).not.toContain("Suspend…");
    expect(birch).not.toContain("Allowed plans…");
    // An owner has no allowed plans.
    expect(menu("Actions for Harbour Books")).not.toContain("Allowed plans…");
  });

  it("offers the plans that a reseller can give, and counts the tree, in the plan change of a sub-reseller", async () => {
    await open("reseller", "/customers");
    fireEvent.click(screen.getByRole("button", { name: "Actions for Fjord Web Studio" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change plan…" }));
    const dialog = screen.getByRole("dialog");
    const select = within(dialog).getByLabelText("Plan");
    expect(options(select)).toEqual(["Agency", "Business", "Northwind Small", "Starter"]);
    // Starter allows 3 websites. Fjord Web Studio has none, but Birch Florist below it has one.
    fireEvent.change(select, { target: { value: plan("Starter").id } });
    expect(dialog.textContent).toContain("The website that Fjord Web Studio has now keeps its plan and limits.");
  });

  it("lets a reseller add a reseller below it, with a plan that it can give", async () => {
    const api = await open("reseller", "/customers");
    api.on("POST /customers", (body) => [201, { id: "01m7cqzs80h56kh1000000new1", ...(body as object), user: { email: "studio@lake.example.net", temporaryPassword: "Temp-1234-abcd" } }]);
    fireEvent.click(screen.getByRole("button", { name: "Add customer" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("A reseller can add its own customers. It can give only the plans that you allow.");
    // The reseller sees the Fjord Mini plan that Fjord Web Studio made, but cannot give it.
    expect(options(within(dialog).getByLabelText("Plan"))).toEqual(["Agency", "Business", "Northwind Small", "Starter"]);
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Lake Studio" } });
    fireEvent.change(within(dialog).getByLabelText("Email"), { target: { value: "studio@lake.example.net" } });
    fireEvent.change(within(dialog).getByLabelText("Role"), { target: { value: "reseller" } });
    fireEvent.change(within(dialog).getByLabelText("Plan"), { target: { value: plan("Northwind Small").id } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add customer" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "POST" && c.path === "/customers")).toBe(true));
    expect(api.changes.find((c) => c.path === "/customers")!.body).toEqual({
      name: "Lake Studio", email: "studio@lake.example.net", planId: plan("Northwind Small").id, role: "reseller", createUser: true,
    });
  });

  it("lets the direct reseller set the allowed plans of a sub-reseller", async () => {
    const api = await open("reseller", "/customers");
    const fjord = customer("Fjord Web Studio");
    api.on("PATCH /customers/*", (body) => ({ ...fjord, ...(body as object) }));
    fireEvent.click(screen.getByRole("button", { name: "Actions for Fjord Web Studio" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Allowed plans…" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("Allowed plans of Fjord Web Studio");
    expect(dialog.textContent).toContain("Fjord Web Studio can always give its own plan, Northwind Small, and the plans that it makes.");
    // Not its own plan, and not a plan that it made.
    const boxes = within(dialog).getAllByRole("checkbox") as HTMLInputElement[];
    expect(boxes.map((b) => b.closest("label")!.textContent)).toEqual(["Agency", "Business", "Starter"]);
    expect(boxes.map((b) => b.checked)).toEqual([false, false, true]);
    fireEvent.click(within(dialog).getByLabelText("Business"));
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.find((c) => c.method === "PATCH")).toEqual({ method: "PATCH", path: `/customers/${fjord.id}`, body: { allowedPlanIds: [plan("Business").id, plan("Starter").id] } });
  });

  it("offers an administrator only the plans that the reseller above a sub-reseller can give", async () => {
    // Northwind Agency cannot give Business. The API ignores an allowed plan that the reseller above cannot give.
    const api = panelApi("administrator");
    let business = "";
    api.change<{ data: { id: string; name: string }[] }>("/plans", (plans) => { business = plans.data.find((p) => p.name === "Business")!.id; });
    api.change<{ data: { name: string; allowedPlanIds?: string[] }[] }>("/customers", (list) => {
      const northwind = list.data.find((c) => c.name === "Northwind Agency")!;
      northwind.allowedPlanIds = northwind.allowedPlanIds!.filter((id) => id !== business);
    });
    await signIn(EMAIL.administrator, "password");
    render(<MemoryRouter initialEntries={["/customers"]}><App /></MemoryRouter>);
    const boxes = (name: string) => {
      fireEvent.click(screen.getByRole("button", { name: `Actions for ${name}` }));
      fireEvent.click(screen.getByRole("menuitem", { name: "Allowed plans…" }));
      const labels = within(screen.getByRole("dialog")).getAllByRole("checkbox").map((b) => b.closest("label")!.textContent);
      fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Cancel" }));
      return labels;
    };
    expect(boxes("Fjord Web Studio")).toEqual(["Agency", "Starter"]);
    // A reseller of the panel can get each plan of the panel.
    expect(boxes("Northwind Agency")).toEqual(["Business", "Starter"]);
  });

  it("shows the refusal of the allowed plans in the dialog", async () => {
    const api = await open("reseller", "/customers");
    api.on("PATCH /customers/*", () => [422, { message: "Select a plan that you can give to your customers.", errors: { "allowedPlanIds.0": ["Select a plan that you can give to your customers."] } }]);
    fireEvent.click(screen.getByRole("button", { name: "Actions for Fjord Web Studio" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Allowed plans…" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    expect((await within(dialog).findByRole("alert")).textContent).toBe("Select a plan that you can give to your customers.");
  });

  it("does not offer the changes to a member without the customers:write scope", async () => {
    const api = panelApi("reseller");
    api.change<{ scopes: string[]; teamRole: string }>("/me", (me) => { me.teamRole = "viewer"; me.scopes = me.scopes.filter((s) => !s.endsWith(":write")); });
    await signIn(EMAIL.reseller, "password");
    render(<MemoryRouter initialEntries={["/customers"]}><App /></MemoryRouter>);
    expect(within(main()).queryByRole("button", { name: "Add customer" })).toBeNull();
    const fjord = menu("Actions for Fjord Web Studio");
    expect(fjord).toContain("Export account…");
    for (const action of ["Change plan…", "Allowed plans…", "Suspend…"]) expect(fjord).not.toContain(action);
  });

  it("lets a reseller sign in as a user at each depth, but change only the users of its direct customers", async () => {
    await open("reseller", "/customers/users");
    expect(menu("Actions for freya@fjordweb.example.net")).toEqual(["Sign in as this user…", "Reset password…", "Delete user…"]);
    expect(menu("Actions for bo@birchflorist.example.org")).toEqual(["Sign in as this user…"]);
  });

  it("shows a reseller the totals of its whole tree on the account page", async () => {
    await open("reseller", "/account");
    const text = main().textContent;
    expect(text).toContain("Websites6 of 50");
    expect(text).toContain("Database servers3 of 20");
    expect(within(main()).getByText("Mailboxes")).toBeTruthy();
    expect(within(main()).getByText("Mail storage")).toBeTruthy();
    expect(text).toContain("Your own websites have 1 database");
    expect(text).toContain("You have 4 customers. The numbers above count your resources and the resources of all customers below you.");
    expect(text).not.toContain("Their websites are not in these numbers.");
  });

  it("lets only an administrator or the direct reseller select the plan of a website", async () => {
    const birch = "birchflorist.example.org";
    await signedIn("reseller");
    render(<MemoryRouter initialEntries={[`/websites/${website(birch).id}/settings`]}><App /></MemoryRouter>);
    expect(main().textContent).toContain("Only an administrator or Fjord Web Studio can change the plan.");
    expect(main().textContent).toContain("Only an administrator or Fjord Web Studio can change them.");
    expect(within(main()).queryByLabelText("Plan")).toBeNull();
    cleanup();
    render(<MemoryRouter initialEntries={[`/websites/${website(birch).id}`]}><App /></MemoryRouter>);
    expect(within(main()).queryByRole("link", { name: "Change plan" })).toBeNull();
    expect(main().textContent).toContain("Only an administrator or Fjord Web Studio can change the plan.");
    cleanup();
    // A website of a direct customer: the reseller selects a plan that it can give.
    render(<MemoryRouter initialEntries={[`/websites/${website("cornerbakery.example.org").id}/settings`]}><App /></MemoryRouter>);
    expect(options(within(main()).getByLabelText("Plan"))).toEqual(["Agency", "Business", "Northwind Small", "Starter"]);
    expect(main().textContent).toContain("To change them, select a different plan.");
    cleanup();
    reset();

    await signedIn("administrator");
    render(<MemoryRouter initialEntries={[`/websites/${website(birch).id}/settings`]}><App /></MemoryRouter>);
    expect(options(within(main()).getByLabelText("Plan"))).toContain("Fjord Mini");
  });

  it("names the provider of the selected customer below the plan of a new website", async () => {
    await open("reseller", "/websites/new");
    const select = within(main()).getByLabelText("Customer");
    expect(main().textContent).toContain("Only your provider can change the plan of your account.");
    fireEvent.change(select, { target: { value: customer("Corner Bakery").id } });
    expect(main().textContent).toContain("To change it, change the plan of the customer on the Customers page.");
    fireEvent.change(select, { target: { value: customer("Birch Florist").id } });
    expect(main().textContent).toContain("Plan: Fjord Mini.");
    expect(main().textContent).toContain("Only Fjord Web Studio can change the plan of Birch Florist.");
  });

  it("names the provider of a sub-reseller on the plans page", async () => {
    // The sample reseller is at the top. Here it is a sub-reseller below Lakeside Hosting.
    const api = panelApi("reseller");
    api.change<{ provider: { name: string; email: string } | null }>("/account", (account) => { account.provider = { name: "Lakeside Hosting", email: "support@lakeside.example.net" }; });
    await signIn(EMAIL.reseller, "password");
    render(<MemoryRouter initialEntries={["/plans"]}><App /></MemoryRouter>);
    for (const name of ["Agency", "Business", "Starter"]) expect(row(name).textContent).toContain("From Lakeside Hosting");
    expect(row("Northwind Small").textContent).toContain("Your plan");
    expect(row("Fjord Mini").textContent).toContain("Made by Fjord Web Studio");
    expect(main().textContent).not.toContain("From your provider");
  });

  it("tells a reseller further up who gives a website more bandwidth", async () => {
    const api = await signedIn("reseller");
    // The website used 45 GB of its 50 GB this month.
    api.on("GET /websites/*/usage?range=*", (_b, path) => ({ ...usageHistory(path), bandwidth: { month: "2026-11", bytes: 45 * GB, limitBytes: 50 * GB } }));
    render(<MemoryRouter initialEntries={[`/websites/${website("birchflorist.example.org").id}/usage`]}><App /></MemoryRouter>);
    await waitFor(() => expect(main().textContent).toContain("45 GB of 50 GB"));
    expect(main().textContent).toContain("Only an administrator or Fjord Web Studio can change the plan.");
    expect(main().textContent).not.toContain("Settings tab");
    cleanup();
    // The direct reseller changes the plan.
    render(<MemoryRouter initialEntries={[`/websites/${website("cornerbakery.example.org").id}/usage`]}><App /></MemoryRouter>);
    await waitFor(() => expect(main().textContent).toContain("To give more, change the plan on the Settings tab."));
  });

  it("counts the buckets of the whole tree for the plan of a reseller", async () => {
    const api = await signedIn("reseller");
    // Birch Florist, below Fjord Web Studio, has a bucket.
    api.change<Rows<Record<string, unknown>>>("/storage-buckets", (b) => {
      b.data.push({ ...b.data[0], id: "01m7cqzs809p1hc2000000birch", name: "birch-photos", customerId: customer("Birch Florist").id });
    });
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    fireEvent.click(await within(main()).findByRole("button", { name: "New bucket" }));
    const dialog = screen.getByRole("dialog", { name: "New bucket" });
    fireEvent.change(within(dialog).getByLabelText("Customer"), { target: { value: customer("Northwind Agency").id } });
    expect(dialog.textContent).toContain("Northwind Agency and its customers have 2 of 20 buckets.");
  });

  it("shows a customer below a suspended reseller as suspended", async () => {
    const api = panelApi("reseller");
    api.change<Rows<{ name: string; suspended: boolean }>>("/customers", (b) => { b.data.find((c) => c.name === "Fjord Web Studio")!.suspended = true; });
    await signIn(EMAIL.reseller, "password");
    render(<MemoryRouter initialEntries={["/customers"]}><App /></MemoryRouter>);
    await waitFor(() => expect(row("Birch Florist").textContent).toContain("Suspended"));
    expect(row("Birch Florist").textContent).toContain("Fjord Web Studio is suspended");
    expect(row("Fjord Web Studio").textContent).not.toContain("is suspended");
    expect(row("Harbour Books").textContent).toContain("Active");
    cleanup();
    // A suspended customer cannot get a bucket.
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    fireEvent.click(await within(main()).findByRole("button", { name: "New bucket" }));
    const choices = options(within(screen.getByRole("dialog", { name: "New bucket" })).getByLabelText("Customer"));
    expect(choices).not.toContain("Birch Florist");
    expect(choices).not.toContain("Fjord Web Studio");
    expect(choices).toContain("Harbour Books");
  });

  it("tells a reseller further up who ends the bandwidth block of a website", async () => {
    const api = panelApi("reseller");
    api.change<Rows<{ name: string; bandwidthBlocked: boolean }>>("/websites?perPage=100&page=1", (b) => {
      for (const w of b.data) w.bandwidthBlocked = w.name === "birchflorist.example.org" || w.name === "cornerbakery.example.org";
    });
    await signIn(EMAIL.reseller, "password");
    const notice = () => screen.getByText("This website has used its bandwidth for this month.").closest<HTMLElement>(".alert")!;
    render(<MemoryRouter initialEntries={[`/websites/${website("birchflorist.example.org").id}`]}><App /></MemoryRouter>);
    await waitFor(() => expect(notice().textContent).toContain("Only an administrator or Fjord Web Studio can change the plan."));
    expect(within(notice()).queryByRole("link", { name: "select a plan" })).toBeNull();
    cleanup();
    // The direct reseller selects a plan with a larger bandwidth limit.
    render(<MemoryRouter initialEntries={[`/websites/${website("cornerbakery.example.org").id}`]}><App /></MemoryRouter>);
    await waitFor(() => expect(within(notice()).getByRole("link", { name: "select a plan" })).toBeTruthy());
  });

  it("gives an administrator the whole tree in the account of a reseller", async () => {
    await open("administrator", "/websites");
    act(() => setContext(customer("Northwind Agency").id));
    // Birch Florist is two levels below Northwind Agency.
    expect(main().textContent).toContain("birchflorist.example.org");
    expect(main().textContent).toContain("Showing 6 of 6 websites");
  });

  it("shows a reseller its own brand, not the brand of a reseller below it", async () => {
    await open("reseller", "/brand");
    expect((screen.getByLabelText("Name") as HTMLInputElement).value).toBe(customer("Northwind Agency").branding?.name);
    expect((screen.getByLabelText("Name") as HTMLInputElement).value).not.toBe("Fjord Web");
  });
});
