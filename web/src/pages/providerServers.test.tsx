// @vitest-environment jsdom
// A new server must reach the panel, so the dialog needs a panel name that is not localhost.
// @vitest-environment-options {"url": "https://panel.example.com/"}
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { ServerGroup } from "../api/serverGroups";
import type { ProviderServer, ServerCatalogue, ServerProviderAccount } from "../api/serverProviders";
import { getState } from "../api/store";
import { fixture, reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

const GB = 1024 ** 3;
const MINUTE = 60_000;

/**
 * The sample data has the account "Hetzner production" with two servers: web-4 waits to join
 * (nbg1, CX32, Debian 13), and web-5 did not join in 60 minutes (fsn1, CAX21, Ubuntu 26.04).
 */
const sample = () => fixture<{ data: ProviderServer[] }>("administrator", "GET /provider-servers").body.data;
const web4 = () => sample().find((s) => s.name === "web-4")!;
const web5 = () => sample().find((s) => s.name === "web-5")!;
const account = () => fixture<{ data: ServerProviderAccount[] }>("administrator", "GET /server-provider-accounts").body.data[0];
const europe = () => fixture<{ data: ServerGroup[] }>("administrator", "GET /server-groups").body.data.find((g) => g.name === "Europe")!;
const server = (name: string) => getState().servers.find((s) => s.name === name)!;

/** The catalogue as the API gives it, after its filters. Ubuntu has no ARM64 image here. */
const type = (id: string, cpus: number, memory: number, disk: number, architecture: "x86-64" | "arm64", locations: string[], monthly: number) => ({
  id, name: id.toUpperCase(), cpus, memoryBytes: memory * GB, diskBytes: disk * GB, architecture, locations,
  prices: locations.map((location) => ({ location, monthly, hourly: null })),
});
const CATALOGUE: ServerCatalogue = {
  currency: "EUR",
  locations: [
    { id: "fsn1", name: "Falkenstein", country: "DE" },
    { id: "nbg1", name: "Nuremberg", country: "DE" },
    { id: "hel1", name: "Helsinki", country: "FI" },
  ],
  serverTypes: [
    type("cx22", 2, 4, 40, "x86-64", ["fsn1", "nbg1", "hel1"], 3.79),
    type("cax21", 4, 8, 80, "arm64", ["fsn1", "hel1"], 6.49),
    type("cx32", 4, 8, 80, "x86-64", ["fsn1", "nbg1", "hel1"], 6.8),
  ],
  images: [
    { id: "debian-13", name: "Debian 13", os: "debian-13", architectures: ["x86-64", "arm64"] },
    // An image that install.sh does not support never shows, also when an API gives it.
    { id: "debian-12", name: "Debian 12", os: "debian-12" as "debian-13", architectures: ["x86-64", "arm64"] },
    { id: "ubuntu-26.04", name: "Ubuntu 26.04 LTS", os: "ubuntu-26.04", architectures: ["x86-64"] },
  ],
  sshKeys: [
    { id: "4711001", name: "Admin laptop", fingerprint: "b7:2f:4e:91" },
    { id: "4711002", name: "Operations", fingerprint: null },
  ],
};

/** A server at a provider, as the API gives it. */
const providerServer = (over: Partial<ProviderServer>): ProviderServer => ({ ...web4(), id: "ps-new", name: "web-6", error: null, ...over });

async function open(path: string | (() => string), answers: (api: PanelApi) => void = () => {}): Promise<PanelApi> {
  const api = await signedIn("administrator");
  answers(api);
  render(<MemoryRouter initialEntries={[typeof path === "string" ? path : path()]}><App /></MemoryRouter>);
  return api;
}

/** Answers the catalogue requests, and counts them with and without "fresh". */
function catalogue(api: PanelApi, answer: (fresh: boolean) => unknown = () => CATALOGUE) {
  const calls: boolean[] = [];
  api.on("GET /server-provider-accounts/*/catalogue", () => { calls.push(false); return answer(false); });
  api.on("GET /server-provider-accounts/*/catalogue?fresh=1", () => { calls.push(true); return answer(true); });
  return calls;
}

const card = () => screen.getByRole("heading", { name: "New servers at providers" }).closest("section")!;
const row = (name: string) => within(card()).getByText(name, { selector: ".cell-title" }).closest("tr")!;
const change = (api: PanelApi, method: string, path: string) => api.changes.find((c) => c.method === method && c.path === path);
/**
 * Shows the tab again until the card asks for the list again. The card adds its listener in an
 * effect after the render, so a single event can come before the listener.
 */
async function showAgain(count: () => number) {
  const before = count();
  await waitFor(() => {
    document.dispatchEvent(new Event("visibilitychange"));
    expect(count()).toBeGreaterThan(before);
  });
}
const options = (select: HTMLElement) => [...(select as HTMLSelectElement).options].map((o) => o.textContent);
const select = (dialog: HTMLElement, label: string, value: string) => fireEvent.change(within(dialog).getByLabelText(label), { target: { value } });

describe("the new servers at providers on the Servers page", () => {
  it("shows a server that waits to join, and a server that did not join", async () => {
    await open("/servers");
    const waitingRow = await waitFor(() => row("web-4"));
    expect(within(waitingRow).getByText("Creating at Hetzner").className).toContain("status-info");
    expect(waitingRow.textContent).toContain("CX32 · Debian 13");
    expect(waitingRow.textContent).toContain("Hetzner production");
    expect(waitingRow.textContent).toContain("Nuremberg");
    expect(within(waitingRow).getByText("The server installs Cloudfactory.")).toBeTruthy();
    expect(within(waitingRow).getByText(/^The join token expires /)).toBeTruthy();
    expect(within(waitingRow).getByText("203.0.113.44")).toBeTruthy();
    expect((within(waitingRow).getByRole("button", { name: /^Remove/ }) as HTMLButtonElement).disabled).toBe(false);

    const failedRow = row("web-5");
    expect(within(failedRow).getByText("Did not join").className).toContain("status-danger");
    expect(failedRow.textContent).toContain("Web, database");
    expect(within(failedRow).getByText(web5().error!).className).toContain("text-danger");
    const consoleLink = within(failedRow).getByRole("link", { name: "Open the console of Hetzner" });
    expect(consoleLink.getAttribute("href")).toBe(web5().consoleUrl);
    expect(consoleLink.getAttribute("target")).toBe("_blank");
    expect(consoleLink.getAttribute("rel")).toBe("noopener noreferrer");
    expect(within(card()).getByText(/A server that did not join still runs at its provider/)).toBeTruthy();
    // The servers that did not join are not in the list of the servers of the panel.
    expect(within(screen.getByRole("heading", { name: "All servers" }).closest("section")!).queryByText("web-4")).toBeNull();
  });

  it("is not there when no server waits or failed", async () => {
    await open("/servers", (a) => a.change<{ data: ProviderServer[] }>("/provider-servers", (body) => { body.data = body.data.map((s) => ({ ...s, state: "joined", serverId: server("web-2").id })); }));
    expect(await screen.findByRole("heading", { name: "All servers" })).toBeTruthy();
    await new Promise((r) => setTimeout(r, 50));
    expect(screen.queryByRole("heading", { name: "New servers at providers" })).toBeNull();
  });

  it("cannot remove a server while the provider has not answered", async () => {
    await open("/servers", (a) => a.change<{ data: ProviderServer[] }>("/provider-servers", (body) => {
      const warning = "The plugin of Hetzner did not answer. The panel asks Hetzner for the server again in one minute.";
      body.data.unshift(
        providerServer({ id: "ps-young", name: "web-6", state: "creating", providerId: null, providerState: null, addresses: [], error: warning, createdAt: new Date(Date.now() - MINUTE).toISOString() }),
        providerServer({ id: "ps-old", name: "web-7", state: "creating", providerId: null, providerState: null, addresses: [], createdAt: new Date(Date.now() - 10 * MINUTE).toISOString() }),
      );
    }));
    const young = await waitFor(() => row("web-6"));
    expect(within(young).getByText("Hetzner makes the server.")).toBeTruthy();
    expect(within(young).getByText(/^The plugin of Hetzner did not answer/).className).toContain("text-warning");
    expect((within(young).getByRole("button", { name: /^Remove/ }) as HTMLButtonElement).disabled).toBe(true);
    expect(within(young).getByText("Hetzner has not answered yet. Wait a few minutes.")).toBeTruthy();
    // After 5 minutes, the panel looks for the server by its reference, so it can remove it.
    expect((within(row("web-7")).getByRole("button", { name: /^Remove/ }) as HTMLButtonElement).disabled).toBe(false);
  });

  it("removes a server that did not join, and deletes it at the provider by default", async () => {
    const api = await open("/servers", (a) => a.on("DELETE /provider-servers/*", () => {
      a.change<{ data: ProviderServer[] }>("/provider-servers", (body) => { body.data = body.data.filter((s) => s.name !== "web-5"); });
      return [204, null];
    }));
    fireEvent.click(within(await waitFor(() => row("web-5"))).getByRole("button", { name: /^Remove/ }));
    const dialog = screen.getByRole("dialog", { name: "Remove web-5?" });
    const also = within(dialog).getByRole("checkbox", { name: "Also delete the server at Hetzner" }) as HTMLInputElement;
    expect(also.checked).toBe(true);
    expect(within(dialog).getByText("Hetzner deletes the server and its disks. You cannot undo this.")).toBeTruthy();
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove server" }));
    await waitFor(() => expect(change(api, "DELETE", `/provider-servers/${web5().id}?atProvider=1`)).toBeTruthy());
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    await waitFor(() => expect(within(card()).queryByText("web-5")).toBeNull());
  });

  it("removes a server from the panel only, and keeps the error of the API in the dialog", async () => {
    let calls = 0;
    const api = await open("/servers", (a) => a.on("DELETE /provider-servers/*", () => {
      calls++;
      return calls === 1
        ? [422, { message: "The panel waits for the answer of Hetzner. Try again in a few minutes.", errors: { server: ["The panel waits for the answer of Hetzner. Try again in a few minutes."] } }]
        : [204, null];
    }));
    fireEvent.click(within(await waitFor(() => row("web-4"))).getByRole("button", { name: /^Remove/ }));
    const dialog = screen.getByRole("dialog", { name: "Remove web-4?" });
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "Also delete the server at Hetzner" }));
    expect(within(dialog).getByText(/The server continues to run at Hetzner, and Hetzner continues to charge for it. Its join token stops working/)).toBeTruthy();
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove server" }));
    expect(await within(dialog).findByText("The panel waits for the answer of Hetzner. Try again in a few minutes.")).toBeTruthy();
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove server" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.filter((c) => c.method === "DELETE").map((c) => c.path)).toEqual([`/provider-servers/${web4().id}`, `/provider-servers/${web4().id}`]);
  });

  it("cannot delete a server at the provider while the plugin is off", async () => {
    await open("/servers", (a) => a.change<{ data: ProviderServer[] }>("/provider-servers", (body) => { body.data.forEach((s) => { s.available = false; }); }));
    fireEvent.click(within(await waitFor(() => row("web-5"))).getByRole("button", { name: /^Remove/ }));
    const dialog = screen.getByRole("dialog");
    const also = within(dialog).getByRole("checkbox", { name: "Also delete the server at Hetzner" }) as HTMLInputElement;
    expect(also.checked).toBe(false);
    expect(also.disabled).toBe(true);
    expect(within(dialog).getByText("The plugin of this account is off. Delete the server in the console of Hetzner.")).toBeTruthy();
  });

  it("keeps the rows after a failed load, and continues to load", async () => {
    let calls = 0;
    let failing = false;
    await open("/servers", (a) => a.on("GET /provider-servers", () => {
      calls++;
      return failing ? [502, { message: "Bad gateway" }] : fixture("administrator", "GET /provider-servers").body;
    }));
    await waitFor(() => row("web-4"));
    failing = true;
    await showAgain(() => calls);
    expect(await within(card()).findByText("Bad gateway")).toBeTruthy();
    // The servers that wait stay in the card while the panel cannot load the list.
    expect(within(row("web-4")).getByText("Creating at Hetzner")).toBeTruthy();
    failing = false;
    await showAgain(() => calls);
    await waitFor(() => expect(within(card()).queryByText("Bad gateway")).toBeNull());
    expect(within(row("web-4")).getByText("Creating at Hetzner")).toBeTruthy();
  });

  it("loads all servers again when a server joins", async () => {
    let loads = 0;
    let lists = 0;
    let joined = false;
    await open("/servers", (a) => {
      a.on("GET /servers", () => { loads++; return fixture("administrator", "GET /servers").body; });
      a.on("GET /provider-servers", () => {
        lists++;
        const body = structuredClone(fixture<{ data: ProviderServer[] }>("administrator", "GET /provider-servers").body);
        if (joined) Object.assign(body.data.find((x) => x.name === "web-4")!, { state: "joined", serverId: server("web-2").id, joinedAt: new Date().toISOString() });
        return body;
      });
    });
    await waitFor(() => row("web-4"));
    const before = loads;
    // web-4 joins. The card asks again when the tab shows again, and then every 10 seconds.
    joined = true;
    await showAgain(() => lists);
    await waitFor(() => expect(within(card()).queryAllByText("web-4")).toHaveLength(0));
    await waitFor(() => expect(loads).toBeGreaterThan(before));
  });
});

describe("the dialog Create a server at a provider", () => {
  it("shows only the server types of the location and the images of the server type", async () => {
    await open("/servers", (a) => { catalogue(a); });
    fireEvent.click(await screen.findByRole("button", { name: "Create at a provider" }));
    const dialog = screen.getByRole("dialog", { name: "Create a server at a provider" });
    expect(options(await within(dialog).findByLabelText("Account"))).toEqual(["Hetzner production (Hetzner)"]);
    const location = await within(dialog).findByLabelText("Location");
    expect(options(location)).toEqual(["Falkenstein (DE)", "Nuremberg (DE)", "Helsinki (FI)"]);
    expect(options(within(dialog).getByLabelText("Server type"))).toEqual([
      "CX22 · 2 CPUs · 4 GB memory · 40 GB disk · €3.79 a month",
      "CAX21 · 4 CPUs · 8 GB memory · 80 GB disk · ARM64 · €6.49 a month",
      "CX32 · 4 CPUs · 8 GB memory · 80 GB disk · €6.80 a month",
    ]);
    expect(within(dialog).getByText(/The server types that Hetzner offers in Falkenstein/)).toBeTruthy();
    expect(options(within(dialog).getByLabelText("Image"))).toEqual(["Debian 13", "Ubuntu 26.04 LTS"]);

    // Nuremberg has no ARM64 server type.
    select(dialog, "Location", "nbg1");
    expect(options(within(dialog).getByLabelText("Server type"))).toEqual([
      "CX22 · 2 CPUs · 4 GB memory · 40 GB disk · €3.79 a month",
      "CX32 · 4 CPUs · 8 GB memory · 80 GB disk · €6.80 a month",
    ]);
    // Ubuntu has no ARM64 image in this catalogue.
    select(dialog, "Location", "hel1");
    select(dialog, "Server type", "cax21");
    expect(options(within(dialog).getByLabelText("Image"))).toEqual(["Debian 13"]);
    expect(within(dialog).queryByText("Debian 12")).toBeNull();
    expect(within(dialog).getByText(/The price \(€6.49 a month\) is for the server type/)).toBeTruthy();
    expect(within(dialog).getByText(/The token works one time, for 60 minutes/)).toBeTruthy();
    expect(within(dialog).queryByText(/A different server cannot connect/)).toBeNull();
  });

  it("says when the server type has no image that Cloudfactory supports", async () => {
    await open("/servers?create=1", (a) => { catalogue(a, () => ({ ...CATALOGUE, images: CATALOGUE.images.filter((i) => i.id === "ubuntu-26.04") })); });
    const dialog = await screen.findByRole("dialog");
    await within(dialog).findByLabelText("Server type");
    select(dialog, "Server type", "cax21");
    expect(within(dialog).getByText("Hetzner has no Debian 13 or Ubuntu 26.04 LTS image for this server type. Select a different server type.")).toBeTruthy();
    expect((screen.getByRole("button", { name: "Create server" }) as HTMLButtonElement).disabled).toBe(true);
  });

  it("sends the choices, and shows the new server while it waits to join", async () => {
    const api = await open("/servers", (a) => {
      catalogue(a);
      a.on("POST /provider-servers", (body) => {
        const created = providerServer({ id: "ps-new", name: "web-6", location: "hel1", locationName: "Helsinki", state: "creating", providerId: null, providerState: null, addresses: [], createdAt: new Date().toISOString() });
        a.change<{ data: ProviderServer[] }>("/provider-servers", (list) => { list.data.unshift(created); });
        return [201, { ...created, input: body }];
      });
    });
    fireEvent.click(await screen.findByRole("button", { name: "Create at a provider" }));
    const dialog = screen.getByRole("dialog");
    await within(dialog).findByLabelText("Server type");
    select(dialog, "Location", "hel1");
    select(dialog, "Server type", "cx32");
    select(dialog, "Image", "ubuntu-26.04");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: " Web-6 " } });
    expect((within(dialog).getByRole("checkbox", { name: "Web" }) as HTMLInputElement).checked).toBe(true);
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "Database" }));
    await waitFor(() => expect(options(within(dialog).getByLabelText("Server group"))).toContain("Europe"));
    select(dialog, "Server group", europe().id);
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Operations/ }));
    fireEvent.click(screen.getByRole("button", { name: "Create server" }));

    await waitFor(() => expect(change(api, "POST", "/provider-servers")).toBeTruthy());
    expect(change(api, "POST", "/provider-servers")!.body).toEqual({
      accountId: account().id,
      name: "web-6",
      location: "hel1",
      serverType: "cx32",
      image: "ubuntu-26.04",
      roles: ["web", "database"],
      serverGroupId: europe().id,
      sshKeys: ["4711002"],
    });
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    const created = await waitFor(() => row("web-6"));
    expect(within(created).getByText("Creating at Hetzner")).toBeTruthy();
    expect(within(created).getByText("Hetzner makes the server.")).toBeTruthy();
  });

  it("shows the errors of the fields next to the fields", async () => {
    await open("/servers?create=1", (a) => {
      catalogue(a);
      a.on("POST /provider-servers", () => [422, {
        message: "Correct the errors and try again.",
        errors: {
          name: ["A new server at a provider has this name. Remove it on the page Servers, or use a different name."],
          "sshKeys.0": ["Hetzner has no SSH key \"4711001\"."],
        },
      }]);
    });
    const dialog = await screen.findByRole("dialog");
    await within(dialog).findByLabelText("Server type");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "web-4" } });
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Admin laptop/ }));
    fireEvent.click(screen.getByRole("button", { name: "Create server" }));
    expect(await within(dialog).findByText(/A new server at a provider has this name/)).toBeTruthy();
    expect(within(dialog).getByLabelText("Name").getAttribute("aria-invalid")).toBe("true");
    expect(within(dialog).getByText("Hetzner has no SSH key \"4711001\".")).toBeTruthy();
    // The fields show each message, so no banner repeats them.
    expect(within(dialog).queryByText("Correct the errors and try again.")).toBeNull();
  });

  it("shows the refusal of the provider, and keeps the dialog", async () => {
    const refusal = "Hetzner has no free server of the type cx22 in fsn1 now. Select a different location or server type.";
    await open("/servers?create=1", (a) => {
      catalogue(a);
      a.on("POST /provider-servers", () => [422, { message: refusal, errors: { provider: [refusal] } }]);
    });
    const dialog = await screen.findByRole("dialog");
    await within(dialog).findByLabelText("Server type");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "web-6" } });
    fireEvent.click(screen.getByRole("button", { name: "Create server" }));
    const alert = await within(dialog).findByRole("alert");
    expect(alert.textContent).toBe(refusal);
    expect(screen.getByRole("dialog")).toBeTruthy();
  });

  it("asks the plugin for the catalogue again", async () => {
    let calls: boolean[] = [];
    await open("/servers?create=1", (a) => {
      calls = catalogue(a, (fresh) => (fresh ? CATALOGUE : [422, { message: "The plugin of Hetzner did not answer. Try again later.", errors: { account: ["The plugin of Hetzner did not answer. Try again later."] } }]));
    });
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText("The plugin of Hetzner did not answer. Try again later.")).toBeTruthy();
    expect(within(dialog).queryByLabelText("Server type")).toBeNull();
    expect((screen.getByRole("button", { name: "Create server" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.click(within(dialog).getByRole("button", { name: "Try again" }));
    expect(await within(dialog).findByLabelText("Server type")).toBeTruthy();
    expect(calls).toEqual([false, true]);
  });

  it("sends the administrator to the page Server providers when there is no account", async () => {
    await open("/servers?create=1", (a) => a.change<{ data: ServerProviderAccount[] }>("/server-provider-accounts", (body) => { body.data = []; }));
    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByRole("heading", { name: "No server provider account" })).toBeTruthy();
    expect(within(dialog).getByRole("link", { name: "Server providers" }).getAttribute("href")).toBe("/server-providers");
    expect((screen.getByRole("button", { name: "Create server" }) as HTMLButtonElement).disabled).toBe(true);
  });
});

describe("a server that the panel made at a provider", () => {
  /** mail-1 of the sample data has no websites, so the panel can remove it. */
  const joined = (over: Partial<ProviderServer> = {}) => (api: PanelApi) => api.change<{ data: ProviderServer[] }>("/provider-servers", (body) => {
    body.data.push(providerServer({ id: "ps-mail", name: "mail-1", state: "joined", serverId: server("mail-1").id, providerId: "61822999", joinedAt: new Date(Date.now() - 2 * MINUTE).toISOString(), consoleUrl: "https://console.hetzner.com/projects/1234567/servers/61822999/overview", ...over }));
  });

  it("shows the card Provider on the page of the server", async () => {
    await open(() => `/servers/${server("mail-1").id}`, joined());
    const provider = (await screen.findByRole("heading", { name: "Provider" })).closest("section")!;
    expect(within(provider).getByRole("row", { name: /^Provider/ }).textContent).toBe("ProviderHetznerAccount: Hetzner production");
    expect(within(provider).getByRole("row", { name: /^Server type/ }).textContent).toBe("Server typeCX324 CPUs · 8 GB memory · 80 GB disk · €6.80 a month");
    expect(within(provider).getByRole("row", { name: /^ID at Hetzner/ }).textContent).toBe("ID at Hetzner61822999");
    expect(within(provider).getByText("Joined 2 minutes ago")).toBeTruthy();
    expect(within(provider).getByRole("link", { name: "Open in the console of Hetzner" }).getAttribute("href")).toBe("https://console.hetzner.com/projects/1234567/servers/61822999/overview");
    // The card Remove this server says that the provider can also delete the server.
    const remove = screen.getByRole("heading", { name: "Remove this server" }).closest("section")!;
    expect(remove.textContent).toContain("The panel removes the server and its jobs from its lists. It can also delete the server at Hetzner.");
    expect(remove.textContent).not.toContain("It does not change the server itself.");
  });

  it("has no card Provider for a server that joined with a join command", async () => {
    await open(() => `/servers/${server("mail-1").id}`);
    const remove = (await screen.findByRole("heading", { name: "Remove this server" })).closest("section")!;
    expect(remove.textContent).toContain("The panel removes the server and its jobs from its lists. It does not change the server itself.");
    await new Promise((r) => setTimeout(r, 50));
    expect(screen.queryByRole("heading", { name: "Provider" })).toBeNull();
  });

  it("deletes the server at the provider only when the administrator asks", async () => {
    const api = await open(() => `/servers/${server("mail-1").id}`, (a) => {
      joined()(a);
      a.on("DELETE /servers/*", () => [204, null]);
    });
    await screen.findByRole("heading", { name: "Provider" });
    fireEvent.click(screen.getByRole("button", { name: "Remove server" }));
    const dialog = screen.getByRole("dialog", { name: "Remove mail-1?" });
    const also = within(dialog).getByRole("checkbox", { name: "Also delete the server at Hetzner" }) as HTMLInputElement;
    // Off by default, because nobody can undo it.
    expect(also.checked).toBe(false);
    expect(within(dialog).getByText(/The agent on the server continues to run/)).toBeTruthy();
    fireEvent.click(also);
    expect(dialog.textContent).toContain("Hetzner deletes the server and its disks. You cannot undo this. Then the panel removes mail-1 and its jobs.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove server" }));
    await waitFor(() => expect(change(api, "DELETE", `/servers/${server("mail-1").id}?atProvider=1`)).toBeTruthy());
    await waitFor(() => expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Servers"));
  });

  it("removes the server from the panel only, and shows an error of the provider in the dialog", async () => {
    const message = "Hetzner did not answer: timeout. The server is still in the panel.";
    const api = await open(() => `/servers/${server("mail-1").id}`, (a) => {
      joined()(a);
      a.on("DELETE /servers/*", (_body, path) => (path.endsWith("?atProvider=1") ? [422, { message, errors: { atProvider: [message] } }] : [204, null]));
    });
    await screen.findByRole("heading", { name: "Provider" });
    const id = server("mail-1").id;
    fireEvent.click(screen.getByRole("button", { name: "Remove server" }));
    let dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "Also delete the server at Hetzner" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove server" }));
    expect(await within(dialog).findByText(message)).toBeTruthy();
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));

    fireEvent.click(screen.getByRole("button", { name: "Remove server" }));
    dialog = screen.getByRole("dialog");
    expect(within(dialog).queryByText(message)).toBeNull();
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove server" }));
    await waitFor(() => expect(change(api, "DELETE", `/servers/${id}`)).toBeTruthy());
    expect(api.changes.filter((c) => c.method === "DELETE").map((c) => c.path)).toEqual([`/servers/${id}?atProvider=1`, `/servers/${id}`]);
  });

  it("cannot delete the server at the provider while the plugin is off", async () => {
    await open(() => `/servers/${server("mail-1").id}`, joined({ available: false }));
    await screen.findByRole("heading", { name: "Provider" });
    fireEvent.click(screen.getByRole("button", { name: "Remove server" }));
    const dialog = screen.getByRole("dialog");
    expect((within(dialog).getByRole("checkbox", { name: "Also delete the server at Hetzner" }) as HTMLInputElement).disabled).toBe(true);
    expect(within(dialog).getByText("The plugin of this account is off. Delete the server in the console of Hetzner.")).toBeTruthy();
  });
});
