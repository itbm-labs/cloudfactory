// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { EdgePages, WebsiteMaintenance } from "../api/edge";
import { getState } from "../api/store";
import { apiJob, fixture, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

/** Signs in as an owner and opens the Settings tab of a website of the sample data. */
async function open(name: string): Promise<{ api: PanelApi; id: string; card: HTMLElement }> {
  const api = await signedIn("owner");
  const id = website(name).id;
  render(<MemoryRouter initialEntries={[`/websites/${id}/settings`]}><App /></MemoryRouter>);
  // The card shows the form when the maintenance mode has loaded.
  await screen.findByLabelText("Allowed addresses");
  return { api, id, card: screen.getByRole("heading", { name: "Maintenance mode" }).closest("section")! };
}

/** The answer of the API to a change: the value of the request, and a job. */
function answer(api: PanelApi, id: string) {
  api.on(`PATCH /websites/${id}/maintenance`, (body) => {
    const change = body as Partial<WebsiteMaintenance>;
    const maintenance = { enabled: change.enabled ?? false, allow: change.allow ?? [], message: change.message ?? null, since: change.enabled ? "2026-11-29T10:00:00Z" : null };
    return [202, { maintenance, job: apiJob({ title: change.enabled ? "Set maintenance mode" : "Turn off maintenance mode", action: "SetWebsiteEdge", websiteId: id }) }];
  });
}

describe("the maintenance mode of a website", () => {
  it("shows the maintenance mode, the allowed addresses and the message", async () => {
    const { card } = await open("storefront.acme.example.com");
    expect(within(card).getByText("On")).toBeTruthy();
    expect((within(card).getByLabelText("Allowed addresses") as HTMLTextAreaElement).value).toBe("192.0.2.10");
    expect((within(card).getByLabelText("Message") as HTMLTextAreaElement).value).toBe("We are adding the new spring collection.\n\nThe shop opens again at 14:00.");
    // The header of the website says that the visitors see the maintenance page.
    expect(screen.getByText("Maintenance mode", { selector: ".badge" })).toBeTruthy();
  });

  it("turns on maintenance mode with the address of the user", async () => {
    const { api, id, card } = await open("acme.example.com");
    answer(api, id);
    expect(within(card).getByText("Off")).toBeTruthy();
    expect(screen.queryByText("Maintenance mode", { selector: ".badge" })).toBeNull();
    fireEvent.click(within(card).getByRole("button", { name: "Allow my address (127.0.0.1)" }));
    fireEvent.change(within(card).getByLabelText("Message"), { target: { value: "  Back at 14:00.  " } });
    fireEvent.click(within(card).getByRole("button", { name: "Turn on maintenance mode" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PATCH"));
    expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/websites/${id}/maintenance`, body: { allow: ["127.0.0.1"], message: "Back at 14:00.", enabled: true } });
    // The form shows the saved value.
    expect(await screen.findByRole("button", { name: "Turn off maintenance mode" })).toBeTruthy();
  });

  it("turns off maintenance mode and keeps the addresses", async () => {
    const { api, id, card } = await open("storefront.acme.example.com");
    answer(api, id);
    fireEvent.click(within(card).getByRole("button", { name: "Turn off maintenance mode" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PATCH"));
    expect(api.changes.at(-1)?.body).toEqual({ allow: ["192.0.2.10"], message: "We are adding the new spring collection.\n\nThe shop opens again at 14:00.", enabled: false });
  });

  it("shows the error of the API next to the address that is not correct", async () => {
    const { api, id, card } = await open("storefront.acme.example.com");
    api.on(`PATCH /websites/${id}/maintenance`, () => [422, { message: "Enter an IP address or a range.", errors: { "allow.1": ["Enter an IP address or a range, for example 203.0.113.10."] } }]);
    fireEvent.change(within(card).getByLabelText("Allowed addresses"), { target: { value: "192.0.2.10\n192.0.2.300" } });
    fireEvent.click(within(card).getByRole("button", { name: "Save changes" }));
    expect(await within(card).findByText("192.0.2.300: Enter an IP address or a range, for example 203.0.113.10.")).toBeTruthy();
  });

  it("shows the page with the message of the form in a frame with no scripts", async () => {
    const { api, id, card } = await open("storefront.acme.example.com");
    api.on(`GET /websites/${id}/maintenance/page?message=*`, (_body, path) => ({ html: `<h1>Preview</h1><p>${decodeURIComponent(path.split("message=")[1])}</p>` }));
    fireEvent.change(within(card).getByLabelText("Message"), { target: { value: "Soon" } });
    fireEvent.click(within(card).getByRole("button", { name: "Preview the page" }));
    const frame = await within(screen.getByRole("dialog")).findByTitle("Preview of the maintenance page") as HTMLIFrameElement;
    expect(frame.getAttribute("sandbox")).toBe("");
    expect(frame.getAttribute("srcdoc")).toBe("<h1>Preview</h1><p>Soon</p>");
  });

  it("has no maintenance mode for a worker", async () => {
    await signedIn("owner");
    const worker = getState().websites.find((w) => w.kind === "worker")!;
    render(<MemoryRouter initialEntries={[`/websites/${worker.id}/settings`]}><App /></MemoryRouter>);
    await screen.findByRole("heading", { name: "Isolation" });
    expect(screen.queryByRole("heading", { name: "Maintenance mode" })).toBeNull();
  });
});

describe("the website pages of a brand", () => {
  it("shows the texts of the reseller and saves a change", async () => {
    const api = await signedIn("reseller");
    render(<MemoryRouter initialEntries={["/brand"]}><App /></MemoryRouter>);
    await screen.findByLabelText("Title");
    const card = screen.getByRole("heading", { name: "Website pages" }).closest("section")!;
    expect((within(card).getByLabelText("Title") as HTMLInputElement).value).toBe("Back soon");
    const { defaults } = fixture<EdgePages>("reseller", "GET /edge-pages").body;
    api.on("PUT /edge-pages", (body) => ({ ...(body as object), defaults, jobs: 1 }));

    fireEvent.click(within(card).getByRole("radio", { name: /Stopped/ }));
    const title = within(card).getByLabelText("Title") as HTMLInputElement;
    expect(title.value).toBe("");
    expect(title.placeholder).toBe("This website is not available");
    fireEvent.change(title, { target: { value: "Closed for now" } });
    fireEvent.click(within(card).getByRole("button", { name: "Save pages" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PUT"));
    const body = api.changes.at(-1)?.body as { pages: Record<string, unknown> };
    expect(body.pages.stopped).toEqual({ title: "Closed for now", message: null });
    expect(body.pages.maintenance).toEqual({ title: "Back soon", message: "Northwind is updating this website. Please try again in a few minutes." });
    expect(await screen.findByText("Saved. 1 website that shows a page now gets the new page.")).toBeTruthy();
  });

  it("shows a preview of the texts that are not saved", async () => {
    const api = await signedIn("administrator");
    api.on("GET /brand/default", () => ({ name: "Cloudfactory", colour: "#1d5fd6", logo: null, supportEmail: null }));
    render(<MemoryRouter initialEntries={["/settings/brand"]}><App /></MemoryRouter>);
    await screen.findByLabelText("Title");
    const card = screen.getByRole("heading", { name: "Website pages" }).closest("section")!;
    api.on("POST /edge-pages/preview", () => ({ html: "<h1>Ready</h1>" }));
    fireEvent.click(within(card).getByRole("radio", { name: /New website/ }));
    fireEvent.change(within(card).getByLabelText("Title"), { target: { value: "Ready" } });
    fireEvent.click(within(card).getByRole("button", { name: "Preview new website page" }));
    await within(screen.getByRole("dialog")).findByTitle("Preview of the new website page");
    expect(api.changes.at(-1)).toEqual({ method: "POST", path: "/edge-pages/preview", body: { page: "newWebsite", title: "Ready", message: null } });
  });
});
