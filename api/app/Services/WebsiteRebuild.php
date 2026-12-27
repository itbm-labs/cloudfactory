<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\CronJobController;
use App\Http\Controllers\Api\WebsiteController;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\BackupRemoval;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DatabaseUser;
use App\Models\DeletedWebsite;
use App\Models\Domain;
use App\Models\GitHubInstallation;
use App\Models\Image;
use App\Models\Plan;
use App\Models\ProjectEnvironment;
use App\Models\Server;
use App\Models\Snapshot;
use App\Models\User;
use App\Models\Website;
use App\Services\Dns\Zones;
use App\Services\Plugins\Hooks;
use App\Validation\Input;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * G15: makes a deleted website again, from the record of its removal and its newest backup
 * (docs/installation.md#restore-a-deleted-website).
 *
 * The website gets the same ID, so that its snapshots in the repository (tag "website=ID") are
 * its snapshots again. The restore has these steps. Each step sends its jobs. When all jobs of
 * a step succeed, the next step starts (jobFinished).
 *
 * 1. "website": the container and the directories of the website (CreateWebsite).
 * 2. "databases": the databases, each in the database server that it was in.
 * 3. "users": the database users with their grants, and the password hash from the newest
 *    backup. The application then connects with the password in its configuration.
 * 4. "data": the files and the databases from the newest backup (Restore).
 * 5. "settings": the cron jobs and SFTP access.
 *
 * A job that fails stops the restore. The record then has the error, and "Try again" sends
 * the jobs of that step that failed again (retry).
 */
final class WebsiteRebuild
{
    /** The payload key of each job of a restore: the ID of the deleted website. */
    public const THEN = 'rebuild';

    /** The payload key of the part of the restore that a job makes, for example "database:ID". */
    public const ITEM = 'rebuildItem';

    public const STEPS = ['website', 'databases', 'users', 'data', 'settings'];

    /** The tables with rows of the website that a restore puts back as they were. */
    private const TABLES = ['domains', 'cron_jobs', 'snapshots', 'git_sources', 'wordpress_sites', 'uptime_checks'];

    /** The key of a record that a removal keeps before the agent removes the website. */
    private const REMOVING = 'removing';

    /** The columns of a website that a restore does not keep: they are about the old copy. */
    private const RESET = ['status', 'usage', 'bandwidth_bytes', 'bandwidth_month', 'moving_to_server_id', 'built_image', 'stopped_by_suspension', 'sftp_closed_by_suspension', 'created_at', 'updated_at'];

    /** @var array<string, list<string>> */
    private static array $columns = [];

    public function __construct(private JobDispatcher $jobs) {}

    /**
     * Keeps the record of a website that the agent removed (JobOutcome). A website with no
     * backup of its files has no record: a restore would have no files.
     *
     * The databases and the users on a different server go before the website
     * (WebsiteRemoval). Thus the removal keeps their record first, with "removing", and the
     * record at the end keeps them.
     */
    public static function recordDeleted(Website $website, bool $removing = false): void
    {
        $days = max(0, (int) config('cloudfactory.deleted_website_backup_days', 30));
        if ($days === 0 || ! $website->snapshots()->reorder()->where('part', Snapshot::WEBSITE)->exists()) {
            DeletedWebsite::whereKey($website->id)->delete();

            return;
        }
        $earlier = DeletedWebsite::whereKey($website->id)->whereNull('rebuild')->first()?->record;
        $earlier = is_array($earlier) && ($earlier[self::REMOVING] ?? false) ? $earlier : [];
        // The rows of the earlier record that are gone now stay in the record.
        $merge = fn (string $key, array $rows, callable $id) => array_values(collect($earlier[$key] ?? [])->keyBy($id)->merge(collect($rows)->keyBy($id))->all());
        $rows = fn (string $table) => DB::table($table)->where('website_id', $website->id)->get()->map(fn ($r) => (array) $r)->all();
        $users = $rows('database_users');
        $byId = fn (array $row) => $row['id'];
        DeletedWebsite::updateOrCreate(['id' => $website->id], [
            'customer_id' => $website->customer_id,
            'server_id' => $website->server_id,
            'name' => $website->name,
            'kind' => $website->kind ?? Website::PUBLIC,
            'record' => [
                'website' => array_diff_key((array) DB::table('websites')->where('id', $website->id)->first(), array_flip(self::RESET)),
                'databases' => $merge('databases', $rows('databases'), $byId),
                'users' => $merge('users', $users, $byId),
                'grants' => $merge('grants', DB::table('database_grants')->whereIn('database_user_id', array_column($users, 'id'))->get()->map(fn ($r) => (array) $r)->all(),
                    fn (array $row) => "{$row['database_user_id']}:{$row['database_id']}"),
                ...collect(self::TABLES)->mapWithKeys(fn (string $t) => [$t => $rows($t)])->all(),
                ...($removing ? [self::REMOVING => true] : []),
            ],
            'rebuild' => null,
            'deleted_at' => now(),
            'remove_after' => now()->addDays($days),
        ]);
    }

    /**
     * A part of the removal of a website failed, and the website stays (JobOutcome). The
     * record from the start of the removal goes.
     */
    public static function removalFailed(AgentJob $job): void
    {
        $p = $job->payload;
        $part = $job->action === AgentAction::DeleteWebsite ? ! ($p['moved'] ?? false)
            : in_array($job->action, [AgentAction::DeleteDatabase, AgentAction::DeleteDatabaseUser], true) && ($p[WebsiteRemoval::THEN] ?? false);
        if ($part && $job->state === JobState::Failed && $job->website_id !== null && Website::whereKey($job->website_id)->exists()) {
            DeletedWebsite::whereKey($job->website_id)->whereNull('rebuild')->delete();
        }
    }

    /**
     * The weekly prune removed the backups of deleted websites from the repository of a
     * server. A record is gone when no server has backups of its website now.
     *
     * @param  list<string>  $websiteIds
     */
    public static function backupsGone(array $websiteIds): void
    {
        foreach ($websiteIds as $id) {
            if (! BackupRemoval::where(['website_id' => $id, 'files_only' => false])->exists()) {
                DeletedWebsite::whereKey($id)->whereNull('rebuild')->delete();
            }
        }
    }

    /**
     * The password hash of each database user in the result of a backup (agent: user_hashes.go).
     * Only the users of the job and the valid hashes stay.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $result
     * @return array<string, string>|null
     */
    public static function userHashes(array $payload, array $result): ?array
    {
        $users = collect(is_array($payload['users'] ?? null) ? $payload['users'] : [])->map(fn ($u) => ($u['engine'] ?? '').':'.($u['name'] ?? ''))->flip();
        $hashes = [];
        foreach (is_array($result['userHashes'] ?? null) ? $result['userHashes'] : [] as $key => $hash) {
            if (is_string($key) && $users->has($key) && is_string($hash) && Input::valid('databasePasswordHash', $hash)) {
                $hashes[$key] = $hash;
            }
        }

        return $hashes ?: null;
    }

    /**
     * Starts the restore of a deleted website. It checks the names, the plan and the servers
     * first, and makes the records of the website.
     *
     * @return array{website: Website, notes: list<string>}
     *
     * @throws ValidationException
     */
    public function start(DeletedWebsite $deleted, ?User $user = null): array
    {
        if ($deleted->rebuild !== null) {
            throw ValidationException::withMessages(['website' => 'A restore of this website started. Wait until it is complete, or use "Try again" when it failed.']);
        }
        if (Website::whereKey($deleted->id)->exists()) {
            throw ValidationException::withMessages(['website' => 'The panel removes this website now. Wait until the removal is complete.']);
        }
        if ($deleted->remove_after->isPast()) {
            throw ValidationException::withMessages(['website' => 'The panel removes the backups of this website now. It cannot restore the website.']);
        }
        $record = $deleted->record;
        $site = $record['website'];
        $customer = Customer::with('plan')->findOrFail($deleted->customer_id);
        abort_if($customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you restore a website.');
        BackupController::requireTarget();
        $server = Server::find($deleted->server_id);
        if (! $server || ! in_array($server->state, Server::WORKING, true)) {
            throw ValidationException::withMessages(['website' => 'The server of this website is not available now. The panel can restore the website only on its server.']);
        }
        if (! self::newest($record, Snapshot::WEBSITE, $server->id)) {
            throw ValidationException::withMessages(['website' => 'The panel has no backup of the files of this website on its server.']);
        }
        if (! Image::whereKey($site['image_id'] ?? '')->exists()) {
            throw ValidationException::withMessages(['website' => 'The container image of this website is gone. The panel cannot restore the website.']);
        }
        if (Website::where('name', $deleted->name)->orWhere('unix_user', $site['unix_user'] ?? '')->exists()) {
            throw ValidationException::withMessages(['website' => "A different website has the name {$deleted->name} now. Delete it first, or keep it."]);
        }
        $taken = Domain::whereIn('name', array_column($record['domains'] ?? [], 'name'))->value('name');
        if ($taken) {
            throw ValidationException::withMessages(['website' => "The domain {$taken} is a domain of a different website now. Remove it from that website first."]);
        }
        $servers = [];
        foreach ([...($record['databases'] ?? []), ...($record['users'] ?? [])] as $item) {
            $table = isset($item['access']) ? 'database_users' : 'databases';
            if (DB::table($table)->where(['engine' => $item['engine'], 'name' => $item['name']])->exists()) {
                throw ValidationException::withMessages(['website' => "A different website has the database or the database user {$item['name']} now. The panel cannot restore this website."]);
            }
            $db = DatabaseServer::with('server')->find($item['database_server_id'] ?? '');
            if (! $db || ! in_array($db->server?->state, Server::WORKING, true)) {
                throw ValidationException::withMessages(['website' => "The database server of {$item['name']} is gone or not available. The panel cannot restore this website."]);
            }
            // The data of the customer never goes into a database server of a different customer.
            // A transfer refuses a database server with the databases of a deleted website
            // (WebsiteTransfer), so this is a second check.
            if ($db->customer_id !== $deleted->customer_id) {
                throw ValidationException::withMessages(['website' => "The database server of {$item['name']} is a database server of a different customer now. The panel cannot restore this website."]);
            }
            $servers[$db->id] = $db;
        }
        app(Hooks::class)->check('website.creating', [
            'name' => $deleted->name, 'kind' => $deleted->kind, 'customerId' => $customer->id, 'customerName' => $customer->name,
            'planId' => $site['plan_id'] ?? null, 'imageId' => $site['image_id'], 'serverId' => $server->id,
        ], $user);

        $website = DB::transaction(function () use ($deleted, $record, $site, $customer, $servers) {
            $deleted = DeletedWebsite::whereKey($deleted->id)->lockForUpdate()->firstOrFail();
            if ($deleted->rebuild !== null) {
                throw ValidationException::withMessages(['website' => 'A restore of this website started. Wait until it is complete, or use "Try again" when it failed.']);
            }
            if (Website::whereKey($deleted->id)->exists()) {
                throw ValidationException::withMessages(['website' => 'The panel removes this website now. Wait until the removal is complete.']);
            }
            if (Website::where('name', $deleted->name)->orWhere('unix_user', $site['unix_user'] ?? '')->exists()) {
                throw ValidationException::withMessages(['website' => "A different website has the name {$deleted->name} now. Delete it first, or keep it."]);
            }
            $taken = Domain::whereIn('name', array_column($record['domains'] ?? [], 'name'))->value('name');
            if ($taken) {
                throw ValidationException::withMessages(['website' => "The domain {$taken} is a domain of a different website now. Remove it from that website first."]);
            }
            WebsiteController::checkWebsiteLimit($customer);
            foreach ($servers as $id => $db) {
                DatabaseServers::checkSpace($db, collect($record['databases'] ?? [])->where('database_server_id', $id)->count(), 'website');
            }
            $site['plan_id'] = Plan::whereKey($site['plan_id'] ?? '')->exists() ? $site['plan_id'] : $customer->plan_id;
            $site['previous_image_id'] = Image::whereKey($site['previous_image_id'] ?? '')->exists() ? $site['previous_image_id'] : null;
            $site['staging_of'] = Website::whereKey($site['staging_of'] ?? '')->where('customer_id', $customer->id)->exists() ? $site['staging_of'] : null;
            $site['project_environment_id'] = ProjectEnvironment::whereKey($site['project_environment_id'] ?? '')
                ->whereHas('project', fn ($q) => $q->where('customer_id', $customer->id))
                ->exists() ? $site['project_environment_id'] : null;
            $website = new Website;
            $website->setRawAttributes(self::columns('websites', $site) + ['status' => WebsiteStatus::Starting->value]);
            $website->save();
            foreach (self::TABLES as $table) {
                foreach ($record[$table] ?? [] as $row) {
                    if ($table === 'wordpress_sites') {
                        // Databases are created in step 2; reconnect these foreign keys once each database row exists.
                        $row['database_id'] = null;
                        $row['object_cache_database_id'] = null;
                    } elseif ($table === 'git_sources' && ! empty($row['github_installation_id'])) {
                        $validInstallation = GitHubInstallation::whereKey($row['github_installation_id'])
                            ->where('customer_id', $customer->id)
                            ->exists();
                        if (! $validInstallation) {
                            $row['github_installation_id'] = null;
                            $row['github_repository_id'] = null;
                            $row['github_repository'] = null;
                        }
                    } elseif ($table === 'snapshots' && ! empty($row['server_id']) && ! Server::whereKey($row['server_id'])->exists()) {
                        $row['server_id'] = null;
                    }
                    DB::table($table)->insert(self::columns($table, $row));
                }
            }
            // The weekly prune keeps the backups of the website now.
            BackupRemoval::where(['website_id' => $website->id, 'files_only' => false])->delete();
            $deleted->update(['rebuild' => ['step' => null, 'jobs' => [], 'failed' => [], 'error' => null, 'startedAt' => now()->toIso8601String()]]);

            return $website;
        });
        if ($website->isPublic()) {
            foreach ($website->domains()->pluck('name') as $name) {
                app(Zones::class)->websiteDomainAdded($website, $name);
            }
        }
        DB::transaction(function () use ($deleted, $website) {
            $locked = DeletedWebsite::whereKey($deleted->id)->lockForUpdate()->firstOrFail();
            $this->startStep($locked, $website, 'website');
        });

        return ['website' => $website, 'notes' => self::notes($record)];
    }

    /**
     * Sends again the jobs of the step that failed.
     *
     * @throws ValidationException
     */
    public function retry(DeletedWebsite $deleted): Website
    {
        return DB::transaction(function () use ($deleted) {
            $locked = DeletedWebsite::whereKey($deleted->id)->lockForUpdate()->firstOrFail();
            $rebuild = $locked->rebuild;
            $website = Website::find($locked->id);
            if (! is_array($rebuild) || ($rebuild['error'] ?? null) === null || ! $website) {
                throw ValidationException::withMessages(['website' => 'Only a restore that failed can start again.']);
            }
            $this->startStep($locked, $website, (string) $rebuild['step'], (array) ($rebuild['failed'] ?? []));

            return $website;
        });
    }

    /** A job of a restore ended (JobOutcome). The next step starts when the step is complete. */
    public static function jobFinished(AgentJob $job): void
    {
        $id = $job->payload[self::THEN] ?? null;
        if (! is_string($id)) {
            return;
        }
        $deleted = DeletedWebsite::lockForUpdate()->find($id);
        $website = Website::find($id);
        $rebuild = $deleted?->rebuild;
        if (! $website || ! is_array($rebuild) || ! in_array($job->id, $rebuild['jobs'] ?? [], true)) {
            return;
        }
        $jobs = AgentJob::whereIn('id', array_values($rebuild['jobs']))->get()->keyBy('id');
        if ($jobs->contains(fn (AgentJob $j) => in_array($j->state, [JobState::Queued, JobState::Running], true))) {
            return;
        }
        $failed = array_keys(array_filter($rebuild['jobs'], fn ($jobId) => $jobs->get($jobId)?->state !== JobState::Succeeded));
        if ($failed) {
            $first = $jobs->get($rebuild['jobs'][$failed[0]]);
            $rebuild['failed'] = $failed;
            $rebuild['error'] = ($first?->title ?? 'A job').': '.(($first ? JobResource::publicError($first) : null) ?? 'the job failed.');
            $deleted->update(['rebuild' => $rebuild]);

            return;
        }
        app(self::class)->advance($deleted, $website);
    }

    /** The next step, or the end of the restore. */
    private function advance(DeletedWebsite $deleted, Website $website): void
    {
        $next = self::STEPS[array_search($deleted->rebuild['step'], self::STEPS, true) + 1] ?? null;
        if ($next === null) {
            $deleted->delete();

            return;
        }
        $this->startStep($deleted, $website, $next);
    }

    /**
     * Sends the jobs of a step. A step with no jobs is complete at once.
     *
     * @param  list<string>|null  $only  the items to send again
     */
    private function startStep(DeletedWebsite $deleted, Website $website, string $step, ?array $only = null): void
    {
        $record = $deleted->record;
        $jobs = [];
        foreach ($only ?? $this->items($record, $website, $step) as $item) {
            if ($job = $this->send($record, $website, $item)) {
                $jobs[$item] = $job->id;
            }
        }
        $rebuild = $deleted->rebuild;
        $deleted->update(['rebuild' => [
            ...$rebuild,
            'step' => $step,
            'jobs' => $only !== null ? array_merge($rebuild['jobs'] ?? [], $jobs) : $jobs,
            'failed' => [],
            'error' => null,
        ]]);
        if (! $jobs) {
            $this->advance($deleted, $website);
        }
    }

    /**
     * The parts of a step: "website", "database:ID", "user:ID", "valkey:ID" (the password of
     * a Valkey user), "restore:website", "restore:ID" (a database on a different server),
     * "cron" and "sftp".
     *
     * @return list<string>
     */
    private function items(array $record, Website $website, string $step): array
    {
        return match ($step) {
            'website' => ['website'],
            'databases' => array_map(fn ($d) => 'database:'.$d['id'], $record['databases'] ?? []),
            'users' => array_values(array_filter(array_map(fn ($u) => $u['engine'] === Database::VALKEY
                ? (self::hashOf($record, $u) ? 'valkey:'.$u['id'] : null)
                : 'user:'.$u['id'], $record['users'] ?? []))),
            'data' => ['restore:website', ...array_values(array_filter(array_map(fn ($d) => $this->remoteRestore($record, $website, $d) ? 'restore:'.$d['id'] : null, $record['databases'] ?? [])))],
            'settings' => array_values(array_filter([
                $website->cronJobs()->exists() ? 'cron' : null,
                $website->sftp_enabled ? 'sftp' : null,
            ])),
            default => [],
        };
    }

    /** Sends the job of one part. It makes the record of a database or a user first. */
    private function send(array $record, Website $website, string $item): ?AgentJob
    {
        [$kind, $id] = array_pad(explode(':', $item, 2), 2, '');
        $mark = [self::THEN => $website->id, self::ITEM => $item];
        $by = fn (string $list) => collect($record[$list] ?? [])->firstWhere('id', $id);

        if ($kind === 'website') {
            if ($website->status === WebsiteStatus::Failed) {
                $website->moveTo(WebsiteStatus::Starting);
            }

            return $this->jobs->dispatch($website->server, AgentAction::CreateWebsite, JobDispatcher::websitePayload($website->fresh(['image', 'domains'])) + $mark, "Restore deleted website {$website->name}", $website);
        }
        if ($kind === 'database' && ($row = $by('databases'))) {
            $database = Database::find($id);
            if (! $database) {
                $database = new Database;
                $database->setRawAttributes(self::columns('databases', $row));
                $database->save();
            }
            // Reconnect deferred WordPress database foreign keys once each database row exists.
            foreach ($record['wordpress_sites'] ?? [] as $wp) {
                $links = [];
                if (($wp['database_id'] ?? null) === $database->id) {
                    $links['database_id'] = $database->id;
                }
                if (($wp['object_cache_database_id'] ?? null) === $database->id) {
                    $links['object_cache_database_id'] = $database->id;
                }
                if ($links !== [] && isset($wp['id'])) {
                    DB::table('wordpress_sites')->where('id', $wp['id'])->update($links);
                }
            }
            $server = DatabaseServer::with('server')->findOrFail($database->database_server_id);
            $valkey = $database->engine === Database::VALKEY;
            // A Valkey database always has a user with the same name.
            if ($valkey && ($user = collect($record['users'] ?? [])->where('engine', Database::VALKEY)->firstWhere('name', $database->name)) && ! DatabaseUser::find($user['id'])) {
                DB::table('database_users')->insert(self::columns('database_users', $user));
                self::insertGrants($record, $user['id']);
            }

            return $this->jobs->dispatch($server->server, AgentAction::CreateDatabase, array_filter([
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'engine' => $database->engine,
                'name' => $database->name,
                'user' => $valkey ? $database->name : null,
                'password' => $valkey ? Input::databasePassword() : null,
                'access' => $valkey ? 'website' : null,
                'databaseServer' => $server->forAgent(),
            ]) + $mark, "Restore database {$database->name}", $website, databaseServer: $server);
        }
        if (in_array($kind, ['user', 'valkey'], true) && ($row = $by('users'))) {
            if (! DatabaseUser::find($id)) {
                DB::table('database_users')->insert(self::columns('database_users', $row));
                self::insertGrants($record, $id);
            }
            $user = DatabaseUser::with(['databases', 'databaseServer.server'])->findOrFail($id);
            $hash = self::hashOf($record, $row);

            return $this->jobs->dispatch($user->databaseServer->server, AgentAction::SetDatabaseUser, array_filter([
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'engine' => $user->engine,
                'name' => $user->name,
                'passwordHash' => $hash,
                // A user with no hash in the backup gets a new password (notes).
                'password' => $hash === null ? Input::databasePassword() : null,
                'access' => $user->access,
                'create' => $kind === 'user',
                'grants' => array_map(fn ($g) => ['database' => $g['database'], 'privileges' => $g['privileges']], $user->grants()),
                'websiteDatabases' => $website->databases()->where(['engine' => $user->engine, 'database_server_id' => $user->database_server_id])->orderBy('name')->pluck('name')->all(),
                'databaseServer' => $user->databaseServer->forAgent(),
            ], fn ($v) => $v !== null) + $mark, "Restore database user {$user->name}", $website, databaseServer: $user->databaseServer);
        }
        if ($kind === 'restore' && $id === 'website') {
            $snapshot = self::newest($record, Snapshot::WEBSITE, $website->server_id);
            $databases = BackupController::fullRestoreDatabases($website, $snapshot, $website->server)['restore'];

            return $this->jobs->dispatch($website->server, AgentAction::Restore, [
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'snapshotId' => $snapshot->restic_id ?? $snapshot->id,
                'scope' => 'website',
                ...($databases ? ['databases' => $databases, 'customer' => $website->customer_id] : []),
                'deleteExtra' => false,
                'target' => BackupController::repository($website->server),
            ] + $mark, "Restore the files of {$website->name}".($databases ? ' with '.count($databases).' '.(count($databases) === 1 ? 'database' : 'databases') : ''), $website);
        }
        if ($kind === 'restore' && ($row = $by('databases')) && ($found = $this->remoteRestore($record, $website, $row))) {
            [$snapshot, $server] = $found;
            $item = "{$row['engine']}:{$row['name']}";

            return $this->jobs->dispatch($server, AgentAction::Restore, [
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'snapshotId' => $snapshot->restic_id ?? $snapshot->id,
                'scope' => 'database',
                'item' => $item,
                'dumpSha256' => $snapshot->dump_hashes[$item],
                'databaseServer' => $row['database_server_id'],
                'customer' => $website->customer_id,
                'extensions' => $snapshot->dump_extensions[$item] ?? [],
                'target' => BackupController::repository($server),
            ] + $mark, "Restore database {$row['name']}", $website);
        }
        if ($kind === 'cron') {
            return $this->jobs->dispatch($website->server, AgentAction::SetCronJobs, [
                'websiteId' => $website->id,
                'cronJobs' => $website->cronJobs()->get()->map(fn ($c) => CronJobController::payload($c))->all(),
            ] + $mark, 'Restore the cron jobs', $website);
        }
        if ($kind === 'sftp') {
            $shell = (bool) $website->sftp_shell && SessionAccess::keepsShell($website);
            if ($website->sftp_shell && ! $shell) {
                $website->update(['sftp_shell' => false]);
            }

            return $this->jobs->dispatch($website->server, AgentAction::SetSftp, [
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
                'enabled' => true,
                // The stored state of the SSH shell (JobDispatcher::sftpPayload).
                'shell' => $shell,
                'authorizedKeys' => $website->sftp_keys ?? [],
            ] + $mark, 'Restore SFTP access', $website);
        }

        return null;
    }

    /** The grants of a user to the databases that the website has again. */
    private static function insertGrants(array $record, string $userId): void
    {
        foreach (collect($record['grants'] ?? [])->where('database_user_id', $userId) as $grant) {
            if (Database::whereKey($grant['database_id'])->exists()) {
                DB::table('database_grants')->insert(self::columns('database_grants', $grant));
            }
        }
    }

    /**
     * A database of the website in a database server on a different server: the newest
     * backup of that server with a checked dump of it, and that server.
     *
     * @return array{0: Snapshot, 1: Server}|null
     */
    private function remoteRestore(array $record, Website $website, array $database): ?array
    {
        $server = DatabaseServer::find($database['database_server_id'] ?? '')?->server;
        if (! $server || $server->id === $website->server_id) {
            return null;
        }
        $snapshot = self::newest($record, Snapshot::DATABASES, $server->id, "{$database['engine']}:{$database['name']}");

        return $snapshot ? [$snapshot, $server] : null;
    }

    /**
     * The newest snapshot of a part in the repository of a server. With a database, the
     * snapshot must have a checked dump of it.
     */
    private static function newest(array $record, string $part, string $serverId, ?string $database = null): ?Snapshot
    {
        $row = collect($record['snapshots'] ?? [])
            ->filter(fn ($s) => ($s['part'] ?? Snapshot::WEBSITE) === $part && ($s['server_id'] ?? $serverId) === $serverId)
            ->filter(fn ($s) => $database === null || isset(json_decode((string) ($s['dump_hashes'] ?? ''), true)[$database]))
            ->sortByDesc('created_at')->first();

        return $row ? self::snapshotOf($row) : null;
    }

    /**
     * A snapshot from the record. The snapshots of the website go with the website, so the
     * panel has only the record of them until the restore.
     *
     * @param  array<string, mixed>  $row
     */
    private static function snapshotOf(array $row): Snapshot
    {
        return (new Snapshot)->newFromBuilder($row);
    }

    /** The password hash of a database user from the newest backup that has one. */
    private static function hashOf(array $record, array $user): ?string
    {
        $key = "{$user['engine']}:{$user['name']}";
        foreach (collect($record['snapshots'] ?? [])->sortByDesc('created_at') as $row) {
            $hash = self::snapshotOf($row)->user_hashes[$key] ?? null;
            if (is_string($hash) && Input::valid('databasePasswordHash', $hash)) {
                return $hash;
            }
        }

        return null;
    }

    /**
     * The parts that the restore cannot keep as they were, for the user.
     *
     * @return list<string>
     */
    private static function notes(array $record): array
    {
        $notes = [];
        foreach ($record['users'] ?? [] as $user) {
            if (! self::hashOf($record, $user)) {
                $notes[] = "The backup has no password hash of the database user {$user['name']}. The user gets a new password: set its password again in Databases.";
            }
        }
        if (collect($record['databases'] ?? [])->contains('engine', Database::VALKEY)) {
            $notes[] = 'A Valkey database can get a different number. Check the number in Databases, and change the configuration of the application if necessary.';
        }

        return $notes;
    }

    /**
     * The values of a row for the columns that the table has now.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function columns(string $table, array $row): array
    {
        self::$columns[$table] ??= Schema::getColumnListing($table);

        return array_intersect_key($row, array_flip(self::$columns[$table]));
    }
}
