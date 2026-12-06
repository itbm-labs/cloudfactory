// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it, vi } from "vitest";
import { App } from "../App";
import { SOURCE, setLanguage } from "../i18n";
import { THEME_KEY } from "../lib/theme";
import { brandColours } from "./Brand";
import { EMAIL, fixture, panelApi, reset, signedIn } from "../test/panelApi";
import { signIn } from "../api/store";

afterEach(async () => {
  cleanup();
  reset();
  await setLanguage(SOURCE);
  localStorage.clear();
  document.documentElement.removeAttribute("style");
  document.documentElement.removeAttribute("data-theme");
});

const openMenu = () => fireEvent.click(screen.getByRole("button", { name: "User menu" }));
const theme = (name: string) => screen.getByRole("menuitemradio", { name: new RegExp(`^${name}`) });

describe("the user menu", () => {
  it("changes the theme of the user at once and saves it", async () => {
    const api = await signedIn("owner");
    api.on("PATCH /me/interface", (body) => ({ theme: null, locale: null, ...(body as object) }));
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    expect(document.documentElement.dataset.theme).toBe("light");

    openMenu();
    // The brand gives the default theme. The user has no choice, so the panel uses the default.
    expect(theme("System").getAttribute("aria-checked")).toBe("true");
    expect(theme("System").textContent).toContain("(default)");
    expect(document.activeElement).toBe(theme("System"));

    fireEvent.click(theme("Dark"));
    expect(document.documentElement.dataset.theme).toBe("dark");
    expect(api.changes.filter((c) => c.method === "PATCH")).toEqual([{ method: "PATCH", path: "/me/interface", body: { theme: "dark" } }]);
    await waitFor(() => expect(localStorage.getItem(THEME_KEY)).toBe("dark"));
    // The colours of the brand change for the dark theme.
    expect(document.documentElement.style.getPropertyValue("--primary")).toBe(brandColours("#1d5fd6", "dark")["--primary"]);
    expect(theme("Dark").getAttribute("aria-checked")).toBe("true");

    // The default of the brand removes the choice: the user follows the brand again.
    fireEvent.click(theme("System"));
    await waitFor(() => expect(api.changes.filter((c) => c.method === "PATCH").at(-1)?.body).toEqual({ theme: null }));
    expect(theme("System").getAttribute("aria-checked")).toBe("true");
    expect(document.documentElement.dataset.theme).toBe("light");
  });

  it("shows the earlier theme again when the API refuses the change", async () => {
    const api = await signedIn("owner");
    api.on("PATCH /me/interface", () => [422, { message: "Select system, light or dark.", errors: { theme: ["Select system, light or dark."] } }]);
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    fireEvent.click(theme("Dark"));
    expect(document.documentElement.dataset.theme).toBe("dark");
    await waitFor(() => expect(screen.getByRole("alert").textContent).toBe("Select system, light or dark."));
    expect(document.documentElement.dataset.theme).toBe("light");
    expect(theme("System").getAttribute("aria-checked")).toBe("true");
  });

  it("uses the choice of the user, else the default of the brand", async () => {
    const api = panelApi("owner");
    api.change<Record<string, Record<string, unknown>>>("/me", (me) => { me.brand.theme = "dark"; });
    await signIn("owner@example.com", "password");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    expect(document.documentElement.dataset.theme).toBe("dark");
    openMenu();
    expect(theme("Dark").textContent).toContain("(default)");
    cleanup();
    reset();

    const other = panelApi("owner");
    other.change<Record<string, Record<string, unknown>>>("/me", (me) => { me.brand.theme = "dark"; me.interface.theme = "light"; });
    await signIn("owner@example.com", "password");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    expect(document.documentElement.dataset.theme).toBe("light");
  });

  it("closes with Escape and moves the focus with the arrow keys", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    const menu = screen.getByRole("menu", { name: "User menu" });
    fireEvent.keyDown(menu, { key: "ArrowDown" });
    expect(document.activeElement).toBe(theme("Light"));
    fireEvent.keyDown(menu, { key: "End" });
    expect(document.activeElement).toBe(screen.getByRole("menuitem", { name: "Sign out" }));
    fireEvent.keyDown(menu, { key: "ArrowDown" });
    expect(document.activeElement).toBe(theme("System"));
    // Escape closes only this menu: on a phone, the main menu stays open.
    const onWindow = vi.fn();
    window.addEventListener("keydown", onWindow);
    fireEvent.keyDown(menu, { key: "Escape" });
    window.removeEventListener("keydown", onWindow);
    expect(onWindow).not.toHaveBeenCalled();
    expect(screen.queryByRole("menu")).toBeNull();
    expect(document.activeElement).toBe(screen.getByRole("button", { name: "User menu" }));
  });

  it("closes when the focus goes out of the menu", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    const outside = screen.getByRole("link", { name: "My websites" });
    fireEvent.blur(theme("System"), { relatedTarget: outside });
    expect(screen.queryByRole("menu")).toBeNull();
  });

  it("does not offer the themes and the languages in a support session", async () => {
    const api = panelApi("owner");
    const owner = fixture<Record<string, unknown>>("owner", "GET /me").body;
    api.on("GET /me", () => ({ ...owner, supportSession: { by: "Alex Admin", expiresAt: "2026-11-29T10:00:00+00:00" } }));
    await signIn(EMAIL.owner, "password");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    // The API refuses a change of the choices of the user in a support session.
    expect(screen.queryAllByRole("menuitemradio")).toEqual([]);
    expect(screen.getByText("A support session uses the theme and the language of the user. It cannot change them.")).toBeTruthy();
    expect(document.activeElement).toBe(screen.getByRole("menuitem", { name: "Sign out" }));
    expect(api.changes.filter((c) => c.method === "PATCH")).toEqual([]);
  });

  it("changes the language of the user at once and saves it", async () => {
    const api = await signedIn("owner");
    api.on("PATCH /me/interface", (body) => ({ theme: null, locale: null, ...(body as object) }));
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    // The brand has no language and the browser of the test is English: English is the default.
    const english = screen.getByRole("menuitemradio", { name: /^English/ });
    expect(english.getAttribute("aria-checked")).toBe("true");
    expect(english.textContent).toContain("(default)");

    fireEvent.click(screen.getByRole("menuitemradio", { name: /^Deutsch/ }));
    expect(api.changes.filter((c) => c.method === "PATCH").at(-1)?.body).toEqual({ locale: "de" });
    // The menu, the layout and the user menu change to German.
    await waitFor(() => expect(screen.getByRole("navigation", { name: "Hauptmenü" })).toBeTruthy());
    expect(screen.getByRole("link", { name: "Meine Websites" })).toBeTruthy();
    expect(screen.getByRole("menu", { name: "Benutzermenü" })).toBeTruthy();
    expect(screen.getByText("Sprache")).toBeTruthy();
    // Only the translated parts have the lang of German. The pages are still in English.
    expect(screen.getByRole("navigation", { name: "Hauptmenü" }).getAttribute("lang")).toBe("de");
    await waitFor(() => expect(localStorage.getItem("cloudfactory.locale")).toBe("de"));

    // The default removes the choice.
    fireEvent.click(screen.getByRole("menuitemradio", { name: /^English/ }));
    expect(api.changes.filter((c) => c.method === "PATCH").at(-1)?.body).toEqual({ locale: null });
    await waitFor(() => expect(screen.getByRole("link", { name: "My websites" })).toBeTruthy());
    expect(screen.getByRole("navigation", { name: "Main" }).getAttribute("lang")).toBe("en-GB");
  });

  it("translates the layout of the administrator, but not the names that come from the data", async () => {
    const api = panelApi("administrator");
    api.on("PATCH /me/interface", (body) => ({ theme: null, locale: null, ...(body as object) }));
    // A plugin gives the title of its page. This title is also a text of the menu.
    api.on("GET /plugin-pages", () => ({ data: [{ pluginId: "p1", pluginName: "Example", id: "settings", title: "Settings", url: "https://plugin.example/settings", origin: "https://plugin.example", roles: ["administrator"] }] }));
    await signIn(EMAIL.administrator, "password");
    render(<MemoryRouter initialEntries={["/servers"]}><App /></MemoryRouter>);
    openMenu();
    fireEvent.click(screen.getByRole("menuitemradio", { name: /^Deutsch/ }));
    await waitFor(() => expect(screen.getByRole("navigation", { name: "Hauptmenü" })).toBeTruthy());

    expect(screen.getByRole("link", { name: "Einstellungen" }).getAttribute("href")).toBe("/settings");
    expect(screen.getByRole("link", { name: "Settings" }).getAttribute("href")).toBe("/plugin/p1/settings");
    // The panel gives the name of the context of the whole platform, so it translates it.
    expect(screen.getByText("Alle Kunden")).toBeTruthy();
    // The pages of the administrator give their own placeholder to the search. It is translated.
    const search = screen.getByRole("button", { name: "Server, Images, Kunden und Aufträge suchen (Strg+K)" });
    expect(search.getAttribute("lang")).toBe("de");
    fireEvent.click(search);
    expect(screen.getByRole("combobox", { name: "Suche" }).getAttribute("lang")).toBe("de");
  });

  it("uses the default language of the brand of the user", async () => {
    const api = panelApi("owner");
    api.change<Record<string, Record<string, unknown>>>("/me", (me) => { me.brand.locale = "de"; });
    await signIn("owner@example.com", "password");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    await waitFor(() => expect(screen.getByRole("link", { name: "Einstellungen" })).toBeTruthy());
    // A text that the German catalogue does not have shows in English.
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("My websites");
  });

  it("signs the user out", async () => {
    await signedIn("owner");
    render(<MemoryRouter initialEntries={["/websites"]}><App /></MemoryRouter>);
    openMenu();
    fireEvent.click(screen.getByRole("menuitem", { name: "Sign out" }));
    await waitFor(() => expect(screen.getByRole("button", { name: "Sign in" })).toBeTruthy());
  });
});
