import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { ContainerImage } from "../api/containerImages";
import { getState, signIn } from "../api/store";
import type { Role } from "../api/types";
import { EMAIL, fixture, panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, path = "/container-images"): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={[path]}><App /></MemoryRouter>);
  return api;
}

const images = (role: Role = "owner") => fixture<{ data: ContainerImage[] }>(role, "GET /container-images").body.data;
const image = (name: string) => images().find((i) => i.name === name)!;

describe("the container images of the customers", () => {
  it("shows the images of the customer with the digest that the panel pinned", async () => {
    await open("owner");
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Container images");
    const main = screen.getByRole("main");
    const shop = image("Shop API");
    const row = (await within(main).findByText("Shop API")).closest("tr")!;
    expect(row.textContent).toContain(`${shop.reference}:${shop.tag}`);
    expect(row.textContent).toContain(shop.digest.slice(7, 19));
    expect(row.textContent).toContain("Private");
    expect(row.textContent).toContain(`User ${shop.registryUsername}`);
    expect(within(main).getByText("Product docs").closest("tr")!.textContent).toContain("Public");
    // The page never shows a password: the API does not give it.
    expect(main.textContent).not.toContain("demo-registry-token");
  });

  it("adds an image with a sign-in to a private registry", async () => {
    const api = await open("owner");
    api.on("POST /container-images", (body) => [201, { ...image("Shop API"), ...(body as object), id: "new-image" }]);
    fireEvent.click(await screen.findByRole("button", { name: "Add image" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Billing" } });
    fireEvent.change(within(dialog).getByLabelText("Image"), { target: { value: " ghcr.io/acme/billing " } });
    fireEvent.change(within(dialog).getByLabelText("Tag"), { target: { value: "3.1" } });
    fireEvent.change(within(dialog).getByLabelText("HTTP port"), { target: { value: "3000" } });
    fireEvent.change(within(dialog).getByLabelText("Start command (optional)"), { target: { value: 'node "server one.js"' } });
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "The registry needs a sign-in" }));
    fireEvent.change(within(dialog).getByLabelText("User name"), { target: { value: "octocat" } });
    fireEvent.change(within(dialog).getByLabelText("Password or token"), { target: { value: "ghp_x" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add image" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({
      method: "POST", path: "/container-images", body: {
        customerId: website("acme.example.com").customerId, name: "Billing", reference: "ghcr.io/acme/billing", tag: "3.1",
        containerPort: 3000, command: ["node", "server one.js"], registryUsername: "octocat", registryPassword: "ghp_x",
      },
    });
  });

  it("shows the reason when the registry refuses the image", async () => {
    const api = await open("owner");
    api.on("POST /container-images", () => [422, { message: "The registry refused the sign-in.", errors: { registryPassword: ["The registry refused the sign-in. Check the user name and the password or the token."] } }]);
    fireEvent.click(await screen.findByRole("button", { name: "Add image" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Billing" } });
    fireEvent.change(within(dialog).getByLabelText("Image"), { target: { value: "ghcr.io/acme/billing" } });
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "The registry needs a sign-in" }));
    fireEvent.change(within(dialog).getByLabelText("User name"), { target: { value: "octocat" } });
    fireEvent.change(within(dialog).getByLabelText("Password or token"), { target: { value: "wrong" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add image" }));
    expect(await within(dialog).findByText("The registry refused the sign-in. Check the user name and the password or the token.")).toBeTruthy();
  });

  it("shows the sign-in error of the registry when the form has no sign-in fields", async () => {
    const api = await open("owner");
    const message = "The registry needs a sign-in for this image. Enter the user name and the password or the token.";
    api.on("POST /container-images", () => [422, { message, errors: { registryPassword: [message] } }]);
    fireEvent.click(await screen.findByRole("button", { name: "Add image" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Billing" } });
    fireEvent.change(within(dialog).getByLabelText("Image"), { target: { value: "ghcr.io/acme/billing" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add image" }));
    expect(await within(dialog).findByText(message)).toBeTruthy();
    expect(within(dialog).queryByLabelText("Password or token")).toBeNull();
  });

  it("gets the latest digest of the tag and tells how many websites get it", async () => {
    const api = await open("owner");
    const shop = image("Shop API");
    const digest = `sha256:${"ab".repeat(32)}`;
    api.on("PATCH /container-images/*", () => [202, { image: { ...shop, digest }, jobs: [{}, {}] }]);
    const row = (await within(screen.getByRole("main")).findByText("Shop API")).closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Actions for the image Shop API" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Get the latest digest" }));
    expect(await screen.findByRole("status")).toHaveProperty("textContent", `Shop API: the panel pinned the new digest ${"ab".repeat(6)}. 2 websites get it now.`);
    expect(api.changes.find((c) => c.method === "PATCH")).toEqual({ method: "PATCH", path: `/container-images/${shop.id}`, body: { tag: shop.tag } });
  });

  it("tells when the tag has no new digest, and websites that run an older version get the current version", async () => {
    const api = await open("owner");
    const shop = image("Shop API");
    let jobs = [{}];
    api.on("PATCH /container-images/*", () => [202, { image: shop, jobs }]);
    const row = (await within(screen.getByRole("main")).findByText("Shop API")).closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Actions for the image Shop API" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Get the latest digest" }));
    expect(await screen.findByRole("status")).toHaveProperty("textContent", `Shop API: the tag ${shop.tag} has no new digest. 1 website that runs an older version gets the current version now.`);
    jobs = [{}, {}];
    fireEvent.click(within(row).getByRole("button", { name: "Actions for the image Shop API" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Get the latest digest" }));
    await waitFor(() => expect(screen.getByRole("status").textContent).toBe(`Shop API: the tag ${shop.tag} has no new digest. 2 websites that run an older version get the current version now.`));
    jobs = [];
    fireEvent.click(within(row).getByRole("button", { name: "Actions for the image Shop API" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Get the latest digest" }));
    await waitFor(() => expect(screen.getByRole("status").textContent).toBe(`Shop API: the tag ${shop.tag} has no new digest.`));
  });

  it("renames an image with a quoted start command, and does not send the command again", async () => {
    const shop = image("Shop API");
    const command = ["sh", "-c", "exec node server.js --port $PORT"];
    const api = await signedIn("owner");
    api.change<{ data: ContainerImage[] }>("/container-images", (body) => { body.data.find((i) => i.id === shop.id)!.command = command; });
    api.on("PATCH /container-images/*", (body) => [200, { image: { ...shop, command, ...(body as object) }, jobs: [] }]);
    render(<MemoryRouter initialEntries={["/container-images"]}><App /></MemoryRouter>);
    const row = (await within(screen.getByRole("main")).findByText("Shop API")).closest("tr")!;
    expect(row.textContent).toContain('sh -c "exec node server.js --port $PORT"');
    fireEvent.click(within(row).getByRole("button", { name: "Actions for the image Shop API" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change" }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByLabelText("Start command (optional)")).toHaveProperty("value", 'sh -c "exec node server.js --port $PORT"');
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Shop" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save image" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/container-images/${shop.id}`, body: { name: "Shop" } });
  });

  it("shows a start command with no exact line as read-only, and never sends it", async () => {
    const shop = image("Shop API");
    // An argument with a space and the two types of quote has no line that splitCommand reads back.
    const command = ["sh", "-c", `echo "it's"`];
    const api = await signedIn("owner");
    api.change<{ data: ContainerImage[] }>("/container-images", (body) => { body.data.find((i) => i.id === shop.id)!.command = command; });
    api.on("PATCH /container-images/*", (body) => [200, { image: { ...shop, command, ...(body as object) }, jobs: [] }]);
    render(<MemoryRouter initialEntries={["/container-images"]}><App /></MemoryRouter>);
    const row = (await within(screen.getByRole("main")).findByText("Shop API")).closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Actions for the image Shop API" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change" }));
    const dialog = screen.getByRole("dialog");
    const field = within(dialog).getByLabelText("Start command (optional)");
    expect(field).toHaveProperty("readOnly", true);
    expect(dialog.textContent).toContain("The panel cannot show this start command as one line. Use cf container-images set with --arg to change it.");
    fireEvent.change(field, { target: { value: "node server.js" } });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Shop" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save image" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/container-images/${shop.id}`, body: { name: "Shop" } });
  });

  it("shows the error of an argument of the start command at the field", async () => {
    const api = await open("owner");
    const message = "The argument 2 of the start command must not be longer than 4096 characters.";
    api.on("POST /container-images", () => [422, { message, errors: { "command.1": [message] } }]);
    fireEvent.click(await screen.findByRole("button", { name: "Add image" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Billing" } });
    fireEvent.change(within(dialog).getByLabelText("Image"), { target: { value: "ghcr.io/acme/billing" } });
    fireEvent.change(within(dialog).getByLabelText("Start command (optional)"), { target: { value: `node ${"x".repeat(5000)}` } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add image" }));
    const error = await within(dialog).findByText(message);
    expect(error.className).toBe("error");
    expect(within(dialog).getByLabelText("Start command (optional)").getAttribute("aria-describedby")).toContain(error.id);
    // The field shows the message, so the alert does not repeat it.
    expect(within(dialog).queryByRole("alert")).toBeNull();
  });

  it("shows the error of the last action, not an older error", async () => {
    const api = await open("owner");
    const pullError = "The registry does not have 2026-11 of this image.";
    const removeError = "A website uses this image. Change the runtime of the website first.";
    api.on("PATCH /container-images/*", () => [422, { message: pullError, errors: { tag: [pullError] } }]);
    api.on("DELETE /container-images/*", () => [409, { message: removeError }]);
    const main = screen.getByRole("main");
    const row = (await within(main).findByText("Product docs")).closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Actions for the image Product docs" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Get the latest digest" }));
    expect(await within(main).findByText(pullError)).toBeTruthy();
    fireEvent.click(within(row).getByRole("button", { name: "Actions for the image Product docs" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Remove image" }));
    expect(await within(main).findByText(removeError)).toBeTruthy();
    expect(within(main).queryByText(pullError)).toBeNull();
  });

  it("shows no form when the plan has no own container images", async () => {
    const api = panelApi("owner");
    api.change<{ canAdd: boolean }>("/container-images", (body) => { body.canAdd = false; });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/container-images"]}><App /></MemoryRouter>);
    expect(await screen.findByText("Your plan does not include own container images. Ask your provider for a plan with them.")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Add image" })).toBeNull();
    // The API refuses a change of the image, but not of its name. The user can also remove it.
    const shop = image("Shop API");
    api.on("PATCH /container-images/*", (body) => [200, { image: { ...shop, ...(body as object) }, jobs: [] }]);
    const row = (await within(screen.getByRole("main")).findByText("Shop API")).closest("tr")!;
    fireEvent.click(within(row).getByRole("button", { name: "Actions for the image Shop API" }));
    expect(screen.getAllByRole("menuitem").map((m) => m.textContent)).toEqual(["Change", "Remove"]);
    fireEvent.click(screen.getByRole("menuitem", { name: "Change" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("Your plan does not include own container images. You can change only the name.");
    expect(within(dialog).queryByLabelText("Tag")).toBeNull();
    expect(within(dialog).queryByLabelText("Start command (optional)")).toBeNull();
    expect(within(dialog).queryByRole("checkbox")).toBeNull();
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Shop" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save image" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/container-images/${shop.id}`, body: { name: "Shop" } });
  });

  it("lists the images of the customer in the runtimes of a new website", async () => {
    await open("owner", "/websites/new");
    const group = (await screen.findByText("Own container images")).closest("fieldset")!;
    fireEvent.click(within(group).getByRole("radio", { name: /Shop API/ }));
    expect(within(group).getByRole("radio", { name: /Shop API/ })).toHaveProperty("checked", true);
    // An own image has no signature and no scan. The page does not say that it has.
    expect(screen.getByText(/does not check the signature of an own image/)).toBeTruthy();
    expect(screen.queryByText(/Each image is signed and scanned/)).toBeNull();
  });

  it("selects the usual runtime when the customer of a new website changes from an own image", async () => {
    await open("administrator", "/websites/new");
    const shop = images("administrator").find((i) => i.name === "Shop API")!;
    const other = images("administrator").find((i) => i.customerId !== shop.customerId)!;
    const customer = await screen.findByLabelText("Customer");
    fireEvent.change(customer, { target: { value: shop.customerId } });
    fireEvent.click(within((await screen.findByText("Own container images")).closest("fieldset")!).getByRole("radio", { name: /Shop API/ }));
    fireEvent.change(customer, { target: { value: other.customerId } });
    const group = (await screen.findByText("Own container images")).closest("fieldset")!;
    await waitFor(() => expect(within(group).getByRole("radio", { name: new RegExp(other.name) })).toHaveProperty("checked", false));
    expect(screen.getByRole("radio", { name: "FrankenPHP" })).toHaveProperty("checked", true);
  });

  it("shows the own image of a website, and changes to a different image of the customer", async () => {
    const shop = image("Shop API");
    const docs = image("Product docs");
    const api = panelApi("owner");
    api.change<{ data: { name: string; runtime: Record<string, unknown> }[] }>("/websites?perPage=100&page=1", (body) => {
      const w = body.data.find((x) => x.name === "storefront.acme.example.com")!;
      w.runtime = { ...w.runtime, imageId: shop.id, family: "custom", image: `${shop.reference}:${shop.tag}`, digest: shop.digest, ownImage: true };
    });
    await signIn(EMAIL.owner, "password");
    const site = website("storefront.acme.example.com");
    api.on("PUT /websites/*/runtime", () => [202, { website: null, job: { id: "job-1", title: "Change runtime to Product docs", ref: null, action: "SetRuntime", state: "queued", steps: [], step: 0, error: null, websiteId: site.id, serverId: null, createdAt: "2026-11-14T10:00:00+00:00", finishedAt: null } }]);
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "Container image" })).closest("section")!;
    await waitFor(() => expect(card.textContent).toContain(`Shop API · ${shop.reference}:${shop.tag}`));
    expect(card.textContent).toContain(shop.digest.slice(7, 19));
    expect(card.textContent).toContain(`port ${shop.containerPort}`);
    fireEvent.click(within(card).getByRole("radio", { name: /Product docs/ }));
    fireEvent.click(within(card).getByRole("button", { name: "Change image" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PUT", path: `/websites/${site.id}/runtime`, body: { imageId: docs.id } }));
  });

  it("shows the own image to a member with a list of websites, who cannot read the images of the customer", async () => {
    const shop = image("Shop API");
    const api = panelApi("owner");
    api.change<{ data: { name: string; runtime: Record<string, unknown> }[] }>("/websites?perPage=100&page=1", (body) => {
      const w = body.data.find((x) => x.name === "storefront.acme.example.com")!;
      w.runtime = { ...w.runtime, imageId: shop.id, family: "custom", image: `${shop.reference}:${shop.tag}`, digest: shop.digest, ownImage: true, behind: true };
    });
    // The API refuses the list of the images to such a member. The card does not ask for it.
    let asked = 0;
    api.on("GET /container-images", () => { asked += 1; return [403, { message: "Your access is limited to some websites of the account." }]; });
    await signIn(EMAIL.owner, "password");
    getState().session.user.limitedWebsites = true;
    const site = website("storefront.acme.example.com");
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "Container image" })).closest("section")!;
    await waitFor(() => expect(card.textContent).toContain(`The website runs the container image ${shop.reference}:${shop.tag} of the customer.`));
    expect(card.textContent).toContain("Ask a manager of the account to update the image.");
    expect(card.textContent).not.toContain("Your access is limited");
    expect(asked).toBe(0);
  });

  it("warns when the last update of a website failed and the website runs an older version", async () => {
    const shop = image("Shop API");
    const old = `sha256:${"0".repeat(64)}`;
    const api = panelApi("owner");
    api.change<{ data: { name: string; runtime: Record<string, unknown> }[] }>("/websites?perPage=100&page=1", (body) => {
      const w = body.data.find((x) => x.name === "storefront.acme.example.com")!;
      w.runtime = { ...w.runtime, imageId: shop.id, family: "custom", image: `${shop.reference}:${shop.tag}`, digest: old, ownImage: true, behind: true };
    });
    await signIn(EMAIL.owner, "password");
    const site = website("storefront.acme.example.com");
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "Container image" })).closest("section")!;
    await waitFor(() => expect(card.textContent).toContain("The website runs an older version of the image."));
    expect(card.textContent).toContain("0".repeat(12));
    // The port of the image is not the port of the older version.
    expect(card.textContent).not.toContain(`port ${shop.containerPort}`);
  });

  it("offers no change of the own image of a website when the plan has no own container images", async () => {
    const shop = image("Shop API");
    const api = panelApi("owner");
    api.change<{ canAdd: boolean }>("/container-images", (body) => { body.canAdd = false; });
    api.change<{ data: { name: string; runtime: Record<string, unknown> }[] }>("/websites?perPage=100&page=1", (body) => {
      const w = body.data.find((x) => x.name === "storefront.acme.example.com")!;
      w.runtime = { ...w.runtime, imageId: shop.id, family: "custom", image: `${shop.reference}:${shop.tag}`, digest: `sha256:${"0".repeat(64)}`, ownImage: true, behind: true };
    });
    await signIn(EMAIL.owner, "password");
    const site = website("storefront.acme.example.com");
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "Container image" })).closest("section")!;
    await waitFor(() => expect(card.textContent).toContain(`Shop API · ${shop.reference}:${shop.tag}`));
    expect(card.textContent).toContain("The website runs an older version of the image.");
    expect(card.textContent).toContain("Your plan does not include own container images, so the panel cannot update the image.");
    expect(card.textContent).not.toContain("Get the latest digest");
    expect(within(card).queryByRole("radio")).toBeNull();
    expect(within(card).queryByRole("button", { name: "Change image" })).toBeNull();
  });
});
