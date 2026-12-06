import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState } from "../api/store";
import { canOpen } from "../lib/roles";
import { fixture, reset, signedIn, website } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

describe("a member with a list of websites", () => {
  it("cannot add a staging copy or a preview of a website in the list", async () => {
    await signedIn("owner");
    getState().session.user.limitedWebsites = true;
    const site = website("api.acme.example.com");
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/deploys`]}><App /></MemoryRouter>);

    expect(await screen.findByRole("heading", { name: "Access to the repository" })).toBeTruthy();
    expect(screen.queryByRole("heading", { name: "Previews of pull requests" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: `More actions for ${site.name}` }));
    expect(screen.getByRole("menuitem", { name: "Restart" })).toBeTruthy();
    expect(screen.queryByRole("menuitem", { name: "Make staging copy" })).toBeNull();
  });

  it("chooses its own emails, but does not read the sent emails", async () => {
    await signedIn("owner");
    getState().session.user.limitedWebsites = true;
    render(<MemoryRouter initialEntries={["/settings/notifications"]}><App /></MemoryRouter>);

    expect(await screen.findByRole("switch", { name: "Email for Failed jobs" })).toBeTruthy();
    expect(screen.queryByText("Notifications to your account")).toBeNull();
  });

  it("does not open the page of the account without the scope customers", () => {
    expect(canOpen("owner", "/account", ["websites:read", "tokens:read"])).toBe(false);
    expect(canOpen("owner", "/account", ["customers:read"])).toBe(true);
  });
});

describe("support staff of the provider", () => {
  it("change the users of customers, but not the administrators", async () => {
    await signedIn("administrator");
    const user = getState().session.user;
    user.scopes = user.scopes.filter((s) => !s.startsWith("team:"));
    render(<MemoryRouter initialEntries={["/customers/users"]}><App /></MemoryRouter>);

    expect(await screen.findByRole("button", { name: "Actions for owner@example.com" })).toBeTruthy();
    const admins = getState().users.filter((u) => !u.customerId && u.id !== user.id);
    expect(admins.length).toBeGreaterThan(0);
    for (const admin of admins) expect(screen.queryByRole("button", { name: `Actions for ${admin.email}` })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Add user" }));
    expect(screen.queryByRole("option", { name: "No customer: administrator" })).toBeNull();
  });

  it("with the read scope of the emails cannot send an email again", async () => {
    const api = await signedIn("administrator");
    const user = getState().session.user;
    user.scopes = user.scopes.filter((s) => s !== "notifications:write");
    const sent = fixture<{ data: Record<string, unknown>[] }>("administrator", "GET /notifications?perPage=50").body;
    api.on("GET /notifications?perPage=50", () => ({ ...sent, data: [{ ...sent.data[0], state: "failed", error: "The server refused the email." }] }));
    render(<MemoryRouter initialEntries={["/settings/notifications"]}><App /></MemoryRouter>);

    expect(await screen.findByText("The server refused the email.", { exact: false })).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Send again" })).toBeNull();
  });

  it("cannot add a user when there is no customer", async () => {
    await signedIn("administrator");
    const state = getState();
    state.session.user.scopes = state.session.user.scopes.filter((s) => !s.startsWith("team:"));
    state.customers = [];
    render(<MemoryRouter initialEntries={["/customers/users"]}><App /></MemoryRouter>);

    expect(await screen.findByRole("heading", { name: "Users" })).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Add user" })).toBeNull();
  });
});
