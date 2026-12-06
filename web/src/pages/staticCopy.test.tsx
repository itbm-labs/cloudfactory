// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { apiJob, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

/** Signs in as an owner and opens the WordPress tab of a website of the sample data. */
async function open(name: string): Promise<{ api: PanelApi; id: string; card: HTMLElement }> {
  const api = await signedIn("owner");
  const id = website(name).id;
  render(<MemoryRouter initialEntries={[`/websites/${id}/wordpress`]}><App /></MemoryRouter>);
  const heading = await screen.findByRole("heading", { name: "Static copy" });
  const card = heading.closest("section")!;
  await waitFor(() => expect(within(card).queryByText("Loading…")).toBeNull());
  return { api, id, card };
}

describe("the static copy of a WordPress site", () => {
  it("shows the limits of the copy, opens WordPress and serves WordPress again", async () => {
    const { api, id, card } = await open("acme.example.com");
    api.on(`PATCH /websites/${id}/static-copy`, (body) => [202, {
      staticCopy: { serving: (body as { serving: boolean }).serving, publishedAt: "2026-11-14T08:00:00+00:00", files: 214, destinationUrl: "https://acme.example.com/" },
      wordpress: true, panelOnly: false,
      job: apiJob({ title: "Serve WordPress", action: "SetWebsiteEdge", websiteId: id }),
    }]);
    expect(within(card).getByText("Visitors get the copy")).toBeTruthy();
    for (const limit of [/The comments of WordPress/, /Forms that send to WordPress/, /The search of WordPress/]) {
      expect(within(card).getByText(limit)).toBeTruthy();
    }
    expect(within(card).getByText(/with 214 files/)).toBeTruthy();
    const admin = within(card).getByRole("link", { name: "Open WordPress" });
    expect(admin.getAttribute("href")).toBe(`/websites/${id}/open?to=${encodeURIComponent("https://acme.example.com/wp-admin/")}`);
    expect(admin.getAttribute("target")).toBe("_blank");

    fireEvent.click(within(card).getByRole("button", { name: "Serve WordPress" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Serve WordPress" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/websites/${id}/static-copy`, body: { serving: false } }));
    expect(await within(card).findByRole("button", { name: "Serve the copy" })).toBeTruthy();
    expect(within(card).getByText("Off")).toBeTruthy();
  });

  it("publishes the first copy, and serves it only when it is there", async () => {
    const { api, id, card } = await open("shop.acme.example.com");
    api.on(`POST /websites/${id}/static-copy/publish`, () => [202, { job: apiJob({ title: "Publish static copy", action: "PublishStaticCopy", websiteId: id }) }]);
    expect(within(card).getByText(/There is no copy yet/)).toBeTruthy();
    expect((within(card).getByRole("button", { name: "Serve the copy" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.click(within(card).getByRole("button", { name: "Publish" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "POST", path: `/websites/${id}/static-copy/publish`, body: undefined }));
  });

  it("does not serve the copy of a website for panel users only", async () => {
    const api = await signedIn("owner");
    const id = website("shop.acme.example.com").id;
    api.on(`GET /websites/${id}/static-copy`, () => [200, {
      staticCopy: { serving: true, publishedAt: "2026-11-14T08:00:00+00:00", files: 3, destinationUrl: "https://shop.acme.example.com/" }, wordpress: true, panelOnly: true,
    }]);
    render(<MemoryRouter initialEntries={[`/websites/${id}/wordpress`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "Static copy" })).closest("section")!;
    expect(await within(card).findByText(/Only panel users can open this website, so the visitors do not get the copy/)).toBeTruthy();
    expect((within(card).getByRole("button", { name: "Serve the copy" }) as HTMLButtonElement).disabled).toBe(true);
  });
});
