<?php

namespace App\Services\Backups;

use App\Enums\AgentAction;
use App\Http\Controllers\Api\BackupController;
use App\Models\AccountExport;
use App\Models\AccountExportPart;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\Server;
use App\Models\Snapshot;
use App\Models\User;
use App\Models\Website;
use App\Services\Exports\AccountExports;
use App\Services\Exports\Description;
use App\Services\JobDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * G18: the download of a backup (docs/account-export.md). A user downloads a snapshot of a
 * website as an archive in the format of an account export ("cf-export/1") with only this
 * website. The agent of the server of the snapshot sends the files and the database dumps from
 * the snapshot (ExportWebsite with a snapshotId), as parts of an export (AccountExports). Thus
 * a user can load the archive into this panel or into a different panel with an import.
 *
 * The description has the settings that the website has now: the panel does not keep the
 * settings of each backup. The panel keeps the newest downloads of each website
 * (exports.keep), apart from the exports of the account.
 */
final class BackupDownloads
{
    public function __construct(private JobDispatcher $jobs) {}

    /**
     * Starts the download of a snapshot. A second request for the same snapshot gets the
     * download that is in progress or ready. A download of a different customer, from before
     * a transfer of the website, does not count: only its customer can get it.
     *
     * @throws ValidationException
     */
    public function start(Website $website, Snapshot $snapshot, ?User $user): AccountExport
    {
        $existing = AccountExport::where(['snapshot_id' => $snapshot->id, 'customer_id' => $website->customer_id])->whereIn('state', [AccountExport::RUNNING, AccountExport::READY])->latest()->first();
        if ($existing) {
            return $existing;
        }
        $files = $snapshot->part !== Snapshot::DATABASES;
        // The export has no Valkey data, as an export of the account.
        $databases = array_values(array_filter(array_map(fn (string $item) => array_combine(['engine', 'name'], array_pad(explode(':', $item, 2), 2, '')), $snapshot->databases ?? []),
            fn (array $d) => in_array($d['engine'], Database::SQL_ENGINES, true)));
        if (! $files && $databases === []) {
            throw ValidationException::withMessages(['snapshot' => 'This backup has no files and no SQL databases to download.']);
        }
        // The repository of the snapshot is the repository of the server that made it.
        $server = Server::find($snapshot->server_id ?? $website->server_id);
        if (! $server) {
            throw ValidationException::withMessages(['snapshot' => 'The server of this backup does not exist now. The panel cannot read the backup.']);
        }
        BackupController::requireTarget();
        AccountExports::refuseLowSpace();

        return DB::transaction(function () use ($website, $snapshot, $user, $files, $databases, $server) {
            $export = AccountExport::create([
                'customer_id' => $website->customer_id,
                'user_id' => $user?->id,
                'website_id' => $website->id,
                'snapshot_id' => $snapshot->id,
                'state' => AccountExport::RUNNING,
                'files' => $files,
                'databases' => $databases !== [],
                'description' => self::description($website, $snapshot, $files, $databases),
            ]);
            $part = fn (string $path) => AccountExportPart::create(['account_export_id' => $export->id, 'server_id' => $server->id, 'path' => $path]);
            $filesPart = $files ? $part(Description::filesPath($website->name)) : null;
            $parts = $filesPart ? [$filesPart] : [];
            $dumps = [];
            foreach ($databases as $d) {
                $parts[] = $dump = $part(Description::dumpPath($website->name, $d['engine'], $d['name']));
                $dumps[] = [...$d, 'part' => $dump->id];
            }
            $job = $this->jobs->dispatch($server, AgentAction::ExportWebsite, [
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'filesPart' => $filesPart?->id ?? '',
                'databases' => $dumps,
                'snapshotId' => $snapshot->restic_id ?? $snapshot->id,
                'target' => BackupController::repository($server),
            ], "Prepare the download of the backup of {$website->name} from ".$snapshot->created_at->utc()->format('Y-m-d H:i').' UTC', $website);
            AccountExportPart::whereIn('id', array_map(fn ($p) => $p->id, $parts))->update(['agent_job_id' => $job->id]);
            self::prune($website, $export);

            return $export;
        });
    }

    /**
     * The credentials of the repository of a download job (AgentClient), as for a restore:
     * they are not in the job.
     *
     * @return array<string, object>
     */
    public static function credentialsFor(AgentJob $job, Server $server): array
    {
        if ($job->action !== AgentAction::ExportWebsite || ($job->payload['snapshotId'] ?? '') === '') {
            return [];
        }

        return ['credentials' => (object) [...BackupController::credentialsFor($server), 'RESTIC_PASSWORD' => $server->backupPassword()]];
    }

    /**
     * The description of the archive: the account with only this website and its database
     * servers. The databases are the SQL databases of the snapshot, and the databases of the
     * website now with no content.
     *
     * @param  list<array{engine: string, name: string}>  $databases
     * @return array<string, mixed>
     */
    public static function description(Website $website, Snapshot $snapshot, bool $files, array $databases): array
    {
        $all = Description::of($website->customer, $files, true);
        $site = collect($all['websites'])->firstWhere('name', $website->name);
        $wanted = array_map(fn (array $d) => "{$d['engine']}:{$d['name']}", $databases);
        $list = [];
        foreach ($site['databases'] as $d) {
            $list["{$d['engine']}:{$d['name']}"] = [...$d, 'content' => in_array("{$d['engine']}:{$d['name']}", $wanted, true) ? $d['content'] : null];
        }
        // A database of the snapshot that the website does not have now.
        foreach ($databases as $d) {
            $list["{$d['engine']}:{$d['name']}"] ??= [...$d, 'server' => null, 'content' => ['path' => Description::dumpPath($website->name, $d['engine'], $d['name']), 'bytes' => 0]];
        }
        ksort($list);
        $site['databases'] = array_values($list);
        $servers = array_filter(array_column($site['databases'], 'server'));

        return [
            ...$all,
            'source' => [...$all['source'], 'backup' => [
                'website' => $website->name,
                'snapshot' => $snapshot->id,
                'kind' => $snapshot->kind,
                'createdAt' => $snapshot->created_at->utc()->toIso8601String(),
            ]],
            'users' => [],
            'websites' => [$site],
            'databaseServers' => array_values(array_filter($all['databaseServers'], fn (array $s) => in_array($s['name'], $servers, true))),
            'networks' => [],
            'dnsZones' => [],
            'mail' => ['domains' => []],
            'warnings' => [
                ['item' => "websites/{$website->name}", 'message' => 'The archive has the files and the databases of the backup, and the settings that the website has now.'],
                ...array_values(array_filter($all['warnings'], fn (array $w) => str_starts_with($w['item'], "websites/{$website->name}/") || $w['item'] === "websites/{$website->name}")),
            ],
        ];
    }

    /** The panel keeps the newest downloads of each website and customer (exports.keep). */
    private static function prune(Website $website, AccountExport $new): void
    {
        AccountExport::where(['website_id' => $website->id, 'customer_id' => $website->customer_id])->whereNotNull('snapshot_id')->where('state', '!=', AccountExport::RUNNING)->whereKeyNot($new->id)
            ->orderByDesc('created_at')->orderByDesc('id')->get()->slice(max(0, AccountExports::keep() - 1))
            ->each(fn (AccountExport $e) => AccountExports::remove($e));
    }
}
