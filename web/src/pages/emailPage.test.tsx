// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { getState } from "../api/store";
import type { Role } from "../api/types";
import { apiJob, refresh, reset, signedIn, type PanelApi } from "../test/panelApi";
import { autoresponderState, dayBoundary, localDay } from "./Autoresponder";
import { EmailPage } from "./EmailPage";
import { restoreSummary } from "./MailboxBackups";
import { ServersPage } from "./ServersPage";

afterEach(() => {
  cleanup();
  reset();
});

// The owner of the sample data is a user of Acme Ltd. Acme has the mail domain acme.example.com.
const open = async (role: Role): Promise<PanelApi> => {
  const api = await signedIn(role);
  render(<MemoryRouter><EmailPage /></MemoryRouter>);
  return api;
};
const row = (name: string) => screen.getAllByRole("row").find((r) => r.querySelector("strong")?.textContent === name)!;
const menu = (r: HTMLElement, item: string) => {
  fireEvent.click(within(r).getByRole("button", { name: /^Actions for/ }));
  fireEvent.click(within(r).getByRole("menuitem", { name: item }));
};
const domain = (name: string) => getState().mailDomains.find((d) => d.name === name)!;
type List = { data: Record<string, unknown>[] };
const apiDomain = (name: string, over: Record<string, unknown> = {}) => ({ ...domain(name), dnsCheckedAt: domain(name).dnsCheckedAt ?? null, ...over });

const tab = (name: RegExp) => fireEvent.click(screen.getByRole("button", { name }));
const banner = () => screen.getAllByRole("status").find((s) => s.classList.contains("alert"))!;
const boxes = () => screen.getAllByRole("row").filter((r) => r.querySelector(".mailbox-name")).map((r) => r.querySelector("strong")!.textContent);

describe("the email page", () => {
  it("shows each mailbox with its aliases, and the forwarders and the domains in their own tabs", async () => {
    await open("owner");
    const info = row("info@acme.example.com");
    expect(info.textContent).toContain("1.2 GB of 5 GB");
    expect(within(info).getByRole("meter", { name: "Storage: 1.2 GB of 5 GB" })).toBeTruthy();
    expect(screen.getByText(/Acme Ltd has \d+ of 100 mailboxes/)).toBeTruthy();
    // The alias hello@ is an address of the mailbox info@: it is with that mailbox.
    expect(screen.queryByText("hello@acme.example.com")).toBeNull();
    fireEvent.click(within(info).getByRole("button", { name: /1 alias/ }));
    expect(within(screen.getByRole("group", { name: "Aliases of info@acme.example.com" })).getByText("hello@acme.example.com")).toBeTruthy();
    expect(row("olu@acme.example.com").textContent).toContain("Encrypted");

    tab(/^Forwarders \(1\)/);
    expect(row("team@acme.example.com").textContent).toContain("morgan@partner.example.net");
    tab(/^Domains \(1\)/);
    const acme = row("acme.example.com");
    expect(acme.textContent).toContain("Active");
    expect(acme.textContent).toContain("Ready");
    // An owner does not see the hint for the administrator.
    expect(screen.queryByText(/No server has email turned on/)).toBeNull();
  });

  it("shows 25 mailboxes on a page, and finds a mailbox by its address or by an alias", async () => {
    await open("administrator");
    expect(boxes()).toHaveLength(25);
    expect(screen.getByRole("navigation", { name: "Pages of mailboxes" }).textContent).toContain("1 to 25 of 187 mailboxes");
    fireEvent.click(screen.getByRole("button", { name: "Next" }));
    expect(screen.getByRole("navigation", { name: "Pages of mailboxes" }).textContent).toContain("Page 2 of 8");

    const search = screen.getByRole("searchbox", { name: "Search mailboxes and aliases" });
    fireEvent.change(search, { target: { value: "Okoro" } });
    expect(boxes()).toHaveLength(12);
    expect(screen.getByRole("navigation", { name: "Pages of mailboxes" }).textContent).toContain("12 mailboxes found in 187");
    // The alias "support" is an address of ada.adams: the search shows that mailbox with its aliases.
    fireEvent.change(search, { target: { value: "support" } });
    expect(boxes()).toEqual(["ada.adams@northwind.example.com"]);
    expect(screen.getByRole("group", { name: "Aliases of ada.adams@northwind.example.com" }).textContent).toContain("support@northwind.example.com");
    fireEvent.change(search, { target: { value: "nobody-has-this" } });
    expect(screen.getByText(/No mailbox and no alias has/)).toBeTruthy();

    // The filter shows the mailboxes of one domain.
    fireEvent.change(search, { target: { value: "" } });
    fireEvent.change(screen.getByRole("combobox", { name: "Mail domain" }), { target: { value: domain("cornerbakery.example.org").id } });
    expect(boxes()).toEqual(["hello@cornerbakery.example.org", "orders@cornerbakery.example.org"]);
    // The number of mailboxes of a domain opens the mailboxes of that domain.
    tab(/^Domains/);
    fireEvent.click(screen.getByRole("button", { name: "Show the 4 mailboxes of acme.example.com" }));
    expect(boxes()).toHaveLength(4);
  });

  it("shows the DNS records of a domain and the settings for a mail program", async () => {
    const api = await open("administrator");
    tab(/^Domains/);
    // The sample data has a domain with no DKIM record in the DNS.
    const bakery = row("cornerbakery.example.org");
    expect(bakery.textContent).toMatch(/\d of \d records found/);
    menu(bakery, "Show DNS records");
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("v=spf1 mx -all");
    expect(dialog.textContent).toContain("Missing");
    expect(dialog.textContent).toContain("IMAP, server mail-1.panel.example, port 993");
    // The webmail is on the host name of the mail server.
    expect(within(dialog).getByRole("link", { name: "https://mail-1.panel.example" }).getAttribute("href")).toBe("https://mail-1.panel.example/");
    api.on("POST /mail/domains/*/check", () => apiDomain("cornerbakery.example.org", { dnsReady: true, records: domain("cornerbakery.example.org").records.map((r) => ({ ...r, found: true })) }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Check DNS now" }));
    await waitFor(() => expect(row("cornerbakery.example.org").textContent).toContain("Ready"));
    expect(screen.getByRole("dialog").textContent).not.toContain("Missing");
  });

  it("adds a mail domain, and shows the DNS record that proves who controls the domain", async () => {
    const api = await open("owner");
    tab(/^Domains/);
    fireEvent.click(screen.getByRole("button", { name: "Add mail domain" }));
    const dialog = screen.getByRole("dialog");
    api.on("POST /mail/domains", () => [422, { message: "Show that you control this domain.", errors: { name: ["Show that you control this domain."] }, verification: { type: "TXT", name: "_cloudfactory-challenge.shop.example.com", value: "cf-123" } }]);
    fireEvent.change(within(dialog).getByLabelText("Domain"), { target: { value: "Shop.example.com" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add mail domain" }));
    await waitFor(() => expect(dialog.textContent).toContain("_cloudfactory-challenge.shop.example.com"));
    expect(dialog.textContent).toContain("cf-123");

    const added = apiDomain("acme.example.com", { id: "new-domain", name: "shop.example.com", status: "pending", records: [], dnsReady: false, mailboxes: 0, aliases: 0 });
    // The panel loads its lists again after each change.
    api.change<List>("/mail/domains", (b) => b.data.push(added));
    api.on("POST /mail/domains", () => [202, { mailDomain: added, job: apiJob({ id: "job-md", action: "SetMailDomain" }) }]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Add domain again" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: "/mail/domains", body: { name: "shop.example.com" } });
    expect(row("shop.example.com").textContent).toContain("Setting up");
  });

  it("makes a mailbox and shows its password one time", async () => {
    const api = await open("owner");
    const box = getState().mailboxes[0];
    const added = { ...box, id: "new-box", address: "jo@acme.example.com", localPart: "jo", status: "pending", usedBytes: null, quotaBytes: 2147483648 };
    api.change<List>("/mail/mailboxes", (b) => b.data.push(added));
    api.on("POST /mail/mailboxes", () => [202, { mailbox: added, password: "tidy-lamp-river-42", job: apiJob({ id: "job-mb", action: "SetMailbox" }) }]);
    fireEvent.click(screen.getByRole("button", { name: "New mailbox" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Address"), { target: { value: "Jo" } });
    fireEvent.change(within(dialog).getByLabelText("Size (GB)"), { target: { value: "2" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create mailbox" }));
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("tidy-lamp-river-42"));
    expect(screen.getByRole("dialog").textContent).toContain("Password of jo@acme.example.com");
    expect(api.changes.at(-1)).toMatchObject({ body: { domainId: domain("acme.example.com").id, localPart: "jo", quotaBytes: 2147483648 } });
    fireEvent.click(screen.getByRole("button", { name: "I copied the password" }));
    expect(screen.queryByText("tidy-lamp-river-42")).toBeNull();
    expect(row("jo@acme.example.com").textContent).toContain("Setting up");
  });

  it("gives a mailbox a new password, and removes a mailbox", async () => {
    const api = await open("owner");
    const info = getState().mailboxes.find((m) => m.address === "info@acme.example.com")!;
    api.on(`PATCH /mail/mailboxes/${info.id}`, () => [202, { mailbox: info, password: "new-secret-77", job: apiJob({ id: "job-pw", action: "SetMailbox" }) }]);
    menu(row("info@acme.example.com"), "New password");
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("new-secret-77"));
    expect(api.changes.at(-1)).toMatchObject({ method: "PATCH", body: { newPassword: true } });
    fireEvent.click(screen.getByRole("button", { name: "I copied the password" }));

    api.change<List>("/mail/mailboxes", (b) => { b.data.find((m) => m.id === info.id)!.status = "removing"; });
    api.on(`DELETE /mail/mailboxes/${info.id}`, () => [202, { job: apiJob({ id: "job-rm", action: "DeleteMailbox" }) }]);
    menu(row("info@acme.example.com"), "Remove");
    expect(screen.getByRole("dialog").textContent).toContain("all its messages");
    // The aliases of the mailbox go with it.
    expect(screen.getByRole("dialog").textContent).toContain("also removes the aliases of the mailbox: hello@acme.example.com");
    fireEvent.click(screen.getByRole("button", { name: "Remove mailbox" }));
    await waitFor(() => expect(row("info@acme.example.com").textContent).toContain("Removing"));
  });

  it("adds an alias to a mailbox, and removes an alias", async () => {
    const api = await open("owner");
    const alias = getState().mailAliases.find((a) => a.address === "hello@acme.example.com")!;
    api.on("POST /mail/aliases", (body) => {
      const input = body as { localPart: string };
      const added = { ...alias, id: `new-${input.localPart}`, address: `${input.localPart}@acme.example.com`, ...input, status: "pending" };
      api.change<List>("/mail/aliases", (b) => b.data.push(added));
      return [202, { mailAlias: added, job: apiJob({ id: "job-al", action: "SetMailAlias" }) }];
    });
    menu(row("sales@acme.example.com"), "Add alias");
    const panel = screen.getByRole("group", { name: "Aliases of sales@acme.example.com" });
    // With no name, the form does not send.
    expect((within(panel).getByRole("button", { name: "Add alias" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(within(panel).getByLabelText("New alias"), { target: { value: "Orders" } });
    fireEvent.click(within(panel).getByRole("button", { name: "Add alias" }));
    await waitFor(() => expect(panel.textContent).toContain("orders@acme.example.com"));
    expect(api.changes.at(-1)).toMatchObject({ body: { domainId: domain("acme.example.com").id, localPart: "orders", kind: "alias", destinations: ["sales@acme.example.com"] } });
    expect(row("sales@acme.example.com").textContent).toContain("1 alias");

    api.on(`DELETE /mail/aliases/${alias.id}`, () => {
      api.change<List>("/mail/aliases", (b) => { b.data = b.data.filter((a) => a.id !== alias.id); });
      return [202, { job: apiJob({ id: "job-ar", action: "DeleteMailAlias" }) }];
    });
    fireEvent.click(within(row("info@acme.example.com")).getByRole("button", { name: /1 alias/ }));
    fireEvent.click(screen.getByRole("button", { name: "Remove the alias hello@acme.example.com" }));
    await waitFor(() => expect(row("info@acme.example.com").textContent).toContain("No aliases"));
  });

  it("makes a forwarder for other addresses", async () => {
    const api = await open("owner");
    const alias = getState().mailAliases[0];
    api.on("POST /mail/aliases", (body) => {
      const input = body as { localPart: string };
      const added = { ...alias, id: `new-${input.localPart}`, address: `${input.localPart}@acme.example.com`, ...input, status: "pending" };
      api.change<List>("/mail/aliases", (b) => b.data.push(added));
      return [202, { mailAlias: added, job: apiJob({ id: "job-al", action: "SetMailAlias" }) }];
    });
    tab(/^Forwarders/);
    fireEvent.click(screen.getByRole("button", { name: "New forwarder" }));
    const dialog = screen.getByRole("dialog");
    // With no destination, the form does not send.
    expect((within(dialog).getByRole("button", { name: "Create forwarder" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(within(dialog).getByLabelText("Address"), { target: { value: "away" } });
    fireEvent.change(within(dialog).getByLabelText("Addresses that get the mail"), { target: { value: "Jo@Example.org\nsam@example.net" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create forwarder" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toMatchObject({ body: { localPart: "away", kind: "forwarder", destinations: ["jo@example.org", "sam@example.net"] } });
    expect(row("away@acme.example.com").textContent).toContain("sam@example.net");
  });

  it("makes the keys of a mailbox, shows the new password one time and gives the private key", async () => {
    const api = await open("owner");
    const info = getState().mailboxes.find((m) => m.address === "info@acme.example.com")!;
    const encryption = { fingerprints: ["9E1777E56AFB330404EC710E0868736DF95B6518"], keyType: "OpenPGP v4: X25519", expiresAt: null, warnings: [] };
    menu(row("info@acme.example.com"), "Encryption");
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("The panel makes a pair of OpenPGP keys for the mailbox");
    expect(within(dialog).queryByLabelText("OpenPGP public key")).toBeNull();
    api.on(`PATCH /mail/mailboxes/${info.id}`, () => {
      api.change<List>("/mail/mailboxes", (b) => { Object.assign(b.data.find((m) => m.id === info.id)!, { encryption, privateKey: { passwordCurrent: true } }); });
      return [202, { mailbox: info, password: "new horse battery", job: apiJob({ id: "job-make", action: "SetMailbox" }) }];
    });
    fireEvent.click(within(dialog).getByRole("button", { name: "Turn on encryption" }));
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("9E17 77E5 6AFB 3304 04EC 710E 0868 736D F95B 6518"));
    expect(api.changes.at(-1)).toMatchObject({ method: "PATCH", body: { encrypt: true, newPassword: true } });
    expect(screen.getByRole("dialog").textContent).toContain("new horse battery");
    expect(screen.getByRole("dialog").textContent).toContain("The panel made the keys of this mailbox");

    // The private key comes from the panel only when the user asks for it.
    let asked = 0;
    const made: Blob[] = [];
    URL.createObjectURL = (blob: Blob) => { made.push(blob); return "blob:key"; };
    URL.revokeObjectURL = () => {};
    api.on(`GET /mail/mailboxes/${info.id}/private-key`, () => { asked++; return [200, { address: info.address, privateKey: "-----BEGIN PGP PRIVATE KEY BLOCK-----\n\nxYYE\n-----END PGP PRIVATE KEY BLOCK-----\n", passwordCurrent: true }]; });
    expect(asked).toBe(0);
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Download private key" }));
    await waitFor(() => expect(made).toHaveLength(1));
    expect(await made[0].text()).toContain("BEGIN PGP PRIVATE KEY BLOCK");
    fireEvent.click(within(screen.getByRole("dialog")).getAllByRole("button", { name: "Close" }).at(-1)!);

    // A new password for a mailbox with keys of the panel: the old password moves the private key.
    menu(row("info@acme.example.com"), "New password");
    const reset = screen.getByRole("dialog");
    api.on(`PATCH /mail/mailboxes/${info.id}`, () => [202, { mailbox: { ...info, encryption, privateKey: { passwordCurrent: true } }, password: "second horse", job: null }]);
    fireEvent.change(within(reset).getByLabelText("Current password (optional)"), { target: { value: "new horse battery" } });
    fireEvent.click(within(reset).getByRole("button", { name: "Make new password" }));
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("This password also opens the private key"));
    expect(api.changes.at(-1)).toMatchObject({ body: { newPassword: true, currentPassword: "new horse battery" } });
  });

  it("makes a new mailbox with encryption", async () => {
    const api = await open("owner");
    const added = { ...getState().mailboxes[0], id: "vault-box", address: "vault@acme.example.com", localPart: "vault", status: "pending", usedBytes: null, privateKey: { passwordCurrent: true } };
    api.change<List>("/mail/mailboxes", (b) => b.data.push(added));
    api.on("POST /mail/mailboxes", () => [202, { mailbox: added, password: "calm-stone-harbour-17", job: apiJob({ id: "job-vault", action: "SetMailbox" }) }]);
    fireEvent.click(screen.getByRole("button", { name: "New mailbox" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Address"), { target: { value: "vault" } });
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Encrypt the stored mail/ }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Create mailbox" }));
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("calm-stone-harbour-17"));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", body: { localPart: "vault", encrypt: true } });
    // The dialog with the password also gives the private key.
    expect(screen.getByRole("dialog").textContent).toContain("This password also opens the private key");
    expect(within(screen.getByRole("dialog")).getByRole("button", { name: "Download private key" })).toBeTruthy();
  });

  it("turns on the encryption of a mailbox with a public key of the owner, and shows the fingerprint", async () => {
    const api = await open("owner");
    const info = getState().mailboxes.find((m) => m.address === "info@acme.example.com")!;
    const key = "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nmDME\n-----END PGP PUBLIC KEY BLOCK-----";
    const encryption = { fingerprints: ["9E1777E56AFB330404EC710E0868736DF95B6518"], keyType: "OpenPGP v4: X25519", expiresAt: null, warnings: ["addressMismatch"] };
    menu(row("info@acme.example.com"), "Encryption");
    let dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "I have my own key" }));
    expect(dialog.textContent).toContain("The private key stays with you");
    expect((within(dialog).getByRole("button", { name: "Use this key" }) as HTMLButtonElement).disabled).toBe(true);

    // The mail server refuses a key that cannot encrypt: the job fails, and the dialog tells why.
    api.on(`PATCH /mail/mailboxes/${info.id}`, () => [202, { mailbox: info, password: null, job: apiJob({ id: "job-key", action: "SetMailbox", state: "failed", error: "Turn on encryption: the mail server refused the public key: The key contains no key usable for encryption." }) }]);
    fireEvent.change(within(dialog).getByLabelText("OpenPGP public key"), { target: { value: key } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Use this key" }));
    await waitFor(() => expect(dialog.textContent).toContain("The mail server refused the key. The key contains no key usable for encryption."));

    api.on(`PATCH /mail/mailboxes/${info.id}`, () => {
      api.change<List>("/mail/mailboxes", (b) => { b.data.find((m) => m.id === info.id)!.encryption = encryption; });
      return [202, { mailbox: info, password: null, job: apiJob({ id: "job-key2", action: "SetMailbox" }) }];
    });
    fireEvent.click(within(dialog).getByRole("button", { name: "Use this key" }));
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("9E17 77E5 6AFB 3304 04EC 710E 0868 736D F95B 6518"));
    expect(api.changes.at(-1)).toMatchObject({ method: "PATCH", body: { publicKey: key } });
    dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("Encryption is on");
    expect(dialog.textContent).toContain("The key does not name the address of this mailbox");
    expect(row("info@acme.example.com").textContent).toContain("Encrypted");

    api.on(`PATCH /mail/mailboxes/${info.id}`, () => {
      api.change<List>("/mail/mailboxes", (b) => { b.data.find((m) => m.id === info.id)!.encryption = null; });
      return [202, { mailbox: info, password: null, job: apiJob({ id: "job-key3", action: "SetMailbox" }) }];
    });
    fireEvent.click(within(dialog).getByRole("button", { name: "Turn off encryption" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toMatchObject({ method: "PATCH", body: { publicKey: null } });
    expect(row("info@acme.example.com").textContent).not.toContain("Encrypted");
  });

  it("reads the autoresponder of a mailbox from the mail server, and changes it", async () => {
    const api = await open("owner");
    const olu = getState().mailboxes.find((m) => m.address === "olu@acme.example.com")!;
    menu(row("olu@acme.example.com"), "Autoresponder");
    let dialog = screen.getByRole("dialog", { name: "Autoresponder of olu@acme.example.com" });
    await waitFor(() => expect((within(dialog).getByLabelText("Subject") as HTMLInputElement).value).toBe("Out of office"));
    expect((within(dialog).getByRole("checkbox", { name: /Answer new messages automatically/ }) as HTMLInputElement).checked).toBe(true);
    expect((within(dialog).getByLabelText("Message") as HTMLTextAreaElement).value).toContain("I am on leave until 4 January");
    expect((within(dialog).getByLabelText("First day") as HTMLInputElement).value).toBe(localDay("2026-12-19T00:00:00Z"));
    expect(dialog.textContent).not.toContain("filter rules");

    // A day that the user does not change keeps its time.
    api.on(`PUT /mail/mailboxes/${olu.id}/autoresponder`, (body) => [200, { autoresponder: { ...(body as object), filterScript: null, filterScriptRestarts: false } }]);
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Answer new messages automatically/ }));
    fireEvent.change(within(dialog).getByLabelText("Message"), { target: { value: "Back on Monday." } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save autoresponder" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({ method: "PUT", path: `/mail/mailboxes/${olu.id}/autoresponder`, body: {
      enabled: false, subject: "Out of office", text: "Back on Monday.", startsAt: "2026-12-19T00:00:00Z", endsAt: "2027-01-04T23:59:59Z",
    } });

    // The autoresponder stops the filter rules of a mail program: the dialog tells it.
    const finance = getState().mailboxes.find((m) => m.address === "finance@acme.example.com")!;
    menu(row("finance@acme.example.com"), "Autoresponder");
    dialog = await screen.findByRole("dialog", { name: "Autoresponder of finance@acme.example.com" });
    await waitFor(() => expect(within(dialog).getByLabelText("Subject")).toBeTruthy());
    expect(dialog.textContent).not.toContain("filter rules");
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Answer new messages automatically/ }));
    expect(within(dialog).getByRole("note").textContent).toContain("The filter rules “roundcube” of this mailbox stop while the autoresponder is on");
    expect(within(dialog).getByRole("note").textContent).toContain("They start again when you turn off the autoresponder here.");

    // The message has a limit in bytes.
    fireEvent.change(within(dialog).getByLabelText("Message"), { target: { value: "é".repeat(1001) } });
    expect(dialog.textContent).toContain("2002 of 2000 characters");
    expect(dialog.textContent).toContain("The message is too long.");
    const sent = api.changes.length;
    fireEvent.click(within(dialog).getByRole("button", { name: "Save autoresponder" }));
    expect(api.changes).toHaveLength(sent);

    // The mail server refuses the text: the dialog shows the error at the field.
    api.on(`PUT /mail/mailboxes/${finance.id}/autoresponder`, () => [422, { message: "Type the text of the answer.", errors: { text: ["Type the text of the answer."] } }]);
    fireEvent.change(within(dialog).getByLabelText("Message"), { target: { value: "" } });
    fireEvent.change(within(dialog).getByLabelText("Last day"), { target: { value: "2027-01-08" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save autoresponder" }));
    await waitFor(() => expect(within(dialog).getByText("Type the text of the answer.")).toBeTruthy());
    expect(api.changes.at(-1)!.body).toEqual({ enabled: true, subject: null, text: "", startsAt: null, endsAt: dayBoundary("2027-01-08", true) });
  });

  it("tells when the filter rules of a mail program do not start again after the autoresponder", async () => {
    const api = await open("owner");
    const info = getState().mailboxes.find((m) => m.address === "info@acme.example.com")!;
    api.on(`GET /mail/mailboxes/${info.id}/autoresponder`, () => [200, { autoresponder: { enabled: false, subject: null, text: "", startsAt: null, endsAt: null, filterScript: "rules", filterScriptRestarts: false } }]);
    menu(row("info@acme.example.com"), "Autoresponder");
    const dialog = await screen.findByRole("dialog", { name: "Autoresponder of info@acme.example.com" });
    await waitFor(() => expect(within(dialog).getByLabelText("Subject")).toBeTruthy());
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Answer new messages automatically/ }));
    expect(within(dialog).getByRole("note").textContent).toContain("After the autoresponder, turn them on again in the mail program that made them.");
  });

  it("opens the filter rules of a mailbox in the webmail", async () => {
    await open("owner");
    menu(row("olu@acme.example.com"), "Filter rules");
    const dialog = screen.getByRole("dialog", { name: "Filter rules of olu@acme.example.com" });
    expect(dialog.textContent).toContain("Sign in with the full address olu@acme.example.com");
    expect(dialog.textContent).toContain("The filter rules continue to work when you turn on the autoresponder in the panel or in the webmail.");
    const link = within(dialog).getByRole("link", { name: /Open the filter rules/ });
    expect(link.getAttribute("href")).toBe("https://mail-1.panel.example/settings/filters");
    expect(link.getAttribute("target")).toBe("_blank");
    fireEvent.click(within(dialog).getAllByRole("button", { name: "Close" }).at(-1)!);
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("lists the backups of a mailbox, makes a backup, and restores the messages of a backup", async () => {
    const api = await open("owner");
    const info = getState().mailboxes.find((m) => m.address === "info@acme.example.com")!;
    menu(row("info@acme.example.com"), "Backups");
    let dialog = screen.getByRole("dialog", { name: "Backups of info@acme.example.com" });
    // The demo has seven nightly backups and one manual backup, the newest first.
    await waitFor(() => expect(within(dialog).getAllByRole("row")).toHaveLength(9));
    const rows = () => within(screen.getByRole("dialog")).getAllByRole("row").slice(1);
    expect(rows()[0].textContent).toContain("Manual");
    expect(rows()[1].textContent).toContain("Nightly");
    // The result of the last restore of a backup, with the message that it did not add.
    const restored = rows().find((r) => r.textContent!.includes("Restored on"))!;
    expect(restored.textContent).toMatch(/14 messages added, [\d,]+ already in the mailbox\./);
    expect(within(restored).getByText("Not restored: 1 message is larger than the mail server accepts.").className).toContain("text-warning");

    // A backup now. The list loads again when the job ends.
    api.on(`POST /mail/mailboxes/${info.id}/backups`, () => [202, { job: apiJob({ id: "job-mb1", action: "BackupMailbox", title: "Back up mailbox info@acme.example.com" }) }]);
    api.change<List>(`/mail/mailboxes/${info.id}/backups`, (b) => {
      b.data.unshift({ ...b.data[0], id: "backup-new", createdAt: "2026-11-14T10:00:05+00:00", lastRestore: null });
    });
    fireEvent.click(within(dialog).getByRole("button", { name: "Back up now" }));
    await waitFor(() => expect(rows()).toHaveLength(9));
    expect(api.changes.at(-1)).toEqual({ method: "POST", path: `/mail/mailboxes/${info.id}/backups`, body: undefined });

    // A restore asks first, and tells what it does.
    const oldest = rows().at(-1)!;
    fireEvent.click(within(oldest).getByRole("button", { name: /^Restore the backup of/ }));
    dialog = screen.getByRole("dialog", { name: /^Restore info@acme.example.com from .+\?$/ });
    expect(dialog.textContent).toContain("The restore does not change or remove a message that is in the mailbox now.");
    const backups = (api.changes.length);
    fireEvent.click(within(dialog).getByRole("button", { name: "Back" }));
    expect(screen.getByRole("dialog", { name: "Backups of info@acme.example.com" })).toBeTruthy();
    expect(api.changes).toHaveLength(backups);

    // The panel refuses a backup on a server that does not have the mailbox now.
    fireEvent.click(within(rows().at(-1)!).getByRole("button", { name: /^Restore the backup of/ }));
    api.on(`POST /mail/mailboxes/${info.id}/backups/*/restore`, () => [422, { message: "This backup is in the repository of a server that does not have this mailbox now. The panel cannot restore it.", errors: { snapshot: ["This backup is in the repository of a server that does not have this mailbox now. The panel cannot restore it."] } }]);
    fireEvent.click(screen.getByRole("button", { name: "Restore messages" }));
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("The panel cannot restore it."));

    api.on(`POST /mail/mailboxes/${info.id}/backups/*/restore`, () => [202, { job: apiJob({ id: "job-mb2", action: "RestoreMailbox", title: "Restore mailbox info@acme.example.com" }) }]);
    fireEvent.click(screen.getByRole("button", { name: "Restore messages" }));
    await waitFor(() => expect(screen.getByRole("dialog", { name: "Backups of info@acme.example.com" })).toBeTruthy());
    const oldestId = (api.changes.at(-1)!.path.match(/backups\/([^/]+)\/restore$/) ?? [])[1];
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", body: undefined });
    expect(oldestId).toBeTruthy();
    expect(oldestId).not.toBe("backup-new");
  });

  it("does not start a backup or a restore of a mailbox while one is in progress", async () => {
    const api = await open("owner");
    api.change<List>("/jobs?perPage=50", (b) => {
      b.data.unshift(apiJob({ id: "job-mb3", action: "BackupMailbox", title: "Nightly backup of mailbox info@acme.example.com", state: "running", steps: ["Export and upload the messages", "Apply retention"], step: 0, finishedAt: null }));
    });
    await refresh();
    menu(row("info@acme.example.com"), "Backups");
    const dialog = screen.getByRole("dialog", { name: "Backups of info@acme.example.com" });
    await waitFor(() => expect(within(dialog).getAllByRole("row").length).toBeGreaterThan(1));
    expect(within(dialog).getByText("Export and upload the messages")).toBeTruthy();
    expect((within(dialog).getByRole("button", { name: "Back up now" }) as HTMLButtonElement).disabled).toBe(true);
    expect(within(dialog).getAllByRole("button", { name: /^Restore the backup of/ }).every((b) => (b as HTMLButtonElement).disabled)).toBe(true);
    expect(dialog.textContent).toContain("A backup or a restore of this mailbox is in progress.");
    // The job of a different mailbox does not stop this one.
    fireEvent.click(within(dialog).getAllByRole("button", { name: "Close" }).at(-1)!);
    menu(row("olu@acme.example.com"), "Backups");
    expect((screen.getByRole("button", { name: "Back up now" }) as HTMLButtonElement).disabled).toBe(false);
  });

  it("tells what the last restore of a mailbox backup did", () => {
    const at = "2026-11-21T09:41:00Z";
    expect(restoreSummary({ at, added: 1, present: 1200, tooLarge: 0, failed: 0 })).toEqual({ text: expect.stringMatching(/^Restored on 21 November 2026 at .+\. 1 message added, 1,200 already in the mailbox\.$/), warning: null });
    expect(restoreSummary({ at: null, added: 0, present: 5, tooLarge: 2, failed: 1 })).toEqual({
      text: "Restored. 0 messages added, 5 already in the mailbox.",
      warning: "Not restored: 2 messages are larger than the mail server accepts, and the mail server refused 1 message.",
    });
  });

  it("tells what the mail server does with the autoresponder", () => {
    const now = Date.parse("2026-12-24T12:00:00Z");
    expect(autoresponderState({ enabled: false, startsAt: null, endsAt: null }, now)).toBeNull();
    expect(autoresponderState({ enabled: true, startsAt: null, endsAt: null }, now)).toBe("The mail server answers new messages.");
    expect(autoresponderState({ enabled: true, startsAt: "2026-12-30T00:00:00Z", endsAt: null }, now)).toBe("The mail server starts to answer on 30 December 2026.");
    expect(autoresponderState({ enabled: true, startsAt: null, endsAt: "2026-12-20T12:00:00Z" }, now)).toBe("The last day was 20 December 2026. The mail server does not answer.");
    expect(autoresponderState({ enabled: true, startsAt: "2026-12-20T12:00:00Z", endsAt: "2027-01-04T12:00:00Z" }, now)).toBe("The mail server answers new messages until the end of 4 January 2027.");
    // The days are in the time zone of the browser.
    expect(new Date(dayBoundary("2027-01-08", false)!).getDate()).toBe(8);
    expect(new Date(dayBoundary("2027-01-08", true)!).getHours()).toBe(23);
    expect(localDay(dayBoundary("2027-01-08", true))).toBe("2027-01-08");
    expect(dayBoundary("", true)).toBeNull();
  });

  it("tells about a mailbox that is 90% full", async () => {
    await open("owner");
    // FR-603: sales@ uses 95% of its storage. The other mailboxes of Acme use less than 90%.
    const status = banner();
    expect(status.textContent).toContain("sales@acme.example.com is 95% full.");
    expect(status.textContent).toContain("the mail server refuses new mail");
    expect(status.className).toContain("alert-warning");
    expect(within(status).queryByRole("button")).toBeNull();
    expect(row("sales@acme.example.com").textContent).toContain("95% full");
    expect(row("info@acme.example.com").textContent).not.toContain("% full");
  });

  it("shows only the mailboxes that are almost full", async () => {
    await open("administrator");
    expect(banner().textContent).toContain("8 mailboxes are 90% full or more.");
    const only = screen.getByRole("button", { name: "Show only these mailboxes" });
    expect(only.getAttribute("aria-pressed")).toBe("false");
    fireEvent.click(only);
    expect(boxes()).toHaveLength(8);
    expect(boxes()).toContain("sales@acme.example.com");
    for (const name of boxes()) expect(row(name!).textContent).toMatch(/\d+% full/);
    // The domain filter and the full filter work together.
    fireEvent.change(screen.getByRole("combobox", { name: "Mail domain" }), { target: { value: domain("cornerbakery.example.org").id } });
    expect(screen.getByText("No mailbox of this domain is almost full.")).toBeTruthy();
    fireEvent.change(screen.getByRole("combobox", { name: "Mail domain" }), { target: { value: "" } });
    fireEvent.click(screen.getByRole("button", { name: "Show all mailboxes" }));
    expect(boxes()).toHaveLength(25);
  });

  it("shows the emails of this hour of each mailbox and each mail domain with a sending limit", async () => {
    await open("owner");
    // The plan of Acme gives each mailbox 200 emails each hour, and the domain 500.
    expect(screen.getByText(/The sending limit of a mailbox is for each UTC hour\. Each recipient counts as one email\./)).toBeTruthy();
    const sent = (r: HTMLElement) => [...r.querySelectorAll(".cell-sub")].find((e) => e.textContent?.includes("emails this hour")) as HTMLElement;
    const info = sent(row("info@acme.example.com"));
    expect(info.textContent).toBe("142 of 200 emails this hour");
    expect(info.className).not.toMatch(/text-(warning|danger)/);
    // At 80% of the limit or more, the text has the colour of a warning.
    const sales = sent(row("sales@acme.example.com"));
    expect(sales.textContent).toContain("188 of 200 emails this hour");
    expect(sales.className).toContain("text-warning");
    tab(/^Domains/);
    const acme = sent(row("acme.example.com"));
    expect(acme.textContent).toContain("413 of 500 emails this hour");
    expect(acme.className).toContain("text-warning");
    expect(screen.getByText(/The sending limit of a domain is for all its mailboxes together/)).toBeTruthy();
  });

  it("shows no count of the emails for a mail domain with no sending limit", async () => {
    await open("reseller");
    tab(/^Domains/);
    expect(row("northwind.example.com").textContent).not.toContain("emails this hour");
    expect(row("cornerbakery.example.org").textContent).toContain("18 of 300 emails this hour");
  });

  it("opens the mailboxes of the mail domain of a sending alert", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/email?mailbox=%40acme.example.com"]}><EmailPage /></MemoryRouter>);
    expect(boxes()).toHaveLength(4);
    for (const name of boxes()) expect(name).toMatch(/@acme\.example\.com$/);
  });

  it("opens the mailbox of a usage alert", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/email?mailbox=sales%40acme.example.com"]}><EmailPage /></MemoryRouter>);
    expect((screen.getByRole("searchbox", { name: "Search mailboxes and aliases" }) as HTMLInputElement).value).toBe("sales@acme.example.com");
    expect(boxes()).toEqual(["sales@acme.example.com"]);
  });

  it("does not remove a mail domain that has mailboxes", async () => {
    const api = await open("owner");
    tab(/^Domains/);
    menu(row("acme.example.com"), "Remove");
    expect(screen.getByRole("dialog").textContent).toContain("Remove them first");
    expect(api.changes.filter((c) => c.method === "DELETE")).toEqual([]);
  });
});

describe("email on a server", () => {
  const openServer = async (name: string) => {
    const api = await signedIn("administrator");
    const id = getState().servers.find((s) => s.name === name)!.id;
    render(<MemoryRouter initialEntries={[`/servers/${id}`]}><Routes><Route path="servers/:id" element={<ServersPage />} /></Routes></MemoryRouter>);
    return { api, id };
  };

  it("shows the mail server of a server with email", async () => {
    await openServer("mail-1");
    const card = screen.getByRole("heading", { name: "Email" }).closest(".card") as HTMLElement;
    expect(card.textContent).toContain("mail-1.panel.example");
    expect(card.textContent).toContain("Running");
  });

  it("turns on email with a host name", async () => {
    const { api, id } = await openServer("web-2");
    const card = screen.getByRole("heading", { name: "Email" }).closest(".card") as HTMLElement;
    expect(card.textContent).toContain("Email is off on this server");
    api.on(`PUT /servers/${id}/mail`, () => [202, { job: apiJob({ id: "job-mail", action: "SetMailServer", serverId: id }) }]);
    fireEvent.change(within(card).getByLabelText("Host name of the mail server"), { target: { value: "Mail.Example.net" } });
    fireEvent.click(within(card).getByRole("button", { name: "Turn on email" }));
    await waitFor(() => expect(api.changes.at(-1)).toMatchObject({ method: "PUT", path: `/servers/${id}/mail`, body: { hostname: "mail.example.net" } }));
  });

  it("shows and changes the spam filter, the virus scan and the outbound relay", async () => {
    const { api, id } = await openServer("mail-1");
    const card = screen.getByRole("heading", { name: "Email" }).closest(".card") as HTMLElement;
    expect(card.textContent).toContain("On. Junk folder at score 5. Refused at score 15.");
    expect(card.textContent).toContain("On. The mail server refuses a message from the internet with malware.");
    expect(card.textContent).toContain("Through the relay smtp.relay.example.net:587, as mail-1.");
    expect(card.textContent).toContain("2,000 emails each hour from all the mailboxes of the server.");
    api.on(`PUT /servers/${id}/mail/settings`, () => [202, { job: apiJob({ id: "job-settings", action: "SetMailSettings", serverId: id }) }]);

    // The same user keeps the password: the request has no password.
    fireEvent.click(within(card).getByRole("button", { name: "Change" }));
    let dialog = screen.getByRole("dialog");
    expect((within(dialog).getByLabelText("Password") as HTMLInputElement).placeholder).not.toBe("");
    fireEvent.change(within(dialog).getByLabelText("Junk folder at score"), { target: { value: "6.5" } });
    fireEvent.change(within(dialog).getByLabelText("Port"), { target: { value: "465" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({ method: "PUT", path: `/servers/${id}/mail/settings`, body: { spamFilter: true, spamScore: 6.5, rejectScore: 15, relay: { host: "smtp.relay.example.net", port: 465, username: "mail-1" }, virusScan: true, sendsPerHour: 2000 } });

    // A different user needs its password. With no refusal and no relay, the request has null.
    fireEvent.click(within(card).getByRole("button", { name: "Change" }));
    dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("User name"), { target: { value: "other" } });
    fireEvent.change(within(dialog).getByLabelText("Password"), { target: { value: "new-secret" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(api.changes.at(-1)).toMatchObject({ body: { relay: { username: "other", password: "new-secret" } } }));
    fireEvent.click(within(card).getByRole("button", { name: "Change" }));
    dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "Refuse a message with a high score" }));
    fireEvent.click(within(dialog).getByRole("radio", { name: /^Send directly/ }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(api.changes.at(-1)).toMatchObject({ body: { spamFilter: true, rejectScore: null, relay: null } }));

    // The administrator turns off the virus scan.
    fireEvent.click(within(card).getByRole("button", { name: "Change" }));
    dialog = screen.getByRole("dialog");
    const scan = within(dialog).getByRole("checkbox", { name: /^Scan incoming mail for malware/ }) as HTMLInputElement;
    expect(scan.checked).toBe(true);
    expect(dialog.textContent).toContain("While the scanner does not operate, the server asks the senders to send again later.");
    expect(dialog.textContent).toContain("The scanner uses about 1 GB of memory on the server, and up to 3 GB while it examines large messages.");
    fireEvent.click(scan);
    fireEvent.click(within(dialog).getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(api.changes.at(-1)).toMatchObject({ body: { spamFilter: true, virusScan: false } }));
  });

  it("changes only the sending limit of the server, with no job", async () => {
    const { api, id } = await openServer("mail-1");
    const card = screen.getByRole("heading", { name: "Email" }).closest(".card") as HTMLElement;
    // A change of only the limit gives no job, and the answer is not an error.
    api.on(`PUT /servers/${id}/mail/settings`, () => [200, { server: getState().servers.find((s) => s.id === id), job: null }]);
    fireEvent.click(within(card).getByRole("button", { name: "Change" }));
    let dialog = screen.getByRole("dialog");
    const limit = within(dialog).getByLabelText("Emails each hour from this server") as HTMLInputElement;
    expect(limit.value).toBe("2000");
    expect(dialog.textContent).toContain("The total of all the mailboxes of the server. Each recipient counts as one email.");
    fireEvent.change(limit, { target: { value: "500" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({ method: "PUT", path: `/servers/${id}/mail/settings`, body: { spamFilter: true, spamScore: 5, rejectScore: 15, relay: { host: "smtp.relay.example.net", port: 587, username: "mail-1" }, virusScan: true, sendsPerHour: 500 } });

    // An empty field removes the limit: the request has 0.
    fireEvent.click(within(card).getByRole("button", { name: "Change" }));
    dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Emails each hour from this server"), { target: { value: "" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(api.changes.at(-1)).toMatchObject({ body: { sendsPerHour: 0 } }));
  });

  it("shows the error of the sending limit at its field", async () => {
    const { api, id } = await openServer("mail-1");
    const card = screen.getByRole("heading", { name: "Email" }).closest(".card") as HTMLElement;
    const error = "The sends per hour field must be an integer.";
    api.on(`PUT /servers/${id}/mail/settings`, () => [422, { message: error, errors: { sendsPerHour: [error] } }]);
    fireEvent.click(within(card).getByRole("button", { name: "Change" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Emails each hour from this server"), { target: { value: "3000" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save settings" }));
    expect(await within(dialog).findByText(error)).toBeTruthy();
    expect(screen.getByRole("dialog")).toBe(dialog);
  });

  it("does not send a sending limit that is not a whole number from 0 to 1,000,000", async () => {
    const { api, id } = await openServer("mail-1");
    const card = screen.getByRole("heading", { name: "Email" }).closest(".card") as HTMLElement;
    api.on(`PUT /servers/${id}/mail/settings`, () => [200, { server: getState().servers.find((s) => s.id === id), job: null }]);
    fireEvent.click(within(card).getByRole("button", { name: "Change" }));
    const dialog = screen.getByRole("dialog");
    const limit = within(dialog).getByLabelText("Emails each hour from this server") as HTMLInputElement;
    // A number field gives "" for "2000e", and "" is no limit. A text field keeps the text.
    expect(limit.type).toBe("text");
    const error = "Enter a whole number from 0 to 1,000,000, or leave the field empty.";
    const save = within(dialog).getByRole("button", { name: "Save settings" }) as HTMLButtonElement;
    const sent = api.changes.length;
    for (const value of ["2000e", "2000-", "5,000", "1.5", "-1", "1000001"]) {
      fireEvent.change(limit, { target: { value } });
      expect(within(dialog).getByText(error)).toBeTruthy();
      expect(limit.getAttribute("aria-invalid")).toBe("true");
      expect(save.disabled).toBe(true);
      fireEvent.click(save);
      fireEvent.submit(dialog.querySelector("form") as HTMLFormElement);
    }
    await new Promise((r) => setTimeout(r, 20));
    expect(api.changes).toHaveLength(sent);
    expect(screen.getByRole("dialog")).toBe(dialog);

    // The largest value is correct.
    fireEvent.change(limit, { target: { value: " 1000000 " } });
    expect(within(dialog).queryByText(error)).toBeNull();
    fireEvent.click(save);
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toMatchObject({ method: "PUT", path: `/servers/${id}/mail/settings`, body: { sendsPerHour: 1000000 } });
  });

  it("tells why the panel refuses the mail settings while a change of the mail server is in progress", async () => {
    const { api, id } = await openServer("mail-1");
    const card = screen.getByRole("heading", { name: "Email" }).closest(".card") as HTMLElement;
    const refusal = "The panel changes the mail server. Wait until it is complete.";
    api.on(`PUT /servers/${id}/mail/settings`, () => [422, { message: refusal, errors: { spamFilter: [refusal] } }]);
    fireEvent.click(within(card).getByRole("button", { name: "Change" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Save settings" }));
    expect((await within(dialog).findByRole("alert")).textContent).toBe(refusal);
    expect(screen.getByRole("dialog")).toBe(dialog);
  });
});
