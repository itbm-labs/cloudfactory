import { describe, expect, it } from "vitest";
import { addressInList } from "./ip";

describe("addressInList", () => {
  it("finds an IPv4 address in the list or in a range", () => {
    expect(addressInList(["192.0.2.10"], "192.0.2.10")).toBe(true);
    expect(addressInList(["203.0.113.0/24"], "203.0.113.77")).toBe(true);
    expect(addressInList(["203.0.113.0/24"], "203.0.114.1")).toBe(false);
    expect(addressInList(["0.0.0.0/0"], "198.51.100.1")).toBe(true);
    expect(addressInList(["192.0.2.10/32"], "192.0.2.11")).toBe(false);
  });

  it("finds an IPv6 address in the list or in a range", () => {
    expect(addressInList(["2001:db8::/32"], "2001:db8:1234::1")).toBe(true);
    expect(addressInList(["2001:db8::/32"], "2001:db9::1")).toBe(false);
    expect(addressInList(["2001:DB8:0:0:0:0:0:1"], "2001:db8::1")).toBe(true);
    expect(addressInList(["::ffff:192.0.2.0/120"], "::ffff:192.0.2.9")).toBe(true);
  });

  it("does not mix IPv4 and IPv6, and ignores values that are not addresses", () => {
    expect(addressInList(["::/0"], "192.0.2.1")).toBe(false);
    expect(addressInList(["192.0.2.0/33", "192.0.2.0/x", "192.0.2.0/24/1", "300.0.2.0/24", "1::2::3"], "192.0.2.1")).toBe(false);
    expect(addressInList(["unknown"], "unknown")).toBe(true);
  });
});
