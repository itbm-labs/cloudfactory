import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState, signIn } from "../api/store";
import type { Role } from "../api/types";
import { EMAIL, panelApi, reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={["/team"]}><App /></MemoryRouter>);
  await screen.findByRole("heading", { name: "Team", level: 1 });
  return api;
}

const row = async (email: string) => (await screen.findByText(email)).closest("tr")!;

describe("the team page", () => {
  it("shows the members and the roles of the account", async () => {
    await open("owner");
    expect(within(await row("finance@acme.example.com")).getByText("Viewer")).toBeTruthy();
    expect(within(await row("owner@example.com")).getByText("You")).toBeTruthy();
    const roles = screen.getByRole("heading", { name: "Team roles" }).closest("section")!;
    expect(within(roles).getAllByRole("rowheader").map((h) => h.textContent)).toEqual(["Manager", "Collaborator", "Viewer"]);
  });

  it("adds a member and shows the temporary password one time", async () => {
    const api = await open("owner");
    api.on("POST /team", () => [201, { id: 99, email: "dev@acme.example.com", teamRole: "collaborator", temporaryPassword: "TempPassword12345678" }]);
    fireEvent.click(screen.getByRole("button", { name: "Add member" }));
    const dialog = screen.getByRole("dialog", { name: "Add member" });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Dev" } });
    fireEvent.change(within(dialog).getByLabelText("Email"), { target: { value: "dev@acme.example.com" } });
    fireEvent.change(within(dialog).getByLabelText("Team role"), { target: { value: "collaborator" } });
    // A website owner changes its own team with no password.
    expect(within(dialog).queryByLabelText("Your password")).toBeNull();
    fireEvent.click(within(dialog).getByRole("button", { name: "Add member" }));
    await screen.findByRole("dialog", { name: "Temporary password for dev@acme.example.com" });
    expect(api.changes.find((c) => c.path === "/team")?.body).toEqual({ name: "Dev", email: "dev@acme.example.com", teamRole: "collaborator" });
  });

  it("gives a collaborator a list of chosen websites", async () => {
    const api = await open("owner");
    api.on("POST /team", () => [201, { id: 99, email: "free@lancer.example", teamRole: "collaborator", websiteIds: ["x"], temporaryPassword: "TempPassword12345678" }]);
    fireEvent.click(screen.getByRole("button", { name: "Add member" }));
    const dialog = screen.getByRole("dialog", { name: "Add member" });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Free Lancer" } });
    fireEvent.change(within(dialog).getByLabelText("Email"), { target: { value: "free@lancer.example" } });
    fireEvent.change(within(dialog).getByLabelText("Team role"), { target: { value: "collaborator" } });
    fireEvent.click(within(dialog).getByRole("radio", { name: /^Only chosen websites/ }));
    const site = getState().websites[0];
    fireEvent.click(within(within(dialog).getByRole("group", { name: "Chosen websites" })).getByRole("checkbox", { name: site.name }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Add member" }));
    await screen.findByRole("dialog", { name: "Temporary password for free@lancer.example" });
    expect(api.changes.find((c) => c.path === "/team")?.body).toEqual({ name: "Free Lancer", email: "free@lancer.example", teamRole: "collaborator", websiteIds: [site.id] });
  });

  it("asks an administrator for the password to change a role", async () => {
    const api = await open("administrator");
    api.on("PATCH /team/*", () => ({ id: 2, teamRole: "viewer" }));
    fireEvent.click(within(await row("operations@example.com")).getByRole("button", { name: "Actions for operations@example.com" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change access…" }));
    const dialog = screen.getByRole("dialog", { name: "Change the access of Priya Operations" });
    // An administrator has no list of websites.
    expect(within(dialog).queryByText("Only chosen websites")).toBeNull();
    fireEvent.change(within(dialog).getByLabelText("Team role"), { target: { value: "viewer" } });
    fireEvent.change(within(dialog).getByLabelText("Your password"), { target: { value: "password" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save access" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PATCH")).toBe(true));
    expect(api.changes.find((c) => c.method === "PATCH")?.body).toEqual({ teamRole: "viewer", password: "password" });
  });

  it("is not in the menu of a member without the team scope", async () => {
    const api = panelApi("owner");
    api.change<{ scopes: string[] }>("/me", (me) => { me.scopes = me.scopes.filter((s) => !s.startsWith("team:")); });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    await screen.findByRole("navigation");
    expect(screen.queryByRole("link", { name: "Team" })).toBeNull();
  });
});
