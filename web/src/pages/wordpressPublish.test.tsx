// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import { apiJob, refresh, reset, signedIn, website, type PanelApi } from "../test/panelApi";
import { BUSY_POLL_MS } from "./website/WordPressTab";

afterEach(() => {
  cleanup();
  reset();
  vi.useRealTimers();
});

const WEBSITES = "/websites?perPage=100&page=1";
type ApiWebsites = { data: Record<string, unknown>[] };

/**
 * Signs in as the owner of Acme. shop.acme.example.com is a staging copy of acme.example.com.
 * Opens the WordPress tab of the website with the name.
 */
async function open(name: string, before?: (api: PanelApi) => void): Promise<{ api: PanelApi; copy: string; live: string }> {
  const api = await signedIn("owner");
  const live = website("acme.example.com").id;
  const copy = website("shop.acme.example.com").id;
  api.change<ApiWebsites>(WEBSITES, (body) => {
    body.data.find((w) => w.name === "shop.acme.example.com")!.stagingOf = live;
  });
  before?.(api);
  await refresh();
  render(<MemoryRouter initialEntries={[`/websites/${website(name).id}/wordpress`]}><App /></MemoryRouter>);
  await screen.findByRole("heading", { name: "Restore point" });
  return { api, copy, live };
}

const card = () => screen.getByRole("heading", { name: "Publish to the live site" }).closest(".card") as HTMLElement;
const box = (name: RegExp) => within(card()).getByRole("checkbox", { name }) as HTMLInputElement;

describe("the publish of a staging copy", () => {
  it("publishes the files of the copy to its live site by default", async () => {
    const { api, copy, live } = await open("shop.acme.example.com");
    expect(within(card()).getByRole("link", { name: "acme.example.com" }).getAttribute("href")).toBe(`/websites/${live}/wordpress`);
    expect([box(/^Files/).checked, box(/^Uploads/).checked, box(/^Database/).checked]).toEqual([true, false, false]);
    api.on(`POST /websites/${copy}/wordpress/publish`, () => [202, { job: apiJob({ id: "job-publish", action: "PublishStagingCopy", websiteId: live }), liveWebsiteId: live }]);

    fireEvent.click(within(card()).getByRole("button", { name: "Publish to live" }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText("The files of this staging copy go to acme.example.com.")).toBeTruthy();
    fireEvent.click(within(dialog).getByRole("button", { name: "Publish" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "POST", path: `/websites/${copy}/wordpress/publish`, body: { files: true, uploads: false, database: false } }));
  });

  it("warns that the database of the copy replaces the database of the live site", async () => {
    const { api, copy, live } = await open("shop.acme.example.com");
    fireEvent.click(box(/^Database/));
    expect(within(card()).getByText(/The database of the copy replaces the database of acme\.example\.com\./)).toBeTruthy();
    fireEvent.click(box(/^Uploads/));
    // The uploads go only with the files.
    fireEvent.click(box(/^Files/));
    expect([box(/^Uploads/).checked, box(/^Uploads/).disabled]).toEqual([false, true]);
    fireEvent.click(box(/^Files/));
    fireEvent.click(box(/^Uploads/));
    api.on(`POST /websites/${copy}/wordpress/publish`, () => [202, { job: apiJob({ id: "job-publish", action: "PublishStagingCopy", websiteId: live }), liveWebsiteId: live }]);

    fireEvent.click(within(card()).getByRole("button", { name: "Publish to live" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Publish" }));
    await waitFor(() => expect(api.changes.at(-1)?.body).toEqual({ files: true, uploads: true, database: true }));
  });

  it("needs the files or the database, and shows the error of the API", async () => {
    const { api, copy } = await open("shop.acme.example.com");
    fireEvent.click(box(/^Files/));
    expect(within(card()).getByRole("button", { name: "Publish to live" }).hasAttribute("disabled")).toBe(true);
    fireEvent.click(box(/^Files/));
    api.on(`POST /websites/${copy}/wordpress/publish`, () => [422, { message: "x", errors: { website: ["The agent on the server web-1 cannot publish a staging copy. Update the agent of the server, then try again."] } }]);

    fireEvent.click(within(card()).getByRole("button", { name: "Publish to live" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Publish" }));
    expect(await within(card()).findByText(/cannot publish a staging copy/)).toBeTruthy();
  });

  it("shows the publish while it runs", async () => {
    await open("shop.acme.example.com", (api) => {
      const running = apiJob({ id: "job-publish", action: "PublishStagingCopy", title: "Publish shop.acme.example.com to acme.example.com: files", websiteId: website("acme.example.com").id, state: "running", step: 3, steps: ["Check the sites", "Save a restore point", "Prepare the copy", "Publish the copy", "Health check"] });
      api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => { body.data.unshift(running); });
    });
    expect(within(card()).getByText("Publishing")).toBeTruthy();
    expect(within(card()).getByRole("button", { name: "Publishing…" }).hasAttribute("disabled")).toBe(true);
  });

  it("loads the tab of the copy again when the publish ends", async () => {
    const steps = ["Check the sites", "Save a restore point", "Prepare the copy", "Publish the copy", "Health check"];
    const { api, copy } = await open("shop.acme.example.com", (api) => {
      const running = apiJob({ id: "job-publish", action: "PublishStagingCopy", title: "Publish shop.acme.example.com to acme.example.com: files", websiteId: website("acme.example.com").id, state: "running", step: 3, steps, createdAt: "2026-12-01T10:00:00+00:00" });
      api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => { body.data.unshift(running); });
      api.change<{ busy: string | null }>(`/websites/${website("shop.acme.example.com").id}/wordpress`, (body) => { body.busy = "job-publish"; });
    });
    expect(screen.getByText(/WordPress has a job on this website now/)).toBeTruthy();
    api.change<{ data: Record<string, unknown>[] }>("/jobs?perPage=50", (body) => { Object.assign(body.data[0], { state: "succeeded", step: 5 }); });
    api.change<{ busy: string | null }>(`/websites/${copy}/wordpress`, (body) => { body.busy = null; });
    await act(() => refresh());
    await waitFor(() => expect(screen.queryByText(/WordPress has a job on this website now/)).toBeNull());
    expect(within(card()).getByText("The last publish is complete. To undo it, roll back on the WordPress tab of acme.example.com.")).toBeTruthy();
  });

  it("asks again while the copy has a job that the user cannot see", async () => {
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    // For example, a team member who can open only the copy. The job of the publish is a job
    // of the live site, so the list of jobs does not have it.
    const { api, copy } = await open("shop.acme.example.com", (api) => {
      api.change<{ busy: string | null }>(`/websites/${website("shop.acme.example.com").id}/wordpress`, (body) => { body.busy = "job-publish"; });
    });
    expect(screen.getByText(/WordPress has a job on this website now/)).toBeTruthy();
    api.change<{ busy: string | null }>(`/websites/${copy}/wordpress`, (body) => { body.busy = null; });
    await act(async () => { vi.advanceTimersByTime(BUSY_POLL_MS); });
    await waitFor(() => expect(screen.queryByText(/WordPress has a job on this website now/)).toBeNull());
    vi.useRealTimers();
  });

  it("shows only the publishes of this copy, and needs a live site that runs", async () => {
    await open("shop.acme.example.com", (api) => {
      const other = apiJob({ id: "job-other", action: "PublishStagingCopy", title: "Publish staging.acme.example.com to acme.example.com: files", websiteId: website("acme.example.com").id, state: "failed", error: "copy the files of the staging copy: exit status 2", createdAt: "2026-12-01T10:00:00+00:00" });
      api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => { body.data.unshift(other); });
      api.change<ApiWebsites>(WEBSITES, (body) => { body.data.find((w) => w.name === "acme.example.com")!.status = "stopped"; });
    });
    expect(within(card()).queryByText(/exit status 2/)).toBeNull();
    expect(within(card()).getByText("acme.example.com does not run. Start it to publish this copy.")).toBeTruthy();
    expect(within(card()).getByRole("button", { name: "Publish to live" }).hasAttribute("disabled")).toBe(true);
  });

  it("has no card on a website that is not a staging copy, and the live site names the publish in its restore point", async () => {
    await open("acme.example.com", (api) => {
      api.change<{ wordpress: { restorePoint: Record<string, unknown> } }>(`/websites/${website("acme.example.com").id}/wordpress`, (body) => {
        body.wordpress.restorePoint.publishedFrom = "shop.acme.example.com";
      });
    });
    expect(screen.queryByRole("heading", { name: "Publish to the live site" })).toBeNull();
    expect(screen.getByText(/before the publish of the staging copy shop\.acme\.example\.com, with WordPress 6\.8\.2/)).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Roll back" }));
    expect(within(screen.getByRole("dialog")).getByRole("heading", { name: "Roll back the publish?" })).toBeTruthy();
  });
});
