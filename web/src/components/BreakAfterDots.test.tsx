// @vitest-environment jsdom
import { cleanup, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it } from "vitest";
import css from "../styles/app.css?raw";
import { BreakAfterDots } from "./BreakAfterDots";

afterEach(cleanup);

/** The text of the name, with "|" at each place where the line can break. */
function breaks(name: string): string {
  const { container } = render(<p><BreakAfterDots name={name} /></p>);
  return [...container.firstChild!.childNodes].map((n) => (n.nodeName === "WBR" ? "|" : n.textContent)).join("");
}

describe("a name that breaks after a dot", () => {
  it("can break only after each dot", () => {
    expect(breaks("dashboard.acme.example.com")).toBe("dashboard.|acme.|example.|com");
    expect(breaks("localhost")).toBe("localhost");
    expect(breaks("trailing.")).toBe("trailing.|");
  });

  it("keeps the text and the accessible name of the name", () => {
    render(<h1><BreakAfterDots name="dashboard.acme.example.com" /></h1>);
    expect(screen.getByRole("heading", { name: "dashboard.acme.example.com" }).textContent).toBe("dashboard.acme.example.com");
    expect(screen.getByText("dashboard.acme.example.com")).toBeTruthy();
  });

  it("does not break in a word of the website cards and of the title of a website", () => {
    // "anywhere" breaks a name in the middle of a word. "break-word" breaks a part only when the
    // part is wider than the line, so the page does not get wider than the screen.
    for (const selector of [".site-cards li > a > span:first-child", ".detail-title h1"]) {
      const rule = css.slice(css.indexOf(`${selector} {`), css.indexOf("}", css.indexOf(`${selector} {`)));
      expect(rule, selector).toContain("min-width: 0;");
      expect(rule, selector).toContain("overflow-wrap: break-word;");
    }
  });
});
