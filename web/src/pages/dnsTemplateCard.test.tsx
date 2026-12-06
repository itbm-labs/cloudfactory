// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { DnsTemplate, DnsTemplateRecord } from "../api/dnsTemplates";
import type { Role } from "../api/types";
import { fixture, reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, path: string): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={[path]}><App /></MemoryRouter>);
  return api;
}

/** The card, after it loaded the template. */
async function card() {
  const table = await screen.findByRole("table", { name: "Records of the DNS template" });
  return within(table.closest("section")!);
}

const rows = (c: { getAllByRole: (role: "row") => HTMLElement[] }) => c.getAllByRole("row").slice(1).map((r) => r.textContent);
const put = (api: PanelApi) => api.changes.find((c) => c.method === "PUT")?.body as { records: DnsTemplateRecord[] } | undefined;

describe("the DNS template of a reseller", () => {
  it("shows the records and the variables, and saves the changed list", async () => {
    const api = await open("reseller", "/brand");
    const saved = fixture<DnsTemplate>("reseller", "GET /brand/dns-template").body;
    api.on("PUT /brand/dns-template", (body) => ({ ...saved, records: (body as { records: DnsTemplateRecord[] }).records, updatedAt: "2026-11-14T11:00:00+00:00" }));
    let c = await card();
    expect(rows(c)).toHaveLength(5);
    expect(rows(c)[1]).toContain("{mailHost}");
    expect(rows(c)[1]).toContain("Priority 10");
    expect(c.getByText("mail.northwind.example.com", { selector: "li code" })).toBeTruthy();
    expect((c.getByRole("button", { name: "Save template" }) as HTMLButtonElement).disabled).toBe(true);
    // A record of a type with no proxy shows a dash in the column of the proxy.
    const proxyCells = c.getAllByRole("row").slice(1).map((r) => r.querySelectorAll("td")[5].textContent);
    expect(proxyCells.slice(0, 2)).toEqual(["Off", "–"]);

    // Add an A record with the variable {ipv4}.
    fireEvent.click(c.getByRole("button", { name: "Add record" }));
    let dialog = within(screen.getByRole("dialog", { name: "Add a record to the template" }));
    expect((dialog.getByLabelText("IPv4 address") as HTMLInputElement).placeholder).toBe("{ipv4}");
    fireEvent.change(dialog.getByLabelText("Name"), { target: { value: "shop" } });
    fireEvent.click(dialog.getByRole("button", { name: "Add record" }));
    expect(dialog.getByText("Enter a value.")).toBeTruthy();
    fireEvent.change(dialog.getByLabelText("IPv4 address"), { target: { value: "{ipv4}" } });
    const proxy = dialog.getByLabelText("Use the proxy of the DNS provider");
    const proxyHint = document.getElementById(proxy.getAttribute("aria-describedby") ?? "");
    expect(proxyHint?.textContent).toContain("Only for a zone at a DNS provider with a proxy");
    expect(proxyHint?.className).toBe("muted small");
    fireEvent.click(proxy);
    fireEvent.click(dialog.getByRole("button", { name: "Add record" }));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(rows(c)).toHaveLength(6);
    expect(c.getByText("You have changes that are not saved.")).toBeTruthy();

    // Change the priority of the MX record.
    fireEvent.click(c.getByRole("button", { name: "Actions for the MX record @" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change" }));
    dialog = within(screen.getByRole("dialog", { name: "Change the MX record @" }));
    fireEvent.change(dialog.getByLabelText("Priority"), { target: { value: "20" } });
    fireEvent.click(dialog.getByRole("button", { name: "Change record" }));

    // Remove the CAA record.
    fireEvent.click(c.getByRole("button", { name: "Actions for the CAA record @" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    expect(rows(c)).toHaveLength(5);

    fireEvent.click(c.getByRole("button", { name: "Save template" }));
    // The form starts again with the saved records.
    expect((await screen.findByText("Saved.")).getAttribute("role")).toBe("status");
    c = await card();
    const records = put(api)!.records;
    expect(api.changes.find((x) => x.method === "PUT")?.path).toBe("/brand/dns-template");
    expect(records.map((r) => `${r.name} ${r.type}`)).toEqual(["www CNAME", "@ MX", "@ TXT", "_dmarc TXT", "shop A"]);
    expect(records[1]).toMatchObject({ value: "{mailHost}", priority: 20 });
    expect(records[4]).toEqual({ name: "shop", type: "A", ttl: 3600, value: "{ipv4}", priority: null, proxied: true });
    expect(c.queryByText("You have changes that are not saved.")).toBeNull();
  });

  it("shows the error of a record next to the record, with the numbers of the records", async () => {
    const api = await open("reseller", "/brand");
    api.on("PUT /brand/dns-template", () => [422, { message: "x", errors: { "records.2.value": ["Record 2 (@ MX 10 {mailHost}) has the same name."] } }]);
    const c = await card();
    expect(c.getAllByRole("columnheader")[0].textContent).toBe("#");
    expect(c.getAllByRole("row").slice(1).map((r) => r.querySelector("td")?.textContent)).toEqual(["1", "2", "3", "4", "5"]);
    fireEvent.click(c.getByRole("button", { name: "Actions for the CAA record @" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    fireEvent.click(c.getByRole("button", { name: "Save template" }));
    const alert = await c.findByRole("alert");
    expect(alert.textContent).toBe("Record 2 (@ MX 10 {mailHost}) has the same name.");
    const row = alert.closest("tr")!;
    expect(row.querySelector("td")?.textContent).toBe("3");
    expect(row.textContent).toContain("v=spf1 mx include:_spf.northwind.example.com -all");
  });

  it("tells a reseller with no template which records its zones get", async () => {
    const api = await signedIn("reseller");
    const saved = fixture<DnsTemplate>("reseller", "GET /brand/dns-template").body;
    api.on("GET /brand/dns-template", () => ({ ...saved, records: [], updatedAt: null }));
    render(<MemoryRouter initialEntries={["/brand"]}><App /></MemoryRouter>);
    const c = await card();
    expect(c.getByText("You have no template. New zones get the 4 records of the template of your provider.")).toBeTruthy();
    expect(c.getByText("No records.")).toBeTruthy();
  });
});

describe("the default DNS template", () => {
  it("lets the administrator remove the default template in Settings", async () => {
    const api = await signedIn("administrator");
    api.on("GET /brand/default", () => ({ name: "Cloudfactory", colour: "#1d5fd6", logo: null, supportEmail: null }));
    const saved = fixture<DnsTemplate>("administrator", "GET /brand/default/dns-template").body;
    api.on("PUT /brand/default/dns-template", () => ({ ...saved, records: [], updatedAt: "2026-11-14T11:00:00+00:00" }));
    render(<MemoryRouter initialEntries={["/settings/brand"]}><App /></MemoryRouter>);
    const c = await card();
    expect(rows(c)).toHaveLength(4);
    expect(c.getByText(/A reseller can set its own template/)).toBeTruthy();
    for (const label of ["Actions for the CNAME record www", "Actions for the MX record @", "Actions for the TXT record @", "Actions for the TXT record _dmarc"]) {
      fireEvent.click(c.getByRole("button", { name: label }));
      fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    }
    fireEvent.click(c.getByRole("button", { name: "Save template" }));
    await screen.findByText("Saved.");
    expect(api.changes.find((x) => x.method === "PUT")).toMatchObject({ path: "/brand/default/dns-template", body: { records: [] } });
    expect((await card()).getByText("No records.")).toBeTruthy();
  });
});
