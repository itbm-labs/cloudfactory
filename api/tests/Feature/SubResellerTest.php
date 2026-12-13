<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\AuthController;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Network;
use App\Models\NotificationDelivery;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Models\Website;
use App\Plans\MailTotals;
use App\Services\Branding;
use App\Services\DatabaseServers;
use App\Services\Dns\Zones;
use App\Services\EdgePages;
use App\Services\JobDispatcher;
use App\Services\Networks;
use App\Services\Notifications\Notifier;
use App\Services\Notifications\Senders;
use App\Services\Storage\StorageBuckets;
use App\Services\Totp;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Sub-resellers (docs/resellers.md): a reseller adds resellers below it, with no limit on the
 * number of levels. Only the direct reseller is the provider of a customer, and a refusal names
 * only the resellers that the reader knows.
 *
 * The tree of most tests: Top (reseller) > Middle (reseller) > Bottom (owner), and Top > Sibling
 * (owner). Each customer has its own plan of the provider.
 */
class SubResellerTest extends TestCase
{
    private const MB = 1024 ** 2;

    private const GB = 1024 ** 3;

    private Customer $top;

    private Customer $middle;

    private Customer $bottom;

    private Customer $sibling;

    private function tree(array $topPlan = [], array $middlePlan = [], array $bottomPlan = []): void
    {
        $this->top = $this->customer($this->plan(['name' => 'Top'] + $topPlan), ['name' => 'Top', 'email' => 'ops@top.example', 'role' => 'reseller']);
        $this->middle = $this->customer($this->plan(['name' => 'Middle'] + $middlePlan), ['name' => 'Middle', 'email' => 'ops@middle.example', 'role' => 'reseller', 'reseller_id' => $this->top->id]);
        $this->bottom = $this->customer($this->plan(['name' => 'Bottom'] + $bottomPlan), ['name' => 'Bottom', 'email' => 'it@bottom.example', 'reseller_id' => $this->middle->id]);
        $this->sibling = $this->customer($this->plan(['name' => 'Sibling']), ['name' => 'Sibling', 'email' => 'it@sibling.example', 'reseller_id' => $this->top->id]);
    }

    /** Signs in as a new user with the role, of the customer. */
    private function as(Role $role, ?Customer $customer = null): User
    {
        $this->app['auth']->forgetGuards();

        return $this->actingWith($this->user($role, $customer));
    }

    /** A reseller below the reseller $above. */
    private function resellerBelow(Customer $above, string $name, ?Plan $plan = null): Customer
    {
        return $this->customer($plan ?? $this->plan(['name' => $name]), ['name' => $name, 'email' => strtolower($name).'@reseller.example', 'role' => 'reseller', 'reseller_id' => $above->id]);
    }

    /** The body of a request for a plan that fits in the plan of the test helper plan(). */
    private function planBody(array $changes = [], array $limits = []): array
    {
        return $changes + [
            'name' => 'Small', 'websites' => 5, 'mailboxes' => 5, 'databases' => 5, 'phpExtensions' => ['opcache', 'gd'],
            'limits' => $limits + ['vcpus' => 1, 'memoryBytes' => self::GB, 'diskBytes' => 10 * self::GB, 'diskIoBytesPerSecond' => 20 * self::MB, 'processes' => 50],
            'databaseServers' => 2, 'mailStorageBytes' => 5 * self::GB, 'dnsZones' => 3, 'networks' => 0,
            'databaseLimits' => ['vcpus' => 1, 'memoryBytes' => 512 * self::MB, 'diskBytes' => 5 * self::GB],
        ];
    }

    /** A new customer, for the signed-in user. */
    private function addCustomer(string $name, string $role, string $planId, array $more = [])
    {
        return $this->postJson('/api/v1/customers', ['name' => $name, 'email' => strtolower($name).'@customer.example', 'role' => $role, 'planId' => $planId] + $more);
    }

    /**
     * The message of each check, for the reader that is signed in now. Null: the check passed.
     *
     * @param  array<string, callable>  $checks
     * @return array<string, string|null>
     */
    private static function refusals(array $checks): array
    {
        $messages = [];
        foreach ($checks as $name => $check) {
            try {
                $check();
                $messages[$name] = null;
            } catch (ValidationException $e) {
                $messages[$name] = collect($e->errors())->flatten()->first();
            }
        }

        return $messages;
    }

    public function test_a_reseller_adds_a_reseller_below_it_at_each_level(): void
    {
        $plan = $this->plan(['name' => 'Shared']);
        $this->as(Role::Administrator);
        $top = $this->addCustomer('Top', 'reseller', $plan->id)->assertCreated()
            ->assertJsonPath('resellerId', null)->assertJsonPath('resellerName', null)->json('id');

        $this->as(Role::Reseller, Customer::find($top));
        $middle = $this->addCustomer('Middle', 'reseller', $plan->id, ['createUser' => true])->assertCreated()
            ->assertJsonPath('role', 'reseller')->assertJsonPath('resellerId', $top)->assertJsonPath('resellerName', 'Top')
            ->assertJsonPath('user.role', 'reseller')->json('id');

        $this->as(Role::Reseller, Customer::find($middle));
        $bottom = $this->addCustomer('Bottom', 'reseller', $plan->id)->assertCreated()
            ->assertJsonPath('resellerId', $middle)->assertJsonPath('resellerName', 'Middle')->json('id');

        $this->as(Role::Reseller, Customer::find($bottom));
        $leaf = $this->addCustomer('Leaf', 'owner', $plan->id)->assertCreated()
            ->assertJsonPath('role', 'owner')->assertJsonPath('resellerId', $bottom)->assertJsonPath('resellerName', 'Bottom')->json('id');

        // Top sees the whole tree, with the direct reseller of each customer.
        $this->as(Role::Reseller, Customer::find($top));
        $list = collect($this->getJson('/api/v1/customers')->assertOk()->json('data'))->keyBy('name');
        $this->assertEqualsCanonicalizing(['Top', 'Middle', 'Bottom', 'Leaf'], $list->keys()->all());
        $this->assertSame(['Top', 'Middle', 'Bottom'], [$list['Middle']['resellerName'], $list['Bottom']['resellerName'], $list['Leaf']['resellerName']]);
        $this->assertEqualsCanonicalizing([$top, $middle, $bottom, $leaf], Customer::find($top)->treeIds());

        $this->as(Role::Owner, Customer::find($leaf));
        $this->addCustomer('Other', 'owner', $plan->id)->assertForbidden()->assertJsonPath('message', 'Website owners cannot add customers.');
    }

    public function test_a_reseller_gives_a_new_customer_only_a_plan_that_it_can_give(): void
    {
        $this->tree();
        $midSmall = $this->plan(['name' => 'Mid Small', 'reseller_id' => $this->middle->id]);
        $this->as(Role::Reseller, $this->top);

        $this->addCustomer('Studio', 'reseller', $this->bottom->plan_id)
            ->assertJsonValidationErrors(['planId' => 'Select a plan that you can give to your customers.']);
        // A plan that a reseller below made is not a plan that Top can give.
        $this->addCustomer('Studio', 'reseller', $midSmall->id)
            ->assertJsonValidationErrors(['planId' => 'Select a plan that you can give to your customers.']);
        $this->addCustomer('Studio', 'reseller', $this->top->plan_id)->assertCreated();
    }

    public function test_only_an_administrator_or_the_direct_reseller_sets_the_allowed_plans(): void
    {
        $this->tree();
        $deep = $this->resellerBelow($this->middle, 'Deep');
        $extra = $this->plan(['name' => 'Extra']);
        $this->top->update(['plan_ids' => [$extra->id]]);

        $this->as(Role::Reseller, $this->top);
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['allowedPlanIds' => [$extra->id]])->assertOk()
            ->assertJsonPath('allowedPlanIds', [$this->middle->plan_id, $extra->id]);
        $this->patchJson("/api/v1/customers/{$deep->id}", ['allowedPlanIds' => [$extra->id]])->assertForbidden()
            ->assertJsonPath('message', 'Only an administrator or the direct reseller of this customer can set the plans that it can give.');
        $this->patchJson("/api/v1/customers/{$this->sibling->id}", ['allowedPlanIds' => [$extra->id]])->assertForbidden()
            ->assertJsonPath('message', 'Only a reseller has allowed plans.');

        $this->as(Role::Reseller, $this->middle);
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['allowedPlanIds' => []])->assertForbidden()
            ->assertJsonPath('message', 'You cannot change your own name, plan, allowed plans or status.');

        $this->as(Role::Administrator);
        $this->patchJson("/api/v1/customers/{$deep->id}", ['allowedPlanIds' => [$extra->id]])->assertOk()
            ->assertJsonPath('allowedPlanIds', [$deep->plan_id, $extra->id]);
        $this->assertSame([$extra->id], $deep->fresh()->plan_ids);
    }

    public function test_a_reseller_allows_only_plans_that_it_can_give(): void
    {
        $this->tree();
        $deep = $this->resellerBelow($this->middle, 'Deep');
        $branch = $this->resellerBelow($this->top, 'Branch');
        $branchPlan = $this->plan(['name' => 'Branch Small', 'reseller_id' => $branch->id]);
        $midSmall = $this->plan(['name' => 'Mid Small', 'reseller_id' => $this->middle->id]);

        $this->as(Role::Reseller, $this->middle);
        $this->patchJson("/api/v1/customers/{$deep->id}", ['allowedPlanIds' => [$this->top->plan_id]])
            ->assertJsonValidationErrors(['allowedPlanIds.0' => 'Select a plan that you can give to your customers.']);
        $this->patchJson("/api/v1/customers/{$deep->id}", ['allowedPlanIds' => [$midSmall->id, $branchPlan->id]])
            ->assertJsonValidationErrors(['allowedPlanIds.1' => 'Select a plan that you can give to your customers.']);
        $this->patchJson("/api/v1/customers/{$deep->id}", ['allowedPlanIds' => [$midSmall->id]])->assertOk()
            ->assertJsonPath('allowedPlanIds', [$deep->plan_id, $midSmall->id]);

        // An administrator can allow each plan that the reseller above can give, but not a plan
        // of a different branch.
        $this->as(Role::Administrator);
        $this->patchJson("/api/v1/customers/{$deep->id}", ['allowedPlanIds' => [$branchPlan->id]])
            ->assertJsonValidationErrors(['allowedPlanIds.0' => 'Branch made the Branch Small plan. Only the customers of Branch can have it.']);
        $big = $this->plan(['name' => 'Big']);
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['allowedPlanIds' => [$big->id]])
            ->assertJsonValidationErrors(['allowedPlanIds.0' => 'Top cannot give the Big plan. Add the plan to the allowed plans of Top first.']);
        $this->patchJson("/api/v1/customers/{$deep->id}", ['allowedPlanIds' => [$midSmall->id, $big->id]])
            ->assertJsonValidationErrors(['allowedPlanIds.1' => 'Middle cannot give the Big plan. Add the plan to the allowed plans of Middle first.']);
        $this->assertNull($this->middle->fresh()->plan_ids);
        // A reseller of the provider can get each plan of the provider.
        $this->patchJson("/api/v1/customers/{$this->top->id}", ['allowedPlanIds' => [$big->id]])->assertOk();
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['allowedPlanIds' => [$big->id]])->assertOk()
            ->assertJsonPath('allowedPlanIds', [$this->middle->plan_id, $big->id]);
    }

    public function test_allowed_plans_follow_the_plans_that_the_reseller_above_can_give(): void
    {
        $this->tree();
        $extra = $this->plan(['name' => 'Extra']);
        $deep = $this->resellerBelow($this->middle, 'Deep');
        $this->top->update(['plan_ids' => [$extra->id]]);
        $this->middle->update(['plan_ids' => [$extra->id]]);
        $deep->update(['plan_ids' => [$extra->id]]);
        $kept = $this->customer($extra, ['name' => 'Kept', 'reseller_id' => $this->middle->id]);
        $this->as(Role::Administrator);
        $allowed = fn () => collect($this->getJson('/api/v1/customers')->assertOk()->json('data'))->keyBy('name')->map(fn (array $c) => $c['allowedPlanIds']);
        $this->assertSame([$this->middle->plan_id, $extra->id], $allowed()['Middle']);
        $this->assertSame([$deep->plan_id, $extra->id], $allowed()['Deep']);

        // The administrator takes the plan away from Top. Middle and Deep lose it too.
        $this->patchJson("/api/v1/customers/{$this->top->id}", ['allowedPlanIds' => []])->assertOk();
        $this->assertSame([$this->middle->plan_id], $allowed()['Middle']);
        $this->assertSame([$deep->plan_id], $allowed()['Deep']);

        $this->as(Role::Reseller, $this->middle);
        $this->addCustomer('New', 'owner', $extra->id)->assertJsonValidationErrors(['planId' => 'Select a plan that you can give to your customers.']);
        // A customer keeps the plan that it has. The panel keeps the list, so the plan stays in use.
        $this->assertSame($extra->id, $kept->fresh()->plan_id);
        $this->assertSame([$extra->id], $this->middle->fresh()->plan_ids);
    }

    public function test_each_plan_that_a_sub_reseller_makes_fits_in_its_plan_and_up_the_chain(): void
    {
        $this->tree();
        $this->as(Role::Reseller, $this->top);
        $medium = Plan::findOrFail($this->postJson('/api/v1/plans', $this->planBody(['name' => 'Top Medium']))->assertCreated()->json('id'));
        $this->middle->update(['plan_id' => $medium->id]);

        $this->as(Role::Reseller, $this->middle);
        $this->postJson('/api/v1/plans', $this->planBody(['name' => 'Mid Small', 'websites' => 6]))
            ->assertJsonValidationErrors(['websites' => 'Your plan allows 5 websites.']);
        $this->postJson('/api/v1/plans', $this->planBody(['name' => 'Mid Small']))->assertCreated()->assertJsonPath('resellerName', 'Middle');

        // Top cannot make the plan of Middle smaller than the plan that Middle made.
        $this->as(Role::Reseller, $this->top);
        $this->patchJson("/api/v1/plans/{$medium->id}", $this->planBody(['name' => 'Top Medium'], ['vcpus' => 0.5]))
            ->assertJsonValidationErrors(['limits.vcpus' => 'The Mid Small plan of Middle does not fit in the Top Medium plan. Middle or an administrator must change the Mid Small plan first.']);
        $this->assertSame(1, $medium->fresh()->limits['vcpus']);
    }

    public function test_the_totals_of_each_reseller_count_its_whole_tree(): void
    {
        $this->tree(['websites' => 3], ['websites' => 1]);
        $server = $this->server();
        $image = $this->image();
        $this->website($this->bottom, $server, $image, 'bottom.example');
        $new = fn () => $this->postJson('/api/v1/websites', ['name' => 'two.example', 'imageId' => $image->id, 'customerId' => $this->bottom->id]);

        // The plan of Middle is full. The provider of Bottom is Middle.
        $this->as(Role::Owner, $this->bottom);
        $new()->assertJsonValidationErrors(['name' => 'The plan of Middle allows 1 website in total.']);
        $this->as(Role::Reseller, $this->top);
        $new()->assertJsonValidationErrors(['name' => 'The plan of Middle allows 1 website in total.']);

        // The plan of Top is full: Bottom does not know Top.
        $this->middle->plan->update(['websites' => 5]);
        $this->website($this->sibling, $server, $image, 'sibling.example');
        $this->website($this->top, $server, $image, 'top.example');
        $this->as(Role::Owner, $this->bottom);
        $new()->assertJsonValidationErrors(['name' => 'Middle has no space for more websites.']);
        $this->as(Role::Reseller, $this->middle);
        $new()->assertJsonValidationErrors(['name' => 'The plan of Top allows 3 websites in total.']);
        $this->as(Role::Reseller, $this->top);
        $new()->assertJsonValidationErrors(['name' => 'The Top plan allows 3 websites in total, for you and your customers.']);
        $this->as(Role::Administrator);
        $new()->assertJsonValidationErrors(['name' => 'The plan of Top allows 3 websites in total.']);

        // The other totals. The plan of Top is full, and Sibling uses it.
        $this->top->plan->update(['database_servers' => 1, 'dns_zones' => 1, 'networks' => 1, 'mailboxes' => 1, 'mail_storage_bytes' => 50 * self::GB]);
        $this->middle->plan->update(['networks' => 5]);
        $this->bottom->plan->update(['networks' => 5]);
        $this->databaseServerOf(Website::where('name', 'sibling.example')->sole());
        DnsZone::create(['customer_id' => $this->sibling->id, 'name' => 'sibling.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        Network::create(['customer_id' => $this->sibling->id, 'name' => 'office', 'is_default' => false]);
        $mail = MailDomain::create(['customer_id' => $this->sibling->id, 'server_id' => $server->id, 'name' => 'sibling.example', 'status' => MailDomain::ACTIVE, 'records' => []]);
        Mailbox::create(['customer_id' => $this->sibling->id, 'mail_domain_id' => $mail->id, 'local_part' => 'info', 'quota_bytes' => self::GB, 'status' => MailDomain::ACTIVE]);
        $bottom = $this->bottom->fresh()->load('plan');
        $checks = [
            'database servers' => fn () => DatabaseServers::checkLimit($bottom),
            'DNS zones' => fn () => Zones::checkLimit($bottom),
            'named networks' => fn () => Networks::checkLimit($bottom),
            'mailboxes' => fn () => MailTotals::check($bottom, self::GB),
        ];
        $allows = ['database servers' => '1 database server', 'DNS zones' => '1 DNS zone', 'named networks' => '1 named network', 'mailboxes' => '1 mailbox'];
        $expected = fn (callable $message) => array_combine(array_keys($allows), array_map($message, array_keys($allows), $allows));

        $this->as(Role::Owner, $this->bottom);
        $this->assertSame($expected(fn ($more) => "Middle has no space for more {$more}."), self::refusals($checks));
        $this->as(Role::Reseller, $this->middle);
        $this->assertSame($expected(fn ($more, $limit) => "The plan of Top allows {$limit} in total."), self::refusals($checks));
        $this->as(Role::Reseller, $this->top);
        $this->assertSame($expected(fn ($more, $limit) => "The Top plan allows {$limit} in total, for you and your customers."), self::refusals($checks));
        $this->as(Role::Administrator);
        $this->assertSame($expected(fn ($more, $limit) => "The plan of Top allows {$limit} in total."), self::refusals($checks));

        // The mail storage of the whole tree.
        $this->top->plan->update(['mailboxes' => 50, 'mail_storage_bytes' => 2 * self::GB]);
        $bottom = $this->bottom->fresh()->load('plan');
        $storage = ['storage' => fn () => MailTotals::check($bottom, 2 * self::GB)];
        $this->as(Role::Owner, $this->bottom);
        $this->assertSame(['storage' => 'Middle has no space for more mail storage.'], self::refusals($storage));
        $this->as(Role::Reseller, $this->middle);
        $this->assertSame(['storage' => 'The plan of Top allows 2 GB of mail storage in total. 1 GB is free.'], self::refusals($storage));
        $this->as(Role::Reseller, $this->top);
        $this->assertSame(['storage' => 'The Top plan allows 2 GB of mail storage in total, for you and your customers. 1 GB is free.'], self::refusals($storage));
    }

    public function test_the_account_of_a_reseller_counts_its_whole_tree(): void
    {
        $this->tree();
        $server = $this->server();
        $image = $this->image();
        $this->website($this->top, $server, $image, 'top.example');
        $this->website($this->middle, $server, $image, 'middle.example');
        $this->databaseServerOf($this->website($this->bottom, $server, $image, 'bottom.example'));
        $this->databaseServerOf($this->website($this->sibling, $server, $image, 'sibling.example'));

        $this->as(Role::Reseller, $this->top);
        $this->getJson('/api/v1/account')->assertOk()
            ->assertJsonPath('usage.websites', 4)->assertJsonPath('usage.databaseServers', 2)->assertJsonPath('usage.customers', 3);
        $this->as(Role::Reseller, $this->middle);
        $this->getJson('/api/v1/account')->assertOk()
            ->assertJsonPath('usage.websites', 2)->assertJsonPath('usage.databaseServers', 1)->assertJsonPath('usage.customers', 1);
        $this->as(Role::Owner, $this->bottom);
        $this->getJson('/api/v1/account')->assertOk()
            ->assertJsonPath('usage.websites', 1)->assertJsonPath('usage.databaseServers', 1)->assertJsonPath('usage.customers', null);
    }

    public function test_a_new_plan_of_a_reseller_must_hold_its_tree(): void
    {
        $this->tree();
        $small = $this->plan(['name' => 'Small', 'dns_zones' => 1, 'networks' => 5]);
        $tight = $this->plan(['name' => 'Tight', 'dns_zones' => 5, 'networks' => 1]);
        $roomy = $this->plan(['name' => 'Roomy', 'dns_zones' => 5, 'networks' => 5]);
        $this->top->update(['plan_ids' => [$small->id, $tight->id, $roomy->id]]);
        DnsZone::create(['customer_id' => $this->middle->id, 'name' => 'middle.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        DnsZone::create(['customer_id' => $this->bottom->id, 'name' => 'bottom.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        Network::create(['customer_id' => $this->bottom->id, 'name' => 'office', 'is_default' => false]);
        Network::create(['customer_id' => $this->bottom->id, 'name' => 'shop', 'is_default' => false]);
        $this->as(Role::Reseller, $this->top);

        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['planId' => $small->id])
            ->assertJsonValidationErrors(['planId' => 'The Small plan allows 1 DNS zone. Middle has 2.']);
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['planId' => $tight->id])
            ->assertJsonValidationErrors(['planId' => 'The Tight plan allows 1 named network. Middle has 2.']);
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['planId' => $roomy->id])->assertOk()->assertJsonPath('planId', $roomy->id);
    }

    public function test_a_reseller_acts_at_each_depth_only_as_its_rights_allow(): void
    {
        $this->tree();
        $server = $this->server();
        $image = $this->image();
        $own = $this->website($this->middle, $server, $image, 'middle.example');
        $direct = 'Only the direct reseller of this customer can change its plan or its suspension.';

        $this->as(Role::Reseller, $this->top);
        $this->patchJson("/api/v1/customers/{$this->bottom->id}", ['name' => 'Bottom Shop'])->assertOk()->assertJsonPath('name', 'Bottom Shop');
        $this->patchJson("/api/v1/customers/{$this->bottom->id}", ['planId' => $this->top->plan_id])->assertForbidden()->assertJsonPath('message', $direct);
        $this->patchJson("/api/v1/customers/{$this->bottom->id}", ['suspended' => true])->assertForbidden()->assertJsonPath('message', $direct);
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['branding' => ['name' => 'Middle Web']])->assertForbidden()
            ->assertJsonPath('message', 'Only the reseller itself or an administrator can change its brand.');
        // Only the direct reseller selects the plan of a website or a database server.
        $this->postJson('/api/v1/websites', ['name' => 'new.example', 'imageId' => $image->id, 'customerId' => $this->bottom->id, 'planId' => $this->top->plan_id])
            ->assertJsonValidationErrors(['planId' => 'Only an administrator or Middle can select the plan of a website of Bottom Shop.']);
        $this->postJson('/api/v1/database-servers', ['engine' => 'mariadb', 'customerId' => $this->bottom->id, 'planId' => $this->top->plan_id])
            ->assertJsonValidationErrors(['planId' => 'Only an administrator or Middle can select the plan of a database server of Bottom Shop.']);

        $this->as(Role::Reseller, $this->middle);
        $this->patchJson("/api/v1/customers/{$this->top->id}", ['name' => 'Mine'])->assertNotFound();
        $this->patchJson("/api/v1/customers/{$this->sibling->id}", ['name' => 'Mine'])->assertNotFound();
        $this->assertEqualsCanonicalizing(['Middle', 'Bottom Shop'], $this->getJson('/api/v1/customers')->assertOk()->json('data.*.name'));
        $this->patchJson("/api/v1/websites/{$own->id}", ['planId' => $this->sibling->plan_id])->assertForbidden()
            ->assertJsonPath('message', 'Only an administrator or Top can change the plan of your websites.');
        $this->assertSame('Top', $this->top->fresh()->name);
    }

    public function test_a_reseller_sees_the_plans_made_below_it_and_the_maker_of_its_own_plans(): void
    {
        $this->tree();
        $midSmall = $this->plan(['name' => 'Mid Small', 'reseller_id' => $this->middle->id]);
        $medium = $this->plan(['name' => 'Top Medium', 'reseller_id' => $this->top->id]);
        $extra = $this->plan(['name' => 'Extra']);
        $this->top->update(['plan_ids' => [$extra->id]]);
        $this->middle->update(['plan_id' => $medium->id, 'plan_ids' => [$extra->id]]);

        $this->as(Role::Reseller, $this->top);
        $plans = collect($this->getJson('/api/v1/plans')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame([$this->middle->id, 'Middle'], [$plans['Mid Small']['resellerId'], $plans['Mid Small']['resellerName']]);
        // Top sees the plan, but cannot give it.
        $this->addCustomer('Studio', 'owner', $midSmall->id)->assertJsonValidationErrors(['planId' => 'Select a plan that you can give to your customers.']);

        $this->as(Role::Reseller, $this->middle);
        $this->patchJson("/api/v1/plans/{$medium->id}", $this->planBody(['name' => 'Mine']))->assertForbidden()
            ->assertJsonPath('message', 'Top made this plan. You can change and delete only the plans that you made.');
        $this->patchJson("/api/v1/plans/{$extra->id}", $this->planBody(['name' => 'Mine']))->assertForbidden()
            ->assertJsonPath('message', 'Top gives you this plan. You can change and delete only the plans that you made.');
        $this->assertSame('Top Medium', $medium->fresh()->name);
    }

    public function test_the_plan_features_name_only_known_resellers(): void
    {
        $this->tree(['features' => ['staging' => false]]);
        $server = $this->server();
        $image = $this->image();
        $bottomSite = $this->website($this->bottom, $server, $image, 'bottom.example');
        $middleSite = $this->website($this->middle, $server, $image, 'middle.example');
        $topSite = $this->website($this->top, $server, $image, 'top.example');

        $this->as(Role::Owner, $this->bottom);
        $this->postJson("/api/v1/websites/{$bottomSite->id}/staging")->assertJsonValidationErrors(['plan' => 'Middle cannot give staging copies now.']);
        $this->as(Role::Reseller, $this->middle);
        $this->postJson("/api/v1/websites/{$middleSite->id}/staging")->assertJsonValidationErrors(['plan' => 'The plan of Top does not include staging copies.']);
        $this->postJson("/api/v1/websites/{$bottomSite->id}/staging")->assertJsonValidationErrors(['plan' => 'The plan of Top does not include staging copies.']);
        $this->as(Role::Reseller, $this->top);
        $this->postJson("/api/v1/websites/{$bottomSite->id}/staging")
            ->assertJsonValidationErrors(['plan' => 'Your Top plan does not include staging copies. Ask your provider for a different plan.']);
        $this->postJson("/api/v1/websites/{$topSite->id}/staging")
            ->assertJsonValidationErrors(['plan' => 'The Top plan does not include staging copies. Ask your provider for a different plan.']);

        // The plan of the website itself: who can select a different plan.
        $this->bottom->plan->update(['features' => ['staging' => false]]);
        $this->as(Role::Reseller, $this->middle);
        $this->postJson("/api/v1/websites/{$bottomSite->id}/staging")
            ->assertJsonValidationErrors(['plan' => 'The Bottom plan does not include staging copies. Select a different plan.']);
        $this->as(Role::Reseller, $this->top);
        $this->postJson("/api/v1/websites/{$bottomSite->id}/staging")
            ->assertJsonValidationErrors(['plan' => 'The Bottom plan does not include staging copies. Ask Middle for a different plan.']);
        $this->as(Role::Owner, $this->bottom);
        $this->postJson("/api/v1/websites/{$bottomSite->id}/staging")
            ->assertJsonValidationErrors(['plan' => 'The Bottom plan does not include staging copies. Ask your provider for a different plan.']);
    }

    public function test_the_brand_and_the_host_names_below_a_sub_reseller(): void
    {
        $this->tree();
        $this->dnsServer('ns1.panel.example');
        $this->dnsServer('ns2.panel.example');
        $panel = Branding::forCustomer(null);
        $this->top->update(['branding' => ['name' => 'Top Hosting', 'panelDomain' => 'panel.top.example', 'nameServers' => ['ns1.top.example', 'ns2.top.example'], 'mailHost' => 'mail.top.example']]);
        $this->middle->update(['branding' => ['name' => 'Middle Web', 'colour' => '#6d28d9']]);
        $hosts = fn (Customer $c) => array_intersect_key(Branding::forCustomer($c->fresh()), array_flip(['name', 'colour', 'panelDomain', 'nameServers', 'mailHost']));

        // The customers of Middle see the brand of Middle, and the host names of the panel: never
        // the host names of Top.
        $this->assertSame(['name' => 'Middle Web', 'colour' => '#6d28d9', 'panelDomain' => $panel['panelDomain'], 'nameServers' => ['ns1.panel.example', 'ns2.panel.example'], 'mailHost' => null], $hosts($this->bottom));
        $this->assertSame(['name' => 'Top Hosting', 'colour' => Branding::COLOUR, 'panelDomain' => 'panel.top.example', 'nameServers' => ['ns1.top.example', 'ns2.top.example'], 'mailHost' => 'mail.top.example'], $hosts($this->sibling));
        $this->assertSame('Top Hosting', Branding::forHost('panel.top.example')['name']);
        $this->middle->update(['branding' => ['name' => 'Middle Web', 'panelDomain' => 'panel.middle.example', 'nameServers' => ['ns1.middle.example', 'ns2.middle.example'], 'mailHost' => 'mail.middle.example']]);
        $this->assertSame(['panel.middle.example', ['ns1.middle.example', 'ns2.middle.example'], 'mail.middle.example'], array_values(array_intersect_key($hosts($this->bottom), array_flip(['panelDomain', 'nameServers', 'mailHost']))));

        // A change of a brand updates only the customers that see that brand.
        $this->assertEqualsCanonicalizing([$this->top->id, $this->sibling->id], Branding::brandCustomerIds($this->top));
        $this->assertEqualsCanonicalizing([$this->middle->id, $this->bottom->id], Branding::brandCustomerIds($this->middle));
        $server = $this->server();
        $image = $this->image();
        $stopped = fn (Customer $c, string $name) => $this->website($c, $server, $image, $name, ['status' => WebsiteStatus::Stopped]);
        $sites = ['top' => $stopped($this->top, 'top.example'), 'sibling' => $stopped($this->sibling, 'sibling.example'), 'middle' => $stopped($this->middle, 'middle.example'), 'bottom' => $stopped($this->bottom, 'bottom.example')];
        $jobs = app(JobDispatcher::class);
        $this->assertSame(2, EdgePages::reapply($this->top, $jobs));
        $this->assertEqualsCanonicalizing([$sites['top']->id, $sites['sibling']->id], AgentJob::where('action', AgentAction::SetWebsiteEdge->value)->pluck('website_id')->all());
        AgentJob::query()->delete();
        $this->assertSame(2, EdgePages::reapply($this->middle, $jobs));
        $this->assertEqualsCanonicalizing([$sites['middle']->id, $sites['bottom']->id], AgentJob::where('action', AgentAction::SetWebsiteEdge->value)->pluck('website_id')->all());

        $siblingZone = DnsZone::create(['customer_id' => $this->sibling->id, 'name' => 'sibling.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        $bottomZone = DnsZone::create(['customer_id' => $this->bottom->id, 'name' => 'bottom.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        app(Zones::class)->resellerNameServersChanged($this->top->fresh());
        $this->assertSame(['ns1.top.example', 'ns2.top.example'], $siblingZone->records()->where('type', 'NS')->orderBy('value')->pluck('value')->all());
        $this->assertTrue(AgentJob::where('action', AgentAction::SetDnsZones->value)->where('dns_zone_id', $siblingZone->id)->exists());
        $this->assertFalse(AgentJob::where('dns_zone_id', $bottomZone->id)->exists());
        $this->assertSame(0, $bottomZone->records()->count());
    }

    public function test_a_bucket_below_a_sub_reseller_permits_the_panel_of_each_reseller_above(): void
    {
        $this->tree();
        $this->top->update(['branding' => ['name' => 'Top Hosting', 'panelDomain' => 'panel.top.example']]);
        $this->middle->update(['branding' => ['name' => 'Middle Web', 'panelDomain' => 'panel.middle.example']]);

        // Top opens the buckets of Bottom in its own brand, so the bucket browser of each panel
        // can upload.
        $this->assertSame(['https://panel.cloudfactory.io', 'https://panel.middle.example', 'https://panel.top.example'], StorageBuckets::panelOrigins($this->bottom->fresh()));
        $this->assertSame(['https://panel.cloudfactory.io', 'https://panel.top.example'], StorageBuckets::panelOrigins($this->sibling->fresh()));
        $this->assertSame(['https://panel.cloudfactory.io', 'https://panel.middle.example', 'https://panel.top.example'], StorageBuckets::panelOrigins($this->middle->fresh()));
        $this->assertSame(['https://panel.cloudfactory.io'], StorageBuckets::panelOrigins(null));
    }

    public function test_a_reseller_starts_a_support_session_at_each_depth(): void
    {
        $this->tree();
        $target = $this->user(Role::Owner, $this->bottom);
        $staff = $this->user(Role::Reseller, $this->top);
        $secret = $this->totp($staff);
        $session = AuthController::sessionToken($staff)->plainTextToken;

        $this->withToken($session)->postJson("/api/v1/users/{$target->id}/support-session", ['reason' => 'The owner asked for help.', 'password' => 'password', 'totp' => Totp::code($secret)])
            ->assertCreated();
        // Only the direct reseller changes the users of a customer.
        $this->app['auth']->forgetGuards();
        $this->withToken($session)->postJson("/api/v1/users/{$target->id}/reset-password")->assertForbidden()
            ->assertJsonPath('message', 'A reseller can change only the users of its own customers.');
    }

    public function test_emails_go_to_the_customer_and_its_direct_reseller(): void
    {
        $this->tree();
        $this->top->update(['branding' => ['name' => 'Top Hosting']]);
        $this->middle->update(['branding' => ['name' => 'Middle Web']]);
        $owner = $this->user(Role::Owner, $this->bottom);
        $middleUser = $this->user(Role::Reseller, $this->middle);
        $this->user(Role::Reseller, $this->top);

        $values = ['resource' => 'Disk', 'website' => 'bottom.example', 'used' => '9.1 GB', 'limit' => '10 GB', 'percent' => 91, 'level' => 'warning'];
        $this->assertSame(2, app(Notifier::class)->usageAlert($this->bottom, $values, 'usage:a1:warning'));
        $this->assertEqualsCanonicalizing([$owner->id, $middleUser->id], NotificationDelivery::pluck('user_id')->all());

        // A sub-reseller is a customer of its reseller: its users get the brand of the reseller above.
        $this->assertSame($this->top->id, Senders::brandOwner($middleUser)->id);
        $this->assertSame($this->middle->id, Senders::brandOwner($owner)->id);
        app(Notifier::class)->newDevice($middleUser, 'Firefox on Linux', '203.0.113.7');
        $this->assertSame('New sign-in to Top Hosting', NotificationDelivery::where('user_id', $middleUser->id)->where('event', 'signin.new_device')->sole()->subject);
        app(Notifier::class)->newDevice($owner, 'Firefox on Linux', '203.0.113.7');
        $this->assertSame('New sign-in to Middle Web', NotificationDelivery::where('user_id', $owner->id)->where('event', 'signin.new_device')->sole()->subject);
    }

    public function test_a_transfer_between_levels_lets_only_the_direct_reseller_select_a_plan(): void
    {
        $this->tree();
        $server = $this->server(['name' => 'web-1', 'agent_features' => ['transfers']]);
        $image = $this->image();
        $shop = $this->website($this->sibling, $server, $image, 'shop.example');
        $shopDb = $this->databaseServerOf($shop, 'mariadb', ['name' => 'shop-db']);
        Database::create(['website_id' => $shop->id, 'engine' => 'mariadb', 'name' => $shop->unix_user.'_shop', 'database_server_id' => $shopDb->id]);
        $transfer = fn (Website $website, Customer $to, array $body = []) => $this->postJson("/api/v1/websites/{$website->id}/transfer", ['customerId' => $to->id] + $body);

        $this->as(Role::Reseller, $this->top);
        $transfer($shop, $this->bottom, ['planId' => $this->top->plan_id])->assertJsonValidationErrors(['planId' => 'Only an administrator or Middle can select the plan of a website of Bottom. Leave out the plan: the website keeps its plan, or gets the plan of Bottom.']);
        // Middle cannot give the Sibling plan: the website gets the plan of Bottom, and so does
        // its database server.
        $transfer($shop, $this->bottom)->assertAccepted()->assertJsonPath('website.customerId', $this->bottom->id);
        $this->assertSame($this->bottom->plan_id, $shop->fresh()->plan_id);
        $this->assertSame([$this->bottom->id, $this->bottom->plan_id], [$shopDb->fresh()->customer_id, $shopDb->fresh()->plan_id]);

        // Middle can give the Shared plan: the website keeps it. Its staging copy has the Sibling
        // plan, which Middle cannot give: the copy gets the plan of the website.
        $shared = $this->plan(['name' => 'Shared']);
        $this->top->update(['plan_ids' => [$shared->id]]);
        $this->middle->update(['plan_ids' => [$shared->id]]);
        $blog = $this->website($this->sibling, $server, $image, 'blog.example', ['plan_id' => $shared->id]);
        $copy = $this->website($this->sibling, $server, $image, 'staging.blog.example', ['staging_of' => $blog->id]);
        $transfer($blog, $this->bottom)->assertAccepted()->assertJsonPath('moved.websites', ['blog.example', 'staging.blog.example']);
        $this->assertSame($shared->id, $blog->fresh()->plan_id);
        $this->assertSame([$this->bottom->id, $shared->id], [$copy->fresh()->customer_id, $copy->fresh()->plan_id]);

        // The direct reseller selects a plan that it can give. Its own account is not below it,
        // so it transfers only between the customers below it.
        $own = $this->website($this->middle, $server, $image, 'middle.example');
        $neighbour = $this->customer($this->plan(['name' => 'Neighbour']), ['name' => 'Neighbour', 'email' => 'it@neighbour.example', 'reseller_id' => $this->middle->id]);
        $neighbourSite = $this->website($neighbour, $server, $image, 'neighbour.example');
        $this->as(Role::Reseller, $this->middle);
        $transfer($own, $this->bottom, ['planId' => $shared->id])->assertForbidden()->assertJsonPath('message', 'A reseller can transfer a website only between the customers below it.');
        $transfer($neighbourSite, $this->bottom, ['planId' => $shared->id])->assertAccepted();
        $this->assertSame([$this->bottom->id, $shared->id], [$neighbourSite->fresh()->customer_id, $neighbourSite->fresh()->plan_id]);
    }

    public function test_the_audit_entry_of_a_transfer_names_only_the_customers_that_the_reader_knows(): void
    {
        $this->tree();
        $server = $this->server(['name' => 'web-1', 'agent_features' => ['transfers']]);
        $image = $this->image();
        $shop = $this->website($this->sibling, $server, $image, 'shop.example');
        $own = $this->website($this->middle, $server, $image, 'middle.example');
        // The targets of the transfers in the audit log, for a new user of the customer.
        $entries = function (Role $role, Customer $customer): array {
            $this->as($role, $customer);

            return collect($this->getJson('/api/v1/audit')->assertOk()->json('data'))->where('action', 'Transferred website')->pluck('target')->sort()->values()->all();
        };

        // Sibling and Bottom are in different branches. Each log names only its own customer.
        $this->as(Role::Reseller, $this->top);
        $this->postJson("/api/v1/websites/{$shop->id}/transfer", ['customerId' => $this->bottom->id])->assertAccepted();
        $this->assertSame(['shop.example from Sibling to a different account', 'shop.example from a different account to Bottom'], $entries(Role::Reseller, $this->top));
        $this->assertSame(['shop.example from a different account to Bottom'], $entries(Role::Reseller, $this->middle));
        $this->assertSame(['shop.example from a different account to Bottom'], $entries(Role::Owner, $this->bottom));
        $this->assertSame(['shop.example from Sibling to a different account'], $entries(Role::Owner, $this->sibling));

        // Bottom is below Middle, and Middle is the provider of Bottom: both logs name both. The
        // account of Middle is not below Middle, so Top transfers the website.
        $this->as(Role::Reseller, $this->top);
        $this->postJson("/api/v1/websites/{$own->id}/transfer", ['customerId' => $this->bottom->id])->assertAccepted();
        $this->assertSame(['middle.example from Middle to Bottom', 'middle.example from Middle to Bottom', 'shop.example from a different account to Bottom'], $entries(Role::Reseller, $this->middle));
        $this->assertSame(['middle.example from Middle to Bottom', 'shop.example from a different account to Bottom'], $entries(Role::Owner, $this->bottom));
    }

    public function test_a_customer_cannot_be_below_itself(): void
    {
        $this->tree();
        $refusal = function (callable $change): ?string {
            try {
                $change();

                return null;
            } catch (\LogicException $e) {
                return $e->getMessage();
            }
        };

        $this->assertSame('A customer cannot be below itself.', $refusal(fn () => $this->top->fresh()->update(['reseller_id' => $this->middle->id])));
        $this->assertSame('A customer cannot be below itself.', $refusal(fn () => $this->middle->fresh()->update(['reseller_id' => $this->middle->id])));
        $this->assertSame('The reseller of a customer must be a reseller.', $refusal(fn () => $this->middle->fresh()->update(['reseller_id' => $this->sibling->id])));
        $this->assertSame('The reseller of a customer must be a reseller.', $refusal(fn () => $this->customer(null, ['name' => 'New', 'reseller_id' => $this->bottom->id])));
        $this->assertNull($this->top->fresh()->reseller_id);
        $this->assertSame($this->top->id, $this->middle->fresh()->reseller_id);

        // A loop in bad data: the reads of the tree stop.
        $extra = $this->plan(['name' => 'Extra']);
        $this->top->update(['plan_ids' => [$extra->id]]);
        $this->middle->update(['plan_ids' => [$extra->id]]);
        DB::table('customers')->where('id', $this->top->id)->update(['reseller_id' => $this->middle->id]);
        $this->as(Role::Administrator);
        $this->getJson('/api/v1/customers')->assertOk()->assertJsonCount(4, 'data');
    }

    public function test_a_suspension_reaches_the_whole_tree(): void
    {
        $this->tree();
        $website = $this->website($this->bottom, $this->server(), $this->image(), 'bottom.example');
        $this->user(Role::Reseller, $this->middle);

        $this->as(Role::Reseller, $this->top);
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['suspended' => true])->assertOk();
        $this->assertSame(WebsiteStatus::Stopping, $website->fresh()->status);
        $this->assertTrue($this->bottom->fresh()->isSuspended());

        // Middle cannot lift its own suspension.
        $this->as(Role::Reseller, $this->middle);
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['suspended' => false])->assertForbidden();
        $this->assertTrue($this->middle->fresh()->suspended);
    }

    public function test_customers_cannot_be_deleted_and_keep_their_role(): void
    {
        $this->tree();
        $this->as(Role::Administrator);

        $this->deleteJson("/api/v1/customers/{$this->middle->id}")->assertStatus(405);
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['role' => 'owner', 'name' => 'Middle Ltd'])->assertOk()->assertJsonPath('role', 'reseller');
        $this->assertSame('reseller', $this->middle->fresh()->role);
    }

    public function test_a_support_member_of_a_reseller_adds_a_sub_reseller_but_cannot_make_plans(): void
    {
        $this->tree();
        $member = $this->user(Role::Reseller, $this->top);
        $member->update(['team_role' => TeamRole::Support]);
        $this->totp($member);
        $token = AuthController::sessionToken($member)->plainTextToken;
        $extra = $this->plan(['name' => 'Extra']);
        $this->top->update(['plan_ids' => [$extra->id]]);

        $studio = $this->withToken($token)->postJson('/api/v1/customers', ['name' => 'Studio', 'email' => 'studio@customer.example', 'role' => 'reseller', 'planId' => $this->top->plan_id])
            ->assertCreated()->json('id');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->patchJson("/api/v1/customers/{$studio}", ['allowedPlanIds' => [$extra->id]])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/plans', $this->planBody())->assertForbidden();
        $this->assertSame(0, Plan::whereNotNull('reseller_id')->count());
    }

    public function test_the_demo_has_two_levels_of_resellers(): void
    {
        $this->seed(DemoSeeder::class);
        $northwind = Customer::where('name', 'Northwind Agency')->sole();
        $fjord = Customer::where('name', 'Fjord Web Studio')->sole();
        $birch = Customer::where('name', 'Birch Florist')->sole();

        $this->assertSame([$northwind->id, 'reseller'], [$fjord->reseller_id, $fjord->role]);
        $this->assertSame([$fjord->id, 'Fjord Mini'], [$birch->reseller_id, $birch->plan->name]);
        $this->assertSame($fjord->id, $birch->plan->reseller_id);
        $this->actingWith(User::where('email', 'reseller@example.com')->sole());
        $this->assertContains('birchflorist.example.org', $this->getJson('/api/v1/websites?perPage=100')->assertOk()->json('data.*.name'));
        $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('usage.customers', 4);
    }
}
