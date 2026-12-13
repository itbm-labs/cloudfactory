<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Models\AgentJob;
use App\Models\Website;
use App\Models\WordPressSite;
use App\Services\JobOutcome;
use App\Services\WordPress;
use App\Services\WordPressPublish;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** FR-205: the publish of a staging copy to its live site, with a restore point of the live site. */
class WordPressPublishTest extends TestCase
{
    private function finish(AgentJob $job, JobState $state, array $result = [], ?string $error = null, int $step = 0): void
    {
        app(JobOutcome::class)->started($job);
        $job->update(['step' => $step]);
        app(JobOutcome::class)->finish($job->fresh(), $state, $error, $result);
    }

    /**
     * A live WordPress site and its staging copy on one server, each with a MariaDB database.
     *
     * @return array{0: Website, 1: Website}
     */
    private function sites(): array
    {
        $server = $this->server(['agent_features' => [WordPress::FEATURE, WordPress::CLONE_FEATURE, WordPressPublish::FEATURE]]);
        $customer = $this->customer();
        $live = $this->website($customer, $server, $this->image(), 'acme.example', ['unix_user' => 'acme_x7k2']);
        $copy = $this->website($customer, $server, $this->image(), 'staging.acme.example', ['unix_user' => 'staging_ab12', 'staging_of' => $live->id]);
        $databases = $this->databaseServerOf($live);
        foreach ([[$live, '6.8.1', 'https://acme.example'], [$copy, '6.9', 'https://staging.acme.example']] as [$website, $version, $url]) {
            $database = $website->databases()->create(['engine' => 'mariadb', 'name' => $website->unix_user.'_wp', 'database_server_id' => $databases->id]);
            $website->wordpress()->create(['status' => WordPressSite::READY, 'database_id' => $database->id, 'version' => $version, 'site_url' => $url]);
        }
        $this->actingWith($this->user(Role::Owner, $customer));

        return [$live, $copy];
    }

    public function test_a_publish_replaces_the_live_site_after_a_restore_point(): void
    {
        [$live, $copy] = $this->sites();
        $databaseServer = $live->databases()->value('database_server_id');

        $response = $this->postJson("/api/v1/websites/{$copy->id}/wordpress/publish", ['files' => true, 'uploads' => true, 'database' => true])->assertAccepted()
            ->assertJsonPath('liveWebsiteId', $live->id)->assertJsonPath('job.title', 'Publish staging.acme.example to acme.example: files, uploads, database');
        $job = AgentJob::findOrFail($response->json('job.id'));
        // The job is a job of the live site. The agent replaces the addresses of the copy.
        $this->assertSame([$live->id, AgentAction::PublishStagingCopy], [$job->website_id, $job->action]);
        $this->assertSame([
            'websiteId' => $live->id, 'copyId' => $copy->id, 'copyName' => 'staging.acme.example', 'files' => true, 'uploads' => true,
            'database' => ['engine' => 'mariadb', 'name' => 'acme_x7k2_wp', 'databaseServer' => $databaseServer],
            'copyDatabase' => ['engine' => 'mariadb', 'name' => 'staging_ab12_wp', 'databaseServer' => $databaseServer],
            'url' => 'https://acme.example', 'fromUrls' => ['https://staging.acme.example'], 'healthCheck' => WordPress::HEALTH_CHECK,
        ], $job->payload);
        $this->assertSame(['Check the sites', 'Save a restore point', 'Prepare the copy', 'Publish the copy', 'Health check'], $job->steps);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Published staging copy', 'target' => 'staging.acme.example → acme.example']);

        // While the job runs, nothing else reads or changes the two sites.
        $this->postJson("/api/v1/websites/{$copy->id}/wordpress/publish", ['files' => true, 'database' => false])->assertJsonValidationErrors(['website' => 'WordPress has a job on']);
        $this->postJson("/api/v1/websites/{$copy->id}/wordpress/updates", ['core' => 'minor'])->assertConflict()->assertJsonPath('message', 'WordPress has a job on this website now. Wait until it is complete.');
        // The WordPress tab of the copy shows the job.
        $this->getJson("/api/v1/websites/{$copy->id}/wordpress")->assertOk()->assertJsonPath('busy', $job->id);
        $this->postJson("/api/v1/websites/{$copy->id}/wordpress/cli", ['args' => ['plugin', 'list']])->assertConflict()->assertJsonPath('message', 'The panel publishes a staging copy now. Wait until it is complete.');
        $this->postJson("/api/v1/websites/{$live->id}/wordpress/cli", ['args' => ['plugin', 'list']])->assertConflict();
        $this->postJson("/api/v1/websites/{$live->id}/wordpress/check")->assertConflict()->assertJsonPath('message', 'WordPress has a job on this website now. Wait until it is complete.');
        $this->deleteJson("/api/v1/websites/{$copy->id}")->assertJsonValidationErrors(['website' => 'The panel publishes a staging copy now.']);
        $this->deleteJson("/api/v1/websites/{$live->id}")->assertJsonValidationErrors(['website' => 'The panel publishes a staging copy now.']);
        $this->postJson("/api/v1/websites/{$live->id}/clone", ['name' => 'shop.example'])->assertJsonValidationErrors(['website' => 'WordPress in this website is not ready.']);

        $this->finish($job, JobState::Succeeded, ['before' => ['version' => '6.8.1'], 'wordpress' => ['version' => '6.9', 'siteUrl' => 'https://acme.example', 'plugins' => [], 'themes' => []]], step: 5);
        $site = $live->wordpress()->firstOrFail();
        $this->assertSame(['6.9', 'https://acme.example', null], [$site->version, $site->site_url, $site->error]);
        $this->assertSame(['6.8.1', true, 'staging.acme.example'], [$site->restore_point['version'], $site->restore_point['database'], $site->restore_point['publishedFrom']]);
        $this->getJson("/api/v1/websites/{$live->id}/wordpress")->assertOk()->assertJsonPath('wordpress.restorePoint.publishedFrom', 'staging.acme.example');
        // The copy stays as it is. The owner can roll back the publish.
        $this->assertSame('6.9', $copy->wordpress()->value('version'));
        $this->postJson("/api/v1/websites/{$live->id}/wordpress/restore")->assertAccepted();
    }

    public function test_a_publish_of_the_files_keeps_the_database_of_the_live_site_in_the_restore_point(): void
    {
        [$live, $copy] = $this->sites();
        $response = $this->postJson("/api/v1/websites/{$copy->id}/wordpress/publish", ['files' => true, 'database' => false])->assertAccepted()
            ->assertJsonPath('job.title', 'Publish staging.acme.example to acme.example: files');
        $p = AgentJob::findOrFail($response->json('job.id'))->payload;
        $this->assertSame([true, false, 'acme_x7k2_wp'], [$p['files'], $p['uploads'], $p['database']['name']]);
        $this->assertArrayNotHasKey('copyDatabase', $p);
    }

    public function test_a_failed_publish_keeps_or_puts_back_the_live_site(): void
    {
        [$live, $copy] = $this->sites();
        $publish = fn () => AgentJob::findOrFail($this->postJson("/api/v1/websites/{$copy->id}/wordpress/publish", ['files' => true, 'database' => true])->assertAccepted()->json('job.id'));
        $site = fn () => $live->wordpress()->firstOrFail();

        // Before the restore point: the live site and its restore point stay.
        $this->finish($publish(), JobState::Failed, error: 'the staging copy: the website is stopped; start it first', step: 0);
        $this->assertSame([null, null], [$site()->restore_point, $site()->error]);

        // The copy did not go to the live site: the restore point is new, and the live site has no error.
        $this->finish($publish(), JobState::Failed, error: 'copy the files of the staging copy: exit status 2', step: 2);
        $this->assertSame(['staging.acme.example', null], [$site()->restore_point['publishedFrom'], $site()->error]);

        // The agent put back the restore point after the health check. The visitors could see
        // the copy, so the page cache goes.
        $live->update(['edge' => ['cache' => ['enabled' => true, 'ttlSeconds' => 600, 'exclude' => []]]]);
        $purges = fn () => AgentJob::where('website_id', $live->id)->where('action', AgentAction::PurgeWebsiteCache->value)->count();
        $this->finish($publish(), JobState::Failed, error: 'copy the files of the staging copy: exit status 2', step: 2);
        $this->assertSame(0, $purges());
        $this->finish($publish(), JobState::Failed, error: 'the health check failed after the publish: status 500; the agent put back the restore point', step: 4);
        $this->assertStringStartsWith('The panel did not publish staging.acme.example: ', $site()->error);
        $this->assertSame(['6.8.1', 1], [$site()->version, $purges()]);

        // The agent ran the job again after a restart, and could not put back the restore point
        // of the first try. The step is 0 again, but the live site changed.
        $live->wordpress()->update(['restore_point' => null, 'error' => null]);
        $this->finish($publish(), JobState::Failed, error: 'Check the sites: an earlier try of the publish changed the live site, and the agent could not put back the restore point: exit status 2', step: 0);
        $this->assertStringStartsWith('The panel did not publish staging.acme.example: ', $site()->error);
        $this->assertSame(['staging.acme.example', 2], [$site()->restore_point['publishedFrom'], $purges()]);

        // The agent put back the restore point of the first try, and then a check failed.
        $live->wordpress()->update(['restore_point' => null, 'error' => null]);
        $this->finish($publish(), JobState::Failed, error: 'Check the sites: the staging copy: the website is stopped; start it first; an earlier try of the publish changed the live site, and the agent put back the restore point', step: 0);
        $this->assertStringStartsWith('The panel did not publish staging.acme.example: ', $site()->error);
        $this->assertSame(['staging.acme.example', 3], [$site()->restore_point['publishedFrom'], $purges()]);
    }

    public function test_the_automatic_checks_and_updates_wait_for_a_publish(): void
    {
        [$live, $copy] = $this->sites();
        $copy->server->update(['maintenance_window' => '02:00-05:00']);
        $copy->wordpress()->update(['auto_update_core' => 'all', 'auto_update_plugins' => true]);
        Carbon::setTestNow('2026-11-22 03:00:00');
        $checks = fn () => AgentJob::where('website_id', $copy->id)->where('action', AgentAction::CheckWordPress->value);
        $job = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$copy->id}/wordpress/publish", ['files' => true, 'database' => false])->assertAccepted()->json('job.id'));

        // The scheduler does not check the copy while the publish reads it.
        $this->artisan('cloudfactory:wordpress-updates')->assertSuccessful();
        $this->assertFalse($checks()->exists());

        // A check that completes during the publish starts no update of the copy.
        $check = WordPress::check($copy, automatic: true);
        $this->finish($check, JobState::Succeeded, ['wordpress' => ['version' => '6.9', 'coreMinor' => '6.9.1', 'siteUrl' => 'https://staging.acme.example',
            'plugins' => [['name' => 'akismet', 'title' => 'Akismet Anti-spam', 'status' => 'active', 'version' => '5.3', 'update' => '5.4']], 'themes' => [], 'checkedAt' => '2026-11-22T03:05:00Z']]);
        $this->assertFalse(AgentJob::where('website_id', $copy->id)->where('action', AgentAction::UpdateWordPress->value)->exists());
        $this->assertNull($copy->wordpress()->value('auto_checked_at'));

        $this->finish($job, JobState::Succeeded, ['before' => ['version' => '6.8.1'], 'wordpress' => ['version' => '6.9']], step: 5);
        $this->artisan('cloudfactory:wordpress-updates')->assertSuccessful();
        $this->assertSame(2, $checks()->count());
        Carbon::setTestNow();
    }

    public function test_the_publish_needs_a_staging_copy_and_a_live_site_that_the_user_can_change(): void
    {
        [$live, $copy] = $this->sites();
        $url = "/api/v1/websites/{$copy->id}/wordpress/publish";
        $this->postJson($url, [])->assertJsonValidationErrors(['files', 'database']);
        $this->postJson($url, ['files' => false, 'database' => false])->assertJsonValidationErrors(['files' => 'Select the files, the database or both.']);
        $this->postJson($url, ['files' => false, 'uploads' => true, 'database' => true])->assertJsonValidationErrors(['uploads' => 'The uploads go with the files.']);
        $this->postJson("/api/v1/websites/{$live->id}/wordpress/publish", ['files' => true, 'database' => false])->assertJsonValidationErrors(['website' => 'This website is not a staging copy.']);

        // A team member with only the copy cannot change the live site.
        $owner = $this->actingWith($this->user(Role::Owner, $live->customer));
        $member = $this->user(Role::Owner, $live->customer);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$copy->id]);
        $this->actingWith($member);
        $this->postJson($url, ['files' => true, 'database' => false])->assertNotFound();
        // The database of the copy replaces a database.
        $this->actingWith($owner, ['websites:write']);
        $this->postJson($url, ['files' => true, 'database' => true])->assertForbidden()->assertJsonPath('message', 'This publish needs a token with the scope databases:write.');
        $this->actingWith($owner);

        foreach ([
            'on a different server' => [fn () => $copy->update(['server_id' => $this->server()->id]), 'website'],
            'cannot publish a staging copy' => [fn () => $live->server->update(['agent_features' => [WordPress::FEATURE]]), 'website'],
            'is not ready' => [fn () => $copy->update(['copy_pending' => true]), 'website'],
            'each have a MariaDB database' => [fn () => $copy->wordpress()->update(['database_id' => null]), 'database'],
            'A restore of acme.example' => [fn () => AgentJob::create(['server_id' => $live->server_id, 'website_id' => $live->id, 'action' => AgentAction::Restore, 'state' => JobState::Running, 'title' => 'Restore', 'steps' => [], 'payload' => []]), 'website'],
            'does not include staging copies' => [fn () => $live->plan->update(['features' => ['staging' => false]]), 'plan'],
        ] as $reason => [$change, $field]) {
            $state = [$copy->fresh()->getAttributes(), $live->server->fresh()->agent_features, $copy->wordpress()->value('database_id'), $live->plan->fresh()->features];
            $change();
            $this->postJson($url, ['files' => true, 'database' => true])->assertJsonValidationErrors([$field => $reason]);
            Website::whereKey($copy->id)->update(array_intersect_key($state[0], array_flip(['server_id', 'copy_pending'])));
            $live->server->update(['agent_features' => $state[1]]);
            $copy->wordpress()->update(['database_id' => $state[2]]);
            $live->plan->update(['features' => $state[3]]);
            AgentJob::where('action', AgentAction::Restore)->delete();
        }

        // WordPress must be ready, and both websites must run. The route allows 10 requests a minute.
        $this->travel(61)->seconds();
        $copy->wordpress()->update(['status' => WordPressSite::CHECKING]);
        $this->postJson($url, ['files' => true, 'database' => false])->assertConflict();
        $copy->wordpress()->update(['status' => WordPressSite::READY]);
        $live->update(['status' => 'stopped']);
        $this->postJson($url, ['files' => true, 'database' => false])->assertConflict()->assertJsonPath('message', "The live site {$live->name} does not run. Start it first.");
        $live->update(['status' => 'running']);
        $live->wordpress()->update(['status' => WordPressSite::CHECKING]);
        $this->postJson($url, ['files' => true, 'database' => false])->assertConflict()->assertJsonPath('message', "WordPress is not ready on the live site {$live->name}. Check WordPress there first.");
        $live->wordpress()->update(['status' => WordPressSite::READY]);
        $this->assertSame(0, AgentJob::where('action', AgentAction::PublishStagingCopy)->count());
        $this->postJson($url, ['files' => true, 'database' => false])->assertAccepted();
    }
}
