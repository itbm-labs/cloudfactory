// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState, refresh, showDnsZone, signIn } from "../api/store";
import { panelApi, reset, signedIn, website } from "../test/panelApi";

const FAILED = [500, { message: "Server Error" }] as [number, unknown];
const show = (path: string) => render(<MemoryRouter initialEntries={[path]}><App /></MemoryRouter>);
const message = () => screen.getByText("The panel could not load some data.").closest<HTMLElement>("[role=status]")!;

afterEach(() => { cleanup(); reset(); });

/** Signs in while some requests fail, so the panel never has their data. */
async function signedInWith(failing: string[]) {
  const api = panelApi("owner");
  for (const path of failing) api.on(`GET ${path}`, () => FAILED);
  await signIn("owner@example.com", "password");
  return api;
}

describe("a request that fails in the first load", () => {
  it("shows the error, and not an empty list", async () => {
    await signedInWith(["/mail/domains", "/mail/mailboxes"]);
    show("/email");
    expect(message().textContent).toContain("Server Error");
    expect(message().textContent).toContain("Not loaded: Mail domains, Mailboxes.");
    expect(message().className).toContain("alert-danger");
    expect(screen.queryByText(/No mail domains/)).toBeNull();
    expect(screen.getAllByText("The panel could not load this list.").length).toBeGreaterThan(0);
  });

  it("goes away after Try again", async () => {
    let fails = true;
    const api = panelApi("owner");
    api.on("GET /networks", () => (fails ? FAILED : { data: [] }));
    await signIn("owner@example.com", "password");
    show("/networks");
    fails = false;
    fireEvent.click(within(message()).getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(screen.queryByText("The panel could not load some data.")).toBeNull());
    expect(screen.getByText("No networks.")).toBeTruthy();
  });

  it("does not say that an item does not exist", async () => {
    await signedInWith(["/dns-zones"]);
    show("/dns/zone-1");
    expect(screen.getByRole("heading", { name: "The panel could not load the DNS zones" })).toBeTruthy();
  });

  it("names the databases and the backups of a website", async () => {
    await signedInWith(["/websites/*/databases", "/websites/*/snapshots"]);
    show(`/websites/${getState().websites[0].id}/databases`);
    expect(message().textContent).toContain("Not loaded: Backups, Databases.");
    expect(screen.queryByText("No databases.")).toBeNull();
  });
});

describe("a request that fails in a later load", () => {
  it("keeps the data of the earlier load, and says so", async () => {
    const api = await signedIn("owner");
    const { mailDomains, databases, snapshots } = getState();
    expect(mailDomains.length).toBeGreaterThan(0);
    for (const path of ["/mail/domains", "/websites/*/databases", "/websites/*/snapshots"]) api.on(`GET ${path}`, () => FAILED);
    await refresh();
    // A second failure does not change the result.
    await refresh();
    expect(getState()).toMatchObject({ mailDomains, databases, snapshots });
    show("/email");
    expect(message().textContent).toContain("Not up to date: Backups, Databases, Mail domains.");
    expect(message().className).toContain("alert-warning");
  });

  it("removes data that the user can no longer see, with no error", async () => {
    const api = await signedIn("owner");
    api.on("GET /mail/domains", () => [403, { message: "The token does not have the scope." }]);
    await refresh();
    expect(getState().mailDomains).toEqual([]);
    expect(getState().loadFailures).toEqual([]);
  });

  it("ignores a website that a different user deleted", async () => {
    const api = await signedIn("owner");
    api.on(`GET /websites/${website(getState().websites[0].name).id}/databases`, () => [404, { message: "Not found." }]);
    await refresh();
    expect(getState().loadFailures).toEqual([]);
  });
});

it("shows the error of the records of a DNS zone", async () => {
  const api = await signedIn("owner");
  const zone = getState().dnsZones[0];
  api.on(`GET /dns-zones/${zone.id}`, () => FAILED);
  await showDnsZone(zone.id);
  show(`/dns/${zone.id}`);
  expect(message().textContent).toContain("Not loaded: DNS records.");
  expect(screen.queryByText("Loading the records…")).toBeNull();
});

describe("a card that loads its own data", () => {
  it("shows the error in place of no card", async () => {
    const api = await signedIn("owner");
    api.on("GET /plan-features", () => FAILED);
    show("/account");
    expect((await screen.findByText("The panel could not load the features of the plan.")).closest("[role=alert]")?.textContent).toContain("Server Error");
  });

  it("shows nothing when the user has no access", async () => {
    const api = await signedIn("owner");
    api.on("GET /plan-features", () => [403, { message: "No access." }]);
    show("/account");
    await waitFor(() => expect(screen.queryByText("Loading…")).toBeNull());
    expect(screen.queryByText("The panel could not load the features of the plan.")).toBeNull();
  });
});
