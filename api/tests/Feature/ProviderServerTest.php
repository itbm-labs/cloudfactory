<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\JoinToken;
use App\Models\ProviderServer;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerProviderAccount;
use App\Models\Setting;
use App\Services\Plugins\Outbound;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeServerProvider;
use Tests\TestCase;

/**
 * New servers at cloud providers (cf-server-provider/1): the user data with the join token, the
 * outcomes of "create", the scheduled check, the join, and the removal.
 */
class ProviderServerTest extends TestCase
{
    use FakeServerProvider;

    private const LIMIT = '10 new servers at providers did not join the panel yet. Wait until a server joins, or delete a server at its provider, first. A server that you remove only from the panel counts for 60 minutes after its creation.';

    private ServerProviderAccount $account;

    private ServerGroup $group;

    private string $caPem;

    /** @var list<string> The messages of the log. */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServerProvider();
        config(['cloudfactory.panel_domain' => 'panel.example.com', 'cloudfactory.install_url' => 'https://github.com/itbm-labs/cloudfactory/releases/download/v0.9.0/install.sh']);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'Cloudfactory panel CA'], $key), null, $key, 3650), $pem);
        $this->caPem = $pem;
        Setting::put('panel_certificate', ['caCertificate' => $this->caPem]);
        Log::listen(function (MessageLogged $e) {
            $this->logged[] = $e->message.' '.json_encode($e->context);
        });
        $this->actingWith($this->user());
        $this->account = $this->serverAccount();
        $this->group = ServerGroup::create(['name' => 'Europe']);
    }

    /** @param  array<string, mixed>  $body */
    private function create(array $body = []): TestResponse
    {
        return $this->postJson('/api/v1/provider-servers', $body + [
            'accountId' => $this->account->id, 'name' => 'web-04', 'location' => 'nbg1', 'serverType' => 'cx32', 'image' => 'debian-13',
            'roles' => ['web', 'database'], 'serverGroupId' => $this->group->id, 'sshKeys' => ['1234567'],
        ]);
    }

    /** The join token in the user data of the last "create" request. */
    private function lastToken(): string
    {
        $create = $this->callsFor('create');
        preg_match("/CF_JOIN_TOKEN='(cfj_[A-Za-z0-9]{32})'/", end($create)['server']['userData'], $m);

        return $m[1];
    }

    /** @return array<string, mixed> The request of a new agent. */
    private function joinBody(string $token, string $name = 'other-name'): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'web-04.internal'], $key), null, $key, 30);
        openssl_x509_export($cert, $pem);

        return [
            'token' => $token, 'name' => $name, 'agentUrl' => 'https://203.0.113.44:7443',
            'certificateSha256' => openssl_x509_fingerprint($cert, 'sha256'), 'certificatePem' => $pem, 'agentVersion' => '0.1.0',
            'os' => 'debian-13', 'arch' => 'x86-64', 'roles' => ['web'],
        ];
    }

    private function check(): void
    {
        $this->artisan('cloudfactory:check-provider-servers')->assertSuccessful();
    }

    /** @param  list<string>  $secrets */
    private function assertSecretsNowhere(array $secrets, string $when): void
    {
        // The names with no schema, so that the test is the same for SQLite and PostgreSQL.
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            // The values only: a column can have the name "password".
            $rows = json_encode(DB::table($table)->get()->map(fn ($row) => array_values((array) $row)));
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $rows, "The table {$table} has a secret as plain text {$when}.");
            }
        }
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, implode("\n", $this->logged), "The log has a secret {$when}.");
        }
    }

    public function test_the_panel_creates_a_server_with_user_data_that_installs_cloudfactory_and_joins(): void
    {
        $this->freezeSecond();
        // A refused create logs a warning, with no payload.
        $this->answers['create'] = [422, ['error' => 'Hetzner has no free server of the type cx32 in nbg1 now. Select a different location or server type.']];
        $this->create()->assertUnprocessable();
        $refused = $this->lastToken();
        $this->answers['create'] = [201, ['server' => ['id' => 61822743, 'state' => 'starting', 'addresses' => ['203.0.113.44', '2001:db8:44::1', '0.0.0.0'], 'consoleUrl' => 'https://console.hetzner.com/projects/1234567/servers/61822743/overview', 'rootPassword' => 'do-not-keep']]];

        $response = $this->create()->assertCreated()
            ->assertJsonPath('name', 'web-04')
            ->assertJsonPath('accountId', $this->account->id)
            ->assertJsonPath('accountName', 'Hetzner production')
            ->assertJsonPath('provider', 'hetzner')
            ->assertJsonPath('providerName', 'Hetzner')
            ->assertJsonPath('available', true)
            ->assertJsonPath('location', 'nbg1')
            ->assertJsonPath('locationName', 'Nuremberg')
            ->assertJsonPath('serverType', 'cx32')
            ->assertJsonPath('serverTypeName', 'CX32')
            ->assertJsonPath('cpus', 4)
            ->assertJsonPath('memoryBytes', 8 * self::GB)
            ->assertJsonPath('diskBytes', 80 * self::GB)
            ->assertJsonPath('architecture', 'x86-64')
            ->assertJsonPath('price', ['monthly' => 6.8, 'hourly' => 0.0109, 'currency' => 'EUR'])
            ->assertJsonPath('image', 'debian-13')
            ->assertJsonPath('imageName', 'Debian 13')
            ->assertJsonPath('roles', ['web', 'database'])
            ->assertJsonPath('serverGroupId', $this->group->id)
            ->assertJsonPath('state', 'joining')
            ->assertJsonPath('providerId', '61822743')
            ->assertJsonPath('providerState', 'starting')
            ->assertJsonPath('addresses', ['203.0.113.44', '2001:db8:44::1'])
            ->assertJsonPath('consoleUrl', 'https://console.hetzner.com/projects/1234567/servers/61822743/overview')
            ->assertJsonPath('error', null)
            ->assertJsonPath('serverId', null)
            ->assertJsonPath('expiresAt', now()->addMinutes(60)->toIso8601String())
            ->assertJsonPath('joinedAt', null);
        $row = ProviderServer::findOrFail($response->json('id'));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Created server at provider', 'target' => 'web-04 (Hetzner)']);
        $this->assertSame(1, AuditEntry::where('action', 'Created server at provider')->count());

        $create = $this->callsFor('create');
        $this->assertCount(2, $create);
        $this->assertSame('server.provider', $create[1]['event']);
        $server = $create[1]['server'];
        $this->assertSame(['reference' => $row->id, 'name' => 'web-04', 'location' => 'nbg1', 'serverType' => 'cx32', 'image' => 'debian-13', 'sshKeys' => ['1234567']],
            array_diff_key($server, ['userData' => 0]));
        $token = $this->lastToken();
        $pin = openssl_x509_fingerprint(openssl_x509_read($this->caPem), 'sha256');
        $this->assertSame(implode("\n", [
            '#!/bin/sh',
            '# Cloudfactory: installs Cloudfactory on this server and joins the panel panel.example.com as web-04.',
            '# The join token below works one time, until '.now()->addMinutes(60)->toIso8601String().'.',
            'set -eu',
            'export DEBIAN_FRONTEND=noninteractive',
            '# On the first boot, apt-daily or unattended-upgrades can hold the apt lock. Wait up to 10 minutes.',
            'i=0',
            'while pgrep -x \'apt|apt-get|dpkg|unattended-upgr\' >/dev/null 2>&1 && [ "$i" -lt 120 ]; do i=$((i + 1)); sleep 5; done',
            'printf \'DPkg::Lock::Timeout "600";\n\' > /etc/apt/apt.conf.d/50cloudfactory-lock',
            'if ! command -v curl >/dev/null 2>&1 || ! command -v openssl >/dev/null 2>&1; then',
            "\tapt-get update -q",
            "\tapt-get install -y -q curl ca-certificates openssl",
            'fi',
            "curl -fsSL --proto '=https' --tlsv1.2 --retry 5 --retry-delay 10 --retry-all-errors -o /root/cloudfactory-install.sh 'https://github.com/itbm-labs/cloudfactory/releases/download/v0.9.0/install.sh'",
            "CF_JOIN_TOKEN='{$token}' sh /root/cloudfactory-install.sh --join - --panel 'https://panel.example.com' --panel-ca-sha256 '{$pin}' --name 'web-04' --roles 'web,database'",
            'rm -f /root/cloudfactory-install.sh /etc/apt/apt.conf.d/50cloudfactory-lock',
        ])."\n", $server['userData']);

        // The panel keeps only the hash of the token, for one server, for 60 minutes.
        $join = JoinToken::where('token_hash', hash('sha256', $token))->sole();
        $this->assertSame($join->id, $row->join_token_id);
        $this->assertTrue($join->expires_at->equalTo(now()->addMinutes(60)));
        $this->assertSame($this->group->id, $join->server_group_id);
        $this->assertSame('Nuremberg', $join->location);
        // The refused server left no token.
        $this->assertSame(1, JoinToken::count());

        // The token and the credentials are in no table, no log message and no answer.
        $this->assertNotEmpty($this->logged);
        $secrets = [$token, $refused, self::API_TOKEN, 'do-not-keep'];
        $this->assertSecretsNowhere($secrets, 'after the create');
        $list = $this->getJson('/api/v1/provider-servers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $row->id);
        foreach ([$response->getContent(), $list->getContent()] as $answer) {
            foreach ([...$secrets, 'userData', 'cfj_'] as $secret) {
                $this->assertStringNotContainsString($secret, $answer);
            }
        }

        // The agent joins with the token. The name and the roles come from the row, the group
        // and the location from the token.
        $this->postJson('/api/agent/v1/join', $this->joinBody($token))->assertCreated();
        $joined = Server::where('name', 'web-04')->sole();
        $this->assertSame(['web', 'database'], $joined->roles);
        $this->assertSame($this->group->id, $joined->server_group_id);
        $this->assertSame('Nuremberg', $joined->location);
        $row->refresh();
        $this->assertSame(ProviderServer::JOINED, $row->state);
        $this->assertSame($joined->id, $row->server_id);
        $this->assertNotNull($row->joined_at);
        $this->getJson('/api/v1/provider-servers')->assertOk()->assertJsonPath('data.0.state', 'joined')->assertJsonPath('data.0.serverId', $joined->id);
        $this->assertSecretsNowhere($secrets, 'after the join');

        // The check stops for a server that joined. The token works one time.
        $this->travel(2)->minutes();
        $this->check();
        $this->assertCount(0, $this->callsFor('status'));
        $this->postJson('/api/agent/v1/join', $this->joinBody($token, 'web-99'))->assertUnauthorized();
    }

    public function test_the_choices_must_be_in_the_catalogue_and_the_name_must_be_free(): void
    {
        // The test sends more than 10 requests in one minute.
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->create(['location' => 'ash'])->assertUnprocessable()->assertJsonValidationErrors(['location' => 'Select a location of Hetzner.']);
        $this->create(['serverType' => 'cax21'])->assertUnprocessable()->assertJsonValidationErrors(['serverType' => 'Select a server type that Hetzner offers in Nuremberg.']);
        $this->create(['serverType' => 'tiny'])->assertUnprocessable()->assertJsonValidationErrors('serverType');
        $this->create(['image' => 'debian-12'])->assertUnprocessable()->assertJsonValidationErrors(['image' => 'Select Debian 13 or Ubuntu 26.04 LTS for the architecture of the server type.']);
        $this->create(['location' => 'fsn1', 'serverType' => 'cax21', 'image' => 'ubuntu-26.04'])->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->create(['sshKeys' => ['1234567', 'laptop']])->assertUnprocessable()->assertJsonValidationErrors(['sshKeys.1' => 'Hetzner has no SSH key "laptop".']);
        $this->create(['name' => 'Web_04'])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'Start the name with a lower-case letter. Use lower-case letters, digits and "-", 2 to 31 characters.']);
        $this->create(['roles' => ['web', 'mail']])->assertUnprocessable()->assertJsonValidationErrors('roles.1');
        $this->create(['serverGroupId' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('serverGroupId');
        $this->create(['accountId' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors(['accountId' => 'Select a server provider account.']);
        $this->server(['name' => 'web-04']);
        $this->create()->assertUnprocessable()->assertJsonValidationErrors(['name' => 'The name has already been taken.']);
        $this->assertCount(0, $this->callsFor('create'));
        $this->assertSame(0, JoinToken::count());

        // An ARM server type with the ARM image of Ubuntu, and no SSH key and no group.
        $this->create(['name' => 'web-05', 'location' => 'fsn1', 'serverType' => 'cax21', 'image' => '2284', 'sshKeys' => [], 'serverGroupId' => null, 'roles' => ['web']])->assertCreated()
            ->assertJsonPath('architecture', 'arm64')->assertJsonPath('imageName', 'Ubuntu 26.04 LTS ARM')->assertJsonPath('serverGroupId', null)
            ->assertJsonPath('price', ['monthly' => 6.49, 'hourly' => 0.0104, 'currency' => 'EUR']);
        // A price for all locations.
        $this->create(['name' => 'web-06', 'serverType' => 'cx22'])->assertCreated()->assertJsonPath('price.monthly', 3.79);
        // The name of a server at a provider that did not join is not free, also after a failure.
        $this->create(['name' => 'web-05'])->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'A new server at a provider has this name. Remove it on the page Servers, or use a different name.']);
        ProviderServer::where('name', 'web-05')->update(['state' => ProviderServer::FAILED]);
        $this->create(['name' => 'web-05'])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'A new server at a provider has this name. Remove it on the page Servers, or use a different name.']);

        // At most 10 servers that did not join count. The failed web-05 counts until 60 minutes
        // after its creation, because it can still run at the provider.
        foreach (range(7, 14) as $n) {
            $this->create(['name' => "web-{$n}"])->assertCreated();
        }
        $this->assertSame(9, ProviderServer::whereIn('state', ProviderServer::WAITING)->count());
        $this->create(['name' => 'web-15'])->assertUnprocessable()->assertJsonValidationErrors(['name' => self::LIMIT]);

        // A plugin that is off, and a panel that other servers cannot reach.
        ProviderServer::query()->delete();
        $calls = count($this->calls);
        config(['cloudfactory.panel_domain' => 'panel.localhost']);
        $this->create(['name' => 'web-20'])->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'A new server cannot connect to the panel at panel.localhost. Install the panel with a domain that other servers can reach.']);
        config(['cloudfactory.panel_domain' => 'panel.example.com']);
        $this->plugin->update(['enabled' => false]);
        $this->create(['name' => 'web-20'])->assertUnprocessable()
            ->assertJsonValidationErrors(['accountId' => 'The plugin Hetzner Cloud servers is off. Turn it on, on the page Plugins.']);
        $this->assertCount($calls, $this->calls);
    }

    public function test_a_catalogue_error_is_an_error_of_the_account(): void
    {
        $this->answers['catalogue'] = [502, []];
        $this->create()->assertUnprocessable()->assertJsonValidationErrors(['accountId' => 'The plugin of Hetzner did not answer. Try again later.']);
        $this->assertCount(0, $this->callsFor('create'));
    }

    public function test_a_create_that_the_provider_refuses_leaves_no_server_and_no_token(): void
    {
        foreach ([422 => 'Hetzner has no free server of the type cx32 in nbg1 now.', 401 => 'Hetzner refused the API token.', 400 => 'The request is not valid.', 403 => 'The API token can only read.'] as $status => $error) {
            $this->answers['create'] = [$status, ['error' => $error]];
            $this->create()->assertUnprocessable()->assertJsonValidationErrors(['provider' => $error]);
        }
        // An error with no text.
        $this->answers['create'] = [404, []];
        $this->create()->assertUnprocessable()->assertJsonValidationErrors(['provider' => 'The plugin of Hetzner did not answer. Try again later.']);
        $this->assertCount(5, $this->callsFor('create'));
        $this->assertSame(0, ProviderServer::count());
        $this->assertSame(0, JoinToken::count());
        $this->assertSame(0, AuditEntry::where('action', 'Created server at provider')->count());
    }

    public function test_when_the_outcome_is_unknown_the_check_finds_the_server_by_its_reference(): void
    {
        $answers = [
            'web-10' => [409, ['error' => 'The request was handled before.']],
            'web-11' => [429, []],
            'web-12' => [503, ['error' => 'Hetzner did not answer: timeout.']],
            'web-13' => fn () => Http::failedConnection('Operation timed out after 30001 milliseconds'),
            'web-14' => [201, ['server' => ['state' => 'starting']]],
        ];
        foreach ($answers as $name => $answer) {
            $this->answers['create'] = $answer;
            $this->create(['name' => $name])->assertCreated()
                ->assertJsonPath('state', 'creating')
                ->assertJsonPath('providerId', null)
                ->assertJsonPath('error', 'The plugin of Hetzner did not answer. The panel asks Hetzner for the server again in one minute.');
        }
        $this->assertSame(5, JoinToken::whereNull('used_at')->count());
        $this->assertSame(5, AuditEntry::where('action', 'Created server at provider')->count());

        $this->answers['status'] = fn (array $body) => Http::response(['server' => ['id' => 'id-'.$body['server']['reference'], 'state' => 'running', 'addresses' => ['203.0.113.50']]]);
        $this->check();
        $status = $this->callsFor('status');
        $this->assertCount(5, $status);
        foreach (ProviderServer::all() as $row) {
            $call = collect($status)->firstWhere('server.reference', $row->id);
            $this->assertSame(['reference' => $row->id, 'id' => null], $call['server']);
            $this->assertSame(ProviderServer::JOINING, $row->state);
            $this->assertSame("id-{$row->id}", $row->provider_id);
            $this->assertSame('running', $row->provider_state);
            $this->assertSame(['203.0.113.50'], $row->addresses);
            $this->assertNull($row->error);
        }
        // The next check uses the ID, and waits about one minute.
        $this->check();
        $this->assertCount(5, $this->callsFor('status'));
        $this->travel(1)->minutes();
        $this->check();
        $status = $this->callsFor('status');
        $this->assertCount(10, $status);
        foreach (array_slice($status, 5) as $call) {
            $this->assertSame('id-'.$call['server']['reference'], $call['server']['id']);
        }
    }

    public function test_a_server_that_does_not_join_in_60_minutes_fails(): void
    {
        $this->create()->assertCreated();
        $token = $this->lastToken();
        $this->answers['create'] = [503, []];
        $this->create(['name' => 'web-05'])->assertCreated()->assertJsonPath('state', 'creating');

        // The plugin does not answer the checks.
        $this->travel(2)->minutes();
        $this->answers['status'] = [503, ['error' => 'Hetzner did not answer: timeout.']];
        $this->check();
        $this->assertSame('The panel could not get the state of the server from Hetzner: Hetzner did not answer: timeout.', ProviderServer::where('name', 'web-04')->value('error'));
        $this->assertSame(ProviderServer::JOINING, ProviderServer::where('name', 'web-04')->value('state'));

        $this->travel(59)->minutes();
        $this->check();
        $failed = ProviderServer::where('name', 'web-04')->sole();
        $this->assertSame(ProviderServer::FAILED, $failed->state);
        $this->assertSame('The server did not join the panel in 60 minutes. Open the console of Hetzner, and read /var/log/cloud-init-output.log on the server. Then delete the server.', $failed->error);
        $this->assertSame(ProviderServer::FAILED, ProviderServer::where('name', 'web-05')->value('state'));
        $this->assertSame('The panel could not get the state of the server from the plugin of Hetzner for 60 minutes. The server can exist at Hetzner: look for the server web-05 in the console of Hetzner, and delete it there.',
            ProviderServer::where('name', 'web-05')->value('error'));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Server did not join', 'target' => 'web-04 (Hetzner)', 'actor' => 'System']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Server did not join', 'target' => 'web-05 (Hetzner)', 'actor' => 'System']);
        $this->assertTrue(JoinToken::findOrFail($failed->join_token_id)->expires_at->lessThanOrEqualTo(now()));
        $this->postJson('/api/agent/v1/join', $this->joinBody($token))->assertUnauthorized();
        $this->getJson('/api/v1/provider-servers')->assertOk()->assertJsonPath('data.1.state', 'failed')
            ->assertJsonPath('data.1.consoleUrl', 'https://console.hetzner.com/projects/1234567/servers/61822743/overview');

        // A failed server stays failed, and the check does not ask for it again.
        $calls = count($this->callsFor('status'));
        $this->travel(5)->minutes();
        $this->check();
        $this->assertCount($calls, $this->callsFor('status'));
        $this->assertSame(2, AuditEntry::where('action', 'Server did not join')->count());
    }

    public function test_a_server_that_is_not_at_the_provider_fails_after_the_grace_time(): void
    {
        $this->answers['create'] = [503, []];
        $this->create(['name' => 'web-05'])->assertCreated();
        $this->answers['create'] = [201, ['server' => ['id' => 61822743, 'state' => 'starting']]];
        $this->create(['name' => 'web-04'])->assertCreated();
        $this->answers['status'] = [200, ['server' => null]];

        // The provider can still make the server in the first 5 minutes.
        $this->travel(1)->minutes();
        $this->check();
        $this->assertSame(ProviderServer::CREATING, ProviderServer::where('name', 'web-05')->value('state'));
        $this->assertSame(ProviderServer::FAILED, ProviderServer::where('name', 'web-04')->value('state'));
        $this->assertSame('The server is not at Hetzner now. Somebody deleted it there.', ProviderServer::where('name', 'web-04')->value('error'));

        $this->travel(5)->minutes();
        $this->check();
        $this->assertSame(ProviderServer::FAILED, ProviderServer::where('name', 'web-05')->value('state'));
        $this->assertSame('Hetzner did not make the server. Delete it here, and try again.', ProviderServer::where('name', 'web-05')->value('error'));
    }

    public function test_the_check_takes_at_most_100_servers_in_one_run(): void
    {
        $rows = collect(range(1, 101))->map(fn (int $n) => [
            'id' => strtolower((string) Str::ulid()), 'server_provider_account_id' => $this->account->id, 'name' => "web-{$n}", 'roles' => '["web"]',
            'location' => 'nbg1', 'server_type' => 'cx32', 'image' => 'debian-13', 'spec' => '{}', 'state' => ProviderServer::CREATING,
            'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        ProviderServer::insert($rows->all());

        // A server with no join token fails at once.
        $this->check();
        $this->assertSame(100, ProviderServer::where('state', ProviderServer::FAILED)->count());
        $this->assertSame('The join token of the server is gone. Delete the server, and create a new one.', ProviderServer::where('state', ProviderServer::FAILED)->value('error'));
        $this->check();
        $this->assertSame(101, ProviderServer::where('state', ProviderServer::FAILED)->count());
        $this->assertCount(0, $this->callsFor('status'));
    }

    public function test_a_manual_join_cannot_take_the_name_of_a_server_at_a_provider(): void
    {
        $this->create()->assertCreated();
        $token = $this->postJson('/api/v1/servers/join-tokens')->assertCreated()->json('token');

        $this->postJson('/api/agent/v1/join', $this->joinBody($token, 'web-04'))->assertUnprocessable()->assertJsonValidationErrors(['name' => 'The name has already been taken.']);
        $this->assertSame(0, Server::count());
        $this->assertNull(ProviderServer::sole()->error);
        $this->postJson('/api/agent/v1/join', $this->joinBody($token, 'web-05'))->assertCreated();

        // A different server cannot take the name either.
        $other = Server::where('name', 'web-05')->sole();
        $this->patchJson("/api/v1/servers/{$other->id}", ['name' => 'web-04'])
            ->assertJsonValidationErrors(['name' => 'A new server at a provider has this name. Remove it on the page Servers, or use a different name.']);
        $this->assertSame('web-05', $other->fresh()->name);
        $this->patchJson("/api/v1/servers/{$other->id}", ['name' => 'web-05', 'location' => 'Nuremberg'])->assertOk();

        // The server at the provider cannot join when a server has its name, for example after a
        // rename at the same moment. The agent does not try again, so the server fails at once,
        // and its token stops.
        Server::where('name', 'web-05')->update(['name' => 'web-04']);
        $token = $this->lastToken();
        $this->postJson('/api/agent/v1/join', $this->joinBody($token))->assertUnprocessable();
        $error = 'The server tried to join, but the panel has a different server with the name web-04 now. Remove the server, and create it again with a different name.';
        $row = ProviderServer::sole();
        $this->assertSame(ProviderServer::FAILED, $row->state);
        $this->assertSame($error, $row->error);
        $this->assertTrue(JoinToken::findOrFail($row->join_token_id)->expires_at->lessThanOrEqualTo(now()));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Server did not join', 'target' => 'web-04 (Hetzner)', 'actor' => 'System']);

        // The check keeps the error, and does not ask the provider for a failed server.
        $this->travel(2)->minutes();
        $this->check();
        $this->assertSame($error, ProviderServer::sole()->error);
        $this->assertCount(0, $this->callsFor('status'));
        // The token does not work also when the name is free again.
        Server::where('name', 'web-04')->update(['name' => 'web-05']);
        $this->postJson('/api/agent/v1/join', $this->joinBody($token))->assertUnauthorized();
    }

    public function test_an_administrator_removes_a_server_that_did_not_join(): void
    {
        $id = $this->create()->assertCreated()->json('id');
        $token = $this->lastToken();

        // The plugin refuses to delete a server with a different reference.
        $this->answers['remove'] = [422, ['error' => 'The server 61822743 at Hetzner is not a server that this panel made. Delete it in the console of Hetzner.']];
        $this->deleteJson("/api/v1/provider-servers/{$id}?atProvider=1")->assertUnprocessable()
            ->assertJsonValidationErrors(['atProvider' => 'The server 61822743 at Hetzner is not a server that this panel made. Delete it in the console of Hetzner.']);
        // The token stopped before the request to the provider. The server stays, as failed.
        $failed = ProviderServer::findOrFail($id);
        $this->assertSame(ProviderServer::FAILED, $failed->state);
        $this->assertSame('The panel stopped the join token, because you asked to delete the server. Hetzner did not delete the server. Remove the server again.', $failed->error);
        $this->assertTrue(JoinToken::where('token_hash', hash('sha256', $token))->sole()->expires_at->lessThanOrEqualTo(now()));
        $this->assertSame(0, AuditEntry::where('action', 'Server did not join')->count());

        $this->answers['remove'] = [200, []];
        $this->deleteJson("/api/v1/provider-servers/{$id}?atProvider=1")->assertNoContent();
        $remove = $this->callsFor('remove');
        $this->assertSame(['reference' => $id, 'id' => '61822743'], end($remove)['server']);
        $this->assertNull(ProviderServer::find($id));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Deleted server at provider', 'target' => 'web-04 (Hetzner)']);
        $this->postJson('/api/agent/v1/join', $this->joinBody($token))->assertUnauthorized();

        // Without "atProvider", the server stays at the provider, and its token stops.
        $id = $this->create(['name' => 'web-05'])->assertCreated()->json('id');
        $token = $this->lastToken();
        $calls = count($this->callsFor('remove'));
        $this->deleteJson("/api/v1/provider-servers/{$id}")->assertNoContent();
        $this->assertCount($calls, $this->callsFor('remove'));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Removed provider server from the panel', 'target' => 'web-05 (Hetzner)']);
        $this->postJson('/api/agent/v1/join', $this->joinBody($token))->assertUnauthorized();

        // D11: the provider can still make a server that has no ID in its first 5 minutes.
        $this->answers['create'] = [503, []];
        $id = $this->create(['name' => 'web-06'])->assertCreated()->json('id');
        $this->deleteJson("/api/v1/provider-servers/{$id}?atProvider=1")->assertUnprocessable()
            ->assertJsonValidationErrors(['server' => 'The panel waits for the answer of Hetzner. Try again in a few minutes.']);
        $this->travel(6)->minutes();
        $this->deleteJson("/api/v1/provider-servers/{$id}?atProvider=1")->assertNoContent();
        $remove = $this->callsFor('remove');
        $this->assertSame(['reference' => $id, 'id' => null], end($remove)['server']);

        // A plugin that is off: the server can leave the panel, but not the provider.
        $id = $this->create(['name' => 'web-07'])->json('id');
        $this->travel(6)->minutes();
        $this->plugin->update(['enabled' => false]);
        $this->getJson('/api/v1/provider-servers')->assertOk()->assertJsonPath('data.0.available', false);
        $this->deleteJson("/api/v1/provider-servers/{$id}?atProvider=1")->assertUnprocessable()
            ->assertJsonValidationErrors(['atProvider' => 'The plugin Hetzner Cloud servers is off. Turn it on, on the page Plugins.']);
        $this->deleteJson("/api/v1/provider-servers/{$id}")->assertNoContent();
    }

    public function test_no_agent_joins_while_the_provider_deletes_the_server(): void
    {
        $id = $this->create()->assertCreated()->json('id');
        $token = $this->lastToken();
        $joins = [];
        $this->answers['remove'] = function () use ($token, &$joins) {
            $joins[] = $this->postJson('/api/agent/v1/join', $this->joinBody($token))->status();

            return Http::response([], 200);
        };
        $this->deleteJson("/api/v1/provider-servers/{$id}?atProvider=1")->assertNoContent();
        $this->assertSame([401], $joins);
        $this->assertSame(0, Server::count());
        $this->assertNull(ProviderServer::find($id));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Deleted server at provider', 'target' => 'web-04 (Hetzner)']);
    }

    public function test_a_server_that_leaves_only_the_panel_counts_against_the_limit_for_60_minutes(): void
    {
        // The test sends more than 10 requests in one minute.
        $this->withoutMiddleware(ThrottleRequests::class);
        $created = $this->answers['create'];
        // A server that leaves only the panel continues to run at the provider, so a script
        // cannot create servers without end.
        foreach (range(1, 10) as $n) {
            $id = $this->create(['name' => "web-{$n}"])->assertCreated()->json('id');
            $this->deleteJson("/api/v1/provider-servers/{$id}")->assertNoContent();
        }
        $this->assertSame(0, ProviderServer::count());
        $this->create(['name' => 'web-11'])->assertUnprocessable()->assertJsonValidationErrors(['name' => self::LIMIT]);
        $this->assertCount(10, $this->callsFor('create'));

        // 60 minutes after their creation, they do not count. A refused create does not count,
        // and a server that the provider deleted at the request of the panel does not count.
        $this->travel(61)->minutes();
        $this->answers['create'] = [422, ['error' => 'Hetzner has no free server of the type cx32 in nbg1 now.']];
        $this->create(['name' => 'web-11'])->assertUnprocessable()->assertJsonValidationErrors('provider');
        $this->answers['create'] = $created;
        $id = $this->create(['name' => 'web-11'])->assertCreated()->json('id');
        $this->deleteJson("/api/v1/provider-servers/{$id}?atProvider=1")->assertNoContent();
        foreach (range(12, 21) as $n) {
            $this->create(['name' => "web-{$n}"])->assertCreated();
        }
        $this->create(['name' => 'web-22'])->assertUnprocessable()->assertJsonValidationErrors(['name' => self::LIMIT]);

        // A server that joined does not count.
        $this->postJson('/api/agent/v1/join', $this->joinBody($this->lastToken()))->assertCreated();
        $this->create(['name' => 'web-22'])->assertCreated();
    }

    public function test_a_request_that_the_panel_does_not_send_leaves_no_server_and_no_token(): void
    {
        // The catalogue is in the cache. Then the address of the plugin changes.
        $this->getJson("/api/v1/server-provider-accounts/{$this->account->id}/catalogue")->assertOk();
        foreach ([[], ['169.254.169.254'], ['127.0.0.1']] as $addresses) {
            $this->app->instance(Outbound::class, new class($addresses) extends Outbound
            {
                /** @param  list<string>  $list */
                public function __construct(private array $list) {}

                public function addresses(string $host): array
                {
                    return $this->list;
                }
            });
            $this->create()->assertUnprocessable()
                ->assertJsonValidationErrors(['provider' => 'The panel cannot connect to the address of the plugin of Hetzner. The log of the panel has the details.']);
        }
        $this->assertCount(0, $this->callsFor('create'));
        $this->assertSame(0, ProviderServer::count());
        $this->assertSame(0, JoinToken::count());
        $this->assertSame(0, AuditEntry::where('action', 'Created server at provider')->count());
    }

    public function test_a_joined_server_leaves_the_panel_only_with_the_server(): void
    {
        $id = $this->create()->json('id');
        $this->postJson('/api/agent/v1/join', $this->joinBody($this->lastToken()))->assertCreated();
        $this->deleteJson("/api/v1/provider-servers/{$id}")->assertUnprocessable()
            ->assertJsonValidationErrors(['server' => 'This server joined the panel. Remove it on the page of the server.']);
        $server = Server::where('name', 'web-04')->sole();

        // The provider does not delete it: the server stays in the panel.
        $this->answers['remove'] = [502, []];
        $this->deleteJson("/api/v1/servers/{$server->id}?atProvider=1")->assertUnprocessable()
            ->assertJsonValidationErrors(['atProvider' => 'The plugin of Hetzner did not answer. Try again later. The server is still in the panel.']);
        $this->assertNotNull(Server::find($server->id));

        $this->answers['remove'] = [200, []];
        $this->deleteJson("/api/v1/servers/{$server->id}?atProvider=1")->assertNoContent();
        $remove = $this->callsFor('remove');
        $this->assertSame(['reference' => $id, 'id' => '61822743'], end($remove)['server']);
        $this->assertNull(Server::find($server->id));
        $this->assertNull(ProviderServer::find($id));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Deleted server at provider', 'target' => 'web-04 (Hetzner)']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Removed server', 'target' => 'web-04']);

        // A server that the panel did not make.
        $other = $this->server();
        $this->deleteJson("/api/v1/servers/{$other->id}?atProvider=1")->assertUnprocessable()
            ->assertJsonValidationErrors(['atProvider' => 'The panel did not make this server at a provider.']);
        $this->deleteJson("/api/v1/servers/{$other->id}")->assertNoContent();
    }

    public function test_a_server_that_was_removed_during_its_creation_is_deleted_at_the_provider(): void
    {
        $this->answers['create'] = function (array $body) {
            ProviderServer::whereKey($body['server']['reference'])->delete();

            return Http::response(['server' => ['id' => 61822743, 'state' => 'starting']], 201);
        };
        $this->create()->assertUnprocessable()->assertJsonValidationErrors([
            'provider' => 'The server was removed during its creation. The panel asked Hetzner to delete it. Make sure in the console of Hetzner that it is gone.',
        ]);
        $create = $this->callsFor('create');
        $remove = $this->callsFor('remove');
        $this->assertSame(['reference' => $create[0]['server']['reference'], 'id' => '61822743'], $remove[0]['server']);
    }

    public function test_a_group_stays_while_a_server_at_a_provider_waits_to_join_it(): void
    {
        $id = $this->create()->json('id');
        $this->deleteJson("/api/v1/server-groups/{$this->group->id}")->assertUnprocessable()
            ->assertJsonValidationErrors(['group' => 'A server that the panel creates at a provider joins the server group Europe. Wait until it joins, or remove it, first.']);

        ProviderServer::whereKey($id)->update(['state' => ProviderServer::FAILED]);
        $this->deleteJson("/api/v1/server-groups/{$this->group->id}")->assertNoContent();
        $this->assertNull(ProviderServer::findOrFail($id)->join_token_id);
    }
}
