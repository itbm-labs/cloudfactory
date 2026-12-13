// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import type { Project } from "../api/projects";
import type { SecretAccount, SecretRef } from "../api/secrets";
import { signIn } from "../api/store";
import type { Deploy, Role } from "../api/types";
import { apiJob, EMAIL, fixture, panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, path: string | (() => string)): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={[typeof path === "string" ? path : path()]}><App /></MemoryRouter>);
  return api;
}

const accounts = (role: Role) => fixture<{ data: SecretAccount[] }>(role, "GET /secret-accounts").body.data;
const account = (role: Role, name: string) => accounts(role).find((a) => a.name === name)!;
const refs = (role: Role, websiteName: string) => fixture<{ data: SecretRef[] }>(role, `GET /websites/${website(websiteName).id}/secret-references`).body.data;
const project = (role: Role, name: string) => fixture<{ data: Project[] }>(role, "GET /projects").body.data.find((p) => p.name === name)!;
const changes = (api: PanelApi) => api.changes.filter((c) => !c.path.startsWith("/auth")).map((c) => [c.method, c.path, c.body]);
/** The card of the accounts. */
const card = async () => (await screen.findByRole("heading", { name: "Secret managers", level: 2 })).closest("section")!;
const row = (section: HTMLElement, name: string) => within(section).getByText(name).closest("tr")!;
const variablesCard = async () => (await screen.findByRole("heading", { name: "Environment variables", level: 2 })).closest("section")!;
const options = (select: HTMLElement) => within(select).getAllByRole("option").map((o) => o.textContent);
/** The requests of the page, also the reads. */
const requested = () => vi.mocked(fetch).mock.calls.map(([url]) => String(url));

describe("the secret manager accounts", () => {
  it("shows an owner the accounts of its customer on the account page, and never a credential", async () => {
    await open("owner", "/account");
    const section = await card();
    await within(section).findByText("Acme Vault");
    expect(within(section).getAllByRole("columnheader").map((h) => h.textContent)).toEqual(["Account", "Address", "Variables", "Last check", "Actions"]);
    const vault = row(section, "Acme Vault");
    expect(vault.textContent).toContain("HashiCorp Vault");
    expect(vault.textContent).toContain(account("owner", "Acme Vault").address);
    expect(vault.textContent).toContain("Signed in");
    expect(within(vault).getAllByRole("cell")[2].textContent).toBe("2");
    expect(row(section, "Acme Doppler").textContent).toContain("https://api.doppler.com");
    expect(section.textContent).toContain("keeps no copy");
    // An owner has one customer, so the card does not name it.
    expect(section.textContent).not.toContain("Acme Ltd");
    expect(section.textContent).not.toMatch(/administrator|private network|undefined/i);
  });

  it("adds an account of Vault with an AppRole: the form has the fields of the kind", async () => {
    const api = await open("owner", "/account");
    const section = await card();
    fireEvent.click(await within(section).findByRole("button", { name: "Add account" }));
    const dialog = screen.getByRole("dialog", { name: "Add a secret manager account" });
    expect(options(within(dialog).getByLabelText("Kind"))).toEqual(["Doppler", "Infisical", "HashiCorp Vault"]);
    // Doppler has one address, so the form has no address field.
    expect(within(dialog).queryByLabelText("Address")).toBeNull();
    expect(dialog.textContent).toContain("The panel connects to https://api.doppler.com.");
    // An owner adds an account for its own customer.
    expect(within(dialog).queryByLabelText("Customer")).toBeNull();

    fireEvent.change(within(dialog).getByLabelText("Kind"), { target: { value: "vault" } });
    expect(within(dialog).getByLabelText("Address").closest(".field")!.textContent).toContain("must start with https:// and be public");
    expect((within(dialog).getByLabelText("Mount of the KV secrets engine (version 2)") as HTMLInputElement).value).toBe("secret");
    expect(within(dialog).getByLabelText('Token (for the sign-in "token")').getAttribute("type")).toBe("password");
    expect(within(dialog).queryByLabelText('Role ID (for the sign-in "approle")')).toBeNull();
    fireEvent.change(within(dialog).getByLabelText("Sign-in"), { target: { value: "approle" } });
    expect(within(dialog).queryByLabelText('Token (for the sign-in "token")')).toBeNull();
    expect(within(dialog).getByLabelText('Role ID (for the sign-in "approle")').getAttribute("type")).toBe("text");
    expect(within(dialog).getByLabelText('Secret ID (for the sign-in "approle")').getAttribute("type")).toBe("password");

    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: " Shop Vault " } });
    fireEvent.change(within(dialog).getByLabelText("Address"), { target: { value: "https://vault.example.com:8200" } });
    fireEvent.change(within(dialog).getByLabelText('Role ID (for the sign-in "approle")'), { target: { value: "role" } });
    fireEvent.change(within(dialog).getByLabelText('Secret ID (for the sign-in "approle")'), { target: { value: "bad" } });
    // The sign-in fails: the form shows the cause, and the panel keeps nothing.
    api.on("POST /secret-accounts", () => [422, { message: "HashiCorp Vault refused the AppRole of the account Shop Vault (HTTP status 400).", errors: { credentials: ["HashiCorp Vault refused the AppRole of the account Shop Vault (HTTP status 400)."] } }]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Add account" }));
    expect((await within(dialog).findByRole("alert")).textContent).toContain("refused the AppRole");

    const made = { ...account("owner", "Acme Vault"), id: "new", name: "Shop Vault", variables: 0 };
    api.on("POST /secret-accounts", () => [201, made]);
    api.change<{ data: SecretAccount[] }>("/secret-accounts", (body) => { body.data.push(made); });
    fireEvent.change(within(dialog).getByLabelText('Secret ID (for the sign-in "approle")'), { target: { value: "good" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add account" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api).at(-1)).toEqual(["POST", "/secret-accounts", {
      name: "Shop Vault", kind: "vault", address: "https://vault.example.com:8200",
      settings: { auth: "approle", mount: "secret", authMount: "approle", namespace: "" },
      credentials: { roleId: "role", secretId: "good" },
    }]);
    expect(await within(section).findByText("Shop Vault")).toBeTruthy();
  });

  it("changes the name only, with no credentials, and keeps an empty credential", async () => {
    const api = await open("owner", "/account");
    const section = await card();
    const vault = account("owner", "Acme Vault");
    fireEvent.click(await within(section).findByRole("button", { name: "Actions for the secret manager account Acme Vault" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change" }));
    const dialog = screen.getByRole("dialog", { name: "Change the secret manager account Acme Vault" });
    expect(within(dialog).queryByLabelText("Kind")).toBeNull();
    const token = within(dialog).getByLabelText('Token (for the sign-in "token")') as HTMLInputElement;
    expect(token.value).toBe("");
    expect(token.closest(".field")!.textContent).toContain("Leave it empty to keep the current value.");
    api.on(`PATCH /secret-accounts/${vault.id}`, () => ({ ...vault, name: "Shop Vault" }));
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Shop Vault" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    // A change of the name only does not make the panel sign in again.
    expect(changes(api).at(-1)).toEqual(["PATCH", `/secret-accounts/${vault.id}`, { name: "Shop Vault" }]);
    expect(within(section).getByText("Shop Vault")).toBeTruthy();
  });

  it("asks for the credentials again with a new address", async () => {
    const api = await open("owner", "/account");
    const section = await card();
    const vault = account("owner", "Acme Vault");
    fireEvent.click(await within(section).findByRole("button", { name: "Actions for the secret manager account Acme Vault" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change" }));
    const dialog = screen.getByRole("dialog", { name: "Change the secret manager account Acme Vault" });
    const token = () => within(dialog).getByLabelText('Token (for the sign-in "token")').closest(".field")!.textContent;
    // The same address in different letters keeps the credentials.
    fireEvent.change(within(dialog).getByLabelText("Address"), { target: { value: `${vault.address.toUpperCase()}/` } });
    expect(token()).toContain("Leave it empty to keep the current value.");
    // The panel does not send the current credentials to a different address.
    fireEvent.change(within(dialog).getByLabelText("Address"), { target: { value: "https://vault.example.net" } });
    expect(token()).not.toContain("Leave it empty");
    expect(dialog.textContent).toContain("A new address needs the credentials again.");
    api.on(`PATCH /secret-accounts/${vault.id}`, () => [422, { message: 'Enter the Token (for the sign-in "token").', errors: { "credentials.token": ['Enter the Token (for the sign-in "token").'] } }]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(token()).toContain('Enter the Token (for the sign-in "token").'));
    expect(changes(api).at(-1)).toEqual(["PATCH", `/secret-accounts/${vault.id}`, { name: "Acme Vault", address: "https://vault.example.net", credentials: {} }]);
  });

  it("checks an account and shows the cause of a failed sign-in", async () => {
    const api = await open("owner", "/account");
    const section = await card();
    const doppler = account("owner", "Acme Doppler");
    api.on(`POST /secret-accounts/${doppler.id}/check`, () => ({ ...doppler, checkedAt: "2026-11-14T09:00:00+00:00", checkError: "Doppler refused the token of the account Acme Doppler (HTTP status 401)." }));
    fireEvent.click(await within(section).findByRole("button", { name: "Actions for the secret manager account Acme Doppler" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Check" }));
    await waitFor(() => expect(row(section, "Acme Doppler").textContent).toContain("Sign-in failed"));
    expect(row(section, "Acme Doppler").textContent).toContain("Doppler refused the token of the account Acme Doppler (HTTP status 401).");
    expect(changes(api)).toEqual([["POST", `/secret-accounts/${doppler.id}/check`, undefined]]);
  });

  it("removes only an account that no reference uses", async () => {
    const api = panelApi("owner");
    api.change<{ data: SecretAccount[] }>("/secret-accounts", (body) => { body.data.find((a) => a.name === "Acme Doppler")!.variables = 0; });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/account"]}><App /></MemoryRouter>);
    const section = await card();
    fireEvent.click(await within(section).findByRole("button", { name: "Actions for the secret manager account Acme Vault" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    let dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("2 variables use this account. Remove the references first.");
    expect((within(dialog).getByRole("button", { name: "Remove account" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));

    const doppler = account("owner", "Acme Doppler");
    api.on(`DELETE /secret-accounts/${doppler.id}`, () => [204, null]);
    fireEvent.click(within(section).getByRole("button", { name: "Actions for the secret manager account Acme Doppler" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove account" }));
    await waitFor(() => expect(changes(api)).toEqual([["DELETE", `/secret-accounts/${doppler.id}`, undefined]]));
  });

  it("shows a reseller the accounts of its customers, and lets it select the customer of a new account", async () => {
    const api = await open("reseller", "/account");
    const section = await card();
    await within(section).findByText("Harbour Infisical");
    const infisical = row(section, "Harbour Infisical");
    expect(infisical.textContent).toContain("Harbour Books");
    expect(infisical.textContent).toContain("Sign-in failed");
    expect(infisical.textContent).toContain(account("reseller", "Harbour Infisical").checkError!);

    fireEvent.click(within(section).getByRole("button", { name: "Add account" }));
    const dialog = screen.getByRole("dialog");
    const customer = within(dialog).getByLabelText("Customer") as HTMLSelectElement;
    // The tree of the reseller, at all depths: Birch Florist is a customer of the sub-reseller Fjord Web Studio.
    expect(options(customer)).toEqual(["Birch Florist", "Corner Bakery", "Fjord Web Studio", "Harbour Books", "Northwind Agency"]);
    expect(customer.selectedOptions[0].textContent).toBe("Northwind Agency");
    fireEvent.change(customer, { target: { value: account("reseller", "Harbour Infisical").customerId } });
    fireEvent.change(within(dialog).getByLabelText("Kind"), { target: { value: "infisical" } });
    expect((within(dialog).getByLabelText("Address") as HTMLInputElement).value).toBe("https://app.infisical.com");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Books Infisical" } });
    fireEvent.change(within(dialog).getByLabelText("Project ID"), { target: { value: "books" } });
    fireEvent.change(within(dialog).getByLabelText("Environment slug, for example prod"), { target: { value: "prod" } });
    fireEvent.change(within(dialog).getByLabelText("Client ID of the machine identity"), { target: { value: "client" } });
    expect(within(dialog).getByLabelText("Client secret of the machine identity").getAttribute("type")).toBe("password");
    fireEvent.change(within(dialog).getByLabelText("Client secret of the machine identity"), { target: { value: "secret" } });
    api.on("POST /secret-accounts", () => [201, { ...account("reseller", "Harbour Infisical"), id: "new", name: "Books Infisical" }]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Add account" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api).at(-1)).toEqual(["POST", "/secret-accounts", {
      name: "Books Infisical", kind: "infisical", address: "https://app.infisical.com",
      settings: { projectId: "books", environment: "prod" }, credentials: { clientId: "client", clientSecret: "secret" },
      customerId: account("reseller", "Harbour Infisical").customerId,
    }]);
  });

  it("shows an administrator the accounts of all customers on the projects page", async () => {
    const api = await open("administrator", "/projects");
    const section = await card();
    await within(section).findByText("Harbour Infisical");
    expect(within(section).getAllByRole("columnheader").map((h) => h.textContent)).toContain("Customer");
    expect(row(section, "Acme Vault").textContent).toContain("Acme Ltd");
    expect(row(section, "Harbour Infisical").textContent).toContain("Harbour Books");

    fireEvent.click(within(section).getByRole("button", { name: "Add account" }));
    const dialog = screen.getByRole("dialog");
    // An account always belongs to one customer: the administrator selects it first.
    const customer = within(dialog).getByLabelText("Customer") as HTMLSelectElement;
    expect(customer.value).toBe("");
    expect((within(dialog).getByRole("button", { name: "Add account" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(within(dialog).getByLabelText("Kind"), { target: { value: "vault" } });
    expect(within(dialog).getByLabelText("Address").closest(".field")!.textContent).toContain("an address in a private network");
    fireEvent.change(customer, { target: { value: account("administrator", "Acme Vault").customerId } });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Provider Vault" } });
    fireEvent.change(within(dialog).getByLabelText("Address"), { target: { value: "http://10.0.0.5:8200" } });
    fireEvent.change(within(dialog).getByLabelText('Token (for the sign-in "token")'), { target: { value: "token" } });
    api.on("POST /secret-accounts", () => [201, { ...account("administrator", "Acme Vault"), id: "new", name: "Provider Vault", privateAddress: true }]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Add account" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api).at(-1)).toMatchObject(["POST", "/secret-accounts", { address: "http://10.0.0.5:8200", customerId: account("administrator", "Acme Vault").customerId, credentials: { token: "token" } }]);
  });

  it("is not on the account page of a member with a list of websites", async () => {
    const api = panelApi("owner");
    api.change<{ limitedWebsites?: boolean; scopes: string[] }>("/me", (body) => { body.limitedWebsites = true; });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={[`/websites/${website("shop.acme.example.com").id}/runtime`]}><App /></MemoryRouter>);
    const section = await variablesCard();
    // The member sees where the values are, and can read the values again.
    await within(section).findByText("DATABASE_PASSWORD");
    expect(section.textContent).toContain("from Acme Vault, path shop/production, key password");
    expect(within(section).getByRole("button", { name: "Apply secrets" })).toBeTruthy();
    // The member cannot add or remove a reference, and the panel does not read the accounts.
    expect(within(section).queryByRole("button", { name: "Remove DATABASE_PASSWORD" })).toBeNull();
    expect(within(section).queryByLabelText("From a secret manager")).toBeNull();
    expect(requested().some((url) => url.includes("/secret-accounts"))).toBe(false);
    // A value would replace the reference, so the member cannot set a value with its name.
    const form = within(section).getByRole("form", { name: "Add a variable" });
    fireEvent.change(within(form).getByLabelText("Name"), { target: { value: "DATABASE_PASSWORD" } });
    fireEvent.change(within(form).getByLabelText("Value"), { target: { value: "mine" } });
    expect((within(form).getByRole("button", { name: "Replace value" }) as HTMLButtonElement).disabled).toBe(true);
    expect(form.textContent).toContain("Ask a manager of the account to change it.");
    fireEvent.change(within(form).getByLabelText("Name"), { target: { value: "LOG_LEVEL" } });
    expect((within(form).getByRole("button", { name: /value|variable/ }) as HTMLButtonElement).disabled).toBe(false);
  });
});

describe("the references of a website", () => {
  it("lists the references of a website with their location, and adds a reference to an account of the customer", async () => {
    const api = await open("owner", () => `/websites/${website("shop.acme.example.com").id}/runtime`);
    const id = website("shop.acme.example.com").id;
    const section = await variablesCard();
    const list = await within(section).findByRole("list", { name: "Variables" });
    await within(list).findByText("DATABASE_PASSWORD");
    expect(within(list).getAllByRole("listitem").map((li) => li.querySelector("code")?.textContent)).toEqual(["DATABASE_PASSWORD", "REDIS_PASSWORD"]);
    expect(list.textContent).toContain("DATABASE_PASSWORD from Acme Vault, path shop/production, key password");
    expect(list.textContent).not.toContain("••••••");

    const form = within(section).getByRole("form", { name: "Add a variable" });
    expect(within(form).queryByLabelText("Account")).toBeNull();
    fireEvent.click(within(form).getByLabelText("From a secret manager"));
    expect(within(form).queryByLabelText("Value")).toBeNull();
    const select = await within(form).findByLabelText("Account");
    // Only the accounts of the customer of the website.
    expect(options(select)).toEqual(["Acme Doppler (Doppler)", "Acme Vault (HashiCorp Vault)"]);
    expect(within(form).getByLabelText("Path").closest(".field")!.textContent).toContain("PROJECT/CONFIG");
    fireEvent.change(select, { target: { value: account("owner", "Acme Vault").id } });
    expect(within(form).getByLabelText("Path").closest(".field")!.textContent).toContain("The path of the secret under the mount");
    fireEvent.change(within(form).getByLabelText("Name"), { target: { value: "STRIPE_KEY" } });
    fireEvent.change(within(form).getByLabelText("Path"), { target: { value: " shop/production " } });
    const added: SecretRef = { name: "STRIPE_KEY", accountId: account("owner", "Acme Vault").id, accountName: "Acme Vault", kind: "vault", path: "shop/production", key: "stripe" };

    // The API refuses the key: the message is next to the field.
    api.on(`PATCH /websites/${id}/secret-references`, () => [422, { message: "The key is not valid.", errors: { "references.STRIPE_KEY.key": ['Enter the key of the secret on one line, with up to 255 characters and no "/".'] } }]);
    fireEvent.change(within(form).getByLabelText("Key"), { target: { value: "a/b" } });
    fireEvent.click(within(form).getByRole("button", { name: "Add reference" }));
    await waitFor(() => expect(within(form).getByLabelText("Key").closest(".field")!.textContent).toContain('no "/"'));
    expect(within(section).queryByRole("alert")).toBeNull();

    const job = apiJob({ title: "Apply secret references", action: "SetRuntime", state: "running", websiteId: id });
    api.on(`PATCH /websites/${id}/secret-references`, () => [202, { data: [...refs("owner", "shop.acme.example.com"), added], job }]);
    fireEvent.change(within(form).getByLabelText("Key"), { target: { value: "stripe" } });
    fireEvent.click(within(form).getByRole("button", { name: "Add reference" }));
    await waitFor(() => expect(list.textContent).toContain("STRIPE_KEY from Acme Vault, path shop/production, key stripe"));
    expect(changes(api).at(-1)).toEqual(["PATCH", `/websites/${id}/secret-references`, { references: { STRIPE_KEY: { accountId: added.accountId, path: "shop/production", key: "stripe" } } }]);
    expect((within(form).getByLabelText("Name") as HTMLInputElement).value).toBe("");
  });

  it("removes a reference and reads the secrets again", async () => {
    const api = await open("owner", () => `/websites/${website("shop.acme.example.com").id}/runtime`);
    const id = website("shop.acme.example.com").id;
    const section = await variablesCard();
    api.on(`PATCH /websites/${id}/secret-references`, () => [202, { data: refs("owner", "shop.acme.example.com").slice(1), job: apiJob({ action: "SetRuntime", state: "running", websiteId: id }) }]);
    fireEvent.click(await within(section).findByRole("button", { name: "Remove DATABASE_PASSWORD" }));
    await waitFor(() => expect(within(section).queryByText("DATABASE_PASSWORD")).toBeNull());
    expect(changes(api).at(-1)).toEqual(["PATCH", `/websites/${id}/secret-references`, { references: { DATABASE_PASSWORD: null } }]);

    api.on(`POST /websites/${id}/secret-references/apply`, () => [202, { job: apiJob({ title: "Apply secrets", action: "SetRuntime", state: "running", websiteId: id }) }]);
    fireEvent.click(within(section).getByRole("button", { name: "Apply secrets" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["POST", `/websites/${id}/secret-references/apply`, undefined]));
  });

  it("shows the accounts of the customer of the website to an administrator and a reseller", async () => {
    await open("administrator", () => `/websites/${website("harbourbooks.example.net").id}/runtime`);
    let form = within(await variablesCard()).getByRole("form", { name: "Add a variable" });
    fireEvent.click(within(form).getByLabelText("From a secret manager"));
    expect(options(await within(form).findByLabelText("Account"))).toEqual(["Harbour Infisical (Infisical)"]);
    cleanup();
    reset();

    await open("reseller", () => `/websites/${website("northwind.example.com").id}/runtime`);
    form = within(await variablesCard()).getByRole("form", { name: "Add a variable" });
    fireEvent.click(within(form).getByLabelText("From a secret manager"));
    // The customer has no account: the form tells where to add one.
    expect((await within(form).findByRole("link", { name: "My account" })).getAttribute("href")).toBe("/account");
    expect(within(form).queryByLabelText("Account")).toBeNull();
    expect((within(form).getByRole("button", { name: "Add reference" }) as HTMLButtonElement).disabled).toBe(true);
  });

  it("makes the variables of a preview read-only while the preview gets the variables of its website", async () => {
    const preview = "pr-42.preview.acme.example.com";
    const api = panelApi("owner");
    await signIn(EMAIL.owner, "password");
    const base = website(preview).previewOf!.websiteId;
    render(<MemoryRouter initialEntries={[`/websites/${website(preview).id}/runtime`]}><App /></MemoryRouter>);
    // With the setting off, the preview has its own variables and references.
    let section = await variablesCard();
    expect(within(section).getByLabelText("From a secret manager")).toBeTruthy();
    cleanup();

    api.change<{ settings: { copyEnvironment: boolean } }>(`/websites/${base}/previews`, (body) => { body.settings.copyEnvironment = true; });
    render(<MemoryRouter initialEntries={[`/websites/${website(preview).id}/runtime`]}><App /></MemoryRouter>);
    section = await variablesCard();
    await within(section).findByText(/This website is the preview of pull request #42/);
    expect(within(section).getByRole("link", { name: "api.acme.example.com" }).getAttribute("href")).toBe(`/websites/${base}/runtime`);
    expect(within(section).queryByRole("form", { name: "Add a variable" })).toBeNull();
    expect(within(section).queryByLabelText("From a secret manager")).toBeNull();
  });
});

describe("the references of the projects", () => {
  it("lists the references of an environment, adds a reference to a project and removes one", async () => {
    const api = await open("owner", "/projects");
    const shop = project("owner", "Shop");
    const production = shop.environments.find((e) => e.name === "production")!;
    const shopCard = (await screen.findByRole("heading", { name: "Shop", level: 2 })).closest("section")!;
    const environment = within(shopCard).getByRole("list", { name: "Variables of the environment Shop (production)" });
    expect(within(environment).getAllByRole("listitem").map((li) => li.querySelector("code")?.textContent)).toEqual(["APP_ENV", "LOG_LEVEL", "STRIPE_SECRET"]);
    expect(environment.textContent).toContain("STRIPE_SECRET from Acme Doppler, path shop/prd, key STRIPE_SECRET_KEY");

    const form = within(shopCard).getByRole("form", { name: "Set a variable of the project Shop" });
    fireEvent.click(within(form).getByLabelText("From a secret manager"));
    const select = await within(form).findByLabelText("Account");
    expect(options(select)).toEqual(["Acme Doppler (Doppler)", "Acme Vault (HashiCorp Vault)"]);
    fireEvent.change(within(form).getByLabelText("Name"), { target: { value: "MAIL_PASSWORD" } });
    fireEvent.change(within(form).getByLabelText("Key"), { target: { value: "MAIL_PASSWORD" } });
    api.on(`PATCH /projects/${shop.id}/secret-references`, () => [200, { project: shop, jobs: [] }]);
    fireEvent.click(within(form).getByRole("button", { name: "Add reference" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["PATCH", `/projects/${shop.id}/secret-references`, { references: { MAIL_PASSWORD: { accountId: account("owner", "Acme Doppler").id, path: "", key: "MAIL_PASSWORD" } } }]));

    // A reference with the name of a value replaces the value.
    fireEvent.change(within(form).getByLabelText("Name"), { target: { value: "SENTRY_DSN" } });
    expect(within(form).getByRole("button", { name: "Replace with the reference" })).toBeTruthy();

    api.on(`PATCH /project-environments/${production.id}/secret-references`, () => [202, { project: shop, jobs: [apiJob({ action: "SetRuntime", state: "running", websiteId: website("shop.acme.example.com").id })] }]);
    fireEvent.click(within(shopCard).getByRole("button", { name: "Remove STRIPE_SECRET from the environment Shop (production)" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["PATCH", `/project-environments/${production.id}/secret-references`, { references: { STRIPE_SECRET: null } }]));
  });
});

describe("the references of the build secrets", () => {
  it("lists the references of the build secrets and adds one", async () => {
    const name = "api.acme.example.com";
    const api = panelApi("owner");
    await signIn(EMAIL.owner, "password");
    const id = website(name).id;
    const ref: SecretRef = { name: "SENTRY_TOKEN", accountId: account("owner", "Acme Doppler").id, accountName: "Acme Doppler", kind: "doppler", path: "", key: "SENTRY_TOKEN" };
    api.change<Deploy>(`/websites/${id}/deploy`, (body) => { body.source!.secretReferences = [ref]; });
    render(<MemoryRouter initialEntries={[`/websites/${id}/deploys`]}><App /></MemoryRouter>);
    const section = (await screen.findByRole("heading", { name: "Build secrets", level: 2 })).closest("section")!;
    const list = within(section).getByRole("list", { name: "Build secrets from a secret manager" });
    expect(list.textContent).toContain("SENTRY_TOKEN from Acme Doppler, key SENTRY_TOKEN");

    const form = within(section).getByRole("form", { name: "Add a build secret" });
    fireEvent.click(within(form).getByLabelText("From a secret manager"));
    expect(within(form).queryByLabelText("Value")).toBeNull();
    fireEvent.change(await within(form).findByLabelText("Account"), { target: { value: account("owner", "Acme Vault").id } });
    fireEvent.change(within(form).getByLabelText("Name"), { target: { value: "npm_token" } });
    fireEvent.change(within(form).getByLabelText("Path"), { target: { value: "ci" } });
    fireEvent.change(within(form).getByLabelText("Key"), { target: { value: "npm" } });
    api.on(`PATCH /websites/${id}/deploy/secret-references`, () => ({ data: [ref] }));
    fireEvent.click(within(form).getByRole("button", { name: "Add reference" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["PATCH", `/websites/${id}/deploy/secret-references`, { references: { NPM_TOKEN: { accountId: account("owner", "Acme Vault").id, path: "ci", key: "npm" } } }]));

    api.on(`PATCH /websites/${id}/deploy/secret-references`, () => ({ data: [] }));
    fireEvent.click(within(list).getByRole("button", { name: "Remove SENTRY_TOKEN" }));
    await waitFor(() => expect(changes(api).at(-1)).toEqual(["PATCH", `/websites/${id}/deploy/secret-references`, { references: { SENTRY_TOKEN: null } }]));
  });
});
