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
use App\Models\LogForwarder;
use App\Models\Server;
use App\Models\User;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The log forwarders of a website (docs/log-forwarding.md). */
class LogForwarderTest extends TestCase
{
    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private Website $site;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $this->site = $this->website($this->customer(), $server, $this->image(), 'shop.acme.example');
        $this->owner = $this->user(Role::Owner, $this->site->customer);
        Http::preventStrayRequests();
    }

    private function base(?Website $website = null): string
    {
        return '/api/v1/websites/'.($website ?? $this->site)->id.'/log-forwarders';
    }

    /** @return array<string, mixed> */
    private static function loki(array $values = []): array
    {
        return $values + [
            'kind' => 'loki', 'name' => 'Grafana Cloud', 'url' => 'https://logs-prod-012.grafana.net/loki/api/v1/push',
            'sources' => ['access', 'error'], 'credentials' => ['username' => '123456', 'password' => 'glc_secret'],
        ];
    }

    private static function lastJob(): AgentJob
    {
        return AgentJob::where('action', AgentAction::SetLogForwarding->value)->latest('id')->firstOrFail();
    }

    public function test_an_owner_adds_changes_and_removes_a_forwarder(): void
    {
        $this->actingWith($this->owner);
        $this->getJson($this->base())->assertOk()->assertJsonPath('data', [])->assertJsonPath('limit', 3);
        // The agent gets no request for a website with no forwarders.
        Http::assertNothingSent();

        $response = $this->postJson($this->base(), self::loki())->assertAccepted()
            ->assertJsonPath('logForwarder.kind', 'loki')->assertJsonPath('logForwarder.hasCredentials', true)
            ->assertJsonPath('logForwarder.enabled', true)->assertJsonPath('job.action', 'SetLogForwarding');
        $this->assertArrayNotHasKey('credentials', $response->json('logForwarder'));
        $id = $response->json('logForwarder.id');
        // The job has the full list with the credentials. The panel keeps the payload encrypted.
        $job = self::lastJob();
        $this->assertSame($this->site->id, $job->website_id);
        $this->assertSame(['websiteId' => $this->site->id, 'unixUser' => $this->site->unix_user, 'websiteName' => 'shop.acme.example'],
            array_intersect_key($job->payload, array_flip(['websiteId', 'unixUser', 'websiteName'])));
        $this->assertSame([[
            'id' => $id, 'kind' => 'loki', 'url' => 'https://logs-prod-012.grafana.net/loki/api/v1/push', 'sources' => ['access', 'error'],
            'enabled' => true, 'credentials' => ['username' => '123456', 'password' => 'glc_secret'],
        ]], json_decode(json_encode($job->payload['forwarders']), true));
        $this->assertStringNotContainsString('glc_secret', (string) DB::table('agent_jobs')->where('id', $job->id)->value('payload'));
        $this->assertStringNotContainsString('glc_secret', (string) DB::table('log_forwarders')->where('id', $id)->value('credentials'));
        $this->assertStringNotContainsString('glc_secret', json_encode($this->getJson("/api/v1/jobs/{$job->id}")->json()));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Added log forwarder', 'target' => 'shop.acme.example: Grafana Cloud (loki)']);
        $this->assertStringNotContainsString('glc_secret', AuditEntry::pluck('target')->implode(' '));

        // The list has the state from the agent, and no credentials.
        Http::fake([self::AGENT.'GetLogForwarding' => Http::response(['forwarders' => [
            ['id' => $id, 'sent' => '1520', 'dropped' => '3', 'lastError' => 'status 503', 'lastSentAt' => '2026-11-29T10:00:00Z'],
        ]])]);
        $list = $this->getJson($this->base())->assertOk()
            ->assertJsonPath('data.0.state', ['sent' => 1520, 'dropped' => 3, 'lastError' => 'status 503', 'lastSentAt' => '2026-11-29T10:00:00Z'])
            ->assertJsonPath('data.0.hasCredentials', true);
        $this->assertStringNotContainsString('glc_secret', $list->getContent());
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/GetLogForwarding') && $r['websiteId'] === $this->site->id);

        // A change with no credentials keeps the credentials.
        $this->patchJson("{$this->base()}/{$id}", ['name' => 'Loki', 'sources' => ['output']])->assertAccepted()
            ->assertJsonPath('logForwarder.name', 'Loki')->assertJsonPath('logForwarder.sources', ['output']);
        $this->assertSame(['username' => '123456', 'password' => 'glc_secret'], LogForwarder::findOrFail($id)->credentials);
        $this->assertSame(['output'], self::lastJob()->payload['forwarders'][0]['sources']);
        // A token replaces the user name and the password.
        $this->patchJson("{$this->base()}/{$id}", ['credentials' => ['token' => 'glc_token', 'tenant' => 'team-a']])->assertAccepted();
        $this->assertSame(['token' => 'glc_token', 'tenant' => 'team-a'], LogForwarder::findOrFail($id)->credentials);
        // Off: the agent keeps the forwarder, and sends nothing to it.
        $this->patchJson("{$this->base()}/{$id}", ['enabled' => false])->assertAccepted()->assertJsonPath('logForwarder.enabled', false);
        $this->assertFalse(self::lastJob()->payload['forwarders'][0]['enabled']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed log forwarder', 'target' => 'shop.acme.example: Loki (loki)']);

        $this->deleteJson("{$this->base()}/{$id}")->assertAccepted()->assertJsonPath('job.action', 'SetLogForwarding');
        $this->assertSame([], self::lastJob()->payload['forwarders']);
        $this->assertSame(0, LogForwarder::count());
        $this->assertDatabaseHas('audit_entries', ['action' => 'Removed log forwarder']);
    }

    public function test_the_list_loads_when_the_agent_does_not_answer(): void
    {
        $this->actingWith($this->owner);
        $this->postJson($this->base(), self::loki())->assertAccepted();
        $this->postJson($this->base(), ['kind' => 'syslog', 'name' => 'Papertrail', 'url' => 'syslog+tls://logs5.papertrailapp.com:21234', 'sources' => ['error'], 'enabled' => false])->assertAccepted();
        $answer = null;
        Http::fake([self::AGENT.'GetLogForwarding' => function () use (&$answer) {
            return $answer ?? throw new ConnectionException('timeout');
        }]);
        $this->getJson($this->base())->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.state', null)->assertJsonPath('data.1.state', null)
            ->assertJsonPath('data.1.hasCredentials', false);
        // The agent answers, but has no state for a new forwarder yet. A forwarder that is off has no state.
        $answer = Http::response([]);
        $this->getJson($this->base())->assertOk()
            ->assertJsonPath('data.0.state', ['sent' => 0, 'dropped' => 0, 'lastError' => null, 'lastSentAt' => null])
            ->assertJsonPath('data.1.state', null);
    }

    public function test_the_panel_checks_the_address_and_the_credentials_of_each_kind(): void
    {
        $this->actingWith($this->owner);
        foreach ([
            [['url' => 'http://loki.example.com/loki/api/v1/push'], 'url'],
            [['url' => 'https://loki.example.com/api/push'], 'url'],
            [['url' => 'https://user:pass@loki.example.com/loki/api/v1/push'], 'url'],
            [['url' => 'https://10.0.0.5/loki/api/v1/push'], 'url'],
            [['url' => 'https://[::1]/loki/api/v1/push'], 'url'],
            [['url' => 'https://[::ffff:192.168.1.1]/loki/api/v1/push'], 'url'],
            [['url' => 'https://169.254.169.254/loki/api/v1/push'], 'url'],
            // The agent refuses these addresses too (validate.PublicAddress).
            [['url' => 'https://[2001:db8::1]/loki/api/v1/push'], 'url'],
            [['url' => 'https://[64:ff9b:1::a00:1]/loki/api/v1/push'], 'url'],
            [['url' => 'https://[64:ff9b::808:808]/loki/api/v1/push'], 'url'],
            [['kind' => 'datadog'], 'kind'],
            [['sources' => []], 'sources'],
            [['sources' => ['debug']], 'sources.0'],
            [['sources' => ['access', 'access']], 'sources.0'],
            [['name' => ''], 'name'],
            [['name' => "a\nb"], 'name'],
            [['credentials' => ['username' => 'a']], 'credentials.password'],
            [['credentials' => ['username' => 'a', 'password' => 'b', 'token' => 'c']], 'credentials.token'],
            [['credentials' => ['headerName' => 'X-Key', 'headerValue' => 'v']], 'credentials'],
            [['credentials' => ['token' => "a\nb"]], 'credentials.token'],
            [['credentials' => ['token' => 'a', 'tenant' => 'a b']], 'credentials.tenant'],
            [['credentials' => ['secret' => 'a']], 'credentials'],
            [['kind' => 'syslog', 'url' => 'syslog+tls://logs.example.com'], 'url'],
            [['kind' => 'syslog', 'url' => 'syslog://logs.example.com:514'], 'url'],
            [['kind' => 'syslog', 'url' => 'syslog+tls://logs.example.com:6514'], 'credentials'],
            [['kind' => 'http', 'url' => 'https://api.axiom.co/v1/datasets/web/ingest'], 'credentials'],
            [['kind' => 'http', 'url' => 'https://api.axiom.co/v1/datasets/web/ingest', 'credentials' => ['headerName' => 'Host', 'headerValue' => 'x']], 'credentials.headerName'],
            [['kind' => 'http', 'url' => 'https://api.axiom.co/v1/datasets/web/ingest', 'credentials' => ['headerName' => 'Authorization']], 'credentials.headerValue'],
        ] as [$change, $field]) {
            $this->postJson($this->base(), array_merge(self::loki(), $change))->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, LogForwarder::count());
        // Valid forwarders of each kind.
        $this->postJson($this->base(), ['kind' => 'syslog', 'name' => 'Papertrail', 'url' => 'syslog+tls://logs5.papertrailapp.com:21234', 'sources' => ['access', 'output', 'error']])->assertAccepted();
        $this->postJson($this->base(), ['kind' => 'http', 'name' => 'Axiom', 'url' => 'https://api.axiom.co/v1/datasets/web/ingest', 'sources' => ['access'],
            'credentials' => ['headerName' => 'Authorization', 'headerValue' => 'Bearer xaat-123']])->assertAccepted();
        $this->postJson($this->base(), self::loki(['url' => 'https://203.0.113.9:3100/loki/api/v1/push', 'credentials' => null]))->assertAccepted();
        // A change of the kind needs the credentials of the new kind.
        $id = LogForwarder::where('kind', 'http')->value('id');
        $this->patchJson("{$this->base()}/{$id}", ['kind' => 'syslog', 'url' => 'syslog+tls://logs.example.com:6514'])->assertJsonValidationErrors('credentials');
        $this->patchJson("{$this->base()}/{$id}", ['kind' => 'syslog', 'url' => 'syslog+tls://logs.example.com:6514', 'credentials' => null])->assertAccepted();
        $this->assertNull(LogForwarder::findOrFail($id)->credentials);
    }

    public function test_a_new_destination_needs_the_credentials_again(): void
    {
        $this->actingWith($this->owner);
        $id = $this->postJson($this->base(), self::loki())->assertAccepted()->json('logForwarder.id');
        $count = AgentJob::count();
        // A user who cannot read the credentials must not send them to a host of their own.
        foreach (['https://attacker.example/loki/api/v1/push', 'https://logs-prod-012.grafana.net:8443/loki/api/v1/push'] as $url) {
            $this->patchJson("{$this->base()}/{$id}", ['url' => $url])->assertJsonValidationErrors('credentials');
        }
        $this->patchJson("{$this->base()}/{$id}", ['kind' => 'http', 'url' => 'https://logs-prod-012.grafana.net/push'])->assertJsonValidationErrors('credentials');
        $this->assertSame($count, AgentJob::count());
        $this->assertSame('https://logs-prod-012.grafana.net/loki/api/v1/push', LogForwarder::findOrFail($id)->url);
        // A different path on the same host keeps the credentials.
        $this->patchJson("{$this->base()}/{$id}", ['url' => 'https://LOGS-prod-012.grafana.net/eu/loki/api/v1/push'])->assertAccepted();
        $this->assertSame('glc_secret', self::lastJob()->payload['forwarders'][0]['credentials']['password']);
        // A new host with new credentials, or with no credentials.
        $this->patchJson("{$this->base()}/{$id}", ['url' => 'https://loki.acme.example/loki/api/v1/push', 'credentials' => ['token' => 'acme_token']])->assertAccepted();
        $this->assertSame(['token' => 'acme_token'], self::lastJob()->payload['forwarders'][0]['credentials']);
        $this->patchJson("{$this->base()}/{$id}", ['url' => 'https://loki.other.example/loki/api/v1/push', 'credentials' => null])->assertAccepted();
        $this->assertArrayNotHasKey('credentials', self::lastJob()->payload['forwarders'][0]);
        // A forwarder with no credentials changes its host freely.
        $this->patchJson("{$this->base()}/{$id}", ['url' => 'https://loki.example.net/loki/api/v1/push'])->assertAccepted();
    }

    public function test_the_agent_gets_a_forwarder_with_no_credentials_as_a_message(): void
    {
        $this->actingWith($this->owner);
        $this->postJson($this->base(), ['kind' => 'syslog', 'name' => 'Papertrail', 'url' => 'syslog+tls://logs5.papertrailapp.com:21234', 'sources' => ['error']])->assertAccepted();
        $this->postJson($this->base(), self::loki())->assertAccepted();
        Http::fake([self::AGENT.'SetLogForwarding' => Http::response(['jobId' => self::lastJob()->id])]);
        // The panel reads the payload of the job again before it sends the job. Empty credentials
        // must not become a list, because the agent does not accept a list for a message.
        app(AgentClient::class)->send(self::lastJob()->fresh());
        Http::assertSent(function ($r) {
            $body = $r->body();
            $forwarders = json_decode($body, false)->forwarders;

            return str_ends_with($r->url(), '/SetLogForwarding') && ! str_contains($body, '"credentials":[]')
                && ! property_exists($forwarders[0], 'credentials') && $forwarders[1]->credentials->password === 'glc_secret';
        });
    }

    public function test_the_agent_gets_the_new_name_of_the_website(): void
    {
        $this->actingWith($this->owner);
        $this->postJson($this->base(), self::loki())->assertAccepted();
        $this->site->domains()->create(['name' => 'www.acme.example', 'kind' => 'alias', 'verification_token' => 'cf-x', 'verified_at' => now()]);
        $count = AgentJob::where('action', AgentAction::SetLogForwarding->value)->count();
        $this->postJson("/api/v1/websites/{$this->site->id}/domains/www.acme.example/primary")->assertAccepted();
        $this->assertSame($count + 1, AgentJob::where('action', AgentAction::SetLogForwarding->value)->count());
        $this->assertSame('www.acme.example', self::lastJob()->payload['websiteName']);
    }

    public function test_the_plan_limits_the_number_of_forwarders(): void
    {
        $this->actingWith($this->owner);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson($this->base(), self::loki(['name' => "Loki {$i}"]))->assertAccepted();
        }
        $this->postJson($this->base(), self::loki())->assertJsonValidationErrors('plan')
            ->assertJsonPath('errors.plan.0', 'The plan of this website permits 3 log forwarders. Remove one first, or ask your provider for a different plan.');
        $plan = $this->site->plan;
        $plan->update(['features' => ['log_forwarders' => 4]]);
        $this->postJson($this->base(), self::loki())->assertAccepted();
        $plan->update(['features' => ['log_forwarders' => 1]]);
        $this->postJson($this->base(), self::loki())->assertJsonValidationErrors('plan')
            ->assertJsonPath('errors.plan.0', 'The plan of this website permits 1 log forwarder. Remove one first, or ask your provider for a different plan.');
        $plan->update(['features' => ['log_forwarders' => 0]]);
        $this->postJson($this->base(), self::loki())->assertJsonValidationErrors('plan')
            ->assertJsonPath('errors.plan.0', 'The plan of this website does not include log forwarding. Ask your provider for a different plan.');
        // A forwarder that the website has still changes.
        $this->patchJson($this->base().'/'.LogForwarder::value('id'), ['enabled' => false])->assertAccepted();
        // The agent accepts 10 forwarders: a plan cannot permit more.
        $this->actingWith($this->user());
        $this->patchJson("/api/v1/plans/{$plan->id}", ['features' => ['log_forwarders' => 11]])->assertJsonValidationErrors('features.log_forwarders');
    }

    public function test_only_users_of_the_website_change_its_forwarders(): void
    {
        $this->actingWith($this->owner);
        $id = $this->postJson($this->base(), self::loki())->assertAccepted()->json('logForwarder.id');
        Http::fake([self::AGENT.'GetLogForwarding' => Http::response([])]);

        // A user of a different customer does not see the website.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Owner, $this->customer(null, ['name' => 'Other', 'email' => 'it@other.example'])));
        $this->getJson($this->base())->assertNotFound();
        $this->postJson($this->base(), self::loki())->assertNotFound();
        $this->patchJson("{$this->base()}/{$id}", ['enabled' => false])->assertNotFound();
        $this->deleteJson("{$this->base()}/{$id}")->assertNotFound();
        $this->postJson("{$this->base()}/{$id}/test")->assertNotFound();

        // A forwarder of a different website is not found through this website.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->owner);
        $other = $this->website($this->site->customer, $this->site->server, $this->site->image, 'blog.acme.example');
        $this->patchJson("{$this->base($other)}/{$id}", ['enabled' => false])->assertNotFound();
        $this->deleteJson("{$this->base($other)}/{$id}")->assertNotFound();

        // A viewer reads the list and changes nothing.
        $viewer = $this->user(Role::Owner, $this->site->customer);
        $viewer->update(['team_role' => TeamRole::Viewer]);
        $this->app['auth']->forgetGuards();
        $token = AuthController::sessionToken($viewer)->plainTextToken;
        $this->withToken($token)->getJson($this->base())->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($token)->postJson($this->base(), self::loki())->assertForbidden();
        $this->withToken($token)->patchJson("{$this->base()}/{$id}", ['enabled' => false])->assertForbidden();
        $this->withToken($token)->deleteJson("{$this->base()}/{$id}")->assertForbidden();
        $this->withToken($token)->postJson("{$this->base()}/{$id}/test")->assertForbidden();

        // A team member with a list of websites sees only those websites.
        $member = $this->user(Role::Owner, $this->site->customer);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$other->id]);
        $this->app['auth']->forgetGuards();
        $this->actingWith($member);
        $this->getJson($this->base())->assertNotFound();
        $this->getJson($this->base($other))->assertOk()->assertJsonPath('data', []);
        $this->postJson($this->base($other), self::loki())->assertAccepted();

        // A suspended customer changes nothing.
        $this->site->customer->update(['suspended' => true]);
        $this->postJson($this->base($other), self::loki())->assertStatus(409);
        $this->assertSame(1, LogForwarder::where('website_id', $this->site->id)->count());
    }

    public function test_the_new_server_gets_the_forwarders_after_a_move(): void
    {
        $this->actingWith($this->owner);
        $this->postJson($this->base(), self::loki())->assertAccepted();
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $new = $this->server(['name' => 'web-2', 'agent_url' => 'https://web-2.internal:7443']);
        $this->site->update(['status' => 'moving', 'moving_to_server_id' => $new->id]);
        $receive = app(JobDispatcher::class)->dispatch($new, AgentAction::ReceiveWebsite, ['websiteId' => $this->site->id], 'Receive', $this->site);
        app(JobOutcome::class)->started($receive);
        app(JobOutcome::class)->finish($receive, JobState::Succeeded, null, []);

        $job = self::lastJob();
        $this->assertSame($new->id, $job->server_id);
        $this->assertSame('glc_secret', $job->payload['forwarders'][0]['credentials']['password']);
        // A website with no forwarders sends no job after a move.
        $count = AgentJob::where('action', AgentAction::SetLogForwarding->value)->count();
        $plain = $this->website($this->site->customer, $this->site->server, $this->site->image, 'blog.acme.example', ['status' => 'moving', 'moving_to_server_id' => $new->id]);
        $receive = app(JobDispatcher::class)->dispatch($new, AgentAction::ReceiveWebsite, ['websiteId' => $plain->id], 'Receive', $plain);
        app(JobOutcome::class)->started($receive);
        app(JobOutcome::class)->finish($receive, JobState::Succeeded, null, []);
        $this->assertSame($count, AgentJob::where('action', AgentAction::SetLogForwarding->value)->count());
    }

    public function test_a_test_entry_goes_through_the_agent(): void
    {
        $this->actingWith($this->owner);
        $id = $this->postJson($this->base(), self::loki())->assertAccepted()->json('logForwarder.id');
        Http::fake([self::AGENT.'TestLogForwarder' => Http::sequence()
            ->push([])
            ->push(['error' => 'the destination answered with status 401: invalid credentials'])
            ->push(['code' => 'unavailable', 'message' => 'this agent has no log forwarding'], 503)]);
        $this->postJson("{$this->base()}/{$id}/test")->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/TestLogForwarder') && $r['websiteName'] === 'shop.acme.example'
            && $r['forwarder']['id'] === $id && ((array) $r['forwarder']['credentials'])['password'] === 'glc_secret');
        $this->postJson("{$this->base()}/{$id}/test")->assertJsonValidationErrors('url')
            ->assertJsonPath('errors.url.0', 'The destination did not accept the test entry: the destination answered with status 401: invalid credentials');
        $this->postJson("{$this->base()}/{$id}/test")->assertStatus(503);
    }

    public function test_the_demo_agent_answers_the_state_and_the_test(): void
    {
        $this->app->instance(AgentClient::class, new DemoAgentClient);
        $this->actingWith($this->owner);
        $ok = $this->postJson($this->base(), self::loki())->assertAccepted()->json('logForwarder.id');
        $fail = $this->postJson($this->base(), self::loki(['url' => 'https://fail.example.com/loki/api/v1/push']))->assertAccepted()->json('logForwarder.id');
        $this->getJson($this->base())->assertOk()
            ->assertJsonPath('data.0.state.sent', 18240)->assertJsonPath('data.0.state.dropped', 12)
            ->assertJsonPath('data.1.state.dropped', 24);
        $this->postJson("{$this->base()}/{$ok}/test")->assertOk();
        $this->postJson("{$this->base()}/{$fail}/test")->assertJsonValidationErrors('url');
    }

    public function test_the_forwarders_go_with_the_website(): void
    {
        $this->actingWith($this->owner);
        $this->postJson($this->base(), self::loki())->assertAccepted();
        $this->site->delete();
        $this->assertSame(0, LogForwarder::count());
        $this->assertInstanceOf(Server::class, Server::first());
    }
}
