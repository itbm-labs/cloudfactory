<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Validation\InputRules;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The page cache of a website in the edge proxy (docs/edge.md#page-cache). */
class WebsiteCacheTest extends TestCase
{
    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private function site(array $attributes = []): Website
    {
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);

        return $this->website($this->customer(), $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]), $this->image(), 'acme.example', $attributes);
    }

    /** Sends a job to a fake agent, and gives the request. */
    private function send(AgentJob $job): array
    {
        $sent = null;
        Http::fake([self::AGENT.'*' => function ($request) use (&$sent, $job) {
            $sent = $request->data();

            return Http::response(['jobId' => $job->id]);
        }]);
        (new SendJobToAgent($job->id))->handle(app(AgentClient::class));
        $this->assertNotNull($sent, 'the panel sent no request');

        return $sent;
    }

    private function lastJob(): AgentJob
    {
        return AgentJob::latest('created_at')->latest('id')->firstOrFail();
    }

    public function test_a_new_website_has_no_page_cache(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));

        $this->getJson("/api/v1/websites/{$website->id}/cache")->assertOk()->assertExactJson([
            'cache' => ['enabled' => false, 'ttlSeconds' => 600, 'exclude' => []],
            'planAllows' => true,
            'panelOnly' => false,
        ]);
        // The same value makes no job.
        $this->patchJson("/api/v1/websites/{$website->id}/cache", ['enabled' => false, 'ttlSeconds' => 600])->assertOk()->assertJsonPath('job', null);
        $this->postJson("/api/v1/websites/{$website->id}/cache/purge")->assertStatus(409);
        $this->assertSame(0, AgentJob::count());
        $this->assertArrayNotHasKey('cache', $this->send(app(JobDispatcher::class)->dispatch($website->server, AgentAction::SetWebsiteEdge, ['websiteId' => $website->id, 'unixUser' => $website->unix_user], 'Set edge proxy settings', $website))['edge']);
    }

    public function test_the_page_cache_saves_the_change_and_the_job_sends_it_to_the_agent(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/cache";

        $answer = $this->patchJson($url, ['enabled' => true, 'ttlSeconds' => 3600, 'exclude' => ['/members/', '/shop/basket', '/members/']])
            ->assertAccepted()->assertJsonPath('job.action', 'SetWebsiteEdge')->assertJsonPath('job.title', 'Set page cache')->json();
        $this->assertSame(['enabled' => true, 'ttlSeconds' => 3600, 'exclude' => ['/members/', '/shop/basket']], $answer['cache']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed page cache', 'target' => 'acme.example: on; 3600 seconds; 2 excluded paths']);

        $job = AgentJob::find($answer['job']['id']);
        $this->assertSame(['websiteId' => $website->id, 'unixUser' => $website->unix_user], $job->payload);
        $this->assertSame(['ttlSeconds' => 3600, 'exclude' => ['/members/', '/shop/basket']], $this->send($job)['edge']['cache']);

        // A job that makes the route of the website also has the page cache.
        $runtime = app(JobDispatcher::class)->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website->fresh()), 'Change runtime', $website);
        $this->assertSame(3600, $this->send($runtime)['website']['edge']['cache']['ttlSeconds']);

        // A change of the maintenance mode keeps the page cache.
        $this->patchJson("/api/v1/websites/{$website->id}/maintenance", ['enabled' => true])->assertAccepted();
        $sent = $this->send($this->lastJob());
        $this->assertArrayHasKey('maintenance', $sent['edge']);
        $this->assertSame(3600, $sent['edge']['cache']['ttlSeconds']);
        $this->getJson($url)->assertJsonPath('cache.enabled', true);

        // A purge.
        $this->postJson("{$url}/purge")->assertAccepted()->assertJsonPath('job.action', 'PurgeWebsiteCache')->assertJsonPath('job.title', 'Purge the page cache');
        $this->assertSame(['websiteId' => $website->id, 'unixUser' => $website->unix_user], $this->lastJob()->payload);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Purged page cache', 'target' => 'acme.example']);

        // Off: the time and the paths stay for the next time.
        $this->patchJson($url, ['enabled' => false])->assertAccepted()->assertJsonPath('job.title', 'Turn off page cache')
            ->assertJsonPath('cache.exclude', ['/members/', '/shop/basket']);
        $this->assertArrayNotHasKey('cache', $this->send($this->lastJob())['edge']);
    }

    public function test_the_panel_purges_the_cache_after_a_change_of_the_files(): void
    {
        $website = $this->site(['edge' => ['cache' => ['enabled' => true, 'ttlSeconds' => 600, 'exclude' => []]]]);
        $jobs = app(JobDispatcher::class);
        $finish = fn (AgentAction $action, JobState $state) => app(JobOutcome::class)->finish(
            $jobs->dispatch($website->server, $action, ['websiteId' => $website->id], 'A job', $website), $state);

        $finish(AgentAction::RunWpCli, JobState::Succeeded);
        $this->assertSame(AgentAction::PurgeWebsiteCache, $this->lastJob()->action);
        $this->assertSame(['websiteId' => $website->id, 'unixUser' => $website->unix_user], $this->lastJob()->payload);
        $this->assertSame(1, AgentJob::where('action', AgentAction::PurgeWebsiteCache)->count());

        // A job that failed, and a job that does not change the files, start no purge.
        $finish(AgentAction::UpdateWordPress, JobState::Failed);
        $finish(AgentAction::SetCronJobs, JobState::Succeeded);
        $this->assertSame(1, AgentJob::where('action', AgentAction::PurgeWebsiteCache)->count());

        // No page cache: no purge.
        $website->update(['edge' => ['cache' => ['enabled' => false]]]);
        $finish(AgentAction::Restore, JobState::Succeeded);
        $this->assertSame(1, AgentJob::where('action', AgentAction::PurgeWebsiteCache)->count());
    }

    public function test_the_plan_can_forbid_the_page_cache(): void
    {
        $website = $this->site();
        $website->plan->update(['features' => ['page_cache' => false]]);
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/cache";

        $this->getJson($url)->assertJsonPath('planAllows', false);
        $this->patchJson($url, ['enabled' => true])->assertJsonValidationErrors('plan');
        // A change of the time with the cache off is permitted.
        $this->patchJson($url, ['ttlSeconds' => 120])->assertAccepted();

        // A page cache from before the change of the plan stops.
        $website->update(['edge' => ['cache' => ['enabled' => true, 'ttlSeconds' => 600, 'exclude' => []]]]);
        $this->assertArrayNotHasKey('cache', $this->send($this->lastJob())['edge']);
        $this->postJson("{$url}/purge")->assertStatus(409);
    }

    public function test_the_api_refuses_values_that_the_edge_proxy_cannot_use(): void
    {
        $website = $this->site();
        $this->actingWith($this->user());
        $url = "/api/v1/websites/{$website->id}/cache";
        $bad = [
            'enabled' => ['enabled' => 'sometimes'],
            'ttlSeconds' => ['ttlSeconds' => 59],
            'exclude' => ['exclude' => '/shop/'],
            'exclude.0' => ['exclude' => ['shop']],
            'exclude.1' => ['exclude' => ['/shop/', '/a/../b']],
        ];
        foreach ($bad as $field => $body) {
            $this->patchJson($url, $body)->assertJsonValidationErrors($field);
        }
        $this->patchJson($url, ['ttlSeconds' => InputRules::MAX_CACHE_TTL + 1])->assertJsonValidationErrors('ttlSeconds');
        $this->patchJson($url, ['exclude' => array_fill(0, InputRules::MAX_CACHE_EXCLUDE_PATHS + 1, '/a/')])->assertJsonValidationErrors('exclude');
        $this->assertNull($website->fresh()->edge);
    }

    public function test_only_a_public_website_of_a_customer_that_is_not_suspended_gets_a_page_cache(): void
    {
        $website = $this->site();
        $other = $this->customer(null, ['name' => 'Other', 'email' => 'other@example.com']);
        $this->actingWith($this->user(Role::Owner, $other));
        $this->getJson("/api/v1/websites/{$website->id}/cache")->assertNotFound();
        $this->patchJson("/api/v1/websites/{$website->id}/cache", ['enabled' => true])->assertNotFound();
        $this->postJson("/api/v1/websites/{$website->id}/cache/purge")->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(), ['websites:read']);
        $this->getJson("/api/v1/websites/{$website->id}/cache")->assertOk();
        $this->patchJson("/api/v1/websites/{$website->id}/cache", ['enabled' => true])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $website->customer->update(['suspended' => true]);
        $this->patchJson("/api/v1/websites/{$website->id}/cache", ['enabled' => true])->assertStatus(409);
        $website->customer->update(['suspended' => false]);
        $website->update(['kind' => Website::WORKER]);
        $this->patchJson("/api/v1/websites/{$website->id}/cache", ['enabled' => true])->assertStatus(409);
        $this->assertSame(0, AgentJob::count());
    }
}
