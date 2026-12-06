// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState, signIn } from "../api/store";
import type { StorageBucket, StorageInstance, StorageKey } from "../api/storage";
import type { Plan, Role } from "../api/types";
import { apiJob, EMAIL, fixture, panelApi, reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
  return api;
}

const main = () => screen.getByRole("main");
const card = (title: string) => within(main()).getByRole("heading", { name: title, level: 2 }).closest("section")!;
const rows = (title: string) => within(card(title)).getAllByRole("row").slice(1);
const buckets = (role: Role) => fixture<{ data: StorageBucket[] }>(role, "GET /storage-buckets").body.data;
const keys = (role: Role) => fixture<{ data: StorageKey[] }>(role, "GET /storage-keys").body.data;
const instances = (role: Role) => fixture<{ data: StorageInstance[] }>(role, "GET /storage-instances").body.data;
const bucket = (role: Role, name: string) => buckets(role).find((b) => b.name === name)!;
const customerId = (name: string) => getState().customers.find((c) => c.name === name)!.id;
const storageChanges = (api: PanelApi) => api.changes.filter((c) => c.path.startsWith("/storage")).map((c) => [c.method, c.path, c.body]);

describe("the buckets and the keys", () => {
  it("shows an owner its buckets and its keys with their grants", async () => {
    await open("owner");
    await waitFor(() => expect(rows("Buckets")).toHaveLength(3));
    expect(rows("Buckets")[0].textContent).toContain("acme-backups");
    expect(rows("Buckets")[0].textContent).toContain("https://s3.panel.example/acme-backups");
    expect(rows("Buckets")[0].textContent).toContain("web-2");
    expect(rows("Buckets")[0].textContent).toContain("Ready");
    // One customer: no customer names, and the plan use.
    expect(rows("Buckets")[0].textContent).not.toContain("Acme Ltd");
    expect(card("Buckets").textContent).toContain("Acme Ltd has 3 of 5 buckets.");
    // The bucket of the storage of a website names the website.
    expect(rows("Buckets")[2].textContent).toContain("api-acme-example-com-k7q2");
    expect(within(rows("Buckets")[2]).getByRole("link", { name: "api.acme.example.com" }).getAttribute("href")).toBe(`/websites/${bucket("owner", "api-acme-example-com-k7q2").websiteId}/storage`);
    expect(rows("Buckets")[1].textContent).toContain("CORS: 2 origins");

    await waitFor(() => expect(rows("Keys")).toHaveLength(3));
    const [backups, uploads, websiteKey] = rows("Keys");
    expect(backups.textContent).toContain("Nightly backups");
    expect(backups.textContent).toContain("CFSFWASDZSCKORDERDQP");
    expect(backups.textContent).toContain("acme-backups: write");
    expect(backups.textContent).toContain("acme-media: read");
    expect(backups.textContent).toContain("Active");
    expect(uploads.textContent).toContain("Shop uploads");
    expect(uploads.textContent).toContain("acme-media: write");
    expect(websiteKey.textContent).toContain("Website api.acme.example.com");
    expect(websiteKey.textContent).toContain("api-acme-example-com-k7q2: write");
    // The Storage tab of the website changes and removes the key of a website.
    expect(within(websiteKey).getByRole("link", { name: "api.acme.example.com" }).getAttribute("href")).toMatch(/^\/websites\/.+\/storage$/);
    expect(within(websiteKey).queryByRole("button", { name: /Actions for the key/ })).toBeNull();
    expect(within(backups).getByRole("button", { name: "Actions for the key Nightly backups" })).toBeTruthy();
    // The panel does not have the secret keys.
    expect(main().textContent).not.toContain("Secret key");
  });

  it("makes a bucket for an owner", async () => {
    const api = await open("owner");
    await waitFor(() => expect(rows("Buckets")).toHaveLength(3));
    const made: StorageBucket = { ...bucket("owner", "acme-media"), id: "01new", name: "acme-photos", url: "https://s3.panel.example/acme-photos", status: "creating" };
    api.on("POST /storage-buckets", () => [202, { storageBucket: made, storageInstance: null, job: apiJob({ action: "SetStorageBucket", ref: `storage-instance:${made.storageInstanceId}` }), instanceJob: null }]);
    fireEvent.click(within(main()).getByRole("button", { name: "New bucket" }));
    const dialog = screen.getByRole("dialog", { name: "New bucket" });
    // An owner has one customer, so the dialog has no customer field.
    expect(within(dialog).queryByLabelText("Customer")).toBeNull();
    expect(dialog.textContent).toContain("Acme Ltd has 3 of 5 buckets.");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "acme-photos" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create bucket" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    // The bucket goes in the storage instance that operates.
    expect(storageChanges(api)).toEqual([["POST", "/storage-buckets", { name: "acme-photos", customerId: customerId("Acme Ltd"), storageInstanceId: instances("owner")[0].id }]]);
  });

  it("shows the error of the API next to the name of a new bucket", async () => {
    const api = await open("owner");
    await waitFor(() => expect(rows("Buckets")).toHaveLength(3));
    api.on("POST /storage-buckets", () => [422, { message: "The name is in use.", errors: { name: ["A bucket with this name exists. The names of the buckets are unique on all storage servers."] } }]);
    fireEvent.click(within(main()).getByRole("button", { name: "New bucket" }));
    const dialog = screen.getByRole("dialog", { name: "New bucket" });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "media" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create bucket" }));
    await waitFor(() => expect(within(dialog).getByLabelText("Name").getAttribute("aria-invalid")).toBe("true"));
    expect(dialog.textContent).toContain("A bucket with this name exists.");
  });

  it("makes a key and shows its secret key one time", async () => {
    const api = await open("owner");
    await waitFor(() => expect(rows("Keys")).toHaveLength(3));
    const instance = instances("owner")[0];
    const media = bucket("owner", "acme-media");
    const backups = bucket("owner", "acme-backups");
    const made: StorageKey = {
      ...keys("owner")[0], id: "01key", name: "Gallery", accessKey: "CFNEWACCESSKEY000001", status: "pending",
      grants: [{ bucketId: backups.id, bucketName: "acme-backups", access: "read" }, { bucketId: media.id, bucketName: "acme-media", access: "write" }],
    };
    const secret = "s3cretS3cretS3cretS3cretS3cretS3cretS3cr";
    api.on("POST /storage-keys", () => [202, { storageKey: made, secretKey: secret, job: apiJob({ action: "SetStorageKeys", ref: `storage-instance:${instance.id}` }) }]);
    fireEvent.click(within(main()).getByRole("button", { name: "New key" }));
    const dialog = screen.getByRole("dialog", { name: "New key" });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Gallery" } });
    // The first row has the first bucket. Each bucket can be in one row only.
    expect((within(dialog).getByLabelText("Bucket 1") as HTMLSelectElement).value).toBe(backups.id);
    fireEvent.click(within(dialog).getByRole("button", { name: "Add a bucket" }));
    expect((within(dialog).getByLabelText("Bucket 2") as HTMLSelectElement).value).toBe(media.id);
    fireEvent.click(within(dialog).getByRole("button", { name: "Add a bucket" }));
    expect((within(dialog).getByLabelText("Bucket 3") as HTMLSelectElement).value).toBe(bucket("owner", "api-acme-example-com-k7q2").id);
    expect((within(dialog).getByRole("button", { name: "Add a bucket" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove api-acme-example-com-k7q2 from the key" }));
    fireEvent.change(within(dialog).getByLabelText("Access to bucket 2"), { target: { value: "write" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create key" }));

    const credentials = await screen.findByRole("dialog", { name: "Copy the secret key" });
    expect(storageChanges(api)).toEqual([["POST", "/storage-keys", {
      name: "Gallery", storageInstanceId: instance.id,
      grants: [{ bucketId: backups.id, access: "read" }, { bucketId: media.id, access: "write" }],
    }]]);
    expect(credentials.textContent).toContain("The panel shows the secret key only one time. Copy it now.");
    expect(within(credentials).getByLabelText("Endpoint").textContent).toBe("https://s3.panel.example");
    expect(within(credentials).getByLabelText("Region").textContent).toBe("us-east-1");
    expect(within(credentials).getByLabelText("Access key").textContent).toBe("CFNEWACCESSKEY000001");
    expect(within(credentials).getByLabelText("Secret key").textContent).toBe(secret);
    expect(within(credentials).getAllByRole("button", { name: "Copy" })).toHaveLength(4);
    fireEvent.click(within(credentials).getByRole("button", { name: "I copied the secret key" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(document.body.textContent).not.toContain(secret);
  });

  it("changes the buckets of a key", async () => {
    const api = await open("owner");
    await waitFor(() => expect(rows("Keys")).toHaveLength(3));
    const uploads = keys("owner").find((k) => k.name === "Shop uploads")!;
    const media = bucket("owner", "acme-media");
    const backups = bucket("owner", "acme-backups");
    api.on("PATCH /storage-keys/*", (body) => ({ storageKey: { ...uploads, ...(body as object), status: "pending" }, job: apiJob({ action: "SetStorageKeys", ref: `storage-instance:${uploads.storageInstanceId}` }) }));
    fireEvent.click(within(rows("Keys")[1]).getByRole("button", { name: "Actions for the key Shop uploads" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change" }));
    const dialog = screen.getByRole("dialog", { name: "Change the key Shop uploads" });
    expect((within(dialog).getByLabelText("Name") as HTMLInputElement).value).toBe("Shop uploads");
    expect((within(dialog).getByLabelText("Bucket 1") as HTMLSelectElement).value).toBe(media.id);
    expect((within(dialog).getByLabelText("Access to bucket 1") as HTMLSelectElement).value).toBe("write");
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove acme-media from the key" }));
    expect(within(dialog).queryByLabelText("Bucket 1")).toBeNull();
    expect(dialog.textContent).toContain("A key with no buckets has no access.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Add a bucket" }));
    fireEvent.change(within(dialog).getByLabelText("Bucket 1"), { target: { value: backups.id } });
    fireEvent.change(within(dialog).getByLabelText("Access to bucket 1"), { target: { value: "write" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save key" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(storageChanges(api)).toEqual([["PATCH", `/storage-keys/${uploads.id}`, { name: "Shop uploads", grants: [{ bucketId: backups.id, access: "write" }] }]]);
  });

  it("sends only the name when the grants of a key do not change", async () => {
    const api = await open("owner");
    await waitFor(() => expect(rows("Keys")).toHaveLength(3));
    const uploads = keys("owner").find((k) => k.name === "Shop uploads")!;
    api.on("PATCH /storage-keys/*", (body) => ({ storageKey: { ...uploads, ...(body as object) }, job: null }));
    fireEvent.click(within(rows("Keys")[1]).getByRole("button", { name: "Actions for the key Shop uploads" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change" }));
    const dialog = screen.getByRole("dialog", { name: "Change the key Shop uploads" });
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Shop images" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save key" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(storageChanges(api)).toEqual([["PATCH", `/storage-keys/${uploads.id}`, { name: "Shop images" }]]);
  });

  it("removes a key after a question", async () => {
    const api = await open("owner");
    await waitFor(() => expect(rows("Keys")).toHaveLength(3));
    const uploads = keys("owner").find((k) => k.name === "Shop uploads")!;
    api.on("DELETE /storage-keys/*", () => [202, { job: apiJob({ action: "SetStorageKeys" }) }]);
    fireEvent.click(within(rows("Keys")[1]).getByRole("button", { name: "Actions for the key Shop uploads" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    const confirm = screen.getByRole("dialog", { name: "Remove the key Shop uploads?" });
    expect(confirm.textContent).toContain(`The websites that use the access key ${uploads.accessKey} lose their access to the buckets of the key.`);
    fireEvent.click(within(confirm).getByRole("button", { name: "Remove key" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("DELETE"));
    expect(storageChanges(api)).toEqual([["DELETE", `/storage-keys/${uploads.id}`, undefined]]);
  });

  it("asks before it removes a bucket and its objects", async () => {
    const api = await open("owner");
    await waitFor(() => expect(rows("Buckets")).toHaveLength(3));
    const media = bucket("owner", "acme-media");
    api.on("DELETE /storage-buckets/*", () => [202, { job: apiJob({ action: "DeleteStorageBucket", ref: `storage-instance:${media.storageInstanceId}` }) }]);
    fireEvent.click(within(rows("Buckets")[1]).getByRole("button", { name: "Actions for the bucket acme-media" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    const confirm = screen.getByRole("dialog", { name: "Remove the bucket acme-media?" });
    expect(confirm.textContent).toContain("removes the bucket acme-media and all the objects in it. You cannot restore them.");
    expect(storageChanges(api)).toEqual([]);
    fireEvent.click(within(confirm).getByRole("button", { name: "Cancel" }));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(storageChanges(api)).toEqual([]);

    fireEvent.click(within(rows("Buckets")[1]).getByRole("button", { name: "Actions for the bucket acme-media" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Remove the bucket acme-media?" })).getByRole("button", { name: "Remove bucket" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("DELETE"));
    expect(storageChanges(api)).toEqual([["DELETE", `/storage-buckets/${media.id}`, undefined]]);
  });

  it("makes a failed bucket again", async () => {
    const api = await signedIn("owner");
    const media = bucket("owner", "acme-media");
    api.change<{ data: StorageBucket[] }>("/storage-buckets", (body) => { for (const b of body.data) if (b.id === media.id) b.status = "failed"; });
    api.on("POST /storage-buckets/*/retry", () => [202, { storageBucket: { ...media, status: "creating" }, job: apiJob({ action: "SetStorageBucket" }) }]);
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(rows("Buckets")[1].textContent).toContain("Failed"));
    fireEvent.click(within(rows("Buckets")[1]).getByRole("button", { name: "Actions for the bucket acme-media" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Try again" }));
    await waitFor(() => expect(storageChanges(api)).toEqual([["POST", `/storage-buckets/${media.id}/retry`, undefined]]));
  });

  it("writes a failed key again", async () => {
    const api = await signedIn("owner");
    const uploads = keys("owner").find((k) => k.name === "Shop uploads")!;
    api.change<{ data: StorageKey[] }>("/storage-keys", (body) => { for (const k of body.data) if (k.id === uploads.id) k.status = "failed"; });
    api.on("POST /storage-keys/*/retry", () => [202, { storageKey: { ...uploads, status: "pending" }, job: apiJob({ action: "SetStorageKeys" }) }]);
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(rows("Keys")[1].textContent).toContain("Failed"));
    fireEvent.click(within(rows("Keys")[1]).getByRole("button", { name: "Actions for the key Shop uploads" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Try again" }));
    await waitFor(() => expect(storageChanges(api)).toEqual([["POST", `/storage-keys/${uploads.id}/retry`, undefined]]));
  });

  it("shows a key removal that failed, and removes the key again", async () => {
    // The panel loads the jobs at the sign-in.
    const api = panelApi("owner");
    const uploads = keys("owner").find((k) => k.name === "Shop uploads")!;
    api.change<{ data: StorageKey[] }>("/storage-keys", (body) => { for (const k of body.data) if (k.id === uploads.id) k.status = "removing"; });
    api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => {
      body.data.unshift(apiJob({ id: "job-remove", action: "SetStorageKeys", ref: `storage-instance:${uploads.storageInstanceId}`, title: "Remove key Shop uploads", state: "failed", steps: ["Start SeaweedFS", "Write keys"], step: 1, error: "SeaweedFS did not answer." }));
    });
    await signIn(EMAIL.owner, "password");
    api.on("DELETE /storage-keys/*", () => [202, { job: apiJob({ action: "SetStorageKeys" }) }]);
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(rows("Keys")[1].textContent).toContain("SeaweedFS did not answer."));
    expect(rows("Keys")[1].textContent).toContain("Removing");
    fireEvent.click(within(rows("Keys")[1]).getByRole("button", { name: "Actions for the key Shop uploads" }));
    // A key that the panel removes cannot change.
    expect(screen.queryByRole("menuitem", { name: "Change" })).toBeNull();
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Remove the key Shop uploads?" })).getByRole("button", { name: "Remove key" }));
    await waitFor(() => expect(storageChanges(api)).toEqual([["DELETE", `/storage-keys/${uploads.id}`, undefined]]));
  });

  it("offers Remove for a removing key also when its failed job is not in the list of the jobs", async () => {
    const api = await signedIn("owner");
    const uploads = keys("owner").find((k) => k.name === "Shop uploads")!;
    api.change<{ data: StorageKey[] }>("/storage-keys", (body) => { for (const k of body.data) if (k.id === uploads.id) k.status = "removing"; });
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(rows("Keys")[1].textContent).toContain("Removing"));
    fireEvent.click(within(rows("Keys")[1]).getByRole("button", { name: "Actions for the key Shop uploads" }));
    expect(screen.getByRole("menuitem", { name: "Remove" })).toBeTruthy();
  });

  it("shows the error of the job that wrote the keys again for a failed key", async () => {
    const api = panelApi("owner");
    const uploads = keys("owner").find((k) => k.name === "Shop uploads")!;
    const ref = `storage-instance:${uploads.storageInstanceId}`;
    api.change<{ data: StorageKey[] }>("/storage-keys", (body) => { for (const k of body.data) if (k.id === uploads.id) k.status = "failed"; });
    api.change<{ data: unknown[] }>("/jobs?perPage=50", (body) => {
      // An old failure of the key, and a newer failure of the job that wrote all the keys again.
      body.data.unshift(apiJob({ id: "job-old", action: "SetStorageKeys", ref, title: "Create key Shop uploads", state: "failed", error: "An old error.", createdAt: "2026-11-13T10:00:00+00:00" }));
      body.data.unshift(apiJob({ id: "job-again", action: "SetStorageKeys", ref, title: "Give the keys the grants of bucket acme-media again", state: "failed", error: "SeaweedFS did not answer." }));
    });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(rows("Keys")[1].textContent).toContain("SeaweedFS did not answer."));
    expect(rows("Keys")[1].textContent).not.toContain("An old error.");
  });

  it("does not offer Remove for a bucket that the panel makes", async () => {
    const api = await signedIn("owner");
    const media = bucket("owner", "acme-media");
    api.change<{ data: StorageBucket[] }>("/storage-buckets", (body) => { for (const b of body.data) if (b.id === media.id) b.status = "creating"; });
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(rows("Buckets")[1].textContent).toContain("Creating"));
    expect(within(rows("Buckets")[1]).queryByRole("button", { name: "Actions for the bucket acme-media" })).toBeNull();
  });

  it("tells an owner when its plan does not include S3 storage", async () => {
    const api = panelApi("owner");
    api.change<{ data: Plan[] }>("/plans", (body) => { for (const p of body.data) p.features.storage_buckets = 0; });
    api.change<{ data: StorageInstance[] }>("/storage-instances", (body) => { body.data = []; });
    api.change<{ data: StorageBucket[] }>("/storage-buckets", (body) => { body.data = []; });
    api.change<{ data: StorageKey[] }>("/storage-keys", (body) => { body.data = []; });
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(main().textContent).toContain("The Business plan of Acme Ltd does not include S3 storage. Ask your provider for a different plan."));
    expect(within(main()).queryByRole("button", { name: "New bucket" })).toBeNull();
  });

  it("shows an administrator the buckets and the keys of all customers, with the plan of each customer", async () => {
    await open("administrator");
    await waitFor(() => expect(rows("Buckets")).toHaveLength(4));
    expect(rows("Buckets")[0].textContent).toContain("acme-backups");
    expect(rows("Buckets")[0].textContent).toContain("Acme Ltd");
    expect(rows("Buckets")[3].textContent).toContain("harbour-books-covers");
    expect(rows("Buckets")[3].textContent).toContain("Harbour Books");
    await waitFor(() => expect(rows("Keys")).toHaveLength(4));
    expect(rows("Keys")[0].textContent).toContain("Cover images");
    expect(rows("Keys")[0].textContent).toContain("Harbour Books");
    expect(rows("Keys")[0].textContent).toContain("harbour-books-covers: write");

    fireEvent.click(within(main()).getByRole("button", { name: "New bucket" }));
    const dialog = screen.getByRole("dialog", { name: "New bucket" });
    const select = within(dialog).getByLabelText("Customer");
    // A suspended customer cannot get a bucket.
    expect(within(select).queryByRole("option", { name: "Lawson & Co" })).toBeNull();
    fireEvent.change(select, { target: { value: customerId("Harbour Books") } });
    expect(dialog.textContent).toContain("Harbour Books has 1 of 5 buckets.");
    fireEvent.change(select, { target: { value: customerId("Corner Bakery") } });
    expect(dialog.textContent).toContain("The Starter plan of Corner Bakery does not include S3 storage.");
    expect((within(dialog).getByRole("button", { name: "Create bucket" }) as HTMLButtonElement).disabled).toBe(true);
    // The plan of a reseller counts the buckets of its customers. Its first bucket makes its storage instance.
    fireEvent.change(select, { target: { value: customerId("Northwind Agency") } });
    expect(dialog.textContent).toContain("Northwind Agency and its customers have 1 of 20 buckets.");
    expect(dialog.textContent).toContain("This is the first bucket of Northwind Agency. The panel also makes its storage instance on a storage server, with 1 vCPU, 512 MB memory and 100 GB disk, the S3 storage of its plan.");
    expect((within(dialog).getByRole("button", { name: "Create bucket" }) as HTMLButtonElement).disabled).toBe(false);
  });
});
