// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState, signIn } from "../api/store";
import type { StorageInstance } from "../api/storage";
import type { Role } from "../api/types";
import { apiJob, EMAIL, fixture, panelApi, refresh, reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, path = "/storage"): Promise<PanelApi> {
  const api = await signedIn(role);
  render(<MemoryRouter initialEntries={[path]}><App /></MemoryRouter>);
  return api;
}

const main = () => screen.getByRole("main");
const card = (title: string) => within(main()).getByRole("heading", { name: title, level: 2 }).closest("section")!;
// The page also has the tables of the buckets and the keys (storageBuckets.test.tsx).
const rows = () => within(card("Storage instances")).getAllByRole("row").slice(1);
const instances = (role: Role) => fixture<{ data: StorageInstance[] }>(role, "GET /storage-instances").body.data;
const customerId = (name: string) => getState().customers.find((c) => c.name === name)!.id;
const server = (name: string) => getState().servers.find((s) => s.name === name)!;

describe("the storage page", () => {
  it("shows the storage instances of all customers to an administrator, with their limits", async () => {
    const api = panelApi("administrator");
    let loads = 0;
    api.on("GET /storage-instances", () => { loads++; return fixture("administrator", "GET /storage-instances").body; });
    await signIn(EMAIL.administrator, "password");
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(rows()).toHaveLength(2));
    expect(rows()[0].textContent).toContain("https://s3.panel.example");
    expect(rows()[0].textContent).toContain("Acme Ltd");
    expect(rows()[0].textContent).toContain("On the server web-2");
    expect(rows()[0].textContent).toContain("512 MB memory");
    expect(rows()[0].textContent).toContain("20 GB disk");
    expect(rows()[0].textContent).toContain("Running");
    // The page loads the list one time when it opens.
    expect(loads).toBe(1);
    expect(rows()[1].textContent).toContain("Harbour Books");
    expect(rows()[1].textContent).toContain("256 MB memory");
    expect(screen.getByRole("link", { name: "Storage" })).toBeTruthy();
  });

  it("makes a storage instance for a customer with its limits", async () => {
    const api = await open("administrator");
    await waitFor(() => expect(rows()).toHaveLength(2));
    const made = { ...instances("administrator")[0], id: "01new", customerId: customerId("Corner Bakery"), status: "starting" };
    api.on("POST /storage-instances", () => [202, { storageInstance: made, job: apiJob({ action: "SetStorageInstance", ref: "storage-instance:01new" }) }]);
    fireEvent.click(within(main()).getByRole("button", { name: "New storage instance" }));
    const dialog = screen.getByRole("dialog", { name: "New storage instance" });
    fireEvent.change(within(dialog).getByLabelText("Customer"), { target: { value: customerId("Corner Bakery") } });
    fireEvent.change(within(dialog).getByLabelText("Storage server"), { target: { value: server("web-2").id } });
    fireEvent.change(within(dialog).getByLabelText(/^Disk \(GB\)/), { target: { value: "25" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create storage instance" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.filter((c) => c.path.startsWith("/storage")).map((c) => [c.method, c.path, c.body])).toEqual([
      ["POST", "/storage-instances", { customerId: customerId("Corner Bakery"), serverId: server("web-2").id, limits: { vcpus: 1, memoryBytes: 512 * 1024 ** 2, diskBytes: 25 * 1024 ** 3 } }],
    ]);
  });

  it("does not offer a storage server that does not answer", async () => {
    await signedIn("administrator");
    getState().servers.push({ ...server("web-2"), id: "01s3two", name: "s3-2" });
    server("web-2").state = "offline";
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(rows()).toHaveLength(2));
    fireEvent.click(within(main()).getByRole("button", { name: "New storage instance" }));
    const dialog = screen.getByRole("dialog", { name: "New storage instance" });
    fireEvent.change(within(dialog).getByLabelText("Customer"), { target: { value: customerId("Corner Bakery") } });
    const values = within(within(dialog).getByLabelText("Storage server")).getAllByRole("option").map((o) => (o as HTMLOptionElement).value);
    expect(values).toContain("01s3two");
    expect(values).not.toContain(server("web-2").id);
  });

  it("tells the administrator that no storage server is ready when the storage server does not answer", async () => {
    await signedIn("administrator");
    server("web-2").state = "lost";
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(rows()).toHaveLength(2));
    expect((within(main()).getByRole("button", { name: "New storage instance" }) as HTMLButtonElement).disabled).toBe(true);
    expect(within(main()).getByRole("status").textContent).toContain("No storage server is ready.");
  });

  it("shows the errors of the form, changes the limits and removes a storage instance", async () => {
    const api = await open("administrator");
    await waitFor(() => expect(rows()).toHaveLength(2));
    const books = instances("administrator").find((i) => i.customerId === customerId("Harbour Books"))!;
    api.on("PATCH /storage-instances/*", () => [422, { message: "The memory limit is too small.", errors: { "limits.memoryBytes": ["The memory limit must be 256 MB or more."] } }]);
    fireEvent.click(within(rows()[1]).getByRole("button", { name: "Actions for the storage instance of Harbour Books on web-2" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Change limits" }));
    const dialog = screen.getByRole("dialog", { name: "Change the limits" });
    fireEvent.change(within(dialog).getByLabelText(/^Memory \(MB\)/), { target: { value: "128" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save limits" }));
    await waitFor(() => expect(within(dialog).getByLabelText(/^Memory \(MB\)/).getAttribute("aria-invalid")).toBe("true"));
    expect(dialog.textContent).toContain("The memory limit must be 256 MB or more.");

    api.on("PATCH /storage-instances/*", (body) => ({ storageInstance: { ...books, limits: (body as { limits: unknown }).limits }, job: apiJob({ action: "SetStorageInstance" }) }));
    fireEvent.change(within(dialog).getByLabelText(/^Memory \(MB\)/), { target: { value: "1024" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save limits" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: `/storage-instances/${books.id}`, body: { limits: { vcpus: 0.5, memoryBytes: 1024 ** 3, diskBytes: 5 * 1024 ** 3 } } });

    api.on("DELETE /storage-instances/*", () => [202, { job: apiJob({ action: "DeleteStorageInstance" }) }]);
    fireEvent.click(within(rows()[1]).getByRole("button", { name: "Actions for the storage instance of Harbour Books on web-2" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    const confirm = screen.getByRole("dialog", { name: "Remove the storage instance?" });
    expect(confirm.textContent).toContain("stops SeaweedFS on web-2 and removes all the buckets and files of Harbour Books on that server");
    fireEvent.click(within(confirm).getByRole("button", { name: "Remove storage instance" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("DELETE"));
    expect(api.changes.at(-1)?.path).toBe(`/storage-instances/${books.id}`);
  });

  it("shows an owner only the storage of its account, with no actions", async () => {
    await open("owner");
    await waitFor(() => expect(rows()).toHaveLength(1));
    expect(rows()[0].textContent).toContain("https://s3.panel.example");
    expect(within(main()).queryByRole("button", { name: "New storage instance" })).toBeNull();
    expect(within(card("Storage instances")).queryByRole("button", { name: /^Actions for/ })).toBeNull();
  });

  it("tells an owner with no storage what to do", async () => {
    const api = await signedIn("owner");
    api.change<{ data: StorageInstance[] }>("/storage-instances", (body) => { body.data = []; });
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(main().textContent).toContain("Make a bucket for the files of your websites. The first bucket also sets up the S3 storage of your account on a storage server."));
    expect(within(main()).getByRole("button", { name: "New bucket" })).toBeTruthy();
    expect(within(main()).queryByRole("button", { name: "New key" })).toBeNull();
  });

  it("says when the panel cannot load the storage instances", async () => {
    const api = await signedIn("administrator");
    api.on("GET /storage-instances", () => [500, { message: "The server has an error." }]);
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(main().textContent).toContain("The panel could not load the storage instances."));
    expect(main().textContent).not.toContain("Loading…");
  });

  it("tells an administrator to set up a storage server first", async () => {
    const api = await signedIn("administrator");
    api.change<{ data: Record<string, unknown>[] }>("/servers", (body) => { for (const s of body.data) s.storage = null; });
    await refresh();
    render(<MemoryRouter initialEntries={["/storage"]}><App /></MemoryRouter>);
    await waitFor(() => expect(main().textContent).toContain("No storage server is ready."));
    expect((within(main()).getByRole("button", { name: "New storage instance" }) as HTMLButtonElement).disabled).toBe(true);
    expect(within(main()).getByRole("link", { name: "web-2" })).toBeTruthy();
  });
});

describe("the storage of a server", () => {
  it("shows the S3 endpoint of a storage server, and turns on storage on a server", async () => {
    const api = await signedIn("administrator");
    render(<MemoryRouter initialEntries={[`/servers/${server("web-2").id}`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "Storage", level: 2 })).closest("section")!;
    expect(card.textContent).toContain("https://s3.panel.example");
    expect(card.textContent).toContain("2 storage instances");
    // The name cannot change while the server has storage instances.
    expect((within(card).getByLabelText("Host name of the S3 endpoint") as HTMLInputElement).disabled).toBe(true);
    cleanup();

    // web-3 has no storage role. Storage gets the role first, and then the S3 endpoint.
    render(<MemoryRouter initialEntries={[`/servers/${server("web-3").id}`]}><App /></MemoryRouter>);
    const off = (await screen.findByRole("heading", { name: "Storage", level: 2 })).closest("section")!;
    expect(off.textContent).toContain("Storage is off on this server.");
    const id = server("web-3").id;
    api.on(`PATCH /servers/${id}`, () => ({ job: null }));
    api.on(`PUT /servers/${id}/storage`, () => [202, { job: apiJob({ action: "SetStorageServer" }) }]);
    fireEvent.change(within(off).getByLabelText("Host name of the S3 endpoint"), { target: { value: "S3.Web-3.example.net" } });
    fireEvent.click(within(off).getByRole("button", { name: "Turn on storage" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PUT"));
    expect(api.changes.filter((c) => c.path.startsWith("/servers")).map((c) => [c.method, c.path, c.body])).toEqual([
      ["PATCH", `/servers/${id}`, { roles: ["web", "storage"] }],
      ["PUT", `/servers/${id}/storage`, { hostname: "s3.web-3.example.net" }],
    ]);
  });

  it("shows storage as off on a server that kept the host name but lost the role", async () => {
    const api = await signedIn("administrator");
    const id = server("web-2").id;
    api.change<{ data: Record<string, unknown>[] }>("/servers", (body) => {
      for (const s of body.data) if (s.id === id) { s.roles = ["web", "database"]; s.storage = { hostname: "s3.panel.example", status: "running", instances: 0 }; }
    });
    await refresh();
    render(<MemoryRouter initialEntries={[`/servers/${id}`]}><App /></MemoryRouter>);
    const card = (await screen.findByRole("heading", { name: "Storage", level: 2 })).closest("section")!;
    expect(card.textContent).toContain("Storage is off on this server.");
    expect(card.textContent).not.toContain("Running");
    const button = within(card).getByRole("button", { name: "Turn on storage" }) as HTMLButtonElement;
    expect(button.disabled).toBe(false);
    api.on(`PATCH /servers/${id}`, () => ({ job: null }));
    api.on(`PUT /servers/${id}/storage`, () => [202, { job: apiJob({ action: "SetStorageServer" }) }]);
    fireEvent.click(button);
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PUT"));
    expect(api.changes.filter((c) => c.path.startsWith("/servers")).map((c) => [c.method, c.path])).toEqual([
      ["PATCH", `/servers/${id}`],
      ["PUT", `/servers/${id}/storage`],
    ]);
  });
});
