<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\WebsiteStatus;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\NotificationDelivery;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\BandwidthBlocks;
use App\Services\EdgePages;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The bandwidth block: at the bandwidth limit of the month, the edge proxy blocks the visitors of
 * a website (SetBandwidthBlock). The block ends at the start of the next month, or when the limit
 * becomes 0 or larger than the traffic.
 */
class BandwidthBlockTest extends TestCase
{
    private const GB = 1024 ** 3;

    private Server $srv;

    private Plan $plan;

    private Website $site;

    private User $owner;

    private User $resellerUser;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'UTC'));
        $this->srv = $this->server(['agent_token_hash' => hash('sha256', 'cfa_secret'), 'certificate_fingerprint' => self::LOCAL_FINGERPRINT, 'local' => true]);
        $this->plan = $this->plan(['limits' => ['vcpus' => 2, 'memoryBytes' => 2 * self::GB, 'diskBytes' => 10 * self::GB, 'diskIoBytesPerSecond' => 1, 'processes' => 100, 'bandwidthBytes' => 100 * self::GB]]);
        $reseller = $this->customer($this->plan, ['name' => 'Reseller Ltd', 'email' => 'it@reseller.example', 'role' => 'reseller']);
        $customer = $this->customer($this->plan, ['reseller_id' => $reseller->id]);
        $this->site = $this->website($customer, $this->srv, $this->image(), 'shop.example');
        $this->owner = $this->user(Role::Owner, $customer);
        $this->resellerUser = $this->user(Role::Reseller, $reseller);
        $this->admin = $this->user();
    }

    /** A report of the agent with the traffic of the website since the last report. */
    private function report(int $bytes = 1000): void
    {
        $this->asLocalAgent('cfa_secret')->postJson('/api/agent/v1/report', [
            'agentVersion' => '0.1.0',
            'websites' => [['id' => $this->site->id, 'cpuPercent' => 5, 'memoryBytes' => self::GB, 'diskBytes' => self::GB, 'processes' => 3, 'bytesIn' => intdiv($bytes, 10), 'bytesOut' => $bytes - intdiv($bytes, 10), 'limitsNotApplied' => []]],
        ])->assertOk();
    }

    /** The traffic of the website in this month is $bytes. */
    private function used(int $bytes): void
    {
        $this->site->update(['bandwidth_month' => now()->utc()->format('Y-m'), 'bandwidth_bytes' => $bytes]);
    }

    private function blockJobs()
    {
        return AgentJob::where('action', AgentAction::SetBandwidthBlock->value)->orderBy('id')->get();
    }

    /** The agent could not apply the job, for example because the edge proxy did not answer. */
    private function failJob(AgentJob $job): void
    {
        app(JobOutcome::class)->finish($job, JobState::Failed, 'the edge proxy did not answer', []);
    }

    /** The emails of the bandwidth block, by recipient. */
    private function blockEmails(): array
    {
        return NotificationDelivery::whereIn('event', ['website.bandwidth_blocked', 'website.bandwidth_unblocked'])->orderBy('id')->pluck('recipient')->all();
    }

    /** Sends a job to a fake agent, and gives the request. */
    private function send(AgentJob $job): array
    {
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $job->server->update(['certificate_pem' => 'test']);
        $sent = null;
        Http::fake(['*' => function ($request) use (&$sent, $job) {
            $sent = $request->data();

            return Http::response(['jobId' => $job->id]);
        }]);
        (new SendJobToAgent($job->id))->handle(app(AgentClient::class));
        $this->assertNotNull($sent, 'the panel sent no request');

        return $sent;
    }

    /** A blocked website, with the job, the audit entry and the emails of the block. */
    private function blocked(): void
    {
        $this->used(100 * self::GB - 500);
        $this->report();
        $this->assertTrue($this->site->fresh()->bandwidth_blocked);
    }

    public function test_the_panel_blocks_a_website_at_its_bandwidth_limit(): void
    {
        $this->used(100 * self::GB - 5000);
        $this->report();
        $this->assertFalse($this->site->fresh()->bandwidth_blocked);
        $this->assertCount(0, $this->blockJobs());

        $this->report(4000);
        $site = $this->site->fresh();
        $this->assertTrue($site->bandwidth_blocked);
        $job = $this->blockJobs()->sole();
        $this->assertSame($this->srv->id, $job->server_id);
        $this->assertSame($site->id, $job->website_id);
        $this->assertSame(['websiteId' => $site->id, 'unixUser' => $site->unix_user, 'blocked' => true], $job->payload);
        $this->assertSame('Block the web traffic of shop.example (bandwidth limit)', $job->title);
        $this->assertSame(['Set edge proxy routes'], $job->steps);

        $audit = AuditEntry::where('action', 'Blocked website traffic')->sole();
        $this->assertSame([$site->customer_id, 'System'], [$audit->customer_id, $audit->actor]);
        $this->assertSame('shop.example: 100 GB of 100 GB this month', $audit->target);

        // The owner, its reseller and the administrators get the email.
        $this->assertEqualsCanonicalizing([$this->owner->email, $this->resellerUser->email, $this->admin->email], $this->blockEmails());
        $email = NotificationDelivery::where('recipient', $this->owner->email)->where('dedupe_key', 'like', 'bandwidth:%')->sole();
        $this->assertSame(['website.bandwidth_blocked', 'shop.example is not available: it used its bandwidth for November 2026'], [$email->event, $email->subject]);
        $this->assertStringContainsString('The website shop.example used its bandwidth for November 2026 (100 GB of 100 GB).', $email->body);
        $this->assertStringContainsString('Visitors now see a page that says that the website is not available. SFTP, the cron jobs, the deploys and the panel continue to operate.', $email->body);
        $this->assertStringContainsString('The block ends on 1 December 2026 (UTC), or when the bandwidth limit of the website becomes larger.', $email->body);
        $this->assertStringContainsString("/websites/{$site->id}/usage", $email->body);
        $this->assertStringNotContainsString('mailbox', $email->body);

        // The next report does not block the website again.
        $this->report();
        $this->assertCount(1, $this->blockJobs());
        $this->assertCount(3, $this->blockEmails());

        $this->actingWith($this->owner);
        $this->getJson("/api/v1/websites/{$site->id}")->assertOk()->assertJsonPath('data.bandwidthBlocked', true);
    }

    public function test_the_block_sends_the_bandwidth_page_with_the_brand_of_the_customer(): void
    {
        $reseller = Customer::where('role', 'reseller')->sole();
        $reseller->update(['branding' => ['name' => 'Agency Hosting', 'colour' => '#7c2d12', 'supportEmail' => 'help@agency.example']]);
        $this->blocked();

        // The job has the edge settings of the website, with the page.
        $page = $this->send($this->blockJobs()->sole())['edge']['bandwidthPage'];
        $this->assertStringContainsString('<title>This website is not available</title>', $page);
        $this->assertStringContainsString('<header>Agency Hosting</header>', $page);
        $this->assertStringContainsString('--brand:#7c2d12', $page);
        $this->assertStringContainsString('<h1>This website is not available</h1><p>The website has used the traffic of its hosting plan for this month.</p>', $page);
        $this->assertStringContainsString('Sign in to Agency Hosting</a> or email <a href="mailto:help@agency.example">help@agency.example</a>.', $page);
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $page);
        $this->assertStringNotContainsString('Cloudfactory', $page);

        // Each job with the website has the page while the block is on, so that the agent does
        // not lose it.
        $runtime = app(JobDispatcher::class)->dispatch($this->srv, AgentAction::SetRuntime, JobDispatcher::websitePayload($this->site->fresh()), 'Change runtime', $this->site);
        $this->assertSame($page, $this->send($runtime)['website']['edge']['bandwidthPage']);

        // A change of the brand sends the new page to the blocked website at once.
        $this->assertSame(1, EdgePages::reapply($reseller, app(JobDispatcher::class)));
        $edge = AgentJob::where('action', AgentAction::SetWebsiteEdge->value)->sole();
        $this->assertSame($this->site->id, $edge->website_id);
        $this->assertSame($page, $this->send($edge)['edge']['bandwidthPage']);

        // The end of the block sends no page: the website gets its route again.
        $this->travelTo(Carbon::parse('2026-12-01 00:10:00', 'UTC'));
        $this->report();
        $unblock = $this->blockJobs()->last();
        $this->assertFalse($unblock->payload['blocked']);
        $sent = $this->send($unblock)['edge'];
        $this->assertArrayNotHasKey('bandwidthPage', $sent);
        $this->assertArrayHasKey('stoppedPage', $sent);
    }

    public function test_a_website_with_no_bandwidth_limit_is_not_blocked(): void
    {
        $this->site->update(['limits' => [...$this->site->limits, 'bandwidthBytes' => 0]]);
        $this->used(1000 * self::GB);
        $this->report();
        $this->assertFalse($this->site->fresh()->bandwidth_blocked);
        $this->assertCount(0, $this->blockJobs());
        $this->assertSame(0, AuditEntry::where('action', 'Blocked website traffic')->count());
    }

    public function test_the_block_ends_when_a_new_month_starts(): void
    {
        $this->blocked();
        // The traffic of the last month does not block the website in the new month.
        $this->travelTo(Carbon::parse('2026-12-01 00:01:00', 'UTC'));
        $this->report();

        $site = $this->site->fresh();
        $this->assertFalse($site->bandwidth_blocked);
        $this->assertSame(['2026-12', 1000], [$site->bandwidth_month, (int) $site->bandwidth_bytes]);
        $jobs = $this->blockJobs();
        $this->assertCount(2, $jobs);
        $this->assertSame(['websiteId' => $site->id, 'unixUser' => $site->unix_user, 'blocked' => false], $jobs[1]->payload);
        $this->assertSame('Unblocked website traffic', AuditEntry::latest('id')->first()->action);
        $this->assertSame('shop.example: A new month started.', AuditEntry::where('action', 'Unblocked website traffic')->sole()->target);
        $this->assertCount(6, $this->blockEmails());
        $email = NotificationDelivery::where('dedupe_key', 'like', 'bandwidth:%:unblocked:%')->where('recipient', $this->owner->email)->sole();
        $this->assertSame(['website.bandwidth_unblocked', 'shop.example is available again'], [$email->event, $email->subject]);
        $this->assertStringContainsString("The bandwidth block of the website shop.example ended. A new month started.\n\nVisitors can open the website again.", $email->body);
        $this->assertStringContainsString("/websites/{$site->id}/usage", $email->body);
    }

    public function test_a_larger_limit_or_no_limit_of_the_website_ends_the_block(): void
    {
        $this->blocked();
        $this->actingWith($this->admin);

        $this->patchJson("/api/v1/websites/{$this->site->id}", ['limits' => [...$this->site->limits, 'bandwidthBytes' => 200 * self::GB]])->assertOk()
            ->assertJsonPath('website.bandwidthBlocked', false);
        $this->assertFalse($this->blockJobs()->last()->payload['blocked']);
        $this->assertSame('shop.example: The bandwidth limit is larger than the traffic of this month now.', AuditEntry::where('action', 'Unblocked website traffic')->sole()->target);
        $this->assertStringContainsString('ended. The bandwidth limit is larger than the traffic of this month now.', NotificationDelivery::where('event', 'website.bandwidth_unblocked')->where('recipient', $this->owner->email)->sole()->body);

        // A limit below the traffic blocks the website again.
        $this->patchJson("/api/v1/websites/{$this->site->id}", ['limits' => [...$this->site->limits, 'bandwidthBytes' => 50 * self::GB]])->assertOk()
            ->assertJsonPath('website.bandwidthBlocked', true);
        $this->assertTrue($this->blockJobs()->last()->payload['blocked']);

        // No limit.
        $this->patchJson("/api/v1/websites/{$this->site->id}", ['limits' => [...$this->site->limits, 'bandwidthBytes' => 0]])->assertOk()
            ->assertJsonPath('website.bandwidthBlocked', false);
        $this->assertFalse($this->blockJobs()->last()->payload['blocked']);
        $this->assertCount(4, $this->blockJobs());
        $this->assertSame('shop.example: The website has no bandwidth limit now.', AuditEntry::where('action', 'Unblocked website traffic')->latest('id')->first()->target);

        // A change that does not change the state sends no job.
        $this->patchJson("/api/v1/websites/{$this->site->id}", ['limits' => [...$this->site->fresh()->limits, 'processes' => 50]])->assertOk();
        $this->assertCount(4, $this->blockJobs());
    }

    public function test_a_failed_block_goes_back_and_the_panel_sends_it_again(): void
    {
        $this->blocked();
        $this->failJob($this->blockJobs()->sole());

        // The website serves its visitors: the panel says so.
        $this->assertFalse($this->site->fresh()->bandwidth_blocked);
        $this->actingWith($this->owner);
        $this->getJson("/api/v1/websites/{$this->site->id}")->assertJsonPath('data.bandwidthBlocked', false);

        // The panel waits, and then sends the block again with no new audit entry and no new email.
        $this->report();
        $this->assertCount(1, $this->blockJobs());
        $this->travel(BandwidthBlocks::RETRY_MINUTES + 1)->minutes();
        $this->report();
        $jobs = $this->blockJobs();
        $this->assertCount(2, $jobs);
        $this->assertTrue($jobs[1]->payload['blocked']);
        $this->assertTrue($this->site->fresh()->bandwidth_blocked);
        $this->assertSame(1, AuditEntry::where('action', 'Blocked website traffic')->count());
        $this->assertCount(3, $this->blockEmails());
    }

    public function test_a_failed_unblock_goes_back_and_the_panel_sends_it_again(): void
    {
        $this->blocked();
        $this->actingWith($this->admin);
        $this->patchJson("/api/v1/websites/{$this->site->id}", ['limits' => [...$this->site->limits, 'bandwidthBytes' => 0]])->assertOk()
            ->assertJsonPath('website.bandwidthBlocked', false);
        $this->assertCount(6, $this->blockEmails());

        // The agent keeps the block: the panel shows the block again.
        $this->failJob($this->blockJobs()->last());
        $this->getJson("/api/v1/websites/{$this->site->id}")->assertJsonPath('data.bandwidthBlocked', true);
        $this->report();
        $this->assertCount(2, $this->blockJobs());

        $this->travel(BandwidthBlocks::RETRY_MINUTES + 1)->minutes();
        $this->report();
        $jobs = $this->blockJobs();
        $this->assertCount(3, $jobs);
        $this->assertFalse($jobs[2]->payload['blocked']);
        $this->assertFalse($this->site->fresh()->bandwidth_blocked);
        $this->assertSame(1, AuditEntry::where('action', 'Unblocked website traffic')->count());
        $this->assertCount(6, $this->blockEmails());

        // Each failed job doubles the time before the panel sends the state again.
        $this->failJob($jobs[2]);
        $this->travel(BandwidthBlocks::RETRY_MINUTES + 1)->minutes();
        $this->report();
        $this->assertCount(3, $this->blockJobs());
        $this->travel(BandwidthBlocks::RETRY_MINUTES)->minutes();
        $this->report();
        $this->assertCount(4, $this->blockJobs());

        // The agent removes the block: the state stays, and the panel sends no more jobs.
        app(JobOutcome::class)->finish($this->blockJobs()->last(), JobState::Succeeded, null, []);
        $this->travel(1)->day();
        $this->report();
        $this->assertFalse($this->site->fresh()->bandwidth_blocked);
        $this->assertCount(4, $this->blockJobs());
    }

    public function test_a_failed_job_on_the_old_server_of_a_website_changes_nothing(): void
    {
        $this->blocked();
        $job = $this->blockJobs()->sole();
        $this->site->update(['server_id' => $this->server()->id]);

        $this->failJob($job);
        $this->assertTrue($this->site->fresh()->bandwidth_blocked);
    }

    public function test_a_copy_of_a_blocked_website_is_not_blocked(): void
    {
        $this->blocked();
        $this->site->update(['limits_not_applied' => ['inodes']]);
        $this->actingWith($this->admin);

        $id = $this->postJson("/api/v1/websites/{$this->site->id}/staging")->assertAccepted()
            ->assertJsonPath('website.bandwidthBlocked', false)->assertJsonPath('website.limitsNotApplied', null)->json('website.id');
        $copy = Website::findOrFail($id);
        $this->assertSame([false, null], [$copy->bandwidth_blocked, $copy->limits_not_applied]);
        $this->assertTrue($this->site->fresh()->bandwidth_blocked);
    }

    public function test_a_larger_limit_of_the_plan_ends_the_block(): void
    {
        $this->blocked();
        $this->actingWith($this->admin);
        $body = ['name' => 'Business', 'websites' => 10, 'mailboxes' => 10, 'databases' => 10, 'phpExtensions' => ['opcache'], 'limits' => ['bandwidthBytes' => 500 * self::GB] + $this->plan->limits];

        $this->patchJson("/api/v1/plans/{$this->plan->id}", $body)->assertOk();
        $this->assertFalse($this->site->fresh()->bandwidth_blocked);
        $this->assertFalse($this->blockJobs()->last()->payload['blocked']);
        $this->assertCount(2, $this->blockJobs());
    }

    public function test_a_different_plan_of_the_website_ends_the_block(): void
    {
        $this->blocked();
        $larger = $this->plan(['name' => 'Agency', 'limits' => ['bandwidthBytes' => 1000 * self::GB] + $this->plan->limits]);
        $this->actingWith($this->admin);

        $this->patchJson("/api/v1/websites/{$this->site->id}", ['planId' => $larger->id])->assertOk()
            ->assertJsonPath('website.bandwidthBlocked', false);
        $this->assertFalse($this->blockJobs()->last()->payload['blocked']);
    }

    public function test_a_suspended_website_is_blocked_and_stays_blocked_after_the_suspension(): void
    {
        $this->actingWith($this->admin);
        $customer = $this->site->customer;
        $this->patchJson("/api/v1/customers/{$customer->id}", ['suspended' => true])->assertOk();
        $this->assertSame(WebsiteStatus::Stopping, $this->site->fresh()->status);

        // The agent keeps the block. The edge proxy shows the page of the stopped website first.
        $this->blocked();
        $this->assertTrue($this->blockJobs()->sole()->payload['blocked']);

        $this->patchJson("/api/v1/customers/{$customer->id}", ['suspended' => false])->assertOk();
        $this->assertTrue($this->site->fresh()->bandwidth_blocked);
        $this->assertCount(1, $this->blockJobs());
    }

    public function test_a_move_sends_the_block_to_the_new_server(): void
    {
        $old = $this->moveServer($this->srv, 'web-1', '203.0.113.1');
        $new = $this->moveServer($this->server(), 'web-2', '203.0.113.2');
        $this->blocked();
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $this->actingWith($this->admin);

        $this->postJson("/api/v1/websites/{$this->site->id}/move", ['serverId' => $new->id])->assertAccepted();
        // The new server blocks the website from its first route.
        $receive = AgentJob::where('action', AgentAction::ReceiveWebsite->value)->sole();
        $this->assertTrue($receive->payload['bandwidthBlocked']);
        app(JobOutcome::class)->finish($receive, JobState::Succeeded, null, []);

        $this->assertSame($new->id, $this->site->fresh()->server_id);
        $job = $this->blockJobs()->last();
        $this->assertSame([$new->id, true], [$job->server_id, $job->payload['blocked']]);
        $this->assertCount(2, $this->blockJobs());
        $this->assertSame($old->id, $this->blockJobs()->first()->server_id);
    }

    public function test_a_block_while_the_website_moves_waits_for_the_end_of_the_move(): void
    {
        $this->moveServer($this->srv, 'web-1', '203.0.113.1');
        $new = $this->moveServer($this->server(), 'web-2', '203.0.113.2');
        $this->actingWith($this->admin);
        $this->postJson("/api/v1/websites/{$this->site->id}/move", ['serverId' => $new->id])->assertAccepted();

        // The traffic reaches the limit while the website moves: the block waits for the end of the move.
        $this->used(100 * self::GB - 500);
        $this->report();
        $this->assertFalse($this->site->fresh()->bandwidth_blocked);
        $this->assertCount(0, $this->blockJobs());

        app(JobOutcome::class)->finish(AgentJob::where('action', AgentAction::ReceiveWebsite->value)->sole(), JobState::Succeeded, null, []);
        $this->assertTrue($this->site->fresh()->bandwidth_blocked);
        $job = $this->blockJobs()->sole();
        $this->assertSame([$new->id, true], [$job->server_id, $job->payload['blocked']]);
    }

    public function test_a_new_month_during_a_move_ends_the_block_with_its_reason(): void
    {
        $this->moveServer($this->srv, 'web-1', '203.0.113.1');
        $new = $this->moveServer($this->server(), 'web-2', '203.0.113.2');
        $this->blocked();
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $this->actingWith($this->admin);
        $this->postJson("/api/v1/websites/{$this->site->id}/move", ['serverId' => $new->id])->assertAccepted();

        // The first report of the new month comes while the website moves: the block waits.
        $this->travelTo(Carbon::parse('2026-12-01 00:05:00', 'UTC'));
        $this->report();
        $this->assertTrue($this->site->fresh()->bandwidth_blocked);

        app(JobOutcome::class)->finish(AgentJob::where('action', AgentAction::ReceiveWebsite->value)->sole(), JobState::Succeeded, null, []);
        $this->assertFalse($this->site->fresh()->bandwidth_blocked);
        $this->assertSame('shop.example: A new month started.', AuditEntry::where('action', 'Unblocked website traffic')->sole()->target);
        $this->assertStringContainsString('ended. A new month started.', NotificationDelivery::where('event', 'website.bandwidth_unblocked')->where('recipient', $this->owner->email)->sole()->body);
        // The new server got the block at the start of the move, so it gets the end of the block.
        $job = $this->blockJobs()->last();
        $this->assertSame([$new->id, false], [$job->server_id, $job->payload['blocked']]);
    }

    public function test_a_new_month_during_a_failed_move_ends_the_block_with_its_reason(): void
    {
        $this->moveServer($this->srv, 'web-1', '203.0.113.1');
        $new = $this->moveServer($this->server(), 'web-2', '203.0.113.2');
        $this->blocked();
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $this->actingWith($this->admin);
        $this->postJson("/api/v1/websites/{$this->site->id}/move", ['serverId' => $new->id])->assertAccepted();

        $this->travelTo(Carbon::parse('2026-12-01 00:05:00', 'UTC'));
        $this->report();
        app(JobOutcome::class)->finish(AgentJob::where('action', AgentAction::ReceiveWebsite->value)->sole(), JobState::Failed, 'the tunnel closed', []);
        $this->assertSame($this->srv->id, $this->site->fresh()->server_id);
        $this->assertFalse($this->site->fresh()->bandwidth_blocked);
        $this->assertSame('shop.example: A new month started.', AuditEntry::where('action', 'Unblocked website traffic')->sole()->target);
    }

    /** A server that can receive a website through the tunnel between the servers. */
    private function moveServer(Server $server, string $name, string $address): Server
    {
        $server->update(['name' => $name, 'agent_url' => "https://{$address}:7443", 'addresses' => [$address], 'mesh_endpoint' => $address,
            'mesh_public_key' => base64_encode(hash('sha256', $name, true)),
            'mesh_networks' => true, 'mesh_websites' => true, 'mesh_moves' => true, 'database_engines' => ['mariadb', 'postgresql', 'valkey']]);

        return $server;
    }
}
