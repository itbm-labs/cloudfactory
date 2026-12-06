import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { reset, signedIn } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

const SESSIONS = [
  { id: 2, device: "Firefox on Linux", ip: "203.0.113.7", createdAt: "2026-11-29T08:00:00+00:00", lastUsedAt: "2026-11-29T09:00:00+00:00", expiresAt: "2026-11-29T20:00:00+00:00", current: false },
  { id: 3, device: "Chrome on macOS", ip: "127.0.0.1", createdAt: "2026-11-29T09:00:00+00:00", lastUsedAt: null, expiresAt: "2026-11-29T21:00:00+00:00", current: true },
];

describe("session controls", () => {
  it("lists the sessions and signs out a different session", async () => {
    const api = await signedIn("owner");
    api.on("GET /me/sessions", () => ({ data: SESSIONS }));
    api.on("DELETE /me/sessions/*", () => [204, null]);
    render(<MemoryRouter initialEntries={["/settings/sessions"]}><App /></MemoryRouter>);
    const row = (await screen.findByText("Firefox on Linux")).closest("tr")!;
    expect(within(screen.getByText("Chrome on macOS").closest("tr")!).getByText("This session")).toBeTruthy();
    fireEvent.click(within(row).getByRole("button", { name: "Sign out" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Sign out" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "DELETE")).toBe(true));
    expect(api.changes.find((c) => c.method === "DELETE")?.path).toBe("/me/sessions/2");
  });

  it("saves the administrator networks with the password", async () => {
    const api = await signedIn("administrator");
    api.on("GET /security-policy", () => ({ administratorNetworks: [], blockedDomains: ["bank.example"], yourAddress: "198.51.100.4" }));
    api.on("PUT /security-policy", (body) => ({ ...(body as object), yourAddress: "198.51.100.4" }));
    render(<MemoryRouter initialEntries={["/settings/session-controls"]}><App /></MemoryRouter>);
    const networks = await screen.findByLabelText("Administrator networks");
    await waitFor(() => expect((screen.getByLabelText("Blocked domain names") as HTMLTextAreaElement).value).toBe("bank.example"));
    fireEvent.change(networks, { target: { value: "198.51.100.0/24\n" } });
    fireEvent.change(screen.getByLabelText("Your password"), { target: { value: "password" } });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await screen.findByText("Saved");
    expect(api.changes.find((c) => c.method === "PUT")?.body).toEqual({ administratorNetworks: ["198.51.100.0/24"], blockedDomains: ["bank.example"], password: "password" });
  });
});
