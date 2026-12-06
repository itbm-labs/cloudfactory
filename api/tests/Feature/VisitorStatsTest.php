<?php

namespace Tests\Feature;

use App\Demo\DemoAgentClient;
use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Http\Controllers\Api\AuthController;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\User;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The visitor statistics of a website (docs/visitor-statistics.md). */
class VisitorStatsTest extends TestCase
{
    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private Website $site;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-06T15:30:00Z');
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $this->site = $this->website($this->customer(), $server, $this->image(), 'shop.acme.example');
        $this->owner = $this->user(Role::Owner, $this->site->customer);
        Http::preventStrayRequests();
    }

    private function base(?Website $website = null): string
    {
        return '/api/v1/websites/'.($website ?? $this->site)->id.'/visitor-stats';
    }

    private static function lastJob(): AgentJob
    {
        return AgentJob::where('action', AgentAction::SetVisitorStats->value)->latest('id')->firstOrFail();
    }

    private static function finish(AgentJob $job, JobState $state = JobState::Succeeded): void
    {
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'the agent failed' : null, []);
    }

    /** An answer of the agent, with the 64-bit numbers as text. */
    private static function answer(): array
    {
        return [
            'enabled' => true,
            'days' => [
                ['date' => '2026-12-04', 'requests' => '900', 'pageViews' => '200', 'visitors' => '80', 'bytes' => '1000000', 'botRequests' => '120'],
                ['date' => '2026-12-06', 'requests' => '450', 'pageViews' => '100', 'visitors' => '40', 'bytes' => '500000', 'botRequests' => '60'],
            ],
            'pages' => [['name' => '/', 'count' => '180'], ['name' => '/shop/', 'count' => '120']],
            'referrers' => [['name' => 'google.com', 'count' => '40']],
            'countries' => [['name' => 'GB', 'count' => '150'], ['name' => 'unknown', 'count' => '10']],
            'browsers' => [['name' => 'Chrome', 'count' => '200']],
            'bots' => [['name' => 'Googlebot', 'count' => '100'], ['name' => '', 'count' => '5']],
            'statusCodes' => [['name' => '200', 'count' => '1200'], ['name' => '404', 'count' => '100'], ['name' => '429', 'count' => '20'], ['name' => '502', 'count' => '30']],
            'countryDatabase' => 'DBIP-Country-Lite',
            'dropped' => '0',
        ];
    }

    public function test_an_owner_turns_the_statistics_on_and_off(): void
    {
        $this->actingWith($this->owner);
        // Statistics that are off have no days, and the agent gets no request.
        $this->getJson($this->base())->assertOk()
            ->assertJsonPath('enabled', false)->assertJsonPath('allowed', true)
            ->assertJsonPath('from', '2026-11-07')->assertJsonPath('to', '2026-12-06')
            ->assertJsonPath('days', [])->assertJsonPath('totals.pageViews', 0)->assertJsonPath('pages', [])
            ->assertJsonPath('countryAttribution', null)->assertJsonPath('countryDatabase', false);
        Http::assertNothingSent();

        $this->putJson($this->base(), ['enabled' => true])->assertAccepted()
            ->assertJsonPath('enabled', false)->assertJsonPath('job.action', 'SetVisitorStats');
        $job = self::lastJob();
        $this->assertSame(['websiteId' => $this->site->id, 'enabled' => true], $job->payload);
        $this->assertSame($this->site->server_id, $job->server_id);
        $this->assertSame('Turned on visitor statistics', AuditEntry::latest('id')->value('action'));
        // The switch changes only when the agent completed the job.
        $this->assertFalse($this->site->fresh()->visitor_stats);
        self::finish($job);
        $this->assertTrue($this->site->fresh()->visitor_stats);

        Http::fake([self::AGENT.'GetVisitorStats' => Http::response(self::answer())]);
        $this->getJson("{$this->base()}?from=2026-12-03&to=2026-12-06")->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonCount(4, 'days')
            ->assertJsonPath('days.0', ['date' => '2026-12-03', 'requests' => 0, 'pageViews' => 0, 'visitors' => 0, 'bytes' => 0, 'botRequests' => 0])
            ->assertJsonPath('days.1', ['date' => '2026-12-04', 'requests' => 900, 'pageViews' => 200, 'visitors' => 80, 'bytes' => 1000000, 'botRequests' => 120])
            ->assertJsonPath('totals', ['requests' => 1350, 'pageViews' => 300, 'visitors' => 120, 'bytes' => 1500000, 'botRequests' => 180, 'clientErrors' => 120, 'serverErrors' => 30])
            ->assertJsonPath('pages.1', ['name' => '/shop/', 'count' => 120])
            ->assertJsonPath('countries.1.name', 'unknown')
            ->assertJsonPath('bots', [['name' => 'Googlebot', 'count' => 100]])
            ->assertJsonPath('statusCodes.3', ['name' => '502', 'count' => 30])
            ->assertJsonPath('countryAttribution', ['text' => 'IP geolocation by DB-IP', 'url' => 'https://db-ip.com', 'license' => 'CC BY 4.0'])
            ->assertJsonPath('countryDatabase', true);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/GetVisitorStats') && $r['websiteId'] === $this->site->id
            && $r['from'] === '2026-12-03' && $r['to'] === '2026-12-06');

        // A failed job keeps the statistics on.
        $this->putJson($this->base(), ['enabled' => false])->assertAccepted()->assertJsonPath('enabled', true);
        self::finish(self::lastJob(), JobState::Failed);
        $this->assertTrue($this->site->fresh()->visitor_stats);
        $this->putJson($this->base(), ['enabled' => false])->assertAccepted();
        $this->assertFalse(self::lastJob()->payload['enabled']);
        $this->assertSame('Turned off visitor statistics', AuditEntry::latest('id')->value('action'));
        self::finish(self::lastJob());
        $this->assertFalse($this->site->fresh()->visitor_stats);
        $this->putJson($this->base(), [])->assertJsonValidationErrors('enabled');
    }

    public function test_an_agent_with_a_different_country_database_or_no_database(): void
    {
        $this->actingWith($this->owner);
        $this->site->update(['visitor_stats' => true]);
        Http::fake([self::AGENT.'GetVisitorStats' => Http::sequence()
            ->push(['enabled' => true, 'countryDatabase' => 'GeoLite2-Country'])
            ->push(['enabled' => true, 'countryDatabase' => 'Example-Country'])
            ->push(['enabled' => true])
            ->push(['code' => 'unavailable', 'message' => 'this agent has no visitor statistics'], 503)]);
        $this->getJson($this->base())->assertOk()->assertJsonPath('countryAttribution.url', 'https://www.maxmind.com')
            ->assertJsonPath('countryDatabase', true)->assertJsonCount(30, 'days')->assertJsonPath('totals.requests', 0);
        // A database with no known license has no attribution, but it has countries.
        $this->getJson($this->base())->assertOk()->assertJsonPath('countryAttribution', null)->assertJsonPath('countryDatabase', true);
        $this->getJson($this->base())->assertOk()->assertJsonPath('countryAttribution', null)->assertJsonPath('countryDatabase', false);
        $this->getJson($this->base())->assertStatus(503)->assertJsonPath('message', 'This agent has no visitor statistics');
    }

    public function test_a_staging_copy_and_a_preview_start_with_the_statistics_off(): void
    {
        // The agent has no statistics for a new website: the copy must not show them as on.
        $source = $this->website($this->site->customer, $this->site->server, $this->site->image, 'acme.example', ['visitor_stats' => true]);
        $this->actingWith($this->owner);
        $copy = Website::findOrFail($this->postJson("/api/v1/websites/{$source->id}/staging")->assertAccepted()->json('website.id'));
        $this->assertFalse($copy->visitor_stats);
        $this->getJson($this->base($copy))->assertOk()->assertJsonPath('enabled', false);

        $this->putJson("/api/v1/websites/{$source->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertOk();
        $this->putJson("/api/v1/websites/{$source->id}/previews", ['enabled' => true, 'domain' => 'preview.acme.example'])->assertOk();
        $preview = $this->postJson("/api/v1/websites/{$source->id}/previews", ['number' => 12, 'branch' => 'feature/x'])->assertAccepted()->json('preview.websiteId');
        $this->assertFalse(Website::findOrFail($preview)->visitor_stats);
        $this->assertTrue($source->fresh()->visitor_stats);
        $this->assertSame(0, AgentJob::where('action', AgentAction::SetVisitorStats->value)->count());
        Http::assertNothingSent();
    }

    public function test_the_plan_and_the_website_must_permit_statistics(): void
    {
        $this->actingWith($this->owner);
        $this->site->plan->update(['features' => ['visitor_stats' => false]]);
        $this->getJson($this->base())->assertOk()->assertJsonPath('allowed', false);
        $this->putJson($this->base(), ['enabled' => true])->assertJsonValidationErrors('plan')
            ->assertJsonPath('errors.plan.0', 'The Business plan does not include visitor statistics. Ask your provider for a different plan.');
        // Turning off is always permitted.
        $this->putJson($this->base(), ['enabled' => false])->assertAccepted();
        $this->site->plan->update(['features' => []]);

        $private = $this->website($this->site->customer, $this->site->server, $this->site->image, 'db.acme.example', ['kind' => Website::PRIVATE]);
        $this->putJson($this->base($private), ['enabled' => true])->assertStatus(409);
        $failed = $this->website($this->site->customer, $this->site->server, $this->site->image, 'fail.acme.example', ['status' => 'failed']);
        $this->putJson($this->base($failed), ['enabled' => true])->assertJsonValidationErrors('website');
        $this->site->customer->update(['suspended' => true]);
        $this->putJson($this->base(), ['enabled' => true])->assertStatus(409);
        $this->assertSame(1, AgentJob::where('action', AgentAction::SetVisitorStats->value)->count());
    }

    public function test_the_range_rules(): void
    {
        $this->actingWith($this->owner);
        $this->getJson("{$this->base()}?from=2026-12-01")->assertOk()->assertJsonPath('from', '2026-12-01')->assertJsonPath('to', '2026-12-06');
        $this->getJson("{$this->base()}?to=2026-01-31")->assertOk()->assertJsonPath('from', '2026-01-02')->assertJsonPath('to', '2026-01-31');
        $this->getJson("{$this->base()}?from=2025-11-02&to=2026-12-06")->assertOk();
        $this->getJson("{$this->base()}?from=2025-11-01&to=2026-12-06")->assertJsonValidationErrors('from')
            ->assertJsonPath('errors.from.0', 'A range can have at most 400 days.');
        $this->getJson("{$this->base()}?from=2026-12-06&to=2026-12-05")->assertJsonValidationErrors('from');
        $this->getJson("{$this->base()}?from=06-12-2026")->assertJsonValidationErrors('from');
        $this->getJson("{$this->base()}?to=2026-02-30")->assertJsonValidationErrors('to');
        Http::assertNothingSent();
    }

    public function test_only_users_of_the_website_read_and_change_its_statistics(): void
    {
        $this->site->update(['visitor_stats' => true]);
        Http::fake([self::AGENT.'GetVisitorStats' => Http::response(self::answer())]);

        // A user of a different customer does not see the website.
        $this->actingWith($this->user(Role::Owner, $this->customer(null, ['name' => 'Other', 'email' => 'it@other.example'])));
        $this->getJson($this->base())->assertNotFound();
        $this->putJson($this->base(), ['enabled' => false])->assertNotFound();

        // A viewer reads the statistics and changes nothing.
        $viewer = $this->user(Role::Owner, $this->site->customer);
        $viewer->update(['team_role' => TeamRole::Viewer]);
        $this->app['auth']->forgetGuards();
        $token = AuthController::sessionToken($viewer)->plainTextToken;
        $this->withToken($token)->getJson($this->base())->assertOk()->assertJsonPath('totals.pageViews', 300);
        $this->withToken($token)->putJson($this->base(), ['enabled' => false])->assertForbidden();
        $this->assertSame(0, AgentJob::where('action', AgentAction::SetVisitorStats->value)->count());

        // A team member with a list of websites sees only those websites.
        $other = $this->website($this->site->customer, $this->site->server, $this->site->image, 'blog.acme.example');
        $member = $this->user(Role::Owner, $this->site->customer);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$other->id]);
        $this->app['auth']->forgetGuards();
        $this->actingWith($member);
        $this->getJson($this->base())->assertNotFound();
        $this->getJson($this->base($other))->assertOk()->assertJsonPath('enabled', false);
        $this->putJson($this->base($other), ['enabled' => true])->assertAccepted();

        // A website that moves changes nothing.
        $this->site->update(['status' => 'moving']);
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->owner);
        $this->putJson($this->base(), ['enabled' => false])->assertStatus(409);
    }

    public function test_the_new_server_counts_after_a_move(): void
    {
        $this->site->update(['visitor_stats' => true]);
        $new = $this->server(['name' => 'web-2', 'agent_url' => 'https://web-2.internal:7443']);
        $this->site->update(['status' => 'moving', 'moving_to_server_id' => $new->id]);
        $receive = app(JobDispatcher::class)->dispatch($new, AgentAction::ReceiveWebsite, ['websiteId' => $this->site->id], 'Receive', $this->site);
        self::finish($receive);

        $job = self::lastJob();
        $this->assertSame($new->id, $job->server_id);
        $this->assertSame(['websiteId' => $this->site->id, 'enabled' => true], $job->payload);
        // A website with statistics off sends no job after a move.
        $plain = $this->website($this->site->customer, $this->site->server, $this->site->image, 'blog.acme.example', ['status' => 'moving', 'moving_to_server_id' => $new->id]);
        $receive = app(JobDispatcher::class)->dispatch($new, AgentAction::ReceiveWebsite, ['websiteId' => $plain->id], 'Receive', $plain);
        self::finish($receive);
        $this->assertSame(1, AgentJob::where('action', AgentAction::SetVisitorStats->value)->count());
    }

    public function test_the_demo_agent_answers_sample_days(): void
    {
        $this->app->instance(AgentClient::class, new DemoAgentClient);
        $this->actingWith($this->owner);
        $shop = $this->website($this->site->customer, $this->site->server, $this->site->image, 'shop.acme.example.com', ['visitor_stats' => true]);
        $first = $this->getJson("{$this->base($shop)}?from=2026-11-01&to=2026-12-06")->assertOk()
            ->assertJsonCount(36, 'days')->assertJsonPath('pages.0.name', '/')->assertJsonPath('referrers.0.name', 'google.com')
            ->assertJsonPath('countryAttribution.text', 'IP geolocation by DB-IP')->json();
        $this->assertGreaterThan(0, $first['totals']['pageViews']);
        $this->assertGreaterThan($first['totals']['pageViews'], $first['totals']['requests']);
        $this->assertGreaterThan(0, $first['totals']['clientErrors']);
        // The same request gives the same answer.
        $this->assertSame($first, $this->getJson("{$this->base($shop)}?from=2026-11-01&to=2026-12-06")->json());
        // Days before the start of the sample statistics have no data.
        $this->getJson("{$this->base($shop)}?from=2026-01-01&to=2026-01-31")->assertOk()->assertJsonPath('totals.requests', 0);
        // A website with no sample statistics has no days yet.
        $this->site->update(['visitor_stats' => true]);
        $this->getJson($this->base())->assertOk()->assertJsonPath('totals.requests', 0)->assertJsonPath('pages', []);
    }
}
