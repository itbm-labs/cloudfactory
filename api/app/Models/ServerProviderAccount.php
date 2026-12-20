<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An account at a cloud provider for new servers, for example Hetzner Cloud. A plugin offers
 * the provider (App\Services\ServerProviders\Providers). The account has the credentials that
 * the plugin needs. Only administrators use the accounts.
 */
#[Fillable([
    'account',
    'checked_at',
    'credentials',
    'name',
    'plugin_id',
    'provider',
])]
#[Hidden(['credentials'])]
class ServerProviderAccount extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'checked_at' => 'datetime',
        ];
    }

    public function plugin(): BelongsTo
    {
        return $this->belongsTo(Plugin::class);
    }

    /** The servers that the panel made with this account, in each state. */
    public function servers(): HasMany
    {
        return $this->hasMany(ProviderServer::class, 'server_provider_account_id');
    }

    /**
     * The provider in the manifest of the plugin, or null when the plugin does not offer it now.
     *
     * @return array{id: string, name: string, path: string, credentials: list<array{id: string, label: string, secret: bool, optional: bool, hint: string}>}|null
     */
    public function definition(): ?array
    {
        return $this->plugin ? collect($this->plugin->serverProviders())->first(fn (array $p) => $p['id'] === $this->provider) : null;
    }

    /** The name of the provider for a user, for example "Hetzner". */
    public function providerName(): string
    {
        return $this->definition()['name'] ?? $this->provider;
    }

    /** True when the plugin is on and offers the provider, so that the panel can call it. */
    public function available(): bool
    {
        return $this->definition() !== null && (bool) $this->plugin?->enabled;
    }
}
