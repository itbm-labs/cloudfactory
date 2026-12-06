<?php

namespace App\Services\ServerProviders;

use App\Http\Controllers\Agent\JoinController;
use App\Models\Plugin;
use App\Models\ServerProviderAccount;
use App\Services\Plugins\Caller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cloud providers for new servers, for example Hetzner Cloud. A plugin offers a provider in its
 * manifest ("serverProviders"). The panel asks the plugin to make a server with cloud-init user
 * data that installs Cloudfactory and joins the panel (ProviderServers).
 *
 * The contract is cf-server-provider/1 (docs/plugins.md#server-providers). Each call is a signed
 * POST to the path of the provider, with the header "Cloudfactory-Event: server.provider". The
 * operations are:
 *
 * - "verify": checks the credentials. The answer can give the name of the account.
 * - "catalogue": gives the locations, the server types, the images and the SSH keys.
 * - "create": makes a server and starts it. The panel sends it one time.
 * - "status": gives the server by its ID or by the reference of the panel.
 * - "remove": deletes the server by its ID or by the reference of the panel.
 *
 * The panel reads each answer only as data, and checks each value before it keeps it. The
 * requests carry credentials and user data with a join token. The panel never puts them in a
 * log entry, an exception, a queued job, the cache or a plugin delivery.
 */
class Providers
{
    public const CONTRACT = 'cf-server-provider/1';

    public const EVENT = 'server.provider';

    /** The time for each operation, in seconds. */
    public const TIMEOUT = ['verify' => 15, 'catalogue' => 30, 'create' => 30, 'status' => 15, 'remove' => 30];

    /** The statuses of an answer to "create" that mean "the provider made no server". */
    public const REFUSED = [400, 401, 403, 404, 413, 422];

    /** The longest error text of a plugin that the panel shows. */
    public const MAX_ERROR = 300;

    /** The states of a server at the provider. The panel makes each other value "unknown". */
    public const STATES = ['starting', 'running', 'off', 'removing', 'unknown'];

    public const ARCHITECTURES = ['x86-64', 'arm64'];

    /** docs/installation.md#requirements and install.sh check_resources (D10). */
    public const MIN_MEMORY_BYTES = 1073741824;

    /** 10 GB of free disk space for Cloudfactory, and room for the operating system. */
    public const MIN_DISK_BYTES = 21474836480;

    /** The time that the panel keeps a catalogue, in seconds. */
    public const CATALOGUE_SECONDS = 600;

    /** An ID at a provider: a location, a server type, an image, an SSH key or a server. */
    private const ID = '/^[A-Za-z0-9._:-]{1,100}$/D';

    private const MAX_LOCATIONS = 100;

    private const MAX_SERVER_TYPES = 500;

    private const MAX_PRICES = 100;

    private const MAX_IMAGES = 500;

    private const MAX_SSH_KEYS = 100;

    private const MAX_ADDRESSES = 8;

    private const MAX_PRICE = 1000000;

    public function __construct(private Caller $caller) {}

    /**
     * The providers of the plugins that are on, with their plugin.
     *
     * @return list<array<string, mixed>>
     */
    public static function available(): array
    {
        return Plugin::where('enabled', true)->orderBy('name')->get()
            ->flatMap(fn (Plugin $p) => array_map(fn (array $d) => ['plugin' => $p] + $d, $p->serverProviders()))
            ->values()->all();
    }

    /**
     * Checks the credentials with the plugin. It gives the name of the account at the provider,
     * or null when the plugin gives none.
     *
     * @param  array<string, mixed>  $definition  The provider in the manifest.
     * @param  array<string, string>  $credentials
     *
     * @throws ValidationException
     */
    public function verify(Plugin $plugin, array $definition, #[\SensitiveParameter] array $credentials): ?string
    {
        $result = $this->send($plugin, $definition, 'verify', $credentials, null);
        if ($result['error'] !== null) {
            throw ValidationException::withMessages(['credentials' => $result['error']]);
        }
        $account = $result['answer']['account'] ?? null;

        return is_string($account) && trim($account) !== '' ? mb_substr(trim($account), 0, 100) : null;
    }

    /** The cache key of the catalogue of an account. It changes when the account changes. */
    public static function catalogueKey(ServerProviderAccount $account): string
    {
        return "server-catalogue:{$account->id}:{$account->updated_at?->timestamp}";
    }

    /**
     * The locations, the server types, the images and the SSH keys of the account, after
     * parseCatalogue. The panel keeps the catalogue for 10 minutes. It has no secret.
     *
     * @return array{currency: ?string, locations: list<array<string, mixed>>, serverTypes: list<array<string, mixed>>, images: list<array<string, mixed>>, sshKeys: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    public function catalogue(ServerProviderAccount $account, bool $fresh = false): array
    {
        $key = self::catalogueKey($account);
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::CATALOGUE_SECONDS, function () use ($account) {
            $result = $this->forAccount($account, 'catalogue', null);
            if ($result['error'] !== null) {
                throw ValidationException::withMessages(['account' => $result['error']]);
            }
            $answer = $result['answer'];
            foreach (['locations', 'serverTypes', 'images', 'sshKeys'] as $list) {
                if (! is_array($answer[$list] ?? null) || ! array_is_list($answer[$list])) {
                    throw ValidationException::withMessages(['account' => "The plugin of {$account->providerName()} gave no catalogue."]);
                }
            }

            return self::parseCatalogue($answer, $account->providerName());
        });
    }

    /**
     * Keeps only the valid entries of a catalogue. It drops the server types that are too small
     * for Cloudfactory, and the images of operating systems that install.sh does not support.
     *
     * @param  array<string, mixed>  $a  The answer of the plugin.
     * @return array{currency: ?string, locations: list<array<string, mixed>>, serverTypes: list<array<string, mixed>>, images: list<array<string, mixed>>, sshKeys: list<array<string, mixed>>}
     */
    public static function parseCatalogue(array $a, string $providerName): array
    {
        $currency = is_string($a['currency'] ?? null) && preg_match('/^[A-Z]{3}$/D', $a['currency']) ? $a['currency'] : null;

        $locations = [];
        foreach (array_slice(self::list($a['locations'] ?? null), 0, self::MAX_LOCATIONS) as $l) {
            $id = is_array($l) ? self::id($l['id'] ?? null) : null;
            if ($id === null || isset($locations[$id])) {
                continue;
            }
            $country = is_string($l['country'] ?? null) ? strtoupper($l['country']) : '';
            $locations[$id] = [
                'id' => $id,
                'name' => self::text($l['name'] ?? null) ?? $id,
                'country' => preg_match('/^[A-Z]{2}$/D', $country) ? $country : null,
            ];
        }

        $types = [];
        foreach (array_slice(self::list($a['serverTypes'] ?? null), 0, self::MAX_SERVER_TYPES) as $t) {
            $id = is_array($t) ? self::id($t['id'] ?? null) : null;
            if ($id === null || isset($types[$id])) {
                continue;
            }
            $cpus = $t['cpus'] ?? null;
            $memory = $t['memoryBytes'] ?? null;
            $disk = $t['diskBytes'] ?? null;
            $architecture = $t['architecture'] ?? null;
            if (! is_int($cpus) || $cpus < 1 || $cpus > 1024 || ! is_int($memory) || $memory < self::MIN_MEMORY_BYTES
                || ! is_int($disk) || ($disk !== 0 && $disk < self::MIN_DISK_BYTES) || ! in_array($architecture, self::ARCHITECTURES, true)) {
                continue;
            }
            $where = [];
            foreach (self::list($t['locations'] ?? null) as $l) {
                $l = self::id($l);
                if ($l !== null && isset($locations[$l]) && ! in_array($l, $where, true)) {
                    $where[] = $l;
                }
            }
            if ($where === []) {
                continue;
            }
            $prices = [];
            foreach (array_slice(self::list($t['prices'] ?? null), 0, self::MAX_PRICES) as $p) {
                if (! is_array($p)) {
                    continue;
                }
                $location = ($p['location'] ?? null) === null ? null : self::id($p['location']);
                $monthly = self::price($p['monthly'] ?? null);
                if (($location === null && ($p['location'] ?? null) !== null) || ($location !== null && ! isset($locations[$location])) || $monthly === null) {
                    continue;
                }
                $prices[] = ['location' => $location, 'monthly' => $monthly, 'hourly' => self::price($p['hourly'] ?? null)];
            }
            $types[$id] = [
                'id' => $id,
                'name' => self::text($t['name'] ?? null) ?? $id,
                'cpus' => $cpus,
                'memoryBytes' => $memory,
                'diskBytes' => $disk,
                'architecture' => $architecture,
                'locations' => $where,
                'prices' => $prices,
            ];
        }
        $types = array_values($types);
        $lowest = fn (array $t) => $t['prices'] === [] ? PHP_FLOAT_MAX : min(array_column($t['prices'], 'monthly'));
        usort($types, fn (array $x, array $y) => [$lowest($x), $x['cpus'], $x['memoryBytes'], $x['id']] <=> [$lowest($y), $y['cpus'], $y['memoryBytes'], $y['id']]);

        $images = [];
        foreach (array_slice(self::list($a['images'] ?? null), 0, self::MAX_IMAGES) as $i) {
            $id = is_array($i) ? self::id($i['id'] ?? null) : null;
            if ($id === null || isset($images[$id])) {
                continue;
            }
            $os = is_string($i['os'] ?? null) && preg_match('/^[a-z]+$/D', $i['os']) ? $i['os'] : null;
            $version = is_string($i['version'] ?? null) && preg_match('/^[0-9.]+$/D', $i['version']) ? $i['version'] : null;
            $key = "{$os}-{$version}";
            $architectures = array_values(array_intersect(self::ARCHITECTURES, self::list($i['architectures'] ?? null)));
            if ($os === null || $version === null || ! in_array($key, JoinController::OPERATING_SYSTEMS, true) || $architectures === []) {
                continue;
            }
            $images[$id] = ['id' => $id, 'name' => self::text($i['name'] ?? null) ?? $id, 'os' => $key, 'architectures' => $architectures];
        }
        $images = array_values($images);
        usort($images, fn (array $x, array $y) => [$x['os'], $x['name']] <=> [$y['os'], $y['name']]);

        $keys = [];
        foreach (array_slice(self::list($a['sshKeys'] ?? null), 0, self::MAX_SSH_KEYS) as $k) {
            $id = is_array($k) ? self::id($k['id'] ?? null) : null;
            if ($id === null || isset($keys[$id])) {
                continue;
            }
            $keys[$id] = ['id' => $id, 'name' => self::text($k['name'] ?? null) ?? $id, 'fingerprint' => self::text($k['fingerprint'] ?? null)];
        }

        return [
            'currency' => $currency,
            'locations' => array_values($locations),
            'serverTypes' => $types,
            'images' => $images,
            'sshKeys' => array_values($keys),
        ];
    }

    /**
     * Asks the plugin to make a server. The outcome is "created" with the server, "refused"
     * when the provider made no server, or "unknown" when the panel does not know: then the
     * panel looks for the server later with "status" and the reference.
     *
     * @param  array{reference: string, name: string, location: string, serverType: string, image: string, sshKeys: list<string>, userData: string}  $server
     * @return array{outcome: 'created'|'refused'|'unknown', server: ?array<string, mixed>, error: ?string}
     */
    public function create(ServerProviderAccount $account, #[\SensitiveParameter] array $server): array
    {
        $result = $this->forAccount($account, 'create', $server);
        if ($result['error'] === null) {
            $parsed = self::server($result['answer']['server'] ?? null);
            if ($parsed !== null) {
                return ['outcome' => 'created', 'server' => $parsed, 'error' => null];
            }
            Log::warning("The server provider {$account->provider} of the plugin {$account->plugin?->slug} gave no valid server for the operation create.");

            return ['outcome' => 'unknown', 'server' => null, 'error' => "The plugin of {$account->providerName()} gave no server."];
        }
        // A 409 is the answer of the plugin to a request that it saw before, and a proxy can send
        // 408 or 429 after the plugin made the server. Only these statuses, and a request that
        // the panel did not send, mean "no server".
        $refused = ! $result['sent'] || in_array($result['status'], self::REFUSED, true);

        return ['outcome' => $refused ? 'refused' : 'unknown', 'server' => null, 'error' => $result['error']];
    }

    /**
     * The server at the provider, by its ID, or by the reference of the panel when the ID is
     * null. The server is null when the provider does not have it.
     *
     * @return array{error: ?string, server: ?array<string, mixed>}
     */
    public function status(ServerProviderAccount $account, string $reference, ?string $id): array
    {
        $result = $this->forAccount($account, 'status', ['reference' => $reference, 'id' => $id]);
        if ($result['error'] !== null) {
            return ['error' => $result['error'], 'server' => null];
        }
        if (array_key_exists('server', $result['answer']) && $result['answer']['server'] === null) {
            return ['error' => null, 'server' => null];
        }
        $server = self::server($result['answer']['server'] ?? null);

        return $server === null
            ? ['error' => "The plugin of {$account->providerName()} gave no server.", 'server' => null]
            : ['error' => null, 'server' => $server];
    }

    /** Deletes the server at the provider. It gives the error, or null when the server is gone. */
    public function remove(ServerProviderAccount $account, string $reference, ?string $id): ?string
    {
        return $this->forAccount($account, 'remove', ['reference' => $reference, 'id' => $id])['error'];
    }

    /**
     * A server in an answer: the ID at the provider, the state, the public addresses and the
     * link to the console of the provider. Null when the value is not a valid server.
     *
     * @return array{id: string, state: string, addresses: list<string>, consoleUrl: ?string}|null
     */
    public static function server(mixed $value): ?array
    {
        $id = is_array($value) ? self::id($value['id'] ?? null) : null;
        if ($id === null) {
            return null;
        }
        $addresses = [];
        foreach (self::list($value['addresses'] ?? null) as $ip) {
            // Vultr gives 0.0.0.0 while an instance is pending.
            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false
                && ! in_array(inet_pton($ip), [inet_pton('0.0.0.0'), inet_pton('::')], true) && ! in_array($ip, $addresses, true)) {
                $addresses[] = $ip;
            }
        }
        $url = $value['consoleUrl'] ?? null;
        $url = is_string($url) && strlen($url) <= 300 && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;

        return [
            'id' => $id,
            'state' => in_array($value['state'] ?? null, self::STATES, true) ? $value['state'] : 'unknown',
            'addresses' => array_slice($addresses, 0, self::MAX_ADDRESSES),
            'consoleUrl' => $url,
        ];
    }

    /**
     * A new version of a plugin must still offer each provider that an account uses.
     *
     * @param  list<array<string, mixed>>  $offered  The server providers of the new manifest.
     *
     * @throws ValidationException
     */
    public static function refuseUpgrade(Plugin $plugin, array $offered): void
    {
        $ids = array_column($offered, 'id');
        foreach (ServerProviderAccount::where('plugin_id', $plugin->id)->distinct()->pluck('provider') as $used) {
            if (! in_array($used, $ids, true)) {
                throw ValidationException::withMessages(['manifest' => "The new version does not offer the server provider \"{$used}\". Server provider accounts use it. Remove the accounts first."]);
            }
        }
    }

    /**
     * A plugin stays while server provider accounts use it.
     *
     * @throws ValidationException
     */
    public static function refusePluginRemoval(Plugin $plugin): void
    {
        $n = ServerProviderAccount::where('plugin_id', $plugin->id)->count();
        if ($n > 0) {
            throw ValidationException::withMessages(['plugin' => "{$n} server provider ".($n === 1 ? 'account uses' : 'accounts use').' this plugin. Remove the accounts on the page Server providers first.']);
        }
    }

    /**
     * An account stays while servers that the panel made use it. The panel needs it to delete
     * those servers at the provider.
     *
     * @throws ValidationException
     */
    public static function refuseAccountRemoval(ServerProviderAccount $a): void
    {
        $n = $a->servers()->count();
        if ($n > 0) {
            throw ValidationException::withMessages(['account' => "{$n} ".($n === 1 ? 'server that the panel made uses' : 'servers that the panel made use').' this account. Remove the servers from the panel first.']);
        }
    }

    /**
     * @param  array<string, mixed>|null  $server
     * @return array{answer: array<string, mixed>, error: ?string, status: ?int, sent: bool}
     */
    private function forAccount(ServerProviderAccount $account, string $operation, #[\SensitiveParameter] ?array $server): array
    {
        $definition = $account->definition();
        if ($definition === null) {
            return ['answer' => [], 'error' => "The plugin of this account does not offer the provider \"{$account->provider}\" now. Install a version of the plugin that offers it.", 'status' => null, 'sent' => false];
        }

        return $this->send($account->plugin, $definition, $operation, $account->credentials ?? [], $server);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $credentials
     * @param  array<string, mixed>|null  $server
     * @return array{answer: array<string, mixed>, error: ?string, status: ?int, sent: bool}
     */
    private function send(Plugin $plugin, array $definition, string $operation, #[\SensitiveParameter] array $credentials, #[\SensitiveParameter] ?array $server): array
    {
        if (! $plugin->enabled) {
            return ['answer' => [], 'error' => "The plugin {$plugin->name} is off. Turn it on, on the page Plugins.", 'status' => null, 'sent' => false];
        }
        $id = strtolower((string) Str::ulid());
        $result = $this->caller->post($plugin, $plugin->urlOf($definition['path']), self::EVENT, $id, [
            'id' => $id,
            'contract' => self::CONTRACT,
            'provider' => $definition['id'],
            'operation' => $operation,
            'credentials' => (object) $credentials,
            'server' => $server,
            'createdAt' => now()->toIso8601String(),
        ], self::TIMEOUT[$operation]);
        $answer = $result['response']?->json();
        $answer = is_array($answer) ? $answer : [];
        if ($result['error'] === null) {
            return ['answer' => $answer, 'error' => null, 'status' => $result['status'], 'sent' => true];
        }
        // The plugin writes its error for the user, for example "Hetzner refused the API token".
        // The error of the connection has the address of the plugin. It goes only to the log.
        // The log never gets the request: it has the credentials and the user data.
        $message = is_string($answer['error'] ?? null) && trim($answer['error']) !== '' ? mb_substr(trim($answer['error']), 0, self::MAX_ERROR) : null;
        Log::warning("The server provider {$definition['id']} of the plugin {$plugin->slug} failed the operation {$operation}: {$result['error']}".($message !== null ? " {$message}" : ''));

        // With no request, for example when the panel refuses the address of the plugin, the
        // provider did nothing.
        return [
            'answer' => [],
            'error' => $message ?? ($result['sent']
                ? "The plugin of {$definition['name']} did not answer. Try again later."
                : "The panel cannot connect to the address of the plugin of {$definition['name']}. The log of the panel has the details."),
            'status' => $result['status'],
            'sent' => $result['sent'],
        ];
    }

    /** An ID at a provider. The panel accepts an integer and makes it a string. */
    private static function id(mixed $value): ?string
    {
        if (is_int($value) && $value >= 0) {
            $value = (string) $value;
        }

        return is_string($value) && preg_match(self::ID, $value) ? $value : null;
    }

    /** A name for a page: up to 100 characters, or null. */
    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 100) : null;
    }

    /** A price from 0 to 1 000 000, or null. */
    private static function price(mixed $value): int|float|null
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= self::MAX_PRICE ? $value : null;
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : [];
    }
}
