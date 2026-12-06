<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\DatabaseDumps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The file of a database dump (docs/databases.md), for the agent of the job of the dump. The
 * agent sends the file of an export in pieces, as the parts of an account export. The agent
 * downloads the file of an import.
 */
class DatabaseDumpFileController extends Controller
{
    /** One piece of the file of an export. The panel keeps it only at offset 0 or at the end of the file. */
    public function upload(Request $request, string $id): JsonResponse
    {
        /** @var Server $server */
        $server = $request->attributes->get('server');
        $data = $request->validate(['offset' => ['required', 'integer', 'min:0']]);
        $size = DatabaseDumps::receive($server, $id, (int) $data['offset'], $request->getContent(true));

        return response()->json(['sizeBytes' => $size]);
    }

    /** The file of an import, for a server with the open job of the import. */
    public function download(Request $request, string $id): BinaryFileResponse
    {
        /** @var Server $server */
        $server = $request->attributes->get('server');
        $file = DatabaseDumps::fileFor($server, $id);
        abort_if($file === null, 404);

        return response()->file($file, ['Content-Type' => 'application/octet-stream']);
    }
}
