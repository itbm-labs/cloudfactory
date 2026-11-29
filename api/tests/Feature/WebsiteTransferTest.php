<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DnsAccount;
use App\Models\DnsZone;
use App\Models\MailAlias;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Network;
use App\Models\NetworkMember;
use App\Models\Plan;
use App\Models\Plugin;
use App\Models\PluginDelivery;
use App\Models\Preview;
use App\Models\Server;
use App\Models\Snapshot;
use App\Models\UsageAlert;
use App\Models\Website;
use App\Models\WordPressSite;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\Plugins\Outbound;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * G33: an administrator, or a reseller with the two customers below it, gives a website to a
 * different customer (a transfer). The database servers, the mail and the DNS zones of the
 * website go with it.
 *
 * The tree: Top > Middle > Bottom, and Top > Sibling. Stranger is a customer of the provider.
 */
class WebsiteTransferTest extends TestCase
{
    private Customer $top;

    private Customer $middle;

    private Customer $bottom;

    private Customer $sibling;

    private Customer $stranger;

    private Server $web;

    private Website $website;

    private DatabaseServer $databaseServer;

    /** The website shop.example of Bottom, with a database server, a mailbox, a DNS zone and a backup. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->top = $this->customer($this->plan(['name' => 'Top']), ['name' => 'Top', 'role' => 'reseller']);
        $this->middle = $this->customer($this->plan(['name' => 'Middle']), ['name' => 'Middle', 'role' => 'reseller', 'reseller_id' => $this->top->id]);
        $this->bottom = $this->customer($this->plan(['name' => 'Bottom']), ['name' => 'Bottom', 'reseller_id' => $this->middle->id]);
        $this->sibling = $this->customer($this->plan(['name' => 'Sibling']), ['name' => 'Sibling', 'reseller_id' => $this->top->id]);
        $this->stranger = $this->customer($this->plan(['name' => 'Stranger']), ['name' => 'Stranger']);
        $this->web = $this->server(['name' => 'web-1', 'agent_features' => ['transfers']]);
        $this->website = $this->website($this->bottom, $this->web, $this->image(), 'shop.example', [
            'sftp_enabled' => true, 'sftp_keys' => ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGtQx2bS8ZJ4Wm1bZ7zO0Zr3wq8yXc2v1q9w8mL3h4kP owner@laptop'],
        ]);
        $this->databaseServer = $this->databaseServerOf($this->website, 'mariadb', ['name' => 'shop-db']);
        Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => $this->website->unix_user.'_shop', 'database_server_id' => $this->databaseServer->id]);
        $mail = MailDomain::create(['customer_id' => $this->bottom->id, 'server_id' => $this->web->id, 'name' => 'shop.example', 'status' => MailDomain::ACTIVE, 'records' => []]);
        Mailbox::create(['customer_id' => $this->bottom->id, 'mail_domain_id' => $mail->id, 'local_part' => 'info', 'quota_bytes' => 1024 ** 3, 'status' => 'active']);
        MailAlias::create(['customer_id' => $this->bottom->id, 'mail_domain_id' => $mail->id, 'local_part' => 'sales', 'kind' => 'alias', 'destinations' => ['info@shop.example'], 'status' => 'active']);
        DnsZone::create(['customer_id' => $this->bottom->id, 'name' => 'shop.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        Snapshot::create(['website_id' => $this->website->id, 'kind' => 'scheduled', 'restic_id' => str_repeat('a', 64), 'size_bytes' => 1, 'databases' => [], 'mailboxes' => []]);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
    }

    private function transfer(Customer $to, array $body = []): TestResponse
    {
        return $this->postJson("/api/v1/websites/{$this->website->id}/transfer", ['customerId' => $to->id] + $body);
    }

    private static function job(AgentAction $action): AgentJob
    {
        return AgentJob::where('action', $action->value)->latest('id')->firstOrFail();
    }

    public function test_an_administrator_transfers_a_website_with_its_database_server_its_mail_and_its_zone(): void
    {
        $this->actingWith($this->user());
        $office = Network::create(['customer_id' => $this->bottom->id, 'name' => 'office', 'is_default' => false]);
        NetworkMember::create(['network_id' => $office->id, 'website_id' => $this->website->id]);
        UsageAlert::create(['subject_type' => UsageAlert::WEBSITE, 'subject_id' => $this->website->id, 'customer_id' => $this->bottom->id, 'server_id' => $this->web->id,
            'resource' => 'disk', 'level' => 80, 'used' => 9, 'limit' => 10, 'percent' => 90, 'opened_at' => now()]);

        $response = $this->transfer($this->stranger)->assertAccepted()
            ->assertJsonPath('website.customerId', $this->stranger->id)
            ->assertJsonPath('moved.websites', ['shop.example'])
            ->assertJsonPath('moved.databaseServers.0.name', 'shop-db')
            ->assertJsonPath('moved.databaseServers.0.port', 3306)
            ->assertJsonPath('moved.databaseServers.0.previousPort', 3306)
            ->assertJsonPath('moved.mailDomains', ['shop.example'])
            ->assertJsonPath('moved.dnsZones', ['shop.example']);
        // The website keeps its plan: the new customer can have a plan of the provider.
        $this->assertSame(['SetDatabaseServer', 'SetRuntime', 'SetSftp'], array_column($response->json('jobs'), 'action'));
        $this->assertTrue(self::job(AgentAction::SetDatabaseServer)->payload['transfer']);
        $runtime = self::job(AgentAction::SetRuntime);
        $this->assertTrue($runtime->payload['transfer']);
        $this->assertSame($this->stranger->id, $runtime->payload['website']['databaseInstance']);
        $this->assertSame([false, []], [self::job(AgentAction::SetSftp)->payload['enabled'], self::job(AgentAction::SetSftp)->payload['authorizedKeys']]);

        $website = $this->website->fresh();
        $this->assertSame([$this->stranger->id, $this->bottom->plan_id, false, []], [$website->customer_id, $website->plan_id, $website->sftp_enabled, $website->sftp_keys]);
        $this->assertSame($this->stranger->id, $this->databaseServer->fresh()->customer_id);
        $this->assertSame([$this->stranger->id], MailDomain::pluck('customer_id')->unique()->values()->all());
        $this->assertSame([$this->stranger->id], Mailbox::pluck('customer_id')->unique()->values()->all());
        $this->assertSame([$this->stranger->id], MailAlias::pluck('customer_id')->unique()->values()->all());
        $this->assertSame([$this->stranger->id], DnsZone::pluck('customer_id')->unique()->values()->all());
        // The jobs of the website go with it. The old customer has no job of the website.
        $this->assertFalse(AgentJob::where('website_id', $website->id)->where('customer_id', '!=', $this->stranger->id)->exists());
        // The website leaves the networks of the old customer, and joins the network of the new one.
        $this->assertSame([Network::where(['customer_id' => $this->stranger->id, 'is_default' => true])->value('id')],
            NetworkMember::where('website_id', $website->id)->pluck('network_id')->all());
        $this->assertNotNull(UsageAlert::sole()->resolved_at);
        // Each customer sees the transfer in its audit log.
        $this->assertEqualsCanonicalizing([$this->bottom->id, $this->stranger->id],
            AuditEntry::where(['action' => 'Transferred website', 'target' => 'shop.example from Bottom to Stranger'])->pluck('customer_id')->all());

        // The old customer does not see the website or its backups. The new customer does.
        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $this->getJson("/api/v1/websites/{$website->id}")->assertNotFound();
        $this->getJson("/api/v1/websites/{$website->id}/snapshots")->assertNotFound();
        $this->actingWith($this->user(Role::Owner, $this->stranger));
        $this->getJson("/api/v1/websites/{$website->id}/snapshots")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/audit')->assertOk()->assertJsonPath('data.0.action', 'Transferred website');
    }

    public function test_a_database_server_gets_a_free_name_and_port_of_the_new_customer(): void
    {
        $this->actingWith($this->user());
        DatabaseServer::create(['customer_id' => $this->stranger->id, 'server_id' => $this->web->id, 'plan_id' => $this->stranger->plan_id, 'engine' => 'mariadb',
            'name' => 'shop-db', 'port' => 3306, 'status' => DatabaseServer::RUNNING, 'limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 5 * 1024 ** 3]]);

        $this->transfer($this->stranger)->assertAccepted()
            ->assertJsonPath('moved.databaseServers.0.name', 'mariadb-1')
            ->assertJsonPath('moved.databaseServers.0.port', 3307)
            ->assertJsonPath('moved.databaseServers.0.previousName', 'shop-db')
            ->assertJsonPath('moved.databaseServers.0.previousPort', 3306);
        $sent = self::job(AgentAction::SetDatabaseServer)->payload['databaseServer'];
        $this->assertSame([3307, $this->stranger->id], [$sent['port'], $sent['customer']]);
        $this->assertSame('mariadb-1', $this->databaseServer->fresh()->name);
    }

    public function test_a_reseller_transfers_a_website_between_the_customers_below_it(): void
    {
        // A plan of Middle is only for the customers below Middle. Sibling cannot have it.
        $middlePlan = $this->plan(['name' => 'Middle shop', 'reseller_id' => $this->middle->id]);
        $this->website->update(['plan_id' => $middlePlan->id]);
        $this->databaseServer->update(['plan_id' => $middlePlan->id]);
        $this->sibling->plan->update(['php_extensions' => ['intl'], 'limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 10 * 1024 ** 3, 'diskIoBytesPerSecond' => 50 * 1024 ** 2, 'processes' => 50]]);

        // An owner cannot transfer a website.
        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $this->transfer($this->sibling)->assertForbidden();
        // Middle sees the website, but Sibling is not below Middle. Middle does not see a
        // website of Stranger.
        $this->actingWith($this->user(Role::Reseller, $this->middle));
        $this->transfer($this->sibling)->assertForbidden()->assertJsonPath('message', 'You can transfer a website only to a customer that you control.');
        $other = $this->website($this->stranger, $this->web, $this->website->image, 'other.example');
        $this->postJson("/api/v1/websites/{$other->id}/transfer", ['customerId' => $this->bottom->id])->assertNotFound();

        // Top controls the two customers. It gives only the plans that it can give.
        $this->actingWith($this->user(Role::Reseller, $this->top));
        $this->transfer($this->sibling, ['planId' => $this->stranger->plan_id])->assertJsonValidationErrors(['planId' => 'Select a plan that you can give to your customers.']);
        $response = $this->transfer($this->sibling)->assertAccepted();
        // The website gets the plan of Sibling, with its limits and its PHP extensions.
        $this->assertSame(['SetDatabaseServer', 'SetRuntime', 'SetLimits', 'SetSftp'], array_column($response->json('jobs'), 'action'));
        $website = $this->website->fresh();
        $this->assertSame([$this->sibling->id, $this->sibling->plan_id, []], [$website->customer_id, $website->plan_id, $website->extensions]);
        $this->assertSame([], self::job(AgentAction::SetRuntime)->payload['website']['extensions']);
        $this->assertSame(1, self::job(AgentAction::SetLimits)->payload['limits']['vcpus']);
        // The database server cannot keep the plan of Middle either.
        $this->assertSame($this->sibling->plan_id, $this->databaseServer->fresh()->plan_id);
    }

    public function test_an_administrator_cannot_give_a_plan_of_a_reseller_outside_its_customers(): void
    {
        $this->actingWith($this->user());
        $middlePlan = $this->plan(['name' => 'Middle shop', 'reseller_id' => $this->middle->id]);

        $this->transfer($this->stranger, ['planId' => $middlePlan->id])->assertJsonValidationErrors(['planId' => 'Middle made the Middle shop plan. Only the customers of Middle can have it.']);
        $this->assertSame($this->bottom->id, $this->website->fresh()->customer_id);
    }

    public function test_the_panel_refuses_a_transfer_that_it_cannot_complete(): void
    {
        $this->actingWith($this->user());
        $this->transfer($this->bottom)->assertJsonValidationErrors(['customerId' => 'The website shop.example is a website of Bottom. Select a different customer.']);
        $this->stranger->update(['suspended' => true]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId' => 'The customer Stranger is suspended. Lift the suspension, or select a different customer.']);
        $this->stranger->update(['suspended' => false]);

        // A staging copy and a preview go with their website.
        $copy = $this->website($this->bottom, $this->web, $this->website->image, 'staging.shop.example', ['staging_of' => $this->website->id]);
        $this->postJson("/api/v1/websites/{$copy->id}/transfer", ['customerId' => $this->stranger->id])
            ->assertJsonValidationErrors(['website' => 'This website is a staging copy of shop.example. Transfer that website: its staging copies go with it.']);
        $preview = $this->website($this->bottom, $this->web, $this->website->image, 'pr-3.shop.example');
        Preview::create(['website_id' => $this->website->id, 'preview_website_id' => $preview->id, 'number' => 3, 'branch' => 'x']);
        $this->postJson("/api/v1/websites/{$preview->id}/transfer", ['customerId' => $this->stranger->id])
            ->assertJsonValidationErrors(['website' => 'This website is a preview of a pull request of shop.example. Transfer that website: its previews go with it.']);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        // The website has an open job.
        $job = app(JobDispatcher::class)->dispatch($this->web, AgentAction::SetLimits, ['websiteId' => $this->website->id], 'Apply resource limits', $this->website);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'A change of this website, of its database servers, of its mail or of its DNS zones is in progress. Wait until it is complete.']);
        $job->update(['state' => JobState::Succeeded->value]);

        // The agent of the server cannot do a transfer.
        $this->web->update(['agent_features' => []]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The agent on the server web-1 cannot transfer websites to a different customer. Update the agent of the server, then try again.']);
        $this->web->update(['agent_features' => ['transfers']]);

        // A different website uses the database server.
        $blog = $this->website($this->bottom, $this->web, $this->website->image, 'blog.example');
        $shared = Database::create(['website_id' => $blog->id, 'engine' => 'mariadb', 'name' => $blog->unix_user.'_blog', 'database_server_id' => $this->databaseServer->id]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The database server shop-db also has databases of the website blog.example. A database server goes with the website only when no other website uses it. Move or remove those databases first.']);
        $shared->delete();

        // The DNS zone is at a DNS account of the old customer.
        $plugin = Plugin::create(['slug' => 'dns-cloudflare', 'name' => 'Cloudflare DNS', 'version' => '1.0.0', 'publisher' => 'Example Ltd', 'enabled' => true,
            'manifest' => json_encode(['schema' => 1, 'scopes' => [], 'dnsProviders' => [['id' => 'cloudflare', 'name' => 'Cloudflare', 'path' => '/dns/cloudflare', 'types' => ['TXT'], 'credentials' => []]]]),
            'base_url' => 'https://dns.example.net', 'webhook_secret' => 'whsec_test']);
        $account = DnsAccount::create(['customer_id' => $this->bottom->id, 'plugin_id' => $plugin->id, 'provider' => 'cloudflare', 'name' => 'Our Cloudflare', 'credentials' => []]);
        DnsZone::query()->update(['dns_account_id' => $account->id]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The DNS zone shop.example is at the DNS account Our Cloudflare (Cloudflare) of the old customer. A DNS account stays with its customer. Move the zone to the DNS servers of the panel first.']);

        $this->assertSame($this->bottom->id, $this->website->fresh()->customer_id);
        $this->assertFalse(AuditEntry::where('action', 'Transferred website')->exists());
    }

    public function test_the_transfer_must_fit_in_the_plans_of_the_new_customer_and_of_its_resellers(): void
    {
        $this->actingWith($this->user());
        $plan = $this->stranger->plan;
        $this->website($this->stranger, $this->web, $this->website->image, 'other.example');

        $plan->update(['websites' => 1]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId' => 'The Stranger plan of Stranger allows 1 website. Stranger has 1, and the transfer adds 1.']);
        $plan->update(['websites' => 10, 'database_servers' => 0]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId' => 'The Stranger plan of Stranger allows 0 database servers. Stranger has 0, and the transfer adds 1.']);
        $plan->update(['database_servers' => 3, 'mailboxes' => 0]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId' => 'The Stranger plan of Stranger allows 0 mailboxes. Stranger has 0, and the transfer adds 1.']);
        $plan->update(['mailboxes' => 10, 'mail_storage_bytes' => 512 * 1024 ** 2]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId' => 'The Stranger plan of Stranger allows 512 MB of mail storage. Stranger has 0 MB, and the transfer adds 1 GB.']);
        $plan->update(['mail_storage_bytes' => 10 * 1024 ** 3, 'dns_zones' => 0]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId' => 'The Stranger plan of Stranger allows 0 DNS zones. Stranger has 0, and the transfer adds 1.']);

        // Top has 2 websites in total: shop.example of Bottom and a website of Sibling. A website
        // from a customer outside Top does not fit.
        $this->top->plan->update(['websites' => 2]);
        $this->website($this->sibling, $this->web, $this->website->image, 'sibling.example');
        $outside = $this->website($this->stranger, $this->web, $this->website->image, 'outside.example');
        $this->postJson("/api/v1/websites/{$outside->id}/transfer", ['customerId' => $this->sibling->id])
            ->assertJsonValidationErrors(['customerId' => 'The Top plan of the reseller Top allows 2 websites in total, for the reseller and its customers. They have 2, and the transfer adds 1.']);
        // A website from below Top does not change the use of Top.
        $this->transfer($this->sibling)->assertAccepted();
    }

    public function test_the_plans_must_include_the_features_that_go_with_the_website(): void
    {
        $this->actingWith($this->user());
        $this->website->wordpress()->create(['status' => WordPressSite::READY, 'database_id' => Database::sole()->id, 'version' => '6.8.1', 'core_minor' => '6.8.3', 'plugins' => [], 'themes' => []]);

        // The switches of a website use the plan of the website, and the plans of the resellers.
        $noWordPress = $this->plan(['name' => 'Basic', 'features' => ['wordpress' => false]]);
        $this->transfer($this->stranger, ['planId' => $noWordPress->id])
            ->assertJsonValidationErrors(['planId' => 'The website shop.example uses WordPress. The Basic plan does not include WordPress. Ask your provider for a different plan.']);
        $this->top->plan->update(['features' => ['wordpress' => false]]);
        $this->transfer($this->sibling)->assertJsonValidationErrors(['planId' => 'The website shop.example uses WordPress. The plan of the reseller does not include WordPress. Ask your provider.']);

        // The mail of a customer uses the plan of the customer.
        $this->stranger->plan->update(['features' => ['email' => false]]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId']);
        $this->assertStringStartsWith('The website has mail domains that go with it. The Stranger plan does not include', $this->transfer($this->stranger)->json('errors.customerId.0'));
    }

    public function test_a_token_needs_the_scopes_of_the_areas_that_go_with_the_website(): void
    {
        $this->actingWith($this->user(), ['websites:write', 'databases:write', 'dns:write']);
        $this->transfer($this->stranger)->assertForbidden()->assertJsonPath('message', 'This transfer moves mail domains. It needs a token with the scope mail:write.');
        $this->actingWith($this->user(), ['websites:write', 'databases:write', 'dns:write', 'mail:write']);
        $this->transfer($this->stranger)->assertAccepted();
    }

    public function test_a_plugin_can_refuse_a_transfer_and_gets_the_event(): void
    {
        $this->app->instance(Outbound::class, new class extends Outbound
        {
            public function addresses(string $host): array
            {
                return ['203.0.113.50'];
            }
        });
        Plugin::create(['slug' => 'billing', 'name' => 'Billing', 'version' => '1.0.0', 'publisher' => 'Example Ltd', 'enabled' => true,
            'base_url' => 'https://billing.example.net', 'webhook_secret' => 'whsec_test',
            'manifest' => json_encode(['schema' => 1, 'scopes' => ['websites:read'], 'events' => ['website.transferred'], 'webhook' => '/events',
                'hooks' => [['event' => 'website.transferring', 'path' => '/hooks/before', 'onError' => 'allow']]])]);
        $admin = $this->actingWith($this->user());
        $answer = ['allow' => false, 'message' => 'The website has an open invoice.'];
        Http::fake(function () use (&$answer) {
            return Http::response($answer);
        });

        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId' => 'The plugin Billing refused this change: The website has an open invoice.']);
        $this->assertSame($this->bottom->id, $this->website->fresh()->customer_id);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://billing.example.net/hooks/before'
            && $r['data'] === ['id' => $this->website->id, 'name' => 'shop.example', 'fromCustomerId' => $this->bottom->id, 'toCustomerId' => $this->stranger->id, 'planId' => $this->bottom->plan_id]
            && $r['user']['id'] === $admin->id);
        $this->assertFalse(AgentJob::where('action', AgentAction::SetRuntime->value)->where('state', JobState::Queued->value)->exists());

        $answer = ['allow' => true];
        $this->transfer($this->stranger)->assertAccepted();
        $delivery = PluginDelivery::where('event', 'website.transferred')->sole();
        $this->assertSame(['id' => $this->website->id, 'name' => 'shop.example', 'fromCustomerId' => $this->bottom->id, 'toCustomerId' => $this->stranger->id,
            'planId' => $this->bottom->plan_id, 'pluginId' => null], $delivery->payload['data']);
    }

    public function test_a_failed_job_leaves_the_website_with_the_new_customer(): void
    {
        $this->actingWith($this->user());
        $this->transfer($this->stranger)->assertAccepted();

        app(JobOutcome::class)->finish(self::job(AgentAction::SetDatabaseServer), JobState::Failed, 'the port 3306 is in use', []);
        app(JobOutcome::class)->finish(self::job(AgentAction::SetRuntime), JobState::Failed, 'the container did not start', []);
        $website = $this->website->fresh();
        $this->assertSame([$this->stranger->id, $this->website->image_id], [$website->customer_id, $website->image_id]);
        $this->assertSame([$this->stranger->id, 3306], [$this->databaseServer->fresh()->customer_id, $this->databaseServer->fresh()->port]);
        // The new customer sees the jobs and their errors.
        $this->actingWith($this->user(Role::Owner, $this->stranger));
        $this->getJson("/api/v1/jobs/{$this->job(AgentAction::SetRuntime)->id}")->assertOk()->assertJsonPath('data.state', 'failed');
    }

    public function test_the_staging_copies_and_the_previews_go_with_the_website(): void
    {
        $this->actingWith($this->user());
        $copy = $this->website($this->bottom, $this->web, $this->website->image, 'staging.shop.example', ['staging_of' => $this->website->id]);
        $preview = $this->website($this->bottom, $this->web, $this->website->image, 'pr-3.shop.example');
        Preview::create(['website_id' => $this->website->id, 'preview_website_id' => $preview->id, 'number' => 3, 'branch' => 'x']);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        $this->transfer($this->stranger)->assertAccepted()->assertJsonPath('moved.websites', ['shop.example', 'pr-3.shop.example', 'staging.shop.example']);
        $this->assertSame([$this->stranger->id], Website::whereIn('id', [$copy->id, $preview->id])->pluck('customer_id')->unique()->values()->all());
        $this->assertSame(3, AgentJob::where('action', AgentAction::SetRuntime->value)->where('state', JobState::Queued->value)->count());
    }
}
