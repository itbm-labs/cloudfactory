<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Http\Controllers\Api\BackupController;
use App\Models\AgentJob;
use App\Models\PanelSnapshot;
use App\Models\Server;
use App\Models\Setting;
use App\Services\AgentClient;
use App\Services\JobOutcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * G05: the encrypted backups of the panel. The agent of the panel server makes them with the
 * recovery key of that server. The panel does not have the key.
 */
class PanelBackupTest extends TestCase
{
    private const TARGET = 's3:s3.example.com/bucket/backups';

    private Server $panel;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => self::TARGET]);
        Setting::put('backup_credentials', Crypt::encryptString(json_encode(['AWS_ACCESS_KEY_ID' => 'shared', 'AWS_SECRET_ACCESS_KEY' => 'secret'])));
        $this->panel = $this->server(['name' => 'panel-1', 'local' => true, 'certificate_pem' => 'x', 'certificate_fingerprint' => str_repeat('a', 64)]);
    }

    private function finish(string $jobId, JobState $state = JobState::Succeeded, array $result = []): AgentJob
    {
        $job = AgentJob::findOrFail($jobId);
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'failed' : null, $result);

        return $job->fresh();
    }

    public function test_the_panel_repository_is_below_the_backup_target(): void
    {
        foreach ([
            self::TARGET => self::TARGET.'/panel',
            'b2:bucket:' => 'b2:bucket:panel',
            'azure:container:/backups' => 'azure:container:/backups/panel',
            'sftp://u1@backup.example.com:23//home/backups' => 'sftp://u1@backup.example.com:23//home/backups/panel',
            'rest:https://backup.example.com:8000/' => 'rest:https://backup.example.com:8000/panel',
        ] as $target => $want) {
            $this->assertSame($want, BackupController::childTarget($target, 'panel'));
        }
    }

    public function test_an_administrator_backs_up_the_panel_and_lists_its_backups(): void
    {
        $this->actingWith($this->user(Role::Administrator));
        $this->getJson('/api/v1/panel-backups')->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('repository', self::TARGET.'/panel')->assertJsonPath('unavailable', null)->assertJsonPath('running', false);

        $id = $this->postJson('/api/v1/panel-backups')->assertAccepted()->json('job.id');
        $job = AgentJob::findOrFail($id);
        $this->assertSame(AgentAction::BackupPanel, $job->action);
        $this->assertSame($this->panel->id, $job->server_id);
        $this->assertSame(['kind' => 'manual', 'target' => self::TARGET.'/panel', 'retention' => ['last' => 10]], $job->payload);
        $this->assertSame(['Dump the panel database', 'Upload to backup storage', 'Apply retention'], $job->steps);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Backed up the panel', 'target' => self::TARGET.'/panel']);
        // One backup of the panel at a time.
        $this->getJson('/api/v1/panel-backups')->assertJsonPath('running', true);
        $this->postJson('/api/v1/panel-backups')->assertJsonValidationErrors(['target' => 'in progress']);

        $old = PanelSnapshot::create(['kind' => 'manual', 'restic_id' => str_repeat('cd', 32), 'size_bytes' => 1, 'target' => self::TARGET.'/panel']);
        $this->finish($id, result: ['snapshotId' => str_repeat('ef', 32), 'sizeBytes' => 50331648, 'forgotten' => [str_repeat('cd', 32)]]);
        $this->getJson('/api/v1/panel-backups')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kind', 'manual')->assertJsonPath('data.0.resticId', str_repeat('ef', 32))
            ->assertJsonPath('data.0.sizeBytes', 50331648)->assertJsonPath('data.0.target', self::TARGET.'/panel');
        $this->assertModelMissing($old);
    }

    public function test_the_agent_gets_the_shared_key_and_no_password(): void
    {
        // The panel server has its own key for its repository. That key has no access to the
        // repository of the panel.
        $this->panel->setBackupCredentials(['AWS_ACCESS_KEY_ID' => 'own', 'AWS_SECRET_ACCESS_KEY' => 'own-secret']);
        $this->actingWith($this->user(Role::Administrator));
        $id = $this->postJson('/api/v1/panel-backups')->assertAccepted()->json('job.id');
        $sent = null;
        Http::fake(function ($request) use (&$sent) {
            $sent = $request->data();

            return Http::response(['jobId' => 'x']);
        });
        app(AgentClient::class)->send(AgentJob::with('server')->findOrFail($id));
        $this->assertSame(['AWS_ACCESS_KEY_ID' => 'shared', 'AWS_SECRET_ACCESS_KEY' => 'secret'], (array) $sent['credentials']);
        $this->assertSame(self::TARGET.'/panel', $sent['target']);
        $this->assertStringEndsWith('/BackupPanel', Http::recorded()[0][0]->url());
    }

    public function test_only_an_administrator_sees_the_panel_backups(): void
    {
        $customer = $this->customer();
        foreach ([$this->user(Role::Reseller), $this->user(Role::Owner, $customer)] as $user) {
            $this->actingWith($user);
            $this->getJson('/api/v1/panel-backups')->assertForbidden();
            $this->postJson('/api/v1/panel-backups')->assertForbidden();
        }
        $this->assertSame(0, AgentJob::count());
    }

    public function test_a_backup_needs_a_target_the_shared_key_and_the_panel_server(): void
    {
        $this->actingWith($this->user(Role::Administrator));
        Setting::where('key', 'backup_credentials')->delete();
        $this->postJson('/api/v1/panel-backups')->assertJsonValidationErrors(['target' => 'Set the shared key']);
        $this->getJson('/api/v1/panel-backups')->assertJsonPath('unavailable', 'The panel backups use the shared key of the backup storage. Set the shared key.');
        // A REST server can work with no credentials.
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 'rest:https://backup.example.com:8000/']);
        $this->getJson('/api/v1/panel-backups')->assertJsonPath('unavailable', null);

        $this->panel->update(['local' => false]);
        $this->postJson('/api/v1/panel-backups')->assertJsonValidationErrors(['target' => 'no agent on its own server']);
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => '']);
        $this->getJson('/api/v1/panel-backups')->assertJsonPath('repository', null)->assertJsonPath('unavailable', 'No backup target is set.');
        $this->assertSame(0, AgentJob::count());
    }

    public function test_the_nightly_job_backs_up_the_panel_with_the_retention_policy(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-25 03:00', 'UTC'));
        Artisan::call('cloudfactory:backups');
        $job = AgentJob::where('action', AgentAction::BackupPanel->value)->sole();
        $this->assertSame($this->panel->id, $job->server_id);
        $this->assertSame('Nightly backup of the panel', $job->title);
        $this->assertSame(['kind' => 'scheduled', 'target' => self::TARGET.'/panel', 'retention' => ['daily' => 7, 'weekly' => 4, 'monthly' => 6]], $job->payload);

        // A backup that did not end continues. The panel makes no second backup.
        Artisan::call('cloudfactory:backups', ['--now' => true]);
        $this->assertSame(1, AgentJob::where('action', AgentAction::BackupPanel->value)->count());
        // A failed backup records nothing.
        $this->finish($job->id, JobState::Failed);
        $this->assertSame(0, PanelSnapshot::count());
    }

    public function test_the_installer_gets_the_storage_and_records_a_backup(): void
    {
        $this->assertSame(0, Artisan::call('cloudfactory:panel-backup', ['action' => 'config']));
        $this->assertSame([
            'target' => self::TARGET.'/panel',
            'credentials' => ['AWS_ACCESS_KEY_ID' => 'shared', 'AWS_SECRET_ACCESS_KEY' => 'secret'],
            'retention' => ['last' => 10],
        ], json_decode(Artisan::output(), true));

        $old = PanelSnapshot::create(['kind' => 'update', 'restic_id' => str_repeat('cd', 32), 'size_bytes' => 1, 'target' => self::TARGET.'/panel']);
        $this->assertSame(0, Artisan::call('cloudfactory:panel-backup', ['action' => 'record', '--kind' => 'update', '--snapshot' => str_repeat('ab', 32), '--size' => '2048', '--forgotten' => [str_repeat('cd', 32)]]));
        $this->assertDatabaseHas('panel_snapshots', ['kind' => 'update', 'restic_id' => str_repeat('ab', 32), 'size_bytes' => 2048, 'target' => self::TARGET.'/panel']);
        $this->assertModelMissing($old);
        // A value that is not valid records nothing.
        $this->assertSame(1, Artisan::call('cloudfactory:panel-backup', ['action' => 'record', '--kind' => 'scheduled', '--snapshot' => str_repeat('ab', 32)]));
        $this->assertSame(1, Artisan::call('cloudfactory:panel-backup', ['action' => 'record', '--kind' => 'update', '--snapshot' => 'x; rm']));
        $this->assertSame(1, PanelSnapshot::count());

        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => '']);
        Artisan::call('cloudfactory:panel-backup', ['action' => 'config']);
        $this->assertSame(['target' => null], json_decode(Artisan::output(), true));
    }

    public function test_a_backup_of_a_different_server_records_nothing(): void
    {
        $other = $this->server(['name' => 'web-2']);
        $job = AgentJob::create(['server_id' => $other->id, 'action' => AgentAction::BackupPanel, 'payload' => ['kind' => 'manual', 'target' => self::TARGET.'/panel'], 'title' => 'x', 'state' => JobState::Running, 'steps' => []]);
        $this->finish($job->id, result: ['snapshotId' => str_repeat('ef', 32), 'sizeBytes' => 1, 'forgotten' => []]);
        $this->assertSame(0, PanelSnapshot::count());
    }
}
