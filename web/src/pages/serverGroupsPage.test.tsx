// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import type { ServerGroup } from "../api/serverGroups";
import { getState } from "../api/store";
import { canOpen } from "../lib/roles";
import { fixture, reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

/**
 * The sample data has the group Europe with web-1, web-2 and web-3, and the reserved group
 * United States with no servers. web-3 does not accept new websites.
 */
const groups = () => fixture<{ data: ServerGroup[] }>("administrator", "GET /server-groups").body.data;
const group = (name: string) => groups().find((g) => g.name === name)!;
const server = (name: string) => getState().servers.find((s) => s.name === name)!;

/** Signs in, lets the test give its answers, and opens the page. */
async function open(path: string | (() => string), answers: (api: PanelApi) => void = () => {}): Promise<PanelApi> {
  const api = await signedIn("administrator");
  answers(api);
  render(<MemoryRouter initialEntries={[typeof path === "string" ? path : path()]}><App /></MemoryRouter>);
  return api;
}

/** The answer of the API to a new join token. */
const joinToken = (token: string) => ({ token, expiresAt: "2026-11-15T10:00:00+00:00", command: "", installUrl: "https://example.com/install.sh", panelCaSha256: null });
const groupOf = (body: unknown) => (body as { serverGroupId: string | null }).serverGroupId;

const row = (name: string) => within(screen.getByRole("main")).getByText(name, { selector: "strong" }).closest("tr")!;
const change = (api: PanelApi, method: string, path: string) => api.changes.find((c) => c.method === method && c.path === path);

describe("the server groups page", () => {
  it("shows each group with its policy, its servers and its plans", async () => {
    await open("/server-groups");
    expect(await screen.findByRole("heading", { level: 1, name: "Server groups" })).toBeTruthy();
    const europe = await waitFor(() => row("Europe"));
    expect(europe.textContent).toContain("Fewest websites");
    expect(europe.textContent).toContain("3 servers");
    expect(europe.textContent).toContain("web-3 (no new websites)");
    expect(within(europe).getByRole("link", { name: "web-1" }).getAttribute("href")).toBe(`/servers/${server("web-1").id}`);
    // A group with servers stays.
    expect((within(europe).getByRole("button", { name: /^Remove/ }) as HTMLButtonElement).disabled).toBe(true);
    const us = row("United States");
    expect(us.textContent).toContain("Reserved");
    expect(us.textContent).toContain("Least load");
    expect(us.textContent).toContain("0 servers");
    // mail-1 has no web role, so it gets no websites.
    expect(screen.getByText("Each server with the web role is in a group.")).toBeTruthy();
    expect((screen.getByLabelText("Policy for the plans with no group") as HTMLSelectElement).value).toBe("fewest-websites");
  });

  it("is in the menu of the administrator only", async () => {
    await open("/server-groups");
    const nav = screen.getByRole("navigation", { name: "Main" });
    expect(within(nav).getByRole("link", { name: "Server groups" }).getAttribute("href")).toBe("/server-groups");
    expect(canOpen("administrator", "/server-groups")).toBe(true);
    expect(canOpen("reseller", "/server-groups")).toBe(false);
    expect(canOpen("owner", "/server-groups")).toBe(false);
  });

  it("changes the default policy", async () => {
    const api = await open("/server-groups");
    api.on("PUT /server-groups/placement", (body) => body);
    const select = await screen.findByLabelText("Policy for the plans with no group");
    await waitFor(() => expect((select as HTMLSelectElement).disabled).toBe(false));
    fireEvent.change(select, { target: { value: "least-load" } });
    await waitFor(() => expect(change(api, "PUT", "/server-groups/placement")).toBeTruthy());
    expect(change(api, "PUT", "/server-groups/placement")!.body).toEqual({ policy: "least-load" });
    await waitFor(() => expect((select as HTMLSelectElement).value).toBe("least-load"));
    expect(screen.getByText(/lowest CPU or memory use in the last 30 minutes/)).toBeTruthy();
  });

  it("makes a new group", async () => {
    const api = await open("/server-groups");
    api.on("POST /server-groups", (body) => [201, { id: "g-new", servers: 0, plans: 0, createdAt: null, ...(body as object) }]);
    await waitFor(() => row("Europe"));
    fireEvent.click(screen.getByRole("button", { name: "New group" }));
    const dialog = screen.getByRole("dialog", { name: "New server group" });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "  Asia " } });
    fireEvent.change(within(dialog).getByLabelText("Description"), { target: { value: "The servers in Singapore" } });
    fireEvent.click(within(dialog).getByRole("radio", { name: /Random/ }));
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Reserved/ }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Save group" }));
    await waitFor(() => expect(change(api, "POST", "/server-groups")).toBeTruthy());
    expect(change(api, "POST", "/server-groups")!.body).toEqual({ name: "Asia", description: "The servers in Singapore", placement: "random", reserved: true });
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("shows the error of the API in the dialog", async () => {
    const api = await open("/server-groups");
    api.on("POST /server-groups", () => [422, { message: "The name has already been taken.", errors: { name: ["The name has already been taken."] } }]);
    await waitFor(() => row("Europe"));
    fireEvent.click(screen.getByRole("button", { name: "New group" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Europe" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save group" }));
    expect(await within(dialog).findByText("The name has already been taken.")).toBeTruthy();
  });

  it("changes and removes a group", async () => {
    const api = await open("/server-groups");
    const us = group("United States");
    api.on("PATCH /server-groups/*", (body) => ({ ...us, ...(body as object) }));
    api.on("DELETE /server-groups/*", () => [204, null]);
    await waitFor(() => row("United States"));
    fireEvent.click(within(row("United States")).getByRole("button", { name: /^Edit/ }));
    const dialog = screen.getByRole("dialog", { name: "Edit United States" });
    expect((within(dialog).getByRole("radio", { name: /Least load/ }) as HTMLInputElement).checked).toBe(true);
    expect((within(dialog).getByRole("checkbox", { name: /Reserved/ }) as HTMLInputElement).checked).toBe(true);
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Reserved/ }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Save group" }));
    await waitFor(() => expect(change(api, "PATCH", `/server-groups/${us.id}`)).toBeTruthy());
    expect(change(api, "PATCH", `/server-groups/${us.id}`)!.body).toMatchObject({ name: "United States", placement: "least-load", reserved: false });

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    fireEvent.click(within(row("United States")).getByRole("button", { name: /^Remove/ }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Remove group" }));
    await waitFor(() => expect(change(api, "DELETE", `/server-groups/${us.id}`)).toBeTruthy());
  });
});

describe("the server group of a server", () => {
  it("shows the group and the servers that accept no new websites in the list", async () => {
    await open("/servers");
    const table = await screen.findByRole("table");
    const web3 = within(table).getByRole("link", { name: "web-3" }).closest("tr")!;
    await waitFor(() => expect(web3.textContent).toContain("Group Europe"));
    expect(web3.textContent).toContain("No new websites");
    const web2 = within(table).getByRole("link", { name: "web-2" }).closest("tr")!;
    expect(web2.textContent).not.toContain("No new websites");
  });

  it("sets the group and the switch on the page of the server", async () => {
    const api = await open(() => `/servers/${server("web-2").id}`, (a) => a.on("PATCH /servers/*", (body) => ({ ...(body as object), job: null })));
    const select = await screen.findByLabelText("Server group");
    await waitFor(() => expect((select as HTMLSelectElement).value).toBe(group("Europe").id));
    fireEvent.change(select, { target: { value: group("United States").id } });
    await waitFor(() => expect(change(api, "PATCH", `/servers/${server("web-2").id}`)).toBeTruthy());
    expect(change(api, "PATCH", `/servers/${server("web-2").id}`)!.body).toEqual({ serverGroupId: group("United States").id });

    const toggle = screen.getByRole("switch", { name: "Accept new websites" });
    expect(toggle.getAttribute("aria-checked")).toBe("true");
    fireEvent.click(toggle);
    await waitFor(() => expect(api.changes.filter((c) => c.method === "PATCH")).toHaveLength(2));
    expect(api.changes.filter((c) => c.method === "PATCH")[1].body).toEqual({ acceptsWebsites: false });
  });

  it("gives the token of a new server its group and its location", async () => {
    let n = 0;
    const api = await open("/servers?add=1", (a) => a.on("POST /servers/join-tokens", () => [201, { token: `cfj_${++n}`, expiresAt: "2026-11-15T10:00:00+00:00", command: "", installUrl: "https://example.com/install.sh", panelCaSha256: null }]));
    const dialog = await screen.findByRole("dialog", { name: "Add server" });
    await waitFor(() => expect(within(dialog).getByLabelText("Join command")).toBeTruthy());
    expect(api.changes.filter((c) => c.path === "/servers/join-tokens")[0].body).toEqual({ serverGroupId: null, location: "" });

    const select = within(dialog).getByLabelText("Server group");
    await waitFor(() => expect(within(select).getByRole("option", { name: "Europe" })).toBeTruthy());
    fireEvent.change(select, { target: { value: group("Europe").id } });
    const location = within(dialog).getByLabelText("Location");
    fireEvent.change(location, { target: { value: "Frankfurt" } });
    fireEvent.blur(location);
    await waitFor(() => expect(api.changes.filter((c) => c.path === "/servers/join-tokens")).toHaveLength(3));
    expect(api.changes.filter((c) => c.path === "/servers/join-tokens")[2].body).toEqual({ serverGroupId: group("Europe").id, location: "Frankfurt" });
    expect(await within(dialog).findByText("The new server gets the server group Europe and the location Frankfurt.")).toBeTruthy();
    expect(within(dialog).getByLabelText("Join command").textContent).toContain("--join cfj_3");
  });

  it("shows no command when the panel could not make the token of the new group", async () => {
    const message = "The selected server group id is invalid.";
    await open("/servers?add=1", (a) => a.on("POST /servers/join-tokens", (body) => groupOf(body)
      ? [422, { message, errors: { serverGroupId: [message] } }]
      : [201, joinToken("cfj_first")]));
    const dialog = await screen.findByRole("dialog", { name: "Add server" });
    await waitFor(() => expect(within(dialog).getByLabelText("Join command").textContent).toContain("--join cfj_first"));

    const select = within(dialog).getByLabelText("Server group");
    await waitFor(() => expect(within(select).getByRole("option", { name: "Europe" })).toBeTruthy());
    fireEvent.change(select, { target: { value: group("Europe").id } });
    expect(await within(dialog).findByText(message)).toBeTruthy();
    // The token with no group must not stay next to the text of the group.
    expect(within(dialog).getByText("The panel could not make a token.")).toBeTruthy();
    expect(within(dialog).queryByLabelText("Join command")).toBeNull();
    expect(within(dialog).queryByText(/The new server gets/)).toBeNull();
  });

  it("shows the token of the last request when the answers come in a different order", async () => {
    let release = () => {};
    const late = new Promise<void>((resolve) => { release = resolve; });
    await open("/servers?add=1", (a) => {
      a.on("POST /servers/join-tokens", (body) => [201, joinToken(`cfj_${groupOf(body) ?? "none"}`)]);
      // The answer for the group Europe comes after the answer for the group United States.
      const fetch = globalThis.fetch;
      vi.stubGlobal("fetch", async (url: string, init?: RequestInit) => {
        const answer = await fetch(url, init);
        if (typeof init?.body === "string" && init.body.includes(group("Europe").id)) await late;
        return answer;
      });
    });
    const dialog = await screen.findByRole("dialog", { name: "Add server" });
    await waitFor(() => expect(within(dialog).getByLabelText("Join command").textContent).toContain("--join cfj_none"));

    const select = within(dialog).getByLabelText("Server group");
    await waitFor(() => expect(within(select).getByRole("option", { name: "Europe" })).toBeTruthy());
    fireEvent.change(select, { target: { value: group("Europe").id } });
    fireEvent.change(select, { target: { value: group("United States").id } });
    await waitFor(() => expect(within(dialog).getByLabelText("Join command").textContent).toContain(`--join cfj_${group("United States").id}`));
    await act(async () => {
      release();
      await new Promise((resolve) => setTimeout(resolve, 20));
    });
    expect(within(dialog).getByLabelText("Join command").textContent).toContain(`--join cfj_${group("United States").id}`);
    expect(within(dialog).getByText("The new server gets the server group United States.")).toBeTruthy();
  });
});

describe("the server of a new website", () => {
  it("is automatic by default, so that the panel uses the server group and the policy of the plan", async () => {
    const api = await open("/websites/new");
    api.on("POST /websites", () => [422, { message: "x", errors: { name: ["Stop here."] } }]);
    const select = await screen.findByLabelText("Server");
    expect((select as HTMLSelectElement).value).toBe("");
    expect(within(select).getAllByRole("option")[0].textContent).toBe("Automatic: the server group and the policy of the plan");
    await waitFor(() => expect(within(select).getByRole("option", { name: /^web-3 / }).textContent).toContain("· Group Europe · No new websites"));
    expect(within(select).getByRole("option", { name: /^web-2 / }).textContent).not.toContain("No new websites");

    fireEvent.change(screen.getByLabelText("Primary domain"), { target: { value: "new.example.com" } });
    fireEvent.click(screen.getByRole("button", { name: "Create website" }));
    await waitFor(() => expect(change(api, "POST", "/websites")).toBeTruthy());
    expect(change(api, "POST", "/websites")!.body).not.toHaveProperty("serverId");

    // An administrator can still select a server.
    fireEvent.change(select, { target: { value: server("web-3").id } });
    fireEvent.click(screen.getByRole("button", { name: "Create website" }));
    await waitFor(() => expect(api.changes.filter((c) => c.method === "POST" && c.path === "/websites")).toHaveLength(2));
    expect(api.changes.filter((c) => c.method === "POST" && c.path === "/websites")[1].body).toMatchObject({ serverId: server("web-3").id });
  });
});

describe("the server group of a plan", () => {
  it("saves the group of the plan", async () => {
    const api = await open("/plans");
    const starter = getState().plans.find((p) => p.name === "Starter")!;
    api.on("PATCH /plans/*", () => ({ plan: starter }));
    fireEvent.click(within(within(screen.getByRole("main")).getByText("Starter").closest("tr")!).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    const select = within(dialog).getByLabelText("Server group");
    expect((select as HTMLSelectElement).value).toBe("");
    await waitFor(() => expect(within(select).getByRole("option", { name: "United States (reserved)" })).toBeTruthy());
    fireEvent.change(select, { target: { value: group("United States").id } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PATCH")).toBe(true));
    expect((api.changes.find((c) => c.method === "PATCH")!.body as { serverGroupId: unknown }).serverGroupId).toBe(group("United States").id);
  });

  it("shows an error of the group once, under the field", async () => {
    const api = await open("/plans");
    const message = "The selected server group id is invalid.";
    api.on("PATCH /plans/*", () => [422, { message, errors: { serverGroupId: [message] } }]);
    fireEvent.click(within(within(screen.getByRole("main")).getByText("Starter").closest("tr")!).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    expect(await within(dialog).findByText(message)).toBeTruthy();
    expect(within(dialog).getAllByText(message)).toHaveLength(1);
    expect(within(dialog).queryByRole("alert")).toBeNull();
  });
});
