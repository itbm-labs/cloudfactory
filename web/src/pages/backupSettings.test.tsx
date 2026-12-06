// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { BackupSettings } from "../api/backupSettings";
import { reset, signedIn, website } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

const card = () => screen.getByRole("heading", { name: "Backup settings" }).closest("section")!;
const paths = () => within(card()).getByLabelText("Paths to leave out of the backups") as HTMLTextAreaElement;

/** G18: the paths that the backups of a website leave out, and its scheduled backups on or off. */
describe("the backup settings of a website", () => {
  const open = async (role: "administrator" | "owner", change?: (s: BackupSettings) => void) => {
    const api = await signedIn(role);
    const site = website("acme.example.com");
    if (change) api.change<BackupSettings>(`/websites/${site.id}/backup-settings`, change);
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/backups`]}><App /></MemoryRouter>);
    await waitFor(() => expect(paths().value).toBe("/public/wp-content/cache\n/storage/logs"));
    return { api, site };
  };

  it("shows the times of the plan, and an administrator turns off the scheduled backups", async () => {
    const { api, site } = await open("administrator");
    expect(card().textContent).toContain("Scheduled backups: 2 each day, at 03:00 and 15:00 UTC.");
    const toggle = within(card()).getByLabelText("Make scheduled backups of this website") as HTMLInputElement;
    expect(toggle.checked).toBe(true);
    api.on(`PUT /websites/${site.id}/backup-settings`, (body) => ({ enabled: false, excludes: (body as BackupSettings).excludes, backupsPerDay: 2, times: ["03:00", "15:00"] }));
    fireEvent.click(toggle);
    expect(card().textContent).toContain("Without scheduled backups, the website has only the backups that a user makes.");
    fireEvent.change(paths(), { target: { value: "/public/wp-content/cache\n\n  /tmp  \n" } });
    fireEvent.click(within(card()).getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(within(card()).getByRole("status").textContent).toBe("Saved."));
    expect(api.changes.find((c) => c.method === "PUT")?.body).toEqual({ excludes: ["/public/wp-content/cache", "/tmp"], enabled: false });
    expect(card().textContent).toContain("The panel makes no scheduled backups of this website.");
  });

  it("lets the owner set the paths, but not turn off the backups", async () => {
    const { api, site } = await open("owner", (s) => { s.enabled = false; });
    expect(within(card()).queryByLabelText("Make scheduled backups of this website")).toBeNull();
    expect(card().textContent).toContain("Your provider turned off the scheduled backups of this website.");
    api.on(`PUT /websites/${site.id}/backup-settings`, () => [422, { message: "x", errors: { "excludes.1": ['Enter a path that starts with /, for example /public/index.php. Do not use "//", "." or ".." parts, or a / at the end.'] } }]);
    fireEvent.change(paths(), { target: { value: "/cache\nlogs/" } });
    fireEvent.click(within(card()).getByRole("button", { name: "Save settings" }));
    // The error names the path, next to the field.
    await waitFor(() => expect(within(card()).getByText(/^logs\/: Enter a path that starts with \//)).toBeTruthy());
    expect(within(card()).queryByRole("alert")).toBeNull();
    expect(api.changes.find((c) => c.method === "PUT")?.body).toEqual({ excludes: ["/cache", "logs/"] });
  });

  it("names the scheduled backups in the list of snapshots", async () => {
    await open("administrator");
    const rows = screen.getAllByRole("row").map((r) => r.textContent ?? "");
    expect(rows.some((r) => r.includes("Scheduled"))).toBe(true);
    expect(rows.some((r) => r.includes("Nightly"))).toBe(false);
  });
});
