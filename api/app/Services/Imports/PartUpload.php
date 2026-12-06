<?php

namespace App\Services\Imports;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A file that a client sends to the panel in parts: the archive of an account import
 * (ImportController) and the dump of a database import (DatabaseDumpController). The client
 * sends the parts in order. "offset" is the number of bytes that the panel has. A part that the
 * client sends again after a connection error gets the answer 409 with the number of bytes
 * that the panel has, and the client continues from there.
 */
final class PartUpload
{
    /** The largest part of an upload. A PHP server accepts it with its usual settings. */
    public const CHUNK_BYTES = 4 * 1024 ** 2;

    /**
     * The offset of the part in the query of the request.
     *
     * @throws ValidationException
     */
    public static function offset(Request $request): int
    {
        $offset = filter_var($request->query('offset'), FILTER_VALIDATE_INT);
        if ($offset === false || $offset < 0) {
            throw ValidationException::withMessages(['offset' => 'Give the offset of the part.']);
        }

        return $offset;
    }

    /**
     * Writes one part at the end of the file. $row is the record of the upload, locked for the
     * transaction. It has "received_bytes" and "size_bytes", and the method adds the size of
     * the part to "received_bytes". Gives the answer 409 when the offset is not the number of
     * bytes that the panel has, else null.
     *
     * @param  string  $field  the field of the error of a part with a wrong size
     *
     * @throws ValidationException
     */
    public static function write(Request $request, int $offset, Model $row, string $file, string $field): ?JsonResponse
    {
        if ($offset !== $row->received_bytes) {
            return response()->json(['message' => "The panel has {$row->received_bytes} bytes of the file. Send the part from that offset.", 'receivedBytes' => $row->received_bytes], 409);
        }
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        $in = $request->getContent(true);
        $out = fopen($file, $offset === 0 ? 'wb' : 'ab');
        $written = stream_copy_to_stream($in, $out, self::CHUNK_BYTES + 1);
        fclose($out);
        if ($written === false || $written === 0 || $written > self::CHUNK_BYTES || $row->received_bytes + $written > $row->size_bytes) {
            // The file goes back to the size before this part.
            $h = fopen($file, 'rb+');
            ftruncate($h, $row->received_bytes);
            fclose($h);
            throw ValidationException::withMessages([$field => 'Send a part of 1 byte to '.(self::CHUNK_BYTES / 1024 ** 2).' MiB, and no more than the size of the file.']);
        }
        $row->update(['received_bytes' => $row->received_bytes + $written]);

        return null;
    }
}
