// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { refresh } from "../api/store";
import type { SftpAccess } from "../api/types";
import { apiJob, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

const LIST = "/websites?perPage=100&page=1";
const KEY = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGh0dHBzOi8vY2xvdWRmYWN0b3J5LmV4YW1wbGUvZGVtbw olu@laptop";

type List = { data: { id: string; name: string; sftp: SftpAccess }[] };

/** Changes the SFTP access of a website of the sample data, before the panel loads it again. */
function setAccess(api: PanelApi, name: string, change: Partial<SftpAccess>) {
  api.change<List>(LIST, (body) => {
    const w = body.data.find((x) => x.name === name)!;
    w.sftp = { ...w.sftp, ...change };
  });
}

/** Signs in as an owner and opens a page of a website of the sample data. */
async function open(name: string, tab = "/access", change?: Partial<SftpAccess>): Promise<{ api: PanelApi; id: string }> {
  const api = await signedIn("owner");
  if (change) {
    setAccess(api, name, change);
    await refresh();
  }
  const id = website(name).id;
  render(<MemoryRouter initialEntries={[`/websites/${id}${tab}`]}><App /></MemoryRouter>);
  return { api, id };
}

/** The answer of the API to a change: the agent applies it, and the website has the new SFTP access. */
function answer(api: PanelApi, id: string, name: string) {
  api.on(`PUT /websites/${id}/sftp`, (body) => {
    setAccess(api, name, body as Partial<SftpAccess>);
    const sftp = website(name).sftp;
    return [202, { sftp: { ...sftp, ...(body as object) }, job: apiJob({ title: "Set SFTP access", action: "SetSftp", websiteId: id }) }];
  });
}

const shellSwitch = () => screen.getByRole("switch", { name: "SSH shell" }) as HTMLButtonElement;

describe("the SSH shell of a website", () => {
  it("names the tab SFTP and SSH", async () => {
    await open("acme.example.com");
    await screen.findByRole("heading", { name: "Connection" });
    expect(screen.getByRole("link", { name: "SFTP and SSH" })).toBeTruthy();
  });

  it("turns on the shell with the SFTP state and the keys", async () => {
    const { api, id } = await open("acme.example.com");
    await screen.findByRole("heading", { name: "Connection" });
    answer(api, id, "acme.example.com");
    expect(shellSwitch().getAttribute("aria-checked")).toBe("false");
    expect(screen.getByText(/Only SFTP is allowed\. There is no shell\./)).toBeTruthy();
    fireEvent.click(shellSwitch());
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PUT"));
    expect(api.changes.at(-1)).toEqual({ method: "PUT", path: `/websites/${id}/sftp`, body: { enabled: true, shell: true, authorizedKeys: [KEY] } });
    // The agent applied the change: the SSH command shows, and the SFTP text no longer says that there is no shell.
    expect((await screen.findByLabelText("SSH command")).textContent).toBe("ssh -p 2222 acmeexam_322a@web-1.panel.example");
    expect(shellSwitch().getAttribute("aria-checked")).toBe("true");
    expect(screen.queryByText(/Only SFTP is allowed/)).toBeNull();
  });

  it("keeps the shell when SFTP goes off and on", async () => {
    const { api, id } = await open("acme.example.com", "/access", { shell: true });
    await screen.findByRole("heading", { name: "Connection" });
    answer(api, id, "acme.example.com");
    fireEvent.click(screen.getByRole("switch", { name: "SFTP" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PUT"));
    // The switch of SFTP does not send the shell: the website keeps it.
    expect(api.changes.at(-1)?.body).toEqual({ enabled: false, authorizedKeys: [KEY] });
    // With SFTP off, there is no SSH command. The shell stays on, and it has no effect.
    await waitFor(() => expect(screen.queryByLabelText("SSH command")).toBeNull());
    expect(shellSwitch().getAttribute("aria-checked")).toBe("true");
    expect(screen.getByText("The SSH shell has no effect while SFTP is off.")).toBeTruthy();
    fireEvent.click(screen.getByRole("switch", { name: "SFTP" }));
    await waitFor(() => expect(api.changes.at(-1)?.body).toEqual({ enabled: true, authorizedKeys: [KEY] }));
    expect((await screen.findByLabelText("SSH command")).textContent).toBe("ssh -p 2222 acmeexam_322a@web-1.panel.example");
  });

  it("turns off the shell while SFTP is off, but does not turn it on", async () => {
    // For example, the plan of the reseller lost the SSH shell after the owner turned off SFTP.
    const { api, id } = await open("acme.example.com", "/access", { enabled: false, shell: true });
    await screen.findByRole("heading", { name: "Connection" });
    answer(api, id, "acme.example.com");
    expect(shellSwitch().disabled).toBe(false);
    fireEvent.click(shellSwitch());
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PUT"));
    expect(api.changes.at(-1)).toEqual({ method: "PUT", path: `/websites/${id}/sftp`, body: { enabled: false, shell: false, authorizedKeys: [KEY] } });
    await waitFor(() => expect(shellSwitch().getAttribute("aria-checked")).toBe("false"));
    expect(shellSwitch().disabled).toBe(true);
    expect(screen.getByText("The SSH shell uses the SSH keys of SFTP. Turn on SFTP first.")).toBeTruthy();
  });

  it("turns on SFTP again when the plan no longer permits the stored shell", async () => {
    const { api, id } = await open("acme.example.com", "/access", { enabled: false, shell: true });
    await screen.findByRole("heading", { name: "Connection" });
    // The API turns on SFTP with no shell, because the plan of the reseller lost the switch.
    api.on(`PUT /websites/${id}/sftp`, (body) => {
      const change = { ...(body as Partial<SftpAccess>), shell: false };
      setAccess(api, "acme.example.com", change);
      return [202, { sftp: { ...website("acme.example.com").sftp, ...change }, job: apiJob({ title: "Set SFTP access", action: "SetSftp", websiteId: id }) }];
    });
    fireEvent.click(screen.getByRole("switch", { name: "SFTP" }));
    await waitFor(() => expect(api.changes.at(-1)?.method).toBe("PUT"));
    // The request does not ask for the shell, so the API does not refuse it.
    expect(api.changes.at(-1)?.body).toEqual({ enabled: true, authorizedKeys: [KEY] });
    await waitFor(() => expect(screen.getByRole("switch", { name: "SFTP" }).getAttribute("aria-checked")).toBe("true"));
    expect(screen.queryByRole("alert")).toBeNull();
    expect(shellSwitch().getAttribute("aria-checked")).toBe("false");
    expect(screen.queryByLabelText("SSH command")).toBeNull();
  });

  it("does not promise that the command log keeps each command of SSH", async () => {
    await open("acme.example.com");
    await screen.findByRole("heading", { name: "Connection" });
    expect(screen.getByText(/The command log keeps the command line of each SSH session and the commands typed in a terminal\.$/)).toBeTruthy();
    expect(screen.queryByText(/The command log keeps each command/)).toBeNull();
  });

  it("shows the SSH command only when the shell is on", async () => {
    await open("acme.example.com");
    await screen.findByRole("heading", { name: "Connection" });
    expect(screen.getByLabelText("SFTP address").textContent).toBe("sftp://acmeexam_322a@web-1.panel.example:2222");
    expect(screen.queryByLabelText("SSH command")).toBeNull();
    cleanup();
    reset();
    await open("acme.example.com", "/access", { shell: true });
    expect((await screen.findByLabelText("SSH command")).textContent).toBe("ssh -p 2222 acmeexam_322a@web-1.panel.example");
    expect(screen.getByText("The website must run for SSH, and for SFTP while the shell is on.")).toBeTruthy();
  });

  it("leaves out the port 22 in the SSH command", async () => {
    await open("acme.example.com", "/access", { shell: true, port: 22 });
    expect((await screen.findByLabelText("SSH command")).textContent).toBe("ssh acmeexam_322a@web-1.panel.example");
  });

  it("shows the SSH command on the overview when the shell is on", async () => {
    await open("acme.example.com", "", { shell: true });
    const card = (await screen.findByRole("heading", { name: "SFTP and SSH" })).closest("section")!;
    expect(within(card).getByLabelText("SSH command").textContent).toBe("ssh -p 2222 acmeexam_322a@web-1.panel.example");
    expect(within(card).getByRole("link", { name: "Manage SFTP and SSH" })).toBeTruthy();
  });

  it("disables the switch of the shell while SFTP is off", async () => {
    await open("api.acme.example.com");
    await screen.findByRole("heading", { name: "Connection" });
    expect(shellSwitch().disabled).toBe(true);
    expect(screen.queryByLabelText("SSH command")).toBeNull();
  });

  it("shows why the plan or the image does not permit the shell", async () => {
    const { api, id } = await open("acme.example.com");
    await screen.findByRole("heading", { name: "Connection" });
    const plan = "The Business plan does not include the SSH shell. Ask your provider for a different plan.";
    api.on(`PUT /websites/${id}/sftp`, () => [422, { message: plan, errors: { plan: [plan] } }]);
    fireEvent.click(shellSwitch());
    expect((await screen.findByRole("alert")).textContent).toBe(plan);
    expect(shellSwitch().getAttribute("aria-checked")).toBe("false");

    const image = "The SSH shell needs a built-in image of Cloudfactory.";
    api.on(`PUT /websites/${id}/sftp`, () => [422, { message: image, errors: { shell: [image] } }]);
    fireEvent.click(shellSwitch());
    await waitFor(() => expect(screen.getByRole("alert").textContent).toBe(image));
  });

  it("waits while the agent applies a change, also a change that the plan made", async () => {
    const { api, id } = await open("acme.example.com", "/access", { shell: true });
    await screen.findByRole("heading", { name: "Connection" });
    // A change of the plan turns off the shell with a job of a different title.
    api.change<{ data: Record<string, unknown>[] }>("/jobs?perPage=50", (body) => {
      body.data.unshift(apiJob({ id: "job-revoke", title: "Turn off the SSH shell of acme.example.com", action: "SetSftp", state: "running", websiteId: id, finishedAt: null }));
    });
    await refresh();
    expect(await screen.findByText("The server is applying the change. This takes some seconds.")).toBeTruthy();
    expect(shellSwitch().disabled).toBe(true);
  });
});
