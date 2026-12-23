<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\CronJobController;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DatabaseUser;
use App\Models\MailAlias;
use App\Models\Mailbox;
use App\Models\MailboxSnapshot;
use App\Models\MailDomain;
use App\Models\MeshTunnel;
use App\Models\Release;
use App\Models\Server;
use App\Models\ServerRecovery;
use App\Models\Snapshot;
use App\Models\User;
use App\Models\Website;
use App\Services\Dns\Zones;
use App\Services\Storage\StorageRecovery;
use App\Validation\Input;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * G04: recovers a lost server onto a different server (docs/installation.md#recover-a-lost-server).
 *
 * First the panel fences the lost server: the server gets the state "lost", and its agent
 * cannot report or get jobs again. Thus an old server that comes back does not serve old data.
 * Then the panel moves the records of the database servers and the websites to the new server,
 * the mail domains to the new mail server, and the storage instances to the new storage server.
 * The recovery has these steps. Each step sends its jobs. When all jobs of a step succeed, the
 * next step starts (jobFinished).
 *
 * 1. "databaseServers": the database servers (SetDatabaseServer).
 * 2. "websites": the containers and the directories of the websites (CreateWebsite).
 * 3. "storage": the storage instances with their buckets and keys, with no objects
 *    (Storage\StorageRecovery).
 * 4. "databases": the databases in the database servers.
 * 5. "users": the database users, with the password hashes from the newest backup.
 * 6. "data": the files and the databases from the newest backup in the repository of the
 *    lost server (Restore with "repositoryServer").
 * 7. "settings": the cron jobs and SFTP access.
 * 8. "mailDomains", 9. "mailboxes" (with new passwords) and the aliases, 10. "messages": the
 *    messages from the newest backup of each mailbox.
 *
 * A job that fails stops the recovery. "Try again" sends the jobs of that step that failed.
 */
final class ServerRecoveries
{
    /** The payload key of each job of a recovery: the ID of the recovery. */
    public const THEN = 'recovery';

    /** The payload key of the part of the recovery that a job makes, for example "website:ID". */
    public const ITEM = 'recoveryItem';

    /** The payload key of the server whose repository has the backup (AgentClient). */
    public const REPOSITORY = 'repositoryServer';

    public const STEPS = ['databaseServers', 'websites', 'storage', 'databases', 'users', 'data', 'settings', 'mailDomains', 'mailboxes', 'messages'];

    public function __construct(private JobDispatcher $jobs) {}

    /**
     * The parts of a server that a recovery makes again, and the newest backup of each part.
     *
     * @return array<string, mixed>
     */
    public static function plan(Server $server): array
    {
        $websites = $server->websites()->orderBy('name')->get();
        $databaseServers = DatabaseServer::where('server_id', $server->id)->where('status', '!=', DatabaseServer::REMOVING)->withCount('databases')->orderBy('name')->get();
        // The mail of a member of a mail cluster stays on the other members.
        $mailDomains = $server->mail_cluster_id === null ? $server->mailDomains()->where('status', '!=', MailDomain::REMOVING)->withCount('mailboxes')->orderBy('name')->get() : collect();
        $backup = fn (Website $w) => self::newestOfWebsite($w->id, $server->id)?->created_at?->toIso8601String();

        return [
            'serverId' => $server->id,
            'websites' => $websites->map(fn (Website $w) => ['id' => $w->id, 'name' => $w->name, 'customerId' => $w->customer_id, 'backupAt' => $backup($w)])->values()->all(),
            'databaseServers' => $databaseServers->map(fn (DatabaseServer $d) => ['id' => $d->id, 'name' => $d->name, 'engine' => $d->engine, 'customerId' => $d->customer_id, 'databases' => $d->databases_count])->values()->all(),
            'mailDomains' => $mailDomains->map(fn (MailDomain $m) => ['id' => $m->id, 'name' => $m->name, 'customerId' => $m->customer_id, 'mailboxes' => $m->mailboxes_count])->values()->all(),
            'mailCluster' => $server->mail_cluster_id !== null,
            'storageInstances' => StorageRecovery::plan($server),
            'storageServers' => StorageRecovery::targets($server),
        ];
    }

    /**
     * Fences the lost server and starts the recovery. The answer has the new password of each
     * mailbox. The panel keeps only the password hashes, until the mail server has them.
     *
     * @return array{recovery: ServerRecovery, passwords: list<array{address: string, password: string}>}
     *
     * @throws ValidationException
     */
    public function start(Server $server, ?Server $target, ?Server $mailServer, ?Server $storageServer, ?User $user): array
    {
        $this->check($server, $target, $mailServer, $storageServer);
        $target = self::needsTarget($server) ? $target : null;
        $answered = Zones::servers()->contains('id', $server->id);
        $passwords = [];
        $recovery = DB::transaction(function () use ($server, $target, $mailServer, $storageServer, $user, &$passwords) {
            // The fence: the agent of the lost server cannot report or get a job again. Its open
            // jobs fail, and the panel records each failure, for example a move to the server.
            // The server is not a name server or a member of the mesh after the recovery.
            $server->forceFill(['state' => 'lost', 'agent_token_hash' => null, 'dns' => false, 'mesh_public_key' => null])->save();
            MeshTunnel::where('server_a_id', $server->id)->orWhere('server_b_id', $server->id)->delete();
            // The locks are in the order of JobOutcome: the open jobs, then the storage instances.
            // The second query also gets a job that a change sent before the lock of its
            // storage instance.
            $open = fn () => AgentJob::where('server_id', $server->id)->whereIn('state', [JobState::Queued, JobState::Running]);
            $open()->orderBy('id')->lockForUpdate()->get();
            StorageRecovery::fence($server, $storageServer);
            foreach ($open()->orderBy('created_at')->get() as $job) {
                app(JobOutcome::class)->finish($job, JobState::Failed, 'The server is lost. The panel recovers its parts on a different server.');
            }

            $databaseServers = $target ? DatabaseServer::where('server_id', $server->id)->where('status', '!=', DatabaseServer::REMOVING)->orderBy('name')->get() : new Collection;
            foreach ($databaseServers as $d) {
                $port = DatabaseServers::freePort($d->customer_id, $target->id, $d->engine);
                if ($port === null) {
                    throw ValidationException::withMessages(['serverId' => "The customer of the database server {$d->name} has the maximum number of database servers of this engine on the server {$target->name}."]);
                }
                $d->update(['server_id' => $target->id, 'port' => $port, 'status' => DatabaseServer::STARTING, 'moving_to_server_id' => null]);
            }
            $websites = $target ? $server->websites()->orderBy('name')->get() : new Collection;
            foreach ($websites as $w) {
                $w->forceFill(['server_id' => $target->id, 'moving_to_server_id' => null, 'status' => WebsiteStatus::Starting->value])->save();
            }
            $mailboxes = [];
            $aliases = [];
            $domains = $mailServer ? $server->mailDomains()->where('status', '!=', MailDomain::REMOVING)->orderBy('name')->get() : collect();
            foreach ($domains as $domain) {
                $domain->update(['server_id' => $mailServer->id, 'status' => MailDomain::PENDING]);
                foreach ($domain->mailboxes()->where('status', '!=', MailDomain::REMOVING)->orderBy('local_part')->get() as $m) {
                    $password = Mail::password();
                    $mailboxes[$m->id] = Mail::hash($password);
                    $passwords[] = ['address' => "{$m->local_part}@{$domain->name}", 'password' => $password];
                    // The private key keeps the password from before the recovery.
                    $m->update(['status' => MailDomain::PENDING, ...($m->private_key ? ['key_password_current' => false] : [])]);
                }
                foreach (MailAlias::where('mail_domain_id', $domain->id)->where('status', '!=', MailDomain::REMOVING)->orderBy('local_part')->get() as $a) {
                    $aliases[] = $a->id;
                    $a->update(['status' => MailDomain::PENDING]);
                }
            }

            $storage = StorageRecovery::move($server, $storageServer);

            return ServerRecovery::create([
                'server_id' => $server->id, 'server_name' => $server->name, 'target_server_id' => $target?->id,
                'mail_server_id' => $domains->isNotEmpty() ? $mailServer?->id : null, 'storage_server_id' => $storage ? $storageServer?->id : null,
                'plan' => [
                    'databaseServers' => $databaseServers->modelKeys(), 'websites' => $websites->modelKeys(), 'mailDomains' => $domains->pluck('id')->all(),
                    'mailboxes' => $mailboxes, 'aliases' => $aliases, 'storageInstances' => $storage,
                ],
                'state' => ServerRecovery::RUNNING, 'jobs' => [], 'failed' => [], 'notes' => [], 'created_by' => $user?->id,
            ]);
        });
        // The DNS zones of the panel get the address of the new server, and lose the NS record
        // of the lost server. The tunnels change.
        foreach (Website::whereIn('id', $recovery->plan['websites'])->get() as $website) {
            app(Zones::class)->websiteMoved($website);
        }
        if ($answered) {
            app(Zones::class)->pushAll();
        }
        Mesh::refreshLater();
        $this->startStep($recovery, self::STEPS[0]);

        return ['recovery' => $recovery->fresh(), 'passwords' => $passwords];
    }

    /**
     * Sends again the jobs of the step that failed.
     *
     * @throws ValidationException
     */
    public function retry(ServerRecovery $recovery): ServerRecovery
    {
        if ($recovery->state !== ServerRecovery::FAILED) {
            throw ValidationException::withMessages(['server' => 'Only a recovery that failed can start again.']);
        }
        // The jobs of the step go to one server.
        $s = match ($recovery->step) {
            'storage' => $recovery->storageServer,
            'mailDomains', 'mailboxes', 'messages' => $recovery->mailServer,
            default => $recovery->target,
        };
        if ($s && ! in_array($s->state, Server::WORKING, true)) {
            throw ValidationException::withMessages(['server' => "The server {$s->name} is not available now. Wait until it reports again."]);
        }
        $recovery->update(['state' => ServerRecovery::RUNNING]);
        $failed = (array) $recovery->failed;
        $this->startStep($recovery, (string) $recovery->step, $recovery->step === 'storage' ? StorageRecovery::retried($failed) : $failed);

        return $recovery->fresh();
    }

    /** True when the lost server has websites or database servers: they need a server with the web role. */
    private static function needsTarget(Server $server): bool
    {
        return $server->websites()->exists() || DatabaseServer::where('server_id', $server->id)->where('status', '!=', DatabaseServer::REMOVING)->exists();
    }

    /** @throws ValidationException */
    private function check(Server $server, ?Server $target, ?Server $mailServer, ?Server $storageServer): void
    {
        if ($server->local) {
            throw ValidationException::withMessages(['server' => 'This server has the panel. Restore the panel from its backup instead.']);
        }
        if (ServerRecovery::where('server_id', $server->id)->exists()) {
            throw ValidationException::withMessages(['server' => 'A recovery of this server started.']);
        }
        if ($server->state !== 'offline') {
            throw ValidationException::withMessages(['server' => 'Only a server that is offline can be lost. When the server reports again, it is not lost.']);
        }
        // A move from the lost server cannot complete. It fails after its time limit.
        if ($server->websites()->whereNotNull('moving_to_server_id')->exists() || DatabaseServer::where('server_id', $server->id)->whereNotNull('moving_to_server_id')->exists()) {
            throw ValidationException::withMessages(['server' => 'A website or a database server moves from this server. Wait until the move fails, then try again.']);
        }
        $web = self::needsTarget($server);
        $mail = $server->mail_cluster_id === null && $server->mailDomains()->where('status', '!=', MailDomain::REMOVING)->exists();
        // The websites, the databases and the mailboxes come from the backups.
        if ($web || $mail) {
            BackupController::requireTarget();
        }
        if ($web && (! $target || $target->id === $server->id || ! in_array('web', $target->roles ?? [], true) || $target->state !== 'healthy')) {
            throw ValidationException::withMessages(['serverId' => 'This server has websites or database servers. Select a different server with the web role that is healthy.']);
        }
        foreach ($web ? DatabaseServer::where('server_id', $server->id)->distinct()->pluck('engine') : [] as $engine) {
            DatabaseServers::checkHost($target, $engine, 'serverId');
        }
        if ($mail && (! $mailServer || $mailServer->id === $server->id || $mailServer->state !== 'healthy' || $mailServer->mail_status !== 'running')) {
            throw ValidationException::withMessages(['mailServerId' => 'This server has mail domains. Select a different server with email that is healthy.']);
        }
        StorageRecovery::check($server, $storageServer);
    }

    /**
     * The server whose repository a job reads (AgentClient). Only a job of a recovery reads the
     * repository of a different server: the lost server of that recovery.
     */
    public static function repositoryOf(AgentJob $job): ?Server
    {
        $id = $job->payload[self::REPOSITORY] ?? null;
        $recovery = is_string($id) && is_string($job->payload[self::THEN] ?? null) ? ServerRecovery::find($job->payload[self::THEN]) : null;

        return $recovery && $recovery->server_id === $id ? Server::find($id) : null;
    }

    /** A job of a recovery ended (JobOutcome). The next step starts when the step is complete. */
    public static function jobFinished(AgentJob $job): void
    {
        $id = $job->payload[self::THEN] ?? null;
        if (! is_string($id)) {
            return;
        }
        $recovery = ServerRecovery::lockForUpdate()->find($id);
        if (! $recovery || $recovery->state !== ServerRecovery::RUNNING || ! in_array($job->id, $recovery->jobs, true)) {
            return;
        }
        $jobs = AgentJob::whereIn('id', array_values($recovery->jobs))->get()->keyBy('id');
        if ($jobs->contains(fn (AgentJob $j) => in_array($j->state, [JobState::Queued, JobState::Running], true))) {
            return;
        }
        $failed = array_keys(array_filter($recovery->jobs, fn ($jobId) => $jobs->get($jobId)?->state !== JobState::Succeeded));
        if ($failed) {
            $first = $jobs->get($recovery->jobs[$failed[0]]);
            $recovery->update([
                'state' => ServerRecovery::FAILED,
                'failed' => $failed,
                'error' => ($first?->title ?? 'A job').': '.(($first ? JobResource::publicError($first) : null) ?? 'the job failed.'),
            ]);

            return;
        }
        app(self::class)->advance($recovery);
    }

    /** The next step, or the end of the recovery. */
    private function advance(ServerRecovery $recovery): void
    {
        $next = self::STEPS[array_search($recovery->step, self::STEPS, true) + 1] ?? null;
        if ($next !== null) {
            $this->startStep($recovery, $next);

            return;
        }
        // The panel does not keep the password hashes of the mailboxes.
        $plan = $recovery->plan;
        $plan['mailboxes'] = array_fill_keys(array_keys($plan['mailboxes'] ?? []), null);
        $recovery->update(['state' => ServerRecovery::COMPLETE, 'plan' => $plan, 'finished_at' => now()]);
    }

    /**
     * Sends the jobs of a step. A step with no jobs is complete at once.
     *
     * @param  list<string>|null  $only  the items to send again
     */
    private function startStep(ServerRecovery $recovery, string $step, ?array $only = null): void
    {
        $jobs = [];
        $notes = $recovery->notes ?? [];
        foreach ($only ?? $this->items($recovery, $step, $notes) as $item) {
            if ($job = $this->send($recovery, $item)) {
                $jobs[$item] = $job->id;
            }
        }
        $recovery->update([
            'step' => $step,
            // "Try again": the jobs that failed go, and their new jobs take their place.
            'jobs' => $only !== null ? array_merge(array_diff_key($recovery->jobs ?? [], array_flip($only)), $jobs) : $jobs,
            'failed' => [],
            'error' => null,
            'notes' => array_values(array_unique($notes)),
        ]);
        if (! $jobs) {
            $this->advance($recovery);
        }
    }

    /**
     * The parts of a step. A part with no backup gets a note.
     *
     * @param  list<string>  $notes
     * @return list<string>
     */
    private function items(ServerRecovery $recovery, string $step, array &$notes): array
    {
        $plan = $recovery->plan;
        $lost = $recovery->server_id;
        $websites = Website::whereIn('id', $plan['websites'] ?? [])->orderBy('name')->get();
        $databases = fn () => Database::whereIn('database_server_id', $plan['databaseServers'] ?? [])->orderBy('name')->get();
        $prefix = fn (string $kind, iterable $ids) => collect($ids)->map(fn ($id) => "{$kind}:{$id}")->values()->all();

        switch ($step) {
            case 'databaseServers':
                return $prefix('databaseServer', $plan['databaseServers'] ?? []);
            case 'websites':
                return $prefix('website', $websites->modelKeys());
            case 'storage':
                return StorageRecovery::items($plan['storageInstances'] ?? [], $notes);
            case 'databases':
                return $prefix('database', $databases()->modelKeys());
            case 'users':
                $items = [];
                foreach (DatabaseUser::whereIn('database_server_id', $plan['databaseServers'] ?? [])->orderBy('name')->get() as $u) {
                    $hash = self::hashOf($u, $lost);
                    if ($u->engine !== Database::VALKEY) {
                        $items[] = "user:{$u->id}";
                    } elseif ($hash !== null) {
                        $items[] = "valkey:{$u->id}";
                    }
                    if ($hash === null) {
                        $notes[] = "The backup has no password hash of the database user {$u->name}. The user has a new password: set its password again in Databases.";
                    }
                }

                return $items;
            case 'data':
                $items = [];
                foreach ($websites as $w) {
                    if (self::newestOfWebsite($w->id, $lost)) {
                        $items[] = "restore:{$w->id}";
                    } else {
                        $notes[] = "The lost server has no backup of the files of {$w->name}. The website has no files.";
                    }
                }
                // A database of a website on a different server is in a backup of the databases.
                foreach ($databases()->whereNotIn('website_id', $websites->modelKeys()) as $d) {
                    $items[] = "databaseRestore:{$d->id}";
                }
                foreach ($databases()->whereIn('website_id', $websites->modelKeys())->where('engine', '!=', Database::VALKEY) as $d) {
                    $snapshot = self::newestOfWebsite($d->website_id, $lost);
                    if (! isset($snapshot?->dump_hashes["{$d->engine}:{$d->name}"])) {
                        $notes[] = "The newest backup has no dump of the database {$d->name}. The database is empty.";
                    }
                }

                return array_values(array_filter($items, fn ($i) => ! str_starts_with($i, 'databaseRestore:') || $this->databaseBackup(Database::find(substr($i, 16)), $lost, $notes)));
            case 'settings':
                return [
                    ...$prefix('cron', $websites->filter(fn (Website $w) => $w->cronJobs()->exists())->modelKeys()),
                    ...$prefix('sftp', $websites->filter(fn (Website $w) => (bool) $w->sftp_enabled)->modelKeys()),
                ];
            case 'mailDomains':
                return $prefix('mailDomain', $plan['mailDomains'] ?? []);
            case 'mailboxes':
                return [...$prefix('mailbox', array_keys($plan['mailboxes'] ?? [])), ...$prefix('alias', $plan['aliases'] ?? [])];
            case 'messages':
                $items = [];
                foreach (Mailbox::with('domain')->whereIn('id', array_keys($plan['mailboxes'] ?? []))->orderBy('local_part')->get() as $m) {
                    if (MailboxSnapshot::where(['mailbox_id' => $m->id, 'server_id' => $lost])->exists()) {
                        $items[] = "messages:{$m->id}";
                    } else {
                        $notes[] = "The lost server has no backup of the mailbox {$m->address()}. The mailbox is empty.";
                    }
                }

                return $items;
        }

        return [];
    }

    /** Sends the job of one part. */
    private function send(ServerRecovery $recovery, string $item): ?AgentJob
    {
        [$kind, $id] = array_pad(explode(':', $item, 2), 2, '');
        $mark = [self::THEN => $recovery->id, self::ITEM => $item];
        $lost = $recovery->server_id;
        // The backups are in the repository of the lost server. The row of the server stays.
        $repository = fn () => [self::REPOSITORY => $lost, 'target' => BackupController::repository(Server::findOrFail($lost))];

        if (str_starts_with($kind, 'storage')) {
            return StorageRecovery::send($kind, $id, $mark);
        }
        if ($kind === 'databaseServer' && ($d = DatabaseServer::with('server')->find($id))) {
            if ($d->status === DatabaseServer::FAILED) {
                $d->update(['status' => DatabaseServer::STARTING]);
            }

            return $this->jobs->dispatch($d->server, AgentAction::SetDatabaseServer, ['databaseServer' => $d->forAgent(), 'create' => true] + $mark,
                "Recover database server {$d->name}", databaseServer: $d);
        }
        if ($kind === 'website' && ($w = Website::find($id))) {
            if ($w->status === WebsiteStatus::Failed) {
                $w->moveTo(WebsiteStatus::Starting);
            }
            // The images that deploys built were on the lost server, not in the backups. The
            // website runs its own image until its next deploy builds one (ImageBuilds), and a
            // release with a built image cannot go live again.
            $w->update(['built_image' => null]);
            $w->releases()->where('state', Release::READY)->where('live', false)->whereNotNull('built_image')->update(['state' => Release::REMOVED]);

            return $this->jobs->dispatch($w->server, AgentAction::CreateWebsite, JobDispatcher::websitePayload($w->fresh(['image', 'domains'])) + $mark, "Recover website {$w->name}", $w);
        }
        if ($kind === 'database' && ($d = Database::with(['databaseServer.server', 'website'])->find($id)) && $d->website) {
            $valkey = $d->engine === Database::VALKEY;

            return $this->jobs->dispatch($d->databaseServer->server, AgentAction::CreateDatabase, array_filter([
                'websiteId' => $d->website_id,
                'unixUser' => $d->website->unix_user,
                'engine' => $d->engine,
                'name' => $d->name,
                // A Valkey database always has a user with the same name.
                'user' => $valkey ? $d->name : null,
                'password' => $valkey ? Input::databasePassword() : null,
                'access' => $valkey ? 'website' : null,
                'databaseServer' => $d->databaseServer->forAgent(),
            ]) + $mark, "Recover database {$d->name}", $d->website, databaseServer: $d->databaseServer);
        }
        if (in_array($kind, ['user', 'valkey'], true) && ($u = DatabaseUser::with(['databases', 'databaseServer.server', 'website'])->find($id)) && $u->website) {
            $hash = self::hashOf($u, $lost);

            return $this->jobs->dispatch($u->databaseServer->server, AgentAction::SetDatabaseUser, array_filter([
                'websiteId' => $u->website_id,
                'unixUser' => $u->website->unix_user,
                'engine' => $u->engine,
                'name' => $u->name,
                'passwordHash' => $hash,
                // A user with no hash in the backup gets a new password (notes).
                'password' => $hash === null ? Input::databasePassword() : null,
                'access' => $u->access,
                'create' => $kind === 'user',
                'grants' => array_map(fn ($g) => ['database' => $g['database'], 'privileges' => $g['privileges']], $u->grants()),
                'websiteDatabases' => $u->website->databases()->where(['engine' => $u->engine, 'database_server_id' => $u->database_server_id])->orderBy('name')->pluck('name')->all(),
                'databaseServer' => $u->databaseServer->forAgent(),
            ], fn ($v) => $v !== null) + $mark, "Recover database user {$u->name}", $u->website, databaseServer: $u->databaseServer);
        }
        if ($kind === 'restore' && ($w = Website::with('server')->find($id)) && ($snapshot = self::newestOfWebsite($w->id, $lost))) {
            $databases = BackupController::fullRestoreDatabases($w, $snapshot, $w->server)['restore'];

            return $this->jobs->dispatch($w->server, AgentAction::Restore, [
                'websiteId' => $w->id,
                'unixUser' => $w->unix_user,
                'snapshotId' => $snapshot->restic_id ?? $snapshot->id,
                'scope' => 'website',
                ...($databases ? ['databases' => $databases, 'customer' => $w->customer_id] : []),
                'deleteExtra' => false,
            ] + $repository() + $mark, "Recover the files of {$w->name}".($databases ? ' with '.count($databases).' '.(count($databases) === 1 ? 'database' : 'databases') : ''), $w);
        }
        if ($kind === 'databaseRestore' && ($d = Database::with(['databaseServer.server', 'website'])->find($id)) && $d->website) {
            $notes = [];
            $snapshot = $this->databaseBackup($d, $lost, $notes);
            $key = "{$d->engine}:{$d->name}";

            return $snapshot ? $this->jobs->dispatch($d->databaseServer->server, AgentAction::Restore, [
                'websiteId' => $d->website_id,
                'unixUser' => $d->website->unix_user,
                'snapshotId' => $snapshot->restic_id ?? $snapshot->id,
                'scope' => 'database',
                'item' => $key,
                'dumpSha256' => $snapshot->dump_hashes[$key],
                'databaseServer' => $d->database_server_id,
                'customer' => $d->website->customer_id,
            ] + $repository() + $mark, "Recover database {$d->name} from the backup", $d->website) : null;
        }
        if ($kind === 'cron' && ($w = Website::with('server')->find($id))) {
            return $this->jobs->dispatch($w->server, AgentAction::SetCronJobs, [
                'websiteId' => $w->id,
                'cronJobs' => $w->cronJobs()->get()->map(fn ($c) => CronJobController::payload($c))->all(),
            ] + $mark, "Recover the cron jobs of {$w->name}", $w);
        }
        if ($kind === 'sftp' && ($w = Website::with('server')->find($id))) {
            return $this->jobs->dispatch($w->server, AgentAction::SetSftp, [
                'websiteId' => $w->id,
                'unixUser' => $w->unix_user,
                'enabled' => true,
                // The stored state of the SSH shell (JobDispatcher::sftpPayload).
                'shell' => (bool) $w->sftp_shell,
                'authorizedKeys' => $w->sftp_keys ?? [],
            ] + $mark, "Recover SFTP access of {$w->name}", $w);
        }
        if ($kind === 'mailDomain' && ($m = MailDomain::with('server')->find($id))) {
            $m->update(['status' => MailDomain::PENDING]);

            return $this->jobs->dispatch($m->server, AgentAction::SetMailDomain, ['domain' => $m->name, 'mailDomainId' => $m->id] + $mark,
                "Recover mail domain {$m->name}", customerId: $m->customer_id);
        }
        if ($kind === 'mailbox' && ($m = Mailbox::with('domain.server')->find($id)) && is_string($hash = $recovery->plan['mailboxes'][$id] ?? null)) {
            $m->update(['status' => MailDomain::PENDING]);
            $key = is_string($m->public_key) && $m->public_key !== '' ? $m->public_key : null;

            return $this->jobs->dispatch($m->domain->server, AgentAction::SetMailbox, [
                'mailboxId' => $m->id, 'domain' => $m->domain->name, 'localPart' => $m->local_part, 'quotaBytes' => $m->quota_bytes,
                'passwordHash' => $hash, 'create' => true,
                ...($key ? ['setEncryption' => true, 'publicKey' => $key] : []),
            ] + $mark, "Recover mailbox {$m->address()}", customerId: $m->customer_id);
        }
        if ($kind === 'alias' && ($a = MailAlias::with('domain.server')->find($id))) {
            $a->update(['status' => MailDomain::PENDING]);

            return $this->jobs->dispatch($a->domain->server, AgentAction::SetMailAlias, [
                'mailAliasId' => $a->id, 'domain' => $a->domain->name, 'localPart' => $a->local_part, 'destinations' => $a->destinations, 'create' => true,
            ] + $mark, "Recover {$a->kind} {$a->address()}", customerId: $a->customer_id);
        }
        if ($kind === 'messages' && ($m = Mailbox::with('domain.server')->find($id))) {
            $snapshot = MailboxSnapshot::where(['mailbox_id' => $m->id, 'server_id' => $lost])->latest()->first();

            return $snapshot ? $this->jobs->dispatch($m->domain->server, AgentAction::RestoreMailbox, [
                'mailboxId' => $m->id, 'domain' => $m->domain->name, 'localPart' => $m->local_part,
                'backupId' => $snapshot->id,
                'snapshotId' => $snapshot->restic_id,
            ] + $repository() + $mark, "Recover the messages of {$m->address()}", customerId: $m->customer_id) : null;
        }

        return null;
    }

    /**
     * The newest backup of the files of a website in the repository of the lost server. A
     * snapshot of an earlier release has no server: it is a snapshot of the server of the
     * website at that time.
     */
    private static function newestOfWebsite(string $websiteId, string $lost): ?Snapshot
    {
        return Snapshot::where(['website_id' => $websiteId, 'part' => Snapshot::WEBSITE])
            ->where(fn ($q) => $q->where('server_id', $lost)->orWhereNull('server_id'))
            ->reorder()->orderByDesc('created_at')->first();
    }

    /**
     * The newest backup of the lost server with a checked dump of a database of a website on
     * a different server.
     *
     * @param  list<string>  $notes
     */
    private function databaseBackup(?Database $d, string $lost, array &$notes): ?Snapshot
    {
        if (! $d) {
            return null;
        }
        $key = "{$d->engine}:{$d->name}";
        $snapshot = Snapshot::where(['website_id' => $d->website_id, 'server_id' => $lost])->reorder()->orderByDesc('created_at')->get()
            ->first(fn (Snapshot $s) => isset($s->dump_hashes[$key]));
        if (! $snapshot && $d->engine !== Database::VALKEY) {
            $notes[] = "The lost server has no backup of the database {$d->name}. The database is empty.";
        }

        return $snapshot;
    }

    /** The password hash of a database user from the newest backup of the lost server. */
    private static function hashOf(DatabaseUser $user, string $lost): ?string
    {
        $key = "{$user->engine}:{$user->name}";
        foreach (Snapshot::where(['website_id' => $user->website_id, 'server_id' => $lost])->whereNotNull('user_hashes')->reorder()->orderByDesc('created_at')->get() as $s) {
            $hash = $s->user_hashes[$key] ?? null;
            if (is_string($hash) && Input::valid('databasePasswordHash', $hash)) {
                return $hash;
            }
        }

        return null;
    }
}
