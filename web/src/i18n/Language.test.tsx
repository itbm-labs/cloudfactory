// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { panelApi, reset } from "../test/panelApi";
import { SOURCE, setLanguage } from "./index";
import { LANGUAGE_KEY } from "./Language";

afterEach(async () => {
  cleanup();
  reset();
  await setLanguage(SOURCE);
  localStorage.clear();
});

// The panel reads the brand of the sign-in page one time, so this file has one test.
describe("the language of the sign-in page", () => {
  it("is the default language of the brand of the domain", async () => {
    const api = panelApi("owner");
    api.on("GET /brand", () => ({ name: "Northwind Hosting", colour: "#0f766e", logo: null, supportEmail: null, builtIn: false, theme: "system", locale: "de" }));
    api.on("POST /auth/login", () => [422, { message: "x", errors: { totp: ["Type the code from your authenticator app."] } }]);
    render(<MemoryRouter initialEntries={["/login"]}><App /></MemoryRouter>);
    await waitFor(() => expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("Anmelden"));
    expect(screen.getByRole("main").getAttribute("lang")).toBe("de");
    // No user signed in: the browser keeps no copy of the language.
    expect(localStorage.getItem(LANGUAGE_KEY)).toBeNull();

    // A text with a tag keeps the tag in the translation.
    fireEvent.change(screen.getByLabelText("E-Mail"), { target: { value: "owner@example.com" } });
    fireEvent.change(screen.getByLabelText("Passwort"), { target: { value: "password" } });
    fireEvent.click(screen.getByRole("button", { name: "Anmelden" }));
    await waitFor(() => expect(screen.getByLabelText("6-stelliger Code")).toBeTruthy());
    expect(screen.getByText(/Das Passwort ist richtig/).querySelector("strong")?.textContent).toBe("owner@example.com");
  });
});
