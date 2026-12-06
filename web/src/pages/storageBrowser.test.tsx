// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import type { StorageBucket, StorageObjectPage } from "../api/storage";
import type { Role } from "../api/types";
import { apiJob, fixture, reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
  vi.restoreAllMocks();
});

async function open(role: Role, path = "/storage"): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={[path]}><App /></MemoryRouter>);
  return api;
}

const main = () => screen.getByRole("main");
const card = (title: string) => within(main()).getByRole("heading", { name: title, level: 2 }).closest("section")!;
const rows = (title: string) => within(card(title)).getAllByRole("row").slice(1);
const bucket = (role: Role, name: string) => fixture<{ data: StorageBucket[] }>(role, "GET /storage-buckets").body.data.find((b) => b.name === name)!;
const storageChanges = (api: PanelApi) => api.changes.filter((c) => c.path.startsWith("/storage") || c.path.startsWith("https://")).map((c) => [c.method, c.path, c.body]);

/** Opens the menu of a bucket on the Storage page, and selects the action. */
async function bucketAction(name: string, action: string) {
  await waitFor(() => expect(rows("Buckets").length).toBeGreaterThan(0));
  const row = rows("Buckets").find((r) => r.textContent?.includes(name))!;
  fireEvent.click(within(row).getByRole("button", { name: `Actions for the bucket ${name}` }));
  fireEvent.click(screen.getByRole("menuitem", { name: action }));
}

/** Opens the bucket browser of acme-media, and waits for its objects. */
async function browseMedia(role: Role = "owner"): Promise<PanelApi> {
  const api = await open(role);
  await bucketAction("acme-media", "Browse");
  await waitFor(() => expect(card("Objects in acme-media").textContent).toContain("logo.png"));
  return api;
}

describe("the bucket browser", () => {
  it("shows the folders and the objects of a bucket, and opens a folder", async () => {
    await browseMedia();
    const objects = card("Objects in acme-media");
    expect(rows("Objects in acme-media")).toHaveLength(3);
    expect(rows("Objects in acme-media")[0].textContent).toContain("uploads");
    expect(rows("Objects in acme-media")[1].textContent).toContain("logo.png");
    expect(rows("Objects in acme-media")[1].textContent).toContain("47.1 KB");
    expect(rows("Objects in acme-media")[2].textContent).toContain("price-list.pdf");
    expect(within(objects).queryByRole("button", { name: "Load more" })).toBeNull();

    fireEvent.click(within(objects).getByRole("button", { name: "Open the folder uploads" }));
    await waitFor(() => expect(card("Objects in acme-media").textContent).toContain("banner.jpg"));
    // The names are in the folder: the browser does not repeat the folder.
    expect(rows("Objects in acme-media").map((r) => r.textContent)).toEqual([
      expect.stringContaining("up one folder"),
      expect.stringContaining("banner.jpg"),
      expect.stringContaining("team.jpg"),
    ]);
    expect(card("Objects in acme-media").textContent).not.toContain("uploads/banner.jpg");
    const path = within(card("Objects in acme-media")).getByRole("navigation", { name: "Folder" });
    expect(within(path).getByRole("button", { name: "uploads" }).getAttribute("aria-current")).toBe("location");

    fireEvent.click(within(path).getByRole("button", { name: "acme-media" }));
    await waitFor(() => expect(card("Objects in acme-media").textContent).toContain("logo.png"));
    fireEvent.click(within(card("Objects in acme-media")).getByRole("button", { name: "Close the objects of acme-media" }));
    expect(within(main()).queryByRole("heading", { name: "Objects in acme-media" })).toBeNull();
  });

  it("loads the next page of a folder with the token", async () => {
    const api = await signedIn("owner");
    const media = bucket("owner", "acme-media");
    api.change<StorageObjectPage>(`/storage-buckets/${media.id}/objects`, (body) => { body.nextToken = "page 2"; });
    api.on(`GET /storage-buckets/${media.id}/objects?token=page%202`, () => ({ data: [{ key: "zebra.png", size: 2048, lastModified: "2026-11-30T09:00:00Z", etag: "abc" }], prefixes: [], nextToken: null }));
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await bucketAction("acme-media", "Browse");
    await waitFor(() => expect(within(card("Objects in acme-media")).getByRole("button", { name: "Load more" })).toBeTruthy());
    fireEvent.click(within(card("Objects in acme-media")).getByRole("button", { name: "Load more" }));
    await waitFor(() => expect(card("Objects in acme-media").textContent).toContain("zebra.png"));
    expect(rows("Objects in acme-media")).toHaveLength(4);
    expect(within(card("Objects in acme-media")).queryByRole("button", { name: "Load more" })).toBeNull();
  });

  it("opens the objects of a bucket from a link to the bucket", async () => {
    await open("owner", `/storage?bucket=${bucket("owner", "acme-media").id}`);
    await waitFor(() => expect(card("Objects in acme-media").textContent).toContain("price-list.pdf"));
  });

  it("downloads an object with a presigned link in a new window", async () => {
    const api = await browseMedia();
    const media = bucket("owner", "acme-media");
    const win = { opener: {} as unknown, location: { href: "" }, close: vi.fn() };
    vi.spyOn(window, "open").mockReturnValue(win as unknown as Window);
    const url = "https://s3.panel.example/acme-media/logo.png?X-Amz-Signature=abc";
    api.on("POST /storage-buckets/*/links", () => [201, { url, method: "get", expiresAt: "2026-12-06T10:15:00+00:00" }]);
    fireEvent.click(within(card("Objects in acme-media")).getByRole("button", { name: "Download logo.png" }));
    await waitFor(() => expect(win.location.href).toBe(url));
    // The page of the object cannot change the page of the panel.
    expect(win.opener).toBeNull();
    expect(storageChanges(api)).toEqual([["POST", `/storage-buckets/${media.id}/links`, { key: "logo.png", method: "get" }]]);
  });

  it("closes the window and shows the error when the panel cannot make the link", async () => {
    const api = await browseMedia();
    const win = { opener: {} as unknown, location: { href: "" }, close: vi.fn() };
    vi.spyOn(window, "open").mockReturnValue(win as unknown as Window);
    api.on("POST /storage-buckets/*/links", () => [422, { message: "Wait.", errors: { storageBucket: ["A change of this storage instance is in progress. Wait until it is complete."] } }]);
    fireEvent.click(within(card("Objects in acme-media")).getByRole("button", { name: "Download logo.png" }));
    await waitFor(() => expect(within(card("Objects in acme-media")).getByRole("alert").textContent).toContain("A change of this storage instance is in progress."));
    expect(win.close).toHaveBeenCalled();
  });

  it("makes a link that is valid for the time that the user selects", async () => {
    const api = await browseMedia();
    const media = bucket("owner", "acme-media");
    const url = "https://s3.panel.example/acme-media/price-list.pdf?X-Amz-Expires=604800&X-Amz-Signature=def";
    api.on("POST /storage-buckets/*/links", () => [201, { url, method: "get", expiresAt: "2026-12-13T10:00:00+00:00" }]);
    fireEvent.click(within(card("Objects in acme-media")).getByRole("button", { name: "More actions for price-list.pdf" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Copy link" }));
    const dialog = screen.getByRole("dialog", { name: "Link to price-list.pdf" });
    const select = within(dialog).getByLabelText("Valid for") as HTMLSelectElement;
    expect(select.value).toBe("900");
    expect([...select.options].map((o) => o.textContent)).toEqual(["15 minutes", "1 hour", "1 day", "7 days"]);
    expect(storageChanges(api)).toEqual([]);
    fireEvent.change(select, { target: { value: "604800" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Make link" }));
    await waitFor(() => expect(within(dialog).getByLabelText("Link").textContent).toBe(url));
    expect(dialog.textContent).toContain("13 December 2026");
    expect(within(dialog).getByRole("button", { name: "Copy" })).toBeTruthy();
    expect(storageChanges(api)).toEqual([["POST", `/storage-buckets/${media.id}/links`, { key: "price-list.pdf", method: "get", expiresIn: 604800 }]]);
    // The last "Close" button is the button of the dialog. The first one is in its heading.
    fireEvent.click(within(dialog).getAllByRole("button", { name: "Close" }).at(-1)!);
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("uploads files to the folder with presigned links and no other headers", async () => {
    const api = await browseMedia();
    const media = bucket("owner", "acme-media");
    fireEvent.click(within(card("Objects in acme-media")).getByRole("button", { name: "Open the folder uploads" }));
    await waitFor(() => expect(card("Objects in acme-media").textContent).toContain("banner.jpg"));
    api.on("POST /storage-buckets/*/links", (body) => {
      const { key } = body as { key: string };
      return [201, { url: `https://s3.panel.example/acme-media/${key}?X-Amz-Signature=${key.length}`, method: "put", expiresAt: "2026-12-06T10:15:00+00:00" }];
    });
    api.on("PUT https://s3.panel.example/acme-media/uploads/*", () => [200, ""]);
    const file = new File(["hello"], "notes.txt", { type: "text/plain" });
    fireEvent.change(within(card("Objects in acme-media")).getByLabelText("Upload files"), { target: { files: [file] } });
    await waitFor(() => expect(within(card("Objects in acme-media")).getByRole("status").textContent).toBe("Uploaded 1 file to uploads/."));
    expect(storageChanges(api)).toEqual([
      ["POST", `/storage-buckets/${media.id}/links`, { key: "uploads/notes.txt", method: "put" }],
      ["PUT", "https://s3.panel.example/acme-media/uploads/notes.txt?X-Amz-Signature=17", undefined],
    ]);
    // The signature covers only the host, so the request has no headers of the panel.
    const put = vi.mocked(fetch).mock.calls.find(([, init]) => init?.method === "PUT")!;
    expect(put[1]).toEqual({ method: "PUT", body: file });
  });

  it("shows the refusal of the storage server for an upload", async () => {
    const api = await browseMedia();
    api.on("POST /storage-buckets/*/links", () => [201, { url: "https://s3.panel.example/acme-media/notes.txt?X-Amz-Signature=1", method: "put", expiresAt: "2026-12-06T10:15:00+00:00" }]);
    api.on("PUT https://s3.panel.example/acme-media/*", () => [403, "<?xml version=\"1.0\"?><Error><Code>AccessDenied</Code><Message>Access Denied.</Message></Error>"]);
    fireEvent.change(within(card("Objects in acme-media")).getByLabelText("Upload files"), { target: { files: [new File(["x"], "notes.txt")] } });
    await waitFor(() => expect(within(card("Objects in acme-media")).getByRole("alert").textContent).toBe("The storage server refused notes.txt: AccessDenied (status 403)."));
  });

  it("deletes an object after a question", async () => {
    const api = await browseMedia();
    const media = bucket("owner", "acme-media");
    api.on("DELETE /storage-buckets/*/objects", () => [204, null]);
    fireEvent.click(within(card("Objects in acme-media")).getByRole("button", { name: "More actions for logo.png" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Delete" }));
    const confirm = screen.getByRole("dialog", { name: "Delete logo.png?" });
    expect(confirm.textContent).toContain("You cannot restore it.");
    fireEvent.click(within(confirm).getByRole("button", { name: "Cancel" }));
    expect(storageChanges(api)).toEqual([]);

    fireEvent.click(within(card("Objects in acme-media")).getByRole("button", { name: "More actions for logo.png" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Delete" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Delete logo.png?" })).getByRole("button", { name: "Delete object" }));
    await waitFor(() => expect(storageChanges(api)).toEqual([["DELETE", `/storage-buckets/${media.id}/objects`, { key: "logo.png" }]]));
  });

  it("shows the error of the storage server for a folder", async () => {
    const api = await signedIn("owner");
    api.on("GET /storage-buckets/*/objects", () => [502, { message: "The storage server gave the error AccessDenied." }]);
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await bucketAction("acme-media", "Browse");
    await waitFor(() => expect(within(card("Objects in acme-media")).getByRole("alert").textContent).toBe("The storage server gave the error AccessDenied."));
    expect(card("Objects in acme-media").textContent).toContain("The panel could not read this folder.");
  });

  it("offers Browse and CORS only for a bucket that is ready", async () => {
    const api = await signedIn("owner");
    const media = bucket("owner", "acme-media");
    api.change<{ data: StorageBucket[] }>("/storage-buckets", (body) => { for (const b of body.data) if (b.id === media.id) b.status = "failed"; });
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(rows("Buckets")[1].textContent).toContain("Failed"));
    fireEvent.click(within(rows("Buckets")[1]).getByRole("button", { name: "Actions for the bucket acme-media" }));
    expect(screen.getAllByRole("menuitem").map((m) => m.textContent)).toEqual(["Try again", "Remove"]);
    fireEvent.click(within(rows("Buckets")[1]).getByRole("button", { name: "Actions for the bucket acme-media" }));
    fireEvent.click(within(rows("Buckets")[0]).getByRole("button", { name: "Actions for the bucket acme-backups" }));
    expect(screen.getAllByRole("menuitem").map((m) => m.textContent)).toEqual(["Browse", "CORS", "Remove"]);
  });
});

describe("the CORS origins of a bucket", () => {
  it("changes the origins of a bucket", async () => {
    const api = await open("owner");
    const media = bucket("owner", "acme-media");
    api.on("PATCH /storage-buckets/*", (body) => ({ storageBucket: { ...media, ...(body as object) }, job: apiJob({ action: "SetStorageBucket", ref: `storage-instance:${media.storageInstanceId}`, title: "Change bucket acme-media" }) }));
    await bucketAction("acme-media", "CORS");
    const dialog = screen.getByRole("dialog", { name: "CORS origins of acme-media" });
    expect((within(dialog).getByLabelText("Origin 1") as HTMLInputElement).value).toBe("https://shop.acme.example.com");
    expect((within(dialog).getByLabelText("Origin 2") as HTMLInputElement).value).toBe("https://*.acme.example.com");
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove origin 2" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Add an origin" }));
    fireEvent.change(within(dialog).getByLabelText("Origin 2"), { target: { value: " HTTP://localhost:3000 " } });
    // An empty row does not go to the API.
    fireEvent.click(within(dialog).getByRole("button", { name: "Add an origin" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Save origins" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.filter((c) => c.path.startsWith("/storage")).map((c) => [c.method, c.path, c.body])).toEqual([
      ["PATCH", `/storage-buckets/${media.id}`, { corsOrigins: ["https://shop.acme.example.com", "http://localhost:3000"] }],
    ]);
  });

  it("removes all the origins of a bucket", async () => {
    const api = await open("owner");
    const media = bucket("owner", "acme-media");
    api.on("PATCH /storage-buckets/*", () => ({ storageBucket: { ...media, corsOrigins: [] }, job: apiJob({ action: "SetStorageBucket" }) }));
    await bucketAction("acme-media", "CORS");
    const dialog = screen.getByRole("dialog", { name: "CORS origins of acme-media" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove origin 2" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove origin 1" }));
    expect(dialog.textContent).toContain("Only the bucket browser of the panel can send requests to it from a browser.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Save origins" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.filter((c) => c.method === "PATCH").map((c) => c.body)).toEqual([{ corsOrigins: [] }]);
  });

  it("shows the error of an origin next to it", async () => {
    const api = await open("owner");
    api.on("PATCH /storage-buckets/*", () => [422, { message: "The origin is not valid.", errors: { "corsOrigins.1": ['Use "*" or an origin such as "https://shop.example.com" or "https://*.example.com", in lower case, with no path.'] } }]);
    await bucketAction("acme-media", "CORS");
    const dialog = screen.getByRole("dialog", { name: "CORS origins of acme-media" });
    fireEvent.change(within(dialog).getByLabelText("Origin 2"), { target: { value: "https://shop.example.com/path" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save origins" }));
    await waitFor(() => expect(within(dialog).getByLabelText("Origin 2").getAttribute("aria-invalid")).toBe("true"));
    expect(dialog.textContent).toContain("in lower case, with no path.");
    expect(within(dialog).getByLabelText("Origin 1").getAttribute("aria-invalid")).toBeNull();
    // The message shows only next to the origin.
    expect(within(dialog).queryByRole("alert")).toBeNull();
  });
});

describe("the bucket of a website", () => {
  it("does not offer to remove the bucket of a website", async () => {
    const api = await open("owner");
    const own = bucket("owner", "api-acme-example-com-k7q2");
    await bucketAction("api-acme-example-com-k7q2", "Remove");
    const dialog = screen.getByRole("dialog", { name: "Remove the bucket api-acme-example-com-k7q2?" });
    expect(dialog.textContent).toContain("The website api.acme.example.com uses this bucket. Turn off the storage of the website first");
    expect(within(dialog).getByRole("link", { name: "Storage tab of the website" }).getAttribute("href")).toBe(`/websites/${own.websiteId}/storage`);
    expect(within(dialog).queryByRole("button", { name: "Remove bucket" })).toBeNull();
    fireEvent.click(within(dialog).getAllByRole("button", { name: "Close" }).at(-1)!);
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(storageChanges(api)).toEqual([]);
  });
});
