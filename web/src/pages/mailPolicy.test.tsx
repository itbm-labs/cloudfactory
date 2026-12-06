// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { sortSenderRules, type MailSenderRule } from "../api/mailPolicy";
import { getState } from "../api/store";
import type { Role } from "../api/types";
import { apiJob, fixture, refresh, reset, signedIn, type PanelApi } from "../test/panelApi";
import { EmailPage } from "./EmailPage";
import { parseSenders } from "./MailPolicy";

afterEach(() => {
  cleanup();
  reset();
});

// The owner of the sample data is a user of Acme Ltd. Acme has the mail domain acme.example.com,
// with the catch-all address info@ and three sender rules (MailPolicySeeder).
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
const menuItems = (r: HTMLElement) => {
  fireEvent.click(within(r).getByRole("button", { name: /^Actions for/ }));
  const items = within(r).getAllByRole("menuitem").map((i) => i.textContent);
  fireEvent.click(within(r).getByRole("button", { name: /^Actions for/ }));
  return items;
};
const tab = (name: RegExp) => fireEvent.click(screen.getByRole("button", { name }));
const mailbox = (address: string) => getState().mailboxes.find((m) => m.address === address)!;
type List = { data: Record<string, unknown>[] };

const ACME = "01m7cqzs80bccfqj0000000001";
const RULES = `/mail/domains/${ACME}/sender-rules`;
const rules = () => fixture<{ data: MailSenderRule[] }>("owner", `GET ${RULES}`).body.data;
const policyJob = (title: string, over: Record<string, unknown> = {}) => apiJob({ id: "job-policy", action: "SetMailDomainPolicy", title, ref: `mail-domain:${ACME}`, steps: ["Set catch-all address", "Set sender rules"], ...over });
const ruleRows = (dialog: HTMLElement, name: string) => within(within(dialog).getByRole("table", { name })).getAllByRole("row").slice(1);

describe("the catch-all address of a mail domain", () => {
  it("shows the catch-all address, sets an alias, and turns it off", async () => {
    const api = await open("owner");
    tab(/^Domains/);
    expect(row("acme.example.com").textContent).toContain("Catch-all: info@acme.example.com");
    menu(row("acme.example.com"), "Catch-all address");
    let dialog = screen.getByRole("dialog", { name: "Catch-all address of acme.example.com" });
    expect(dialog.textContent).toContain("It also gets more spam.");
    const select = within(dialog).getByLabelText("Catch-all address") as HTMLSelectElement;
    expect(select.value).toBe("info");
    // The active mailboxes and the aliases of the domain. A forwarder cannot be the catch-all address.
    expect([...select.options].map((o) => o.textContent)).toEqual([
      "No catch-all address",
      "finance@acme.example.com", "info@acme.example.com", "olu@acme.example.com", "sales@acme.example.com",
      "hello@acme.example.com (to info@acme.example.com)",
    ]);

    // The same address again sends nothing.
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(api.changes.filter((c) => c.path.includes("catch-all"))).toEqual([]);

    api.on("PUT /mail/domains/*/catch-all", (body) => {
      const { localPart } = body as { localPart: string | null };
      api.change<List>("/mail/domains", (b) => { b.data[0].catchAll = localPart; });
      return [202, { mailDomain: { ...fixture<List>("owner", "GET /mail/domains").body.data[0], catchAll: localPart }, job: policyJob("Change catch-all address of acme.example.com") }];
    });
    menu(row("acme.example.com"), "Catch-all address");
    dialog = screen.getByRole("dialog", { name: "Catch-all address of acme.example.com" });
    fireEvent.change(within(dialog).getByLabelText("Catch-all address"), { target: { value: "hello" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({ method: "PUT", path: `/mail/domains/${ACME}/catch-all`, body: { localPart: "hello" } });
    await waitFor(() => expect(row("acme.example.com").textContent).toContain("Catch-all: hello@acme.example.com"));

    menu(row("acme.example.com"), "Catch-all address");
    dialog = screen.getByRole("dialog", { name: "Catch-all address of acme.example.com" });
    fireEvent.change(within(dialog).getByLabelText("Catch-all address"), { target: { value: "" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)!.body).toEqual({ localPart: null });
    await waitFor(() => expect(row("acme.example.com").textContent).not.toContain("Catch-all"));
  });

  it("shows the refusal of the API at the field", async () => {
    const api = await open("owner");
    tab(/^Domains/);
    const message = "A forwarder cannot be the catch-all address. Choose a mailbox or an alias of this domain.";
    api.on("PUT /mail/domains/*/catch-all", () => [422, { message, errors: { localPart: [message] } }]);
    menu(row("acme.example.com"), "Catch-all address");
    const dialog = screen.getByRole("dialog", { name: "Catch-all address of acme.example.com" });
    fireEvent.change(within(dialog).getByLabelText("Catch-all address"), { target: { value: "olu" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(within(dialog).getByText(message)).toBeTruthy());
    expect(within(dialog).getByLabelText("Catch-all address").getAttribute("aria-invalid")).toBe("true");
    // The form shows the message one time, at the field.
    expect(within(dialog).queryByRole("alert")).toBeNull();
  });

  it("has the policy items only in the menu of an active domain", async () => {
    const api = await open("administrator");
    tab(/^Domains/);
    expect(menuItems(row("cornerbakery.example.org"))).toEqual(expect.arrayContaining(["Catch-all address", "Sender rules"]));
    api.change<List>("/mail/domains", (b) => { b.data.find((d) => d.name === "cornerbakery.example.org")!.status = "failed"; });
    await refresh();
    expect(menuItems(row("cornerbakery.example.org"))).not.toContain("Sender rules");
    expect(menuItems(row("cornerbakery.example.org"))).not.toContain("Catch-all address");
  });
});

describe("the sender rules of a mail domain", () => {
  it("lists the rules of the domain and of its mailboxes", async () => {
    await open("owner");
    tab(/^Domains/);
    menu(row("acme.example.com"), "Sender rules");
    const dialog = screen.getByRole("dialog", { name: "Sender rules of acme.example.com" });
    await waitFor(() => expect(ruleRows(dialog, "Sender rules of acme.example.com")).toHaveLength(rules().length));
    const shown = ruleRows(dialog, "Sender rules of acme.example.com").map((r) => [...r.querySelectorAll("td")].slice(0, 3).map((c) => c.textContent));
    expect(shown).toEqual([
      ["@partner.example.net all addresses of partner.example.net", "All addresses", "Allow"],
      ["@spam.example all addresses of spam.example", "All addresses", "Block"],
      ["news@shop.example", "info@acme.example.com", "Block"],
    ]);
    expect(within(dialog).getByRole("button", { name: "Remove the rule that blocks news@shop.example for info@acme.example.com" })).toBeTruthy();
  });

  it("adds rules for some senders, in lower case and each one time", async () => {
    const api = await open("owner");
    let n = 0;
    api.on(`POST ${RULES}`, (body) => {
      const input = body as { senders: string[]; action: string; mailboxId: string | null };
      const added = input.senders.map((sender) => ({ id: `rule-${++n}`, mailDomainId: ACME, mailboxId: null, address: "@acme.example.com", sender, action: input.action, createdAt: "2026-11-29T10:00:00+00:00" }));
      return [202, { senderRules: added, job: policyJob("Add sender rules of acme.example.com") }];
    });
    tab(/^Domains/);
    menu(row("acme.example.com"), "Sender rules");
    const dialog = screen.getByRole("dialog", { name: "Sender rules of acme.example.com" });
    await waitFor(() => expect(ruleRows(dialog, "Sender rules of acme.example.com")).toHaveLength(3));
    const add = within(dialog).getByRole("button", { name: "Add rules" }) as HTMLButtonElement;
    // With no sender, the form does not send.
    expect(add.disabled).toBe(true);
    // Block is the default. The warning is for an allow rule.
    expect((within(dialog).getByRole("radio", { name: /^Block/ }) as HTMLInputElement).checked).toBe(true);
    expect(within(dialog).queryByRole("note")).toBeNull();
    fireEvent.click(within(dialog).getByRole("radio", { name: /^Allow/ }));
    expect(within(dialog).getByRole("note").textContent).toBe("Other mail servers can send a false sender address. Add an allow rule only for a sender that you trust.");

    fireEvent.change(within(dialog).getByLabelText("Senders"), { target: { value: " Friends@Club.example\n\n@club.example\nfriends@club.example " } });
    fireEvent.click(add);
    await waitFor(() => expect(ruleRows(dialog, "Sender rules of acme.example.com")).toHaveLength(5));
    expect(api.changes.at(-1)).toEqual({ method: "POST", path: RULES, body: { senders: ["friends@club.example", "@club.example"], action: "allow", mailboxId: null } });
    expect((within(dialog).getByLabelText("Senders") as HTMLTextAreaElement).value).toBe("");
    // The new rules are in the order of the API.
    expect(ruleRows(dialog, "Sender rules of acme.example.com").map((r) => r.querySelector("code")!.textContent)).toEqual(["@club.example", "@partner.example.net", "@spam.example", "friends@club.example", "news@shop.example"]);
  });

  it("shows the refusal of each sender at the field", async () => {
    const api = await open("owner");
    api.on(`POST ${RULES}`, () => [422, { message: "Correct the errors and try again.", errors: {
      "senders.2": ["There is a rule for @spam.example already. Remove it first."],
      "senders.0": ["This sender is too long for this address."],
    } }]);
    tab(/^Domains/);
    menu(row("acme.example.com"), "Sender rules");
    const dialog = screen.getByRole("dialog", { name: "Sender rules of acme.example.com" });
    await waitFor(() => expect(ruleRows(dialog, "Sender rules of acme.example.com")).toHaveLength(3));
    const long = `${"a".repeat(60)}@example.org`;
    fireEvent.change(within(dialog).getByLabelText("Senders"), { target: { value: `${long}\nok@example.org\n@spam.example` } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add rules" }));
    await waitFor(() => expect(within(dialog).getByLabelText("Senders").getAttribute("aria-invalid")).toBe("true"));
    expect(dialog.querySelector(".field-error .error")!.textContent).toBe(`${long}: This sender is too long for this address. There is a rule for @spam.example already. Remove it first.`);
    // All errors are at the field, so the form has no banner. The text stays for a correction.
    expect(within(dialog).queryByRole("alert")).toBeNull();
    expect((within(dialog).getByLabelText("Senders") as HTMLTextAreaElement).value).toContain("ok@example.org");
  });

  it("names a sender when the message of the error contains it as a part of a word", async () => {
    const api = await open("owner");
    const format = "Enter a mail address, or an @ sign and a domain, in lower-case letters. For example news@example.com or @example.com.";
    api.on(`POST ${RULES}`, () => [422, { message: "Correct the errors and try again.", errors: { "senders.0": [format], "senders.1": [format] } }]);
    tab(/^Domains/);
    menu(row("acme.example.com"), "Sender rules");
    const dialog = screen.getByRole("dialog", { name: "Sender rules of acme.example.com" });
    await waitFor(() => expect(ruleRows(dialog, "Sender rules of acme.example.com")).toHaveLength(3));
    fireEvent.change(within(dialog).getByLabelText("Senders"), { target: { value: "news and offers@shop.example" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add rules" }));
    await waitFor(() => expect(within(dialog).getByLabelText("Senders").getAttribute("aria-invalid")).toBe("true"));
    expect(dialog.querySelector(".field-error .error")!.textContent).toBe(`news: ${format} and: ${format}`);
  });

  it("removes a rule", async () => {
    const api = await open("owner");
    const spam = rules().find((r) => r.sender === "@spam.example")!;
    api.on(`DELETE /mail/sender-rules/${spam.id}`, () => [202, { job: policyJob("Remove sender rule of acme.example.com") }]);
    tab(/^Domains/);
    menu(row("acme.example.com"), "Sender rules");
    const dialog = screen.getByRole("dialog", { name: "Sender rules of acme.example.com" });
    fireEvent.click(await within(dialog).findByRole("button", { name: "Remove the rule that blocks @spam.example" }));
    await waitFor(() => expect(ruleRows(dialog, "Sender rules of acme.example.com")).toHaveLength(2));
    expect(api.changes.at(-1)).toEqual({ method: "DELETE", path: `/mail/sender-rules/${spam.id}`, body: undefined });
    expect(dialog.textContent).not.toContain("@spam.example");
  });

  it("shows the rules of a mailbox, and the rules of the domain that apply too", async () => {
    const api = await open("owner");
    const info = mailbox("info@acme.example.com");
    api.on(`POST ${RULES}`, (body) => {
      const input = body as { senders: string[]; action: string; mailboxId: string };
      return [202, { senderRules: [{ id: "rule-9", mailDomainId: ACME, mailboxId: input.mailboxId, address: "info@acme.example.com", sender: input.senders[0], action: input.action, createdAt: "2026-11-29T10:00:00+00:00" }], job: policyJob("Add sender rules of acme.example.com") }];
    });
    menu(row("info@acme.example.com"), "Sender rules");
    const dialog = screen.getByRole("dialog", { name: "Sender rules of info@acme.example.com" });
    await waitFor(() => expect(ruleRows(dialog, "Sender rules of info@acme.example.com")).toHaveLength(1));
    expect(ruleRows(dialog, "Sender rules of info@acme.example.com")[0].textContent).toContain("news@shop.example");
    // A block rule of the mailbox is not for its aliases or the catch-all address. An allow rule is.
    expect(dialog.textContent).toContain("A block rule is for the address info@acme.example.com, also with a tag, for example info+news@acme.example.com. It is not for the mail to its aliases or to the catch-all address. An allow rule is also for the mail that comes to the mailbox through an alias or the catch-all address.");
    // The rules of the domain are there to read. The dialog of the domain changes them.
    const domainRules = within(dialog).getByRole("region", { name: "Sender rules of acme.example.com" });
    expect(domainRules.textContent).toContain("2 rules of the domain acme.example.com also apply to this mailbox.");
    expect(within(domainRules).getAllByRole("listitem").map((li) => li.textContent)).toEqual([
      "Allow @partner.example.net all addresses of partner.example.net",
      "Block @spam.example all addresses of spam.example",
    ]);
    expect(within(domainRules).queryByRole("button")).toBeNull();

    fireEvent.change(within(dialog).getByLabelText("Senders"), { target: { value: "offers@shop.example" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add rules" }));
    await waitFor(() => expect(ruleRows(dialog, "Sender rules of info@acme.example.com")).toHaveLength(2));
    expect(api.changes.at(-1)!.body).toEqual({ senders: ["offers@shop.example"], action: "block", mailboxId: info.id });

    // A mailbox with no rules of its own.
    fireEvent.click(within(dialog).getAllByRole("button", { name: "Close" }).at(-1)!);
    menu(row("olu@acme.example.com"), "Sender rules");
    const olu = screen.getByRole("dialog", { name: "Sender rules of olu@acme.example.com" });
    await waitFor(() => expect(olu.textContent).toContain("This mailbox has no sender rules."));
  });

  it("waits for the job of a change, and reads the rules again when it ends", async () => {
    const api = await open("owner");
    const running = policyJob("Add sender rules of acme.example.com", { state: "running", step: 1, finishedAt: null });
    // A newer job of another domain does not change the dialog of acme.example.com.
    const other = policyJob("Add sender rules of other.example", { id: "job-other", ref: "mail-domain:other", state: "queued", step: 0, finishedAt: null });
    api.change<List>("/jobs?perPage=50", (b) => { b.data.unshift(other, running); });
    await refresh();
    tab(/^Domains/);
    menu(row("acme.example.com"), "Sender rules");
    const dialog = screen.getByRole("dialog", { name: "Sender rules of acme.example.com" });
    await waitFor(() => expect(ruleRows(dialog, "Sender rules of acme.example.com")).toHaveLength(3));
    expect(within(dialog).getByText("Set sender rules")).toBeTruthy();
    expect(dialog.textContent).not.toContain("of other.example");
    expect(dialog.textContent).toContain("You can make the next change when it is complete.");
    expect(within(dialog).getAllByRole("button", { name: /^Remove the rule/ }).every((b) => (b as HTMLButtonElement).disabled)).toBe(true);

    // The job failed: the panel removed the new rule again.
    api.change<List>("/jobs?perPage=50", (b) => { Object.assign(b.data.find((j) => j.id === "job-policy")!, { state: "failed", error: "The mail server did not answer.", finishedAt: "2026-11-29T10:00:05+00:00" }); });
    api.change<List>(`${RULES}`, (b) => { b.data = b.data.filter((r) => r.sender !== "news@shop.example"); });
    await refresh();
    await waitFor(() => expect(ruleRows(dialog, "Sender rules of acme.example.com")).toHaveLength(2));
    expect(dialog.textContent).toContain("Failed");
    expect(within(dialog).getAllByRole("button", { name: /^Remove the rule/ }).some((b) => (b as HTMLButtonElement).disabled)).toBe(false);
  });

  it("reads the senders from the text, and keeps the order of the API", () => {
    expect(parseSenders(" A@B.example, @C.example;\n\na@b.example\t")).toEqual(["a@b.example", "@c.example"]);
    expect(sortSenderRules(rules().slice().reverse()).map((r) => r.id)).toEqual(rules().map((r) => r.id));
  });
});
