// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { apiJob, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

/** Signs in as the owner of Acme and opens the WordPress tab of the website of Acme. */
async function open(before?: (api: PanelApi, id: string) => void): Promise<{ api: PanelApi; id: string }> {
  const api = await signedIn("owner");
  const id = website("acme.example.com").id;
  before?.(api, id);
  render(<MemoryRouter initialEntries={[`/websites/${id}/wordpress`]}><App /></MemoryRouter>);
  await screen.findByText("WordPress 6.8.3");
  return { api, id };
}

const job = (over: Record<string, unknown> = {}) => ({ job: apiJob({ id: "job-wp", action: "ConfigureWordPress", title: "Change WordPress", websiteId: "x", ...over }) });

/** The card with the title. */
const card = (title: string) => screen.getAllByRole("heading", { name: title }).map((h) => h.closest(".card")).find(Boolean) as HTMLElement;

describe("the WordPress tools", () => {
  it("installs a plugin from WordPress.org and activates it, or from an address", async () => {
    const { api, id } = await open();
    api.on(`POST /websites/${id}/wordpress/plugins`, () => [202, job()]);

    fireEvent.click(within(card("Plugins")).getByRole("button", { name: "Add plugin" }));
    let dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Plugin"), { target: { value: " classic-editor " } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Install plugin" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "POST", path: `/websites/${id}/wordpress/plugins`, body: { source: "classic-editor", activate: true } }));

    // A plugin from an address installs inactive.
    fireEvent.click(within(card("Plugins")).getByRole("button", { name: "Add plugin" }));
    dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Plugin"), { target: { value: "https://downloads.example.com/my-plugin.zip" } });
    expect((within(dialog).getByRole("checkbox", { name: "Activate after the install" }) as HTMLInputElement).disabled).toBe(true);
    fireEvent.click(within(dialog).getByRole("button", { name: "Install plugin" }));
    await waitFor(() => expect(api.changes.at(-1)?.body).toEqual({ source: "https://downloads.example.com/my-plugin.zip", activate: false }));
  });

  it("keeps the dialog open with the error when the API refuses the plugin", async () => {
    const { api, id } = await open();
    api.on(`POST /websites/${id}/wordpress/plugins`, () => [422, { message: "x", errors: { source: ["Enter a slug from WordPress.org or the https:// address of a ZIP file."] } }]);

    fireEvent.click(within(card("Plugins")).getByRole("button", { name: "Add plugin" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Plugin"), { target: { value: "not a slug" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Install plugin" }));
    expect(await within(dialog).findByText(/Enter a slug from WordPress.org/)).toBeTruthy();
    expect(screen.getByRole("dialog")).toBe(dialog);
    expect((within(dialog).getByLabelText("Plugin") as HTMLInputElement).value).toBe("not a slug");
  });

  it("shows on the card an error of the wait for an install", async () => {
    const { api, id } = await open();
    api.on(`POST /websites/${id}/wordpress/plugins`, () => [202, job({ state: "running" })]);
    api.on("GET /jobs/job-wp", () => [500, { message: "The panel cannot read the job." }]);

    fireEvent.click(within(card("Plugins")).getByRole("button", { name: "Add plugin" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Plugin"), { target: { value: "classic-editor" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Install plugin" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(await within(card("Plugins")).findByText(/The panel cannot read the job/, {}, { timeout: 4000 })).toBeTruthy();
  });

  it("activates, deactivates and deletes plugins and themes", async () => {
    const { api, id } = await open();
    api.on(`PATCH /websites/${id}/wordpress/*`, () => [202, job()]);
    api.on(`DELETE /websites/${id}/wordpress/*`, () => [202, job()]);

    fireEvent.click(screen.getByRole("button", { name: "Deactivate Akismet Anti-spam: Spam Protection" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/websites/${id}/wordpress/plugins/akismet`, body: { active: false } }));
    fireEvent.click(screen.getByRole("button", { name: "Activate Astra" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/websites/${id}/wordpress/themes/astra`, body: { active: true } }));

    fireEvent.click(screen.getByRole("button", { name: "Delete Astra" }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText(/A child theme of this theme stops working/)).toBeTruthy();
    fireEvent.click(within(dialog).getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "DELETE", path: `/websites/${id}/wordpress/themes/astra`, body: undefined }));
    // WordPress always has one active theme.
    expect(screen.queryByRole("button", { name: "Delete Twenty Twenty-Five" })).toBeNull();
  });

  it("activates the parent of the active child theme, but does not delete it", async () => {
    const { api, id } = await open((a, websiteId) => a.change<{ wordpress: { themes: { name: string; title: string; status: string }[] } }>(`/websites/${websiteId}/wordpress`, (body) => {
      body.wordpress.themes = [
        { ...body.wordpress.themes[0], name: "acme-child", title: "Acme Child", status: "active" },
        ...body.wordpress.themes.map((t) => (t.name === "twentytwentyfive" ? { ...t, status: "parent" } : t)),
      ];
    }));
    api.on(`PATCH /websites/${id}/wordpress/*`, () => [202, job()]);

    expect(screen.queryByRole("button", { name: "Delete Acme Child" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Delete Twenty Twenty-Five" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Activate Twenty Twenty-Five" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/websites/${id}/wordpress/themes/twentytwentyfive`, body: { active: true } }));
  });

  it("shows a change that failed with its error", async () => {
    const { api, id } = await open();
    api.on(`PATCH /websites/${id}/wordpress/plugins/wordfence`, () => [202, job({ state: "failed", step: 0, error: "WordPress does not load: PHP Fatal error: Uncaught Error in wordfence.php; the agent undid the change" })]);
    fireEvent.click(screen.getByRole("button", { name: "Deactivate Wordfence Security" }));
    expect(await within(card("Plugins")).findByText(/the agent undid the change/)).toBeTruthy();
  });

  it("opens wp-admin with a one-time sign-in link", async () => {
    const { api, id } = await open();
    const url = "https://acme.example.com/wp-login.php?cloudfactory-sign-in=abc";
    api.on(`POST /websites/${id}/wordpress/sign-in`, () => [202, { url, expiresInSeconds: 300, user: { id: 1, login: "acme-admin" }, ...job() }]);

    fireEvent.click(screen.getByRole("button", { name: "Open WordPress admin" }));
    const dialog = await screen.findByRole("dialog");
    expect(api.changes.at(-1)).toEqual({ method: "POST", path: `/websites/${id}/wordpress/sign-in`, body: {} });
    const link = await within(dialog).findByRole("link", { name: /Open WordPress admin/ });
    expect(link.getAttribute("href")).toBe(url);
    expect(within(dialog).getByText(/It works one time, for 5 minutes/)).toBeTruthy();
  });

  it("lists the users and gives a new password one time", async () => {
    const { api, id } = await open();
    api.on(`POST /websites/${id}/wordpress/users/2/password`, () => [202, { password: "N3wPasswordFromThePanel1", ...job() }]);
    api.on(`POST /websites/${id}/wordpress/sign-in`, () => [202, { url: "https://acme.example.com/wp-login.php?cloudfactory-sign-in=x", expiresInSeconds: 300, user: { id: 3, login: "tom" }, ...job() }]);

    const users = await within(card("Users")).findByText("Maria Lopez");
    expect(users.closest("tr")?.textContent).toContain("Editor");
    fireEvent.click(screen.getByRole("button", { name: "New password for maria" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Set new password" }));
    const dialog = await screen.findByRole("dialog", { name: "New password" });
    expect(within(dialog).getByLabelText("New password of maria").textContent).toBe("N3wPasswordFromThePanel1");
    fireEvent.click(within(dialog).getByRole("button", { name: "Done" }));

    fireEvent.click(within(screen.getByText("Tom Becker").closest("tr")!).getByRole("button", { name: "Sign in as tom" }));
    await waitFor(() => expect(api.changes.at(-1)?.body).toEqual({ userId: 3 }));
  });

  it("turns on the debug mode", async () => {
    const { api, id } = await open();
    api.on(`PATCH /websites/${id}/wordpress`, () => [202, { wordpress: {}, ...job() }]);
    fireEvent.click(within(card("Debug mode")).getByRole("switch", { name: "Debug mode of WordPress" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/websites/${id}/wordpress`, body: { debug: true } }));
  });

  it("limits wp-admin to some IP addresses", async () => {
    const { api, id } = await open();
    const security = (allow: string[]) => ({ security: { firewall: { mode: "off", excludedRules: [], skippedPaths: [] }, ipRules: { allow: [], block: [] }, protectedPaths: [], signInLimit: { requestsPerMinute: 0, paths: [] }, wordpressAdmin: { allow } }, ...job({ action: "SetWebsiteSecurity" }) });
    api.on(`PATCH /websites/${id}/security`, (body) => [202, security((body as { wordpressAdmin: { allow: string[] } }).wordpressAdmin.allow)]);

    const access = await waitFor(() => {
      const c = card("WordPress admin access");
      expect(within(c).getByText("2 addresses")).toBeTruthy();
      return c;
    });
    const field = within(access).getByLabelText("Allowed addresses") as HTMLTextAreaElement;
    expect(field.value).toBe("192.0.2.10\n198.51.100.0/24");
    fireEvent.change(field, { target: { value: "192.0.2.10, 203.0.113.0/24" } });
    fireEvent.click(within(access).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/websites/${id}/security`, body: { wordpressAdmin: { allow: ["192.0.2.10", "203.0.113.0/24"] } } }));

    fireEvent.click(within(card("WordPress admin access")).getByRole("button", { name: "Allow all addresses" }));
    await waitFor(() => expect(api.changes.at(-1)?.body).toEqual({ wordpressAdmin: { allow: [] } }));
  });

  it("shows the job that applies the list when it fails", async () => {
    const { api, id } = await open();
    const security = { security: { firewall: { mode: "off", excludedRules: [], skippedPaths: [] }, ipRules: { allow: [], block: [] }, protectedPaths: [], signInLimit: { requestsPerMinute: 0, paths: [] }, wordpressAdmin: { allow: ["192.0.2.10"] } } };
    const failed = apiJob({ id: "job-sec", action: "SetWebsiteSecurity", title: "Set website protection", websiteId: id, state: "failed", step: 0, error: "The edge proxy did not accept the configuration." });
    api.on(`PATCH /websites/${id}/security`, () => [202, { ...security, job: failed }]);
    // The panel lists the job after the change, as the API does.
    api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => { body.data.unshift(failed); });
    const access = await waitFor(() => {
      const c = card("WordPress admin access");
      expect(within(c).getByText("2 addresses")).toBeTruthy();
      return c;
    });
    fireEvent.change(within(access).getByLabelText("Allowed addresses"), { target: { value: "192.0.2.10" } });
    fireEvent.click(within(access).getByRole("button", { name: "Save" }));
    // The card reloads with the saved list, and still shows the job.
    await waitFor(() => {
      const c = card("WordPress admin access");
      expect(within(c).getByText("1 address")).toBeTruthy();
      expect(within(c).getByText(/The edge proxy did not accept the configuration/)).toBeTruthy();
    });
  });

  it("warns when the list does not have the address of the user, also in a range", async () => {
    await open();
    const access = await waitFor(() => {
      const c = card("WordPress admin access");
      expect(within(c).getByText("2 addresses")).toBeTruthy();
      return c;
    });
    // The sample data gives the address 127.0.0.1 to the user.
    expect(within(access).getByText("Your address 127.0.0.1 is not in the list")).toBeTruthy();
    fireEvent.change(within(access).getByLabelText("Allowed addresses"), { target: { value: "192.0.2.10\n127.0.0.0/8" } });
    expect(within(access).queryByText(/is not in the list/)).toBeNull();
    expect(within(access).queryByRole("button", { name: /Allow my address/ })).toBeNull();
  });
});
