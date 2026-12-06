// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import type { AgentRollout, AgentRolloutServer, AgentRolloutState } from "../api/agentRollout";
import { signIn } from "../api/store";
import { EMAIL, fixture, panelApi, reset, signedIn } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

const card = () => within(screen.getByRole("main")).getByRole("heading", { name: "Agents" }).closest("section")!;
const show = () => render(<MemoryRouter initialEntries={["/updates"]}><App /></MemoryRouter>);
const state = () => structuredClone(fixture<AgentRolloutState>("administrator", "GET /agent-rollout").body);
const posts = (api: { changes: { method: string; path: string }[] }, path: string) => api.changes.filter((c) => c.method === "POST" && c.path === path);

/**
 * Moves the clock by the read interval of the card. The card starts and stops its timer in an
 * effect after a render, and React can run that effect after waitFor is complete. Thus the test
 * first gives React the time to run its effects.
 */
async function nextRead(ms = 5000) {
  await act(() => new Promise<void>((resolve) => { setTimeout(resolve, 20); }));
  await act(async () => { vi.advanceTimersByTime(ms); });
}

const server = (name: string, s: AgentRolloutServer["state"], error: string | null = null): AgentRolloutServer => ({
  id: `id-${name}`, name, fromVersion: "0.1.8", state: s, jobId: s === "pending" ? null : `job-${name}`, error,
});

/** An update of three servers. The first stage has one server, the second stage has the next. */
const rollout = (s: AgentRollout["state"], servers: AgentRolloutServer[], stage = 1): AgentRollout => ({
  id: "01KBAGENTS",
  toVersion: "0.1.9",
  state: s,
  stages: ["Canary", "10%", "50%", "Everyone"].map((name, i) => ({
    name, servers: [1, 1, 2, 3][i], state: s === "done" || i < stage ? "done" : i === stage ? "in_progress" : "waiting",
  })),
  servers,
  updated: servers.filter((x) => x.state === "done").length,
  failed: servers.filter((x) => x.state === "failed").length,
  startedAt: "2026-12-06T10:00:00+00:00",
  finishedAt: s === "done" || s === "stopped" ? "2026-12-06T10:20:00+00:00" : null,
});

const BLOCKED = "An update of the agents is in progress. Wait until it is complete, or stop it.";
const runningState = (servers: AgentRolloutServer[], stage = 1) => ({ ...state(), rollout: rollout("running", servers, stage), blocked: BLOCKED });

/** G20: the update of the agents of all servers, on the page "Images and updates". */
describe("the update of the agents", () => {
  it("shows the agent version and the servers with an older agent", async () => {
    await signedIn("administrator");
    show();
    await waitFor(() => expect(card().textContent).toContain("Agent version 0.1.9"));
    expect(card().textContent).toContain("1 server has an older agent");
    const list = within(card()).getByRole("list", { name: "Servers with an older agent" });
    expect(within(list).getAllByRole("listitem").map((li) => li.textContent)).toEqual(["web-3Agent 0.1.8"]);
    expect((within(card()).getByRole("button", { name: "Update all agents" }) as HTMLButtonElement).disabled).toBe(false);
    expect(card().textContent).not.toContain("Each server has agent version");
  });

  it("starts the update after the administrator confirms it", async () => {
    const api = await signedIn("administrator");
    const started = rollout("running", [server("web-3", "updating")], 0);
    api.on("POST /agent-rollout", () => {
      api.change<AgentRolloutState>("/agent-rollout", (a) => { a.rollout = started; a.blocked = BLOCKED; });
      return [202, { rollout: started }];
    });
    show();
    fireEvent.click(await within(card()).findByRole("button", { name: "Update all agents" }));
    const dialog = screen.getByRole("dialog", { name: "Update the agents to version 0.1.9" });
    const text = dialog.textContent!;
    expect(text).toContain("One server: the server with the fewest websites.");
    expect(text).toContain("A server is complete when its new agent reports version 0.1.9 to the panel.");
    expect(text).toContain("If the update of a server fails, the panel pauses the update.");
    expect(text).toContain("systemd puts back the previous agent on that server.");
    expect(text).not.toContain("The update does not include it.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Update 1 server" }));

    await waitFor(() => expect(posts(api, "/agent-rollout")).toHaveLength(1));
    await waitFor(() => expect(card().textContent).toContain("Updating The agents update to version 0.1.9."));
    expect(card().textContent).toContain("0 of 1 server updated");
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(within(card()).getByRole("listitem", { current: "step" }).textContent).toBe("Stage 1 · in progressCanary1 server");
    expect(within(card()).queryByRole("button", { name: "Update all agents" })).toBeNull();
    expect(within(card()).getByRole("button", { name: "Pause" })).toBeTruthy();
  });

  it("names the servers that the update does not include", async () => {
    const api = await signedIn("administrator");
    api.change<AgentRolloutState>("/agent-rollout", (a) => {
      a.outdated.push({ id: "id-web-9", name: "web-9", agentVersion: "0.1.7", state: "offline", inRollout: false });
    });
    show();
    await waitFor(() => expect(card().textContent).toContain("2 servers have an older agent"));
    expect(card().textContent).toContain("web-9The server is offline. The update does not include it.Agent 0.1.7");
    fireEvent.click(within(card()).getByRole("button", { name: "Update all agents" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("1 server with an older agent is not healthy or degraded. The update does not include it.");
    expect(within(dialog).getByRole("button", { name: "Update 1 server" })).toBeTruthy();
  });

  it("tells why an update cannot start", async () => {
    const api = await signedIn("administrator");
    api.change<AgentRolloutState>("/agent-rollout", (a) => { a.blocked = "The panel updates itself. Wait until the update is complete."; });
    show();
    const button = await within(card()).findByRole("button", { name: "Update all agents" }) as HTMLButtonElement;
    expect(button.disabled).toBe(true);
    expect(button.getAttribute("aria-describedby")).toBeTruthy();
    expect(document.getElementById(button.getAttribute("aria-describedby")!)!.textContent).toBe("The panel updates itself. Wait until the update is complete.");
  });

  it("shows the stages and the state of each server, and reads the update again while it runs", async () => {
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    const api = await signedIn("administrator");
    let answer = runningState([server("web-2", "done"), server("web-3", "updating"), server("web-4", "pending")]);
    let reads = 0;
    api.on("GET /agent-rollout", () => {
      reads++;
      return answer;
    });
    show();
    await waitFor(() => expect(card().textContent).toContain("Updating The agents update to version 0.1.9."));
    expect(card().textContent).toContain("1 of 3 servers updated");
    expect(within(card()).getAllByRole("listitem").filter((li) => li.classList.contains("stage")).map((li) => li.textContent)).toEqual([
      "Stage 1 · doneCanary1 server",
      "Stage 2 · in progress10%1 server",
      "Stage 3 · waiting50%2 servers",
      "Stage 4 · waitingEveryoneAll 3 servers",
    ]);
    const rows = () => within(within(card()).getByRole("list", { name: "Servers" })).getAllByRole("listitem").map((li) => li.textContent);
    expect(rows()).toEqual(["web-2From version 0.1.8Updated", "web-3From version 0.1.8Updating", "web-4From version 0.1.8Not started"]);
    expect(within(card()).queryByRole("button", { name: "Update all agents" })).toBeNull();
    expect(within(card()).queryByRole("list", { name: "Servers with an older agent" })).toBeNull();

    const before = reads;
    answer = runningState([server("web-2", "done"), server("web-3", "waiting"), server("web-4", "pending")]);
    await nextRead();
    await waitFor(() => expect(rows()[1]).toBe("web-3From version 0.1.8Waiting for the new agent"));
    expect(reads).toBe(before + 1);

    // A read that fails keeps the last state on the card.
    api.on("GET /agent-rollout", () => [502, { message: "Bad gateway." }]);
    await nextRead();
    await waitFor(() => expect(within(card()).getByRole("alert").textContent).toBe("Bad gateway."));
    expect(rows()[1]).toBe("web-3From version 0.1.8Waiting for the new agent");

    // A complete update ends the reads.
    const done = { ...state(), outdated: [], rollout: rollout("done", [server("web-2", "done"), server("web-3", "done"), server("web-4", "done")]), blocked: "Each server has agent version 0.1.9 or later." };
    let after = 0;
    api.on("GET /agent-rollout", () => {
      after++;
      return done;
    });
    await nextRead();
    await waitFor(() => expect(card().textContent).toContain("Each server has agent version 0.1.9"));
    expect(card().textContent).toContain("Updated 3 servers to agent version 0.1.9 · ");
    expect(within(card()).queryByRole("list", { name: "Servers" })).toBeNull();
    expect(within(card()).queryByRole("alert")).toBeNull();
    await nextRead(15000);
    expect(after).toBe(1);
  });

  it("pauses, resumes and stops the update", async () => {
    const api = await signedIn("administrator");
    const servers = [server("web-2", "done"), server("web-3", "updating"), server("web-4", "pending")];
    api.change<AgentRolloutState>("/agent-rollout", (a) => { a.rollout = rollout("running", servers); a.blocked = BLOCKED; });
    const answer = (s: AgentRollout["state"]) => () => {
      api.change<AgentRolloutState>("/agent-rollout", (a) => { a.rollout = rollout(s, servers); a.blocked = s === "stopped" ? null : BLOCKED; });
      return { rollout: rollout(s, servers) };
    };
    api.on("POST /agent-rollout/pause", answer("paused"));
    api.on("POST /agent-rollout/resume", answer("running"));
    api.on("POST /agent-rollout/stop", answer("stopped"));
    show();

    fireEvent.click(await within(card()).findByRole("button", { name: "Pause" }));
    await waitFor(() => expect(card().textContent).toContain("Paused The next servers do not get version 0.1.9 until the update continues."));
    expect(posts(api, "/agent-rollout/pause")).toHaveLength(1);
    expect(within(card()).queryByRole("button", { name: "Pause" })).toBeNull();
    // A pause with no failed server is not a warning.
    expect(within(card()).queryByRole("alert")).toBeNull();

    fireEvent.click(within(card()).getByRole("button", { name: "Resume" }));
    await waitFor(() => expect(within(card()).getByRole("button", { name: "Pause" })).toBeTruthy());
    expect(posts(api, "/agent-rollout/resume")).toHaveLength(1);

    fireEvent.click(within(card()).getByRole("button", { name: "Stop" }));
    const dialog = screen.getByRole("dialog", { name: "Stop the update of the agents?" });
    expect(dialog.textContent).toContain("The servers that update now complete their update.");
    expect(posts(api, "/agent-rollout/stop")).toHaveLength(0);
    fireEvent.click(within(dialog).getByRole("button", { name: "Stop the update" }));
    await waitFor(() => expect(card().textContent).toContain("The update of the agents to version 0.1.9 stopped after 1 of 3 servers · "));
    expect(posts(api, "/agent-rollout/stop")).toHaveLength(1);
    expect(within(card()).queryByRole("button", { name: "Stop" })).toBeNull();
    // The servers with an older agent can get a new update.
    await waitFor(() => expect((within(card()).getByRole("button", { name: "Update all agents" }) as HTMLButtonElement).disabled).toBe(false));
  });

  it("shows the error of a change that the panel refuses, and reads the update again", async () => {
    const api = await signedIn("administrator");
    api.change<AgentRolloutState>("/agent-rollout", (a) => { a.rollout = rollout("running", [server("web-3", "updating")], 0); a.blocked = BLOCKED; });
    // A different administrator paused the update before this one.
    api.on("POST /agent-rollout/pause", () => {
      api.change<AgentRolloutState>("/agent-rollout", (a) => { a.rollout = rollout("paused", [server("web-3", "updating")], 0); });
      return [409, { message: "The update of the agents is paused already." }];
    });
    show();
    fireEvent.click(await within(card()).findByRole("button", { name: "Pause" }));
    await waitFor(() => expect(within(card()).getByRole("alert").textContent).toBe("The update of the agents is paused already."));
    await waitFor(() => expect(card().textContent).toContain("Paused The next servers do not get version 0.1.9 until the update continues."));
    expect(within(card()).getByRole("button", { name: "Resume" })).toBeTruthy();
  });

  it("shows why the panel refused a start, and reads the update again", async () => {
    const api = await signedIn("administrator");
    // A different administrator started an update after this page read the agents.
    api.on("POST /agent-rollout", () => {
      api.change<AgentRolloutState>("/agent-rollout", (a) => { a.rollout = rollout("running", [server("web-3", "updating")], 0); a.blocked = BLOCKED; });
      return [422, { message: BLOCKED, errors: { rollout: [BLOCKED] } }];
    });
    show();
    fireEvent.click(await within(card()).findByRole("button", { name: "Update all agents" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Update 1 server" }));
    await waitFor(() => expect(within(dialog).getByRole("alert").textContent).toBe(BLOCKED));
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(card().textContent).toContain("Updating The agents update to version 0.1.9."));
    expect(within(card()).queryByRole("button", { name: "Update all agents" })).toBeNull();
  });

  it("names the servers that failed in a paused update", async () => {
    const api = await signedIn("administrator");
    const error = "The agent did not start with version 0.1.9 in 10 minutes. systemd can have put back the previous agent.";
    const servers = [server("web-2", "done"), server("web-3", "failed", error), server("web-4", "pending")];
    api.change<AgentRolloutState>("/agent-rollout", (a) => { a.rollout = rollout("paused", servers); a.blocked = BLOCKED; });
    api.on("POST /agent-rollout/resume", () => ({ rollout: rollout("running", [servers[0], server("web-3", "updating"), servers[2]]) }));
    show();
    await waitFor(() => expect(within(card()).getByRole("alert").textContent).toBe(
      "The update failed on web-3. The panel paused the update. Resume tries this server again, and Stop ends the update.",
    ));
    const row = within(within(card()).getByRole("list", { name: "Servers" })).getAllByRole("listitem")[1];
    expect(row.textContent).toBe(`web-3From version 0.1.8${error}Failed`);
    fireEvent.click(within(card()).getByRole("button", { name: "Resume" }));
    await waitFor(() => expect(posts(api, "/agent-rollout/resume")).toHaveLength(1));
  });

  it("shows why the update skipped a server", async () => {
    const api = await signedIn("administrator");
    const servers = [server("web-2", "done"), server("web-3", "skipped", "The server is lost."), server("web-4", "updating")];
    api.change<AgentRolloutState>("/agent-rollout", (a) => { a.rollout = rollout("running", servers, 2); a.blocked = BLOCKED; });
    show();
    await waitFor(() => expect(within(card()).getByRole("list", { name: "Servers" })).toBeTruthy());
    const row = within(within(card()).getByRole("list", { name: "Servers" })).getAllByRole("listitem")[1];
    expect(row.textContent).toBe("web-3From version 0.1.8The server is lost.Skipped");
    expect(within(card()).queryByRole("alert")).toBeNull();
  });

  it("is not on the page for a team member without the servers scope", async () => {
    const api = panelApi("administrator");
    api.change<{ scopes: string[] }>("/me", (me) => { me.scopes = me.scopes.filter((s) => !s.startsWith("servers:")); });
    await signIn(EMAIL.administrator, "password");
    show();
    await screen.findByRole("heading", { name: "Runtime images" });
    expect(within(screen.getByRole("main")).queryByRole("heading", { name: "Agents" })).toBeNull();
    expect(vi.mocked(fetch).mock.calls.some(([url]) => String(url).endsWith("/agent-rollout"))).toBe(false);
  });

  it("only shows the update to a team member who reads the servers", async () => {
    const api = panelApi("administrator");
    api.change<{ scopes: string[] }>("/me", (me) => { me.scopes = me.scopes.filter((s) => s !== "servers:write"); });
    api.change<AgentRolloutState>("/agent-rollout", (a) => { a.rollout = rollout("paused", [server("web-2", "done"), server("web-3", "failed", "The job failed."), server("web-4", "pending")]); a.blocked = BLOCKED; });
    await signIn(EMAIL.administrator, "password");
    show();
    await waitFor(() => expect(card().textContent).toContain("The update failed on web-3. The panel paused the update."));
    expect(card().textContent).not.toContain("Resume tries");
    expect(within(card()).queryByRole("button")).toBeNull();
  });
});
