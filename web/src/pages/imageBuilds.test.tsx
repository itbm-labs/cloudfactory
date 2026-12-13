// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { signIn } from "../api/store";
import type { Deploy, GitSource, Release } from "../api/types";
import { panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

const IMAGE_ID = "sha256:4f1c9e0b7a2d4c8e9f0a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f6a";

/** Signs in as an owner and opens a tab of a website of the sample data, with a different deploy answer. */
async function open(name: string, tab: string, deploy?: Deploy): Promise<{ api: PanelApi; id: string }> {
  const api = await signedIn("owner");
  const id = website(name).id;
  if (deploy) api.on(`GET /websites/${id}/deploy`, () => deploy);
  render(<MemoryRouter initialEntries={[`/websites/${id}/${tab}`]}><App /></MemoryRouter>);
  return { api, id };
}

const source = (more: Partial<GitSource> = {}): GitSource => ({
  repository: "git@github.com:acme/storefront.git", github: null, branch: "main", webDirectory: ".", trigger: "manual", checkMinutes: 5, checkedAt: null, checkError: null,
  buildCommands: [], migrationCommand: null, deployKey: "ssh-ed25519 AAAA key", webhookUrl: null, webhookSecret: null, deployQueued: false, secrets: [], secretReferences: [],
  buildMode: "dockerfile", dockerfile: "docker/web.Dockerfile", buildContext: "web", containerPort: 3000, ...more,
});

const release: Release = {
  id: "01release", branch: "main", commit: "0123456789abcdef", message: "Add the basket", state: "ready", live: true, trigger: "manual",
  migration: false, healthError: null, durationSeconds: 42, imageId: IMAGE_ID, error: null, jobId: null, createdAt: "2026-11-29T10:00:00Z",
};

describe("the builds of an image from a Dockerfile", () => {
  it("connects a repository with a Dockerfile to a website that runs a container image", async () => {
    const { api, id } = await open("storefront.acme.example.com", "deploys");
    const answer: Deploy = { source: source(), releases: [release], canBuildImage: true };
    api.on(`PUT /websites/${id}/deploy`, () => answer);
    // The customer has a GitHub account. This repository is on a different Git host.
    fireEvent.click(await screen.findByRole("radio", { name: /^A different Git host/ }));
    fireEvent.change(screen.getByLabelText("Repository"), { target: { value: "git@github.com:acme/storefront.git" } });
    // A website that runs a container image builds its image by default.
    expect((screen.getByRole("radio", { name: /^Dockerfile/ }) as HTMLInputElement).checked).toBe(true);
    expect(screen.queryByLabelText("Build commands")).toBeNull();
    fireEvent.change(screen.getByLabelText("Dockerfile"), { target: { value: "docker/web.Dockerfile" } });
    fireEvent.change(screen.getByLabelText("Build directory"), { target: { value: "web" } });
    fireEvent.change(screen.getByLabelText("HTTP port"), { target: { value: "3000" } });
    fireEvent.click(screen.getByRole("button", { name: "Connect repository" }));

    expect(await screen.findByText(/Each release gets its own image/)).toBeTruthy();
    expect(api.changes.at(-1)?.body).toEqual({
      repository: "git@github.com:acme/storefront.git", branch: "main", webDirectory: ".", trigger: "manual", checkMinutes: 5, migrationCommand: null,
      buildMode: "dockerfile", dockerfile: "docker/web.Dockerfile", buildContext: "web", containerPort: 3000,
    });
    const releases = within(screen.getByRole("heading", { name: "Releases" }).closest("section")!);
    expect(releases.getByText("4f1c9e0b7a2d").getAttribute("title")).toBe(IMAGE_ID);
  });

  it("goes back to the build commands, and sends no settings of the image build", async () => {
    const { api, id } = await open("storefront.acme.example.com", "deploys", { source: source(), releases: [], canBuildImage: true });
    api.on(`PUT /websites/${id}/deploy`, () => ({ source: source({ buildMode: "commands", buildCommands: ["make"] }), releases: [], canBuildImage: true }));
    fireEvent.click(await screen.findByRole("button", { name: "Change" }));
    fireEvent.click(screen.getByRole("radio", { name: /^Build commands/ }));
    fireEvent.change(screen.getByLabelText("Build commands"), { target: { value: "make" } });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await screen.findByText("make");
    expect(api.changes.at(-1)?.body).toMatchObject({ buildMode: "commands", buildCommands: ["make"] });
    expect(api.changes.at(-1)?.body).not.toHaveProperty("dockerfile");
  });

  it("shows the refusal of the plan", async () => {
    const { api, id } = await open("storefront.acme.example.com", "deploys");
    api.on(`PUT /websites/${id}/deploy`, () => [422, { message: "x", errors: { plan: ["The Business plan does not include own container images. Ask your provider for a different plan."] } }]);
    // The customer has a GitHub account. This repository is on a different Git host.
    fireEvent.click(await screen.findByRole("radio", { name: /^A different Git host/ }));
    fireEvent.change(screen.getByLabelText("Repository"), { target: { value: "git@github.com:acme/storefront.git" } });
    fireEvent.click(screen.getByRole("button", { name: "Connect repository" }));
    expect(await screen.findByText(/does not include own container images/)).toBeTruthy();
  });

  it("tells the owner when the plan stops the builds of a website", async () => {
    await open("storefront.acme.example.com", "deploys", { source: source(), releases: [], canBuildImage: false });
    expect(await screen.findByText(/a deploy cannot build the image/)).toBeTruthy();
  });

  it("shows the old text for a website with a container image and no builds", async () => {
    await open("storefront.acme.example.com", "deploys", { source: null, releases: [], canBuildImage: false });
    expect(await screen.findByText(/has its code in the image/)).toBeTruthy();
    expect(screen.queryByLabelText("Repository")).toBeNull();
  });

  it("does not offer a build for a website of a runtime of the panel", async () => {
    await open("api.acme.example.com", "deploys");
    fireEvent.click(await screen.findByRole("button", { name: "Change" }));
    expect(screen.getByLabelText("Build commands")).toBeTruthy();
    expect(screen.queryByRole("radio", { name: /^Dockerfile/ })).toBeNull();
  });

  it("says on the runtime tab that the website runs the image of its release", async () => {
    const api = panelApi("owner");
    api.change<{ data: { name: string; runtime: Record<string, unknown> }[] }>("/websites?perPage=100&page=1", (body) => {
      body.data.find((w) => w.name === "storefront.acme.example.com")!.runtime.builtRelease = "01release";
    });
    await signIn("owner@example.com", "password");
    const id = website("storefront.acme.example.com").id;
    render(<MemoryRouter initialEntries={[`/websites/${id}/runtime`]}><App /></MemoryRouter>);
    const note = within((await screen.findByText(/runs the image of its live release/)).closest(".alert") as HTMLElement);
    expect(note.getByRole("link", { name: "Deploys" }).getAttribute("href")).toBe(`/websites/${id}/deploys`);
    // The card does not say that the website runs its own image and its digest.
    expect(screen.getByText(/The own image of the website is the custom image/)).toBeTruthy();
    expect(screen.queryByText(/The website runs the custom image/)).toBeNull();
    expect(screen.queryByText(/^Digest/)).toBeNull();
  });
});
