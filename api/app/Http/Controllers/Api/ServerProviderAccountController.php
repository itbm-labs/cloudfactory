<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plugin;
use App\Models\ServerProviderAccount;
use App\Services\Audit;
use App\Services\Plugins\Credentials;
use App\Services\ServerProviders\Providers;
use App\Services\ServerProviders\ProviderServers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * The accounts at cloud providers for new servers (docs/plugins.md#server-providers). Only
 * administrators. The API never gives a secret credential back.
 */
class ServerProviderAccountController extends Controller
{
    /** The most accounts of the panel. */
    public const MAX_ACCOUNTS = 20;

    public function __construct(private Providers $providers) {}

    /** The accounts, and the providers that the plugins that are on offer. */
    public function index(): JsonResponse
    {
        $accounts = ServerProviderAccount::with('plugin')->withCount('servers')->orderBy('name')->orderBy('id')->get();

        return response()->json([
            'data' => $accounts->map(fn (ServerProviderAccount $a) => self::present($a))->values(),
            'providers' => array_map(fn (array $p) => self::presentProvider($p), Providers::available()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        AuthController::refusePlugin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'pluginId' => ['required', 'string', 'max:64'],
            'provider' => ['required', 'string', 'max:40'],
            'credentials' => ['present', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:4096'],
        ]);
        $plugin = Plugin::where('enabled', true)->find($data['pluginId']);
        $definition = $plugin ? collect($plugin->serverProviders())->first(fn (array $p) => $p['id'] === $data['provider']) : null;
        if ($definition === null) {
            throw ValidationException::withMessages(['provider' => 'Select a server provider of a plugin that is on.']);
        }
        if (ServerProviderAccount::count() >= self::MAX_ACCOUNTS) {
            throw ValidationException::withMessages(['name' => 'You can have '.self::MAX_ACCOUNTS.' server provider accounts. Remove an account that you do not use.']);
        }
        $credentials = Credentials::fromInput($definition, $data['credentials']);
        $label = $this->providers->verify($plugin, $definition, $credentials);
        $account = ServerProviderAccount::create([
            'plugin_id' => $plugin->id, 'provider' => $definition['id'], 'name' => trim($data['name']),
            'credentials' => $credentials, 'account' => $label, 'checked_at' => now(),
        ]);
        Audit::record($request, 'Added server provider account', "{$account->name} ({$definition['name']})");

        return response()->json(self::present($account->load('plugin')->loadCount('servers')), 201);
    }

    /**
     * Changes the name or the credentials of an account. The plugin checks new credentials
     * before the panel keeps them. An empty secret field keeps its current value.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        AuthController::refusePlugin($request);
        $account = ServerProviderAccount::with('plugin')->findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60'],
            'credentials' => ['sometimes', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:4096'],
        ]);
        if (array_key_exists('credentials', $data)) {
            if (! $account->available()) {
                throw ValidationException::withMessages(['credentials' => ProviderServers::unavailable($account)]);
            }
            $definition = $account->definition();
            $credentials = Credentials::fromInput($definition, $data['credentials'], $account->credentials ?? []);
            $account->fill(['credentials' => $credentials, 'account' => $this->providers->verify($account->plugin, $definition, $credentials), 'checked_at' => now()]);
            // The catalogue of the old credentials goes.
            Cache::forget(Providers::catalogueKey($account));
        }
        if (array_key_exists('name', $data)) {
            $account->name = trim($data['name']);
        }
        $account->save();
        Audit::record($request, 'Changed server provider account', "{$account->name} ({$account->providerName()})");

        return response()->json(self::present($account->loadCount('servers')));
    }

    /** Removes an account. An account that servers of the panel use stays. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        AuthController::refusePlugin($request);
        $account = ServerProviderAccount::with('plugin')->findOrFail($id);
        Providers::refuseAccountRemoval($account);
        $account->delete();
        Cache::forget(Providers::catalogueKey($account));
        Audit::record($request, 'Removed server provider account', "{$account->name} ({$account->providerName()})");

        return response()->json(null, 204);
    }

    /**
     * The locations, the server types, the images and the SSH keys of the account, from its
     * plugin. The panel keeps them for 10 minutes. "fresh=1" asks the plugin again.
     */
    public function catalogue(Request $request, string $id): JsonResponse
    {
        AuthController::refusePlugin($request);
        $account = ServerProviderAccount::with('plugin')->findOrFail($id);
        if (! $account->available()) {
            throw ValidationException::withMessages(['account' => ProviderServers::unavailable($account)]);
        }

        return response()->json($this->providers->catalogue($account, $request->boolean('fresh')));
    }

    /** @return array<string, mixed> */
    public static function present(ServerProviderAccount $a): array
    {
        $definition = $a->definition();

        return [
            'id' => $a->id,
            'name' => $a->name,
            'pluginId' => $a->plugin_id,
            'provider' => $a->provider,
            'providerName' => $definition['name'] ?? $a->provider,
            // False when the plugin is off, or does not offer the provider now.
            'available' => $definition !== null && (bool) $a->plugin?->enabled,
            'account' => $a->account,
            // The values of the fields that are not secret. A secret field is null.
            'credentials' => (object) collect($definition['credentials'] ?? [])
                ->mapWithKeys(fn (array $f) => [$f['id'] => $f['secret'] ? null : ($a->credentials[$f['id']] ?? null)])->all(),
            'servers' => (int) ($a->servers_count ?? 0),
            'checkedAt' => $a->checked_at?->toIso8601String(),
            'createdAt' => $a->created_at?->toIso8601String(),
        ];
    }

    /** @param  array<string, mixed>  $p */
    public static function presentProvider(array $p): array
    {
        return [
            'pluginId' => $p['plugin']->id,
            'pluginName' => $p['plugin']->name,
            'id' => $p['id'],
            'name' => $p['name'],
            'credentials' => $p['credentials'],
        ];
    }
}
