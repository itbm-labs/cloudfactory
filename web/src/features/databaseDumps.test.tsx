// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { DatabaseDump } from "../api/database-dumps";
import { getState } from "../api/store";
import { apiJob, fixture, reset, signedIn, website, type PanelApi } from "../test/panelApi";
import { DatabasesPanel } from "./DatabasesPanel";

let api: PanelApi;
beforeEach(async () => {
  api = await signedIn("owner");
});
afterEach(() => {
  cleanup();
  reset();
  vi.restoreAllMocks();
});

// The sample data has a MariaDB database of the shop of Acme with an export from yesterday, and
// a Valkey database.
const shopSite = () => website("shop.acme.example.com");
const shop = () => getState().databases.find((d) => d.websiteId === shopSite().id && d.engine === "mariadb")!;
const base = () => `/websites/${shopSite().id}/databases/${shop().id}`;
const sample = () => fixture<{ data: DatabaseDump[] }>("owner", `GET ${base()}/dumps`).body.data;
const open = () => {
  render(<MemoryRouter><DatabasesPanel websiteId={shopSite().id} /></MemoryRouter>);
  const row = within(screen.getAllByRole("table")[0]).getAllByRole("row").find((r) => r.textContent?.startsWith(shop().name))!;
  fireEvent.click(within(row).getByRole("button", { name: "Export or import" }));
  return screen.getByRole("dialog");
};
// The requests of the test: the sign-in is not one of them.
const sent = () => api.changes.filter((c) => c.path.startsWith(base()));
const dumpRows = (dialog: HTMLElement) => within(within(dialog).getByRole("table")).getAllByRole("row").slice(1);

describe("the dumps of a database", () => {
  it("shows the recent dumps, and only a database with a dump has the button", async () => {
    const dialog = open();
    expect(within(dialog).getByRole("heading", { name: `Export or import ${shop().name}` })).toBeTruthy();
    await waitFor(() => expect(dumpRows(dialog)[0].textContent).toContain(sample()[0].fileName));
    expect(dumpRows(dialog)[0].textContent).toContain("Ready");
    expect(within(dumpRows(dialog)[0]).getByRole("button", { name: "Download" })).toBeTruthy();
    // A Valkey database has no dump.
    const cache = within(screen.getAllByRole("table")[0]).getAllByRole("row").find((r) => r.textContent?.includes("_cache"))!;
    expect(within(cache).queryByRole("button", { name: "Export or import" })).toBeNull();
  });

  it("downloads an export with a link from the API", async () => {
    const ready = sample()[0];
    api.on(`GET ${base()}/dumps/${ready.id}/download-link`, () => ({ url: `/api/v1/database-dump-downloads/${ready.id}?expires=1&signature=abc`, fileName: ready.fileName, sizeBytes: ready.sizeBytes, sha256: "x", expiresAt: "2026-11-14T10:10:00Z" }));
    const clicked: { href: string; download: string }[] = [];
    vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (this: HTMLAnchorElement) {
      clicked.push({ href: this.getAttribute("href") ?? "", download: this.download });
    });
    const dialog = open();
    await waitFor(() => expect(dumpRows(dialog)[0].textContent).toContain(ready.fileName));
    fireEvent.click(within(dumpRows(dialog)[0]).getByRole("button", { name: "Download" }));
    await waitFor(() => expect(clicked).toEqual([{ href: `/api/v1/database-dump-downloads/${ready.id}?expires=1&signature=abc`, download: ready.fileName }]));
  });

  it("starts an export, shows its state, and then the download", async () => {
    const running: DatabaseDump = { ...sample()[0], id: "dump-new", status: "running", sizeBytes: null, expiresAt: null, jobId: "job-1" };
    let list = sample();
    api.on(`GET ${base()}/dumps`, () => ({ data: list }));
    api.on(`POST ${base()}/dumps`, () => {
      list = [running, ...list];
      return [202, { dump: running, job: apiJob({ action: "ExportDatabase", title: `Export database ${shop().name}`, state: "running", steps: ["Send the dump"], step: 0, finishedAt: null }) }];
    });
    api.on("GET /jobs/job-1", () => {
      list = [{ ...running, status: "ready", sizeBytes: 2048, expiresAt: "2026-11-21T10:00:00+00:00" }, ...list.slice(1)];
      return { data: apiJob({ action: "ExportDatabase", steps: ["Send the dump"], step: 1 }) };
    });
    const dialog = open();
    await waitFor(() => expect(dumpRows(dialog)).toHaveLength(1));
    fireEvent.click(within(dialog).getByRole("button", { name: "Export now" }));
    await waitFor(() => expect(within(dialog).getByRole("button", { name: "Exporting…" })).toBeTruthy());
    await waitFor(() => expect(dumpRows(dialog)[0].textContent).toContain("In progress"));
    await waitFor(() => expect(within(dialog).getByRole("status").textContent).toContain("The export is ready."), { timeout: 4000 });
    await waitFor(() => expect(within(dumpRows(dialog)[0]).getByRole("button", { name: "Download" })).toBeTruthy());
    expect(sent().map((c) => `${c.method} ${c.path}`)).toEqual([`POST ${base()}/dumps`]);
  });

  it("shows the error of an export that the panel failed after its job", async () => {
    const running: DatabaseDump = { ...sample()[0], id: "dump-new", status: "running", sizeBytes: null, expiresAt: null, jobId: "job-1" };
    let list = sample();
    api.on(`GET ${base()}/dumps`, () => ({ data: list }));
    api.on(`POST ${base()}/dumps`, () => {
      list = [running, ...list];
      return [202, { dump: running, job: apiJob({ action: "ExportDatabase", state: "running", steps: ["Send the dump"], step: 0, finishedAt: null }) }];
    });
    api.on("GET /jobs/job-1", () => {
      list = [{ ...running, status: "failed", error: "The panel did not get all of the dump from the server." }, ...list.slice(1)];
      return { data: apiJob({ action: "ExportDatabase", steps: ["Send the dump"], step: 1 }) };
    });
    const dialog = open();
    await waitFor(() => expect(dumpRows(dialog)).toHaveLength(1));
    fireEvent.click(within(dialog).getByRole("button", { name: "Export now" }));
    await waitFor(() => expect(within(dialog).getAllByRole("alert")[0].textContent).toContain("The panel did not get all of the dump from the server."), { timeout: 4000 });
    expect(dialog.textContent).not.toContain("The export is ready.");
    await waitFor(() => expect(dumpRows(dialog)[0].textContent).toContain("Failed"));
  });

  it("imports a file in parts after the user selects Replace or Add", async () => {
    const file = new File(["CREATE TABLE t (id int);\n"], "shop.sql");
    const made: DatabaseDump = { ...sample()[0], id: "imp-1", direction: "import", status: "uploading", fileName: "shop.sql", sizeBytes: file.size, receivedBytes: 0, expiresAt: null };
    api.on(`POST ${base()}/imports`, () => [201, { dump: made }]);
    api.on(`PUT ${base()}/imports/imp-1/parts?offset=0`, () => ({ receivedBytes: file.size, status: "uploaded" }));
    api.on(`POST ${base()}/imports/imp-1/start`, () => [202, { dump: { ...made, status: "running", replace: true }, job: apiJob({ action: "ImportDatabase" }) }]);
    const dialog = open();
    fireEvent.change(within(dialog).getByLabelText("Dump file"), { target: { files: [file] } });

    // The import needs a choice.
    fireEvent.click(within(dialog).getByRole("button", { name: "Upload and import" }));
    await waitFor(() => expect(within(dialog).getByRole("alert").textContent).toBe('Select "Replace" or "Add".'));
    expect(sent()).toEqual([]);

    // "Replace" shows a warning.
    fireEvent.click(within(dialog).getByRole("radio", { name: /Replace/ }));
    expect(dialog.textContent).toContain(`All the data of ${shop().name} goes before the import.`);
    expect(dialog.textContent).toContain("If the import fails, the data does not come back.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Replace the data" }));
    await waitFor(() => expect(within(dialog).getAllByRole("status")[0].textContent).toBe(`The dump replaced the data of ${shop().name}.`));
    expect(sent().map((c) => `${c.method} ${c.path}`)).toEqual([`POST ${base()}/imports`, `PUT ${base()}/imports/imp-1/parts?offset=0`, `POST ${base()}/imports/imp-1/start`]);
    expect(sent()[0].body).toEqual({ fileName: "shop.sql", sizeBytes: file.size, replace: true });
    expect(sent()[2].body).toEqual({ replace: true });
  });

  it("does not offer to remove the import that it sends, and empties the file chooser after it", async () => {
    const file = new File(["INSERT INTO t VALUES (1);\n"], "rows.sql");
    const made: DatabaseDump = { ...sample()[0], id: "imp-1", direction: "import", status: "uploading", fileName: "rows.sql", sizeBytes: file.size, receivedBytes: 0, expiresAt: null };
    // An import that a different upload left. The user can remove it.
    const left: DatabaseDump = { ...made, id: "imp-0", fileName: "old.sql" };
    let list = [left, ...sample()];
    api.on(`GET ${base()}/dumps`, () => ({ data: list }));
    api.on(`POST ${base()}/imports`, () => {
      list = [made, ...sample()];
      return [201, { dump: made }];
    });
    api.on(`PUT ${base()}/imports/imp-1/parts?offset=0`, () => ({ receivedBytes: file.size, status: "uploaded" }));
    api.on(`POST ${base()}/imports/imp-1/start`, () => {
      list = [{ ...made, status: "imported", replace: false }, ...sample()];
      return [202, { dump: { ...made, status: "running", replace: false }, job: apiJob({ action: "ImportDatabase" }) }];
    });
    // The part waits until the test lets it go.
    let release = () => {};
    const gate = new Promise<void>((resolve) => { release = resolve; });
    const fake = globalThis.fetch;
    vi.stubGlobal("fetch", async (url: string, init: RequestInit = {}) => {
      if (init.method === "PUT") await gate;
      return fake(url, init);
    });
    const dialog = open();
    await waitFor(() => expect(dumpRows(dialog)[0].textContent).toContain("old.sql"));
    expect(within(dumpRows(dialog)[0]).getByRole("button", { name: "Remove old.sql" })).toBeTruthy();

    fireEvent.change(within(dialog).getByLabelText("Dump file"), { target: { files: [file] } });
    fireEvent.click(within(dialog).getByRole("radio", { name: /Add/ }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Upload and import" }));
    await waitFor(() => expect(dumpRows(dialog)[0].textContent).toContain("rows.sql"));
    expect(dumpRows(dialog)[0].textContent).toContain("Uploading");
    expect(within(dumpRows(dialog)[0]).queryByRole("button", { name: "Remove rows.sql" })).toBeNull();

    release();
    await waitFor(() => expect(within(dialog).getAllByRole("status")[0].textContent).toBe(`The panel added the dump to ${shop().name}.`));
    await waitFor(() => expect(within(dumpRows(dialog)[0]).getByRole("button", { name: "Remove rows.sql" })).toBeTruthy());
    expect(dumpRows(dialog)[0].textContent).toContain("Import (add)");
    // The chooser shows no file, as the dialog has none: a second import needs a new file.
    expect((within(dialog).getByLabelText("Dump file") as HTMLInputElement).files).toHaveLength(0);
    fireEvent.click(within(dialog).getByRole("radio", { name: /Add/ }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Upload and import" }));
    await waitFor(() => expect(within(dialog).getByText("Select the dump file.")).toBeTruthy());
    expect(sent().filter((c) => c.method === "POST" && c.path === `${base()}/imports`)).toHaveLength(1);
  });

  it("tells the user to turn on the extensions of a PostgreSQL dump before Replace", () => {
    const site = website("api.acme.example.com");
    const pg = getState().databases.find((d) => d.websiteId === site.id && d.engine === "postgresql")!;
    api.on(`GET /websites/${site.id}/databases/${pg.id}/dumps`, () => ({ data: [] }));
    render(<MemoryRouter><DatabasesPanel websiteId={site.id} /></MemoryRouter>);
    const row = within(screen.getAllByRole("table")[0]).getAllByRole("row").find((r) => r.textContent?.startsWith(pg.name))!;
    fireEvent.click(within(row).getByRole("button", { name: "Export or import" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("radio", { name: /Replace/ }));
    expect(dialog.textContent).toContain("Before the import, turn on the extensions that the dump uses, for example postgis or vector.");
    // A MariaDB database has no extensions.
    cleanup();
    fireEvent.click(within(open()).getByRole("radio", { name: /Replace/ }));
    expect(screen.getByRole("dialog").textContent).not.toContain("turn on the extensions");
  });

  it("shows the reason when the panel refuses an import", async () => {
    api.on(`POST ${base()}/imports`, () => [422, { message: "The dump is larger than the free disk space.", errors: { sizeBytes: ["The dump has 2 GB. The database server mariadb-1 has 1 GB of free disk space."] } }]);
    const dialog = open();
    fireEvent.change(within(dialog).getByLabelText("Dump file"), { target: { files: [new File(["x"], "big.sql")] } });
    fireEvent.click(within(dialog).getByRole("radio", { name: /Add/ }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Upload and import" }));
    await waitFor(() => expect(dialog.textContent).toContain("The database server mariadb-1 has 1 GB of free disk space."));
    // The panel checks the choice "Add" before the upload.
    expect(sent().map((c) => `${c.method} ${c.path}`)).toEqual([`POST ${base()}/imports`]);
    expect(sent()[0].body).toEqual({ fileName: "big.sql", sizeBytes: 1, replace: false });
  });
});
