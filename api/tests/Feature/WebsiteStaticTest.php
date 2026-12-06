<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\WebsiteStatus;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\Website;
use App\Models\WordPressSite;
use App\Services\AgentClient;
use App\Services\JobOutcome;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The static copy of a WordPress site (docs/edge.md#static-copy). */
class WebsiteStaticTest extends TestCase
{
    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private function site(): Website
    {
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $website = $this->website($this->customer(), $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]), $this->image(), 'Acme.example', [
            'unix_user' => 'acme_x7k2',
            'edge' => ['cache' => ['enabled' => true, 'ttlSeconds' => 600, 'exclude' => []]],
        ]);
        $website->wordpress()->create(['status' => WordPressSite::READY, 'version' => '6.8.1']);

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

    public function test_the_visitors_get_the_static_copy_and_the_panel_users_get_wordpress(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/static-copy";

        $this->getJson($url)->assertOk()->assertExactJson([
            'staticCopy' => ['serving' => false, 'publishedAt' => null, 'files' => null, 'destinationUrl' => 'https://acme.example/'],
            'wordpress' => true,
            'panelOnly' => false,
        ]);
        // There is no copy yet.
        $this->patchJson($url, ['serving' => true])->assertStatus(409)->assertJsonPath('message', 'Publish the static copy first.');
        $this->patchJson($url, ['serving' => false])->assertOk()->assertJsonPath('job', null);

        // A publication: the agent crawls the website, and the panel keeps the result.
        $this->postJson("{$url}/publish")->assertAccepted()->assertJsonPath('job.action', 'PublishStaticCopy')->assertJsonPath('job.title', 'Publish static copy');
        $this->assertDatabaseHas('audit_entries', ['action' => 'Published static copy', 'target' => 'Acme.example']);
        $job = $this->lastJob();
        $this->assertSame(['Install Staatic', 'Publish static copy', 'Purge page cache'], $job->steps);
        $sent = $this->send($job);
        $this->assertSame(['websiteId' => $website->id, 'unixUser' => 'acme_x7k2', 'destinationUrl' => 'https://acme.example/'], array_intersect_key($sent, array_flip(['websiteId', 'unixUser', 'destinationUrl'])));
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, JobState::Succeeded, null, ['staticCopy' => ['files' => 214]]);
        $this->getJson($url)->assertJsonPath('staticCopy.files', 214)->assertJsonPath('staticCopy.serving', false);
        $this->assertNotNull($website->fresh()->edge['static']['publishedAt']);
        // The page cache stays.
        $this->assertTrue($website->fresh()->edge['cache']['enabled']);

        // The visitors get the copy. The agent gets the key for the users of the panel.
        $this->patchJson($url, ['serving' => true])->assertAccepted()->assertJsonPath('staticCopy.serving', true)
            ->assertJsonPath('job.action', 'SetWebsiteEdge')->assertJsonPath('job.title', 'Serve static copy');
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed static copy', 'target' => 'Acme.example: visitors get the static copy']);
        $edge = $this->send($this->lastJob())['edge'];
        $this->assertTrue($edge['access']['staticCopy']);
        $this->assertSame(32, strlen(base64_decode($edge['access']['key'], true)));
        $this->assertSame(600, $edge['cache']['ttlSeconds']);
        $this->getJson("/api/v1/websites/{$website->id}/cache")->assertJsonPath('panelOnly', false);

        // A user of the panel opens WordPress with a ticket.
        $link = $this->postJson("/api/v1/websites/{$website->id}/access/ticket", ['to' => 'https://acme.example/wp-admin/'])->assertOk()->json('url');
        $this->assertStringStartsWith('https://acme.example/.cloudfactory/sign-in?t=', $link);
        // The panel-only mode cannot start while the visitors get the copy.
        $this->patchJson("/api/v1/websites/{$website->id}/access", ['panelOnly' => true])->assertStatus(409);
        $this->getJson("/api/v1/websites/{$website->id}/access")->assertJsonPath('access.panelOnly', false);

        // The visitors get WordPress again, also when the WordPress site is not ready.
        $website->wordpress()->update(['status' => WordPressSite::CHECKING]);
        $this->patchJson($url, ['serving' => false])->assertAccepted()->assertJsonPath('job.title', 'Serve WordPress');
        $this->assertArrayNotHasKey('access', $this->send($this->lastJob())['edge']);
        $this->postJson("/api/v1/websites/{$website->id}/access/ticket")->assertStatus(409);
    }

    public function test_the_static_copy_cannot_start_for_a_panel_only_website(): void
    {
        $website = $this->site();
        $edge = $website->edge;
        $edge['static'] = ['serving' => false, 'publishedAt' => now()->toIso8601String(), 'files' => 3];
        $website->update(['edge' => $edge]);
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->patchJson("/api/v1/websites/{$website->id}/access", ['panelOnly' => true])->assertAccepted();
        $this->patchJson("/api/v1/websites/{$website->id}/static-copy", ['serving' => true])->assertStatus(409)
            ->assertJsonPath('message', 'Only panel users can open this website. Allow all visitors first.');
        $this->getJson("/api/v1/websites/{$website->id}/static-copy")->assertJsonPath('panelOnly', true);
    }

    public function test_only_a_running_wordpress_site_with_domains_of_a_customer_that_is_not_suspended_has_a_static_copy(): void
    {
        $website = $this->site();
        $url = "/api/v1/websites/{$website->id}/static-copy";
        $other = $this->customer(null, ['name' => 'Other', 'email' => 'other@example.com']);
        $this->actingWith($this->user(Role::Owner, $other));
        $this->getJson($url)->assertNotFound();
        $this->postJson("{$url}/publish")->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(), ['websites:read']);
        $this->getJson($url)->assertOk();
        $this->postJson("{$url}/publish")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->patchJson($url, ['serving' => 'yes'])->assertJsonValidationErrors('serving');
        $website->update(['status' => WebsiteStatus::Stopped]);
        $this->postJson("{$url}/publish")->assertStatus(409);
        $website->update(['status' => WebsiteStatus::Running]);
        $website->customer->update(['suspended' => true]);
        $this->postJson("{$url}/publish")->assertStatus(409);
        $website->customer->update(['suspended' => false]);
        $website->wordpress()->update(['status' => WordPressSite::INSTALLING]);
        $this->postJson("{$url}/publish")->assertStatus(409)->assertJsonPath('message', 'Only a WordPress site can have a static copy. Install WordPress first.');
        $this->getJson($url)->assertJsonPath('wordpress', false);
        $this->patchJson($url, ['serving' => true])->assertStatus(409);
        $website->wordpress()->update(['status' => WordPressSite::READY]);
        $website->update(['kind' => Website::WORKER]);
        $this->postJson("{$url}/publish")->assertStatus(409);
        $this->assertSame(0, AgentJob::where('action', AgentAction::PublishStaticCopy)->count());
    }
}
