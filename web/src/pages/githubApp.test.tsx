// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter, useLocation } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import type { GitHubAppAnswer, GitHubInstallation, GitHubInstallations } from "../api/github";
import { signIn } from "../api/store";
import type { Deploy, Previews } from "../api/types";
import { RETURN_KEY, toGitHub } from "../features/GitHubApp";
import { EMAIL, fixture, panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";

// The GitHub App (docs/github-app.md). The sample data has the app "Cloudfactory Demo" and the
// GitHub account "acme-example" of the customer Acme Ltd, with two repositories.
const APP = fixture<GitHubAppAnswer>("administrator", "GET /github/app").body;
const [ACCOUNT] = fixture<GitHubInstallations>("owner", "GET /github/installations").body.data;

afterEach(() => {
  cleanup();
  reset();
  vi.restoreAllMocks();
  sessionStorage.removeItem(RETURN_KEY);
});

/** Shows the address of the router, so that a test can check it. */
function Address() {
  const location = useLocation();
  return <output data-testid="address">{location.pathname + location.search}</output>;
}

function show(path: string) {
  render(<MemoryRouter initialEntries={[path]}><App /><Address /></MemoryRouter>);
}

/** The changes of the test, with no sign-in. */
const changes = (api: PanelApi) => api.changes.filter((c) => c.path.startsWith("/github") || c.path.startsWith("/websites"));

/** The card with the heading. */
const card = async (name: string) => within((await screen.findByRole("heading", { name, level: 2 })).closest("section")!);

/** The Git source of api.acme.example.com, changed to deploy with the GitHub account of Acme Ltd. */
function githubSource(api: PanelApi, state: GitHubInstallation["state"] = "active"): string {
  const id = website("api.acme.example.com").id;
  api.change<Deploy>(`/websites/${id}/deploy`, (d) => {
    d.source = {
      ...d.source!,
      repository: "https://github.com/acme-example/api.git",
      github: { installationId: ACCOUNT.id, account: "acme-example", repository: "acme-example/api", repositoryUrl: "https://github.com/acme-example/api", state },
      deployKey: null,
      webhookUrl: null,
      webhookSecret: null,
    };
  });
  return id;
}

describe("the GitHub App of the panel", () => {
  it("shows the app to an administrator with no secret", async () => {
    await signedIn("administrator");
    show("/settings/github");
    // The card of the app replaces the card that loads it.
    await screen.findByText("Push, Pull request");
    const app = await card("GitHub App");
    expect(app.getByRole("link", { name: /Cloudfactory Demo/ }).getAttribute("href")).toBe(APP.app!.htmlUrl);
    expect(app.getByText("1234567")).toBeTruthy();
    expect(app.getByLabelText("Installation address").textContent).toBe(APP.app!.installUrl);
    expect(app.getByLabelText("Webhook address").textContent).toBe("https://panel.cloudfactory.io/api/v1/hooks/github");
    expect(app.getByText("Contents: read, Deployments: write, Metadata: read, Pull requests: write, Commit statuses: write")).toBeTruthy();
    expect(app.getByText("Push, Pull request")).toBeTruthy();
    const accounts = await card("Connected GitHub accounts");
    expect(await accounts.findByText("Acme Ltd")).toBeTruthy();
    expect(accounts.getByRole("link", { name: /acme-example/ }).getAttribute("href")).toBe(ACCOUNT.settingsUrl);
    // The answer has no key and no secret, and the page has no field with a secret.
    const text = document.body.textContent ?? "";
    for (const secret of ["client_secret", "clientSecret", "webhook_secret", "PRIVATE KEY", "pem"]) expect(text).not.toContain(secret);
    expect([...document.querySelectorAll("input, textarea")].filter((f) => (f as HTMLInputElement).value !== "" && (f as HTMLInputElement).type !== "radio" && (f as HTMLInputElement).type !== "checkbox")).toEqual([]);
  });

  it("makes the app with the manifest form", async () => {
    const api = await signedIn("administrator");
    api.change<GitHubAppAnswer>("/github/app", (a) => { a.app = null; });
    const manifest = JSON.stringify({ name: "Cloudfactory", url: "https://panel.cloudfactory.io" });
    api.on("POST /github/app/manifest", () => ({ url: "https://github.com/organizations/acme-example/settings/apps/new?state=Q2x", manifest }));
    const sent: HTMLFormElement[] = [];
    vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(function (this: HTMLFormElement) { sent.push(this); });
    show("/settings/github");

    await screen.findByText("https://panel.cloudfactory.io");
    const app = await card("GitHub App");
    expect((app.getByLabelText("Name of the app") as HTMLInputElement).value).toBe("Cloudfactory");
    fireEvent.click(app.getByRole("radio", { name: /^A GitHub organisation/ }));
    fireEvent.change(app.getByLabelText("Organisation"), { target: { value: " acme-example " } });
    fireEvent.click(app.getByRole("button", { name: "Make the GitHub App" }));

    // GitHub needs a POST of the browser with the manifest.
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(changes(api)).toEqual([{ method: "POST", path: "/github/app/manifest", body: { name: "Cloudfactory", organization: "acme-example" } }]);
    expect(sent[0].getAttribute("method")).toBe("post");
    expect(sent[0].getAttribute("action")).toBe("https://github.com/organizations/acme-example/settings/apps/new?state=Q2x");
    expect((sent[0].querySelector('input[name="manifest"]') as HTMLInputElement).value).toBe(manifest);
  });

  it("does not post the manifest to an address that is not on GitHub", async () => {
    const api = await signedIn("administrator");
    api.change<GitHubAppAnswer>("/github/app", (a) => { a.app = null; });
    api.on("POST /github/app/manifest", () => ({ url: "https://evil.example/settings/apps/new", manifest: "{}" }));
    const submit = vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(() => {});
    show("/settings/github");
    fireEvent.click(await screen.findByRole("button", { name: "Make the GitHub App" }));
    expect(await screen.findByText(/not on GitHub/)).toBeTruthy();
    expect(submit).not.toHaveBeenCalled();
  });

  it("saves the app after GitHub sends the browser back", async () => {
    const api = await signedIn("administrator");
    api.on("POST /github/app/callback", () => [201, APP]);
    show("/settings/github?code=c0de&state=s1");

    expect(await screen.findByText("The panel saved the GitHub App Cloudfactory Demo.")).toBeTruthy();
    expect(changes(api)).toEqual([{ method: "POST", path: "/github/app/callback", body: { code: "c0de", state: "s1" } }]);
    // The code and the state are for one use: the address does not keep them.
    expect(screen.getByTestId("address").textContent).toBe("/settings/github");
  });

  it("shows the error of the callback, and the form for a new app", async () => {
    const api = await signedIn("administrator");
    api.change<GitHubAppAnswer>("/github/app", (a) => { a.app = null; });
    const message = "The request is too old, or it is not yours. Start again.";
    api.on("POST /github/app/callback", () => [422, { message, errors: { state: [message] } }]);
    show("/settings/github?code=c0de&state=old");

    expect(await screen.findByText(message)).toBeTruthy();
    expect(screen.getByRole("button", { name: "Make the GitHub App" })).toBeTruthy();
    expect(screen.getByTestId("address").textContent).toBe("/settings/github");
  });

  it("changes the keys and removes the app", async () => {
    const api = await signedIn("administrator");
    api.on("PATCH /github/app", () => APP);
    show("/settings/github");
    await screen.findByText("Push, Pull request");
    const app = await card("GitHub App");

    fireEvent.click(app.getByRole("button", { name: "Change the keys" }));
    const dialog = within(screen.getByRole("dialog"));
    expect((dialog.getByLabelText("Client secret") as HTMLInputElement).type).toBe("password");
    expect((dialog.getByLabelText("Webhook secret") as HTMLInputElement).autocomplete).toBe("off");
    fireEvent.change(dialog.getByLabelText("Private key"), { target: { value: "-----BEGIN RSA PRIVATE KEY-----\nMIIE\n-----END RSA PRIVATE KEY-----" } });
    fireEvent.click(dialog.getByRole("button", { name: "Save keys" }));
    expect(await app.findByText("The panel saved the new keys.")).toBeTruthy();
    // Only the field with a value: the empty fields keep their values.
    expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: "/github/app", body: { privateKey: "-----BEGIN RSA PRIVATE KEY-----\nMIIE\n-----END RSA PRIVATE KEY-----" } });
    expect(screen.queryByRole("dialog")).toBeNull();

    const busy = "1 websites deploy with the GitHub App. Change their repository first.";
    api.on("DELETE /github/app", () => [409, { message: busy }]);
    fireEvent.click(app.getByRole("button", { name: "Remove" }));
    const confirm = within(screen.getByRole("dialog"));
    expect(confirm.getByRole("link", { name: /settings of the app/ }).getAttribute("href")).toBe(APP.app!.settingsUrl);
    fireEvent.click(confirm.getByRole("button", { name: "Remove" }));
    expect(await app.findByText(busy)).toBeTruthy();

    api.on("DELETE /github/app", () => [204, null]);
    fireEvent.click(app.getByRole("button", { name: "Remove" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Remove" }));
    expect(await screen.findByRole("button", { name: "Make the GitHub App" })).toBeTruthy();
    expect(api.changes.at(-1)).toEqual({ method: "DELETE", path: "/github/app", body: undefined });
  });

  it("does not show the GitHub App tab to an owner", async () => {
    await signedIn("owner");
    show("/settings/github");
    expect(await screen.findByRole("button", { name: "API tokens" })).toBeTruthy();
    expect(screen.queryByRole("button", { name: "GitHub App" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Make the GitHub App" })).toBeNull();
  });
});

describe("the GitHub accounts of a customer", () => {
  it("connects a GitHub account from the Deploys tab", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    const go = vi.spyOn(toGitHub, "go").mockImplementation(() => {});
    api.on("POST /github/installations/connect", () => ({ url: "https://github.com/apps/cloudfactory-demo/installations/new?state=abc" }));
    show(`/websites/${site.id}/deploys`);

    // The customer has a GitHub account, so the form of a new source starts with the GitHub App.
    expect((await screen.findByRole("radio", { name: /^GitHub, with the GitHub App/ }) as HTMLInputElement).checked).toBe(true);
    fireEvent.click(screen.getByRole("button", { name: "Connect a GitHub account" }));
    await waitFor(() => expect(go).toHaveBeenCalledWith("https://github.com/apps/cloudfactory-demo/installations/new?state=abc"));
    expect(changes(api)).toEqual([{ method: "POST", path: "/github/installations/connect", body: { customerId: site.customerId } }]);
    expect(sessionStorage.getItem(RETURN_KEY)).toBe(`/websites/${site.id}/deploys`);
  });

  it("finishes the connection on /github/connected and goes back to the website", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    sessionStorage.setItem(RETURN_KEY, `/websites/${site.id}/deploys`);
    api.on("POST /github/installations/callback", () => [201, ACCOUNT]);
    show("/github/connected?code=c0de&installation_id=55500001&setup_action=install&state=s2");

    expect(await screen.findByText("The panel connected the GitHub account acme-example.")).toBeTruthy();
    expect(changes(api)).toEqual([{ method: "POST", path: "/github/installations/callback", body: { state: "s2", installationId: 55500001, setupAction: "install", code: "c0de" } }]);
    expect(screen.getByTestId("address").textContent).toBe(`/websites/${site.id}/deploys`);
    expect(sessionStorage.getItem(RETURN_KEY)).toBeNull();
    expect((await screen.findByLabelText("GitHub account") as HTMLSelectElement).value).toBe(ACCOUNT.id);
  });

  it("shows the text for an approval by the organisation owner", async () => {
    const api = await signedIn("owner");
    api.on("POST /github/installations/callback", () => [202, { status: "requested", message: "An owner of the GitHub organisation must approve the app. Then select Connect a GitHub account again, as a GitHub user with admin access to each repository of the app." }]);
    show("/github/connected?installation_id=55500001&setup_action=request&state=s3");

    expect(await screen.findByText("An owner of the GitHub organisation must approve the app. Then select Connect a GitHub account again, as a GitHub user with admin access to each repository of the app.")).toBeTruthy();
    expect(changes(api)[0].body).toEqual({ state: "s3", installationId: 55500001, setupAction: "request", code: null });
    // With no saved page, the link goes to the account page.
    expect(screen.getByRole("link", { name: "Back to the panel" }).getAttribute("href")).toBe("/account");
  });

  it("shows the error of the connection and a link back to the panel", async () => {
    const api = await signedIn("owner");
    const message = "Your GitHub user does not control this GitHub account. Sign in to GitHub as the user of the account, or as a user with admin access to each repository of the app.";
    api.on("POST /github/installations/callback", () => [403, { message }]);
    show("/github/connected?code=c0de&installation_id=999&setup_action=install&state=s4");
    expect(await screen.findByText(message)).toBeTruthy();
    expect(screen.getByRole("link", { name: "Back to the panel" })).toBeTruthy();
  });

  it("sends nothing after a change of the repositories on GitHub, which has no state", async () => {
    const api = await signedIn("owner");
    show("/github/connected?installation_id=55500001&setup_action=update");
    expect(await screen.findByText("GitHub saved the change. The panel gets the change from GitHub.")).toBeTruthy();
    expect(changes(api)).toEqual([]);
  });

  it("picks a repository and a branch of the account", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    let sent: Record<string, unknown> = {};
    api.on(`PUT /websites/${site.id}/deploy`, (body) => {
      sent = body as Record<string, unknown>;
      const base = fixture<Deploy>("owner", `GET /websites/${website("api.acme.example.com").id}/deploy`).body;
      return { releases: [], source: { ...base.source!, repository: "https://github.com/acme-example/storefront.git", branch: "develop", deployKey: null, webhookUrl: null, webhookSecret: null, secrets: [],
        github: { installationId: ACCOUNT.id, account: "acme-example", repository: "acme-example/storefront", repositoryUrl: "https://github.com/acme-example/storefront", state: "active" } } };
    });
    show(`/websites/${site.id}/deploys`);

    expect((await screen.findByLabelText("GitHub account") as HTMLSelectElement).value).toBe(ACCOUNT.id);
    expect(screen.getByRole("option", { name: "acme-example (organisation)" })).toBeTruthy();
    const repository = await screen.findByLabelText("Repository") as HTMLSelectElement;
    expect(within(repository).getByRole("option", { name: "acme-example/api (private)" })).toBeTruthy();
    fireEvent.change(repository, { target: { value: "acme-example/storefront" } });
    // The branch is the default branch of the repository, and the list has its branches.
    const branch = screen.getByLabelText("Branch") as HTMLInputElement;
    expect(branch.value).toBe("main");
    await waitFor(() => expect(document.querySelectorAll(`datalist[id="${branch.getAttribute("list")}"] option`)).toHaveLength(3));
    fireEvent.change(branch, { target: { value: "develop" } });
    expect(screen.getByRole("radio", { name: /^Webhook/ }).closest("label")!.textContent).toContain("through the GitHub App");
    fireEvent.click(screen.getByRole("button", { name: "Connect repository" }));

    expect(await screen.findByRole("link", { name: /acme-example\/storefront/ })).toBeTruthy();
    expect(sent).toEqual({ repository: "acme-example/storefront", githubInstallationId: ACCOUNT.id, branch: "develop", webDirectory: "public", trigger: "manual", checkMinutes: 5, buildCommands: [], migrationCommand: null, buildMode: "commands" });
  });

  it("shows a GitHub source with no deploy key and no webhook", async () => {
    const api = await signedIn("owner");
    const id = githubSource(api);
    show(`/websites/${id}/deploys`);

    const repository = await card("Git repository");
    expect((await repository.findByRole("link", { name: /acme-example\/api/ })).getAttribute("href")).toBe("https://github.com/acme-example/api");
    expect(repository.getByText("From the GitHub account acme-example, with the GitHub App.")).toBeTruthy();
    const access = await card("Access to the repository");
    expect(access.getByText(/Each deploy gets a token from the GitHub App/)).toBeTruthy();
    expect(screen.queryByLabelText("Deploy key")).toBeNull();
    expect(screen.queryByLabelText("Webhook secret")).toBeNull();
    expect(screen.queryByRole("button", { name: "New address and secret" })).toBeNull();
  });

  it("shows why a suspended account cannot deploy", async () => {
    const api = await signedIn("owner");
    const id = githubSource(api, "suspended");
    show(`/websites/${id}/deploys`);
    const text = await screen.findByText("The GitHub App is suspended on the GitHub account acme-example. Unsuspend it on GitHub.");
    expect(text.className).toContain("text-danger");
  });

  it("changes a GitHub source to a different Git host", async () => {
    const api = await signedIn("owner");
    const id = githubSource(api);
    api.on(`PUT /websites/${id}/deploy`, () => fixture("owner", `GET /websites/${id}/deploy`).body);
    show(`/websites/${id}/deploys`);
    const repository = await card("Git repository");
    fireEvent.click(await repository.findByRole("button", { name: "Change" }));

    // The form starts with the account and the repository of the source.
    expect((await repository.findByLabelText("Repository") as HTMLSelectElement).value).toBe("acme-example/api");
    fireEvent.click(repository.getByRole("radio", { name: /^A different Git host/ }));
    fireEvent.change(repository.getByLabelText("Repository"), { target: { value: "git@gitlab.com:acme/api.git" } });
    fireEvent.click(repository.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PUT"));
    expect(api.changes.at(-1)?.body).toMatchObject({ repository: "git@gitlab.com:acme/api.git", githubInstallationId: null, branch: "main" });
  });

  it("a member with a list of websites sees no account choice and no connect button", async () => {
    const api = panelApi("owner");
    api.change<{ limitedWebsites?: boolean }>("/me", (body) => { body.limitedWebsites = true; });
    await signIn(EMAIL.owner, "password");
    const id = githubSource(api);
    api.on(`PUT /websites/${id}/deploy`, () => fixture("owner", `GET /websites/${id}/deploy`).body);
    show(`/websites/${id}/deploys`);
    const repository = await card("Git repository");
    fireEvent.click(await repository.findByRole("button", { name: "Change" }));

    const field = await repository.findByLabelText("Repository") as HTMLInputElement;
    expect(field.readOnly).toBe(true);
    expect(field.value).toBe("acme-example/api");
    expect(repository.queryByLabelText("GitHub account")).toBeNull();
    expect(repository.queryByRole("button", { name: "Connect a GitHub account" })).toBeNull();
    expect(repository.queryByRole("radio", { name: /^A different Git host/ })).toBeNull();
    fireEvent.click(repository.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PUT"));
    // The source keeps its account: the body has no account.
    expect(api.changes.at(-1)?.body).not.toHaveProperty("githubInstallationId");
    expect(api.changes.at(-1)?.body).toMatchObject({ repository: "acme-example/api" });
    // The API refuses the GitHub accounts to the member, so the page does not read them.
    expect(vi.mocked(fetch).mock.calls.some(([url]) => String(url).includes("/github/"))).toBe(false);
  });

  it("the previews card of a GitHub source shows the GitHub text and the comment link", async () => {
    const api = await signedIn("owner");
    const id = githubSource(api);
    api.change<Previews>(`/websites/${id}/previews`, (p) => { p.previews[0].commentUrl = "https://github.com/acme-example/api/pull/42#issuecomment-901"; });
    show(`/websites/${id}/deploys`);

    const previews = await card("Previews of pull requests");
    expect(await previews.findByText(/GitHub sends the pull request events to the panel through the GitHub App/)).toBeTruthy();
    expect(previews.queryByText(/On your Git host/)).toBeNull();
    expect(previews.getByRole("link", { name: /Comment on GitHub/ }).getAttribute("href")).toBe("https://github.com/acme-example/api/pull/42#issuecomment-901");
  });

  it("lists and removes the GitHub accounts on the account page", async () => {
    const api = await signedIn("owner");
    api.on(`DELETE /github/installations/${ACCOUNT.id}`, () => [204, null]);
    show("/account");

    const accounts = await card("GitHub accounts");
    expect(accounts.getByText("acme-example", { selector: "strong" })).toBeTruthy();
    expect(accounts.getByText("Selected repositories")).toBeTruthy();
    expect(accounts.getByRole("link", { name: /Configure on GitHub/ }).getAttribute("href")).toBe(ACCOUNT.settingsUrl);
    fireEvent.click(accounts.getByRole("button", { name: /^Remove\s*acme-example$/ }));
    const dialog = within(screen.getByRole("dialog", { name: "Remove the GitHub account acme-example?" }));
    fireEvent.click(dialog.getByRole("button", { name: "Remove" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "DELETE", path: `/github/installations/${ACCOUNT.id}`, body: undefined }));
  });

  it("shows no GitHub choice when the panel has no app", async () => {
    const api = await signedIn("owner");
    api.change<GitHubInstallations>("/github/installations", (g) => { g.app = null; g.data = []; });
    show(`/websites/${website("shop.acme.example.com").id}/deploys`);
    expect(await screen.findByRole("button", { name: "Connect repository" })).toBeTruthy();
    expect(screen.queryByRole("radio", { name: /^GitHub, with the GitHub App/ })).toBeNull();
    expect((screen.getByLabelText("Repository") as HTMLInputElement).tagName).toBe("INPUT");
  });
});
