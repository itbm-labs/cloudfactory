<?php

namespace Tests\Feature;

use App\Enums\DomainKind;
use App\Enums\Role;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\PanelCertificate;
use App\Services\WebsiteAccess;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The panel-only mode of a website in the edge proxy (docs/edge.md#panel-users-only). */
class WebsiteAccessTest extends TestCase
{
    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private function site(array $attributes = []): Website
    {
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $website = $this->website($this->customer(), $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]), $this->image(), 'acme.example', $attributes);
        $website->domains()->create(['name' => 'shop.acme.example', 'kind' => DomainKind::Alias, 'verification_token' => 'cf-test', 'verified_at' => now()]);
        $website->domains()->create(['name' => 'www.acme.example', 'kind' => DomainKind::Redirect, 'verification_token' => 'cf-test', 'verified_at' => now()]);

        return $website;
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

    public function test_a_website_for_panel_users_only_gives_the_agent_the_key_and_the_sign_in_page(): void
    {
        $website = $this->site(['edge' => ['cache' => ['enabled' => true, 'ttlSeconds' => 600, 'exclude' => []]]]);
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/access";

        $this->getJson($url)->assertOk()->assertExactJson(['access' => ['panelOnly' => false]]);
        $this->postJson("{$url}/ticket")->assertStatus(409);
        $this->patchJson($url, ['panelOnly' => false])->assertOk()->assertJsonPath('job', null);

        $this->patchJson($url, ['panelOnly' => true])->assertAccepted()
            ->assertJsonPath('access.panelOnly', true)->assertJsonPath('job.action', 'SetWebsiteEdge')->assertJsonPath('job.title', 'Allow only panel users');
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed website access', 'target' => 'acme.example: panel users only']);
        // The panel keeps the key encrypted.
        $stored = $website->fresh()->edge['access']['key'];
        $this->assertStringNotContainsString($stored, json_encode($this->getJson($url)->json()));

        $sent = $this->send($this->lastJob())['edge'];
        $key = base64_decode($sent['access']['key'], true);
        $this->assertSame(32, strlen($key));
        $this->assertSame('https://'.PanelCertificate::domain()."/websites/{$website->id}/open", $sent['access']['signInUrl']);
        // A panel-only website has no page cache.
        $this->assertArrayNotHasKey('cache', $sent);
        $this->getJson("/api/v1/websites/{$website->id}/cache")->assertJsonPath('panelOnly', true);
        $this->postJson("/api/v1/websites/{$website->id}/cache/purge")->assertStatus(409);

        // A ticket for an address of the website. The agent checks the signature with the key.
        $link = $this->postJson("{$url}/ticket", ['to' => 'https://SHOP.acme.example/wp-admin/?page=1'])->assertOk()->json('url');
        $this->assertStringStartsWith('https://shop.acme.example/.cloudfactory/sign-in?t=', $link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $this->assertSame('/wp-admin/?page=1', $query['to']);
        [$expiry, $user, $nonce, $signature] = explode('.', $query['t']);
        $this->assertEqualsWithDelta(now()->getTimestamp() + 60, (int) $expiry, 2);
        $this->assertSame((string) auth()->id(), $user);
        $this->assertSame(WebsiteAccess::sign($key, 'ticket', $website->id, [$expiry, $user, $nonce]), $signature);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Opened panel-only website', 'target' => 'acme.example']);

        // A different host, a redirect domain or no address: the home page of the primary domain.
        foreach (['https://evil.example/', 'https://www.acme.example/a', 'http://acme.example/a', 'https://acme.example:8443/a', 'not a URL', null] as $to) {
            $other = $this->postJson("{$url}/ticket", ['to' => $to])->assertOk()->json('url');
            $this->assertStringStartsWith('https://acme.example/.cloudfactory/sign-in?t=', $other, (string) $to);
            $this->assertStringEndsWith('&to=%2F', $other, (string) $to);
        }

        // A new key signs out all users.
        $this->postJson("{$url}/sign-out")->assertAccepted()->assertJsonPath('job.title', 'Sign out all users of the website');
        $this->assertNotSame($key, base64_decode($this->send($this->lastJob())['edge']['access']['key']));

        // All visitors again: the agent gets no key, and the page cache works again.
        $this->patchJson($url, ['panelOnly' => false])->assertAccepted()->assertJsonPath('job.title', 'Allow all visitors');
        $sent = $this->send($this->lastJob())['edge'];
        $this->assertArrayNotHasKey('access', $sent);
        $this->assertSame(600, $sent['cache']['ttlSeconds']);
        $this->postJson("{$url}/sign-out")->assertStatus(409);
    }

    /** The agent tests have the same value (TestTheTicketOfThePanel). */
    public function test_the_signature_agrees_with_the_agent(): void
    {
        $this->assertSame('Lnuhlsdrl5HvFVCUp5CUti3n9QYP6uy1zqD2TGyVWMU', WebsiteAccess::sign('0123456789abcdef0123456789abcdef', 'ticket', '01JBQ3Z5K8N6W1EBSITE000001', ['1800000060', '7', 'n1']));
    }

    public function test_only_a_public_website_of_a_customer_that_is_not_suspended_can_be_for_panel_users_only(): void
    {
        $website = $this->site();
        $other = $this->customer(null, ['name' => 'Other', 'email' => 'other@example.com']);
        $this->actingWith($this->user(Role::Owner, $other));
        $this->getJson("/api/v1/websites/{$website->id}/access")->assertNotFound();
        $this->patchJson("/api/v1/websites/{$website->id}/access", ['panelOnly' => true])->assertNotFound();
        $this->postJson("/api/v1/websites/{$website->id}/access/ticket")->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(), ['websites:read']);
        $this->getJson("/api/v1/websites/{$website->id}/access")->assertOk();
        $this->patchJson("/api/v1/websites/{$website->id}/access", ['panelOnly' => true])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->patchJson("/api/v1/websites/{$website->id}/access", ['panelOnly' => 'yes'])->assertJsonValidationErrors('panelOnly');
        $this->patchJson("/api/v1/websites/{$website->id}/access", [])->assertJsonValidationErrors('panelOnly');
        $website->customer->update(['suspended' => true]);
        $this->patchJson("/api/v1/websites/{$website->id}/access", ['panelOnly' => true])->assertStatus(409);
        $website->customer->update(['suspended' => false]);
        $website->update(['kind' => Website::WORKER]);
        $this->patchJson("/api/v1/websites/{$website->id}/access", ['panelOnly' => true])->assertStatus(409);
        $this->assertSame(0, AgentJob::count());
    }
}
