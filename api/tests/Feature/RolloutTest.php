<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Models\AgentJob;
use App\Models\Image;
use App\Models\Rollout;
use App\Models\Website;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\RolloutEngine;
use Tests\TestCase;

class RolloutTest extends TestCase
{
    private const OLD = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';

    private const OLDER = 'sha256:0000000000000000000000000000000000000000000000000000000000000000';

    private Image $image;

    protected function setUp(): void
    {
        parent::setUp();
        $customer = $this->customer();
        $server = $this->server();
        $this->image = $this->image(['available_tag' => '8.4.0-2', 'available_digest' => 'sha256:'.str_repeat('a', 64)]);
        foreach (range(1, 20) as $i) {
            $this->website($customer, $server, $this->image, "site{$i}.example");
        }
        $this->actingWith($this->user());
    }

    /** Finish all open jobs of the rollout with the same result. */
    private function finishOpenJobs(Rollout $rollout, JobState $state): int
    {
        $jobs = AgentJob::where('rollout_id', $rollout->id)->where('state', 'queued')->get();
        foreach ($jobs as $job) {
            app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'The health check failed.' : null);
        }

        return $jobs->count();
    }

    public function test_a_rollout_goes_through_the_stages(): void
    {
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->assertCreated()->json('id');
        $rollout = Rollout::findOrFail($id);

        $this->assertSame(1, $this->finishOpenJobs($rollout, JobState::Succeeded)); // canary
        $this->assertSame(1, $this->finishOpenJobs($rollout, JobState::Succeeded)); // 10% = 2 websites
        $this->assertSame(8, $this->finishOpenJobs($rollout, JobState::Succeeded)); // 50% = 10 websites
        $this->assertSame(10, $this->finishOpenJobs($rollout, JobState::Succeeded)); // everyone

        $this->getJson("/api/v1/rollouts/{$id}")->assertJsonPath('state', 'done')->assertJsonPath('healthy', 20);
        $this->assertSame('8.4.0-2', $this->image->fresh()->tag);
        $this->assertNull($this->image->fresh()->available_tag);
    }

    public function test_a_failed_canary_pauses_the_rollout(): void
    {
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');

        $this->finishOpenJobs(Rollout::findOrFail($id), JobState::Failed);

        $this->getJson("/api/v1/rollouts/{$id}")->assertJsonPath('state', 'paused')->assertJsonPath('rolledBack', 1)
            ->assertJsonPath('rollbacks.0.reason', 'The health check failed.');
    }

    public function test_only_one_rollout_runs_at_a_time(): void
    {
        $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->assertCreated();
        $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->assertJsonValidationErrors('imageId');
    }

    public function test_an_image_without_a_verified_signature_is_not_rolled_out(): void
    {
        $this->image->update(['signature_verified' => false]);

        $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->assertJsonValidationErrors(['imageId' => 'The new image has no verified signature.']);
    }

    public function test_roll_back_puts_updated_websites_on_the_previous_tag(): void
    {
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $rollout = Rollout::findOrFail($id);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        $this->postJson("/api/v1/rollouts/{$id}/pause")->assertJsonPath('state', 'paused');

        $this->postJson("/api/v1/rollouts/{$id}/roll-back")->assertJsonPath('state', 'rolled_back');
        $this->assertSame(0, $this->image->websites()->where('image_tag', '8.4.0-2')->count());
    }

    /** The image and the digest of the next job of a website. */
    private static function next(Website $website): array
    {
        $site = JobDispatcher::websitePayload($website->fresh())['website'];

        return [$site['image'], $site['imageDigest']];
    }

    public function test_a_website_that_the_rollout_did_not_update_keeps_the_old_digest(): void
    {
        $this->image->update(['digest' => self::OLD]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $rollout = Rollout::findOrFail($id);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        // The update of a website fails its health check, and a different website moves.
        $failed = AgentJob::where('rollout_id', $id)->where('state', 'queued')->sole();
        app(JobOutcome::class)->finish($failed, JobState::Failed, 'The health check failed.');
        $moving = $this->image->websites()->whereNotIn('id', AgentJob::where('rollout_id', $id)->select('website_id'))->firstOrFail();
        $moving->update(['status' => WebsiteStatus::Moving]);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        $this->assertSame('done', $rollout->fresh()->state->value);

        // Their next jobs do not run the new version with no health check. The pin has the
        // digest only, so that a later change of the image applies to them too.
        foreach ([Website::findOrFail($failed->website_id), $moving] as $website) {
            $this->assertSame(['8.4.0-1', ['digest' => self::OLD]], [$website->fresh()->image_tag, $website->fresh()->image_pin]);
            $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::next($website));
        }
        $this->assertSame(18, $this->image->websites()->whereNull('image_tag')->whereNull('image_pin')->count());
    }

    public function test_the_end_of_a_rollout_does_not_change_a_website_that_left_the_image(): void
    {
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $rollout = Rollout::findOrFail($id);
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        // The website changes to a different image, and an update of that image failed.
        $other = $this->image(['name' => 'FrankenPHP · PHP 8.3', 'php_version' => '8.3', 'reference' => 'ghcr.io/cloudfactory/frankenphp-php8.3', 'digest' => self::OLD]);
        $canary->update(['image_id' => $other->id, 'image_tag' => null, 'image_pin' => ['digest' => self::OLDER]]);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        $this->assertSame('done', $rollout->fresh()->state->value);

        $this->assertSame(['digest' => self::OLDER], $canary->fresh()->image_pin);
    }

    /** A job of the website that the panel sends while the update runs, for example a change of the PHP settings. */
    private function laterJob(Website $website): AgentJob
    {
        return app(JobDispatcher::class)->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website->fresh()), 'Apply PHP settings', $website);
    }

    private static function version(AgentJob $job): array
    {
        return [$job->payload['website']['image'], $job->payload['website']['imageDigest']];
    }

    public function test_a_pin_of_an_earlier_rollout_does_not_apply_to_the_update_or_to_its_roll_back(): void
    {
        $new = 'sha256:'.str_repeat('a', 64);
        $this->image->update(['digest' => self::OLD]);
        // The websites kept an older version at the end of an earlier rollout.
        $this->image->websites()->update(['image_tag' => '8.4.0-0', 'image_pin' => ['digest' => self::OLDER]]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $rollout = Rollout::findOrFail($id);
        $update = AgentJob::where('rollout_id', $id)->sole();
        $canary = Website::findOrFail($update->website_id);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-2', $new], self::version($update));
        // A job that the panel sends while the update runs has the version of before the update.
        $later = $this->laterJob($canary);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-0', self::OLDER], self::version($later));

        // The update succeeds. The website gets the new version in its pin, and the panel sends
        // the new version again after the later job.
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        $this->assertSame(['8.4.0-2', ['digest' => $new]], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        $again = AgentJob::where('website_id', $canary->id)->where('title', 'Update FrankenPHP · PHP 8.4 to 8.4.0-2')->whereNull('rollout_id')->sole();
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-2', $new], self::version($again));
        // When that change fails, the panel finds the version that the container runs.
        $this->assertTrue($again->payload[RolloutEngine::FROM_CONTAINER]);
        $this->assertArrayNotHasKey('revert', $again->payload);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-2', $new], self::next($canary));
        $stopped = AgentJob::where('rollout_id', $id)->where('state', 'queued')->sole();

        $this->postJson("/api/v1/rollouts/{$id}/roll-back")->assertJsonPath('state', 'rolled_back');
        // The updated website goes back to the previous version of the image, not to the older pin.
        $back = AgentJob::where('website_id', $canary->id)->where('title', 'Roll back FrankenPHP · PHP 8.4 to 8.4.0-1')->sole();
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::version($back));
        $this->assertSame(['8.4.0-1', null], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        // The job that the roll back stopped did not run: its website keeps the older version.
        $website = Website::findOrFail($stopped->website_id);
        $this->assertSame(['8.4.0-0', ['digest' => self::OLDER]], [$website->image_tag, $website->image_pin]);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-0', self::OLDER], self::next($website));
    }

    public function test_a_job_during_an_update_that_fails_keeps_the_old_version(): void
    {
        $this->image->update(['digest' => self::OLD]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        $later = $this->laterJob($canary);

        $this->finishOpenJobs(Rollout::findOrFail($id), JobState::Failed);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::version($later));
        $this->assertSame([null, null], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::next($canary));
        $this->assertSame(2, AgentJob::where('website_id', $canary->id)->count());
    }

    public function test_an_update_to_a_tag_with_no_known_digest_pulls_the_tag(): void
    {
        $this->image->update(['digest' => self::OLD, 'available_digest' => null]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        $this->finishOpenJobs(Rollout::findOrFail($id), JobState::Succeeded);

        // A later job does not go back to the old digest.
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-2', ''], self::next($canary));
    }

    public function test_a_website_that_leaves_the_image_before_its_stage_does_not_get_the_update(): void
    {
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $rollout = Rollout::findOrFail($id);
        $other = $this->image(['name' => 'FrankenPHP · PHP 8.3', 'php_version' => '8.3', 'reference' => 'ghcr.io/cloudfactory/frankenphp-php8.3', 'digest' => self::OLD]);
        $left = $this->image->websites()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
        $left->update(['image_id' => $other->id]);
        // A website that was removed does not stop the rollout.
        $this->image->websites()->whereKeyNot(AgentJob::where('rollout_id', $id)->value('website_id'))->firstOrFail()->delete();
        do {
            $count = $this->finishOpenJobs($rollout, JobState::Succeeded);
        } while ($count > 0);

        $this->assertSame('done', $rollout->fresh()->state->value);
        $this->assertSame(0, AgentJob::where('rollout_id', $id)->where('website_id', $left->id)->count());
        $this->assertSame([null, null], [$left->fresh()->image_tag, $left->fresh()->image_pin]);
        $this->assertSame(18, count($rollout->fresh()->updated_ids));
    }

    public function test_an_updated_website_that_runs_the_old_version_again_keeps_it_at_the_end(): void
    {
        $this->image->update(['digest' => self::OLD]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $rollout = Rollout::findOrFail($id);
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        // The website changes to a different image and back: the job of the change runs the
        // current version of the image, which is the old version until the end of the rollout.
        $canary->refresh()->update(['image_tag' => null, 'image_pin' => null]);
        do {
            $count = $this->finishOpenJobs($rollout, JobState::Succeeded);
        } while ($count > 0);

        $this->assertSame('done', $rollout->fresh()->state->value);
        $this->assertSame(['8.4.0-1', ['digest' => self::OLD]], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::next($canary));
    }

    public function test_a_failed_change_after_the_update_puts_back_the_version_of_the_later_job(): void
    {
        $new = 'sha256:'.str_repeat('a', 64);
        $this->image->update(['digest' => self::OLD]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        $later = $this->laterJob($canary);
        $this->finishOpenJobs(Rollout::findOrFail($id), JobState::Succeeded);
        $again = AgentJob::where('website_id', $canary->id)->where('title', 'Update FrankenPHP · PHP 8.4 to 8.4.0-2')->whereNull('rollout_id')->sole();

        // The later job runs the old version. When the new version fails after it, the agent
        // keeps the container of the later job.
        app(JobOutcome::class)->finish($later, JobState::Succeeded);
        app(JobOutcome::class)->finish($again, JobState::Failed, 'The website did not start.');
        // The old version is the version of the image until the end of the rollout: no pin.
        $this->assertSame(['8.4.0-1', null], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::next($canary));
    }

    public function test_a_failed_change_does_not_take_the_version_of_an_update_that_did_not_run(): void
    {
        $this->image->update(['digest' => self::OLD]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $rollout = Rollout::findOrFail($id);
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        $later = $this->laterJob($canary);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        $again = AgentJob::where('website_id', $canary->id)->where('title', 'Update FrankenPHP · PHP 8.4 to 8.4.0-2')->whereNull('rollout_id')->sole();
        do {
            $count = $this->finishOpenJobs($rollout, JobState::Succeeded);
        } while ($count > 0);
        // The next rollout sends its update while the jobs are open.
        $this->image->update(['available_tag' => '8.4.0-3', 'available_digest' => 'sha256:'.str_repeat('c', 64)]);
        $next = Rollout::findOrFail($this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id'));
        $this->assertSame(1, AgentJob::where('rollout_id', $next->id)->where('website_id', $canary->id)->count());

        app(JobOutcome::class)->finish($later, JobState::Succeeded);
        app(JobOutcome::class)->finish($again, JobState::Failed, 'The website did not start.');
        // The update of the next rollout counts only when it succeeds.
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::next($canary));
        $this->postJson("/api/v1/rollouts/{$next->id}/roll-back")->assertJsonPath('state', 'rolled_back');
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::next($canary));
    }

    public function test_a_failed_job_that_the_panel_sent_during_the_update_keeps_the_version_of_the_update(): void
    {
        $new = 'sha256:'.str_repeat('a', 64);
        $this->image->update(['digest' => self::OLD]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        // A change of the PHP settings while the update runs. When it fails, the agent keeps the
        // container of the update.
        $later = AgentJob::findOrFail($this->putJson("/api/v1/websites/{$canary->id}/runtime", ['phpIni' => ['memory_limit' => '512M']])->assertAccepted()->json('job.id'));
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::version($later));
        $this->finishOpenJobs(Rollout::findOrFail($id), JobState::Succeeded);
        $again = AgentJob::where('website_id', $canary->id)->where('title', 'Update FrankenPHP · PHP 8.4 to 8.4.0-2')->whereNull('rollout_id')->sole();

        app(JobOutcome::class)->finish($later, JobState::Failed, 'The website did not start.');
        $this->assertSame(['8.4.0-2', ['digest' => $new]], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        // The new version fails too. The container still runs the version of the update.
        app(JobOutcome::class)->finish($again, JobState::Failed, 'The website did not start.');
        $this->assertSame(['8.4.0-2', ['digest' => $new]], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-2', $new], self::next($canary));
    }

    public function test_a_failed_change_after_the_update_keeps_the_version_of_a_job_after_it(): void
    {
        $new = 'sha256:'.str_repeat('a', 64);
        $this->image->update(['digest' => self::OLD]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        $later = $this->laterJob($canary);
        $this->finishOpenJobs(Rollout::findOrFail($id), JobState::Succeeded);
        $again = AgentJob::where('website_id', $canary->id)->where('title', 'Update FrankenPHP · PHP 8.4 to 8.4.0-2')->whereNull('rollout_id')->sole();
        // A job after the new version has the new version.
        $after = $this->laterJob($canary);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-2', $new], self::version($after));

        app(JobOutcome::class)->finish($later, JobState::Succeeded);
        app(JobOutcome::class)->finish($again, JobState::Failed, 'The website did not start.');
        $this->assertSame(['8.4.0-2', ['digest' => $new]], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        app(JobOutcome::class)->finish($after, JobState::Succeeded);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-2', $new], self::next($canary));
    }

    public function test_a_failed_change_after_the_end_of_the_rollout_puts_back_the_version_of_the_later_job(): void
    {
        $this->image->update(['digest' => self::OLD]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $rollout = Rollout::findOrFail($id);
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        $later = $this->laterJob($canary);
        $this->finishOpenJobs($rollout, JobState::Succeeded);
        $again = AgentJob::where('website_id', $canary->id)->where('title', 'Update FrankenPHP · PHP 8.4 to 8.4.0-2')->whereNull('rollout_id')->sole();
        do {
            $count = $this->finishOpenJobs($rollout, JobState::Succeeded);
        } while ($count > 0);
        $this->assertSame('done', $rollout->fresh()->state->value);

        app(JobOutcome::class)->finish($later, JobState::Succeeded);
        app(JobOutcome::class)->finish($again, JobState::Failed, 'The website did not start.');
        $this->assertSame(['8.4.0-1', ['digest' => self::OLD]], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::next($canary));
    }

    public function test_a_failed_roll_back_keeps_the_version_that_the_container_runs(): void
    {
        $new = 'sha256:'.str_repeat('a', 64);
        $this->image->update(['digest' => self::OLD]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        $this->finishOpenJobs(Rollout::findOrFail($id), JobState::Succeeded);
        $this->postJson("/api/v1/rollouts/{$id}/roll-back")->assertJsonPath('state', 'rolled_back');
        $back = AgentJob::where('website_id', $canary->id)->where('title', 'Roll back FrankenPHP · PHP 8.4 to 8.4.0-1')->sole();

        app(JobOutcome::class)->finish($back, JobState::Failed, 'The website did not start.');
        $this->assertSame(['8.4.0-2', ['digest' => $new]], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-2', $new], self::next($canary));
    }

    public function test_a_change_of_the_image_during_an_update_that_the_roll_back_ends_keeps_the_update_when_it_fails(): void
    {
        $new = 'sha256:'.str_repeat('a', 64);
        $this->image->update(['digest' => self::OLD]);
        $other = $this->image(['name' => 'FrankenPHP · PHP 8.3', 'php_version' => '8.3', 'reference' => 'ghcr.io/cloudfactory/frankenphp-php8.3', 'digest' => self::OLDER]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $update = AgentJob::where('rollout_id', $id)->sole();
        $canary = Website::findOrFail($update->website_id);
        app(JobOutcome::class)->started($update);
        // The owner changes the image while the update runs, and the administrator rolls back.
        $change = AgentJob::findOrFail($this->putJson("/api/v1/websites/{$canary->id}/runtime", ['imageId' => $other->id])->assertAccepted()->json('job.id'));
        $this->postJson("/api/v1/rollouts/{$id}/roll-back")->assertJsonPath('state', 'rolled_back');
        app(JobOutcome::class)->finish($update, JobState::Succeeded);

        // The change fails, so the agent keeps the container of the update.
        app(JobOutcome::class)->finish($change, JobState::Failed, 'The website did not start.');
        $this->assertSame($this->image->id, $canary->fresh()->image_id);
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-2', $new], self::next($canary));
    }

    public function test_a_change_of_the_image_after_a_job_with_the_old_version_keeps_that_version_when_it_fails(): void
    {
        $this->image->update(['digest' => self::OLD]);
        $other = $this->image(['name' => 'FrankenPHP · PHP 8.3', 'php_version' => '8.3', 'reference' => 'ghcr.io/cloudfactory/frankenphp-php8.3', 'digest' => self::OLDER]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $update = AgentJob::where('rollout_id', $id)->sole();
        $canary = Website::findOrFail($update->website_id);
        app(JobOutcome::class)->started($update);
        // A job with the old version, and then a change of the image, while the update runs.
        $later = $this->laterJob($canary);
        $change = AgentJob::findOrFail($this->putJson("/api/v1/websites/{$canary->id}/runtime", ['imageId' => $other->id])->assertAccepted()->json('job.id'));
        $this->postJson("/api/v1/rollouts/{$id}/roll-back")->assertJsonPath('state', 'rolled_back');
        app(JobOutcome::class)->finish($update, JobState::Succeeded);

        app(JobOutcome::class)->finish($later, JobState::Succeeded);
        app(JobOutcome::class)->finish($change, JobState::Failed, 'The website did not start.');
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::next($canary));
    }

    public function test_a_failed_job_before_the_roll_back_keeps_the_version_of_the_roll_back(): void
    {
        $this->image->update(['digest' => self::OLD]);
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        $later = AgentJob::findOrFail($this->putJson("/api/v1/websites/{$canary->id}/runtime", ['phpIni' => ['memory_limit' => '512M']])->assertAccepted()->json('job.id'));
        $this->finishOpenJobs(Rollout::findOrFail($id), JobState::Succeeded);
        $again = AgentJob::where('website_id', $canary->id)->where('title', 'Update FrankenPHP · PHP 8.4 to 8.4.0-2')->whereNull('rollout_id')->sole();

        // The roll back runs after the open jobs. When they fail, the website keeps the version
        // of the roll back.
        $this->postJson("/api/v1/rollouts/{$id}/roll-back")->assertJsonPath('state', 'rolled_back');
        app(JobOutcome::class)->finish($later, JobState::Failed, 'The website did not start.');
        app(JobOutcome::class)->finish($again, JobState::Failed, 'The website did not start.');
        $this->assertSame(['8.4.0-1', null], [$canary->fresh()->image_tag, $canary->fresh()->image_pin]);
        $back = AgentJob::where('website_id', $canary->id)->where('title', 'Roll back FrankenPHP · PHP 8.4 to 8.4.0-1')->sole();
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::version($back));
        $this->assertSame(['ghcr.io/cloudfactory/frankenphp-php8.4:8.4.0-1', self::OLD], self::next($canary));
    }

    public function test_the_pin_has_the_digest_that_the_update_ran(): void
    {
        $id = $this->postJson('/api/v1/rollouts', ['imageId' => $this->image->id])->json('id');
        $canary = Website::findOrFail(AgentJob::where('rollout_id', $id)->sole()->website_id);
        // A check of the registry finds a newer digest while the update runs.
        $this->image->update(['available_digest' => 'sha256:'.str_repeat('b', 64)]);
        $this->finishOpenJobs(Rollout::findOrFail($id), JobState::Succeeded);

        $this->assertSame(['digest' => 'sha256:'.str_repeat('a', 64)], $canary->fresh()->image_pin);
    }
}
