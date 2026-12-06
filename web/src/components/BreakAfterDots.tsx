import { Fragment } from "react";

/**
 * A name with dots, for example the domain of a website. On a narrow screen, the name breaks
 * only after a dot (<wbr>), not in the middle of a word. Use it with the CSS
 * "overflow-wrap: break-word", which breaks a part only when the part alone is wider than the
 * line.
 */
export function BreakAfterDots({ name }: { name: string }) {
  const parts = name.split(".");
  return (
    <>
      {parts.map((part, i) => (i === parts.length - 1 ? <Fragment key={i}>{part}</Fragment> : <Fragment key={i}>{part}.<wbr /></Fragment>))}
    </>
  );
}
