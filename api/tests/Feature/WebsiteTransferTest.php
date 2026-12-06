<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Enums\WebsiteStatus;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DnsAccount;
use App\Models\DnsRecord;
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
use App\Services\EdgePages;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\Plugins\Outbound;
use App\Services\WebsiteAccess;
use App\Services\WebsiteEdge;
use App\Services\WebsiteTransfer;
use App\Services\WordPress;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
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
        NetworkMember::create(['network_id' => $office->id, 'database_server_id' => $this->databaseServer->id]);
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
        $this->assertSame([Network::where(['customer_id' => $this->stranger->id, 'is_default' => true])->value('id')],
            NetworkMember::where('database_server_id', $this->databaseServer->id)->pluck('network_id')->all());
        $this->assertNotNull(UsageAlert::sole()->resolved_at);
        // Each customer sees the transfer in its audit log. Bottom and Stranger do not know each other.
        $targets = AuditEntry::where('action', 'Transferred website')->pluck('target', 'customer_id')->all();
        $this->assertEqualsCanonicalizing([$this->bottom->id => 'shop.example from Bottom to a different account', $this->stranger->id => 'shop.example from a different account to Stranger'], $targets);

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

    public function test_a_database_server_does_not_get_a_port_or_a_name_that_the_new_customer_uses_already(): void
    {
        $this->actingWith($this->user());
        // A database server of Stranger moves to web-1, and its job of the move has port 3306.
        $other = $this->server(['name' => 'web-2', 'agent_features' => ['transfers']]);
        $moving = DatabaseServer::create(['customer_id' => $this->stranger->id, 'server_id' => $other->id, 'moving_to_server_id' => $this->web->id, 'plan_id' => $this->stranger->plan_id,
            'engine' => 'mariadb', 'name' => 'mariadb-1', 'port' => 3306, 'status' => DatabaseServer::MOVING, 'limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 5 * 1024 ** 3]]);
        AgentJob::create(['server_id' => $this->web->id, 'database_server_id' => $moving->id, 'customer_id' => $this->stranger->id, 'action' => AgentAction::ReceiveDatabaseServer,
            'title' => 'Receive database server mariadb-1', 'payload' => ['databaseServer' => ['port' => 3306]], 'steps' => [], 'step' => 0, 'state' => JobState::Queued]);
        // A website of Stranger has the network name shop-db.
        $this->website($this->stranger, $this->web, $this->website->image, 'db.example', ['unix_user' => 'shop_db']);

        $this->transfer($this->stranger)->assertAccepted()
            ->assertJsonPath('moved.databaseServers.0.name', 'mariadb-2')
            ->assertJsonPath('moved.databaseServers.0.port', 3307);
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

        // Top controls the two customers. Its own account is not below it.
        $this->actingWith($this->user(Role::Reseller, $this->top));
        $this->transfer($this->top)->assertForbidden()->assertJsonPath('message', 'A reseller can transfer a website only between the customers below it.');
        $own = $this->website($this->top, $this->web, $this->website->image, 'top.example');
        $this->postJson("/api/v1/websites/{$own->id}/transfer", ['customerId' => $this->sibling->id])->assertForbidden();
        // Top gives only the plans that it can give.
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

        // A mailbox that goes and an alias that stays, or the opposite.
        $staying = MailDomain::create(['customer_id' => $this->bottom->id, 'server_id' => $this->web->id, 'name' => 'bottom.example', 'status' => MailDomain::ACTIVE, 'records' => []]);
        Mailbox::create(['customer_id' => $this->bottom->id, 'mail_domain_id' => $staying->id, 'local_part' => 'boss', 'quota_bytes' => 1024 ** 2, 'status' => 'active']);
        $alias = MailAlias::create(['customer_id' => $this->bottom->id, 'mail_domain_id' => $staying->id, 'local_part' => 'orders', 'kind' => 'alias', 'destinations' => ['info@shop.example'], 'status' => 'active']);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The alias orders@bottom.example sends to the mailbox info@shop.example. Only one of them goes with the website, and an alias and its mailbox have the same customer. Change or remove the alias first.']);
        $alias->delete();
        $alias = MailAlias::create(['customer_id' => $this->bottom->id, 'mail_domain_id' => MailDomain::where('name', 'shop.example')->value('id'), 'local_part' => 'ceo', 'kind' => 'alias', 'destinations' => ['boss@bottom.example'], 'status' => 'active']);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The alias ceo@shop.example sends to the mailbox boss@bottom.example. Only one of them goes with the website, and an alias and its mailbox have the same customer. Change or remove the alias first.']);
        $alias->delete();
        // A forwarder can send to each address.
        MailAlias::create(['customer_id' => $this->bottom->id, 'mail_domain_id' => $staying->id, 'local_part' => 'all', 'kind' => 'forwarder', 'destinations' => ['info@shop.example'], 'status' => 'active']);

        // A backup or a restore of a mailbox that goes with the website.
        $restore = app(JobDispatcher::class)->dispatch($this->web, AgentAction::RestoreMailbox, ['mailboxId' => Mailbox::where('local_part', 'info')->value('id')], 'Restore mailbox info@shop.example', customerId: $this->bottom->id);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'A backup or a restore of the mailbox info@shop.example is in progress. Wait until it is complete.']);
        $restore->update(['state' => JobState::Succeeded->value]);

        // The new customer has its mail domains on a different server.
        $mail = $this->server(['name' => 'mail-2', 'roles' => ['email']]);
        $theirs = MailDomain::create(['customer_id' => $this->stranger->id, 'server_id' => $mail->id, 'name' => 'stranger.example', 'status' => MailDomain::ACTIVE, 'records' => []]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId' => 'The customer Stranger has its mail domains on the server mail-2, and the mail domain shop.example is on a different server. A customer has all its mail domains on one server.']);
        $theirs->delete();

        // The DNS zone sends zone transfers to secondary DNS servers of the old customer.
        DnsZone::query()->update(['transfer_addresses' => json_encode(['198.51.100.7'])]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The DNS zone shop.example sends zone transfers to secondary DNS servers of the old customer. Stop the zone transfers of the zone first. The new customer can set them up again.']);
        DnsZone::query()->update(['transfer_addresses' => null]);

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
            ->assertJsonValidationErrors(['planId' => 'The website shop.example uses WordPress. The Basic plan does not include WordPress. Select a different plan.']);
        $this->top->plan->update(['features' => ['wordpress' => false]]);
        $this->transfer($this->sibling)->assertJsonValidationErrors(['planId' => 'The website shop.example uses WordPress. The plan of Top does not include WordPress.']);

        // The mail of a customer uses the plan of the customer.
        $this->stranger->plan->update(['features' => ['email' => false]]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId']);
        $this->assertStringStartsWith('The website has mail domains that go with it. The Stranger plan does not include', $this->transfer($this->stranger)->json('errors.customerId.0'));
    }

    public function test_a_website_with_a_container_image_of_the_old_customer_stays(): void
    {
        $this->actingWith($this->user());
        $image = $this->image(['name' => 'Shop app', 'family' => 'custom', 'custom' => true, 'customer_id' => $this->bottom->id,
            'reference' => 'registry.example/bottom/shop', 'tag' => '1.0', 'registry_username' => 'bottom', 'registry_password' => 'secret']);
        $copy = $this->website($this->bottom, $this->web, $this->website->image, 'staging.shop.example', ['staging_of' => $this->website->id, 'image_id' => $image->id]);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        // The image and its sign-in to the registry stay with Bottom.
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The website staging.shop.example runs the container image Shop app of Bottom. A container image stays with its customer. Change the runtime of the website to an image of the panel first.']);
        $this->assertSame([$this->bottom->id, $this->bottom->id], [$this->website->fresh()->customer_id, $copy->fresh()->customer_id]);
    }

    public function test_a_stopped_website_gets_the_page_of_the_new_customer(): void
    {
        $this->actingWith($this->user());
        $this->website->update(['status' => WebsiteStatus::Stopped]);
        $this->assertStringContainsString('<header>Middle</header>', EdgePages::stoppedPage($this->website->fresh('customer')));

        $response = $this->transfer($this->stranger)->assertAccepted();
        // SetRuntime does not change the page of a stopped website in the edge proxy.
        $this->assertSame(['SetDatabaseServer', 'SetRuntime', 'SetSftp', 'SetWebsiteEdge'], array_column($response->json('jobs'), 'action'));
        $page = WebsiteEdge::forJob(self::job(AgentAction::SetWebsiteEdge))['edge']['stoppedPage'];
        $this->assertStringNotContainsString('Middle', $page);
    }

    public function test_a_panel_only_website_gets_a_new_access_key(): void
    {
        $this->actingWith($this->user());
        $this->website->update(['edge' => ['access' => WebsiteAccess::change($this->website, true)]]);
        $old = WebsiteAccess::forAgent($this->website->fresh())['key'];

        $this->transfer($this->stranger)->assertAccepted();
        // The cookies of the users of the old customer are not valid with the new key.
        $website = $this->website->fresh();
        $this->assertTrue(WebsiteAccess::of($website)['panelOnly']);
        $this->assertNotSame($old, WebsiteAccess::forAgent($website)['key']);
    }

    public function test_a_team_member_of_the_old_customer_does_not_get_the_website_again(): void
    {
        $member = $this->user(Role::Owner, $this->bottom);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$this->website->id]);
        $this->actingWith($this->user());

        // The website goes to Stranger, and then back to Bottom.
        $this->transfer($this->stranger)->assertAccepted();
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $this->transfer($this->bottom)->assertAccepted();
        $this->assertSame([], $member->websites()->pluck('websites.id')->all());
        $this->actingWith($member);
        $this->getJson("/api/v1/websites/{$this->website->id}")->assertNotFound();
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

    public function test_a_mail_domain_or_a_zone_of_a_different_website_stays(): void
    {
        $this->actingWith($this->user());
        // The website blog.shop.example of Bottom has its own mail domain, and its records are
        // in the zone shop.example.
        $blog = $this->website($this->bottom, $this->web, $this->website->image, 'blog.shop.example');
        $mail = MailDomain::create(['customer_id' => $this->bottom->id, 'server_id' => $this->web->id, 'name' => 'blog.shop.example', 'status' => MailDomain::ACTIVE, 'records' => []]);
        Mailbox::create(['customer_id' => $this->bottom->id, 'mail_domain_id' => $mail->id, 'local_part' => 'editor', 'quota_bytes' => 1024 ** 2, 'status' => 'active']);

        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The mail domain blog.shop.example has the name of the website blog.shop.example, and that website does not go with this website. Transfer that website first, or remove its domain.']);
        $mail->mailboxes()->delete();
        $mail->delete();
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The DNS zone shop.example also has the names of the website blog.shop.example. A DNS zone goes with the website only when no other website has a name in it. Transfer that website first, or remove its domain.']);
        // The new customer can have the zone when it has the two websites.
        $blog->update(['customer_id' => $this->stranger->id]);
        $this->transfer($this->stranger)->assertAccepted()->assertJsonPath('moved.dnsZones', ['shop.example']);
    }

    public function test_the_records_of_the_website_in_a_zone_that_stays_become_records_of_the_old_customer(): void
    {
        $this->actingWith($this->user());
        $this->website->domains()->create(['name' => 'app.parent.example', 'kind' => 'alias', 'verification_token' => 'cf-test', 'verified_at' => now()]);
        $parent = DnsZone::create(['customer_id' => $this->bottom->id, 'name' => 'parent.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        $record = DnsRecord::create(['dns_zone_id' => $parent->id, 'name' => 'app', 'type' => 'A', 'ttl' => 300, 'value' => '203.0.113.10', 'managed' => DnsRecord::WEBSITE]);

        $this->transfer($this->stranger)->assertAccepted()->assertJsonPath('moved.dnsZones', ['shop.example']);
        // The record stays, so the name continues to work. The panel does not change it again.
        $this->assertSame([$this->bottom->id, null, '203.0.113.10'], [$parent->fresh()->customer_id, $record->fresh()->managed, $record->fresh()->value]);
    }

    public function test_a_failed_job_gives_back_the_limits_that_the_agent_kept(): void
    {
        $this->actingWith($this->user());
        $middlePlan = $this->plan(['name' => 'Middle shop', 'reseller_id' => $this->middle->id]);
        $this->databaseServer->update(['plan_id' => $middlePlan->id]);
        // Stranger cannot have the plan of Middle. The database server gets the plan of the website.
        $this->bottom->plan->update(['database_limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 2 * 1024 ** 3]]);
        $this->transfer($this->stranger)->assertAccepted();
        $job = self::job(AgentAction::SetDatabaseServer);
        $this->assertSame(['limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 5 * 1024 ** 3]], $job->payload['previous']);

        // The data does not fit on the smaller disk. The agent keeps the old limits.
        app(JobOutcome::class)->finish($job, JobState::Failed, 'the data does not fit on the smaller disk', []);
        $server = $this->databaseServer->fresh();
        $this->assertSame([5 * 1024 ** 3, $this->bottom->plan_id, $this->stranger->id], [$server->limits['diskBytes'], $server->plan_id, $server->customer_id]);
    }

    public function test_the_next_job_sends_a_failed_step_of_the_transfer_again(): void
    {
        $this->actingWith($this->user());
        $this->transfer($this->stranger)->assertAccepted();
        app(JobOutcome::class)->finish(self::job(AgentAction::SetDatabaseServer), JobState::Failed, 'the database server of the customer has the port 3306', []);
        app(JobOutcome::class)->finish(self::job(AgentAction::SetRuntime), JobState::Failed, 'the disk is full', []);
        AgentJob::where('state', JobState::Queued->value)->update(['state' => JobState::Succeeded->value]);
        $jobs = app(JobDispatcher::class);
        $server = $this->databaseServer->fresh();
        $website = $this->website->fresh();

        // The next change of the database server and of the runtime gives them to the new
        // customer on the server again.
        $again = $jobs->dispatch($this->web, AgentAction::SetDatabaseServer, ['databaseServer' => $server->forAgent()], 'Stop database server', databaseServer: $server);
        $runtime = $jobs->dispatch($this->web, AgentAction::SetRuntime, JobDispatcher::websitePayload($website), 'Apply environment variables', $website);
        $this->assertSame([true, true], [$again->payload['transfer'] ?? false, $runtime->payload['transfer'] ?? false]);
        // A job that succeeds completes the transfer. The jobs after it do not send the step.
        app(JobOutcome::class)->finish($again, JobState::Succeeded, null, []);
        app(JobOutcome::class)->finish($runtime, JobState::Succeeded, null, []);
        $this->assertArrayNotHasKey('transfer', $jobs->dispatch($this->web, AgentAction::SetDatabaseServer, ['databaseServer' => $server->forAgent()], 'Start database server', databaseServer: $server)->payload);
        $this->assertArrayNotHasKey('transfer', $jobs->dispatch($this->web, AgentAction::SetRuntime, JobDispatcher::websitePayload($website), 'Apply environment variables', $website)->payload);
    }

    public function test_a_transfer_or_a_change_with_a_website_that_went_to_a_different_customer_stops(): void
    {
        $this->actingWith($this->user());
        // Two requests read the website before the first transfer.
        $stale = Website::with('customer')->findOrFail($this->website->id);
        $this->transfer($this->stranger)->assertAccepted();
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        foreach ([
            fn () => app(WebsiteTransfer::class)->run($this->user(), $stale, $this->sibling, null),
            fn () => WebsiteTransfer::lockCustomerOf($stale),
        ] as $request) {
            try {
                DB::transaction($request);
                $this->fail('The request did not stop.');
            } catch (ValidationException $e) {
                $this->assertSame(['website' => ['The website went to a different customer. Reload the page and try again.']], $e->errors());
            }
        }
        $this->assertSame($this->stranger->id, $this->website->fresh()->customer_id);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function requestsOfTheOldCustomer(): array
    {
        return [
            'a terminal' => ['terminal-sessions', ['cols' => 80, 'rows' => 24], 'website'],
            'a command' => ['commands', ['command' => 'ls'], 'website'],
            'a WP-CLI command' => ['wordpress/cli', ['args' => ['plugin', 'list']], 'website'],
            'a database user' => ['database-users', ['engine' => 'mariadb', 'name' => 'app'], 'name'],
        ];
    }

    /**
     * A request of the old customer reads the website, and a transfer completes before the
     * request locks the website. The request must not continue with the old customer.
     *
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('requestsOfTheOldCustomer')]
    public function test_a_request_that_read_the_website_before_a_transfer_stops(string $path, array $body, string $field): void
    {
        // A database server of Bottom that stays with Bottom.
        $other = DatabaseServer::create(['customer_id' => $this->bottom->id, 'server_id' => $this->web->id, 'plan_id' => $this->bottom->plan_id, 'engine' => 'mariadb',
            'name' => 'other-db', 'port' => 3307, 'status' => DatabaseServer::RUNNING, 'limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 5 * 1024 ** 3]]);
        $body += $path === 'database-users' ? ['databaseServerId' => $other->id] : [];
        $this->web->update(['agent_features' => ['transfers', WordPress::FEATURE]]);
        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $transferred = false;
        Website::retrieved(function (Website $read) use (&$transferred) {
            if (! $transferred && $read->id === $this->website->id) {
                $transferred = true;
                app(WebsiteTransfer::class)->run(Website::findOrFail($read->id), $this->stranger, null);
            }
        });

        $this->postJson("/api/v1/websites/{$this->website->id}/{$path}", $body)
            ->assertJsonValidationErrors([$field => 'The website went to a different customer. Reload the page and try again.']);
        $this->assertTrue($transferred);
        $this->assertSame($this->stranger->id, $this->website->fresh()->customer_id);
        $this->assertFalse(AgentJob::where('customer_id', $this->bottom->id)->whereIn('action', [AgentAction::OpenTerminal->value, AgentAction::RunCommand->value, AgentAction::RunWpCli->value, AgentAction::SetDatabaseUser->value])->exists());
    }
}
