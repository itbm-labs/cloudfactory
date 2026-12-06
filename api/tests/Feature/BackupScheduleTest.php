<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Http\Controllers\Api\PlanController;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\Setting;
use App\Models\Website;
use App\Services\Backups\BackupSchedule;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * G18: more than one backup of a website each day, the paths that the backups leave out, and
 * the scheduled backups of a website on or off.
 */
class BackupScheduleTest extends TestCase
{
    private const POLICY = ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.example.com/bucket/backups'];

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('backup_policy', self::POLICY);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A website on a plan with $perDay backups each day. */
    private function websiteWith(int $perDay, string $name = 'acme.example'): Website
    {
        $plan = $this->plan(['name' => "Plan {$name}", 'features' => ['backupsPerDay' => $perDay]]);

        return $this->website($this->customer($plan), $this->server(), $this->image(), $name);
    }

    /** @return list<string> The titles of the website backups that the panel started. */
    private function backups(): array
    {
        return AgentJob::where('action', AgentAction::Backup->value)->orderBy('id')->pluck('title')->all();
    }

    private function runAt(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'UTC'));
        $this->artisan('cloudfactory:backups')->assertSuccessful();
    }

    public function test_the_plan_sets_the_number_of_backups_each_day(): void
    {
        $this->assertSame(['03:00'], BackupSchedule::times(1));
        $this->assertSame(['03:00', '09:00', '15:00', '21:00'], BackupSchedule::times(4));
        Setting::put('backup_policy', ['time' => '22:30'] + self::POLICY);
        $this->assertSame(['02:30', '06:30', '10:30', '14:30', '18:30', '22:30'], BackupSchedule::times(6));
        $this->assertCount(24, BackupSchedule::times(24));

        $this->actingWith($this->user());
        $this->getJson('/api/v1/plan-features')->assertOk()->assertJsonFragment(['key' => 'backupsPerDay', 'kind' => 'limit', 'default' => 1, 'max' => 24]);
        $plan = $this->plan();
        $this->patchJson("/api/v1/plans/{$plan->id}", [...PlanController::present($plan), 'features' => ['backupsPerDay' => 6]])->assertOk();
        $this->assertSame(6, $plan->fresh()->limit('backupsPerDay'));
        // The number divides a day into equal intervals.
        foreach ([0, 5, 48] as $value) {
            $this->patchJson("/api/v1/plans/{$plan->id}", [...PlanController::present($plan), 'features' => ['backupsPerDay' => $value]])->assertJsonValidationErrors('features.backupsPerDay');
        }
        // A plan that does not set the limit has one backup each day.
        $this->assertSame(1, $this->plan(['name' => 'Basic'])->limit('backupsPerDay'));
    }

    public function test_a_website_has_a_backup_at_each_interval_after_the_policy_time(): void
    {
        $often = $this->websiteWith(4, 'often.example');
        $this->websiteWith(1, 'nightly.example');
        $this->websiteWith(24, 'hourly.example');

        $this->runAt('2026-11-25 03:00');
        $this->assertSame(['Nightly backup of hourly.example', 'Nightly backup of nightly.example', 'Nightly backup of often.example'], $this->backups());
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        // Each hour at the minute of the policy time. The panel starts each slot once.
        $this->runAt('2026-11-25 03:59');
        $this->assertCount(3, $this->backups());
        $this->runAt('2026-11-25 04:00');
        $this->runAt('2026-11-25 04:01');
        $this->assertSame(['Backup of hourly.example at 04:00 UTC'], array_slice($this->backups(), 3));
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        $this->runAt('2026-11-25 09:00');
        $this->assertSame(['Backup of hourly.example at 09:00 UTC', 'Backup of often.example at 09:00 UTC'], array_slice($this->backups(), 4));
        // The backups of the hours apply the retention policy, and keep each backup of the
        // last hours of the policy.
        $job = AgentJob::where('website_id', $often->id)->latest('id')->firstOrFail();
        $this->assertSame('scheduled', $job->payload['kind']);
        $this->assertSame(['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'hourly' => 24], $job->payload['retention']);
        $nightly = AgentJob::where('title', 'Nightly backup of nightly.example')->sole();
        $this->assertSame(['daily' => 7, 'weekly' => 4, 'monthly' => 6], $nightly->payload['retention']);

        // A backup that did not end continues. The website has its backup in the next slot.
        $this->runAt('2026-11-25 10:00');
        $this->assertCount(6, $this->backups());
        // After a stop of the scheduler, the panel starts only the newest slot.
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $this->runAt('2026-11-25 15:20');
        $this->assertSame(['Backup of hourly.example at 15:00 UTC', 'Backup of often.example at 15:00 UTC'], array_slice($this->backups(), 6));
    }

    public function test_the_policy_keeps_the_backups_of_the_last_hours(): void
    {
        $this->actingWith($this->user());
        $this->getJson('/api/v1/backup-policy')->assertJsonPath('hourly', 24);
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['hourly' => 48])->assertOk()->assertJsonPath('hourly', 48);
        // A change that does not give the hours keeps them.
        $this->putJson('/api/v1/backup-policy', self::POLICY)->assertOk()->assertJsonPath('hourly', 48);
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['hourly' => 169])->assertJsonValidationErrors('hourly');
        $website = $this->websiteWith(6);
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->getJson('/api/v1/backup-policy')->assertJsonPath('hourly', 48);

        // 0 keeps only the daily policy.
        Setting::put('backup_policy', self::POLICY + ['hourly' => 0]);
        $this->assertSame(['daily' => 7, 'weekly' => 4, 'monthly' => 6], BackupSchedule::retention($website));
    }

    public function test_the_backups_leave_out_the_excluded_paths(): void
    {
        $website = $this->websiteWith(1);
        $owner = $this->user(Role::Owner, $website->customer);
        $this->actingWith($owner);
        $this->getJson("/api/v1/websites/{$website->id}/backup-settings")->assertOk()
            ->assertExactJson(['enabled' => true, 'excludes' => [], 'backupsPerDay' => 1, 'times' => ['03:00']]);
        $this->putJson("/api/v1/websites/{$website->id}/backup-settings", ['excludes' => ['/wp-content/cache', '/tmp/a[1].log']])->assertOk()
            ->assertJsonPath('excludes', ['/wp-content/cache', '/tmp/a[1].log']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed backup settings', 'target' => $website->name]);

        $this->postJson("/api/v1/websites/{$website->id}/snapshots")->assertAccepted();
        $job = AgentJob::where('action', AgentAction::Backup->value)->sole();
        $this->assertSame(['/wp-content/cache', '/tmp/a[1].log'], $job->payload['excludes']);

        foreach ([['wp-content'], ['/'], ['/a/../etc'], ['/a/'], ['/a', '/a'], array_map(fn ($i) => "/cache-{$i}", range(0, 20))] as $excludes) {
            $this->putJson("/api/v1/websites/{$website->id}/backup-settings", ['excludes' => $excludes])->assertUnprocessable();
        }
        $this->putJson("/api/v1/websites/{$website->id}/backup-settings", ['excludes' => []])->assertOk()->assertJsonPath('excludes', []);
        $this->assertNull($website->fresh()->backup_excludes);
    }

    public function test_a_backup_of_the_databases_on_a_different_server_has_no_excluded_paths(): void
    {
        $website = $this->websiteWith(1);
        $website->update(['backup_excludes' => ['/cache']]);
        $data = $this->server(['name' => 'db-1']);
        $remote = DatabaseServer::create([
            'customer_id' => $website->customer_id, 'server_id' => $data->id, 'plan_id' => $website->plan_id, 'engine' => 'mariadb',
            'name' => 'shop-db', 'port' => 3307, 'status' => DatabaseServer::RUNNING, 'limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 5 * 1024 ** 3],
        ]);
        Database::create(['website_id' => $website->id, 'engine' => 'mariadb', 'name' => 'shop', 'database_server_id' => $remote->id]);
        $this->actingWith($this->user());
        $this->postJson("/api/v1/websites/{$website->id}/snapshots")->assertAccepted();
        $main = AgentJob::where('action', AgentAction::Backup->value)->where('server_id', $website->server_id)->sole();
        $part = AgentJob::where('action', AgentAction::Backup->value)->where('server_id', $data->id)->sole();
        $this->assertSame(['/cache'], $main->payload['excludes']);
        $this->assertTrue($part->payload['databasesOnly']);
        $this->assertArrayNotHasKey('excludes', $part->payload);
    }

    public function test_an_administrator_or_a_reseller_turns_off_the_backups_of_a_website(): void
    {
        $website = $this->websiteWith(4, 'off.example');
        $this->websiteWith(4, 'on.example');
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->putJson("/api/v1/websites/{$website->id}/backup-settings", ['enabled' => false])->assertForbidden();
        // The owner can give the value that the website has.
        $this->putJson("/api/v1/websites/{$website->id}/backup-settings", ['enabled' => true, 'excludes' => ['/cache']])->assertOk();

        $this->actingWith($this->user());
        $this->putJson("/api/v1/websites/{$website->id}/backup-settings", ['enabled' => false])->assertOk()
            ->assertJsonPath('enabled', false)->assertJsonPath('excludes', ['/cache'])->assertJsonPath('backupsPerDay', 4)
            ->assertJsonPath('times', ['03:00', '09:00', '15:00', '21:00']);

        $this->runAt('2026-11-25 03:00');
        $this->runAt('2026-11-25 09:00');
        $this->assertSame(['Nightly backup of on.example'], $this->backups());
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $this->runAt('2026-11-25 15:00');
        $this->assertSame(['Nightly backup of on.example', 'Backup of on.example at 15:00 UTC'], $this->backups());
        // A user can still make a backup.
        $this->postJson("/api/v1/websites/{$website->id}/snapshots")->assertAccepted();

        // A different customer cannot see the settings.
        $this->actingWith($this->user(Role::Owner, $this->customer()));
        $this->getJson("/api/v1/websites/{$website->id}/backup-settings")->assertNotFound();
    }
}
