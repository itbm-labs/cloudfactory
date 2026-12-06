// IP addresses and ranges in CIDR form, for the hints of the forms. The API checks the values.

/** The bits of an IPv4 or an IPv6 address, or null when the text is not an address. */
function addressBits(text: string): { bits: bigint; size: 32 | 128 } | null {
  if (/^\d{1,3}(\.\d{1,3}){3}$/.test(text)) {
    const parts = text.split(".").map(Number);
    if (parts.some((p) => p > 255)) return null;
    return { bits: parts.reduce((a, p) => (a << 8n) | BigInt(p), 0n), size: 32 };
  }
  let t = text.toLowerCase();
  if (!t.includes(":")) return null;
  // An IPv6 address can end with an IPv4 address, for example ::ffff:192.0.2.1.
  const end = /^(.*:)(\d{1,3}(?:\.\d{1,3}){3})$/.exec(t);
  if (end) {
    const v4 = addressBits(end[2]);
    if (!v4) return null;
    t = `${end[1]}${(v4.bits >> 16n).toString(16)}:${(v4.bits & 0xffffn).toString(16)}`;
  }
  const halves = t.split("::");
  if (halves.length > 2) return null;
  const head = halves[0] ? halves[0].split(":") : [];
  const tail = halves.length === 2 && halves[1] ? halves[1].split(":") : [];
  const missing = 8 - head.length - tail.length;
  if (halves.length === 1 ? missing !== 0 : missing < 1) return null;
  const groups = [...head, ...Array<string>(halves.length === 2 ? missing : 0).fill("0"), ...tail];
  if (groups.some((g) => !/^[0-9a-f]{1,4}$/.test(g))) return null;
  return { bits: groups.reduce((a, g) => (a << 16n) | BigInt(parseInt(g, 16)), 0n), size: 128 };
}

/** True when the list has the address, or a range in the list has it, for example 203.0.113.0/24. */
export function addressInList(list: string[], address: string): boolean {
  const ip = addressBits(address);
  if (!ip) return list.includes(address);
  return list.some((value) => {
    const [network, prefix, more] = value.split("/");
    const net = addressBits(network);
    if (!net || net.size !== ip.size || more !== undefined) return false;
    if (prefix !== undefined && !/^\d{1,3}$/.test(prefix)) return false;
    const length = prefix === undefined ? net.size : Number(prefix);
    if (length > net.size) return false;
    const shift = BigInt(net.size - length);
    return net.bits >> shift === ip.bits >> shift;
  });
}
