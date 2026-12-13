// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { apiJob, refresh, reset, signedIn, website } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

const WEBSITES = "/websites?perPage=100&page=1";
type ApiWebsites = { data: Record<string, unknown>[] };

describe("the clone of a website", () => {
  it("asks for the domain, and shows the passwords of the new database users once", async () => {
    const api = await signedIn("owner");
    const id = website("acme.example.com").id;
    let made: Record<string, unknown> = {};
    api.change<ApiWebsites>(WEBSITES, (body) => { made = { ...structuredClone(body.data.find((w) => w.name === "acme.example.com")!), id: "clone", name: "shop.example.org", status: "starting", clonedFrom: id }; });
    render(<MemoryRouter initialEntries={[`/websites/${id}`]}><App /></MemoryRouter>);
    api.on(`POST /websites/${id}/clone`, (body) => (body as { name: string }).name === "taken.example.org"
      ? [422, { message: "x", errors: { name: ["This domain is in use."] } }]
      : [202, {
        website: made, job: apiJob({ id: "job-clone", action: "CreateWebsite", title: "Clone acme.example.com to shop.example.org", websiteId: "clone" }),
        databaseCredentials: [{ engine: "mariadb", user: "shoporg_ab12_app", password: "Clone-secret-1234", databases: ["shoporg_ab12_wp"], host: "mariadb.internal", port: 3306 }],
        wordpress: { database: "shoporg_ab12_wp", user: "shoporg_ab12_app" },
      }]);

    fireEvent.click(await screen.findByRole("button", { name: "More actions for acme.example.com" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Clone website" }));
    let dialog = await screen.findByRole("dialog", { name: "Clone acme.example.com" });
    const submit = within(dialog).getByRole("button", { name: "Clone website" });
    expect(submit.hasAttribute("disabled")).toBe(true);
    expect(within(dialog).getByText("The cron jobs of the clone are off. Turn on each cron job that the clone needs.")).toBeTruthy();

    // A refused domain shows the error of the field.
    fireEvent.change(within(dialog).getByLabelText(/Domain of the clone/), { target: { value: "taken.example.org" } });
    fireEvent.click(submit);
    expect(await within(dialog).findByText("This domain is in use.")).toBeTruthy();

    fireEvent.change(within(dialog).getByLabelText(/Domain of the clone/), { target: { value: " Shop.Example.org " } });
    fireEvent.click(submit);
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "POST", path: `/websites/${id}/clone`, body: { name: "shop.example.org" } }));
    dialog = await screen.findByRole("dialog", { name: "The clone is starting" });
    expect(within(dialog).getByRole("status").textContent).toBe("WordPress in the clone uses the database copy shoporg_ab12_wp with the user shoporg_ab12_app: the panel writes them to wp-config.php. When the clone runs, the panel changes the site address to https://shop.example.org.");
    expect(within(dialog).getByLabelText("Password of shoporg_ab12_app")).toBeTruthy();
    expect(within(dialog).getByRole("button", { name: "Open the clone" })).toBeTruthy();
  });

  it("turns the action off for a staging copy", async () => {
    const api = await signedIn("owner");
    api.change<ApiWebsites>(WEBSITES, (body) => {
      body.data.find((w) => w.name === "acme.example.com")!.stagingOf = "other";
    });
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("acme.example.com").id}`]}><App /></MemoryRouter>);
    fireEvent.click(await screen.findByRole("button", { name: "More actions for acme.example.com" }));
    expect(screen.getByRole("menuitem", { name: "Clone website" }).hasAttribute("disabled")).toBe(true);
  });

  it("tells the owner to delete a clone that the panel could not make", async () => {
    const api = await signedIn("owner");
    api.change<ApiWebsites>(WEBSITES, (body) => {
      Object.assign(body.data.find((w) => w.name === "acme.example.com")!, { status: "failed", clonedFrom: "other", copyFailed: true });
    });
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("acme.example.com").id}`]}><App /></MemoryRouter>);
    expect(await screen.findByText("Delete this clone, and clone the website again.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Try again" })).toBeNull();
  });

  it("shows why the panel does not remove a website that it copies now, and stays on the page", async () => {
    const api = await signedIn("owner");
    const id = website("acme.example.com").id;
    api.on(`DELETE /websites/${id}`, () => [422, { message: "x", errors: { website: ["The panel makes a staging copy or a clone of this website now. Wait until it is complete."] } }]);
    render(<MemoryRouter initialEntries={[`/websites/${id}`]}><App /></MemoryRouter>);
    fireEvent.click(await screen.findByRole("button", { name: "More actions for acme.example.com" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove website" }));
    const confirm = await screen.findByRole("dialog", { name: "Remove acme.example.com?" });
    fireEvent.change(within(confirm).getByLabelText(/Type/), { target: { value: "acme.example.com" } });
    fireEvent.click(within(confirm).getByRole("button", { name: "Remove website" }));
    const error = await screen.findByRole("dialog", { name: "Cannot remove the website" });
    expect(within(error).getByText(/The panel makes a staging copy or a clone of this website now/)).toBeTruthy();
    expect(screen.getByRole("button", { name: "More actions for acme.example.com" })).toBeTruthy();
  });

  it("opens the list of websites when the panel accepts the removal, before the job ends", async () => {
    const api = await signedIn("owner");
    const id = website("acme.example.com").id;
    api.on(`DELETE /websites/${id}`, () => [202, { job: apiJob({ id: "job-remove", action: "DeleteWebsite", title: "Remove acme.example.com", websiteId: id, state: "running" }) }]);
    render(<MemoryRouter initialEntries={[`/websites/${id}`]}><App /></MemoryRouter>);
    fireEvent.click(await screen.findByRole("button", { name: "More actions for acme.example.com" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove website" }));
    const confirm = await screen.findByRole("dialog", { name: "Remove acme.example.com?" });
    fireEvent.change(within(confirm).getByLabelText(/Type/), { target: { value: "acme.example.com" } });
    fireEvent.click(within(confirm).getByRole("button", { name: "Remove website" }));
    expect(await screen.findByRole("heading", { name: "My websites" })).toBeTruthy();
  });

  it("turns the copy actions off for a preview of a pull request", async () => {
    const api = await signedIn("owner");
    api.change<ApiWebsites>(WEBSITES, (body) => {
      body.data.find((w) => w.name === "acme.example.com")!.previewOf = { websiteId: "other", number: 12, branch: "feature", title: "Add a feature", url: null };
    });
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("acme.example.com").id}`]}><App /></MemoryRouter>);
    fireEvent.click(await screen.findByRole("button", { name: "More actions for acme.example.com" }));
    for (const name of ["Clone website", "Make staging copy"]) {
      expect(screen.getByRole("menuitem", { name }).hasAttribute("disabled")).toBe(true);
    }
  });

  it("turns the copy actions off while the website starts", async () => {
    const api = await signedIn("owner");
    api.change<ApiWebsites>(WEBSITES, (body) => {
      body.data.find((w) => w.name === "acme.example.com")!.status = "starting";
    });
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("acme.example.com").id}`]}><App /></MemoryRouter>);
    fireEvent.click(await screen.findByRole("button", { name: "More actions for acme.example.com" }));
    for (const name of ["Clone website", "Make staging copy"]) {
      expect(screen.getByRole("menuitem", { name }).hasAttribute("disabled")).toBe(true);
    }
  });

  it("lets the owner try again for a clone that the panel made once", async () => {
    const api = await signedIn("owner");
    api.change<ApiWebsites>(WEBSITES, (body) => {
      Object.assign(body.data.find((w) => w.name === "acme.example.com")!, { status: "failed", clonedFrom: "other", copyFailed: false });
    });
    await refresh();
    render(<MemoryRouter initialEntries={[`/websites/${website("acme.example.com").id}`]}><App /></MemoryRouter>);
    expect(await screen.findByRole("button", { name: "Try again" })).toBeTruthy();
    expect(screen.queryByText("Delete this clone, and clone the website again.")).toBeNull();
  });
});
