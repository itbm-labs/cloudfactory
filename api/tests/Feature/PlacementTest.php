<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\DatabaseServer;
use App\Models\Image;
use App\Models\MailDomain;
use App\Models\Pack;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\Setting;
use App\Models\Website;
use App\Services\Mail;
use App\Services\Placement;
use App\Services\Plugins\Hosting;
use App\Services\UsageRecorder;
use App\Services\WordPress;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The server of a new website (docs/server-groups.md): server groups, reserved groups, the
 * placement policies and the switch "Accept new websites".
 */
class PlacementTest extends TestCase
{
    private int $sites = 0;

    /** Gives the server this number of websites of a different customer. */
    private function fill(Server $server, int $websites): Server
    {
        $other = Customer::firstWhere('email', 'other@placement.example') ?? $this->customer(null, ['name' => 'Other Ltd', 'email' => 'other@placement.example']);
        $image = Image::first() ?? $this->image();
        for ($i = 0; $i < $websites; $i++) {
            $this->sites++;
            $this->website($other, $server, $image, "site{$this->sites}.other.example");
        }

        return $server;
    }

    /** Records reports of the agent of the server with this CPU and memory use, in percent. */
    private function load(Server $server, float $cpu, float $memory, ?Carbon $at = null): void
    {
        foreach ([0, 1, 2] as $minutes) {
            app(UsageRecorder::class)->record($server, ['usage' => ['cpuPercent' => $cpu, 'memoryPercent' => $memory, 'diskPercent' => 10]], ($at ?? now())->copy()->subMinutes($minutes));
        }
    }

    private function group(array $attributes = []): ServerGroup
    {
        return ServerGroup::create($attributes + ['name' => 'Group '.substr(uniqid(), -5)]);
    }

    /** Asks for a new website as the owner, and gives the server that got it. */
    private function newWebsite(Customer $customer, string $name = 'new.example'): ?string
    {
        $this->actingWith($this->user(Role::Owner, $customer));

        return $this->postJson('/api/v1/websites', ['name' => $name, 'imageId' => (Image::first() ?? $this->image())->id])
            ->assertAccepted()->json('website.serverId');
    }

    public function test_with_no_groups_the_connected_healthy_server_with_the_fewest_websites_gets_the_website(): void
    {
        $customer = $this->customer();
        $busy = $this->fill($this->server(['name' => 'web-busy']), 2);
        $quiet = $this->fill($this->server(['name' => 'web-quiet']), 1);
        $this->server(['name' => 'web-degraded', 'state' => 'degraded']);
        $this->server(['name' => 'web-unreachable', 'connection_error' => 'Could not resolve host: web-unreachable']);
        $this->server(['name' => 'web-offline', 'state' => 'offline']);
        $this->server(['name' => 'mail-only', 'roles' => ['email']]);

        $this->assertSame($quiet->id, $this->newWebsite($customer));
        // The two healthy servers now have two websites each, and the degraded server has none.
        $this->assertSame([2, 2], [$busy->websites()->count(), $quiet->websites()->count()]);
        $this->assertSame('fewest-websites', Placement::defaultPolicy());
    }

    public function test_a_server_that_does_not_accept_new_websites_gets_no_new_website(): void
    {
        $customer = $this->customer();
        $closed = $this->server(['name' => 'web-closed', 'accepts_websites' => false]);
        $open = $this->fill($this->server(['name' => 'web-open']), 3);

        $this->assertSame($open->id, $this->newWebsite($customer));

        $open->update(['accepts_websites' => false]);
        $this->postJson('/api/v1/websites', ['name' => 'two.example', 'imageId' => Image::firstOrFail()->id])
            ->assertJsonValidationErrors(['serverId' => 'No server can get a new website now. An administrator must add a server with the web role, or turn on "Accept new websites" for a server.']);
        $this->assertSame(0, $closed->websites()->count());
    }

    public function test_an_administrator_selects_a_server_that_does_not_accept_new_websites(): void
    {
        $customer = $this->customer();
        $closed = $this->server(['name' => 'web-closed', 'accepts_websites' => false]);
        $group = $this->group(['reserved' => true]);
        $customer->plan->update(['server_group_id' => $group->id]);
        $this->actingWith($this->user());

        // The server is not in the group of the plan, and it does not accept new websites.
        $this->postJson('/api/v1/websites', ['name' => 'chosen.example', 'imageId' => $this->image()->id, 'customerId' => $customer->id, 'serverId' => $closed->id])
            ->assertAccepted()->assertJsonPath('website.serverId', $closed->id);
    }

    public function test_a_plan_with_a_group_uses_only_the_servers_of_its_group(): void
    {
        $group = $this->group(['name' => 'Europe']);
        $customer = $this->customer($this->plan(['server_group_id' => $group->id]));
        $this->server(['name' => 'web-outside']);
        $inside = $this->fill($this->server(['name' => 'web-inside', 'server_group_id' => $group->id]), 5);

        $this->assertSame($inside->id, $this->newWebsite($customer));
    }

    public function test_a_plan_whose_group_has_no_free_server_gets_a_clear_error_and_no_website(): void
    {
        $group = $this->group(['name' => 'Europe']);
        $customer = $this->customer($this->plan(['name' => 'Gold', 'server_group_id' => $group->id]));
        $this->server(['name' => 'web-outside']);
        $this->server(['name' => 'web-closed', 'server_group_id' => $group->id, 'accepts_websites' => false]);
        $this->server(['name' => 'web-offline', 'server_group_id' => $group->id, 'state' => 'offline']);
        $this->actingWith($this->user(Role::Owner, $customer));

        // The owner does not see the server groups, so the error does not name the group.
        $this->postJson('/api/v1/websites', ['name' => 'new.example', 'imageId' => $this->image()->id])
            ->assertJsonValidationErrors(['serverId' => 'No server can get a new website of the plan Gold now. An administrator must add a server for the plan.']);
        $this->actingWith($this->user());
        $this->postJson('/api/v1/websites', ['name' => 'new.example', 'imageId' => Image::firstOrFail()->id, 'customerId' => $customer->id])
            ->assertJsonValidationErrors(['serverId' => 'No server in the server group Europe of the plan Gold can get a new website now. An administrator must add a server to the group, or turn on "Accept new websites" for a server of the group.']);
        $this->assertSame(0, Website::count());
    }

    public function test_a_plan_with_no_group_does_not_use_the_servers_of_a_reserved_group(): void
    {
        $reserved = $this->group(['name' => 'Dedicated', 'reserved' => true]);
        $shared = $this->group(['name' => 'Shared']);
        $customer = $this->customer();
        $this->server(['name' => 'web-dedicated', 'server_group_id' => $reserved->id]);
        $inShared = $this->fill($this->server(['name' => 'web-shared', 'server_group_id' => $shared->id]), 2);
        $noGroup = $this->fill($this->server(['name' => 'web-none']), 3);

        // A server of a group that is not reserved is a candidate, as a server with no group.
        $this->assertSame($inShared->id, $this->newWebsite($customer, 'one.example'));
        $this->assertSame($inShared->id, $this->newWebsite($customer, 'two.example'));
        $this->assertSame($noGroup->id, $this->newWebsite($customer, 'three.example'));

        // With no other candidate, the plan gets no server of the reserved group.
        Server::whereKey([$inShared->id, $noGroup->id])->update(['accepts_websites' => false]);
        $this->postJson('/api/v1/websites', ['name' => 'four.example', 'imageId' => Image::firstOrFail()->id])->assertJsonValidationErrors('serverId');

        // A plan with the reserved group uses its servers.
        $customer->plan->update(['server_group_id' => $reserved->id]);
        $this->assertSame('web-dedicated', Server::find($this->newWebsite($customer, 'five.example'))->name);
    }

    public function test_least_load_selects_the_server_with_the_lowest_load(): void
    {
        $group = $this->group(['placement' => Placement::LEAST_LOAD]);
        $plan = $this->plan(['server_group_id' => $group->id]);
        $image = $this->image();
        $hot = $this->fill($this->server(['name' => 'web-hot', 'server_group_id' => $group->id]), 1);
        $cool = $this->fill($this->server(['name' => 'web-cool', 'server_group_id' => $group->id]), 4);
        $unknown = $this->server(['name' => 'web-unknown', 'server_group_id' => $group->id]);
        $this->load($hot, 70, 40);
        // The memory use counts too: the load is the higher of the two values.
        $this->load($cool, 10, 30);

        $this->assertSame($cool->id, Placement::forWebsite($plan, $image)->id);

        // A server with no samples comes after the servers with a load.
        Server::whereKey($cool->id)->update(['accepts_websites' => false]);
        $this->assertSame($hot->id, Placement::forWebsite($plan, $image)->id);
        Server::whereKey($hot->id)->update(['accepts_websites' => false]);
        $this->assertSame($unknown->id, Placement::forWebsite($plan, $image)->id);
    }

    public function test_least_load_selects_the_server_with_fewer_websites_for_the_same_load(): void
    {
        $group = $this->group(['placement' => Placement::LEAST_LOAD]);
        $plan = $this->plan(['server_group_id' => $group->id]);
        $more = $this->fill($this->server(['name' => 'web-more', 'server_group_id' => $group->id]), 3);
        $fewer = $this->fill($this->server(['name' => 'web-fewer', 'server_group_id' => $group->id]), 1);
        // 29.6% and 30.4% are the same load in whole percent.
        $this->load($more, 29.6, 10);
        $this->load($fewer, 30.4, 10);

        $this->assertSame($fewer->id, Placement::forWebsite($plan, $this->image())->id);
    }

    public function test_least_load_uses_only_the_last_30_minutes_and_falls_back_to_the_fewest_websites(): void
    {
        $group = $this->group(['placement' => Placement::LEAST_LOAD]);
        $plan = $this->plan(['server_group_id' => $group->id]);
        $image = $this->image();
        $one = $this->fill($this->server(['name' => 'web-one', 'server_group_id' => $group->id]), 3);
        $two = $this->fill($this->server(['name' => 'web-two', 'server_group_id' => $group->id]), 1);
        // web-two was busy an hour ago. The samples of that time do not count.
        $this->load($two, 95, 95, now()->subHour());

        $this->assertSame($two->id, Placement::forWebsite($plan, $image)->id);
        $this->load($two, 50, 50);
        $this->load($one, 20, 20);
        $this->assertSame($one->id, Placement::forWebsite($plan, $image)->id);
    }

    public function test_the_default_policy_applies_to_the_plans_with_no_group(): void
    {
        $plan = $this->plan();
        $image = $this->image();
        $few = $this->fill($this->server(['name' => 'web-few']), 1);
        $many = $this->fill($this->server(['name' => 'web-many']), 3);
        $this->load($few, 90, 90);
        $this->load($many, 5, 5);

        $this->assertSame($few->id, Placement::forWebsite($plan, $image)->id);
        Setting::put(Placement::SETTING, ['policy' => Placement::LEAST_LOAD]);
        $this->assertSame($many->id, Placement::forWebsite($plan, $image)->id);

        // The policy of a group is for the plans of the group only.
        $group = $this->group(['placement' => Placement::FEWEST_WEBSITES]);
        Server::whereKey([$few->id, $many->id])->update(['server_group_id' => $group->id]);
        $this->assertSame($many->id, Placement::forWebsite($plan, $image)->id);
        $this->assertSame($few->id, Placement::forWebsite($this->plan(['name' => 'Grouped', 'server_group_id' => $group->id]), $image)->id);
    }

    public function test_random_selects_a_server_of_the_best_tier(): void
    {
        $group = $this->group(['placement' => Placement::RANDOM]);
        $plan = $this->plan(['server_group_id' => $group->id]);
        $image = $this->image();
        $a = $this->fill($this->server(['name' => 'web-a', 'server_group_id' => $group->id]), 4);
        $b = $this->server(['name' => 'web-b', 'server_group_id' => $group->id]);
        $degraded = $this->server(['name' => 'web-degraded', 'server_group_id' => $group->id, 'state' => 'degraded']);

        $seen = [];
        for ($i = 0; $i < 60; $i++) {
            $seen[Placement::forWebsite($plan, $image)->id] = true;
        }
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_keys($seen));

        // With no healthy server, a degraded server gets the website.
        Server::whereKey([$a->id, $b->id])->update(['accepts_websites' => false]);
        $this->assertSame($degraded->id, Placement::forWebsite($plan, $image)->id);
    }

    public function test_the_image_of_a_pack_goes_to_the_first_server_that_can_run_it(): void
    {
        $group = $this->group(['placement' => Placement::LEAST_LOAD]);
        $plan = $this->plan(['server_group_id' => $group->id]);
        $pack = Pack::create(['slug' => 'golang', 'name' => 'Go', 'version' => '1.0.0', 'publisher' => 'Example', 'manifest' => '{}']);
        $go = $this->image(['name' => 'Go 1.27', 'family' => 'golang', 'php_version' => null, 'reference' => 'ghcr.io/example/cf-golang', 'tag' => '1.27', 'pack_id' => $pack->id]);
        $old = $this->server(['name' => 'web-old', 'server_group_id' => $group->id]);
        $new = $this->server(['name' => 'web-new', 'server_group_id' => $group->id, 'agent_runtimes' => ['frankenphp', 'golang']]);
        $this->load($old, 5, 5);
        $this->load($new, 60, 60);

        $this->assertSame($new->id, Placement::forWebsite($plan, $go)->id);
        // The PHP image goes to the server with the lowest load.
        $this->assertSame($old->id, Placement::forWebsite($plan, $this->image())->id);
        // With no server that can run it, the server with the lowest load: the controller refuses it.
        $new->update(['accepts_websites' => false]);
        $this->assertSame($old->id, Placement::forWebsite($plan, $go)->id);
    }

    public function test_placement_refuses_only_a_plan_with_a_group(): void
    {
        $this->assertNull(Placement::forWebsite($this->plan(), $this->image()));
        $group = $this->group(['name' => 'Empty']);

        $this->expectException(ValidationException::class);
        Placement::forWebsite(Plan::create(['name' => 'Grouped', 'websites' => 1, 'mailboxes' => 0, 'databases' => 0, 'php_extensions' => [], 'limits' => [], 'server_group_id' => $group->id]), Image::firstOrFail());
    }

    public function test_a_new_database_server_goes_to_a_server_of_the_customer_that_accepts_new_websites(): void
    {
        $customer = $this->customer();
        $image = $this->image();
        $full = $this->server(['name' => 'web-full', 'accepts_websites' => false]);
        $open = $this->server(['name' => 'web-open']);
        $this->website($customer, $full, $image, 'one.example');
        $this->website($customer, $full, $image, 'two.example');
        $this->website($customer, $open, $image, 'three.example');
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->postJson('/api/v1/database-servers', ['engine' => 'mariadb'])->assertAccepted()->assertJsonPath('databaseServer.serverId', $open->id);

        $open->update(['accepts_websites' => false]);
        $this->postJson('/api/v1/database-servers', ['engine' => 'postgresql'])
            ->assertJsonValidationErrors(['serverId' => 'The servers with the websites of this customer do not accept new database servers now. Ask an administrator to select a server.']);
        // The owner cannot select the server. An administrator can.
        $this->postJson('/api/v1/database-servers', ['engine' => 'postgresql', 'serverId' => $full->id])
            ->assertJsonValidationErrors(['serverId' => 'The server web-full does not accept new database servers now. Ask an administrator to select a server.']);
        $this->assertSame(1, DatabaseServer::count());
        $this->actingWith($this->user());
        $this->postJson('/api/v1/database-servers', ['engine' => 'postgresql', 'customerId' => $customer->id, 'serverId' => $full->id])
            ->assertAccepted()->assertJsonPath('databaseServer.serverId', $full->id);
    }

    public function test_a_new_mail_domain_goes_to_a_server_with_email_that_accepts_new_websites(): void
    {
        $customer = $this->customer();
        $closed = $this->server(['name' => 'a-mail', 'roles' => ['web', 'email'], 'mail_hostname' => 'mail-a.host.example', 'mail_status' => 'running', 'accepts_websites' => false]);
        $open = $this->server(['name' => 'b-mail', 'roles' => ['web', 'email'], 'mail_hostname' => 'mail-b.host.example', 'mail_status' => 'running']);
        $this->website($customer, $open, $this->image(), 'acme.example');
        $this->website($customer, $open, Image::firstOrFail(), 'beta.example');
        $this->actingWith($this->user());

        $this->postJson('/api/v1/mail/domains', ['name' => 'acme.example', 'customerId' => $customer->id])->assertAccepted();
        $this->assertSame($open->id, MailDomain::firstOrFail()->server_id);

        // A customer with no mail domain gets no server that does not accept new websites.
        $other = $this->customer(null, ['name' => 'Beta Ltd', 'email' => 'it@beta.example']);
        Website::where('name', 'beta.example')->update(['customer_id' => $other->id]);
        $open->update(['accepts_websites' => false]);
        $this->postJson('/api/v1/mail/domains', ['name' => 'beta.example', 'customerId' => $other->id])
            ->assertJsonValidationErrors(['serverId' => 'No server with email can get the mail domains of this customer now. An administrator selects the server, or turns on "Accept new websites" for a server with email.']);
        // The administrator can select the server.
        $this->postJson('/api/v1/mail/domains', ['name' => 'beta.example', 'customerId' => $other->id, 'serverId' => $closed->id])->assertAccepted();
        // The first customer keeps its server for its next mail domains.
        $this->postJson('/api/v1/mail/domains', ['name' => 'news.acme.example', 'customerId' => $customer->id])->assertAccepted();
        $this->assertSame($open->id, MailDomain::where('name', 'news.acme.example')->value('server_id'));
    }

    public function test_a_new_mail_domain_goes_to_a_server_of_the_group_of_the_plan_and_not_to_a_reserved_group(): void
    {
        $dedicated = $this->group(['name' => 'Dedicated', 'reserved' => true]);
        $europe = $this->group(['name' => 'Europe']);
        $mail = fn (string $name, ?ServerGroup $group) => $this->server(['name' => $name, 'roles' => ['web', 'email'], 'mail_hostname' => "{$name}.host.example", 'mail_status' => 'running', 'server_group_id' => $group?->id]);
        $inDedicated = $mail('a-dedicated', $dedicated);
        $shared = $mail('b-shared', null);
        $inEurope = $mail('c-europe', $europe);
        $owner = $this->customer();
        $this->website($owner, $shared, $this->image(), 'acme.example');
        $this->actingWith($this->user(Role::Owner, $owner));

        // A plan with no group gets no server of a reserved group.
        $this->postJson('/api/v1/mail/domains', ['name' => 'acme.example'])->assertAccepted();
        $this->assertSame($shared->id, MailDomain::firstOrFail()->server_id);
        $shared->update(['accepts_websites' => false]);
        $admin = $this->user();
        $this->assertSame($inEurope->id, Mail::host($admin, $this->customer(null, ['name' => 'Beta Ltd', 'email' => 'it@beta.example']), null)->id);
        $inEurope->update(['accepts_websites' => false]);
        try {
            Mail::host($admin, $this->customer(null, ['name' => 'Gamma Ltd', 'email' => 'it@gamma.example']), null);
            $this->fail('The panel put the mail domain on a server of a reserved group.');
        } catch (ValidationException $e) {
            $this->assertSame(['No server with email can get the mail domains of this customer now. An administrator selects the server, or turns on "Accept new websites" for a server with email.'], $e->errors()['serverId']);
        }

        // A plan with the reserved group uses its servers. A plan with a group uses a server of
        // its group first.
        $this->assertSame($inDedicated->id, Mail::host($admin, $this->customer($this->plan(['name' => 'Premium', 'server_group_id' => $dedicated->id]), ['name' => 'Delta Ltd', 'email' => 'it@delta.example']), null)->id);
        Server::whereKey([$shared->id, $inEurope->id])->update(['accepts_websites' => true]);
        $this->assertSame($inEurope->id, Mail::host($admin, $this->customer($this->plan(['name' => 'EU', 'server_group_id' => $europe->id]), ['name' => 'Epsilon Ltd', 'email' => 'it@epsilon.example']), null)->id);
        // With no server with email in its group, it uses a server that is not reserved.
        Server::whereKey($inEurope->id)->update(['accepts_websites' => false]);
        $this->assertSame($shared->id, Mail::host($admin, $this->customer($this->plan(['name' => 'EU 2', 'server_group_id' => $europe->id]), ['name' => 'Zeta Ltd', 'email' => 'it@zeta.example']), null)->id);
    }

    public function test_only_an_administrator_installs_wordpress_with_a_new_database_server_on_a_server_that_does_not_accept_new_websites(): void
    {
        $customer = $this->customer();
        $closed = $this->server(['name' => 'web-closed', 'accepts_websites' => false, 'agent_features' => [WordPress::FEATURE]]);
        $website = $this->website($customer, $closed, $this->image(), 'acme.example');
        $install = ['title' => 'Acme', 'adminUser' => 'owner', 'adminEmail' => 'owner@acme.example'];
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->postJson("/api/v1/websites/{$website->id}/wordpress", $install)
            ->assertJsonValidationErrors(['wordpress' => 'The website has no MariaDB database server with space for WordPress, and the server web-closed does not accept new database servers now. Ask an administrator to install WordPress.']);
        $this->assertSame(0, DatabaseServer::count());

        // A database server of the customer on the server with space is not new.
        $local = $this->databaseServerOf($website);
        $this->postJson("/api/v1/websites/{$website->id}/wordpress", $install)->assertAccepted();
        $this->assertSame($local->id, $website->databases()->firstOrFail()->database_server_id);

        // An administrator can make a new database server on the server.
        $other = $this->website($customer, $closed, Image::firstOrFail(), 'beta.example');
        $local->update(['status' => DatabaseServer::REMOVING]);
        $this->actingWith($this->user());
        $this->postJson("/api/v1/websites/{$other->id}/wordpress", $install)->assertAccepted();
        $this->assertSame(2, DatabaseServer::count());
    }

    public function test_a_new_plugin_container_goes_to_a_server_that_accepts_new_websites(): void
    {
        config(['cloudfactory.panel_domain' => 'panel.example.com']);
        $manifest = ['slug' => 'uptime', 'image' => ['ref' => 'ghcr.io/example/uptime:1.4.0', 'digest' => 'sha256:'.str_repeat('a', 64), 'port' => 9000]];
        $this->server(['name' => 'a-closed', 'accepts_websites' => false]);
        $this->server(['name' => 'b-reserved', 'server_group_id' => $this->group(['reserved' => true])->id]);
        $open = $this->server(['name' => 'c-open', 'server_group_id' => $this->group()->id]);

        $this->assertSame($open->id, Hosting::place($manifest, null, null)[0]->id);
        $open->update(['accepts_websites' => false]);
        try {
            Hosting::place($manifest, null, null);
            $this->fail('The panel put the container on a server that does not accept new websites.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('serverId', $e->errors());
        }
        // The panel server comes first. An administrator can select a different server.
        $panel = $this->server(['name' => 'panel', 'local' => true, 'accepts_websites' => false]);
        $this->assertSame($panel->id, Hosting::place($manifest, null, null)[0]->id);
        $this->assertSame($open->id, Hosting::place($manifest, $open->id, null)[0]->id);
    }
}
