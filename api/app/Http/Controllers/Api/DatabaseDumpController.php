<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\Database;
use App\Models\DatabaseDump;
use App\Models\Website;
use App\Services\Audit;
use App\Services\DatabaseDumps;
use App\Services\Exports\AccountExports;
use App\Services\Imports\PartUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * The dumps of a database (docs/databases.md). A user exports a MariaDB, PostgreSQL or pack
 * database as a dump file and downloads it, or sends a dump file in parts and imports it into
 * a MariaDB or PostgreSQL database. App\Services\DatabaseDumps does the work.
 *
 * A dump has all the data of the database, so a download link needs the scope
 * databases:write, as Adminer does.
 */
class DatabaseDumpController extends Controller
{
    use Concerns;

    public function __construct(private DatabaseDumps $dumps) {}

    /** The recent dumps of a database, newest first. */
    public function index(Request $request, string $websiteId, string $databaseId): JsonResponse
    {
        [, $database] = $this->find($request, $websiteId, $databaseId);
        $dumps = DatabaseDump::with(['creator', 'job'])->where('database_id', $database->id)->latest()->orderByDesc('id')->limit(20)->get();

        return response()->json(['data' => self::presentAll($request, $dumps)]);
    }

    /** Starts an export. */
    public function store(Request $request, string $websiteId, string $databaseId): JsonResponse
    {
        [$website, $database] = $this->find($request, $websiteId, $databaseId);
        $dump = $this->dumps->export($database, $request->user());
        Audit::record($request, 'Exported database', "{$website->name} {$database->name}", $website->customer_id);
        $dump->load(['creator', 'job']);

        return response()->json(['dump' => self::presentAll($request, collect([$dump]))[0], 'job' => new JobResource($dump->job)], 202);
    }

    /**
     * Gives a link that downloads the file of an export. The link has a signature and is valid
     * for some minutes (exports.link_minutes in the settings), so that the browser can
     * download a large file with no token.
     */
    public function downloadLink(Request $request, string $websiteId, string $databaseId, string $dumpId): JsonResponse
    {
        [$website, $database] = $this->find($request, $websiteId, $databaseId);
        $dump = DatabaseDump::where('database_id', $database->id)->findOrFail($dumpId);
        abort_if($dump->direction !== DatabaseDump::EXPORT || $dump->status !== DatabaseDump::READY, 409, 'The file of this dump is not ready.');
        $expires = now()->addMinutes(max(1, (int) config('cloudfactory.exports.link_minutes', 10)));
        Audit::record($request, 'Downloaded database dump', "{$website->name} {$database->name}", $website->customer_id);

        return response()->json([
            'url' => URL::temporarySignedRoute('database-dump-download', $expires, ['id' => $dump->id], absolute: false),
            'fileName' => $dump->file_name,
            'sizeBytes' => $dump->size_bytes,
            'sha256' => $dump->sha256,
            'expiresAt' => $expires->toIso8601String(),
        ]);
    }

    /**
     * The download of the file of an export with a link from downloadLink. The signature is
     * the only credential. A request with a range continues a download that stopped.
     */
    public function download(string $id): BinaryFileResponse
    {
        $dump = DatabaseDump::findOrFail($id);
        $file = DatabaseDumps::file($dump);
        abort_if($dump->direction !== DatabaseDump::EXPORT || $dump->status !== DatabaseDump::READY || ! is_file($file), 410, 'The file of this dump is not available.');

        return response()->file($file, [
            'Content-Type' => 'application/gzip',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $dump->file_name),
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Removes a dump and its file. A dump whose job runs stays. */
    public function destroy(Request $request, string $websiteId, string $databaseId, string $dumpId): JsonResponse
    {
        [$website, $database] = $this->find($request, $websiteId, $databaseId);
        $dump = DatabaseDump::where('database_id', $database->id)->findOrFail($dumpId);
        abort_if($dump->status === DatabaseDump::RUNNING, 409, 'Wait until the job of this dump is complete, then remove it.');
        DatabaseDumps::remove($dump);
        Audit::record($request, 'Removed database dump', "{$website->name} {$database->name} ({$dump->file_name})", $website->customer_id);

        return response()->json(null, 204);
    }

    /** Makes an import: the name and the size of a dump file. The client then sends the file in parts. */
    public function storeImport(Request $request, string $websiteId, string $databaseId): JsonResponse
    {
        [$website, $database] = $this->find($request, $websiteId, $databaseId);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension before you import a dump.');
        $data = $request->validate([
            'fileName' => ['required', 'string', 'max:255', 'regex:/^[^\/\\\\\x00-\x1f]+$/'],
            'sizeBytes' => ['required', 'integer', 'min:1', 'max:'.DatabaseDumps::maxBytes()],
            'replace' => ['required', 'boolean'],
        ], [
            'sizeBytes.max' => 'The dump is larger than the limit of the panel ('.round(DatabaseDumps::maxBytes() / 1024 ** 3, 1).' GiB).',
            'replace.required' => 'Select "Replace" or "Add".',
        ]);
        $dump = DatabaseDumps::createImport($database, $request->user(), $data['fileName'], (int) $data['sizeBytes'], (bool) $data['replace']);
        Audit::record($request, 'Started database import', "{$website->name} {$database->name} ({$dump->file_name})", $website->customer_id);
        $dump->load('creator');

        return response()->json(['dump' => self::presentAll($request, collect([$dump]))[0]], 201);
    }

    /**
     * One part of the file of an import. "offset" is the number of bytes that the panel has:
     * the client sends the parts in order (PartUpload). Each part moves the expiry of the
     * import (DatabaseDumps::openUntil).
     */
    public function upload(Request $request, string $websiteId, string $databaseId, string $dumpId): JsonResponse
    {
        [, $database] = $this->find($request, $websiteId, $databaseId);
        $dump = DatabaseDump::where('database_id', $database->id)->where('direction', DatabaseDump::IMPORT)->findOrFail($dumpId);
        abort_if($dump->status !== DatabaseDump::UPLOADING, 409, 'This import does not wait for a file.');
        $offset = PartUpload::offset($request);
        abort_if(AccountExports::freeBytes() - PartUpload::CHUNK_BYTES < AccountExports::reserveBytes(), 507, 'The panel does not have enough free disk space for the dump. An administrator must make space on the disk of the panel.');

        return DB::transaction(function () use ($request, $dump, $offset) {
            $row = DatabaseDump::lockForUpdate()->findOrFail($dump->id);
            abort_if($row->status !== DatabaseDump::UPLOADING, 409, 'This import does not wait for a file.');
            $conflict = PartUpload::write($request, $offset, $row, DatabaseDumps::file($row), 'file');
            if ($conflict) {
                return $conflict;
            }
            // The import expires one day after its last part.
            $row->update(['expires_at' => DatabaseDumps::openUntil()]);
            if ($row->received_bytes === $row->size_bytes) {
                $row->update(['status' => DatabaseDump::UPLOADED]);
            }

            return response()->json(['receivedBytes' => $row->received_bytes, 'status' => $row->status]);
        });
    }

    /** Starts the import of an uploaded dump: "replace" empties the database first. */
    public function start(Request $request, string $websiteId, string $databaseId, string $dumpId): JsonResponse
    {
        [$website, $database] = $this->find($request, $websiteId, $databaseId);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension before you import a dump.');
        $dump = DatabaseDump::where('database_id', $database->id)->where('direction', DatabaseDump::IMPORT)->findOrFail($dumpId);
        $data = $request->validate(['replace' => ['required', 'boolean']], ['replace.required' => 'Select "Replace" or "Add".']);
        $job = $this->dumps->startImport($database, $dump, (bool) $data['replace']);
        Audit::record($request, $data['replace'] ? 'Replaced database from dump' : 'Imported dump into database', "{$website->name} {$database->name} ({$dump->file_name})", $website->customer_id);
        $dump->refresh()->load('creator');

        return response()->json(['dump' => self::presentAll($request, collect([$dump]))[0], 'job' => new JobResource($job)], 202);
    }

    /**
     * The website and the database of a request. The team roles limit the websites
     * (findWebsite).
     *
     * @return array{0: Website, 1: Database}
     */
    private function find(Request $request, string $websiteId, string $databaseId): array
    {
        $website = $this->findWebsite($request, $websiteId);
        $database = $website->databases()->with('databaseServer.server')->findOrFail($databaseId);
        $database->setRelation('website', $website);

        return [$website, $database];
    }

    /**
     * @param  iterable<DatabaseDump>  $dumps
     * @return list<array<string, mixed>>
     */
    private static function presentAll(Request $request, $dumps): array
    {
        $dumps = collect($dumps);
        // Audit finding S9: a customer does not see the name of the staff member who made a dump.
        $hidden = Audit::hiddenActors($dumps->map(fn (DatabaseDump $d) => (object) ['id' => $d->id, 'user_id' => $d->created_by]), $request->user()->visibleCustomerIds());

        return $dumps->map(fn (DatabaseDump $d) => self::present($request, $d, $hidden[$d->id] ?? null))->values()->all();
    }

    /** @return array<string, mixed> */
    private static function present(Request $request, DatabaseDump $d, ?string $hiddenActor = null): array
    {
        return [
            'id' => $d->id,
            'databaseId' => $d->database_id,
            'direction' => $d->direction,
            'status' => $d->status,
            'fileName' => $d->file_name,
            // The size of the file: of an export when it is ready, of an import from the start.
            'sizeBytes' => $d->direction === DatabaseDump::IMPORT || $d->status === DatabaseDump::READY ? $d->size_bytes : null,
            'receivedBytes' => $d->received_bytes,
            // Import only: true for "Replace", false for "Add", null before the start.
            'replace' => $d->replace,
            'jobId' => $d->job_id,
            // Audit finding S9: the record has the error for a user who is not an administrator
            // (DatabaseDumps::jobFinished). An administrator sees the full error of the job.
            'error' => $d->status === DatabaseDump::FAILED && $d->job?->error !== null ? JobResource::errorFor($request, $d->job) : $d->error,
            'createdBy' => $hiddenActor ?? $d->creator?->name,
            'createdAt' => $d->created_at?->toIso8601String(),
            // The panel removes the file at this time.
            'expiresAt' => $d->expires_at?->toIso8601String(),
        ];
    }
}
