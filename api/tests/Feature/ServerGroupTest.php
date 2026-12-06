<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\JoinToken;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\Setting;
use App\Services\Placement;
use Tests\TestCase;

/** Server groups, the default placement policy, and the group fields of servers, plans and join tokens. */
class ServerGroupTest extends TestCase
{
    private const PLAN = [
        'name' => 'Gold', 'websites' => 5, 'mailboxes' => 10, 'databases' => 5, 'phpExtensions' => ['opcache'],
        'limits' => ['vcpus' => 1, 'memoryBytes' => 1073741824, 'diskBytes' => 10737418240, 'diskIoBytesPerSecond' => 31457280, 'processes' => 75],
    ];

    public function test_an_administrator_makes_changes_and_removes_a_group(): void
    {
        $this->actingWith($this->user());

        $id = $this->postJson('/api/v1/server-groups', ['name' => 'Europe', 'description' => '  The servers in the EU.  '])->assertCreated()
            ->assertJsonPath('name', 'Europe')
            ->assertJsonPath('description', 'The servers in the EU.')
            ->assertJsonPath('placement', 'fewest-websites')
            ->assertJsonPath('reserved', false)
            ->assertJsonPath('servers', 0)
            ->assertJsonPath('plans', 0)
            ->json('id');
        $this->postJson('/api/v1/server-groups', ['name' => 'Europe'])->assertJsonValidationErrors('name');
        // The command line finds a group by its name, so a name in a different case is the same name.
        $this->postJson('/api/v1/server-groups', ['name' => 'europe'])->assertJsonValidationErrors(['name' => 'A server group with this name exists already.']);
        $this->postJson('/api/v1/server-groups', ['name' => 'Fast', 'placement' => 'fastest'])->assertJsonValidationErrors('placement');
        $this->postJson('/api/v1/server-groups', ['name' => str_repeat('a', 101)])->assertJsonValidationErrors('name');

        $this->patchJson("/api/v1/server-groups/{$id}", ['name' => 'EU', 'placement' => 'least-load', 'reserved' => true, 'description' => ''])->assertOk()
            ->assertJsonPath('name', 'EU')
            ->assertJsonPath('placement', 'least-load')
            ->assertJsonPath('reserved', true)
            ->assertJsonPath('description', null);
        // A change of one field keeps the others.
        $this->patchJson("/api/v1/server-groups/{$id}", ['placement' => 'random'])->assertOk()->assertJsonPath('name', 'EU')->assertJsonPath('reserved', true);
        $this->postJson('/api/v1/server-groups', ['name' => 'US']);
        $this->patchJson("/api/v1/server-groups/{$id}", ['name' => 'US'])->assertJsonValidationErrors('name');
        $this->patchJson("/api/v1/server-groups/{$id}", ['name' => 'us'])->assertJsonValidationErrors('name');
        // The group keeps its own name in a different case.
        $this->patchJson("/api/v1/server-groups/{$id}", ['name' => 'Eu'])->assertOk()->assertJsonPath('name', 'Eu');
        $this->patchJson("/api/v1/server-groups/{$id}", ['name' => 'EU'])->assertOk();

        $this->getJson('/api/v1/server-groups')->assertOk()->assertJsonPath('data.0.name', 'EU')->assertJsonPath('data.1.name', 'US');

        $this->deleteJson("/api/v1/server-groups/{$id}")->assertNoContent();
        $this->assertNull(ServerGroup::find($id));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Removed server group', 'target' => 'EU']);
    }

    public function test_only_an_administrator_uses_the_groups(): void
    {
        $group = ServerGroup::create(['name' => 'Europe']);
        $customer = $this->customer();
        foreach ([Role::Reseller, Role::Owner] as $role) {
            $this->actingWith($this->user($role, $customer));
            $this->getJson('/api/v1/server-groups')->assertForbidden();
            $this->postJson('/api/v1/server-groups', ['name' => 'Mine'])->assertForbidden();
            $this->patchJson("/api/v1/server-groups/{$group->id}", ['name' => 'Mine'])->assertForbidden();
            $this->deleteJson("/api/v1/server-groups/{$group->id}")->assertForbidden();
            $this->getJson('/api/v1/server-groups/placement')->assertForbidden();
            $this->putJson('/api/v1/server-groups/placement', ['policy' => 'random'])->assertForbidden();
        }
        // A token of an administrator needs the scope of the servers.
        $this->actingWith($this->user(), ['websites:write']);
        $this->getJson('/api/v1/server-groups')->assertForbidden();
        $this->actingWith($this->user(), ['servers:read']);
        $this->getJson('/api/v1/server-groups')->assertOk();
        $this->postJson('/api/v1/server-groups', ['name' => 'Mine'])->assertForbidden();
        $this->assertSame(1, ServerGroup::count());
    }

    public function test_a_group_with_servers_or_plans_stays(): void
    {
        $group = ServerGroup::create(['name' => 'Europe']);
        $server = $this->server(['server_group_id' => $group->id]);
        $plan = $this->plan(['name' => 'Gold', 'server_group_id' => $group->id]);
        $this->actingWith($this->user());

        $this->getJson('/api/v1/server-groups')->assertJsonPath('data.0.servers', 1)->assertJsonPath('data.0.plans', 1);
        $this->deleteJson("/api/v1/server-groups/{$group->id}")
            ->assertJsonValidationErrors(['group' => 'The server group Europe has 1 server. Move the servers to a different group, or remove them from the group, first.']);
        $server->update(['server_group_id' => null]);
        $this->deleteJson("/api/v1/server-groups/{$group->id}")
            ->assertJsonValidationErrors(['group' => 'These plans use the server group Europe: Gold. Select a different group for the plans first.']);
        $plan->update(['server_group_id' => null]);
        $this->deleteJson("/api/v1/server-groups/{$group->id}")->assertNoContent();
    }

    public function test_the_unused_join_tokens_of_a_removed_group_stop(): void
    {
        $group = ServerGroup::create(['name' => 'Europe']);
        $this->actingWith($this->user());
        $used = $this->postJson('/api/v1/servers/join-tokens', ['serverGroupId' => $group->id])->assertCreated()->json('token');
        $this->postJson('/api/agent/v1/join', $this->joinBody($used, 'web-9'))->assertCreated();
        $unused = $this->postJson('/api/v1/servers/join-tokens', ['serverGroupId' => $group->id])->assertCreated()->json('token');
        $other = $this->postJson('/api/v1/servers/join-tokens')->assertCreated()->json('token');
        Server::where('name', 'web-9')->update(['server_group_id' => null]);

        $this->deleteJson("/api/v1/server-groups/{$group->id}")->assertNoContent();
        // A server cannot join with no group from a token that had the group.
        $this->postJson('/api/agent/v1/join', $this->joinBody($unused, 'web-10'))->assertUnauthorized();
        $this->assertSame(2, JoinToken::count());
        $this->postJson('/api/agent/v1/join', $this->joinBody($other, 'web-11'))->assertCreated();
    }

    public function test_the_default_placement_policy(): void
    {
        $this->actingWith($this->user());

        $this->getJson('/api/v1/server-groups/placement')->assertOk()->assertExactJson(['policy' => 'fewest-websites']);
        $this->putJson('/api/v1/server-groups/placement', ['policy' => 'least-load'])->assertOk()->assertExactJson(['policy' => 'least-load']);
        $this->putJson('/api/v1/server-groups/placement', ['policy' => 'fastest'])->assertJsonValidationErrors('policy');
        $this->assertSame(['policy' => 'least-load'], Setting::get(Placement::SETTING));
        $this->getJson('/api/v1/server-groups/placement')->assertExactJson(['policy' => 'least-load']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed placement of new websites', 'target' => 'least-load']);
    }

    public function test_an_administrator_sets_the_group_of_a_server_and_turns_off_new_websites(): void
    {
        $group = ServerGroup::create(['name' => 'Europe']);
        $server = $this->server();
        $this->actingWith($this->user());

        $this->getJson("/api/v1/servers/{$server->id}")->assertJsonPath('serverGroupId', null)->assertJsonPath('acceptsWebsites', true);
        $this->patchJson("/api/v1/servers/{$server->id}", ['serverGroupId' => $group->id, 'acceptsWebsites' => false])->assertOk()
            ->assertJsonPath('serverGroupId', $group->id)
            ->assertJsonPath('acceptsWebsites', false);
        $this->getJson('/api/v1/servers')->assertJsonPath('data.0.serverGroupId', $group->id)->assertJsonPath('data.0.acceptsWebsites', false);
        $this->patchJson("/api/v1/servers/{$server->id}", ['serverGroupId' => 'nope'])->assertJsonValidationErrors('serverGroupId');
        $this->patchJson("/api/v1/servers/{$server->id}", ['acceptsWebsites' => 'maybe'])->assertJsonValidationErrors('acceptsWebsites');
        $this->patchJson("/api/v1/servers/{$server->id}", ['serverGroupId' => null, 'acceptsWebsites' => true])->assertOk()
            ->assertJsonPath('serverGroupId', null)->assertJsonPath('acceptsWebsites', true);

        // A server that leaves with its group keeps its websites and loses the group.
        $server->update(['server_group_id' => $group->id]);
        $group->delete();
        $this->assertNull($server->fresh()->server_group_id);
    }

    public function test_a_plan_has_a_server_group(): void
    {
        $group = ServerGroup::create(['name' => 'Europe']);
        $this->actingWith($this->user());

        $id = $this->postJson('/api/v1/plans', self::PLAN + ['serverGroupId' => $group->id])->assertCreated()->assertJsonPath('serverGroupId', $group->id)->json('id');
        $this->getJson('/api/v1/plans')->assertJsonPath('data.0.serverGroupId', $group->id);
        // A change that does not give the group keeps it.
        $this->patchJson("/api/v1/plans/{$id}", self::PLAN + ['websites' => 6])->assertOk()->assertJsonPath('serverGroupId', $group->id);
        $this->patchJson("/api/v1/plans/{$id}", self::PLAN + ['serverGroupId' => 'nope'])->assertJsonValidationErrors('serverGroupId');
        $this->patchJson("/api/v1/plans/{$id}", self::PLAN + ['serverGroupId' => null])->assertOk()->assertJsonPath('serverGroupId', null);
        $this->postJson('/api/v1/plans', self::PLAN + ['name' => 'Silver'])->assertCreated()->assertJsonPath('serverGroupId', null);
    }

    public function test_a_new_server_gets_the_group_and_the_location_of_its_join_token(): void
    {
        $group = ServerGroup::create(['name' => 'Europe']);
        $this->actingWith($this->user());

        $this->postJson('/api/v1/servers/join-tokens', ['serverGroupId' => 'nope'])->assertJsonValidationErrors('serverGroupId');
        $this->postJson('/api/v1/servers/join-tokens', ['location' => str_repeat('a', 101)])->assertJsonValidationErrors('location');
        $token = $this->postJson('/api/v1/servers/join-tokens', ['serverGroupId' => $group->id, 'location' => 'Frankfurt'])->assertCreated()->json('token');
        $this->assertSame([$group->id, 'Frankfurt'], [JoinToken::sole()->server_group_id, JoinToken::sole()->location]);

        $this->postJson('/api/agent/v1/join', $this->joinBody($token, 'web-9'))->assertCreated();
        $server = Server::where('name', 'web-9')->sole();
        $this->assertSame([$group->id, 'Frankfurt', true], [$server->server_group_id, $server->location, $server->fresh()->accepts_websites]);

        // A token with no group and no location: the server has none.
        $token = $this->postJson('/api/v1/servers/join-tokens')->assertCreated()->json('token');
        $this->postJson('/api/agent/v1/join', $this->joinBody($token, 'web-10'))->assertCreated();
        $this->assertSame([null, ''], [Server::where('name', 'web-10')->sole()->server_group_id, Server::where('name', 'web-10')->sole()->location]);
    }

    private function joinBody(string $token, string $name): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => "{$name}.internal"], $key), null, $key, 30);
        openssl_x509_export($cert, $pem);

        return [
            'token' => $token, 'name' => $name, 'agentUrl' => "https://{$name}.internal:7443",
            'certificateSha256' => openssl_x509_fingerprint($cert, 'sha256'), 'certificatePem' => $pem, 'agentVersion' => '0.1.0',
            'os' => 'debian-13', 'arch' => 'arm64', 'roles' => ['web'],
        ];
    }
}
