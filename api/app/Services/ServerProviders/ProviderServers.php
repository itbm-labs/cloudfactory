<?php

namespace App\Services\ServerProviders;

use App\Http\Controllers\Api\AuthController;
use App\Models\JoinToken;
use App\Models\ProviderServer;
use App\Models\Server;
use App\Models\ServerProviderAccount;
use App\Services\Audit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * New servers at cloud providers (docs/plugins.md#server-providers). An administrator selects
 * an account, a location, a server type and an image. The panel makes a join token for one
 * server, and asks the plugin of the provider to make the server with cloud-init user data that
 * installs Cloudfactory and joins the panel (UserData).
 *
 * The row of the server waits in the state "creating" or "joining" until the agent joins with
 * the token (JoinController). The command cloudfactory:check-provider-servers asks the provider
 * for each waiting server each minute, and fails a server that does not join in time.
 */
class ProviderServers
{
    /** The time to join, and the life of the join token, in minutes (D4). */
    public const JOIN_MINUTES = 60;

    /**
     * The time after "create" in which the provider can still make a server that "status" does
     * not find: the call runs, or its answer was lost (D11).
     */
    public const NOT_FOUND_GRACE_MINUTES = 5;

    /**
     * The most servers that did not join at the same time (D12). Each server that the panel sent
     * to a provider counts until it joins, until the provider deletes it at the request of the
     * panel, or until JOIN_MINUTES after its creation. A server that leaves only the panel
     * continues to run at the provider, so it still counts.
     */
    public const MAX_WAITING = 10;

    /** The cache key of the servers that left only the panel: the end of the count of each, as a Unix time. */
    private const RELEASED = 'provider-servers:released';

    /** The lock for the names of new servers and for the count of MAX_WAITING. */
    private const NAMES_LOCK = 'provider-servers:names';

    /** The message when a name is the name of a new server at a provider that did not join. */
    private const RESERVED = 'A new server at a provider has this name. Remove it on the page Servers, or use a different name.';

    /** The time between two status requests for one server, in seconds. */
    private const CHECK_SECONDS = 50;

    public function __construct(private Providers $providers) {}

    /**
     * Runs a change of the name of a server with the lock of the names. A new server at a
     * provider keeps its name until it joins, so the change cannot take that name.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws ValidationException
     */
    public static function rename(string $name, callable $change): mixed
    {
        return Cache::lock(self::NAMES_LOCK, 10)->block(10, function () use ($name, $change) {
            if (ProviderServer::reserves($name)) {
                throw ValidationException::withMessages(['name' => self::RESERVED]);
            }

            return $change();
        });
    }

    /**
     * Makes a server at a provider. The plugin call runs with no lock and no open transaction.
     *
     * @param  array<string, mixed>  $data  The checked input of ProviderServerController::store.
     *
     * @throws ValidationException
     */
    public function create(Request $request, array $data): ProviderServer
    {
        AuthController::refusePlugin($request);
        $account = ServerProviderAccount::with('plugin')->find($data['accountId']);
        if (! $account) {
            throw ValidationException::withMessages(['accountId' => 'Select a server provider account.']);
        }
        if (! $account->available()) {
            throw ValidationException::withMessages(['accountId' => self::unavailable($account)]);
        }
        $domain = strtolower((string) config('cloudfactory.panel_domain'));
        if ($domain === '' || $domain === 'localhost' || str_ends_with($domain, '.localhost') || str_starts_with($domain, '127.') || in_array($domain, ['::1', '[::1]'], true)) {
            throw ValidationException::withMessages(['name' => "A new server cannot connect to the panel at {$domain}. Install the panel with a domain that other servers can reach."]);
        }
        try {
            $catalogue = $this->providers->catalogue($account);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['accountId' => collect($e->errors())->flatten()->first()]);
        }

        $p = $account->providerName();
        $location = collect($catalogue['locations'])->first(fn (array $l) => $l['id'] === $data['location']);
        if (! $location) {
            throw ValidationException::withMessages(['location' => "Select a location of {$p}."]);
        }
        $type = collect($catalogue['serverTypes'])->first(fn (array $t) => $t['id'] === $data['serverType']);
        if (! $type || ! in_array($location['id'], $type['locations'], true)) {
            throw ValidationException::withMessages(['serverType' => "Select a server type that {$p} offers in {$location['name']}."]);
        }
        $image = collect($catalogue['images'])->first(fn (array $i) => $i['id'] === $data['image']);
        if (! $image || ! in_array($type['architecture'], $image['architectures'], true)) {
            throw ValidationException::withMessages(['image' => 'Select Debian 13 or Ubuntu 26.04 LTS for the architecture of the server type.']);
        }
        $keys = array_values($data['sshKeys'] ?? []);
        foreach ($keys as $i => $key) {
            if (! collect($catalogue['sshKeys'])->contains(fn (array $k) => $k['id'] === $key)) {
                throw ValidationException::withMessages(["sshKeys.{$i}" => "{$p} has no SSH key \"{$key}\"."]);
            }
        }
        $prices = collect($type['prices']);
        $price = $prices->first(fn (array $x) => $x['location'] === $location['id']) ?? $prices->first(fn (array $x) => $x['location'] === null);

        // The lock stops two requests with the same name, and the count of waiting servers.
        [$row, $join, $token] = Cache::lock(self::NAMES_LOCK, 10)->block(10, fn () => DB::transaction(function () use ($data, $account, $location, $type, $image, $price, $catalogue) {
            if (self::counted() >= self::MAX_WAITING) {
                throw ValidationException::withMessages(['name' => self::MAX_WAITING.' new servers at providers did not join the panel yet. Wait until a server joins, or delete a server at its provider, first. A server that you remove only from the panel counts for '.self::JOIN_MINUTES.' minutes after its creation.']);
            }
            if (Server::where('name', $data['name'])->exists()) {
                throw ValidationException::withMessages(['name' => 'The name has already been taken.']);
            }
            if (ProviderServer::reserves($data['name'])) {
                throw ValidationException::withMessages(['name' => self::RESERVED]);
            }
            [$join, $token] = JoinToken::issue(now()->addMinutes(self::JOIN_MINUTES), $data['serverGroupId'] ?? null, $location['name']);
            $row = ProviderServer::create([
                'server_provider_account_id' => $account->id,
                'join_token_id' => $join->id,
                'name' => $data['name'],
                'roles' => array_values($data['roles'] ?? ['web']),
                'location' => $location['id'],
                'server_type' => $type['id'],
                'image' => $image['id'],
                'spec' => [
                    'locationName' => $location['name'],
                    'serverTypeName' => $type['name'],
                    'cpus' => $type['cpus'],
                    'memoryBytes' => $type['memoryBytes'],
                    'diskBytes' => $type['diskBytes'],
                    'architecture' => $type['architecture'],
                    'imageName' => $image['name'],
                    'price' => $price ? ['monthly' => $price['monthly'], 'hourly' => $price['hourly'], 'currency' => $catalogue['currency']] : null,
                ],
                'state' => ProviderServer::CREATING,
                'expires_at' => $join->expires_at,
            ]);

            return [$row, $join, $token];
        }));

        $userData = UserData::script($token, $join->expires_at, $row->name, $row->roles);
        $result = $this->providers->create($account, [
            'reference' => $row->id,
            'name' => $row->name,
            'location' => $row->location,
            'serverType' => $row->server_type,
            'image' => $row->image,
            'sshKeys' => $keys,
            'userData' => $userData,
        ]);
        unset($token, $userData);

        if ($result['outcome'] === 'refused') {
            DB::transaction(function () use ($row) {
                $row->delete();
                JoinToken::whereKey($row->join_token_id)->delete();
            });
            throw ValidationException::withMessages(['provider' => $result['error']]);
        }
        if ($result['outcome'] === 'created') {
            $server = $result['server'];
            $changed = $this->changeIfWaiting($row, [
                'provider_id' => $server['id'],
                'provider_state' => $server['state'],
                'addresses' => $server['addresses'],
                'console_url' => $server['consoleUrl'],
                'state' => ProviderServer::JOINING,
                'checked_at' => now(),
                'error' => null,
            ]);
            // The administrator removed the row during the call. D11 stops this normally.
            if (! $changed && ! ProviderServer::whereKey($row->id)->exists()) {
                $error = $this->providers->remove($account, $row->id, $server['id']);
                Log::warning("The provider server {$row->name} was removed during its creation. The panel asked the server provider {$account->provider} to delete the server {$server['id']}.".($error !== null ? " The plugin answered: {$error}" : ''));
                throw ValidationException::withMessages(['provider' => "The server was removed during its creation. The panel asked {$p} to delete it. Make sure in the console of {$p} that it is gone."]);
            }
        } else {
            $this->changeIfWaiting($row, fn (ProviderServer $fresh) => $fresh->provider_id === null
                ? ['error' => mb_substr("The plugin of {$p} did not answer. The panel asks {$p} for the server again in one minute.", 0, 500)]
                : []);
        }
        Audit::record($request, 'Created server at provider', "{$row->name} ({$p})");

        return ProviderServer::with(['account.plugin', 'joinToken'])->find($row->id) ?? $row;
    }

    /**
     * Asks the provider for a server that waits to join, and fails it when its time ends or
     * when the provider does not have it.
     */
    public function check(ProviderServer $row): void
    {
        $p = $row->account->providerName();
        if (now()->greaterThanOrEqualTo($row->expires_at)) {
            $this->fail($row, $row->provider_id === null && $row->error !== null
                ? "The panel could not get the state of the server from the plugin of {$p} for ".self::JOIN_MINUTES." minutes. The server can exist at {$p}: look for the server {$row->name} in the console of {$p}, and delete it there."
                : 'The server did not join the panel in '.self::JOIN_MINUTES." minutes. Open the console of {$p}, and read /var/log/cloud-init-output.log on the server. Then delete the server.");

            return;
        }
        if ($row->join_token_id === null) {
            $this->fail($row, 'The join token of the server is gone. Delete the server, and create a new one.');

            return;
        }
        if ($row->checked_at !== null && $row->checked_at->greaterThan(now()->subSeconds(self::CHECK_SECONDS))) {
            return;
        }
        $result = $this->providers->status($row->account, $row->id, $row->provider_id);
        if ($result['error'] !== null) {
            $this->changeIfWaiting($row, ['error' => mb_substr("The panel could not get the state of the server from {$p}: {$result['error']}", 0, 500), 'checked_at' => now()]);

            return;
        }
        $server = $result['server'];
        if ($server === null) {
            if ($row->provider_id === null && $row->created_at->greaterThan(now()->subMinutes(self::NOT_FOUND_GRACE_MINUTES))) {
                $this->changeIfWaiting($row, ['checked_at' => now()]);

                return;
            }
            $this->fail($row, $row->provider_id !== null ? "The server is not at {$p} now. Somebody deleted it there." : "{$p} did not make the server. Delete it here, and try again.");

            return;
        }
        $this->changeIfWaiting($row, fn (ProviderServer $fresh) => [
            'provider_id' => $fresh->provider_id ?? $server['id'],
            'provider_state' => $server['state'],
            'addresses' => $server['addresses'],
            'console_url' => $server['consoleUrl'] ?? $fresh->console_url,
            'state' => ProviderServer::JOINING,
            'error' => null,
            'checked_at' => now(),
        ]);
    }

    /**
     * Removes a server that did not join from the panel. Its join token stops working first.
     * With $atProvider, the provider then deletes the server. When the provider does not delete
     * it, the server stays in the panel as failed.
     *
     * @throws ValidationException
     */
    public function discard(Request $request, ProviderServer $row, bool $atProvider): void
    {
        AuthController::refusePlugin($request);
        $p = $row->account->providerName();
        if ($row->server_id !== null) {
            throw ValidationException::withMessages(['server' => 'This server joined the panel. Remove it on the page of the server.']);
        }
        // D11: the provider can still make the server. "remove" would not find it, and the server
        // would run with no row in the panel.
        if ($row->state === ProviderServer::CREATING && $row->provider_id === null && $row->created_at->greaterThan(now()->subMinutes(self::NOT_FOUND_GRACE_MINUTES))) {
            throw ValidationException::withMessages(['server' => "The panel waits for the answer of {$p}. Try again in a few minutes."]);
        }
        if ($atProvider) {
            // The token stops before the request to the provider. Thus no agent joins while the
            // provider deletes the server.
            $this->locked($row, fn (ProviderServer $fresh, ?JoinToken $join) => self::endToken($join));
            $error = $this->providers->remove($row->account, $row->id, $row->provider_id);
            if ($error !== null) {
                $this->fail($row, "The panel stopped the join token, because you asked to delete the server. {$p} did not delete the server. Remove the server again.", audit: false);
                throw ValidationException::withMessages(['atProvider' => $error]);
            }
        }
        Cache::lock(self::NAMES_LOCK, 10)->block(10, fn () => $this->locked($row, function (ProviderServer $fresh, ?JoinToken $join) use ($atProvider) {
            self::endToken($join);
            // D12: the server continues to run at the provider, so it counts until the end of its time.
            if (! $atProvider && $fresh->expires_at->isFuture()) {
                Cache::put(self::RELEASED, [...self::released(), $fresh->expires_at->getTimestamp()], now()->addMinutes(self::JOIN_MINUTES));
            }
            $fresh->delete();
        }));
        Audit::record($request, $atProvider ? 'Deleted server at provider' : 'Removed provider server from the panel', "{$row->name} ({$p})");
    }

    /**
     * Deletes a server that joined at its provider. ServerController::destroy then removes the
     * server, and the row goes with it.
     *
     * @throws ValidationException
     */
    public function deleteAtProvider(Server $server, Request $request): void
    {
        AuthController::refusePlugin($request);
        $row = ProviderServer::with('account.plugin')->where('server_id', $server->id)->first();
        if (! $row) {
            throw ValidationException::withMessages(['atProvider' => 'The panel did not make this server at a provider.']);
        }
        $error = $this->providers->remove($row->account, $row->id, $row->provider_id);
        if ($error !== null) {
            throw ValidationException::withMessages(['atProvider' => "{$error} The server is still in the panel."]);
        }
        Audit::record($request, 'Deleted server at provider', "{$server->name} ({$row->account->providerName()})");
    }

    /** @return array<string, mixed> */
    public static function present(ProviderServer $p): array
    {
        $account = $p->account;
        $spec = $p->spec ?? [];

        return [
            'id' => $p->id,
            'name' => $p->name,
            'accountId' => $p->server_provider_account_id,
            'accountName' => $account?->name,
            'provider' => $account?->provider,
            'providerName' => $account?->providerName(),
            // True when the panel can delete the server at the provider.
            'available' => (bool) $account?->available(),
            'location' => $p->location,
            'locationName' => $spec['locationName'] ?? $p->location,
            'serverType' => $p->server_type,
            'serverTypeName' => $spec['serverTypeName'] ?? $p->server_type,
            'cpus' => $spec['cpus'] ?? null,
            'memoryBytes' => $spec['memoryBytes'] ?? null,
            'diskBytes' => $spec['diskBytes'] ?? null,
            'architecture' => $spec['architecture'] ?? null,
            'price' => $spec['price'] ?? null,
            'image' => $p->image,
            'imageName' => $spec['imageName'] ?? $p->image,
            'roles' => $p->roles,
            'serverGroupId' => $p->joinToken?->server_group_id,
            'state' => $p->state,
            'providerId' => $p->provider_id,
            'providerState' => $p->provider_state,
            'addresses' => $p->addresses ?? [],
            'consoleUrl' => $p->console_url,
            'error' => $p->error,
            'serverId' => $p->server_id,
            'expiresAt' => $p->expires_at?->toIso8601String(),
            'checkedAt' => $p->checked_at?->toIso8601String(),
            'joinedAt' => $p->joined_at?->toIso8601String(),
            'createdAt' => $p->created_at?->toIso8601String(),
        ];
    }

    /** The error for an account that the panel cannot use now. */
    public static function unavailable(ServerProviderAccount $account): string
    {
        return $account->definition() === null
            ? "The plugin of this account does not offer the provider \"{$account->provider}\" now. Install a version of the plugin that offers it."
            : "The plugin {$account->plugin->name} is off. Turn it on, on the page Plugins.";
    }

    /**
     * Fails a server that waits, and ends its join token. The locks are the token, then the row,
     * as in JoinController. JoinController also calls it, in its transaction.
     */
    public function fail(ProviderServer $row, string $message, bool $audit = true): void
    {
        $failed = DB::transaction(function () use ($row, $message) {
            $join = $row->join_token_id !== null ? JoinToken::whereKey($row->join_token_id)->lockForUpdate()->first() : null;
            $fresh = ProviderServer::lockForUpdate()->find($row->id);
            if (! $fresh || ! in_array($fresh->state, ProviderServer::WAITING, true)) {
                return null;
            }
            $fresh->update(['state' => ProviderServer::FAILED, 'error' => mb_substr($message, 0, 500)]);
            self::endToken($join);

            return $fresh;
        });
        if ($failed && $audit) {
            Audit::system('Server did not join', "{$failed->name} ({$row->account->providerName()})");
        }
    }

    /**
     * The servers that count against MAX_WAITING: the rows that did not join and wait or are in
     * their time, and the servers that left only the panel in their time. Call it in NAMES_LOCK.
     */
    private static function counted(): int
    {
        $rows = ProviderServer::whereNull('server_id')
            ->where(fn ($q) => $q->whereIn('state', ProviderServer::WAITING)->orWhere('expires_at', '>', now()))
            ->count();

        return $rows + count(self::released());
    }

    /** @return list<int> The end of the count of each server that left only the panel, in its time. */
    private static function released(): array
    {
        $now = now()->getTimestamp();

        return array_values(array_filter((array) Cache::get(self::RELEASED, []), fn ($until) => is_int($until) && $until > $now));
    }

    /** Ends a join token that still works. */
    private static function endToken(?JoinToken $join): void
    {
        if ($join && $join->used_at === null && $join->expires_at->greaterThan(now())) {
            $join->update(['expires_at' => now()]);
        }
    }

    /**
     * Runs $fn in a transaction with the join token and the row locked, in this order as in
     * JoinController. It refuses a server that joined, and does nothing when the row is gone.
     *
     * @param  Closure(ProviderServer, ?JoinToken): mixed  $fn
     *
     * @throws ValidationException
     */
    private function locked(ProviderServer $row, Closure $fn): void
    {
        DB::transaction(function () use ($row, $fn) {
            $join = $row->join_token_id !== null ? JoinToken::whereKey($row->join_token_id)->lockForUpdate()->first() : null;
            $fresh = ProviderServer::lockForUpdate()->find($row->id);
            if ($fresh?->server_id !== null) {
                throw ValidationException::withMessages(['server' => 'This server joined the panel. Remove it on the page of the server.']);
            }
            if ($fresh) {
                $fn($fresh, $join);
            }
        });
    }

    /**
     * Changes a row only while it waits to join. $changes can be a function of the locked row.
     * It gives false when the row is gone or does not wait.
     *
     * @param  array<string, mixed>|Closure(ProviderServer): array<string, mixed>  $changes
     */
    private function changeIfWaiting(ProviderServer $row, array|Closure $changes): bool
    {
        return DB::transaction(function () use ($row, $changes) {
            if ($row->join_token_id !== null) {
                JoinToken::whereKey($row->join_token_id)->lockForUpdate()->first();
            }
            $fresh = ProviderServer::lockForUpdate()->find($row->id);
            if (! $fresh || ! in_array($fresh->state, ProviderServer::WAITING, true)) {
                return false;
            }
            $values = $changes instanceof Closure ? $changes($fresh) : $changes;
            if ($values !== []) {
                $fresh->update($values);
            }

            return true;
        });
    }
}
