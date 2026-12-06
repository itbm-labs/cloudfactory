// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import { apiJob, fixture, panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";
import { leave } from "./OpenWebsitePage";

afterEach(() => {
  cleanup();
  reset();
  vi.restoreAllMocks();
});

/** Signs in as an owner and opens the Security tab of a website of the sample data. */
async function open(name: string): Promise<{ api: PanelApi; id: string; card: HTMLElement }> {
  const api = await signedIn("owner");
  const id = website(name).id;
  render(<MemoryRouter initialEntries={[`/websites/${id}/security`]}><App /></MemoryRouter>);
  const heading = await screen.findByRole("heading", { name: "Panel users only" });
  await waitFor(() => expect(within(heading.closest("section")!).queryByText("Loading…")).toBeNull());
  return { api, id, card: heading.closest("section")! };
}

/** The answer of the API to a change: the value of the request, and a job. */
function answer(api: PanelApi, id: string) {
  api.on(`PATCH /websites/${id}/access`, (body) => {
    const { panelOnly } = body as { panelOnly: boolean };
    return [202, { access: { panelOnly }, job: apiJob({ title: panelOnly ? "Allow only panel users" : "Allow all visitors", action: "SetWebsiteEdge", websiteId: id }) }];
  });
}

describe("a website for panel users only", () => {
  it("lets only panel users open the website", async () => {
    const { api, id, card } = await open("acme.example.com");
    answer(api, id);
    expect(within(card).getByText("Off")).toBeTruthy();
    fireEvent.click(within(card).getByRole("button", { name: "Allow only panel users" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Allow only panel users" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/websites/${id}/access`, body: { panelOnly: true } }));
    expect(await within(card).findByRole("link", { name: "Open the website" })).toBeTruthy();
    expect(within(card).getByText("On")).toBeTruthy();
  });

  it("opens the website, signs out all users and allows all visitors again", async () => {
    const { api, id, card } = await open("dashboard.acme.example.com");
    answer(api, id);
    api.on(`POST /websites/${id}/access/sign-out`, () => [202, { job: apiJob({ title: "Sign out all users of the website", action: "SetWebsiteEdge", websiteId: id }) }]);
    const link = within(card).getByRole("link", { name: "Open the website" });
    expect(link.getAttribute("href")).toBe(`/websites/${id}/open`);
    expect(link.getAttribute("target")).toBe("_blank");

    fireEvent.click(within(card).getByRole("button", { name: "Sign out all users" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Sign out all users" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "POST", path: `/websites/${id}/access/sign-out`, body: undefined }));

    fireEvent.click(within(card).getByRole("button", { name: "Allow all visitors" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Allow all visitors" }));
    await waitFor(() => expect(api.changes.at(-1)?.body).toEqual({ panelOnly: false }));
    expect(await within(card).findByRole("button", { name: "Allow only panel users" })).toBeTruthy();
  });

  it("says on the Cache tab that the website has no page cache", async () => {
    await signedIn("owner");
    const id = website("dashboard.acme.example.com").id;
    render(<MemoryRouter initialEntries={[`/websites/${id}/cache`]}><App /></MemoryRouter>);
    expect(await screen.findByText(/Only panel users can open this website, so the edge proxy keeps no pages/)).toBeTruthy();
  });
});

describe("the sign-in page of a website for panel users only", () => {
  it("gets a ticket for the address and sends the browser there", async () => {
    const api = await signedIn("owner");
    const id = website("dashboard.acme.example.com").id;
    const url = "https://dashboard.acme.example.com/.cloudfactory/sign-in?t=1.2.3.4&to=%2Freports%2F";
    api.on(`POST /websites/${id}/access/ticket`, () => [200, { url }]);
    const go = vi.spyOn(leave, "to").mockImplementation(() => undefined);
    const to = "https://dashboard.acme.example.com/reports/";
    render(<MemoryRouter initialEntries={[`/websites/${id}/open?to=${encodeURIComponent(to)}`]}><App /></MemoryRouter>);
    expect(await screen.findByRole("heading", { name: "Opening dashboard.acme.example.com" })).toBeTruthy();
    await waitFor(() => expect(go).toHaveBeenCalledWith(url));
    expect(api.changes.filter((c) => c.path.endsWith("/access/ticket"))).toEqual([{ method: "POST", path: `/websites/${id}/access/ticket`, body: { to } }]);
  });

  it("comes back to the website after a sign-in to the panel", async () => {
    const api = panelApi("owner");
    const id = fixture<{ data: { id: string; name: string }[] }>("owner", "GET /websites?perPage=100&page=1").body.data.find((w) => w.name === "dashboard.acme.example.com")!.id;
    api.on(`POST /websites/${id}/access/ticket`, () => [200, { url: "https://dashboard.acme.example.com/.cloudfactory/sign-in?t=1.2.3.4&to=%2F" }]);
    const go = vi.spyOn(leave, "to").mockImplementation(() => undefined);
    render(<MemoryRouter initialEntries={[`/websites/${id}/open`]}><App /></MemoryRouter>);
    fireEvent.change(await screen.findByLabelText("Email"), { target: { value: "owner@example.com" } });
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "password" } });
    fireEvent.click(screen.getByRole("button", { name: "Sign in" }));
    await waitFor(() => expect(go).toHaveBeenCalledWith("https://dashboard.acme.example.com/.cloudfactory/sign-in?t=1.2.3.4&to=%2F"));
  });

  it("shows the error of the panel", async () => {
    const api = await signedIn("owner");
    const id = website("acme.example.com").id;
    api.on(`POST /websites/${id}/access/ticket`, () => [409, { message: "All visitors can open this website." }]);
    const go = vi.spyOn(leave, "to").mockImplementation(() => undefined);
    render(<MemoryRouter initialEntries={[`/websites/${id}/open`]}><App /></MemoryRouter>);
    expect(await screen.findByRole("heading", { name: "You cannot open acme.example.com" })).toBeTruthy();
    expect(screen.getByText("All visitors can open this website.")).toBeTruthy();
    expect(screen.getByRole("link", { name: "Go to the website in the panel" }).getAttribute("href")).toBe(`/websites/${id}`);
    expect(go).not.toHaveBeenCalled();
  });
});
