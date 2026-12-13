<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\CronJob;
use App\Models\Customer;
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
use App\Models\Setting;
use App\Models\Snapshot;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Models\StorageKey;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\Dns\Zones;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\ServerRecoveries;
use App\Services\Storage\StorageKeys;
use App\Services\Storage\StorageOutcome;
use App\Services\Storage\StorageWebsites;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** G04: the recovery of a lost server onto different servers from the newest backups. */
class ServerRecoveryTest extends TestCase
{
    private const MARIA_HASH = '*6BB4837EB74329105EE4568DDA7DC67ED2CA2AD9';

    private Customer $customer;

    private Server $lost;

    private Server $target;

    private Server $mail;

    private Website $website;

    private Website $other;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.example.com/bucket']);
    }

    private function finish(string $jobId, JobState $state = JobState::Succeeded, array $result = []): AgentJob
    {
        $job = AgentJob::findOrFail($jobId);
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'failed' : null, $result);

        return $job->fresh();
    }

    /** Finishes each open job of an action, and gives the jobs. */
    private function finishAll(AgentAction $action, JobState $state = JobState::Succeeded, array $result = []): array
    {
        $jobs = AgentJob::where(['action' => $action->value])->whereIn('state', ['queued', 'running'])->orderBy('created_at')->get();
        $this->assertNotEmpty($jobs, "no open {$action->value} job");

        return $jobs->map(fn (AgentJob $j) => $this->finish($j->id, $state, $result))->all();
    }

    /** @return list<string> the actions of the open jobs */
    private function open(): array
    {
        return AgentJob::whereIn('state', ['queued', 'running'])->orderBy('action')->pluck('action')->map(fn ($a) => $a->value)->all();
    }

    /**
     * A lost server with a website, two database servers, a mail domain and their backups. The
     * second database server has a database of a website on a different server.
     */
    private function lostServer(): void
    {
        $this->customer = $this->customer();
        $this->lost = $this->server(['name' => 'web-1', 'roles' => ['web', 'email'], 'state' => 'offline', 'mail_hostname' => 'mail.web-1.example', 'mail_status' => 'running', 'agent_token_hash' => hash('sha256', 'cfa_old')]);
        $this->target = $this->server(['name' => 'web-2', 'certificate_pem' => 'x', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $this->mail = $this->server(['name' => 'mail-2', 'roles' => ['email'], 'mail_hostname' => 'mail.mail-2.example', 'mail_status' => 'running']);
        $image = $this->image();
        $this->website = $this->website($this->customer, $this->lost, $image, 'acme.example', ['sftp_enabled' => true, 'sftp_keys' => ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl owner']]);
        $this->other = $this->website($this->customer, $this->server(['name' => 'web-3']), $image, 'blog.example');
        $user = $this->website->unix_user;
        $blogUser = $this->other->unix_user;

        $maria = $this->databaseServerOf($this->website);
        $postgres = $this->databaseServerOf($this->other, 'postgresql', ['server_id' => $this->lost->id]);
        $shop = Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => "{$user}_shop", 'database_server_id' => $maria->id]);
        $shopUser = DatabaseUser::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => "{$user}_shop", 'access' => 'website', 'database_server_id' => $maria->id]);
        $shopUser->databases()->attach($shop->id, ['privileges' => 'readwrite']);
        $blog = Database::create(['website_id' => $this->other->id, 'engine' => 'postgresql', 'name' => "{$blogUser}_blog", 'database_server_id' => $postgres->id]);
        $blogDbUser = DatabaseUser::create(['website_id' => $this->other->id, 'engine' => 'postgresql', 'name' => "{$blogUser}_blog", 'access' => 'website', 'database_server_id' => $postgres->id]);
        $blogDbUser->databases()->attach($blog->id, ['privileges' => 'readwrite']);
        CronJob::create(['website_id' => $this->website->id, 'schedule' => '*/5 * * * *', 'command' => 'php artisan schedule:run', 'enabled' => true]);

        Snapshot::create(['website_id' => $this->website->id, 'kind' => 'scheduled', 'restic_id' => 'aaa11111', 'server_id' => $this->lost->id, 'part' => Snapshot::WEBSITE,
            'databases' => ["mariadb:{$user}_shop"], 'dump_hashes' => ["mariadb:{$user}_shop" => str_repeat('a', 64)], 'user_hashes' => ["mariadb:{$user}_shop" => self::MARIA_HASH]]);
        Snapshot::create(['website_id' => $this->other->id, 'kind' => 'scheduled-databases', 'restic_id' => 'bbb22222', 'server_id' => $this->lost->id, 'part' => Snapshot::DATABASES,
            'databases' => ["postgresql:{$blogUser}_blog"], 'dump_hashes' => ["postgresql:{$blogUser}_blog" => str_repeat('b', 64)]]);
        Snapshot::query()->update(['created_at' => now()->subHours(5)]);

        $domain = MailDomain::create(['customer_id' => $this->customer->id, 'name' => 'acme.example', 'server_id' => $this->lost->id, 'status' => MailDomain::ACTIVE, 'records' => []]);
        $info = Mailbox::create(['customer_id' => $this->customer->id, 'mail_domain_id' => $domain->id, 'local_part' => 'info', 'quota_bytes' => 2 * 1024 ** 3, 'status' => MailDomain::ACTIVE,
            'encryption' => true, 'public_key' => 'PUBLIC KEY', 'private_key' => 'PRIVATE KEY', 'key_password_current' => true]);
        Mailbox::create(['customer_id' => $this->customer->id, 'mail_domain_id' => $domain->id, 'local_part' => 'press', 'quota_bytes' => 1024 ** 3, 'status' => MailDomain::ACTIVE]);
        MailAlias::create(['customer_id' => $this->customer->id, 'mail_domain_id' => $domain->id, 'local_part' => 'sales', 'kind' => 'alias', 'destinations' => ['info@acme.example'], 'status' => MailDomain::ACTIVE]);
        MailboxSnapshot::create(['mailbox_id' => $info->id, 'address' => 'info@acme.example', 'server_id' => $this->lost->id, 'kind' => 'scheduled',
            'restic_id' => str_repeat('ab', 32), 'size_bytes' => 2048, 'messages' => 12]);
    }

    public function test_an_administrator_recovers_a_lost_server_onto_other_servers(): void
    {
        $this->lostServer();
        $this->actingWith($this->user());
        $user = $this->website->unix_user;
        $blogUser = $this->other->unix_user;
        // The lost server is a name server and has a tunnel.
        $this->lost->update(['roles' => ['web', 'email', 'dns'], 'dns' => true, 'dns_name' => 'ns2.hosting.example']);
        $this->dnsServer('ns1.hosting.example');
        MeshTunnel::create(['server_a_id' => $this->lost->id, 'server_b_id' => $this->target->id, 'preshared_key' => base64_encode(random_bytes(32)), 'pinned' => true]);
        // A job that waited for the lost server.
        $waiting = app(JobDispatcher::class)->dispatch($this->lost, AgentAction::SetCronJobs, ['websiteId' => $this->website->id, 'cronJobs' => []], 'Change the cron jobs', $this->website);

        $this->getJson("/api/v1/servers/{$this->lost->id}/recovery")->assertOk()
            ->assertJsonPath('recovery', null)
            ->assertJsonPath('plan.websites.0.name', 'acme.example')
            ->assertJsonPath('plan.websites.0.backupAt', Snapshot::where('restic_id', 'aaa11111')->sole()->created_at->toIso8601String())
            ->assertJsonPath('plan.databaseServers.*.name', ['mariadb-1', 'postgresql-1'])
            ->assertJsonPath('plan.mailDomains.0.mailboxes', 2)
            ->assertJsonPath('plan.mailCluster', false);

        $response = $this->postJson("/api/v1/servers/{$this->lost->id}/recovery", ['serverId' => $this->target->id, 'mailServerId' => $this->mail->id])->assertAccepted()
            ->assertJsonPath('recovery.state', 'running')
            ->assertJsonPath('recovery.step', 'databaseServers')
            ->assertJsonPath('recovery.targetServerName', 'web-2')
            ->assertJsonPath('recovery.mailServerName', 'mail-2')
            ->assertJsonPath('recovery.websites', 1)
            ->assertJsonPath('recovery.mailboxes', 2)
            ->assertJsonPath('mailboxPasswords.*.address', ['info@acme.example', 'press@acme.example']);
        $passwords = collect($response->json('mailboxPasswords'))->pluck('password', 'address');
        $this->assertSame(20, strlen($passwords['info@acme.example']));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Started recovery of lost server', 'target' => 'web-1 to web-2, mail to mail-2']);

        // The fence: the agent of the lost server cannot report, and its open jobs failed.
        $this->lost->refresh();
        $this->assertSame('lost', $this->lost->state);
        $this->assertNull($this->lost->agent_token_hash);
        $this->assertSame(JobState::Failed, $waiting->fresh()->state);
        $this->assertSame(['ns1.hosting.example'], Zones::nameServers());
        $this->assertFalse(MeshTunnel::exists());
        // The records are on the new servers.
        $this->assertSame([$this->target->id, 'starting'], [$this->website->fresh()->server_id, $this->website->fresh()->status->value]);
        $this->assertSame([$this->target->id], DatabaseServer::distinct()->pluck('server_id')->all());
        $this->assertSame([$this->mail->id, MailDomain::PENDING], [MailDomain::sole()->server_id, MailDomain::sole()->status]);
        $info = Mailbox::where('local_part', 'info')->sole();
        $this->assertSame(MailDomain::PENDING, $info->status);
        // The private key keeps the password from before the recovery.
        $this->assertFalse((bool) $info->key_password_current);

        // 1. The database servers.
        $this->assertSame(['SetDatabaseServer', 'SetDatabaseServer'], $this->open());
        $jobs = $this->finishAll(AgentAction::SetDatabaseServer);
        $this->assertSame($this->target->id, $jobs[0]->server_id);
        $this->assertTrue($jobs[0]->payload['create']);
        $this->assertSame(DatabaseServer::RUNNING, DatabaseServer::first()->status);
        // 2. The website.
        [$create] = $this->finishAll(AgentAction::CreateWebsite);
        $this->assertSame('Recover website acme.example', $create->title);
        $this->assertSame('running', $this->website->fresh()->status->value);
        // 3. The databases, 4. the users with the hash from the backup, or a new password.
        $this->assertCount(2, $this->finishAll(AgentAction::CreateDatabase));
        // The panel removes the passwords from a job that ended: read the jobs first.
        $users = AgentJob::where('action', AgentAction::SetDatabaseUser->value)->get()->keyBy(fn ($j) => $j->payload['name']);
        $this->assertSame(self::MARIA_HASH, $users["{$user}_shop"]->payload['passwordHash']);
        $this->assertSame([['database' => "{$user}_shop", 'privileges' => 'readwrite']], $users["{$user}_shop"]->payload['grants']);
        $this->assertArrayNotHasKey('password', $users["{$user}_shop"]->payload);
        $this->assertArrayHasKey('password', $users["{$blogUser}_blog"]->payload);
        $this->finishAll(AgentAction::SetDatabaseUser);

        // 5. The data from the repository of the lost server.
        $restores = collect(AgentJob::where('action', AgentAction::Restore->value)->get())->keyBy(fn ($j) => $j->payload['scope']);
        $this->assertSame('s3:s3.example.com/bucket/servers/'.$this->lost->id, $restores['website']->payload['target']);
        $this->assertSame($this->lost->id, $restores['website']->payload[ServerRecoveries::REPOSITORY]);
        $this->assertSame([['engine' => 'mariadb', 'name' => "{$user}_shop", 'dumpSha256' => str_repeat('a', 64), 'databaseServer' => Database::where('engine', 'mariadb')->sole()->database_server_id]], $restores['website']->payload['databases']);
        $this->assertSame(["postgresql:{$blogUser}_blog", 'bbb22222', $this->target->id], [$restores['database']->payload['item'], $restores['database']->payload['snapshotId'], $restores['database']->server_id]);
        // The agent of the new server gets the password of the repository of the lost server.
        $sent = null;
        Http::fake(function ($request) use (&$sent) {
            $sent = (array) $request->data()['credentials'];

            return Http::response(['jobId' => 'x']);
        });
        app(AgentClient::class)->send(AgentJob::with('server')->findOrFail($restores['website']->id));
        $this->assertSame($this->lost->backupPassword(), $sent['RESTIC_PASSWORD']);
        $this->assertNotSame($this->target->backupPassword(), $sent['RESTIC_PASSWORD']);
        $this->finishAll(AgentAction::Restore);

        // 6. The settings.
        $this->assertSame(['SetCronJobs', 'SetSftp'], $this->open());
        // The website keeps the state of its SSH shell.
        $this->assertFalse(AgentJob::where('action', AgentAction::SetSftp->value)->sole()->payload['shell']);
        $this->finishAll(AgentAction::SetCronJobs);
        $this->finishAll(AgentAction::SetSftp);
        // 7. The mail domain, 8. the mailboxes with the new passwords and the alias.
        [$domain] = $this->finishAll(AgentAction::SetMailDomain);
        $this->assertSame($this->mail->id, $domain->server_id);
        $this->assertSame(['SetMailAlias', 'SetMailbox', 'SetMailbox'], $this->open());
        $mailboxes = collect(AgentJob::where('action', AgentAction::SetMailbox->value)->get())->keyBy(fn ($j) => $j->payload['localPart']);
        $this->assertTrue(password_verify($passwords['info@acme.example'], $mailboxes['info']->payload['passwordHash']));
        $this->assertSame('PUBLIC KEY', $mailboxes['info']->payload['publicKey']);
        $this->finishAll(AgentAction::SetMailbox);
        $this->finishAll(AgentAction::SetMailAlias);
        $this->assertSame([MailDomain::ACTIVE], Mailbox::distinct()->pluck('status')->all());
        // 9. The messages. The mailbox with no backup gets a note.
        [$messages] = $this->finishAll(AgentAction::RestoreMailbox);
        $this->assertSame([$this->mail->id, 's3:s3.example.com/bucket/servers/'.$this->lost->id], [$messages->server_id, $messages->payload['target']]);

        $recovery = ServerRecovery::sole();
        $this->assertSame(ServerRecovery::COMPLETE, $recovery->state);
        $this->assertNotNull($recovery->finished_at);
        // The panel does not keep the password hashes.
        $this->assertSame([null, null], array_values($recovery->plan['mailboxes']));
        $this->assertSame([], $this->open());
        $this->getJson("/api/v1/servers/{$this->lost->id}/recovery")->assertOk()
            ->assertJsonPath('plan', null)
            ->assertJsonPath('recovery.state', 'complete')
            ->assertJsonPath('recovery.notes', [
                "The backup has no password hash of the database user {$blogUser}_blog. The user has a new password: set its password again in Databases.",
                'The lost server has no backup of the mailbox press@acme.example. The mailbox is empty.',
            ]);
        // The lost server goes from the panel only when it has no parts.
        $this->deleteJson("/api/v1/servers/{$this->lost->id}")->assertNoContent();
    }

    public function test_a_recovered_website_runs_its_own_image_until_its_next_build(): void
    {
        $this->lostServer();
        $this->actingWith($this->user());
        $live = Release::create(['website_id' => $this->website->id, 'ref' => 'main', 'state' => Release::READY, 'live' => true, 'trigger' => 'manual',
            'built_image' => ['id' => 'sha256:'.str_repeat('1', 64), 'containerPort' => 8080]]);
        $older = Release::create(['website_id' => $this->website->id, 'ref' => 'main', 'state' => Release::READY, 'live' => false, 'trigger' => 'manual',
            'built_image' => ['id' => 'sha256:'.str_repeat('2', 64), 'containerPort' => 8080]]);
        $this->website->update(['built_image' => ['release' => $live->id, 'containerPort' => 8080]]);

        $this->postJson("/api/v1/servers/{$this->lost->id}/recovery", ['serverId' => $this->target->id, 'mailServerId' => $this->mail->id])->assertAccepted();
        $this->finishAll(AgentAction::SetDatabaseServer);

        // The images that deploys built were on the lost server.
        $create = AgentJob::where('action', AgentAction::CreateWebsite->value)->where('website_id', $this->website->id)->sole();
        $this->assertStringStartsWith($this->website->image->reference.':', $create->payload['website']['image']);
        $this->assertNull($this->website->fresh()->built_image);
        $this->assertSame([Release::READY, Release::REMOVED], [$live->fresh()->state, $older->fresh()->state]);
    }

    public function test_a_job_that_fails_stops_the_recovery_and_try_again_sends_it(): void
    {
        $this->lostServer();
        $this->actingWith($this->user());
        $this->postJson("/api/v1/servers/{$this->lost->id}/recovery", ['serverId' => $this->target->id, 'mailServerId' => $this->mail->id])->assertAccepted();
        $this->finishAll(AgentAction::SetDatabaseServer);
        $this->finishAll(AgentAction::CreateWebsite);
        [$first, $second] = AgentJob::where('action', AgentAction::CreateDatabase->value)->orderBy('created_at')->get()->all();
        $this->finish($first->id, JobState::Failed);
        $this->finish($second->id);

        $this->getJson("/api/v1/servers/{$this->lost->id}/recovery")
            ->assertJsonPath('recovery.state', 'failed')
            ->assertJsonPath('recovery.step', 'databases')
            ->assertJsonPath('recovery.error', "{$first->title}: failed");
        // The database stays in the panel, and the lost server stays too.
        $this->assertSame(2, Database::count());
        $this->deleteJson("/api/v1/servers/{$this->lost->id}")->assertUnprocessable()->assertJsonPath('errors.server.0', 'The panel recovers the parts of this server. Wait until the recovery is complete.');

        $this->postJson("/api/v1/servers/{$this->lost->id}/recovery/retry")->assertAccepted()->assertJsonPath('recovery.state', 'running');
        $this->assertDatabaseHas('audit_entries', ['action' => 'Retried recovery of lost server', 'target' => 'web-1']);
        $again = AgentJob::where('action', AgentAction::CreateDatabase->value)->whereIn('state', ['queued'])->sole();
        $this->assertSame($first->payload['name'], $again->payload['name']);
        $this->finish($again->id);
        $this->assertSame(['SetDatabaseUser', 'SetDatabaseUser'], $this->open());
        // Only a recovery that failed starts again.
        $this->postJson("/api/v1/servers/{$this->lost->id}/recovery/retry")->assertUnprocessable();
    }

    public function test_a_server_with_no_mail_needs_no_mail_server(): void
    {
        $lost = $this->server(['name' => 'web-1', 'state' => 'offline']);
        $target = $this->server(['name' => 'web-2']);
        $website = $this->website($this->customer(), $lost, $this->image());
        $this->actingWith($this->user());

        $this->postJson("/api/v1/servers/{$lost->id}/recovery", ['serverId' => $target->id])->assertAccepted()
            ->assertJsonPath('recovery.step', 'websites')
            ->assertJsonPath('recovery.mailServerId', null)
            ->assertJsonPath('mailboxPasswords', []);
        $this->finishAll(AgentAction::CreateWebsite);
        // The website has no backup: no restore, and a note.
        $this->assertSame(ServerRecovery::COMPLETE, ServerRecovery::sole()->state);
        $this->assertSame(['The lost server has no backup of the files of acme.example. The website has no files.'], ServerRecovery::sole()->notes);
        $this->assertSame($target->id, $website->fresh()->server_id);
    }

    /** A storage server with storage that is ready. */
    private function storageServer(string $name, array $attributes = []): Server
    {
        return $this->server($attributes + ['name' => $name, 'roles' => ['storage'], 'storage_hostname' => "{$name}.host.example", 'storage_status' => 'running', 'agent_features' => ['storage']]);
    }

    private function storageInstance(Customer $customer, Server $server, int $port, string $status = StorageInstance::RUNNING): StorageInstance
    {
        return StorageInstance::create(['customer_id' => $customer->id, 'server_id' => $server->id, 'port' => $port, 'status' => $status,
            'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 10 * 1024 ** 3]]);
    }

    public function test_a_lost_storage_server_moves_its_storage_instances_to_a_different_storage_server(): void
    {
        $acme = $this->customer();
        $globex = $this->customer(null, ['name' => 'Globex', 'email' => 'it@globex.example']);
        $initech = $this->customer(null, ['name' => 'Initech', 'email' => 'it@initech.example']);
        $lost = $this->storageServer('s3-1', ['state' => 'offline']);
        $target = $this->storageServer('s3-2');
        $this->storageInstance($initech, $target, StorageInstance::FIRST_PORT);
        $website = $this->website($acme, $this->server(['name' => 'web-9']), $this->image());

        $instance = $this->storageInstance($acme, $lost, StorageInstance::FIRST_PORT);
        $media = StorageBucket::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => 'acme-media', 'status' => StorageBucket::READY, 'website_id' => $website->id]);
        $logs = StorageBucket::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => 'acme-logs', 'status' => StorageBucket::FAILED, 'cors_origins' => ['https://acme.example']]);
        $old = StorageBucket::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => 'acme-old', 'status' => StorageBucket::REMOVING]);
        $key = StorageKey::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => 'website', 'access_key' => 'CF'.str_repeat('A', 18),
            'secret_key' => str_repeat('s', 40), 'status' => StorageKey::ACTIVE, 'version' => 1, 'website_id' => $website->id]);
        $key->buckets()->attach($media->id, ['access' => 'write']);
        $instance->update(['keys_version' => 1]);
        $failed = $this->storageInstance($globex, $lost, StorageInstance::FIRST_PORT + 1, StorageInstance::FAILED);
        $removed = $this->storageInstance($initech, $lost, StorageInstance::FIRST_PORT + 2, StorageInstance::REMOVING);
        $jobs = app(JobDispatcher::class);
        $jobs->dispatch($lost, AgentAction::DeleteStorageInstance, ['storageInstance' => $removed->id, 'previousStatus' => StorageInstance::RUNNING], 'Remove storage instance', ref: StorageOutcome::REF.$removed->id);
        $jobs->dispatch($lost, AgentAction::DeleteStorageBucket, ['storageInstance' => $instance->forAgent(), 'bucket' => 'acme-old', 'storageBucket' => $old->id, 'previousStatus' => StorageBucket::READY, 'keysVersion' => 2],
            'Remove bucket acme-old', ref: StorageOutcome::REF.$instance->id);
        $this->actingWith($this->user());

        $this->getJson("/api/v1/servers/{$lost->id}/recovery")
            ->assertJsonPath('plan.storageInstances.0', ['id' => $instance->id, 'customerId' => $acme->id, 'customerName' => 'Acme Ltd', 'buckets' => 2])
            ->assertJsonPath('plan.storageInstances.1.buckets', 0)
            ->assertJsonCount(2, 'plan.storageInstances')
            ->assertJsonPath('plan.storageServers', [['id' => $target->id, 'name' => 's3-2', 'hostname' => 's3-2.host.example']]);
        // A server with no websites needs no server with the web role, and no backup target.
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00']);
        $this->postJson("/api/v1/servers/{$lost->id}/recovery", ['storageServerId' => $target->id])->assertAccepted()
            ->assertJsonPath('recovery.step', 'storage')
            ->assertJsonPath('recovery.targetServerId', null)
            ->assertJsonPath('recovery.storageServerId', $target->id)
            ->assertJsonPath('recovery.storageServerName', 's3-2')
            ->assertJsonPath('recovery.storageInstances', 2);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Started recovery of lost server', 'target' => 's3-1, storage to s3-2']);

        // The storage instance and the bucket that the panel removed are gone with the server.
        // The other storage instances get the next free ports of the storage server.
        $this->assertNull($removed->fresh());
        $this->assertNull($old->fresh());
        $this->assertSame([$target->id, StorageInstance::FIRST_PORT + 1, StorageInstance::STARTING], [$instance->fresh()->server_id, $instance->fresh()->port, $instance->fresh()->status]);
        $this->assertSame([$target->id, StorageInstance::FIRST_PORT + 2, StorageInstance::STARTING], [$failed->fresh()->server_id, $failed->fresh()->port, $failed->fresh()->status]);
        $this->assertSame([StorageBucket::CREATING, StorageBucket::CREATING], [$media->fresh()->status, $logs->fresh()->status]);
        $this->assertFalse(AgentJob::where('server_id', $lost->id)->whereIn('state', ['queued', 'running'])->exists());
        $this->assertSame(['SetStorageBucket', 'SetStorageBucket', 'SetStorageInstance', 'SetStorageInstance', 'SetStorageKeys', 'SetStorageKeys'], $this->open());
        $recovery = ServerRecovery::sole();
        foreach (AgentJob::whereIn('state', ['queued'])->get() as $job) {
            $this->assertSame([$target->id, $recovery->id], [$job->server_id, $job->payload[ServerRecoveries::THEN]]);
        }
        $this->assertSame([
            'The lost server has no backup of the buckets of Acme Ltd. The buckets are empty.',
            'The storage instances are on s3-2 now. Their S3 endpoint is https://s3-2.host.example. The websites get the new endpoint. Tell the customers to change the endpoint in their other S3 clients.',
        ], $recovery->notes);

        // A bucket job that fails stops the recovery. "Try again" makes the bucket again.
        $this->finishAll(AgentAction::SetStorageInstance);
        [$first, $second] = AgentJob::where('action', AgentAction::SetStorageBucket->value)->orderBy('created_at')->get()->all();
        // The buckets are in the order of their names. Each one has its CORS origins.
        $this->assertSame(['acme-logs', 'acme-media'], [$first->payload['bucket'], $second->payload['bucket']]);
        $this->assertContains('https://acme.example', $first->payload['corsOrigins']);
        $this->finish($first->id);
        $this->finish($second->id, JobState::Failed);
        $this->finishAll(AgentAction::SetStorageKeys);
        $this->assertSame([ServerRecovery::FAILED, ["storageBucket:{$media->id}"]], [$recovery->fresh()->state, $recovery->fresh()->failed]);
        $this->assertSame(StorageBucket::FAILED, $media->fresh()->status);
        // The website gets the new endpoint when its key is active again.
        $this->assertSame(StorageKey::ACTIVE, $key->fresh()->status);
        $this->assertSame('https://s3-2.host.example', StorageWebsites::variablesFor($website)['AWS_ENDPOINT']);
        $this->assertTrue(AgentJob::where(['action' => AgentAction::SetRuntime->value, 'website_id' => $website->id, 'title' => 'Apply storage variables'])->exists());

        // "Try again" needs the server of the step.
        $target->update(['state' => 'offline']);
        $this->postJson("/api/v1/servers/{$lost->id}/recovery/retry")->assertUnprocessable()
            ->assertJsonPath('errors.server.0', 'The server s3-2 is not available now. Wait until it reports again.');
        $target->update(['state' => 'healthy']);
        $this->postJson("/api/v1/servers/{$lost->id}/recovery/retry")->assertAccepted();
        $this->assertSame(StorageBucket::CREATING, $media->fresh()->status);
        $this->finish(AgentJob::where('action', AgentAction::SetStorageBucket->value)->where('state', 'queued')->sole()->id);
        $this->assertSame(ServerRecovery::COMPLETE, $recovery->fresh()->state);
        $this->assertSame(StorageBucket::READY, $media->fresh()->status);

        // The lost server has no storage instances now, and goes from the panel.
        $this->deleteJson("/api/v1/servers/{$lost->id}")->assertNoContent();
    }

    public function test_a_recovery_with_storage_instances_needs_a_ready_storage_server(): void
    {
        $acme = $this->customer();
        $lost = $this->storageServer('s3-1', ['state' => 'offline']);
        $instance = $this->storageInstance($acme, $lost, StorageInstance::FIRST_PORT);
        $taken = $this->storageServer('s3-2');
        $this->storageInstance($acme, $taken, StorageInstance::FIRST_PORT);
        $web = $this->server(['name' => 'web-2']);
        $offline = $this->storageServer('s3-3', ['state' => 'offline']);
        $failed = $this->storageServer('s3-4', ['storage_status' => 'failed']);
        $ready = $this->storageServer('s3-5');
        $url = "/api/v1/servers/{$lost->id}/recovery";
        $this->actingWith($this->user());
        // The plan has only the storage servers that the panel accepts.
        $this->getJson($url)->assertJsonPath('plan.storageServers.*.name', ['s3-5']);

        $message = 'This server has storage instances. Select a different storage server that is healthy and ready.';
        $this->postJson($url, [])->assertUnprocessable()->assertJsonPath('errors.storageServerId.0', $message);
        $this->postJson($url, ['storageServerId' => $lost->id])->assertJsonPath('errors.storageServerId.0', $message);
        $this->postJson($url, ['storageServerId' => $web->id])->assertJsonPath('errors.storageServerId.0', $message);
        $this->postJson($url, ['storageServerId' => $offline->id])->assertJsonPath('errors.storageServerId.0', $message);
        $this->postJson($url, ['storageServerId' => $failed->id])->assertJsonPath('errors.storageServerId.0', $message);
        $this->postJson($url, ['storageServerId' => $taken->id])->assertUnprocessable()
            ->assertJsonPath('errors.storageServerId.0', 'Acme Ltd has a storage instance on the server s3-2. A customer has one storage instance on each storage server. Select a different storage server.');

        // A check that failed changes nothing.
        $this->assertSame('offline', $lost->fresh()->state);
        $this->assertSame($lost->id, $instance->fresh()->server_id);
        $this->assertFalse(ServerRecovery::exists());

        $this->postJson($url, ['storageServerId' => $ready->id])->assertAccepted();
        // A lost storage server does not get a new storage instance.
        $this->postJson('/api/v1/storage-instances', ['customerId' => $this->customer(null, ['name' => 'Globex', 'email' => 'it@globex.example'])->id, 'serverId' => $lost->id])
            ->assertJsonValidationErrors(['serverId' => 'The server s3-1 is lost.']);
    }

    public function test_the_recovery_does_not_make_a_storage_instance_that_an_administrator_removes(): void
    {
        $acme = $this->customer();
        $lost = $this->storageServer('s3-1', ['state' => 'offline']);
        $target = $this->storageServer('s3-2');
        $instance = $this->storageInstance($acme, $lost, StorageInstance::FIRST_PORT);
        StorageBucket::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => 'acme-media', 'status' => StorageBucket::READY]);
        $this->actingWith($this->user());
        $this->postJson("/api/v1/servers/{$lost->id}/recovery", ['storageServerId' => $target->id])->assertAccepted();
        $this->finishAll(AgentAction::SetStorageInstance, JobState::Failed);
        $this->finishAll(AgentAction::SetStorageBucket, JobState::Failed);
        $this->finishAll(AgentAction::SetStorageKeys, JobState::Failed);
        $this->assertSame(ServerRecovery::FAILED, ServerRecovery::sole()->state);

        // The storage instance has no open job, so the administrator can remove it. "Try
        // again" then sends no job for it: the agent would make it again.
        $this->deleteJson("/api/v1/storage-instances/{$instance->id}")->assertAccepted();
        $this->postJson("/api/v1/servers/{$lost->id}/recovery/retry")->assertAccepted();
        $this->assertSame(['DeleteStorageInstance'], $this->open());
        $this->assertSame(ServerRecovery::COMPLETE, ServerRecovery::sole()->state);
    }

    public function test_try_again_makes_a_storage_instance_that_failed_again_with_its_buckets_and_its_keys(): void
    {
        $acme = $this->customer();
        $lost = $this->storageServer('s3-1', ['state' => 'offline']);
        $target = $this->storageServer('s3-2');
        $instance = $this->storageInstance($acme, $lost, StorageInstance::FIRST_PORT);
        $media = StorageBucket::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => 'acme-media', 'status' => StorageBucket::READY]);
        $logs = StorageBucket::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => 'acme-logs', 'status' => StorageBucket::READY]);
        $this->actingWith($this->user());
        $this->postJson("/api/v1/servers/{$lost->id}/recovery", ['storageServerId' => $target->id])->assertAccepted();
        $this->finishAll(AgentAction::SetStorageInstance);
        $buckets = AgentJob::where(['action' => AgentAction::SetStorageBucket->value])->get()->keyBy(fn (AgentJob $j) => $j->payload['bucket']);
        $this->finish($buckets['acme-logs']->id);
        $this->finish($buckets['acme-media']->id, JobState::Failed);
        $this->finishAll(AgentAction::SetStorageKeys);
        $this->assertSame(["storageBucket:{$media->id}"], ServerRecovery::sole()->failed);

        // A removal that fails after "Stop SeaweedFS" makes the storage instance "failed".
        $this->deleteJson("/api/v1/storage-instances/{$instance->id}")->assertAccepted();
        $removal = AgentJob::where(['action' => AgentAction::DeleteStorageInstance->value])->sole();
        $removal->update(['step' => 1]);
        $this->finish($removal->id, JobState::Failed);
        $this->assertSame(StorageInstance::FAILED, $instance->fresh()->status);

        // "Try again" makes the storage instance again, then all its buckets and its keys.
        $this->postJson("/api/v1/servers/{$lost->id}/recovery/retry")->assertAccepted();
        $this->assertSame(['SetStorageBucket', 'SetStorageBucket', 'SetStorageInstance', 'SetStorageKeys'], $this->open());
        $this->assertSame([StorageInstance::STARTING, StorageBucket::CREATING, StorageBucket::CREATING], [$instance->fresh()->status, $media->fresh()->status, $logs->fresh()->status]);
        $this->finishAll(AgentAction::SetStorageInstance);
        $this->finishAll(AgentAction::SetStorageBucket);
        $this->assertSame(ServerRecovery::RUNNING, ServerRecovery::sole()->state);
        $this->finishAll(AgentAction::SetStorageKeys);
        $this->assertSame(ServerRecovery::COMPLETE, ServerRecovery::sole()->state);
        $this->assertSame([StorageInstance::RUNNING, StorageBucket::READY, StorageBucket::READY], [$instance->fresh()->status, $media->fresh()->status, $logs->fresh()->status]);
    }

    public function test_try_again_forgets_a_bucket_that_the_panel_removes(): void
    {
        $acme = $this->customer();
        $lost = $this->storageServer('s3-1', ['state' => 'offline']);
        $target = $this->storageServer('s3-2');
        $instance = $this->storageInstance($acme, $lost, StorageInstance::FIRST_PORT);
        $media = StorageBucket::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => 'acme-media', 'status' => StorageBucket::READY]);
        $logs = StorageBucket::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => 'acme-logs', 'status' => StorageBucket::READY]);
        $this->actingWith($this->user());
        $this->postJson("/api/v1/servers/{$lost->id}/recovery", ['storageServerId' => $target->id])->assertAccepted();
        $this->finishAll(AgentAction::SetStorageInstance);
        $buckets = AgentJob::where(['action' => AgentAction::SetStorageBucket->value])->get()->keyBy(fn (AgentJob $j) => $j->payload['bucket']);
        $this->finish($buckets['acme-logs']->id);
        $this->finish($buckets['acme-media']->id, JobState::Failed);
        $this->finishAll(AgentAction::SetStorageKeys);
        $this->assertSame(["storageBucket:{$media->id}"], ServerRecovery::sole()->failed);

        // Later the storage instance failed, and the panel removes the bucket that failed.
        $instance->update(['status' => StorageInstance::FAILED]);
        $media->update(['status' => StorageBucket::REMOVING]);
        $this->postJson("/api/v1/servers/{$lost->id}/recovery/retry")->assertAccepted();
        // The failed job of the removed bucket goes from the step.
        $this->assertEqualsCanonicalizing(["storageBucket:{$logs->id}", "storageInstance:{$instance->id}", "storageKeys:{$instance->id}"], array_keys(ServerRecovery::sole()->jobs));
        $this->finishAll(AgentAction::SetStorageInstance);
        $this->finishAll(AgentAction::SetStorageBucket);
        $this->finishAll(AgentAction::SetStorageKeys);
        $this->assertSame(ServerRecovery::COMPLETE, ServerRecovery::sole()->state);
    }

    public function test_a_removal_that_fails_before_the_step_storage_makes_the_storage_instance_failed(): void
    {
        $acme = $this->customer();
        $lost = $this->server(['name' => 'web-1', 'roles' => ['web', 'storage'], 'state' => 'offline', 'storage_hostname' => 's3.web-1.example', 'storage_status' => 'running', 'agent_features' => ['storage']]);
        $target = $this->server(['name' => 'web-2']);
        $storage = $this->storageServer('s3-2');
        $this->website($acme, $lost, $this->image());
        $instance = $this->storageInstance($acme, $lost, StorageInstance::FIRST_PORT);
        $bucket = StorageBucket::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => 'acme-media', 'status' => StorageBucket::READY]);
        $this->actingWith($this->user());
        $this->postJson("/api/v1/servers/{$lost->id}/recovery", ['serverId' => $target->id, 'storageServerId' => $storage->id])->assertAccepted()
            ->assertJsonPath('recovery.step', 'websites');

        // Until the step "storage", the storage instance has no job. A removal that fails in
        // its first step makes it "failed", not "starting" with no job.
        $this->deleteJson("/api/v1/storage-instances/{$instance->id}")->assertAccepted();
        $removal = AgentJob::where(['action' => AgentAction::DeleteStorageInstance->value])->sole();
        $this->assertSame([$storage->id, StorageInstance::STARTING], [$removal->server_id, $removal->payload['previousStatus']]);
        $this->finish($removal->id, JobState::Failed);
        $this->assertSame(StorageInstance::FAILED, $instance->fresh()->status);

        // The step "storage" makes it.
        $this->finishAll(AgentAction::CreateWebsite);
        $this->assertSame([StorageInstance::STARTING, StorageBucket::CREATING], [$instance->fresh()->status, $bucket->fresh()->status]);
        $this->finishAll(AgentAction::SetStorageInstance);
        $this->finishAll(AgentAction::SetStorageBucket);
        $this->finishAll(AgentAction::SetStorageKeys);
        $this->assertSame(ServerRecovery::COMPLETE, ServerRecovery::sole()->state);
        $this->assertSame([StorageInstance::RUNNING, StorageBucket::READY], [$instance->fresh()->status, $bucket->fresh()->status]);
    }

    public function test_a_change_of_a_storage_instance_that_the_recovery_moves_goes_to_the_new_storage_server(): void
    {
        $acme = $this->customer();
        $old = $this->storageServer('s3-1');
        $new = $this->storageServer('s3-2');
        $instance = $this->storageInstance($acme, $old, StorageInstance::FIRST_PORT);
        // The recovery moves the storage instance after the panel reads it, and before the lock.
        $armed = false;
        StorageInstance::retrieved(function (StorageInstance $i) use (&$armed, $new) {
            if ($armed) {
                $armed = false;
                DB::table('storage_instances')->where('id', $i->id)->update(['server_id' => $new->id]);
            }
        });
        $request = function (string $method, string $url, array $data, string $action) use (&$armed, $instance, $old, $new): void {
            AgentJob::query()->update(['state' => JobState::Succeeded->value]);
            DB::table('storage_instances')->where('id', $instance->id)->update(['server_id' => $old->id]);
            $armed = true;
            $this->json($method, $url, $data)->assertSuccessful();
            $this->assertSame([$new->id], AgentJob::where('action', $action)->whereIn('state', ['queued', 'running'])->pluck('server_id')->unique()->values()->all(), "{$method} {$url}");
        };
        $this->actingWith($this->user());

        $request('POST', '/api/v1/storage-keys', ['name' => 'Uploads', 'storageInstanceId' => $instance->id, 'grants' => []], AgentAction::SetStorageKeys->value);
        $request('PATCH', "/api/v1/storage-instances/{$instance->id}", ['limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 10 * 1024 ** 3]], AgentAction::SetStorageInstance->value);
        $instance->fresh()->update(['status' => StorageInstance::FAILED]);
        $request('POST', "/api/v1/storage-instances/{$instance->id}/retry", [], AgentAction::SetStorageInstance->value);
        $this->assertSame([$new->id], AgentJob::where('action', AgentAction::SetStorageKeys->value)->where('state', 'queued')->pluck('server_id')->all());
        DB::table('storage_instances')->where('id', $instance->id)->update(['server_id' => $old->id]);
        $stale = StorageInstance::with('server')->find($instance->id);
        DB::table('storage_instances')->where('id', $instance->id)->update(['server_id' => $new->id]);
        $this->assertSame($new->id, StorageKeys::writeAgain($stale, null, 'Write the keys again')->server_id);
        $request('DELETE', "/api/v1/storage-instances/{$instance->id}", [], AgentAction::DeleteStorageInstance->value);
    }

    public function test_the_fence_removes_the_storage_that_the_panel_removes(): void
    {
        $acme = $this->customer();
        $lost = $this->server(['name' => 'web-1', 'roles' => ['web', 'storage'], 'state' => 'offline', 'storage_hostname' => 's3.web-1.example', 'storage_status' => 'running', 'agent_features' => ['storage']]);
        $target = $this->server(['name' => 'web-2']);
        $image = $this->image();
        $here = $this->website($acme, $lost, $image, 'shop.example');
        $there = $this->website($acme, $this->server(['name' => 'web-9']), $image, 'blog.example');
        $instance = $this->storageInstance($acme, $lost, StorageInstance::FIRST_PORT, StorageInstance::REMOVING);
        foreach ([$here, $there] as $i => $website) {
            StorageBucket::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => "bucket-{$i}", 'status' => StorageBucket::READY, 'website_id' => $website->id]);
            StorageKey::create(['customer_id' => $acme->id, 'storage_instance_id' => $instance->id, 'name' => "key-{$i}", 'access_key' => 'CF'.str_repeat((string) $i, 18),
                'secret_key' => str_repeat('s', 40), 'status' => StorageKey::ACTIVE, 'version' => 1, 'website_id' => $website->id]);
        }
        app(JobDispatcher::class)->dispatch($lost, AgentAction::DeleteStorageInstance, ['storageInstance' => $instance->id, 'previousStatus' => StorageInstance::RUNNING], 'Remove storage instance', ref: StorageOutcome::REF.$instance->id);
        $this->actingWith($this->user());

        // The storage instance that the panel removes is not a part: no storage server is necessary.
        $this->getJson("/api/v1/servers/{$lost->id}/recovery")->assertJsonPath('plan.storageInstances', [])->assertJsonPath('plan.storageServers', []);
        $this->postJson("/api/v1/servers/{$lost->id}/recovery", ['serverId' => $target->id])->assertAccepted()->assertJsonPath('recovery.storageServerId', null);
        $this->assertNull($instance->fresh());
        // Only the website on a different server gets a job. The website on the lost server gets
        // its variables when the recovery makes it.
        $this->assertSame([$there->id], AgentJob::where('title', 'Remove storage variables')->pluck('website_id')->all());
        $this->assertSame([], StorageWebsites::variablesFor($here));
    }

    public function test_the_panel_checks_the_servers_before_a_recovery(): void
    {
        $this->lostServer();
        $url = "/api/v1/servers/{$this->lost->id}/recovery";
        $body = ['serverId' => $this->target->id, 'mailServerId' => $this->mail->id];
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $this->postJson($url, $body)->assertForbidden();
        $this->actingWith($this->user());

        $this->lost->update(['state' => 'healthy']);
        $this->postJson($url, $body)->assertUnprocessable()->assertJsonPath('errors.server.0', 'Only a server that is offline can be lost. When the server reports again, it is not lost.');
        $this->lost->update(['state' => 'offline']);
        $this->postJson($url, ['serverId' => $this->lost->id] + $body)->assertUnprocessable()->assertJsonValidationErrors('serverId');
        $this->postJson($url, ['serverId' => $this->mail->id] + $body)->assertUnprocessable()->assertJsonValidationErrors('serverId');
        $this->postJson($url, ['serverId' => 'nothing'] + $body)->assertUnprocessable()->assertJsonValidationErrors('serverId');
        $this->postJson($url, ['serverId' => $this->target->id])->assertUnprocessable()->assertJsonPath('errors.mailServerId.0', 'This server has mail domains. Select a different server with email that is healthy.');
        $this->website->update(['moving_to_server_id' => $this->target->id]);
        $this->postJson($url, $body)->assertUnprocessable()->assertJsonPath('errors.server.0', 'A website or a database server moves from this server. Wait until the move fails, then try again.');
        $this->website->update(['moving_to_server_id' => null]);
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00']);
        $this->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors('target');
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.example.com/bucket']);

        // A check that failed changes nothing.
        $this->assertSame('offline', $this->lost->fresh()->state);
        $this->assertSame($this->lost->id, $this->website->fresh()->server_id);
        $this->assertFalse(ServerRecovery::exists());

        $this->postJson($url, $body)->assertAccepted();
        $this->postJson($url, $body)->assertUnprocessable()->assertJsonPath('errors.server.0', 'A recovery of this server started.');
    }

    public function test_the_panel_does_not_send_a_job_to_a_lost_server(): void
    {
        $lost = $this->server(['state' => 'lost', 'roles' => ['email'], 'mail_status' => 'running']);
        $job = app(JobDispatcher::class)->dispatch($lost, AgentAction::Reboot, [], 'Reboot');
        Http::fake();
        (new SendJobToAgent($job->id))->handle(app(AgentClient::class));
        Http::assertNothingSent();
        $this->assertSame(JobState::Queued, $job->fresh()->state);
        // Only a job of a recovery reads the repository of a different server.
        $this->assertNull(ServerRecoveries::repositoryOf($job->forceFill(['payload' => [ServerRecoveries::REPOSITORY => $lost->id]])));
    }
}
