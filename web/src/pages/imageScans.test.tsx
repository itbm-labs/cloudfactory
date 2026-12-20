// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { ContainerImage } from "../api/containerImages";
import type { ImageScan } from "../api/imageScans";
import type { Role } from "../api/types";
import type { Deploy, Release } from "../api/types";
import { apiJob, fixture, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, path: string, before?: (api: PanelApi) => void): Promise<PanelApi> {
  const api = await signedIn(role);
  before?.(api);
  render(<MemoryRouter initialEntries={[path]}><App /></MemoryRouter>);
  return api;
}

type ApiImage = { id: string; name: string; custom: boolean; imageScan: ImageScan | null };
const adminImage = (name: string) => fixture<{ data: ApiImage[] }>("administrator", "GET /images").body.data.find((i) => i.name === name)!;
const containerImage = (name: string) => fixture<{ data: ContainerImage[] }>("owner", "GET /container-images").body.data.find((i) => i.name === name)!;
const scanOf = (role: Role, id: string) => fixture<ImageScan>(role, `GET /image-scans/${id}`).body;
const row = async (name: string) => (await within(screen.getByRole("main")).findAllByText(name, { selector: "td, td *" }))[0].closest("tr")!;

describe("the vulnerability scans of the images", () => {
  it("shows the result of the last scan of a custom image, with the vulnerabilities", async () => {
    await open("administrator", "/updates");
    const node = adminImage("Node.js app");
    const cells = await row("Node.js app");
    expect(cells.textContent).toContain("9 vulnerabilities");
    expect(cells.textContent).toContain("2 critical, 4 high");
    expect(cells.textContent).toContain("1 is known to be exploited");
    // The panel does not scan the official images.
    expect((await row(adminImage("Apache + PHP-FPM · PHP 8.2").name)).textContent).toContain("Not scanned");

    fireEvent.click(within(cells).getByRole("button", { name: /^Details/ }));
    const dialog = await screen.findByRole("dialog", { name: "Vulnerabilities of Node.js app" });
    const scan = scanOf("administrator", node.imageScan!.id);
    await within(dialog).findByText("CVE-2024-45491");
    expect(within(dialog).getAllByRole("row")).toHaveLength(scan.findings.length + 1);
    expect(dialog.textContent).toContain("7 vulnerabilities have a fixed version of the package.");
    expect(dialog.textContent).toContain("grype 0.104.1");
    expect(within(dialog).getByText("CVE-2023-44487").closest("a")!.getAttribute("href")).toBe("https://nvd.nist.gov/vuln/detail/CVE-2023-44487");

    fireEvent.change(within(dialog).getByLabelText("Show"), { target: { value: "exploited" } });
    const rows = within(dialog).getAllByRole("row").slice(1);
    expect(rows.map((r) => r.querySelector("code")!.textContent)).toEqual(["CVE-2023-44487"]);
    expect(rows[0].textContent).toContain("Known exploited");
    fireEvent.change(within(dialog).getByLabelText("Show"), { target: { value: "fixable" } });
    expect(within(dialog).getAllByRole("row")).toHaveLength(scan.findings.filter((f) => f.fixedIn).length + 1);
  });

  it("scans a custom image now, and turns the scans off", async () => {
    const node = adminImage("Node.js app");
    const api = await open("administrator", "/updates", (a) => {
      a.on(`POST /images/${node.id}/scan`, () => [202, { scan: { ...node.imageScan, state: "running" }, job: apiJob({ action: "ScanImage", state: "queued" }) }]);
      a.on("PUT /image-scans/settings", (body) => body);
    });
    const cells = await row("Node.js app");
    fireEvent.click(within(cells).getByRole("button", { name: /^Scan now/ }));
    await waitFor(() => expect(api.changes).toContainEqual({ method: "POST", path: `/images/${node.id}/scan`, body: undefined }));

    const toggle = await screen.findByRole("checkbox", { name: "Scan the images for vulnerabilities" });
    expect((toggle as HTMLInputElement).checked).toBe(true);
    fireEvent.click(toggle);
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PUT", path: "/image-scans/settings", body: { enabled: false } }));
    await waitFor(() => expect((toggle as HTMLInputElement).checked).toBe(false));
    // With the scans off, no "Scan now".
    expect(within(await row("Node.js app")).queryByRole("button", { name: /^Scan now/ })).toBeNull();
  });

  it("shows the scans of the container images of a customer", async () => {
    const shop = containerImage("Shop API");
    let reads = 0;
    const api = await open("owner", "/container-images", (a) => {
      // A website runs the image: the page can scan it.
      const list = structuredClone(fixture<{ data: ContainerImage[] }>("owner", "GET /container-images").body);
      list.data.find((i) => i.id === shop.id)!.websites = 1;
      a.on("GET /container-images", () => { reads++; return list; });
      // The job is complete at once: the page reads the list again for the result.
      a.on(`POST /container-images/${shop.id}/scan`, () => [202, { scan: { ...scanOf("owner", shop.imageScan!.id), state: "running" }, job: apiJob({ action: "ScanImage" }) }]);
    });
    const cells = await row("Shop API");
    expect(cells.textContent).toContain("7 vulnerabilities");
    expect(cells.textContent).toContain("1 critical, 1 high");
    expect((await row("Product docs")).textContent).toContain("No vulnerabilities");
    // No website runs "Product docs", so there is no "Scan now".
    expect(within(await row("Product docs")).queryByRole("button", { name: /^Scan now/ })).toBeNull();

    const before = reads;
    fireEvent.click(within(cells).getByRole("button", { name: /^Scan now/ }));
    await waitFor(() => expect(api.changes).toContainEqual({ method: "POST", path: `/container-images/${shop.id}/scan`, body: undefined }));
    // One read when the scan starts, and one when its job is complete.
    await waitFor(() => expect(reads).toBeGreaterThanOrEqual(before + 2));

    fireEvent.click(within(await row("Product docs")).getByRole("button", { name: /^Details/ }));
    const dialog = await screen.findByRole("dialog", { name: "Vulnerabilities of Product docs" });
    expect(await within(dialog).findByText("The scan found no known vulnerabilities in the packages of the image.")).toBeTruthy();
  });

  it("shows the scan of the image that a deploy built, and an earlier result after a failed scan", async () => {
    const id = (await signedIn("owner"), website("storefront.acme.example.com").id);
    reset();
    const scan: ImageScan = {
      ...scanOf("owner", containerImage("Shop API").imageScan!.id), state: "failed", error: "The step \"Scan the image\" failed on the server. Your provider can see the details.",
      digest: "sha256:4f1c9e0b7a2d4c8e9f0a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f6a",
    };
    const release: Release = {
      id: "01release", branch: "main", commit: "0123456789abcdef", message: "Add the basket", state: "ready", live: true, trigger: "manual", migration: false,
      healthError: null, durationSeconds: 42, imageId: scan.digest, imageScan: scan, error: null, jobId: null, createdAt: "2026-11-29T10:00:00Z",
    };
    const deploy: Deploy = { source: null, releases: [release], canBuildImage: true, imageScansEnabled: true };
    const api = await open("owner", `/websites/${id}/deploys`, (a) => {
      a.on(`GET /websites/${id}/deploy`, () => deploy);
      a.on(`GET /websites/${id}/deploy/releases/01release/scan`, () => scan);
      a.on(`POST /websites/${id}/deploy/releases/01release/scan`, () => [202, { scan: { ...scan, state: "running" }, job: apiJob({ action: "ScanImage", state: "queued" }) }]);
    });
    const releases = within((await screen.findByRole("heading", { name: "Releases" })).closest("section")!);
    const cells = (await releases.findByText("Add the basket")).closest("tr")!;
    expect(cells.textContent).toContain("7 vulnerabilities");
    expect(cells.textContent).toContain("The last scan failed");

    fireEvent.click(within(cells).getByRole("button", { name: /^Details/ }));
    const dialog = await screen.findByRole("dialog", { name: "Vulnerabilities of 0123456" });
    expect(await within(dialog).findByText(/Your provider can see the details/)).toBeTruthy();
    expect(dialog.textContent).toContain("The result below is from the scan before it.");
    fireEvent.click(within(dialog).getAllByRole("button", { name: "Close" }).at(-1)!);

    fireEvent.click(within(cells).getByRole("button", { name: /^Scan now/ }));
    await waitFor(() => expect(api.changes).toContainEqual({ method: "POST", path: `/websites/${id}/deploy/releases/01release/scan`, body: undefined }));
  });

  it("shows no \"Scan now\" for a container image when the scans are off", async () => {
    const shop = containerImage("Shop API");
    await open("owner", "/container-images", (a) => {
      a.change<{ data: ContainerImage[]; imageScansEnabled: boolean }>("/container-images", (body) => {
        body.data.find((i) => i.id === shop.id)!.websites = 1;
        body.imageScansEnabled = false;
      });
    });
    const cells = await row("Shop API");
    expect(cells.textContent).toContain("7 vulnerabilities");
    expect(within(cells).getByRole("button", { name: /^Details/ })).toBeTruthy();
    expect(within(cells).queryByRole("button", { name: /^Scan now/ })).toBeNull();
  });
});
