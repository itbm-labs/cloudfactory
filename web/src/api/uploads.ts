// The upload of a large file to the panel in parts: the archive of an account import
// (imports.ts) and the dump file of a database import (database-dumps.ts). Each part is a PUT
// request with the offset of the part. The panel keeps a part only at the end of the file that
// it has, and answers 409 with the number of bytes that it has.

import * as live from "./live";
import { ApiError } from "./store";

/** The largest part of an upload. The panel accepts it with the usual settings of PHP. */
export const CHUNK_BYTES = 4 * 1024 ** 2;

const pause = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * Sends the file in parts to the route of the parts, from the number of bytes that the panel
 * has. A part that failed goes again up to 3 times. When the panel has a different number of
 * bytes, for example after a connection error, the upload continues from that number.
 */
export async function uploadParts(route: string, file: Blob, from: number, onProgress: (received: number) => void, stopped: () => boolean = () => false): Promise<void> {
  let offset = from;
  let tries = 0;
  let conflicts = 0;
  while (offset < file.size && !stopped()) {
    try {
      const r = await live.sendBytes<{ receivedBytes: number }>("PUT", `${route}?offset=${offset}`, file.slice(offset, offset + CHUNK_BYTES));
      offset = r.receivedBytes;
      tries = 0;
      conflicts = 0;
    } catch (e) {
      const received = e instanceof live.LiveError ? (e.body as { receivedBytes?: unknown } | undefined)?.receivedBytes : undefined;
      if (e instanceof live.LiveError && e.status === 409 && typeof received === "number" && Number.isFinite(received) && received >= 0 && received <= file.size) {
        if (received === offset || ++conflicts > 5) {
          throw new ApiError(e.message, e.fields, e.status);
        }
        offset = received;
        await pause(250 * conflicts);
      } else if (e instanceof live.LiveError && e.status !== 0 && e.status < 500) {
        throw new ApiError(e.message, e.fields, e.status);
      } else if (++tries > 3) {
        throw e instanceof live.LiveError ? new ApiError(e.message, e.fields, e.status) : e;
      } else {
        await pause(1000 * tries);
      }
    }
    onProgress(offset);
  }
}
