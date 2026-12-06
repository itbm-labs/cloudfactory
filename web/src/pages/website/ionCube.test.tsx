// @vitest-environment jsdom
import { cleanup, render, screen, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../../App";
import { reset, signedIn, website } from "../../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

describe("the ionCube loader", () => {
  it("is not available for a FrankenPHP website", async () => {
    await signedIn("owner");
    const site = website("shop.acme.example.com");
    expect(site.runtime.kind).toBe("frankenphp");
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);

    const extensions = (await screen.findByRole("heading", { name: "PHP extensions" })).closest("section")!;
    const box = within(extensions).getByRole("checkbox", { name: /ioncube/ }) as HTMLInputElement;
    expect(box.disabled).toBe(true);
    expect(box.getAttribute("aria-describedby")).toBe("ioncube-hint");
    expect(within(extensions).getByText(/works only with the built-in Apache \+ PHP-FPM images/)).toBeTruthy();
    expect((within(extensions).getByRole("checkbox", { name: /redis/ }) as HTMLInputElement).disabled).toBe(false);
  });

  it("is not available for an Apache + PHP-FPM image of a pack", async () => {
    await signedIn("owner");
    const site = website("shop.acme.example.com");
    // Apache + PHP-FPM · PHP 8.3 of the pack php-legacy-apache.
    site.runtime.imageId = "01m7cqzs80g1zfka000000000d";
    site.runtime.kind = "apache-php-fpm";
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);

    const extensions = (await screen.findByRole("heading", { name: "PHP extensions" })).closest("section")!;
    const box = within(extensions).getByRole("checkbox", { name: /ioncube/ }) as HTMLInputElement;
    expect(box.disabled).toBe(true);
    expect(within(extensions).getByText(/not with FrankenPHP or the images of packs/)).toBeTruthy();
  });

  it("is available for a built-in Apache + PHP-FPM image", async () => {
    await signedIn("owner");
    const site = website("shop.acme.example.com");
    site.runtime.imageId = "01m7cqzs80g1zfka0000000003";
    site.runtime.kind = "apache-php-fpm";
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);

    const extensions = (await screen.findByRole("heading", { name: "PHP extensions" })).closest("section")!;
    expect((within(extensions).getByRole("checkbox", { name: /ioncube/ }) as HTMLInputElement).disabled).toBe(false);
    expect(within(extensions).queryByText(/works only with the built-in/)).toBeNull();
  });
});
