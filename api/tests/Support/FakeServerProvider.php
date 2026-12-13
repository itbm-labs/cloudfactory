<?php

namespace Tests\Support;

use App\Models\Plugin;
use App\Models\ServerProviderAccount;
use App\Services\Plugins\Manifest;
use App\Services\Plugins\Outbound;
use Closure;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/**
 * A plugin with the server provider "hetzner" (cf-server-provider/1), and a fake of its answers.
 * The tests change $answers for each operation: [status, body], or a function of the request
 * that gives the answer. $calls has each request that the plugin got.
 */
trait FakeServerProvider
{
    protected const GB = 1024 ** 3;

    protected const API_TOKEN = 'hz-secret-token-0001';

    protected Plugin $plugin;

    /** @var list<array<string, mixed>> The requests that the plugin got. */
    protected array $calls = [];

    /** @var array<string, array{0: int, 1: array<string, mixed>}|Closure> The answer of the plugin for each operation. */
    protected array $answers = [];

    protected function fakeServerProvider(): void
    {
        $this->app->instance(Outbound::class, new class extends Outbound
        {
            public function addresses(string $host): array
            {
                return ['203.0.113.70'];
            }
        });
        $this->answers = [
            'verify' => [200, ['account' => null]],
            'catalogue' => [200, self::catalogueAnswer()],
            'create' => [201, ['server' => [
                'id' => 61822743, 'state' => 'starting',
                'addresses' => ['203.0.113.44', '2001:db8:44::1', '0.0.0.0', 'not an address'],
                'consoleUrl' => 'https://console.hetzner.com/projects/1234567/servers/61822743/overview',
                // A plugin must drop the root password. The panel keeps only the known keys.
                'rootPassword' => 'do-not-keep',
            ]]],
            'status' => [200, ['server' => ['id' => '61822743', 'state' => 'running', 'addresses' => ['203.0.113.44', '2001:db8:44::1']]]],
            'remove' => [200, []],
        ];
        Http::fake(function (HttpRequest $r) {
            $body = json_decode($r->body(), true);
            $this->calls[] = $body + ['url' => $r->url(), 'event' => $r->header('Cloudfactory-Event')[0] ?? null, 'signature' => $r->header('Cloudfactory-Signature')[0] ?? null];
            $answer = $this->answers[$body['operation']] ?? [404, []];
            if ($answer instanceof Closure) {
                return $answer($body);
            }

            return Http::response($answer[1], $answer[0]);
        });
        $this->plugin = $this->serverPlugin();
    }

    /** @param  array<string, mixed>  $provider */
    protected function serverPlugin(array $provider = [], string $slug = 'server-hetzner'): Plugin
    {
        $spec = Manifest::parse(json_encode([
            'schema' => 1, 'slug' => $slug, 'name' => 'Hetzner Cloud servers', 'version' => '1.0.0', 'publisher' => 'Example Ltd', 'scopes' => [],
            'serverProviders' => [array_merge([
                'id' => 'hetzner', 'name' => 'Hetzner', 'path' => '/servers/hetzner',
                'credentials' => [
                    ['id' => 'apiToken', 'label' => 'API token', 'secret' => true],
                    ['id' => 'projectId', 'label' => 'Project ID', 'optional' => true],
                ],
            ], $provider)],
        ]));

        return Plugin::create([
            'slug' => $spec['slug'], 'name' => $spec['name'], 'version' => $spec['version'], 'publisher' => $spec['publisher'],
            'manifest' => json_encode($spec, JSON_UNESCAPED_SLASHES), 'enabled' => true, 'base_url' => 'https://servers.example.net', 'webhook_secret' => 'whsec_test',
        ]);
    }

    /** Adds an account through the API, as the user of the test. */
    protected function serverAccount(string $name = 'Hetzner production'): ServerProviderAccount
    {
        $id = $this->postJson('/api/v1/server-provider-accounts', [
            'name' => $name, 'pluginId' => $this->plugin->id, 'provider' => 'hetzner',
            'credentials' => ['apiToken' => self::API_TOKEN, 'projectId' => '1234567'],
        ])->assertCreated()->json('id');

        return ServerProviderAccount::findOrFail($id);
    }

    /** @return list<array<string, mixed>> */
    protected function callsFor(string $operation): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['operation'] === $operation));
    }

    /**
     * A catalogue with valid entries and entries that the panel drops.
     *
     * @return array<string, mixed>
     */
    protected static function catalogueAnswer(): array
    {
        $gb = self::GB;

        return [
            'currency' => 'EUR',
            'locations' => [
                ['id' => 'nbg1', 'name' => 'Nuremberg', 'country' => 'de'],
                ['id' => 'fsn1', 'name' => 'Falkenstein', 'country' => 'DE'],
                ['id' => 'fsn1', 'name' => 'Twice'],
                ['id' => 'not valid', 'name' => 'Space'],
                ['id' => 7, 'country' => 'Germany'],
            ],
            'serverTypes' => [
                ['id' => 'cx32', 'name' => 'CX32', 'cpus' => 4, 'memoryBytes' => 8 * $gb, 'diskBytes' => 80 * $gb, 'architecture' => 'x86-64', 'locations' => ['fsn1', 'nbg1', 'ash'],
                    'prices' => [['location' => 'fsn1', 'monthly' => 6.8, 'hourly' => 0.0109], ['location' => 'nbg1', 'monthly' => 6.8, 'hourly' => 0.0109], ['location' => 'ash', 'monthly' => 7.5, 'hourly' => 0.012]]],
                ['id' => 'cax21', 'name' => 'CAX21', 'cpus' => 4, 'memoryBytes' => 8 * $gb, 'diskBytes' => 80 * $gb, 'architecture' => 'arm64', 'locations' => ['fsn1'],
                    'prices' => [['location' => 'fsn1', 'monthly' => 6.49, 'hourly' => 0.0104]]],
                ['id' => 'cx22', 'name' => 'CX22', 'cpus' => 2, 'memoryBytes' => 4 * $gb, 'diskBytes' => 40 * $gb, 'architecture' => 'x86-64', 'locations' => ['fsn1', 'nbg1'],
                    'prices' => [['location' => null, 'monthly' => 3.79, 'hourly' => 0.006], ['location' => 'nbg1', 'monthly' => 'free', 'hourly' => null]]],
                ['id' => 'ccx13', 'name' => 'CCX13', 'cpus' => 2, 'memoryBytes' => 8 * $gb, 'diskBytes' => 0, 'architecture' => 'x86-64', 'locations' => ['nbg1'], 'prices' => []],
                ['id' => 'tiny', 'cpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 20 * $gb, 'architecture' => 'x86-64', 'locations' => ['fsn1']],
                ['id' => 'small-disk', 'cpus' => 1, 'memoryBytes' => 2 * $gb, 'diskBytes' => 10 * $gb, 'architecture' => 'x86-64', 'locations' => ['fsn1']],
                ['id' => 'nowhere', 'cpus' => 2, 'memoryBytes' => 4 * $gb, 'diskBytes' => 40 * $gb, 'architecture' => 'x86-64', 'locations' => ['ash']],
                ['id' => 'risc', 'cpus' => 2, 'memoryBytes' => 4 * $gb, 'diskBytes' => 40 * $gb, 'architecture' => 'riscv64', 'locations' => ['fsn1']],
                ['id' => 'half', 'cpus' => 2.5, 'memoryBytes' => 4 * $gb, 'diskBytes' => 40 * $gb, 'architecture' => 'x86-64', 'locations' => ['fsn1']],
            ],
            'images' => [
                ['id' => 'ubuntu-26.04', 'name' => 'Ubuntu 26.04 LTS', 'os' => 'ubuntu', 'version' => '26.04', 'architectures' => ['x86-64']],
                // A provider with a different ID for each architecture gives one entry for each.
                ['id' => 2284, 'name' => 'Ubuntu 26.04 LTS ARM', 'os' => 'ubuntu', 'version' => '26.04', 'architectures' => ['arm64', 'sparc']],
                ['id' => 'debian-13', 'name' => 'Debian 13', 'os' => 'debian', 'version' => '13', 'architectures' => ['x86-64', 'arm64']],
                ['id' => 'debian-12', 'name' => 'Debian 12', 'os' => 'debian', 'version' => '12', 'architectures' => ['x86-64', 'arm64']],
                ['id' => 'fedora-43', 'name' => 'Fedora 43', 'os' => 'fedora', 'version' => '43', 'architectures' => ['x86-64']],
                ['id' => 'debian-13-mips', 'name' => 'Debian 13', 'os' => 'debian', 'version' => '13', 'architectures' => ['mips']],
            ],
            'sshKeys' => [
                ['id' => 1234567, 'name' => 'Admin laptop', 'fingerprint' => 'b7:2f:00:11'],
                ['id' => 'ci-key', 'name' => 'CI'],
                ['id' => 'bad key id', 'name' => 'Bad'],
            ],
        ];
    }
}
