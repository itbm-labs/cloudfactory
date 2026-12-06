// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../../App";
import { iniRange, parsePhpIni, type PhpIniSetting } from "../../api/php";
import { apiJob, fixture, reset, signedIn, website } from "../../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

const settings = fixture<{ data: PhpIniSetting[] }>("owner", "GET /php-ini-settings").body.data;
const setting = (key: string) => settings.find((s) => s.key === key)!;

describe("the php.ini editor", () => {
  it("reads the lines of the editor and finds the lines with an error", () => {
    const parsed = parsePhpIni("; A comment\nmemory_limit = 256M\n\ndate.timezone = \"Europe/London\"\nmax_execution_time\nmemory_limit = 512M\n= 5");
    expect(parsed.values).toEqual({ memory_limit: "256M", "date.timezone": "Europe/London" });
    expect(parsed.lines).toEqual({ memory_limit: 2, "date.timezone": 4 });
    expect(parsed.errors.map((e) => e.line)).toEqual([5, 6, 7]);
    expect(parsed.errors[1].message).toBe("memory_limit is also on line 2. Remove one of the two lines.");
  });

  it("reads a key with the name of an Object property as a usual key", () => {
    const parsed = parsePhpIni("constructor = 1\ntoString = 2");
    expect(parsed.errors).toEqual([]);
    expect(parsed.lines).toEqual({ constructor: 1, toString: 2 });
  });

  it("gives the range of each setting for the memory of the website", () => {
    const gib = 1024 ** 3;
    expect(iniRange(setting("memory_limit"), gib)).toBe("16M to 1G");
    expect(iniRange(setting("opcache.memory_consumption"), gib)).toBe("8 to 1024 megabytes");
    expect(iniRange(setting("upload_max_filesize"), gib)).toBe("1 to 16G");
    expect(iniRange(setting("max_execution_time"), gib)).toBe("1 to 3600 seconds");
    expect(iniRange(setting("display_errors"), gib)).toBe("On or Off");
  });

  it("lists the settings, adds a setting and sends the values", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    api.on("PUT /websites/*/runtime", () => [202, { website: null, job: apiJob({ state: "running", action: "SetRuntime" }) }]);
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    const editor = await screen.findByLabelText("php.ini values") as HTMLTextAreaElement;
    expect(editor.value).toBe("memory_limit = 256M\nupload_max_filesize = 64M");

    const list = await screen.findByRole("list", { name: "Settings" });
    expect(within(list).getAllByRole("listitem")).toHaveLength(settings.length);
    expect(within(list).getByRole("button", { name: "Add memory_limit" })).toHaveProperty("disabled", true);
    expect(within(list).getByText("16M to 2G")).toBeTruthy();
    fireEvent.click(within(list).getByRole("button", { name: "Add max_execution_time" }));
    expect(editor.value).toBe("memory_limit = 256M\nupload_max_filesize = 64M\nmax_execution_time = 60");

    fireEvent.click(screen.getByRole("button", { name: "Save php.ini" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PUT")).toBe(true));
    expect(api.changes.find((c) => c.method === "PUT")!.body).toEqual({ phpIni: { memory_limit: "256M", upload_max_filesize: "64M", max_execution_time: "60" } });
  });

  it("shows the error of the API next to its line", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    api.on("PUT /websites/*/runtime", () => [422, {
      message: "The value is more than the memory limit of the website (2G). (and 1 more error)",
      errors: { "phpIni.memory_limit": ["The value is more than the memory limit of the website (2G)."], "phpIni.auto_prepend_file": ["You cannot set auto_prepend_file."] },
    }]);
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    const editor = await screen.findByLabelText("php.ini values");
    fireEvent.change(editor, { target: { value: "auto_prepend_file = /tmp/x.php\nmemory_limit = 8G" } });
    fireEvent.click(screen.getByRole("button", { name: "Save php.ini" }));

    const errors = await screen.findByRole("list", { name: "Errors" });
    expect(within(errors).getAllByRole("listitem").map((li) => li.textContent)).toEqual([
      "Line 1: You cannot set auto_prepend_file.",
      "Line 2: The value is more than the memory limit of the website (2G).",
    ]);
    expect(screen.getByText("2 lines have an error.")).toBeTruthy();
    // The list shows each message, so the banner does not repeat them.
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it("removes the errors of the API when the text changes", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    api.on("PUT /websites/*/runtime", () => [422, {
      message: "You cannot set auto_prepend_file.",
      errors: { "phpIni.auto_prepend_file": ["You cannot set auto_prepend_file."], "phpIni.precision": ["You cannot set precision."] },
    }]);
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    const editor = await screen.findByLabelText("php.ini values");
    fireEvent.change(editor, { target: { value: "auto_prepend_file = /tmp/x.php" } });
    fireEvent.click(screen.getByRole("button", { name: "Save php.ini" }));

    const errors = await screen.findByRole("list", { name: "Errors" });
    // An error of a key that is not in the text has the key in place of the line.
    expect(within(errors).getAllByRole("listitem").map((li) => li.textContent)).toEqual([
      "precision: You cannot set precision.",
      "Line 1: You cannot set auto_prepend_file.",
    ]);
    expect(editor.getAttribute("aria-describedby")).toContain(errors.parentElement!.id);
    fireEvent.change(editor, { target: { value: "memory_limit = 256M" } });
    expect(screen.queryByRole("list", { name: "Errors" })).toBeNull();
  });

  it("shows a retry when the list of settings does not load", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    let fail = true;
    api.on("GET /php-ini-settings", () => (fail ? [500, { message: "Server error" }] : { data: settings }));
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    expect(await screen.findByText(/The list of settings did not load/)).toBeTruthy();
    fail = false;
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByRole("list", { name: "Settings" })).toBeTruthy();
  });

  it("does not send a text with a line that is not key = value", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    const editor = await screen.findByLabelText("php.ini values");
    fireEvent.change(editor, { target: { value: "memory_limit 256M" } });
    fireEvent.click(screen.getByRole("button", { name: "Save php.ini" }));

    expect(await screen.findByText("Line 1: Write the setting as key = value, for example memory_limit = 256M.")).toBeTruthy();
    expect(api.changes.some((c) => c.method === "PUT")).toBe(false);
  });

  it("saves the extensions apart from the php.ini values", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    api.on("PUT /websites/*/runtime", () => [202, { website: null, job: apiJob({ state: "running", action: "SetRuntime" }) }]);
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);
    await screen.findByText("PHP extensions");
    fireEvent.click(screen.getByRole("button", { name: "Save extensions" }));
    await waitFor(() => expect(api.changes.some((c) => c.method === "PUT")).toBe(true));
    expect(Object.keys(api.changes.find((c) => c.method === "PUT")!.body as object)).toEqual(["extensions"]);
  });
});
