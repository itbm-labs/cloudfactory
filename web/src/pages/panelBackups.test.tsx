// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { PanelBackups } from "../api/panelBackups";
import { apiJob, reset, signedIn } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

const card = () => screen.getByRole("heading", { name: "Panel backups" }).closest("section")!;
const page = () => render(<MemoryRouter initialEntries={["/backups"]}><App /></MemoryRouter>);

/** G05: the encrypted backups of the panel. */
describe("the panel backups", () => {
  it("shows the backups, the repository and where the recovery key is", async () => {
    await signedIn("administrator");
    page();
    await waitFor(() => expect(within(card()).getAllByRole("row").length).toBeGreaterThan(1));
    const text = card().textContent!;
    expect(text).toContain("restic repository: s3:s3.eu-central.example/cloudfactory-backups/panel");
    expect(text).toContain("sudo cf-agent panel recovery-key");
    expect(text).toContain("sudo cf-agent panel restore");
    // The sample data has 9 backups: the card shows the newest 8 first.
    expect(within(card()).getAllByRole("row")).toHaveLength(1 + 8);
    expect(within(card()).getAllByText("Nightly").length).toBe(6);
    fireEvent.click(within(card()).getByRole("button", { name: "Show all 9 backups" }));
    expect(within(card()).getAllByRole("row")).toHaveLength(1 + 9);
    expect(within(card()).getByText("Before an update")).toBeTruthy();
    expect(within(card()).getByText("Manual")).toBeTruthy();
  });

  it("starts a backup of the panel", async () => {
    const api = await signedIn("administrator");
    const job = apiJob({ id: "job-panel", title: "Back up the panel", action: "BackupPanel", state: "running", step: 1, steps: ["Dump the panel database", "Upload to backup storage", "Apply retention"], finishedAt: null });
    api.on("POST /panel-backups", () => {
      // The API has the new job in the list of jobs, and the backup is running.
      api.change<{ data: unknown[] }>("/jobs?perPage=50", (b) => { b.data.unshift(job); });
      api.change<PanelBackups>("/panel-backups", (p) => { p.running = true; });
      return [202, { job }];
    });
    api.on("GET /jobs/job-panel", () => job);
    page();
    const button = await within(card()).findByRole("button", { name: "Back up now" });
    fireEvent.click(button);
    await waitFor(() => expect(api.changes.filter((c) => c.method === "POST" && c.path === "/panel-backups")).toHaveLength(1));
    await waitFor(() => expect(card().textContent).toContain("Back up the panel"));
    // One backup of the panel at a time.
    await waitFor(() => expect((within(card()).getByRole("button", { name: "Back up now" }) as HTMLButtonElement).disabled).toBe(true));
  });

  it("tells why the panel makes no backups of itself", async () => {
    const api = await signedIn("administrator");
    api.change<PanelBackups>("/panel-backups", (p) => {
      p.data = [];
      p.unavailable = "The panel backups use the shared key of the backup storage. Set the shared key.";
    });
    page();
    await waitFor(() => expect(card().textContent).toContain("The panel makes no backups of itself. The panel backups use the shared key"));
    expect(within(card()).queryByRole("button", { name: "Back up now" })).toBeNull();
    expect(card().textContent).toContain("No backups of the panel yet.");
    expect(card().textContent).not.toContain("first backup tonight");
  });

  it("is only for administrators", async () => {
    for (const role of ["reseller", "owner"] as const) {
      await signedIn(role);
      page();
      expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Backups");
      expect(screen.queryByRole("heading", { name: "Panel backups" })).toBeNull();
      cleanup();
      reset();
    }
  });
});
