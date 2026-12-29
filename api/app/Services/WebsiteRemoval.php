<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\BackupController;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\DatabaseUser;
use App\Models\Server;
use App\Models\Website;
use App\Services\Storage\StorageWebsites;
use Illuminate\Support\Collection;

/**
 * Removes a website.
 *
 * G15: the agent first makes a last backup of the website, so that a user can restore the
 * deleted website with its newest data (WebsiteRebuild). A backup that fails does not stop
 * the removal: the earlier backups stay.
 *
 * The agent of the server of the website removes the website, with its databases and its
 * database users in the database servers on that server (DeleteWebsite).
 *
 * A website can also have databases in a database server on a different server. Only the
 * agent of that server can remove them. Thus the panel first sends a job for each of them to
 * that agent. When the last of these jobs is complete, the panel sends DeleteWebsite
 * (JobOutcome). When one fails, the website stays, and the user can remove it again.
 */
class WebsiteRemoval
{
    /** The payload value that tells JobOutcome to continue with the removal of the website. */
    public const THEN = 'removeWebsite';

    /** The payload value of the last backup before the removal (G15). */
    public const AFTER_BACKUP = 'thenRemoveWebsite';

    public function __construct(private JobDispatcher $jobs) {}

    /** Starts the removal. It gives the first job: the last backup, when the website has backups. */
    public function start(Website $website): AgentJob
    {
        $first = $this->first($website);
        // The S3 key of the website goes, and its bucket stays (docs/storage.md#website-storage).
        // This comes after the first job, so that a request that turns on the storage under the
        // lock of the customer finds the storage on, or the removal (running()).
        StorageWebsites::websiteRemoved($website);

        return $first;
    }

    /** The first job of the removal, or the last backup that runs. */
    private function first(Website $website): AgentJob
    {
        $open = AgentJob::where(['website_id' => $website->id, 'action' => AgentAction::Backup])->whereIn('state', [JobState::Queued, JobState::Running])->get();
        if ($last = $open->first(fn (AgentJob $j) => $j->payload[self::AFTER_BACKUP] ?? false)) {
            return $last;
        }
        $backup = BackupController::hasTarget() && $website->backups_enabled !== false && $website->status !== WebsiteStatus::Failed
            && in_array($website->server->state, Server::WORKING, true) && ! BackupController::movingServerOf($website);
        if ($backup) {
            return BackupController::start($this->jobs, $website, 'manual', "Last backup of {$website->name} before the removal", [self::AFTER_BACKUP => true]);
        }

        return $this->removeDatabasesFirst($website);
    }

    /**
     * True while a removal of the website runs: its last backup, a job for a database or a
     * database user on a different server, or DeleteWebsite. The DeleteWebsite of a move
     * removes only the old copy of the website.
     */
    public static function running(Website $website): bool
    {
        return AgentJob::where('website_id', $website->id)->whereIn('state', [JobState::Queued, JobState::Running])
            ->whereIn('action', [AgentAction::Backup, AgentAction::DeleteDatabase, AgentAction::DeleteDatabaseUser, AgentAction::DeleteWebsite])
            ->get(['action', 'payload'])
            ->contains(fn (AgentJob $job) => match ($job->action) {
                AgentAction::Backup => (bool) ($job->payload[self::AFTER_BACKUP] ?? false),
                AgentAction::DeleteWebsite => ! ($job->payload['moved'] ?? false),
                default => (bool) ($job->payload[self::THEN] ?? false),
            });
    }

    /**
     * A backup ended (JobOutcome). After the last backup and the other backups that run, the
     * removal continues, also when a backup failed.
     */
    public static function backupFinished(AgentJob $job): void
    {
        if ($job->action !== AgentAction::Backup || ! ($job->payload[self::AFTER_BACKUP] ?? false) || ! ($website = Website::lockForUpdate()->find($job->website_id))) {
            return;
        }
        $open = AgentJob::where(['website_id' => $website->id, 'action' => AgentAction::Backup])
            ->whereIn('state', [JobState::Queued, JobState::Running])
            ->lockForUpdate()
            ->get();
        if ($open->isEmpty()) {
            app(self::class)->removeDatabasesFirst($website);

            return;
        }
        // Keep the removal chained onto any remaining concurrent backup so the last backup
        // to complete still proceeds with website deletion.
        foreach ($open as $other) {
            if (! ($other->payload[self::AFTER_BACKUP] ?? false)) {
                $other->update(['payload' => [...$other->payload, self::AFTER_BACKUP => true]]);
            }
        }
    }

    /** The databases and the users on a different server go first. It gives the first job. */
    private function removeDatabasesFirst(Website $website): AgentJob
    {
        [$databases, $users] = self::remote($website);
        if ($databases->isEmpty() && $users->isEmpty()) {
            return $this->removeWebsite($website);
        }
        // G15: the record keeps these databases and users after the panel removes them.
        WebsiteRebuild::recordDeleted($website, removing: true);
        $first = null;
        foreach ($users as $user) {
            $first ??= $this->jobs->dispatch($user->databaseServer->server, AgentAction::DeleteDatabaseUser, [
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'engine' => $user->engine,
                'name' => $user->name,
                'websiteDatabases' => [],
                'databaseServer' => $user->database_server_id,
                'customer' => $website->customer_id,
                self::THEN => true,
            ], "Remove database user {$user->name}", $website, databaseServer: $user->databaseServer);
        }
        foreach ($databases as $database) {
            $job = $this->jobs->dispatch($database->databaseServer->server, AgentAction::DeleteDatabase, [
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'engine' => $database->engine,
                'name' => $database->name,
                // The job of each user removes the user. The agent removes the access to the
                // database with the database.
                'users' => [],
                'databaseServer' => $database->database_server_id,
                'customer' => $website->customer_id,
                self::THEN => true,
            ], "Remove database {$database->name}", $website, databaseServer: $database->databaseServer);
            $first ??= $job;
        }

        return $first;
    }

    /**
     * Continues the removal after a job for a database or a database user on a different
     * server is complete. It sends DeleteWebsite when no such database and no such user stays.
     */
    public function continue(Website $website): ?AgentJob
    {
        [$databases, $users] = self::remote($website);
        if ($databases->isNotEmpty() || $users->isNotEmpty()) {
            return null;
        }
        $open = AgentJob::where(['website_id' => $website->id, 'action' => AgentAction::DeleteWebsite])
            ->whereIn('state', [JobState::Queued, JobState::Running])->exists();

        return $open ? null : $this->removeWebsite($website);
    }

    /**
     * The databases and the database users of the website in database servers on a different
     * server. The user of a Valkey database goes with its database.
     *
     * @return array{0: Collection<int, Database>, 1: Collection<int, DatabaseUser>}
     */
    public static function remote(Website $website): array
    {
        $remote = fn ($item) => $item->databaseServer && $item->databaseServer->server_id !== $website->server_id;

        return [
            $website->databases()->with('databaseServer.server')->orderBy('name')->get()->filter($remote)->values(),
            $website->databaseUsers()->with('databaseServer.server')->where('engine', '!=', Database::VALKEY)->orderBy('name')->get()->filter($remote)->values(),
        ];
    }

    /**
     * The agent also removes the databases and the database users of the website, so that a
     * later website with the same Unix user does not get them. The database servers of the
     * customer stay.
     */
    private function removeWebsite(Website $website): AgentJob
    {
        $ref = fn ($item) => ['engine' => $item->engine, 'name' => $item->name, 'databaseServer' => $item->database_server_id];

        return $this->jobs->dispatch($website->server, AgentAction::DeleteWebsite, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'databases' => $website->databases()->orderBy('name')->get()->map($ref)->all(),
            'databaseUsers' => $website->databaseUsers()->orderBy('name')->get()->map($ref)->all(),
        ], "Remove website {$website->name}", $website);
    }
}
