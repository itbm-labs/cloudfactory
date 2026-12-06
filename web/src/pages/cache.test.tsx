// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { WebsiteCache } from "../api/cache";
import { apiJob, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

/** Signs in as an owner and opens the Cache tab of a website of the sample data. */
async function open(name: string): Promise<{ api: PanelApi; id: string }> {
  const api = await signedIn("owner");
  const id = website(name).id;
  render(<MemoryRouter initialEntries={[`/websites/${id}/cache`]}><App /></MemoryRouter>);
  await screen.findByLabelText("Time in the cache");
  return { api, id };
}

/** The answer of the API to a change: the value of the request, and a job. */
function answer(api: PanelApi, id: string) {
  api.on(`PATCH /websites/${id}/cache`, (body) => {
    const cache = { enabled: false, ttlSeconds: 600, exclude: [], ...(body as Partial<WebsiteCache>) };
    return [202, { cache, planAllows: true, job: apiJob({ title: cache.enabled ? "Set page cache" : "Turn off page cache", action: "SetWebsiteEdge", websiteId: id }) }];
  });
}

describe("the page cache of a website", () => {
  it("shows the page cache, its time and the excluded paths", async () => {
    await open("acme.example.com");
    expect(screen.getByText("On")).toBeTruthy();
    expect((screen.getByLabelText("Time in the cache") as HTMLSelectElement).value).toBe("600");
    expect((screen.getByLabelText("Paths that the cache does not keep") as HTMLTextAreaElement).value).toBe("/members/");
    expect(screen.getByRole("heading", { name: "What the cache does not keep" })).toBeTruthy();
    expect(screen.getByText(/wp-content\/mu-plugins\/cloudfactory-cache\.php/)).toBeTruthy();
  });

  it("turns on the page cache", async () => {
    const { api, id } = await open("storefront.acme.example.com");
    answer(api, id);
    expect(screen.getByText("Off")).toBeTruthy();
    fireEvent.change(screen.getByLabelText("Time in the cache"), { target: { value: "3600" } });
    fireEvent.change(screen.getByLabelText("Paths that the cache does not keep"), { target: { value: "/shop/\n/members/" } });
    fireEvent.click(screen.getByRole("button", { name: "Turn on page cache" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PATCH"));
    expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/websites/${id}/cache`, body: { ttlSeconds: 3600, exclude: ["/shop/", "/members/"], enabled: true } });
    expect(await screen.findByRole("button", { name: "Purge the cache" })).toBeTruthy();
  });

  it("purges the cache and turns it off", async () => {
    const { api, id } = await open("acme.example.com");
    answer(api, id);
    api.on(`POST /websites/${id}/cache/purge`, () => [202, { job: apiJob({ title: "Purge the page cache", action: "PurgeWebsiteCache", websiteId: id }) }]);
    fireEvent.click(screen.getByRole("button", { name: "Purge the cache" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "POST", path: `/websites/${id}/cache/purge`, body: undefined }));
    fireEvent.click(screen.getByRole("button", { name: "Turn off page cache" }));
    await waitFor(() => expect(api.changes.at(-1)?.body).toEqual({ ttlSeconds: 600, exclude: ["/members/"], enabled: false }));
    expect(await screen.findByRole("button", { name: "Turn on page cache" })).toBeTruthy();
  });

  it("shows the error of a path that is not correct", async () => {
    const { api, id } = await open("acme.example.com");
    api.on(`PATCH /websites/${id}/cache`, () => [422, { message: "The data is not correct.", errors: { "exclude.1": ["Enter a path that starts with /."] } }]);
    fireEvent.change(screen.getByLabelText("Paths that the cache does not keep"), { target: { value: "/members/\nshop" } });
    fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText("shop: Enter a path that starts with /.")).toBeTruthy();
  });

  it("tells the owner when the plan has no page cache", async () => {
    const { api, id } = await open("storefront.acme.example.com");
    api.on(`GET /websites/${id}/cache`, () => [200, { cache: { enabled: false, ttlSeconds: 600, exclude: [] }, planAllows: false }]);
    cleanup();
    render(<MemoryRouter initialEntries={[`/websites/${id}/cache`]}><App /></MemoryRouter>);
    expect(await screen.findByText(/The plan of this website has no page cache/)).toBeTruthy();
    expect((screen.getByRole("button", { name: "Turn on page cache" }) as HTMLButtonElement).disabled).toBe(true);
  });
});
