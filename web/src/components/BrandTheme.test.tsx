// @vitest-environment jsdom
import { cleanup, render, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { BRAND_THEME_KEY, THEME_KEY } from "../lib/theme";
import { panelApi, reset } from "../test/panelApi";
import { brandColours } from "./Brand";

afterEach(() => {
  cleanup();
  reset();
  localStorage.clear();
  document.documentElement.removeAttribute("style");
  document.documentElement.removeAttribute("data-theme");
});

// The panel reads the brand of the sign-in page one time, so this file has one test.
describe("the theme of the sign-in page", () => {
  it("is the default theme of the brand of the domain, and the browser keeps a copy of it", async () => {
    const api = panelApi("owner");
    api.on("GET /brand", () => ({ name: "Northwind Hosting", colour: "#0f766e", logo: null, supportEmail: null, builtIn: false, theme: "dark", locale: null }));
    render(<MemoryRouter initialEntries={["/login"]}><App /></MemoryRouter>);
    await waitFor(() => expect(document.documentElement.dataset.theme).toBe("dark"));
    expect(document.documentElement.style.getPropertyValue("--primary")).toBe(brandColours("#0f766e", "dark")["--primary"]);
    expect(localStorage.getItem(BRAND_THEME_KEY)).toBe("dark");
    // No user signed in: the panel keeps no choice of a user.
    expect(localStorage.getItem(THEME_KEY)).toBeNull();
  });
});
