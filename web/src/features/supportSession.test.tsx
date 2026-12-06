import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { fixture, reset, signedIn } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

describe("support sessions", () => {
  it("signs in as a user of a customer and goes back to the own account", async () => {
    const api = await signedIn("administrator");
    const admin = fixture<Record<string, unknown>>("administrator", "GET /me").body;
    const owner = fixture<Record<string, unknown>>("owner", "GET /me").body;
    let support = false;
    api.on("GET /me", () => (support ? { ...owner, supportSession: { by: admin.name, expiresAt: "2026-11-29T10:00:00+00:00" } } : admin));
    api.on("POST /users/*/support-session", () => {
      support = true;
      return [201, { token: "2|support", expiresAt: "2026-11-29T10:00:00+00:00" }];
    });
    api.on("POST /auth/logout", () => {
      support = false;
      return [204, null];
    });
    render(<MemoryRouter initialEntries={["/customers/users"]}><App /></MemoryRouter>);

    fireEvent.click(await screen.findByRole("button", { name: "Actions for owner@example.com" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Sign in as this user…" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Reason"), { target: { value: "The contact form sends no email." } });
    fireEvent.change(within(dialog).getByLabelText("Your password"), { target: { value: "password" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Sign in as user" }));

    const banner = await screen.findByText("Support session.");
    expect(banner.closest("div")?.textContent).toContain(`You see the panel as ${owner.name} (${owner.email})`);
    expect(api.changes.find((c) => c.path.endsWith("/support-session"))?.body).toEqual({ reason: "The contact form sends no email.", password: "password" });

    fireEvent.click(screen.getByRole("button", { name: "Back to your account" }));
    await waitFor(() => expect(screen.queryByText("Support session.")).toBeNull());
    expect(api.changes.some((c) => c.path === "/auth/logout")).toBe(true);
  });

  it("marks a support session in the list of sessions", async () => {
    const api = await signedIn("owner");
    api.on("GET /me/sessions", () => ({ data: [
      { id: 4, device: "Support session", ip: null, createdAt: "2026-11-29T09:00:00+00:00", lastUsedAt: null, expiresAt: "2026-11-29T10:00:00+00:00", current: false, support: true },
    ] }));
    render(<MemoryRouter initialEntries={["/settings/sessions"]}><App /></MemoryRouter>);
    const row = (await screen.findByText("Support session")).closest("tr")!;
    expect(within(row).getByText("Your provider signed in as you to help you.")).toBeTruthy();
    fireEvent.click(within(row).getByRole("button", { name: "Sign out" }));
    expect(within(screen.getByRole("dialog")).getByText("End this support session?")).toBeTruthy();
  });
});
