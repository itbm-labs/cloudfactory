import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState } from "../api/store";
import { GB } from "../lib/format";
import { reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(): Promise<PanelApi> {
  const api = await signedIn("administrator");
  render(<MemoryRouter initialEntries={["/plans"]}><App /></MemoryRouter>);
  return api;
}

const FEATURES = [
  { key: "example_switch", kind: "switch", label: "Example switch", description: "A switch for the test.", default: false },
  { key: "example_bytes", kind: "limit", label: "Example storage", description: "A limit in bytes for the test.", default: 0, unit: "bytes", max: 1000 * GB },
];

describe("the features of a plan", () => {
  it("shows no features section when the panel has no features", async () => {
    const api = await open();
    api.on("GET /plan-features", () => ({ data: [] }));
    const row = within(screen.getByRole("main")).getByText("Starter").closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    await waitFor(() => expect(within(dialog).getByText("PHP extensions that owners can turn on")).toBeTruthy());
    expect(within(dialog).queryByText("Features")).toBeNull();
  });

  it("shows the switches of the panel, on by default", async () => {
    await open();
    const row = within(screen.getByRole("main")).getByText("Starter").closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    for (const label of ["DNS hosting", "Email", "Git deploys", "Restore by owners", "Staging copies", "Web terminal and commands", "WordPress"]) {
      const box = await within(dialog).findByRole("checkbox", { name: new RegExp(`^${label}`) });
      expect((box as HTMLInputElement).checked).toBe(true);
    }
  });

  it("shows the SSH shell after Restore by owners, off by default", async () => {
    await open();
    fireEvent.click(within(screen.getByRole("main")).getByRole("button", { name: "New plan" }));
    const dialog = screen.getByRole("dialog");
    const shell = await within(dialog).findByRole("checkbox", { name: /^SSH shell/ });
    expect((shell as HTMLInputElement).checked).toBe(false);
    const labels = within(dialog).getAllByRole("checkbox").map((box) => box.closest("label")?.textContent ?? "");
    const restore = labels.findIndex((l) => l.startsWith("Restore by owners"));
    expect(restore).toBeGreaterThanOrEqual(0);
    expect(labels[restore + 1]).toMatch(/^SSH shell/);
    // The sample plans do not include the SSH shell.
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    const row = within(screen.getByRole("main")).getByText("Starter").closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Edit" }));
    expect((await within(screen.getByRole("dialog")).findByRole("checkbox", { name: /^SSH shell/ }) as HTMLInputElement).checked).toBe(false);
  });

  it("saves the switches and the limits of the features", async () => {
    const api = await open();
    api.on("GET /plan-features", () => ({ data: FEATURES }));
    const starter = getState().plans.find((p) => p.name === "Starter")!;
    api.on("PATCH /plans/*", () => ({ plan: starter }));
    const row = within(screen.getByRole("main")).getByText("Starter").closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(await within(dialog).findByRole("checkbox", { name: /^Example switch/ }));
    fireEvent.change(within(dialog).getByLabelText("Example storage (GB)"), { target: { value: "5" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PATCH")).toBe(true));
    const change = api.changes.find((c) => c.method === "PATCH")!;
    expect(change.path).toBe(`/plans/${starter.id}`);
    // The form also keeps the values of the plan for the features of the panel.
    expect((change.body as { features: unknown }).features).toMatchObject({ example_switch: true, example_bytes: 5 * GB });
  });

  it("shows and saves the sending limits of the mail, with the fields from the panel", async () => {
    const api = await open();
    const starter = getState().plans.find((p) => p.name === "Starter")!;
    api.on("PATCH /plans/*", () => ({ plan: starter }));
    const row = within(screen.getByRole("main")).getByText("Starter").closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    const mailbox = await within(dialog).findByLabelText("Emails each hour from a mailbox") as HTMLInputElement;
    const domain = within(dialog).getByLabelText("Emails each hour from a mail domain") as HTMLInputElement;
    expect([mailbox.value, domain.value]).toEqual(["100", "300"]);
    expect(dialog.textContent).toContain("Each recipient counts as one email. 0: no limit.");
    fireEvent.change(mailbox, { target: { value: "150" } });
    fireEvent.change(domain, { target: { value: "0" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PATCH")).toBe(true));
    const change = api.changes.find((c) => c.method === "PATCH")!;
    expect((change.body as { features: unknown }).features).toMatchObject({ mail_sends_per_hour: 150, mail_domain_sends_per_hour: 0 });
  });
});

describe("the disk limits of a plan", () => {
  it("saves the limits of the disk operations and of the files", async () => {
    const api = await open();
    const starter = getState().plans.find((p) => p.name === "Starter")!;
    api.on("PATCH /plans/*", () => ({ plan: starter }));
    const row = within(screen.getByRole("main")).getByText("Starter").closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Disk operations (IOPS, 0 is no limit)"), { target: { value: "800" } });
    fireEvent.change(within(dialog).getByLabelText("Files (0 is from the disk limit)"), { target: { value: "250000" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PATCH")).toBe(true));
    const limits = (api.changes.find((c) => c.method === "PATCH")!.body as { limits: Record<string, number> }).limits;
    expect(limits.diskIops).toBe(800);
    expect(limits.inodes).toBe(250000);
  });
});
