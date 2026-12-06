// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, beforeEach, describe, expect, it } from "vitest";
import rules from "../../../schema/input-rules.json";
import { POSTGRES_EXTENSIONS } from "../api/database-extensions";
import { getState } from "../api/store";
import { apiJob, reset, signedIn, website, type PanelApi } from "../test/panelApi";
import { DatabasesPanel } from "./DatabasesPanel";

let api: PanelApi;
beforeEach(async () => {
  api = await signedIn("owner");
});
afterEach(() => {
  cleanup();
  reset();
});

// The sample data has a PostgreSQL database of the API of Acme with pgvector and pg_trgm.
const apiSite = () => website("api.acme.example.com");
const app = () => `${apiSite().unixUser}_app`;
const path = () => `/websites/${apiSite().id}/databases`;
const open = () => render(<MemoryRouter><DatabasesPanel websiteId={apiSite().id} /></MemoryRouter>);
const row = (name: string) => within(screen.getAllByRole("table")[0]).getAllByRole("row").find((r) => r.textContent?.startsWith(name))!;
const checked = (dialog: HTMLElement) => within(dialog).getAllByRole("checkbox").filter((c) => (c as HTMLInputElement).checked).map((c) => c.closest("label")!.querySelector("code")!.textContent);

describe("the extensions of a PostgreSQL database", () => {
  it("has a text for each extension of the input rules", () => {
    expect(POSTGRES_EXTENSIONS.map((x) => x.name)).toEqual(rules.sets.postgresExtensions.values);
  });

  it("shows the extensions on the row, and only a PostgreSQL database has them", () => {
    open();
    expect(row(app()).textContent).toContain("Extensions: pg_trgm, vector");
    expect(within(row(app())).getByRole("button", { name: "Extensions" })).toBeTruthy();
    for (const other of ["events", "queue"]) {
      const r = row(`${apiSite().unixUser}_${other}`);
      expect(r.textContent).not.toContain("xtensions");
      expect(within(r).queryByRole("button", { name: "Extensions" })).toBeNull();
    }
  });

  it("makes a new PostgreSQL database with the extensions that the user selects", async () => {
    open();
    fireEvent.click(screen.getByRole("button", { name: "New database" }));
    const dialog = screen.getByRole("dialog");
    // MariaDB has no extensions.
    expect(within(dialog).queryByRole("group", { name: "Extensions" })).toBeNull();
    fireEvent.click(within(dialog).getByRole("radio", { name: /PostgreSQL/ }));
    expect(within(within(dialog).getByRole("group", { name: "Extensions" })).getAllByRole("checkbox")).toHaveLength(POSTGRES_EXTENSIONS.length);
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /^vector/ }));
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /^postgis/ }));
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "maps" } });
    api.on(`POST ${path()}`, (body) => {
      expect(body).toEqual({ engine: "postgresql", name: "maps", createUser: true, extensions: ["postgis", "vector"] });
      return [202, { password: "a-new-password", job: apiJob({ action: "CreateDatabase", websiteId: apiSite().id }) }];
    });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create database" }));
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain(`The password of ${apiSite().unixUser}_maps`));
  });

  it("does not send extensions for a different engine", async () => {
    open();
    fireEvent.click(screen.getByRole("button", { name: "New database" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("radio", { name: /PostgreSQL/ }));
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /^vector/ }));
    fireEvent.click(within(dialog).getByRole("radio", { name: /MariaDB/ }));
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "shop" } });
    api.on(`POST ${path()}`, (body) => {
      expect(body).toEqual({ engine: "mariadb", name: "shop", createUser: true });
      return [202, { password: "a-new-password", job: apiJob({ action: "CreateDatabase", websiteId: apiSite().id }) }];
    });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create database" }));
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("The password of"));
  });

  it("changes the extensions, and shows the new list when the job is complete", async () => {
    open();
    fireEvent.click(within(row(app())).getByRole("button", { name: "Extensions" }));
    const dialog = screen.getByRole("dialog");
    expect(checked(dialog)).toEqual(["pg_trgm", "vector"]);
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /^vector/ }));
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /^postgis/ }));
    const id = getState().databases.find((d) => d.name === app())!.id;
    api.on(`PATCH ${path()}/${id}`, (body) => {
      expect(body).toEqual({ extensions: ["pg_trgm", "postgis"] });
      api.change<{ databases: { name: string; extensions: string[] }[] }>(path(), (answer) => {
        answer.databases.find((d) => d.name === app())!.extensions = ["pg_trgm", "postgis"];
      });
      return [202, { database: {}, job: apiJob({ action: "SetDatabaseExtensions", title: `Set the extensions of database ${app()}`, websiteId: apiSite().id }) }];
    });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save extensions" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    await waitFor(() => expect(row(app()).textContent).toContain("Extensions: pg_trgm, postgis"));
  });

  it("keeps the dialog open with the reason when the job fails, and the database keeps its extensions", async () => {
    open();
    fireEvent.click(within(row(app())).getByRole("button", { name: "Extensions" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /^vector/ }));
    const error = "Objects of the database use the extension vector, so the database keeps its extensions: column embedding of table documents depends on type vector. Remove these objects first, then turn off the extension.";
    api.on(`PATCH ${path()}/*`, () => [202, { database: {}, job: apiJob({ action: "SetDatabaseExtensions", state: "failed", step: 0, steps: ["Set extensions"], error, websiteId: apiSite().id }) }]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Save extensions" }));
    await waitFor(() => expect(within(screen.getByRole("dialog")).getByRole("alert").textContent).toBe(error));
    expect(row(app()).textContent).toContain("Extensions: pg_trgm, vector");
  });

  it("does not close the next dialog when a save ends after the user closed its dialog", async () => {
    open();
    fireEvent.click(within(row(app())).getByRole("button", { name: "Extensions" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("checkbox", { name: /^vector/ }));
    let done = false;
    let polled = false;
    const job = apiJob({ action: "SetDatabaseExtensions", state: "running", step: 0, steps: ["Set extensions"], finishedAt: null, websiteId: apiSite().id });
    api.on(`PATCH ${path()}/*`, () => [202, { database: {}, job }]);
    api.on("GET /jobs/job-1", () => {
      polled = done;
      return { data: done ? { ...job, state: "succeeded", step: 1, finishedAt: "2026-11-14T10:00:05+00:00" } : job };
    });
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Save extensions" }));
    await waitFor(() => expect(within(screen.getByRole("dialog")).getByRole("status").textContent).toContain("You can close this window"));
    fireEvent.click(within(screen.getByRole("dialog")).getAllByRole("button", { name: "Close" }).at(-1)!);
    expect(screen.queryByRole("dialog")).toBeNull();

    // The user opens the dialog again and selects an extension. Then the first save ends.
    fireEvent.click(within(row(app())).getByRole("button", { name: "Extensions" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("checkbox", { name: /^postgis/ }));
    api.change<{ databases: { name: string; extensions: string[] }[] }>(path(), (answer) => {
      answer.databases.find((d) => d.name === app())!.extensions = ["pg_trgm"];
    });
    done = true;
    await waitFor(() => expect(polled).toBe(true), { timeout: 5000 });
    await waitFor(() => expect(row(app()).textContent).not.toContain("vector"));
    await new Promise((r) => setTimeout(r, 50));
    expect(checked(screen.getByRole("dialog"))).toEqual(["pg_trgm", "postgis", "vector"]);
  }, 10000);

  it("shows the error of the API, for example while a different change runs", async () => {
    open();
    fireEvent.click(within(row(app())).getByRole("button", { name: "Extensions" }));
    const dialog = screen.getByRole("dialog");
    api.on(`PATCH ${path()}/*`, () => [409, { message: "A change of the extensions of this database is in progress. Wait until it is complete." }]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Save extensions" }));
    await waitFor(() => expect(within(dialog).getByRole("alert").textContent).toContain("is in progress"));
  });
});
