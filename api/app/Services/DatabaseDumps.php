<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\DatabaseDump;
use App\Models\Server;
use App\Models\User;
use App\Services\Exports\AccountExports;
use App\Services\Imports\Runner;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The dumps of a database (docs/databases.md): an export that the users download, and the
 * import of a dump file into the database.
 *
 * Export:
 *  1. A user starts an export. The panel sends ExportDatabase to the server of the database
 *     server.
 *  2. The agent makes the dump, compresses it with gzip and sends it to
 *     PUT /api/agent/v1/database-dumps/{id}/file in pieces (receive), as the parts of an
 *     account export.
 *  3. The result of the job has the size and the SHA-256 hash of the file (jobFinished). The
 *     users download the file with a short link until it expires.
 *
 * Import:
 *  1. A user gives the name and the size of a dump file and selects "Replace" or "Add". Then
 *     the user sends the file in parts (PartUpload).
 *  2. The user starts the import with "Replace" or "Add". The panel sends ImportDatabase with
 *     the ID of the dump. The agent downloads the file from
 *     GET /api/agent/v1/database-dumps/{id}/file, and loads it as a user of the database.
 *  3. The panel removes the file when the job ends.
 *
 * The panel keeps the files in the directory of the account exports, with the same reserve of
 * free disk space and the same number of days. An upload has the size limit of the upload of
 * an account import. A database has one import that did not start. It expires when it gets no
 * part for one day (openUntil), as an upload of an account import (PruneImports).
 */
class DatabaseDumps
{
    /** The directory of the dumps in the directory of the account exports. */
    public const DIRECTORY = 'database-dumps';

    /**
     * The engines of an import. The agent loads the dump as a user that can use only the one
     * database. The restore of a database pack replaces all data as the administrator of the
     * engine, so an import into a pack engine is not possible.
     */
    public const IMPORT_ENGINES = Database::SQL_ENGINES;

    public function __construct(private JobDispatcher $jobs) {}

    /**
     * Refuses an engine that has no dumps: Valkey, and for an import also the pack engines.
     *
     * @throws ValidationException
     */
    public static function refuseEngine(Database $database, string $direction): void
    {
        $label = DatabaseEngines::label($database->engine);
        if ($database->engine === Database::VALKEY) {
            throw ValidationException::withMessages(['database' => 'A Valkey database has no dump. Valkey keeps a cache, and a backup does not have its data either.']);
        }
        if ($direction === DatabaseDump::IMPORT && ! in_array($database->engine, self::IMPORT_ENGINES, true)) {
            throw ValidationException::withMessages(['database' => "The panel cannot import a dump into a {$label} database. Only MariaDB and PostgreSQL databases have imports. Load the dump with the tools of {$label}."]);
        }
        if (! in_array($database->engine, DatabaseEngines::withUsers(), true)) {
            throw ValidationException::withMessages(['database' => "A {$label} database has no dump."]);
        }
    }

    /**
     * Starts an export of a database.
     *
     * @throws ValidationException
     */
    public function export(Database $database, ?User $user): DatabaseDump
    {
        $database->loadMissing(['website', 'databaseServer.server']);
        self::refuseEngine($database, DatabaseDump::EXPORT);
        DatabaseServers::refuseMoving($database->databaseServer, 'database');
        self::refuseLowSpace(0, 'database');
        $website = $database->website;

        return DB::transaction(function () use ($database, $website, $user) {
            // The job has the customer of the website. A transfer can change it (WebsiteTransfer).
            WebsiteTransfer::refuseNewCustomer($website, 'database');
            // One export of a database at a time.
            Database::whereKey($database->id)->lockForUpdate()->first();
            if (DatabaseDump::where(['database_id' => $database->id, 'direction' => DatabaseDump::EXPORT, 'status' => DatabaseDump::RUNNING])->exists()) {
                throw ValidationException::withMessages(['database' => 'An export of this database is in progress. Wait until it is complete.']);
            }
            $dump = DatabaseDump::create([
                'database_id' => $database->id,
                'direction' => DatabaseDump::EXPORT,
                'status' => DatabaseDump::RUNNING,
                'file_name' => self::downloadName($database, now()),
                'received_bytes' => 0,
                'created_by' => $user?->id,
            ]);
            $dump->update(['path' => self::DIRECTORY."/{$dump->id}/dump"]);
            $server = $database->databaseServer;
            $job = $this->jobs->dispatch($server->server, AgentAction::ExportDatabase, [
                'dumpId' => $dump->id,
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'engine' => $database->engine,
                'name' => $database->name,
                'databaseServer' => $server->id,
                // The agent of a different server has no record of the website.
                'customer' => $website->customer_id,
            ], "Export database {$database->name}", $website, databaseServer: $server);
            $dump->update(['job_id' => $job->id]);
            self::prune($database, $dump);

            return $dump;
        });
    }

    /**
     * Makes the record of an import. The client then sends the file in parts. $replace is the
     * choice of the user, "Replace" or "Add": a dump that does not fit is refused before the
     * upload. The start checks the free space again, with the choice of the start.
     *
     * @throws ValidationException
     */
    public static function createImport(Database $database, ?User $user, string $fileName, int $sizeBytes, bool $replace): DatabaseDump
    {
        $database->loadMissing('databaseServer');
        self::refuseEngine($database, DatabaseDump::IMPORT);
        DatabaseServers::refuseMoving($database->databaseServer, 'database');
        self::refuseNoSpace($database, $sizeBytes, $replace);
        self::refuseLowSpace($sizeBytes, 'sizeBytes', $database);

        return DB::transaction(function () use ($database, $user, $fileName, $sizeBytes) {
            // One open import for each database, so that uploads that do not end cannot fill
            // the disk of the panel. A new import removes the import of the database that did
            // not start, and its file.
            Database::whereKey($database->id)->lockForUpdate()->first();
            DatabaseDump::where(['database_id' => $database->id, 'direction' => DatabaseDump::IMPORT])
                ->whereIn('status', [DatabaseDump::UPLOADING, DatabaseDump::UPLOADED])
                ->lockForUpdate()->get()->each(fn (DatabaseDump $d) => self::remove($d));
            $dump = DatabaseDump::create([
                'database_id' => $database->id,
                'direction' => DatabaseDump::IMPORT,
                'status' => DatabaseDump::UPLOADING,
                'file_name' => $fileName,
                'size_bytes' => $sizeBytes,
                'received_bytes' => 0,
                'created_by' => $user?->id,
                'expires_at' => self::openUntil(),
            ]);
            $dump->update(['path' => self::DIRECTORY."/{$dump->id}/dump"]);
            self::prune($database, $dump);

            return $dump;
        });
    }

    /**
     * Starts the import of an uploaded dump. With $replace, the agent empties the database
     * first. Without, the dump goes into the database as it is.
     *
     * @throws ValidationException
     */
    public function startImport(Database $database, DatabaseDump $dump, bool $replace): AgentJob
    {
        $database->loadMissing(['website', 'databaseServer.server']);
        self::refuseEngine($database, DatabaseDump::IMPORT);
        DatabaseServers::refuseMoving($database->databaseServer, 'database');
        self::refuseNoSpace($database, $dump->size_bytes, $replace, 'replace');
        $website = $database->website;

        return DB::transaction(function () use ($database, $dump, $replace, $website) {
            // As export().
            WebsiteTransfer::refuseNewCustomer($website, 'database');
            $row = DatabaseDump::lockForUpdate()->findOrFail($dump->id);
            if ($row->status !== DatabaseDump::UPLOADED) {
                throw new HttpException(409, match ($row->status) {
                    DatabaseDump::UPLOADING => 'The panel does not have all of the file. Send the rest of the file, then start the import.',
                    DatabaseDump::EXPIRED => 'The import got no part and did not start for one day, so the panel removed the file. Send the file again.',
                    default => 'This import started already.',
                });
            }
            $server = $database->databaseServer;
            $job = $this->jobs->dispatch($server->server, AgentAction::ImportDatabase, [
                'dumpId' => $row->id,
                'sizeBytes' => $row->size_bytes,
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'engine' => $database->engine,
                'name' => $database->name,
                'add' => ! $replace,
                // The agent makes the extensions of the database before the load.
                'extensions' => array_values($database->extensions ?? []),
                'databaseServer' => $server->id,
                'customer' => $website->customer_id,
            ], ($replace ? 'Replace' : 'Import into')." database {$database->name}", $website, databaseServer: $server);
            $row->update(['status' => DatabaseDump::RUNNING, 'replace' => $replace, 'job_id' => $job->id]);

            return $job;
        });
    }

    /**
     * Receives one piece of the file of an export from the agent of the job. The protocol is
     * the protocol of the parts of an account export (AccountExports::receive). Gives the size
     * of the file that the panel has now.
     *
     * @param  resource  $body
     *
     * @throws HttpException|HttpResponseException
     */
    public static function receive(Server $server, string $id, int $offset, $body): int
    {
        return DB::transaction(function () use ($server, $id, $offset, $body) {
            $dump = DatabaseDump::with('job')->lockForUpdate()->find($id);
            // A dump of a different server is not found, as a dump that does not exist.
            abort_if(! $dump || $dump->direction !== DatabaseDump::EXPORT || $dump->job?->server_id !== $server->id, 404, 'The panel has no such database dump for this server.');
            abort_if($dump->status !== DatabaseDump::RUNNING || $dump->job->state->finished(), 410, 'The export of this database dump is not in progress.');
            $piece = stream_get_contents($body, AccountExports::CHUNK_BYTES + 1);
            abort_if($piece === false, 400, 'The panel could not read the piece.');
            abort_if(strlen($piece) > AccountExports::CHUNK_BYTES, 413, 'A piece has more than '.AccountExports::CHUNK_BYTES.' bytes.');
            if ($offset !== 0 && $offset !== $dump->received_bytes) {
                throw new HttpResponseException(response()->json(['message' => 'The piece does not start at the end of the file.', 'sizeBytes' => $dump->received_bytes], 409));
            }
            if (AccountExports::freeBytes() - strlen($piece) < AccountExports::reserveBytes()) {
                abort(507, 'The panel does not have enough free disk space for the export. An administrator must make space on the disk of the panel.');
            }
            $file = self::file($dump);
            if (! is_dir(dirname($file)) && ! mkdir(dirname($file), 0700, true) && ! is_dir(dirname($file))) {
                abort(500, 'The panel could not make the directory of the dump.');
            }
            // Offset 0 starts the file again: the job runs again after a restart of the agent.
            $out = fopen($file, $offset === 0 ? 'wb' : 'ab');
            $written = $out === false ? false : fwrite($out, $piece);
            if ($out !== false) {
                fclose($out);
            }
            abort_if($written !== strlen($piece), 507, 'The panel could not write the piece. Its disk is possibly full.');
            $dump->update(['received_bytes' => $offset + strlen($piece)]);

            return $dump->received_bytes;
        });
    }

    /**
     * The file of an import, for the agent of its job. Null when the server has no open job of
     * the import.
     */
    public static function fileFor(Server $server, string $id): ?string
    {
        $dump = DatabaseDump::with('job')->find($id);
        if (! $dump || $dump->direction !== DatabaseDump::IMPORT || $dump->status !== DatabaseDump::RUNNING
            || $dump->job?->server_id !== $server->id || $dump->job->state->finished()) {
            return null;
        }
        $file = self::file($dump);

        return is_file($file) ? $file : null;
    }

    /**
     * The result of an ExportDatabase or an ImportDatabase job of a dump (JobOutcome). An
     * export is ready when the size in the result agrees with the file that the panel has. The
     * panel does not read the file again: it keeps the SHA-256 hash of the result, and the
     * download link gives it, so that the client can examine the file. The panel removes the
     * file of an import when its job ends.
     *
     * @param  array<string, mixed>  $result
     */
    public static function jobFinished(AgentJob $job, bool $succeeded, ?string $error, array $result): void
    {
        if (! in_array($job->action, [AgentAction::ExportDatabase, AgentAction::ImportDatabase], true) || ! is_string($job->payload['dumpId'] ?? null)) {
            return;
        }
        $dump = DatabaseDump::lockForUpdate()->find($job->payload['dumpId']);
        if (! $dump || $dump->job_id !== $job->id || $dump->status !== DatabaseDump::RUNNING) {
            return;
        }
        if (! $succeeded) {
            // Audit finding S9: the record keeps the error for the users who are not
            // administrators. An administrator sees the full error of the job (present).
            self::fail($dump, ($error ?? '') !== '' ? (string) JobResource::publicError($job) : 'The server gave no reason.');

            return;
        }
        if ($dump->direction === DatabaseDump::IMPORT) {
            self::removeFile($dump);
            $dump->update(['status' => DatabaseDump::IMPORTED, 'error' => null]);

            return;
        }
        $size = is_numeric($result['sizeBytes'] ?? null) ? (int) $result['sizeBytes'] : -1;
        $sha = (string) ($result['sha256'] ?? '');
        $file = self::file($dump);
        clearstatcache(true, $file);
        if (! preg_match('/^[0-9a-f]{64}$/', $sha) || $size !== $dump->received_bytes || ! is_file($file) || filesize($file) !== $size) {
            self::fail($dump, 'The panel did not get all of the dump from the server.');

            return;
        }
        $dump->update(['status' => DatabaseDump::READY, 'size_bytes' => $size, 'sha256' => $sha, 'expires_at' => now()->addDays(self::days())]);
    }

    /** Marks a dump as failed and removes its file. The record stays. */
    public static function fail(DatabaseDump $dump, string $error): void
    {
        self::removeFile($dump);
        $dump->update(['status' => DatabaseDump::FAILED, 'error' => mb_substr($error, 0, 4000)]);
    }

    /** Removes a dump and its file. */
    public static function remove(DatabaseDump $dump): void
    {
        self::removeFile($dump);
        $dump->delete();
    }

    /** Removes the file of a dump from the disk of the panel. */
    public static function removeFile(DatabaseDump $dump): void
    {
        if ($dump->path === null) {
            return;
        }
        $file = self::file($dump);
        if (is_file($file)) {
            @unlink($file);
        }
        @rmdir(dirname($file));
        $dump->update(['path' => null]);
    }

    /**
     * The panel keeps the newest dumps of each database (exports.keep in the settings). A new
     * dump removes the oldest dumps of the database that are not in progress.
     */
    private static function prune(Database $database, DatabaseDump $new): void
    {
        DatabaseDump::where('database_id', $database->id)->whereKeyNot($new->id)
            ->whereNotIn('status', [DatabaseDump::UPLOADING, DatabaseDump::UPLOADED, DatabaseDump::RUNNING])
            ->orderByDesc('created_at')->orderByDesc('id')->get()->slice(max(0, AccountExports::keep() - 1))
            ->each(fn (DatabaseDump $d) => self::remove($d));
    }

    /**
     * The scheduled work (cloudfactory:expire-database-dumps): removes the files of the dumps
     * that expired, fails an export that is not complete after a day, and removes the files
     * of dumps that do not exist any more, for example of a removed database. Gives the number
     * of dumps that changed.
     */
    public static function expire(): int
    {
        $count = 0;
        $expired = fn () => DatabaseDump::whereIn('status', [DatabaseDump::UPLOADING, DatabaseDump::UPLOADED, DatabaseDump::READY])
            ->whereNotNull('expires_at')->where('expires_at', '<=', now());
        $stuck = fn () => DatabaseDump::with('job')->where('status', DatabaseDump::RUNNING)->where('created_at', '<=', now()->subDay());
        // The lock and the second check: at the same time, the user can send a part or start
        // the import, and the agent can report the end of the job.
        foreach ($expired()->pluck('id') as $id) {
            DB::transaction(function () use ($expired, $id, &$count) {
                $d = $expired()->whereKey($id)->lockForUpdate()->first();
                if ($d) {
                    self::removeFile($d);
                    $d->update(['status' => DatabaseDump::EXPIRED]);
                    $count++;
                }
            });
        }
        foreach ($stuck()->pluck('id') as $id) {
            DB::transaction(function () use ($stuck, $id, &$count) {
                $d = $stuck()->whereKey($id)->lockForUpdate()->first();
                // An open job can still report: the panel waits for it.
                if ($d && (! $d->job || $d->job->state->finished())) {
                    self::fail($d, 'The job did not complete in one day.');
                    $count++;
                }
            });
        }
        $root = self::root();
        foreach (glob($root.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (! DatabaseDump::whereKey(basename($dir))->whereNotNull('path')->exists()) {
                array_map('unlink', glob($dir.'/*') ?: []);
                @rmdir($dir);
            }
        }

        return $count;
    }

    /**
     * Refuses a dump that is larger than the free disk space of the database server. The data
     * of a database is on the disk of its database server, with the disk limit of the plan of
     * the database server. With "Replace", the data of the database goes first. The size of
     * a compressed dump is less than the size of its data, so a load can still fill the disk.
     *
     * @throws ValidationException
     */
    public static function refuseNoSpace(Database $database, int $bytes, bool $replace, string $field = 'sizeBytes'): void
    {
        $server = $database->databaseServer;
        $usage = $server?->usage;
        $limit = (int) ($usage['diskSizeBytes'] ?? 0) ?: (int) ($server?->limits['diskBytes'] ?? 0);
        // No limit, or no report of the agent yet.
        if ($limit <= 0 || ! is_array($usage) || ! isset($usage['diskBytes'])) {
            return;
        }
        $free = max(0, $limit - (int) $usage['diskBytes']) + ($replace ? (int) $database->size_bytes : 0);
        if ($bytes > $free) {
            throw ValidationException::withMessages([$field => $replace
                ? 'The dump has '.self::size($bytes).'. The database server '.$server->name.' has '.self::size($free).' of free disk space when the data of the database goes. Make the dump smaller, or give the database server a plan with more disk space.'
                : 'The dump has '.self::size($bytes).'. The database server '.$server->name.' has '.self::size($free).' of free disk space. Select "Replace" to remove the data of the database first, make the dump smaller, or give the database server a plan with more disk space.']);
        }
    }

    /**
     * Refuses a new dump when the disk of the panel has less free space than the reserve, the
     * file, and the parts that the panel still waits for: the parts of the imports that are
     * not complete. The new import of $replaces removes the open import of that database.
     *
     * @throws ValidationException
     */
    private static function refuseLowSpace(int $bytes, string $field, ?Database $replaces = null): void
    {
        $expected = (int) DatabaseDump::where('status', DatabaseDump::UPLOADING)
            ->when($replaces, fn ($q) => $q->where('database_id', '!=', $replaces->id))
            ->sum(DB::raw('size_bytes - received_bytes'));
        if (AccountExports::freeBytes() - $expected < $bytes + AccountExports::reserveBytes()) {
            throw ValidationException::withMessages([$field => 'The panel does not have enough free disk space for the dump now. Speak to your provider.']);
        }
    }

    /** The name of the file of an export, for example "shop_a1b2_app-20261206-1015.sql.gz". */
    public static function downloadName(Database $database, Carbon $at): string
    {
        $ext = in_array($database->engine, Database::SQL_ENGINES, true) ? 'sql.gz' : 'dump.gz';

        return $database->name.'-'.$at->copy()->utc()->format('Ymd-Hi').'.'.$ext;
    }

    /** The largest file of an import: the limit of an account import. */
    public static function maxBytes(): int
    {
        return Runner::maxBytes();
    }

    /** The directory of all dumps. */
    public static function root(): string
    {
        return AccountExports::root().'/'.self::DIRECTORY;
    }

    /** The file of a dump on the disk of the panel. */
    public static function file(DatabaseDump $dump): string
    {
        return AccountExports::root().'/'.($dump->path ?? self::DIRECTORY."/{$dump->id}/dump");
    }

    public static function days(): int
    {
        return AccountExports::days();
    }

    /**
     * The expiry of an import that did not start: one day after it got its last part. Each part
     * moves it (DatabaseDumpController::upload), so that a slow upload of a large file can
     * complete.
     */
    public static function openUntil(): Carbon
    {
        return now()->addDay();
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? round($bytes / 1024 ** 3, 1).' GiB' : round($bytes / 1024 ** 2, 1).' MiB';
    }
}
