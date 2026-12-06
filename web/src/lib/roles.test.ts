import { describe, expect, it } from "vitest";
import type { Role } from "../api/types";
import { NAVIGATION, canOpen } from "./roles";

const ROLES: Role[] = ["administrator", "reseller", "owner"];

describe("canOpen", () => {
  it("lets each role open the pages of its own menu", () => {
    for (const role of ROLES) {
      for (const section of NAVIGATION[role]) {
        for (const item of section.items) {
          expect(canOpen(role, item.to), `${role} ${item.to}`).toBe(true);
        }
      }
    }
  });

  it("keeps the pages of the other consoles closed", () => {
    const open = (path: string) => ROLES.filter((role) => canOpen(role, path));
    expect(open("/overview")).toEqual(["administrator"]);
    expect(open("/servers/abc")).toEqual(["administrator"]);
    expect(open("/customers")).toEqual(["administrator", "reseller"]);
    expect(open("/plans")).toEqual(["administrator", "reseller"]);
    expect(open("/brand")).toEqual(["reseller"]);
    expect(open("/account")).toEqual(["reseller", "owner"]);
    expect(open("/websites/abc")).toEqual(ROLES);
    expect(open("/settings")).toEqual(ROLES);
    expect(open("/Servers")).toEqual(["administrator"]);
    expect(open("/%73ervers")).toEqual(["administrator"]);
  });
});

describe("canOpen with the scopes of the session", () => {
  it("opens a page only with the read or the write scope of its area", () => {
    expect(canOpen("administrator", "/servers", ["servers:read"])).toBe(true);
    expect(canOpen("administrator", "/servers/abc", ["servers:write"])).toBe(true);
    expect(canOpen("administrator", "/servers", ["websites:read"])).toBe(false);
    expect(canOpen("owner", "/email", ["websites:read", "websites:write"])).toBe(false);
    expect(canOpen("owner", "/websites/abc/files", ["websites:read"])).toBe(true);
  });

  it("opens a page with no area for each user of the console", () => {
    expect(canOpen("administrator", "/overview", [])).toBe(true);
    expect(canOpen("owner", "/settings", [])).toBe(true);
    expect(canOpen("owner", "/jobs", [])).toBe(true);
  });

  it("keeps the rule of the console before the scopes", () => {
    expect(canOpen("owner", "/servers", ["servers:read"])).toBe(false);
  });
});

describe("a member with a list of websites", () => {
  it("opens only the pages of websites", () => {
    expect(canOpen("owner", "/websites", undefined, true)).toBe(true);
    expect(canOpen("owner", "/websites/abc/files", undefined, true)).toBe(true);
    expect(canOpen("owner", "/settings/tokens", undefined, true)).toBe(true);
    expect(canOpen("owner", "/websites/new", undefined, true)).toBe(false);
    expect(canOpen("owner", "/dns", undefined, true)).toBe(false);
    expect(canOpen("owner", "/account", undefined, true)).toBe(false);
    expect(canOpen("owner", "/team", undefined, true)).toBe(false);
    expect(canOpen("owner", "/certificates", undefined, true)).toBe(false);
  });
});
