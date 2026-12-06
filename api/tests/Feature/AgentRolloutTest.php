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
use Tests\TestCase;

/** G20: the update of the agents of all servers in stages. */
class AgentRolloutTest extends TestCase
{
    /** @var list<Server> the servers with an older agent, in the order of the rollout */
    private array $old;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['cloudfactory.agent.latest_version' => '0.5.0']);
        $this->server(['name' => 'panel-1', 'local' => true, 'agent_version' => '0.4.0']);
        $this->server(['name' => 'web-new', 'agent_version' => '0.5.0']);
        // The servers with the fewest websites come first, in the order of their names.
        $busy = $this->remote('web-a');
        $this->website($this->customer(), $busy, $this->image(), 'a.example');
        $d = $this->remote('web-d');
        $this->old = [$this->remote('web-b'), $this->remote('web-c'), $d, $busy];
        $this->actingWith($this->user(Role::Administrator));
    }

    private function remote(string $name): Server
    {
        return $this->server(['name' => $name, 'agent_version' => '0.4.0', 'agent_token_hash' => hash('sha256', "cfa_{$name}"), 'certificate_fingerprint' => hash('sha256', $name)]);
    }

    /** The agent of a server reports its version, as it does after it starts. */
    private function report(Server $server, string $version): void
    {
        $this->withToken("cfa_{$server->name}")->withHeader('X-Cloudfactory-Edge', '1')->withHeader('X-Client-Cert-Sha256', hash('sha256', $server->name))
            ->postJson('/api/agent/v1/report', ['agentVersion' => $version])->assertOk();
        $this->flushHeaders();
    }

    private function finish(AgentJob $job, JobState $state = JobState::Succeeded, ?string $error = null): void
    {
        app(JobOutcome::class)->finish($job->fresh(), $state, $state === JobState::Failed ? ($error ?? 'the agent stopped') : null, ['version' => '0.5.0']);
    }

    /** @return list<AgentJob> the open jobs UpdateAgent */
    private function open(): array
    {
        return AgentJob::where('action', AgentAction::UpdateAgent->value)->whereIn('state', [JobState::Queued->value, JobState::Running->value])->orderBy('created_at')->get()->all();
    }

    /** The job and the report of each open server. */
    private function complete(): void
    {
        foreach ($this->open() as $job) {
            $this->finish($job);
            $this->report($job->server, '0.5.0');
        }
    }

    private function rollout(): array
    {
        return $this->getJson('/api/v1/agent-rollout')->assertOk()->json();
    }

    public function test_an_administrator_updates_all_agents_in_stages(): void
    {
        $overview = $this->rollout();
        $this->assertSame('0.5.0', $overview['version']);
        $this->assertSame(['web-b', 'web-c', 'web-d', 'web-a'], array_column($overview['outdated'], 'name'));
        $this->assertNull($overview['rollout']);
        $this->assertNull($overview['blocked']);

        $rollout = $this->postJson('/api/v1/agent-rollout')->assertAccepted()->json('rollout');
        $this->assertSame(['running', '0.5.0'], [$rollout['state'], $rollout['toVersion']]);
        $this->assertSame([1, 1, 2, 4], array_column($rollout['stages'], 'servers'));
        // Stage 1: one server.
        $this->assertSame(['web-b'], array_map(fn (AgentJob $j) => $j->server->name, $this->open()));
        $job = $this->open()[0];
        $this->assertSame(['version' => '0.5.0', 'allowDowngrade' => false], $job->payload);
        $this->assertSame('Update agent on web-b to 0.5.0', $job->title);

        // The job ends before the new agent starts. The panel waits for its report.
        $this->finish($job);
        $this->assertSame('waiting', $this->rollout()['rollout']['servers'][0]['state']);
        $this->assertSame([], $this->open());
        // A report of the old version does not complete the server.
        $this->report($this->old[0], '0.4.0');
        $this->assertSame('waiting', $this->rollout()['rollout']['servers'][0]['state']);
        $this->report($this->old[0], '0.5.0');

        // 10% of 4 servers is one server, so the stage of 50% starts: one more server.
        $this->assertSame(['web-c'], array_map(fn (AgentJob $j) => $j->server->name, $this->open()));
        $this->assertSame(['done', 'done', 'in_progress', 'waiting'], array_column($this->rollout()['rollout']['stages'], 'state'));
        $this->complete();
        $this->assertSame(['web-d', 'web-a'], array_map(fn (AgentJob $j) => $j->server->name, $this->open()));
        $this->complete();

        $rollout = $this->rollout()['rollout'];
        $this->assertSame(['done', 4, 0], [$rollout['state'], $rollout['updated'], $rollout['failed']]);
        $this->assertNotNull($rollout['finishedAt']);
        $this->assertSame([], $this->rollout()['outdated']);
        $this->assertSame('Each server has agent version 0.5.0 or later.', $this->rollout()['blocked']);
        $this->assertTrue(AuditEntry::where('action', 'Started update of the agents')->where('target', '0.5.0')->exists());
    }

    public function test_a_failure_pauses_the_rollout_and_resume_tries_again(): void
    {
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        $this->finish($this->open()[0], JobState::Failed, 'Download agent binary: the server runs other jobs now, for example a backup. Update the agent when they are complete');
        $rollout = $this->rollout()['rollout'];
        $this->assertSame(['paused', 'failed', 1], [$rollout['state'], $rollout['servers'][0]['state'], $rollout['failed']]);
        $this->assertStringContainsString('runs other jobs now', $rollout['servers'][0]['error']);
        $this->assertSame([], $this->open());
        // An update of the panel waits until the rollout is complete or stopped.
        Setting::put(ReleaseChecker::SETTING, ['version' => '0.6.0', 'checkedAt' => now()->toIso8601String(), 'error' => null]);
        $this->assertSame('An update of the agents is in progress. Wait until it is complete, or stop it.', PanelUpdates::blocked());

        $this->postJson('/api/v1/agent-rollout/resume')->assertOk()->assertJsonPath('rollout.state', 'running');
        $this->assertSame(['web-b'], array_map(fn (AgentJob $j) => $j->server->name, $this->open()));
        $this->assertSame(['updating', null], [$this->rollout()['rollout']['servers'][0]['state'], $this->rollout()['rollout']['servers'][0]['error']]);
        // Resume of a rollout that runs is refused.
        $this->postJson('/api/v1/agent-rollout/resume')->assertStatus(409);
    }

    public function test_a_server_whose_new_agent_does_not_report_fails(): void
    {
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        $this->finish($this->open()[0]);
        $this->travel(9)->minutes();
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $this->assertSame('waiting', $this->rollout()['rollout']['servers'][0]['state']);

        $this->travel(2)->minutes();
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $rollout = $this->rollout()['rollout'];
        $this->assertSame(['paused', 'failed'], [$rollout['state'], $rollout['servers'][0]['state']]);
        $this->assertSame('The agent did not start with version 0.5.0 in 10 minutes. systemd can have put back the previous agent.', $rollout['servers'][0]['error']);
        // A late report does not change a failed server. Resume tries it again.
        $this->report($this->old[0], '0.5.0');
        $this->assertSame('failed', $this->rollout()['rollout']['servers'][0]['state']);
    }

    public function test_pause_waits_for_the_servers_that_update_and_stop_ends_the_rollout(): void
    {
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        $this->complete();
        $this->assertCount(1, $this->open());
        $this->postJson('/api/v1/agent-rollout/pause')->assertOk()->assertJsonPath('rollout.state', 'paused');
        // The server of the stage completes its update. The next stage does not start.
        $this->complete();
        $this->assertSame([], $this->open());
        $this->assertSame(['done', 'done', 'pending', 'pending'], array_column($this->rollout()['rollout']['servers'], 'state'));

        $this->postJson('/api/v1/agent-rollout/resume')->assertOk();
        $this->assertCount(2, $this->open());
        [$held, $sent] = $this->open();
        // The job of an offline server waits in the panel, so it does not run after the stop.
        // The panel can have sent the job of the other server, so that server completes its update.
        $held->server->update(['state' => 'offline']);
        $this->postJson('/api/v1/agent-rollout/stop')->assertOk()->assertJsonPath('rollout.state', 'stopped');
        $this->assertSame(JobState::Failed, $held->fresh()->state);
        $this->assertSame('Stopped with the update of the agents.', $held->fresh()->error);
        $this->assertSame(JobState::Queued, $sent->fresh()->state);
        $this->postJson('/api/v1/agent-rollout/stop')->assertStatus(422)->assertJsonPath('errors.rollout.0', 'No update of the agents is in progress.');
        // A new rollout updates only the servers with an older agent.
        $this->assertSame(['web-d', 'web-a'], array_column($this->rollout()['outdated'], 'name'));
    }

    public function test_a_server_that_has_the_new_agent_or_an_open_update_needs_no_new_job(): void
    {
        // web-c has an update of the agent that runs. An administrator updates web-d by hand.
        $open = AgentJob::create(['server_id' => $this->old[1]->id, 'action' => AgentAction::UpdateAgent, 'payload' => ['version' => '0.5.0', 'allowDowngrade' => false], 'title' => 'x', 'state' => JobState::Running, 'steps' => []]);
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        $this->old[2]->update(['agent_version' => '0.5.0']);
        $first = array_values(array_filter($this->open(), fn (AgentJob $j) => $j->id !== $open->id));
        $this->finish($first[0]);
        $this->report($this->old[0], '0.5.0');
        // The rollout keeps the job of web-c.
        $this->assertSame([$open->id], array_map(fn (AgentJob $j) => $j->id, $this->open()));
        $this->assertSame($open->id, $this->rollout()['rollout']['servers'][1]['jobId']);

        $this->finish($open);
        $this->report($this->old[1], '0.5.0');
        // web-d seems to have the new agent: only web-a gets a job. The report of web-d completes it.
        $this->assertSame(['web-a'], array_map(fn (AgentJob $j) => $j->server->name, $this->open()));
        $this->assertSame('waiting', $this->rollout()['rollout']['servers'][2]['state']);
        $this->report($this->old[2], '0.5.0');
        $this->assertSame('done', $this->rollout()['rollout']['servers'][2]['state']);
    }

    public function test_resume_does_not_complete_a_server_whose_new_agent_did_not_report(): void
    {
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        // The job succeeds, and the panel saves the version of its result. No agent reports.
        $this->finish($this->open()[0]);
        $this->assertSame('0.5.0', $this->old[0]->fresh()->agent_version);
        $this->travel(11)->minutes();
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $this->assertSame(['paused', 'failed'], [$this->rollout()['rollout']['state'], $this->rollout()['rollout']['servers'][0]['state']]);

        // Resume waits for a report of the canary. The next stage does not start.
        $this->postJson('/api/v1/agent-rollout/resume')->assertOk();
        $this->assertSame(['waiting', 'pending', 'pending', 'pending'], array_column($this->rollout()['rollout']['servers'], 'state'));
        $this->assertSame([], $this->open());
        $this->travel(11)->minutes();
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $this->assertSame(['paused', 'failed'], [$this->rollout()['rollout']['state'], $this->rollout()['rollout']['servers'][0]['state']]);

        $this->postJson('/api/v1/agent-rollout/resume')->assertOk();
        $this->report($this->old[0], '0.5.0');
        $this->assertSame(['done', 'updating', 'pending', 'pending'], array_column($this->rollout()['rollout']['servers'], 'state'));
    }

    public function test_the_rollout_skips_a_server_that_is_removed_or_lost(): void
    {
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        // web-c will be lost before its stage, and web-d is removed before its stage.
        $this->old[1]->update(['state' => 'lost']);
        $this->deleteJson('/api/v1/servers/'.$this->old[2]->id)->assertSuccessful();
        // The administrator removes web-b while it updates. Its job goes with it.
        $this->deleteJson('/api/v1/servers/'.$this->old[0]->id)->assertSuccessful();
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();

        $rollout = $this->rollout()['rollout'];
        $this->assertSame(['skipped', 'skipped', 'skipped', 'updating'], array_column($rollout['servers'], 'state'));
        $this->assertSame(['The server is not in the panel now.', 'The server is lost.', 'The server is not in the panel now.', null], array_column($rollout['servers'], 'error'));
        $this->assertSame('running', $rollout['state']);
        $this->complete();
        $rollout = $this->rollout()['rollout'];
        $this->assertSame(['done', 1, 0], [$rollout['state'], $rollout['updated'], $rollout['failed']]);
    }

    public function test_the_next_server_takes_the_place_of_a_skipped_canary(): void
    {
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        $this->deleteJson('/api/v1/servers/'.$this->old[0]->id)->assertSuccessful();
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        // Only web-c updates: it is the canary now. The stage of 10% waits for its report.
        $this->assertSame(['web-c'], array_map(fn (AgentJob $j) => $j->server->name, $this->open()));
        $rollout = $this->rollout()['rollout'];
        $this->assertSame(['skipped', 'updating', 'pending', 'pending'], array_column($rollout['servers'], 'state'));
        $this->assertSame(['in_progress', 'waiting', 'waiting', 'waiting'], array_column($rollout['stages'], 'state'));
        $this->assertSame([1, 1, 2, 3], array_column($rollout['stages'], 'servers'));
    }

    public function test_a_complete_stage_keeps_its_number_of_servers_after_a_skip(): void
    {
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        $this->complete();
        $this->complete();
        // The stage of 50% (2 servers) is complete, and web-d and web-a update. web-d is lost.
        $this->assertSame([1, 1, 2, 4], array_column($this->rollout()['rollout']['stages'], 'servers'));
        $this->old[2]->update(['state' => 'lost']);
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $this->assertSame([1, 1, 2, 3], array_column($this->rollout()['rollout']['stages'], 'servers'));
        $this->complete();
        $rollout = $this->rollout()['rollout'];
        $this->assertSame(['done', [1, 1, 2, 3]], [$rollout['state'], array_column($rollout['stages'], 'servers')]);
    }

    public function test_a_server_that_a_recovery_makes_lost_is_skipped(): void
    {
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        // A recovery fences an offline server: the server is lost, and its open jobs fail.
        $this->old[0]->update(['state' => 'lost']);
        $this->finish($this->open()[0], JobState::Failed, 'The server is lost. The panel recovers its parts on a different server.');
        $rollout = $this->rollout()['rollout'];
        $this->assertSame(['running', 'skipped', 'The server is lost.'], [$rollout['state'], $rollout['servers'][0]['state'], $rollout['servers'][0]['error']]);
        $this->assertSame(['web-c'], array_map(fn (AgentJob $j) => $j->server->name, $this->open()));
    }

    public function test_a_newer_agent_completes_a_server(): void
    {
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        $this->finish($this->open()[0]);
        $this->report($this->old[0], '0.5.1');
        $this->assertSame('done', $this->rollout()['rollout']['servers'][0]['state']);
    }

    public function test_a_server_with_an_older_update_that_runs_fails(): void
    {
        // An administrator started an update of web-b to an older release before the rollout.
        AgentJob::create(['server_id' => $this->old[0]->id, 'action' => AgentAction::UpdateAgent, 'payload' => ['version' => 'v0.4.5', 'allowDowngrade' => false], 'title' => 'x', 'state' => JobState::Running, 'steps' => []]);
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        $rollout = $this->rollout()['rollout'];
        $this->assertSame(['paused', 'failed'], [$rollout['state'], $rollout['servers'][0]['state']]);
        $this->assertSame('The server has an update of its agent to version 0.4.5 that is not complete. Wait until it is complete, then select Resume.', $rollout['servers'][0]['error']);
    }

    public function test_a_server_whose_job_is_not_in_the_panel_fails(): void
    {
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        $this->open()[0]->delete();
        $this->artisan('cloudfactory:check-jobs')->assertSuccessful();
        $rollout = $this->rollout()['rollout'];
        $this->assertSame(['paused', 'failed', 'The job of the update is not in the panel now.'], [$rollout['state'], $rollout['servers'][0]['state'], $rollout['servers'][0]['error']]);
    }

    public function test_the_overview_shows_the_newest_rollout_of_the_same_second(): void
    {
        // The clock does not move in this test, so the rollouts have the same time.
        $this->postJson('/api/v1/agent-rollout')->assertAccepted();
        $this->postJson('/api/v1/agent-rollout/stop')->assertOk();
        $id = $this->postJson('/api/v1/agent-rollout')->assertAccepted()->json('rollout.id');
        $this->assertSame([$id, 'running'], [$this->rollout()['rollout']['id'], $this->rollout()['rollout']['state']]);
    }

    public function test_the_rollout_refuses_to_start_when_it_cannot_run(): void
    {
        // An update of the panel installs the agent of the panel server.
        Setting::put(PanelUpdates::SETTING, ['id' => 'x', 'state' => 'running', 'stage' => 'agent', 'toVersion' => '0.5.0']);
        $this->getJson('/api/v1/agent-rollout')->assertJsonPath('blocked', 'The panel updates itself. Wait until the update is complete.');
        $this->postJson('/api/v1/agent-rollout')->assertStatus(422)->assertJsonPath('errors.rollout.0', 'The panel updates itself. Wait until the update is complete.');
        Setting::where('key', PanelUpdates::SETTING)->delete();

        // An offline server is not in the rollout.
        foreach ($this->old as $server) {
            $server->update(['state' => 'offline']);
        }
        $this->assertFalse($this->rollout()['outdated'][0]['inRollout']);
        $this->postJson('/api/v1/agent-rollout')->assertStatus(422)->assertJsonPath('errors.rollout.0', 'No server with an older agent is healthy or degraded.');
        $this->old[2]->update(['state' => 'degraded']);
        $rollout = $this->postJson('/api/v1/agent-rollout')->assertAccepted()->json('rollout');
        $this->assertSame(['web-d'], array_column($rollout['servers'], 'name'));
        $this->postJson('/api/v1/agent-rollout')->assertStatus(422)->assertJsonPath('errors.rollout.0', 'An update of the agents is in progress. Wait until it is complete, or stop it.');
    }

    public function test_only_administrators_with_the_servers_scope_update_the_agents(): void
    {
        $this->actingWith($this->user(Role::Reseller, $this->customer(attributes: ['role' => 'reseller'])));
        $this->getJson('/api/v1/agent-rollout')->assertForbidden();
        $this->postJson('/api/v1/agent-rollout')->assertForbidden();
    }
}
