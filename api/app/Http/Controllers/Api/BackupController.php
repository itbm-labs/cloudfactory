<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Snapshot;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Services\Audit;
use App\Services\Backups\BackupSchedule;
use App\Services\Backups\SftpCredentials;
use App\Services\DatabaseServers;
use App\Services\JobDispatcher;
use App\Services\WebsiteCopy;
use App\Services\WordPressPublish;
use App\Validation\Input;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** FR-901 to FR-903: backups and restore. */
class BackupController extends Controller
{
    use Concerns;

    public function __construct(private JobDispatcher $jobs) {}

    public function index(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);

        return response()->json(['data' => $website->snapshots()->limit(100)->get()->map(fn ($s) => [
            'id' => $s->id,
            'kind' => $s->kind,
            'sizeBytes' => $s->size_bytes,
            'databases' => $s->databases,
            // "website": the files and the databases on the server of the website.
            // "databases": only the databases in the database servers on a different server.
            'part' => $s->part ?? Snapshot::WEBSITE,
            'serverId' => $s->server_id ?? $website->server_id,
            'createdAt' => $s->created_at?->toIso8601String(),
        ])]);
    }

    public function store(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        self::requireTarget();
        self::refuseBusy($website);
        $job = self::start($this->jobs, $website, 'manual', "Back up {$website->name}");
        Audit::record($request, 'Backed up website', $website->name, $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /**
     * Adversarial review, findings A4-01 and A4-03: a website has one backup or restore at a
     * time, and none while one of its database servers moves to a different server.
     *
     * @throws ValidationException
     */
    public static function refuseBusy(Website $website): void
    {
        if ($moving = self::movingServerOf($website)) {
            DatabaseServers::refuseMoving($moving, 'website');
        }
        $open = AgentJob::where('website_id', $website->id)->whereIn('action', [AgentAction::Backup->value, AgentAction::Restore->value])
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
        if ($open) {
            throw ValidationException::withMessages(['website' => 'A backup or a restore of this website is in progress. Wait until it is complete.']);
        }
    }

    /** A database server of the website that moves to a different server now, or null. */
    public static function movingServerOf(Website $website): ?DatabaseServer
    {
        return DatabaseServer::where('status', DatabaseServer::MOVING)
            ->whereIn('id', $website->databases()->whereNotNull('database_server_id')->select('database_server_id'))->first();
    }

    /**
     * Starts a backup of a website. It gives the job of the server of the website.
     *
     * The agent of the server of the website makes the backup of the files and of the
     * databases on that server. A website can also have databases in a database server on a
     * different server. The agent of each such server makes a backup of these databases
     * only, in the repository of its server.
     */
    public static function start(JobDispatcher $jobs, Website $website, string $kind, string $title, array $extra = []): AgentJob
    {
        $payload = self::backupPayload($website, $kind) + $extra;
        $job = $jobs->dispatch($website->server, AgentAction::Backup, $payload, $title, $website);
        $remote = $website->backupDatabases()->with('databaseServer.server')->orderBy('name')->get()
            ->filter(fn ($d) => $d->databaseServer && $d->databaseServer->server_id !== $website->server_id)
            ->groupBy(fn ($d) => $d->databaseServer->server_id);
        foreach ($remote as $databases) {
            $server = $databases[0]->databaseServer->server;
            $jobs->dispatch($server, AgentAction::Backup, [
                // The excluded paths are paths of the files of the website.
                ...array_diff_key($payload, ['excludes' => true]),
                'databases' => $databases->map(fn ($d) => ['engine' => $d->engine, 'name' => $d->name, 'databaseServer' => $d->database_server_id])->values()->all(),
                'users' => self::backupUsers($website, $server->id),
                'target' => self::repository($server),
                'databasesOnly' => true,
                // The agent of a different server has no record of the website.
                'customer' => $website->customer_id,
            ], "{$title}: databases on {$server->name}", $website);
        }

        return $job;
    }

    /**
     * The databases of a website in a backup (Website::backupDatabases), in the database
     * servers on the server of the website.
     *
     * @return Collection<int, Database>
     */
    public static function localDatabases(Website $website)
    {
        return $website->backupDatabases()->whereHas('databaseServer', fn ($q) => $q->where('server_id', $website->server_id))->orderBy('name')->get()->values();
    }

    /**
     * G15: the database users of a website in the database servers on a server. The agent of
     * that server gives the password hash of each user with the backup (JobOutcome), so that
     * a restore of a deleted website can make each user again with the same password.
     *
     * @return list<array{engine: string, name: string, databaseServer: string}>
     */
    public static function backupUsers(Website $website, string $serverId): array
    {
        return $website->databaseUsers()->whereHas('databaseServer', fn ($q) => $q->where('server_id', $serverId))->orderBy('name')->get()
            ->map(fn ($u) => ['engine' => $u->engine, 'name' => $u->name, 'databaseServer' => $u->database_server_id])->values()->all();
    }

    /**
     * The payload of a backup. A scheduled backup also applies the retention policy (FR-902).
     *
     * Audit finding R8: the agent applies the policy only to the scheduled backups. For the
     * manual backups of a website, it keeps the newest ones.
     *
     * G18: the backup leaves out the excluded paths of the website (BackupSchedule).
     */
    public static function backupPayload(Website $website, string $kind): array
    {
        $retention = $kind === 'scheduled' ? BackupSchedule::retention($website) : ['last' => self::manualBackups()];

        return [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'kind' => $kind,
            // Each database with the ID of its database server. The agent of the server of the
            // website makes the backup, so the backup has only the databases in the database
            // servers on that server.
            'databases' => self::localDatabases($website)->map(fn ($d) => ['engine' => $d->engine, 'name' => $d->name, 'databaseServer' => $d->database_server_id])->all(),
            'users' => self::backupUsers($website, $website->server_id),
            'target' => self::repository($website->server),
            'retention' => $retention,
            'excludes' => BackupSchedule::excludes($website),
        ];
    }

    /**
     * Audit finding S2: the restic repository of a server. Each server has its own repository
     * below the backup target, and its own password (Server::backupPassword). A person who
     * has root access to one server can then not read the backups of the other servers.
     */
    public static function repository(Server $server): string
    {
        return self::serverTarget((string) (self::policy()['target'] ?? ''), $server->id);
    }

    /**
     * Adds "servers/ID" to the path of a restic repository. The forms are
     * "s3:host/bucket/path", "b2:bucket:path", "azure:container:/path", "gs:bucket:/path",
     * "rest:https://host:port/path", "sftp:user@host:/path" and "sftp://user@host:port//path".
     */
    public static function serverTarget(string $target, string $serverId): string
    {
        return self::childTarget($target, 'servers/'.$serverId);
    }

    /**
     * Adds a path to the path of a restic repository, for example "servers/ID" or "panel"
     * (serverTarget).
     */
    public static function childTarget(string $target, string $suffix): string
    {
        [$kind, $rest] = array_pad(explode(':', $target, 2), 2, '');
        if (in_array($kind, ['s3', 'rest', 'sftp'], true)) {
            return $kind.':'.rtrim($rest, '/').'/'.$suffix;
        }
        [$bucket, $path] = array_pad(explode(':', $rest, 2), 2, '');
        $path = rtrim($path, '/');
        // With no path, B2 has "b2:bucket:servers/ID". Azure and Google have a path from "/".
        $start = $path === '' ? ($kind === 'b2' ? '' : '/') : $path.'/';

        return "{$kind}:{$bucket}:{$start}{$suffix}";
    }

    /**
     * G05: the restic repository of the panel backups. The recovery key of the panel server
     * encrypts it, not a password of the panel (App\Services\Backups\PanelBackups).
     */
    public static function panelRepository(): string
    {
        return self::childTarget((string) (self::policy()['target'] ?? ''), 'panel');
    }

    /** The number of manual backups that the panel keeps for each website. */
    public static function manualBackups(): int
    {
        return max(1, (int) config('cloudfactory.manual_backups', 10));
    }

    /**
     * A backup or a restore needs a backup target. Without one, the job would fail on the agent.
     *
     * @throws ValidationException
     */
    public static function requireTarget(): void
    {
        if (! self::hasTarget()) {
            throw ValidationException::withMessages(['target' => 'No backup target is set. An administrator sets it in Backups.']);
        }
    }

    /**
     * FR-903: restore a full website, one database or one file. A mailbox has its own backups
     * (MailBackupController).
     *
     * G18: a full restore also restores the databases of the snapshot, unless includeDatabases
     * is false. The response names the databases that the restore does not include, with the
     * reason.
     */
    public function restore(Request $request, string $websiteId, string $snapshotId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        PlanFeatures::requireForOwner($request->user(), $website, 'self_restore');
        $snapshot = $website->snapshots()->findOrFail($snapshotId);
        $data = $request->validate([
            'scope' => ['required', Rule::in(['website', 'database', 'file'])],
            'item' => ['required_unless:scope,website', 'nullable', 'string', 'max:1024'],
            // Audit finding R8: a full restore can remove the files that are not in the backup,
            // for example the files that an attacker added.
            'removeNewFiles' => ['sometimes', 'boolean', 'prohibited_unless:scope,website'],
            'includeDatabases' => ['sometimes', 'boolean', 'prohibited_unless:scope,website'],
        ]);
        $withDatabases = $data['scope'] === 'website' && ($data['includeDatabases'] ?? true) && $snapshot->databases;
        // Adversarial review, finding X1-03: a restore changes the databases or the files.
        $needs = match ($data['scope']) {
            'database' => ['databases:write'],
            'file' => ['websites:write'],
            default => $withDatabases ? ['websites:write', 'databases:write'] : ['websites:write'],
        };
        foreach ($needs as $scope) {
            abort_unless($request->user()->tokenCan($scope), 403, "This restore needs a token with the scope {$scope}.");
        }
        $removeNewFiles = (bool) ($data['removeNewFiles'] ?? false);
        $dumpHash = $databaseServer = null;
        // A snapshot with only databases is in the repository of a different server. The
        // agent of that server restores a database from it.
        $partOnly = $snapshot->part === Snapshot::DATABASES;
        // A snapshot from before the website moved is in the repository of its old server.
        // The files of the website are on the new server now, so the agent of the old server
        // restores only a database from it.
        $moved = ! $partOnly && $snapshot->server_id !== null && $snapshot->server_id !== $website->server_id;
        $server = $partOnly || $moved ? Server::findOrFail($snapshot->server_id) : $website->server;
        if ($partOnly && $data['scope'] !== 'database') {
            throw ValidationException::withMessages(['scope' => 'This backup has only databases. Select a database to restore.']);
        }
        if ($moved && $data['scope'] !== 'database') {
            throw ValidationException::withMessages(['scope' => "This backup is from the server {$server->name}, from before the website moved. The panel can restore only a database from it."]);
        }
        if ($data['scope'] === 'database') {
            $request->validate(['item' => [Rule::in($snapshot->databases)]]);
            // CF-06: the agent restores a dump only when its hash agrees with the hash from the backup.
            $dumpHash = $snapshot->dump_hashes[$data['item']] ?? null;
            if (! $dumpHash) {
                throw ValidationException::withMessages(['item' => 'This backup has no checked dump of the database.']);
            }
            // The agent restores the dump into the database server that has the database now.
            [$engine, $name] = array_pad(explode(':', $data['item'], 2), 2, '');
            $database = $website->databases()->where(['engine' => $engine, 'name' => $name])->first();
            if (! $database) {
                throw ValidationException::withMessages(['item' => "This website does not have the database {$name} now. Make a database with this name, then restore the backup."]);
            }
            $databaseServer = $database->database_server_id;
            // The agent that has the backup restores it. It can restore only into a database
            // server on its own server.
            if ($database->databaseServer->server_id !== $server->id) {
                throw ValidationException::withMessages(['item' => "The database {$name} is now in a database server on a different server from this backup. The panel cannot restore it from this backup."]);
            }
        }
        if ($data['scope'] === 'file') {
            $request->validate(['item' => [Input::rule('restorePath')]]);
        }
        ['restore' => $databases, 'skipped' => $skipped] = $withDatabases ? self::fullRestoreDatabases($website, $snapshot, $server) : ['restore' => [], 'skipped' => []];
        self::requireTarget();
        $what = $data['scope'] === 'website' ? 'full website' : $data['item'];
        $names = implode(', ', array_map(fn ($d) => $d['name'], $databases));
        self::refuseBusy($website);
        // The job of a staging copy or a clone reads the files and the databases of the website.
        if (WebsiteCopy::copyingFrom($website)) {
            throw ValidationException::withMessages(['website' => 'The panel makes a staging copy or a clone of this website now. Wait until it is complete.']);
        }
        // The publish of a staging copy reads the copy and changes its live site.
        if (WordPressPublish::running($website)) {
            throw ValidationException::withMessages(['website' => 'The panel publishes a staging copy now. Wait until it is complete.']);
        }
        $job = $this->jobs->dispatch($server, AgentAction::Restore, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'snapshotId' => $snapshot->restic_id ?? $snapshot->id,
            'scope' => $data['scope'],
            'item' => $data['item'] ?? null,
            'dumpSha256' => $dumpHash,
            // The PostgreSQL extensions that the dump does not have (DatabaseExtensions::ofDumps).
            ...($databaseServer ? ['databaseServer' => $databaseServer, 'customer' => $website->customer_id, 'extensions' => $snapshot->dump_extensions[$data['item']] ?? []] : []),
            ...($databases ? ['databases' => $databases, 'customer' => $website->customer_id] : []),
            'deleteExtra' => $removeNewFiles,
            'target' => self::repository($server),
        ], "Restore {$what}".($databases ? ' with '.count($databases).' '.(count($databases) === 1 ? 'database' : 'databases') : ''), $website);
        Audit::record($request, 'Restored from backup', "{$website->name} {$what}".($names !== '' ? " with the databases {$names}" : '').($removeNewFiles ? ', new files removed' : ''), $website->customer_id);

        return response()->json([
            'job' => new JobResource($job),
            'databases' => array_map(fn ($d) => "{$d['engine']}:{$d['name']}", $databases),
            'skippedDatabases' => $skipped,
        ], 202);
    }

    /**
     * G18: the databases of a full restore. The agent of the server of the snapshot restores
     * each database of the snapshot that the website has now, in a database server on that
     * server, with the dump hash from the backup. The other databases are in "skipped", with
     * the reason.
     *
     * @return array{restore: list<array{engine: string, name: string, dumpSha256: string, databaseServer: string}>, skipped: list<array{database: string, reason: string}>}
     */
    public static function fullRestoreDatabases(Website $website, Snapshot $snapshot, Server $server): array
    {
        $restore = $skipped = [];
        $current = $website->databases()->with('databaseServer')->get()->keyBy(fn ($d) => "{$d->engine}:{$d->name}");
        foreach ($snapshot->databases ?? [] as $item) {
            $database = $current[$item] ?? null;
            $hash = $snapshot->dump_hashes[$item] ?? null;
            $reason = match (true) {
                ! $database => 'The website does not have this database now. Make a database with this name, then restore the database from this backup.',
                ! $database->databaseServer || $database->databaseServer->server_id !== $server->id => 'The database is now in a database server on a different server. Restore it from a backup of that server.',
                ! $hash => 'The backup has no checked dump of this database.',
                default => null,
            };
            if ($reason !== null) {
                $skipped[] = ['database' => $item, 'reason' => $reason];

                continue;
            }
            $restore[] = ['engine' => $database->engine, 'name' => $database->name, 'dumpSha256' => $hash, 'databaseServer' => $database->database_server_id]
                // The PostgreSQL extensions that the dump does not have (DatabaseExtensions::ofDumps).
                + (($extensions = $snapshot->dump_extensions[$item] ?? []) ? ['extensions' => $extensions] : []);
        }

        return ['restore' => $restore, 'skipped' => $skipped];
    }

    /** The policy. The credentials are not in the response: only their names (write-only). */
    public function showPolicy(Request $request): JsonResponse
    {
        // Audit finding S9: a customer sees when the backups run and how long they stay. The
        // address of the object storage and the names of its credentials are for administrators.
        if (! $request->user()->isAdministrator()) {
            return response()->json(array_intersect_key(self::presentPolicy(), array_flip(['daily', 'weekly', 'monthly', 'hourly', 'time', 'manual'])));
        }

        return response()->json(self::presentPolicy());
    }

    private static function presentPolicy(): array
    {
        return self::policy() + ['manual' => self::manualBackups(), 'credentialNames' => array_keys(self::credentials()), 'servers' => self::serverKeys()];
    }

    /**
     * Second audit, finding F08: each server that has a repository, with the names of the
     * credentials of its own key. A server with no names uses the shared key in the policy.
     *
     * @return list<array{serverId: string, server: string, repository: ?string, credentialNames: list<string>}>
     */
    private static function serverKeys(): array
    {
        $hasTarget = self::hasTarget();

        return self::repositoryServers()->orderBy('name')->get()->map(fn (Server $s) => [
            'serverId' => $s->id,
            'server' => $s->name,
            'repository' => $hasTarget ? self::repository($s) : null,
            'credentialNames' => array_keys($s->backupCredentials()),
        ])->all();
    }

    /**
     * The servers that have a restic repository: the servers with the role "web" (websites)
     * or "email" (mailboxes).
     */
    public static function repositoryServers(): Builder
    {
        return Server::where(fn (Builder $q) => $q->whereJsonContains('roles', 'web')->orWhereJsonContains('roles', 'email'));
    }

    /**
     * Sets the key of one server for the object storage. The storage provider must limit the
     * key to the repository of the server. The panel sends the key to that server only.
     */
    public function updateServerCredentials(Request $request, string $serverId): JsonResponse
    {
        $server = self::repositoryServers()->findOrFail($serverId);
        $data = $request->validate([
            'credentials' => ['required', 'array', 'min:1'],
            'credentials.*' => ['string', 'max:8192'],
        ]);
        $server->setBackupCredentials(self::checkCredentials($data['credentials'], true));
        Audit::record($request, 'Set storage key of server', $server->name);

        return response()->json(self::presentPolicy());
    }

    /** Removes the key of one server. The server then uses the shared key in the policy. */
    public function destroyServerCredentials(Request $request, string $serverId): JsonResponse
    {
        $server = self::repositoryServers()->findOrFail($serverId);
        $server->setBackupCredentials([]);
        Audit::record($request, 'Removed storage key of server', $server->name);

        return response()->json(self::presentPolicy());
    }

    /**
     * Checks the names and the values of the credentials of the backup target, and gives the
     * values that the panel keeps. The SSH key and the known hosts of an SFTP server have more
     * than one line. Each other value is on one line.
     *
     * G18: with an SFTP target, a new set of credentials must have the SSH key and the known
     * hosts. With $complete, the set must have them also when the target is not new.
     *
     * @param  array<string, string>  $credentials
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    private static function checkCredentials(array $credentials, bool $complete = false, ?string $target = null): array
    {
        foreach ($credentials as $key => $value) {
            if (! in_array($key, self::CREDENTIAL_NAMES, true)) {
                throw ValidationException::withMessages(["credentials.{$key}" => 'Use one of: '.implode(', ', self::CREDENTIAL_NAMES).'.']);
            }
            $credentials[$key] = match ($key) {
                'SFTP_PRIVATE_KEY' => SftpCredentials::privateKey($value),
                'SFTP_KNOWN_HOSTS' => SftpCredentials::knownHosts($value),
                default => $value,
            };
            if (! in_array($key, SftpCredentials::NAMES, true) && (strlen($value) > 4096 || preg_match('/[\r\n\0]/', $value))) {
                throw ValidationException::withMessages(["credentials.{$key}" => 'Enter a value of up to 4096 characters on one line.']);
            }
        }
        $target ??= (string) (self::policy()['target'] ?? '');
        if (str_starts_with($target, 'sftp:') && ($complete || $credentials !== [])) {
            SftpCredentials::requireBoth($credentials);
        }

        return $credentials;
    }

    /**
     * The restic repository and the repository password of each server that has websites or
     * mailboxes.
     * An administrator needs them to restore with restic directly, for example when the panel
     * is lost. The panel keeps the passwords encrypted and sends each one only to its server.
     */
    public function showRepositoryPassword(Request $request): JsonResponse
    {
        AuthController::refusePlugin($request);
        // Adversarial review, finding A9-02: the password opens the backups of all customers.
        // A token that can only read backups does not get it.
        abort_unless($request->user()->tokenCan('backups:write'), 403, 'This request needs a token with the scope backups:write.');
        Audit::record($request, 'Viewed backup repository passwords', 'restic repositories');
        $hasTarget = self::hasTarget();

        return response()->json([
            'repositories' => self::repositoryServers()->orderBy('name')->get()->map(fn (Server $s) => [
                'serverId' => $s->id,
                'server' => $s->name,
                'repository' => $hasTarget ? self::repository($s) : null,
                'password' => $s->backupPassword(),
            ])->all(),
        ]);
    }

    /** FR-902: the administrator sets the retention policy. */
    public function updatePolicy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'daily' => ['required', 'integer', 'between:0,365'],
            'weekly' => ['required', 'integer', 'between:0,520'],
            'monthly' => ['required', 'integer', 'between:0,240'],
            // G18: the hours in which the panel keeps each scheduled backup of a website with
            // more than one backup each day. An earlier backup follows the daily policy.
            'hourly' => ['sometimes', 'integer', 'between:0,168'],
            'time' => ['required', 'date_format:H:i'],
            // The restic repository format, for example "s3:s3.amazonaws.com/bucket/path" or
            // "sftp:user@host:/path".
            'target' => ['required', 'string', Input::rule('backupTarget')],
            // The credentials of the backup target: the environment variables of restic, and
            // the SSH key of an SFTP server. Null keeps the credentials. An empty object
            // removes them.
            'credentials' => ['sometimes', 'nullable', 'array'],
            'credentials.*' => ['string', 'max:8192'],
        ]);
        $credentials = self::checkCredentials($data['credentials'] ?? [], false, $data['target']);
        if (array_key_exists('credentials', $data) && $data['credentials'] !== null) {
            // The credentials are encrypted at rest with the application key.
            Setting::put('backup_credentials', Crypt::encryptString(json_encode((object) $credentials)));
        }
        unset($data['credentials']);
        $data['hourly'] ??= (int) self::policy()['hourly'];
        Setting::put('backup_policy', $data);
        Audit::record($request, 'Changed backup policy', "{$data['daily']} daily, {$data['weekly']} weekly, {$data['monthly']} monthly");

        return response()->json(self::presentPolicy());
    }

    /** True when the policy has a valid backup target (the input rule "backupTarget"). */
    public static function hasTarget(): bool
    {
        return Input::valid('backupTarget', (string) (self::policy()['target'] ?? ''));
    }

    /**
     * The credentials that the agent accepts (agent/internal/actions/data.go and
     * backup_targets.go): the environment variables of restic, and the SSH key of an SFTP server.
     */
    public const CREDENTIAL_NAMES = [
        'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_DEFAULT_REGION',
        'B2_ACCOUNT_ID', 'B2_ACCOUNT_KEY',
        'AZURE_ACCOUNT_NAME', 'AZURE_ACCOUNT_KEY', 'AZURE_ACCOUNT_SAS',
        'GOOGLE_PROJECT_ID', 'GOOGLE_ACCESS_TOKEN',
        'RESTIC_REST_USERNAME', 'RESTIC_REST_PASSWORD',
        'SFTP_PRIVATE_KEY', 'SFTP_KNOWN_HOSTS',
    ];

    /** The policy, with the default value of each field that the administrator did not set. */
    public static function policy(): array
    {
        return [...config('cloudfactory.backups'), ...Setting::get('backup_policy', [])];
    }

    /** @return array<string, string> */
    public static function credentials(): array
    {
        $value = Setting::get('backup_credentials');
        if (! is_string($value)) {
            return [];
        }

        return (array) json_decode(Crypt::decryptString($value), true);
    }

    /**
     * Second audit, finding F08: the credentials of the backup target that a server gets
     * with a backup job. A server with its own key gets only that key.
     *
     * @return array<string, string>
     */
    public static function credentialsFor(Server $server): array
    {
        $own = $server->backupCredentials();

        return $own !== [] ? $own : self::credentials();
    }

    /**
     * True when each server that has a repository can get credentials: the shared key is
     * set, or each of these servers has its own key.
     */
    public static function hasCredentials(): bool
    {
        if (self::credentials() !== []) {
            return true;
        }

        return self::repositoryServers()->exists() && ! self::repositoryServers()->whereNull('backup_credentials')->exists();
    }
}
