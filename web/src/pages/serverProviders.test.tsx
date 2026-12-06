// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { ServerProvider, ServerProviderAccount } from "../api/serverProviders";
import { canOpen } from "../lib/roles";
import { fixture, reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

type Accounts = { data: ServerProviderAccount[]; providers: ServerProvider[] };

/** The sample data has the account "Hetzner production" of the plugin "Hetzner Cloud servers", with two servers. */
const accounts = () => fixture<Accounts>("administrator", "GET /server-provider-accounts").body;
const hetzner = () => accounts().data[0];

async function open(path: string, answers: (api: PanelApi) => void = () => {}): Promise<PanelApi> {
  const api = await signedIn("administrator");
  answers(api);
  render(<MemoryRouter initialEntries={[path]}><App /></MemoryRouter>);
  return api;
}

const change = (api: PanelApi, method: string, path: string) => api.changes.find((c) => c.method === method && c.path === path);
const row = (name: string) => within(screen.getByRole("main")).getByText(name, { selector: ".cell-title" }).closest("tr")!;
const menuAction = async (account: string, action: string) => {
  fireEvent.click(within(row(account)).getByRole("button", { name: `Actions for the account ${account}` }));
  fireEvent.click(await screen.findByRole("menuitem", { name: action }));
};

describe("the server providers page", () => {
  it("is in the Platform menu after Server groups, for the administrators only", async () => {
    await open("/server-providers");
    expect(await screen.findByRole("heading", { level: 1, name: "Server providers" })).toBeTruthy();
    const links = within(screen.getByRole("navigation", { name: "Main" })).getAllByRole("link").map((a) => a.textContent?.trim());
    expect(links.indexOf("Server providers")).toBe(links.indexOf("Server groups") + 1);
    expect(canOpen("administrator", "/server-providers")).toBe(true);
    expect(canOpen("reseller", "/server-providers")).toBe(false);
    expect(canOpen("owner", "/server-providers")).toBe(false);
    // A member of the team opens it with the scope of the servers. The path is not under /servers.
    expect(canOpen("administrator", "/server-providers", ["servers:read"])).toBe(true);
    expect(canOpen("administrator", "/server-providers", ["websites:write"])).toBe(false);
  });

  it("shows the accounts with their provider, servers and last check", async () => {
    await open("/server-providers");
    const hetznerRow = await waitFor(() => row("Hetzner production"));
    const cells = within(hetznerRow).getAllByRole("cell").map((c) => c.textContent);
    expect(cells.slice(0, 3)).toEqual(["Hetzner production", "Hetzner", "2"]);
    expect(cells[3]).toMatch(/ago|last/);
    expect(screen.getByText(/never shows a secret again. The servers that you create cost money/)).toBeTruthy();
    expect(screen.getByRole("button", { name: "Add account" })).toBeTruthy();
  });

  it("adds an account with the fields of the provider", async () => {
    const api = await open("/server-providers", (a) => a.on("POST /server-provider-accounts", (body) => [201, { ...hetzner(), id: "acc-new", servers: 0, ...(body as object) }]));
    await waitFor(() => row("Hetzner production"));
    fireEvent.click(screen.getByRole("button", { name: "Add account" }));
    const dialog = screen.getByRole("dialog", { name: "Add a server provider account" });
    expect((within(dialog).getByLabelText("Provider") as HTMLSelectElement).selectedOptions[0].textContent).toBe("Hetzner (Hetzner Cloud servers)");
    expect((within(dialog).getByLabelText("API token") as HTMLInputElement).type).toBe("password");
    expect((within(dialog).getByLabelText("Project ID (optional)") as HTMLInputElement).type).toBe("text");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: " Hetzner staging " } });
    fireEvent.change(within(dialog).getByLabelText("API token"), { target: { value: "tok-123" } });
    fireEvent.change(within(dialog).getByLabelText("Project ID (optional)"), { target: { value: "7654321" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add account" }));
    await waitFor(() => expect(change(api, "POST", "/server-provider-accounts")).toBeTruthy());
    expect(change(api, "POST", "/server-provider-accounts")!.body).toEqual({
      name: "Hetzner staging",
      pluginId: hetzner().pluginId,
      provider: "hetzner",
      credentials: { apiToken: "tok-123", projectId: "7654321" },
    });
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("shows the error of the plugin under the credentials", async () => {
    const message = "Hetzner refused the API token. Make a token with the permission Read & Write in the project of the new servers.";
    await open("/server-providers", (a) => a.on("POST /server-provider-accounts", () => [422, { message, errors: { credentials: [message] } }]));
    await waitFor(() => row("Hetzner production"));
    fireEvent.click(screen.getByRole("button", { name: "Add account" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Bad" } });
    fireEvent.change(within(dialog).getByLabelText("API token"), { target: { value: "wrong" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add account" }));
    // Once, under the last field of the credentials, and not again in a banner.
    expect(await within(dialog).findByText(message)).toBeTruthy();
    expect(within(dialog).getAllByText(message)).toHaveLength(1);
    expect(within(dialog).getByLabelText("Project ID (optional)").getAttribute("aria-invalid")).toBe("true");
    expect(screen.getByRole("dialog")).toBeTruthy();
  });

  it("sends the credentials only when they change", async () => {
    const api = await open("/server-providers", (a) => a.on("PATCH /server-provider-accounts/*", (body) => ({ ...hetzner(), ...(body as object) })));
    await waitFor(() => row("Hetzner production"));
    await menuAction("Hetzner production", "Change");
    let dialog = screen.getByRole("dialog", { name: "Change the account Hetzner production" });
    // The provider of an account does not change. A secret field is empty.
    expect(within(dialog).queryByLabelText("Provider")).toBeNull();
    expect((within(dialog).getByLabelText("API token") as HTMLInputElement).value).toBe("");
    expect(within(dialog).getByText(/Leave it empty to keep the current value/)).toBeTruthy();
    expect((within(dialog).getByLabelText("Project ID (optional)") as HTMLInputElement).value).toBe("1234567");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Hetzner main" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    const patches = () => api.changes.filter((c) => c.method === "PATCH");
    await waitFor(() => expect(patches()).toHaveLength(1));
    expect(patches()[0]).toEqual({ method: "PATCH", path: `/server-provider-accounts/${hetzner().id}`, body: { name: "Hetzner main" } });
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());

    await menuAction("Hetzner production", "Change");
    dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("API token"), { target: { value: "tok-new" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(patches()).toHaveLength(2));
    expect(patches()[1].body).toEqual({ name: "Hetzner production", credentials: { apiToken: "tok-new", projectId: "1234567" } });
  });

  it("keeps an account that servers of the panel use", async () => {
    await open("/server-providers");
    await waitFor(() => row("Hetzner production"));
    await menuAction("Hetzner production", "Remove");
    const dialog = screen.getByRole("dialog", { name: "Remove the account Hetzner production?" });
    expect(within(dialog).getByText("2 servers that the panel made use this account. Remove the servers from the panel first.")).toBeTruthy();
    expect((within(dialog).getByRole("button", { name: "Remove account" }) as HTMLButtonElement).disabled).toBe(true);
  });

  it("removes an account with no servers", async () => {
    const api = await open("/server-providers", (a) => {
      a.change<Accounts>("/server-provider-accounts", (body) => { body.data[0].servers = 0; });
      a.on("DELETE /server-provider-accounts/*", () => [204, null]);
    });
    await waitFor(() => row("Hetzner production"));
    await menuAction("Hetzner production", "Remove");
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText("The panel forgets the credentials of the account. The servers at Hetzner do not change.")).toBeTruthy();
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove account" }));
    await waitFor(() => expect(change(api, "DELETE", `/server-provider-accounts/${hetzner().id}`)).toBeTruthy());
  });

  it("shows an account of a plugin that is off, with no change", async () => {
    await open("/server-providers", (a) => a.change<Accounts>("/server-provider-accounts", (body) => { body.data[0].available = false; body.providers = []; }));
    const hetznerRow = await waitFor(() => row("Hetzner production"));
    expect(within(hetznerRow).getByText("Plugin off")).toBeTruthy();
    fireEvent.click(within(hetznerRow).getByRole("button", { name: "Actions for the account Hetzner production" }));
    expect(screen.queryByRole("menuitem", { name: "Change" })).toBeNull();
    expect(screen.getByRole("menuitem", { name: "Remove" })).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Add account" })).toBeNull();
  });

  it("tells how to get a provider when no plugin offers one", async () => {
    await open("/server-providers", (a) => a.change<Accounts>("/server-provider-accounts", (body) => { body.data = []; body.providers = []; }));
    expect(await screen.findByRole("heading", { name: "No server provider" })).toBeTruthy();
    expect(within(screen.getByRole("main")).getByRole("link", { name: "Plugins" }).getAttribute("href")).toBe("/plugins");
    expect(screen.queryByRole("button", { name: "Add account" })).toBeNull();
  });

  it("asks for an account when a plugin offers a provider", async () => {
    await open("/server-providers", (a) => a.change<Accounts>("/server-provider-accounts", (body) => { body.data = []; }));
    expect(await screen.findByRole("heading", { name: "No accounts" })).toBeTruthy();
    expect(screen.getByText("Add an account to create servers at Hetzner.")).toBeTruthy();
  });
});

describe("a panel at localhost", () => {
  it("cannot create a server at a provider, because the new server cannot connect to it", async () => {
    await open("/servers?create=1", (a) => {
      a.on("GET /server-provider-accounts/*/catalogue", () => ({ currency: "EUR", locations: [{ id: "fsn1", name: "Falkenstein", country: "DE" }], serverTypes: [{ id: "cx22", name: "CX22", cpus: 2, memoryBytes: 4 * 1024 ** 3, diskBytes: 40 * 1024 ** 3, architecture: "x86-64", locations: ["fsn1"], prices: [] }], images: [{ id: "debian-13", name: "Debian 13", os: "debian-13", architectures: ["x86-64"] }], sshKeys: [] }));
    });
    const dialog = await screen.findByRole("dialog", { name: "Create a server at a provider" });
    expect(within(dialog).getByText(/A different server cannot connect to/)).toBeTruthy();
    await within(dialog).findByLabelText("Server type");
    expect((screen.getByRole("button", { name: "Create server" }) as HTMLButtonElement).disabled).toBe(true);
  });
});
