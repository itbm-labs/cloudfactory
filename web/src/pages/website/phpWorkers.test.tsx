// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../../App";
import { apiJob, reset, signedIn, website } from "../../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

describe("the PHP workers of a website", () => {
  it("shows the limit of the plan and sends a smaller number", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    api.on("PUT /websites/*/runtime", () => [202, { website: null, job: apiJob({ state: "running", action: "SetRuntime" }) }]);
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);

    const card = (await screen.findByRole("heading", { name: "PHP workers" })).closest("section")!;
    expect(within(card).getByText(/plan permits 10\./)).toBeTruthy();
    const input = within(card).getByLabelText("Number of PHP workers") as HTMLInputElement;
    expect(input.value).toBe("");
    const save = within(card).getByRole("button", { name: "Save PHP workers" }) as HTMLButtonElement;
    expect(save.disabled).toBe(true);

    fireEvent.change(input, { target: { value: "4" } });
    fireEvent.click(save);
    await waitFor(() => expect(api.changes.some((c) => c.method === "PUT")).toBe(true));
    expect(api.changes.find((c) => c.method === "PUT")!.body).toEqual({ phpWorkers: 4 });
  });

  it("shows the error of the API next to the field", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    api.on("PUT /websites/*/runtime", () => [422, { message: "The Business plan permits at most 10 PHP workers.", errors: { phpWorkers: ["The Business plan permits at most 10 PHP workers."] } }]);
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);

    const card = (await screen.findByRole("heading", { name: "PHP workers" })).closest("section")!;
    fireEvent.change(within(card).getByLabelText("Number of PHP workers"), { target: { value: "11" } });
    fireEvent.click(within(card).getByRole("button", { name: "Save PHP workers" }));
    expect(await within(card).findByText("The Business plan permits at most 10 PHP workers.")).toBeTruthy();
    // The field shows the message, so the banner does not repeat it.
    expect(within(card).queryByRole("alert")).toBeNull();
  });

  it("refuses text that is not a whole number and sends nothing", async () => {
    const api = await signedIn("owner");
    const site = website("shop.acme.example.com");
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);

    const card = (await screen.findByRole("heading", { name: "PHP workers" })).closest("section")!;
    const input = within(card).getByLabelText("Number of PHP workers");
    const save = within(card).getByRole("button", { name: "Save PHP workers" }) as HTMLButtonElement;
    for (const text of ["abc", "4e", "0", "2.5", "-3"]) {
      fireEvent.change(input, { target: { value: text } });
      expect(within(card).getByText("Enter a whole number from 1 to 10, or leave the field empty.")).toBeTruthy();
      expect(save.disabled).toBe(true);
    }
    fireEvent.submit(save.closest("form")!);
    expect(api.changes.some((c) => c.method === "PUT")).toBe(false);
  });

  it("uses the limit that the API gives for the plan of the website", async () => {
    await signedIn("owner");
    const site = website("shop.acme.example.com");
    site.runtime.phpWorkersLimit = 4;
    site.planId = "plan-that-the-owner-cannot-read";
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);

    const card = (await screen.findByRole("heading", { name: "PHP workers" })).closest("section")!;
    expect(within(card).getByText(/The website plan permits 4\./)).toBeTruthy();
    expect(within(card).getByText("4", { selector: "strong" })).toBeTruthy();
  });

  it("does not show the PHP workers of a background worker", async () => {
    await signedIn("owner");
    const site = website("queue-00b1.internal");
    render(<MemoryRouter initialEntries={[`/websites/${site.id}/runtime`]}><App /></MemoryRouter>);

    await screen.findByRole("heading", { name: "PHP extensions" });
    expect(screen.queryByRole("heading", { name: "PHP workers" })).toBeNull();
  });
});
