// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import type { DeletedMailbox, DeletedWebsite } from "../api/deletedItems";
import { apiJob, fixture, reset, signedIn } from "../test/panelApi";
import { EmailPage } from "./EmailPage";
import { WebsitesPage } from "./WebsitesPage";

afterEach(() => {
  cleanup();
  reset();
});

const card = (name: string) => screen.getByRole("heading", { name }).closest("section")!;
const deletedWebsites = () => fixture<{ data: DeletedWebsite[] }>("owner", "GET /deleted-websites").body.data;
const deletedMailboxes = () => fixture<{ data: DeletedMailbox[] }>("owner", "GET /deleted-mailboxes").body.data;

/** G15: the websites and the mailboxes that the panel removed while their backups stay. */
describe("recently deleted websites", () => {
  it("restores a deleted website and shows the notes of the restore", async () => {
    const api = await signedIn("owner");
    const blog = deletedWebsites()[0];
    render(<MemoryRouter><WebsitesPage /></MemoryRouter>);
    const section = await waitFor(() => card("Recently deleted websites"));
    const row = within(section).getAllByRole("row")[1];
    expect(row.textContent).toContain("blog.acme.example.com");
    expect(row.textContent).toContain("1 database");

    const notes = ["The backup has no password hash of the database user blogacme_wp. The user gets a new password: set its password again in Databases."];
    api.on(`POST /deleted-websites/${blog.id}/restore`, () => [202, { website: { id: blog.id }, job: apiJob({ state: "queued" }), notes }]);
    api.on("GET /deleted-websites", () => ({ data: [{ ...blog, restore: { step: "databases", error: null } }] }));
    fireEvent.click(within(row).getByRole("button", { name: "Restore blog.acme.example.com" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("Databases: blogacme_6bd9_wp.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Restore website" }));
    await waitFor(() => expect(within(dialog).getByRole("status").textContent).toContain("The restore started"));
    expect(dialog.textContent).toContain(notes[0]);
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/deleted-websites/${blog.id}/restore` });
    expect(within(dialog).getByRole("link", { name: "Open the website" }).getAttribute("href")).toBe(`/websites/${blog.id}`);
    // The list shows the step of the restore.
    await waitFor(() => expect(within(card("Recently deleted websites")).getAllByRole("row")[1].textContent).toContain("Step 2 of 5: Making the databases"));
  });

  it("shows a restore that failed, and tries again", async () => {
    const api = await signedIn("owner");
    const blog = deletedWebsites()[0];
    api.on("GET /deleted-websites", () => ({ data: [{ ...blog, restore: { step: "data", error: "Restore the files of blog.acme.example.com: the snapshot is not in the repository." } }] }));
    render(<MemoryRouter><WebsitesPage /></MemoryRouter>);
    const row = await waitFor(() => within(card("Recently deleted websites")).getAllByRole("row")[1]);
    expect(row.textContent).toContain("Restore failed");
    expect(row.textContent).toContain("the snapshot is not in the repository");
    api.on(`POST /deleted-websites/${blog.id}/restore`, () => [202, { website: { id: blog.id }, job: apiJob({ state: "queued" }), notes: [] }]);
    fireEvent.click(within(row).getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/deleted-websites/${blog.id}/restore` }));
  });

  it("tells an owner when the plan does not include restores", async () => {
    const api = await signedIn("owner");
    api.change<{ data: DeletedWebsite[] }>("/deleted-websites", (b) => { b.data[0].canRestore = false; });
    render(<MemoryRouter><WebsitesPage /></MemoryRouter>);
    const row = await waitFor(() => within(card("Recently deleted websites")).getAllByRole("row")[1]);
    expect(row.textContent).toContain("Your plan does not include restores.");
    expect(within(row).queryByRole("button")).toBeNull();
  });

  it("has no card when nothing was deleted", async () => {
    const api = await signedIn("owner");
    api.change<{ data: DeletedWebsite[] }>("/deleted-websites", (b) => { b.data = []; });
    render(<MemoryRouter><WebsitesPage /></MemoryRouter>);
    await waitFor(() => expect(screen.getByRole("heading", { name: "My websites" })).toBeTruthy());
    await new Promise((r) => setTimeout(r, 20));
    expect(screen.queryByRole("heading", { name: "Recently deleted websites" })).toBeNull();
  });
});

describe("recently deleted mailboxes", () => {
  it("restores a deleted mailbox and shows its new password one time", async () => {
    const api = await signedIn("owner");
    const press = deletedMailboxes()[0];
    render(<MemoryRouter><EmailPage /></MemoryRouter>);
    const section = await waitFor(() => card("Recently deleted mailboxes"));
    const row = within(section).getAllByRole("row")[1];
    expect(row.textContent).toContain("press@acme.example.com");
    expect(row.textContent).toContain(`${press.messages} messages`);

    api.on(`POST /deleted-mailboxes/${press.id}/restore`, () => [202, { mailbox: { id: press.id }, password: "Kp7-vX2q-Lm9w-Rt4z", job: apiJob({ state: "queued" }) }]);
    api.on("GET /deleted-mailboxes", () => ({ data: [] }));
    fireEvent.click(within(row).getByRole("button", { name: "Restore press@acme.example.com" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("The aliases and the forwarders of the mailbox do not come back.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Restore mailbox" }));
    await waitFor(() => expect(within(dialog).getByLabelText("Password").textContent).toBe("Kp7-vX2q-Lm9w-Rt4z"));
    expect(api.changes.at(-1)).toMatchObject({ method: "POST", path: `/deleted-mailboxes/${press.id}/restore` });
    fireEvent.click(within(dialog).getByRole("button", { name: "I copied the password" }));
    await waitFor(() => expect(screen.queryByRole("heading", { name: "Recently deleted mailboxes" })).toBeNull());
  });

  it("tells the user that an encrypted mailbox keeps the password of its private key", async () => {
    const api = await signedIn("owner");
    const press = { ...deletedMailboxes()[0], encrypted: true };
    api.on("GET /deleted-mailboxes", () => ({ data: [press] }));
    api.on(`POST /deleted-mailboxes/${press.id}/restore`, () => [202, { mailbox: { id: press.id }, password: "Kp7-vX2q-Lm9w-Rt4z", job: apiJob({ state: "queued" }) }]);
    render(<MemoryRouter><EmailPage /></MemoryRouter>);
    const row = await waitFor(() => within(card("Recently deleted mailboxes")).getAllByRole("row")[1]);
    fireEvent.click(within(row).getByRole("button", { name: "Restore press@acme.example.com" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Restore mailbox" }));
    await waitFor(() => expect(screen.getByRole("dialog").textContent).toContain("The private key of the mailbox keeps the password from before the removal."));
  });
});
