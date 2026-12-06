<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Models\Network;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A change of the plan of a customer, and a plan that a reseller makes, check the limits in one
 * transaction with the locks of the limit checks (Customer::lockForLimits). Thus a website, a
 * database server, a mailbox or a plan that a different request makes at the same time cannot
 * pass against the old values. SQLite has no row locks, so the tests check the order of the
 * queries and the transaction.
 */
class PlanChangeLockTest extends TestCase
{
    /**
     * The queries of the callback, each with true when it ran in a transaction that the request
     * started. The test itself runs in a transaction (RefreshDatabase).
     *
     * @return list<array{0: string, 1: list<mixed>, 2: bool}>
     */
    private static function queries(callable $callback): array
    {
        $base = DB::transactionLevel();
        $log = [];
        DB::listen(function ($query) use (&$log, $base) {
            $log[] = [$query->sql, $query->bindings, DB::transactionLevel() > $base];
        });
        $callback();

        return $log;
    }

    /**
     * The position of the first query in the transaction of the request that starts with $sql,
     * with $binding as its first binding when $binding is not null. The queries before the
     * transaction, for example of the sign-in and of the rights, do not count.
     *
     * @param  list<array{0: string, 1: list<mixed>, 2: bool}>  $log
     */
    private function position(array $log, string $sql, ?string $binding = null, int $after = -1): int
    {
        foreach ($log as $i => [$query, $bindings, $inTransaction]) {
            if ($i > $after && $inTransaction && str_starts_with($query, $sql) && ($binding === null || ($bindings[0] ?? null) === $binding)) {
                return $i;
            }
        }
        $this->fail("No query in the transaction starts with {$sql}".($binding === null ? '' : " for {$binding}"));
    }

    /**
     * Each query at the positions has a row lock. CI runs the tests also with PostgreSQL. SQLite
     * has no row locks, so its queries have no lock clause.
     *
     * @param  list<array{0: string, 1: list<mixed>, 2: bool}>  $log
     */
    private function assertLocked(array $log, int ...$positions): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        foreach ($positions as $i) {
            $this->assertStringEndsWith('for update', $log[$i][0]);
        }
    }

    public function test_a_plan_change_checks_the_limits_with_the_locks_in_one_transaction(): void
    {
        $reseller = $this->customer($this->plan(['name' => 'Agency']), ['name' => 'Northwind Agency', 'role' => 'reseller']);
        $customer = $this->customer($reseller->plan, ['name' => 'Corner Bakery', 'reseller_id' => $reseller->id]);
        $small = $this->plan(['name' => 'Small', 'websites' => 5, 'reseller_id' => $reseller->id]);
        $this->actingWith($this->user(Role::Reseller, $reseller));

        $log = self::queries(fn () => $this->patchJson("/api/v1/customers/{$customer->id}", ['planId' => $small->id])->assertOk());

        $select = 'select * from "customers" where "customers"."id" = ?';
        $lockReseller = $this->position($log, $select, $reseller->id);
        $lockCustomer = $this->position($log, $select, $customer->id, $lockReseller);
        $lockPlan = $this->position($log, 'select * from "plans" where "plans"."id" = ?', $small->id);
        $count = $this->position($log, 'select count(*) as "aggregate" from "websites"');
        $write = $this->position($log, 'update "customers" set "plan_id"');
        // In the transaction of the request, the locks go from the top of the tree down, then the
        // plan. The counts and the change come after them.
        $this->assertLessThan($lockCustomer, $lockReseller);
        $this->assertLessThan($lockPlan, $lockCustomer);
        $this->assertLessThan($count, $lockPlan);
        $this->assertLessThan($write, $count);
        $this->assertLocked($log, $lockReseller, $lockCustomer, $lockPlan);
        $this->assertSame($small->id, $customer->fresh()->plan_id);
    }

    public function test_a_refused_plan_change_changes_nothing_else(): void
    {
        $reseller = $this->customer($this->plan(['name' => 'Agency']), ['name' => 'Northwind Agency', 'role' => 'reseller']);
        $customer = $this->customer($reseller->plan, ['name' => 'Corner Bakery', 'reseller_id' => $reseller->id, 'suspended' => true, 'suspended_by' => 'reseller']);
        $server = $this->server();
        $image = $this->image();
        $this->website($customer, $server, $image, 'one.example');
        $this->website($customer, $server, $image, 'two.example');
        $small = $this->plan(['name' => 'Small', 'websites' => 1]);
        $this->actingWith($this->user());

        // An administrator suspends a customer that its reseller suspended, and gives it a plan
        // with no space. The answer refuses the plan, and the reseller can still lift its own
        // suspension.
        $this->patchJson("/api/v1/customers/{$customer->id}", ['suspended' => true, 'planId' => $small->id, 'name' => 'Bakery'])
            ->assertJsonValidationErrors(['planId' => 'The Small plan allows 1 websites. Corner Bakery has 2.']);
        $customer->refresh();
        $this->assertSame('reseller', $customer->suspended_by);
        $this->assertSame('Corner Bakery', $customer->name);
        $this->assertSame($reseller->plan_id, $customer->plan_id);
    }

    public function test_a_change_of_the_name_only_does_not_lock_the_tree(): void
    {
        $customer = $this->customer($this->plan());
        $this->actingWith($this->user());

        $log = self::queries(fn () => $this->patchJson("/api/v1/customers/{$customer->id}", ['name' => 'Acme Group'])->assertOk());

        $locks = array_filter($log, fn (array $q) => $q[2] && (str_starts_with($q[0], 'WITH RECURSIVE line_ids') || str_starts_with($q[0], 'select * from "plans"') || str_starts_with($q[0], 'select count(*) as "aggregate" from "websites"')));
        $this->assertSame([], array_values($locks));
        $this->assertSame('Acme Group', $customer->fresh()->name);
    }

    public function test_a_plan_change_needs_space_for_the_dns_zones_and_the_named_networks(): void
    {
        $big = $this->plan(['name' => 'Big', 'dns_zones' => 5, 'networks' => 5]);
        $customer = $this->customer($big);
        DnsZone::create(['customer_id' => $customer->id, 'name' => 'acme.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        DnsZone::create(['customer_id' => $customer->id, 'name' => 'acme.example.net', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        Network::create(['customer_id' => $customer->id, 'name' => 'default', 'is_default' => true]);
        Network::create(['customer_id' => $customer->id, 'name' => 'office', 'is_default' => false]);
        Network::create(['customer_id' => $customer->id, 'name' => 'shop', 'is_default' => false]);
        $this->actingWith($this->user());

        $fewZones = $this->plan(['name' => 'Few zones', 'dns_zones' => 1, 'networks' => 5]);
        $this->patchJson("/api/v1/customers/{$customer->id}", ['planId' => $fewZones->id])
            ->assertJsonValidationErrors(['planId' => 'The Few zones plan allows 1 DNS zones. Acme Ltd has 2.']);
        // The network "default" does not count.
        $fewNetworks = $this->plan(['name' => 'Few networks', 'dns_zones' => 5, 'networks' => 1]);
        $this->patchJson("/api/v1/customers/{$customer->id}", ['planId' => $fewNetworks->id])
            ->assertJsonValidationErrors(['planId' => 'The Few networks plan allows 1 named networks. Acme Ltd has 2.']);
        $this->assertSame($big->id, $customer->fresh()->plan_id);

        $this->patchJson("/api/v1/customers/{$customer->id}", ['planId' => $this->plan(['name' => 'Enough', 'dns_zones' => 2, 'networks' => 2])->id])->assertOk();
    }

    public function test_the_zones_and_networks_below_a_reseller_count_against_its_new_plan(): void
    {
        $reseller = $this->customer($this->plan(['name' => 'Agency', 'dns_zones' => 5]), ['name' => 'Northwind Agency', 'role' => 'reseller']);
        $customer = $this->customer($this->plan(), ['name' => 'Corner Bakery', 'reseller_id' => $reseller->id]);
        DnsZone::create(['customer_id' => $reseller->id, 'name' => 'northwind.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        DnsZone::create(['customer_id' => $customer->id, 'name' => 'bakery.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/customers/{$reseller->id}", ['planId' => $this->plan(['name' => 'One zone', 'dns_zones' => 1])->id])
            ->assertJsonValidationErrors(['planId' => 'The One zone plan allows 1 DNS zones. Northwind Agency has 2.']);
    }

    public function test_a_plan_of_a_reseller_is_checked_and_saved_with_the_locks_of_the_reseller_and_its_plan(): void
    {
        $agency = $this->plan(['name' => 'Agency']);
        $reseller = $this->customer($agency, ['name' => 'Northwind Agency', 'role' => 'reseller']);
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $body = [
            'name' => 'Northwind Small', 'websites' => 1, 'mailboxes' => 1, 'databases' => 1, 'phpExtensions' => ['opcache'],
            'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 1024 ** 3, 'diskIoBytesPerSecond' => 1024 ** 2, 'processes' => 10],
            'databaseServers' => 1, 'mailStorageBytes' => 1024 ** 3, 'dnsZones' => 1, 'networks' => 0,
            'databaseLimits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 1024 ** 3],
        ];

        $log = self::queries(function () use ($body, &$id) {
            $id = $this->postJson('/api/v1/plans', $body)->assertCreated()->json('id');
        });
        // Customer::lockForLimits reads the reseller and the resellers above it first, with no
        // lock. The locks come after that query.
        $ancestors = $this->position($log, 'WITH RECURSIVE line_ids');
        $lockReseller = $this->position($log, 'select * from "customers" where "customers"."id" = ?', $reseller->id, $ancestors);
        $lockParent = $this->position($log, 'select * from "plans" where "plans"."id" = ?', $agency->id);
        $insert = $this->position($log, 'insert into "plans"');
        $this->assertLessThan($lockParent, $lockReseller);
        $this->assertLessThan($insert, $lockParent);
        $this->assertLocked($log, $lockReseller, $lockParent);

        $log = self::queries(fn () => $this->patchJson("/api/v1/plans/{$id}", ['websites' => 2] + $body)->assertOk());
        $ancestors = $this->position($log, 'WITH RECURSIVE line_ids');
        $lockReseller = $this->position($log, 'select * from "customers" where "customers"."id" = ?', $reseller->id, $ancestors);
        $lockParent = $this->position($log, 'select * from "plans" where "plans"."id" = ?', $agency->id);
        $lockPlan = $this->position($log, 'select * from "plans" where "plans"."id" = ?', $id, $lockParent);
        $write = $this->position($log, 'update "plans" set');
        $this->assertLessThan($lockParent, $lockReseller);
        $this->assertLessThan($lockPlan, $lockParent);
        $this->assertLessThan($write, $lockPlan);
        $this->assertLocked($log, $lockReseller, $lockParent, $lockPlan);

        $log = self::queries(fn () => $this->deleteJson("/api/v1/plans/{$id}")->assertNoContent());
        $lockPlan = $this->position($log, 'select * from "plans" where "plans"."id" = ?', $id);
        $inUse = $this->position($log, 'select count(*) as "aggregate" from "customers"');
        $delete = $this->position($log, 'delete from "plans"');
        $this->assertLessThan($inUse, $lockPlan);
        $this->assertLessThan($delete, $inUse);
        $this->assertLocked($log, $lockPlan);
        $this->assertNull(Plan::find($id));
    }

    public function test_a_plan_that_a_different_request_deleted_is_an_error_on_the_plan(): void
    {
        $customer = $this->customer($this->plan());
        $gone = $this->plan(['name' => 'Gone']);
        $this->actingWith($this->user());
        // The plan goes after the validation of the request and before the lock.
        DB::listen(function ($query) use ($gone) {
            if (str_starts_with($query->sql, 'select * from "customers" where "customers"."id" = ?') && DB::transactionLevel() > 1 && Plan::whereKey($gone->id)->exists()) {
                Plan::whereKey($gone->id)->delete();
            }
        });

        $this->patchJson("/api/v1/customers/{$customer->id}", ['planId' => $gone->id])
            ->assertJsonValidationErrors(['planId' => 'The selected plan does not exist.']);
        $this->assertNotSame($gone->id, Customer::findOrFail($customer->id)->plan_id);
    }
}
