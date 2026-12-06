import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { getState } from "../api/store";
import type { WordPressState } from "../api/types";
import { reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function edit(name: string): Promise<{ api: PanelApi; dialog: HTMLElement }> {
  const api = await signedIn("administrator");
  render(<MemoryRouter initialEntries={["/plans"]}><App /></MemoryRouter>);
  const row = within(screen.getByRole("main")).getByText(name).closest("tr")!;
  fireEvent.click(within(row).getByRole("button", { name: "Edit" }));
  return { api, dialog: screen.getByRole("dialog") };
}

describe("the WordPress defaults of a plan", () => {
  it("shows the plugins and the theme of the plan", async () => {
    const { dialog } = await edit("Business");
    const plan = getState().plans.find((p) => p.name === "Business")!;
    expect(plan.wordpressDefaults?.theme, "the demo plan Business has WordPress defaults").toBeTruthy();
    expect((within(dialog).getByLabelText("Plugins") as HTMLInputElement).value).toBe(plan.wordpressDefaults!.plugins.join(" "));
    expect((within(dialog).getByLabelText("Theme") as HTMLInputElement).value).toBe(plan.wordpressDefaults!.theme);
  });

  it("saves the slugs, separated by spaces or commas", async () => {
    const { api, dialog } = await edit("Starter");
    const starter = getState().plans.find((p) => p.name === "Starter")!;
    api.on("PATCH /plans/*", () => ({ plan: starter }));
    fireEvent.change(within(dialog).getByLabelText("Plugins"), { target: { value: " wordfence,redis-cache  akismet " } });
    fireEvent.change(within(dialog).getByLabelText("Theme"), { target: { value: " astra " } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PATCH")).toBe(true));
    const body = api.changes.find((c) => c.method === "PATCH")!.body as { wordpressDefaults: unknown };
    expect(body.wordpressDefaults).toEqual({ plugins: ["wordfence", "redis-cache", "akismet"], theme: "astra" });
  });

  it("sends empty defaults when the fields are empty", async () => {
    const { api, dialog } = await edit("Business");
    const business = getState().plans.find((p) => p.name === "Business")!;
    api.on("PATCH /plans/*", () => ({ plan: business }));
    fireEvent.change(within(dialog).getByLabelText("Plugins"), { target: { value: "" } });
    fireEvent.change(within(dialog).getByLabelText("Theme"), { target: { value: "" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PATCH")).toBe(true));
    expect((api.changes.find((c) => c.method === "PATCH")!.body as { wordpressDefaults: unknown }).wordpressDefaults).toEqual({ plugins: [], theme: null });
  });

  it("shows the error of a plugin next to the field, not in the banner", async () => {
    const { api, dialog } = await edit("Starter");
    const message = "Enter the name of a plugin or a theme, for example akismet.";
    api.on("PATCH /plans/*", () => [422, { message: "Correct the errors and try again.", errors: { "wordpressDefaults.plugins.1": [message], "wordpressDefaults.theme": [message] } }]);
    fireEvent.change(within(dialog).getByLabelText("Plugins"), { target: { value: "wordfence --all" } });
    fireEvent.change(within(dialog).getByLabelText("Theme"), { target: { value: "a/b" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(within(dialog).getByLabelText("Plugins").getAttribute("aria-invalid")).toBe("true"));
    expect(within(dialog).getByLabelText("Theme").getAttribute("aria-invalid")).toBe("true");
    expect(within(dialog).queryByText("Correct the errors and try again.")).toBeNull();
  });
});

describe("the install of WordPress", () => {
  it("names the plugins and the theme of the plan", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={[`/websites/${website("api.acme.example.com").id}/wordpress`]}><App /></MemoryRouter>);
    expect(await screen.findByRole("heading", { name: "Install WordPress" })).toBeTruthy();
    expect(screen.getByText(/The plan also installs the plugins wordfence and redis-cache, and the theme astra\./)).toBeTruthy();
  });

  it("uses the plan of the website, which the API gives", async () => {
    const api = await signedIn("owner");
    const id = website("api.acme.example.com").id;
    api.change<WordPressState>(`/websites/${id}/wordpress`, (body) => {
      body.planDefaults = { plugins: ["akismet"], theme: null };
    });
    render(<MemoryRouter initialEntries={[`/websites/${id}/wordpress`]}><App /></MemoryRouter>);
    expect(await screen.findByRole("heading", { name: "Install WordPress" })).toBeTruthy();
    expect(screen.getByText(/The plan also installs the plugin akismet\./)).toBeTruthy();
    expect(screen.queryByText(/the theme/)).toBeNull();
  });
});
