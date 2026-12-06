import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState } from "../api/store";
import type { Role } from "../api/types";
import { reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, path: string | (() => string)): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={[typeof path === "string" ? path : path()]}><App /></MemoryRouter>);
  return api;
}
const zone = (name: string) => getState().dnsZones.find((z) => z.name === name)!;
const job = (id: string) => ({ id, title: "Send DNS zone", ref: null, action: "SetDnsZones", state: "succeeded", steps: [], step: 0, error: null, websiteId: null, serverId: null, createdAt: "2026-11-14T10:00:00+00:00", finishedAt: "2026-11-14T10:00:01+00:00" });

describe("the DNS page", () => {
  it("shows an owner only the zones of the customer, with the name servers for the registrar", async () => {
    await open("owner", "/dns");
    const page = screen.getByRole("main");
    const main = screen.getByRole("heading", { name: "DNS zones" }).closest("section")!;
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("DNS");
    expect(within(main).getByRole("link", { name: "acme.example.com" })).toBeTruthy();
    expect(within(main).getByRole("link", { name: "acme-outlet.example.com" })).toBeTruthy();
    expect(main.textContent).not.toContain("northwind.example.com");
    expect(main.textContent).toContain("Acme Ltd has 3 of");
    expect(main.textContent).toContain("Uses other name servers");
    expect(main.textContent).toContain("ns1.registrar.example, ns2.registrar.example");
    expect(within(page).getByLabelText("Name server 1").textContent).toBe("ns1.panel.example");
    expect(within(page).getByLabelText("Name server 2").textContent).toBe("ns2.panel.example");
    // A domain of a website has a link to its zone.
    const domains = screen.getByRole("heading", { name: "Domains of websites" }).closest("section")!;
    expect(within(domains).getAllByRole("link", { name: "acme.example.com" }).length).toBeGreaterThan(0);
  });

  it("shows an administrator the zones of all customers and the failed zone", async () => {
    await open("administrator", "/dns");
    const main = screen.getByRole("heading", { name: "DNS zones" }).closest("section")!;
    for (const name of ["acme.example.com", "northwind.example.com", "cornerbakery.example.org", "harbourbooks.example.net"]) {
      expect(within(main).getByRole("link", { name })).toBeTruthy();
    }
    const row = within(main).getByRole("link", { name: "harbourbooks.example.net" }).closest("tr")!;
    expect(row.textContent).toContain("Failed");
    expect(row.textContent).toContain("Harbour Books");
  });

  it("tells an administrator what to do when the panel has no DNS server", async () => {
    const api = await signedIn("administrator");
    api.change<{ data: unknown[]; nameServers: string[] }>("/dns-zones", (b) => { b.data = []; b.nameServers = []; });
    api.change<{ data: unknown[] }>("/dns-accounts", (b) => { b.data = []; });
    const { refresh } = await import("../api/store");
    await refresh();
    render(<MemoryRouter initialEntries={["/dns"]}><App /></MemoryRouter>);
    expect(screen.getByRole("main").textContent).toContain("This panel has no DNS server.");
    expect(screen.queryByRole("button", { name: "New DNS zone" })).toBeNull();
  });

  it("lets an administrator make zones at a DNS provider when the panel has no DNS server", async () => {
    const api = await signedIn("administrator");
    api.change<{ data: unknown[]; nameServers: string[] }>("/dns-zones", (b) => { b.data = []; b.nameServers = []; });
    const { refresh } = await import("../api/store");
    await refresh();
    render(<MemoryRouter initialEntries={["/dns"]}><App /></MemoryRouter>);
    expect(screen.getByRole("main").textContent).not.toContain("This panel has no DNS server.");
    fireEvent.click(screen.getByRole("button", { name: "New DNS zone" }));
    const select = within(screen.getByRole("dialog")).getByLabelText("Name servers") as HTMLSelectElement;
    const options = [...select.options].map((o) => o.textContent ?? "");
    expect(options).toContain("Cloudflare: Panel Cloudflare");
    expect(options.some((o) => o.startsWith("This panel"))).toBe(false);
  });

  it("makes a zone and opens it", async () => {
    const api = await open("owner", "/dns");
    const id = zone("acme-outlet.example.com").id;
    api.on("POST /dns-zones", () => [202, { zone: { ...(JSON.parse(JSON.stringify(zone("acme-outlet.example.com"))) as object), delegation: { state: "unknown", nameServers: [], checkedAt: null }, dnssec: { enabled: false, ds: null, dnskey: null } }, jobs: [] }]);
    fireEvent.click(screen.getByRole("button", { name: "New DNS zone" }));
    fireEvent.change(screen.getByLabelText("Domain"), { target: { value: " Acme-Outlet.example.com. " } });
    const check = screen.getByLabelText("Add the records of the DNS template") as HTMLInputElement;
    expect(check.checked).toBe(true);
    // The hint describes the check box. It is not in a field, thus it has the classes of the other help texts.
    const hint = document.getElementById(check.getAttribute("aria-describedby") ?? "");
    expect(hint?.textContent).toContain("4 records, for example the mail records of the brand.");
    expect(hint?.className).toBe("muted small");
    fireEvent.click(screen.getByRole("button", { name: "Create zone" }));
    await waitFor(() => expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("acme-outlet.example.com"));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: "/dns-zones", body: { name: "acme-outlet.example.com", applyTemplate: true } });
    expect(id).toBeTruthy();
  });

  it("makes a zone without the DNS template", async () => {
    const api = await open("owner", "/dns");
    api.on("POST /dns-zones", () => [202, { zone: { ...(JSON.parse(JSON.stringify(zone("acme-outlet.example.com"))) as object), delegation: { state: "unknown", nameServers: [], checkedAt: null }, dnssec: { enabled: false, ds: null, dnskey: null } }, template: null, jobs: [] }]);
    fireEvent.click(screen.getByRole("button", { name: "New DNS zone" }));
    fireEvent.change(screen.getByLabelText("Domain"), { target: { value: "acme-outlet.example.com" } });
    fireEvent.click(screen.getByLabelText("Add the records of the DNS template"));
    fireEvent.click(screen.getByRole("button", { name: "Create zone" }));
    await waitFor(() => expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("acme-outlet.example.com"));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: "/dns-zones", body: { name: "acme-outlet.example.com", applyTemplate: false } });
  });

  it("shows an administrator the DNS template of the customer that the zone is for", async () => {
    const api = await signedIn("administrator");
    // The default template is empty. Only the customers of Northwind Agency get a template.
    api.change<{ templateRecords: Record<string, number> }>("/dns-zones", (b) => {
      const corner = getState().customers.find((c) => c.name === "Corner Bakery")!.id;
      b.templateRecords = { [corner]: 5 };
    });
    const { refresh } = await import("../api/store");
    await refresh();
    render(<MemoryRouter initialEntries={["/dns"]}><App /></MemoryRouter>);
    api.on("POST /dns-zones", () => [202, { zone: { ...(JSON.parse(JSON.stringify(zone("cornerbakery.example.org"))) as object), delegation: { state: "unknown", nameServers: [], checkedAt: null }, dnssec: { enabled: false, ds: null, dnskey: null } }, template: null, jobs: [] }]);
    fireEvent.click(screen.getByRole("button", { name: "New DNS zone" }));
    const dialog = screen.getByRole("dialog");
    const customer = within(dialog).getByLabelText("Customer");
    fireEvent.change(customer, { target: { value: getState().customers.find((c) => c.name === "Acme Ltd")!.id } });
    expect(within(dialog).queryByLabelText("Add the records of the DNS template")).toBeNull();
    fireEvent.change(customer, { target: { value: getState().customers.find((c) => c.name === "Corner Bakery")!.id } });
    expect(dialog.textContent).toContain("5 records, for example the mail records of the brand.");
    fireEvent.click(within(dialog).getByLabelText("Add the records of the DNS template"));
    fireEvent.change(within(dialog).getByLabelText("Domain"), { target: { value: "cornerbakery.example.org" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create zone" }));
    await waitFor(() => expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: "/dns-zones", body: { name: "cornerbakery.example.org", applyTemplate: false } }));
  });

  it("shows the records of the DNS template that the new zone did not get", async () => {
    const api = await open("owner", "/dns");
    const template = {
      added: [{ line: 2, name: "@", type: "MX", value: "mail-1.panel.example", ttl: 3600, priority: 10, proxied: null }],
      skipped: [{ line: 1, text: "www 3600 CNAME acme-outlet.example.com", code: "website", reason: "The panel made the address records of this name for a website on this panel. The website keeps them." }],
    };
    api.on("POST /dns-zones", () => [202, { zone: { ...(JSON.parse(JSON.stringify(zone("acme-outlet.example.com"))) as object), delegation: { state: "unknown", nameServers: [], checkedAt: null }, dnssec: { enabled: false, ds: null, dnskey: null } }, template, jobs: [] }]);
    fireEvent.click(screen.getByRole("button", { name: "New DNS zone" }));
    fireEvent.change(screen.getByLabelText("Domain"), { target: { value: "acme-outlet.example.com" } });
    fireEvent.click(screen.getByRole("button", { name: "Create zone" }));
    const dialog = await screen.findByRole("dialog", { name: "The DNS zone is ready" });
    expect(within(dialog).getByRole("status").textContent).toBe("The zone got 1 record of the DNS template. The panel did not add 1 record of the template. You can add records to the zone yourself.");
    const row = within(dialog).getByRole("row", { name: /www 3600 CNAME/ });
    expect(row.textContent).toContain("The website keeps them.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Open the zone" }));
    await waitFor(() => expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("acme-outlet.example.com"));
  });

  it("shows the error of the API for a domain of a different customer", async () => {
    const api = await open("owner", "/dns");
    api.on("POST /dns-zones", () => [422, { message: "x", errors: { name: ["A different customer has this zone. If you control the domain, add a TXT record _cloudfactory-challenge.taken.example with the value abc at your current DNS provider, and then try again."] } }]);
    fireEvent.click(screen.getByRole("button", { name: "New DNS zone" }));
    fireEvent.change(screen.getByLabelText("Domain"), { target: { value: "taken.example" } });
    fireEvent.click(screen.getByRole("button", { name: "Create zone" }));
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("_cloudfactory-challenge.taken.example"));
  });
});

describe("the page of a DNS zone", () => {
  it("shows the records, the DS record and the state on each name server", async () => {
    await open("owner", () => `/dns/${zone("acme.example.com").id}`);
    const main = screen.getByRole("main");
    await waitFor(() => expect(main.textContent).toContain("mx1.mail.example"));
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("acme.example.com");
    expect(within(main).getByLabelText(/DS record$/).textContent).toMatch(/^acme\.example\.com\. IN DS \d+ 13 2 [0-9A-F]{64}$/);
    expect(main.textContent).toContain("Uses these name servers");
    expect(main.textContent).toContain("Has the last change");
    expect(main.textContent).toContain("Priority 10");
    expect(main.textContent).toContain("Panel: website");
    // The panel keeps the NS records: they have no menu.
    const ns = within(main).getAllByText("Panel: name server")[0].closest("tr")!;
    expect(within(ns).queryByRole("button")).toBeNull();
    // The filter shows one type.
    fireEvent.click(within(main).getByRole("button", { name: "MX" }));
    expect(main.textContent).not.toContain("Panel: name server");
    expect(main.textContent).toContain("mx2.mail.example");
  });

  it("tells the owner to change the name servers when the domain uses other name servers", async () => {
    const api = await open("owner", () => `/dns/${zone("acme-outlet.example.com").id}`);
    const main = screen.getByRole("main");
    expect(main.textContent).toContain("The domain uses other name servers.");
    expect(main.textContent).toContain("ns1.registrar.example, ns2.registrar.example");
    const id = zone("acme-outlet.example.com").id;
    api.on(`POST /dns-zones/${id}/check`, () => ({ ...(JSON.parse(JSON.stringify(zone("acme-outlet.example.com"))) as object), delegation: { state: "here", nameServers: ["ns1.panel.example", "ns2.panel.example"], checkedAt: "2026-11-14T10:00:00+00:00" }, dnssec: { enabled: false, ds: null, dnskey: null } }));
    fireEvent.click(within(main).getByRole("button", { name: "Check again" }));
    await waitFor(() => expect(main.textContent).not.toContain("The domain uses other name servers."));
    expect(main.textContent).toContain("Uses these name servers");
  });

  it("adds an MX record with a priority", async () => {
    const api = await open("owner", () => `/dns/${zone("acme.example.com").id}`);
    const id = zone("acme.example.com").id;
    await waitFor(() => expect(screen.getByRole("main").textContent).toContain("mx1.mail.example"));
    api.on(`POST /dns-zones/${id}/records`, (body) => {
      const record = { id: "new", ...(body as object), managed: null };
      // The panel reads the zone again when the job has ended.
      api.change<{ records: unknown[] }>(`/dns-zones/${id}`, (z) => { z.records.push(record); });
      return [202, { record, jobs: [job("j1")] }];
    });
    api.on("GET /jobs/j1", () => ({ data: job("j1") }));
    fireEvent.click(screen.getByRole("button", { name: "Add record" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Type"), { target: { value: "MX" } });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "news" } });
    expect(dialog.textContent).toContain("news.acme.example.com");
    fireEvent.change(within(dialog).getByLabelText("Mail server"), { target: { value: "mx3.mail.example" } });
    fireEvent.change(within(dialog).getByLabelText("Priority"), { target: { value: "30" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add record" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/dns-zones/${id}/records`, body: { type: "MX", name: "news", value: "mx3.mail.example", ttl: 3600, priority: 30 } });
    expect(screen.getByRole("main").textContent).toContain("mx3.mail.example");
  });

  it("shows the HTTPS and TLSA records, and adds an HTTPS record with the SvcPriority", async () => {
    const api = await open("owner", () => `/dns/${zone("acme.example.com").id}`);
    const id = zone("acme.example.com").id;
    const main = screen.getByRole("main");
    await waitFor(() => expect(main.textContent).toContain(". alpn=h3,h2"));
    const https = within(main).getByText(". alpn=h3,h2").closest("tr")!;
    expect(https.textContent).toContain("HTTPS");
    expect(https.textContent).toContain("Priority 1");
    const tlsa = within(main).getByText("_443._tcp").closest("tr")!;
    expect(tlsa.textContent).toContain("TLSA");
    expect(tlsa.textContent).toContain("3 1 1 2236bc74");
    fireEvent.click(within(main).getByRole("button", { name: "TLSA" }));
    expect(main.textContent).not.toContain(". alpn=h3,h2");

    api.on(`POST /dns-zones/${id}/records`, (body) => {
      const record = { id: "new", ...(body as object), managed: null };
      api.change<{ records: unknown[] }>(`/dns-zones/${id}`, (z) => { z.records.push(record); });
      return [202, { record, jobs: [job("j2")] }];
    });
    api.on("GET /jobs/j2", () => ({ data: job("j2") }));
    fireEvent.click(screen.getByRole("button", { name: "Add record" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Type"), { target: { value: "HTTPS" } });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "cdn" } });
    // The priority of an HTTPS record starts at 1. The priority 0 is the alias mode.
    const priority = within(dialog).getByLabelText("Priority (SvcPriority)") as HTMLInputElement;
    expect(priority.value).toBe("1");
    expect(dialog.textContent).toContain("0 is the alias mode");
    fireEvent.change(priority, { target: { value: "0" } });
    fireEvent.change(within(dialog).getByLabelText("Target and parameters"), { target: { value: "cdn.provider.example" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add record" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/dns-zones/${id}/records`, body: { type: "HTTPS", name: "cdn", value: "cdn.provider.example", ttl: 3600, priority: 0 } });
    fireEvent.click(within(main).getByRole("button", { name: "HTTPS" }));
    expect(within(main).getByText("cdn.provider.example").closest("tr")!.textContent).toContain("Priority 0 (alias mode)");
  });

  it("offers only the record types of the DNS provider of the zone", async () => {
    const api = await signedIn("owner");
    const id = getState().dnsZones.find((z) => z.name === "acmeshop.example.com")!.id;
    const types = ["A", "AAAA", "CNAME", "MX", "TXT", "SRV", "CAA", "NS"];
    api.change<{ data: { name: string; provider: { types: string[] } | null }[] }>("/dns-zones", (b) => { b.data.find((z) => z.name === "acmeshop.example.com")!.provider!.types = types; });
    api.change<{ provider: { types: string[] } }>(`/dns-zones/${id}`, (z) => { z.provider.types = types; });
    const { refresh } = await import("../api/store");
    await refresh();
    render(<MemoryRouter initialEntries={[`/dns/${id}`]}><App /></MemoryRouter>);
    await waitFor(() => expect(screen.getByRole("main").textContent).toContain("mx1.mail.example"));
    fireEvent.click(screen.getByRole("button", { name: "Add record" }));
    const dialog = screen.getByRole("dialog");
    const options = within(within(dialog).getByLabelText("Type")).getAllByRole("option").map((o) => o.textContent);
    expect(options).toEqual(types);
    expect(dialog.textContent).toContain("Cloudflare does not take all the record types.");
  });

  it("shows the proxied records of a zone at Cloudflare, and turns on the proxy of a record", async () => {
    const api = await open("owner", () => `/dns/${zone("acmeshop.example.com").id}`);
    const id = zone("acmeshop.example.com").id;
    const main = screen.getByRole("main");
    await waitFor(() => expect(main.textContent).toContain("198.51.100.40"));
    const apex = within(main).getByText("198.51.100.40").closest("tr")!;
    expect(apex.textContent).toContain("Proxied");
    expect(apex.textContent).toContain("Automatic5 minutes without the proxy");
    const www = within(main).getByText("acmeshop.example.com", { selector: "code" }).closest("tr")!;
    expect(www.textContent).not.toContain("Proxied");

    // A record that cannot use the proxy has no switch.
    fireEvent.click(screen.getByRole("button", { name: "Add record" }));
    let dialog = screen.getByRole("dialog");
    expect(within(dialog).getByRole("switch", { name: "Proxy through Cloudflare" }).getAttribute("aria-checked")).toBe("false");
    fireEvent.change(within(dialog).getByLabelText("Type"), { target: { value: "MX" } });
    expect(within(dialog).queryByRole("switch")).toBeNull();
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));

    api.on(`PATCH /dns-zones/${id}/records/*`, (body) => [202, { record: { id: "x", name: "www", type: "CNAME", value: "acmeshop.example.com", ttl: 300, priority: null, managed: null, ...(body as object) }, jobs: [job("j3")] }]);
    api.on("GET /jobs/j3", () => ({ data: job("j3") }));
    fireEvent.click(within(www).getByRole("button", { name: "Actions for the CNAME record www" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change" }));
    dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("switch", { name: "Proxy through Cloudflare" }));
    expect(dialog.textContent).toContain("Cloudflare uses an automatic TTL while the proxy is on.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Save record" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toMatchObject({ method: "PATCH", body: { name: "www", value: "acmeshop.example.com", ttl: 300, proxied: true } });
  });

  it("has no proxy switch in a zone on the DNS servers of the panel", async () => {
    const api = await open("owner", () => `/dns/${zone("acme.example.com").id}`);
    await waitFor(() => expect(screen.getByRole("main").textContent).toContain("mx1.mail.example"));
    expect(screen.getByRole("main").textContent).not.toContain("Proxied");
    fireEvent.click(screen.getByRole("button", { name: "Add record" }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).queryByRole("switch")).toBeNull();
    fireEvent.change(within(dialog).getByLabelText("IPv4 address"), { target: { value: "203.0.113.20" } });
    api.on(`POST /dns-zones/${zone("acme.example.com").id}/records`, () => [422, { message: "x", errors: { value: ["Stop here."] } }]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Add record" }));
    await waitFor(() => expect(dialog.textContent).toContain("Stop here."));
    expect(api.changes.at(-1)!.body).not.toHaveProperty("proxied");
  });

  it("shows the error of a field of a record", async () => {
    const api = await open("owner", () => `/dns/${zone("acme.example.com").id}`);
    const id = zone("acme.example.com").id;
    api.on(`POST /dns-zones/${id}/records`, () => [422, { message: "x", errors: { value: ["Type an IPv4 address, for example 203.0.113.10."] } }]);
    fireEvent.click(screen.getByRole("button", { name: "Add record" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("IPv4 address"), { target: { value: "nope" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add record" }));
    await waitFor(() => expect(dialog.textContent).toContain("Type an IPv4 address"));
    expect((api.changes.at(-1)!.body as { priority?: number }).priority).toBeUndefined();
  });

  it("warns before it turns off DNSSEC", async () => {
    const api = await open("owner", () => `/dns/${zone("acme.example.com").id}`);
    const id = zone("acme.example.com").id;
    api.on(`PUT /dns-zones/${id}/dnssec`, () => [202, { zone: { ...(JSON.parse(JSON.stringify(zone("acme.example.com"))) as object), delegation: { state: "here", nameServers: [], checkedAt: null }, dnssec: { enabled: false, ds: null, dnskey: null }, records: [] }, jobs: [] }]);
    fireEvent.click(screen.getByRole("button", { name: "Turn off" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("First remove the DS record at the registrar");
    fireEvent.click(within(dialog).getByRole("button", { name: "Turn off DNSSEC" }));
    await waitFor(() => expect(screen.getByRole("button", { name: "Turn on" })).toBeTruthy());
    expect(api.changes.at(-1)).toMatchObject({ method: "PUT", body: { enabled: false } });
  });

  it("shows the change of the DNSSEC key, stops it and starts it again", async () => {
    // The test gives its own key change, so it does not depend on the demo data of the fixtures.
    const api = await signedIn("owner");
    const id = zone("acme.example.com").id;
    const ds = (keyTag: number) => ({ keyTag, algorithm: 13, digestType: 2, digest: `AB${keyTag}`, record: `acme.example.com. IN DS ${keyTag} 13 2 AB${keyTag}` });
    const [oldDs, newDs] = [ds(11111), ds(22222)];
    api.change<{ dnssec: object }>(`/dns-zones/${id}`, (z) => {
      z.dnssec = { ...z.dnssec, ds: newDs, rollover: { step: "submit", startedAt: "2026-11-14T05:00:00+00:00", until: null, newDs, oldDs }, parent: { state: "ok", keyTags: [oldDs.keyTag], otherKeyTags: [], checkedAt: "2026-11-14T09:51:00+00:00" } };
    });
    render(<MemoryRouter initialEntries={[`/dns/${id}`]}><App /></MemoryRouter>);
    const card = screen.getByRole("heading", { name: "DNSSEC" }).closest("section")!;
    // The panel waits for the new DS record at the registry.
    await waitFor(() => expect(within(card).getByRole("list", { name: "Steps of the change of the key" })).toBeTruthy());
    const steps = within(card).getByRole("list", { name: "Steps of the change of the key" });
    expect(within(steps).getAllByRole("listitem").map((li) => li.textContent)).toEqual([
      "Publish the new key on the DNS serversDone", "Give the new DS record to the registrarIn progress", "Sign with both keys, then remove the old keyNot started",
    ]);
    expect(card.textContent).toContain("Give the new DS record below to the registrar of the domain.");
    expect(within(card).getByLabelText("New DS record").textContent).toBe(newDs.record);
    expect(card.textContent).toContain(`Has the DS recordFor key ${oldDs.keyTag}.`);
    expect(within(card).queryByRole("button", { name: "Change key" })).toBeNull();

    // The answer of the change, and the zone that the page reads after the jobs.
    const answer = (dnssec: object) => {
      api.change<{ dnssec: object }>(`/dns-zones/${id}`, (z) => { z.dnssec = { ...z.dnssec, ...dnssec }; });
      return [202, { zone: { ...(JSON.parse(JSON.stringify(zone("acme.example.com"))) as object), delegation: { state: "here", nameServers: [], checkedAt: null }, dnssec: { ...(JSON.parse(JSON.stringify(zone("acme.example.com").dnssec)) as object), ...dnssec } }, jobs: [] }];
    };
    api.on(`DELETE /dns-zones/${id}/dnssec/rollover`, () => answer({ ds: oldDs, rollover: null }));
    fireEvent.click(within(card).getByRole("button", { name: "Stop the change" }));
    let dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("Do not stop the change if you removed the old DS record at the registrar.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Stop the change" }));
    await waitFor(() => expect(within(card).getByLabelText("DS record").textContent).toBe(oldDs.record));
    expect(api.changes.at(-1)).toMatchObject({ method: "DELETE", path: `/dns-zones/${id}/dnssec/rollover` });
    expect(card.textContent).toContain("Give this DS record to the registrar of the domain.");

    api.on(`POST /dns-zones/${id}/dnssec/rollover`, () => answer({ ds: oldDs, rollover: { step: "publish", startedAt: "2026-11-14T10:00:00+00:00", until: null, newDs, oldDs } }));
    fireEvent.click(within(card).getByRole("button", { name: "Change key" }));
    dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("You can stop the change until the registry has the new DS record.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Change the key" }));
    await waitFor(() => expect(card.textContent).toContain("Do not change the DS record at the registrar yet."));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/dns-zones/${id}/dnssec/rollover` });
    expect(card.textContent).toContain("The next step starts 3 hours after each DNS server has the new key.");
    expect(within(card).getByLabelText("DS record").textContent).toBe(oldDs.record);
  });

  it("tells the owner when the registry has a DS record for a different key", async () => {
    const api = await signedIn("owner");
    const id = zone("acme.example.com").id;
    api.change<{ dnssec: object }>(`/dns-zones/${id}`, (z) => { z.dnssec = { ...z.dnssec, rollover: null, parent: { state: "other", keyTags: [], otherKeyTags: [4242], checkedAt: "2026-11-14T10:00:00+00:00" } }; });
    render(<MemoryRouter initialEntries={[`/dns/${id}`]}><App /></MemoryRouter>);
    const card = screen.getByRole("heading", { name: "DNSSEC" }).closest("section")!;
    await waitFor(() => expect(card.textContent).toContain("Wrong DS record"));
    expect(card.textContent).toContain("Wrong DS record");
    expect(card.textContent).toContain("The DS record is for key 4242, which the zone does not have.");
  });

  it("shows the cause and sends a failed zone again", async () => {
    const api = await open("administrator", () => `/dns/${zone("harbourbooks.example.net").id}`);
    const id = zone("harbourbooks.example.net").id;
    const main = screen.getByRole("main");
    expect(main.textContent).toContain("A DNS server does not have the last change.");
    expect(main.textContent).toContain("Could not load the last change");
    api.on(`POST /dns-zones/${id}/sync`, () => [202, { zone: { ...(JSON.parse(JSON.stringify(zone("harbourbooks.example.net"))) as object), status: "updating", delegation: { state: "here", nameServers: [], checkedAt: null }, dnssec: { enabled: false, ds: null, dnskey: null } }, jobs: [] }]);
    fireEvent.click(within(main).getByRole("button", { name: "Send again now" }));
    await waitFor(() => expect(main.textContent).not.toContain("A DNS server does not have the last change."));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/dns-zones/${id}/sync` });
  });

  it("shows a preview of an import, and then imports the records", async () => {
    const api = await open("owner", () => `/dns/${zone("acme.example.com").id}`);
    const id = zone("acme.example.com").id;
    const file = "www 300 IN CNAME acme.example.com.\nshop 30 IN A 192.0.2.40\n10 IN PTR host.acme.example.com.";
    const added = [
      { line: 1, name: "www", type: "CNAME", value: "acme.example.com", ttl: 300, priority: null, note: null },
      { line: 2, name: "shop", type: "A", value: "192.0.2.40", ttl: 60, priority: null, note: "The TTL was 30 seconds. The panel uses 60 seconds." },
    ];
    const skipped = [{ line: 3, text: "10 IN PTR host.acme.example.com.", code: "type", reason: "The panel does not have records of the type PTR." }];
    const zoneBody = () => JSON.parse(JSON.stringify(zone("acme.example.com"))) as object;
    api.on(`POST /dns-zones/${id}/import`, (body) => {
      const dryRun = (body as { dryRun: boolean }).dryRun;
      return [dryRun ? 200 : 202, { dryRun, added, existing: 1, skipped, zone: { ...zoneBody(), delegation: { state: "here", nameServers: [], checkedAt: null }, dnssec: { enabled: false, ds: null, dnskey: null } }, jobs: [] }];
    });
    fireEvent.click(screen.getByRole("button", { name: "Import" }));
    const dialog = screen.getByRole("dialog");
    expect((within(dialog).getByRole("button", { name: "Preview" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(within(dialog).getByLabelText("Zone file"), { target: { value: file } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Preview" }));
    await waitFor(() => expect(dialog.textContent).toContain("2 records to add."));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/dns-zones/${id}/import`, body: { zoneFile: file, dryRun: true } });
    expect(dialog.textContent).toContain("1 record is in the zone already.");
    expect(dialog.textContent).toContain("The panel does not import 1 line.");
    expect(dialog.textContent).toContain("The TTL was 30 seconds. The panel uses 60 seconds.");
    expect(dialog.textContent).toContain("The panel does not have records of the type PTR.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Import 2 records" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/dns-zones/${id}/import`, body: { zoneFile: file, dryRun: false } });
  });

  it("does not show an owner the zone of a different customer", async () => {
    const admin = await signedIn("administrator");
    void admin;
    const other = zone("northwind.example.com").id;
    reset();
    await open("owner", `/dns/${other}`);
    expect(screen.getByRole("main").textContent).toContain("This DNS zone does not exist");
  });
});
