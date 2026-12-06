// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import { page, type PanelUpdate, type PanelUpdateState } from "../api/panelUpdate";
import { signIn } from "../api/store";
import { EMAIL, apiJob, fixture, panelApi, reset, signedIn } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

const card = () => within(screen.getByRole("main")).getByRole("heading", { name: "Panel" }).closest("section")!;
const show = () => render(<MemoryRouter initialEntries={["/updates"]}><App /></MemoryRouter>);
const state = () => structuredClone(fixture<PanelUpdateState>("administrator", "GET /panel/update").body);

/**
 * Moves the clock by the read interval of the card. The card starts and stops its timer in an
 * effect after a render, and React can run that effect after waitFor is complete. Thus the test
 * first gives React the time to run its effects.
 */
async function nextRead() {
  await act(() => new Promise<void>((resolve) => { setTimeout(resolve, 20); }));
  await act(async () => { vi.advanceTimersByTime(5000); });
}

const running = (stage: PanelUpdate["stage"], jobId: string | null): PanelUpdate => ({
  id: "01KB0UPDATE", fromVersion: "0.1.9", toVersion: "0.2.0", state: "running", stage, jobId, skipBackup: false, agentReplaced: stage !== "check",
  error: null, startedAt: "2026-11-14T10:00:00+00:00", finishedAt: null,
});

/** The state while the agent installs the new panel. The API still has the old version. */
const runningState = () => ({ ...state(), update: running("panel", "job-panel") });

/** The state after the update: the API of the new release has the new version. */
const doneState = () => ({ ...state(), currentVersion: "0.2.0", release: { version: null, checkedAt: "2026-11-14T10:09:00+00:00", error: null }, update: { ...running("panel", "job-panel"), state: "done" as const, finishedAt: "2026-11-14T10:09:00+00:00" } });

/** G20: the update of the panel to a new release, on the page "Images and updates". */
describe("the panel update", () => {
  it("shows the version, the available release and the last update", async () => {
    await signedIn("administrator");
    show();
    await waitFor(() => expect(card().textContent).toContain("Version 0.1.9"));
    const text = card().textContent!;
    expect(text).toContain("Version 0.2.0 is available");
    expect(text).toContain("Last checked");
    expect(text).toContain("Updated from 0.1.8 to 0.1.9");
    expect(text).not.toContain("Up to date");
    expect((within(card()).getByRole("button", { name: "Update panel" }) as HTMLButtonElement).disabled).toBe(false);
  });

  it("starts the update and shows the stage with its job", async () => {
    const api = await signedIn("administrator");
    const job = apiJob({ id: "job-check", title: "Check the update of the panel to 0.2.0", action: "CheckPanelUpdate", state: "running", step: 0, steps: ["Pull panel images", "Check migrations"], finishedAt: null });
    api.on("POST /panel/update", () => {
      // The API has the new job in the list of jobs, and the update runs.
      api.change<{ data: unknown[] }>("/jobs?perPage=50", (b) => { b.data.unshift(job); });
      api.change<PanelUpdateState>("/panel/update", (p) => {
        p.update = running("check", "job-check");
        p.blocked = "An update of the panel is in progress. Wait until it is complete.";
      });
      return [202, { update: running("check", "job-check"), job }];
    });
    api.on("GET /jobs/job-check", () => ({ data: job }));
    show();
    fireEvent.click(await within(card()).findByRole("button", { name: "Update panel" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("It makes a backup of the panel.");
    expect(dialog.textContent).toContain("If a step fails, the agent puts back the previous panel.");
    expect(within(dialog).queryByLabelText("Update with no backup")).toBeNull();
    fireEvent.click(within(dialog).getByRole("button", { name: "Update to 0.2.0" }));

    await waitFor(() => expect(api.changes.filter((c) => c.method === "POST" && c.path === "/panel/update")).toHaveLength(1));
    expect(api.changes.find((c) => c.path === "/panel/update")?.body).toEqual({ version: "0.2.0", skipBackup: false });
    await waitFor(() => expect(card().textContent).toContain("Checking the release"));
    await waitFor(() => expect(card().textContent).toContain("Check the update of the panel to 0.2.0"));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(within(card()).queryByRole("button", { name: "Update panel" })).toBeNull();
    expect((within(card()).getByRole("button", { name: "Check now" }) as HTMLButtonElement).disabled).toBe(true);
  });

  it("updates with no backup only when the administrator says so", async () => {
    const api = await signedIn("administrator");
    api.change<PanelUpdateState>("/panel/update", (p) => { p.backupUnavailable = "No backup target is set."; });
    api.on("POST /panel/update", () => [202, { update: { ...running("check", "job-check"), skipBackup: true }, job: apiJob({ id: "job-check", state: "queued", finishedAt: null }) }]);
    api.on("GET /jobs/job-check", () => ({ data: apiJob({ id: "job-check" }) }));
    show();
    fireEvent.click(await within(card()).findByRole("button", { name: "Update panel" }));
    const dialog = screen.getByRole("dialog");
    expect(dialog.textContent).toContain("The panel cannot make a backup before the update. No backup target is set.");
    const confirm = within(dialog).getByRole("button", { name: "Update to 0.2.0" }) as HTMLButtonElement;
    expect(confirm.disabled).toBe(true);
    fireEvent.click(within(dialog).getByLabelText("Update with no backup"));
    expect(confirm.disabled).toBe(false);
    fireEvent.click(confirm);
    await waitFor(() => expect(api.changes.find((c) => c.path === "/panel/update")?.body).toEqual({ version: "0.2.0", skipBackup: true }));
  });

  it("tells why an update cannot start, and shows the error of an update that failed", async () => {
    const api = await signedIn("administrator");
    api.change<PanelUpdateState>("/panel/update", (p) => {
      p.blocked = "The panel server web-1 is offline. Wait until it is healthy.";
      p.update = { ...running("agent", "job-agent"), state: "failed", error: "The update of the agent failed: the signature is not valid", finishedAt: "2026-11-14T10:05:00+00:00" };
    });
    show();
    const button = await within(card()).findByRole("button", { name: "Update panel" }) as HTMLButtonElement;
    expect(button.disabled).toBe(true);
    expect(card().textContent).toContain("The panel server web-1 is offline. Wait until it is healthy.");
    expect(within(card()).getByRole("alert").textContent).toBe("The update to version 0.2.0 failed. The update of the agent failed: the signature is not valid");
  });

  it("checks for a new release now", async () => {
    const api = await signedIn("administrator");
    api.change<PanelUpdateState>("/panel/update", (p) => { p.release = { version: null, checkedAt: "2026-11-14T09:00:00+00:00", error: null }; p.blocked = "No new release is available."; });
    const checked = state();
    checked.release = { version: null, checkedAt: "2026-11-14T10:00:00+00:00", error: "The registry gave status 503." };
    api.on("POST /panel/update/check", () => checked);
    show();
    await waitFor(() => expect(card().textContent).toContain("Up to date"));
    expect(within(card()).queryByRole("button", { name: "Update panel" })).toBeNull();
    fireEvent.click(within(card()).getByRole("button", { name: "Check now" }));
    await waitFor(() => expect(card().textContent).toContain("The last check for a new release failed: The registry gave status 503."));
    expect(card().textContent).not.toContain("Up to date");
  });

  it("keeps the last state while the panel restarts, and loads the new web panel after", async () => {
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    const reload = vi.spyOn(page, "reload").mockImplementation(() => {});
    const api = await signedIn("administrator");
    let answer: "panel" | "down" | "done" = "panel";
    api.on("GET /panel/update", () => {
      if (answer === "down") return [502, { message: "Bad gateway." }];
      return answer === "panel" ? runningState() : doneState();
    });
    // The panel started the job of the stage by itself, after the store loaded the jobs. The
    // card gets the job from the API.
    const job = apiJob({ id: "job-panel", title: "Update the panel to 0.2.0", action: "UpdatePanel", state: "running", step: 2, steps: ["Check migrations", "Stop the panel and copy the database", "Update the panel containers", "Update the panel route", "Check the panel"], finishedAt: null });
    api.change<{ data: unknown[] }>("/jobs?perPage=50", (b) => { b.data.unshift(job); });
    let reads = 0;
    api.on("GET /jobs/job-panel", () => {
      reads++;
      return { data: job };
    });
    show();
    await waitFor(() => expect(card().textContent).toContain("Updating the panel"));
    await waitFor(() => expect(card().textContent).toContain("Update the panel to 0.2.0"));
    expect(reads).toBeGreaterThan(0);

    answer = "down";
    await nextRead();
    await waitFor(() => expect(card().textContent).toContain("The panel restarts. This page reloads when it is back."));
    expect(card().textContent).toContain("Updating the panel");
    expect(within(card()).queryByRole("alert")).toBeNull();
    expect(reload).not.toHaveBeenCalled();

    answer = "done";
    await nextRead();
    await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
  });

  it("loads the new web panel also when no read fails during the restart", async () => {
    // For example, the browser slows down the timers of a hidden tab, and no read lands in the
    // short restart of the API.
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    const reload = vi.spyOn(page, "reload").mockImplementation(() => {});
    const api = await signedIn("administrator");
    let done = false;
    api.on("GET /panel/update", () => (done ? doneState() : runningState()));
    show();
    await waitFor(() => expect(card().textContent).toContain("Updating the panel"));

    done = true;
    await nextRead();
    await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
    expect(card().textContent).not.toContain("The panel restarts.");
  });

  it("loads the new web panel when the card opens again after the restart", async () => {
    // For example, the administrator follows the job on the page Jobs, and comes back later.
    const reload = vi.spyOn(page, "reload").mockImplementation(() => {});
    const api = await signedIn("administrator");
    let done = false;
    api.on("GET /panel/update", () => (done ? doneState() : runningState()));
    show();
    await waitFor(() => expect(card().textContent).toContain("Updating the panel"));
    cleanup();

    done = true;
    show();
    await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
  });

  it("reads again when the card opens while the panel restarts", async () => {
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    const api = await signedIn("administrator");
    let down = true;
    api.on("GET /panel/update", () => (down ? [502, { message: "Bad gateway." }] : runningState()));
    show();
    await waitFor(() => expect(within(card()).getByRole("alert").textContent).toContain("Bad gateway."));

    down = false;
    await nextRead();
    await waitFor(() => expect(card().textContent).toContain("Updating the panel"));
  });

  it("does not load the web panel again after a rollback", async () => {
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    const reload = vi.spyOn(page, "reload").mockImplementation(() => {});
    const api = await signedIn("administrator");
    let answer: "panel" | "down" | "failed" = "panel";
    api.on("GET /panel/update", () => {
      if (answer === "down") return [502, { message: "Bad gateway." }];
      if (answer === "panel") return runningState();
      // The agent put back the previous panel, so the version did not change.
      return { ...state(), update: { ...running("panel", "job-panel"), state: "failed", error: "The panel did not start. The agent put back the previous panel.", finishedAt: "2026-11-14T10:09:00+00:00" } };
    });
    show();
    await waitFor(() => expect(card().textContent).toContain("Updating the panel"));

    answer = "down";
    await nextRead();
    await waitFor(() => expect(card().textContent).toContain("The panel restarts. This page reloads when it is back."));

    answer = "failed";
    await nextRead();
    await waitFor(() => expect(within(card()).getByRole("alert").textContent).toContain("The update to version 0.2.0 failed."));
    expect(card().textContent).not.toContain("The panel restarts.");
    expect(reload).not.toHaveBeenCalled();
  });

  it("is not on the page for a team member without the platform scope", async () => {
    // For example, the team roles Operator and Support of an administrator account.
    const api = panelApi("administrator");
    api.change<{ scopes: string[] }>("/me", (me) => { me.scopes = me.scopes.filter((s) => !s.startsWith("platform:")); });
    await signIn(EMAIL.administrator, "password");
    show();
    await screen.findByRole("heading", { name: "Runtime images" });
    expect(within(screen.getByRole("main")).queryByRole("heading", { name: "Panel" })).toBeNull();
    expect(vi.mocked(fetch).mock.calls.some(([url]) => String(url).endsWith("/panel/update"))).toBe(false);
  });

  it("only shows the update to a team member who reads the platform", async () => {
    // For example, the team role Viewer of an administrator account.
    const api = panelApi("administrator");
    api.change<{ scopes: string[] }>("/me", (me) => { me.scopes = me.scopes.filter((s) => s !== "platform:write").concat("platform:read"); });
    await signIn(EMAIL.administrator, "password");
    show();
    await waitFor(() => expect(card().textContent).toContain("Version 0.2.0 is available"));
    expect(within(card()).queryByRole("button", { name: "Update panel" })).toBeNull();
    expect(within(card()).queryByRole("button", { name: "Check now" })).toBeNull();
  });

  it("is only for administrators", async () => {
    for (const role of ["reseller", "owner"] as const) {
      await signedIn(role);
      show();
      expect(screen.queryByRole("heading", { name: "Images and updates" })).toBeNull();
      cleanup();
      reset();
    }
  });
});
