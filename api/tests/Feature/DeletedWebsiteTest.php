<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\BackupRemoval;
use App\Models\CronJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DatabaseUser;
use App\Models\DeletedWebsite;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Snapshot;
use App\Models\Website;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\WebsiteRebuild;
use Tests\TestCase;

/** G15: the removal of a website with a last backup, and the restore of a deleted website. */
class DeletedWebsiteTest extends TestCase
{
    private const MARIA_HASH = '*6BB4837EB74329105EE4568DDA7DC67ED2CA2AD9';

    private Website $website;

    private Server $data;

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

    /**
     * A website with a MariaDB database and its user on its server, a PostgreSQL database on a
     * different server, a cron job, SFTP access and a backup of each part.
     */
    private function site(?Customer $customer = null): Website
    {
        $this->website = $this->website($customer ?? $this->customer(), $this->server(), $this->image(), 'acme.example', ['sftp_enabled' => true, 'sftp_keys' => ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl owner']]);
        $user = $this->website->unix_user;
        $local = $this->databaseServerOf($this->website);
        $this->data = $this->server(['name' => 'data-1']);
        $remote = $this->databaseServerOf($this->website, 'postgresql', ['server_id' => $this->data->id]);
        $shop = Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => "{$user}_shop", 'database_server_id' => $local->id]);
        $dbUser = DatabaseUser::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => "{$user}_shop", 'access' => 'website', 'database_server_id' => $local->id]);
        $dbUser->databases()->attach($shop->id, ['privileges' => 'readwrite']);
        Database::create(['website_id' => $this->website->id, 'engine' => 'postgresql', 'name' => "{$user}_blog", 'database_server_id' => $remote->id]);
        CronJob::create(['website_id' => $this->website->id, 'schedule' => '*/5 * * * *', 'command' => 'php artisan schedule:run', 'enabled' => true]);
        Snapshot::create(['website_id' => $this->website->id, 'kind' => 'scheduled', 'restic_id' => 'abc12345', 'server_id' => $this->website->server_id, 'part' => Snapshot::WEBSITE,
            'databases' => ["mariadb:{$user}_shop"], 'dump_hashes' => ["mariadb:{$user}_shop" => str_repeat('a', 64)], 'created_at' => now()->subDay()]);
        Snapshot::create(['website_id' => $this->website->id, 'kind' => 'scheduled-databases', 'restic_id' => 'def67890', 'server_id' => $this->data->id, 'part' => Snapshot::DATABASES,
            'databases' => ["postgresql:{$user}_blog"], 'dump_hashes' => ["postgresql:{$user}_blog" => str_repeat('b', 64)], 'created_at' => now()->subDay()]);
        Snapshot::query()->update(['created_at' => now()->subDay()]);

        return $this->website;
    }

    /** Removes the website with its last backup. The backup of its server gives the hashes. */
    private function remove(): DeletedWebsite
    {
        $user = $this->website->unix_user;
        $this->deleteJson("/api/v1/websites/{$this->website->id}")->assertAccepted()->assertJsonPath('job.title', 'Last backup of acme.example before the removal');
        $backups = AgentJob::where('action', AgentAction::Backup->value)->orderBy('server_id')->get()->keyBy('server_id');
        $this->assertCount(2, $backups);
        // Each backup asks for the users of the website in the database servers of its server.
        $this->assertSame([['engine' => 'mariadb', 'name' => "{$user}_shop", 'databaseServer' => DatabaseUser::sole()->database_server_id]], $backups[$this->website->server_id]->payload['users']);
        $this->assertSame([], $backups[$this->data->id]->payload['users']);
        $this->assertFalse(AgentJob::where('action', AgentAction::DeleteWebsite->value)->exists());
        $this->finish($backups[$this->website->server_id]->id, result: ['snapshotId' => 'fedcba98', 'sizeBytes' => 10, 'dumps' => ["mariadb:{$user}_shop" => str_repeat('c', 64)],
            'userHashes' => ["mariadb:{$user}_shop" => self::MARIA_HASH, "mariadb:{$user}_other" => self::MARIA_HASH, "mariadb:{$user}_bad" => "x'"]]);
        $this->assertSame(["mariadb:{$user}_shop" => self::MARIA_HASH], Snapshot::where('restic_id', 'fedcba98')->sole()->user_hashes);
        // The removal waits for the backup of the second server. A backup that fails does not stop it.
        $this->assertFalse(AgentJob::where('action', AgentAction::DeleteWebsite->value)->exists());
        $this->finish($backups[$this->data->id]->id, JobState::Failed);
        $this->finishAll(AgentAction::DeleteDatabase);
        $this->finishAll(AgentAction::DeleteWebsite);
        $this->assertModelMissing($this->website);

        return DeletedWebsite::findOrFail($this->website->id);
    }

    public function test_an_administrator_restores_a_deleted_website_with_its_databases_and_settings(): void
    {
        $this->site();
        // The backup does not keep the image that a deploy built.
        $this->website->update(['built_image' => ['release' => '01jbuilt', 'containerPort' => 3000]]);
        $user = $this->website->unix_user;
        $this->actingWith($this->user());
        $deleted = $this->remove();
        $this->assertCount(2, BackupRemoval::where('website_id', $deleted->id)->get());

        $this->getJson('/api/v1/deleted-websites')->assertOk()
            ->assertJsonPath('data.0.id', $deleted->id)
            ->assertJsonPath('data.0.name', 'acme.example')
            ->assertJsonPath('data.0.domains', ['acme.example'])
            ->assertJsonPath('data.0.databases', ["{$user}_shop", "{$user}_blog"])
            ->assertJsonPath('data.0.restore', null)
            ->assertJsonPath('data.0.canRestore', true);
        $this->assertNotNull($this->getJson('/api/v1/deleted-websites')->json('data.0.backupAt'));

        $response = $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertAccepted()
            ->assertJsonPath('website.id', $deleted->id)
            ->assertJsonPath('website.status', 'starting')
            ->assertJsonPath('notes', [])
            ->assertJsonPath('job.title', 'Restore deleted website acme.example');
        $this->assertDatabaseHas('audit_entries', ['action' => 'Restored deleted website', 'target' => 'acme.example']);
        $website = Website::findOrFail($deleted->id);
        $this->assertSame($user, $website->unix_user);
        $this->assertNull($website->built_image);
        $this->assertTrue($website->sftp_enabled);
        $this->assertSame(['acme.example'], $website->domains()->pluck('name')->all());
        $this->assertSame(3, $website->snapshots()->count());
        $this->assertSame(1, $website->cronJobs()->count());
        // The weekly prune keeps the backups of the website now.
        $this->assertFalse(BackupRemoval::where('website_id', $website->id)->exists());
        $create = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(AgentAction::CreateWebsite, $create->action);
        $this->assertSame($website->id, $create->payload[WebsiteRebuild::THEN]);
        $this->getJson('/api/v1/deleted-websites')->assertJsonPath('data.0.restore.step', 'website');
        // A second restore waits for the first.
        $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertJsonValidationErrors('website');

        // The databases follow the website, each in its database server.
        $this->finish($create->id);
        $this->assertSame('running', $website->fresh()->status->value);
        [$maria, $pg] = AgentJob::where('action', AgentAction::CreateDatabase->value)->orderBy('title')->get()->sortBy(fn ($j) => $j->payload['engine'])->values()->all();
        $this->assertSame($website->server_id, $maria->server_id);
        $this->assertSame($this->data->id, $pg->server_id);
        $this->assertArrayNotHasKey('user', $maria->payload);
        $this->assertSame(2, $website->databases()->count());
        $this->assertFalse(AgentJob::where('action', AgentAction::SetDatabaseUser->value)->exists());
        $this->finish($maria->id);
        $this->finish($pg->id);

        // The user gets the password hash from the newest backup.
        $set = AgentJob::where('action', AgentAction::SetDatabaseUser->value)->sole();
        $this->assertTrue($set->payload['create']);
        $this->assertSame([['database' => "{$user}_shop", 'privileges' => 'readwrite']], $set->payload['grants']);
        $this->assertArrayNotHasKey('password', $set->payload);
        $this->finish($set->id);
        // The panel does not keep the hash in the job.
        $this->assertArrayNotHasKey('passwordHash', $set->fresh()->payload);

        // The files and the databases come from the newest backup of each server.
        $restores = AgentJob::where('action', AgentAction::Restore->value)->get()->keyBy('server_id');
        $this->assertSame('fedcba98', $restores[$website->server_id]->payload['snapshotId']);
        $this->assertSame('website', $restores[$website->server_id]->payload['scope']);
        $this->assertSame([['engine' => 'mariadb', 'name' => "{$user}_shop", 'dumpSha256' => str_repeat('c', 64), 'databaseServer' => Database::where('engine', 'mariadb')->sole()->database_server_id]], $restores[$website->server_id]->payload['databases']);
        $this->assertSame('def67890', $restores[$this->data->id]->payload['snapshotId']);
        $this->assertSame("postgresql:{$user}_blog", $restores[$this->data->id]->payload['item']);
        $this->finishAll(AgentAction::Restore);

        // Then the cron jobs and SFTP access.
        $this->assertSame('php artisan schedule:run', AgentJob::where('action', AgentAction::SetCronJobs->value)->sole()->payload['cronJobs'][0]['command']);
        $this->assertSame($website->sftp_keys, AgentJob::where('action', AgentAction::SetSftp->value)->sole()->payload['authorizedKeys']);
        $this->finishAll(AgentAction::SetCronJobs);
        $this->assertModelExists($deleted);
        $this->finishAll(AgentAction::SetSftp);
        $this->assertModelMissing($deleted);
        $this->getJson('/api/v1/deleted-websites')->assertJsonCount(0, 'data');
    }

    public function test_a_step_that_fails_stops_the_restore_until_the_user_tries_again(): void
    {
        $this->site();
        $this->actingWith($this->user());
        $deleted = $this->remove();
        $this->finish($this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertAccepted()->json('job.id'));
        [$maria, $pg] = AgentJob::where('action', AgentAction::CreateDatabase->value)->get()->sortBy(fn ($j) => $j->payload['engine'])->values()->all();
        $this->finish($maria->id);
        $this->finish($pg->id, JobState::Failed);

        $this->assertStringContainsString('Restore database', $this->getJson('/api/v1/deleted-websites')->json('data.0.restore.error'));
        $this->assertFalse(AgentJob::where('action', AgentAction::SetDatabaseUser->value)->exists());
        // The panel removed the record of the database that the agent did not make.
        $this->assertSame(1, Database::count());

        // "Try again" sends only the job that failed.
        $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertAccepted();
        $again = AgentJob::where('action', AgentAction::CreateDatabase->value)->where('state', 'queued')->sole();
        $this->assertSame('postgresql', $again->payload['engine']);
        $this->assertSame(2, Database::count());
        $this->finish($again->id);
        $this->assertSame('users', DeletedWebsite::findOrFail($deleted->id)->rebuild['step']);
        $this->assertTrue(AgentJob::where('action', AgentAction::SetDatabaseUser->value)->exists());
    }

    public function test_a_restore_checks_the_names_and_the_plan(): void
    {
        $reseller = $this->customer($this->plan(['name' => 'Reseller']), ['name' => 'Hosting Ltd', 'role' => 'reseller']);
        $customer = $this->customer($this->plan(['features' => ['self_restore' => false]]), ['reseller_id' => $reseller->id]);
        $this->site($customer);
        $this->actingWith($this->user());
        $deleted = $this->remove();

        // The owner sees the website, but the plan does not include restores by the owners.
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->getJson('/api/v1/deleted-websites')->assertJsonPath('data.0.canRestore', false);
        $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertUnprocessable()->assertJsonValidationErrors('plan');
        // A different owner does not see it.
        $this->actingWith($this->user(Role::Owner, $this->customer()));
        $this->getJson('/api/v1/deleted-websites')->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertNotFound();

        // A different website has the name now.
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $other = $this->website($customer, Server::firstOrFail(), $this->image(), 'acme.example');
        $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertJsonValidationErrors(['website' => 'A different website has the name acme.example now. Delete it first, or keep it.']);
        $other->delete();
        // A token that cannot change the databases cannot restore them.
        $this->actingWith($this->user(Role::Reseller, $reseller), ['backups:write', 'websites:write']);
        $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertForbidden();
        // The database server is gone.
        $this->actingWith($this->user(Role::Reseller, $reseller));
        DatabaseServer::where('engine', 'postgresql')->update(['status' => DatabaseServer::RUNNING]);
        Server::whereKey($this->data->id)->update(['state' => 'offline']);
        $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertJsonValidationErrors('website');
        Server::whereKey($this->data->id)->update(['state' => 'healthy']);
        // The reseller can restore it.
        $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertAccepted();
    }

    public function test_the_record_goes_with_the_backups(): void
    {
        $this->site();
        $this->actingWith($this->user());
        $deleted = $this->remove();
        // After the time of the backups, the list does not show the website.
        $this->travel(31)->days();
        $this->getJson('/api/v1/deleted-websites')->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")->assertJsonValidationErrors('website');
        // The weekly prune of each server removes the backups, and then the record.
        foreach ([$this->website->server_id, $this->data->id] as $serverId) {
            $this->assertModelExists($deleted);
            $prune = app(JobDispatcher::class)->dispatch(Server::findOrFail($serverId), AgentAction::PruneBackups, ['target' => 'x', 'forgetWebsiteIds' => [$deleted->id], 'forgetMovedWebsiteIds' => [], 'forgetMailboxIds' => []], 'Prune');
            $this->finish($prune->id);
        }
        $this->assertModelMissing($deleted);
    }

    public function test_a_removal_that_fails_keeps_no_record(): void
    {
        $this->site();
        $this->actingWith($this->user());
        $this->deleteJson("/api/v1/websites/{$this->website->id}")->assertAccepted();
        $this->finishAll(AgentAction::Backup);
        // The record has the database on the different server before the panel removes it.
        $this->assertModelExists(DeletedWebsite::findOrFail($this->website->id));
        $this->getJson('/api/v1/deleted-websites')->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/deleted-websites/{$this->website->id}/restore")->assertJsonValidationErrors('website');

        $this->finishAll(AgentAction::DeleteDatabase, JobState::Failed);
        $this->assertModelExists($this->website);
        $this->assertSame(0, DeletedWebsite::count());
    }

    public function test_a_website_with_no_backup_of_its_files_has_no_record(): void
    {
        $this->site();
        Snapshot::where('part', Snapshot::WEBSITE)->delete();
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => '']);
        $this->actingWith($this->user());
        // With no backup target, there is no last backup.
        $this->deleteJson("/api/v1/websites/{$this->website->id}")->assertAccepted();
        $this->finishAll(AgentAction::DeleteDatabase);
        $this->finishAll(AgentAction::DeleteWebsite);
        $this->assertModelMissing($this->website);
        $this->assertSame(0, DeletedWebsite::count());
    }
}
