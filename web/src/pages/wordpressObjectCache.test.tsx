// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { apiJob, refresh, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

/** Signs in as the owner of Acme and opens the WordPress tab of the website of Acme. */
async function open(before?: (api: PanelApi, id: string) => void): Promise<{ api: PanelApi; id: string }> {
  const api = await signedIn("owner");
  const id = website("acme.example.com").id;
  if (before) {
    before(api, id);
    await refresh();
  }
  render(<MemoryRouter initialEntries={[`/websites/${id}/wordpress`]}><App /></MemoryRouter>);
  await screen.findByText("WordPress 6.8.3");
  return { api, id };
}

const card = () => screen.getByRole("heading", { name: "Object cache" }).closest(".card") as HTMLElement;
const toggle = () => within(card()).getByRole("switch", { name: "Use Valkey for the object cache" });

describe("the object cache of WordPress", () => {
  it("shows that the object cache is on, with its Valkey database", async () => {
    await open();
    expect(within(card()).getByText("On")).toBeTruthy();
    expect(toggle().getAttribute("aria-checked")).toBe("true");
    expect(within(card()).getByText(/_wpcache$/)).toBeTruthy();
  });

  it("turns the object cache off and on", async () => {
    const { api, id } = await open();
    const job = apiJob({ id: "job-cache", action: "SetWordPressObjectCache", title: "Turn off the object cache of WordPress on acme.example.com", websiteId: id });
    api.on(`PATCH /websites/${id}/wordpress`, () => [202, { wordpress: {}, job }]);

    fireEvent.click(toggle());
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/websites/${id}/wordpress`, body: { objectCache: false } }));
  });

  it("turns the object cache on for a site with the object cache off", async () => {
    const { api, id } = await open((api) => {
      api.change<{ wordpress: { objectCache: unknown } }>(`/websites/${website("acme.example.com").id}/wordpress`, (body) => {
        body.wordpress.objectCache = { on: false, databaseId: null, database: null };
      });
    });
    expect(within(card()).getByText("Off")).toBeTruthy();
    expect(within(card()).getByText(/The plugin Redis Object Cache keeps/)).toBeTruthy();
    api.on(`PATCH /websites/${id}/wordpress`, () => [202, { wordpress: {}, job: apiJob({ id: "job-cache", action: "SetWordPressObjectCache", websiteId: id }) }]);

    fireEvent.click(toggle());
    await waitFor(() => expect(api.changes.at(-1)?.body).toEqual({ objectCache: true }));
  });

  it("shows the error when the API refuses the change", async () => {
    const { api, id } = await open();
    api.on(`PATCH /websites/${id}/wordpress`, () => [422, { message: "x", errors: { objectCache: ["The agent of the server web-1 does not have Valkey. Update the agent, and try again."] } }]);

    fireEvent.click(toggle());
    expect(await within(card()).findByText(/does not have Valkey/)).toBeTruthy();
  });

  it("shows the job of the switch when it failed, and while it runs", async () => {
    await open((api, id) => {
      const failed = apiJob({ id: "job-cache", action: "SetWordPressObjectCache", title: "Turn on the object cache of WordPress on acme.example.com", websiteId: id, state: "failed", step: 2, error: "Turn on the object cache: wp redis enable: Error: A foreign object cache drop-in was found." });
      api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => { body.data.unshift(failed); });
    });
    expect(await within(card()).findByText(/A foreign object cache drop-in was found/)).toBeTruthy();
    expect(toggle().hasAttribute("disabled")).toBe(false);
    cleanup();
    reset();

    await open((api, id) => {
      const running = apiJob({ id: "job-cache", action: "SetWordPressObjectCache", title: "Turn off the object cache of WordPress on acme.example.com", websiteId: id, state: "running", step: 1 });
      api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => { body.data.unshift(running); });
    });
    await waitFor(() => expect(within(card()).getByText("Changing")).toBeTruthy());
    expect(toggle().hasAttribute("disabled")).toBe(true);
  });
});
