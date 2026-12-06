<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\Role;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\JobDispatcher;
use App\Validation\InputRules;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The maintenance mode of a website, and the pages that the edge proxy shows (docs/edge.md). */
class WebsiteMaintenanceTest extends TestCase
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

    public function test_a_new_website_is_not_in_maintenance_mode(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));

        $this->getJson("/api/v1/websites/{$website->id}/maintenance")->assertOk()->assertExactJson([
            'maintenance' => ['enabled' => false, 'allow' => [], 'message' => null, 'since' => null],
            'yourAddress' => '127.0.0.1',
        ]);
        $this->getJson("/api/v1/websites/{$website->id}")->assertJsonPath('data.maintenance', false);
        // The same value makes no job.
        $this->patchJson("/api/v1/websites/{$website->id}/maintenance", ['enabled' => false])->assertOk()->assertJsonPath('job', null);
        $this->assertSame(0, AgentJob::count());
    }

    public function test_maintenance_mode_saves_the_change_and_the_job_sends_the_page_to_the_agent(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/maintenance";

        $answer = $this->patchJson($url, [
            'enabled' => true,
            'allow' => ['203.0.113.9/24', '2001:DB8::1', '203.0.113.9/24'],
            'message' => "  Back at <b>14:00</b>.\n\nThank you.  ",
        ])->assertAccepted()->assertJsonPath('job.action', 'SetWebsiteEdge')->assertJsonPath('job.title', 'Set maintenance mode')->json();

        // The API gives the IP ranges in one form, and the message with no spaces at the ends.
        $this->assertSame(['203.0.113.0/24', '2001:db8::1'], $answer['maintenance']['allow']);
        $this->assertSame("Back at <b>14:00</b>.\n\nThank you.", $answer['maintenance']['message']);
        $this->assertNotNull($answer['maintenance']['since']);
        $this->getJson("/api/v1/websites/{$website->id}")->assertJsonPath('data.maintenance', true);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed maintenance mode', 'target' => 'acme.example: on; 2 allowed addresses; own message']);

        // The job has only the website. The panel adds the pages when it sends the job.
        $job = AgentJob::find($answer['job']['id']);
        $this->assertSame(AgentAction::SetWebsiteEdge, $job->action);
        $this->assertSame(['websiteId' => $website->id, 'unixUser' => $website->unix_user], $job->payload);
        $sent = $this->send($job);
        $this->assertSame(['203.0.113.0/24', '2001:db8::1'], $sent['edge']['maintenance']['allow']);
        $page = $sent['edge']['maintenance']['page'];
        // The message is plain text: the page escapes it, and an empty line starts a paragraph.
        $this->assertStringContainsString('<p>Back at &lt;b&gt;14:00&lt;/b&gt;.</p><p>Thank you.</p>', $page);
        $this->assertStringContainsString('<title>This website is in maintenance</title>', $page);
        $this->assertStringContainsString('<header>Cloudfactory</header>', $page);
        $this->assertStringNotContainsString('<script', $page);
        $this->assertStringContainsString('The owner of this website stopped it.', $sent['edge']['stoppedPage']);
        $this->assertSame($page, $this->getJson("{$url}/page")->assertOk()->json('html'));

        // A job that makes the route of the website also has the maintenance mode.
        $runtime = app(JobDispatcher::class)->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website->fresh()), 'Change runtime', $website);
        $this->assertArrayNotHasKey('edge', $runtime->payload['website']);
        $this->assertSame($page, $this->send($runtime)['website']['edge']['maintenance']['page']);

        // Off: the allowed addresses and the message stay for the next time.
        $this->patchJson($url, ['enabled' => false])->assertAccepted()->assertJsonPath('job.title', 'Turn off maintenance mode')
            ->assertJsonPath('maintenance.since', null)->assertJsonPath('maintenance.allow', ['203.0.113.0/24', '2001:db8::1']);
        $sent = $this->send(AgentJob::latest('created_at')->latest('id')->first());
        $this->assertArrayNotHasKey('maintenance', $sent['edge']);
        // An empty message is the message of the brand.
        $this->patchJson($url, ['message' => ' '])->assertAccepted()->assertJsonPath('maintenance.message', null);
        $this->assertStringContainsString('We are making changes to this website.', $this->getJson("{$url}/page")->json('html'));
        // The preview of the form shows a message that is not saved.
        $this->assertStringContainsString('<p>Open at 9:00.</p>', $this->getJson("{$url}/page?message=".rawurlencode('Open at 9:00.'))->json('html'));
        $this->getJson("{$url}/page?message=".rawurlencode("Bell\x07"))->assertJsonValidationErrors('message');
    }

    public function test_the_api_refuses_values_that_the_edge_proxy_cannot_use(): void
    {
        $website = $this->site();
        $this->actingWith($this->user());
        $url = "/api/v1/websites/{$website->id}/maintenance";
        $bad = [
            'enabled' => ['enabled' => 'sometimes'],
            'allow' => ['allow' => '203.0.113.7'],
            'allow.1' => ['allow' => ['203.0.113.7', '203.0.113.300']],
            'allow.0' => ['allow' => ['fe80::1%eth0']],
            'message' => ['message' => "Back soon\x07"],
        ];
        foreach ($bad as $field => $body) {
            $this->patchJson($url, $body)->assertJsonValidationErrors($field);
        }
        $this->patchJson($url, ['allow' => array_fill(0, InputRules::MAX_IP_RULES + 1, '203.0.113.7')])->assertJsonValidationErrors('allow');
        $this->patchJson($url, ['message' => str_repeat('a', 1001)])->assertJsonValidationErrors('message');
        $this->assertNull($website->fresh()->edge);
    }

    public function test_only_a_public_website_of_a_customer_that_is_not_suspended_gets_maintenance_mode(): void
    {
        $website = $this->site();
        $other = $this->customer(null, ['name' => 'Other', 'email' => 'other@example.com']);
        $this->actingWith($this->user(Role::Owner, $other));
        $this->getJson("/api/v1/websites/{$website->id}/maintenance")->assertNotFound();
        $this->getJson("/api/v1/websites/{$website->id}/maintenance/page")->assertNotFound();
        $this->patchJson("/api/v1/websites/{$website->id}/maintenance", ['enabled' => true])->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(), ['websites:read']);
        $this->getJson("/api/v1/websites/{$website->id}/maintenance")->assertOk();
        $this->patchJson("/api/v1/websites/{$website->id}/maintenance", ['enabled' => true])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $website->customer->update(['suspended' => true]);
        $this->patchJson("/api/v1/websites/{$website->id}/maintenance", ['enabled' => true])->assertStatus(409);
        $website->customer->update(['suspended' => false]);
        $website->update(['kind' => Website::WORKER]);
        $this->patchJson("/api/v1/websites/{$website->id}/maintenance", ['enabled' => true])->assertStatus(409);
        $this->assertSame(0, AgentJob::count());
    }

    public function test_a_new_website_gets_the_first_page_of_its_brand(): void
    {
        $website = $this->site();
        $job = app(JobDispatcher::class)->dispatch($website->server, AgentAction::CreateWebsite, JobDispatcher::websitePayload($website), 'Create website', $website);
        $this->assertArrayNotHasKey('defaultPage', $job->payload);

        $sent = $this->send($job);
        $this->assertStringContainsString('<h1>This website is ready</h1>', $sent['defaultPage']);
        $this->assertStringContainsString('Hosted by Cloudfactory.', $sent['defaultPage']);
        $this->assertStringNotContainsString('<?', $sent['defaultPage']);
        $this->assertArrayHasKey('stoppedPage', $sent['website']['edge']);
    }

    public function test_a_stop_for_a_suspension_gets_the_page_of_the_suspension(): void
    {
        $website = $this->site();
        $stopped = $this->website($website->customer, $website->server, $website->image, 'old.acme.example', ['status' => 'stopped']);
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/customers/{$website->customer_id}", ['suspended' => true])->assertOk();
        $stop = AgentJob::where('website_id', $website->id)->where('action', AgentAction::SetWebsitePower)->firstOrFail();
        $sent = $this->send($stop);
        $this->assertStringContainsString('This website is suspended.', $sent['edge']['stoppedPage']);
        $this->assertStringContainsString('Sign in to Cloudfactory', $sent['edge']['stoppedPage']);

        // The owner stopped the other website before. It gets the page of the suspension too.
        $pages = AgentJob::where('website_id', $stopped->id)->where('action', AgentAction::SetWebsiteEdge)->get();
        $this->assertCount(1, $pages);
        $this->assertStringContainsString('This website is suspended.', $this->send($pages[0])['edge']['stoppedPage']);

        // The end of the suspension gives the page of the stop again.
        $this->patchJson("/api/v1/customers/{$website->customer_id}", ['suspended' => false])->assertOk();
        $pages = AgentJob::where('website_id', $stopped->id)->where('action', AgentAction::SetWebsiteEdge)->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount(2, $pages);
        $this->assertStringContainsString('The owner of this website stopped it.', $this->send($pages[1])['edge']['stoppedPage']);
    }
}
