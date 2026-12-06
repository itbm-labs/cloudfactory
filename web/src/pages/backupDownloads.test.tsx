// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import { getState, signIn } from "../api/store";
import type { AccountExport } from "../api/types";
import { EMAIL, panelApi, reset, website } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
  vi.restoreAllMocks();
});

const snapshots = () => screen.getByRole("heading", { name: "Snapshots" }).closest("section")!;

/** A download of a backup, as the API gives it. */
const aDownload = (over: Partial<AccountExport>): AccountExport => ({
  id: "D1", customerId: "c", customerName: "Acme Ltd", backup: { websiteId: "w", websiteName: "acme.example.com", snapshotId: "s", createdAt: "2026-11-14T03:00:00+00:00" },
  state: "running", files: true, databases: true, parts: { complete: 1, total: 3 }, receivedBytes: 2048, sizeBytes: null, warnings: [], error: null, createdBy: "Olu Owner",
  createdAt: "2026-11-14T10:00:00+00:00", finishedAt: null, expiresAt: null, ...over,
});

/** G18: the download of a backup from the backups tab of a website. */
describe("the download of a backup", () => {
  const open = async (change?: (me: { limitedWebsites?: boolean; scopes: string[] }) => void) => {
    const api = panelApi("owner");
    if (change) api.change("/me", change);
    await signIn(EMAIL.owner, "password");
    const site = website("acme.example.com");
    const snapshot = getState().snapshots.find((s) => s.websiteId === site.id)!;
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/backups`]}><App /></MemoryRouter>);
    await waitFor(() => expect(within(snapshots()).getAllByRole("row").length).toBeGreaterThan(1));
    return { api, site, snapshot };
  };

  it("prepares an archive of a snapshot, then downloads it", async () => {
    const { api, site, snapshot } = await open();
    const backup = { websiteId: site.id, websiteName: site.name, snapshotId: snapshot.id, createdAt: snapshot.at };
    api.on(`POST /websites/${site.id}/snapshots/${snapshot.id}/download`, () => [202, aDownload({ backup })]);
    api.on(`GET /websites/${site.id}/backup-downloads`, () => ({ data: [aDownload({ backup })] }));
    const row = within(snapshots()).getAllByRole("row")[1];
    fireEvent.click(within(row).getByRole("button", { name: "Download…" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("The archive has the environment variables of the website");
    fireEvent.click(within(dialog).getByRole("button", { name: "Prepare download" }));
    await waitFor(() => expect(within(dialog).getByRole("status").textContent).toContain("1 of 3 parts complete"));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/websites/${site.id}/snapshots/${snapshot.id}/download` });
    expect((within(dialog).getByRole("button", { name: "Preparing…" }) as HTMLButtonElement).disabled).toBe(true);
    await waitFor(() => expect(row.textContent).toContain("Preparing the download"));

    // The panel completes the archive. The dialog reads the list again.
    api.on(`GET /websites/${site.id}/backup-downloads`, () => ({ data: [aDownload({ backup, state: "ready", parts: { complete: 3, total: 3 }, sizeBytes: 61952, expiresAt: "2099-11-21T10:03:00+00:00" })] }));
    api.on("POST /exports/D1/download-link", () => [200, { url: "/api/v1/export-downloads/D1?expires=1&signature=abc", fileName: "acme-example-com-backup-20261114-0300.tar", sizeBytes: 61952, expiresAt: "2099-11-14T10:10:00Z" }]);
    const clicked: string[] = [];
    vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (this: HTMLAnchorElement) {
      clicked.push(this.download);
    });
    const download = await waitFor(() => within(dialog).getByRole("button", { name: "Download (60.5 KB)" }), { timeout: 4000 });
    expect(row.textContent).toContain("Ready to download");
    fireEvent.click(download);
    await waitFor(() => expect(clicked).toEqual(["acme-example-com-backup-20261114-0300.tar"]));
  });

  it("shows a download that failed, and starts it again", async () => {
    const { api, site, snapshot } = await open();
    const backup = { websiteId: site.id, websiteName: site.name, snapshotId: snapshot.id, createdAt: snapshot.at };
    api.on(`GET /websites/${site.id}/backup-downloads`, () => ({ data: [aDownload({ backup, state: "failed", error: "Prepare the download failed: the snapshot is not a snapshot of this website" })] }));
    // The tab reads the list again when it opens.
    cleanup();
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/backups`]}><App /></MemoryRouter>);
    await waitFor(() => expect(within(snapshots()).getAllByRole("row").length).toBeGreaterThan(1));
    fireEvent.click(within(within(snapshots()).getAllByRole("row")[1]).getByRole("button", { name: "Download…" }));
    const dialog = screen.getByRole("dialog");
    await waitFor(() => expect(within(dialog).getByRole("status").textContent).toContain("not a snapshot of this website"));
    api.on(`POST /websites/${site.id}/snapshots/${snapshot.id}/download`, () => [202, aDownload({ backup, id: "D2" })]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(api.changes.at(-1)?.path).toBe(`/websites/${site.id}/snapshots/${snapshot.id}/download`));
  });

  it("is not there for a team member with a list of websites, or with no scope of the exports", async () => {
    await open((me) => { me.limitedWebsites = true; });
    expect(within(snapshots()).queryByRole("button", { name: "Download…" })).toBeNull();
    cleanup();
    reset();
    await open((me) => { me.scopes = me.scopes.filter((s) => !s.startsWith("exports:")); });
    expect(within(snapshots()).queryByRole("button", { name: "Download…" })).toBeNull();
    expect(within(snapshots()).getAllByRole("button", { name: "Restore…" }).length).toBeGreaterThan(0);
  });
});
