<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Server;
use App\Models\Setting;
use App\Services\JobOutcome;
use App\Services\PanelUpdates;
use App\Services\ReleaseChecker;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * G20: an administrator updates the panel to a new release from the panel. The agent of the
 * panel server checks the release, makes a backup, installs the new agent, and the new agent
 * installs its own panel.
 */
class PanelUpdateTest extends TestCase
{
    private const TARGET = 's3:s3.example.com/bucket/backups';

    private const REPO = 'itbm-labs/panel-api';

    private Server $panel;

    protected function setUp(): void
    {
        parent::setUp();
        // The tests compare the times that the panel writes with now().
        $this->freezeSecond();
        config(['cloudfactory.agent.latest_version' => '0.4.0', 'cloudfactory.registry' => 'ghcr.io/itbm-labs']);
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => self::TARGET]);
        Setting::put('backup_credentials', Crypt::encryptString(json_encode(['AWS_ACCESS_KEY_ID' => 'shared', 'AWS_SECRET_ACCESS_KEY' => 'secret'])));
        Setting::put(ReleaseChecker::SETTING, ['version' => '0.5.0', 'checkedAt' => now()->subHour()->toIso8601String(), 'error' => null]);
        $this->panel = $this->server([
            'name' => 'panel-1', 'local' => true, 'agent_version' => '0.4.0',
            'agent_token_hash' => hash('sha256', 'cfa_panel'), 'certificate_fingerprint' => self::LOCAL_FINGERPRINT,
        ]);
    }

    private function update(): array
    {
        return Setting::get(PanelUpdates::SETTING);
    }

    private function finish(?string $jobId, JobState $state = JobState::Succeeded, array $result = [], ?string $error = null): AgentJob
    {
        $job = AgentJob::findOrFail($jobId);
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? ($error ?? 'the agent stopped') : null, $result);

        return $job->fresh();
    }

    private function report(string $version): void
    {
        $this->asLocalAgent('cfa_panel')->postJson('/api/agent/v1/report', ['agentVersion' => $version])->assertOk();
    }

    /** Starts an update as an administrator, and gives the ID of the job of the check. */
    private function start(array $body = []): string
    {
        $this->actingWith($this->user(Role::Administrator));

        return $this->postJson('/api/v1/panel/update', $body + ['version' => '0.5.0'])->assertAccepted()->json('job.id');
    }

    /** Starts an update and completes the stages before $stage. Gives the ID of the job of $stage. */
    private function startTo(string $stage): ?string
    {
        $jobId = $this->start();
        foreach (['check', 'backup', 'agent', 'wait_agent'] as $done) {
            if ($done === $stage) {
                return $jobId;
            }
            match ($done) {
                'check' => $this->finish($jobId),
                'backup' => $this->finish($jobId, result: ['snapshotId' => str_repeat('ab', 32), 'sizeBytes' => 1024, 'forgotten' => []]),
                'agent' => $this->finish($jobId, result: ['version' => '0.5.0']),
                'wait_agent' => $this->report('0.5.0'),
            };
            $jobId = $this->update()['jobId'];
        }

        return $jobId;
    }

    public function test_an_administrator_updates_the_panel_through_each_stage(): void
    {
        $this->actingWith($this->user(Role::Administrator));
        $this->getJson('/api/v1/panel/update')->assertOk()->assertExactJson([
            'currentVersion' => '0.4.0',
            'release' => ['version' => '0.5.0', 'checkedAt' => now()->subHour()->toIso8601String(), 'error' => null],
            'update' => null,
            'backupUnavailable' => null,
            'blocked' => null,
        ]);

        $response = $this->postJson('/api/v1/panel/update', ['version' => '0.5.0'])->assertAccepted()
            ->assertJsonPath('update.fromVersion', '0.4.0')->assertJsonPath('update.toVersion', '0.5.0')
            ->assertJsonPath('update.state', 'running')->assertJsonPath('update.stage', 'check')
            ->assertJsonPath('update.skipBackup', false)->assertJsonPath('update.agentReplaced', false)
            ->assertJsonPath('job.action', 'CheckPanelUpdate')->assertJsonMissingPath('update.agentFinishedAt');
        $check = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame($check->id, $response->json('update.jobId'));
        $this->assertSame($this->panel->id, $check->server_id);
        $this->assertSame(['version' => '0.5.0'], $check->payload);
        $this->assertSame('Check the update of the panel to 0.5.0', $check->title);
        $this->assertSame(['Pull panel images', 'Check migrations'], $check->steps);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Started panel update', 'target' => '0.4.0 to 0.5.0']);
        $this->getJson('/api/v1/panel/update')->assertJsonPath('update.id', $response->json('update.id'))
            ->assertJsonPath('blocked', 'An update of the panel is in progress. Wait until it is complete.');
        $this->postJson('/api/v1/panel/update', ['version' => '0.5.0'])->assertJsonValidationErrors(['version' => 'in progress']);

        // The check passed: the agent makes a backup of the kind "update".
        $this->finish($check->id);
        $backup = AgentJob::findOrFail($this->update()['jobId']);
        $this->assertSame('backup', $this->update()['stage']);
        $this->assertSame(AgentAction::BackupPanel, $backup->action);
        $this->assertSame(['kind' => 'update', 'target' => self::TARGET.'/panel', 'retention' => ['last' => 10]], $backup->payload);
        $this->assertSame('Back up the panel before the update to 0.5.0', $backup->title);

        // The backup is complete: the agent installs the agent of the release.
        $this->finish($backup->id, result: ['snapshotId' => str_repeat('ab', 32), 'sizeBytes' => 1024, 'forgotten' => []]);
        $this->assertDatabaseHas('panel_snapshots', ['kind' => 'update', 'restic_id' => str_repeat('ab', 32)]);
        $agent = AgentJob::findOrFail($this->update()['jobId']);
        $this->assertSame('agent', $this->update()['stage']);
        $this->assertTrue($this->update()['agentReplaced']);
        $this->assertSame(AgentAction::UpdateAgent, $agent->action);
        $this->assertSame(['version' => '0.5.0', 'allowDowngrade' => false], $agent->payload);
        $this->assertSame('Update agent on panel-1 to 0.5.0', $agent->title);

        // The panel waits for the report of the new agent. The result of the job is not the sign.
        $this->finish($agent->id, result: ['version' => '0.5.0']);
        $this->assertSame('wait_agent', $this->update()['stage']);
        $this->assertNull($this->update()['jobId']);
        $this->assertNotNull($this->update()['agentFinishedAt']);
        $this->getJson('/api/v1/panel/update')->assertJsonPath('update.stage', 'wait_agent')->assertJsonMissingPath('update.agentFinishedAt');
        $this->report('0.4.0');
        $this->assertSame('wait_agent', $this->update()['stage']);
        $this->assertSame(3, AgentJob::count());

        // The new agent reports: it installs its own panel, and puts back the old agent on a failure.
        $this->report('v0.5.0');
        $panel = AgentJob::findOrFail($this->update()['jobId']);
        $this->assertSame('panel', $this->update()['stage']);
        $this->assertSame(AgentAction::UpdatePanel, $panel->action);
        $this->assertSame(['version' => '0.5.0', 'rollbackAgent' => true], $panel->payload);
        $this->assertSame('Update the panel to 0.5.0', $panel->title);
        $this->assertSame(['Check migrations', 'Stop the panel and copy the database', 'Update the panel containers', 'Update the panel route', 'Check the panel'], $panel->steps);
        // A second report does not start a second job.
        $this->report('0.5.0');
        $this->assertSame(4, AgentJob::count());

        $this->finish($panel->id, result: ['version' => '0.5.0']);
        $this->assertSame('done', $this->update()['state']);
        $this->assertNotNull($this->update()['finishedAt']);
        $this->assertNull($this->update()['error']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Updated the panel', 'target' => '0.4.0 to 0.5.0', 'actor' => 'System']);
        $this->assertSame(4, AgentJob::count());
    }

    public function test_an_update_with_no_backup_skips_the_backup(): void
    {
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => '']);
        $this->actingWith($this->user(Role::Administrator));
        $this->getJson('/api/v1/panel/update')->assertJsonPath('backupUnavailable', 'No backup target is set.')->assertJsonPath('blocked', null);
        $this->postJson('/api/v1/panel/update', ['version' => '0.5.0'])->assertUnprocessable()->assertJsonPath('errors.version.0',
            'The panel cannot make a backup before the update: No backup target is set. Set the backup storage, or update with no backup.');
        $this->assertSame(0, AgentJob::count());

        $check = $this->postJson('/api/v1/panel/update', ['version' => '0.5.0', 'skipBackup' => true])->assertAccepted()
            ->assertJsonPath('update.skipBackup', true)->json('job.id');
        $this->finish($check);
        $this->assertSame('agent', $this->update()['stage']);
        $this->assertSame(AgentAction::UpdateAgent, AgentJob::findOrFail($this->update()['jobId'])->action);
        $this->assertSame(0, AgentJob::where('action', AgentAction::BackupPanel->value)->count());
    }

    public function test_an_agent_that_has_the_release_installs_the_panel_at_once(): void
    {
        $this->panel->update(['agent_version' => 'v0.5.0']);
        $jobId = $this->startTo('backup');
        $this->finish($jobId, result: ['snapshotId' => str_repeat('ab', 32), 'sizeBytes' => 1024, 'forgotten' => []]);

        $update = $this->update();
        $this->assertSame('panel', $update['stage']);
        $this->assertFalse($update['agentReplaced']);
        $panel = AgentJob::findOrFail($update['jobId']);
        $this->assertSame(AgentAction::UpdatePanel, $panel->action);
        $this->assertSame(['version' => '0.5.0', 'rollbackAgent' => false], $panel->payload);
        $this->assertSame(0, AgentJob::where('action', AgentAction::UpdateAgent->value)->count());
    }

    public function test_a_failure_in_each_stage_ends_the_update(): void
    {
        foreach ([
            'check' => 'The check of the update failed: the migration 2026_01_01_000000 changed',
            'backup' => 'The backup before the update failed: the agent stopped',
            'agent' => 'The update of the agent failed: the agent stopped',
            'panel' => 'The update of the panel failed: the agent stopped',
        ] as $stage => $error) {
            Setting::where('key', PanelUpdates::SETTING)->delete();
            $this->panel->update(['agent_version' => '0.4.0']);
            $jobId = $this->startTo($stage);
            $this->finish($jobId, JobState::Failed, error: $stage === 'check' ? 'the migration 2026_01_01_000000 changed' : null);

            $update = $this->update();
            $this->assertSame('failed', $update['state'], $stage);
            $this->assertSame($stage, $update['stage']);
            $this->assertSame($jobId, $update['jobId']);
            $this->assertSame($error, $update['error']);
            $this->assertNotNull($update['finishedAt']);
            $this->assertSame(0, AgentJob::whereIn('state', [JobState::Queued->value, JobState::Running->value])->count(), "a failure in the stage {$stage} started a job");
            // The administrator can start the update again.
            $this->getJson('/api/v1/panel/update')->assertJsonPath('update.state', 'failed')->assertJsonPath('update.error', $error)->assertJsonPath('blocked', null);
        }
        $this->assertSame(4, AuditEntry::where('action', 'Panel update failed')->where('target', '0.4.0 to 0.5.0')->count());
    }

    public function test_the_update_fails_when_the_new_agent_does_not_report(): void
    {
        $this->startTo('wait_agent');
        $this->travel(9)->minutes();
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $this->assertSame('running', $this->update()['state']);

        $this->travel(2)->minutes();
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $update = $this->update();
        $this->assertSame('failed', $update['state']);
        $this->assertSame('wait_agent', $update['stage']);
        $this->assertSame('The agent of the panel server did not start with version 0.5.0 in 10 minutes. systemd can have put back the previous agent. The panel did not change.', $update['error']);
        // A late report does not start the panel update.
        $this->report('0.5.0');
        $this->assertSame(0, AgentJob::where('action', AgentAction::UpdatePanel->value)->count());
    }

    public function test_an_update_that_does_not_complete_in_4_hours_fails(): void
    {
        // The panel fails each job after 3 hours, and the hook then ends the update. This rule
        // ends an update whose job is not there, for example after a restore of the database.
        $this->startTo('check');
        Setting::put(PanelUpdates::SETTING, [...$this->update(), 'startedAt' => now()->subMinutes(239)->toIso8601String()]);
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $this->assertSame('running', $this->update()['state']);

        Setting::put(PanelUpdates::SETTING, [...$this->update(), 'startedAt' => now()->subMinutes(241)->toIso8601String()]);
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $this->assertSame(['failed', 'The update did not complete in 4 hours. Start the update again.'], [$this->update()['state'], $this->update()['error']]);
        // The update no longer blocks a new update. The open job of the check still does.
        $this->getJson('/api/v1/panel/update')->assertOk()->assertJsonPath('blocked', 'The panel server has a job that is not complete: Check the update of the panel to 0.5.0. Wait until that job is complete.');
    }

    public function test_the_4_hour_rule_does_not_stop_the_stage_panel(): void
    {
        // The new panel can operate already. The job of the stage gives the result.
        $jobId = $this->startTo('panel');
        Setting::put(PanelUpdates::SETTING, [...$this->update(), 'startedAt' => now()->subMinutes(241)->toIso8601String()]);
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $this->assertSame(['running', 'panel'], [$this->update()['state'], $this->update()['stage']]);

        $this->finish($jobId, result: ['version' => '0.5.0']);
        $this->assertSame('done', $this->update()['state']);
    }

    public function test_the_hook_ignores_the_other_jobs(): void
    {
        $jobId = $this->start();
        // A job of the same action that is not the job of the update.
        $other = AgentJob::create(['server_id' => $this->panel->id, 'action' => AgentAction::CheckPanelUpdate, 'payload' => ['version' => '0.5.0'], 'title' => 'x', 'state' => JobState::Running, 'steps' => []]);
        $this->finish($other->id);
        // A manual backup of the panel while the update checks the release.
        $backup = AgentJob::create(['server_id' => $this->panel->id, 'action' => AgentAction::BackupPanel, 'payload' => ['kind' => 'manual', 'target' => self::TARGET.'/panel'], 'title' => 'x', 'state' => JobState::Running, 'steps' => []]);
        $this->finish($backup->id, JobState::Failed);
        $this->assertSame(['running', 'check', $jobId], [$this->update()['state'], $this->update()['stage'], $this->update()['jobId']]);
        $this->assertSame(3, AgentJob::count());
    }

    public function test_a_restored_update_does_not_start_again(): void
    {
        // A restore of the backup "before an update" puts back the update in the stage "backup".
        foreach ([
            'the update is older than 3 hours' => ['startedAt' => now()->subHours(4)->toIso8601String()],
            'the panel has a different version' => ['fromVersion' => '0.3.0'],
        ] as $case => $change) {
            Setting::where('key', PanelUpdates::SETTING)->delete();
            $jobId = $this->startTo('backup');
            Setting::put(PanelUpdates::SETTING, [...$this->update(), ...$change]);
            $this->finish($jobId, result: ['snapshotId' => str_repeat('cd', 32), 'sizeBytes' => 1024, 'forgotten' => []]);

            $this->assertSame(0, AgentJob::where('action', AgentAction::UpdateAgent->value)->count(), $case);
            $update = $this->update();
            $this->assertSame('failed', $update['state'], $case);
            $this->assertSame('backup', $update['stage'], $case);
            $this->assertStringStartsWith('The update stopped', $update['error'], $case);
        }
    }

    public function test_the_panel_server_does_not_update_its_agent_or_reboot_during_an_update(): void
    {
        $other = $this->server(['name' => 'web-2']);
        $panelJob = $this->startTo('panel');
        foreach (['update-agent', 'reboot', 'install-updates'] as $action) {
            $this->postJson("/api/v1/servers/{$this->panel->id}/{$action}")->assertJsonValidationErrors(['server' => 'The panel updates itself. Wait until the update is complete.']);
        }
        // The update makes its own backup of the panel, and then stops the panel.
        $this->postJson('/api/v1/panel-backups')->assertJsonValidationErrors(['target' => 'The panel updates itself. Wait until the update is complete.']);
        $this->artisan('cloudfactory:backups', ['--now' => true])->expectsOutputToContain('No panel backup: an update of the panel is in progress.')->assertSuccessful();
        $this->assertSame(0, AgentJob::where('action', AgentAction::BackupPanel->value)->get()->filter(fn (AgentJob $j) => $j->payload['kind'] === 'scheduled')->count());
        // The scheduled host updates of the panel server wait.
        $this->panel->update(['update_policy' => 'all', 'maintenance_window' => '00:00-23:59', 'pending_updates' => [['name' => 'openssl', 'security' => true]]]);
        $this->artisan('cloudfactory:host-updates')->assertSuccessful();
        $this->assertSame(0, AgentJob::where('action', AgentAction::InstallHostUpdates->value)->count());
        $this->postJson("/api/v1/servers/{$other->id}/update-agent")->assertAccepted();
        $this->assertSame('healthy', $this->panel->fresh()->state);

        $this->finish($panelJob, result: ['version' => '0.5.0']);
        $this->postJson("/api/v1/servers/{$this->panel->id}/update-agent")->assertAccepted();
    }

    public function test_an_update_does_not_start_when_the_panel_server_is_busy(): void
    {
        $this->actingWith($this->user(Role::Administrator));
        $blocked = function (string $text) {
            $this->getJson('/api/v1/panel/update')->assertOk()->assertJsonPath('blocked', $text);
            // The test sends more requests than the limit of the route permits.
            $this->travel(1)->minutes();
            $this->postJson('/api/v1/panel/update', ['version' => '0.5.0', 'skipBackup' => true])->assertUnprocessable()->assertJsonPath('errors.version.0', $text);
        };

        $this->postJson('/api/v1/panel/update', ['version' => '0.6.0'])->assertJsonValidationErrors(['version' => 'Release 0.6.0 is not the available release. The available release is 0.5.0.']);
        $this->postJson('/api/v1/panel/update', ['skipBackup' => true])->assertJsonValidationErrors(['version']);

        // An open job that changes the panel server, its agent or the panel.
        foreach ([AgentAction::UpdateAgent, AgentAction::UpdatePanel, AgentAction::CheckPanelUpdate, AgentAction::Reboot, AgentAction::InstallHostUpdates] as $action) {
            $job = AgentJob::create(['server_id' => $this->panel->id, 'action' => $action, 'payload' => [], 'title' => "Job {$action->value}", 'state' => JobState::Queued, 'steps' => []]);
            $blocked("The panel server has a job that is not complete: Job {$action->value}. Wait until that job is complete.");
            $job->update(['state' => JobState::Succeeded]);
        }
        // A job of a different server or of a different action does not block the update.
        AgentJob::create(['server_id' => $this->server()->id, 'action' => AgentAction::Reboot, 'payload' => [], 'title' => 'x', 'state' => JobState::Running, 'steps' => []]);
        AgentJob::create(['server_id' => $this->panel->id, 'action' => AgentAction::SetMesh, 'payload' => [], 'title' => 'x', 'state' => JobState::Running, 'steps' => []]);
        $this->getJson('/api/v1/panel/update')->assertJsonPath('blocked', null);

        $backup = AgentJob::create(['server_id' => $this->panel->id, 'action' => AgentAction::BackupPanel, 'payload' => [], 'title' => 'x', 'state' => JobState::Running, 'steps' => []]);
        $blocked('A backup of the panel is in progress. Wait until it is complete.');
        $backup->update(['state' => JobState::Failed]);

        foreach (['offline', 'rebooting'] as $state) {
            $this->panel->update(['state' => $state]);
            $blocked("The panel server panel-1 is {$state}. Wait until it is healthy.");
        }
        $this->panel->update(['state' => 'degraded']);
        $this->getJson('/api/v1/panel/update')->assertJsonPath('blocked', null);

        $this->panel->update(['local' => false]);
        $blocked('The panel has no agent on its own server.');
        $this->panel->update(['local' => true]);

        // No release: the panel has the newest release, or the release is not newer than the panel.
        foreach ([null, '0.4.0', '0.3.9'] as $version) {
            Setting::put(ReleaseChecker::SETTING, ['version' => $version, 'checkedAt' => now()->toIso8601String(), 'error' => null]);
            $blocked('No new release is available.');
        }
        $this->assertSame(0, AgentJob::where('action', AgentAction::CheckPanelUpdate->value)->where('state', JobState::Queued->value)->count());
        $this->assertNull(Setting::get(PanelUpdates::SETTING));
    }

    public function test_only_an_administrator_updates_the_panel(): void
    {
        foreach ([$this->user(Role::Reseller), $this->user(Role::Owner, $this->customer())] as $user) {
            $this->actingWith($user);
            $this->getJson('/api/v1/panel/update')->assertForbidden();
            $this->postJson('/api/v1/panel/update', ['version' => '0.5.0'])->assertForbidden();
            $this->postJson('/api/v1/panel/update/check')->assertForbidden();
        }
        // A token needs the scope platform:write for a change.
        $this->actingWith($this->user(Role::Administrator), ['platform:read']);
        $this->getJson('/api/v1/panel/update')->assertOk();
        $this->postJson('/api/v1/panel/update', ['version' => '0.5.0'])->assertForbidden();
        $this->assertSame(0, AgentJob::count());
    }

    // The release check (ReleaseChecker): the panel reads the tags of the image "panel-api" in
    // its registry, and takes the newest release with a good signature.

    /** @var array<string, string> Digest of each tag in the fake registry. */
    private array $tags = [];

    /** @var array<string, array{0: string, 1: string}> Signed payload and signature of each digest. */
    private array $signed = [];

    private bool $registryDown = false;

    private \OpenSSLAsymmetricKey $key;

    private function fakeRegistry(): void
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $path = sys_get_temp_dir().'/cf-test-release-'.getmypid().'.pub';
        file_put_contents($path, openssl_pkey_get_details($this->key)['key']);
        config(['cloudfactory.cosign_public_key' => $path]);
        Http::fake(function (Request $request) {
            $url = $request->url();
            if ($this->registryDown) {
                return Http::response('', 503);
            }
            if (str_starts_with($url, 'https://ghcr.io/token')) {
                return Http::response(['token' => 'pull-token']);
            }
            if (! $request->hasHeader('Authorization', 'Bearer pull-token')) {
                return Http::response('', 401, ['WWW-Authenticate' => 'Bearer realm="https://ghcr.io/token",service="ghcr.io",scope="repository:x:pull"']);
            }
            if (str_starts_with($url, 'https://ghcr.io/v2/'.self::REPO.'/tags/list')) {
                return Http::response(['name' => self::REPO, 'tags' => [...array_keys($this->tags), 'latest']]);
            }
            if (preg_match('#/manifests/sha256-([a-f0-9]{64})\.sig$#', $url, $m)) {
                $signed = $this->signed['sha256:'.$m[1]] ?? null;

                return $signed ? Http::response(['schemaVersion' => 2, 'layers' => [[
                    'mediaType' => 'application/vnd.dev.cosign.simplesigning.v1+json',
                    'digest' => 'sha256:'.hash('sha256', $signed[0]),
                    'annotations' => ['dev.cosignproject.cosign/signature' => $signed[1]],
                ]]]) : Http::response('', 404);
            }
            if (preg_match('#/manifests/([^/]+)$#', $url, $m)) {
                $digest = $this->tags[$m[1]] ?? null;

                return $digest ? Http::response('', 200, ['Docker-Content-Digest' => $digest]) : Http::response('', 404);
            }
            if (preg_match('#/blobs/sha256:([a-f0-9]{64})$#', $url, $m)) {
                foreach ($this->signed as [$payload]) {
                    if (hash('sha256', $payload) === $m[1]) {
                        return Http::response($payload);
                    }
                }
            }

            return Http::response('', 404);
        });
    }

    /** Adds a tag of the image "panel-api", signed with the release key or not. */
    private function push(string $tag, bool $signed = true): void
    {
        $digest = 'sha256:'.hash('sha256', $tag);
        $this->tags[$tag] = $digest;
        if ($signed) {
            $payload = json_encode(['critical' => [
                'identity' => ['docker-reference' => 'ghcr.io/'.self::REPO],
                'image' => ['docker-manifest-digest' => $digest],
                'type' => 'cosign container image signature',
            ], 'optional' => null]);
            openssl_sign($payload, $signature, $this->key, OPENSSL_ALGO_SHA256);
            $this->signed[$digest] = [$payload, base64_encode($signature)];
        }
    }

    public function test_the_release_check_takes_the_newest_signed_release(): void
    {
        $this->fakeRegistry();
        Setting::where('key', ReleaseChecker::SETTING)->delete();
        $this->push('0.3.0');
        $this->push('0.4.0');
        $this->push('0.5.0');
        $this->push('v0.5.1');
        // A test version and a rebuild are not releases of the panel.
        $this->push('0.6.0-rc.1');
        $this->push('0.5.1-r2');
        // A tag with no good signature.
        $this->push('0.7.0', signed: false);

        $this->actingWith($this->user(Role::Administrator));
        $this->getJson('/api/v1/panel/update')->assertJsonPath('release', ['version' => null, 'checkedAt' => null, 'error' => null])
            ->assertJsonPath('blocked', 'No new release is available.');
        $this->postJson('/api/v1/panel/update/check')->assertOk()
            ->assertJsonPath('currentVersion', '0.4.0')
            ->assertJsonPath('release.version', '0.5.1')->assertJsonPath('release.checkedAt', now()->toIso8601String())->assertJsonPath('release.error', null)
            ->assertJsonPath('blocked', null);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Refused release without a good signature', 'target' => 'ghcr.io/'.self::REPO.':0.7.0']);
        // The panel did not read the digest of a tag that is not a release.
        $this->assertEmpty(Http::recorded(fn (Request $r) => str_contains($r->url(), '-rc.1') || str_contains($r->url(), '-r2')));

        // The scheduler runs the same check.
        $this->artisan('cloudfactory:check-release')->expectsOutput('Release 0.5.1 is available. The panel has 0.4.0.')->assertSuccessful();
        // After the update, the panel has the release, and no update is available.
        config(['cloudfactory.agent.latest_version' => '0.5.1']);
        $this->assertNull(ReleaseChecker::last()['version']);
        $this->artisan('cloudfactory:check-release')->expectsOutput('The panel has the newest release (0.5.1).')->assertSuccessful();
    }

    public function test_a_failed_release_check_keeps_the_release_and_the_error(): void
    {
        $this->fakeRegistry();
        $this->push('0.5.0');
        $this->actingWith($this->user(Role::Administrator));
        $this->postJson('/api/v1/panel/update/check')->assertOk()->assertJsonPath('release.version', '0.5.0')->assertJsonPath('release.error', null);

        $this->registryDown = true;
        $this->travel(1)->hours();
        $this->postJson('/api/v1/panel/update/check')->assertOk()
            ->assertJsonPath('release.version', '0.5.0')->assertJsonPath('release.checkedAt', now()->toIso8601String())
            ->assertJsonPath('release.error', fn ($error) => is_string($error) && $error !== '');
        $this->artisan('cloudfactory:check-release')->assertFailed();
        // The release stays available, so the administrator can update.
        $this->postJson('/api/v1/panel/update', ['version' => '0.5.0'])->assertAccepted();

        // Without the release key, the panel accepts no release.
        config(['cloudfactory.cosign_public_key' => '/nonexistent/cosign.pub']);
        $this->registryDown = false;
        $this->assertStringContainsString('public key', ReleaseChecker::make()->check()['error']);
    }
}
