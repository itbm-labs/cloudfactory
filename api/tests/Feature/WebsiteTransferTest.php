<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Enums\WebsiteStatus;
use App\Models\AccountExport;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DeletedMailbox;
use App\Models\DeletedWebsite;
use App\Models\DnsAccount;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\GitSource;
use App\Models\LogForwarder;
use App\Models\MailAlias;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\MailSenderRule;
use App\Models\Network;
use App\Models\NetworkMember;
use App\Models\Plan;
use App\Models\Plugin;
use App\Models\PluginDelivery;
use App\Models\Preview;
use App\Models\Project;
use App\Models\Release;
use App\Models\SecretAccount;
use App\Models\SecretRef;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Snapshot;
use App\Models\StackMember;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Models\StorageKey;
use App\Models\TerminalSession;
use App\Models\UsageAlert;
use App\Models\Website;
use App\Models\WebsiteApp;
use App\Models\WordPressSite;
use App\Services\EdgePages;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\Mail;
use App\Services\Plugins\Outbound;
use App\Services\Projects\Variables;
use App\Services\WebsiteAccess;
use App\Services\WebsiteEdge;
use App\Services\WebsiteRebuild;
use App\Services\WebsiteTransfer;
use App\Services\WordPress;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GitHub;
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
    use GitHub;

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

    public function test_the_websites_with_an_app_must_fit_in_the_plans_of_the_new_customer_and_of_its_resellers(): void
    {
        $this->actingWith($this->user());
        $app = fn (Website $website) => WebsiteApp::create(['website_id' => $website->id, 'slug' => 'joomla', 'name' => 'Joomla', 'pack_version' => '1.0.0', 'app_version' => '6.2.1',
            'manifest_sha256' => str_repeat('0', 64), 'runtime' => 'frankenphp', 'engine' => 'mariadb', 'status' => WebsiteApp::READY, 'cron' => [], 'backup' => [], 'restore' => [],
            'secrets' => ['secret' => '', 'named' => []]]);
        $app($this->website);

        // The default plan allows no website with an app.
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId' => 'The Stranger plan of Stranger allows 0 websites with an app. Stranger has 0, and the transfer adds 1.']);
        // A website from outside Top counts against the plan of Top.
        $outside = $this->website($this->stranger, $this->web, $this->website->image, 'outside.example');
        $app($outside);
        $this->sibling->plan->update(['features' => ['apps' => 5]]);
        $this->postJson("/api/v1/websites/{$outside->id}/transfer", ['customerId' => $this->sibling->id])
            ->assertJsonValidationErrors(['customerId' => 'The Top plan of the reseller Top allows 0 websites with an app in total, for the reseller and its customers. They have 1, and the transfer adds 1.']);
        $this->stranger->plan->update(['features' => ['apps' => 2]]);
        $this->transfer($this->stranger)->assertAccepted();
    }

    public function test_a_website_with_visitor_statistics_needs_them_in_the_new_plans(): void
    {
        $this->actingWith($this->user());
        $this->website->update(['visitor_stats' => true]);
        $basic = $this->plan(['name' => 'Basic', 'features' => ['visitor_stats' => false]]);

        $this->transfer($this->stranger, ['planId' => $basic->id])->assertJsonValidationErrors(['planId']);
        $this->assertStringStartsWith('The website shop.example has visitor statistics on. The Basic plan does not include', $this->transfer($this->stranger, ['planId' => $basic->id])->json('errors.planId.0'));
        $this->assertSame($this->bottom->id, $this->website->fresh()->customer_id);
    }

    public function test_the_website_and_its_database_servers_leave_the_project_of_the_old_customer(): void
    {
        $this->actingWith($this->user());
        $project = Project::create(['customer_id' => $this->bottom->id, 'name' => 'Shop', 'environment' => ['STRIPE_SECRET' => 'sk_live_bottom']]);
        $production = $project->environments()->create(['name' => 'production', 'environment' => ['APP_ENV' => 'production']]);
        $staging = $project->environments()->create(['name' => 'staging']);
        $vault = $this->vault();
        SecretRef::create(['secret_account_id' => $vault->id, 'project_id' => $project->id, 'name' => 'MAIL_PASSWORD', 'path' => 'shop', 'key' => 'mail']);
        $this->website->update(['project_environment_id' => $production->id, 'environment' => ['APP_NAME' => 'Shop']]);
        $copy = $this->website($this->bottom, $this->web, $this->website->image, 'staging.shop.example', ['staging_of' => $this->website->id, 'project_environment_id' => $staging->id]);
        $this->databaseServer->forceFill(['project_environment_id' => $production->id])->save();
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $this->assertArrayHasKey('STRIPE_SECRET', Variables::forWebsite($this->website->fresh()));

        $this->transfer($this->stranger)->assertAccepted();
        // The new customer does not get the shared variables or the secret references of the project.
        $this->assertSame([null, null, null], [$this->website->fresh()->project_environment_id, $copy->fresh()->project_environment_id, $this->databaseServer->fresh()->project_environment_id]);
        $this->assertSame(['APP_NAME' => 'Shop'], Variables::forWebsite($this->website->fresh()));
        $this->assertSame(['APP_NAME' => 'Shop'], Variables::forAgent($this->website->fresh()));
        // The old customer does not see the websites and the database server in its project.
        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $this->getJson("/api/v1/projects/{$project->id}")->assertOk()
            ->assertJsonPath('environments.0.websites', [])->assertJsonPath('environments.0.databaseServers', [])->assertJsonPath('environments.1.websites', []);
        // The new customer does not see the project of the old customer.
        $this->actingWith($this->user(Role::Owner, $this->stranger));
        $this->getJson("/api/v1/websites/{$this->website->id}")->assertOk()->assertJsonPath('data.project', null);
    }

    public function test_the_website_and_its_database_servers_leave_the_stack_of_the_old_customer(): void
    {
        $this->actingWith($this->user());
        $project = Project::create(['customer_id' => $this->bottom->id, 'name' => 'Shop']);
        StackMember::create(['project_id' => $project->id, 'type' => StackMember::WEBSITE, 'name' => 'shop', 'website_id' => $this->website->id]);
        StackMember::create(['project_id' => $project->id, 'type' => StackMember::DATABASE_SERVER, 'name' => 'db', 'database_server_id' => $this->databaseServer->id]);
        $worker = $this->website($this->bottom, $this->web, $this->website->image, 'worker.example');
        StackMember::create(['project_id' => $project->id, 'type' => StackMember::WEBSITE, 'name' => 'worker', 'website_id' => $worker->id]);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        $this->transfer($this->stranger)->assertAccepted();
        // An apply of the stack by the old customer cannot change or remove what went.
        $this->assertSame(['worker'], StackMember::where('project_id', $project->id)->pluck('name')->all());
        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $state = $this->getJson("/api/v1/projects/{$project->id}/stack")->assertOk()->getContent();
        $this->assertStringNotContainsString($this->website->id, $state);
        $this->assertStringNotContainsString($this->databaseServer->id, $state);
    }

    public function test_a_database_server_that_a_website_which_stays_uses_by_its_host_stays(): void
    {
        $this->actingWith($this->user());
        // A worker of a stack connects to the database server with ${db.host}. The worker has no
        // database row, only the host in a variable.
        $worker = $this->website($this->bottom, $this->web, $this->website->image, 'worker.example', ['environment' => ['DB_HOST' => 'shop-db.internal', 'DB_PORT' => '3306']]);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $message = 'The variable DB_HOST of the website worker.example has the host shop-db.internal of the database server shop-db. A database server goes with the website only when no other website uses it. Change the variable, or transfer that website first.';
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => $message]);

        // A shared variable of the project of the worker counts too.
        $project = Project::create(['customer_id' => $this->bottom->id, 'name' => 'Shop', 'environment' => ['DB_HOST' => 'shop-db.internal']]);
        $worker->update(['environment' => ['DB_URL' => 'mysql://app@shop-db.internal.example.com/app'], 'project_environment_id' => $project->environments()->create(['name' => 'production'])->id]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => $message]);

        $project->update(['environment' => []]);

        // On the same server, a website also connects with the host of the engine and the port
        // of the database server. Without a port, a client uses the first port of the engine.
        $engine = fn (string $variable) => "The variable {$variable} of the website worker.example has the host mariadb.internal and the port 3306 of the database server shop-db. A database server goes with the website only when no other website uses it. Change the variable, or transfer that website first.";
        foreach ([
            [['DB_HOST' => 'mariadb.internal', 'DB_PORT' => '3306'], 'DB_HOST'],
            [['DATABASE_URL' => 'mysql://app:secret@mariadb.internal:3306/app'], 'DATABASE_URL'],
            [['DB_HOST' => 'mariadb.internal'], 'DB_HOST'],
        ] as [$environment, $variable]) {
            $worker->update(['environment' => $environment]);
            $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => $engine($variable)]);
        }
        // A different port is a different database server of Bottom. A website on a different
        // server reaches its own server with the host of the engine.
        // A longer host name with the host in it is a different host.
        $worker->update(['environment' => ['DB_HOST' => 'mariadb.internal', 'DB_PORT' => '3307', 'DB_URL' => 'mysql://app@mariadb.internal:3307/app', 'API_URL' => 'https://shop-db.internal.example.com/']]);
        $elsewhere = $this->website($this->bottom, $this->server(['name' => 'web-2', 'agent_features' => ['transfers']]), $this->website->image, 'elsewhere.example', ['environment' => ['DB_HOST' => 'mariadb.internal']]);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $this->transfer($this->stranger)->assertAccepted();
        $this->assertSame($this->stranger->id, $this->databaseServer->fresh()->customer_id);
        $this->assertSame($this->bottom->id, $elsewhere->fresh()->customer_id);
    }

    public function test_a_website_that_builds_its_image_needs_own_container_images_in_the_new_plans(): void
    {
        $this->actingWith($this->user());
        $this->website->gitSource()->create(['repository' => 'git@git.example.com:bottom/shop.git', 'branch' => 'main', 'public_key' => 'ssh-ed25519 AAAAold bottom', 'private_key' => 'old-private-key',
            'build_commands' => [], 'secrets' => [], 'build_mode' => GitSource::BUILD_DOCKERFILE, 'container_port' => 8000] + GitSource::newWebhook());
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        // The website keeps its plan.
        $this->transfer($this->stranger)->assertJsonValidationErrors(['planId' => 'The website shop.example builds its image from a Dockerfile. The Bottom plan does not include own container images. Select a different plan.']);
        $this->website->plan->update(['features' => ['container_images' => true]]);
        $this->transfer($this->stranger)->assertAccepted();
    }

    public function test_a_website_with_storage_of_the_old_customer_stays(): void
    {
        $this->actingWith($this->user());
        $storage = StorageInstance::create(['customer_id' => $this->bottom->id, 'server_id' => $this->web->id, 'port' => 18000, 'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 1024 ** 3], 'status' => 'running']);
        $bucket = StorageBucket::create(['customer_id' => $this->bottom->id, 'storage_instance_id' => $storage->id, 'name' => 'shop-private', 'status' => 'active', 'website_id' => $this->website->id]);
        $key = StorageKey::create(['customer_id' => $this->bottom->id, 'storage_instance_id' => $storage->id, 'name' => 'Website shop.example', 'access_key' => 'CFAKBOTTOM0000000001', 'secret_key' => 'secret',
            'status' => StorageKey::ACTIVE, 'version' => 1, 'website_id' => $this->website->id]);

        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The website shop.example has storage in the bucket shop-private of Bottom. A bucket and its key stay with their customer. Turn off the storage of the website first.']);
        $bucket->update(['website_id' => null]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The website shop.example has storage of Bottom. A bucket and its key stay with their customer. Turn off the storage of the website first.']);
        $key->update(['website_id' => null]);
        $this->transfer($this->stranger)->assertAccepted();
    }

    public function test_the_ssh_shell_goes_off_with_the_keys_of_the_old_customer(): void
    {
        $this->actingWith($this->user());
        $this->website->update(['sftp_shell' => true]);
        $ssh = TerminalSession::create(['website_id' => $this->website->id, 'kind' => 'ssh', 'mode' => 'sftp', 'actor' => 'SSH key', 'state' => 'open', 'cols' => 80, 'rows' => 24, 'seen_at' => now()]);
        // The panel cannot close an SSH session, so the message gives the way to end it.
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'An SSH session of the website shop.example is open. Turn off the SFTP access of the website to end it, or wait until it ends.']);
        $ssh->update(['state' => 'ended']);

        $this->transfer($this->stranger)->assertAccepted();
        $job = self::job(AgentAction::SetSftp);
        $this->assertSame([false, false, []], [$job->payload['enabled'], $job->payload['shell'], $job->payload['authorizedKeys']]);
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, JobState::Succeeded, null, []);
        $this->assertSame(JobState::Succeeded, $job->fresh()->state);
        $website = $this->website->fresh();
        $this->assertSame([false, false, []], [$website->sftp_enabled, $website->sftp_shell, $website->sftp_keys]);
    }

    public function test_the_object_cache_of_wordpress_must_not_break(): void
    {
        $this->actingWith($this->user());
        $this->web->update(['database_engines' => ['mariadb', 'postgresql', 'valkey']]);
        $valkey = $this->databaseServerOf($this->website, 'valkey', ['name' => 'valkey-1', 'port' => 6379]);
        $cache = fn (Website $website) => $website->wordpress()->create(['status' => WordPressSite::READY, 'version' => '6.8.1', 'object_cache' => true,
            'object_cache_database_id' => Database::create(['website_id' => $website->id, 'engine' => 'valkey', 'name' => $website->unix_user.'_wpcache', 'database_server_id' => $valkey->id])->id]);
        $cache($this->website);
        $blog = $this->website($this->bottom, $this->web, $this->website->image, 'blog.example');
        $blogCache = $cache($blog);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        // The object caches of two websites share the Valkey database server.
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The database server valkey-1 has the object cache of WordPress on the website blog.example. A database server goes with the website only when no other website uses it. Turn off the object cache of that website, or of this website, first.']);
        $blogCache->objectCacheDatabase()->delete();
        $blogCache->update(['object_cache' => false, 'object_cache_database_id' => null]);

        // WordPress keeps the port of its object cache. Stranger uses the port 6379 on web-1.
        DatabaseServer::create(['customer_id' => $this->stranger->id, 'server_id' => $this->web->id, 'plan_id' => $this->stranger->plan_id, 'engine' => 'valkey',
            'name' => 'valkey-1', 'port' => 6379, 'status' => DatabaseServer::RUNNING, 'limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 5 * 1024 ** 3]]);
        $port = 'The customer Stranger uses the port 6379 on the server web-1, so the database server valkey-1 gets a different port. The object cache of WordPress on shop.example uses this port. Turn off the object cache of the website first. Turn it on again after the transfer.';
        $this->transfer($this->stranger)->assertJsonValidationErrors(['customerId' => $port]);
        // The check without locks finds it, so the plugins do not get the hook for a transfer
        // that cannot succeed.
        try {
            app(WebsiteTransfer::class)->prepare($this->user(), $this->website->fresh(), $this->stranger, null);
            $this->fail('The check did not refuse the new port.');
        } catch (ValidationException $e) {
            $this->assertSame(['customerId' => [$port]], $e->errors());
        }
        $this->assertSame([$this->bottom->id, 6379], [$valkey->fresh()->customer_id, $valkey->fresh()->port]);
        $this->transfer($this->sibling)->assertAccepted();
        $this->assertSame([$this->sibling->id, 6379], [$valkey->fresh()->customer_id, $valkey->fresh()->port]);
    }

    public function test_the_git_sources_get_a_new_webhook_and_a_new_deploy_key(): void
    {
        $this->actingWith($this->user());
        $source = $this->website->gitSource()->create(['repository' => 'git@git.example.com:bottom/shop.git', 'branch' => 'main', 'public_key' => 'ssh-ed25519 AAAAold bottom', 'private_key' => 'old-private-key',
            'build_commands' => [], 'secrets' => [], 'previews' => true] + GitSource::newWebhook());
        $preview = $this->website($this->bottom, $this->web, $this->website->image, 'pr-3.shop.example');
        Preview::create(['website_id' => $this->website->id, 'preview_website_id' => $preview->id, 'number' => 3, 'branch' => 'feature']);
        $copied = $preview->gitSource()->create(['repository' => 'git@git.example.com:bottom/shop.git', 'branch' => 'feature', 'public_key' => 'ssh-ed25519 AAAAold bottom', 'private_key' => 'old-private-key',
            'build_commands' => [], 'secrets' => []] + GitSource::newWebhook());
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $old = $source->webhook_token;

        $this->transfer($this->stranger)->assertAccepted();
        // The old customer has the webhook address, its secret and the deploy key in its Git host.
        $new = $source->fresh();
        $this->assertNotSame([$source->webhook_token_hash, $source->webhook_secret, $source->public_key, $source->private_key], [$new->webhook_token_hash, $new->webhook_secret, $new->public_key, $new->private_key]);
        $this->assertStringStartsWith('ssh-ed25519 ', $new->public_key);
        // The preview deploys with the deploy key of its website, but it has its own webhook.
        $this->assertSame($new->public_key, $copied->fresh()->public_key);
        $this->assertNotSame($copied->webhook_token_hash, $copied->fresh()->webhook_token_hash);
        $this->postJson("/api/v1/hooks/deploy/{$old}", [])->assertNotFound();
    }

    public function test_the_panel_refuses_a_website_that_uses_an_account_of_the_old_customer(): void
    {
        $this->actingWith($this->user());
        $copy = $this->website($this->bottom, $this->web, $this->website->image, 'staging.shop.example', ['staging_of' => $this->website->id]);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        // A GitHub account of the old customer.
        $source = $this->githubSource($this->website, $this->githubInstallation($this->githubApp(), $this->bottom));
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The website shop.example deploys from the GitHub account acme-example of Bottom. A GitHub account stays with its customer. Connect the repository with a deploy key, or disconnect it first.']);
        $source->update(['repository' => 'git@git.example.com:bottom/shop.git', 'github_installation_id' => null, 'github_repository_id' => null, 'github_repository' => null]);

        // A secret manager account of the old customer, for a build secret or for a variable.
        $vault = $this->vault();
        $build = SecretRef::create(['secret_account_id' => $vault->id, 'git_source_id' => $source->id, 'name' => 'NPM_TOKEN', 'path' => 'shop', 'key' => 'npm']);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The variable NPM_TOKEN of the build secrets of shop.example gets its value from the secret manager account Bottom Vault of Bottom. A secret manager account stays with its customer. Remove the secret references first.']);
        $build->delete();
        $variable = SecretRef::create(['secret_account_id' => $vault->id, 'website_id' => $copy->id, 'name' => 'DB_PASSWORD', 'path' => 'shop', 'key' => 'password']);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The variable DB_PASSWORD of staging.shop.example gets its value from the secret manager account Bottom Vault of Bottom. A secret manager account stays with its customer. Remove the secret references first.']);
        $variable->delete();

        // An S3 key of the old customer in a variable.
        $storage = StorageInstance::create(['customer_id' => $this->bottom->id, 'server_id' => $this->web->id, 'port' => 18000, 'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 1024 ** 3], 'status' => 'running']);
        StorageKey::create(['customer_id' => $this->bottom->id, 'storage_instance_id' => $storage->id, 'name' => 'shop-uploads', 'access_key' => 'CFAKBOTTOM0000000001', 'secret_key' => 'secret', 'status' => StorageKey::ACTIVE, 'version' => 1]);
        $copy->update(['environment' => ['AWS_ACCESS_KEY_ID' => 'CFAKBOTTOM0000000001', 'AWS_BUCKET' => 'photos']]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The variable AWS_ACCESS_KEY_ID of the website staging.shop.example has the access key ID of the S3 key shop-uploads of Bottom. An S3 key stays with its customer. Remove the variable first.']);
        $copy->update(['environment' => ['AWS_BUCKET' => 'photos']]);

        // A restore from the deleted websites that failed.
        $restore = DeletedWebsite::create(['id' => $this->website->id, 'customer_id' => $this->bottom->id, 'server_id' => $this->web->id, 'name' => 'shop.example', 'kind' => 'public', 'record' => [],
            'rebuild' => ['step' => 'databases', 'jobs' => [], 'failed' => ['shop'], 'error' => 'Restore database shop: the disk is full.'], 'deleted_at' => now()->subDay(), 'remove_after' => now()->addDays(29)]);
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The restore of the deleted website shop.example is not complete. Wait until it is complete, or try it again when it failed.']);
        $restore->delete();

        $this->transfer($this->stranger)->assertAccepted();
    }

    public function test_the_previews_get_the_current_settings_of_their_website(): void
    {
        $this->actingWith($this->user());
        $vault = $this->vault();
        $storage = StorageInstance::create(['customer_id' => $this->bottom->id, 'server_id' => $this->web->id, 'port' => 18000, 'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 1024 ** 3], 'status' => 'running']);
        StorageKey::create(['customer_id' => $this->bottom->id, 'storage_instance_id' => $storage->id, 'name' => 'shop-uploads', 'access_key' => 'CFAKBOTTOM0000000001', 'secret_key' => 'secret', 'status' => StorageKey::ACTIVE, 'version' => 1]);
        // The preview has copies of the settings of shop.example from its last deploy: a GitHub
        // account, secret references and an S3 key of Bottom.
        $installation = $this->githubInstallation($this->githubApp(), $this->bottom);
        $source = $this->githubSource($this->website, $installation, ['previews' => true, 'preview_domain' => 'shop.example']);
        $preview = $this->website($this->bottom, $this->web, $this->website->image, 'pr-3.shop.example', ['environment' => ['APP_ENV' => 'preview', 'AWS_ACCESS_KEY_ID' => 'CFAKBOTTOM0000000001']]);
        Preview::create(['website_id' => $this->website->id, 'preview_website_id' => $preview->id, 'number' => 3, 'branch' => 'feature']);
        $copy = $this->githubSource($preview, $installation, ['branch' => 'feature', 'trigger' => GitSource::MANUAL]);
        SecretRef::create(['secret_account_id' => $vault->id, 'website_id' => $preview->id, 'name' => 'DB_PASSWORD', 'path' => 'shop', 'key' => 'password']);
        SecretRef::create(['secret_account_id' => $vault->id, 'git_source_id' => $copy->id, 'name' => 'NPM_TOKEN', 'path' => 'shop', 'key' => 'npm']);
        // Then the owner connected shop.example with a deploy key, and removed its references
        // and the variable.
        $source->update(['repository' => 'git@git.example.com:bottom/shop.git', 'github_installation_id' => null, 'github_repository_id' => null, 'github_repository' => null]);
        $this->website->update(['environment' => ['APP_ENV' => 'production']]);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        // A preview that does not get the variables of its website keeps its own variables.
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The variable AWS_ACCESS_KEY_ID of the website pr-3.shop.example has the access key ID of the S3 key shop-uploads of Bottom. An S3 key stays with its customer. Remove the variable first.']);
        $source->update(['preview_environment' => true]);

        $this->transfer($this->stranger)->assertAccepted()->assertJsonPath('moved.websites', ['shop.example', 'pr-3.shop.example']);
        // The preview has the current settings of its website, with no account of Bottom.
        $copy->refresh();
        $this->assertSame(['git@git.example.com:bottom/shop.git', null, null], [$copy->repository, $copy->github_installation_id, $copy->github_repository]);
        $this->assertSame([$this->stranger->id, ['APP_ENV' => 'production']], [$preview->fresh()->customer_id, $preview->fresh()->variables()]);
        $this->assertFalse(SecretRef::exists());
    }

    public function test_a_database_server_with_the_databases_of_a_deleted_website_stays(): void
    {
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.example.com/bucket']);
        $this->actingWith($this->user());
        // Bottom deleted the website blog.example. It had a database in the database server of shop.example.
        $blog = $this->website($this->bottom, $this->web, $this->website->image, 'blog.example');
        Database::create(['website_id' => $blog->id, 'engine' => 'mariadb', 'name' => $blog->unix_user.'_blog', 'database_server_id' => $this->databaseServer->id]);
        Snapshot::create(['website_id' => $blog->id, 'kind' => 'scheduled', 'restic_id' => str_repeat('b', 64), 'server_id' => $this->web->id, 'part' => Snapshot::WEBSITE, 'size_bytes' => 1, 'databases' => [], 'mailboxes' => []]);
        WebsiteRebuild::recordDeleted($blog);
        $blog->delete();
        $deleted = DeletedWebsite::findOrFail($blog->id);

        // A restore makes the database again in the same database server.
        $this->transfer($this->stranger)->assertJsonValidationErrors(['website' => 'The database server shop-db also has databases of the deleted website blog.example. A restore of that website makes them again in this database server. '
            ."A database server goes with the website only when no other website uses it. Restore that website, then move or remove its databases. Or wait until the panel removes its backups on {$deleted->remove_after->toDateString()}."]);
        $this->assertSame($this->bottom->id, $this->databaseServer->fresh()->customer_id);
        // A restore never puts the data of a customer in a database server of a different customer.
        $this->databaseServer->update(['customer_id' => $this->stranger->id]);
        $this->postJson("/api/v1/deleted-websites/{$deleted->id}/restore")
            ->assertJsonValidationErrors(['website' => "The database server of {$blog->unix_user}_blog is a database server of a different customer now. The panel cannot restore this website."]);
        $this->assertFalse(Website::whereKey($blog->id)->exists());
        $this->databaseServer->update(['customer_id' => $this->bottom->id]);

        // Nobody can restore the website when the panel removes its backups.
        $deleted->update(['remove_after' => now()->subMinute()]);
        $this->transfer($this->stranger)->assertAccepted();
    }

    public function test_a_project_change_that_read_the_website_before_a_transfer_does_not_move_its_previews(): void
    {
        $project = Project::create(['customer_id' => $this->bottom->id, 'name' => 'Shop', 'environment' => ['API_KEY' => 'bottom-secret']]);
        $production = $project->environments()->create(['name' => 'production']);
        $staging = $project->environments()->create(['name' => 'staging']);
        $this->website->update(['project_environment_id' => $production->id]);
        $this->website->gitSource()->create(['repository' => 'git@git.example.com:bottom/shop.git', 'branch' => 'main', 'public_key' => 'ssh-ed25519 AAAAold bottom', 'private_key' => 'old-private-key',
            'build_commands' => [], 'secrets' => [], 'previews' => true, 'preview_domain' => 'shop.example'] + GitSource::newWebhook());
        $preview = $this->website($this->bottom, $this->web, $this->website->image, 'pr-3.shop.example');
        Preview::create(['website_id' => $this->website->id, 'preview_website_id' => $preview->id, 'number' => 3, 'branch' => 'feature']);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);
        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $transferred = false;
        $admin = $this->user();
        Website::retrieved(function (Website $read) use (&$transferred, $admin) {
            if (! $transferred && $read->id === $this->website->id) {
                $transferred = true;
                app(WebsiteTransfer::class)->run($admin, Website::findOrFail($read->id), $this->stranger, null);
            }
        });

        // A new environment "preview" gets the previews of the websites of the project. The
        // website and its preview left the project with the transfer.
        $this->patchJson("/api/v1/project-environments/{$staging->id}", ['name' => 'preview'])->assertOk();
        $this->assertTrue($transferred);
        $this->assertSame([null, null], [$this->website->fresh()->project_environment_id, $preview->fresh()->project_environment_id]);
        $this->assertFalse(AgentJob::where('website_id', $preview->id)->where('title', 'Apply environment variables')->exists());
    }

    public function test_the_log_forwarders_and_the_deleted_mailboxes_of_the_old_customer_go(): void
    {
        $this->actingWith($this->user());
        LogForwarder::create(['website_id' => $this->website->id, 'kind' => 'loki', 'name' => 'Our Loki', 'url' => 'https://logs.bottom.example/loki/api/v1/push', 'sources' => ['access', 'error'],
            'credentials' => ['token' => 'bottom-token'], 'enabled' => true]);
        $domain = MailDomain::where('name', 'shop.example')->sole();
        $rule = MailSenderRule::create(['customer_id' => $this->bottom->id, 'mail_domain_id' => $domain->id, 'sender' => '@spam.example', 'action' => MailSenderRule::BLOCK]);
        DeletedMailbox::create(['id' => (string) Str::ulid(), 'customer_id' => $this->bottom->id, 'mail_domain_id' => $domain->id, 'local_part' => 'ceo', 'address' => 'ceo@shop.example',
            'record' => ['quotaBytes' => 1024 ** 3], 'deleted_at' => now()->subDay(), 'remove_after' => now()->addDays(29)]);

        $response = $this->transfer($this->stranger)->assertAccepted();
        // The agent stops the forwarders of the old customer.
        $this->assertSame(['SetDatabaseServer', 'SetRuntime', 'SetSftp', 'SetLogForwarding'], array_column($response->json('jobs'), 'action'));
        $this->assertSame([], self::job(AgentAction::SetLogForwarding)->payload['forwarders']);
        $this->assertFalse(LogForwarder::exists());
        // The sender rules go with the mail domain. Nobody can restore a deleted mailbox of the old customer.
        $this->assertSame($this->stranger->id, $rule->fresh()->customer_id);
        $this->assertFalse(DeletedMailbox::exists());
        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $this->deleteJson("/api/v1/mail/sender-rules/{$rule->id}")->assertNotFound();
        $this->getJson('/api/v1/deleted-mailboxes')->assertOk()->assertJsonPath('data', []);
    }

    public function test_the_runtime_job_has_the_php_workers_of_the_new_plan(): void
    {
        $this->actingWith($this->user());
        $this->bottom->plan->update(['features' => ['php_workers' => 20]]);
        $small = $this->plan(['name' => 'Small', 'features' => ['php_workers' => 2]]);

        $this->transfer($this->stranger, ['planId' => $small->id])->assertAccepted();
        $this->assertSame(2, self::job(AgentAction::SetRuntime)->payload['website']['phpWorkers']);
    }

    public function test_the_new_customer_does_not_get_a_backup_download_of_the_old_customer(): void
    {
        $dir = sys_get_temp_dir().'/cf-exports-'.bin2hex(random_bytes(4));
        config(['cloudfactory.exports.path' => $dir, 'cloudfactory.exports.reserve_bytes' => 0]);
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.example.com/bucket']);
        $snapshot = Snapshot::sole();
        try {
            // The old customer downloaded the backup before the transfer.
            $this->actingWith($this->user(Role::Owner, $this->bottom));
            $theirs = $this->postJson("/api/v1/websites/{$this->website->id}/snapshots/{$snapshot->id}/download")->assertAccepted()->json('id');
            AccountExport::whereKey($theirs)->update(['state' => AccountExport::READY]);
            AgentJob::query()->update(['state' => JobState::Succeeded->value]);
            $this->actingWith($this->user());
            $this->transfer($this->stranger)->assertAccepted();
            AgentJob::query()->update(['state' => JobState::Succeeded->value]);

            // The archive has the account of the old customer. The new customer gets its own download.
            $this->actingWith($this->user(Role::Owner, $this->stranger));
            $this->getJson("/api/v1/websites/{$this->website->id}/backup-downloads")->assertOk()->assertJsonPath('data', []);
            $ours = $this->postJson("/api/v1/websites/{$this->website->id}/snapshots/{$snapshot->id}/download")->assertAccepted()
                ->assertJsonPath('customerId', $this->stranger->id)->json('id');
            $this->assertNotSame($theirs, $ours);
            $this->assertSame([$ours], array_column($this->getJson("/api/v1/websites/{$this->website->id}/backup-downloads")->json('data'), 'id'));
            $this->assertSame($this->bottom->id, AccountExport::findOrFail($theirs)->customer_id);
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }

    private function vault(): SecretAccount
    {
        return SecretAccount::create([
            'customer_id' => $this->bottom->id, 'kind' => SecretAccount::VAULT, 'name' => 'Bottom Vault', 'address' => 'https://vault.bottom.example',
            'credentials' => ['token' => 'hvs.bottom'], 'settings' => ['auth' => 'token', 'mount' => 'secret', 'authMount' => 'approle'],
        ]);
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

    /**
     * The method, the path below the website, the body and the field of the error. {database},
     * {environment} and {account} are a database, an environment of a project and a secret
     * manager account of the old customer. The website has a Git source for the paths below
     * "deploy/" and for "previews", and a WordPress site for "wordpress".
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}>
     */
    public static function requestsOfTheOldCustomer(): array
    {
        return [
            'a terminal' => ['POST', 'terminal-sessions', ['cols' => 80, 'rows' => 24], 'website'],
            'a command' => ['POST', 'commands', ['command' => 'ls'], 'website'],
            'SFTP access' => ['PUT', 'sftp', ['enabled' => false, 'authorizedKeys' => []], 'enabled'],
            'a deploy' => ['POST', 'deploy/releases', [], 'website'],
            'the object cache' => ['PATCH', 'wordpress', ['objectCache' => true], 'objectCache'],
            'website storage' => ['POST', 'storage', ['name' => 'shop-files'], 'website'],
            'a WP-CLI command' => ['POST', 'wordpress/cli', ['args' => ['plugin', 'list']], 'website'],
            'a database user' => ['POST', 'database-users', ['engine' => 'mariadb', 'name' => 'app'], 'name'],
            'a database export' => ['POST', 'databases/{database}/dumps', [], 'database'],
            'deploy settings' => ['PUT', 'deploy', ['repository' => 'git@git.example.com:bottom/shop.git', 'branch' => 'main'], 'repository'],
            'a new webhook' => ['POST', 'deploy/webhook', [], 'trigger'],
            'preview settings' => ['PUT', 'previews', ['enabled' => false, 'copyEnvironment' => true], 'enabled'],
            'a project' => ['PUT', 'project', ['environmentId' => '{environment}'], 'environmentId'],
            'secret references' => ['PATCH', 'secret-references', ['references' => ['DB_PASSWORD' => ['accountId' => '{account}', 'path' => 'shop', 'key' => 'password']]], 'references'],
            'visitor statistics' => ['PUT', 'visitor-stats', ['enabled' => false], 'enabled'],
        ];
    }

    /**
     * A request of the old customer reads the website, and a transfer completes before the
     * request locks the website. The request must not continue with the old customer.
     *
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('requestsOfTheOldCustomer')]
    public function test_a_request_that_read_the_website_before_a_transfer_stops(string $method, string $path, array $body, string $field): void
    {
        // A database server of Bottom that stays with Bottom.
        $other = DatabaseServer::create(['customer_id' => $this->bottom->id, 'server_id' => $this->web->id, 'plan_id' => $this->bottom->plan_id, 'engine' => 'mariadb',
            'name' => 'other-db', 'port' => 3307, 'status' => DatabaseServer::RUNNING, 'limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 5 * 1024 ** 3]]);
        $body += $path === 'database-users' ? ['databaseServerId' => $other->id] : [];
        $environment = Project::create(['customer_id' => $this->bottom->id, 'name' => 'Shop'])->environments()->create(['name' => 'production']);
        if (str_starts_with($path, 'deploy/') || $path === 'previews') {
            $this->website->gitSource()->create(['repository' => 'git@git.example.com:bottom/shop.git', 'branch' => 'main', 'public_key' => 'ssh-ed25519 AAAAold bottom', 'private_key' => 'old-private-key',
                'build_commands' => [], 'secrets' => []] + GitSource::newWebhook());
        }
        if ($path === 'wordpress') {
            $this->website->wordpress()->create(['status' => WordPressSite::READY, 'database_id' => Database::sole()->id, 'version' => '6.8.1']);
            $this->web->update(['database_engines' => ['mariadb', 'postgresql', 'valkey']]);
        }
        $values = ['{database}' => Database::sole()->id, '{environment}' => $environment->id, '{account}' => $this->vault()->id];
        $path = strtr($path, $values);
        $body = json_decode(strtr(json_encode($body), $values), true);
        $this->web->update(['agent_features' => ['transfers', WordPress::FEATURE]]);
        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $transferred = false;
        $source = fn () => GitSource::where('website_id', $this->website->id)->first()?->only(['webhook_token_hash', 'webhook_secret', 'preview_environment']);
        $renewed = null;
        $admin = $this->user();
        Website::retrieved(function (Website $read) use (&$transferred, &$renewed, $source, $admin) {
            if (! $transferred && $read->id === $this->website->id) {
                $transferred = true;
                app(WebsiteTransfer::class)->run($admin, Website::findOrFail($read->id), $this->stranger, null);
                $renewed = $source();
            }
        });

        $this->json($method, "/api/v1/websites/{$this->website->id}/{$path}", $body)
            ->assertJsonValidationErrors([$field => 'The website went to a different customer. Reload the page and try again.']);
        $this->assertTrue($transferred);
        $this->assertSame($this->stranger->id, $this->website->fresh()->customer_id);
        $this->assertFalse(AgentJob::where('customer_id', $this->bottom->id)->whereIn('action', [AgentAction::OpenTerminal->value, AgentAction::RunCommand->value, AgentAction::RunWpCli->value,
            AgentAction::SetDatabaseUser->value, AgentAction::ExportDatabase->value, AgentAction::SetRuntime->value, AgentAction::SetSftp->value, AgentAction::SetVisitorStats->value])->exists());
        // The request made no job, release, database server, bucket or key for the new customer.
        $this->assertFalse(AgentJob::whereIn('action', [AgentAction::Deploy->value, AgentAction::SetWordPressObjectCache->value])->exists());
        $this->assertSame([0, 1, 0, 0], [Release::count(), DatabaseServer::where('customer_id', $this->stranger->id)->count(), StorageBucket::count(), StorageKey::count()]);
        // The request did not link the website to data of the old customer, and the old
        // customer did not get the webhook that the transfer made for the new customer.
        $this->assertSame([null, false], [$this->website->fresh()->project_environment_id, SecretRef::exists()]);
        $this->assertSame($renewed, $source());
    }

    public function test_a_project_change_of_a_database_server_that_went_to_a_different_customer_stops(): void
    {
        $environment = Project::create(['customer_id' => $this->bottom->id, 'name' => 'Shop'])->environments()->create(['name' => 'production']);
        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $transferred = false;
        $admin = $this->user();
        DatabaseServer::retrieved(function (DatabaseServer $read) use (&$transferred, $admin) {
            if (! $transferred && $read->id === $this->databaseServer->id) {
                $transferred = true;
                app(WebsiteTransfer::class)->run($admin, Website::findOrFail($this->website->id), $this->stranger, null);
            }
        });

        $this->putJson("/api/v1/database-servers/{$this->databaseServer->id}/project", ['environmentId' => $environment->id])
            ->assertJsonValidationErrors(['environmentId' => 'The database server went to a different customer. Reload the page and try again.']);
        $this->assertTrue($transferred);
        $this->assertSame([$this->stranger->id, null], [$this->databaseServer->fresh()->customer_id, $this->databaseServer->fresh()->project_environment_id]);
    }

    /**
     * The method, the path, the body and the field of the error. {domain}, {mailbox}, {alias}
     * and {rule} are the mail domain shop.example, its mailbox, its alias and its sender rule.
     * {failed} is the mail domain lists.shop.example, which the panel could not add.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}>
     */
    public static function mailRequestsOfTheOldCustomer(): array
    {
        return [
            'a mailbox' => ['POST', 'mail/mailboxes', ['domainId' => '{domain}', 'localPart' => 'ceo', 'quotaBytes' => 1073741824], 'domainId'],
            'a mailbox change' => ['PATCH', 'mail/mailboxes/{mailbox}', ['newPassword' => true], 'mailboxId'],
            'a mailbox removal' => ['DELETE', 'mail/mailboxes/{mailbox}', [], 'mailboxId'],
            'a forwarder' => ['POST', 'mail/aliases', ['domainId' => '{domain}', 'localPart' => 'ceo', 'kind' => 'forwarder', 'destinations' => ['boss@elsewhere.example']], 'domainId'],
            'an alias removal' => ['DELETE', 'mail/aliases/{alias}', [], 'mailAliasId'],
            'the catch-all address' => ['PUT', 'mail/domains/{domain}/catch-all', ['localPart' => 'info'], 'mailDomainId'],
            'sender rules' => ['POST', 'mail/domains/{domain}/sender-rules', ['senders' => ['@spam.example'], 'action' => 'block'], 'mailDomainId'],
            'a sender rule removal' => ['DELETE', 'mail/sender-rules/{rule}', [], 'mailDomainId'],
            'a mail domain again' => ['POST', 'mail/domains/{failed}/retry', [], 'mailDomainId'],
            'a mail domain removal' => ['DELETE', 'mail/domains/{failed}', [], 'mailDomainId'],
        ];
    }

    /**
     * A request of the old customer reads a mail domain, and a transfer gives the domain to the
     * new customer before the request locks the old customer. The request must not make or
     * change an address or a rule in the domain of the new customer.
     *
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('mailRequestsOfTheOldCustomer')]
    public function test_a_mail_request_that_read_the_domain_before_a_transfer_stops(string $method, string $path, array $body, string $field): void
    {
        $domain = MailDomain::where('name', 'shop.example')->sole();
        $failed = MailDomain::create(['customer_id' => $this->bottom->id, 'server_id' => $this->web->id, 'name' => 'lists.shop.example', 'status' => MailDomain::FAILED, 'records' => []]);
        $rule = MailSenderRule::create(['customer_id' => $this->bottom->id, 'mail_domain_id' => $domain->id, 'sender' => '@ads.example', 'action' => MailSenderRule::BLOCK]);
        $values = ['{domain}' => $domain->id, '{mailbox}' => Mailbox::sole()->id, '{alias}' => MailAlias::sole()->id, '{rule}' => $rule->id, '{failed}' => $failed->id];
        $path = strtr($path, $values);
        $body = json_decode(strtr(json_encode($body), $values), true);
        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $transferred = false;
        $admin = $this->user();
        MailDomain::retrieved(function (MailDomain $read) use (&$transferred, $domain, $failed, $admin) {
            if (! $transferred && in_array($read->id, [$domain->id, $failed->id], true)) {
                $transferred = true;
                app(WebsiteTransfer::class)->run($admin, Website::findOrFail($this->website->id), $this->stranger, null);
            }
        });

        $this->json($method, "/api/v1/{$path}", $body)
            ->assertJsonValidationErrors([$field => 'The mail domain went to a different customer. Reload the page and try again.']);
        $this->assertTrue($transferred);
        $this->assertFalse(MailDomain::where('customer_id', $this->bottom->id)->exists());
        // Bottom has no address or rule in the domains of Stranger, and nothing changed.
        $this->assertSame([false, false, false], [Mailbox::where('customer_id', $this->bottom->id)->exists(), MailAlias::where('customer_id', $this->bottom->id)->exists(), MailSenderRule::where('customer_id', $this->bottom->id)->exists()]);
        $this->assertSame([null, 'active', 'active', MailDomain::FAILED, 1], [$domain->fresh()->catch_all, Mailbox::sole()->status, MailAlias::sole()->status, $failed->fresh()->status, MailSenderRule::count()]);
        $this->assertFalse(AgentJob::where('customer_id', $this->bottom->id)->whereIn('action', array_map(fn (AgentAction $a) => $a->value, Mail::ACTIONS))->exists());
    }
}
