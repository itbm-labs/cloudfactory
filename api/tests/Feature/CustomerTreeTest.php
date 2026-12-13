<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Models\Image;
use App\Models\Network;
use App\Models\Server;
use App\Models\UptimeCheck;
use App\Services\DatabaseServers;
use App\Services\Dns\Zones;
use App\Services\Networks;
use App\Services\Uptime\Monitor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The customer tree: a reseller, its customers, and the customers below them. The tests make the
 * tree in the database. SubResellerTest makes it with the API.
 */
class CustomerTreeTest extends TestCase
{
    private Customer $top;

    private Customer $middle;

    private Customer $bottom;

    private Customer $sibling;

    private Customer $stranger;

    /** Top (reseller) > Middle (reseller) > Bottom (owner), and Top > Sibling (owner). Stranger is not in the tree. */
    private function tree(array $topPlan = [], array $middlePlan = []): void
    {
        $this->top = $this->customer($this->plan(['name' => 'Top'] + $topPlan), ['name' => 'Top', 'role' => 'reseller']);
        $this->middle = $this->customer($this->plan(['name' => 'Middle'] + $middlePlan), ['name' => 'Middle', 'role' => 'reseller', 'reseller_id' => $this->top->id]);
        $this->bottom = $this->customer($this->plan(['name' => 'Bottom']), ['name' => 'Bottom', 'reseller_id' => $this->middle->id]);
        $this->sibling = $this->customer($this->plan(['name' => 'Sibling']), ['name' => 'Sibling', 'reseller_id' => $this->top->id]);
        $this->stranger = $this->customer($this->plan(['name' => 'Stranger']), ['name' => 'Stranger']);
    }

    /** An uptime check of a new website of the customer, in the state "down", with an open incident. */
    private function downCheck(Customer $customer, Server $server, Image $image, string $name): UptimeCheck
    {
        $website = $this->website($customer, $server, $image, $name);
        $check = $website->uptimeChecks()->create([
            'domain_id' => $website->domains()->value('id'), 'scheme' => 'https', 'path' => '/', 'interval_seconds' => 300,
            'timeout_seconds' => 10, 'failures_before_alert' => 2, 'state' => UptimeCheck::DOWN, 'failures' => 2, 'state_changed_at' => now(),
        ]);
        $check->incidents()->create(['started_at' => now(), 'error' => 'The request failed.']);

        return $check;
    }

    /** The number of database queries of the callback. */
    private static function queries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    /** @param  list<Customer>  $customers */
    private static function ids(array $customers): array
    {
        $ids = array_map(fn (Customer $c) => $c->id, $customers);
        sort($ids);

        return $ids;
    }

    public function test_the_tree_of_a_customer_has_the_customers_below_it_at_all_depths(): void
    {
        $this->tree();

        $this->assertSame(self::ids([$this->top, $this->middle, $this->bottom, $this->sibling]), $this->top->treeIds());
        $this->assertSame(self::ids([$this->middle, $this->bottom]), $this->middle->treeIds());
        $this->assertSame([$this->bottom->id], $this->bottom->treeIds());
        $this->assertSame([$this->stranger->id], $this->stranger->treeIds());
    }

    public function test_the_ancestors_of_a_customer_are_the_resellers_above_it_nearest_first(): void
    {
        $this->tree();

        $this->assertSame([$this->middle->id, $this->top->id], $this->bottom->ancestors()->pluck('id')->all());
        $this->assertSame([$this->top->id], $this->middle->ancestors()->pluck('id')->all());
        $this->assertSame([$this->top->id], $this->sibling->ancestors()->pluck('id')->all());
        $this->assertCount(0, $this->top->ancestors());
        $this->assertCount(0, $this->stranger->ancestors());
    }

    public function test_a_reseller_sees_the_customers_two_levels_down(): void
    {
        $this->tree();
        $server = $this->server();
        $image = $this->image();
        $this->website($this->bottom, $server, $image, 'bottom.example');
        $this->website($this->stranger, $server, $image, 'stranger.example');
        $user = $this->user(Role::Reseller, $this->top);

        $ids = $user->visibleCustomerIds();
        sort($ids);
        $this->assertSame(self::ids([$this->top, $this->middle, $this->bottom, $this->sibling]), $ids);
        $this->assertTrue($user->canSeeCustomer($this->bottom->id));
        $this->assertFalse($user->canSeeCustomer($this->stranger->id));

        $this->actingWith($user);
        $this->getJson('/api/v1/websites')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'bottom.example');
        $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('usage.customers', 3);
    }

    public function test_a_loop_of_resellers_in_the_data_does_not_stop_the_queries(): void
    {
        $a = $this->customer(null, ['name' => 'A', 'role' => 'reseller']);
        $b = $this->customer(null, ['name' => 'B', 'role' => 'reseller', 'reseller_id' => $a->id]);
        $c = $this->customer(null, ['name' => 'C', 'role' => 'reseller', 'reseller_id' => $b->id]);
        // Bad data: A is below C, and D is below itself.
        DB::table('customers')->where('id', $a->id)->update(['reseller_id' => $c->id]);
        $d = $this->customer(null, ['name' => 'D', 'role' => 'reseller']);
        DB::table('customers')->where('id', $d->id)->update(['reseller_id' => $d->id]);

        $this->assertSame(self::ids([$a, $b, $c]), $a->treeIds());
        $this->assertSame([$c->id, $b->id], $a->ancestors()->pluck('id')->all());
        $this->assertSame([$b->id, $a->id], $c->ancestors()->pluck('id')->all());
        $this->assertSame([$d->id], $d->treeIds());
        $this->assertCount(0, $d->ancestors());
        $this->assertSame($a->id, Customer::lockForLimits($a->id)->id);
    }

    public function test_the_limit_checks_lock_the_rows_from_the_top_of_the_tree_down(): void
    {
        $this->tree();

        DB::enableQueryLog();
        Customer::lockForLimits($this->bottom->id);
        $selects = collect(DB::getQueryLog())
            ->filter(fn (array $q) => str_starts_with($q['query'], 'select * from "customers" where "customers"."id" = ?'))
            ->values();
        $locked = $selects->map(fn (array $q) => $q['bindings'][0])->all();
        $queries = $selects->pluck('query')->all();

        $this->assertSame([$this->top->id, $this->middle->id, $this->bottom->id], array_slice($locked, -3));
        // SQLite has no row locks, so its queries have no lock clause.
        if (DB::getDriverName() !== 'sqlite') {
            foreach (array_slice($queries, -3) as $query) {
                $this->assertStringEndsWith('for update', $query);
            }
        }
    }

    public function test_a_suspension_of_a_reseller_reaches_the_customers_two_levels_down(): void
    {
        $this->tree();
        $owner = $this->user(Role::Owner, $this->bottom);
        $this->actingWith($this->user());
        $this->patchJson("/api/v1/customers/{$this->top->id}", ['suspended' => true])->assertOk();

        $this->assertTrue($this->bottom->fresh()->isSuspended());
        $this->assertTrue($owner->fresh()->isSuspended());
        $this->assertFalse($this->stranger->fresh()->isSuspended());
        $this->app['auth']->forgetGuards();
        $this->actingWith($owner);
        $this->getJson('/api/v1/websites')->assertForbidden()->assertJsonPath('message', 'This account is suspended. Contact your provider.');

        // Bottom stays suspended while Middle is suspended, also when the suspension of Top ends.
        $this->middle->update(['suspended' => true]);
        $this->top->refresh()->update(['suspended' => false]);
        $this->assertTrue($this->bottom->fresh()->isSuspended());
        $this->middle->update(['suspended' => false]);
        $this->assertFalse($this->bottom->fresh()->isSuspended());
    }

    public function test_an_uptime_check_two_levels_below_a_suspended_reseller_pauses(): void
    {
        $this->tree();
        $check = $this->downCheck($this->bottom, $this->server(), $this->image(), 'bottom.example');
        $this->top->update(['suspended' => true]);

        $this->assertSame(0, Monitor::active(UptimeCheck::query())->count());
        $this->actingWith($this->user());
        $this->getJson('/api/v1/uptime-checks')->assertOk()
            ->assertJsonPath('data.0.state', 'paused')->assertJsonPath('data.0.pausedReason', 'The customer is suspended.')
            ->assertJsonPath('summary.down', 0)->assertJsonPath('summary.paused', 1);
        $this->getJson('/api/v1/uptime-checks?state=paused')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/uptime-checks?state=down')->assertOk()->assertJsonCount(0, 'data');

        // The schedule does not send the check, and its incident ends with no email.
        $this->assertSame(0, app(Monitor::class)->schedule());
        $this->assertSame(UptimeCheck::PENDING, $check->fresh()->state);
        $this->assertTrue($check->incidents()->sole()->ended_by_pause);
    }

    public function test_the_uptime_list_and_the_queue_do_not_ask_for_the_suspension_of_each_check(): void
    {
        $this->tree();
        $server = $this->server();
        $image = $this->image();
        $this->downCheck($this->bottom, $server, $image, 'bottom.example');
        $this->top->update(['suspended' => true]);
        $this->actingWith($this->user());
        $monitor = app(Monitor::class);
        // All checks are paused, so the queue sends no request.
        $list = fn () => $this->getJson('/api/v1/uptime-checks')->assertOk()->assertJsonPath('summary.paused', UptimeCheck::count());
        $run = fn () => $this->assertSame([], $monitor->run(UptimeCheck::all()));
        $one = [self::queries($list), self::queries($run)];

        $this->downCheck($this->middle, $server, $image, 'middle.example');
        $this->downCheck($this->sibling, $server, $image, 'sibling.example');
        $this->downCheck($this->bottom, $server, $image, 'shop.bottom.example');
        $this->assertSame($one, [self::queries($list), self::queries($run)]);
    }

    public function test_only_the_direct_reseller_changes_the_plan_and_the_suspension_of_a_customer(): void
    {
        $this->tree();
        $extra = $this->plan(['name' => 'Extra']);
        $this->top->update(['plan_ids' => [$extra->id]]);
        $message = 'Only the direct reseller of this customer can change its plan or its suspension.';
        $this->actingWith($this->user(Role::Reseller, $this->top));

        $this->patchJson("/api/v1/customers/{$this->bottom->id}", ['suspended' => true])->assertForbidden()->assertJsonPath('message', $message);
        $this->patchJson("/api/v1/customers/{$this->bottom->id}", ['planId' => $extra->id])->assertForbidden()->assertJsonPath('message', $message);
        $this->assertFalse($this->bottom->fresh()->suspended);
        $this->assertSame('Bottom', $this->bottom->fresh()->plan->name);
        // The same values are no change. Top can change the other fields.
        $this->patchJson("/api/v1/customers/{$this->bottom->id}", ['name' => 'Bottom Ltd', 'planId' => $this->bottom->plan_id, 'suspended' => false])->assertOk();
        $this->patchJson("/api/v1/customers/{$this->sibling->id}", ['planId' => $extra->id])->assertOk();
        // Top suspends Middle, and thus also Bottom. Middle cannot lift it.
        $this->patchJson("/api/v1/customers/{$this->middle->id}", ['suspended' => true])->assertOk();
        $this->assertTrue($this->bottom->fresh()->isSuspended());

        // Middle suspends its own customer. Top cannot lift that suspension.
        $this->middle->update(['suspended' => false]);
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $this->middle));
        $this->patchJson("/api/v1/customers/{$this->bottom->id}", ['suspended' => true])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $this->top));
        $this->patchJson("/api/v1/customers/{$this->bottom->id}", ['suspended' => false])->assertForbidden()->assertJsonPath('message', $message);
        $this->assertTrue($this->bottom->fresh()->suspended);
    }

    public function test_a_reseller_two_levels_up_with_a_full_plan_refuses_a_new_website(): void
    {
        $this->tree(['websites' => 2]);
        $server = $this->server();
        $image = $this->image();
        $this->website($this->sibling, $server, $image, 'sibling.example');
        $this->actingWith($this->user(Role::Owner, $this->bottom));

        $this->postJson('/api/v1/websites', ['name' => 'one.example', 'imageId' => $image->id, 'planId' => $this->bottom->plan_id])->assertAccepted();
        $this->postJson('/api/v1/websites', ['name' => 'two.example', 'imageId' => $image->id, 'planId' => $this->bottom->plan_id])
            ->assertJsonValidationErrors(['name' => 'Middle has no space for more websites.']);
    }

    public function test_a_reseller_below_a_reseller_has_its_own_total(): void
    {
        $this->tree([], ['websites' => 1]);
        $server = $this->server();
        $image = $this->image();
        $this->website($this->bottom, $server, $image, 'bottom.example');

        $this->actingWith($this->user(Role::Owner, $this->bottom));
        $this->postJson('/api/v1/websites', ['name' => 'two.example', 'imageId' => $image->id, 'planId' => $this->bottom->plan_id])
            ->assertJsonValidationErrors(['name' => 'The plan of Middle allows 1 website in total.']);

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $this->middle));
        $this->postJson('/api/v1/websites', ['name' => 'middle.example', 'imageId' => $image->id, 'planId' => $this->middle->plan_id])
            ->assertJsonValidationErrors(['name' => 'The Middle plan allows 1 website in total, for you and your customers.']);
    }

    public function test_the_other_totals_of_a_reseller_count_the_whole_tree(): void
    {
        $this->tree(['database_servers' => 1, 'dns_zones' => 1, 'networks' => 1]);
        $this->databaseServerOf($this->website($this->sibling, $this->server(), $this->image(), 'sibling.example'));
        DnsZone::create(['customer_id' => $this->sibling->id, 'name' => 'sibling.example', 'serial' => 1, 'status' => DnsZone::ACTIVE]);
        Network::create(['customer_id' => $this->sibling->id, 'name' => 'office', 'is_default' => false]);
        $bottom = $this->bottom->fresh()->load('plan');
        $bottom->plan->update(['networks' => 5]);
        $this->middle->plan->update(['networks' => 5]);

        $this->assertSame(1, DatabaseServers::countFor($this->top));
        $this->assertSame(1, Zones::countFor($this->top));
        $this->assertSame(1, Networks::countFor($this->top));
        foreach ([
            // No user is signed in, so Bottom reads the message: it knows only its provider.
            'Middle has no space for more database servers.' => fn () => DatabaseServers::checkLimit($bottom),
            'Middle has no space for more DNS zones.' => fn () => Zones::checkLimit($bottom),
            'Middle has no space for more named networks.' => fn () => Networks::checkLimit($bottom),
        ] as $message => $check) {
            try {
                $check();
                $this->fail("No error: {$message}");
            } catch (ValidationException $e) {
                $this->assertSame($message, collect($e->errors())->flatten()->first());
            }
        }
    }
}
