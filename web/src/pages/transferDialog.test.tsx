// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState, signIn } from "../api/store";
import type { Role } from "../api/types";
import { apiJob, EMAIL, fixture, panelApi, reset, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

/** Opens the settings of a website. "before" can change the answers of the API before the sign-in. */
const open = async (role: Role, name: string, before?: (api: PanelApi) => void): Promise<PanelApi> => {
  const api = panelApi(role);
  before?.(api);
  await signIn(EMAIL[role], "password");
  render(<MemoryRouter initialEntries={[`/websites/${website(name).id}/settings`]}><App /></MemoryRouter>);
  await screen.findByRole("heading", { name: "Plan" });
  return api;
};
const customer = (name: string) => getState().customers.find((c) => c.name === name)!;
const options = (select: HTMLElement) => within(select).getAllByRole("option").map((o) => o.textContent);
type Customers = { data: { id: string; name: string; role: string; resellerId: string | null; suspended: boolean; planId: string }[] };

describe("the transfer of a website to a different customer", () => {
  it("is not for an owner", async () => {
    await open("owner", "acme.example.com");
    expect(screen.queryByRole("button", { name: "Transfer to a different customer" })).toBeNull();
  });

  it("lets a reseller give a website to a different customer below it", async () => {
    const api = await open("reseller", "cornerbakery.example.org");
    const site = website("cornerbakery.example.org");
    const answer = fixture<{ data: { id: string }[] }>("reseller", "GET /websites?perPage=100&page=1").body.data.find((w) => w.id === site.id);
    api.on(`POST /websites/${site.id}/transfer`, () => [202, {
      website: { ...answer, customerId: customer("Harbour Books").id },
      moved: {
        websites: ["cornerbakery.example.org"],
        databaseServers: [{ id: "dbs-1", name: "mariadb-2", port: 3307, previousName: "mariadb-1", previousPort: 3306 }],
        mailDomains: ["cornerbakery.example.org"],
        dnsZones: ["cornerbakery.example.org"],
      },
      jobs: [apiJob({ action: "SetDatabaseServer", state: "queued" }), apiJob({ id: "job-2", action: "SetRuntime", websiteId: site.id, state: "queued" })],
    }]);
    expect(screen.getByText(/This website is a website of/).textContent).toContain("Corner Bakery");
    fireEvent.click(screen.getByRole("button", { name: "Transfer to a different customer" }));
    const dialog = screen.getByRole("dialog");

    // The reseller sees only the other customers below it, not its own account.
    expect(within(dialog).getAllByRole("option").filter((o) => o.closest("select") === within(dialog).getByLabelText("New customer")).map((o) => o.textContent))
      .toEqual(["Harbour Books"]);
    // The user reads what goes with the website.
    await waitFor(() => expect(dialog.textContent).toContain("The database server mariadb-1 goes with it."));
    expect(dialog.textContent).toContain("The mail domain goes with it, with its mailboxes and aliases: cornerbakery.example.org.");
    expect(dialog.textContent).toContain("The DNS zone goes with it: cornerbakery.example.org.");
    expect(dialog.textContent).toContain("SFTP and the SSH shell go off");
    expect(dialog.textContent).toContain("A Git source gets a new webhook and a new deploy key.");
    // The website is in no project.
    expect(dialog.textContent).not.toContain("leaves the project");
    fireEvent.click(within(dialog).getByRole("button", { name: "Transfer website" }));

    // The result tells the new name and port of the database server.
    expect(await within(dialog).findByRole("status")).toBeTruthy();
    expect(dialog.textContent).toContain("The website is a website of Harbour Books now.");
    expect(dialog.textContent).toContain("It is mariadb-2 on port 3307 now, not mariadb-1 on port 3306.");
    expect(api.changes.find((c) => c.path === `/websites/${site.id}/transfer`)).toEqual({ method: "POST", path: `/websites/${site.id}/transfer`, body: { customerId: customer("Harbour Books").id } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Done" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("is not for a website in the account of the reseller", async () => {
    await open("reseller", "northwind.example.com");
    expect(screen.queryByRole("button", { name: "Transfer to a different customer" })).toBeNull();
  });

  it("sends the plan and shows the error of the API at its field", async () => {
    const api = await open("administrator", "api.acme.example.com");
    const site = website("api.acme.example.com");
    api.on(`POST /websites/${site.id}/transfer`, () => [422, {
      message: "The Starter plan of Corner Bakery allows 1 website. Corner Bakery has 1, and the transfer adds 3.",
      errors: { customerId: ["The Starter plan of Corner Bakery allows 1 website. Corner Bakery has 1, and the transfer adds 3."] },
    }]);
    fireEvent.click(screen.getByRole("button", { name: "Transfer to a different customer" }));
    const dialog = screen.getByRole("dialog");
    // The preview of a pull request goes with its website.
    expect(dialog.textContent).toContain("These websites go with it: pr-42.preview.acme.example.com.");
    // The website leaves the project of the old customer, and keeps its own variables.
    expect(dialog.textContent).toContain("The website leaves the project Shop of the old customer");
    expect(dialog.textContent).toContain("Remove the credentials of the old customer first, for example an S3 key.");
    // A suspended customer is not in the list.
    expect(within(dialog).queryByRole("option", { name: "Lawson & Co" })).toBeNull();

    fireEvent.change(within(dialog).getByLabelText("New customer"), { target: { value: customer("Corner Bakery").id } });
    const plan = within(dialog).getByLabelText("Plan") as HTMLSelectElement;
    fireEvent.change(plan, { target: { value: plan.options[1].value } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Transfer website" }));

    expect(await within(dialog).findByText("The Starter plan of Corner Bakery allows 1 website. Corner Bakery has 1, and the transfer adds 3.")).toBeTruthy();
    expect(api.changes.at(-1)?.body).toEqual({ customerId: customer("Corner Bakery").id, planId: plan.options[1].value });
  });

  it("leaves out a customer below a suspended reseller", async () => {
    await open("administrator", "cornerbakery.example.org", (api) => {
      api.change<Customers>("/customers", (body) => { body.data.find((c) => c.name === "Northwind Agency")!.suspended = true; });
    });
    fireEvent.click(screen.getByRole("button", { name: "Transfer to a different customer" }));
    // Harbour Books is below Northwind Agency. The API refuses a transfer to it.
    expect(options(within(screen.getByRole("dialog")).getByLabelText("New customer"))).toEqual(["Acme Ltd"]);
  });

  it("shows a reseller only the plans that it can give", async () => {
    // Sub Agency is a reseller below Northwind Agency, with a plan that it made.
    await open("reseller", "cornerbakery.example.org", (api) => {
      api.change<Customers>("/customers", (body) => {
        const top = body.data.find((c) => c.name === "Northwind Agency")!;
        body.data.push(
          { ...top, id: "01m7cqzs80h56kh1000000sub1", name: "Sub Agency", resellerId: top.id },
          { ...top, id: "01m7cqzs80h56kh1000000sub2", name: "Sub Shop", role: "owner", resellerId: "01m7cqzs80h56kh1000000sub1", planId: "01m7cqzs80tpf66h0000000001" },
        );
      });
      api.change<{ data: { id: string; name: string; resellerId: string | null }[] }>("/plans", (body) => {
        body.data.push({ ...body.data[0], id: "01m7cqzs80tpf66h000000sub1", name: "Sub plan", resellerId: "01m7cqzs80h56kh1000000sub1" });
      });
    });
    fireEvent.click(screen.getByRole("button", { name: "Transfer to a different customer" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("New customer"), { target: { value: "01m7cqzs80h56kh1000000sub2" } });
    // The API refuses the plan of Sub Agency: Northwind Agency did not make it.
    const plans = options(within(dialog).getByLabelText("Plan"));
    expect(plans).toContain("Northwind Small");
    expect(plans).not.toContain("Sub plan");
  });
});
