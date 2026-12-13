<?php

namespace Tests\Feature;

use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\Import;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Plans\PlanFeatures;
use App\Plans\PlanLimit;
use App\Services\Imports\Planner;
use App\Services\JobOutcome;
use Tests\TestCase;

/**
 * The plans that resellers make (docs/plans.md#plans-of-a-reseller). A reseller makes plans for
 * the customers below it, and each plan must fit in the plan of the reseller. Only the customers
 * below the reseller can have the plan. The mailboxes and the mail storage of the customers
 * below a reseller count against the plan of the reseller.
 */
class ResellerPlansTest extends TestCase
{
    private const MB = 1024 ** 2;

    private const GB = 1024 ** 3;

    /** The limits of each website of the plans of the test helper plan(). */
    private const LIMITS = ['vcpus' => 2, 'memoryBytes' => 2 * self::GB, 'diskBytes' => 20 * self::GB, 'diskIoBytesPerSecond' => 50 * self::MB, 'processes' => 100];

    private Customer $reseller;

    /** The reseller Northwind Agency with the Agency plan, and a customer of the reseller. */
    private function northwind(array $plan = []): Customer
    {
        $this->reseller = $this->customer($this->plan(['name' => 'Agency'] + $plan), ['name' => 'Northwind Agency', 'email' => 'ops@northwind.example', 'role' => 'reseller']);

        return $this->customer($this->reseller->plan, ['name' => 'Corner Bakery', 'email' => 'hello@bakery.example', 'reseller_id' => $this->reseller->id]);
    }

    /** A plan that a reseller made. */
    private function planOf(Customer $reseller, string $name = 'Northwind Small'): Plan
    {
        return $this->plan(['name' => $name, 'websites' => 2, 'reseller_id' => $reseller->id, 'limits' => ['vcpus' => 1] + self::LIMITS]);
    }

    /** The body of a request for a plan that fits in the plan of the test helper plan(). */
    private function body(array $changes = [], array $limits = []): array
    {
        return $changes + [
            'name' => 'Northwind Small', 'websites' => 5, 'mailboxes' => 5, 'databases' => 5, 'phpExtensions' => ['opcache', 'gd'],
            'limits' => $limits + ['vcpus' => 1, 'memoryBytes' => self::GB, 'diskBytes' => 10 * self::GB, 'diskIoBytesPerSecond' => 20 * self::MB, 'processes' => 50],
            'databaseServers' => 2, 'mailStorageBytes' => 5 * self::GB, 'dnsZones' => 3, 'networks' => 0,
            'databaseLimits' => ['vcpus' => 1, 'memoryBytes' => 512 * self::MB, 'diskBytes' => 5 * self::GB],
        ];
    }

    public function test_a_reseller_makes_and_changes_a_plan_for_its_customers(): void
    {
        $this->northwind();
        $this->actingWith($this->user(Role::Reseller, $this->reseller));

        $response = $this->postJson('/api/v1/plans', $this->body())->assertCreated()
            ->assertJsonPath('resellerId', $this->reseller->id)
            ->assertJsonPath('resellerName', 'Northwind Agency')
            ->assertJsonPath('websites', 5);
        $plan = Plan::findOrFail($response->json('id'));
        $this->assertSame($this->reseller->id, $plan->reseller_id);
        $entry = AuditEntry::where('action', 'Created plan')->sole();
        $this->assertSame('Northwind Small', $entry->target);
        $this->assertSame($this->reseller->id, $entry->customer_id);

        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body(['websites' => 6]))->assertOk()->assertJsonPath('websites', 6);
        $this->assertSame($this->reseller->id, AuditEntry::where('action', 'Changed plan')->sole()->customer_id);
    }

    public function test_a_plan_of_a_reseller_uses_the_server_group_of_the_plan_of_the_reseller(): void
    {
        $group = ServerGroup::create(['name' => 'Northwind servers', 'reserved' => true]);
        $customer = $this->northwind(['server_group_id' => $group->id]);
        $small = $this->planOf($this->reseller);
        $customer->update(['plan_id' => $small->id]);
        $this->server(['name' => 'web-outside']);
        $inside = $this->server(['name' => 'web-inside', 'server_group_id' => $group->id]);
        $image = $this->image();

        $this->assertSame($group->id, $small->placementGroupId());
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->postJson('/api/v1/websites', ['name' => 'shop.bakery.example', 'imageId' => $image->id])->assertAccepted()
            ->assertJsonPath('website.serverId', $inside->id);
    }

    public function test_only_an_administrator_sees_the_server_group_of_a_plan(): void
    {
        $group = ServerGroup::create(['name' => 'Northwind servers', 'reserved' => true]);
        $customer = $this->northwind(['server_group_id' => $group->id]);
        $agency = $this->reseller->plan_id;

        $this->actingWith($this->user());
        $this->assertSame([$group->id], collect($this->getJson('/api/v1/plans')->assertOk()->json('data'))->where('id', $agency)->pluck('serverGroupId')->all());
        // The resellers and the owners do not see the server groups (docs/server-groups.md).
        foreach ([[Role::Reseller, $this->reseller], [Role::Owner, $customer]] as [$role, $of]) {
            $this->actingWith($this->user($role, $of));
            $this->assertSame([null], collect($this->getJson('/api/v1/plans')->assertOk()->json('data'))->where('id', $agency)->pluck('serverGroupId')->all(), $role->value);
            $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('plan.id', $agency)->assertJsonPath('plan.serverGroupId', null);
        }
    }

    public function test_a_plan_of_a_reseller_has_no_server_group_of_its_own(): void
    {
        $group = ServerGroup::create(['name' => 'Europe']);
        $this->northwind();
        $this->actingWith($this->user(Role::Reseller, $this->reseller));
        $this->postJson('/api/v1/plans', $this->body(['serverGroupId' => $group->id]))->assertUnprocessable()
            ->assertJsonValidationErrors(['serverGroupId' => 'A plan of a reseller has no server group of its own.']);
        $this->assertSame(0, Plan::whereNotNull('reseller_id')->count());

        $small = $this->planOf($this->reseller);
        $this->actingWith($this->user());
        $this->patchJson("/api/v1/plans/{$small->id}", $this->body(['serverGroupId' => $group->id]))->assertUnprocessable()
            ->assertJsonValidationErrors('serverGroupId');
        $this->patchJson("/api/v1/plans/{$small->id}", $this->body(['serverGroupId' => null]))->assertOk()
            ->assertJsonPath('serverGroupId', null);
    }

    public function test_a_plan_of_the_provider_has_no_reseller(): void
    {
        $this->actingWith($this->user());

        $this->postJson('/api/v1/plans', $this->body(['name' => 'Huge', 'websites' => 500]))->assertCreated()
            ->assertJsonPath('resellerId', null)->assertJsonPath('resellerName', null);
    }

    public function test_each_value_of_a_plan_of_a_reseller_must_fit_in_the_plan_of_the_reseller(): void
    {
        $this->northwind([
            'mail_storage_bytes' => 5 * self::GB,
            'limits' => self::LIMITS + ['diskIops' => 1000, 'inodes' => 200000, 'bandwidthBytes' => 100 * self::GB],
            'database_limits' => ['vcpus' => 1, 'memoryBytes' => self::GB, 'diskBytes' => 10 * self::GB],
            'features' => ['terminal' => false],
        ]);
        $this->actingWith($this->user(Role::Reseller, $this->reseller));

        // A request with too much in each field. It omits the features and the mail storage:
        // a new plan then gets the terminal and 10 GB of mail storage, which do not fit.
        $body = $this->body(['websites' => 11, 'phpExtensions' => ['opcache', 'imagick'], 'databaseLimits' => ['vcpus' => 1, 'memoryBytes' => 2 * self::GB, 'diskBytes' => 5 * self::GB]], ['vcpus' => 3, 'diskIops' => 2000]);
        unset($body['mailStorageBytes']);
        $response = $this->postJson('/api/v1/plans', $body)->assertUnprocessable()->assertJsonValidationErrors([
            'websites', 'mailStorageBytes', 'limits.vcpus', 'limits.diskIops', 'limits.inodes', 'limits.bandwidthBytes', 'databaseLimits.memoryBytes', 'phpExtensions', 'features.terminal',
        ]);
        $this->assertSame('Your plan allows 10 websites.', $response->json('errors.websites.0'));
        $this->assertSame('Your plan allows 5 GB of mail storage.', $response->json('errors.mailStorageBytes.0'));
        $this->assertSame('Your plan allows 2 vCPU for each website.', $response->json('errors')['limits.vcpus'][0]);
        $this->assertSame('Your plan allows 1,000 disk operations each second (IOPS) for each website.', $response->json('errors')['limits.diskIops'][0]);
        // 0 is no limit, or the limit from the disk space: more than the plan of the reseller allows.
        $this->assertSame('Your plan allows 200,000 files for each website. Enter a limit: 0 is the limit from the disk space.', $response->json('errors')['limits.inodes'][0]);
        $this->assertSame('Your plan allows 100 GB of traffic each month for each website. Enter a limit: 0 is no limit.', $response->json('errors')['limits.bandwidthBytes'][0]);
        $this->assertSame('Your plan allows 1 GB of memory for each database server.', $response->json('errors')['databaseLimits.memoryBytes'][0]);
        $this->assertSame('Your plan does not include the PHP extension imagick.', $response->json('errors.phpExtensions.0'));
        $this->assertSame('Your plan does not include the web terminal and commands.', $response->json('errors')['features.terminal'][0]);
        $this->assertSame(1, Plan::count());
        // The message names a switch in a sentence: the switch is off by default in the plan of the reseller.
        $response = $this->postJson('/api/v1/plans', $this->body(['features' => ['container_images' => true, 'terminal' => false]]))->assertUnprocessable();
        $this->assertSame('Your plan does not include own container images.', $response->json('errors')['features.container_images'][0]);

        // The same plan in the limits of the plan of the reseller.
        $this->postJson('/api/v1/plans', $this->body(['features' => ['terminal' => false]], ['diskIops' => 1000, 'inodes' => 100000, 'bandwidthBytes' => 50 * self::GB]))->assertCreated();
    }

    public function test_the_files_of_a_plan_fit_in_the_limit_from_the_disk_space_of_the_reseller(): void
    {
        // The Agency plan has 20 GB of disk space and 0 files: 5,242,880 files for each website.
        $this->northwind();
        $this->actingWith($this->user(Role::Reseller, $this->reseller));

        $this->postJson('/api/v1/plans', $this->body([], ['inodes' => 2000000000]))
            ->assertJsonValidationErrors(['limits.inodes' => 'Your plan allows 5,242,880 files for each website (the limit from its disk space).']);
        $this->postJson('/api/v1/plans', $this->body(['name' => 'Most files'], ['inodes' => 5242880]))->assertCreated();
        // 0 is the limit from the disk space of the plan, which is not larger.
        $this->postJson('/api/v1/plans', $this->body(['name' => 'Disk files'], ['inodes' => 0]))->assertCreated();
    }

    public function test_the_message_gives_the_exact_vcpus_of_the_plan_of_the_reseller(): void
    {
        $this->northwind(['limits' => ['vcpus' => 0.125] + self::LIMITS]);
        $this->actingWith($this->user(Role::Reseller, $this->reseller));

        $response = $this->postJson('/api/v1/plans', $this->body([], ['vcpus' => 0.13]))->assertUnprocessable();
        $this->assertSame('Your plan allows 0.125 vCPU for each website.', $response->json('errors')['limits.vcpus'][0]);
    }

    public function test_a_change_checks_the_values_that_the_plan_keeps(): void
    {
        $this->northwind(['dns_zones' => 2]);
        $plan = $this->planOf($this->reseller);
        $plan->update(['dns_zones' => 2]);
        $this->actingWith($this->user(Role::Reseller, $this->reseller));
        $body = $this->body();
        unset($body['dnsZones']);

        // The plan keeps its 2 DNS zones, which fit.
        $this->patchJson("/api/v1/plans/{$plan->id}", $body)->assertOk()->assertJsonPath('dnsZones', 2);
        $this->patchJson("/api/v1/plans/{$plan->id}", ['dnsZones' => 3] + $body)->assertJsonValidationErrors(['dnsZones' => 'Your plan allows 2 DNS zones.']);
    }

    public function test_a_limit_of_a_plan_feature_must_fit_in_the_plan_of_the_reseller(): void
    {
        PlanFeatures::use([new class extends PlanLimit
        {
            public function key(): string
            {
                return 'buckets';
            }

            public function label(): string
            {
                return 'Storage buckets';
            }

            public function description(): string
            {
                return 'The buckets of a customer.';
            }

            public function default(): int
            {
                return 0;
            }
        }]);
        try {
            $this->northwind(['features' => ['buckets' => 3]]);
            $this->actingWith($this->user(Role::Reseller, $this->reseller));

            $this->postJson('/api/v1/plans', $this->body(['features' => ['buckets' => 4]]))
                ->assertJsonValidationErrors(['features.buckets' => 'Your plan sets the limit "Storage buckets" to 3.']);
            $this->postJson('/api/v1/plans', $this->body(['features' => ['buckets' => 3]]))->assertCreated();
        } finally {
            PlanFeatures::use(null);
        }
    }

    public function test_a_reseller_changes_and_deletes_only_its_own_plans(): void
    {
        $this->northwind();
        $agency = $this->reseller->plan;
        $other = $this->customer($this->plan(['name' => 'Other Agency']), ['name' => 'Other Hosting', 'role' => 'reseller']);
        $theirs = $this->planOf($other, 'Other Small');
        $this->actingWith($this->user(Role::Reseller, $this->reseller));

        // The plan of the reseller itself is a plan of its provider.
        $this->patchJson("/api/v1/plans/{$agency->id}", $this->body())->assertForbidden()
            ->assertJsonPath('message', 'Your provider made this plan. You can change and delete only the plans that you made.');
        $this->deleteJson("/api/v1/plans/{$agency->id}")->assertForbidden();
        // A plan of a different reseller is not visible, as a plan that does not exist.
        $this->patchJson("/api/v1/plans/{$theirs->id}", $this->body())->assertNotFound();
        $this->deleteJson("/api/v1/plans/{$theirs->id}")->assertNotFound();
        $this->patchJson('/api/v1/plans/01JZZZZZZZZZZZZZZZZZZZZZZZ', $this->body())->assertNotFound();
        $this->assertSame('Agency', $agency->fresh()->name);
        $this->assertNotNull($theirs->fresh());
    }

    public function test_a_reseller_cannot_change_a_plan_that_a_reseller_below_it_made(): void
    {
        // Top (reseller) > Middle (reseller, made the Mid Small plan) > Bottom (owner with Mid Small).
        $top = $this->customer($this->plan(['name' => 'Top']), ['name' => 'Top', 'role' => 'reseller']);
        $middle = $this->customer($top->plan, ['name' => 'Middle', 'role' => 'reseller', 'reseller_id' => $top->id]);
        $small = $this->planOf($middle, 'Mid Small');
        $this->customer($small, ['name' => 'Bottom', 'reseller_id' => $middle->id]);
        $this->actingWith($this->user(Role::Reseller, $top));

        $this->patchJson("/api/v1/plans/{$small->id}", $this->body())->assertForbidden()
            ->assertJsonPath('message', 'Middle made this plan. You can change and delete only the plans that you made.');
        $this->deleteJson("/api/v1/plans/{$small->id}")->assertForbidden();
        $this->assertNotNull($small->fresh());
    }

    public function test_a_reseller_changes_plans_60_times_in_one_hour(): void
    {
        $this->northwind();
        $this->actingWith($this->user(Role::Reseller, $this->reseller));

        for ($i = 0; $i < 60; $i++) {
            $this->deleteJson('/api/v1/plans/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
        }
        $this->postJson('/api/v1/plans', $this->body())->assertStatus(429);
        $this->assertSame(1, Plan::count());
        // An administrator has no limit.
        $this->actingWith($this->user());
        $this->postJson('/api/v1/plans', $this->body())->assertCreated();
    }

    public function test_an_owner_cannot_make_or_change_a_plan(): void
    {
        $customer = $this->northwind();
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->postJson('/api/v1/plans', $this->body())->assertForbidden();
        $this->patchJson("/api/v1/plans/{$customer->plan_id}", $this->body())->assertForbidden();
        $this->deleteJson("/api/v1/plans/{$customer->plan_id}")->assertForbidden();
        // The answer is the same for a plan that does not exist and for a plan of a reseller: it
        // does not tell which plans exist.
        $theirs = $this->planOf($this->customer($this->plan(['name' => 'Other Agency']), ['name' => 'Other Hosting', 'role' => 'reseller']), 'Other Small');
        foreach (['01JZZZZZZZZZZZZZZZZZZZZZZZ', $theirs->id] as $id) {
            $this->patchJson("/api/v1/plans/{$id}", $this->body())->assertForbidden();
            $this->deleteJson("/api/v1/plans/{$id}")->assertForbidden();
        }
        $this->assertSame(3, Plan::count());
    }

    public function test_an_administrator_changes_a_plan_of_a_reseller_in_the_limits_of_the_reseller(): void
    {
        $this->northwind();
        $plan = $this->planOf($this->reseller);
        $this->actingWith($this->user());

        $this->getJson('/api/v1/plans')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.name', 'Northwind Small')->assertJsonPath('data.1.resellerName', 'Northwind Agency');
        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body([], ['vcpus' => 4]))
            ->assertJsonValidationErrors(['limits.vcpus' => 'The plan of the reseller allows 2 vCPU for each website.']);
        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body(['websites' => 8]))->assertOk()
            ->assertJsonPath('websites', 8)->assertJsonPath('resellerId', $this->reseller->id);
    }

    public function test_the_plan_of_a_reseller_cannot_become_smaller_than_the_plans_that_it_made(): void
    {
        $this->northwind();
        $agency = $this->reseller->plan;
        $this->planOf($this->reseller);
        $small = $this->plan(['name' => 'Tiny', 'limits' => ['vcpus' => 0.5] + self::LIMITS]);
        $message = 'The Northwind Small plan of Northwind Agency does not fit in the Agency plan. Northwind Agency or an administrator must change the Northwind Small plan first.';
        $this->actingWith($this->user());

        $body = fn (array $limits) => ['name' => 'Agency', 'websites' => 10, 'mailboxes' => 10, 'databases' => 10, 'phpExtensions' => $agency->php_extensions, 'limits' => $limits + self::LIMITS];

        // Northwind Small has 1 vCPU for each website.
        $response = $this->patchJson("/api/v1/plans/{$agency->id}", $body(['vcpus' => 0.5]))->assertJsonValidationErrors(['limits.vcpus' => $message]);
        $this->assertSame(['limits.vcpus'], array_keys($response->json('errors')));
        $this->patchJson("/api/v1/customers/{$this->reseller->id}", ['planId' => $small->id])
            ->assertJsonValidationErrors(['planId' => 'The Northwind Small plan of Northwind Agency does not fit in the Tiny plan. Northwind Agency or an administrator must change the Northwind Small plan first.']);
        $this->assertSame(2, $agency->fresh()->limits['vcpus']);
        $this->patchJson("/api/v1/plans/{$agency->id}", $body(['vcpus' => 1]))->assertOk();
    }

    public function test_each_role_sees_its_plans(): void
    {
        $customer = $this->northwind();
        $agency = $this->reseller->plan;
        $small = $this->planOf($this->reseller);
        $other = $this->customer($this->plan(['name' => 'Other Agency']), ['name' => 'Other Hosting', 'role' => 'reseller']);
        $this->planOf($other, 'Other Small');
        $this->plan(['name' => 'Starter']);
        $customer->update(['plan_id' => $small->id]);
        $names = fn () => collect($this->getJson('/api/v1/plans')->assertOk()->json('data'))->pluck('name')->all();

        $this->actingWith($this->user());
        $this->assertSame(['Agency', 'Northwind Small', 'Other Agency', 'Other Small', 'Starter'], $names());
        // A reseller sees its own plan, the plans that it made and the plans of its customers.
        $this->actingWith($this->user(Role::Reseller, $this->reseller));
        $this->assertSame(['Agency', 'Northwind Small'], $names());
        $this->reseller->update(['plan_ids' => [Plan::where('name', 'Starter')->value('id')]]);
        $this->actingWith($this->user(Role::Reseller, $this->reseller));
        $this->assertSame(['Agency', 'Northwind Small', 'Starter'], $names());
        // An owner sees only its own plan.
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->assertSame(['Northwind Small'], $names());
        $this->assertNotNull($agency);
    }

    public function test_an_owner_does_not_see_a_reseller_above_its_provider(): void
    {
        // Top (reseller) > Middle (reseller) > Bottom (owner with Top Small, a plan of Top), and
        // Middle > Corner (owner with Mid Small, a plan of Middle).
        $top = $this->customer($this->plan(['name' => 'Top']), ['name' => 'Top Wholesale', 'role' => 'reseller']);
        $middle = $this->customer($top->plan, ['name' => 'Middle Brand', 'role' => 'reseller', 'reseller_id' => $top->id]);
        $topSmall = $this->planOf($top, 'Top Small');
        $bottom = $this->customer($topSmall, ['name' => 'Bottom', 'reseller_id' => $middle->id]);
        $corner = $this->customer($this->planOf($middle, 'Mid Small'), ['name' => 'Corner', 'reseller_id' => $middle->id]);

        $this->actingWith($this->user(Role::Owner, $bottom));
        $this->getJson('/api/v1/plans')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Top Small')
            ->assertJsonPath('data.0.resellerId', null)->assertJsonPath('data.0.resellerName', null);
        $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('provider.name', 'Middle Brand')
            ->assertJsonPath('plan.resellerId', null)->assertJsonPath('plan.resellerName', null);
        // The own provider of the owner made the plan.
        $this->actingWith($this->user(Role::Owner, $corner));
        $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('plan.resellerName', 'Middle Brand');
        // Middle sees Top, its own provider. Top sees the plans of its tree with their makers.
        $this->actingWith($this->user(Role::Reseller, $middle));
        $plans = collect($this->getJson('/api/v1/plans')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame('Top Wholesale', $plans['Top Small']['resellerName']);
        $this->assertSame($middle->id, $plans['Mid Small']['resellerId']);
        $this->actingWith($this->user(Role::Reseller, $top));
        $plans = collect($this->getJson('/api/v1/plans')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame(['Middle Brand', 'Top Wholesale'], [$plans['Mid Small']['resellerName'], $plans['Top Small']['resellerName']]);
    }

    public function test_a_reseller_gives_its_plan_to_its_customers_and_their_websites(): void
    {
        $customer = $this->northwind();
        $plan = $this->planOf($this->reseller);
        $website = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user(Role::Reseller, $this->reseller));

        $this->postJson('/api/v1/customers', ['name' => 'Harbour Books', 'email' => 'it@books.example', 'role' => 'owner', 'planId' => $plan->id])->assertCreated()
            ->assertJsonPath('planId', $plan->id)->assertJsonPath('resellerId', $this->reseller->id);
        $this->patchJson("/api/v1/customers/{$customer->id}", ['planId' => $plan->id])->assertOk()->assertJsonPath('planId', $plan->id);
        $this->patchJson("/api/v1/websites/{$website->id}", ['planId' => $plan->id])->assertOk();
        $this->assertSame($plan->id, $website->fresh()->plan_id);
        // The reseller cannot give its plan to itself.
        $this->patchJson("/api/v1/customers/{$this->reseller->id}", ['planId' => $plan->id])->assertForbidden();
    }

    public function test_a_plan_of_a_reseller_is_only_for_the_customers_below_that_reseller(): void
    {
        $customer = $this->northwind();
        $plan = $this->planOf($this->reseller);
        $other = $this->customer($this->plan(['name' => 'Other Agency']), ['name' => 'Other Hosting', 'role' => 'reseller']);
        $theirs = $this->customer($other->plan, ['name' => 'Their Customer', 'reseller_id' => $other->id]);
        $direct = $this->customer($this->plan(['name' => 'Starter']), ['name' => 'Acme Ltd']);
        $website = $this->website($direct, $this->server(), $this->image());
        $message = 'Northwind Agency made the Northwind Small plan. Only the customers of Northwind Agency can have it.';

        // A different reseller cannot give it.
        $this->actingWith($this->user(Role::Reseller, $other));
        $this->patchJson("/api/v1/customers/{$theirs->id}", ['planId' => $plan->id])->assertJsonValidationErrors('planId');
        // An administrator cannot give it to a customer outside the tree of the reseller.
        $this->actingWith($this->user());
        $this->patchJson("/api/v1/customers/{$theirs->id}", ['planId' => $plan->id])->assertJsonValidationErrors(['planId' => $message]);
        $this->patchJson("/api/v1/customers/{$direct->id}", ['planId' => $plan->id])->assertJsonValidationErrors(['planId' => $message]);
        $this->patchJson("/api/v1/customers/{$this->reseller->id}", ['planId' => $plan->id])->assertJsonValidationErrors(['planId' => $message]);
        $this->postJson('/api/v1/customers', ['name' => 'New', 'email' => 'new@example.com', 'role' => 'owner', 'planId' => $plan->id])->assertJsonValidationErrors(['planId' => $message]);
        $this->patchJson("/api/v1/customers/{$other->id}", ['allowedPlanIds' => [$plan->id]])->assertJsonValidationErrors(['allowedPlanIds.0' => $message]);
        $this->patchJson("/api/v1/websites/{$website->id}", ['planId' => $plan->id])->assertJsonValidationErrors(['planId' => $message]);
        $this->postJson('/api/v1/database-servers', ['engine' => 'mariadb', 'customerId' => $direct->id, 'planId' => $plan->id])->assertJsonValidationErrors(['planId' => $message]);
        $this->assertSame($direct->plan_id, $direct->fresh()->plan_id);
        $this->assertSame($direct->plan_id, $website->fresh()->plan_id);
        // A customer of the reseller can have it.
        $this->patchJson("/api/v1/customers/{$customer->id}", ['planId' => $plan->id])->assertOk();
    }

    public function test_a_plan_in_use_cannot_be_deleted(): void
    {
        $customer = $this->northwind();
        $plan = $this->planOf($this->reseller);
        $customer->update(['plan_id' => $plan->id]);
        $website = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user(Role::Reseller, $this->reseller));

        $this->deleteJson("/api/v1/plans/{$plan->id}")->assertUnprocessable()
            ->assertJsonValidationErrors(['plan' => 'The Northwind Small plan has 2 users: 1 customer and 1 website. Give them a different plan, and then delete this plan.']);
        $website->update(['plan_id' => $this->reseller->plan_id]);
        $customer->update(['plan_id' => $this->reseller->plan_id]);
        $this->deleteJson("/api/v1/plans/{$plan->id}")->assertNoContent();
        $this->assertNull($plan->fresh());
        $this->assertSame($this->reseller->id, AuditEntry::where('action', 'Deleted plan')->sole()->customer_id);

        // A plan that an administrator gave to a reseller is in use too.
        $starter = $this->plan(['name' => 'Starter']);
        $this->reseller->update(['plan_ids' => [$starter->id]]);
        $this->actingWith($this->user());
        $this->deleteJson("/api/v1/plans/{$starter->id}")->assertJsonValidationErrors(['plan' => 'The Starter plan has 1 user: 1 reseller can give it. Give them a different plan, and then delete this plan.']);
    }

    public function test_a_plan_that_an_open_change_of_a_database_server_needs_cannot_be_deleted(): void
    {
        $customer = $this->northwind();
        $one = $this->planOf($this->reseller, 'Northwind One');
        $two = $this->planOf($this->reseller, 'Northwind Two');
        $two->update(['database_limits' => ['vcpus' => 0.5, 'memoryBytes' => 512 * self::MB, 'diskBytes' => 2 * self::GB]]);
        $server = $this->databaseServerOf($this->website($customer, $this->server(), $this->image()), 'mariadb', ['plan_id' => $one->id]);
        $this->actingWith($this->user(Role::Reseller, $this->reseller));

        // When the job of the change fails, the database server goes back to the plan One.
        $jobId = $this->patchJson("/api/v1/database-servers/{$server->id}", ['planId' => $two->id])->assertOk()->json('job.id');
        $this->deleteJson("/api/v1/plans/{$one->id}")->assertJsonValidationErrors(['plan' => 'A change of the database server mariadb-1 from the Northwind One plan is in progress. Wait until it is complete, and then delete this plan.']);
        $this->assertNotNull($one->fresh());

        // A plan that the panel deleted before the job failed: the database server keeps its plan.
        $one->delete();
        app(JobOutcome::class)->finish(AgentJob::findOrFail($jobId), JobState::Failed, 'The data does not fit on the smaller disk.');
        $this->assertSame([JobState::Failed, $two->id], [AgentJob::findOrFail($jobId)->state, $server->fresh()->plan_id]);
    }

    /** Top (reseller) > Middle (reseller) > Bottom (owner), and Top > Sibling (owner), each with a mail domain. */
    private function mailTree(array $topPlan): array
    {
        $top = $this->customer($this->plan(['name' => 'Top'] + $topPlan), ['name' => 'Top', 'role' => 'reseller']);
        $middle = $this->customer($this->plan(['name' => 'Middle', 'mailboxes' => 50, 'mail_storage_bytes' => 50 * self::GB]), ['name' => 'Middle', 'role' => 'reseller', 'reseller_id' => $top->id]);
        $bottom = $this->customer($this->plan(['name' => 'Bottom', 'mailboxes' => 50, 'mail_storage_bytes' => 50 * self::GB]), ['name' => 'Bottom', 'reseller_id' => $middle->id]);
        $sibling = $this->customer($this->plan(['name' => 'Sibling', 'mailboxes' => 50, 'mail_storage_bytes' => 50 * self::GB]), ['name' => 'Sibling', 'reseller_id' => $top->id]);
        $host = $this->server(['roles' => ['web', 'email'], 'mail_hostname' => 'mail.host.example', 'mail_status' => 'running']);
        foreach ([$top, $middle, $bottom, $sibling] as $customer) {
            MailDomain::create(['customer_id' => $customer->id, 'server_id' => $host->id, 'name' => strtolower($customer->name).'.example', 'status' => MailDomain::ACTIVE, 'records' => []]);
        }

        return [$top, $middle, $bottom, $sibling];
    }

    private function mailboxOf(Customer $customer, string $localPart, int $quota = self::GB): void
    {
        Mailbox::create(['customer_id' => $customer->id, 'mail_domain_id' => $customer->mailDomains()->value('id'), 'local_part' => $localPart, 'quota_bytes' => $quota, 'status' => MailDomain::ACTIVE]);
    }

    private function newMailbox(Customer $customer, string $localPart, int $quota = self::GB)
    {
        return $this->postJson('/api/v1/mail/mailboxes', ['domainId' => $customer->mailDomains()->value('id'), 'localPart' => $localPart, 'quotaBytes' => $quota]);
    }

    public function test_the_mailboxes_below_a_reseller_count_against_the_plan_of_the_reseller(): void
    {
        [$top, $middle, $bottom, $sibling] = $this->mailTree(['mailboxes' => 2, 'mail_storage_bytes' => 50 * self::GB]);
        $this->mailboxOf($sibling, 'info');
        $this->mailboxOf($middle, 'info');

        // A customer two levels down. Its provider is Middle: the message does not show the
        // reseller above Middle (white label).
        $this->actingWith($this->user(Role::Owner, $bottom));
        $this->newMailbox($bottom, 'info')->assertUnprocessable()->assertJsonPath('errors.localPart', ['Middle has no space for more mailboxes.']);
        // A customer of Top. Top is its provider.
        $this->actingWith($this->user(Role::Owner, $sibling));
        $this->newMailbox($sibling, 'sales')->assertJsonValidationErrors(['localPart' => 'The plan of Top allows 2 mailboxes in total.']);
        // The reseller itself.
        $this->actingWith($this->user(Role::Reseller, $top));
        $this->newMailbox($top, 'info')->assertJsonValidationErrors(['localPart' => 'The Top plan allows 2 mailboxes in total, for you and your customers.']);
        $this->assertSame(2, Mailbox::count());
        // The account page and the plan check of the reseller count the mailboxes of its tree.
        $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('usage.mailboxes', 2)->assertJsonPath('usage.mailStorageBytes', 2 * self::GB);
        $this->actingWith($this->user());
        $none = $this->plan(['name' => 'No Mail', 'mailboxes' => 0]);
        $this->patchJson("/api/v1/customers/{$top->id}", ['planId' => $none->id])->assertJsonValidationErrors(['planId' => 'The No Mail plan allows 0 mailboxes. Top has 2.']);
    }

    public function test_the_mail_storage_below_a_reseller_counts_against_the_plan_of_the_reseller(): void
    {
        [, $middle, $bottom, $sibling] = $this->mailTree(['mailboxes' => 50, 'mail_storage_bytes' => 3 * self::GB]);
        $this->mailboxOf($sibling, 'info');
        $this->mailboxOf($middle, 'info');

        $this->actingWith($this->user(Role::Owner, $bottom));
        $this->newMailbox($bottom, 'info', 2 * self::GB)->assertUnprocessable()->assertJsonPath('errors.quotaBytes', ['Middle has no space for more mail storage.']);
        // Top is the provider of its own customer: the message gives the limit and the free space.
        $this->actingWith($this->user(Role::Owner, $sibling));
        $this->newMailbox($sibling, 'sales', 2 * self::GB)->assertJsonValidationErrors(['quotaBytes' => 'The plan of Top allows 3 GB of mail storage in total. 1 GB is free.']);
        $this->actingWith($this->user(Role::Owner, $bottom));
        $this->newMailbox($bottom, 'info', self::GB)->assertAccepted();
        $this->assertSame(3, Mailbox::count());
    }

    public function test_a_larger_mailbox_counts_against_the_plan_of_each_reseller_above(): void
    {
        [$top, $middle, $bottom, $sibling] = $this->mailTree(['mailboxes' => 50, 'mail_storage_bytes' => 3 * self::GB]);
        $this->mailboxOf($sibling, 'info');
        $this->mailboxOf($middle, 'info');
        $this->mailboxOf($bottom, 'info');
        $mailbox = Mailbox::where('customer_id', $bottom->id)->sole();
        $this->actingWith($this->user(Role::Owner, $bottom));

        // The check leaves out the old size of the mailbox, and does not count it as a new mailbox.
        $this->patchJson("/api/v1/mail/mailboxes/{$mailbox->id}", ['quotaBytes' => 2 * self::GB])
            ->assertJsonValidationErrors(['quotaBytes' => 'Middle has no space for more mail storage.']);
        $this->patchJson("/api/v1/mail/mailboxes/{$mailbox->id}", ['quotaBytes' => self::GB])->assertOk();
        $this->assertSame(self::GB, $mailbox->fresh()->quota_bytes);
        $top->plan->update(['mail_storage_bytes' => 4 * self::GB]);
        $this->patchJson("/api/v1/mail/mailboxes/{$mailbox->id}", ['quotaBytes' => 2 * self::GB])->assertAccepted();
        $this->assertSame(2 * self::GB, $mailbox->fresh()->quota_bytes);
    }

    public function test_the_mail_space_of_an_import_uses_the_plan_of_each_reseller_above(): void
    {
        [$top, , $bottom, $sibling] = $this->mailTree(['mailboxes' => 3, 'mail_storage_bytes' => 3 * self::GB]);
        $this->mailboxOf($sibling, 'info');
        $this->mailboxOf($sibling, 'sales', 512 * self::MB);
        $import = fn (Customer $customer) => Import::create(['customer_id' => $customer->id, 'server_id' => Server::value('id'), 'source' => Import::UPLOAD, 'file_name' => 'a.tar.gz', 'size_bytes' => 10, 'status' => Import::UPLOADING]);

        // Bottom has 50 mailboxes and 50 GB in its own plan, but the Top plan has 1 mailbox and 1.5 GB free.
        $this->assertSame(['mailboxes' => 1, 'bytes' => (int) (1.5 * self::GB)], Planner::plan($import($bottom))['mailSpace']);
        // The reseller itself: its own plan, and the total of its tree.
        $this->assertSame(['mailboxes' => 1, 'bytes' => (int) (1.5 * self::GB)], Planner::plan($import($top))['mailSpace']);
        // A customer with no reseller: only its own plan.
        $direct = $this->customer($this->plan(['name' => 'Direct', 'mailboxes' => 2, 'mail_storage_bytes' => 2 * self::GB]), ['name' => 'Direct']);
        $this->assertSame(['mailboxes' => 2, 'bytes' => 2 * self::GB], Planner::plan($import($direct))['mailSpace']);
    }

    public function test_the_mail_limits_of_a_customer_with_no_reseller_do_not_change(): void
    {
        [$top] = $this->mailTree(['mailboxes' => 1, 'mail_storage_bytes' => self::GB]);
        $this->mailboxOf($top, 'info');
        $direct = $this->customer($this->plan(['name' => 'Direct', 'mailboxes' => 2, 'mail_storage_bytes' => 2 * self::GB]), ['name' => 'Direct']);
        MailDomain::create(['customer_id' => $direct->id, 'server_id' => Server::value('id'), 'name' => 'direct.example', 'status' => MailDomain::ACTIVE, 'records' => []]);
        $this->actingWith($this->user(Role::Owner, $direct));

        $this->newMailbox($direct, 'info')->assertAccepted();
        $this->newMailbox($direct, 'sales', 2 * self::GB)->assertJsonValidationErrors(['quotaBytes' => 'The Direct plan allows 2 GB for all mailboxes. 1 GB is free.']);
        $this->newMailbox($direct, 'sales')->assertAccepted();
        $this->newMailbox($direct, 'third', 100 * self::MB)->assertJsonValidationErrors(['localPart' => 'The Direct plan allows 2 mailboxes. Remove a mailbox, or ask for a larger plan.']);
        $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('usage.mailboxes', 2);
    }
}
