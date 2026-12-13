<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TeamRole;
use App\Http\Controllers\Api\AuthController;
use App\Models\JoinToken;
use App\Models\ProviderServer;
use App\Models\ServerProviderAccount;
use App\Models\Setting;
use App\Models\User;
use App\Services\Plugins\Manifest;
use App\Services\ServerProviders\Providers;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeServerProvider;
use Tests\TestCase;

/**
 * Server providers through plugins (cf-server-provider/1): the manifest, the accounts with
 * their credentials, and the catalogue. ProviderServerTest has the new servers.
 */
class ServerProviderTest extends TestCase
{
    use FakeServerProvider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServerProvider();
    }

    public function test_the_manifest_can_offer_server_providers(): void
    {
        $spec = $this->plugin->serverProviders()[0];
        $this->assertSame(['id' => 'hetzner', 'name' => 'Hetzner', 'path' => '/servers/hetzner'], array_diff_key($spec, ['credentials' => 0]));
        $this->assertSame(['id' => 'apiToken', 'label' => 'API token', 'secret' => true, 'optional' => false, 'hint' => ''], $spec['credentials'][0]);
        $this->assertSame(['id' => 'projectId', 'label' => 'Project ID', 'secret' => false, 'optional' => true, 'hint' => ''], $spec['credentials'][1]);
        $this->assertSame([], Manifest::parse(json_encode(['schema' => 1, 'slug' => 'x', 'name' => 'X', 'version' => '1.0.0', 'publisher' => 'X', 'scopes' => []]))['serverProviders']);

        foreach ([
            ['id' => 'x', 'name' => 'X', 'path' => '/../servers'],
            ['id' => 'x', 'name' => 'X', 'path' => 'servers'],
            ['id' => 'Not A Slug', 'name' => 'X', 'path' => '/servers'],
            ['id' => 'x', 'name' => 'X', 'path' => '/servers', 'credentials' => [['id' => 'api-token', 'label' => 'Token']]],
            ['id' => 'x', 'name' => 'X', 'path' => '/servers', 'credentials' => [['id' => 'token', 'label' => 'A'], ['id' => 'token', 'label' => 'B']]],
        ] as $provider) {
            try {
                Manifest::parse(json_encode(['schema' => 1, 'slug' => 'x', 'name' => 'X', 'version' => '1.0.0', 'publisher' => 'X', 'scopes' => [], 'serverProviders' => [$provider]]));
                $this->fail('The manifest is not valid: '.json_encode($provider));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_administrator_adds_an_account_and_the_plugin_checks_the_credentials(): void
    {
        $this->actingWith($this->user());
        $this->getJson('/api/v1/server-provider-accounts')->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('providers.0', [
                'pluginId' => $this->plugin->id, 'pluginName' => 'Hetzner Cloud servers', 'id' => 'hetzner', 'name' => 'Hetzner',
                'credentials' => $this->plugin->serverProviders()[0]['credentials'],
            ]);

        $post = fn (array $body) => $this->postJson('/api/v1/server-provider-accounts', $body + ['name' => 'Hetzner production', 'pluginId' => $this->plugin->id, 'provider' => 'hetzner']);
        $post(['credentials' => []])->assertUnprocessable()->assertJsonPath('errors', ['credentials.apiToken' => ['Enter the API token.']]);
        $post(['credentials' => ['apiToken' => 'x', 'password' => 'y']])->assertUnprocessable()->assertJsonValidationErrors(['credentials.password' => 'Hetzner has no field "password".']);
        $post(['credentials' => ['apiToken' => 'x'], 'provider' => 'digitalocean'])->assertUnprocessable()->assertJsonPath('errors.provider.0', 'Select a server provider of a plugin that is on.');
        $this->assertSame([], $this->calls);

        // The plugin refuses the token, and the panel shows its error.
        $this->answers['verify'] = [422, ['error' => 'Hetzner refused the API token. Make a token with the permission Read & Write in the project of the new servers.']];
        $post(['credentials' => ['apiToken' => 'bad']])->assertUnprocessable()
            ->assertJsonPath('errors.credentials.0', 'Hetzner refused the API token. Make a token with the permission Read & Write in the project of the new servers.');
        // No answer: the error does not show the address of the plugin.
        $this->answers['verify'] = [502, []];
        $error = $post(['credentials' => ['apiToken' => 'bad']])->assertUnprocessable()->json('errors.credentials.0');
        $this->assertSame('The plugin of Hetzner did not answer. Try again later.', $error);
        $this->assertDatabaseCount('server_provider_accounts', 0);

        $this->answers['verify'] = [200, ['account' => '  Example Ltd  ']];
        $response = $post(['credentials' => ['apiToken' => ' '.self::API_TOKEN.' ', 'projectId' => '1234567']])->assertCreated()
            ->assertJsonPath('name', 'Hetzner production')
            ->assertJsonPath('pluginId', $this->plugin->id)
            ->assertJsonPath('provider', 'hetzner')
            ->assertJsonPath('providerName', 'Hetzner')
            ->assertJsonPath('available', true)
            ->assertJsonPath('account', 'Example Ltd')
            ->assertJsonPath('credentials', ['apiToken' => null, 'projectId' => '1234567'])
            ->assertJsonPath('servers', 0);
        $this->assertStringNotContainsString(self::API_TOKEN, $response->getContent());

        $verify = $this->callsFor('verify');
        $last = end($verify);
        $this->assertSame('https://servers.example.net/servers/hetzner', $last['url']);
        $this->assertSame('server.provider', $last['event']);
        $this->assertStringStartsWith('t=', $last['signature']);
        $this->assertSame(['contract' => 'cf-server-provider/1', 'provider' => 'hetzner', 'operation' => 'verify', 'credentials' => ['apiToken' => self::API_TOKEN, 'projectId' => '1234567'], 'server' => null],
            array_intersect_key($last, array_flip(['contract', 'provider', 'operation', 'credentials', 'server'])));
        $this->assertMatchesRegularExpression('/^[0-9a-z]{26}$/', $last['id']);
        // The database has the credentials encrypted.
        $account = ServerProviderAccount::firstOrFail();
        $this->assertStringNotContainsString(self::API_TOKEN, (string) $account->getRawOriginal('credentials'));
        $this->assertSame(self::API_TOKEN, $account->credentials['apiToken']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Added server provider account', 'target' => 'Hetzner production (Hetzner)']);

        // An empty secret keeps its value. The new values go to the plugin first.
        $calls = count($this->calls);
        $this->patchJson("/api/v1/server-provider-accounts/{$account->id}", ['name' => 'Main', 'credentials' => ['apiToken' => '', 'projectId' => '7654321']])->assertOk()
            ->assertJsonPath('name', 'Main')->assertJsonPath('credentials.projectId', '7654321');
        $this->assertSame(self::API_TOKEN, $account->fresh()->credentials['apiToken']);
        $this->assertSame(['apiToken' => self::API_TOKEN, 'projectId' => '7654321'], $this->calls[$calls]['credentials']);
        // A new name only does not call the plugin.
        $this->patchJson("/api/v1/server-provider-accounts/{$account->id}", ['name' => 'Production'])->assertOk()->assertJsonPath('name', 'Production');
        $this->assertCount($calls + 1, $this->calls);
        $this->answers['verify'] = [422, ['error' => 'Hetzner refused the API token.']];
        $this->patchJson("/api/v1/server-provider-accounts/{$account->id}", ['credentials' => ['apiToken' => 'other']])->assertUnprocessable()->assertJsonPath('errors.credentials.0', 'Hetzner refused the API token.');
        $this->assertSame(self::API_TOKEN, $account->fresh()->credentials['apiToken']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed server provider account', 'target' => 'Production (Hetzner)']);

        // A plugin that is off: the account stays, but the panel cannot use it.
        $this->plugin->update(['enabled' => false]);
        $this->getJson('/api/v1/server-provider-accounts')->assertOk()->assertJsonPath('data.0.available', false)->assertJsonPath('providers', []);
        $this->patchJson("/api/v1/server-provider-accounts/{$account->id}", ['credentials' => ['apiToken' => 'new']])->assertUnprocessable()
            ->assertJsonPath('errors.credentials.0', 'The plugin Hetzner Cloud servers is off. Turn it on, on the page Plugins.');

        $this->deleteJson("/api/v1/server-provider-accounts/{$account->id}")->assertNoContent();
        $this->assertDatabaseCount('server_provider_accounts', 0);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Removed server provider account', 'target' => 'Production (Hetzner)']);
    }

    public function test_only_administrators_with_the_scope_of_the_servers_use_the_accounts(): void
    {
        $this->actingWith($this->user());
        $account = $this->serverAccount();
        // A server that waits to join, and a server that joined. Both are at the provider.
        $row = fn (array $values) => ProviderServer::create($values + [
            'server_provider_account_id' => $account->id, 'roles' => ['web'], 'location' => 'nbg1', 'server_type' => 'cx32', 'image' => 'debian-13',
            'spec' => [], 'provider_id' => '61822743', 'expires_at' => now()->addHour(),
        ]);
        $waiting = $row(['name' => 'web-05', 'state' => ProviderServer::JOINING]);
        $joined = $this->server(['name' => 'web-06']);
        $row(['name' => 'web-06', 'state' => ProviderServer::JOINED, 'server_id' => $joined->id, 'provider_id' => '61822744']);
        $routes = fn () => [
            $this->getJson('/api/v1/server-provider-accounts'),
            $this->getJson('/api/v1/provider-servers'),
            $this->postJson('/api/v1/server-provider-accounts', ['name' => 'Second', 'pluginId' => $this->plugin->id, 'provider' => 'hetzner', 'credentials' => ['apiToken' => 'x']]),
            $this->patchJson("/api/v1/server-provider-accounts/{$account->id}", ['name' => 'Mine']),
            $this->deleteJson("/api/v1/server-provider-accounts/{$account->id}"),
            $this->getJson("/api/v1/server-provider-accounts/{$account->id}/catalogue"),
            $this->postJson('/api/v1/provider-servers', ['accountId' => $account->id, 'name' => 'web-04', 'location' => 'nbg1', 'serverType' => 'cx32', 'image' => 'debian-13']),
            $this->deleteJson("/api/v1/provider-servers/{$waiting->id}?atProvider=1"),
            $this->deleteJson("/api/v1/servers/{$joined->id}?atProvider=1"),
        ];

        $customer = $this->customer();
        foreach ([Role::Reseller, Role::Owner] as $role) {
            $this->actingWith($this->user($role, $customer));
            foreach ($routes() as $response) {
                $response->assertForbidden();
            }
        }

        // A token with the read scope lists, and changes nothing. The catalogue needs the write scope.
        $this->actingWith($this->user(), ['servers:read']);
        [$list, $servers, $add, $change, $remove, $catalogue, $create, $discard, $delete] = $routes();
        $list->assertOk();
        $servers->assertOk();
        foreach ([$add, $change, $remove, $catalogue, $create, $discard, $delete] as $response) {
            $response->assertForbidden();
        }

        // The team roles: Support reads, and an operator changes the servers.
        $support = $this->user();
        $support->update(['team_role' => TeamRole::Support]);
        $this->totp($support);
        $session = AuthController::sessionToken($support)->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($session)->getJson('/api/v1/server-provider-accounts')->assertOk();
        $this->withToken($session)->getJson("/api/v1/server-provider-accounts/{$account->id}/catalogue")->assertForbidden();
        $this->withToken($session)->postJson('/api/v1/server-provider-accounts', ['name' => 'Second', 'pluginId' => $this->plugin->id, 'provider' => 'hetzner', 'credentials' => ['apiToken' => 'x']])->assertForbidden();
        $operator = $this->user();
        $operator->update(['team_role' => TeamRole::Operator]);
        $this->totp($operator);
        $session = AuthController::sessionToken($operator)->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($session)->postJson('/api/v1/server-provider-accounts', ['name' => 'Second', 'pluginId' => $this->plugin->id, 'provider' => 'hetzner', 'credentials' => ['apiToken' => 'x']])->assertCreated();
        $this->withToken($session)->getJson("/api/v1/server-provider-accounts/{$account->id}/catalogue")->assertOk();
        $this->app['auth']->forgetGuards();

        // A plugin cannot add accounts, or create or delete servers: a created server joins the panel.
        $pluginUser = User::factory()->create(['role' => Role::Administrator, 'plugin_id' => $this->plugin->id]);
        $this->actingWith($pluginUser);
        [$list, $servers, $add, $change, $remove, $catalogue, $create, $discard, $delete] = $routes();
        $list->assertOk();
        foreach ([$add, $change, $remove, $catalogue, $create, $discard, $delete] as $response) {
            $response->assertForbidden()->assertJsonPath('message', 'A plugin cannot make this request.');
        }
        $this->assertSame(2, ServerProviderAccount::count());
        // Nobody of these deleted a server at the provider, or removed a server from the panel.
        $this->assertCount(0, $this->callsFor('remove'));
        $this->assertCount(0, $this->callsFor('create'));
        $this->assertSame(ProviderServer::JOINING, $waiting->fresh()->state);
        $this->assertNotNull($joined->fresh());
    }

    public function test_the_catalogue_has_only_the_choices_that_cloudfactory_supports(): void
    {
        $this->actingWith($this->user());
        $account = $this->serverAccount();
        $gb = self::GB;

        $this->getJson("/api/v1/server-provider-accounts/{$account->id}/catalogue")->assertOk()->assertExactJson([
            'currency' => 'EUR',
            'locations' => [
                ['id' => 'nbg1', 'name' => 'Nuremberg', 'country' => 'DE'],
                ['id' => 'fsn1', 'name' => 'Falkenstein', 'country' => 'DE'],
                ['id' => '7', 'name' => '7', 'country' => null],
            ],
            // The lowest price first, and a type with no price last.
            'serverTypes' => [
                ['id' => 'cx22', 'name' => 'CX22', 'cpus' => 2, 'memoryBytes' => 4 * $gb, 'diskBytes' => 40 * $gb, 'architecture' => 'x86-64', 'locations' => ['fsn1', 'nbg1'],
                    'prices' => [['location' => null, 'monthly' => 3.79, 'hourly' => 0.006]]],
                ['id' => 'cax21', 'name' => 'CAX21', 'cpus' => 4, 'memoryBytes' => 8 * $gb, 'diskBytes' => 80 * $gb, 'architecture' => 'arm64', 'locations' => ['fsn1'],
                    'prices' => [['location' => 'fsn1', 'monthly' => 6.49, 'hourly' => 0.0104]]],
                ['id' => 'cx32', 'name' => 'CX32', 'cpus' => 4, 'memoryBytes' => 8 * $gb, 'diskBytes' => 80 * $gb, 'architecture' => 'x86-64', 'locations' => ['fsn1', 'nbg1'],
                    'prices' => [['location' => 'fsn1', 'monthly' => 6.8, 'hourly' => 0.0109], ['location' => 'nbg1', 'monthly' => 6.8, 'hourly' => 0.0109]]],
                ['id' => 'ccx13', 'name' => 'CCX13', 'cpus' => 2, 'memoryBytes' => 8 * $gb, 'diskBytes' => 0, 'architecture' => 'x86-64', 'locations' => ['nbg1'], 'prices' => []],
            ],
            'images' => [
                ['id' => 'debian-13', 'name' => 'Debian 13', 'os' => 'debian-13', 'architectures' => ['x86-64', 'arm64']],
                ['id' => 'ubuntu-26.04', 'name' => 'Ubuntu 26.04 LTS', 'os' => 'ubuntu-26.04', 'architectures' => ['x86-64']],
                ['id' => '2284', 'name' => 'Ubuntu 26.04 LTS ARM', 'os' => 'ubuntu-26.04', 'architectures' => ['arm64']],
            ],
            'sshKeys' => [
                ['id' => '1234567', 'name' => 'Admin laptop', 'fingerprint' => 'b7:2f:00:11'],
                ['id' => 'ci-key', 'name' => 'CI', 'fingerprint' => null],
            ],
        ]);
        $catalogue = $this->callsFor('catalogue');
        $this->assertCount(1, $catalogue);
        $this->assertSame(['apiToken' => self::API_TOKEN, 'projectId' => '1234567'], $catalogue[0]['credentials']);
        $this->assertNull($catalogue[0]['server']);

        // The panel keeps the catalogue. "fresh" asks the plugin again.
        $this->getJson("/api/v1/server-provider-accounts/{$account->id}/catalogue")->assertOk();
        $this->assertCount(1, $this->callsFor('catalogue'));
        $this->getJson("/api/v1/server-provider-accounts/{$account->id}/catalogue?fresh=1")->assertOk();
        $this->assertCount(2, $this->callsFor('catalogue'));

        // An answer with no lists, or an error, is not a catalogue. The panel keeps no error.
        $this->answers['catalogue'] = [200, ['locations' => []]];
        $this->getJson("/api/v1/server-provider-accounts/{$account->id}/catalogue?fresh=1")->assertUnprocessable()
            ->assertJsonPath('errors.account.0', 'The plugin of Hetzner gave no catalogue.');
        $this->answers['catalogue'] = [502, ['error' => 'Hetzner did not answer: timeout.']];
        $this->getJson("/api/v1/server-provider-accounts/{$account->id}/catalogue")->assertUnprocessable()
            ->assertJsonPath('errors.account.0', 'Hetzner did not answer: timeout.');
        $this->assertCount(4, $this->callsFor('catalogue'));

        $this->plugin->update(['enabled' => false]);
        $this->getJson("/api/v1/server-provider-accounts/{$account->id}/catalogue")->assertUnprocessable()
            ->assertJsonPath('errors.account.0', 'The plugin Hetzner Cloud servers is off. Turn it on, on the page Plugins.');
        $this->assertCount(4, $this->callsFor('catalogue'));
    }

    public function test_the_panel_keeps_only_valid_values_of_a_server(): void
    {
        $this->assertSame([
            'id' => '61822743', 'state' => 'unknown', 'addresses' => ['203.0.113.44', '2001:db8:44::1'], 'consoleUrl' => null,
        ], Providers::server(['id' => 61822743, 'state' => 'exploded', 'addresses' => ['0.0.0.0', '::', '0:0:0:0:0:0:0:0', '203.0.113.44', '203.0.113.44', 'x', 7, '2001:db8:44::1'], 'consoleUrl' => 'http://console.example']));
        $this->assertSame('https://console.hetzner.com/projects', Providers::server(['id' => 'a', 'consoleUrl' => 'https://console.hetzner.com/projects'])['consoleUrl']);
        $this->assertNull(Providers::server(['id' => 'a', 'consoleUrl' => 'https://'.str_repeat('a', 300).'.example'])['consoleUrl']);
        $this->assertCount(8, Providers::server(['id' => 'a', 'addresses' => array_map(fn ($i) => "203.0.113.{$i}", range(1, 12))])['addresses']);
        $this->assertNull(Providers::server(['id' => 'with space']));
        $this->assertNull(Providers::server(['id' => str_repeat('a', 101)]));
        $this->assertNull(Providers::server(['state' => 'running']));
        $this->assertNull(Providers::server('61822743'));
    }

    public function test_an_account_with_servers_and_its_plugin_stay(): void
    {
        $this->actingWith($this->user());
        $account = $this->serverAccount();
        [$join] = JoinToken::issue(now()->addHour());
        ProviderServer::create([
            'server_provider_account_id' => $account->id, 'join_token_id' => $join->id, 'name' => 'web-04', 'roles' => ['web'],
            'location' => 'nbg1', 'server_type' => 'cx32', 'image' => 'debian-13', 'spec' => [], 'state' => ProviderServer::JOINING, 'expires_at' => now()->addHour(),
        ]);
        $this->getJson('/api/v1/server-provider-accounts')->assertOk()->assertJsonPath('data.0.servers', 1);

        $this->deleteJson("/api/v1/server-provider-accounts/{$account->id}")->assertUnprocessable()
            ->assertJsonPath('errors.account.0', '1 server that the panel made uses this account. Remove the servers from the panel first.');

        // The plugin needs a password.
        $this->deleteJson("/api/v1/plugins/{$this->plugin->id}", ['password' => 'password'])->assertUnprocessable()
            ->assertJsonPath('errors.plugin.0', '1 server provider account uses this plugin. Remove the accounts on the page Server providers first.');
        $this->assertSame(['hetzner'], array_column($this->getJson("/api/v1/plugins/{$this->plugin->id}")->assertOk()->json('serverProviders'), 'id'));

        Setting::put('plugins.developer_mode', true);
        $manifest = json_encode(['schema' => 1, 'slug' => 'server-hetzner', 'name' => 'Hetzner Cloud servers', 'version' => '2.0.0', 'publisher' => 'Example Ltd', 'scopes' => []]);
        $this->putJson("/api/v1/plugins/{$this->plugin->id}", ['manifest' => $manifest, 'password' => 'password'])->assertUnprocessable()
            ->assertJsonPath('errors.manifest.0', 'The new version does not offer the server provider "hetzner". Server provider accounts use it. Remove the accounts first.');
        $this->assertSame(1, ServerProviderAccount::count());
    }
}
