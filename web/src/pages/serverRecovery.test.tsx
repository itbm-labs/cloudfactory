// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter, Route, Routes } from "react-router-dom";
import { afterEach, beforeEach, describe, expect, it } from "vitest";
import type { RecoveryPlan, ServerRecovery } from "../api/serverRecovery";
import { getState } from "../api/store";
import { reset, signedIn, type PanelApi } from "../test/panelApi";
import { ServersPage } from "./ServersPage";

let api: PanelApi;
beforeEach(async () => { api = await signedIn("administrator"); });
afterEach(() => {
  cleanup();
  reset();
});

const server = (name: string) => getState().servers.find((s) => s.name === name)!;
/** web-3 of the sample data does not report: it is offline. */
const offline = () => {
  server("web-3").state = "offline";
  api.change<{ data: Record<string, unknown>[] }>("/servers", (b) => { b.data.find((s) => s.name === "web-3")!.state = "offline"; });
  return server("web-3");
};
const page = (id: string) => render(
  <MemoryRouter initialEntries={[`/servers/${id}`]}>
    <Routes><Route path="/servers/:id" element={<ServersPage />} /></Routes>
  </MemoryRouter>,
);
const card = () => screen.getByRole("heading", { name: "Recover this server" }).closest("section")!;

const plan = (serverId: string): RecoveryPlan => ({
  serverId,
  websites: [{ id: "W1", name: "shop.acme.example.com", customerId: "C1", backupAt: "2026-11-29T03:00:00+00:00" }, { id: "W2", name: "new.acme.example.com", customerId: "C1", backupAt: null }],
  databaseServers: [{ id: "D1", name: "mariadb-1", engine: "mariadb", customerId: "C1", databases: 2 }],
  mailDomains: [{ id: "M1", name: "acme.example.com", customerId: "C1", mailboxes: 2 }],
  mailCluster: false,
  storageInstances: [],
  storageServers: [],
});
const recovery = (serverId: string, change: Partial<ServerRecovery> = {}): ServerRecovery => ({
  id: "R1", serverId, serverName: "web-3", targetServerId: server("web-2").id, targetServerName: "web-2", mailServerId: server("mail-1").id, mailServerName: "mail-1",
  storageServerId: null, storageServerName: null,
  state: "running", step: "websites", steps: ["databaseServers", "websites", "storage", "databases", "users", "data", "settings", "mailDomains", "mailboxes", "messages"],
  error: null, notes: [], websites: 2, databaseServers: 1, mailDomains: 1, mailboxes: 2, storageInstances: 0, createdAt: "2026-11-29T10:00:00+00:00", finishedAt: null, ...change,
});

/** G04: an administrator recovers a lost server onto different servers. */
describe("the recovery of a lost server", () => {
  it("recovers an offline server onto the selected servers and shows the mailbox passwords one time", async () => {
    const lost = offline();
    api.on(`GET /servers/${lost.id}/recovery`, () => ({ plan: plan(lost.id), recovery: null }));
    page(lost.id);
    await waitFor(() => expect(card().textContent).toContain("2 websites, 1 database server, 1 mail domain. The parts come from their newest backups."));

    fireEvent.click(within(card()).getByRole("button", { name: "Recover the server…" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("No backup");
    expect(within(dialog).getByLabelText("Server for the websites and the database servers")).toHaveProperty("value", server("web-1").id);
    fireEvent.change(within(dialog).getByLabelText("Server for the websites and the database servers"), { target: { value: server("web-2").id } });
    expect(within(dialog).getByLabelText("Server for the mail domains")).toHaveProperty("value", server("mail-1").id);
    // The degraded server and the server itself are not in the list.
    expect(within(dialog).queryByRole("option", { name: "web-3" })).toBeNull();
    const go = within(dialog).getByRole("button", { name: "Recover server" });
    expect(go).toHaveProperty("disabled", true);
    fireEvent.click(within(dialog).getByRole("checkbox"));

    api.on(`POST /servers/${lost.id}/recovery`, () => [202, { recovery: recovery(lost.id, { step: "databaseServers" }), mailboxPasswords: [{ address: "info@acme.example.com", password: "Kp7vX2qLm9wRt4zA8bCd" }] }]);
    api.on(`GET /servers/${lost.id}/recovery`, () => ({ plan: null, recovery: recovery(lost.id, { step: "databaseServers" }) }));
    fireEvent.click(go);
    await waitFor(() => expect(within(dialog).getByLabelText("Password of info@acme.example.com").textContent).toBe("Kp7vX2qLm9wRt4zA8bCd"));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/servers/${lost.id}/recovery`, body: { serverId: server("web-2").id, mailServerId: server("mail-1").id } });
    fireEvent.click(within(dialog).getByRole("button", { name: "I copied the passwords" }));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(card().textContent).toContain("Step 1 of 10: Making the database servers");
  });

  it("recovers a storage server onto a different storage server", async () => {
    const lost = offline();
    const storage = {
      ...plan(lost.id), websites: [], databaseServers: [], mailDomains: [],
      storageInstances: [{ id: "S1", customerId: "C1", customerName: "Acme", buckets: 3 }],
      // The panel gives the storage servers that it accepts.
      storageServers: [{ id: server("web-2").id, name: "web-2", hostname: "s3.panel.example" }],
    };
    api.on(`GET /servers/${lost.id}/recovery`, () => ({ plan: storage, recovery: null }));
    page(lost.id);
    await waitFor(() => expect(card().textContent).toContain("The panel makes its parts again: 1 storage instance. The buckets have no backups: they come back with no objects."));
    expect(card().textContent).not.toContain("newest backups");

    fireEvent.click(within(card()).getByRole("button", { name: "Recover the server…" }));
    const dialog = screen.getByRole("dialog");
    // A server with no websites and no mail needs only a storage server.
    expect(within(dialog).queryByLabelText("Server for the websites and the database servers")).toBeNull();
    expect(within(dialog).queryByLabelText("Server for the mail domains")).toBeNull();
    const select = within(dialog).getByLabelText("Server for the storage instances");
    expect(select).toHaveProperty("value", server("web-2").id);
    expect(within(select).getAllByRole("option").map((o) => o.textContent)).toEqual(["web-2 (s3.panel.example)"]);
    fireEvent.click(within(dialog).getByRole("checkbox"));

    const started = recovery(lost.id, { step: "storage", targetServerId: null, targetServerName: null, mailServerId: null, mailServerName: null, storageServerId: server("web-2").id, storageServerName: "web-2", storageInstances: 1 });
    api.on(`POST /servers/${lost.id}/recovery`, () => [202, { recovery: started, mailboxPasswords: [] }]);
    api.on(`GET /servers/${lost.id}/recovery`, () => ({ plan: null, recovery: started }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Recover server" }));
    await waitFor(() => expect(within(dialog).getByRole("status").textContent).toContain("The recovery started"));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/servers/${lost.id}/recovery`, body: { storageServerId: server("web-2").id } });
    expect(Object.keys(api.changes.at(-1)!.body as object)).toEqual(["storageServerId"]);
    fireEvent.click(within(dialog).getAllByRole("button", { name: "Close" }).at(-1)!);
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(card().textContent).toContain("Step 3 of 10: Making the storage instances, with empty buckets. Now the storage instances are on web-2.");
  });

  it("shows the reason when the panel refuses the recovery", async () => {
    const lost = offline();
    api.on(`GET /servers/${lost.id}/recovery`, () => ({ plan: plan(lost.id), recovery: null }));
    api.on(`POST /servers/${lost.id}/recovery`, () => [422, { message: "No backup target is set.", errors: { target: ["No backup target is set. An administrator sets it in Backups."] } }]);
    page(lost.id);
    fireEvent.click(await waitFor(() => within(card()).getByRole("button", { name: "Recover the server…" })));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("checkbox"));
    fireEvent.click(within(dialog).getByRole("button", { name: "Recover server" }));
    await waitFor(() => expect(within(dialog).getByRole("alert").textContent).toContain("No backup target is set"));
  });

  it("shows a recovery that failed, and tries again", async () => {
    const lost = offline();
    api.on(`GET /servers/${lost.id}/recovery`, () => ({ plan: null, recovery: recovery(lost.id, { state: "failed", step: "data", error: "Recover the files of shop.acme.example.com: the snapshot is not in the repository." }) }));
    api.on(`POST /servers/${lost.id}/recovery/retry`, () => [202, { recovery: recovery(lost.id, { step: "data" }) }]);
    page(lost.id);
    await waitFor(() => expect(within(card()).getByRole("alert").textContent).toContain("the snapshot is not in the repository"));
    fireEvent.click(within(card()).getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(card().textContent).toContain("Step 6 of 10: Restoring the files and the databases"));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/servers/${lost.id}/recovery/retry` });
  });

  it("shows a lost server with a complete recovery and its notes", async () => {
    const lost = offline();
    lost.state = "lost";
    const notes = ["The lost server has no backup of the mailbox press@acme.example.com. The mailbox is empty."];
    api.on(`GET /servers/${lost.id}/recovery`, () => ({ plan: null, recovery: recovery(lost.id, { state: "complete", step: "messages", notes, finishedAt: "2026-11-29T10:20:00+00:00" }) }));
    page(lost.id);
    expect(screen.getByText(/This server is lost\./)).toBeTruthy();
    // A lost server gets no jobs.
    expect(screen.queryByRole("button", { name: "Reboot now" })).toBeNull();
    await waitFor(() => expect(card().textContent).toContain("Recovered"));
    expect(card().textContent).toContain("the websites and the database servers are on web-2, and the mail domains are on mail-1");
    expect(card().textContent).toContain("When the new servers have backups of the websites, the databases and the mailboxes, you can remove this server.");
    expect(card().textContent).toContain(notes[0]);
    expect(within(card()).queryByRole("button")).toBeNull();
  });

  it("shows a complete recovery of a storage server", async () => {
    const lost = offline();
    lost.state = "lost";
    const done = recovery(lost.id, {
      state: "complete", step: "messages", targetServerId: null, targetServerName: null, mailServerId: null, mailServerName: null,
      storageServerId: server("web-2").id, storageServerName: "web-2", websites: 0, databaseServers: 0, mailDomains: 0, mailboxes: 0, storageInstances: 1, finishedAt: "2026-11-29T10:20:00+00:00",
    });
    api.on(`GET /servers/${lost.id}/recovery`, () => ({ plan: null, recovery: done }));
    page(lost.id);
    await waitFor(() => expect(card().textContent).toContain("Recovered"));
    expect(card().textContent).toContain(": the storage instances are on web-2. You can remove this server now.");
    expect(card().textContent).not.toContain("DNS records");
  });

  it("has no card for a server that reports", async () => {
    page(server("web-2").id);
    await new Promise((r) => setTimeout(r, 20));
    expect(screen.queryByRole("heading", { name: "Recover this server" })).toBeNull();
  });
});
