import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import { plansUnder } from "../api/resellerPlans";
import { getState, setContext, signIn } from "../api/store";
import type { Plan, Role } from "../api/types";
import { EMAIL, panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, path = "/plans"): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={[path]}><App /></MemoryRouter>);
  return api;
}

const row = (name: string) => within(screen.getByRole("main")).getByText(name).closest("tr")!;
// The paths of all requests, also of the reads: the fake API keeps only the changes.
const requests = () => vi.mocked(fetch).mock.calls.map(([url]) => String(url));
// The names of the options of a select.
const options = (select: HTMLElement) => within(select).getAllByRole("option").map((o) => o.textContent ?? "");

describe("the plans of a reseller", () => {
  it("lets a reseller make plans and change only its own plans", async () => {
    await open("reseller");
    const main = screen.getByRole("main");
    expect(main.textContent).toContain("You can make plans for your customers. Each plan that you make must fit in your own plan, Agency.");
    expect(within(main).getByRole("button", { name: "New plan" })).toBeTruthy();
    expect(row("Northwind Small").textContent).toContain("Your plan");
    expect(within(row("Northwind Small")).getByRole("button", { name: "Edit" })).toBeTruthy();
    for (const name of ["Agency", "Business", "Starter"]) {
      expect(row(name).textContent).toContain("From your provider");
      expect(within(row(name)).queryByRole("button", { name: "Edit" })).toBeNull();
    }
  });

  it("names the reseller below the reseller that made a plan", async () => {
    const api = panelApi("reseller");
    // Harbour Books is below Northwind Agency. The sample data has one level of resellers.
    api.change<{ data: Plan[] }>("/plans", (body) => {
      const small = body.data.find((p) => p.name === "Northwind Small")!;
      body.data.push({ ...small, id: "harbour-mini", name: "Harbour Mini", resellerId: "01m7cqzs80h56kh10000000003", resellerName: "Harbour Books" });
    });
    await signIn(EMAIL.reseller, "password");
    render(<MemoryRouter initialEntries={["/plans"]}><App /></MemoryRouter>);
    expect(row("Harbour Mini").textContent).toContain("Made by Harbour Books");
    expect(row("Harbour Mini").textContent).not.toContain("From your provider");
    expect(within(row("Harbour Mini")).queryByRole("button", { name: "Edit" })).toBeNull();
    expect(row("Agency").textContent).toContain("From your provider");
  });

  it("makes a new plan of a reseller with a hint about its own plan", async () => {
    const api = await open("reseller");
    api.on("POST /plans", (body) => [201, { id: "new-plan", ...(body as object) }]);
    fireEvent.click(screen.getByRole("button", { name: "New plan" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("Each value must fit in your own plan, Agency.");
    expect(within(dialog).queryByRole("button", { name: "Delete" })).toBeNull();
    // The resellers do not see the server groups: a plan of a reseller uses the group of the plan of the reseller.
    expect(within(dialog).queryByLabelText("Server group")).toBeNull();
    // The new plan starts with the values of the plan of the reseller, so that it fits.
    expect((within(dialog).getByLabelText("Websites") as HTMLInputElement).value).toBe("50");
    expect((within(dialog).getByLabelText("Name") as HTMLInputElement).value).toBe("");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Northwind Tiny" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "POST" && c.path === "/plans")).toBe(true));
    expect((api.changes.find((c) => c.path === "/plans")!.body as { name: string }).name).toBe("Northwind Tiny");
    expect(api.changes.find((c) => c.path === "/plans")!.body).not.toHaveProperty("serverGroupId");
    expect(requests().filter((url) => url.includes("/server-groups"))).toEqual([]);
  });

  it("shows the errors of a plan that does not fit on the fields", async () => {
    const api = await open("reseller");
    api.on("PATCH /plans/*", () => [422, { message: "Your plan allows 4 vCPU for each website.", errors: { "limits.vcpus": ["Your plan allows 4 vCPU for each website."], phpExtensions: ["Your plan does not include the PHP extension xdebug."] } }]);
    fireEvent.click(within(row("Northwind Small")).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(dialog.textContent).toContain("Your plan allows 4 vCPU for each website."));
    expect(dialog.textContent).toContain("Your plan does not include the PHP extension xdebug.");
    // The resellers do not see the server groups.
    expect(within(dialog).queryByLabelText("Server group")).toBeNull();
    expect(requests().filter((url) => url.includes("/server-groups"))).toEqual([]);
  });

  it("deletes a plan after a confirmation, and shows why the panel refuses a plan in use", async () => {
    const api = await open("reseller");
    const plan = getState().plans.find((p) => p.name === "Northwind Small")!;
    api.on("DELETE /plans/*", () => [422, { message: "The Northwind Small plan has 1 user: 1 customer. Give them a different plan, and then delete this plan.", errors: { plan: ["The Northwind Small plan has 1 user: 1 customer. Give them a different plan, and then delete this plan."] } }]);
    fireEvent.click(within(row("Northwind Small")).getByRole("button", { name: "Edit" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Delete" }));
    const confirm = screen.getByRole("dialog");
    expect(confirm.textContent).toContain("Delete the Northwind Small plan?");
    expect(confirm.textContent).toContain("no customer, website or database server has it, and an administrator does not let a reseller give it.");
    // Nothing is sent before the reseller confirms.
    expect(api.changes.filter((c) => c.method === "DELETE")).toEqual([]);
    fireEvent.click(within(confirm).getByRole("button", { name: "Delete plan" }));
    await waitFor(() => expect(within(screen.getByRole("dialog")).getByRole("alert").textContent).toContain("The Northwind Small plan has 1 user: 1 customer."));

    api.on("DELETE /plans/*", () => [204, null]);
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Delete plan" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.filter((c) => c.method === "DELETE").map((c) => c.path)).toEqual([`/plans/${plan.id}`, `/plans/${plan.id}`]);
  });

  it("names the reseller of a plan for an administrator", async () => {
    const api = await open("administrator");
    const small = getState().plans.find((p) => p.name === "Northwind Small")!;
    api.on("PATCH /plans/*", (body) => ({ ...small, ...(body as object) }));
    expect(row("Northwind Small").textContent).toContain("Made by Northwind Agency");
    expect(row("Agency").textContent).not.toContain("Made by");
    fireEvent.click(within(row("Northwind Small")).getByRole("button", { name: "Edit" }));
    expect(screen.getByRole("dialog").textContent).toContain("Northwind Agency made this plan. Each value must fit in the Agency plan of the reseller.");
    expect(within(screen.getByRole("dialog")).queryByLabelText("Server group")).toBeNull();
    // A plan of a reseller has no server group of its own: the change does not send one.
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PATCH" && c.path === `/plans/${small.id}`)).toBe(true));
    expect(api.changes.find((c) => c.path === `/plans/${small.id}`)!.body).not.toHaveProperty("serverGroupId");
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    // A plan of the provider has a server group.
    fireEvent.click(within(row("Agency")).getByRole("button", { name: "Edit" }));
    expect(within(screen.getByRole("dialog")).getByLabelText("Server group")).toBeTruthy();
  });

  it("gives an administrator in the account of a reseller the hint of the reseller", async () => {
    await open("administrator");
    const northwind = getState().customers.find((c) => c.name === "Northwind Agency")!;
    act(() => setContext(northwind.id));
    fireEvent.click(within(row("Northwind Small")).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("Northwind Agency made this plan. Each value must fit in the Agency plan of the reseller.");
    expect(dialog.textContent).not.toContain("your own plan");
  });

  it("does not offer the changes of the plans to a member without the platform scope", async () => {
    const api = panelApi("reseller");
    api.change<{ scopes: string[]; teamRole: string }>("/me", (me) => { me.teamRole = "support"; me.scopes = me.scopes.filter((s) => s !== "platform:write"); });
    await signIn(EMAIL.reseller, "password");
    render(<MemoryRouter initialEntries={["/plans"]}><App /></MemoryRouter>);
    const main = screen.getByRole("main");
    expect(row("Northwind Small").textContent).toContain("Your plan");
    expect(within(main).queryByRole("button", { name: "New plan" })).toBeNull();
    expect(within(main).queryByRole("button", { name: "Edit" })).toBeNull();
    expect(main.textContent).not.toContain("You can make plans for your customers.");
  });

  it("offers a plan of a reseller only for the customers of that reseller", async () => {
    await open("administrator", "/customers");
    const state = getState();
    const names = (resellerId?: string) => plansUnder(state, resellerId).map((p) => p.name);
    const northwind = state.customers.find((c) => c.name === "Northwind Agency")!;
    expect(names(northwind.id)).toContain("Northwind Small");
    expect(names(undefined)).not.toContain("Northwind Small");

    fireEvent.click(screen.getByRole("button", { name: "Actions for Corner Bakery" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change plan…" }));
    expect(within(screen.getByRole("dialog")).getByRole("combobox").textContent).toContain("Northwind Small");
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Cancel" }));
    fireEvent.click(screen.getByRole("button", { name: "Actions for Acme Ltd" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change plan…" }));
    expect(within(screen.getByRole("dialog")).getByRole("combobox").textContent).not.toContain("Northwind Small");
  });

  it("offers a plan of a reseller for a new website only for the customers of that reseller", async () => {
    await open("administrator", "/websites/new");
    const plan = (name: string) => (screen.queryAllByRole("radio") as HTMLInputElement[]).find((r) => r.name === "plan" && r.value === getState().plans.find((p) => p.name === name)?.id) ?? null;
    const provider = getState().plans.filter((p) => !p.resellerId).map((p) => p.name);
    const customer = screen.getByLabelText("Customer");
    const bakery = getState().customers.find((c) => c.name === "Corner Bakery")!;
    fireEvent.change(customer, { target: { value: bakery.id } });
    expect(plan("Northwind Small")).toBeTruthy();
    fireEvent.click(plan("Northwind Small")!);
    expect(plan("Northwind Small")!.checked).toBe(true);
    // A new customer has no reseller: the plan of the reseller goes, and a plan of the provider is selected.
    fireEvent.change(customer, { target: { value: within(customer).getByRole("option", { name: "New customer…" }).getAttribute("value") } });
    expect(plan("Northwind Small")).toBeNull();
    expect(provider.filter((name) => plan(name)?.checked)).toHaveLength(1);
  });

  it("offers a plan of a reseller for a database server only for the customers of that reseller", async () => {
    await open("administrator", "/databases");
    fireEvent.click(screen.getByRole("button", { name: "New database server" }));
    const dialog = screen.getByRole("dialog");
    const customer = within(dialog).getByLabelText("Customer");
    fireEvent.change(customer, { target: { value: getState().customers.find((c) => c.name === "Corner Bakery")!.id } });
    expect(options(within(dialog).getByLabelText("Plan")).some((o) => o.startsWith("Northwind Small:"))).toBe(true);
    fireEvent.change(customer, { target: { value: getState().customers.find((c) => c.name === "Acme Ltd")!.id } });
    expect(options(within(dialog).getByLabelText("Plan")).some((o) => o.startsWith("Northwind Small:"))).toBe(false);
  });

  it("offers a plan of a reseller in the settings of a website only for the customers of that reseller", async () => {
    await signedIn("administrator");
    render(<MemoryRouter initialEntries={[`/websites/${website("cornerbakery.example.org").id}/settings`]}><App /></MemoryRouter>);
    expect(options(screen.getByLabelText("Plan"))).toContain("Northwind Small");
    cleanup();
    render(<MemoryRouter initialEntries={[`/websites/${website("shop.acme.example.com").id}/settings`]}><App /></MemoryRouter>);
    expect(options(screen.getByLabelText("Plan"))).not.toContain("Northwind Small");
  });

  it("offers a reseller its own plans for a new customer", async () => {
    await open("reseller", "/customers");
    fireEvent.click(screen.getByRole("button", { name: "Add customer" }));
    expect(within(screen.getByRole("dialog")).getByRole("combobox").textContent).toContain("Northwind Small");
  });
});
