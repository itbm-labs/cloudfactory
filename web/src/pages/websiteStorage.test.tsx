// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState, signIn } from "../api/store";
import type { StorageBucket, WebsiteStorage } from "../api/storage";
import type { Plan, Role } from "../api/types";
import { apiJob, EMAIL, fixture, panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";
import { suggestBucketName } from "./website/StorageTab";

afterEach(() => {
  cleanup();
  reset();
});

/** Opens the Storage tab of a website of the sample data. */
function show(name: string) {
  render(<MemoryRouter initialEntries={[`/websites/${website(name).id}/storage`]}><App /></MemoryRouter>);
}

async function open(role: Role, name: string): Promise<PanelApi> {
  const api = await signedIn(role);
  show(name);
  return api;
}

const main = () => screen.getByRole("main");
const card = () => within(main()).getByRole("heading", { name: "Storage", level: 2 }).closest("section")!;
const storageOf = (role: Role, name: string) => fixture<{ storage: WebsiteStorage }>(role, `GET /websites/${website(name).id}/storage`).body.storage;
const bucket = (role: Role, name: string) => fixture<{ data: StorageBucket[] }>(role, "GET /storage-buckets").body.data.find((b) => b.name === name)!;
/** The changes of the storage of websites, with no sign-in. */
const changes = (api: PanelApi) => api.changes.filter((c) => c.path.endsWith("/storage")).map((c) => [c.method, c.path, c.body]);

/** The answer to a new storage: the bucket and the key of api.acme.example.com, for a different website. */
function madeStorage(role: Role, name: string, bucketName: string): WebsiteStorage {
  const on = storageOf(role, "api.acme.example.com");
  const id = website(name).id;
  return {
    ...on,
    bucket: { ...on.bucket!, id: "01newbucket", name: bucketName, status: "creating", websiteId: id, url: `https://s3.panel.example/${bucketName}` },
    key: { ...on.key!, id: "01newkey", name: `Website ${name}`, status: "pending", websiteId: id, accessKey: "CFNEWWEBSITEKEY00001", grants: [{ bucketId: "01newbucket", bucketName, access: "write" }] },
  };
}

describe("the storage of a website", () => {
  it("has a Storage tab after the Databases tab", async () => {
    await open("owner", "api.acme.example.com");
    const tabs = within(screen.getByRole("navigation", { name: "Website sections" })).getAllByRole("link").map((a) => a.textContent);
    expect(tabs.slice(tabs.indexOf("Databases"), tabs.indexOf("Databases") + 2)).toEqual(["Databases", "Storage"]);
  });

  it("shows the bucket, the key, the endpoint and the names of the variables", async () => {
    await open("owner", "api.acme.example.com");
    await waitFor(() => expect(card().textContent).toContain("api-acme-example-com-k7q2"));
    const table = within(card()).getByRole("table");
    const row = (name: string) => within(table).getByRole("rowheader", { name }).closest("tr")!.textContent;
    expect(row("Bucket")).toContain("Ready");
    expect(row("Key")).toContain("Website api.acme.example.com");
    expect(row("Key")).toContain("Active");
    expect(row("Key")).toContain("CFV7341MJUDNRNUSIJCU");
    expect(row("Endpoint")).toContain("https://s3.panel.example");
    expect(row("Region")).toContain("us-east-1");
    for (const name of ["AWS_ACCESS_KEY_ID", "AWS_BUCKET", "AWS_ENDPOINT_URL_S3", "AWS_SECRET_ACCESS_KEY", "AWS_USE_PATH_STYLE_ENDPOINT", "S3_BUCKET"]) expect(row("Variables")).toContain(name);
    // The panel never shows the values of the variables.
    expect(card().textContent).not.toContain("Secret key");
    const own = bucket("owner", "api-acme-example-com-k7q2");
    expect(within(card()).getByRole("link", { name: "Open the bucket on the Storage page" }).getAttribute("href")).toBe(`/storage?bucket=${own.id}`);
    expect(within(card()).queryByRole("button", { name: "Turn on storage" })).toBeNull();
  });

  it("turns on storage with a new bucket with a suggested name", async () => {
    const api = await open("owner", "shop.acme.example.com");
    const shop = website("shop.acme.example.com");
    await waitFor(() => expect(within(card()).getByRole("button", { name: "Turn on storage" })).toBeTruthy());
    expect(card().textContent).toContain("the website gets the S3 endpoint, the bucket, the region and the key in its environment variables");
    let sent = "";
    api.on("POST /websites/*/storage", (body) => {
      sent = (body as { name: string }).name;
      return [202, { storage: madeStorage("owner", shop.name, sent), jobs: [apiJob({ action: "SetStorageBucket", ref: "storage-instance:x", title: `Create bucket ${sent}` })] }];
    });
    fireEvent.click(within(card()).getByRole("button", { name: "Turn on storage" }));
    const dialog = screen.getByRole("dialog", { name: "Turn on storage" });
    const name = within(dialog).getByLabelText("Name of the new bucket") as HTMLInputElement;
    expect(name.value).toMatch(/^shop-acme-example-com-[a-z0-9]{4}$/);
    expect(dialog.textContent).toContain('The panel also makes the key "Website shop.acme.example.com".');
    fireEvent.click(within(dialog).getByRole("button", { name: "Turn on storage" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api)).toEqual([["POST", `/websites/${shop.id}/storage`, { name: name.value }]]);
    expect(sent).toBe(name.value);
    // The answer has the new storage. The key is not active yet.
    expect(card().textContent).toContain(sent);
    expect(card().textContent).toContain("Creating");
    expect(card().textContent).toContain("Pending");
    expect(within(card()).getByRole("status").textContent).toContain("When the key is active, the website starts again with the storage variables.");
  });

  it("lets the panel make the name when the name is empty", async () => {
    const api = await open("owner", "shop.acme.example.com");
    api.on("POST /websites/*/storage", () => [202, { storage: madeStorage("owner", "shop.acme.example.com", "shop-acme-example-com-q9z1"), jobs: [] }]);
    fireEvent.click(await within(card()).findByRole("button", { name: "Turn on storage" }));
    const dialog = screen.getByRole("dialog", { name: "Turn on storage" });
    fireEvent.change(within(dialog).getByLabelText("Name of the new bucket"), { target: { value: " " } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Turn on storage" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api).map((c) => c[2])).toEqual([{}]);
  });

  it("turns on storage with a bucket of the customer that no website uses", async () => {
    const api = await open("owner", "shop.acme.example.com");
    const shop = website("shop.acme.example.com");
    const media = bucket("owner", "acme-media");
    api.on("POST /websites/*/storage", () => [202, { storage: madeStorage("owner", shop.name, "acme-media"), jobs: [] }]);
    fireEvent.click(await within(card()).findByRole("button", { name: "Turn on storage" }));
    const dialog = screen.getByRole("dialog", { name: "Turn on storage" });
    await waitFor(() => expect(within(dialog).getByRole("radio", { name: /A bucket that no website uses/ })).toBeTruthy());
    fireEvent.click(within(dialog).getByRole("radio", { name: /A bucket that no website uses/ }));
    const select = within(dialog).getByLabelText("Bucket of the customer") as HTMLSelectElement;
    // The bucket of a different website is not free.
    expect([...select.options].map((o) => o.textContent)).toEqual(["acme-backups", "acme-media"]);
    fireEvent.change(select, { target: { value: media.id } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Turn on storage" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api)).toEqual([["POST", `/websites/${shop.id}/storage`, { bucketId: media.id }]]);
  });

  it("shows the refusal of the API", async () => {
    const api = await open("owner", "shop.acme.example.com");
    const message = "The storage of the website sets AWS_BUCKET. Remove the variable of the website first, or turn off the storage.";
    api.on("POST /websites/*/storage", () => [422, { message, errors: { website: [message] } }]);
    fireEvent.click(await within(card()).findByRole("button", { name: "Turn on storage" }));
    const dialog = screen.getByRole("dialog", { name: "Turn on storage" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Turn on storage" }));
    await waitFor(() => expect(within(dialog).getByRole("alert").textContent).toBe(message));
  });

  it("turns off storage after a question, and keeps the bucket", async () => {
    const api = await open("owner", "api.acme.example.com");
    const site = website("api.acme.example.com");
    const on = storageOf("owner", "api.acme.example.com");
    api.on("DELETE /websites/*/storage", () => {
      api.on(`GET /websites/${site.id}/storage`, () => ({ storage: { ...on, bucket: null, key: null, variables: [] } }));
      return [202, { jobs: [apiJob({ action: "SetStorageKeys", title: "Remove key Website api.acme.example.com" }), apiJob({ id: "job-2", action: "SetRuntime", websiteId: site.id, title: "Remove storage variables" })] }];
    });
    fireEvent.click(await within(card()).findByRole("button", { name: "Turn off storage" }));
    const confirm = screen.getByRole("dialog", { name: "Turn off the storage of this website?" });
    expect(confirm.textContent).toContain("The bucket api-acme-example-com-k7q2 and its objects stay.");
    fireEvent.click(within(confirm).getByRole("button", { name: "Cancel" }));
    expect(changes(api)).toEqual([]);

    fireEvent.click(within(card()).getByRole("button", { name: "Turn off storage" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Turn off the storage of this website?" })).getByRole("button", { name: "Turn off storage" }));
    await waitFor(() => expect(within(card()).getByRole("button", { name: "Turn on storage" })).toBeTruthy());
    expect(changes(api)).toEqual([["DELETE", `/websites/${site.id}/storage`, undefined]]);
  });

  it("tells that a static website gets no variables", async () => {
    const api = panelApi("owner");
    const shopId = fixture<{ data: { id: string; name: string }[] }>("owner", "GET /websites?perPage=100&page=1").body.data.find((w) => w.name === "shop.acme.example.com")!.id;
    api.change<{ data: { id: string; runtime: { family: string } }[] }>("/websites?perPage=100&page=1", (body) => { for (const w of body.data) if (w.id === shopId) w.runtime.family = "static"; });
    await signIn(EMAIL.owner, "password");
    show("shop.acme.example.com");
    await waitFor(() => expect(card().textContent).toContain("A static website has no environment variables, so it cannot get S3 storage."));
    expect(within(card()).queryByRole("button", { name: "Turn on storage" })).toBeNull();
  });

  it("tells when the plan does not include S3 storage", async () => {
    const api = panelApi("owner");
    api.change<{ data: Plan[] }>("/plans", (body) => { for (const p of body.data) p.features.storage_buckets = 0; });
    await signIn(EMAIL.owner, "password");
    show("shop.acme.example.com");
    await waitFor(() => expect(card().textContent).toContain("The Business plan of Acme Ltd does not include S3 storage. Ask your provider for a different plan."));
    expect((within(card()).getByRole("button", { name: "Turn on storage" }) as HTMLButtonElement).disabled).toBe(true);
  });

  it("gives a member with a list of websites no switch and no link to the Storage page", async () => {
    const api = await signedIn("owner");
    getState().session.user.limitedWebsites = true;
    show("api.acme.example.com");
    await waitFor(() => expect(card().textContent).toContain("api-acme-example-com-k7q2"));
    expect(within(card()).queryByRole("link", { name: "Open the bucket on the Storage page" })).toBeNull();
    expect(within(card()).queryByRole("button", { name: "Turn off storage" })).toBeNull();
    expect(card().textContent).toContain("Only a member who can change the websites and the storage can turn the storage of a website on or off.");
    cleanup();

    show("shop.acme.example.com");
    await waitFor(() => expect(card().textContent).toContain("Only a member who can change the websites and the storage"));
    expect(within(card()).queryByRole("button", { name: "Turn on storage" })).toBeNull();
    expect(changes(api)).toEqual([]);
  });

  it("gives a member who can only read the storage no switch", async () => {
    await signedIn("owner");
    const user = getState().session.user;
    user.scopes = user.scopes.filter((scope) => scope !== "storage:write");
    show("shop.acme.example.com");
    await waitFor(() => expect(card().textContent).toContain("Only a member who can change the websites and the storage"));
    expect(within(card()).queryByRole("button", { name: "Turn on storage" })).toBeNull();
  });

  it("shows the error when the API refuses to show the storage", async () => {
    const api = await signedIn("owner");
    api.on("GET /websites/*/storage", () => [403, { message: "This token does not have the scope websites:read." }]);
    show("api.acme.example.com");
    await waitFor(() => expect(within(card()).getByRole("alert").textContent).toBe("This token does not have the scope websites:read."));
  });
});

describe("the suggested name of a bucket", () => {
  it("makes a valid name from the name of the website", () => {
    expect(suggestBucketName({ name: "Shop.Acme.example.com" })).toMatch(/^shop-acme-example-com-[a-z0-9]{4}$/);
    expect(suggestBucketName({ name: `${"a".repeat(70)}.example.com` })).toMatch(/^a{58}-[a-z0-9]{4}$/);
    // A name that starts with "sthree-" is not valid for a bucket.
    expect(suggestBucketName({ name: "sthree.example.com" })).toMatch(/^website-[a-z0-9]{4}$/);
    expect(suggestBucketName({ name: "xn--bcher-kva.example" })).toMatch(/^xn-bcher-kva-example-[a-z0-9]{4}$/);
  });
});
